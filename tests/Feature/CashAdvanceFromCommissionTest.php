<?php

namespace Tests\Feature;

use App\Models\CashAdvance;
use App\Models\CashAdvancePayment;
use App\Models\CommissionRun;
use App\Models\CommissionSlip;
use App\Models\Employee;
use App\Services\CashAdvanceService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * A cash advance an agent asked to repay out of commission.
 *
 * A sales agent's salary is often the smaller half of their pay, so ₱10,000
 * over two cutoffs swallows most of a take-home that the same month's
 * commission would cover comfortably.
 *
 * It stays one advance with one balance, collected from two places. That is
 * the part worth guarding: payroll has to make up what a lean commission run
 * could not cover, and must never charge for an instalment commission has
 * already taken.
 */
class CashAdvanceFromCommissionTest extends TestCase
{
    use RefreshDatabase;

    protected Employee $agent;

    protected CashAdvanceService $service;

    protected function setUp(): void
    {
        parent::setUp();

        $this->agent = Employee::factory()->create(['first_name' => 'Maria', 'last_name' => 'Santos']);
        $this->service = new CashAdvanceService;
    }

    protected function advance(
        float $principal = 10000,
        float $perCutoff = 5000,
        string $repayFrom = CashAdvance::FROM_COMMISSION,
    ): CashAdvance {
        return $this->service->open(
            $this->agent,
            $principal,
            $perCutoff,
            '2026-09-01',
            'Advance against October commission.',
            repayFrom: $repayFrom,
        );
    }

    protected function slip(float $net, string $month = '2026-10'): CommissionSlip
    {
        $run = CommissionRun::create([
            'run_type' => 'monthly',
            'period_start' => $month . '-01',
            'period_end' => date('Y-m-t', strtotime($month . '-01')),
            'label' => date('F Y', strtotime($month . '-01')),
            'status' => 'computed',
            'agent_count' => 1,
        ]);

        return CommissionSlip::create([
            'commission_run_id' => $run->id,
            'employee_id' => $this->agent->id,
            'agent_name' => $this->agent->fullName(),
            'net_commission' => $net,
        ]);
    }

    /* ------------------------------------------------------ the setting */

    #[Test]
    public function an_advance_is_repaid_from_payroll_unless_told_otherwise(): void
    {
        $advance = $this->advance(repayFrom: CashAdvance::FROM_PAYROLL);

        $this->assertFalse($advance->isRepaidFromCommission());
        $this->assertSame('Payroll', $advance->repaymentSourceLabel());
    }

    #[Test]
    public function a_nonsense_repayment_source_is_refused(): void
    {
        $this->expectException(\Symfony\Component\HttpKernel\Exception\HttpException::class);

        $this->advance(repayFrom: 'petty_cash');
    }

    /* -------------------------------------------- collecting from a run */

    #[Test]
    public function a_commission_run_only_picks_up_advances_routed_to_it(): void
    {
        $this->advance(repayFrom: CashAdvance::FROM_PAYROLL);
        $fromCommission = $this->advance();

        $collectable = $this->service->collectableFromCommission('2026-10-31');

        $this->assertCount(1, $collectable);
        $this->assertTrue($collectable->first()->is($fromCommission));
    }

    #[Test]
    public function a_run_takes_the_whole_balance_when_it_can_bear_it(): void
    {
        /*
         * The whole balance, not one cutoff's worth: commission arrives once a
         * month against a schedule written in fortnights, and an agent who
         * asked for this wants it off their back.
         */
        $advance = $this->advance();
        $slip = $this->slip(20000);

        $payment = $this->service->applyToSlip($advance, $slip->commission_run_id, $slip->id, '2026-10-31', 20000);

        $this->assertSame(10000.00, (float) $payment->amount);
        $this->assertSame(0.0, $advance->fresh()->remainingBalance());
    }

    #[Test]
    public function a_lean_run_takes_what_it_can_and_leaves_the_rest(): void
    {
        $advance = $this->advance();
        $slip = $this->slip(3000);

        $payment = $this->service->applyToSlip($advance, $slip->commission_run_id, $slip->id, '2026-10-31', 3000);

        $this->assertSame(3000.00, (float) $payment->amount);
        $this->assertSame(7000.00, $advance->fresh()->remainingBalance());
    }

    #[Test]
    public function a_run_with_nothing_in_it_takes_nothing(): void
    {
        $advance = $this->advance();
        $slip = $this->slip(0);

        $this->assertNull($this->service->applyToSlip($advance, $slip->commission_run_id, $slip->id, '2026-10-31', 0));
        $this->assertSame(10000.00, $advance->fresh()->remainingBalance());
    }

    #[Test]
    public function recomputing_a_run_does_not_charge_twice(): void
    {
        $advance = $this->advance();
        $slip = $this->slip(20000);

        $this->service->applyToSlip($advance, $slip->commission_run_id, $slip->id, '2026-10-31', 20000);
        $this->service->applyToSlip($advance, $slip->commission_run_id, $slip->id, '2026-10-31', 20000);

        $this->assertSame(1, CashAdvancePayment::where('cash_advance_id', $advance->id)->count());
        $this->assertSame(0.0, $advance->fresh()->remainingBalance());
    }

