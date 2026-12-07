<?php

namespace App\Console\Commands;

use App\Models\Employee;
use App\Models\Holiday;
use App\Models\User;
use App\Notifications\HolidayComing;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Tells everybody a holiday is coming, and whether they are working it.
 *
 * Three warnings: a week out to plan around, two days out to act on, and the
 * day before for anybody who missed both. Only the last texts.
 *
 * Everybody, not only HR — the question a holiday raises is whether to come
 * in tomorrow, and that is every employee's question. A Special (Working) Day
 * is a holiday in name and a working day in practice, so somebody who assumes
 * otherwise loses a day's pay.
 *
 * Run daily. It matches an exact number of days out rather than a range, so
 * running it twice in one day sends nothing the second time.
 */
class NotifyUpcomingHolidaysCommand extends Command
{
    protected $signature = 'holidays:notify-upcoming {--on= : Pretend today is this date, for checking}';

    protected $description = 'Email everybody a week, two days and one day before a holiday';

    public function handle(): int
    {
        $today = $this->option('on') ? Carbon::parse($this->option('on')) : Carbon::today();

        $sent = 0;
        $staff = $this->staff();

        foreach ([HolidayComing::WEEK_AHEAD => 7, HolidayComing::TWO_DAYS => 2, HolidayComing::TOMORROW => 1] as $when => $days) {
            $on = $today->copy()->addDays($days);

            foreach ($this->holidaysOn($on) as $holiday) {
                foreach ($staff as $user) {
                    $user->notify(new HolidayComing($holiday, $when));
                    $sent++;
                }

                $this->line($holiday->name . ' on ' . $on->toDateString()
                    . ' — ' . $when . ' — ' . $staff->count() . ' recipient(s)');
            }
        }

        $this->info($sent . ' notification(s) sent.');

        return self::SUCCESS;
    }

    /** @return Collection<int, Holiday> */
    protected function holidaysOn(Carbon $date): Collection
    {
        return Holiday::query()->whereDate('date', $date->toDateString())->orderBy('name')->get();
    }

    /**
     * Everybody still here with a login.
     *
     * Somebody who has left does not need telling, and somebody with no
     * account has nowhere to be told — their manager will pass it on, the
     * way they already do for everything else.
     *
     * @return Collection<int, User>
     */
    protected function staff(): Collection
    {
        return Employee::query()
            ->whereNull('separation_date')
            ->whereNotNull('user_id')
            ->with('user')
            ->get()
            ->map(fn (Employee $e) => $e->user)
            ->filter()
            ->unique('id')
            ->values();
    }
}
