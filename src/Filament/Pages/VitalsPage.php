<?php

declare(strict_types=1);

namespace Awcodes\Vitals\Filament\Pages;

use Awcodes\Vitals\Actions\AddMonitorAction;
use Awcodes\Vitals\Actions\RemoveMonitorAction;
use Awcodes\Vitals\Actions\UpdateMonitorAction;
use Awcodes\Vitals\Enums\CertificateHealth;
use Awcodes\Vitals\Enums\MonitorHealth;
use Awcodes\Vitals\Filament\Widgets\VitalsAlertsWidget;
use Awcodes\Vitals\Models\Monitor;
use Awcodes\Vitals\Models\MonitorGroup;
use Awcodes\Vitals\Support\MonitorDetails;
use Awcodes\Vitals\Support\MonitorInspection;
use Awcodes\Vitals\Support\MonitorUrl;
use Awcodes\Vitals\Support\PublicHost;
use Awcodes\Vitals\Support\UptimeHistory;
use Awcodes\Vitals\Vitals;
use Awcodes\Vitals\VitalsPlugin;
use BackedEnum;
use Carbon\CarbonImmutable;
use Closure;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\Concerns\InteractsWithActions;
use Filament\Actions\Contracts\HasActions;
use Filament\Actions\DeleteAction;
use Filament\Facades\Filament;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\Field;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Infolists\Components\ViewEntry;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Panel;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Concerns\InteractsWithSchemas;
use Filament\Schemas\Contracts\HasSchemas;
use Filament\Support\Enums\FontWeight;
use Filament\Support\Enums\Width;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Columns\ViewColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\Gate;
use Override;
use UnitEnum;

final class VitalsPage extends Page implements HasActions, HasSchemas, HasTable
{
    use InteractsWithActions;
    use InteractsWithSchemas;
    use InteractsWithTable;

    /** @var array<string, string> */
    private const array STATE_FILTERS = [
        'attention' => 'Needs attention',
        'issues' => 'Down or degraded',
        'unknown' => 'Never checked or stale',
        'healthy' => 'Healthy',
        'paused' => 'Paused',
    ];

    protected string $view = 'vitals::pages.vitals';

    private ?UptimeHistory $history = null;

    /** @var Collection<int, Monitor>|null */
    private ?Collection $monitors = null;

    private ?MonitorDetails $details = null;

    /** @var array{owned: list<int>, shared: list<int>}|null */
    private ?array $ownership = null;

    public static function getSlug(?Panel $panel = null): string
    {
        return VitalsPlugin::current($panel)?->getSlug() ?? 'vitals';
    }

    public static function getNavigationLabel(): string
    {
        return VitalsPlugin::current()?->getNavigationLabel() ?? 'Vitals';
    }

    public static function getNavigationIcon(): string | BackedEnum | null
    {
        $plugin = VitalsPlugin::current();

        return $plugin instanceof VitalsPlugin ? $plugin->getNavigationIcon() : 'vitals-heartbeat';
    }

    public static function getNavigationGroup(): string | UnitEnum | null
    {
        return VitalsPlugin::current()?->getNavigationGroup();
    }

    public static function getNavigationSort(): ?int
    {
        $plugin = VitalsPlugin::current();

        return $plugin instanceof VitalsPlugin ? $plugin->getNavigationSort() : 100;
    }

    public static function canAccess(): bool
    {
        return Gate::allows('viewAny', Monitor::class);
    }

    #[Override]
    public function getTitle(): string
    {
        return self::getNavigationLabel();
    }

    #[Override]
    public function getSubheading(): ?string
    {
        $monitors = $this->monitors();

        if ($monitors->isEmpty()) {
            return null;
        }

        $lastCheck = $monitors->max('uptime_last_check_date');

        return collect([
            $monitors->count() . ' ' . str('website')->plural($monitors->count()),
            $lastCheck ? 'last check ' . $lastCheck->diffForHumans() : 'not checked yet',
        ])->implode(' · ');
    }