    #[Test]
    public function reversing_a_run_restores_the_debt(): void
    {
        $advance = $this->advance();
        $slip = $this->slip(20000);
        $this->service->applyToSlip($advance, $slip->commission_run_id, $slip->id, '2026-10-31', 20000);

        $this->service->reverseForCommissionRun($slip->commission_run_id);

        $this->assertSame(10000.00, $advance->fresh()->remainingBalance());
        $this->assertSame('active', $advance->fresh()->status);
    }

    #[Test]
    public function a_settled_advance_drops_out_of_the_next_run(): void
    {
        $advance = $this->advance();
        $slip = $this->slip(20000);
        $this->service->applyToSlip($advance, $slip->commission_run_id, $slip->id, '2026-10-31', 20000);

        $this->assertCount(0, $this->service->collectableFromCommission('2026-11-30'));
    }

    /* ------------------------------------------- payroll as the backstop */

    #[Test]
    public function payroll_takes_nothing_when_commission_covered_the_instalment(): void
    {
        // The agent asked for this precisely so the deduction stays off their
        // payslip. A run that paid must not be followed by a salary bite.
        $advance = $this->advance();
        $slip = $this->slip(20000);
        $this->service->applyToSlip($advance, $slip->commission_run_id, $slip->id, '2026-10-20', 20000);

        $due = $advance->fresh()->instalmentAfterCommission(99999, '2026-10-11', '2026-10-25');

        $this->assertSame(0.0, $due);
    }

    #[Test]
    public function payroll_takes_the_full_instalment_when_commission_took_nothing(): void
    {
        $advance = $this->advance();

        $due = $advance->instalmentAfterCommission(99999, '2026-10-11', '2026-10-25');

        $this->assertSame(5000.00, $due);
    }

    #[Test]
    public function payroll_takes_only_the_difference_after_a_lean_run(): void
    {
        /*
         * The arithmetic that matters. ₱5,000 is due this cutoff, commission
         * found ₱2,000, so salary owes ₱3,000 — not ₱5,000, which would
         * collect ₱7,000 for a ₱5,000 instalment.
         */
        $advance = $this->advance();
        $slip = $this->slip(2000);
        $this->service->applyToSlip($advance, $slip->commission_run_id, $slip->id, '2026-10-20', 2000);

        $due = $advance->fresh()->instalmentAfterCommission(99999, '2026-10-11', '2026-10-25');

        $this->assertSame(3000.00, $due);
    }

    #[Test]
    public function a_run_in_a_different_period_does_not_excuse_this_cutoff(): void
    {
        // September's run paid September. October still owes October.
        $advance = $this->advance();
        $slip = $this->slip(2000, '2026-09');
        $this->service->applyToSlip($advance, $slip->commission_run_id, $slip->id, '2026-09-30', 2000);

        $due = $advance->fresh()->instalmentAfterCommission(99999, '2026-10-11', '2026-10-25');

        $this->assertSame(5000.00, $due);
    }

    #[Test]
    public function payroll_never_takes_more_than_the_balance(): void
    {
        // Down to ₱2,000 owing, so the ₱5,000 instalment has to shrink —
        // otherwise the last cutoff over-collects and the company owes it back.
        $advance = $this->advance();
        $slip = $this->slip(8000, '2026-09');
        $this->service->applyToSlip($advance, $slip->commission_run_id, $slip->id, '2026-09-30', 8000);

        $due = $advance->fresh()->instalmentAfterCommission(99999, '2026-10-11', '2026-10-25');

        $this->assertSame(2000.00, $due);
    }

    #[Test]
    public function payroll_never_drives_the_payslip_negative(): void
    {
        $advance = $this->advance();

        $this->assertSame(1200.00, $advance->instalmentAfterCommission(1200, '2026-10-11', '2026-10-25'));
    }

    /* ------------------------------------------------------ both at once */

    #[Test]
    public function the_balance_is_the_principal_less_both_kinds_of_payment(): void
    {
        /*
         * One balance, two collectors. If these ever diverged the agent would
         * be chased for money they had already repaid, and nobody reading
         * either screen could say which figure was right.
         */
        $advance = $this->advance();
        $slip = $this->slip(2000);
        $this->service->applyToSlip($advance, $slip->commission_run_id, $slip->id, '2026-10-20', 2000);

        CashAdvancePayment::create([
            'cash_advance_id' => $advance->id,
            'payroll_run_id' => 1,
            'payslip_id' => 1,
            'amount' => 3000,
            'paid_on' => '2026-10-30',
        ]);

        $this->assertSame(5000.00, $advance->fresh()->remainingBalance());
    }

    #[Test]
    public function a_payment_knows_which_side_it_came_from(): void
    {
        $advance = $this->advance();
        $slip = $this->slip(2000);
        $payment = $this->service->applyToSlip($advance, $slip->commission_run_id, $slip->id, '2026-10-20', 2000);

        $this->assertTrue($payment->cameFromCommission());
        $this->assertNull($payment->payslip_id);
    }
}
