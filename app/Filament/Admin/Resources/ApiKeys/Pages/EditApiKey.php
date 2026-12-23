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
        DB::transaction(function () use ($record, $data) {
            // Re-read the stored permissions under lock and merge the changed fields into them,
            // so an edit saved at the same time by another admin is not lost.
            $raw = ApiKey::query()->whereKey($record->getKey())->lockForUpdate()->value('permissions');
            $record->permissions = (is_string($raw) ? json_decode($raw, true) : $raw) ?? [];
            $permissions = $record->permissions;

            foreach (ApiKey::getPermissionList() as $resource) {
                $field = 'permissions_' . $resource;
                if (!isset($data[$field]) || $this->isUnchanged($data, $field)) {
                    continue;
                }

                $level = intval($data[$field]);
                abort_unless(ApiKeyResource::canSetPermission($record, $resource, $level), 403);
                $permissions[$resource] = $level;
            }

            $changes = ['permissions' => $permissions];

            if (array_key_exists('allowed_ips', $data) && !$this->isUnchanged($data, 'allowed_ips')) {
                abort_unless(ApiKeyResource::canChangeAllowedIps($record, $permissions), 403);
                $changes['allowed_ips'] = $data['allowed_ips'] ?? [];
            }

            if (!$this->isUnchanged($data, 'memo')) {
                $changes['memo'] = $data['memo'];
            }

            $record->update($changes);
        });

        return $record;
    }

    /** @param  array<string, mixed>  $data */
    private function isUnchanged(array $data, string $field): bool
    {
        return array_key_exists($field, $this->loaded) && $data[$field] == $this->loaded[$field];
    }
}
