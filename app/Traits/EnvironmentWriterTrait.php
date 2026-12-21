<?php

namespace App\Traits;

use Illuminate\Support\Env;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\Artisan;
use InvalidArgumentException;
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
     * Update the .env file for the application using the passed in values.
     *
     * @param  array<string, mixed>  $values
     *
     * @throws RuntimeException|InvalidArgumentException
     */
    public function writeToEnvironment(array $values = []): void
    {
        if (config('panel.env_read_only')) {
            throw new RuntimeException('The .env file is read only (PANEL_ENV_READ_ONLY is set).');
        }

        $this->assertEnvironmentValues($values);

        Env::writeVariables($values, App::environmentFilePath(), true);
        Artisan::call('config:clear');
    }

    /**
     * Throws for the first value writeToEnvironment() would refuse, so a caller can
     * check before it does anything it would have to undo.
     *
     * @param  array<string, mixed>  $values
     *
     * @throws InvalidArgumentException
     */
    public function assertEnvironmentValues(array $values): void
    {
        foreach ($values as $key => $value) {
            $this->assertWritableToEnvironment((string) $key, $value);
        }
    }

    /**
     * Laravel's writer neither escapes nor rejects everything phpdotenv treats
     * specially, so a value could end its own line and add others to .env (any
     * variable, such as a mail command). Refuse what it cannot write back exactly.
     *
     * @throws InvalidArgumentException
     */
    private function assertWritableToEnvironment(string $key, mixed $value): void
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
