<?php

namespace Tests\Feature\Payroll;

use App\Models\Employee;
use App\Models\PayrollRun;
use App\Models\Payslip;
use App\Models\User;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The 13th Month page itself, not the service underneath it.
 *
 * A service can be right while the page that calls it never passes the
 * argument — which is exactly how a cutoff would silently do nothing and
 * the run come out at the full-year figure anyway. These drive the page.
 */
class ThirteenthMonthPageCutoffTest extends TestCase
{
    use RefreshDatabase;

    protected User $admin;

    protected Employee $employee;

    protected function setUp(): void
    {
        parent::setUp();

        // Pinned, or the page's own now()->year walks off this fixture.
        $this->travelTo('2026-12-22 09:00:00');

        $this->seed(RoleSeeder::class);

        $this->admin = User::factory()->create(['is_super_admin' => true]);
        $this->admin->assignRole('Admin');
        $this->actingAs($this->admin);

        $this->employee = Employee::factory()->create([
            'include_in_payroll' => true,
            'hire_date' => '2026-01-05',
            'basic_salary' => 24000,
            'separation_date' => null,
        ]);

        $this->paidRun('2026-11-30', 12000);
        $this->paidRun('2026-12-15', 12000);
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

    #[Test]
    public function the_page_counts_the_whole_year_when_it_opens(): void
    {
        // The base, not the payout: ₱2,000.00 is a substring of ₱12,000.00,
        // so the payout figure alone cannot tell the two cases apart.
        Livewire::test('payroll.thirteenth-month')
            ->assertSet('year', 2026)
            ->assertSet('paidUpTo', '2026-12-31')
            ->assertSee('₱24,000.00')
            ->assertSee('₱2,000.00');
    }

    #[Test]
    public function narrowing_the_cutoff_changes_the_figures_on_screen(): void
    {
        Livewire::test('payroll.thirteenth-month')
            ->set('paidUpTo', '2026-11-30')
            ->assertSee('₱12,000.00')
            ->assertSee('₱1,000.00')
            ->assertDontSee('₱24,000.00');
    }

    #[Test]
    public function narrowing_the_cutoff_warns_that_part_of_the_year_is_out(): void
    {
        Livewire::test('payroll.thirteenth-month')
            ->assertDontSee('Part of the year is being left out')
            ->set('paidUpTo', '2026-11-30')
            ->assertSee('Part of the year is being left out')
            ->assertSee('November 30, 2026');
    }

    #[Test]
    public function the_run_the_page_creates_honours_the_cutoff(): void
    {
        // The point of the whole exercise: the button, not the service.
        Livewire::test('payroll.thirteenth-month')
            ->set('paidUpTo', '2026-11-30')
            ->call('generate')
            ->assertHasNoErrors();

        $run = PayrollRun::where('run_type', 'thirteenth_month')->sole();

        $this->assertSame(1000.0, (float) $run->total_net);
    }

    #[Test]
    public function leaving_the_cutoff_alone_still_builds_the_full_year(): void
    {
        Livewire::test('payroll.thirteenth-month')
            ->call('generate')
            ->assertHasNoErrors();

        $this->assertSame(
            2000.0,
            (float) PayrollRun::where('run_type', 'thirteenth_month')->sole()->total_net,
        );
    }

    #[Test]
    public function changing_the_year_puts_the_cutoff_back_to_that_years_end(): void
    {
        Livewire::test('payroll.thirteenth-month')
            ->set('paidUpTo', '2026-11-30')
            ->set('year', 2025)
            ->assertSet('paidUpTo', '2025-12-31');
    }

    #[Test]
    public function a_cutoff_outside_the_year_falls_back_to_the_whole_year(): void
    {
        // A date in another year would widen or empty the count rather than
        // narrow it. Emptying it would quietly pay everybody nothing.
        Livewire::test('payroll.thirteenth-month')
            ->set('paidUpTo', '2025-06-30')
            ->assertSee('₱2,000.00')
            ->call('generate');

        $this->assertSame(
            2000.0,
            (float) PayrollRun::where('run_type', 'thirteenth_month')->sole()->total_net,
        );
    }

    #[Test]
    public function a_cleared_cutoff_falls_back_to_the_whole_year(): void
    {
        Livewire::test('payroll.thirteenth-month')
            ->set('paidUpTo', '')
            ->assertSee('2,000.00');
    }
}
