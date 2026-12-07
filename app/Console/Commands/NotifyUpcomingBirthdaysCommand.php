<?php

namespace App\Console\Commands;

use App\Models\Employee;
use App\Models\User;
use App\Notifications\UpcomingBirthday;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Tells HR, the manager and the CEO or COO about a birthday coming up.
 *
 * Twice, because the two warnings do different jobs: a week out is enough
 * time to arrange something, and the day before is what stops it being
 * remembered the morning after.
 *
 * Run daily. It matches an exact number of days out rather than a range, so
 * running it twice in one day sends nothing the second time and a day it
 * misses is simply missed — better than a reminder arriving four days
 * running because the window was a span.
 */
class NotifyUpcomingBirthdaysCommand extends Command
{
    protected $signature = 'employees:notify-birthdays {--on= : Pretend today is this date, for checking}';

    protected $description = 'Email a week before an employee birthday, and again the day before';

    public function handle(): int
    {
        $today = $this->option('on') ? Carbon::parse($this->option('on')) : Carbon::today();

        $sent = 0;

        foreach ([UpcomingBirthday::WEEK_AHEAD => 7, UpcomingBirthday::TOMORROW => 1] as $when => $days) {
            $on = $today->copy()->addDays($days);

            foreach ($this->celebrating($on) as $employee) {
                $recipients = $this->recipientsFor($employee);

                foreach ($recipients as $user) {
                    // The date goes with it. Working it out inside the
                    // notification would make the message depend on when the
                    // queue got to it.
                    $user->notify(new UpcomingBirthday($employee, $when, $on));
                    $sent++;
                }

                $this->line(($employee->fullName() ?: $employee->employee_id)
                    . ' — ' . $when . ' — ' . $recipients->count() . ' recipient(s)');
            }
        }

        $this->info($sent . ' notification(s) sent.');

        return self::SUCCESS;
    }

    /**
     * Everybody whose birthday falls on a date, whatever year they were born.
     *
     * Compared as month and day in PHP rather than in SQL, because the two
     * databases spell that differently and a date function that works on
     * MySQL quietly returns nothing on SQLite — which is what the tests run
     * on, so the bug would ship looking tested.
     *
     * @return Collection<int, Employee>
     */
    protected function celebrating(Carbon $date): Collection
    {
        return Employee::query()
            ->whereNotNull('birthdate')
            ->whereNull('separation_date')
            ->with('reportsTo.user')
            ->get()
            ->filter(fn (Employee $e) => $e->birthdate->format('m-d') === $date->format('m-d'))
            ->values();
    }

    /**
     * HR and the CEO or COO by permission, plus the employee's own manager.
     *
     * The manager comes from Reports To rather than a permission — the person
     * who should mark a birthday is the one who works with them, and that is
     * not something a role can say.
     *
     * Deduplicated, because a manager who also watches birthdays is one
     * person and would otherwise be told twice about the same date. The
     * employee themselves is left out: they know.
     *
     * @return Collection<int, User>
     */
    protected function recipientsFor(Employee $employee): Collection
    {
        $watchers = User::withPermission('employees.birthdays.notify')->get();

        $manager = $employee->reportsTo?->user;

        return $watchers
            ->when($manager !== null, fn (Collection $users) => $users->push($manager))
            ->unique('id')
            ->reject(fn (User $user) => $user->id === $employee->user_id)
            ->values();
    }
}
