<?php

namespace App\Services\Commission;

use App\Models\CommissionRun;
use App\Models\CommissionSlip;
use App\Models\Employee;
use App\Models\User;
use App\Notifications\CommissionReadyToSend;
use App\Services\Crm\CommissionSlipService;
use App\Services\Crm\CrmUnavailable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * A month's commissions, from opening a run to sending the slips.
 *
 * Mirrors payroll deliberately: draft → computed → finalized → sent, with the
 * same rule that nothing reaches an agent until a person has locked the
 * figures. HR opens a run, presses Compute to read the CRM, checks what came
 * back, finalizes, and only then sends.
 *
 * Computing is the only step that talks to the CRM. Everything after it works
 * off what was written down, so an agent's slip cannot change under them
 * because someone edited a sale in the CRM afterwards.
 */
class CommissionRunService
{
    public function __construct(
        protected CommissionSlipService $crm,
        protected CommissionAdvanceService $advances = new CommissionAdvanceService,
        protected \App\Services\CashAdvanceService $cashAdvances = new \App\Services\CashAdvanceService,
    ) {}

    /**
     * Opens a run over any period.
     *
     * A month, a payroll cutoff, a fortnight — the run does not care which, and
     * deliberately so. Where the split falls varies between agents, so no rule
     * about it belongs in here.
     *
     * The agents are pre-selected from their commission frequency, but that is
     * only a starting point: whoever runs it can add and remove people before
     * computing.
     */
    /**
     * @param  list<int>|null  $agentIds  Explicit selection, or null to take the
     *                                    default for this run type.
     */
    public function openRun(
        Carbon|string $start,
        Carbon|string $end,
        string $type = 'monthly',
        ?User $actor = null,
        ?string $label = null,
        ?array $agentIds = null,
    ): CommissionRun {
        $start = Carbon::parse($start)->startOfDay();
        $end = Carbon::parse($end)->startOfDay();

        abort_if($end->lt($start), 422, 'The end date is before the start date.');

        abort_if(
            $start->gt(Carbon::now('Asia/Manila')->endOfDay()),
            422,
            'That period has not started yet.'
        );

        abort_unless(
            in_array($type, ['monthly', 'biweekly', 'custom'], true),
            422,
            'Unknown run type.'
        );

        $existing = CommissionRun::where('run_type', $type)->forPeriod($start, $end)->first();

        if ($existing) {
            return $existing;
        }

        // Resolved before the run is created, not after. Aborting once the row
        // exists leaves an empty run behind that nobody asked for and that then
        // holds the period against a corrected attempt.
        $chosen = $agentIds === null
            ? $this->defaultAgentsFor($type)->pluck('id')
            : Employee::whereIn('id', $agentIds)->pluck('id');

        // Says why rather than just refusing. The usual cause is that nobody
        // has been marked as earning commission yet, and the fix is on the
        // employee's profile rather than on this screen.
        if ($chosen->isEmpty()) {
            abort(422, $agentIds === null
                ? 'Nobody is set to earn commission, so this run would cover nobody. '
                    . 'Set "Earns commission?" on the people who do, or choose them by hand.'
                : 'Pick at least one agent for this run.');
        }

        return DB::transaction(function () use ($type, $start, $end, $label, $chosen) {
            $run = CommissionRun::create([
                'run_type' => $type,
                'period_start' => $start->toDateString(),
                'period_end' => $end->toDateString(),
                'label' => $label,
                'status' => 'draft',
            ]);

            $run->agents()->sync($chosen);

            $run->log('opened', 'Run opened for ' . $run->periodLabel()
                . ' (' . $run->typeLabel() . '), ' . $chosen->count() . ' agent(s) selected');

            return $run;
        });
    }

