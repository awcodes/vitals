<?php

declare(strict_types=1);

namespace Awcodes\Vitals\Policies;

use Awcodes\Vitals\Models\Monitor;
use Awcodes\Vitals\Models\MonitorGroup;
use Illuminate\Contracts\Auth\Authenticatable;

/**
 * The default policy: any authenticated user who can reach the panel may do
 * everything. Panel access itself stays with the app's canAccessPanel().
 * Swap it through vitals.policy, or register your own policy for the
 * Monitor model, to tighten access.
 */
class MonitorPolicy
{
    public function viewAny(Authenticatable $user): bool
    {
        return true;
    }

    public function view(Authenticatable $user, Monitor $monitor): bool
    {
        return true;
    }

    public function create(Authenticatable $user): bool
    {
        return true;
    }

    public function update(Authenticatable $user, Monitor $monitor): bool
    {
        return true;
    }

    public function delete(Authenticatable $user, Monitor $monitor): bool
    {
        return true;
    }

    /**
     * Covers both pausing and resuming.
     */
    public function pause(Authenticatable $user, Monitor $monitor): bool
    {
        return true;
    }

    /**
     * Running uptime checks on demand: every monitor at once, or one with
     * "Check now".
     */
    public function runChecks(Authenticatable $user): bool
    {
        return true;
    }

    /**
     * Seeing every monitor whatever its groups. Only consulted when the
     * plugin's groups are on; without it a user sees the monitors in their
     * own groups. It is checked against the model class, without a record.
     */
    public function viewAll(Authenticatable $user): bool
    {
        return true;
    }

    /**
     * Creating, editing and deleting monitor groups, including who belongs
     * to them. It is checked against the model class, without a record.
     */
    public function manageGroups(Authenticatable $user): bool
    {
        return true;
    }

    /**
     * Creating monitor groups of one's own, and editing and deleting them.
     * It is checked against the model class, without a record.
     */
    public function createGroups(Authenticatable $user): bool
    {
        return $this->manageGroups($user);
    }

    /**
     * Putting monitors in a group the user belongs to. Users who can view
     * all monitors may use any group and are not asked.
     */
    public function addToGroup(Authenticatable $user, MonitorGroup $group): bool
    {
        return true;
    }

    /**
     * Adding a site that is already monitored outside the user's own groups:
     * the existing monitor, with its history, is put in the groups they
     * choose. Without it the form says the site is already monitored. It is
     * checked against the model class, without a record.
     */
    public function addExisting(Authenticatable $user): bool
    {
        return false;
    }
}
