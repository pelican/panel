<?php

namespace App\Http\Requests\Api\Application\Plugins;

class UninstallPluginRequest extends WritePluginRequest
{
    public function authorize(): bool
    {
        // Removing the plugin's files is a delete on top of the uninstall.
        if ($this->boolean('delete')) {
            $this->rolePermissions = ['update', 'delete'];
        }

        return parent::authorize();
    }

    /**
     * @param  array<array-key, string|string[]>|null  $rules
     * @return array<array-key, string|string[]>
     */
    public function rules(?array $rules = null): array
    {
        return [
            /** Also remove the plugin's files from disk rather than only disabling it. */
            'delete' => 'boolean',
        ];
    }
}