    /**
     * Replaces who a run covers.
     *
     * Only before it is computed. Afterwards the slips are the record, and
     * quietly dropping someone whose figures are already written down would
     * leave a run whose totals no longer match its rows.
     *
     * @param  list<int>  $employeeIds
     */
    public function setAgents(CommissionRun $run, array $employeeIds): void
    {
        abort_unless($run->isMutable(), 403, 'This run is locked and its agents cannot be changed.');

        $ids = Employee::whereIn('id', $employeeIds)->pluck('id');

        abort_if($ids->isEmpty(), 422, 'Pick at least one agent.');

        $run->agents()->sync($ids);

        // Slips belonging to agents no longer in the run would otherwise linger
        // with figures nobody asked for.
        $run->slips()->whereNotIn('employee_id', $ids)->delete();

        $run->log('agents_changed', $ids->count() . ' agent(s) selected');
    }

    /**
     * Everyone whose commission frequency matches this run type.
     *
     * A convenience, not a rule — see the pivot table's migration for why the
     * last word is a person's.
     *
     * @return Collection<int, Employee>
     */
    public function suggestedAgentsFor(string $type): Collection
    {
        $frequency = $type === 'biweekly' ? 'biweekly' : 'monthly';

        return Employee::whereNull('separation_date')
            ->where('commission_frequency', $frequency)
            ->orderBy('employee_id')
            ->get();
    }

    /**
     * Who a new run covers when nobody has said otherwise.
     *
     * Everyone matching the run type's frequency, falling back to the whole
     * active roster when nobody has been given a frequency yet. A brand-new
     * install would otherwise open every run with nobody in it, which reads as
     * broken rather than as a setting waiting to be filled in.
     *
     * @return Collection<int, Employee>
     */
    public function defaultAgentsFor(string $type): Collection
    {
        /*
         * Exactly the people whose switch says they earn commission, and
         * nobody else.
         *
         * This used to fall back to the whole roster when nobody matched, back
         * when commission_frequency was a field nobody had filled in and an
         * empty run looked broken. That reading is now wrong: the switch is
         * something a person sets deliberately, so "nobody matches" means
         * "nobody earns commission", not "nobody has said yet".
         *
         * Keeping the fallback defeated the switch entirely — setting every
         * employee to No produced a run containing every employee.
         */
        return $this->suggestedAgentsFor($type);
    }