    public function table(Table $table): Table
    {
        return $table
            ->query($this->monitorQuery()->with('latestCheck'))
            ->defaultSort(fn (Builder $query): Builder => $this->orderByAttention($query))
            ->header(fn (): View => view('vitals::components.table-header', $this->tableHeaderData()))
            ->columns([
                TextColumn::make('name')
                    ->label('Website')
                    ->state(fn (Monitor $record): ?string => $this->details()->name($record))
                    ->weight(FontWeight::Medium)
                    ->description(fn (Monitor $record): string => (string) $record->url?->getHost())
                    ->searchable(query: fn (Builder $query, string $search): Builder => $this->searchMonitors($query, $search))
                    ->sortable(query: fn (Builder $query, string $direction): Builder => $this->orderByName($query, $direction)),
                TextColumn::make('health')
                    ->label('Status')
                    ->badge()
                    ->state(fn (Monitor $record): MonitorHealth => $record->health())
                    ->formatStateUsing(fn (Monitor $record): string => $record->statusLabel())
                    ->description(fn (Monitor $record): ?string => $record->pauseDescription()),
                TextColumn::make('uptime')
                    ->label('Uptime')
                    ->state(fn (Monitor $record): ?float => $this->history()->uptimePercentage($record))
                    ->formatStateUsing(fn (float $state): string => $this->formatUptime($state))
                    ->placeholder('—')
                    ->alignEnd()
                    ->extraAttributes(['class' => 'tabular-nums'])
                    ->tooltip(fn (Monitor $record): ?string => $this->uptimeTooltip($record))
                    ->visibleFrom('sm'),
                ViewColumn::make('history')
                    ->label('Last ' . config('vitals.history_days') . ' days')
                    ->view('vitals::components.uptime-strip')
                    ->state(fn (Monitor $record): array => $this->history()->days($record))
                    ->visibleFrom('lg'),
                TextColumn::make('response')
                    ->label('Response')
                    ->state(fn (Monitor $record): int | string | null => match (true) {
                        $record->latestCheck === null => null,
                        ! $record->latestCheck->succeeded => 'Failed',
                        default => $record->latestCheck->response_time_ms,
                    })
                    ->formatStateUsing(fn (int | string $state): string => is_int($state) ? number_format($state) . ' ms' : $state)
                    ->color(fn (Monitor $record): ?string => match (true) {
                        $record->latestCheck?->succeeded === false => 'danger',
                        $record->isSlow() => 'warning',
                        default => null,
                    })
                    ->placeholder('—')
                    ->alignEnd()
                    ->extraAttributes(['class' => 'tabular-nums'])
                    ->visibleFrom('lg'),
                TextColumn::make('certificate')
                    ->label('SSL')
                    ->state(fn (Monitor $record): CertificateHealth => $record->certificateHealth())
                    ->formatStateUsing(fn (Monitor $record): string => $this->certificateSummary($record))
                    ->badge(fn (CertificateHealth $state): bool => $state->needsAttention())
                    ->color(fn (CertificateHealth $state): string => $state->needsAttention() ? $state->getColor() : 'gray')
                    ->tooltip(fn (Monitor $record): ?string => $record->certificate_expiration_date?->toImmutable()->timezone(Vitals::timezone())->format('\E\x\p\i\r\e\s M j, Y'))
                    ->visibleFrom('sm'),
                TextColumn::make('uptime_last_check_date')
                    ->label('Last checked')
                    ->since()
                    ->dateTimeTooltip(timezone: Vitals::timezone())
                    ->placeholder('Never')
                    ->color(fn (Monitor $record): string => $record->statusLabel() === 'Stale' ? 'warning' : 'gray')
                    ->sortable()
                    ->visibleFrom('md'),
            ])
            ->filters([
                SelectFilter::make('state')
                    ->label('Status')
                    ->options(self::STATE_FILTERS)
                    ->query(fn (Builder $query, array $data): Builder => blank($data['value'] ?? null)
                        ? $query
                        : $query->whereKey($this->monitorKeysForState((string) $data['value']))),
                Filter::make('certificate')
                    ->label('SSL needs attention')
                    ->toggle()
                    ->query(fn (Builder $query): Builder => $query->whereKey($this->monitorKeysWithCertificateIssues())),
                SelectFilter::make('group')
                    ->label('Group')
                    ->options(fn (): array => $this->visibleGroupOptions())
                    ->query(fn (Builder $query, array $data): Builder => blank($data['value'] ?? null)
                        ? $query
                        : $query->whereHas('groups', fn (Builder $groups): Builder => $groups->whereKey($data['value'])))
                    ->visible(fn (): bool => $this->hasGroups()),
                TernaryFilter::make('paused')
                    ->label('Monitoring')
                    ->trueLabel('Paused')
                    ->falseLabel('Active')
                    ->queries(
                        true: fn (Builder $query): Builder => $query->whereNotNull('paused_at'),
                        false: fn (Builder $query): Builder => $query->whereNull('paused_at'),
                    ),
            ])
            ->recordAction('inspect')
            ->recordActions([
                $this->inspectAction(),
                ActionGroup::make([
                    $this->checkNowAction(),
                    $this->editAction(),
                    $this->pauseAction(),
                    $this->resumeAction(),
                    Action::make('openServer')
                        ->label('Open server')
                        ->icon(Heroicon::OutlinedServer)
                        ->authorize('view')
                        ->visible(fn (Monitor $record): bool => filled($this->details()->serverUrl($record)))
                        ->url(fn (Monitor $record): ?string => $this->details()->serverUrl($record), shouldOpenInNewTab: true),
                    ...(VitalsPlugin::current()?->getRecordActions() ?? []),
                    $this->deleteAction(),
                ]),
            ])
            ->emptyStateHeading('No websites monitored yet')
            ->emptyStateDescription('Add a website to start checking its uptime and SSL certificate.')
            ->paginated([25, 50, 'all']);
    }

