<?php

namespace App\Traits;

use Filament\Support\Components\Attributes\Unexposed;
use Illuminate\Support\Env;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\Artisan;
use InvalidArgumentException;
use Livewire\Component;
use RuntimeException;

trait EnvironmentWriterTrait
{
    /**
     * Whether the panel may change the .env file. It can be turned off on purpose
     * (for setups where .env is managed elsewhere) with PANEL_ENV_READ_ONLY.
     */
    public function environmentIsWritable(): bool
    {
        if (config('panel.env_read_only')) {
            return false;
        }

        return is_writable(App::environmentFilePath());
    }

    /**
     * Whether the current user may change the .env file through a Livewire component.
     * Other callers (commands, services, the API) authorize before they write.
     */
    protected function canWriteToEnvironment(): bool
    {
        return user()?->can('update settings') ?? false;
    }

    /**
     * Update the .env file for the application using the passed in values.
     *
     * @param  array<string, mixed>  $values
     *
     * @throws RuntimeException|InvalidArgumentException
     */
    #[Unexposed]
    protected function writeToEnvironment(array $values = []): void
    {
        if ($this instanceof Component) {
            abort_unless($this->canWriteToEnvironment(), 403);
        }

        if (config('panel.env_read_only')) {
            throw new RuntimeException('The .env file is read only (PANEL_ENV_READ_ONLY is set).');
        }

        $this->assertWritableToEnvironment($values);

        Env::writeVariables($values, App::environmentFilePath(), true);
        Artisan::call('config:clear');
    }

    /**
     * Laravel's writer neither escapes nor rejects everything phpdotenv treats
     * specially, so a value could end its own line and add others to .env (any
     * variable, such as a mail command). Refuse what it cannot write back exactly.
     *
     * @param  array<string, mixed>  $values
     *
     * @throws InvalidArgumentException
     */
    public function assertWritableToEnvironment(array $values): void
    {
        foreach ($values as $key => $value) {
            $this->assertVariableWritable((string) $key, $value);
        }
    }

    /** @throws InvalidArgumentException */
    private function assertVariableWritable(string $key, mixed $value): void
    {
        if (preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $key) !== 1) {
            throw new InvalidArgumentException("$key is not a valid environment variable name.");
        }

        if (!is_string($value)) {
            return;
        }

        // Line breaks start a new variable, other control characters are not kept as they are.
        if (preg_match('/[\x00-\x1F\x7F]/', $value) === 1) {
            throw new InvalidArgumentException("The value of $key may not contain line breaks or other control characters.");
        }

        // phpdotenv replaces ${NAME} in double-quoted values with another variable, like a password.
        if (str_contains($value, '${')) {
            throw new InvalidArgumentException("The value of $key may not contain \${.");
        }

        // A value with a double quote is written in single quotes, which phpdotenv reads
        // without escapes, so an escaped single quote ends the value and backslashes double.
        if (str_contains($value, '"') && (str_contains($value, "'") || str_contains($value, '\\'))) {
            throw new InvalidArgumentException("The value of $key may not contain a double quote together with a single quote or a backslash.");
        }
    }
}
