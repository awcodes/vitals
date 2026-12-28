---
title: Upgrading
description: Move an application with its own spatie/laravel-uptime-monitor page or history tables onto Vitals.
---

# Upgrading

## From 1.1 to 1.2

If no panel calls `->groups()`, there is nothing to do.

If one does, publish and run the new migration as you deploy. The Vitals page and the alerts widget need its columns:

```bash
php artisan vitals:install
php artisan migrate
```

It adds an optional owner to groups, and a site's own name and server URL within a group. Existing groups have no owner and work as before. `vitals:doctor` reports missing columns.

For users who can't view all monitors:

- **Run uptime checks** checks only the monitors they can see, not every one.
- **Add monitor** picks the group for them when they can use only one.

Everything else in [Group owners](groups.md#group-owners) starts when a group has an owner. If your `Monitor` policy doesn't extend `MonitorPolicy`, add `createGroups` and `addExisting` to it to use them.

## From 1.0 to 1.1

1.1 adds [monitor groups](groups.md). They are off until a panel calls `->groups()`, so nothing changes on upgrade. To use them, publish and run the new migration:

```bash
php artisan vitals:install
php artisan migrate
```

`vitals:install` publishes only the migrations you don't have yet, and leaves your config files alone. If you published `config/vitals.php`, add the `groups` keys from the package's copy only if you need to change their defaults.

If your application replaces the `Monitor` policy without extending `MonitorPolicy`, add `viewAll` and `manageGroups` to it before turning groups on. Without them, no one can see monitors outside their own groups or manage groups.

## From 0.1.0 or 0.1.1

Before 0.1.2, the published migrations' `down()` methods dropped the Vitals tables and columns even when your application already had them, so rolling back their batch could delete monitoring history, and monitor names in an application that had `name` before Vitals. Published migrations are yours and are not updated by `composer update`, so make the `down()` method of each of the four Vitals migrations in `database/migrations` empty:

```php
public function down(): void {}
```

Nothing else changes, and there is nothing to migrate.

## From a custom monitoring page

Applications that already run `spatie/laravel-uptime-monitor` usually have a `monitors` table, a `Monitor` model of their own and a page or widget that lists monitors. Vitals is designed to take over from those without losing data.

1. **Install the package** as described in [Installation](installation.md). `vitals:install` leaves your existing `config/uptime-monitor.php` and `create_monitors_table` migration alone.
2. **Run the migrations.** They only add what is missing: any of the five monitor columns (`name`, `server_url`, `paused_at`, `paused_until`, `pause_reason`) and any of the three history tables. Existing monitors keep their current state.
3. **Point Spatie at Vitals** by setting `monitor_model` and `actions.send_uptime_check_request` in `config/uptime-monitor.php`. If you already customised either, keep your class and change its parent instead: extend `Awcodes\Vitals\Models\Monitor` and `Awcodes\Vitals\Support\TimedUptimeCheckRequest`, and call the parent from any method you override. `vitals:doctor` accepts subclasses of both.

   Setting `resend_uptime_check_failed_notification_every_minutes` to `0`, as recommended, changes what your team receives: one notification when an outage is confirmed and one when it recovers, instead of Spatie's reminder every hour while the site stays down. The outage itself is recorded as an incident with its duration.
4. **Replace your schedule entries** for `monitor:check-uptime` and `monitor:check-certificate` with `Vitals::schedule()`, or keep your own entries and add the two Vitals commands. See [Scheduling](scheduling.md). Make sure each check is scheduled only once.
5. **Register the plugin and add the theme `@source` line**, then remove your old page, widget and their tests.
6. **Run `php artisan vitals:doctor`** to confirm the setup.

Monitors without a `name` show their host in the alerts widget and the needs-attention list, and an empty name above the host in the table, until you edit them. If you have many, backfill `name` from the host in a migration of your own.

History starts with the first check after the switch: Spatie never stored past checks, so the history strips fill in over the following 30 days.

## Existing history tables

If your application already has `monitor_checks`, `monitor_incidents` or `monitor_daily_stats` tables, the Vitals migrations skip them. This is only safe when their columns match the Vitals schema. Compare them with the stubs in the package's `database/migrations` directory before migrating.
