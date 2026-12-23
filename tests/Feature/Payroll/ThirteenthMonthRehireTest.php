<?php

namespace Tests\Feature\Payroll;

use App\Models\Employee;
use App\Models\FinalPay;
use App\Models\PayrollRun;
use App\Models\Payslip;
use App\Models\User;
use App\Services\Payroll\ThirteenthMonthService;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Somebody who left and came back.
 *
 * Hazel is the case that found this, on 23 December 2026. She was settled on
 * 30 October for September and October, rehired on 10 November, and her
 * separation date cleared — so by December she was an ordinary employee again
 * with a settlement still on file.
 *
 * The run dropped anybody holding a settlement, on the reasoning that a
 * settlement means a leaver. A rehire breaks that: November and December
 * earned her no thirteenth month anywhere. Not in the settlement, worked out
 * in October and frozen since. Not in the run, which had never heard of her.
 * She was ₱1,742.42 short for the year and no screen in the system said so.
 *
 * So the settlement stops being a reason to skip somebody and becomes a
 * deduction instead — with two things that have to be right about it.
 *
 * The days worked after her last cutoff live only in the settlement; no
 * payslip was ever written for them. They have to be added to the year before
 * it divides, or the deduction takes off pay that was never counted.
 *
 * And only a released settlement is deducted at all. Hers was marked cleared
 * on 30 October and was still unreleased on 23 December — the money had not
 * moved. Deducting it would have docked her ₱3,712.12 of December pay against
 * a payment she has never received.
 */
class ThirteenthMonthRehireTest extends TestCase
{
    use RefreshDatabase;

    protected ThirteenthMonthService $service;

    protected Employee $employee;

