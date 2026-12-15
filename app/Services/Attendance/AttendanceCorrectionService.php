<?php

namespace App\Services\Attendance;

use App\Models\AttendanceBreak;
use App\Models\AttendanceCorrection;
use App\Models\AttendanceDay;
use App\Models\Employee;
use App\Models\PayrollRun;
use App\Models\User;
use App\Models\WorkSchedule;
use App\Services\Concerns\SerialisesConcurrentWrites;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * HR correcting a day somebody clocked wrongly.
 *
 * The case this was built for: an employee tapped Time In and Time Out within
 * a minute of each other early in the morning. One row exists per employee per
 * day, and the punch clock refuses to reopen a day that already has a time out,
 * so they were locked out of their own shift for the rest of the day and the
 * day would have been paid as zero hours worked.
 *
 * Two rules hold here. A day inside a finalised or paid payroll run cannot be
 * touched at all — that money is already out, and a correction belongs on the
 * next run as an adjustment rather than as a quiet rewrite of a payslip
 * somebody is holding. And every change that does go through is recorded with
 * its previous values, because attendance decides pay and an untraceable edit
 * is a dispute waiting to happen.
 */
class AttendanceCorrectionService
{
    use SerialisesConcurrentWrites;

    /**
     * Applies a correction to one day, creating the row if it never existed.
     *
     * $timeIn and $timeOut are wall-clock times ("21:00"), or null to clear.
     * Clearing the time out is what reopens a day for punching.
     */
    public function apply(
        Employee $employee,
        Carbon|string $workDate,
        ?string $timeIn,
        ?string $timeOut,
        string $reason,
        User $actor,
        ?array $breaks = null,
    ): AttendanceDay {
        $date = Carbon::parse($workDate)->startOfDay();

        $this->guardAgainstSettledPayroll($date);

        $schedule = $employee->scheduleAssignmentForDate($date)?->workSchedule;

        $in = $this->moment($date, $timeIn, $schedule, 'start');
        $out = $this->moment($date, $timeOut, $schedule, 'end');

        /*
         * A shift ending before it started is a night shift that ran past
         * midnight, not a mistake. Ending on the same clock time is, though —
         * that would be a zero-length shift somebody typed by accident.
         */
        if ($in && $out && $out->lessThanOrEqualTo($in)) {
            $out->addDay();
        }

        $this->guardAgainstAnImpossibleShift($in, $out, $schedule);

        if ($out && ! $in) {
            throw ValidationException::withMessages([
                'timeOut' => 'Set a time in before setting a time out.',
            ]);
        }

        return DB::transaction(function () use ($employee, $date, $in, $out, $reason, $actor, $breaks) {
            $this->lockEmployee($employee);

            // Re-read inside the lock: the employee may have punched between
            // the form being opened and this being saved.
            $day = AttendanceDay::query()
                ->where('employee_id', $employee->id)
                ->whereDate('work_date', $date)
                ->lockForUpdate()
                ->first();

            $before = [
                'time_in' => $day?->time_in?->toDateTimeString(),
                'time_out' => $day?->time_out?->toDateTimeString(),
                'break_minutes' => $day?->totalBreakMinutes(),
                'breaks' => $this->describeBreaks($day),
            ];

            if ($day) {
                $day->update(['time_in' => $in, 'time_out' => $out]);
            } else {
                $day = AttendanceDay::create([
                    'employee_id' => $employee->id,
                    'work_date' => $date->toDateString(),
                    'time_in' => $in,
                    'time_out' => $out,
                ]);
            }

            if ($breaks !== null) {
                $this->setBreaks($day, $breaks);
            }

            $day->load('breaks');

            $after = [
                'time_in' => $in?->toDateTimeString(),
                'time_out' => $out?->toDateTimeString(),
                'break_minutes' => $day->totalBreakMinutes(),
                'breaks' => $this->describeBreaks($day),
            ];

            // Nothing moved, so there is nothing worth recording. Writing a
            // correction here would bury the real ones in noise.
            if ($before !== $after) {
                AttendanceCorrection::create([
                    'attendance_day_id' => $day->id,
                    'employee_id' => $employee->id,
                    'work_date' => $date->toDateString(),
                    'user_id' => $actor->id,
                    'before' => $before,
                    'after' => $after,
                    'reason' => $reason,
                ]);
            }

            return $day->fresh();
        });
    }

