<?php

declare(strict_types=1);

use Awcodes\Vitals\Actions\AddMonitorAction;
use Awcodes\Vitals\Events\ExistingMonitorAdded;
use Awcodes\Vitals\Filament\Pages\VitalsPage;
use Awcodes\Vitals\Filament\Resources\MonitorGroups\MonitorGroupResource;
use Awcodes\Vitals\Filament\Resources\MonitorGroups\Pages\ManageMonitorGroups;
use Awcodes\Vitals\Filament\Widgets\VitalsAlertsWidget;
use Awcodes\Vitals\Models\Monitor;
use Awcodes\Vitals\Models\MonitorCheck;
use Awcodes\Vitals\Models\MonitorGroup;
use Awcodes\Vitals\Policies\MonitorPolicy;
use Awcodes\Vitals\Support\MonitorDetails;
use Awcodes\Vitals\Support\MonitorUrl;
use Awcodes\Vitals\VitalsPlugin;
use Filament\Actions\Action;
use Filament\Actions\Testing\TestAction;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Schema;
use Livewire\Livewire;
use Spatie\UptimeMonitor\Exceptions\CannotSaveMonitor;
use Workbench\App\Models\User;

use function Pest\Livewire\livewire;

/**
 * Users run their own groups and may add sites others already monitor. The
 * admin sees and manages everything.
 */
final class SelfServicePolicy extends MonitorPolicy
{
    public function viewAll(Authenticatable $user): bool
    {
        return $user->email === 'admin@example.com';
    }

