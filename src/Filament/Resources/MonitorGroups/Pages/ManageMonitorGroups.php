<?php

declare(strict_types=1);

namespace Awcodes\Vitals\Filament\Resources\MonitorGroups\Pages;

use Awcodes\Vitals\Filament\Resources\MonitorGroups\MonitorGroupResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ManageRecords;
use Override;

final class ManageMonitorGroups extends ManageRecords
{
    protected static string $resource = MonitorGroupResource::class;

    #[Override]
    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make()->label('New group'),
        ];
    }
}
