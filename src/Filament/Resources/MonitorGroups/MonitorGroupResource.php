<?php

declare(strict_types=1);

namespace Awcodes\Vitals\Filament\Resources\MonitorGroups;

use Awcodes\Vitals\Filament\Resources\MonitorGroups\Pages\ManageMonitorGroups;
use Awcodes\Vitals\Models\Monitor;
use Awcodes\Vitals\Models\MonitorGroup;
use Awcodes\Vitals\Vitals;
use Awcodes\Vitals\VitalsPlugin;
use BackedEnum;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Enums\FontWeight;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Override;
use UnitEnum;

/**
 * Registered by the plugin when ->groups() is on. Access follows the
 * Monitor policy's manageGroups ability, through MonitorGroupPolicy.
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
        return $schema
            ->columns(1)
            ->components([
                TextInput::make('name')
                    ->required()
                    ->maxLength(255)
                    ->unique(ignoreRecord: true),
                Select::make('monitors')
                    ->label('Sites')
                    ->relationship('monitors', 'name')
                    ->getOptionLabelFromRecordUsing(fn (Monitor $record): string => filled($record->name) ? $record->name : (string) $record->url?->getHost())
                    ->multiple()
                    ->searchable()
                    ->preload(),
                Select::make('members')
                    ->label('Members')
                    ->relationship('members', Vitals::userTitleAttribute())
                    ->multiple()
                    ->searchable()
                    ->preload()
                    ->helperText('Members see the sites in this group.'),
            ]);
    }

    #[Override]
    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('name')
                    ->weight(FontWeight::Medium)
                    ->searchable()
                    ->sortable(),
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
                EditAction::make(),
                DeleteAction::make(),
            ])
            ->emptyStateHeading('No monitor groups yet')
            ->emptyStateDescription('Group sites, then add the people who should see them.');
    }

    #[Override]
    public static function getPages(): array
    {
        return [
            'index' => ManageMonitorGroups::route('/'),
        ];
    }
}