    /**
     * Quick filter used by the summary strip. Selecting the active state
     * again clears it.
     */
    public function filterMonitorsByState(?string $state = null): void
    {
        $state = array_key_exists((string) $state, self::STATE_FILTERS) ? $state : null;
        $current = $this->tableFilters['state']['value'] ?? null;

        $this->tableFilters['state']['value'] = $state === $current ? null : $state;

        $this->updatedTableFilters();
    }

    public function filterMonitorsByCertificate(): void
    {
        $this->tableFilters['certificate']['isActive'] = ! ($this->tableFilters['certificate']['isActive'] ?? false);

        $this->updatedTableFilters();
    }

    public function runChecksAction(): Action
    {
        return Action::make('runChecks')
            ->label('Run uptime checks')
            ->icon(Heroicon::OutlinedArrowPath)
            ->authorize('runChecks', Monitor::class)
            ->color('gray')
            ->action(function (): void {
                if ($this->isScoped()) {
                    $urls = $this->monitors()->map(fn (Monitor $monitor): string => $monitor->raw_url);

                    // An empty --url would check every monitor.
                    if ($urls->isNotEmpty()) {
                        Artisan::call('monitor:check-uptime', ['--url' => $urls->implode(','), '--force' => true]);
                    }
                } else {
                    Artisan::call('monitor:check-uptime', ['--force' => true]);
                }

                $this->refreshMonitors();

                Notification::make()->title('Uptime checks finished')->success()->send();
            });
    }

    public function addMonitorAction(): Action
    {
        return Action::make('addMonitor')
            ->label('Add monitor')
            ->icon(Heroicon::Plus)
            ->authorize('create', Monitor::class)
            ->modalWidth(Width::Medium)
            ->schema($this->monitorFormSchema())
            ->action(function (array $data): void {
                $monitor = resolve(AddMonitorAction::class)->handle(
                    (string) $data['url'],
                    $data['name'],
                    $data['server_url'] ?? null,
                    $this->hasGroups() ? $this->allowedGroupKeys($data['groups'] ?? []) : [],
                    linkExisting: $this->canAddExisting(),
                );

                $this->runFirstChecksFor($monitor);
            });
    }

    #[Override]
    protected function getHeaderActions(): array
    {
        return [
            $this->runChecksAction(),
            $this->addMonitorAction(),
        ];
    }

