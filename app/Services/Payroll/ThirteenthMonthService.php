<?php

namespace App\Services\Payroll;

use App\Models\Employee;
use App\Models\FinalPay;
use App\Models\PayrollRun;
use App\Models\Payslip;
use App\Models\ThirteenthMonthOpeningBalance;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * The thirteenth month.
 *
 * One twelfth of the basic pay an employee actually earned during the year —
 * "actually earned" being the point: absences and leave without pay already
 * came off basic_earned when each payslip was worked out, so they reduce this
 * too, exactly as the law intends. Overtime, night differential, allowances and
 * cashed-out leave are not basic pay and are deliberately excluded.
 *
 * The year is counted by pay date rather than by the period worked, so the
 * 26 Dec – 10 Jan cutoff belongs to the year it was paid in. That is the
 * convention the BIR form follows.
 */
class ThirteenthMonthService
{
    /**
     * The last pay date a thirteenth month counts, when nothing narrower is
     * asked for: the whole year.
     */
    public function defaultPaidUpTo(int $year): string
    {
        return "{$year}-12-31";
    }

    /**
     * Basic pay this system recorded for an employee in a year, plus whatever
     * HR entered for the months that predate it.
     *
     * $paidUpTo stops the count at a pay date. The thirteenth month is legally
     * due on 24 December, but the second December cutoff only pays on the 30th,
     * so the year's last payroll cannot be settled before the money is owed.
     * Stopping at the end of November lets the run be worked out and paid on
     * time; the December portion is then owed separately. Left null it counts
     * the full year, which is what every past year should use.
     *
     * @return array{system: float, opening: float, total: float}
     */
    public function basicEarnedFor(Employee $employee, int $year, ?string $paidUpTo = null): array
    {
        $cutoff = $paidUpTo ?: $this->defaultPaidUpTo($year);

        $system = (float) Payslip::where('employee_id', $employee->id)
            ->whereHas('payrollRun', fn ($q) => $q
                ->where('run_type', 'regular')
                // Only settled runs count. A draft can still change, and paying
                // a thirteenth month off figures that then move is worse than
                // waiting for the run to be locked.
                ->whereIn('status', ['finalized', 'paid'])
                ->whereYear('pay_date', $year)
                ->whereDate('pay_date', '<=', $cutoff))
            ->sum('basic_earned');

        $opening = (float) ThirteenthMonthOpeningBalance::where('employee_id', $employee->id)
            ->where('for_year', $year)
            ->value('basic_earned');

        return [
            'system' => round($system, 2),
            'opening' => round($opening, 2),
            'total' => round($system + $opening, 2),
        ];
    }

    public function amountFor(Employee $employee, int $year, ?string $paidUpTo = null): float
    {
        return round($this->basicEarnedFor($employee, $year, $paidUpTo)['total'] / 12, 2);
    }

    /**
     * What every eligible employee is owed, for review before anything is paid.
     *
     * @return Collection<int, array<string, mixed>>
     */
    public function preview(int $year, ?string $paidUpTo = null): Collection
    {
        $cutoff = $paidUpTo ?: $this->defaultPaidUpTo($year);
        $settlements = $this->settlementsFor($year, $cutoff);

        return Employee::where('include_in_payroll', true)
            /*
             * Anybody who has left is out. Their thirteenth month belongs in
             * their final pay, and December must not pay it again.
             *
             * Leaving it to Final Pay also keeps the four-month minimum
             * working: a leaver who served less than that is owed nothing, and
             * this run has no such rule, so a leaver reaching it would be paid
             * what company policy says they are not owed.
             *
             * Dated rather than merely "has a last day", because leaving in
             * January does not take back the year just worked. Regular payroll
             * draws the same line in Employee::scopeForPayroll.
             */
            ->where(fn ($query) => $query
                ->whereNull('separation_date')
                ->orWhereDate('separation_date', '>', "{$year}-12-31"))
            ->orderBy('employee_id')
            ->get()
            ->map(function (Employee $employee) use ($year, $cutoff, $settlements) {
                $earned = $this->basicEarnedFor($employee, $year, $cutoff);
                $settled = $settlements->get($employee->id);

                /*
                 * The days worked after a leaver's last cutoff live in the
                 * settlement and in no payslip at all, so the count above
                 * cannot see them. Added back before dividing, or the
                 * deduction below takes off more than was ever counted.
                 */
                $total = round($earned['total'] + ($settled['basic'] ?? 0.0), 2);
                $alreadyPaid = (float) ($settled['paid'] ?? 0.0);

                return [
                    'employee' => $employee,
                    'system' => $earned['system'],
                    'opening' => $earned['opening'],
                    'settled' => $alreadyPaid,
                    // A thirteenth month sitting in a settlement nobody has
                    // released. Not deducted — no money has moved — but this
                    // run is about to pay the same months, so HR has to strike
                    // it from the settlement before releasing it.
                    'settlementPending' => (float) ($settled['pending'] ?? 0.0),
                    'settledOn' => $settled['on'] ?? null,
                    'total' => $total,
                    // Never below zero. A settlement that handed over more than
                    // the year now divides to is not a debt the employee owes
                    // back; it is a figure for a person to look at.
                    'amount' => (float) max(0, round($total / 12 - $alreadyPaid, 2)),
                ];
            })
            // Someone who earned nothing this year is owed nothing, and a row
            // of zeroes on the register only invites the question.
            ->filter(fn (array $row) => $row['amount'] > 0)
            ->values();
    }