    /**
     * Reads the CRM for every agent and writes the figures down.
     *
     * One agent failing does not stop the rest. The reason is kept on that
     * agent's own slip, so a run of ninety-nine good slips is not held up by a
     * hundredth whose CRM user is missing its HRIS Employee ID — and the person
     * checking can see exactly which one and why.
     *
     * Safe to run again: slips are updated in place, so a recompute picks up a
     * correction in the CRM without duplicating anything.
     */
    public function compute(CommissionRun $run, ?User $actor = null): CommissionRun
    {
        abort_unless($run->isMutable(), 403, 'This commission run is locked and cannot be recomputed.');
        abort_unless($this->crm->isConfigured(), 422, 'The CRM connection has not been set up yet.');

        $employees = $run->agents()->with(['department', 'position'])->get();

        abort_if(
            $employees->isEmpty(),
            422,
            'No agents are selected for this run. Choose who it covers first.'
        );

        /*
         * What every agent was already told, to compare against afterwards.
         *
         * A slip whose figures move is withdrawn so the correction reaches
         * them — the notifier only picks up slips with no notified_at, so
         * leaving the stamp would mean they keep the old figure forever. A
         * slip that did not move keeps its stamp, so adding one agent to a
         * finished run does not email the other fifteen a second copy of
         * numbers that never changed.
         */
        $before = $this->figureSnapshot($run);

        /*
         * Repayments this run already took are released before anything is
         * recomputed, so a second compute collects one instalment rather than
         * two. The same reasoning as payroll's rollback of cash advances.
         */
        $this->advances->reverseForRun($run->id);

        // Cash advances an agent asked to repay out of commission are released
        // the same way, or recomputing would charge them again.
        $this->cashAdvances->reverseForCommissionRun($run->id);

        $start = $run->period_start;
        $end = $run->period_end;
        $totals = ['usd' => 0.0, 'php' => 0.0, 'hold' => 0.0, 'net' => 0.0];
        $failed = 0;

        /*
         * Measured against today rather than the period end. An advance handed
         * over on 2 October is repaid out of the September commission that has
         * not been released yet — that is the money it was advanced against.
         *
         * Keyed by employee so each agent's advances are found without a query
         * inside the loop.
         */
        $collectable = $this->advances->collectableFor(now())->groupBy('employee_id');

        /*
         * Cash advances the approver routed to commission. A sales agent's
         * salary is often the smaller half of their pay, so an instalment that
         * swallows a take-home comes out of the month's commission instead.
         */
        $collectableCash = $this->cashAdvances->collectableFromCommission(now())->groupBy('employee_id');

        foreach ($employees as $employee) {
            // Outside the transaction on purpose — an HTTP call held inside one
            // keeps a database lock open for as long as the CRM takes to answer.
            $this->crm->forgetPeriod($employee, $start, $end);

            try {
                $slip = $this->crm->forPeriod($employee, $start, $end);
                $error = null;
            } catch (CrmUnavailable $e) {
                $slip = null;
                $error = $e->getMessage();
                $failed++;
            }

            // The CRM has just told us which plan this agent is on and what
            // they are measured against. Copying it onto the employee record
            // here is what keeps the Payroll Details tab honest — otherwise it
            // shows whatever HR last typed, however long ago that was.
            if ($slip) {
                app(CommissionProfileMirror::class)->apply($employee, $slip);
            }

            DB::transaction(function () use ($run, $employee, $slip, $error, &$totals, $collectable, $collectableCash) {
                $record = CommissionSlip::updateOrCreate(
                    ['commission_run_id' => $run->id, 'employee_id' => $employee->id],
                    $this->slipAttributes($employee, $slip, $error),
                );

                // Rebuilt rather than appended, so a recompute after a
                // correction leaves one statement and not two.
                $record->lines()->delete();

                if ($slip) {
                    foreach ($slip->transactions as $index => $row) {
                        $record->lines()->create([
                            'sort_order' => $index,
                            'sold_date' => $row->soldDate,
                            'crm_payment_id' => $row->crmPaymentId,
                            'crm_agent_id' => $row->crmAgentId,
                            'brand' => $row->brand,
                            'client' => $row->client,
                            'book_title' => $row->bookTitle,
                            'service' => $row->service,
                            'payment_method' => $row->paymentMethod,
                            'sale_amount' => $row->saleAmount,
                            'service_amount' => $row->serviceAmount,
                            'markup_amount' => $row->markupAmount,
                            'threshold_applied' => $row->thresholdApplied,
                            'service_commission' => $row->serviceCommission,
                            'markup_commission' => $row->markupCommission,
                            'usd_total' => $row->usdTotal,
                            'php_total' => $row->phpTotal,
                            'card_hold_amount' => $row->cardHoldAmount,
                            'net_commission' => $row->netCommission,
                        ]);
                    }

                    $totals['usd'] += (float) ($slip->usdTotal ?? 0);
                    $totals['php'] += (float) ($slip->phpTotal ?? 0);
                    $totals['hold'] += (float) ($slip->cardHoldAmount ?? 0);
                }

                $this->collectAdvances(
                    $record,
                    $collectable->get($employee->id),
                    $collectableCash->get($employee->id),
                );

                // Last, so what a person typed is applied to the figure the
                // CRM and the advance between them arrived at.
                $totals['net'] += $this->applyAdjustments($record->fresh());
            });
        }

        // Agents who have since been removed from the roster must not linger on
        // a recomputed run.
        $run->slips()->whereNotIn('employee_id', $employees->pluck('id'))->delete();

        $this->withdrawChangedSlips($run, $before);

        $run->update([
            'status' => 'computed',
            'computed_at' => now(),
            'computed_by_user_id' => $actor?->id,
            'agent_count' => $employees->count(),
            'failed_count' => $failed,
            'total_usd' => round($totals['usd'], 2),
            'total_php' => round($totals['php'], 2),
            'total_card_hold' => round($totals['hold'], 2),
            'total_net' => round($totals['net'], 2),
        ]);

        $run->log('computed', $employees->count() . ' agent(s) read from the CRM'
            . ($failed ? ', ' . $failed . ' could not be read' : ''));

        return $run->refresh();
    }

