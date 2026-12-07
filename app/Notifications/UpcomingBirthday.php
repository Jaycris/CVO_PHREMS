<?php

namespace App\Notifications;

use App\Models\Employee;
use App\Notifications\Channels\SmsChannel;
use App\Services\Sms\SmsGateway;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Carbon;

/**
 * Telling the people who would want to mark it that a birthday is coming.
 *
 * Twice, because the two warnings do different jobs. A week out is enough
 * time to arrange something; the day before is the reminder that stops it
 * being remembered on the day after.
 *
 * Only the second one texts. A week's notice does not need to interrupt
 * anybody, and every text costs a credit per person.
 */
class UpcomingBirthday extends Notification implements ShouldQueue
{
    use Queueable;

    public const WEEK_AHEAD = 'week';

    public const TOMORROW = 'tomorrow';

    /**
     * The date is passed in rather than worked out here.
     *
     * Deriving it from today would make the message depend on the moment the
     * queue happened to run it — a job picked up after midnight would name
     * the wrong day, and nothing would say so.
     */
    public function __construct(
        public Employee $employee,
        public string $when = self::WEEK_AHEAD,
        public ?Carbon $on = null,
    ) {}

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        $channels = ['mail', 'database'];

        // Only the day-before reminder texts, and only when texting is on.
        if ($this->when === self::TOMORROW && SmsGateway::enabledFor(SmsGateway::BIRTHDAY_REMINDER)) {
            $channels[] = SmsChannel::class;
        }

        return $channels;
    }

    /** The birthday itself, this year rather than the year they were born. */
    public function date(): Carbon
    {
        return $this->on?->copy() ?? Carbon::today()->addDays($this->when === self::TOMORROW ? 1 : 7);
    }

    protected function name(): string
    {
        return $this->employee->fullName() ?: $this->employee->employee_id;
    }

    /**
     * Their age on the day, when their birth year is known.
     *
     * Some records carry only a day and month, and a birthday is worth
     * mentioning without one.
     */
    protected function turning(): ?int
    {
        $birthdate = $this->employee->birthdate;

        if (! $birthdate || $birthdate->year <= 1) {
            return null;
        }

        return $this->date()->year - $birthdate->year;
    }

    public function toSms(object $notifiable): string
    {
        $from = SmsGateway::SENDER;
        $turning = $this->turning();

        return "{$from}: {$this->name()}'s birthday is tomorrow, "
            . $this->date()->format('M j')
            . ($turning ? " (turning {$turning})" : '') . '.';
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject($this->when === self::TOMORROW
                ? $this->name() . "'s birthday is tomorrow"
                : $this->name() . "'s birthday is on " . $this->date()->format('F j'))
            ->view('emails.upcoming-birthday', [
                'employee' => $this->employee,
                'name' => $this->name(),
                'date' => $this->date(),
                'turning' => $this->turning(),
                'tomorrow' => $this->when === self::TOMORROW,
                'url' => url('/employees/' . $this->employee->id),
            ]);
    }

    /** @return array<string, mixed> */
    public function toArray(object $notifiable): array
    {
        $turning = $this->turning();

        return [
            'employee_id' => $this->employee->id,
            'url' => '/employees/' . $this->employee->id,
            'message' => $this->name() . "'s birthday is "
                . ($this->when === self::TOMORROW ? 'tomorrow, ' : 'on ')
                . $this->date()->format('F j')
                . ($turning ? " — turning {$turning}" : '') . '.',
        ];
    }
}
