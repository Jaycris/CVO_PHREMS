<?php

namespace Tests\Feature;

use App\Models\Employee;
use App\Models\Regularization;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The one deliberate way round the approval gate.
 *
 * Worth testing carefully precisely because it bypasses the control the rest
 * of the feature exists to enforce: it must touch only the people named, must
 * leave a record behind, and must not quietly do nothing when an ID is wrong.
 */
class MakeRegularCommandTest extends TestCase
{
    use RefreshDatabase;

    protected function employee(string $id, string $status = 'Probationary'): Employee
    {
        return Employee::factory()->create([
            'employee_id' => $id,
            'employment_status' => $status,
        ]);
    }

    #[Test]
    public function it_makes_a_named_employee_regular(): void
    {
        $employee = $this->employee('EMP-6756');

        $this->artisan('phrems:make-regular', ['employees' => ['EMP-6756']])
            ->assertSuccessful();

        $this->assertSame('Regular', $employee->fresh()->employment_status);
    }

    #[Test]
    public function it_leaves_a_record_of_who_and_why(): void
    {
        $employee = $this->employee('EMP-6756');

        $this->artisan('phrems:make-regular', [
            'employees' => ['EMP-6756'],
            '--note' => 'CEO, confirmed by the board.',
        ])->assertSuccessful();

        $record = Regularization::where('employee_id', $employee->id)->first();

        $this->assertSame(Regularization::APPROVED, $record->status);
        $this->assertSame('CEO, confirmed by the board.', $record->decision_note);
        $this->assertSame('Probationary', $record->previous_status);
    }

    #[Test]
    public function it_closes_the_entry_they_were_waiting_on(): void
    {
        // Otherwise the approvers keep seeing a request for somebody who is
        // already Regular, and cannot tell whether it still needs them.
        $employee = $this->employee('EMP-6756');

        Regularization::create([
            'employee_id' => $employee->id,
            'status' => Regularization::PENDING,
            'previous_status' => Regularization::REGULAR,
            'recommended_at' => now(),
        ]);

        $this->artisan('phrems:make-regular', ['employees' => ['EMP-6756']])->assertSuccessful();

        $this->assertSame(0, Regularization::where('employee_id', $employee->id)->pending()->count());
        $this->assertSame(1, Regularization::where('employee_id', $employee->id)->count());
    }

    #[Test]
    public function it_changes_nobody_when_an_id_is_wrong(): void
    {
        /*
         * All or nothing on purpose. Half-applying a two-name command and
         * reporting success is how somebody stays Probationary for a month
         * without anyone noticing.
         */
        $real = $this->employee('EMP-6756');

        $this->artisan('phrems:make-regular', ['employees' => ['EMP-6756', 'EMP-9999']])
            ->assertFailed();

        $this->assertSame('Probationary', $real->fresh()->employment_status);
    }

    #[Test]
    public function it_takes_several_at_once(): void
    {
        $ceo = $this->employee('EMP-6756');
        $coo = $this->employee('EMP-2043');

        $this->artisan('phrems:make-regular', ['employees' => ['EMP-6756', 'EMP-2043']])
            ->assertSuccessful();

        $this->assertSame('Regular', $ceo->fresh()->employment_status);
        $this->assertSame('Regular', $coo->fresh()->employment_status);
    }

    #[Test]
    public function it_skips_somebody_who_has_left(): void
    {
        $leaver = $this->employee('EMP-6756');
        $leaver->update(['separation_date' => now()->subMonth()]);

        $this->artisan('phrems:make-regular', ['employees' => ['EMP-6756']])->assertSuccessful();

        $this->assertSame('Probationary', $leaver->fresh()->employment_status);
    }

    #[Test]
    public function running_it_twice_changes_nothing_the_second_time(): void
    {
        $employee = $this->employee('EMP-6756');

        $this->artisan('phrems:make-regular', ['employees' => ['EMP-6756']])->assertSuccessful();
        $this->artisan('phrems:make-regular', ['employees' => ['EMP-6756']])->assertSuccessful();

        $this->assertSame('Regular', $employee->fresh()->employment_status);
        $this->assertSame(1, Regularization::where('employee_id', $employee->id)->count());
    }
}
