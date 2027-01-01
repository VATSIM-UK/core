<?php

namespace App\Filament\Admin\Resources\RosterUpdates\Pages;

use App\Filament\Admin\Helpers\Pages\BaseViewRecordPage;
use App\Filament\Admin\Helpers\Pages\LogPageAccess;
use App\Filament\Admin\Resources\RosterUpdates\RosterUpdateResource;
use App\Services\Roster\RosterUpdateStats;

class ViewRosterUpdate extends BaseViewRecordPage
{
    use LogPageAccess;

    protected static string $resource = RosterUpdateResource::class;

    protected function getLogActionName(): string
    {
        return 'ViewRosterUpdate';
    }

    protected function mutateFormDataBeforeFill(array $data): array
    {
        $data = parent::mutateFormDataBeforeFill($data);

        $stored = is_array($data['data'] ?? null) ? $data['data'] : [];

        $data['data'] = array_merge(
            $stored,
            (new RosterUpdateStats($this->getRecord()))->summary(),
        );

        return $data;
    }

    protected function getHeaderActions(): array
    {
        return [];
    }
}