    /**
     * What a year's settlements already recorded, by employee.
     *
     * Only reached by somebody who left and came back. A leaver is kept off
     * this run by their separation date, so a settlement normally never meets
     * it; a rehire clears that date, and then the settlement and the register
     * both have a claim on the same year.
     *
     * Hazel is the case that found this. She was settled on 30 October for
     * September and October, rehired on 10 November, and her separation date
     * cleared. The register used to skip anybody holding a settlement at all,
     * so November and December earned her no thirteenth month anywhere — not
     * in the settlement, which had already been worked out, and not in the
     * run, which had dropped her. She was ₱1,742.42 short and nothing in the
     * system said so.
     *
     * Three figures come back.
     *
     * 'basic' is the days worked after her last cutoff. They exist only in the
     * settlement — no payslip was ever written for them — so the year's total
     * has to add them before it divides, released or not. The thirteenth month
     * counts pay earned, and those days were worked whether or not the money
     * has gone out yet.
     *
     * 'paid' is what a settlement has actually handed over, and only a
     * released one has handed over anything. Hazel's was cleared on 30 October
     * and still sat unreleased on 23 December: deducting it would have taken
     * ₱3,712.12 off her December pay against money she has never received.
     * Cleared is a clerk's tick, not a payment.
     *
     * 'pending' is the other side of that — a thirteenth month sitting in a
     * settlement nobody has released. The run is about to pay the same months
     * itself, so the figure is carried out to the register, which warns HR to
     * strike it from the settlement before releasing it.
     *
     * Settlements dated after the run's cutoff are ignored outright rather
     * than half-counted: a run that stopped at November has no business
     * reaching into a December settlement, and the full-year run that follows
     * will pick it up.
     *
     * @return Collection<int, array{basic: float, paid: float, pending: float, on: Carbon}>
     */
    protected function settlementsFor(int $year, string $cutoff): Collection
    {
        $settlements = FinalPay::where('for_year', $year)
            // A cancelled settlement paid nobody and recorded nothing.
            ->where('status', '!=', FinalPay::CANCELLED)
            ->whereDate('separation_date', '<=', $cutoff)
            ->get();

        $released = fn (FinalPay $f) => $f->status === FinalPay::RELEASED && $f->released_on !== null;

        return $settlements
            ->groupBy('employee_id')
            ->map(fn (Collection $group) => [
                'basic' => round((float) $group->sum('unpaid_salary'), 2),
                'paid' => round((float) $group->filter($released)->sum('thirteenth_month'), 2),
                'pending' => round((float) $group->reject($released)->sum('thirteenth_month'), 2),
                'on' => $group->sortByDesc('separation_date')->first()->separation_date,
            ]);
    }

