<?php

namespace App\Http\Requests\Api\Client\Servers\Startup;

use App\Enums\SubuserPermission;
use App\Http\Requests\Api\Client\ClientApiRequest;

class UpdateStartupVariableRequest extends ClientApiRequest
{
    public function permission(): SubuserPermission
    {
        return SubuserPermission::StartupUpdate;
    }

    /**
     * The actual validation of the variable's value will happen inside the controller.
     */
    public function rules(): array
    {
        return [
            /** Name of the egg variable to change, as shown in the server's startup settings. */
            'key' => 'required|string',
            /** New value for the variable. */
            'value' => 'present|nullable|string',
        ];
    }

    /**
     * Variable values are stored as strings, so the egg's rules have to be checked against the
     * string that is stored. Other JSON scalars are converted to it, anything else is refused.
     * A blank value is checked as null, as the validator skips most rules for a blank string
     * and the middleware that converts empty strings does not run for every request.
     */
    protected function prepareForValidation(): void
    {
        $value = $this->input('value');

        if (is_string($value) && blank($value)) {
            $this->merge(['value' => null]);
        } elseif (is_bool($value)) {
            $this->merge(['value' => $value ? '1' : '0']);
        } elseif (is_int($value) || is_float($value)) {
            $this->merge(['value' => (string) $value]);
        }
    }
}
