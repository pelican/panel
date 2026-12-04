<?php

namespace App\Services\Servers;

use App\Models\EggVariable;
use App\Models\User;
use App\Traits\Services\HasUserLevels;
use Illuminate\Contracts\Validation\Factory as ValidationFactory;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

class VariableValidatorService
{
    use HasUserLevels;

    public function __construct(private readonly ValidationFactory $validator) {}

    /**
     * Validate  passed data against the given egg variables.
     *
     * @param  array<array-key, ?string>  $fields
     *
     * @throws ValidationException
     */
    public function handle(int $egg, array $fields = []): Collection
    {
        // Values are stored as strings, so the egg's rules have to be checked against the string that is stored.
        $fields = array_map(fn ($value) => match (true) {
            is_bool($value) => $value ? '1' : '0',
            is_int($value), is_float($value) => (string) $value,
            default => $value,
        }, $fields);

        $query = EggVariable::query()->where('egg_id', $egg);
        if (!$this->isUserLevel(User::USER_LEVEL_ADMIN)) {
            // Don't attempt to validate variables if they aren't user editable,
            // and we're not running this at an admin level.
            $query = $query->where('user_editable', true)->where('user_viewable', true);
        }

        /** @var EggVariable[] $variables */
        $variables = $query->get();

        $data = $rules = $customAttributes = [];
        foreach ($variables as $variable) {
            $data['environment'][$variable->env_variable] = $fields[$variable->env_variable] ?? $variable->default_value;
            // Anything that is still not a string (a list, an object) can't be a variable value at all.
            $rules['environment.' . $variable->env_variable] = is_array($data['environment'][$variable->env_variable]) ? ['string'] : $variable->rules;
            $customAttributes['environment.' . $variable->env_variable] = trans('validation.internal.variable_value', ['env' => $variable->name]);
        }

        $validator = $this->validator->make($data, $rules, [], $customAttributes);
        throw_if($validator->fails(), new ValidationException($validator));

        return Collection::make($variables)->map(function ($item) use ($fields) {
            return (object) [
                'id' => $item->id,
                'key' => $item->env_variable,
                'value' => $fields[$item->env_variable] ?? null,
            ];
        });
    }
}