    /**
     * Takes whatever the agent's advances are owed out of this slip, and
     * returns the net they are actually paid.
     *
     * Each advance shrinks to what the slip can bear, so a thin month costs
     * them nothing and leaves the rest on the balance for the next run. Net
     * never goes below zero: an agent cannot be made to owe commission.
     *
     * @param  Collection<int, \App\Models\CommissionAdvance>|null  $advances
     */
    protected function collectAdvances(
        CommissionSlip $slip,
        ?Collection $advances,
        ?Collection $cashAdvances = null,
    ): float {
        $net = round((float) $slip->net_commission, 2);

        $nothingToCollect = ($advances === null || $advances->isEmpty())
            && ($cashAdvances === null || $cashAdvances->isEmpty());

        if ($nothingToCollect) {
            if ((float) $slip->advance_deduction !== 0.0) {
                $slip->update(['advance_deduction' => 0]);
            }

            return $net;
        }

        $taken = 0.0;

        foreach ($advances ?? [] as $advance) {
            $payment = $this->advances->applyToSlip($advance, $slip, $slip->commissionRun->period_end, $net - $taken);

            $taken += (float) ($payment?->amount ?? 0);
        }

        /*
         * Second, so a commission advance — money paid against this very
         * commission — is recovered before a cash advance that merely elected
         * to be collected here. Both stop at what the slip can bear; whatever
         * is left stays on the balance, and for a cash advance payroll picks
         * up the difference at the next cutoff.
         */
        foreach ($cashAdvances ?? [] as $advance) {
            $payment = $this->cashAdvances->applyToSlip(
                $advance,
                $slip->commission_run_id,
                $slip->id,
                $slip->commissionRun->period_end,
                $net - $taken,
            );

            $taken += (float) ($payment?->amount ?? 0);
        }

        $taken = round($taken, 2);

        $slip->update([
            'advance_deduction' => $taken,
            'net_commission' => round($net - $taken, 2),
        ]);

        return round($net - $taken, 2);
    }

    /** The figures an agent would notice if they changed. */
    protected const COMPARED_FIGURES = [
        'mtd', 'target', 'mtd_percent', 'threshold_applied',
        'service_commission', 'markup_commission', 'usd_total', 'exchange_rate', 'php_total',
        'card_hold_percent', 'card_hold_amount', 'advance_deduction',
        'adjustments_earning', 'adjustments_deduction', 'net_commission', 'transaction_count',
    ];

    /**
     * What each already-sent slip says now, so a recompute can tell which
     * agents actually have something new to read.
     *
     * @return array<int, string> slip id => fingerprint
     */
    protected function figureSnapshot(CommissionRun $run): array
    {
        return $run->slips()
            ->whereNotNull('notified_at')
            ->get(array_merge(self::COMPARED_FIGURES, ['id']))
            ->mapWithKeys(fn (CommissionSlip $slip) => [$slip->id => $this->fingerprint($slip)])
            ->all();
    }

    protected function fingerprint(CommissionSlip $slip): string
    {
        return collect(self::COMPARED_FIGURES)
            ->map(fn (string $column) => (string) round((float) $slip->getAttribute($column), 4))
            ->implode('|');
    }

    /**
     * Takes back only the slips whose figures moved.
     *
     * @param  array<int, string>  $before
     */
    protected function withdrawChangedSlips(CommissionRun $run, array $before): void
    {
        if ($before === []) {
            return;
        }

        $changed = $run->slips()
            ->whereKey(array_keys($before))
            ->get(array_merge(self::COMPARED_FIGURES, ['id']))
            ->filter(fn (CommissionSlip $slip) => $this->fingerprint($slip) !== $before[$slip->id])
            ->pluck('id');

        if ($changed->isEmpty()) {
            return;
        }

        CommissionSlip::whereIn('id', $changed)->update(['notified_at' => null]);

        $run->log('slips_withdrawn', $changed->count()
            . ' slip(s) changed and were withdrawn — sending again reaches only those agents');
    }

