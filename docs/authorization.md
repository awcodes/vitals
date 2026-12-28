---
title: Authorization
description: Control who can view and change monitors through the Vitals policy.
---

# Authorization

Vitals authorizes the page and every action through a policy registered for its `Monitor` model.

## The default policy

`Awcodes\Vitals\Policies\MonitorPolicy` allows every ability except `addExisting` for any authenticated user. Access to the panel itself stays with your user model's `canAccessPanel()`, so by default anyone who can reach the panel can use Vitals fully.

| Ability | Controls |
| --- | --- |
| `viewAny` | The Vitals page and the alerts widget. |
| `view` | Inspecting a monitor and **Open server**. |
| `create` | **Add monitor**. |
| `update` | **Edit**. |
| `delete` | **Delete**. |
| `pause` | **Pause monitoring** and **Resume monitoring**. |
| `runChecks` | **Run uptime checks** and **Check now**. It is checked against the model class, without a record. |
| `viewAll` | With [groups](groups.md) on, seeing every monitor whatever its groups. Checked against the model class. |
| `manageGroups` | With [groups](groups.md) on, every group on the Monitor groups page. Checked against the model class. |
| `createGroups` | With [groups](groups.md) on, creating groups and managing the ones you own. Follows `manageGroups` by default. Checked against the model class. |
| `addToGroup` | With [groups](groups.md) on, putting sites in a group you belong to. Checked against the model class, with the group. |
| `addExisting` | With [groups](groups.md) on, adding a site that is already monitored to your own groups. Denied by default. Checked against the model class. |

An action the policy denies is hidden, and calling it anyway is refused.

## Using your own policy

Extend the default policy and override the abilities you want to restrict:

```php
namespace App\Policies;

use Awcodes\Vitals\Models\Monitor;
use Awcodes\Vitals\Policies\MonitorPolicy;
use Illuminate\Contracts\Auth\Authenticatable;

class VitalsMonitorPolicy extends MonitorPolicy
{
    public function delete(Authenticatable $user, Monitor $monitor): bool
    {
        return $user->is_admin;
    }

    public function runChecks(Authenticatable $user): bool
    {
        return $user->is_admin;
    }
}
```

Then register it in one of two ways:

- Set it in `config/vitals.php`:

  ```php
  'policy' => \App\Policies\VitalsMonitorPolicy::class,
  ```

- Or register it yourself, for example in a service provider's `boot()` method:

  ```php
  use Awcodes\Vitals\Models\Monitor;
  use Illuminate\Support\Facades\Gate;

  Gate::policy(Monitor::class, \App\Policies\VitalsMonitorPolicy::class);
  ```

Vitals only registers `vitals.policy` when no policy is registered for the model yet, and a policy your application registers later replaces it.

## Monitor groups

The `MonitorGroup` model has its own policy, `Awcodes\Vitals\Policies\MonitorGroupPolicy`, which defers to the `Monitor` policy's `manageGroups` and, for groups a user owns, `createGroups`. Restrict those in your `Monitor` policy rather than replacing the group policy. See [Groups](groups.md#who-sees-what).
