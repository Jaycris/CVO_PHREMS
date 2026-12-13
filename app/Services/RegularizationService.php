<?php

namespace App\Services;

use App\Models\Employee;
use App\Models\Regularization;
use App\Models\User;
use App\Notifications\RegularizationDecided;
use App\Notifications\RegularizationRecommended;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * The only way an employee becomes Regular.
 *
 * Everything else — the edit form, an import, a seeder — is stopped by
 * EmployeeObserver, which refuses a change to Regular that did not come
 * through here. That is deliberate: a rule enforced only by hiding an option
 * on a form is a rule that holds until somebody finds another form.
 */
class RegularizationService
{
    /**
     * Raised while this service is the one writing the status.
     *
     * The guard in EmployeeObserver reads it. A boolean rather than a count:
     * nothing here nests, and a counter that leaks on an exception stays
     * unlocked forever, which is the failure that matters.
     */
    public static bool $applying = false;

    /**
     * HR puts somebody forward. Nothing changes on the employee yet.
     *
     * @throws \Illuminate\Http\Exceptions\HttpResponseException
     */
    public function recommend(
        Employee $employee,
        User $actor,
        Carbon|string|null $effectiveDate = null,
        ?string $note = null,
    ): Regularization {
        abort_if($employee->separation_date !== null, 422,
            'This employee has left. Bring them back first if they are returning.');

        abort_if($employee->isRegular(), 422,
            'This employee is already Regular.');

        abort_if(
            Regularization::where('employee_id', $employee->id)->pending()->exists(),
            422,
            'This employee is already waiting for a decision.',
        );

        $regularization = Regularization::create([
            'employee_id' => $employee->id,
            'status' => Regularization::PENDING,
            'previous_status' => $employee->employment_status,
            'effective_date' => $effectiveDate ? Carbon::parse($effectiveDate)->toDateString() : null,
            'recommended_by_user_id' => $actor->id,
            'recommended_at' => now(),
            'recommendation_note' => $note,
        ]);

        $this->tellTheDeciders($regularization);

        return $regularization->fresh();
    }

    /**
     * Management decides.
     *
     * An approval dated in the future is recorded but not acted on — the
     * employee stays Probationary until the day arrives. Approving somebody in
     * December whose probation ends in February must not hand them a year of
     * leave credits on 1 January.
     */
    public function decide(
        Regularization $regularization,
        User $actor,
        bool $approved,
        ?string $note = null,
        Carbon|string|null $effectiveDate = null,
    ): Regularization {
        abort_unless($regularization->isPending(), 422, 'This has already been decided.');

        $effective = $effectiveDate
            ? Carbon::parse($effectiveDate)->startOfDay()
            : ($regularization->effective_date?->copy()->startOfDay() ?? Carbon::today());

        DB::transaction(function () use ($regularization, $actor, $approved, $note, $effective) {
            $regularization->update([
                'status' => $approved ? Regularization::APPROVED : Regularization::DECLINED,
                'effective_date' => $approved ? $effective->toDateString() : $regularization->effective_date?->toDateString(),
                'decided_by_user_id' => $actor->id,
                'decided_at' => now(),
                'decision_note' => $note,
            ]);

            if ($approved && $effective->lte(Carbon::today())) {
                $this->makeRegular($regularization->employee);
            }
        });

        $regularization = $regularization->fresh();

        $this->tellTheEmployee($regularization);

        return $regularization;
    }

    /** HR changes its mind before management has looked. */
    public function withdraw(Regularization $regularization): Regularization
    {
        abort_unless($regularization->isPending(), 422, 'This has already been decided.');

        $regularization->update(['status' => Regularization::WITHDRAWN]);

        return $regularization->fresh();
    }

    /**
     * Applies approvals whose date has arrived. Run daily.
     *
     * @return int how many took effect
     */
    public function applyDueApprovals(Carbon|string|null $on = null): int
    {
        $on = $on ? Carbon::parse($on)->startOfDay() : Carbon::today();
        $applied = 0;

        Regularization::with('employee')
            ->where('status', Regularization::APPROVED)
            ->whereNotNull('effective_date')
            ->whereDate('effective_date', '<=', $on->toDateString())
            ->get()
            ->each(function (Regularization $regularization) use (&$applied) {
                $employee = $regularization->employee;

                if (! $employee || $employee->isRegular() || $employee->separation_date !== null) {
                    return;
                }

                $this->makeRegular($employee);
                $applied++;
            });

        return $applied;
    }

    /**
     * The one place the status is written.
     *
     * The flag is cleared in a finally so a failed save cannot leave the door
     * open for whatever writes to an employee next.
     */
    public function makeRegular(Employee $employee): void
    {
        static::$applying = true;

        try {
            $employee->update(['employment_status' => Regularization::REGULAR]);
        } finally {
            static::$applying = false;
        }
    }

    /**
     * Puts somebody back, without pretending the earlier status is known.
     *
     * Used by the reset that cleared out everybody who had been made Regular
     * before approvals existed.
     */
    public function setStatus(Employee $employee, string $status): void
    {
        static::$applying = true;

        try {
            $employee->update(['employment_status' => $status]);
        } finally {
            static::$applying = false;
        }
    }

    protected function tellTheDeciders(Regularization $regularization): void
    {
        User::withPermission('employees.regularize')
            ->get()
            ->each(fn (User $user) => $this->safely($user, new RegularizationRecommended($regularization)));
    }

    /**
     * The employee hears the outcome, and so does whoever put them forward.
     *
     * Somebody who was recommended in October and never told is the reason
     * people ask HR about it every payday.
     */
    protected function tellTheEmployee(Regularization $regularization): void
    {
        $employee = $regularization->employee;

        if ($employee?->user) {
            $this->safely($employee->user, new RegularizationDecided($regularization, forEmployee: true));
        }

        $recommender = $regularization->recommendedBy;

        if ($recommender && $recommender->id !== $employee?->user?->id) {
            $this->safely($recommender, new RegularizationDecided($regularization, forEmployee: false));
        }
    }

    /** One unreachable mailbox must not undo a decision that is already made. */
    protected function safely(User $user, $notification): void
    {
        try {
            $user->notify($notification);
        } catch (\Throwable $e) {
            report($e);
        }
    }
}
