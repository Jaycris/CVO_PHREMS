<?php

namespace App\Notifications;

use App\Models\Holiday;
use App\Notifications\Channels\SmsChannel;
use App\Services\Sms\SmsGateway;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Telling staff a holiday is coming, and whether they are working it.
 *
 * The thing people actually need is not the date — it is whether to come in.
 * A Special (Working) Day is a holiday in name and a working day in practice,
 * and somebody who assumes otherwise is marked absent and loses a day's pay.
 * So every message says which it is, in those words, before anything else.
 *
 * Three warnings: a week out to plan around, two days out to act on, and the
 * day before as the one that catches anybody who missed both. Only the last
 * texts.
 */
class HolidayComing extends Notification implements ShouldQueue
{
    use Queueable;

    public const WEEK_AHEAD = 'week';

    public const TWO_DAYS = 'two_days';

    public const TOMORROW = 'tomorrow';

    public function __construct(
        public Holiday $holiday,
        public string $when = self::WEEK_AHEAD,
    ) {}

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        $channels = ['mail', 'database'];

        // Only the day-before reminder texts, and only when texting is on.
        // Three texts a holiday to everybody would cost more in credits than
        // the holiday is worth saying.
        if ($this->when === self::TOMORROW && SmsGateway::enabledFor(SmsGateway::HOLIDAY_REMINDER)) {
            $channels[] = SmsChannel::class;
        }

        return $channels;
    }

    /** "next Monday", "on Thursday", "tomorrow" — how far off it reads. */
    protected function timing(): string
    {
        return match ($this->when) {
            self::TOMORROW => 'tomorrow',
            self::TWO_DAYS => 'in two days',
            default => 'next week',
        };
    }

    /** The one sentence that matters: are they working it or not. */
    protected function verdict(): string
    {
        if ($this->holiday->isWorkingDay()) {
            return 'This is a working day — clock in as normal'
                . ($this->holiday->premiumFraction() > 0 ? ', and the day earns ' . $this->holiday->premiumLabel() : '')
                . '.';
        }

        return 'No work that day, and it is paid.';
    }

    public function toSms(object $notifiable): string
    {
        $from = SmsGateway::SENDER;
        $holiday = $this->holiday;
        $date = $holiday->date->format('M j');

        if ($holiday->isWorkingDay()) {
            return "{$from}: {$holiday->name} is tomorrow, {$date}. It is a WORKING day - please clock in as normal.";
        }

        return "{$from}: {$holiday->name} is tomorrow, {$date}. No work, and the day is paid. No need to clock in.";
    }

    public function toMail(object $notifiable): MailMessage
    {
        $holiday = $this->holiday;

        return (new MailMessage)
            ->subject($holiday->name . ' is ' . $this->timing() . ' — '
                . ($holiday->isWorkingDay() ? 'a working day' : 'no work'))
            ->view('emails.holiday-coming', [
                'holiday' => $holiday,
                'timing' => $this->timing(),
                'verdict' => $this->verdict(),
                'working' => $holiday->isWorkingDay(),
                'url' => url('/holidays'),
            ]);
    }

    /** @return array<string, mixed> */
    public function toArray(object $notifiable): array
    {
        return [
            'holiday_id' => $this->holiday->id,
            'url' => '/holidays',
            'message' => $this->holiday->name . ' is ' . $this->timing() . ', '
                . $this->holiday->date->format('F j') . '. ' . $this->verdict(),
        ];
    }
}