    /**
     * @return array{
     *     segments: list<array{state: ?string, label: string, count: int, color: string}>,
     *     activeState: ?string,
     *     certificateCount: int,
     *     certificateFilterActive: bool,
     *     issues: list<array{key: int, name: string, message: string, color: string, more: int}>,
     *     issueCount: int,
     * }
     */
    private function tableHeaderData(): array
    {
        $monitors = $this->monitors();
        $attention = $monitors->filter(fn (Monitor $monitor): bool => $monitor->needsAttention());

        $issues = $attention
            ->sortBy(fn (Monitor $monitor): array => [$monitor->issues()[0]['priority'], $this->details()->name($monitor)])
            ->take((int) config('vitals.attention_limit'))
            ->map(function (Monitor $monitor): array {
                $issues = $monitor->issues();

                return [
                    'key' => $monitor->id,
                    'name' => (string) ($this->details()->name($monitor) ?? $monitor->url?->getHost()),
                    'message' => $issues[0]['message'],
                    'color' => $issues[0]['color'],
                    'more' => count($issues) - 1,
                ];
            })
            ->values()
            ->all();

        return [
            'segments' => [
                ['state' => null, 'label' => 'All', 'count' => $monitors->count(), 'color' => 'none'],
                ['state' => 'healthy', 'label' => 'Healthy', 'count' => count($this->monitorKeysForState('healthy')), 'color' => 'success'],
                ['state' => 'issues', 'label' => 'Down or degraded', 'count' => count($this->monitorKeysForState('issues')), 'color' => 'danger'],
                ['state' => 'unknown', 'label' => 'Unknown', 'count' => count($this->monitorKeysForState('unknown')), 'color' => 'gray'],
                ['state' => 'paused', 'label' => 'Paused', 'count' => count($this->monitorKeysForState('paused')), 'color' => 'gray'],
            ],
            'activeState' => $this->tableFilters['state']['value'] ?? null,
            'certificateCount' => count($this->monitorKeysWithCertificateIssues()),
            'certificateFilterActive' => (bool) ($this->tableFilters['certificate']['isActive'] ?? false),
            'issues' => $issues,
            'issueCount' => $attention->count(),
        ];
    }

    /** @return list<int> */
    private function monitorKeysForState(string $state): array
    {
        return $this->monitors()
            ->filter(fn (Monitor $monitor): bool => match ($state) {
                'attention' => $monitor->needsAttention(),
                'issues' => in_array($monitor->health(), [MonitorHealth::Down, MonitorHealth::Degraded], true),
                'unknown' => $monitor->health() === MonitorHealth::Unknown,
                'healthy' => $monitor->health() === MonitorHealth::Healthy,
                'paused' => $monitor->health() === MonitorHealth::Paused,
                default => true,
            })
            ->modelKeys();
    }

    /** @return list<int> */
    private function monitorKeysWithCertificateIssues(): array
    {
        return $this->monitors()
            ->filter(fn (Monitor $monitor): bool => ! $monitor->isPaused() && $monitor->certificateHealth()->needsAttention())
            ->modelKeys();
    }

    /**
     * Orders by the same status rules the page displays, then by name. The
     * rank is computed in PHP and applied as a CASE over the primary key, so
     * it works on both SQLite and MySQL.
     *
     * @param  Builder<Monitor>  $query
     * @return Builder<Monitor>
     */
    private function orderByAttention(Builder $query): Builder
    {
        $ranks = $this->monitors()->mapWithKeys(fn (Monitor $monitor): array => [$monitor->id => $monitor->attentionRank()]);

        if ($ranks->isNotEmpty()) {
            $query->orderByRaw(
                'case id ' . str_repeat('when ? then ? ', $ranks->count()) . 'else 9 end',
                $ranks->flatMap(fn (int $rank, int $id): array => [$id, $rank])->values()->all(),
            );
        }

        return $this->orderByName($query);
    }

    /**
     * By the names the user sees. Ordering by the monitor's own name would
     * hint at names other groups use.
     *
     * @param  Builder<Monitor>  $query
     * @return Builder<Monitor>
     */
    private function orderByName(Builder $query, string $direction = 'asc'): Builder
    {
        $direction = $direction === 'desc' ? 'desc' : 'asc';

        if (! $this->isScoped() || $this->monitors()->isEmpty()) {
            return $query->orderBy('name', $direction);
        }

        $keys = $this->monitors()
            ->sortBy(fn (Monitor $monitor): string => (string) $this->details()->name($monitor), SORT_STRING | SORT_FLAG_CASE)
            ->values()
            ->modelKeys();

        return $query->orderByRaw(
            'case id ' . str_repeat('when ? then ? ', count($keys)) . "else 0 end {$direction}",
            collect($keys)->flatMap(fn (int $id, int $position): array => [$id, $position])->all(),
        );
    }

    /**
     * Matches the names the user sees, never one another group uses.
     *
     * @param  Builder<Monitor>  $query
     * @return Builder<Monitor>
     */
    private function searchMonitors(Builder $query, string $search): Builder
    {
        if (! $this->isScoped()) {
            return $query->where(fn (Builder $query): Builder => $query
                ->whereLike('name', "%{$search}%")
                ->orWhereLike('url', "%{$search}%"));
        }

        return $query->whereKey($this->monitors()
            ->filter(fn (Monitor $monitor): bool => mb_stripos($this->details()->name($monitor) . "\n" . $monitor->raw_url, $search) !== false)
            ->modelKeys());
    }

