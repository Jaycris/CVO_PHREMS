<?php

namespace App\Console\Commands;

use App\Models\Employee;
use App\Models\Regularization;
use App\Services\RegularizationService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Puts everybody who was made Regular before approvals existed back in the
 * queue.
 *
 * Until now Regular was a dropdown any editor could set, so the people
 * carrying it are a mix of genuine regularizations and records somebody
 * changed in passing. There is no way to tell them apart from the data, and
 * the difference is expensive: a Regular employee's leave is paid rather than
 * unpaid, and on 1 January every Regular employee is handed a year of credits.
 *
 * So nobody is deleted and nothing is guessed. Each one goes back to
 * Probationary and arrives in the approval queue carrying what they were, for
 * management to confirm. Approving takes one click and restores them exactly.
 *
 * Dry run unless --apply is given, because this changes everybody at once.
 */
class ResetRegularizationsCommand extends Command
{
    protected $signature = 'phrems:reset-regularizations
                            {--apply : Actually make the changes}
                            {--to=Probationary : What to set them to meanwhile}
                            {--except= : Employee IDs to leave Regular, comma separated}';

    protected $description = 'Send every current Regular employee back through the approval queue';

    public function handle(RegularizationService $service): int
    {
        $to = (string) $this->option('to');

        if (! in_array($to, ['Probationary', 'Training'], true)) {
            $this->error('--to must be Probationary or Training.');

            return self::FAILURE;
        }

        /*
         * Left alone entirely rather than queued.
         *
         * Meant for the people who would otherwise have to approve
         * themselves — the CEO and COO are the approvers, and putting them in
         * their own queue is theatre, not a control.
         */
        $except = collect(explode(',', (string) $this->option('except')))
            ->map(fn (string $id) => trim($id))
            ->filter()
            ->values();

        $employees = Employee::query()
            ->where('employment_status', Regularization::REGULAR)
            ->whereNull('separation_date')
            ->when($except->isNotEmpty(), fn ($query) => $query->whereNotIn('employee_id', $except->all()))
            ->orderBy('employee_id')
            ->get();

        if ($except->isNotEmpty()) {
            $found = Employee::whereIn('employee_id', $except->all())->pluck('employee_id');
            $missing = $except->diff($found);

            // Said out loud, because a typo here silently reverts somebody the
            // command was told to protect.
            if ($missing->isNotEmpty()) {
                $this->error('No employee has ID: ' . $missing->implode(', ') . '. Check the spelling before using --apply.');

                return self::FAILURE;
            }

            $this->line('Leaving Regular, untouched: ' . $found->implode(', '));
            $this->newLine();
        }

        if ($employees->isEmpty()) {
            $this->info('No active employee is marked Regular. Nothing to do.');

            return self::SUCCESS;
        }

        $apply = (bool) $this->option('apply');

        $this->line(($apply ? 'Reverting' : 'Would revert') . ' ' . $employees->count()
            . ' employee(s) to ' . $to . ' and queueing them for approval:');
        $this->newLine();

        $skipped = 0;

        foreach ($employees as $employee) {
            // Somebody already waiting must not be queued twice. Their status
            // still goes back, which is the safe half.
            $alreadyQueued = Regularization::where('employee_id', $employee->id)->pending()->exists();

            $this->line(sprintf(
                '  %-12s %-32s hired %s%s',
                $employee->employee_id,
                str($employee->fullName() ?: '—')->limit(30)->toString(),
                $employee->hire_date?->format('Y-m-d') ?? 'unknown',
                $alreadyQueued ? '   (already queued)' : '',
            ));

            if (! $apply) {
                continue;
            }

            DB::transaction(function () use ($employee, $service, $to, $alreadyQueued, &$skipped) {
                if ($alreadyQueued) {
                    $skipped++;
                } else {
                    Regularization::create([
                        'employee_id' => $employee->id,
                        'status' => Regularization::PENDING,
                        // Carrying Regular here is what makes the queue honest:
                        // these are confirmations, not fresh proposals, and the
                        // page says so.
                        'previous_status' => Regularization::REGULAR,
                        'recommended_at' => now(),
                        'recommendation_note' => 'Was already marked Regular before approvals were required. '
                            . 'Approve to confirm, or decline if this was never agreed.',
                    ]);
                }

                $service->setStatus($employee, $to);
            });
        }

        $this->newLine();

        if (! $apply) {
            $this->warn('Dry run. Nothing was changed. Add --apply to do it.');

            return self::SUCCESS;
        }

        $this->info($employees->count() . ' employee(s) set to ' . $to . '. '
            . ($employees->count() - $skipped) . ' queued for approval.');
        $this->line('Approve the genuine ones at /regularizations before 1 January, '
            . 'when the annual leave reset runs.');

        return self::SUCCESS;
    }
}