    /**
     * How a thirteenth month payslip was arrived at, payroll by payroll.
     *
     * Built for the employee who asks where the figure came from. The earnings
     * line deliberately says only the amount and the year, which answers what
     * they were paid but not why, so the working goes here instead — as a table
     * they can read against their own payslips rather than a sentence of
     * arithmetic.
     *
     * Read out of the run rather than recomputed. The cutoff comes from the
     * payslip's own snapshot, so a run told to stop counting at the end of
     * November still explains itself as the November run it was, however many
     * payrolls have been finalized since.
     *
     * 'partYear' is why this is shown at all. A run that stopped short has left
     * a month out, and the employee can work that out for themselves against
     * payslips they already hold. Finding a shortfall is a grievance; being
     * told about it with the reason attached is a schedule — so the page says
     * it plainly rather than waiting to be asked.
     *
     * 'differs' is the same honesty one step further on: once a later payroll
     * is finalized the rows no longer add up to what was paid, and the payslip
     * is the payment, so the gap has to be stated.
     *
     * Returns null for anything that is not a thirteenth month payslip.
     *
     * @return array<string, mixed>|null
     */
    public function breakdownFor(Payslip $payslip): ?array
    {
        $run = $payslip->payrollRun;

        if (! $run || $run->run_type !== 'thirteenth_month') {
            return null;
        }

        $year = (int) $run->period_start->format('Y');
        $cutoff = $payslip->employee_snapshot['counted_pay_dates_up_to'] ?? $this->defaultPaidUpTo($year);

        $rows = Payslip::where('employee_id', $payslip->employee_id)
            ->whereHas('payrollRun', fn ($q) => $q
                ->where('run_type', 'regular')
                ->whereIn('status', ['finalized', 'paid'])
                ->whereYear('pay_date', $year)
                ->whereDate('pay_date', '<=', $cutoff))
            ->with('payrollRun')
            ->get()
            ->sortBy(fn (Payslip $p) => $p->payrollRun->pay_date->toDateString())
            ->values();

        $system = round((float) $rows->sum('basic_earned'), 2);

        $opening = round((float) ThirteenthMonthOpeningBalance::where('employee_id', $payslip->employee_id)
            ->where('for_year', $year)
            ->value('basic_earned'), 2);

        // The same adjustment the run itself made, so the working shown to the
        // employee reaches the figure on their payslip rather than flagging it
        // as drift. Only a rehire has one of these.
        $settled = $this->settlementsFor($year, $cutoff)->get($payslip->employee_id);
        $settledBasic = (float) ($settled['basic'] ?? 0.0);
        $settledPaid = (float) ($settled['paid'] ?? 0.0);

        $total = round($system + $opening + $settledBasic, 2);
        $entitlement = round($total / 12, 2);
        $paid = round((float) $payslip->thirteenth_month_pay, 2);
        $wholeYear = $cutoff === $this->defaultPaidUpTo($year);

        return [
            'year' => $year,
            'cutoff' => $cutoff,
            'wholeYear' => $wholeYear,
            'partYear' => ! $wholeYear,
            // The month the count reached, for saying what is covered without
            // making the employee read a date off a cutoff.
            'coveredTo' => Carbon::parse($cutoff),
            'rows' => $rows,
            'system' => $system,
            'opening' => $opening,
            'settledBasic' => $settledBasic,
            'settled' => $settledPaid,
            'settledOn' => $settled['on'] ?? null,
            'total' => $total,
            // What the year divides to, before anything a settlement has
            // already handed over is taken off it.
            'entitlement' => $entitlement,
            'paid' => $paid,
            'differs' => abs((float) max(0, round($entitlement - $settledPaid, 2)) - $paid) >= 0.01,
        ];
    }

    /**
     * The one earnings line a thirteenth month payslip has.
     *
     * Without it the Earnings panel is empty while Gross pay shows a figure,
     * so the slip tells an employee a number and nothing about where it came
     * from.
     *
     * The line states the amount and the year and nothing else. The working
     * behind it is shown separately by breakdownFor(), as a table under the
     * slip, rather than crammed into the label.
     *
     * @param  array<string, mixed>  $row
     */
    protected function writeLine(Payslip $payslip, array $row, string $label): void
    {
        $payslip->lines()->delete();

        $payslip->lines()->create([
            'section' => 'earning',
            'label' => $label,
            'detail' => null,
            'amount' => round((float) $row['amount'], 2),
            'sort_order' => 0,
        ]);
    }