    protected User $user;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RoleSeeder::class);

        $this->service = app(ThirteenthMonthService::class);

        $this->user = User::factory()->create();
        $this->user->assignRole('Employee');

        $this->employee = Employee::factory()->create([
            'user_id' => $this->user->id,
            'include_in_payroll' => true,
            'hire_date' => '2026-11-10',
            'basic_salary' => 20000,
            // Cleared when she was taken back on. This is what makes her an
            // employee again rather than a leaver.
            'separation_date' => null,
        ]);
    }

    protected function paidRun(string $payDate, float $basic): PayrollRun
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
            'basic_salary' => 20000,
            'basic_earned' => $basic,
            'gross_pay' => $basic,
            'net_pay' => $basic,
        ]);

        return $run;
    }

    /** Her settlement as Final Pay wrote it: five days, and their twelfth. */
    protected function settlement(array $attributes = []): FinalPay
    {
        return FinalPay::create(array_merge([
            'employee_id' => $this->employee->id,
            'for_year' => 2026,
            'separation_date' => '2026-10-30',
            'status' => FinalPay::CLEARED,
            'unpaid_salary' => 4545.45,
            'thirteenth_month' => 3712.12,
            'net_amount' => 8531.62,
        ], $attributes));
    }

    /** Her four payslips before leaving, and her three since coming back. */
    protected function herYear(): void
    {
        $this->paidRun('2026-09-15', 10000);
        $this->paidRun('2026-09-30', 10000);
        $this->paidRun('2026-10-15', 10000);
        $this->paidRun('2026-10-30', 10000);
        $this->paidRun('2026-11-15', 909.09);
        $this->paidRun('2026-11-30', 10000);
        $this->paidRun('2026-12-15', 10000);
    }

    protected function row(?string $cutoff = null): ?array
    {
        return $this->service->preview(2026, $cutoff)
            ->firstWhere('employee.id', $this->employee->id);
    }

    #[Test]
    public function a_rehire_is_on_the_register_at_all(): void
    {
        // The bug in one assertion. Holding a settlement used to be enough to
        // drop her, so there was no row to get wrong.
        $this->herYear();
        $this->settlement();

        $this->assertNotNull($this->row(), 'A rehire was dropped from the run for holding a settlement.');
    }

    #[Test]
    public function an_unreleased_settlement_is_not_deducted(): void
    {
        /*
         * Hers, exactly as it stood on 23 December: cleared, never released.
         * Cleared is a clerk's tick. No money has reached her, so there is
         * nothing to take off, and the run owes her the whole year.
         */
        $this->herYear();
        $this->settlement();

        $row = $this->row('2026-11-30');

        $this->assertSame(0.0, $row['settled']);
        // 40,000 before she left + 4,545.45 of settled days + 10,909.09 since.
        $this->assertSame(55454.54, $row['total']);
        $this->assertSame(4621.21, $row['amount']);
    }

    #[Test]
    public function a_released_settlement_is_deducted(): void
    {
        // Once the money has actually gone out it covers the months it covered,
        // and the run must not pay them again.
        $this->herYear();
        $this->settlement(['status' => FinalPay::RELEASED, 'released_on' => '2026-11-30']);

        $row = $this->row('2026-11-30');

        $this->assertSame(3712.12, $row['settled']);
        $this->assertSame(55454.54, $row['total']);
        // 4,621.21 for the year, less the 3,712.12 already in her hand — which
        // is the 10,909.09 she has earned since coming back, over 12.
        $this->assertSame(909.09, $row['amount']);
    }

    #[Test]
    public function the_days_settled_outside_payroll_still_count(): void
    {
        /*
         * The five days between her last cutoff and her last day were paid in
         * the settlement, not on a payslip, so nothing in payroll knows about
         * them. Left out, the year is short ₱4,545.45 and she loses ₱378.79.
         */
        $this->herYear();
        $this->settlement(['status' => FinalPay::RELEASED, 'released_on' => '2026-11-30']);

        $withDays = $this->row('2026-11-30')['total'];

        FinalPay::query()->update(['unpaid_salary' => 0]);

        $this->assertSame(4545.45, round($withDays - $this->row('2026-11-30')['total'], 2));
    }

    #[Test]
    public function an_unreleased_thirteenth_month_is_flagged_to_hr(): void
    {
        /*
         * Nothing is deducted, so the run is about to pay months her unreleased
         * settlement also still promises. Somebody has to go and strike it out
         * before releasing that settlement, and only this row knows.
         */
        $this->herYear();
        $this->settlement();

        $this->assertSame(3712.12, $this->row('2026-11-30')['settlementPending']);
    }

    #[Test]
    public function a_released_one_is_not_flagged(): void
    {
        $this->herYear();
        $this->settlement(['status' => FinalPay::RELEASED, 'released_on' => '2026-11-30']);

        $this->assertSame(0.0, $this->row('2026-11-30')['settlementPending']);
    }

    #[Test]
    public function a_cancelled_settlement_is_neither_counted_nor_deducted(): void
    {
        $this->herYear();
        $this->settlement(['status' => FinalPay::CANCELLED]);

        $row = $this->row('2026-11-30');

        $this->assertSame(0.0, $row['settled']);
        $this->assertSame(0.0, $row['settlementPending']);
        // Its days go with it: a cancelled settlement recorded nothing.
        $this->assertSame(50909.09, $row['total']);
    }

    #[Test]
    public function a_settlement_dated_after_the_cutoff_is_left_alone(): void
    {
        /*
         * A November run has no business reaching into a December settlement.
         * It counts neither the days nor the payment; the full-year run that
         * follows picks up both at once.
         */
        $this->herYear();
        $this->settlement([
            'separation_date' => '2026-12-20',
            'status' => FinalPay::RELEASED,
            'released_on' => '2026-12-20',
        ]);

        $november = $this->row('2026-11-30');

        $this->assertSame(0.0, $november['settled']);
        $this->assertSame(50909.09, $november['total']);
    }

    #[Test]
    public function the_deduction_never_turns_into_a_debt(): void
    {
        /*
         * A settlement that handed over more than the year now divides to is
         * not money the employee owes back. It is a figure for a person to
         * look at, not a negative row on a payroll register.
         */
        $this->paidRun('2026-11-15', 909.09);
        $this->settlement([
            'status' => FinalPay::RELEASED,
            'released_on' => '2026-11-30',
            'thirteenth_month' => 99000,
        ]);

        // Zero, and so filtered off the register entirely.
        $this->assertNull($this->row('2026-11-30'));
    }

    #[Test]
    public function somebody_who_actually_left_is_still_out(): void
    {
        // The rule this replaces must not come loose. A leaver is excluded by
        // their last day, which is also what protects Final Pay's four-month
        // minimum from a run that has no such rule.
        $this->herYear();
        $this->settlement();
        $this->employee->update(['separation_date' => '2026-10-30']);

        $this->assertNull($this->row('2026-11-30'));
    }

    #[Test]
    public function the_generated_run_pays_her_what_the_register_said(): void
    {
        $this->herYear();
        $this->settlement();

        $run = $this->service->generate(2026, null, '2026-11-30');
        $slip = $run->payslips()->where('employee_id', $this->employee->id)->firstOrFail();

        $this->assertSame(4621.21, round((float) $slip->thirteenth_month_pay, 2));
    }

    #[Test]
    public function her_breakdown_adds_up_without_being_flagged_as_drift(): void
    {
        /*
         * The working shown on her payslip has to reach the figure printed on
         * it. Miss the settled days or the deduction and the panel tells her
         * the amount is wrong and more is owed — about the one employee whose
         * figure took the most care to get right.
         */
        $this->herYear();
        $this->settlement(['status' => FinalPay::RELEASED, 'released_on' => '2026-11-30']);

        $run = $this->service->generate(2026, null, '2026-11-30');
        $slip = $run->payslips()->where('employee_id', $this->employee->id)->firstOrFail();

        $breakdown = $this->service->breakdownFor($slip);

        $this->assertSame(4545.45, $breakdown['settledBasic']);
        $this->assertSame(3712.12, $breakdown['settled']);
        $this->assertSame(55454.54, $breakdown['total']);
        $this->assertSame(4621.21, $breakdown['entitlement']);
        $this->assertSame(909.09, $breakdown['paid']);
        $this->assertFalse($breakdown['differs'], 'Her own payslip called her correct figure a shortfall.');
    }

    /** Opens a released payslip on the employee's own page. */
    protected function openAsEmployee(Payslip $slip): \Livewire\Features\SupportTesting\Testable
    {
        $slip->update(['notified_at' => now()]);

        $this->actingAs($this->user);

        return Livewire::test('my-payslips')->call('open', $slip->id);
    }

    #[Test]
    public function she_is_shown_the_settled_days_and_the_deduction(): void
    {
        /*
         * Both lines or neither. Shown the deduction without the days, the
         * total looks too small for the subtraction; shown the days without
         * the deduction, the division does not reach the figure she was paid.
         */
        $this->herYear();
        $this->settlement(['status' => FinalPay::RELEASED, 'released_on' => '2026-11-30']);

        $run = $this->service->generate(2026, null, '2026-11-30');
        $run->update(['status' => 'paid']);

        $this->openAsEmployee($run->payslips()->where('employee_id', $this->employee->id)->firstOrFail())
            ->assertSee('Days in your final pay')
            ->assertSee('₱4,545.45')
            ->assertSee('Less the 13th month already paid')
            ->assertSee('₱3,712.12')
            ->assertSee('Paid to you now')
            ->assertSee('₱909.09');
    }

    #[Test]
    public function she_is_not_told_that_nothing_was_deducted(): void
    {
        /*
         * The December notice ends "Nothing has been deducted from this
         * amount." True for everybody else and false for her — and the panel
         * directly below it subtracts ₱3,712.12 in plain sight. Telling an
         * employee nothing came off while showing them what came off is worse
         * than saying nothing at all.
         */
        $this->herYear();
        $this->settlement(['status' => FinalPay::RELEASED, 'released_on' => '2026-11-30']);

        $run = $this->service->generate(2026, null, '2026-11-30');
        $run->update(['status' => 'paid']);

        $this->openAsEmployee($run->payslips()->where('employee_id', $this->employee->id)->firstOrFail())
            // The rest of the notice stands: December is still coming.
            ->assertSee('Your December portion follows')
            ->assertDontSee('Nothing has been deducted');
    }

    #[Test]
    public function an_unreleased_settlement_leaves_the_notice_alone(): void
    {
        // Nothing was deducted from hers, because nothing was released. The
        // sentence is true again, so it stays.
        $this->herYear();
        $this->settlement();

        $run = $this->service->generate(2026, null, '2026-11-30');
        $run->update(['status' => 'paid']);

        $this->openAsEmployee($run->payslips()->where('employee_id', $this->employee->id)->firstOrFail())
            ->assertSee('Nothing has been deducted from this')
            ->assertDontSee('Less the 13th month already paid');
    }

    #[Test]
    public function nothing_about_a_settlement_reaches_an_ordinary_breakdown(): void
    {
        // Every other employee in the company. The new keys are there, at zero,
        // and the panel renders exactly as it did.
        $this->paidRun('2026-11-15', 10000);
        $this->paidRun('2026-11-30', 10000);

        $run = $this->service->generate(2026, null, '2026-11-30');
        $breakdown = $this->service->breakdownFor(
            $run->payslips()->where('employee_id', $this->employee->id)->firstOrFail()
        );

        $this->assertSame(0.0, $breakdown['settledBasic']);
        $this->assertSame(0.0, $breakdown['settled']);
        $this->assertNull($breakdown['settledOn']);
        $this->assertSame(20000.0, $breakdown['total']);
        $this->assertSame(1666.67, $breakdown['paid']);
    }
}
