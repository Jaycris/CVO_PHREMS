<?php

namespace Tests\Feature;

use App\Models\CashAdvance;
use App\Models\CashAdvancePayment;
use App\Models\CommissionRun;
use App\Models\Employee;
use App\Services\CashAdvanceService;
use App\Services\Commission\CommissionRunService;
use App\Services\Crm\CommissionSlip as CrmSlip;
use App\Services\Crm\CommissionSlipService;
use App\Services\Crm\CrmUnavailable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Computing a run, end to end, with a cash advance routed to commission.
 *
 * Written after a run crashed with "Undefined variable $collectableCash" on
 * the live site. Every unit around it passed: the advances were collected
 * correctly when the service was called directly, and nothing called compute()
 * at all. So the one line that reaches them from inside the run loop was the
 * only untested step, and it was the broken one.
 *
 * The lesson this file is here to keep: the collection path has to be
 * exercised through compute(), not through the service it delegates to.
 */
class CommissionRunCollectsCashAdvanceTest extends TestCase
{
    use RefreshDatabase;

    protected Employee $agent;

    protected CashAdvanceService $cashAdvances;

    protected function setUp(): void
    {
        parent::setUp();

        $this->agent = Employee::factory()->create([
            'first_name' => 'Maria',
            'last_name' => 'Santos',
            'commission_frequency' => 'monthly',
        ]);

        $this->cashAdvances = new CashAdvanceService;
    }

    /**
     * A stand-in for the CRM. $net is what it reports as the agent's net
     * commission; null makes the fetch fail, the way an unreachable CRM does.
     */
    protected function runService(?float $net): CommissionRunService
    {
        $crm = new class($net) extends CommissionSlipService
        {
            public function __construct(protected ?float $net) {}

            public function isConfigured(): bool
            {
                return true;
            }

            public function forgetPeriod(Employee $employee, Carbon|string $start, Carbon|string $end): void {}

            public function forPeriod(Employee $employee, Carbon|string $start, Carbon|string $end): CrmSlip
            {
                if ($this->net === null) {
                    throw CrmUnavailable::rejected(422, null);
                }

                return new CrmSlip(
                    month: Carbon::parse($start)->format('Y-m'),
                    agentName: $employee->fullName(),
                    phpTotal: $this->net,
                    netCommission: $this->net,
                );
            }
        };

        return new CommissionRunService($crm);
    }

    protected function openRun(CommissionRunService $service): CommissionRun
    {
        return $service->openRun('2026-10-01', '2026-10-31', 'monthly', null, 'October 2026', [$this->agent->id]);
    }

    protected function advance(float $principal = 10000, float $perCutoff = 5000): CashAdvance
    {
        return $this->cashAdvances->open(
            $this->agent,
            $principal,
            $perCutoff,
            '2026-09-01',
            'Advance against October commission.',
            repayFrom: CashAdvance::FROM_COMMISSION,
        );
    }

    #[Test]
    public function a_run_computes_when_an_agent_has_an_advance_routed_to_commission(): void
    {
        // The regression itself. Before the fix this threw before any figure
        // was written, so the whole run died on the first agent.
        $this->advance();
        $service = $this->runService(20000);

        $run = $service->compute($this->openRun($service));

        $this->assertSame('computed', $run->fresh()->status);
    }

    #[Test]
    public function a_run_computes_even_when_the_crm_refuses(): void
    {
        /*
         * Worth its own case: the advances are reached whether or not the CRM
         * answered, so a failed fetch went through the same broken line. This
         * is how the live run fell over — on agents with no slip at all.
         */
        $this->advance();
        $service = $this->runService(null);

        $run = $service->compute($this->openRun($service));

        $this->assertSame('computed', $run->fresh()->status);
        $this->assertSame(1, $run->fresh()->failed_count);
    }

    #[Test]
    public function the_run_takes_the_advance_off_the_slip(): void
    {
        $advance = $this->advance();
        $service = $this->runService(20000);

        $run = $service->compute($this->openRun($service));
        $slip = $run->slips()->first();

        $this->assertSame(10000.00, (float) $slip->advance_deduction);
        $this->assertSame(10000.00, (float) $slip->net_commission);
        $this->assertSame(0.0, $advance->fresh()->remainingBalance());
    }

    #[Test]
    public function a_lean_run_takes_what_it_can_and_leaves_the_rest(): void
    {
        $advance = $this->advance();
        $service = $this->runService(3000);

        $run = $service->compute($this->openRun($service));
        $slip = $run->slips()->first();

        $this->assertSame(3000.00, (float) $slip->advance_deduction);
        $this->assertSame(0.0, (float) $slip->net_commission);
        $this->assertSame(7000.00, $advance->fresh()->remainingBalance());
    }

    #[Test]
    public function recomputing_does_not_charge_the_agent_twice(): void
    {
        $advance = $this->advance();
        $service = $this->runService(20000);
        $run = $this->openRun($service);

        $service->compute($run);
        $service->compute($run->fresh());

        $this->assertSame(1, CashAdvancePayment::where('cash_advance_id', $advance->id)->count());
        $this->assertSame(0.0, $advance->fresh()->remainingBalance());
    }

    #[Test]
    public function an_advance_left_on_payroll_is_not_touched_by_the_run(): void
    {
        $advance = $this->cashAdvances->open(
            $this->agent,
            10000,
            5000,
            '2026-09-01',
            'Ordinary advance.',
            repayFrom: CashAdvance::FROM_PAYROLL,
        );

        $service = $this->runService(20000);
        $run = $service->compute($this->openRun($service));

        $this->assertSame(0.0, (float) $run->slips()->first()->advance_deduction);
        $this->assertSame(10000.00, $advance->fresh()->remainingBalance());
    }
}
