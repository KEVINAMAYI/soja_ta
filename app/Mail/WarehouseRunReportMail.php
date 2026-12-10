<?php

namespace App\Mail;

use App\Models\WarehouseSyncRun;
use Illuminate\Mail\Mailable;

class WarehouseRunReportMail extends Mailable
{
    public function __construct(public WarehouseSyncRun $run, protected string $pdf) {}

    public function build(): static
    {
        return $this->subject('SOJA-TA warehouse '.$this->run->kind.' run #'.$this->run->id.': '.$this->run->status)
            ->view('emails.warehouse-run-report', ['run' => $this->run])
            ->attachData($this->pdf, 'warehouse-run-'.$this->run->id.'.pdf', ['mime' => 'application/pdf']);
    }
}
