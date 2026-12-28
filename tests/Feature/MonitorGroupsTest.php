<?php

declare(strict_types=1);

use Awcodes\Vitals\Filament\Pages\VitalsPage;
use Awcodes\Vitals\Filament\Resources\MonitorGroups\MonitorGroupResource;
use Awcodes\Vitals\Filament\Resources\MonitorGroups\Pages\ManageMonitorGroups;
use Awcodes\Vitals\Filament\Widgets\VitalsAlertsWidget;
use Awcodes\Vitals\Models\Monitor;
use Awcodes\Vitals\Models\MonitorGroup;
use Awcodes\Vitals\Policies\MonitorPolicy;
use Awcodes\Vitals\VitalsPlugin;
use Filament\Actions\Testing\TestAction;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Schema;
use Livewire\Livewire;
use Workbench\App\Models\User;

use function Pest\Livewire\livewire;

/**
 * Only the admin sees every monitor and manages groups, as in an app that
 * gives those abilities to its admins.
 */
final class AdminOnlyGroupsPolicy extends MonitorPolicy
{
    public function viewAll(Authenticatable $user): bool
    {
        return $user->email === 'admin@example.com';
    }

    public function manageGroups(Authenticatable $user): bool
    {
        return $user->email === 'admin@example.com';
    }
}

function ignoreChecks(): void
{
    $artisan = Mockery::mock(Kernel::class);
    $artisan->shouldReceive('call');
    Artisan::swap($artisan);
}

beforeEach(function (): void {
    Gate::policy(Monitor::class, AdminOnlyGroupsPolicy::class);

    $this->admin = User::factory()->create(['email' => 'admin@example.com']);
    $this->member = User::factory()->create();

    $this->work = MonitorGroup::factory()->create(['name' => 'Work']);
    $this->personal = MonitorGroup::factory()->create(['name' => 'Personal']);
    $this->work->members()->attach($this->member);

    $this->workSite = Monitor::factory()->create(['name' => 'Work Site']);
    $this->personalSite = Monitor::factory()->create(['name' => 'Personal Site']);
    $this->ungroupedSite = Monitor::factory()->create(['name' => 'Ungrouped Site']);
    $this->work->monitors()->attach($this->workSite);
    $this->personal->monitors()->attach($this->personalSite);
});

describe('visibility', function (): void {
    it('shows every monitor to users the policy lets view all', function (): void {
        expect(Monitor::query()->visibleTo($this->admin)->pluck('name')->sort()->values()->all())
            ->toBe(['Personal Site', 'Ungrouped Site', 'Work Site']);
    });

    it('shows other users only the monitors in their groups', function (): void {
        expect(Monitor::query()->visibleTo($this->member)->pluck('name')->all())->toBe(['Work Site'])
            ->and(Monitor::query()->visibleTo(User::factory()->create())->count())->toBe(0)
            ->and(Monitor::query()->visibleTo(null)->count())->toBe(0);
    });

    it('lists only the visible monitors on the page', function (): void {
        $this->actingAs($this->member);

        livewire(VitalsPage::class)
            ->assertCanSeeTableRecords([$this->workSite])
            ->assertCanNotSeeTableRecords([$this->personalSite, $this->ungroupedSite])
            ->assertSee('1 website');
    });

    it('lists only the visible failing monitors in the alerts widget', function (): void {
        $this->workSite->update(['uptime_status' => 'down']);
        $this->personalSite->update(['uptime_status' => 'down']);
        $this->actingAs($this->member);

        Livewire::test(VitalsAlertsWidget::class)
            ->assertSee('Work Site')
            ->assertDontSee('Personal Site');
    });

    it('cannot act on a monitor outside the user\'s groups', function (): void {
        $this->actingAs($this->member);

        livewire(VitalsPage::class)
            ->assertActionDoesNotExist(TestAction::make('edit')->table($this->personalSite));
    });

    it('filters the table by group', function (): void {
        $this->actingAs($this->admin);

        livewire(VitalsPage::class)
            ->filterTable('group', $this->personal->getKey())
            ->assertCanSeeTableRecords([$this->personalSite])
            ->assertCanNotSeeTableRecords([$this->workSite, $this->ungroupedSite]);
    });

    it('scopes nothing while groups are off', function (): void {
        VitalsPlugin::get()->groups(false);
        $this->actingAs($this->member);

        livewire(VitalsPage::class)
            ->assertCanSeeTableRecords([$this->workSite, $this->personalSite, $this->ungroupedSite])
            ->mountAction('addMonitor')
            ->assertFormFieldDoesNotExist('groups');
    });
});

