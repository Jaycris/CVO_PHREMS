<?php

namespace App\Notifications;

use App\Models\Regularization;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * The outcome, to the employee and to whoever put them forward.
 *
 * The employee's copy and HR's copy differ. "You are now Regular" is the news
 * for one and "your recommendation was approved" is the news for the other,
 * and a decline said in the second person needs more care than one reported
 * in the third.
 */
class RegularizationDecided extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(
        public Regularization $regularization,
        public bool $forEmployee = true,
    ) {}

    public function via(object $notifiable): array
    {
        return ['mail', 'database'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $approved = $this->regularization->isApproved();

        return (new MailMessage)
            ->subject($this->subject())
            ->view('emails.regularization', [
                'heading' => $approved ? 'Approved' : 'Not approved yet',
                'headline' => $this->forEmployee ? $this->headlineForEmployee() : $this->employeeName(),
                'summary' => $this->summary(),
                'regularization' => $this->regularization,
                'url' => url($this->forEmployee ? '/my-profile' : '/regularizations'),
                'action' => $this->forEmployee ? 'Open My Profile' : 'Open Regularizations',
                'tone' => $approved ? 'green' : 'amber',
            ]);
    }

    public function toArray(object $notifiable): array
    {
        return [
            'regularization_id' => $this->regularization->id,
            'message' => $this->summary(),
        ];
    }

    protected function subject(): string
    {
        if ($this->forEmployee) {
            return $this->regularization->isApproved()
                ? 'You are now a Regular employee'
                : 'Your regularization';
        }

        return 'Regularization ' . ($this->regularization->isApproved() ? 'approved' : 'declined')
            . ' - ' . $this->employeeName();
    }

    protected function headlineForEmployee(): string
    {
        return $this->regularization->isApproved()
            ? 'You are now Regular'
            : 'Your regularization was not approved';
    }

    protected function employeeName(): string
    {
        $employee = $this->regularization->employee;

        return $employee?->fullName() ?: ($employee?->employee_id ?? 'An employee');
    }

    protected function summary(): string
    {
        $regularization = $this->regularization;
        $who = $this->forEmployee ? 'You are' : $this->employeeName() . ' is';
        $date = $regularization->effective_date;

        if (! $regularization->isApproved()) {
            return $this->forEmployee
                ? 'Your regularization was not approved this time. Your status is unchanged and you can be put forward again.'
                : $this->employeeName() . "'s regularization was declined. Their status is unchanged.";
        }

        // A future date is the whole reason this sentence exists: approved and
        // Regular are not the same day, and somebody told only the first will
        // ask on the second why nothing happened.
        if ($date && $date->isFuture()) {
            return $who . ' approved for regularization, taking effect on '
                . $date->format('F j, Y') . '. Nothing changes until then.';
        }

        return $who . ' now a Regular employee'
            . ($date ? ', effective ' . $date->format('F j, Y') : '') . '.';
    }
}
