<?php

namespace App\Notifications;

use App\Models\TimeExceptionRequest;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Carbon;
use SimpleSoftwareIO\QrCode\Facades\QrCode;

class TimeExceptionNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(
        public TimeExceptionRequest $request,
        public string $event,
        public ?string $comment = null,
        public string $recipientRole = 'employee',
        public array $context = [],
    ) {}

    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $employee = $this->request->employee;
        $employeeName = $employee?->name ?? 'Employee';
        $requestTypeLabel = match ($this->request->type) {
            'late_arrival' => 'Late arrival',
            'early_leave' => 'Early departure',
            default => 'Time exception',
        };
        $timeLabel = $this->request->type === 'late_arrival'
            ? 'Expected arrival time'
            : 'Requested departure time';
        $requestDate = $this->request->date?->format('d M Y') ?? 'Not specified';
        $requestTime = $this->request->time
            ? Carbon::parse($this->request->time)->format('g:i A')
            : 'Not specified';

        $subject = match ($this->event) {
            'requested' => "Approval needed: {$requestTypeLabel} request from {$employeeName}",
            'submitted' => "We received your {$requestTypeLabel} request",
            'in_review' => "Your {$requestTypeLabel} request is moving forward",
            'approval_progress' => "Approval update: your {$requestTypeLabel} request",
            'decision_recorded' => ucfirst($this->context['decision'] ?? 'Decision')
                ." recorded: {$requestTypeLabel} request from {$employeeName}",
            'approved' => "Your {$requestTypeLabel} request was approved",
            'rejected' => "Your {$requestTypeLabel} request was not approved",
            default => "Update: {$requestTypeLabel} request",
        };

        $qrCodePng = null;
        if ($this->recipientRole === 'employee'
            && $employee?->qr_code
            && ! $employee->qr_code_revoked_at) {
            $qrCodePng = (string) QrCode::format('png')
                ->size(180)
                ->margin(1)
                ->generate($employee->qr_code);
        }

        return (new MailMessage)
            ->subject($subject)
            ->view('emails.time-exceptions.notification', [
                'employeeName' => $employeeName,
                'organizationName' => $employee?->organization?->name ?? config('app.name'),
                'brandColor' => $employee?->organization?->primary_color ?? '#072639',
                'requestTypeLabel' => $requestTypeLabel,
                'requestCategory' => $this->request->request_type,
                'requestDate' => $requestDate,
                'requestTime' => $requestTime,
                'timeLabel' => $timeLabel,
                'reason' => $this->request->reason,
                'isEmergency' => $this->request->is_emergency,
                'emergencyProofDueAt' => $this->request->emergency_proof_due_at?->format('d M Y, g:i A'),
                'recipientRole' => $this->recipientRole,
                'event' => $this->event,
                'decision' => $this->context['decision'] ?? null,
                'requestStatus' => $this->request->status,
                'level' => $this->request->current_level,
                'totalLevels' => $this->request->total_levels,
                'approvedLevel' => $this->context['approvedLevel'] ?? null,
                'currentLevel' => $this->context['currentLevel'] ?? null,
                'approvalsReceived' => $this->context['approvalsReceived'] ?? null,
                'approvalsNeeded' => $this->context['approvalsNeeded'] ?? null,
                'comment' => $this->comment,
                'qrCodePng' => $qrCodePng,
            ]);
    }
}