    private function inspectAction(): Action
    {
        return Action::make('inspect')
            ->label('Inspect')
            ->icon(Heroicon::OutlinedMagnifyingGlass)
            ->authorize('view')
            ->iconButton()
            ->color('gray')
            ->slideOver()
            ->modalWidth(Width::TwoExtraLarge)
            ->modalHeading(fn (Monitor $record): string => $this->details()->name($record) ?? $record->raw_url)
            ->modalDescription(fn (Monitor $record): string => $record->raw_url)
            ->schema(fn (Monitor $record): array => $this->inspectionSchema($record))
            ->extraModalWindowAttributes(['class' => 'vitals-inspect'])
            ->modalSubmitAction(false)
            ->modalCancelAction(false);
    }

    /**
     * Current health first, then performance, certificate and incidents.
     *
     * @return list<Component>
     */
    private function inspectionSchema(Monitor $record): array
    {
        $inspection = MonitorInspection::for($record, $this->history(), Vitals::timezone());
        $section = fn (string $view): ViewEntry => ViewEntry::make($view)
            ->hiddenLabel()
            ->view("vitals::components.inspection.{$view}")
            ->state($inspection);

        return [
            $section('health'),
            Section::make('Performance and uptime')
                ->contained(false)
                ->schema([$section('performance')]),
            Section::make('SSL certificate')
                ->contained(false)
                ->schema([$section('certificate')]),
            Section::make('Recent incidents')
                ->contained(false)
                ->schema([$section('incidents')]),
        ];
    }

    private function checkNowAction(): Action
    {
        return Action::make('checkNow')
            ->label('Check now')
            ->icon(Heroicon::OutlinedArrowPath)
            ->authorize('runChecks', Monitor::class)
            ->visible(fn (Monitor $record): bool => ! $record->isPaused())
            ->action(fn (Monitor $record) => $this->runChecksFor($record));
    }

    private function editAction(): Action
    {
        return Action::make('edit')
            ->label('Edit')
            ->icon(Heroicon::OutlinedPencilSquare)
            ->authorize('update')
            ->modalWidth(Width::Medium)
            ->fillForm(fn (Monitor $record): array => [
                'name' => $this->details()->name($record),
                'url' => $record->raw_url,
                'server_url' => $this->details()->serverUrl($record),
                'certificate_check_enabled' => $record->certificate_check_enabled,
                'groups' => $this->hasGroups() ? $this->allowedGroupKeys($record->groups()->pluck('monitor_groups.id')->all()) : [],
            ])
            ->schema(fn (Monitor $record): array => [
                ...$this->monitorFormSchema($record),
                Toggle::make('certificate_check_enabled')
                    ->label('Check SSL certificate')
                    ->visible(! $this->isSharedBeyondUser($record)),
            ])
            ->action(function (Monitor $record, array $data): void {
                $url = $record->raw_url;

                $monitor = resolve(UpdateMonitorAction::class)->handle(
                    $record,
                    [
                        'name' => $data['name'],
                        'url' => (string) $data['url'],
                        'server_url' => $data['server_url'] ?? null,
                        ...(isset($data['certificate_check_enabled']) ? ['certificate_check_enabled' => (bool) $data['certificate_check_enabled']] : []),
                    ],
                    $this->hasGroups() ? $this->groupKeysToKeep($record, $data['groups'] ?? []) : null,
                    Filament::auth()->user(),
                );

                match (true) {
                    ! $monitor->is($record) => $this->runFirstChecksFor($monitor),
                    $monitor->raw_url !== $url => $this->runChecksFor($monitor),
                    default => $this->refreshMonitors(),
                };
            });
    }

