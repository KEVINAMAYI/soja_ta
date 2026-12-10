<?php

namespace App\Services\Warehouse;

use App\Mail\WarehouseRunReportMail;
use App\Models\WarehouseSyncRun;
use Barryvdh\DomPDF\Facade\Pdf;
use Dompdf\Exception as PdfException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;

class WarehouseReports
{
    public function sendPending(int $limit = 10): void
    {
        $runs = WarehouseSyncRun::where('report_status', 'pending')->where('report_available_at', '<=', now())
            ->orderBy('id')->limit($limit)->get();
        foreach ($runs as $candidate) {
            $lock = Cache::lock('warehouse-setup:'.$candidate->connection->organization_id, 180);
            if (! $lock->get()) {
                continue;
            }
            try {
                $run = $candidate->fresh();
                if ($run->report_status !== 'pending' || $run->status === 'running' || $run->report_available_at?->isFuture()) {
                    continue;
                }
                $attempt = $run->report_attempts + 1;
                $run->update(['report_attempts' => $attempt]);
                try {
                    $this->assertDeliveringMailer(config('mail.default'));
                    $pdf = $this->pdf($run);
                    $mail = Mail::to($run->report_email);
                    $cc = array_values(array_diff($run->report_recipients ?? [$run->report_email], [$run->report_email]));
                    if ($cc !== []) {
                        $mail->cc($cc);
                    }
                    $mail->send(new WarehouseRunReportMail($run, $pdf));
                    $run->update(['report_status' => 'sent', 'report_error' => null, 'report_available_at' => null]);
                } catch (WarehouseCheckFailed|TransportExceptionInterface|PdfException $exception) {
                    $this->failed($run, $exception);
                } catch (\Throwable $exception) {
                    $this->failed($run, $exception);
                    throw $exception;
                }
            } finally {
                $lock->release();
            }
        }
    }

    protected function assertDeliveringMailer(string $name, array $visited = []): void
    {
        $mailer = config('mail.mailers.'.$name, []);
        $transport = $mailer['transport'] ?? null;
        if (in_array($name, $visited, true) || $transport === null || in_array($transport, ['log', 'array'], true)) {
            throw new WarehouseCheckFailed('Configure an email-delivering mailer. Log/array transports, including fallbacks, cannot deliver the PDF to the registered address.');
        }
        if (in_array($transport, ['failover', 'roundrobin'], true)) {
            if (empty($mailer['mailers'])) {
                throw new WarehouseCheckFailed('The configured report mailer has no delivery transports.');
            }
            foreach ($mailer['mailers'] as $child) {
                $this->assertDeliveringMailer($child, [...$visited, $name]);
            }
        }
    }

    public function pdf(WarehouseSyncRun $run): string
    {
        $failures = DB::table('warehouse_sync_attempts as a')
            ->join('warehouse_sync_batches as b', 'b.id', '=', 'a.warehouse_sync_batch_id')
            ->where('b.warehouse_sync_run_id', $run->id)->where('a.status', 'failed')
            ->orderByDesc('a.id')->limit(20)
            ->get(['b.id as batch_id', 'b.dataset', 'b.operation', 'a.attempt_number', 'a.failure_reason']);

        return Pdf::loadView('reports.warehouse-run', [
            'run' => $run, 'summary' => $run->summary, 'failures' => $failures,
            'failedBatches' => $run->batches()->where('status', 'failed')->count(),
            'organizationId' => $run->connection->organization_id,
        ])->setOption('isRemoteEnabled', false)->setPaper('a4', 'landscape')->output();
    }

    protected function failed(WarehouseSyncRun $run, \Throwable $exception): void
    {
        $settings = $run->connection->settings;
        $retry = $run->report_attempts <= (int) ($settings['retry_attempts'] ?? 3);
        $reason = WarehouseFailure::reason($exception);
        $run->update([
            'report_status' => $retry ? 'pending' : 'failed', 'report_error' => $reason,
            'report_available_at' => $retry ? now()->addMinutes((int) ($settings['retry_wait_minutes'] ?? 15)) : null,
        ]);
        Log::warning('Warehouse PDF report attempt failed', [
            'run_id' => $run->id, 'attempt' => $run->report_attempts,
            'reason' => $reason, 'exception_type' => $exception::class, 'will_retry' => $retry,
        ]);
    }
}
