<?php

namespace App\Console\Commands;

use App\Models\Employee;
use App\Models\Regularization;
use App\Services\RegularizationService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Makes named people Regular from the command line.
 *
 * The one deliberate way round the approval gate, and it exists for the
 * people the gate cannot serve: the CEO and COO are the approvers, so the
 * only route to Regular for them is their own queue, approving themselves.
 * That is theatre rather than a control, and it leaves them Probationary in
 * the meantime — which costs them paid leave and their January credits.
 *
 * Named IDs only, never a filter or a list, because this is the command that
 * can hand out Regular without anybody signing for it. A record is written
 * either way, saying it was done here and by whom, so the history does not
 * show somebody quietly becoming Regular with no decision behind it.
 */
class MakeRegularCommand extends Command
{
    protected $signature = 'phrems:make-regular
                            {employees* : Employee IDs, e.g. EMP-6756 EMP-2043}
                            {--note= : Why, for the record}';

    protected $description = 'Make named employees Regular without going through the approval queue';

    public function handle(RegularizationService $service): int
    {
        $ids = collect($this->argument('employees'))
            ->map(fn (string $id) => trim($id))
            ->filter()
            ->unique()
            ->values();

        $employees = Employee::whereIn('employee_id', $ids->all())->get();
        $missing = $ids->diff($employees->pluck('employee_id'));

        // Said out loud rather than skipped: a typo here leaves somebody
        // Probationary while the command reports success.
        if ($missing->isNotEmpty()) {
            $this->error('No employee has ID: ' . $missing->implode(', ') . '. Nothing was changed.');

            return self::FAILURE;
        }

        $note = (string) ($this->option('note')
            ?: 'Set Regular directly on the server. Approvers cannot approve themselves.');

        $changed = 0;

        foreach ($employees as $employee) {
            $name = $employee->fullName() ?: $employee->employee_id;

            if ($employee->separation_date !== null) {
                $this->warn(sprintf('  %-12s %-32s has left — skipped.', $employee->employee_id, str($name)->limit(30)));

                continue;
            }

            if ($employee->employment_status === Regularization::REGULAR) {
                $this->line(sprintf('  %-12s %-32s already Regular.', $employee->employee_id, str($name)->limit(30)));

                continue;
            }

            DB::transaction(function () use ($employee, $service, $note, &$changed) {
                /*
                 * Their queue entry is closed rather than left pending, or the
                 * approvers keep seeing a request for somebody who is already
                 * Regular and cannot tell whether it still needs them.
                 */
                Regularization::where('employee_id', $employee->id)
                    ->pending()
                    ->update([
                        'status' => Regularization::APPROVED,
                        'decided_at' => now(),
                        'decision_note' => $note,
                        'effective_date' => now()->toDateString(),
                    ]);

                // Nothing pending to close means there is no record of this at
                // all, so one is written. Every change of status should be
                // answerable later with who and why.
                if (Regularization::where('employee_id', $employee->id)->where('status', Regularization::APPROVED)->doesntExist()) {
                    Regularization::create([
                        'employee_id' => $employee->id,
                        'status' => Regularization::APPROVED,
                        'previous_status' => $employee->employment_status,
                        'effective_date' => now()->toDateString(),
                        'recommended_at' => now(),
                        'decided_at' => now(),
                        'decision_note' => $note,
                    ]);
                }

                $service->makeRegular($employee);

                $changed++;
            });

            $this->info(sprintf('  %-12s %-32s now Regular.', $employee->employee_id, str($name)->limit(30)));
        }

        $this->newLine();
        $this->info($changed . ' employee(s) made Regular.');

        return self::SUCCESS;
    }
}
