<?php

declare(strict_types=1);

namespace Workbench\App\Policies;

use Awcodes\Vitals\Models\MonitorGroup;
use Awcodes\Vitals\Policies\MonitorPolicy as VitalsMonitorPolicy;
use Illuminate\Contracts\Auth\Authenticatable;
use Workbench\App\Models\User;

/**
 * The self-service example from docs/groups.md: test@example.com manages
 * everything, and everyone else runs their own groups.
 */
class MonitorPolicy extends VitalsMonitorPolicy
{
    public function viewAll(Authenticatable $user): bool
    {
        return $user instanceof User && $user->getAttribute('email') === 'test@example.com';
    }

    public function manageGroups(Authenticatable $user): bool
    {
        return $this->viewAll($user);
    }

    public function createGroups(Authenticatable $user): bool
    {
        return true;
    }

    public function addToGroup(Authenticatable $user, MonitorGroup $group): bool
    {
        return $user instanceof User && $group->isOwnedBy($user);
    }

    public function addExisting(Authenticatable $user): bool
    {
        return true;
    }
}
