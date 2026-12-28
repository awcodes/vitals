<?php

declare(strict_types=1);

namespace Workbench\Database\Seeders;

use Awcodes\Vitals\Actions\AddMonitorAction;
use Awcodes\Vitals\Models\Monitor;
use Awcodes\Vitals\Models\MonitorGroup;
use Illuminate\Database\Seeder;
use Workbench\Database\Factories\UserFactory;

/**
 * Two people who run their own groups and have a site in common. Log in as
 * ana@example.com or ben@example.com with "password" to see each side.
 */
class GroupOwnersSeeder extends Seeder
{
    public function run(): void
    {
        $sites = Monitor::query()->orderBy('id')->take(4)->get();

        if ($sites->count() < 4) {
            return;
        }

        foreach (['Ana' => $sites->take(2), 'Ben' => $sites->slice(1)] as $name => $own) {
            $user = UserFactory::new()->create(['name' => $name, 'email' => strtolower($name) . '@example.com']);
            $group = MonitorGroup::query()->create(['name' => 'My sites', 'owner_id' => $user->getKey()]);
            $group->keepOwnerAsMember();

            foreach ($own as $site) {
                resolve(AddMonitorAction::class)->handle($site->raw_url, "{$name}: {$site->name}", null, [$group->id], linkExisting: true);
            }
        }
    }
}
