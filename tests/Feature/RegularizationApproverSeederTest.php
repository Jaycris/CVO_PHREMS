<?php

namespace Tests\Feature;

use App\Models\Employee;
use App\Models\Position;
use App\Models\User;
use Database\Seeders\RegularizationApproverSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * The seeder that gives management the approval.
 *
 * Tested because the failure it guards against is a quiet one: a grant that
 * does not happen looks exactly like a deploy that went fine, and the first
 * anybody notices is an approver staring at a request with no buttons on it.
 */
class RegularizationApproverSeederTest extends TestCase
{
    use RefreshDatabase;

    protected function seed_it(): void
    {
        $this->seed(RegularizationApproverSeeder::class);
    }

    #[Test]
    public function it_gives_the_approval_to_the_ceo_and_coo(): void
    {
        $ceo = Position::factory()->create(['title' => 'CEO']);
        $coo = Position::factory()->create(['title' => 'COO']);

        $this->seed_it();

        $this->assertTrue($ceo->fresh()->hasDirectPermission('employees.regularize'));
        $this->assertTrue($coo->fresh()->hasDirectPermission('employees.regularize'));
    }

    #[Test]
    public function it_matches_the_spelt_out_titles_too(): void
    {
        $ceo = Position::factory()->create(['title' => 'Chief Executive Officer']);

        $this->seed_it();

        $this->assertTrue($ceo->fresh()->hasDirectPermission('employees.regularize'));
    }

    #[Test]
    public function it_ignores_case_and_stray_spacing(): void
    {
        $coo = Position::factory()->create(['title' => '  chief  operating   officer ']);

        $this->seed_it();

        $this->assertTrue($coo->fresh()->hasDirectPermission('employees.regularize'));
    }

    #[Test]
    public function it_gives_nothing_to_anybody_else(): void
    {
        /*
         * The point of the whole queue. HR puts people forward; if HR could
         * also approve them, the control is decoration.
         */
        $hr = Position::factory()->create(['title' => 'Human Resources']);
        $lead = Position::factory()->create(['title' => 'Team Leader']);

        $this->seed_it();

        $this->assertFalse($hr->fresh()->hasDirectPermission('employees.regularize'));
        $this->assertFalse($lead->fresh()->hasDirectPermission('employees.regularize'));
    }

    #[Test]
    public function running_it_twice_is_harmless(): void
    {
        $ceo = Position::factory()->create(['title' => 'CEO']);

        $this->seed_it();
        $this->seed_it();

        $this->assertTrue($ceo->fresh()->hasDirectPermission('employees.regularize'));
        $this->assertSame(1, $ceo->fresh()->permissions()->count());
    }

    #[Test]
    public function it_survives_an_install_with_no_such_position(): void
    {
        Position::factory()->create(['title' => 'Sales Agent']);

        $this->seed_it();

        $this->assertFalse(
            Position::first()->fresh()->hasDirectPermission('employees.regularize')
        );
    }

    #[Test]
    public function somebody_in_the_position_can_then_decide(): void
    {
        // The grant hangs on the position, so what actually matters is whether
        // the person sitting in it comes out able to act.
        Role::findOrCreate('Admin', 'web');
        $ceo = Position::factory()->create(['title' => 'CEO']);
        $user = User::factory()->create();
        $user->assignRole('Admin');
        Employee::factory()->create(['user_id' => $user->id, 'position_id' => $ceo->id]);

        $this->seed_it();

        $this->assertTrue($user->fresh()->hasEffectivePermission('employees.regularize'));
    }

    #[Test]
    public function an_employee_tier_account_is_still_shut_out(): void
    {
        /*
         * The separation the whole access model rests on: sitting in the CEO
         * position does nothing on its own. If their account is Employee tier
         * they hold no administrative permission at all, and seeding the grant
         * must not quietly change that.
         */
        Role::findOrCreate('Employee', 'web');
        $ceo = Position::factory()->create(['title' => 'CEO']);
        $user = User::factory()->create();
        $user->assignRole('Employee');
        Employee::factory()->create(['user_id' => $user->id, 'position_id' => $ceo->id]);

        $this->seed_it();

        $this->assertFalse($user->fresh()->hasEffectivePermission('employees.regularize'));
    }
}
