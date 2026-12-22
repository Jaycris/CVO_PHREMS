<?php

namespace Tests\Feature\Payroll;

use App\Models\Employee;
use App\Models\FinalPay;
use App\Models\PayrollRun;
use App\Models\Payslip;
use App\Models\PayrollSetting;
use App\Services\Payroll\FinalPayService;
use App\Services\Payroll\ThirteenthMonthService;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Leaving after the thirteenth month has been paid.
 *
 * A settlement counts the whole year, on the reasoning that December will be
 * gone by the time anybody leaves. Somebody who leaves *after* the December
 * run has that year counted a second time, and was paid for most of it twice
 * — once in December and once on their way out.
 *
 * Taking it off is only half the job. A settlement showing nothing against
 * the thirteenth month has to say which of the two reasons it is, or the
 * statement tells a leaver they were too new to earn one when in fact they
 * already have it.
 */
class FinalPayAfterThirteenthMonthTest extends TestCase
{
    use RefreshDatabase;

    protected FinalPayService $finalPay;

    protected ThirteenthMonthService $thirteenth;

    protected Employee $employee;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo('2026-12-22 09:00:00');

        $this->seed(RoleSeeder::class);

        $this->finalPay = app(FinalPayService::class);
        $this->thirteenth = app(ThirteenthMonthService::class);