    /**
     * Re-totals one slip after an adjustment was added or removed, without
     * going back to the CRM.
     *
     * The CRM figures and the advance are already written down; only the
     * hand-typed part has moved, so asking the CRM again would be a network
     * call to arrive at the same answer.
     */
    public function refreshSlip(CommissionSlip $slip): CommissionSlip
    {
        $base = round(
            (float) $slip->php_total
            - (float) $slip->card_hold_amount
            - (float) $slip->advance_deduction,
            2,
        );

        $slip->update(['net_commission' => $base]);

        $this->applyAdjustments($slip->fresh());

        return $slip->fresh();
    }

    /**
     * Applies what a person added to the slip by hand, and returns the net.
     *
     * These survive a recompute — everything else on a slip is worked out
     * fresh from the CRM, and a bonus somebody agreed verbally would be lost
     * every time the run was computed again.
     *
     * Net is floored at zero: an agent cannot be made to owe commission. A
     * deduction bigger than the month's commission is the case for a
     * commission advance, which carries properly across runs.
     */
    protected function applyAdjustments(CommissionSlip $slip): float
    {
        $adjustments = $slip->adjustments()->get();

        $earnings = round((float) $adjustments->where('type', 'earning')->sum('amount'), 2);
        $deductions = round((float) $adjustments->where('type', 'deduction')->sum('amount'), 2);

        $net = max(0, round((float) $slip->net_commission + $earnings - $deductions, 2));

        $slip->update([
            'adjustments_earning' => $earnings,
            'adjustments_deduction' => $deductions,
            'net_commission' => $net,
        ]);

        return $net;
    }

    /**
     * Locks the figures.
     *
     * Nothing is sent here. Finalizing says the numbers are right; sending is a
     * second, separate decision, so HR can lock a run and check it before an
     * agent ever sees it.
     */
    public function finalize(CommissionRun $run, ?User $actor = null): CommissionRun
    {
        abort_unless($run->status === 'computed', 422, 'Only a computed run can be finalized.');

        abort_if(
            $run->slips()->whereNull('fetch_error')->doesntExist(),
            422,
            'Every agent failed to read from the CRM. Fix the connection and compute again before finalizing.'
        );

        /*
         * The CRM answered with sales from outside the dates asked for, which
         * means it ignored them and sent the whole month — and the totals it
         * sent cover the whole month with it. Finalizing is what turns those
         * totals into what an agent is paid, so it stops here rather than
         * paying thirty-one days against a ten-day run.
         */
        $strays = $run->salesOutsideThePeriod();

        abort_if($strays->isNotEmpty(), 422, sprintf(
            'The CRM sent %d sale(s) from outside %s — it answered with the whole month, so these figures are not for '
            . 'this period. Run it as a whole month, or have the CRM honour the from and to dates first.',
            $strays->count(),
            $run->periodLabel(),
        ));

        $run->update([
            'status' => 'finalized',
            'finalized_at' => now(),
            'finalized_by_user_id' => $actor?->id,
        ]);

        $run->log('finalized', 'Figures locked');

        $this->tellWhoeverSends($run->refresh(), $actor);

        return $run->refresh();
    }

    /**
     * Tells whoever releases commission slips that this run is ready.
     *
     * Same reasoning as payroll: somebody who may only send has nothing else to
     * do on this screen, so they never open it unprompted. Whoever locked the
     * run is left out — nobody needs telling about their own click.
     */
    protected function tellWhoeverSends(CommissionRun $run, ?User $actor): void
    {
        $pending = $run->slips()->whereNull('notified_at')->whereNull('fetch_error')->count();

        if ($pending === 0) {
            return;
        }

        User::withPermission('commissions.slips.send')
            ->when($actor, fn ($query) => $query->whereKeyNot($actor->id))
            ->get()
            ->each(function (User $user) use ($run, $pending) {
                try {
                    $user->notify(new CommissionReadyToSend($run, $pending));
                } catch (\Throwable $e) {
                    report($e);
                }
            });
    }