    private function pauseAction(): Action
    {
        return Action::make('pause')
            ->label('Pause monitoring')
            ->icon(Heroicon::OutlinedPause)
            ->authorize('pause')
            ->visible(fn (Monitor $record): bool => ! $record->isPaused() && ! $this->isSharedBeyondUser($record))
            ->modalHeading(fn (Monitor $record): string => 'Pause monitoring for ' . $this->details()->name($record))
            ->modalDescription('No uptime or SSL checks run and no notifications are sent while paused. Any open incident is closed.')
            ->modalWidth(Width::Medium)
            ->modalSubmitActionLabel('Pause')
            ->schema([
                TextInput::make('reason')
                    ->label('Reason')
                    ->placeholder('Planned maintenance')
                    ->maxLength(255),
                DateTimePicker::make('until')
                    ->label('Resume automatically at')
                    ->helperText('Leave empty to pause until resumed by hand.')
                    ->seconds(false)
                    ->timezone(Vitals::timezone())
                    ->after('now'),
            ])
            ->action(function (Monitor $record, array $data): void {
                $record->pause($data['reason'] ?? null, filled($data['until'] ?? null) ? Date::parse($data['until']) : null);

                $this->refreshMonitors();

                Notification::make()->title('Monitoring paused')->success()->send();
            });
    }

    private function resumeAction(): Action
    {
        return Action::make('resume')
            ->label('Resume monitoring')
            ->icon(Heroicon::OutlinedPlay)
            ->authorize('pause')
            ->visible(fn (Monitor $record): bool => $record->isPaused() && ! $this->isSharedBeyondUser($record))
            ->action(function (Monitor $record): void {
                $record->resume();

                $this->runChecksFor($record);

                Notification::make()->title('Monitoring resumed')->success()->send();
            });
    }

    /** @return list<Field> */
    private function monitorFormSchema(?Monitor $record = null): array
    {
        return [
            TextInput::make('name')
                ->label('Site name')
                ->required()
                ->maxLength(255),
            TextInput::make('url')
                ->label('Site URL')
                ->required()
                ->url()
                ->rule(new PublicHost, condition: fn (): bool => ! config('vitals.allow_private_addresses'))
                ->rule(fn (Get $get): Closure => function (string $attribute, mixed $value, Closure $fail) use ($get, $record): void {
                    // Every monitor, not only the visible ones: a site is checked
                    // once however many groups want it.
                    $existing = MonitorUrl::find((string) $value);

                    if (! $existing instanceof Monitor || $existing->is($record)) {
                        return;
                    }

                    if ($this->canLinkTo($existing, $record, (array) $get('groups'))) {
                        return;
                    }

                    $fail($this->hasGroups() && ! $this->monitorQuery()->whereKey($existing->getKey())->exists()
                        ? 'This site is already being monitored. Ask someone who manages groups to add it to yours.'
                        : 'This site is already being monitored.');
                }),
            TextInput::make('server_url')
                ->label('Server URL')
                ->url(),
            Select::make('groups')
                ->label('Groups')
                ->options(fn (): array => $this->groupOptions())
                ->default(fn (): array => $this->canViewAllMonitors() || count($this->groupOptions()) !== 1 ? [] : array_keys($this->groupOptions()))
                ->multiple()
                ->required(fn (): bool => ! $this->canViewAllMonitors())
                ->rule(fn (): Closure => function (string $attribute, mixed $value, Closure $fail): void {
                    $chosen = array_map(intval(...), (array) $value);

                    if (array_diff($chosen, array_keys($this->groupOptions())) !== []) {
                        $fail('Choose from the groups listed.');
                    }
                })
                ->helperText(fn (): string => $this->canViewAllMonitors() ? 'Members of these groups see the site.' : 'You see the sites in your groups.')
                ->visible(fn (): bool => $this->hasGroups()),
        ];
    }

    private function runChecksFor(Monitor $monitor): void
    {
        Artisan::call('monitor:check-uptime', ['--url' => $monitor->raw_url, '--force' => true]);

        if ($monitor->certificate_check_enabled) {
            Artisan::call('monitor:check-certificate', ['--url' => $monitor->raw_url]);
        }

        $this->refreshMonitors();
    }

    /**
     * A site that was already monitored has its results, so nothing runs.
     */
    private function runFirstChecksFor(Monitor $monitor): void
    {
        $monitor->wasRecentlyCreated ? $this->runChecksFor($monitor) : $this->refreshMonitors();
    }

    private function refreshMonitors(): void
    {
        $this->monitors = null;
        $this->details = null;
        $this->ownership = null;
        $this->history = null;

        $this->dispatch(VitalsAlertsWidget::REFRESH_EVENT);
    }

