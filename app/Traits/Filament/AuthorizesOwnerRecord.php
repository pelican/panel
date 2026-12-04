<?php

namespace App\Traits\Filament;

use Filament\Resources\Pages\ViewRecord;
use Illuminate\Database\Eloquent\Model;

/**
 * A relation manager is its own Livewire component and keeps working after the page
 * it was opened on is gone. Filament only asks it for "viewAny" on the related model,
 * so without this nothing checks the owner record again, e.g. after the user lost
 * access to its node.
 */
trait AuthorizesOwnerRecord
{
    public static function canViewForRecord(Model $ownerRecord, string $pageClass): bool
    {
        return static::canAccessOwnerRecord($ownerRecord, $pageClass) && parent::canViewForRecord($ownerRecord, $pageClass);
    }

    /**
     * Same check as the page the relation manager is shown on: read-only on the
     * view page of its owner record, editable everywhere else.
     */
    protected static function canAccessOwnerRecord(Model $ownerRecord, string $pageClass): bool
    {
        $ability = is_subclass_of($pageClass, ViewRecord::class) ? 'view' : 'update';

        return user()?->can($ability, $ownerRecord) ?? false;
    }
}
