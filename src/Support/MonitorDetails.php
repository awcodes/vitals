<?php

declare(strict_types=1);

namespace Awcodes\Vitals\Support;

use Awcodes\Vitals\Models\Monitor;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use stdClass;

/**
 * The name and server URL a user sees for each monitor. A group can have its
 * own for a site; without them the monitor's are used. Users who can view
 * all monitors always see the monitor's.
 *
 * When several of a user's groups have the site, one they own comes first,
 * then one with its own details, then the first by name.
 */
final readonly class MonitorDetails
{
    /** @param  array<int, array{group: int, name: string, server_url: ?string}>  $own  By monitor key. */
    private function __construct(private array $own = []) {}

    public static function for(?Authenticatable $user, ?int $exceptGroup = null): self
    {
        if (! $user instanceof Model || Gate::forUser($user)->allows('viewAll', Monitor::class)) {
            return self::fromMonitors();
        }

        $own = DB::table('monitor_group_monitor')
            ->join('monitor_groups', 'monitor_groups.id', '=', 'monitor_group_monitor.monitor_group_id')
            ->join('monitor_group_user', 'monitor_group_user.monitor_group_id', '=', 'monitor_groups.id')
            ->where('monitor_group_user.user_id', $user->getKey())
            ->when($exceptGroup !== null, fn (Builder $query): Builder => $query->where('monitor_groups.id', '!=', $exceptGroup))
            ->get([
                'monitor_group_monitor.monitor_id',
                'monitor_group_monitor.site_name',
                'monitor_group_monitor.site_server_url',
                'monitor_groups.id as group_id',
                'monitor_groups.name as group_name',
                'monitor_groups.owner_id',
            ])
            ->groupBy('monitor_id')
            ->map(fn (Collection $rows): stdClass => $rows->sortBy(fn (stdClass $row): array => [
                (string) $row->owner_id === (string) $user->getKey() ? 0 : 1,
                $row->site_name === null ? 1 : 0,
                $row->group_name,
                $row->group_id,
            ])->first())
            ->filter(fn (stdClass $row): bool => $row->site_name !== null)
            ->map(fn (stdClass $row): array => [
                'group' => (int) $row->group_id,
                'name' => (string) $row->site_name,
                'server_url' => $row->site_server_url,
            ])
            ->all();

        return new self($own);
    }

    /**
     * Every monitor's own name and server URL, whoever is looking.
     */
    public static function fromMonitors(): self
    {
        return new self;
    }

    public function name(Monitor $monitor): ?string
    {
        return $this->own[$monitor->getKey()]['name'] ?? $monitor->name;
    }

    /**
     * The name, or the host for a monitor without one.
     */
    public function label(Monitor $monitor): string
    {
        $name = $this->name($monitor);

        return filled($name) ? $name : (string) $monitor->url?->getHost();
    }

    public function serverUrl(Monitor $monitor): ?string
    {
        $own = $this->own[$monitor->getKey()] ?? null;

        return $own === null ? $monitor->server_url : $own['server_url'];
    }

    /**
     * The group whose own details are shown, or null when the monitor's are.
     */
    public function groupKey(Monitor $monitor): ?int
    {
        return $this->own[$monitor->getKey()]['group'] ?? null;
    }
}
