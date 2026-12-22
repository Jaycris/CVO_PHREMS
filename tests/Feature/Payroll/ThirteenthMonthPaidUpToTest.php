<?php

namespace Tests\Feature\Payroll;

use App\Models\Employee;
use App\Models\PayrollRun;
use App\Models\Payslip;
use App\Models\ThirteenthMonthOpeningBalance;
use App\Services\Payroll\ThirteenthMonthService;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Stopping the count at a pay date.
 *
 * The thirteenth month is legally due on 24 December, but the company's
 * second December cutoff runs 11–25 December and only pays on the 30th. The
 * year's last payroll therefore cannot be settled before the money is owed,
 * and a run worked out on the 22nd keeps moving as December payrolls land.
 *
 * Pulling the count back to 30 November settles the run on what is actually
 * final. The December portion is then still owed and paid separately, which
 * is the whole reason the run must record where it stopped.
 */
class ThirteenthMonthPaidUpToTest extends TestCase
{
    use RefreshDatabase;

    protected ThirteenthMonthService $service;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RoleSeeder::class);

        $this->service = app(ThirteenthMonthService::class);
    }

    protected function employee(): Employee
    {
        return Employee::factory()->create([
            'include_in_payroll' => true,
            'hire_date' => '2026-01-05',
            'basic_salary' => 24000,
            'separation_date' => null,
        ]);
    }

    /** A settled regular run paying one employee some basic pay. */
    protected function paidRun(Employee $employee, string $payDate, float $basic, string $status = 'paid'): PayrollRun
    {
        $run = PayrollRun::create([
            'run_type' => 'regular',
            'cutoff' => 'second',
            'period_start' => date('Y-m-d', strtotime($payDate . ' -20 days')),
            'period_end' => date('Y-m-d', strtotime($payDate . ' -5 days')),
            'pay_date' => $payDate,
            'status' => $status,
        ]);

        Payslip::create([
            'payroll_run_id' => $run->id,
            'employee_id' => $employee->id,
            'basic_salary' => $employee->basic_salary,
            'basic_earned' => $basic,
            'gross_pay' => $basic,
            'net_pay' => $basic,
        ]);

        return $run;
    }

    #[Test]
    public function the_whole_year_is_counted_by_default(): void
    {
        $employee = $this->employee();

        $this->paidRun($employee, '2026-11-30', 12000);
        $this->paidRun($employee, '2026-12-15', 12000);

        $this->assertSame(24000.0, $this->service->basicEarnedFor($employee, 2026)['system']);
        $this->assertSame(2000.0, $this->service->amountFor($employee, 2026));
    }

    #[Test]
    public function a_cutoff_leaves_out_anything_paid_after_it(): void
    {
        $employee = $this->employee();

        $this->paidRun($employee, '2026-11-30', 12000);
        $this->paidRun($employee, '2026-12-15', 12000);

        $earned = $this->service->basicEarnedFor($employee, 2026, '2026-11-30');

        $this->assertSame(12000.0, $earned['system']);
        $this->assertSame(1000.0, $this->service->amountFor($employee, 2026, '2026-11-30'));
    }

    #[Test]
    public function a_payroll_paid_on_the_cutoff_date_itself_still_counts(): void
    {
        $employee = $this->employee();

        $this->paidRun($employee, '2026-11-30', 12000);

        // The boundary is inclusive: November's own pay day is November's money.
        $this->assertSame(12000.0, $this->service->basicEarnedFor($employee, 2026, '2026-11-30')['system']);
    }

    #[Test]
    public function the_cutoff_does_not_touch_what_hr_typed_in_by_hand(): void
    {
        $employee = $this->employee();

        $this->paidRun($employee, '2026-12-15', 12000);

        ThirteenthMonthOpeningBalance::create([
            'employee_id' => $employee->id,
            'for_year' => 2026,
            'basic_earned' => 60000,
        ]);

        $earned = $this->service->basicEarnedFor($employee, 2026, '2026-11-30');

        // The December payslip is out, but the pre-go-live figure is not a
        // payslip and has no pay date to be excluded by.
        $this->assertSame(0.0, $earned['system']);
        $this->assertSame(60000.0, $earned['opening']);
        $this->assertSame(60000.0, $earned['total']);
    }

    #[Test]
    public function the_preview_honours_the_cutoff(): void
    {
        $employee = $this->employee();

        $this->paidRun($employee, '2026-11-30', 12000);
        $this->paidRun($employee, '2026-12-15', 12000);

        $row = $this->service->preview(2026, '2026-11-30')->firstWhere('employee.id', $employee->id);

        $this->assertSame(12000.0, $row['system']);
        $this->assertSame(1000.0, $row['amount']);
    }

    #[Test]
    public function the_run_is_built_from_the_cutoff(): void
    {
        $employee = $this->employee();

        $this->paidRun($employee, '2026-11-30', 12000);
        $this->paidRun($employee, '2026-12-15', 12000);

        $run = $this->service->generate(2026, null, '2026-11-30');

        $this->assertSame(1000.0, (float) $run->total_net);

        $payslip = $run->payslips()->where('employee_id', $employee->id)->first();

        $this->assertSame(1000.0, (float) $payslip->thirteenth_month_pay);
        $this->assertSame(12000.0, (float) $payslip->employee_snapshot['basic_earned_for_year']);
    }

    #[Test]
    public function the_run_records_where_the_count_stopped(): void
    {
        $employee = $this->employee();

        $this->paidRun($employee, '2026-11-30', 12000);

        $run = $this->service->generate(2026, null, '2026-11-30');

        $payslip = $run->payslips()->where('employee_id', $employee->id)->first();

        // Without this nobody can later tell a partial run from a full one,
        // and so nobody can tell what is still owed.
        $this->assertSame('2026-11-30', $payslip->employee_snapshot['counted_pay_dates_up_to']);

        $this->assertStringContainsString(
            'Nov 30, 2026',
            $run->logs()->where('action', 'computed')->latest('id')->first()->note,
        );
    }

    #[Test]
    public function a_full_year_run_says_nothing_about_a_cutoff(): void
    {
        $employee = $this->employee();

        $this->paidRun($employee, '2026-12-15', 12000);

        $run = $this->service->generate(2026);

        // The note is for the exception, not the ordinary case.
        $this->assertStringNotContainsString(
            'counting pay dates up to',
            $run->logs()->where('action', 'computed')->latest('id')->first()->note,
        );
    }

    #[Test]
    public function rebuilding_without_a_cutoff_picks_the_december_payroll_back_up(): void
    {
        $employee = $this->employee();

        $this->paidRun($employee, '2026-11-30', 12000);
        $this->paidRun($employee, '2026-12-15', 12000);

        $this->service->generate(2026, null, '2026-11-30');

        // Same run, rebuilt once December is to be included. The figure must
        // move to the full year rather than add to what was already there.
        $run = $this->service->generate(2026);

        $this->assertSame(2000.0, (float) $run->total_net);
        $this->assertSame(1, $run->payslips()->count());
    }

    #[Test]
    public function an_unfinalized_december_payroll_is_out_either_way(): void
    {
        $employee = $this->employee();

        $this->paidRun($employee, '2026-11-30', 12000);
        $this->paidRun($employee, '2026-12-15', 12000, 'computed');

        // A cutoff narrows what counts; it never widens it past the existing
        // rule that only settled runs may be paid off.
        $this->assertSame(12000.0, $this->service->basicEarnedFor($employee, 2026)['system']);
    }

    #[Test]
    public function last_years_payroll_never_counts_whatever_the_cutoff(): void
    {
        $employee = $this->employee();

        $this->paidRun($employee, '2025-12-15', 99000);
        $this->paidRun($employee, '2026-11-30', 12000);

        // A cutoff inside 2026 must not reach back past the year boundary.
        $this->assertSame(12000.0, $this->service->basicEarnedFor($employee, 2026, '2026-11-30')['system']);
    }

    #[Test]
    public function the_default_cutoff_is_the_end_of_the_year(): void
    {
        $this->assertSame('2026-12-31', $this->service->defaultPaidUpTo(2026));
    }
}
