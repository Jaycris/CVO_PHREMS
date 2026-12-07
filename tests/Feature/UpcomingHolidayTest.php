<?php

namespace Tests\Feature;

use App\Models\AppSetting;
use App\Models\Employee;
use App\Models\Holiday;
use App\Models\User;
use App\Notifications\Channels\SmsChannel;
use App\Notifications\HolidayComing;
use App\Services\Sms\SmsGateway;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Telling staff a holiday is coming, and whether they are working it.
 *
 * The thing people need is not the date — it is whether to come in. A Special
 * (Working) Day is a holiday in name and a working day in practice, and
 * somebody who assumes otherwise is marked absent and loses a day's pay.
 */
class UpcomingHolidayTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RoleSeeder::class);
        Notification::fake();
    }

    protected function staff(): User
    {
        $user = User::factory()->create();
        Employee::factory()->create()->forceFill(['user_id' => $user->id])->save();

        return $user->fresh();
    }

    protected function holiday(array $attributes = []): Holiday
    {
        return Holiday::create(array_merge([
            'date' => '2026-12-25',
            'name' => 'Christmas Day',
            'type' => Holiday::REGULAR,
            'observance' => Holiday::PHILIPPINES,
            'worked_premium_percent' => 100,
        ], $attributes));
    }

    protected function runOn(string $today): void
    {
        $this->artisan('holidays:notify-upcoming', ['--on' => $today])->assertSuccessful();
    }

    #[Test]
    public function everybody_hears_a_week_before(): void
    {
        $user = $this->staff();
        $this->holiday();

        $this->runOn('2026-12-18');

        Notification::assertSentTo($user, HolidayComing::class,
            fn ($n) => $n->when === HolidayComing::WEEK_AHEAD);
    }

    #[Test]
    public function and_two_days_before(): void
    {
        $user = $this->staff();
        $this->holiday();

        $this->runOn('2026-12-23');

        Notification::assertSentTo($user, HolidayComing::class,
            fn ($n) => $n->when === HolidayComing::TWO_DAYS);
    }

    #[Test]
    public function and_the_day_before(): void
    {
        $user = $this->staff();
        $this->holiday();

        $this->runOn('2026-12-24');

        Notification::assertSentTo($user, HolidayComing::class,
            fn ($n) => $n->when === HolidayComing::TOMORROW);
    }

    #[Test]
    public function nothing_goes_out_on_any_other_day(): void
    {
        // Exact days out, not a range — a range would send the same reminder
        // every day for a week.
        $this->staff();
        $this->holiday();

        $this->runOn('2026-12-20');

        Notification::assertNothingSent();
    }

    #[Test]
    public function a_day_off_says_so_plainly(): void
    {
        $user = $this->staff();
        $this->holiday();

        $this->runOn('2026-12-24');

        Notification::assertSentTo($user, HolidayComing::class, function ($n) use ($user) {
            return str_contains($n->toArray($user)['message'], 'No work that day, and it is paid');
        });
    }

    #[Test]
    public function a_special_working_day_says_to_come_in(): void
    {
        /*
         * The one that matters. A Special (Working) Day is a holiday in name
         * only; somebody who stays home is absent and loses a day's pay.
         */
        $user = $this->staff();
        $this->holiday([
            'name' => 'EDSA People Power Anniversary',
            'type' => Holiday::SPECIAL_WORKING,
            'worked_premium_percent' => 0,
        ]);

        $this->runOn('2026-12-24');

        Notification::assertSentTo($user, HolidayComing::class, function ($n) use ($user) {
            return str_contains($n->toArray($user)['message'], 'working day')
                && str_contains($n->toArray($user)['message'], 'clock in as normal');
        });
    }

    #[Test]
    public function the_text_says_which_it_is(): void
    {
        $user = $this->staff();
        $this->holiday();

        $this->runOn('2026-12-24');

        Notification::assertSentTo($user, HolidayComing::class, function ($n) use ($user) {
            if ($n->when !== HolidayComing::TOMORROW) {
                return true;
            }

            $sms = $n->toSms($user);

            // Carriers strip links, so the answer has to be in the words.
            return str_contains($sms, 'Christmas Day')
                && str_contains($sms, 'tomorrow')
                && str_contains($sms, 'No work');
        });
    }

    #[Test]
    public function the_text_for_a_working_day_is_unmistakable(): void
    {
        $user = $this->staff();
        $this->holiday(['type' => Holiday::SPECIAL_WORKING, 'worked_premium_percent' => 0]);

        $this->runOn('2026-12-24');

        Notification::assertSentTo($user, HolidayComing::class, function ($n) use ($user) {
            return $n->when !== HolidayComing::TOMORROW
                || str_contains($n->toSms($user), 'WORKING day');
        });
    }

    #[Test]
    public function only_the_day_before_texts(): void
    {
        $user = $this->staff();
        $this->holiday();

        AppSetting::updateOrCreate(
            ['key' => SmsGateway::HOLIDAY_REMINDER],
            ['value' => '1', 'type' => 'boolean', 'label' => 'Text the day before a holiday', 'group' => 'Text Messages'],
        );
        AppSetting::flushCache();

        $this->runOn('2026-12-18');
        Notification::assertSentTo($user, HolidayComing::class,
            fn ($n, $channels) => ! in_array(SmsChannel::class, $channels, true));

        $this->runOn('2026-12-24');
        Notification::assertSentTo($user, HolidayComing::class,
            fn ($n, $channels) => $n->when !== HolidayComing::TOMORROW || in_array(SmsChannel::class, $channels, true));
    }

    #[Test]
    public function no_text_while_the_setting_is_off(): void
    {
        $user = $this->staff();
        $this->holiday();

        AppSetting::updateOrCreate(
            ['key' => SmsGateway::HOLIDAY_REMINDER],
            ['value' => '0', 'type' => 'boolean', 'label' => 'Text the day before a holiday', 'group' => 'Text Messages'],
        );
        AppSetting::flushCache();

        $this->runOn('2026-12-24');

        Notification::assertSentTo($user, HolidayComing::class,
            fn ($n, $channels) => ! in_array(SmsChannel::class, $channels, true));
    }

    #[Test]
    public function somebody_who_has_left_is_not_told(): void
    {
        $user = User::factory()->create();
        Employee::factory()->create(['separation_date' => '2026-11-30'])
            ->forceFill(['user_id' => $user->id])->save();

        $this->holiday();
        $this->runOn('2026-12-24');

        Notification::assertNotSentTo($user, HolidayComing::class);
    }

    #[Test]
    public function two_holidays_on_one_day_are_both_sent(): void
    {
        // 1 and 2 November are both holidays; a day can carry more than one.
        $user = $this->staff();
        $this->holiday(['name' => 'All Saints Day', 'type' => Holiday::SPECIAL_NON_WORKING]);
        $this->holiday(['name' => 'Company Day', 'type' => Holiday::PAID_DAY_OFF, 'observance' => Holiday::COMPANY]);

        $this->runOn('2026-12-24');

        Notification::assertSentToTimes($user, HolidayComing::class, 2);
    }
}
