<?php

declare(strict_types=1);

namespace Awcodes\Vitals\Actions;

use Awcodes\Vitals\Models\Monitor;
use Awcodes\Vitals\Support\MonitorDetails;
use Awcodes\Vitals\Support\MonitorUrl;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/**
 * Saves an edited monitor. Someone who owns a group with the site changes it
 * only for the groups they own while other groups have it too: the name and
 * server URL are kept on their groups, and a new URL moves their groups to
 * the monitor for that URL. In every other case the monitor itself changes.
 */
class UpdateMonitorAction
{
    public function __construct(
        protected AddMonitorAction $add,
        protected RemoveMonitorAction $remove,
    ) {}

    /**
     * @param  array{name: string, url: string, server_url: ?string, certificate_check_enabled?: bool}  $data
     * @param  list<int>|null  $groupKeys  Every group the monitor should be in, or null to leave them.
     * @return Monitor The monitor for the site now, which is another one when the groups moved.
     */
    public function handle(Monitor $monitor, array $data, ?array $groupKeys = null, ?Authenticatable $user = null): Monitor
    {
        return DB::transaction(function () use ($monitor, $data, $groupKeys, $user): Monitor {
            $scoped = $groupKeys !== null && $user instanceof Model && ! Gate::forUser($user)->allows('viewAll', Monitor::class);
            $isOwner = $scoped && $monitor->groupKeysOwnedBy($user) !== [];
            $isShared = $isOwner && $monitor->isSharedBeyond($user);
            $shownGroup = $scoped ? MonitorDetails::for($user)->groupKey($monitor) : null;
            $added = [];

            if ($groupKeys !== null) {
                $added = $monitor->groups()->sync($groupKeys)['attached'];
            }

            $urlChanged = MonitorUrl::normalize($data['url']) !== MonitorUrl::normalize($monitor->raw_url);

            if ($isOwner && $urlChanged && ($isShared || MonitorUrl::find($data['url']) instanceof Monitor)) {
                $owned = $monitor->groupKeysOwnedBy($user);
                $target = $this->add->handle($data['url'], $data['name'], $data['server_url'], $owned, linkExisting: true);
                $this->remove->handle($monitor, $owned);

                return $target;
            }

            $own = match (true) {
                $isShared => $monitor->groupKeysOwnedBy($user),
                ! $isOwner && $shownGroup !== null => [$shownGroup, ...array_map(intval(...), $added)],
                default => [],
            };

            if ($own !== []) {
                $this->saveOwnDetails($monitor, $own, $data['name'], $data['server_url']);
            }

            if ($isShared) {
                return $monitor;
            }

            if ($isOwner) {
                $this->saveOwnDetails($monitor, $monitor->groupKeysOwnedBy($user), null, null);
            }

            $monitor->update([
                ...($own === [] ? ['name' => $data['name'], 'server_url' => $data['server_url']] : []),
                ...($urlChanged ? ['url' => MonitorUrl::normalize($data['url'])] : []),
                ...(isset($data['certificate_check_enabled']) ? ['certificate_check_enabled' => $data['certificate_check_enabled']] : []),
            ]);

            return $monitor;
        });
    }

    /** @param  list<int>  $groupKeys */
    protected function saveOwnDetails(Monitor $monitor, array $groupKeys, ?string $name, ?string $serverUrl): void
    {
        DB::table('monitor_group_monitor')
            ->where('monitor_id', $monitor->getKey())
            ->whereIn('monitor_group_id', $groupKeys)
            ->update(['site_name' => $name, 'site_server_url' => $serverUrl]);
    }
}
