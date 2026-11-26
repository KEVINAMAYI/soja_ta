<?php

namespace App\Notifications;

use App\Models\TimeExceptionRequest;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class TimeExceptionNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(
        public TimeExceptionRequest $request,
        public string $event,
        public ?string $comment = null,
    ) {
    }

    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $employeeName = $this->request->employee?->name ?? 'Employee';
        $type = $this->request->type === 'late_arrival' ? 'late arrival' : 'early leave';
        $subject = match ($this->event) {
            'requested' => "Time exception approval needed: {$employeeName}",
            'approved' => 'Your time exception request was approved',
            default => 'Your time exception request was rejected',
        };

        $mail = (new MailMessage)
            ->subject($subject)
            ->greeting('Hello,')
            ->line("{$employeeName} requested a {$type} on {$this->request->date->format('d M Y')} at {$this->request->time}.")
            ->line('Reason: ' . $this->request->reason);

        if ($this->request->is_emergency && $this->request->emergency_proof_due_at) {
            $mail->line('Emergency proof is due by ' . $this->request->emergency_proof_due_at->format('d M Y H:i') . '.');
        }

        if ($this->event === 'requested') {
            return $mail->line('Please review this request in the attendance exception requests page.');
        }

        $mail->line($this->event === 'approved'
            ? 'Your request has been approved.'
            : 'Your request has been rejected.');

        if ($this->comment) {
            $mail->line('Note: ' . $this->comment);
        }

        return $mail;
    }
}
