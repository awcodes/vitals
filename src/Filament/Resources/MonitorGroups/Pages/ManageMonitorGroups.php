<?php

declare(strict_types=1);

namespace Awcodes\Vitals\Filament\Resources\MonitorGroups\Pages;

use Awcodes\Vitals\Filament\Resources\MonitorGroups\MonitorGroupResource;
use Awcodes\Vitals\Models\MonitorGroup;
use Filament\Actions\CreateAction;
use Filament\Facades\Filament;
use Filament\Resources\Pages\ManageRecords;
use Override;

final class ManageMonitorGroups extends ManageRecords
{
    protected static string $resource = MonitorGroupResource::class;

    #[Override]
    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make()
                ->label('New group')
                ->mutateDataUsing(fn (array $data): array => MonitorGroupResource::canManageAll()
                    ? $data
                    : [...$data, 'owner_id' => Filament::auth()->id()])
                ->after(function (MonitorGroup $record): void {
                    $record->keepOwnerAsMember();
                    MonitorGroupResource::carryDetailsOver($record);
                }),
        ];
    }
}
