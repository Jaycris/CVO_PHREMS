<?php

namespace App\Notifications;

use App\Models\Regularization;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Management is asked to decide.
 *
 * Sent to whoever holds employees.regularize, which is meant to be the CEO and
 * COO. They do not live on the employees screen, so a queue nobody is told
 * about is a queue that sits there until somebody chases it on payday.
 */
class RegularizationRecommended extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(
        public Regularization $regularization,
    ) {}

    public function via(object $notifiable): array
    {
        return ['mail', 'database'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $name = $this->employeeName();

        return (new MailMessage)
            ->subject("Regularization for approval - {$name}")
            ->view('emails.regularization', [
                'heading' => 'Waiting for your approval',
                'headline' => $name,
                'summary' => $this->summary(),
                'regularization' => $this->regularization,
                'url' => url('/regularizations'),
                'action' => 'Open Regularizations',
                'tone' => 'amber',
            ]);
    }

    public function toArray(object $notifiable): array
    {
        return [
            'regularization_id' => $this->regularization->id,
            'message' => $this->summary(),
        ];
    }

    protected function employeeName(): string
    {
        $employee = $this->regularization->employee;

        return $employee?->fullName() ?: ($employee?->employee_id ?? 'An employee');
    }

    protected function summary(): string
    {
        $date = $this->regularization->effective_date;

        return $this->employeeName() . ' has been recommended for regularization'
            . ($date ? ', effective ' . $date->format('F j, Y') : '')
            . '. They stay ' . ($this->regularization->previous_status ?: 'Probationary')
            . ' until you approve it.';
    }
}
