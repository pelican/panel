<?php

namespace App\Filament\Admin\Resources\ApiKeys\Pages;

use App\Enums\TablerIcon;
use App\Filament\Admin\Resources\ApiKeys\ApiKeyResource;
use App\Models\ApiKey;
use App\Traits\Filament\CanCustomizeHeaderActions;
use App\Traits\Filament\CanCustomizeHeaderWidgets;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\DeleteAction;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Livewire\Attributes\Locked;

/**
 * Edits an application API key's permissions, allowed IPs and description. The key itself
 * (identifier and token) and its owner never change, so integrations keep working.
 */
class EditApiKey extends EditRecord
{
    use CanCustomizeHeaderActions;
    use CanCustomizeHeaderWidgets;

    protected static string $resource = ApiKeyResource::class;

    /**
     * What the form was filled with. Only fields that differ from it are saved, so a stale form
     * never restores a value another admin has changed since.
     *
     * @var array<string, mixed>
     */
    #[Locked]
    public array $loaded = [];

    /** @return array<Action|ActionGroup> */
    protected function getDefaultHeaderActions(): array
    {
        return [
            DeleteAction::make(),
            Action::make('save')
                ->hiddenLabel()
                ->action('save')
                ->keyBindings(['mod+s'])
                ->tooltip(trans('filament-panels::resources/pages/edit-record.form.actions.save.label'))
                ->icon(TablerIcon::DeviceFloppy),
        ];
    }

    protected function getFormActions(): array
    {
        return [];
    }

    protected function mutateFormDataBeforeFill(array $data): array
    {
        /** @var ApiKey $key */
        $key = $this->getRecord();

        $levels = [];
        foreach (ApiKey::getPermissionList() as $resource) {
            $levels[$resource] = $data['permissions_' . $resource] = $key->getPermission($resource);
        }

        // Only preselect "set all" when every resource already has the same level.
        $data['permissions_all'] = count(array_unique($levels)) === 1 ? reset($levels) : null;

        $this->loaded = $data;

        return $data;
    }

    /** @param  array<string, mixed>  $data */
    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        /** @var ApiKey $record */
        $saved = DB::transaction(function () use ($record, $data) {
            // Work on the row read under lock and merge only the changed fields into it, so an
            // edit saved at the same time by another admin is neither lost nor restored.
            /** @var ApiKey $key */
            $key = ApiKey::query()->whereKey($record->getKey())->lockForUpdate()->firstOrFail();
            $permissions = $key->permissions;

            foreach (ApiKey::getPermissionList() as $resource) {
                $field = 'permissions_' . $resource;
                if (!isset($data[$field]) || $this->isUnchanged($data, $field)) {
                    continue;
                }

                $level = intval($data[$field]);
                abort_unless(ApiKeyResource::canSetPermission($key, $resource, $level), 403);
                $permissions[$resource] = $level;
            }

            $key->permissions = $permissions;

            if (array_key_exists('allowed_ips', $data) && !$this->isUnchanged($data, 'allowed_ips')) {
                // Someone else changed the list since this form was opened. Saving this one would undo
                // their change, and merging both could leave an empty list, which allows every IP.
                // The order of the addresses does not matter, so a reorder alone is not a conflict.
                $stored = $key->allowed_ips ?? [];
                $opened = $this->loaded['allowed_ips'] ?? [];
                sort($stored);
                sort($opened);
                if ($stored !== $opened) {
                    Notification::make()
                        ->title(trans('admin/apikey.whitelist_changed'))
                        ->danger()
                        ->send();

                    $this->halt();
                }

                abort_unless(ApiKeyResource::canChangeAllowedIps($key, $permissions), 403);
                $key->allowed_ips = $data['allowed_ips'] ?? [];
            }

            if (array_key_exists('memo', $data) && !$this->isUnchanged($data, 'memo')) {
                $key->memo = $data['memo'];
            }

            $key->save();

            return $key;
        });

        // The form now shows what was just saved, so that is what the next save compares against.
        $this->loaded = [...$this->loaded, ...$data];

        $record->setRawAttributes($saved->getAttributes(), true);

        return $record;
    }

    /** @param  array<string, mixed>  $data */
    private function isUnchanged(array $data, string $field): bool
    {
        if (!array_key_exists($field, $this->loaded)) {
            return false;
        }

        if (str_starts_with($field, 'permissions_')) {
            return intval($data[$field]) === intval($this->loaded[$field]);
        }

        return $data[$field] === $this->loaded[$field];
    }
}
