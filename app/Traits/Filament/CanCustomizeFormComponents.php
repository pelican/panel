<?php

namespace App\Traits\Filament;

use App\Enums\ComponentPosition;
use Closure;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Schema;
use InvalidArgumentException;

/**
 * Lets plugins add components before, after or inside a form component that has a `->key()`,
 * or change that component with a closure.
 */
trait CanCustomizeFormComponents
{
    /** @var array<string, array<array{ComponentPosition|null, array<Component|Action|ActionGroup>|Closure}>> */
    protected static array $customFormComponents = [];

    public static function registerCustomFormComponents(string $key, ComponentPosition $position, Component|Action|ActionGroup ...$components): void
    {
        static::$customFormComponents[$key][] = [$position, array_values($components)];
    }

    /** @param  Closure(Component): Component  $closure */
    public static function modifyFormComponent(string $key, Closure $closure): void
    {
        static::$customFormComponents[$key][] = [null, $closure];
    }

    protected static function applyCustomFormComponents(Schema $schema): Schema
    {
        if (empty(static::$customFormComponents)) {
            return $schema;
        }

        $keys = [];
        $components = (fn () => $this->components)->call($schema);

        if (is_array($components)) {
            $schema->components(self::injectCustomFormComponents($components, $keys));
        }

        $missing = array_diff(array_keys(static::$customFormComponents), $keys);

        if ($missing) {
            throw new InvalidArgumentException(sprintf(
                'No form component with key [%s] on %s. Available keys: %s',
                implode(', ', $missing),
                static::class,
                implode(', ', array_unique($keys)) ?: 'none',
            ));
        }

        return $schema;
    }

    /**
     * Walks components defined as arrays. Children built by a closure are not searched.
     *
     * @param  array<mixed>  $components
     * @param  string[]  $keys
     * @return array<mixed>
     */
    private static function injectCustomFormComponents(array $components, array &$keys): array
    {
        $result = [];

        foreach ($components as $component) {
            if (!$component instanceof Component) {
                $result[] = $component;

                continue;
            }

            $children = self::getRawChildComponents($component);

            if (is_array($children)) {
                $component->childComponents(self::injectCustomFormComponents($children, $keys));
            }

            $key = (fn () => $this->key)->call($component);

            if (!is_string($key)) {
                $result[] = $component;

                continue;
            }

            $keys[] = $key;
            $before = [];
            $after = [];

            foreach (static::$customFormComponents[$key] ?? [] as [$position, $custom]) {
                if ($custom instanceof Closure) {
                    $component = $custom($component);

                    continue;
                }

                if ($position === ComponentPosition::Before) {
                    $before = [...$before, ...$custom];

                    continue;
                }

                if ($position === ComponentPosition::After) {
                    $after = [...$after, ...$custom];

                    continue;
                }

                $children = self::getRawChildComponents($component);

                if (!is_array($children)) {
                    throw new InvalidArgumentException("Cannot add components inside form component [$key] on " . static::class . ': its children are not a plain array.');
                }

                $component->childComponents($position === ComponentPosition::Prepend ? [...$custom, ...$children] : [...$children, ...$custom]);
            }

            $result = [...$result, ...$before, $component, ...$after];
        }

        return $result;
    }

    private static function getRawChildComponents(Component $component): mixed
    {
        return (fn () => $this->childComponents['default'] ?? null)->call($component);
    }
}
