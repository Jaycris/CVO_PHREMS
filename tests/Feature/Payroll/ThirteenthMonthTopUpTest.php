<?php

namespace Tests\Feature\Payroll;

use App\Models\Employee;
use App\Models\PayrollRun;
use App\Models\Payslip;
use App\Models\ThirteenthMonthOpeningBalance;
use App\Models\User;
use App\Services\Payroll\ThirteenthMonthService;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Settling the rest of a year's thirteenth month.
 *
 * The December run must be paid by the 24th, but the last payroll of the
 * year only pays on the 30th, so the run is worked out on an incomplete base
 * and part of the year falls due afterwards. That run is paid and locked by
 * then, and the unique key on run type and period forbids a second run over
 * the same dates, so the balance had nowhere to go.
 *
 * The adjustment is worked out as the full year's entitlement less whatever
 * has already been handed over — never by counting December on its own —
 * because that is the only form that cannot pay the same month twice.
 */
class ThirteenthMonthTopUpTest extends TestCase
{
    use RefreshDatabase;

    protected ThirteenthMonthService $service;

    protected Employee $employee;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo('2026-12-22 09:00:00');

        $this->seed(RoleSeeder::class);

        $this->service = app(ThirteenthMonthService::class);

        $this->employee = Employee::factory()->create([
            'include_in_payroll' => true,
            'hire_date' => '2026-01-05',
            'basic_salary' => 24000,
            'separation_date' => null,
        ]);
    }

    /**
     * A settled regular payroll. Called twice for one pay date it adds a
     * second payslip to the same run, because a second run over the same
     * period is what the unique key exists to forbid.
     */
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

    /** The real situation: a November-cutoff run, paid, then December lands. */
    protected function decemberRunPaidEarly(): PayrollRun
    {
        $this->paidRun('2026-11-30', 120000);

        $run = $this->service->generate(2026, null, '2026-11-30');
        $run->update(['status' => 'paid']);

        $this->paidRun('2026-12-15', 12000);

        return $run->fresh();
    }

    #[Test]
    public function nothing_is_owed_while_the_run_covers_the_whole_year(): void
    {
        $this->paidRun('2026-11-30', 120000);

        $this->service->generate(2026);

        $this->assertTrue($this->service->topUpPreview(2026)->isEmpty());
    }

    #[Test]
    public function the_december_payroll_left_out_is_what_is_owed(): void
    {
        $this->decemberRunPaidEarly();

        $row = $this->service->topUpPreview(2026)->sole();

        $this->assertSame(11000.0, $row['entitlement']);
        $this->assertSame(10000.0, $row['paid']);
        $this->assertSame(1000.0, $row['amount']);
    }

    #[Test]
    public function the_adjustment_run_pays_only_the_difference(): void
    {
        $this->decemberRunPaidEarly();

        $run = $this->service->generateTopUp(2026);

        $this->assertSame(1000.0, (float) $run->total_net);
        $this->assertSame('2026-12-01', $run->period_start->toDateString());
    }

    #[Test]
    public function the_adjustment_sits_beside_the_locked_run_rather_than_replacing_it(): void
    {
        $paid = $this->decemberRunPaidEarly();

        $this->service->generateTopUp(2026);

        // The December run is paid; nothing may touch it.
        $this->assertSame('paid', $paid->fresh()->status);
        $this->assertSame(10000.0, (float) $paid->fresh()->total_net);
        $this->assertSame(2, $this->service->runsFor(2026)->count());
    }

    #[Test]
    public function the_adjustment_slip_says_it_is_an_adjustment(): void
    {
        $this->decemberRunPaidEarly();

        $line = $this->service->generateTopUp(2026)
            ->payslips()->sole()
            ->lines()->where('section', 'earning')->sole();

        $this->assertSame('13th month pay 2026 — adjustment', $line->label);
        $this->assertSame(1000.0, (float) $line->amount);
    }

    #[Test]
    public function rebuilding_the_adjustment_does_not_shrink_it_to_nothing(): void
    {
        $this->decemberRunPaidEarly();

        $this->service->generateTopUp(2026);

        // The trap: counting its own payslips as "already paid" would leave
        // the second build owing zero and wipe the employee off the run.
        $run = $this->service->generateTopUp(2026);

        $this->assertSame(1000.0, (float) $run->total_net);
        $this->assertSame(1, $run->payslips()->count());
    }

    #[Test]
    public function a_later_december_payroll_increases_what_is_owed(): void
    {
        $this->decemberRunPaidEarly();

        $this->service->generateTopUp(2026);

        // The 30 December run lands after the adjustment was first worked out.
        $this->paidRun('2026-12-30', 12000);

        $run = $this->service->generateTopUp(2026);

        $this->assertSame(2000.0, (float) $run->total_net);
    }

    #[Test]
    public function it_refuses_when_there_is_nothing_left_to_pay(): void
    {
        $this->paidRun('2026-11-30', 120000);
        $this->service->generate(2026)->update(['status' => 'paid']);

        $this->expectExceptionMessage('Nothing further is owed');

        $this->service->generateTopUp(2026);
    }

    #[Test]
    public function somebody_the_first_run_missed_is_paid_in_full(): void
    {
        $this->decemberRunPaidEarly();

        // Hired in December, so no payslip existed when the run was built.
        $latecomer = Employee::factory()->create([
            'include_in_payroll' => true,
            'hire_date' => '2026-12-01',
            'basic_salary' => 24000,
            'separation_date' => null,
        ]);

        $this->paidRun('2026-12-15', 6000, $latecomer);

        $row = $this->service->topUpPreview(2026)
            ->firstWhere('employee.id', $latecomer->id);

        // Nothing paid yet, so the whole entitlement is owed.
        $this->assertSame(0.0, $row['paid']);
        $this->assertSame(500.0, $row['amount']);
    }

    #[Test]
    public function a_corrected_opening_balance_is_caught_by_the_adjustment(): void
    {
        $this->decemberRunPaidEarly();

        // HR finds the pre-go-live figure was understated.
        ThirteenthMonthOpeningBalance::create([
            'employee_id' => $this->employee->id,
            'for_year' => 2026,
            'basic_earned' => 24000,
        ]);

        $row = $this->service->topUpPreview(2026)->sole();

        // Entitlement is now (120000 + 12000 + 24000) / 12 = 13000.
        $this->assertSame(13000.0, $row['entitlement']);
        $this->assertSame(3000.0, $row['amount']);
    }

    #[Test]
    public function a_cancelled_run_never_counts_as_having_paid_anybody(): void
    {
        $this->paidRun('2026-11-30', 120000);

        $this->service->generate(2026, null, '2026-11-30')
            ->update(['status' => 'cancelled']);

        $this->paidRun('2026-12-15', 12000);

        // Cancelled means nobody was paid, so the whole year is still owed.
        $this->assertSame(0.0, $this->service->alreadyPaidFor($this->employee, 2026));
    }

    #[Test]
    public function nobody_is_asked_to_give_money_back(): void
    {
        $this->paidRun('2026-11-30', 120000);

        $this->service->generate(2026)->update(['status' => 'paid']);

        // The base shrinks — a December payslip is voided after the run paid.
        Payslip::where('employee_id', $this->employee->id)
            ->whereHas('payrollRun', fn ($q) => $q->where('run_type', 'regular'))
            ->update(['basic_earned' => 60000]);

        // A negative line would claw money back through a payslip, which is
        // not what this run is for. It simply finds nothing owed.
        $this->assertTrue($this->service->topUpPreview(2026)->isEmpty());
    }

    #[Test]
    public function the_page_offers_the_adjustment_and_builds_it(): void
    {
        $admin = User::factory()->create(['is_super_admin' => true]);
        $admin->assignRole('Admin');
        $this->actingAs($admin);

        $this->decemberRunPaidEarly();

        Livewire::test('payroll.thirteenth-month')
            ->assertSee('Still owed for 2026')
            ->call('generateTopUp')
            ->assertHasNoErrors();

        $run = PayrollRun::where('run_type', 'thirteenth_month')
            ->whereDate('period_start', '2026-12-01')
            ->sole();

        $this->assertSame(1000.0, (float) $run->total_net);
    }

    #[Test]
    public function the_page_stays_quiet_when_nothing_is_owed(): void
    {
        $admin = User::factory()->create(['is_super_admin' => true]);
        $admin->assignRole('Admin');
        $this->actingAs($admin);

        $this->paidRun('2026-11-30', 120000);
        $this->service->generate(2026);

        Livewire::test('payroll.thirteenth-month')
            ->assertDontSee('Still owed for 2026');
    }
}
