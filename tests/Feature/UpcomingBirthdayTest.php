<?php

namespace Tests\Feature;

use App\Models\AppSetting;
use App\Models\Employee;
use App\Models\Position;
use App\Models\User;
use App\Notifications\Channels\SmsChannel;
use App\Notifications\UpcomingBirthday;
use App\Services\Sms\SmsGateway;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Telling the people who would want to mark it that a birthday is coming.
 *
 * Twice: a week out, which is enough time to arrange something, and the day
 * before, which is what stops it being remembered the morning after. Only the
 * second texts, because a week's notice does not need to interrupt anybody
 * and every text costs a credit a head.
 */
class UpcomingBirthdayTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RoleSeeder::class);
        Notification::fake();
    }

    /** Somebody who watches birthdays by permission — HR, the CEO, the COO. */
    protected function watcher(string $title = 'Human Resources'): User
    {
        $position = Position::factory()->create(['title' => $title]);
        $position->givePermissionTo('employees.birthdays.notify');

        $employee = Employee::factory()->create(['position_id' => $position->id, 'birthdate' => '1990-03-02']);
        $user = User::factory()->create();
        $employee->forceFill(['user_id' => $user->id])->save();
        $user->assignRole('Admin');

        return $user->fresh();
    }

    protected function celebrant(string $birthdate = '1998-06-15'): Employee
    {
        return Employee::factory()->create([
            'first_name' => 'Ric',
            'last_name' => 'Moreno',
            'birthdate' => $birthdate,
        ]);
    }

    protected function runOn(string $today): void
    {
        $this->artisan('employees:notify-birthdays', ['--on' => $today])->assertSuccessful();
    }

    #[Test]
    public function hr_hears_a_week_before(): void
    {
        $hr = $this->watcher();
        $this->celebrant('1998-06-15');

        $this->runOn('2026-06-08');

        Notification::assertSentTo($hr, UpcomingBirthday::class, function ($notification) {
            return $notification->when === UpcomingBirthday::WEEK_AHEAD;
        });
    }

    #[Test]
    public function and_again_the_day_before(): void
    {
        $hr = $this->watcher();
        $this->celebrant('1998-06-15');

        $this->runOn('2026-06-14');

        Notification::assertSentTo($hr, UpcomingBirthday::class, function ($notification) {
            return $notification->when === UpcomingBirthday::TOMORROW;
        });
    }

    #[Test]
    public function nothing_goes_out_on_any_other_day(): void
    {
        // An exact number of days out, not a range. A span would send the
        // same reminder four days running.
        $this->watcher();
        $this->celebrant('1998-06-15');

        $this->runOn('2026-06-10');

        Notification::assertNothingSent();
    }

    #[Test]
    public function the_year_they_were_born_does_not_have_to_match(): void
    {
        $hr = $this->watcher();
        $this->celebrant('1972-06-15');

        $this->runOn('2026-06-14');

        Notification::assertSentTo($hr, UpcomingBirthday::class);
    }

    #[Test]
    public function their_manager_is_told_as_well(): void
    {
        // From Reports To, not a permission. The person who should mark a
        // birthday is the one who works with them.
        $managerUser = User::factory()->create();
        $manager = Employee::factory()->create(['birthdate' => '1985-01-01']);
        $manager->forceFill(['user_id' => $managerUser->id])->save();

        $employee = $this->celebrant();
        $employee->update(['reports_to_id' => $manager->id]);

        $this->runOn('2026-06-14');

        Notification::assertSentTo($managerUser, UpcomingBirthday::class);
    }

    #[Test]
    public function somebody_who_is_both_hears_once(): void
    {
        $hr = $this->watcher();

        $employee = $this->celebrant();
        $employee->update(['reports_to_id' => $hr->employee->id]);

        $this->runOn('2026-06-14');

        Notification::assertSentToTimes($hr, UpcomingBirthday::class, 1);
    }

    #[Test]
    public function the_birthday_person_is_not_told_about_their_own(): void
    {
        $this->watcher();

        $employee = $this->celebrant();
        $own = User::factory()->create();
        $employee->forceFill(['user_id' => $own->id])->save();

        $this->runOn('2026-06-14');

        Notification::assertNotSentTo($own, UpcomingBirthday::class);
    }

    #[Test]
    public function somebody_who_has_left_is_left_out(): void
    {
        $this->watcher();
        $this->celebrant()->update(['separation_date' => '2026-05-30']);

        $this->runOn('2026-06-14');

        Notification::assertNothingSent();
    }

    #[Test]
    public function an_employee_with_no_birthdate_is_skipped(): void
    {
        $this->watcher();
        Employee::factory()->create(['birthdate' => null]);

        $this->runOn('2026-06-14');

        Notification::assertNothingSent();
    }

    #[Test]
    public function only_the_day_before_texts_and_only_when_it_is_switched_on(): void
    {
        $hr = $this->watcher();
        $this->celebrant();

        AppSetting::updateOrCreate(['key' => SmsGateway::BIRTHDAY_REMINDER], ['value' => '1', 'type' => 'boolean', 'label' => 'Text the day before a birthday', 'group' => 'Text Messages']);
        AppSetting::flushCache();

        $this->runOn('2026-06-08');
        Notification::assertSentTo($hr, UpcomingBirthday::class, fn ($n, $channels) => ! in_array(SmsChannel::class, $channels, true));

        $this->runOn('2026-06-14');
        Notification::assertSentTo($hr, UpcomingBirthday::class, fn ($n, $channels) => $n->when !== UpcomingBirthday::TOMORROW
            || in_array(SmsChannel::class, $channels, true));
    }

    #[Test]
    public function no_text_goes_out_while_the_setting_is_off(): void
    {
        $hr = $this->watcher();
        $this->celebrant();

        AppSetting::updateOrCreate(['key' => SmsGateway::BIRTHDAY_REMINDER], ['value' => '0', 'type' => 'boolean', 'label' => 'Text the day before a birthday', 'group' => 'Text Messages']);
        AppSetting::flushCache();

        $this->runOn('2026-06-14');

        Notification::assertSentTo($hr, UpcomingBirthday::class, fn ($n, $channels) => ! in_array(SmsChannel::class, $channels, true));
    }

    #[Test]
    public function the_text_says_whose_birthday_and_when(): void
    {
        $hr = $this->watcher();
        $this->celebrant('1998-06-15');

        $this->runOn('2026-06-14');

        Notification::assertSentTo($hr, UpcomingBirthday::class, function ($notification) use ($hr) {
            $sms = $notification->toSms($hr);

            // Carriers strip links, so everything that matters is in the words.
            return str_contains($sms, 'Ric Moreno')
                && str_contains($sms, 'tomorrow')
                && str_contains($sms, 'Jun 15')
                && str_contains($sms, 'turning 28');
        });
    }

    #[Test]
    public function the_bell_message_names_them_and_the_date(): void
    {
        $hr = $this->watcher();
        $this->celebrant('1998-06-15');

        $this->runOn('2026-06-08');

        Notification::assertSentTo($hr, UpcomingBirthday::class, function ($notification) use ($hr) {
            return str_contains($notification->toArray($hr)['message'], "Ric Moreno's birthday is on June 15");
        });
    }
}
