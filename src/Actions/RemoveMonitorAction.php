<?php

declare(strict_types=1);

namespace Awcodes\Vitals\Actions;

use Awcodes\Vitals\Models\Monitor;
use Illuminate\Support\Facades\DB;

/**
 * Takes a monitor out of the given groups, and deletes it with its history
 * when that leaves it in none.
 */
class RemoveMonitorAction
{
    /**
     * @param  list<int>  $groupKeys
     * @return bool Whether the monitor was deleted.
     */
    public function handle(Monitor $monitor, array $groupKeys): bool
    {
        return DB::transaction(function () use ($monitor, $groupKeys): bool {
            // Two people removing it at once must not each see the other's
            // group and leave a monitor nobody has.
            Monitor::query()->whereKey($monitor->getKey())->lockForUpdate()->first();

            $monitor->groups()->detach($groupKeys);

            if ($monitor->groups()->exists()) {
                return false;
            }

            return (bool) $monitor->delete();
        });
    }
}
