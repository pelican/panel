<?php

namespace App\Filament\Server\Resources\Allocations\Pages;

use App\Filament\Server\Resources\Allocations\AllocationResource;
use App\Filament\Server\Widgets\ServerInterfacesWidget;
use App\Traits\Filament\CanCustomizeHeaderActions;
use App\Traits\Filament\CanCustomizeHeaderWidgets;
use Filament\Resources\Pages\ListRecords;
use Filament\Widgets\Widget;
use Filament\Widgets\WidgetConfiguration;

class ListAllocations extends ListRecords
{
    use CanCustomizeHeaderActions;
    use CanCustomizeHeaderWidgets;

    protected static string $resource = AllocationResource::class;

    /** @return array<class-string<Widget>|WidgetConfiguration> */
    protected function getFooterWidgets(): array
    {
        return [
            ServerInterfacesWidget::class,
        ];
    }

    /** @return int|array<string, ?int> */
    public function getFooterWidgetsColumns(): int|array
    {
        return 1;
    }

    public function getBreadcrumbs(): array
    {
        return [];
    }

    public function getTitle(): string
    {
        return trans('server/network.title');
    }

    public static function getNavigationLabel(): string
    {
        return trans('server/network.title');
    }
}