describe('adding and editing monitors', function (): void {
    it('puts a new site in one of the member\'s groups', function (): void {
        ignoreChecks();
        $this->personal->members()->attach($this->member);
        $this->actingAs($this->member);

        livewire(VitalsPage::class)
            ->callAction('addMonitor', ['name' => 'New Work Site', 'url' => 'https://93.184.215.14'])
            ->assertHasFormErrors(['groups' => 'required']);

        livewire(VitalsPage::class)
            ->callAction('addMonitor', ['name' => 'New Work Site', 'url' => 'https://93.184.215.14', 'groups' => [$this->work->getKey()]])
            ->assertHasNoFormErrors();

        expect(Monitor::query()->where('name', 'New Work Site')->sole()->groups()->pluck('name')->all())->toBe(['Work']);
    });

    it('offers a member only their own groups', function (): void {
        ignoreChecks();
        $this->actingAs($this->member);

        livewire(VitalsPage::class)
            ->callAction('addMonitor', ['name' => 'Sneaky', 'url' => 'https://93.184.215.14', 'groups' => [$this->personal->getKey()]])
            ->assertHasFormErrors(['groups']);

        expect(Monitor::query()->where('name', 'Sneaky')->exists())->toBeFalse();
    });

    it('lets an admin add a site to no group', function (): void {
        ignoreChecks();
        $this->actingAs($this->admin);

        livewire(VitalsPage::class)
            ->callAction('addMonitor', ['name' => 'Loose Site', 'url' => 'https://93.184.215.14'])
            ->assertHasNoFormErrors();

        expect(Monitor::query()->where('name', 'Loose Site')->sole()->groups()->count())->toBe(0);
    });

    it('keeps the groups a member can\'t see when they edit a site', function (): void {
        // An IP literal, so the public-address check needs no DNS lookup.
        $this->workSite->update(['url' => 'https://93.184.215.14']);
        $this->personal->monitors()->attach($this->workSite);
        $this->actingAs($this->member);

        livewire(VitalsPage::class)
            ->mountAction(TestAction::make('edit')->table($this->workSite))
            ->assertSchemaStateSet(['groups' => [$this->work->getKey()]])
            ->callMountedAction()
            ->assertHasNoFormErrors();

        expect($this->workSite->groups()->pluck('name')->sort()->values()->all())->toBe(['Personal', 'Work']);
    });

    it('tells a member when a site they can\'t see is already monitored', function (): void {
        $this->personalSite->update(['url' => 'https://93.184.215.14']);
        $this->actingAs($this->member);

        livewire(VitalsPage::class)
            ->callAction('addMonitor', ['name' => 'Duplicate', 'url' => 'https://93.184.215.14', 'groups' => [$this->work->getKey()]])
            ->assertHasFormErrors(['url' => 'This site is already being monitored. Ask someone who manages groups to add it to yours.']);

        expect(Monitor::query()->count())->toBe(3);
    });
});

describe('managing groups', function (): void {
    it('lets users who manage groups create one with sites and members', function (): void {
        $this->actingAs($this->admin);

        livewire(ManageMonitorGroups::class)
            ->callAction('create', [
                'name' => 'Clients',
                'monitors' => [$this->workSite->getKey(), $this->ungroupedSite->getKey()],
                'members' => [$this->member->getKey()],
            ])
            ->assertHasNoFormErrors();

        $group = MonitorGroup::query()->where('name', 'Clients')->sole();

        expect($group->monitors()->pluck('name')->sort()->values()->all())->toBe(['Ungrouped Site', 'Work Site'])
            ->and($group->members()->pluck('users.id')->all())->toBe([$this->member->getKey()]);
    });

    it('refuses a duplicate group name', function (): void {
        $this->actingAs($this->admin);

        livewire(ManageMonitorGroups::class)
            ->callAction('create', ['name' => 'Work'])
            ->assertHasFormErrors(['name' => 'unique']);
    });

    it('keeps the group page from users who can\'t manage groups', function (): void {
        $this->actingAs($this->member);

        expect(MonitorGroupResource::canAccess())->toBeFalse();

        $this->get(MonitorGroupResource::getUrl())->assertForbidden();
    });

    it('hides the group page while groups are off', function (): void {
        VitalsPlugin::get()->groups(false);
        $this->actingAs($this->admin);

        expect(MonitorGroupResource::canAccess())->toBeFalse();
    });

    it('takes a deleted group off its sites without deleting them', function (): void {
        $this->work->delete();

        expect(Monitor::query()->count())->toBe(3)
            ->and($this->workSite->groups()->count())->toBe(0);
    });
});

it('lists the members of a monitor\'s groups once each', function (): void {
    $this->personal->members()->attach([$this->member->getKey(), $this->admin->getKey()]);
    $this->personal->monitors()->attach($this->workSite);

    expect($this->workSite->groupMembers()->pluck('email')->sort()->values()->all())
        ->toBe(['admin@example.com', $this->member->email])
        ->and($this->ungroupedSite->groupMembers())->toBeEmpty();
});

it('reports missing group tables when a panel turns groups on', function (): void {
    Schema::drop('monitor_group_user');

    $this->artisan('vitals:doctor')
        ->expectsOutputToContain('monitor_group_user is missing')
        ->assertFailed();
});
