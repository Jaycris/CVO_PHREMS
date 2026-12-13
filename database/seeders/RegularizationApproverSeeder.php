<?php

namespace Database\Seeders;

use App\Models\Position;
use Illuminate\Database\Seeder;
use Spatie\Permission\Models\Permission;

/**
 * Gives the approval of regularizations to the positions that hold it.
 *
 * Separate from RoleSeeder on purpose: that one creates permissions and
 * grants none, so nobody gains access by a deploy running. This one does
 * grant, and says so in its name, because the alternative was worse — the
 * queue shipped with no approver at all, so recommendations arrived and sat
 * there with no button on them.
 *
 * Only management. Deliberately not given to whoever holds employees.manage,
 * which is HR: letting the people who put somebody forward also approve them
 * is the exact thing the queue was built to stop.
 */
class RegularizationApproverSeeder extends Seeder
{
    protected const PERMISSION = 'employees.regularize';

    /**
     * Matched on the title because position records are created by hand and
     * their ids differ between installs. Both the abbreviation and the spelt
     * form, since either is what somebody typed.
     *
     * @var list<string>
     */
    protected const APPROVER_TITLES = [
        'ceo',
        'chief executive officer',
        'coo',
        'chief operating officer',
    ];

    public function run(): void
    {
        $permission = Permission::firstOrCreate([
            'name' => self::PERMISSION,
            'guard_name' => 'web',
        ]);

        $positions = Position::all()->filter(
            fn (Position $position) => in_array(
                str($position->title)->squish()->lower()->toString(),
                self::APPROVER_TITLES,
                true,
            )
        );

        /*
         * Said out loud rather than passed over. A silent no-op here leaves
         * the queue with nobody who can act on it, and the first anybody hears
         * of it is an approver looking at a request with no buttons.
         */
        if ($positions->isEmpty()) {
            $this->command?->warn(
                'No CEO or COO position found, so nobody was given "' . self::PERMISSION . '".'
            );
            $this->command?->warn(
                'Grant it by hand at Settings → Positions, or rename the position to match and seed again.'
            );

            return;
        }

        foreach ($positions as $position) {
            // hasPermissionTo, not hasDirectPermission, would look for the
            // permission through a role as well — and a Position holds no
            // roles, so it fatals rather than answering false.
            if ($position->hasDirectPermission($permission)) {
                $this->command?->line('  ' . $position->title . ' already approves regularizations.');

                continue;
            }

            $position->givePermissionTo($permission);

            $this->command?->info('  ' . $position->title . ' can now approve regularizations.');
        }

        // Spatie caches the whole permission map, so a grant made here is
        // invisible to a running site until the cache is dropped.
        app(\Spatie\Permission\PermissionRegistrar::class)->forgetCachedPermissions();
    }
}