        $this->employee = Employee::factory()->create([
            'include_in_payroll' => true,
            'hire_date' => '2026-01-05',
            'basic_salary' => 24000,
            'separation_date' => null,
        ]);
    }

    protected function paidRun(string $payDate, float $basic, ?Employee $for = null): void
    {
        $start = date('Y-m-d', strtotime($payDate . ' -20 days'));
        $end = date('Y-m-d', strtotime($payDate . ' -5 days'));

        $run = PayrollRun::where('run_type', 'regular')
            ->whereDate('period_start', $start)
            ->whereDate('period_end', $end)
            ->first()
            ?? PayrollRun::create([
                'run_type' => 'regular',
                'cutoff' => 'second',
                'period_start' => $start,
                'period_end' => $end,
                'pay_date' => $payDate,
                'status' => 'paid',
            ]);

        Payslip::create([
            'payroll_run_id' => $run->id,
            'employee_id' => ($for ?? $this->employee)->id,
            'basic_salary' => 24000,
            'basic_earned' => $basic,
            'gross_pay' => $basic,
            'net_pay' => $basic,
        ]);
    }

    protected function setMinimum(float $months): void
    {
        PayrollSetting::updateOrCreate(
            ['key' => 'final_pay_thirteenth_month_min_months'],
            ['value' => (string) $months, 'label' => 'Minimum months', 'type' => 'decimal', 'group' => 'Final Pay'],
        );

        PayrollSetting::flushCache();
    }

    /**
     * The December run goes out, then the employee leaves.
     *
     * Separation lands on the last day the paid run covered, so there are no
     * unpaid days. Those would be added to the base — correctly, they are
     * basic pay nothing else will ever record — but they would also bury the
     * arithmetic these tests are about.
     */
    protected function paidInDecemberThenLeft(string $separationDate = '2026-11-25'): void
    {
        $this->paidRun('2026-11-30', 120000);

        $this->thirteenth->generate(2026, null, '2026-11-30')->update(['status' => 'paid']);

        $this->employee->update(['separation_date' => $separationDate]);
        $this->employee->refresh();
    }

    #[Test]
    public function a_leaver_is_not_paid_the_same_year_twice(): void
    {
        $this->paidInDecemberThenLeft();

        $figures = $this->finalPay->preview($this->employee);

        // Entitlement is 120000 / 12 = 10000, and the December run paid
        // exactly that. Nothing further is owed.
        $this->assertSame(10000.0, $figures['thirteenth_month_already_paid']);
        $this->assertSame(0.0, $figures['thirteenth_month']);
    }

    #[Test]
    public function only_the_balance_is_settled_when_december_fell_short(): void
    {
        $this->paidInDecemberThenLeft();

        // A December payroll settled after the run went out.
        $this->paidRun('2026-12-15', 12000);

        $figures = $this->finalPay->preview($this->employee);

        // (120000 + 12000) / 12 = 11000, less the 10000 already handed over.
        $this->assertSame(10000.0, $figures['thirteenth_month_already_paid']);
        $this->assertSame(1000.0, $figures['thirteenth_month']);
    }

    #[Test]
    public function a_leaver_untouched_by_a_december_run_is_unaffected(): void
    {
        $this->paidRun('2026-06-30', 60000);

        $this->employee->update(['separation_date' => '2026-06-25']);

        $figures = $this->finalPay->preview($this->employee->fresh());

        $this->assertSame(0.0, $figures['thirteenth_month_already_paid']);
        $this->assertSame(5000.0, $figures['thirteenth_month']);
    }

    /**
     * Somebody too new to earn a leaver's thirteenth month.
     *
     * Hired short rather than edited short: the observer opens an employment
     * period at the hire date when the record is created, and monthsServed
     * reads that period in preference to the column, so moving hire_date
     * afterwards changes nothing.
     */
    protected function newcomer(): Employee
    {
        return Employee::factory()->create([
            'include_in_payroll' => true,
            'hire_date' => '2026-11-01',
            'basic_salary' => 24000,
            'separation_date' => null,
        ]);
    }

    #[Test]
    public function nobody_is_billed_for_having_been_paid(): void
    {
        $this->setMinimum(4);

        $newcomer = $this->newcomer();
        $this->paidRun('2026-11-30', 24000, $newcomer);

        // December pays everybody still here, whatever their tenure.
        $this->thirteenth->generate(2026, null, '2026-11-30')->update(['status' => 'paid']);

        $newcomer->update(['separation_date' => '2026-11-25']);

        $figures = $this->finalPay->preview($newcomer->fresh());

        // Short service forces the entitlement to zero, but ₱2,000 was paid
        // in December all the same. A settlement cannot bill somebody, so
        // this lands on zero rather than going negative.
        $this->assertSame(2000.0, $figures['thirteenth_month_already_paid']);
        $this->assertSame(0.0, $figures['thirteenth_month']);
        $this->assertGreaterThanOrEqual(0, $figures['net_amount']);
    }

    #[Test]
    public function the_figure_is_written_down_when_the_settlement_is_opened(): void
    {
        $this->paidInDecemberThenLeft();

        $final = $this->finalPay->record($this->employee);

        // Recorded, not merely subtracted — the statement needs it to
        // explain itself months later.
        $this->assertSame(10000.0, (float) $final->thirteenth_month_already_paid);
        $this->assertSame(0.0, (float) $final->thirteenth_month);
    }

    #[Test]
    public function recalculating_keeps_the_figure_current(): void
    {
        $this->paidInDecemberThenLeft();

        $final = $this->finalPay->record($this->employee);

        $this->paidRun('2026-12-15', 12000);

        $final = $this->finalPay->recalculate($final->fresh());

        $this->assertSame(10000.0, (float) $final->thirteenth_month_already_paid);
        $this->assertSame(1000.0, (float) $final->thirteenth_month);
    }

    #[Test]
    public function the_statement_says_they_were_already_paid(): void
    {
        $this->paidInDecemberThenLeft();

        $final = $this->finalPay->record($this->employee);

        $this->assertSame(
            '₱10,000.00 was already paid in the 2026 13th month run.',
            $final->thirteenthMonthShortfallReason(),
        );
    }

    #[Test]
    public function short_service_is_still_explained_as_short_service(): void
    {
        $this->setMinimum(4);

        $newcomer = $this->newcomer();
        $this->paidRun('2026-11-30', 20000, $newcomer);

        $newcomer->update(['separation_date' => '2026-11-25']);

        $final = $this->finalPay->record($newcomer->fresh());

        // Nothing was paid in a December run, so the old reason must still
        // be the one given.
        $this->assertSame(0.0, (float) $final->thirteenth_month_already_paid);
        $this->assertStringContainsString('under the 4-month minimum', $final->thirteenthMonthShortfallReason());
    }

    #[Test]
    public function a_cancelled_december_run_takes_nothing_off(): void
    {
        $this->paidRun('2026-11-30', 120000);

        $this->thirteenth->generate(2026, null, '2026-11-30')->update(['status' => 'cancelled']);

        $this->employee->update(['separation_date' => '2026-11-25']);

        $figures = $this->finalPay->preview($this->employee->fresh());

        // Cancelled paid nobody, so the whole year is still owed.
        $this->assertSame(0.0, $figures['thirteenth_month_already_paid']);
        $this->assertSame(10000.0, $figures['thirteenth_month']);
    }

    #[Test]
    public function the_adjustment_run_counts_as_having_paid_them_too(): void
    {
        $this->paidRun('2026-11-30', 120000);
        $this->thirteenth->generate(2026, null, '2026-11-30')->update(['status' => 'paid']);
        $this->paidRun('2026-12-15', 12000);

        // Settled by the adjustment while still employed, and only then do
        // they leave — the adjustment excludes leavers, so the order matters.
        $this->thirteenth->generateTopUp(2026)->update(['status' => 'paid']);

        $this->employee->update(['separation_date' => '2026-12-10']);

        $figures = $this->finalPay->preview($this->employee->fresh());

        $this->assertSame(11000.0, $figures['thirteenth_month_already_paid']);
        $this->assertSame(0.0, $figures['thirteenth_month']);
    }

    #[Test]
    public function the_settled_leaver_drops_out_of_the_adjustment(): void
    {
        $this->paidInDecemberThenLeft();
        $this->paidRun('2026-12-15', 12000);

        $this->finalPay->record($this->employee);

        // Their balance belongs in their settlement, not in a run for
        // people who are still here. Paying both would pay it twice.
        $this->assertTrue(
            $this->thirteenth->topUpPreview(2026)
                ->where('employee.id', $this->employee->id)
                ->isEmpty(),
        );
    }
}
