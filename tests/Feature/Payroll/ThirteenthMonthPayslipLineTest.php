<?php

namespace Tests\Feature\Payroll;

use App\Models\Employee;
use App\Models\PayrollRun;
use App\Models\Payslip;
use App\Models\ThirteenthMonthOpeningBalance;
use App\Services\Payroll\ThirteenthMonthService;
use Database\Seeders\RoleSeeder;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * A thirteenth month payslip says what it is paying for.
 *
 * The run used to write no payslip lines at all, so the slip showed an empty
 * Earnings panel above a Gross pay figure that came from nowhere — on screen,
 * in the PDF the employee downloads, and in the register. A payment with no
 * stated reason is the kind of thing people bring to HR in January.
 */
class ThirteenthMonthPayslipLineTest extends TestCase
{
    use RefreshDatabase;

    protected ThirteenthMonthService $service;

    protected Employee $employee;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RoleSeeder::class);

        $this->service = app(ThirteenthMonthService::class);

        $this->employee = Employee::factory()->create([
            'include_in_payroll' => true,
            'hire_date' => '2026-01-05',
            'basic_salary' => 24000,
            'separation_date' => null,
        ]);
    }

    protected function paidRun(string $payDate, float $basic): void
    {
        $run = PayrollRun::create([
            'run_type' => 'regular',
            'cutoff' => 'second',
            'period_start' => date('Y-m-d', strtotime($payDate . ' -20 days')),
            'period_end' => date('Y-m-d', strtotime($payDate . ' -5 days')),
            'pay_date' => $payDate,
            'status' => 'paid',
        ]);

        Payslip::create([
            'payroll_run_id' => $run->id,
            'employee_id' => $this->employee->id,
            'basic_salary' => 24000,
            'basic_earned' => $basic,
            'gross_pay' => $basic,
            'net_pay' => $basic,
        ]);
    }

    protected function lineOn(PayrollRun $run)
    {
        return $run->payslips()
            ->where('employee_id', $this->employee->id)
            ->first()
            ->lines()
            ->where('section', 'earning')
            ->first();
    }

    #[Test]
    public function the_payslip_carries_a_thirteenth_month_earnings_line(): void
    {
        $this->paidRun('2026-11-30', 120000);

        $line = $this->lineOn($this->service->generate(2026));

        $this->assertNotNull($line, 'The slip has no earnings line at all.');
        $this->assertSame('13th month pay 2026', $line->label);
        $this->assertSame(10000.0, (float) $line->amount);
    }

    #[Test]
    public function the_line_matches_what_the_payslip_pays(): void
    {
        $this->paidRun('2026-11-30', 120000);

        $run = $this->service->generate(2026);
        $payslip = $run->payslips()->where('employee_id', $this->employee->id)->first();

        // The Earnings panel sums its lines; a line that disagreed with
        // gross pay would make the slip contradict itself.
        $this->assertSame(
            (float) $payslip->gross_pay,
            (float) $payslip->lines()->where('section', 'earning')->sum('amount'),
        );
    }

    #[Test]
    public function the_line_carries_no_working_out(): void
    {
        $this->paidRun('2026-11-30', 120000);

        ThirteenthMonthOpeningBalance::create([
            'employee_id' => $this->employee->id,
            'for_year' => 2026,
            'basic_earned' => 60000,
        ]);

        $line = $this->lineOn($this->service->generate(2026));

        // The slip states the amount and the year. The base it came from is
        // HR's business and lives on the run, not on what the employee reads.
        $this->assertNull($line->detail);
    }

    #[Test]
    public function a_run_stopped_short_of_the_year_end_keeps_that_off_the_slip(): void
    {
        $this->paidRun('2026-11-30', 120000);
        $this->paidRun('2026-12-15', 12000);

        $run = $this->service->generate(2026, null, '2026-11-30');
        $line = $this->lineOn($run);

        $this->assertSame('13th month pay 2026', $line->label);
        $this->assertNull($line->detail);

        // Still recorded where HR can find it, so a partial run is never
        // mistaken for a full one.
        $payslip = $run->payslips()->where('employee_id', $this->employee->id)->first();

        $this->assertSame('2026-11-30', $payslip->employee_snapshot['counted_pay_dates_up_to']);
    }

    #[Test]
    public function rebuilding_the_run_does_not_stack_up_lines(): void
    {
        $this->paidRun('2026-11-30', 120000);

        $this->service->generate(2026);
        $run = $this->service->generate(2026);

        $payslip = $run->payslips()->where('employee_id', $this->employee->id)->first();

        $this->assertSame(1, $payslip->lines()->count());
        $this->assertSame(10000.0, (float) $payslip->lines()->sum('amount'));
    }

    #[Test]
    public function the_payslip_screen_shows_the_line(): void
    {
        $admin = User::factory()->create(['is_super_admin' => true]);
        $admin->assignRole('Admin');
        $this->actingAs($admin);

        $this->paidRun('2026-11-30', 120000);

        $run = $this->service->generate(2026);
        $payslip = $run->payslips()->where('employee_id', $this->employee->id)->first();

        // A line in the database that the page never renders would leave the
        // Earnings panel exactly as empty as it was before.
        Livewire::test('payroll.payslip', ['payslip' => $payslip])
            ->assertSee('13th month pay 2026')
            ->assertSee('₱10,000.00')
            ->assertDontSee('One twelfth of');
    }

    #[Test]
    public function rebuilding_after_a_cutoff_change_rewrites_the_line(): void
    {
        $this->paidRun('2026-11-30', 120000);
        $this->paidRun('2026-12-15', 12000);

        $this->service->generate(2026, null, '2026-11-30');
        $line = $this->lineOn($this->service->generate(2026));

        // A stale amount on the slip would be worse than none: it would sit
        // beside a gross pay the run has since moved.
        $this->assertSame(11000.0, (float) $line->amount);
        $this->assertSame('13th month pay 2026', $line->label);
    }
}
