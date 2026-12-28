<?php

declare(strict_types=1);

namespace Awcodes\Vitals\Filament\Resources\MonitorGroups;

use Awcodes\Vitals\Actions\RemoveMonitorAction;
use Awcodes\Vitals\Filament\Pages\VitalsPage;
use Awcodes\Vitals\Filament\Resources\MonitorGroups\Pages\ManageMonitorGroups;
use Awcodes\Vitals\Models\Monitor;
use Awcodes\Vitals\Models\MonitorGroup;
use Awcodes\Vitals\Support\MonitorDetails;
use Awcodes\Vitals\Vitals;
use Awcodes\Vitals\VitalsPlugin;
use BackedEnum;
use Closure;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Facades\Filament;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Support\Enums\FontWeight;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rules\Unique;
use Override;
use UnitEnum;

/**
 * Registered by the plugin when ->groups() is on. Through MonitorGroupPolicy,
 * the Monitor policy's manageGroups ability gives access to every group and
 * createGroups to the groups a user owns.
 */
final class MonitorGroupResource extends Resource
{
    protected static ?string $model = MonitorGroup::class;

    protected static ?string $slug = 'monitor-groups';

    protected static ?string $modelLabel = 'monitor group';

    #[Override]
    public static function canAccess(): bool
    {
        return (VitalsPlugin::current()?->hasGroups() ?? false) && parent::canAccess();
    }

    #[Override]
    public static function getNavigationLabel(): string
    {
        return VitalsPlugin::current()?->getGroupsNavigationLabel() ?? 'Monitor groups';
    }

    /**
     * Follows the Vitals page: no icon when its navigation carries none.
     */
    #[Override]
    public static function getNavigationIcon(): ?BackedEnum
    {
        $plugin = VitalsPlugin::current();

        return $plugin instanceof VitalsPlugin && $plugin->getNavigationIcon() === null ? null : Heroicon::OutlinedRectangleGroup;
    }

    #[Override]
    public static function getNavigationGroup(): string | UnitEnum | null
    {
        return VitalsPlugin::current()?->getNavigationGroup();
    }

    #[Override]
    public static function getNavigationSort(): int
    {
        $sort = VitalsPlugin::current()?->getNavigationSort() ?? 100;

        return $sort + 1;
    }

    #[Override]
    public static function form(Schema $schema): Schema
    {
        $details = null;

        return $schema
            ->columns(1)
            ->components([
                TextInput::make('name')
                    ->required()
                    ->maxLength(255)
                    ->unique(ignoreRecord: true, modifyRuleUsing: function (Unique $rule, Get $get): Unique {
                        $owner = self::canManageAll() ? $get('owner_id') : Filament::auth()->id();

                        return blank($owner) ? $rule->whereNull('owner_id') : $rule->where('owner_id', $owner);
                    }),
                Select::make('owner_id')
                    ->label('Owner')
                    ->relationship('owner', Vitals::userTitleAttribute())
                    ->searchable()
                    ->preload()
                    ->helperText('Can manage this group and is always a member. Leave empty for a group only managers of every group can change.')
                    ->visible(fn (): bool => self::canManageAll()),
                Select::make('monitors')
                    ->label('Sites')
                    ->relationship('monitors', 'name', fn (Builder $query): Builder => self::limitToVisible($query))
                    ->getOptionLabelFromRecordUsing(function (Monitor $record) use (&$details): string {
                        $details ??= self::canManageAll() ? MonitorDetails::fromMonitors() : MonitorDetails::for(Filament::auth()->user());

                        return $details->label($record);
                    })
                    ->multiple()
                    // Searching the database would match names other groups use.
                    ->searchable(fn (): bool => self::canManageAll())
                    ->preload()
                    ->rule(fn (?MonitorGroup $record): Closure => function (string $attribute, mixed $value, Closure $fail) use ($record): void {
                        self::refuseLeavingSitesInNoGroup($record, (array) $value, $fail);
                    }),
                Select::make('members')
                    ->label('Members')
                    ->relationship('members', Vitals::userTitleAttribute())
                    ->multiple()
                    ->searchable()
                    ->preload()
                    ->helperText('Members see the sites in this group.')
                    // The list names every user, so owners don't get it.
                    ->visible(fn (): bool => self::canManageAll()),
            ]);
    }

