<?php

namespace Tests\Feature;

use App\Models\AttendanceDay;
use App\Models\Employee;
use App\Models\User;
use App\Models\WorkSchedule;
use App\Services\Attendance\AttendanceCorrectionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Night shifts in the DTR, and the two faults that reached a payslip.
 *
 * Both came from the same gap: a shift running 22:00 to 07:00 spans two
 * dates, the edit form offers a plain clock time, and nothing decided which
 * date the time belonged to. Joseph Ryan EMP-4163 was charged 1440 minutes of
 * undertime — a full day — for a clock-out stamped on the wrong date, and
 * Celjoy EMP-5955 booked a 21-hour shift from a PM typed for an AM.
 */
class NightShiftDtrTest extends TestCase
{
    use RefreshDatabase;

    protected Employee $employee;

    protected WorkSchedule $schedule;

    protected AttendanceCorrectionService $service;

    protected function setUp(): void
    {
        parent::setUp();

        // The real roster both of them are on.
        $this->schedule = WorkSchedule::factory()->create([
            'start_time' => '22:00:00',
            'end_time' => '07:00:00',
        ]);

        $this->employee = Employee::factory()->create();

        $this->employee->scheduleAssignments()->create([
            'work_schedule_id' => $this->schedule->id,
            'effective_start_date' => '2026-01-01',
            'effective_end_date' => null,
        ]);

        $this->service = new AttendanceCorrectionService;
    }

    protected function correct(?string $in, ?string $out, string $date = '2026-12-10'): AttendanceDay
    {
        return $this->service->apply(
            $this->employee,
            $date,
            $in,
            $out,
            'Correcting the shift.',
            User::factory()->create(),
        );
    }

    /* ------------------------------------------- stamping the right date */

    #[Test]
    public function an_after_midnight_arrival_lands_on_the_morning_after(): void
    {
        // Joseph's 12-10 row exactly: typed as 02:02, it meant two in the
        // morning on the 11th, not a time twenty hours before his shift began.
        $day = $this->correct('02:02', '07:00');

        $this->assertSame('2026-12-11 02:02', $day->time_in->format('Y-m-d H:i'));
        $this->assertSame('2026-12-11 07:00', $day->time_out->format('Y-m-d H:i'));
    }

    #[Test]
    public function arriving_early_still_belongs_to_tonight(): void
    {
        /*
         * The case a plain "before the start, so tomorrow" rule would ruin.
         * Celjoy clocks in at 21:50 most nights — ten minutes early, not
         * twenty-three hours and fifty minutes early.
         */
        $day = $this->correct('21:50', '07:00');

        $this->assertSame('2026-12-10 21:50', $day->time_in->format('Y-m-d H:i'));
        $this->assertSame('2026-12-11 07:00', $day->time_out->format('Y-m-d H:i'));
    }

    #[Test]
    public function an_ordinary_night_is_unchanged(): void
    {
        $day = $this->correct('22:00', '07:00');

        $this->assertSame('2026-12-10 22:00', $day->time_in->format('Y-m-d H:i'));
        $this->assertSame('2026-12-11 07:00', $day->time_out->format('Y-m-d H:i'));
    }

    #[Test]
    public function working_past_the_end_still_lands_right(): void
    {
        $day = $this->correct('22:09', '08:05');

        $this->assertSame('2026-12-10 22:09', $day->time_in->format('Y-m-d H:i'));
        $this->assertSame('2026-12-11 08:05', $day->time_out->format('Y-m-d H:i'));
    }

    #[Test]
    public function a_day_shift_is_left_exactly_as_it_was(): void
    {
        $schedule = WorkSchedule::factory()->create([
            'start_time' => '09:00:00',
            'end_time' => '18:00:00',
        ]);

        $employee = Employee::factory()->create();

        $employee->scheduleAssignments()->create([
            'work_schedule_id' => $schedule->id,
            'effective_start_date' => '2026-01-01',
            'effective_end_date' => null,
        ]);

        $day = $this->service->apply(
            $employee,
            '2026-12-10',
            '08:45',
            '18:10',
            'Ordinary day.',
            User::factory()->create(),
        );

        $this->assertSame('2026-12-10 08:45', $day->time_in->format('Y-m-d H:i'));
        $this->assertSame('2026-12-10 18:10', $day->time_out->format('Y-m-d H:i'));
    }

    /* ------------------------------------------ refusing the 21-hour shift */

    #[Test]
    public function a_pm_typed_for_an_am_is_refused(): void
    {
        // Celjoy's 19.8 hours. 21:50 to 19:00 rolls to the next evening and
        // books twenty-one hours against a nine-hour roster.
        $this->expectException(ValidationException::class);

        $this->correct('21:50', '19:00');
    }

    #[Test]
    public function the_refusal_says_what_to_look_at(): void
    {
        try {
            $this->correct('21:50', '19:00');
            $this->fail('A 21-hour shift should not have been accepted.');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('21 hours 10 minutes', $e->errors()['timeOut'][0]);
            $this->assertStringContainsString('AM and PM', $e->errors()['timeOut'][0]);
        }
    }

    #[Test]
    public function generous_overtime_is_still_allowed(): void
    {
        // Doubling the roster is permitted; only a figure a typo produces is
        // not. Refusing real overtime would push people back to guessing.
        $day = $this->correct('22:00', '15:00');

        $this->assertSame('2026-12-11 15:00', $day->time_out->format('Y-m-d H:i'));
    }

    /* -------------------------------------------- undertime stays sane */

    #[Test]
    public function a_clock_out_before_the_shift_began_is_not_undertime(): void
    {
        /*
         * Joseph's row as it stands on the server. Rows already saved are not
         * rewritten by the fix above, so the calculation itself has to refuse
         * to charge for one: 1440 minutes is more undertime than his shift has
         * minutes in it, and it cost him ₱2,727.27.
         */
        $day = AttendanceDay::factory()->create([
            'employee_id' => $this->employee->id,
            'work_date' => '2026-12-10',
            'time_in' => '2026-12-10 02:02',
            'time_out' => '2026-12-10 07:00',
        ]);

        $this->assertSame(0, $day->undertimeMinutes());
    }

    #[Test]
    public function undertime_can_never_exceed_the_shift(): void
    {
        $day = AttendanceDay::factory()->create([
            'employee_id' => $this->employee->id,
            'work_date' => '2026-12-10',
            'time_in' => '2026-12-10 22:00',
            'time_out' => '2026-12-10 22:30',
        ]);

        // Half an hour into a nine-hour shift: 510 short, and never above 540.
        $this->assertSame(510, $day->undertimeMinutes());
    }

    #[Test]
    public function leaving_early_is_still_counted(): void
    {
        // The fix must not quietly stop measuring real undertime.
        $day = AttendanceDay::factory()->create([
            'employee_id' => $this->employee->id,
            'work_date' => '2026-12-10',
            'time_in' => '2026-12-10 22:00',
            'time_out' => '2026-12-11 05:00',
        ]);

        $this->assertSame(120, $day->undertimeMinutes());
    }

    #[Test]
    public function a_full_night_has_none(): void
    {
        $day = AttendanceDay::factory()->create([
            'employee_id' => $this->employee->id,
            'work_date' => '2026-12-10',
            'time_in' => '2026-12-10 22:00',
            'time_out' => '2026-12-11 07:00',
        ]);

        $this->assertSame(0, $day->undertimeMinutes());
    }
}