    /**
     * Reopens a locked run.
     *
     * Allowed after sending as well, unlike payroll — a commission slip is a
     * statement rather than a payment, so a genuine correction is better
     * reissued than left standing. The reason is recorded.
     *
     * Reopening on its own changes nothing an agent can see; it is recomputing
     * that withdraws the sent slips, because that is the moment the figures
     * actually move.
     */
    public function unlock(CommissionRun $run, User $actor, string $reason): CommissionRun
    {
        abort_unless($run->isFinalized(), 422, 'This run is not locked.');
        abort_if(trim($reason) === '', 422, 'Give a reason for reopening this run.');

        $run->update([
            'status' => 'computed',
            'finalized_at' => null,
            'finalized_by_user_id' => null,
        ]);

        $run->log('reopened', $reason);

        return $run->refresh();
    }

    public function cancel(CommissionRun $run): void
    {
        abort_unless($run->isMutable(), 403, 'A locked run cannot be cancelled.');

        // Give back whatever this run collected, or the agent would still owe
        // it and have no slip showing they had paid.
        $this->advances->reverseForRun($run->id);

        // Cash advances an agent asked to repay out of commission are released
        // the same way, or recomputing would charge them again.
        $this->cashAdvances->reverseForCommissionRun($run->id);

        // Hard-deleted so the month is free for a corrected run — the unique
        // key on the run type and period would otherwise block it forever.
        $run->delete();
    }

    /**
     * Everyone who could be put in a run.
     *
     * The whole roster, so an agent whose frequency has not been set yet can
     * still be added by hand rather than being invisible until someone edits
     * their record.
     *
     * @return Collection<int, Employee>
     */
    public function selectableAgents(): Collection
    {
        return Employee::with(['department', 'position'])
            ->whereNull('separation_date')
            ->orderBy('employee_id')
            ->get();
    }

    /** @return array<string, mixed> */
    protected function slipAttributes(Employee $employee, ?\App\Services\Crm\CommissionSlip $slip, ?string $error): array
    {
        return [
            'employee_snapshot' => [
                'name' => $employee->fullName() ?: $employee->employee_id,
                'employee_id' => $employee->employee_id,
                'department' => $employee->department?->name,
                'position' => $employee->position?->title,
                'phone_name' => $employee->phone_name,
            ],
            'agent_name' => $slip?->agentName ?? ($employee->fullName() ?: $employee->employee_id),
            'team' => $slip?->team ?? $employee->department?->name,
            'work_type' => $slip?->workType ?? $employee->workplace_type,

            // The CRM's answer wins. What HR recorded on the employee is the
            // fallback for a slip that could not be fetched, and the two
            // disagreeing is exactly what the slip page points out.
            'commission_scheme' => $slip?->scheme ?? $employee->commission_scheme,
            'scheme_rules' => $slip?->schemeRules ?: null,

            'mtd' => $slip?->mtd,
            'target' => $slip?->target,
            'mtd_percent' => $slip?->mtdPercent,
            'service_commission' => $slip?->serviceCommission,
            'markup_commission' => $slip?->markupCommission,
            'usd_total' => $slip?->usdTotal,
            'exchange_rate' => $slip?->exchangeRate,
            'php_total' => $slip?->phpTotal,
            'card_hold_percent' => $slip?->cardHoldPercent,
            'card_hold_amount' => $slip?->cardHoldAmount,
            'commission_threshold' => $slip?->threshold,
            'threshold_exempt' => (bool) $slip?->thresholdExempt,
            'threshold_applied' => $slip?->thresholdApplied,
            'net_commission' => $slip?->netCommission,
            'statement_supplied' => (bool) $slip?->statementSupplied,
            'transaction_count' => $slip?->transactions->count() ?? 0,
            'fetch_error' => $error,
        ];
    }
}