    public function manageGroups(Authenticatable $user): bool
    {
        return $user->email === 'admin@example.com';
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

/** A 1.1 policy of an app's own that doesn't extend the package's. */
final class PolicyFromBefore
{
    public function viewAny(): bool
    {
        return true;
    }

    public function create(): bool
    {
        return true;
    }
}

function expectChecks(string ...$urls): void
{
    $artisan = Mockery::mock(Kernel::class);

    foreach ($urls as $url) {
        $artisan->shouldReceive('call')->once()->with('monitor:check-uptime', ['--url' => $url, '--force' => true]);
    }

    $artisan->shouldReceive('call')->with('monitor:check-certificate', Mockery::any());
    Artisan::swap($artisan);
}

// IP literals, so the public-address check needs no DNS lookup.
const SHARED_URL = 'https://93.184.215.14';
const OTHER_URL = 'https://93.184.215.15';

beforeEach(function (): void {
    Gate::policy(Monitor::class, SelfServicePolicy::class);

    $this->admin = User::factory()->create(['email' => 'admin@example.com']);
    $this->ana = User::factory()->create(['name' => 'Ana']);
    $this->ben = User::factory()->create(['name' => 'Ben']);

    $this->anas = MonitorGroup::factory()->create(['name' => 'My sites', 'owner_id' => $this->ana->getKey()]);
    $this->bens = MonitorGroup::factory()->create(['name' => 'My sites', 'owner_id' => $this->ben->getKey()]);

    // Ana added the site first, so its own name and server URL are hers.
    $this->site = Monitor::factory()->create(['name' => 'Ana Secret', 'url' => SHARED_URL, 'server_url' => 'https://ana-server.test']);
    $this->anas->monitors()->attach($this->site);
});

/** Ben has the site too, under his own name. */
function shareWithBen(): void
{
    test()->bens->monitors()->attach(test()->site, ['site_name' => 'Ben Shop', 'site_server_url' => null]);
}

describe('adding a site that is already monitored', function (): void {
    it('links the one monitor under the new owner\'s own details, without checking it again', function (): void {
        Event::fake([ExistingMonitorAdded::class]);
        expectChecks();
        $this->actingAs($this->ben);

        livewire(VitalsPage::class)
            ->callAction('addMonitor', ['name' => 'Ben Shop', 'url' => 'HTTPS://93.184.215.14/'])
            ->assertHasNoFormErrors()
            ->assertCanSeeTableRecords([$this->site])
            ->assertSee('Ben Shop')
            ->assertDontSee('Ana Secret');

        expect(Monitor::query()->count())->toBe(1)
            ->and(MonitorDetails::for($this->ben)->serverUrl($this->site))->toBeNull()
            ->and(MonitorDetails::for($this->ana)->name($this->site))->toBe('Ana Secret')
            ->and(MonitorDetails::for($this->admin)->name($this->site))->toBe('Ana Secret');

        Event::assertDispatched(fn (ExistingMonitorAdded $event): bool => $event->monitor->is($this->site) && $event->groupKeys === [$this->bens->id]);
    });

    it('refuses a site already in one of their own groups', function (): void {
        $this->actingAs($this->ana);

        livewire(VitalsPage::class)
            ->callAction('addMonitor', ['name' => 'Again', 'url' => SHARED_URL])
            ->assertHasFormErrors(['url' => 'This site is already being monitored.']);
    });

    it('creates and checks a site nobody has', function (): void {
        expectChecks(OTHER_URL);
        $this->actingAs($this->ben);

        livewire(VitalsPage::class)
            ->callAction('addMonitor', ['name' => 'New', 'url' => OTHER_URL . '/'])
            ->assertHasNoFormErrors();

        expect(Monitor::query()->where('url', OTHER_URL)->sole()->groupKeys())->toBe([$this->bens->id]);
    });

    it('does not create a second monitor unless linking is allowed', function (): void {
        resolve(AddMonitorAction::class)->handle(SHARED_URL, 'Copy', null, [$this->bens->id]);
    })->throws(CannotSaveMonitor::class);
});

describe('what other people have stays private', function (): void {
    beforeEach(fn () => shareWithBen());

    it('searches only the names the user sees', function (): void {
        $this->actingAs($this->ben);

        livewire(VitalsPage::class)
            ->searchTable('Ana Secret')
            ->assertCanNotSeeTableRecords([$this->site])
            ->searchTable('Ben')
            ->assertCanSeeTableRecords([$this->site]);
    });

    it('sorts by the names the user sees', function (): void {
        $middle = Monitor::factory()->create(['name' => 'B Middle', 'url' => OTHER_URL]);
        $this->bens->monitors()->attach($middle);
        $this->actingAs($this->ben);

        livewire(VitalsPage::class)
            ->sortTable('name')
            ->assertCanSeeTableRecords([$middle, $this->site], inOrder: true)
            ->sortTable('name', 'desc')
            ->assertCanSeeTableRecords([$this->site, $middle], inOrder: true);
    });

    it('fills the edit form with the user\'s own details', function (): void {
        $this->actingAs($this->ben);

        livewire(VitalsPage::class)
            ->mountAction(TestAction::make('edit')->table($this->site))
            ->assertSchemaStateSet(['name' => 'Ben Shop', 'server_url' => null, 'groups' => [$this->bens->id]])
            ->assertDontSee('Ana Secret')
            ->assertDontSee('ana-server.test');
    });

    it('uses the user\'s own name in the alerts widget', function (): void {
        $this->site->update(['uptime_status' => 'down']);
        $this->actingAs($this->ben);

        Livewire::test(VitalsAlertsWidget::class)
            ->assertSee('Ben Shop')
            ->assertDontSee('Ana Secret');
    });
});

describe('changing a site other groups have', function (): void {
    beforeEach(fn () => shareWithBen());

    it('renames it only for the owner\'s groups', function (): void {
        $this->actingAs($this->ana);

        livewire(VitalsPage::class)
            ->callAction(TestAction::make('edit')->table($this->site), ['name' => 'Ana New', 'server_url' => 'https://new.test'])
            ->assertHasNoFormErrors();

        expect(MonitorDetails::for($this->ana)->name($this->site))->toBe('Ana New')
            ->and(MonitorDetails::for($this->ana)->serverUrl($this->site))->toBe('https://new.test')
            ->and(MonitorDetails::for($this->ben)->name($this->site))->toBe('Ben Shop')
            ->and($this->site->refresh()->name)->toBe('Ana Secret');
    });

    it('moves only the owner\'s groups to a new URL', function (): void {
        expectChecks(OTHER_URL);
        $this->actingAs($this->ben);

        livewire(VitalsPage::class)
            ->callAction(TestAction::make('edit')->table($this->site), ['url' => OTHER_URL])
            ->assertHasNoFormErrors();

        $moved = Monitor::query()->where('url', OTHER_URL)->sole();

        expect($moved->groupKeys())->toBe([$this->bens->id])
            ->and($moved->name)->toBe('Ben Shop')
            ->and($this->site->refresh()->groupKeys())->toBe([$this->anas->id])
            ->and($this->site->raw_url)->toBe(SHARED_URL);
    });

    it('offers no pausing or certificate setting, which would reach the others', function (): void {
        $this->actingAs($this->ben);

        livewire(VitalsPage::class)
            ->assertActionHidden(TestAction::make('pause')->table($this->site))
            ->mountAction(TestAction::make('edit')->table($this->site))
            ->assertFormFieldHidden('certificate_check_enabled');

        $this->site->pause();

        livewire(VitalsPage::class)
            ->assertActionHidden(TestAction::make('resume')->table($this->site));
    });

    it('removes it only from the owner\'s groups', function (): void {
        MonitorCheck::factory()->create(['monitor_id' => $this->site->id]);
        $this->actingAs($this->ben);

        livewire(VitalsPage::class)
            ->callAction(TestAction::make('delete')->table($this->site))
            ->assertCanNotSeeTableRecords([$this->site]);

        expect($this->site->groupKeys())->toBe([$this->anas->id])
            ->and(MonitorCheck::query()->count())->toBe(1);
    });

    it('lets someone who sees every monitor change it for everyone', function (): void {
        $this->actingAs($this->admin);

        livewire(VitalsPage::class)
            ->assertActionVisible(TestAction::make('pause')->table($this->site))
            ->callAction(TestAction::make('delete')->table($this->site));

        expect(Monitor::query()->count())->toBe(0);
    });
});

describe('changing a site nobody else has', function (): void {
    it('changes the monitor itself, keeping its history', function (): void {
        expectChecks(OTHER_URL);
        $this->actingAs($this->ana);

        livewire(VitalsPage::class)
            ->assertActionVisible(TestAction::make('pause')->table($this->site))
            ->callAction(TestAction::make('edit')->table($this->site), ['name' => 'Renamed', 'url' => OTHER_URL])
            ->assertHasNoFormErrors();

        expect($this->site->refresh()->name)->toBe('Renamed')
            ->and($this->site->raw_url)->toBe(OTHER_URL)
            ->and(Monitor::query()->count())->toBe(1);
    });

    it('drops the owner\'s own details once they are the only one', function (): void {
        shareWithBen();
        $this->anas->monitors()->detach($this->site);
        $this->actingAs($this->ben);

        livewire(VitalsPage::class)
            ->callAction(TestAction::make('edit')->table($this->site), ['name' => 'Ben Only'])
            ->assertHasNoFormErrors();

        expect($this->site->refresh()->name)->toBe('Ben Only')
            ->and($this->bens->monitors()->sole()->pivot->site_name)->toBeNull();
    });

    it('joins the existing monitor when its new URL is already monitored', function (): void {
        expectChecks();
        $other = Monitor::factory()->create(['name' => 'Ben Other', 'url' => OTHER_URL]);
        $this->bens->monitors()->attach($other);
        $this->actingAs($this->ana);

        livewire(VitalsPage::class)
            ->callAction(TestAction::make('edit')->table($this->site), ['url' => OTHER_URL])
            ->assertHasNoFormErrors();

        expect(Monitor::query()->pluck('id')->all())->toBe([$other->id])
            ->and(MonitorDetails::for($this->ana)->name($other))->toBe('Ana Secret')
            ->and(MonitorDetails::for($this->ben)->name($other))->toBe('Ben Other');
    });

    it('deletes it when removed', function (): void {
        $this->actingAs($this->ana);

        livewire(VitalsPage::class)->callAction(TestAction::make('delete')->table($this->site));

        expect(Monitor::query()->count())->toBe(0);
    });
});

describe('the groups page', function (): void {
    it('lists only the groups a user owns', function (): void {
        $this->bens->members()->attach($this->ana);
        $this->actingAs($this->ana);

        $this->get(MonitorGroupResource::getUrl())->assertOk();

        livewire(ManageMonitorGroups::class)
            ->assertCanSeeTableRecords([$this->anas])
            ->assertCanNotSeeTableRecords([$this->bens]);
    });

    it('makes the creator the owner and a member, whatever the request says', function (): void {
        $this->actingAs($this->ana);

        livewire(ManageMonitorGroups::class)
            ->mountAction('create')
            ->assertFormFieldHidden('owner_id')
            ->assertFormFieldHidden('members')
            ->set('mountedActions.0.data.name', 'Clients')
            ->set('mountedActions.0.data.owner_id', $this->ben->getKey())
            ->callMountedAction()
            ->assertHasNoFormErrors();

        $group = MonitorGroup::query()->where('name', 'Clients')->sole();

        expect($group->isOwnedBy($this->ana))->toBeTrue()
            ->and($group->members()->pluck('users.id')->all())->toBe([$this->ana->getKey()]);
    });

    it('keeps names unique per owner', function (): void {
        $this->actingAs($this->ana);

        livewire(ManageMonitorGroups::class)
            ->callAction('create', ['name' => 'My sites'])
            ->assertHasFormErrors(['name' => 'unique']);

        $this->actingAs($this->admin);

        livewire(ManageMonitorGroups::class)
            ->callAction('create', ['name' => 'My sites'])
            ->assertHasNoFormErrors();
    });

    it('keeps the owner a member when a manager edits the members', function (): void {
        $this->actingAs($this->admin);

        livewire(ManageMonitorGroups::class)
            ->callAction(TestAction::make('edit')->table($this->anas), ['members' => [$this->ben->getKey()]])
            ->assertHasNoFormErrors();

        expect($this->anas->members()->pluck('name')->sort()->values()->all())->toBe(['Ana', 'Ben']);
    });

    it('offers an owner only the sites they can see', function (): void {
        $this->actingAs($this->ben);

        livewire(ManageMonitorGroups::class)
            ->callAction('create', ['name' => 'Grab', 'monitors' => [$this->site->getKey()]])
            ->assertHasFormErrors(['monitors.0']);

        expect($this->site->groupKeys())->toBe([$this->anas->id]);
    });

    it('carries the owner\'s own name into another of their groups', function (): void {
        shareWithBen();
        $this->actingAs($this->ben);

        livewire(ManageMonitorGroups::class)
            ->callAction('create', ['name' => 'Another', 'monitors' => [$this->site->getKey()]])
            ->assertHasNoFormErrors();

        expect(MonitorGroup::query()->where('name', 'Another')->sole()->monitors()->sole()->pivot->site_name)->toBe('Ben Shop');
    });

    it('will not strand a site in no group', function (): void {
        $this->actingAs($this->ana);

        livewire(ManageMonitorGroups::class)
            ->callAction(TestAction::make('edit')->table($this->anas), ['monitors' => []])
            ->assertHasFormErrors(['monitors']);

        expect($this->site->groupKeys())->toBe([$this->anas->id]);
    });

    it('deletes the sites only an owner\'s deleted group had', function (): void {
        $own = Monitor::factory()->create(['url' => OTHER_URL]);
        $this->bens->monitors()->attach($own);
        shareWithBen();
        $this->actingAs($this->ben);

        livewire(ManageMonitorGroups::class)->callAction(TestAction::make('delete')->table($this->bens));

        expect(Monitor::query()->pluck('id')->all())->toBe([$this->site->id])
            ->and(MonitorGroup::query()->pluck('id')->all())->toBe([$this->anas->id]);
    });

    it('leaves sites in place when a manager deletes a group', function (): void {
        $this->actingAs($this->admin);

        livewire(ManageMonitorGroups::class)->callAction(TestAction::make('delete')->table($this->anas));

        expect(Monitor::query()->count())->toBe(1);
    });

    it('leaves the group without an owner when its owner is deleted', function (): void {
        // The suite's SQLite connection doesn't enforce foreign keys.
        $key = collect(Schema::getForeignKeys('monitor_groups'))->firstWhere('columns', ['owner_id']);

        expect($key['on_delete'])->toBe('set null');
    });
});

it('refuses to add to a group the policy keeps closed', function (): void {
    $team = MonitorGroup::factory()->create(['name' => 'Team']);
    $team->members()->attach($this->ben);
    expectChecks();
    $this->actingAs($this->ben);

    livewire(VitalsPage::class)
        ->callAction('addMonitor', ['name' => 'Sneaky', 'url' => OTHER_URL, 'groups' => [$team->getKey()]])
        ->assertHasFormErrors(['groups']);
});

it('runs checks only for the sites the user sees', function (): void {
    Monitor::factory()->create(['url' => OTHER_URL]);
    expectChecks(SHARED_URL);
    $this->actingAs($this->ana);

    livewire(VitalsPage::class)->callAction('runChecks');
});

it('runs no checks for a user without sites', function (): void {
    expectChecks();
    $this->actingAs($this->ben);

    livewire(VitalsPage::class)->callAction('runChecks')->assertNotified();
});

it('adds the app\'s own actions to each site\'s menu', function (): void {
    VitalsPlugin::get()->recordActions([
        Action::make('note')->action(fn (Monitor $record) => $record->update(['pause_reason' => 'noted'])),
    ]);
    $this->actingAs($this->ana);

    livewire(VitalsPage::class)->callAction(TestAction::make('note')->table($this->site));

    expect($this->site->refresh()->pause_reason)->toBe('noted');
});

it('treats the same address written differently as one site', function (string $given, string $expected): void {
    expect(MonitorUrl::normalize($given))->toBe($expected);
})->with([
    ['HTTPS://Example.COM/', 'https://example.com'],
    ['https://example.com/Path/', 'https://example.com/Path'],
    ['https://User:Pass@Example.com', 'https://User:Pass@example.com'],
    ['http://www.example.com', 'http://www.example.com'],
]);

it('upgrades existing group tables, and can run again', function (): void {
    $this->anas->update(['name' => 'Mine']);
    $this->bens->update(['name' => 'Yours']);

    Schema::table('monitor_groups', function (Blueprint $table): void {
        // MySQL keeps an index that a foreign key still needs.
        $table->dropForeign(['owner_id']);
        $table->dropUnique(['owner_id', 'name']);
        $table->dropColumn('owner_id');
        $table->unique('name');
    });
    Schema::table('monitor_group_monitor', fn (Blueprint $table) => $table->dropColumn(['site_name', 'site_server_url']));

    $migration = require __DIR__ . '/../../database/migrations/add_ownership_to_vitals_monitor_groups_tables.php.stub';
    $migration->up();
    $migration->up();

    expect(Schema::hasColumn('monitor_groups', 'owner_id'))->toBeTrue()
        ->and(Schema::hasColumns('monitor_group_monitor', ['site_name', 'site_server_url']))->toBeTrue()
        ->and(Schema::hasIndex('monitor_groups', ['name'], 'unique'))->toBeFalse()
        ->and(Schema::hasIndex('monitor_groups', ['owner_id', 'name'], 'unique'))->toBeTrue()
        ->and(MonitorGroup::query()->pluck('name')->all())->toBe(['Mine', 'Yours']);
});

it('lets members add to their groups under a policy written before addToGroup', function (): void {
    Gate::policy(Monitor::class, PolicyFromBefore::class);
    $team = MonitorGroup::factory()->create(['name' => 'Team']);
    $member = User::factory()->create();
    $team->members()->attach($member);
    expectChecks(OTHER_URL);
    $this->actingAs($member);

    livewire(VitalsPage::class)
        ->callAction('addMonitor', ['name' => 'Team Site', 'url' => OTHER_URL])
        ->assertHasNoFormErrors()
        ->assertSee('Team Site');

    expect(MonitorGroupResource::canAccess())->toBeFalse();
});