    /**
     * Replaces the day's breaks with the ones HR typed.
     *
     * Times, not a total, because times are what anybody actually knows: "she
     * went on break at one and came back at two". A total asks HR to do
     * arithmetic on somebody's pay, which is how the wrong figure gets typed.
     *
     * A list rather than one pair, because the schedules here carry a lunch and
     * a coffee break — collapsing a day to a single stretch would silently lose
     * the other one and hand the employee back time they did not work.
     *
     * Break rows stay the single source of truth, so totalBreakMinutes(),
     * overBreakMinutes() and workedMinutes() carry on untouched. An override
     * column on the day would mean two places disagreeing about the same fact
     * and payroll having to pick one.
     *
     * @param  list<array{start: ?string, end: ?string}>  $breaks
     */
    protected function setBreaks(AttendanceDay $day, array $breaks): void
    {
        // Deleted one at a time rather than in a single query, so the lock
        // observer still gets its say on each row.
        $day->breaks()->get()->each->delete();

        $shiftStart = $day->time_in;

        foreach ($breaks as $break) {
            $start = $this->breakMoment($day->work_date, $shiftStart, $break['start'] ?? null);

            if ($start === null) {
                continue;
            }

            $end = $this->breakMoment($day->work_date, $shiftStart, $break['end'] ?? null);

            // A break that ends before it starts crossed midnight, the same way
            // a night shift does.
            if ($end && $end->lessThanOrEqualTo($start)) {
                $end->addDay();
            }

            $day->breaks()->create([
                // An unrecognised kind is stored as none rather than refused:
                // the times are what decide pay, and losing a correction over
                // a label would be the wrong trade.
                'kind' => AttendanceBreak::isKind($break['kind'] ?? null) ? $break['kind'] : null,
                'break_start' => $start,
                // Left open when there is no end time — which is what an
                // employee still on break looks like, and HR may be correcting
                // the start of one that is genuinely still running.
                'break_end' => $end,
            ]);
        }
    }

    /**
     * A wall-clock time placed on the right calendar day.
     *
     * The subtlety is the night shift. A break at 01:00 on a shift that began
     * at 21:53 belongs to the following morning, not to thirteen hours before
     * the employee arrived — which would price the break as negative and the
     * day as far longer than it was.
     */
    protected function breakMoment(Carbon|string $date, ?Carbon $shiftStart, ?string $time): ?Carbon
    {
        if (blank($time)) {
            return null;
        }

        [$hour, $minute] = array_pad(explode(':', $time), 2, '0');

        $moment = Carbon::parse($date)->startOfDay()->setTime((int) $hour, (int) $minute);

        if ($shiftStart && $moment->lessThan($shiftStart)) {
            $moment->addDay();
        }

        return $moment;
    }

    /**
     * The day's breaks as plain times, for the correction record.
     *
     * @return list<array{start: string, end: ?string}>
     */
    protected function describeBreaks(?AttendanceDay $day): array
    {
        if (! $day) {
            return [];
        }

        return $day->breaks
            ->map(fn ($break) => [
                'kind' => $break->kind,
                'start' => $break->break_start->format('H:i'),
                'end' => $break->break_end?->format('H:i'),
            ])
            ->values()
            ->all();
    }

    /**
     * Clears the time out so the person can carry on punching.
     *
     * The narrow fix for the common case, kept separate because it is the one
     * HR will reach for in a hurry and it needs no times typed in.
     */
    public function reopen(AttendanceDay $day, string $reason, User $actor): AttendanceDay
    {
        return $this->apply(
            $day->employee,
            $day->work_date,
            $day->time_in?->format('H:i'),
            null,
            $reason,
            $actor,
        );
    }

    /**
     * Whether a date is inside a payroll run that has been finalised or paid.
     */
    public function isSettled(Carbon|string $date): bool
    {
        $on = Carbon::parse($date)->startOfDay();

        return PayrollRun::query()->settledOver($on, $on)->exists();
    }

