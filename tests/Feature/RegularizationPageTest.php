<?php

namespace Tests\Feature;

use App\Models\Employee;
use App\Models\Regularization;
use App\Models\User;
use App\Services\RegularizationService;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The Regularizations screen.
 *
 * One page doing two jobs, so what matters is that each visitor sees only
 * their half: HR fills the queue and cannot decide it, management decides it
 * and is not offered a Recommend button for work that is not theirs.
 */
class RegularizationPageTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RoleSeeder::class);
        Notification::fake();
    }

    protected function userWith(string ...$permissions): User
    {
        $user = User::factory()->create();
        $user->assignRole('Admin');

        foreach ($permissions as $permission) {
            $user->givePermissionTo($permission);
        }

        return $user->fresh();
    }

    #[Test]
    public function hr_can_open_it(): void
    {
        $this->actingAs($this->userWith('employees.manage'))
            ->get('/regularizations')
            ->assertOk()
            ->assertSee('Regularizations');
    }

    #[Test]
    public function management_can_open_it(): void
    {
        $this->actingAs($this->userWith('employees.regularize'))
            ->get('/regularizations')
            ->assertOk();
    }

    #[Test]
    public function an_ordinary_employee_cannot(): void
    {
        $this->actingAs(User::factory()->create())
            ->get('/regularizations')
            ->assertForbidden();
    }

    #[Test]
    public function the_queue_and_the_eligible_list_both_render(): void
    {
        // Exercises the blade with rows in it, which is where a bad component
        // prop or a missing relation actually shows up.
        $waiting = Employee::factory()->create([
            'employment_status' => 'Probationary',
            'first_name' => 'Marisol', 'last_name' => 'Bautista',
        ]);
        app(RegularizationService::class)->recommend(
            $waiting,
            $this->userWith('employees.manage'),
            now()->toDateString(),
        );

        Employee::factory()->create([
            'employment_status' => 'Probationary',
            'first_name' => 'Teodoro', 'last_name' => 'Villanueva',
        ]);

        $this->actingAs($this->userWith('employees.manage', 'employees.regularize'))
            ->get('/regularizations')
            ->assertOk()
            ->assertSee('Marisol')
            ->assertSee('Teodoro')
            ->assertSee('Waiting for Approval')
            ->assertSee('Not Yet Regular');
    }

    #[Test]
    public function somebody_already_waiting_is_not_also_offered_for_recommending(): void
    {
        $employee = Employee::factory()->create([
            'employment_status' => 'Probationary',
            'first_name' => 'Marisol', 'last_name' => 'Bautista',
        ]);
        app(RegularizationService::class)->recommend($employee, $this->userWith('employees.manage'));

        $response = $this->actingAs($this->userWith('employees.manage'))->get('/regularizations');

        // Once in the queue, and not again in the list below it.
        $this->assertSame(1, substr_count($response->getContent(), 'Marisol'));
    }

    #[Test]
    public function a_regular_employee_is_not_in_the_eligible_list(): void
    {
        Employee::factory()->create([
            'employment_status' => 'Regular',
            'first_name' => 'Rogelio', 'last_name' => 'Mercado',
        ]);

        $this->actingAs($this->userWith('employees.manage'))
            ->get('/regularizations')
            ->assertOk()
            ->assertDontSee('Rogelio');
    }

    #[Test]
    public function hr_is_not_shown_the_review_button(): void
    {
        app(RegularizationService::class)->recommend(
            Employee::factory()->create(['employment_status' => 'Probationary']),
            $this->userWith('employees.manage'),
        );

        $this->actingAs($this->userWith('employees.manage'))
            ->get('/regularizations')
            ->assertOk()
            ->assertDontSee('>Review<', escape: false)
            ->assertSee('Management decides these');
    }

    #[Test]
    public function management_is_shown_the_review_button(): void
    {
        app(RegularizationService::class)->recommend(
            Employee::factory()->create(['employment_status' => 'Probationary']),
            $this->userWith('employees.manage'),
        );

        $this->actingAs($this->userWith('employees.regularize'))
            ->get('/regularizations')
            ->assertOk()
            ->assertSee('>Review<', escape: false);
    }

    #[Test]
    public function the_decided_list_shows_a_decline_with_its_reason(): void
    {
        $service = app(RegularizationService::class);
        $request = $service->recommend(
            Employee::factory()->create([
                'employment_status' => 'Probationary',
                'first_name' => 'Imelda', 'last_name' => 'Soriano',
            ]),
            $this->userWith('employees.manage'),
        );
        $service->decide($request, $this->userWith('employees.regularize'), approved: false, note: 'Attendance first.');

        $this->actingAs($this->userWith('employees.manage'))
            ->get('/regularizations')
            ->assertOk()
            ->assertSee('Imelda')
            ->assertSee('Attendance first.')
            ->assertSee('Declined');
    }

    #[Test]
    public function a_reset_row_says_it_was_already_regular(): void
    {
        Employee::factory()->create([
            'employment_status' => 'Regular',
            'first_name' => 'Rogelio', 'last_name' => 'Mercado',
        ]);
        $this->artisan('phrems:reset-regularizations', ['--apply' => true]);

        $this->actingAs($this->userWith('employees.regularize'))
            ->get('/regularizations')
            ->assertOk()
            ->assertSee('Rogelio')
            ->assertSee('Was already Regular');
    }

    #[Test]
    public function the_queue_is_hidden_when_there_is_nothing_in_it(): void
    {
        $this->actingAs($this->userWith('employees.regularize'))
            ->get('/regularizations')
            ->assertOk()
            ->assertDontSee('Waiting for Approval');
    }

    #[Test]
    public function the_employee_edit_form_does_not_offer_regular(): void
    {
        $employee = Employee::factory()->create(['employment_status' => 'Probationary']);

        $this->actingAs($this->userWith('employees.manage'))
            ->get("/employees/{$employee->id}/edit")
            ->assertOk()
            ->assertDontSee('<option value="Regular">Regular</option>', escape: false)
            ->assertSee('granted by management');
    }

    #[Test]
    public function the_edit_form_still_offers_it_to_someone_already_regular(): void
    {
        // Otherwise saving their phone number would silently demote them.
        $employee = Employee::factory()->create(['employment_status' => 'Regular']);

        $this->actingAs($this->userWith('employees.manage'))
            ->get("/employees/{$employee->id}/edit")
            ->assertOk()
            ->assertSee('<option value="Regular">Regular</option>', escape: false);
    }

    #[Test]
    public function the_new_employee_form_never_offers_regular(): void
    {
        $this->actingAs($this->userWith('employees.manage'))
            ->get('/employees/create')
            ->assertOk()
            ->assertDontSee('<option value="Regular">Regular</option>', escape: false);
    }
}
