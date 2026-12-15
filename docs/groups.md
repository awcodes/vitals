---
title: Groups
description: Group monitors and decide which users see each site, without checking any site twice.
---

# Groups

Groups let several people share one Vitals page without everyone seeing every site. A group is a name, a set of monitors and a set of users. With groups on, a user sees the monitors in their groups, and users the policy allows to view all monitors see everything.

Each site is still one monitor, checked once, however many groups it is in.

## Turning groups on

Groups are off by default. Turn them on per panel:

```php
use Awcodes\Vitals\VitalsPlugin;

$panel->plugin(
    VitalsPlugin::make()
        ->groups()
        ->groupsNavigationLabel('Monitor groups')
);
```

Then publish and run the groups migration. `vitals:install` publishes only the migrations you don't have yet:

```bash
php artisan vitals:install
php artisan migrate
```

`vitals:doctor` reports the group tables as missing when a panel turns groups on before they exist.

The migration creates `monitor_groups`, `monitor_group_monitor` and `monitor_group_user`. Members reference your user model: `vitals.groups.user_model`, or the auth provider's model when that is `null`. The member key follows that model's key type, so integer, UUID and ULID keys all work. Set `vitals.groups.user_model` before migrating if your panel's users aren't the auth provider's model.

## What changes with groups on

- **A Monitor groups page** next to the Vitals page, for users who can manage groups. Each group has a name, its sites and its members. Deleting a group leaves its sites in place.
- **The Vitals page and the alerts widget** list only the monitors the user can see. Monitors outside the user's groups can't be inspected, edited or paused, and they don't count in the summary.
- **Add monitor and Edit** have a **Groups** field.
  - Users who can view all monitors choose from every group, and may leave a site in none.
  - Everyone else chooses from their own groups and must pick at least one, so a site they add stays visible to them. Editing a site keeps any groups they can't see.
- **A Group filter** on the table.

A site can only be monitored once. When someone adds a URL that already exists outside their groups, the form says so and suggests asking someone who manages groups to add it to theirs.

**Run uptime checks** still checks every monitor.

## Who sees what

Two policy abilities control groups. Both are allowed by the default policy, so turning groups on changes nothing until you restrict them:

| Ability | Controls |
| --- | --- |
| `viewAll` | Seeing every monitor whatever its groups, and putting a site in any group or none. |
| `manageGroups` | The Monitor groups page: creating, editing and deleting groups and choosing their members. |

Restrict them in your policy, for example to admins:

```php
use Awcodes\Vitals\Policies\MonitorPolicy;
use Illuminate\Contracts\Auth\Authenticatable;

class VitalsMonitorPolicy extends MonitorPolicy
{
    public function viewAll(Authenticatable $user): bool
    {
        return $user->is_admin;
    }

    public function manageGroups(Authenticatable $user): bool
    {
        return $user->is_admin;
    }
}
```

See [Authorization](authorization.md) for registering it. The group model has its own policy, `MonitorGroupPolicy`, which defers every ability to `manageGroups`, so there is one place to decide.

Monitors in no group are visible only to users who can view all monitors.

## Alerts by group

Vitals doesn't send notifications itself: Spatie sends them to the notifiable in `config/uptime-monitor.php`. To email each site's group members instead of a fixed address, use a notifiable of your own and ask the monitor for its group members. Laravel passes the notification to the routing method:

```php
use App\Models\User;
use Awcodes\Vitals\Models\Monitor;
use Spatie\UptimeMonitor\Notifications\BaseNotification;
use Spatie\UptimeMonitor\Notifications\Notifiable;

class AlertRecipients extends Notifiable
{
    /** @return array<string, string> */
    public function routeNotificationForMail(?BaseNotification $notification = null): array
    {
        /** @var Monitor $monitor */
        $monitor = $notification->getMonitor();

        return $monitor->groupMembers()->pluck('name', 'email')->all();
    }
}
```

Then set `notifications.notifiable` in `config/uptime-monitor.php` to that class. `groupMembers()` returns each member of any of the monitor's groups once. Decide in the notifiable what happens to monitors in no group, for example sending those to admins.

## In your own code

- `Monitor::query()->visibleTo($user)` scopes a query to the monitors a user can see, following `viewAll` and their groups. It applies whether or not a panel turns groups on, so use it where you list monitors yourself.
- `$monitor->groups` and `$group->monitors` and `$group->members` are ordinary many-to-many relationships.
