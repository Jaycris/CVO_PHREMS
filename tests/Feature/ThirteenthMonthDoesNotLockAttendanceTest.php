<?php

namespace Tests\Feature;

use App\Models\AttendanceBreak;
use App\Models\AttendanceDay;
use App\Models\Employee;
use App\Models\PayrollRun;
use App\Models\User;
use App\Models\WorkSchedule;
use App\Services\Attendance\AttendanceCorrectionService;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Finalizing the thirteenth month must not stop the company clocking in.
 *
 * Live on 22 December 2026. The 2026 thirteenth month run was finalized, and a
 * thirteenth month run covers the whole calendar year — period_start 1 January,
 * period_end 31 December. The attendance lock asked only whether a finalized
 * run covered the date, without asking what kind of run it was, so from that
 * moment every single date in 2026 sat inside a settled period.
 *
 * The result was total: nobody could time in, time out, start or end a break,
 * and HR could not correct a day either. The first report was an employee on
 * the night shift at ten past ten, met with
 *
 *     Payroll for Jan 1 – Dec 31, 2026 is already finalized. Attendance for
 *     that period cannot be changed — put the correction on the next payroll
 *     instead.
 *
 * The lock itself is right and stays. What was wrong is which runs arm it: a
 * thirteenth month is computed from the basic pay already sitting on finalized
 * payslips, never from attendance rows, so no correction to a punch can put it
 * out of step with its own workings. Only runs computed from attendance — the
 * regular cutoffs — have anything to protect.
 */
class ThirteenthMonthDoesNotLockAttendanceTest extends TestCase
{
    use RefreshDatabase;

    protected Employee $employee;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RoleSeeder::class);

        $user = User::factory()->create();
        $user->assignRole('Employee');

        $this->employee = Employee::factory()->create([
            'user_id' => $user->id,
            'tracks_attendance' => true,
        ]);

        $this->employee->assignSchedule(
            WorkSchedule::factory()->create(['start_time' => '22:00', 'end_time' => '06:00']),
            '2020-01-01',
        );

        $this->actingAs($user);
    }

    /** The run as ThirteenthMonthService writes it: the whole year, finalized. */
    protected function finalizedThirteenthMonth(int $year = 2026): PayrollRun
    {
        return PayrollRun::create([
            'run_type' => 'thirteenth_month',
            'period_start' => "{$year}-01-01",
            'period_end' => "{$year}-12-31",
            'pay_date' => "{$year}-12-24",
            'status' => 'finalized',
        ]);
    }

    protected function clock(): \Livewire\Features\SupportTesting\Testable
    {
        return Livewire::test('attendance.punch-clock');
    }

    #[Test]
    public function an_employee_can_still_time_in(): void
    {
        $this->finalizedThirteenthMonth();
        $this->travelTo(Carbon::parse('2026-12-22 22:10:00'));

        $this->clock()->call('timeIn')->assertSet('errorMessage', null);

        $this->assertTrue(
            AttendanceDay::where('employee_id', $this->employee->id)
                ->whereDate('work_date', '2026-12-22')
                ->exists(),
            'The shift was never opened — the thirteenth month run is still locking attendance.',
        );
    }

    #[Test]
    public function an_employee_can_still_time_out(): void
    {
        $this->finalizedThirteenthMonth();

        $this->travelTo(Carbon::parse('2026-12-22 22:10:00'));
        $this->clock()->call('timeIn');

        $this->travelTo(Carbon::parse('2026-12-23 06:00:00'));
        $this->clock()->call('timeOut')->assertSet('errorMessage', null);

        $this->assertNotNull(
            AttendanceDay::whereDate('work_date', '2026-12-22')->sole()->time_out,
            'The shift could not be closed, so payroll cannot measure the day.',
        );
    }

    #[Test]
    public function an_employee_can_still_take_a_break(): void
    {
        // Breaks are guarded separately, and they move the over-break minutes,
        // so they were locked out by the same fault.
        $this->finalizedThirteenthMonth();

        $this->travelTo(Carbon::parse('2026-12-22 22:10:00'));
        $this->clock()->call('timeIn');

        $this->travelTo(Carbon::parse('2026-12-23 01:00:00'));
        $this->clock()->call('startBreak', AttendanceBreak::COFFEE)->assertSet('errorMessage', null);

        $this->travelTo(Carbon::parse('2026-12-23 01:15:00'));
        $this->clock()->call('endBreak')->assertSet('errorMessage', null);

        $this->assertSame(15, AttendanceDay::whereDate('work_date', '2026-12-22')->sole()->totalBreakMinutes());
    }

    #[Test]
    public function hr_can_still_correct_a_day(): void
    {
        $this->finalizedThirteenthMonth();

        AttendanceDay::create([
            'employee_id' => $this->employee->id,
            'work_date' => '2026-12-20',
            'time_in' => '2026-12-20 22:03:00',
            'time_out' => '2026-12-20 22:04:00',
        ]);

        $hr = User::factory()->create();

        $day = app(AttendanceCorrectionService::class)->apply(
            $this->employee,
            '2026-12-20',
            '22:03',
            '06:00',
            'Clocked out by accident a minute after clocking in.',
            $hr,
        );

        $this->assertSame('2026-12-21 06:00:00', $day->time_out->toDateTimeString());
    }

    #[Test]
    public function a_finalized_regular_run_still_locks_its_own_cutoff(): void
    {
        // The guard has to keep doing its real job. This is the run whose
        // payslips were computed from these very attendance rows.
        PayrollRun::create([
            'run_type' => 'regular',
            'cutoff' => 'first',
            'period_start' => '2026-11-26',
            'period_end' => '2026-12-10',
            'pay_date' => '2026-12-15',
            'status' => 'paid',
        ]);

        $this->expectException(\RuntimeException::class);

        AttendanceDay::create([
            'employee_id' => $this->employee->id,
            'work_date' => '2026-12-01',
            'time_in' => '2026-12-01 22:00:00',
        ]);
    }

    #[Test]
    public function a_regular_run_inside_the_thirteenth_month_year_still_locks(): void
    {
        // Both runs cover 1 December. The thirteenth month must not be what
        // refuses it, but the regular cutoff still must.
        $this->finalizedThirteenthMonth();

        PayrollRun::create([
            'run_type' => 'regular',
            'cutoff' => 'first',
            'period_start' => '2026-11-26',
            'period_end' => '2026-12-10',
            'pay_date' => '2026-12-15',
            'status' => 'paid',
        ]);

        $this->assertTrue(
            app(AttendanceCorrectionService::class)->isSettled('2026-12-01'),
            'A paid regular cutoff stopped locking its own attendance.',
        );

        $this->assertFalse(
            app(AttendanceCorrectionService::class)->isSettled('2026-12-22'),
            'A date outside every regular cutoff is still being treated as settled.',
        );
    }
}
