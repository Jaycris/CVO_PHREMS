<?php

namespace Tests\Feature;

use App\Models\Employee;
use App\Models\Regularization;
use App\Models\User;
use App\Notifications\RegularizationDecided;
use App\Notifications\RegularizationRecommended;
use App\Services\RegularizationService;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Notification;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Becoming Regular is a decision, not an edit.
 *
 * Regular status decides whether somebody's leave is paid and, on 1 January,
 * who receives a year of credits. It used to be a dropdown anybody who could
 * edit an employee could set, with nothing recording who set it or on what
 * authority. These tests are mostly about the ways round that rule.
 */
class RegularizationTest extends TestCase
{
    use RefreshDatabase;

    protected RegularizationService $service;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RoleSeeder::class);
        Notification::fake();

        $this->service = app(RegularizationService::class);
    }

    protected function probationary(array $attributes = []): Employee
    {
        return Employee::factory()->create(array_merge([
            'employment_status' => 'Probationary',
            'hire_date' => '2026-06-01',
        ], $attributes));
    }

    protected function hr(): User
    {
        $user = User::factory()->create();
        $user->assignRole('Admin');
        $user->givePermissionTo('employees.manage');

        return $user->fresh();
    }

    protected function management(): User
    {
        $user = User::factory()->create();
        $user->assignRole('Admin');
        $user->givePermissionTo('employees.regularize');

        return $user->fresh();
    }

    /* ----------------------------------------------------------- the rule */

    #[Test]
    public function the_status_cannot_simply_be_edited_to_regular(): void
    {
        /*
         * The whole point. Hiding the option on the form expresses the policy;
         * this is what enforces it, so an import or a console one-liner cannot
         * go round the queue.
         */
        $employee = $this->probationary();

        try {
            $employee->update(['employment_status' => 'Regular']);
            $this->fail('An employee was made Regular without approval.');
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) {
            $this->assertSame(403, $e->getStatusCode());
        }

        $this->assertSame('Probationary', $employee->fresh()->employment_status);
    }

    #[Test]
    public function the_other_statuses_are_still_ordinary_edits(): void
    {
        $employee = $this->probationary();

        $employee->update(['employment_status' => 'Training']);

        $this->assertSame('Training', $employee->fresh()->employment_status);
    }

    #[Test]
    public function editing_something_else_on_a_regular_employee_still_works(): void
    {
        // The guard reads the field, not the row. Saving a phone number on
        // somebody already Regular must not trip it.
        $employee = Employee::factory()->create(['employment_status' => 'Regular']);

        $employee->update(['personal_contact_number' => '09170000000']);

        $this->assertSame('Regular', $employee->fresh()->employment_status);
    }

    /* ------------------------------------------------------- recommending */

    #[Test]
    public function recommending_changes_nothing_about_the_employee(): void
    {
        $employee = $this->probationary();

        $this->service->recommend($employee, $this->hr(), '2026-12-01');

        $this->assertSame('Probationary', $employee->fresh()->employment_status);
        $this->assertSame(Regularization::PENDING, Regularization::first()->status);
    }

    #[Test]
    public function management_is_told_there_is_something_to_decide(): void
    {
        $boss = $this->management();

        $this->service->recommend($this->probationary(), $this->hr(), '2026-12-01');

        Notification::assertSentTo($boss, RegularizationRecommended::class);
    }

    #[Test]
    public function somebody_already_regular_cannot_be_recommended(): void
    {
        $employee = Employee::factory()->create(['employment_status' => 'Regular']);

        $this->expectException(\Symfony\Component\HttpKernel\Exception\HttpException::class);

        $this->service->recommend($employee, $this->hr());
    }

    #[Test]
    public function the_same_person_cannot_be_queued_twice(): void
    {
        $employee = $this->probationary();
        $this->service->recommend($employee, $this->hr());

        $this->expectException(\Symfony\Component\HttpKernel\Exception\HttpException::class);

        $this->service->recommend($employee->fresh(), $this->hr());
    }

    #[Test]
    public function somebody_who_has_left_cannot_be_recommended(): void
    {
        $employee = $this->probationary(['separation_date' => '2026-11-30']);

        $this->expectException(\Symfony\Component\HttpKernel\Exception\HttpException::class);

        $this->service->recommend($employee, $this->hr());
    }

    /* ------------------------------------------------------------ deciding */

    #[Test]
    public function approving_with_todays_date_makes_them_regular(): void
    {
        $employee = $this->probationary();
        $request = $this->service->recommend($employee, $this->hr(), Carbon::today()->toDateString());

        $this->service->decide($request, $this->management(), approved: true);

        $this->assertSame('Regular', $employee->fresh()->employment_status);
        $this->assertSame(Regularization::APPROVED, $request->fresh()->status);
    }

    #[Test]
    public function approving_with_a_future_date_does_not_make_them_regular_yet(): void
    {
        /*
         * The January trap. Approving in December somebody whose probation
         * ends in February must not hand them a year of leave credits on
         * 1 January.
         */
        $employee = $this->probationary();
        $request = $this->service->recommend($employee, $this->hr(), Carbon::today()->addMonths(2)->toDateString());

        $this->service->decide($request, $this->management(), approved: true);

        $this->assertSame(Regularization::APPROVED, $request->fresh()->status);
        $this->assertSame('Probationary', $employee->fresh()->employment_status);
    }

    #[Test]
    public function the_scheduled_job_applies_it_when_the_day_arrives(): void
    {
        $employee = $this->probationary();
        $effective = Carbon::today()->addMonths(2);
        $request = $this->service->recommend($employee, $this->hr(), $effective->toDateString());
        $this->service->decide($request, $this->management(), approved: true);

        $this->artisan('employees:apply-regularizations', ['--on' => $effective->toDateString()])
            ->assertSuccessful();

        $this->assertSame('Regular', $employee->fresh()->employment_status);
    }

    #[Test]
    public function the_scheduled_job_leaves_a_date_that_has_not_arrived(): void
    {
        $employee = $this->probationary();
        $effective = Carbon::today()->addMonths(2);
        $request = $this->service->recommend($employee, $this->hr(), $effective->toDateString());
        $this->service->decide($request, $this->management(), approved: true);

        $this->artisan('employees:apply-regularizations', ['--on' => $effective->copy()->subDay()->toDateString()])
            ->assertSuccessful();

        $this->assertSame('Probationary', $employee->fresh()->employment_status);
    }

    #[Test]
    public function the_scheduled_job_skips_somebody_who_has_since_left(): void
    {
        $employee = $this->probationary();
        $effective = Carbon::today()->addMonth();
        $request = $this->service->recommend($employee, $this->hr(), $effective->toDateString());
        $this->service->decide($request, $this->management(), approved: true);

        $employee->update(['separation_date' => $effective->copy()->subDay()->toDateString()]);

        $this->artisan('employees:apply-regularizations', ['--on' => $effective->toDateString()]);

        $this->assertSame('Probationary', $employee->fresh()->employment_status);
    }

    #[Test]
    public function declining_leaves_the_status_alone_and_keeps_the_record(): void
    {
        $employee = $this->probationary();
        $request = $this->service->recommend($employee, $this->hr());

        $this->service->decide($request, $this->management(), approved: false, note: 'Attendance first.');

        $this->assertSame('Probationary', $employee->fresh()->employment_status);
        $this->assertSame(Regularization::DECLINED, $request->fresh()->status);
        $this->assertSame('Attendance first.', $request->fresh()->decision_note);
    }

    #[Test]
    public function the_employee_is_told_the_outcome(): void
    {
        $user = User::factory()->create();
        $employee = $this->probationary();
        $employee->forceFill(['user_id' => $user->id])->save();

        $request = $this->service->recommend($employee->fresh(), $this->hr());
        $this->service->decide($request, $this->management(), approved: true);

        Notification::assertSentTo($user, RegularizationDecided::class);
    }

    #[Test]
    public function a_decision_cannot_be_made_twice(): void
    {
        $request = $this->service->recommend($this->probationary(), $this->hr());
        $this->service->decide($request, $this->management(), approved: true);

        $this->expectException(\Symfony\Component\HttpKernel\Exception\HttpException::class);

        $this->service->decide($request->fresh(), $this->management(), approved: false, note: 'Changed my mind.');
    }

    #[Test]
    public function a_withdrawn_recommendation_can_no_longer_be_decided(): void
    {
        $request = $this->service->recommend($this->probationary(), $this->hr());

        $this->service->withdraw($request);

        $this->assertSame(Regularization::WITHDRAWN, $request->fresh()->status);

        $this->expectException(\Symfony\Component\HttpKernel\Exception\HttpException::class);

        $this->service->decide($request->fresh(), $this->management(), approved: true);
    }

    /* --------------------------------------------------------- the reset */

    #[Test]
    public function the_reset_is_a_dry_run_unless_told_otherwise(): void
    {
        $employee = Employee::factory()->create(['employment_status' => 'Regular']);

        $this->artisan('phrems:reset-regularizations')->assertSuccessful();

        $this->assertSame('Regular', $employee->fresh()->employment_status);
        $this->assertSame(0, Regularization::count());
    }

    #[Test]
    public function the_reset_puts_everybody_back_and_queues_them(): void
    {
        $one = Employee::factory()->create(['employment_status' => 'Regular']);
        $two = Employee::factory()->create(['employment_status' => 'Regular']);

        $this->artisan('phrems:reset-regularizations', ['--apply' => true])->assertSuccessful();

        $this->assertSame('Probationary', $one->fresh()->employment_status);
        $this->assertSame('Probationary', $two->fresh()->employment_status);
        $this->assertSame(2, Regularization::pending()->count());
    }

    #[Test]
    public function a_queued_row_from_the_reset_remembers_they_were_regular(): void
    {
        // So the approval screen can say "confirm this" rather than presenting
        // it as a fresh proposal from HR.
        Employee::factory()->create(['employment_status' => 'Regular']);

        $this->artisan('phrems:reset-regularizations', ['--apply' => true]);

        $queued = Regularization::first();

        $this->assertTrue($queued->isFromTheReset());
        $this->assertSame('Regular', $queued->previous_status);
        $this->assertNull($queued->recommended_by_user_id);
    }

    #[Test]
    public function the_reset_can_be_told_to_leave_people_as_they_are(): void
    {
        // The CEO and COO approve these; putting them in their own queue to
        // approve themselves is theatre, not a control.
        $boss = Employee::factory()->create([
            'employment_status' => 'Regular',
            'employee_id' => 'EMP-2043',
        ]);
        $other = Employee::factory()->create([
            'employment_status' => 'Regular',
            'employee_id' => 'EMP-9999',
        ]);

        $this->artisan('phrems:reset-regularizations', ['--apply' => true, '--except' => 'EMP-2043'])
            ->assertSuccessful();

        $this->assertSame('Regular', $boss->fresh()->employment_status);
        $this->assertSame('Probationary', $other->fresh()->employment_status);
        $this->assertSame(1, Regularization::count());
    }

    #[Test]
    public function the_reset_accepts_several_ids_to_leave_alone(): void
    {
        Employee::factory()->create(['employment_status' => 'Regular', 'employee_id' => 'EMP-2043']);
        Employee::factory()->create(['employment_status' => 'Regular', 'employee_id' => 'EMP-6756']);

        $this->artisan('phrems:reset-regularizations', ['--apply' => true, '--except' => 'EMP-2043, EMP-6756'])
            ->assertSuccessful();

        $this->assertSame(0, Regularization::count());
        $this->assertSame(2, Employee::where('employment_status', 'Regular')->count());
    }

    #[Test]
    public function a_misspelled_id_stops_the_reset_rather_than_ignoring_it(): void
    {
        /*
         * The dangerous failure. Silently ignoring an unknown ID would revert
         * the very person the command was told to protect.
         */
        $boss = Employee::factory()->create([
            'employment_status' => 'Regular',
            'employee_id' => 'EMP-2043',
        ]);

        $this->artisan('phrems:reset-regularizations', ['--apply' => true, '--except' => 'EMP-2403'])
            ->assertFailed();

        $this->assertSame('Regular', $boss->fresh()->employment_status);
        $this->assertSame(0, Regularization::count());
    }

    #[Test]
    public function the_reset_leaves_people_who_have_left_alone(): void
    {
        // Their status is history. Changing it would rewrite what they were
        // when they walked out.
        $leaver = Employee::factory()->create([
            'employment_status' => 'Regular',
            'separation_date' => '2026-10-31',
        ]);

        $this->artisan('phrems:reset-regularizations', ['--apply' => true]);

        $this->assertSame('Regular', $leaver->fresh()->employment_status);
        $this->assertSame(0, Regularization::count());
    }

    #[Test]
    public function approving_after_the_reset_restores_them(): void
    {
        $employee = Employee::factory()->create(['employment_status' => 'Regular']);
        $this->artisan('phrems:reset-regularizations', ['--apply' => true]);

        $this->service->decide(Regularization::first(), $this->management(), approved: true);

        $this->assertSame('Regular', $employee->fresh()->employment_status);
    }

    #[Test]
    public function the_reset_does_not_queue_somebody_twice(): void
    {
        $employee = $this->probationary();
        $this->service->recommend($employee, $this->hr());

        // Contrived, but it is what a second run of the reset would meet.
        $this->service->makeRegular($employee);

        $this->artisan('phrems:reset-regularizations', ['--apply' => true]);

        $this->assertSame(1, Regularization::where('employee_id', $employee->id)->count());
        $this->assertSame('Probationary', $employee->fresh()->employment_status);
    }
}
