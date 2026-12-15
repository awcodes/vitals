<?php

declare(strict_types=1);

namespace Awcodes\Vitals\Policies;

use Awcodes\Vitals\Models\Monitor;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\Gate;

/**
 * Every ability defers to the Monitor policy's manageGroups, so an app
 * controls group management from the one policy it already customises.
 */
final class MonitorGroupPolicy
{
    public function viewAny(Authenticatable $user): bool
    {
        return $this->canManageGroups($user);
    }

    public function view(Authenticatable $user): bool
    {
        return $this->canManageGroups($user);
    }

    public function create(Authenticatable $user): bool
    {
        return $this->canManageGroups($user);
    }

    public function update(Authenticatable $user): bool
    {
        return $this->canManageGroups($user);
    }

    public function delete(Authenticatable $user): bool
    {
        return $this->canManageGroups($user);
    }

    public function deleteAny(Authenticatable $user): bool
    {
        return $this->canManageGroups($user);
    }

    private function canManageGroups(Authenticatable $user): bool
    {
        return Gate::forUser($user)->allows('manageGroups', Monitor::class);
    }
}
