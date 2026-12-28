<?php

declare(strict_types=1);

namespace Awcodes\Vitals\Policies;

use Awcodes\Vitals\Models\Monitor;
use Awcodes\Vitals\Models\MonitorGroup;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Gate;

/**
 * Defers to the Monitor policy, so an app controls groups from the one policy
 * it already customises: manageGroups covers every group, and createGroups
 * the groups a user owns.
 */
final class MonitorGroupPolicy
{
    public function viewAny(Authenticatable $user): bool
    {
        return $this->canManageGroups($user) || $this->canCreateGroups($user);
    }

    public function view(Authenticatable $user, ?MonitorGroup $group = null): bool
    {
        return $this->canManage($user, $group);
    }

    public function create(Authenticatable $user): bool
    {
        return $this->canManageGroups($user) || $this->canCreateGroups($user);
    }

    public function update(Authenticatable $user, ?MonitorGroup $group = null): bool
    {
        return $this->canManage($user, $group);
    }

    public function delete(Authenticatable $user, ?MonitorGroup $group = null): bool
    {
        return $this->canManage($user, $group);
    }

    public function deleteAny(Authenticatable $user): bool
    {
        return $this->canManageGroups($user);
    }

    private function canManage(Authenticatable $user, ?MonitorGroup $group): bool
    {
        return $this->canManageGroups($user)
            || ($user instanceof Model && $group?->isOwnedBy($user) === true && $this->canCreateGroups($user));
    }

    private function canManageGroups(Authenticatable $user): bool
    {
        return Gate::forUser($user)->allows('manageGroups', Monitor::class);
    }

    private function canCreateGroups(Authenticatable $user): bool
    {
        return Gate::forUser($user)->allows('createGroups', Monitor::class);
    }
}