    private function certificateSummary(Monitor $record): string
    {
        $health = $record->certificateHealth();
        $daysRemaining = $record->certificateDaysRemaining();

        return match ($health) {
            CertificateHealth::Valid => $this->daysLabel((int) $daysRemaining),
            CertificateHealth::ExpiringSoon => 'Expires in ' . $this->daysLabel((int) $daysRemaining),
            CertificateHealth::Invalid => $daysRemaining !== null && $daysRemaining < 0 ? 'Expired' : 'Invalid',
            CertificateHealth::Disabled => '—',
            default => $health->getLabel(),
        };
    }

    private function daysLabel(int $days): string
    {
        return match (true) {
            $days < 0 => abs($days) . ' ' . str('day')->plural(abs($days)) . ' ago',
            default => $days . ' ' . str('day')->plural($days),
        };
    }

    private function uptimeTooltip(Monitor $record): ?string
    {
        $checks = $this->history()->checkCount($record);
        $firstDay = $this->history()->firstRecordedDay($record);

        if ($checks === 0 || ! $firstDay instanceof CarbonImmutable) {
            return null;
        }

        $since = $firstDay->lte(Date::today()->subDays((int) config('vitals.history_days') - 1))
            ? 'over the last ' . config('vitals.history_days') . ' days'
            : 'since ' . $firstDay->format('M j');

        return number_format($checks) . ' checks ' . $since;
    }

    private function formatUptime(float $uptime): string
    {
        return $uptime === 100.0 ? '100%' : number_format($uptime, 2) . '%';
    }

    private function history(): UptimeHistory
    {
        return $this->history ??= UptimeHistory::make();
    }

    /** @return Collection<int, Monitor> */
    private function monitors(): Collection
    {
        return $this->monitors ??= $this->monitorQuery()->with('latestCheck')->orderBy('name')->get();
    }

    /**
     * Every monitor, or with groups on only those the user may see.
     *
     * @return Builder<Monitor>
     */
    private function monitorQuery(): Builder
    {
        return Monitor::query()->when($this->hasGroups(), fn (Builder $query): Builder => $query->visibleTo(Filament::auth()->user()));
    }

    private function hasGroups(): bool
    {
        return VitalsPlugin::current()?->hasGroups() ?? false;
    }

    /**
     * Whether the user sees only the monitors in their groups.
     */
    private function isScoped(): bool
    {
        return $this->hasGroups() && ! $this->canViewAllMonitors();
    }

    private function details(): MonitorDetails
    {
        return $this->details ??= $this->hasGroups() ? MonitorDetails::for(Filament::auth()->user()) : MonitorDetails::fromMonitors();
    }

    private function canAddExisting(): bool
    {
        return $this->isScoped() && Gate::allows('addExisting', Monitor::class);
    }

    /**
     * Whether a form for this URL may put the existing monitor in the user's
     * groups. Editing does so only for a site in a group they own, because
     * that moves their groups rather than changing the monitor.
     *
     * @param  array<mixed>  $groups
     */
    private function canLinkTo(Monitor $existing, ?Monitor $record, array $groups): bool
    {
        if (! $this->canAddExisting() || in_array($existing->getKey(), $this->ownership()['owned'], true)) {
            return false;
        }

        if ($record instanceof Monitor) {
            return in_array($record->getKey(), $this->ownership()['owned'], true);
        }

        // With nothing chosen yet, the groups field reports what is wrong.
        return $groups === [] || array_diff($this->allowedGroupKeys($groups), $existing->groupKeys()) !== [];
    }

    /**
     * Whether changing the monitor itself would reach past the groups the
     * user owns. Pausing and certificate checks are only offered when not.
     */
    private function isSharedBeyondUser(Monitor $monitor): bool
    {
        return in_array($monitor->getKey(), $this->ownership()['shared'], true);
    }

    /**
     * The monitors in groups the user owns, and those among them that other
     * groups have too. Empty for users who can view all monitors, who always
     * act on the monitor itself.
     *
     * @return array{owned: list<int>, shared: list<int>}
     */
    private function ownership(): array
    {
        if ($this->ownership !== null) {
            return $this->ownership;
        }

        $user = Filament::auth()->user();

        if (! $this->isScoped() || ! $user instanceof Model) {
            return $this->ownership = ['owned' => [], 'shared' => []];
        }

        $owned = Monitor::query()
            ->whereHas('groups', fn (Builder $groups): Builder => $groups->where('monitor_groups.owner_id', $user->getKey()))
            ->withCount([
                'groups',
                'groups as owned_groups_count' => fn (Builder $groups): Builder => $groups->where('monitor_groups.owner_id', $user->getKey()),
            ])
            ->get();

        return $this->ownership = [
            'owned' => $owned->modelKeys(),
            'shared' => $owned->filter(fn (Monitor $monitor): bool => $monitor->getAttribute('groups_count') > $monitor->getAttribute('owned_groups_count'))->modelKeys(),
        ];
    }