    #[Override]
    public static function table(Table $table): Table
    {
        /** @var array<int> $existing */
        $existing = [];

        return $table
            ->columns([
                TextColumn::make('name')
                    ->weight(FontWeight::Medium)
                    ->searchable()
                    ->sortable(),
                TextColumn::make('owner.' . Vitals::userTitleAttribute())
                    ->label('Owner')
                    ->placeholder('—')
                    ->visible(fn (): bool => self::canManageAll()),
                TextColumn::make('monitors_count')
                    ->label('Sites')
                    ->counts('monitors')
                    ->alignEnd(),
                TextColumn::make('members_count')
                    ->label('Members')
                    ->counts('members')
                    ->alignEnd(),
            ])
            ->defaultSort('name')
            ->recordActions([
                EditAction::make()
                    ->beforeFormValidated(function (MonitorGroup $record) use (&$existing): void {
                        $existing = $record->monitors()->pluck('monitors.id')->all();
                    })
                    ->after(function (MonitorGroup $record) use (&$existing): void {
                        $record->keepOwnerAsMember();
                        self::carryDetailsOver($record, $existing);
                    }),
                DeleteAction::make()
                    ->modalDescription(fn (MonitorGroup $record): string => self::deletesSitesOf($record)
                        ? 'Its sites leave this group. Any that are in no other group are deleted with their history.'
                        : 'Its sites stay in place.')
                    ->using(fn (MonitorGroup $record): bool => self::delete($record)),
            ])
            ->emptyStateHeading('No monitor groups yet')
            ->emptyStateDescription('Group sites, then add the people who should see them.');
    }

    /**
     * Every group for those who manage them all, otherwise the user's own.
     *
     * @return Builder<MonitorGroup>
     */
    #[Override]
    public static function getEloquentQuery(): Builder
    {
        /** @var Builder<MonitorGroup> $query */
        $query = parent::getEloquentQuery();

        return $query->when(! self::canManageAll(), fn (Builder $query): Builder => $query->where('owner_id', Filament::auth()->id()));
    }

    public static function canManageAll(): bool
    {
        return Gate::allows('manageGroups', Monitor::class);
    }

    #[Override]
    public static function getPages(): array
    {
        return [
            'index' => ManageMonitorGroups::route('/'),
        ];
    }

    /**
     * Sites an owner just put in a group keep the names they know them by,
     * when those come from another of their groups. Without this the group
     * would show the monitor's own name, which may be someone else's.
     *
     * @param  array<int>  $existing  The monitors that were in the group already.
     */
    public static function carryDetailsOver(MonitorGroup $group, array $existing = []): void
    {
        $user = Filament::auth()->user();

        if (self::canManageAll() || ! $user instanceof Model) {
            return;
        }

        $details = MonitorDetails::for($user, exceptGroup: $group->id);

        foreach ($group->monitors()->whereKeyNot($existing)->get() as $monitor) {
            if ($details->groupKey($monitor) !== null) {
                $group->monitors()->updateExistingPivot($monitor->getKey(), [
                    'site_name' => $details->name($monitor),
                    'site_server_url' => $details->serverUrl($monitor),
                ]);
            }
        }
    }

    /**
     * Owners delete the sites that only their group had. Everyone else keeps
     * them, as managers of every group always have.
     */
    private static function deletesSitesOf(MonitorGroup $group): bool
    {
        $user = Filament::auth()->user();

        return $user instanceof Model && $group->isOwnedBy($user) && ! Gate::allows('viewAll', Monitor::class);
    }

    /**
     * @param  Builder<Monitor>  $query
     * @return Builder<Monitor>
     */
    private static function limitToVisible(Builder $query): Builder
    {
        return self::canManageAll() ? $query : $query->visibleTo(Filament::auth()->user());
    }

    /**
     * Someone who can't view all monitors would lose sight of a site left in
     * no group, while it kept being checked.
     *
     * @param  array<mixed>  $chosen
     */
    private static function refuseLeavingSitesInNoGroup(?MonitorGroup $group, array $chosen, Closure $fail): void
    {
        if (! $group instanceof MonitorGroup || ! self::deletesSitesOf($group)) {
            return;
        }

        $details = MonitorDetails::for(Filament::auth()->user());
        $stranded = $group->monitors()
            ->whereKeyNot(array_map(intval(...), $chosen))
            ->has('groups', '=', 1)
            ->get()
            ->map(fn (Monitor $monitor): string => $details->label($monitor));

        if ($stranded->isNotEmpty()) {
            $fail($stranded->join(', ', ' and ') . ' would be in no group. Remove ' . ($stranded->count() === 1 ? 'it' : 'them') . ' on the ' . VitalsPage::getNavigationLabel() . ' page instead.');
        }
    }

    private static function delete(MonitorGroup $group): bool
    {
        if (! self::deletesSitesOf($group)) {
            return (bool) $group->delete();
        }

        return DB::transaction(function () use ($group): bool {
            foreach ($group->monitors()->get() as $monitor) {
                resolve(RemoveMonitorAction::class)->handle($monitor, [$group->id]);
            }

            return (bool) $group->delete();
        });
    }
}