    protected function guardAgainstSettledPayroll(Carbon $date): void
    {
        if (! $this->isSettled($date)) {
            return;
        }

        throw ValidationException::withMessages([
            'workDate' => 'That date is inside a payroll run that has already been finalised. '
                . 'Correct it on the next run as an adjustment instead.',
        ]);
    }

    /** Turns "21:00" on a work date into a full moment, or null. */
    /**
     * The moment a typed time refers to, which on a night shift is not always
     * the work date.
     *
     * A 22:00-07:00 shift filed under Tuesday runs into Wednesday morning, so
     * "02:02" typed against Tuesday means two in the morning on Wednesday. The
     * form offers a plain clock time and cannot say which, and stamping
     * everything on the work date is what put a clock-out a full day before
     * its own shift ended — read downstream as 1440 minutes of undertime and
     * deducted from a night worker's pay.
     *
     * Settled the way the punch clock settles it: the nearest scheduled start
     * wins, and the clock-out is measured against the scheduled end the same
     * way. Nearest rather than simply "before the start", because people
     * arrive early — 21:50 against a 22:00 start is ten minutes early tonight,
     * not twenty-three hours early tomorrow.
     *
     * Day shifts are untouched. There is no ambiguity to settle when the shift
     * begins and ends on one date.
     */
    protected function moment(
        Carbon $date,
        ?string $time,
        ?WorkSchedule $schedule = null,
        string $against = 'start',
    ): ?Carbon {
        if (blank($time)) {
            return null;
        }

        $moment = Carbon::parse($date->toDateString() . ' ' . $time);

        if (! $schedule?->crossesMidnight()) {
            return $moment;
        }

        $anchor = Carbon::parse(
            $date->toDateString() . ' ' . $schedule->start_time->format('H:i:s')
        );

        if ($against === 'end') {
            $anchor = Carbon::parse(
                $date->toDateString() . ' ' . $schedule->end_time->format('H:i:s')
            )->addDay();
        }

        $tomorrow = $moment->copy()->addDay();

        return abs($tomorrow->diffInMinutes($anchor)) < abs($moment->diffInMinutes($anchor))
            ? $tomorrow
            : $moment;
    }

    /**
     * Refuses a shift far longer than the one the person is rostered for.
     *
     * The mistake this catches is typing PM for AM on a night shift: 21:50 to
     * 19:00 looks like a shift ending before it started, so it rolls to the
     * next day and books twenty-one hours. Nothing downstream questions it,
     * and it reached a payslip as 19.8 hours worked.
     *
     * Generous on purpose — overtime is real and doubling the roster is still
     * allowed. What it will not accept is a figure only a typo produces.
     */
    protected function guardAgainstAnImpossibleShift(?Carbon $in, ?Carbon $out, ?WorkSchedule $schedule): void
    {
        if (! $in || ! $out || ! $schedule) {
            return;
        }

        $scheduled = $this->scheduledMinutes($schedule);
        $worked = (int) floor($in->diffInMinutes($out));

        if ($worked <= max($scheduled * 2, $scheduled + 240)) {
            return;
        }

        throw ValidationException::withMessages([
            'timeOut' => sprintf(
                'That is %s against a %s shift. Check the AM and PM — a night shift ending at 7 PM instead of 7 AM is what usually causes this.',
                $this->readableHours($worked),
                $this->readableHours($scheduled),
            ),
        ]);
    }

    protected function scheduledMinutes(WorkSchedule $schedule): int
    {
        $start = Carbon::parse('2000-01-01 ' . $schedule->start_time->format('H:i:s'));
        $end = Carbon::parse('2000-01-01 ' . $schedule->end_time->format('H:i:s'));

        if ($schedule->crossesMidnight()) {
            $end->addDay();
        }

        return (int) floor($start->diffInMinutes($end));
    }

    protected function readableHours(int $minutes): string
    {
        $hours = intdiv($minutes, 60);
        $rest = $minutes % 60;

        return $rest === 0 ? "{$hours} hours" : "{$hours} hours {$rest} minutes";
    }
}
