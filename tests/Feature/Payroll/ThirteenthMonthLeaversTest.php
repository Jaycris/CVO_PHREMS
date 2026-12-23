<?php

namespace Tests\Feature\Payroll;

use App\Models\Employee;
use App\Models\FinalPay;
use App\Models\ThirteenthMonthOpeningBalance;
use App\Services\Payroll\ThirteenthMonthService;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Who the December thirteenth month run is for.
 *
 * A leaver's thirteenth month belongs in their final pay, not here. The run
 * used to exclude only people whose settlement had already been prepared,
 * which let somebody terminated in November — settlement still to come —
 * into December. That pays them twice for the same months, and it pays them
 * at all, when the four-month minimum in Final Pay may say they are owed
 * nothing.
 *
 * The separation date is the whole of the test. Holding a settlement is not
 * the same as having left — a rehire holds one and is still here — so that
 * case lives in ThirteenthMonthRehireTest, where the money is netted off
 * rather than the person dropped.
 */
class ThirteenthMonthLeaversTest extends TestCase
{
    use RefreshDatabase;

    protected ThirteenthMonthService $service;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RoleSeeder::class);

        $this->service = app(ThirteenthMonthService::class);
    }

    /** Somebody with earnings on the books, without needing a payroll run. */
    protected function earner(array $attributes = [], float $earned = 120000): Employee
    {
        $employee = Employee::factory()->create(array_merge([
            'include_in_payroll' => true,
            'hire_date' => '2026-01-05',
        ], $attributes));

        ThirteenthMonthOpeningBalance::create([
            'employee_id' => $employee->id,
            'for_year' => 2026,
            'basic_earned' => $earned,
        ]);

        return $employee->fresh();
    }

    protected function previewIds(int $year = 2026): array
    {
        return $this->service->preview($year)
            ->map(fn (array $row) => $row['employee']->id)
            ->all();
    }

    #[Test]
    public function somebody_still_employed_is_included(): void
    {
        $employee = $this->earner();

        $this->assertContains($employee->id, $this->previewIds());
    }

    #[Test]
    public function somebody_terminated_during_the_year_is_left_out(): void
    {
        // The reported case: terminated, settlement not yet prepared, and
        // still showing on the December run.
        $employee = $this->earner(['separation_date' => '2026-11-15']);

        $this->assertNotContains($employee->id, $this->previewIds());
    }

    #[Test]
    public function that_holds_even_with_no_final_pay_record_yet(): void
    {
        $employee = $this->earner(['separation_date' => '2026-11-15']);

        $this->assertSame(0, FinalPay::count());
        $this->assertNotContains($employee->id, $this->previewIds());
    }

    #[Test]
    public function somebody_who_left_on_the_last_day_of_the_year_is_left_out(): void
    {
        $employee = $this->earner(['separation_date' => '2026-12-31']);

        $this->assertNotContains($employee->id, $this->previewIds());
    }

    #[Test]
    public function somebody_leaving_next_year_still_gets_this_years(): void
    {
        /*
         * They worked all of 2026. Leaving in January does not take back the
         * year just worked, and their 2027 settlement covers 2027.
         */
        $employee = $this->earner(['separation_date' => '2027-01-15']);

        $this->assertContains($employee->id, $this->previewIds());
    }

    #[Test]
    public function a_settlement_on_file_does_not_by_itself_keep_somebody_out(): void
    {
        /*
         * This used to assert the opposite, and it was wrong.
         *
         * Holding a settlement was treated as proof of having left, so anyone
         * with one was dropped from the run outright. A rehire has both — a
         * settlement for the stretch they left, and a cleared separation date
         * for the stretch they are working now — and dropping them meant the
         * months since they came back earned no thirteenth month anywhere.
         *
         * The last day decides, and theirs is gone. What the settlement did
         * pay is taken off instead, further down.
         */
        $employee = $this->earner();

        FinalPay::create([
            'employee_id' => $employee->id,
            'for_year' => 2026,
            'separation_date' => '2026-11-15',
            'status' => FinalPay::HELD,
        ]);

        $this->assertContains($employee->id, $this->previewIds());
    }

    #[Test]
    public function a_leaver_is_not_in_the_generated_run_either(): void
    {
        $staying = $this->earner();
        $leaver = $this->earner(['separation_date' => '2026-11-15']);

        $run = $this->service->generate(2026);

        $this->assertTrue($run->payslips()->where('employee_id', $staying->id)->exists());
        $this->assertFalse($run->payslips()->where('employee_id', $leaver->id)->exists());
    }

    #[Test]
    public function rebuilding_drops_somebody_who_left_since(): void
    {
        /*
         * Terminated after the run was worked out but before it was locked.
         * Rebuilding has to take their payslip away, or the register still
         * pays them.
         */
        $employee = $this->earner();
        // Somebody has to remain, or there is no run left to rebuild.
        $this->earner();
        $run = $this->service->generate(2026);

        $this->assertTrue($run->payslips()->where('employee_id', $employee->id)->exists());

        $employee->update(['separation_date' => '2026-12-05']);
        $this->service->generate(2026);

        $this->assertFalse($run->fresh()->payslips()->where('employee_id', $employee->id)->exists());
    }
}
