<?php

namespace App\Services\Payroll;

use App\Models\Employee;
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
        /*
         * Anybody settled on leaving is left out: their thirteenth month was
         * paid with their final pay, and December must not pay it again.
         */
        $settled = \App\Models\FinalPay::where('for_year', $year)
            ->where('status', '!=', \App\Models\FinalPay::CANCELLED)
            ->pluck('employee_id');

        return Employee::where('include_in_payroll', true)
            ->whereNotIn('id', $settled)
            /*
             * And anybody who has left, settled or not.
             *
             * The check above only catches people whose final pay has already
             * been prepared. Somebody terminated last month whose settlement
             * is still to be worked out was landing in the December run, which
             * is wrong twice over: Final Pay computes their thirteenth month
             * again, so they are paid for the same months a second time, and
             * the December run has no four-month minimum, so it pays a leaver
             * the company policy says is owed nothing.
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
            ->map(function (Employee $employee) use ($year, $paidUpTo) {
                $earned = $this->basicEarnedFor($employee, $year, $paidUpTo);

                return [
                    'employee' => $employee,
                    'system' => $earned['system'],
                    'opening' => $earned['opening'],
                    'total' => $earned['total'],
                    'amount' => round($earned['total'] / 12, 2),
                ];
            })
            // Someone who earned nothing this year is owed nothing, and a row
            // of zeroes on the register only invites the question.
            ->filter(fn (array $row) => $row['amount'] > 0)
            ->values();
    }

    /**
     * The one earnings line a thirteenth month payslip has.
     *
     * Without it the Earnings panel is empty while Gross pay shows a figure,
     * so the slip tells an employee a number and nothing about where it came
     * from.
     *
     * The line states the amount and the year and nothing else. The working
     * behind it — the base, and how far the count reached — is kept on the
     * run's log and in each payslip snapshot, where HR can find it, rather
     * than on the slip the employee reads.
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
     * Every thirteenth month run for a year, newest first.
     *
     * @return Collection<int, PayrollRun>
     */
    public function runsFor(int $year): Collection
    {
        return PayrollRun::where('run_type', 'thirteenth_month')
            ->whereYear('period_start', $year)
            ->where('status', '!=', 'cancelled')
            ->orderByDesc('id')
            ->get();
    }

    /**
     * What an employee has already been handed for a year's thirteenth month.
     *
     * A cancelled run paid nobody, so it does not count. $excluding leaves a
     * run out of the sum — the adjustment run rebuilding itself must not
     * subtract its own previous working and shrink to nothing.
     */
    public function alreadyPaidFor(Employee $employee, int $year, ?PayrollRun $excluding = null): float
    {
        $paid = Payslip::where('employee_id', $employee->id)
            ->whereHas('payrollRun', fn ($q) => $q
                ->where('run_type', 'thirteenth_month')
                ->whereYear('period_start', $year)
                ->where('status', '!=', 'cancelled')
                ->when($excluding, fn ($q) => $q->whereKeyNot($excluding->id)))
            ->sum('thirteenth_month_pay');

        return round((float) $paid, 2);
    }

    /**
     * What is still owed on a year's thirteenth month.
     *
     * The December run has to be paid by the 24th, but the last payroll of
     * the year only pays on the 30th, so the run is settled on an incomplete
     * base and the rest falls due afterwards.
     *
     * Worked out as the full year's entitlement less whatever has already
     * been handed over, rather than by counting December on its own. That way
     * a corrected opening balance, an employee missed by the first run, or a
     * December payroll finalized late all come out right, and nobody can be
     * paid the same month twice.
     *
     * @return Collection<int, array<string, mixed>>
     */
    public function topUpPreview(int $year, ?PayrollRun $excluding = null): Collection
    {
        return $this->preview($year)
            ->map(function (array $row) use ($year, $excluding) {
                $paid = $this->alreadyPaidFor($row['employee'], $year, $excluding);

                // array_merge, not the + operator: + keeps the left-hand
                // value for a key that already exists, so 'amount' would
                // stay the full entitlement and everyone would be paid twice.
                return array_merge($row, [
                    'paid' => $paid,
                    'entitlement' => $row['amount'],
                    'amount' => round($row['amount'] - $paid, 2),
                ]);
            })
            // Somebody already paid in full is owed nothing, and a run must
            // never carry a negative line — that would claw money back
            // through a payslip, which is not what this is for.
            ->filter(fn (array $row) => $row['amount'] > 0)
            ->values();
    }

    /**
     * Creates the run that settles the rest of a year's thirteenth month.
     *
     * A run of its own rather than a rebuild of the December one, because
     * that run is paid and locked — and because the employee is receiving a
     * second payment and should get a second slip saying so.
     *
     * Its period is December alone, which both keeps it clear of the unique
     * key on run type and period and says plainly what it is for: the part of
     * the year the December run could not wait for.
     */
    public function generateTopUp(int $year, ?User $actor = null): PayrollRun
    {
        return DB::transaction(function () use ($year, $actor) {
            $run = PayrollRun::where('run_type', 'thirteenth_month')
                ->whereDate('period_start', "{$year}-12-01")
                ->whereDate('period_end', "{$year}-12-31")
                ->first();

            // Its own figures are left out of what counts as already paid, or
            // a rebuild would subtract them and settle on zero.
            $rows = $this->topUpPreview($year, $run);

            abort_if($rows->isEmpty(), 422, 'Nothing further is owed on the ' . $year . ' thirteenth month.');

            $opened = $run === null;

            $run ??= PayrollRun::create([
                'run_type' => 'thirteenth_month',
                'period_start' => "{$year}-12-01",
                'period_end' => "{$year}-12-31",
                'cutoff' => null,
                'pay_date' => now()->toDateString(),
                'status' => 'draft',
            ]);

            abort_unless($run->isMutable(), 403, 'The ' . $year . ' thirteenth month adjustment is already locked.');

            if ($opened) {
                $run->log('opened', 'Thirteenth month adjustment for ' . $year);
            }

            $total = $this->fillRun(
                $run,
                $rows,
                '13th month pay ' . $year . ' — adjustment',
                ['counted_pay_dates_up_to' => $this->defaultPaidUpTo($year)],
                $actor,
            );

            $run->log('computed', $rows->count() . ' employee(s), ₱' . number_format($total, 2)
                . ' — the rest of the ' . $year . ' thirteenth month');

            return $run->fresh();
        });
    }
}
