<?php

namespace Tests\Feature\Payroll;

use App\Models\Employee;
use App\Models\PayrollSetting;
use App\Models\User;
use App\Services\Payroll\FinalPayService;
use Database\Seeders\RoleSeeder;
use PHPUnit\Framework\Attributes\Test;
use Spatie\Permission\PermissionRegistrar;

/**
 * A leaver earns a thirteenth month only after serving long enough.
 *
 * Company policy from December 2026: four months. Somebody here six weeks is
 * settled for the days they worked and nothing more.
 *
 * Leavers only. An employee still here is paid theirs in December whatever
 * their tenure, and nothing in this file goes near that run.
 */
class FinalPayThirteenthMonthMinimumTest extends PayrollTestCase
{
    protected User $hr;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RoleSeeder::class);
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $this->hr = User::factory()->create();
        $this->hr->assignRole('Admin');
        $this->hr->givePermissionTo(['payroll.final_pay.manage', 'payroll.runs.manage', 'payroll.runs.finalize']);

        $this->setMinimum(4);
    }

    protected function setMinimum(float $months): void
    {
        PayrollSetting::updateOrCreate(
            ['key' => 'final_pay_thirteenth_month_min_months'],
            ['value' => (string) $months, 'label' => 'Minimum months', 'type' => 'decimal', 'group' => 'Final Pay'],
        );

        PayrollSetting::flushCache();
    }

    /** Somebody who started and left on given dates, with one month's pay behind them. */
    protected function leaver(string $hired, string $left): Employee
    {
        $employee = $this->makeEmployee(20000, 'day', [
            'hire_date' => $hired,
            'personal_email' => 'leaver@gmail.com',
        ]);

        $employee->update(['separation_date' => $left]);

        return $employee->fresh();
    }

    protected function service(): FinalPayService
    {
        return app(FinalPayService::class);
    }

    #[Test]
    public function six_weeks_earns_nothing(): void
    {
        $preview = $this->service()->preview($this->leaver('2026-09-15', '2026-10-30'));

        $this->assertSame(1, $preview['months_served']);
        $this->assertSame(0.0, $preview['thirteenth_month']);
    }

    #[Test]
    public function four_months_exactly_earns_it(): void
    {
        // The boundary is "four months up", so four qualifies. Writing this
        // down because off-by-one here is somebody's money.
        $preview = $this->service()->preview($this->leaver('2026-06-30', '2026-10-30'));

        $this->assertSame(4, $preview['months_served']);
        $this->assertGreaterThan(0, $preview['thirteenth_month']);
    }

    #[Test]
    public function a_day_under_four_months_does_not(): void
    {
        $preview = $this->service()->preview($this->leaver('2026-07-01', '2026-10-30'));

        $this->assertSame(3, $preview['months_served']);
        $this->assertSame(0.0, $preview['thirteenth_month']);
    }

    #[Test]
    public function a_long_server_is_unaffected(): void
    {
        $preview = $this->service()->preview($this->leaver('2024-01-05', '2026-10-30'));

        $this->assertGreaterThan(0, $preview['thirteenth_month']);
        $this->assertSame(round($preview['basic_earned'] / 12, 2), $preview['thirteenth_month']);
    }

    #[Test]
    public function the_minimum_is_a_setting_not_a_number_in_the_code(): void
    {
        $employee = $this->leaver('2026-09-15', '2026-10-30');

        $this->assertSame(0.0, $this->service()->preview($employee)['thirteenth_month']);

        // Policy changes; the code should not have to.
        $this->setMinimum(0);

        $this->assertGreaterThan(0, $this->service()->preview($employee->fresh())['thirteenth_month']);
    }

    #[Test]
    public function it_counts_the_employment_being_settled_not_the_hire_date(): void
    {
        /*
         * A rehire's hire date belongs to the stretch they are working now.
         * Hazel's read 10 November while her settlement covered September and
         * October — measuring from it would have said zero months served and
         * taken her thirteenth month away.
         */
        $employee = $this->leaver('2026-06-01', '2026-10-30');
        $employee->employmentPeriods()->update(['ended_on' => '2026-10-30', 'end_reason' => 'terminated']);
        $employee->fresh()->rehire('2026-11-10');

        // Re-read: the rehire cleared the separation date on its own instance,
        // and a stale model would see no change and save nothing.
        $employee->fresh()->forceFill([
            'separation_date' => '2026-10-30',
            'hire_date' => '2026-11-10',
        ])->save();

        $preview = $this->service()->preview($employee->fresh());

        // Measured over the period that ended, not from the hire date of the
        // one that followed — which would have read as minus ten days and
        // taken her thirteenth month away.
        $this->assertSame(4, $preview['months_served']);
    }

    #[Test]
    public function the_settlement_says_why_there_is_nothing_there(): void
    {
        $settlement = $this->service()->record($this->leaver('2026-09-15', '2026-10-30'), $this->hr);

        $this->assertSame(1, $settlement->months_served);
        $this->assertStringContainsString('Served 1 month(s)', $settlement->thirteenthMonthShortfallReason());
        $this->assertStringContainsString('4-month minimum', $settlement->thirteenthMonthShortfallReason());
    }

    #[Test]
    public function a_settlement_that_does_pay_one_explains_nothing(): void
    {
        $settlement = $this->service()->record($this->leaver('2024-01-05', '2026-10-30'), $this->hr);

        $this->assertNull($settlement->thirteenthMonthShortfallReason());
    }

    #[Test]
    public function the_days_they_worked_are_still_paid(): void
    {
        // Falling under the minimum costs them the thirteenth month, not the
        // work they did.
        $employee = $this->leaver('2026-09-15', '2026-10-30');
        $period = $this->period();
        $this->fillAttendance($employee, $period);

        $preview = $this->service()->preview($employee->fresh());

        $this->assertSame(0.0, $preview['thirteenth_month']);
        $this->assertGreaterThan(0, $preview['unpaid_salary']);
    }
}
