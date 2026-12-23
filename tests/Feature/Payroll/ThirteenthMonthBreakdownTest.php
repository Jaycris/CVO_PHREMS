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
 * A thirteenth month payslip shows how the figure was reached.
 *
 * An employee asked for the breakdown in December 2026 and there was nowhere to
 * read it from. The earnings line says "13th month pay 2026" and the amount by
 * deliberate choice — the working was tried on the label and taken off again
 * for being unreadable — so this puts it underneath instead, as a table of the
 * payrolls that counted toward it.
 *
 * It is read back out of the run, never recomputed. That matters most for the
 * 2026 run, which was told to stop counting at 30 November so it could be paid
 * by the 24th: it has to keep explaining itself as the November run it was, no
 * matter how many payrolls are finalized afterwards.
 *
 * The December notice is the point of the whole thing. A run that stopped short
 * has left a month out, and an employee adding up their own payslips will find
 * that whether or not the page admits it. Found, it is a grievance. Stated
 * first, with the reason and what happens next, it is a schedule.
 */
class ThirteenthMonthBreakdownTest extends TestCase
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
            'hire_date' => '2026-01-05',
            'basic_salary' => 24000,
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
            'basic_salary' => 24000,
            'basic_earned' => $basic,
            'gross_pay' => $basic,
            'net_pay' => $basic,
        ]);

        return $run;
    }

    protected function slipFrom(PayrollRun $run): Payslip
    {
        return $run->payslips()->where('employee_id', $this->employee->id)->firstOrFail();
    }

    /** Opens a released payslip on the employee's own page. */
    protected function openAsEmployee(Payslip $slip): \Livewire\Features\SupportTesting\Testable
    {
        $slip->update(['notified_at' => now()]);

        $this->actingAs($this->user);

        return Livewire::test('my-payslips')->call('open', $slip->id);
    }

    #[Test]
    public function it_lists_every_payroll_that_counted(): void
    {
        $this->paidRun('2026-10-15', 12000);
        $this->paidRun('2026-10-30', 12000);
        $this->paidRun('2026-11-15', 12000);

        $run = $this->service->generate(2026);
        $breakdown = $this->service->breakdownFor($this->slipFrom($run));

        $this->assertCount(3, $breakdown['rows']);
        $this->assertSame(36000.0, $breakdown['system']);
        $this->assertSame(36000.0, $breakdown['total']);
        $this->assertSame(3000.0, $breakdown['paid']);
    }

    #[Test]
    public function the_rows_run_oldest_first(): void
    {
        // Read against the employee's own payslips, which they hold in date
        // order. Listing them by payslip id would scramble that the moment a
        // run is recomputed.
        $this->paidRun('2026-11-15', 12000);
        $this->paidRun('2026-09-15', 12000);
        $this->paidRun('2026-10-15', 12000);

        $run = $this->service->generate(2026);
        $breakdown = $this->service->breakdownFor($this->slipFrom($run));

        $this->assertSame(
            ['2026-09-15', '2026-10-15', '2026-11-15'],
            $breakdown['rows']->map(fn ($p) => $p->payrollRun->pay_date->toDateString())->all(),
        );
    }

    #[Test]
    public function hand_entered_months_are_their_own_line(): void
    {
        $this->paidRun('2026-11-15', 12000);

        ThirteenthMonthOpeningBalance::create([
            'employee_id' => $this->employee->id,
            'for_year' => 2026,
            'basic_earned' => 60000,
        ]);

        $run = $this->service->generate(2026);
        $breakdown = $this->service->breakdownFor($this->slipFrom($run));

        $this->assertSame(12000.0, $breakdown['system']);
        $this->assertSame(60000.0, $breakdown['opening']);
        $this->assertSame(72000.0, $breakdown['total']);
        $this->assertSame(6000.0, $breakdown['paid']);
    }

    #[Test]
    public function a_november_cutoff_leaves_december_out(): void
    {
        $this->paidRun('2026-11-15', 12000);
        $this->paidRun('2026-11-30', 12000);
        $this->paidRun('2026-12-15', 12000);

        $run = $this->service->generate(2026, null, '2026-11-30');
        $breakdown = $this->service->breakdownFor($this->slipFrom($run));

        $this->assertCount(2, $breakdown['rows'], 'The December payroll was counted after all.');
        $this->assertSame('2026-11-30', $breakdown['cutoff']);
        $this->assertTrue($breakdown['partYear']);
        $this->assertSame(2000.0, $breakdown['paid']);
    }

    #[Test]
    public function the_cutoff_holds_even_after_a_later_payroll_is_finalized(): void
    {
        /*
         * The live case. The run was computed and finalized against payroll up
         * to 30 November; the December payroll was finalized afterwards. The
         * breakdown must still show the two November rows it was paid from,
         * not quietly grow a third and stop matching the payslip.
         */
        $this->paidRun('2026-11-15', 12000);
        $this->paidRun('2026-11-30', 12000);

        $run = $this->service->generate(2026, null, '2026-11-30');
        $run->update(['status' => 'paid']);

        $this->paidRun('2026-12-15', 12000);

        $breakdown = $this->service->breakdownFor($this->slipFrom($run));

        $this->assertCount(2, $breakdown['rows']);
        $this->assertSame(24000.0, $breakdown['total']);
        $this->assertFalse($breakdown['differs'], 'The breakdown drifted away from what was paid.');
    }

    #[Test]
    public function a_figure_that_no_longer_adds_up_is_flagged(): void
    {
        // The run was computed over the whole year, then another payroll landed
        // inside that year. The payslip is still what was paid, and the gap is
        // owed — so it has to be stated rather than silently reconciled.
        $this->paidRun('2026-11-15', 12000);

        $run = $this->service->generate(2026);
        $run->update(['status' => 'paid']);

        $this->paidRun('2026-12-15', 12000);

        $breakdown = $this->service->breakdownFor($this->slipFrom($run));

        $this->assertTrue($breakdown['differs']);
        $this->assertSame(1000.0, $breakdown['paid'], 'What was paid changed under the employee.');
    }

    #[Test]
    public function an_ordinary_payslip_has_no_breakdown(): void
    {
        // Which is what keeps the panel off every other payslip in the system.
        $run = $this->paidRun('2026-11-15', 12000);

        $this->assertNull($this->service->breakdownFor($this->slipFrom($run)));
    }

    #[Test]
    public function the_employee_sees_the_working(): void
    {
        $this->paidRun('2026-11-15', 12000);
        $this->paidRun('2026-11-30', 12000);

        $run = $this->service->generate(2026, null, '2026-11-30');
        $run->update(['status' => 'paid']);

        $this->openAsEmployee($this->slipFrom($run))
            ->assertSee('How your 13th month pay was computed')
            ->assertSee('Total basic pay earned')
            ->assertSee('₱24,000.00')
            ->assertSee('night differential');
    }

    #[Test]
    public function the_employee_is_told_december_is_still_coming(): void
    {
        /*
         * The reason any of this is on the page. Without it an employee works
         * out the shortfall themselves and reaches the wrong conclusion about
         * why. All three parts have to be there: what the payment covers, why
         * December is not in it, and that it is still owed.
         */
        $this->paidRun('2026-11-15', 12000);
        $this->paidRun('2026-11-30', 12000);

        $run = $this->service->generate(2026, null, '2026-11-30');
        $run->update(['status' => 'paid']);

        $this->openAsEmployee($this->slipFrom($run))
            ->assertSee('This covers January to November')
            ->assertSee('due by December 24')
            ->assertSee('Your December portion follows')
            // Stops short of "…this amount.": Blade wraps the line mid-sentence,
            // so the full phrase never appears contiguously in the markup.
            ->assertSee('Nothing has been deducted from this');
    }

    #[Test]
    public function a_full_year_run_says_nothing_about_december(): void
    {
        // Next year, run after the year is closed, there is nothing missing and
        // no reason to raise the subject.
        $this->paidRun('2026-11-15', 12000);
        $this->paidRun('2026-12-15', 12000);

        $run = $this->service->generate(2026);
        $run->update(['status' => 'paid']);

        $this->openAsEmployee($this->slipFrom($run))
            ->assertSee('How your 13th month pay was computed')
            ->assertDontSee('This covers January to')
            ->assertDontSee('Your December portion follows');
    }

    #[Test]
    public function an_ordinary_payslip_shows_no_panel_to_the_employee(): void
    {
        $run = $this->paidRun('2026-11-15', 12000);

        $this->openAsEmployee($this->slipFrom($run))
            ->assertDontSee('How your 13th month pay was computed');
    }
}
