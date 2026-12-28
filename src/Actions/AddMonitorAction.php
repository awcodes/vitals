<?php

declare(strict_types=1);

namespace Awcodes\Vitals\Actions;

use Awcodes\Vitals\Events\ExistingMonitorAdded;
use Awcodes\Vitals\Models\Monitor;
use Awcodes\Vitals\Support\MonitorUrl;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Spatie\UptimeMonitor\Exceptions\CannotSaveMonitor;

/**
 * Creates a monitor in the given groups, or, when linking is allowed and the
 * site is already monitored, puts the existing monitor in them with its own
 * name and server URL there. Either way there is one monitor per site.
 */
class AddMonitorAction
{
    /**
     * @param  list<int>  $groupKeys
     *
     * @throws CannotSaveMonitor when the site is already monitored and linking isn't allowed
     */
    public function handle(string $url, string $name, ?string $serverUrl, array $groupKeys = [], bool $linkExisting = false): Monitor
    {
        $existing = $linkExisting ? MonitorUrl::find($url) : null;

        if ($existing instanceof Monitor) {
            return $this->link($existing, $name, $serverUrl, $groupKeys);
        }

        try {
            return $this->create($url, $name, $serverUrl, $groupKeys);
        } catch (CannotSaveMonitor | UniqueConstraintViolationException $exception) {
            // Someone else added the site since the lookup.
            $existing = $linkExisting ? MonitorUrl::find($url) : null;

            return $existing instanceof Monitor
                ? $this->link($existing, $name, $serverUrl, $groupKeys)
                : throw $exception;
        }
    }

    /** @param  list<int>  $groupKeys */
    protected function create(string $url, string $name, ?string $serverUrl, array $groupKeys): Monitor
    {
        $url = MonitorUrl::normalize($url);

        return DB::transaction(function () use ($url, $name, $serverUrl, $groupKeys): Monitor {
            $monitor = Monitor::query()->create([
                'url' => $url,
                'name' => $name,
                'server_url' => $serverUrl,
                'uptime_check_method' => 'head',
                'certificate_check_enabled' => str_starts_with($url, 'https://'),
                'uptime_check_interval_in_minutes' => config('uptime-monitor.uptime_check.run_interval_in_minutes'),
            ]);

            if ($groupKeys !== []) {
                $monitor->groups()->attach($groupKeys);
            }

            return $monitor;
        });
    }

    /** @param  list<int>  $groupKeys */
    protected function link(Monitor $monitor, string $name, ?string $serverUrl, array $groupKeys): Monitor
    {
        $new = array_values(array_diff($groupKeys, $monitor->groupKeys()));

        if ($new !== []) {
            $monitor->groups()->attach(array_fill_keys($new, [
                'site_name' => $name,
                'site_server_url' => $serverUrl,
            ]));

            event(new ExistingMonitorAdded($monitor, $new));
        }

        return $monitor;
    }
}
