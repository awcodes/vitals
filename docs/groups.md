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

A site can only be monitored once. When someone adds a URL that already exists outside their groups, the form says so and suggests asking someone who manages groups to add it to theirs. The policy can [let them add it themselves](#adding-a-site-that-is-already-monitored) instead.

**Run uptime checks** checks the monitors the user can see.

## Who sees what

Policy abilities control groups. The default policy allows `viewAll` and `manageGroups`, so turning groups on changes nothing until you restrict them:

| Ability | Controls |
| --- | --- |
| `viewAll` | Seeing every monitor whatever its groups, and putting a site in any group or none. |
| `manageGroups` | Every group on the Monitor groups page, their owners and their members. |
| `createGroups` | Creating groups, and editing and deleting [the ones you own](#group-owners). Follows `manageGroups` by default. |
| `addToGroup` | Putting sites in a group you belong to. Receives the group. Allowed by default. |
| `addExisting` | [Adding a site that is already monitored](#adding-a-site-that-is-already-monitored). Denied by default. |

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

See [Authorization](authorization.md) for registering it. The group model has its own policy, `MonitorGroupPolicy`, which defers to these abilities, so there is one place to decide.

Monitors in no group are visible only to users who can view all monitors.

## Group owners

A group can have an owner, who is always a member. Allow `createGroups` for people who should run their own groups:

- They get the Monitor groups page, listing only the groups they own. A group they create is theirs.
- They choose its name and its sites, from the sites they can see. They don't choose members, because that list names every user.
- Deleting their group also deletes the sites that are in no other group, with their history. The confirmation says so.

Someone with `manageGroups` sees every group, can set or clear its owner and chooses its members. A group without an owner is changed only by them. Deleting a user leaves their groups without an owner.

Group names are unique per owner, so several people can each have a group called "My sites".

### Sites in several people's groups

When a site is in a group you own and also in a group you don't, what you change stays on your side. This doesn't apply to users who can view all monitors: they always change the monitor itself.

| Action | What it does |
| --- | --- |
| Edit the name or server URL | Kept for the groups you own. Other groups keep theirs. |
| Edit the URL | Moves the groups you own to the monitor for the new URL, which is created if needed. |
| **Remove** | Takes the site out of the groups you own. It is deleted, with its history, only when that leaves it in no group. |
| Pause, resume and certificate checks | Not offered, because they would affect the other groups. |

If you own every group the site is in, these change or delete the monitor itself. Members who don't own any of its groups also act on the monitor itself, as far as the policy lets them.

### Adding a site that is already monitored

Allow `addExisting` and adding a URL that someone else already monitors puts the existing monitor in the chosen groups, under the name and server URL just entered. It isn't checked again, and its history comes with it, so allow this only where people may see each other's uptime history. They don't see the other groups' names or details for the site.

`Awcodes\Vitals\Events\ExistingMonitorAdded` is dispatched with the monitor and the keys of the groups it was added to. A paused monitor stays paused; listen for the event if you want to resume it.

### Letting people run their own groups

Put together, this policy gives everyone their own groups and lets admins manage everything:

```php
use App\Models\User;
use Awcodes\Vitals\Models\MonitorGroup;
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

    public function createGroups(Authenticatable $user): bool
    {
        return true;
    }

    public function addToGroup(Authenticatable $user, MonitorGroup $group): bool
    {
        return $group->isOwnedBy($user);
    }

    public function addExisting(Authenticatable $user): bool
    {
        return true;
    }
}
```

People need a group before they can add a site, so you may want to create one with each account:

```php
MonitorGroup::create(['name' => 'My sites', 'owner_id' => $user->id]);
```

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
- `MonitorDetails::for($user)` gives the name and server URL a user sees for each monitor: `name($monitor)`, `label($monitor)`, which falls back to the host, and `serverUrl($monitor)`. Use it instead of `$monitor->name` wherever someone who can't view all monitors sees it, including in notifications.
- `$monitor->groups` and `$group->monitors` and `$group->members` are ordinary many-to-many relationships.
