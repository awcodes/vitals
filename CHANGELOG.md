# Changelog

All notable changes to `awcodes/vitals` are documented in this file.

## 1.2.0 - 2026-12-28

- Groups can have an owner. A new `createGroups` ability lets people create
  groups and manage the ones they own; `manageGroups` still covers every group.
  Group names are now unique per owner.
- A site can have its own name and server URL in a group. When a site is also in
  groups an owner doesn't own, their edits, URL changes and removal affect only
  their groups, and pausing isn't offered.
- A new `addExisting` ability, denied by default, puts a site that is already
  monitored in the user's groups instead of refusing it, and dispatches
  `ExistingMonitorAdded`. A new `addToGroup` ability can close a group to its
  members' additions.
- `VitalsPlugin::recordActions()` adds your own actions to each site's menu.
- `MonitorDetails::for($user)` gives the name and server URL a user sees.
- URLs that differ only in the case of the scheme or host are one site.
- For users who can't view all monitors, **Run uptime checks** checks only the
  monitors they can see, and Add monitor picks their group when there is one.
- A new migration, `add_ownership_to_vitals_monitor_groups_tables`. Apps using
  groups must publish and run it. See the upgrade guide.

## 1.1.0 - 2026-12-15

- Monitor groups, off until a panel calls `VitalsPlugin::make()->groups()`. A
  group is a name, a set of monitors and a set of users. With groups on, users
  see only the monitors in their groups on the Vitals page and in the alerts
  widget, unless the policy's new `viewAll` ability lets them see every one. A
  Monitor groups page manages groups for users with the new `manageGroups`
  ability, and Add monitor and Edit gain a Groups field. Each site is still
  checked once, whatever its groups.
- `Monitor::groups()`, `Monitor::groupMembers()` and the
  `Monitor::visibleTo($user)` scope, for apps that list monitors or route
  alerts by group themselves.
- A new migration, `create_vitals_monitor_groups_tables`. Run
  `php artisan vitals:install` and migrate to publish it. `vitals:doctor`
  reports its tables when a panel turns groups on.

## 1.0.1 - 2026-12-15

- Sites reached through NAT64 are judged by the IPv4 address they embed.
  `PublicHost` rejected every `64:ff9b::/96` address, so on IPv6-only hosting
  with DNS64, such as Laravel Cloud, every IPv4-only site failed the
  public-address rule when added, and a redirect to one was blocked. NAT64
  addresses that embed a private or reserved IPv4 address are still rejected.

## 1.0.0 - 2026-11-23

- First stable release. The public surface — config keys, plugin options,
  policy abilities, table columns and command names — follows semantic
  versioning from here.
- No code changes from 0.1.2. Two applications run it: aw.codes in
  production, and Relay.
- `1.x` is now the default branch.

## 0.1.2 - 2026-11-23

- The migrations' `down()` methods drop nothing. They used to drop the Vitals
  tables and columns even when the application already had them, so a
  rollback could delete an adopting application's monitoring history.
  Applications on 0.1.0 or 0.1.1 should empty `down()` in their published
  copies; see Upgrading.

## 0.1.1 - 2026-11-23

From adopting Vitals in a second application:

- `VitalsPlugin::navigationIcon()` accepts an icon enum, or `null` to show no
  icon in a panel whose navigation carries none.
- `Vitals::schedule()` takes the `Schedule` as optional, so `routes/console.php`
  can call `Vitals::schedule()` without resolving one.
- Docs: scheduling from `routes/console.php`, where the stylesheet is published,
  and how the recommended notification setting changes what an adopting team
  receives.

## 0.1.0 - 2026-11-21

- Initial package scaffold: Workbench, agent tooling and CI.
- Monitoring domain: the `Monitor` model (extending Spatie's), check
  history, incidents and daily summaries, health and certificate states,
  the private-address and redirect guards, and retention.
- Commands `monitors:prune-history` and `monitors:resume-expired-pauses`.
- Idempotent migration stubs, published into the app.
- `MonitorPolicy`, registered for the `Monitor` model unless the app has its
  own; swap it with `vitals.policy`.
- `config/vitals.php`, including a display `timezone` setting.
- `VitalsDemoSeeder` for local development.
- The Vitals page: summary strip, attention list, monitor table with 30-day
  history, inspection slide-over, and add, edit, pause, resume, check and
  delete actions, each authorized through `MonitorPolicy`.
- `VitalsAlertsWidget` for the dashboard.
- `VitalsPlugin` with `navigationLabel()`, `navigationIcon()`,
  `navigationGroup()`, `navigationSort()`, `slug()`, `timezone()` and
  `alertsWidget()`.
- The `vitals-heartbeat` icon and a small stylesheet registered as a Filament
  asset.
- `vitals:install`, which also publishes the uptime-monitor config and
  migration when the app has not yet, and prints the settings to change.
- `vitals:doctor`, a read-only check of the uptime-monitor settings, tables and
  panel themes.
- `Vitals::schedule()`, which registers the four scheduled commands.
- Documentation in `docs/`.
- `Monitor` and `TimedUptimeCheckRequest` can be extended, for apps that already
  customise Spatie's monitor model or request action.
- `vitals.allow_private_addresses` lets apps that monitor internal services
  turn off the private-address guards.
