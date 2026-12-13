<?php

namespace App\Console\Commands;

use App\Services\RegularizationService;
use Illuminate\Console\Command;

/**
 * Turns approvals dated in the future into Regular status on the day.
 *
 * Approving somebody in December whose probation ends in February must not
 * make them Regular in December — they would collect a year of leave credits
 * on 1 January. So the approval is recorded when it is made and the status
 * changes when the date arrives, which is this.
 */
class ApplyDueRegularizationsCommand extends Command
{
    protected $signature = 'employees:apply-regularizations {--on= : Pretend today is this date, for checking}';

    protected $description = 'Make approved employees Regular once their effective date arrives';

    public function handle(RegularizationService $service): int
    {
        $applied = $service->applyDueApprovals($this->option('on'));

        $this->info($applied . ' employee(s) became Regular.');

        return self::SUCCESS;
    }
}