    /**
     * Owners take a site out of their groups. The wording is the same whether
     * or not other groups have it, so it doesn't say that they do.
     */
    private function deleteAction(): DeleteAction
    {
        $isOwner = fn (Monitor $record): bool => in_array($record->getKey(), $this->ownership()['owned'], true);

        return DeleteAction::make()
            ->authorize('delete')
            ->label(fn (Monitor $record): string => $isOwner($record) ? 'Remove' : __('filament-actions::delete.single.label'))
            ->modalHeading(fn (Monitor $record): string => ($isOwner($record) ? 'Remove ' : 'Delete ') . $this->details()->label($record))
            ->modalDescription(fn (Monitor $record): string => $isOwner($record)
                ? 'This takes the site out of your groups. If it is in no other group, it is deleted with its history.'
                : 'This deletes the site and its history for everyone.')
            ->modalSubmitActionLabel(fn (Monitor $record): string => $isOwner($record) ? 'Remove' : 'Delete')
            ->using(function (Monitor $record) use ($isOwner): bool {
                $user = Filament::auth()->user();

                if ($user instanceof Model && $isOwner($record)) {
                    resolve(RemoveMonitorAction::class)->handle($record, $record->groupKeysOwnedBy($user));

                    return true;
                }

                return (bool) $record->delete();
            })
            ->after(fn () => $this->refreshMonitors());
    }

    private function canViewAllMonitors(): bool
    {
        return Gate::allows('viewAll', Monitor::class);
    }

    /**
     * The groups the user can put a site in: every group if they see every
     * monitor, otherwise those they belong to that the policy lets them add to.
     *
     * @return array<int, string>
     */
    private function groupOptions(): array
    {
        $policy = Gate::getPolicyFor(Monitor::class);

        // A policy that predates addToGroup, and doesn't extend the package's,
        // keeps letting members add to their groups.
        $isRestricted = ! $this->canViewAllMonitors() && is_object($policy) && method_exists($policy, 'addToGroup');

        return $this->labelled($this->visibleGroups()
            ->when($isRestricted, fn (Collection $groups): Collection => $groups->filter(fn (MonitorGroup $group): bool => Gate::allows('addToGroup', [Monitor::class, $group]))));
    }

    /** @return array<int, string> */
    private function visibleGroupOptions(): array
    {
        return $this->labelled($this->visibleGroups());
    }

    /** @return Collection<int, MonitorGroup> */
    private function visibleGroups(): Collection
    {
        $user = Filament::auth()->user();

        return MonitorGroup::query()
            ->when(! $this->canViewAllMonitors(), fn (Builder $query): Builder => $user instanceof Model ? $query->withMember($user) : $query->whereRaw('0 = 1'))
            ->with('owner')
            ->orderBy('name')
            ->get();
    }

    /**
     * Names are unique only per owner, so another owner's name is added.
     *
     * @param  Collection<int, MonitorGroup>  $groups
     * @return array<int, string>
     */
    private function labelled(Collection $groups): array
    {
        $user = Filament::auth()->user();

        return $groups->mapWithKeys(fn (MonitorGroup $group): array => [
            $group->id => $group->owner === null || $group->owner->is($user)
                ? $group->name
                : "{$group->name} ({$group->owner->getAttribute(Vitals::userTitleAttribute())})",
        ])->all();
    }

    /**
     * @param  array<mixed>  $keys
     * @return list<int>
     */
    private function allowedGroupKeys(array $keys): array
    {
        return array_values(array_intersect(array_keys($this->groupOptions()), array_map(intval(...), $keys)));
    }

    /**
     * Replaces the groups the user can choose from and keeps the rest, so
     * someone who sees only some groups can't take a site out of the others.
     *
     * @param  array<mixed>  $keys
     * @return list<int>
     */
    private function groupKeysToKeep(Monitor $monitor, array $keys): array
    {
        $hidden = array_diff($monitor->groupKeys(), array_keys($this->groupOptions()));

        return [...$hidden, ...$this->allowedGroupKeys($keys)];
    }
}
