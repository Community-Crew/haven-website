<?php

namespace App\Support;

use Illuminate\Validation\Rule;

/**
 * The app preferences a user can set, kept together in users.preferences
 * (JSON) so a new one needs no migration: add it to DEFINITIONS with its
 * default and allowed values, and the settings API reads, validates and
 * saves it. Stored values that are no longer valid (an option removed, a
 * value retired) fall back to the default.
 */
final class UserPreferences
{
    /**
     * @var array<string, array{default: mixed, values: list<mixed>}>
     */
    public const DEFINITIONS = [
        // The agenda screen: the original list, or the new design.
        'agenda_design' => ['default' => 'classic', 'values' => ['classic', 'new']],
    ];

    /**
     * Every preference with its effective value.
     *
     * @return array<string, mixed>
     */
    public static function resolve(?array $stored): array
    {
        $stored ??= [];

        return collect(self::DEFINITIONS)
            ->map(fn (array $definition, string $key) => array_key_exists($key, $stored) && in_array($stored[$key], $definition['values'], true)
                ? $stored[$key]
                : $definition['default'])
            ->all();
    }

    /**
     * Validation rules for a partial update under "preferences".
     *
     * @return array<string, array<int, mixed>>
     */
    public static function rules(): array
    {
        $rules = ['preferences' => ['sometimes', 'array:'.implode(',', array_keys(self::DEFINITIONS))]];

        foreach (self::DEFINITIONS as $key => $definition) {
            $rules["preferences.{$key}"] = ['sometimes', Rule::in($definition['values'])];
        }

        return $rules;
    }

    /**
     * $stored with $changes applied, dropping anything no longer defined.
     *
     * @return array<string, mixed>
     */
    public static function merge(?array $stored, array $changes): array
    {
        return array_intersect_key([...($stored ?? []), ...$changes], self::DEFINITIONS);
    }
}