    /**
     * Writes a run's payslips, lines and totals from prepared rows.
     *
     * Shared by the December run and the adjustment that follows it, so the
     * two cannot drift apart in how they record a payment.
     *
     * @param  Collection<int, array<string, mixed>>  $rows
     * @param  array<string, mixed>  $snapshotExtra
     */
    protected function fillRun(
        PayrollRun $run,
        Collection $rows,
        string $lineLabel,
        array $snapshotExtra = [],
        ?User $actor = null,
    ): float {
        $total = 0.0;

        foreach ($rows as $row) {
            $employee = $row['employee'];

            $payslip = Payslip::updateOrCreate(
                ['payroll_run_id' => $run->id, 'employee_id' => $employee->id],
                [
                    'basic_salary' => (float) $employee->basic_salary,
                    // The thirteenth month is not itself basic pay, so
                    // basic_earned stays zero — otherwise next year's
                    // calculation would fold this payment into its own base.
                    'basic_earned' => 0,
                    'basic_pay' => 0,
                    'thirteenth_month_pay' => $row['amount'],
                    'gross_pay' => $row['amount'],
                    'total_deductions' => 0,
                    'net_pay' => $row['amount'],
                    'employee_snapshot' => array_merge([
                        'name' => $employee->fullName() ?: $employee->employee_id,
                        'employee_id' => $employee->employee_id,
                        'department' => $employee->department?->name,
                        'position' => $employee->position?->title,
                        'basic_earned_for_year' => $row['total'],
                    ], $snapshotExtra),
                ]
            );

            $this->writeLine($payslip, $row, $lineLabel);

            $total += $row['amount'];
        }

        // Payslips no longer owed anything — an employee removed from
        // payroll since the last generate — must not linger.
        $run->payslips()
            ->whereNotIn('employee_id', $rows->pluck('employee.id'))
            ->get()
            ->each(fn (Payslip $p) => $p->delete());

        $total = round($total, 2);

        $run->update([
            'status' => 'computed',
            'computed_at' => now(),
            'computed_by_user_id' => $actor?->id,
            'employee_count' => $rows->count(),
            'total_gross' => $total,
            'total_deductions' => 0,
            'total_net' => $total,
        ]);

        return $total;
    }

    /**
     * Creates the thirteenth month run and its payslips.
     *
     * A run of its own rather than a line on a regular payslip: it is paid on
     * its own schedule, reported separately, and taxed differently above the
     * exempt threshold. Folding it into a cutoff would make all three harder.
     */
    public function generate(int $year, ?User $actor = null, ?string $paidUpTo = null): PayrollRun
    {
        $cutoff = $paidUpTo ?: $this->defaultPaidUpTo($year);

        $rows = $this->preview($year, $cutoff);

        abort_if($rows->isEmpty(), 422, 'No employee has any basic pay recorded for ' . $year . '.');

        return DB::transaction(function () use ($year, $rows, $actor, $cutoff) {
            /*
             * Looked up by date rather than with firstOrCreate.
             *
             * period_start is cast to a date and stored with a midnight time.
             * firstOrCreate matches on the raw value, so "2026-01-01" never
             * equals "2026-01-01 00:00:00" and the second Rebuild tries to
             * insert a run that already exists — straight into the unique key
             * on run_type and period. MySQL hides this by coercing the string;
             * SQLite does not, and the fix is the same either way.
             */
            $run = PayrollRun::where('run_type', 'thirteenth_month')
                ->whereDate('period_start', "{$year}-01-01")
                ->whereDate('period_end', "{$year}-12-31")
                ->first();

            $opened = $run === null;

            $run ??= PayrollRun::create([
                'run_type' => 'thirteenth_month',
                'period_start' => "{$year}-01-01",
                'period_end' => "{$year}-12-31",
                'cutoff' => null,
                'pay_date' => "{$year}-12-15",
                'status' => 'draft',
            ]);

            abort_unless($run->isMutable(), 403, 'The ' . $year . ' thirteenth month run is already locked.');

            if ($opened) {
                $run->log('opened', 'Thirteenth month for ' . $year);
            }

            $total = $this->fillRun(
                $run,
                $rows,
                '13th month pay ' . $year,
                // Which payslips the figure was drawn from. Without it a run
                // worked out before the year's last payroll is
                // indistinguishable from a full-year one, and nobody can
                // later tell what is still owed.
                ['counted_pay_dates_up_to' => $cutoff],
                $actor,
            );

            $run->log('computed', $rows->count() . ' employee(s), ₱' . number_format($total, 2)
                . ($cutoff === $this->defaultPaidUpTo($year)
                    ? ''
                    : ' — counting pay dates up to ' . Carbon::parse($cutoff)->format('M j, Y') . ' only'));

            return $run->fresh();
        });
    }

    /**
     * What an employee has already been handed for a year's thirteenth month.
     *
     * Read by Final Pay, so that somebody who leaves after the December run
     * has already paid them is not paid for the same year a second time on
     * their way out. A cancelled run paid nobody, so it does not count.
     */
    public function alreadyPaidFor(Employee $employee, int $year): float
    {
        $paid = Payslip::where('employee_id', $employee->id)
            ->whereHas('payrollRun', fn ($q) => $q
                ->where('run_type', 'thirteenth_month')
                ->whereYear('period_start', $year)
                ->where('status', '!=', 'cancelled'))
            ->sum('thirteenth_month_pay');

        return round((float) $paid, 2);
    }
}
