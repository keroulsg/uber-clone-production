<?php

namespace App\Services\Settings;

use App\Models\Setting;
use App\Services\AuditLogService;
use InvalidArgumentException;

/**
 * The settings an admin can change from the panel, defined once in config/platform_settings.php.
 *
 * A saved row in the settings table wins; the registry default applies until someone saves one.
 * Reads go through Setting::cached(), so a hot path (fare maths) pays one cache hit, not a query.
 *
 * Two settings live inside another setting's JSON so the two admin pages cannot disagree:
 * loyalty_programs_enabled sits in loyalty_config.
 */
class PlatformSettings
{
    /** @var array<string, array<string, mixed>>|null */
    private static ?array $definitions = null;

    /** @return array<int, array<string, mixed>> */
    public static function groups(): array
    {
        return (array) config('platform_settings.groups', []);
    }

    /** Flat key => definition, every group merged. @return array<string, array<string, mixed>> */
    public static function definitions(): array
    {
        if (self::$definitions !== null) {
            return self::$definitions;
        }

        $flat = [];
        foreach (self::groups() as $group) {
            foreach ((array) ($group['settings'] ?? []) as $definition) {
                $key = (string) ($definition['key'] ?? '');
                if ($key === '') {
                    continue;
                }
                $definition['group'] = $group['key'] ?? '';
                $definition['group_label'] = $group['label'] ?? '';
                $definition['group_label_ar'] = $group['label_ar'] ?? '';
                $flat[$key] = $definition;
            }
        }

        return self::$definitions = $flat;
    }

    /** @return array<string, mixed>|null */
    public static function definition(string $key): ?array
    {
        return self::definitions()[$key] ?? null;
    }

    public static function has(string $key): bool
    {
        return self::definition($key) !== null;
    }

    /** The stored value as a string, or null when nobody has saved it. */
    public static function stored(string $key): ?string
    {
        $definition = self::definition($key);

        if ($definition && ($definition['storage'] ?? null) === 'loyalty_config') {
            $raw = Setting::cached('loyalty_config');
            $json = is_string($raw) ? (json_decode($raw, true) ?: []) : (is_array($raw) ? $raw : []);
            $value = $json[(string) ($definition['json_key'] ?? $key)] ?? null;

            return $value === null ? null : (is_bool($value) ? ($value ? 'true' : 'false') : (string) $value);
        }

        $value = Setting::cached($key);

        return $value === null ? null : (string) $value;
    }

    /** The value in use right now: the saved one, else the registry default. */
    public static function value(string $key): mixed
    {
        $definition = self::definition($key);
        if (! $definition) {
            return null;
        }

        $raw = self::stored($key);
        if ($raw === null) {
            return self::fallback($definition);
        }

        return self::cast($definition, $raw);
    }

    public static function bool(string $key): bool
    {
        return (bool) self::value($key);
    }

    public static function int(string $key): int
    {
        return (int) self::value($key);
    }

    public static function float(string $key): float
    {
        return (float) self::value($key);
    }

    public static function string(string $key): string
    {
        return (string) (self::value($key) ?? '');
    }

    /** True when nobody has saved this setting and the registry default is what runs. */
    public static function usingDefault(string $key): bool
    {
        return self::stored($key) === null;
    }

    /**
     * Validate and save one setting. Returns the value that is now in force.
     *
     * @throws InvalidArgumentException when the value does not fit the definition
     */
    public static function set(string $key, mixed $value, ?int $actorId = null): mixed
    {
        $definition = self::definition($key);
        if (! $definition) {
            throw new InvalidArgumentException("Unknown setting: {$key}");
        }

        $normalized = self::normalize($definition, $value);
        $before = self::stored($key);

        if (($definition['storage'] ?? null) === 'loyalty_config') {
            $raw = Setting::cached('loyalty_config');
            $json = is_string($raw) ? (json_decode($raw, true) ?: []) : (is_array($raw) ? $raw : []);
            $json[(string) ($definition['json_key'] ?? $key)] = self::cast($definition, $normalized);
            Setting::updateOrCreate(['key' => 'loyalty_config'], [
                'value' => json_encode($json),
                'group' => 'loyalty',
                'type' => 'json',
                'description' => 'Loyalty and bonus rates (Rewards page)',
            ]);
        } else {
            Setting::updateOrCreate(['key' => $key], [
                'value' => $normalized,
                'group' => (string) ($definition['group'] ?? 'general'),
                'type' => (string) ($definition['type'] ?? 'string'),
                'description' => (string) ($definition['description'] ?? ''),
            ]);
        }

        AuditLogService::log('setting_updated', $actorId, null, Setting::class, null, null, [
            'key' => $key,
            'before' => $before,
            'after' => $normalized,
        ]);

        return self::value($key);
    }

    /** Insert any missing setting with its default. Never overwrites a saved value. */
    public static function seedDefaults(): int
    {
        $created = 0;
        foreach (self::definitions() as $key => $definition) {
            if (($definition['storage'] ?? null) === 'loyalty_config') {
                continue;
            }
            if (Setting::where('key', $key)->exists()) {
                continue;
            }
            Setting::create([
                'key' => $key,
                'value' => self::stringify(self::value($key) ?? ''),
                'group' => (string) ($definition['group'] ?? 'general'),
                'type' => (string) ($definition['type'] ?? 'string'),
                'description' => (string) ($definition['description'] ?? ''),
            ]);
            $created++;
        }

        return $created;
    }

    /**
     * Every setting with its current value, ready for the admin page.
     *
     * @return array<int, array<string, mixed>>
     */
    public static function forAdmin(): array
    {
        $groups = [];
        foreach (self::groups() as $group) {
            $rows = [];
            foreach ((array) ($group['settings'] ?? []) as $definition) {
                $key = (string) ($definition['key'] ?? '');
                if ($key === '') {
                    continue;
                }
                $rows[] = [
                    'key' => $key,
                    'label' => $definition['label'] ?? $key,
                    'label_ar' => $definition['label_ar'] ?? null,
                    'type' => $definition['type'] ?? 'string',
                    'unit' => $definition['unit'] ?? null,
                    'value' => self::value($key),
                    'default' => self::fallback($definition),
                    'using_default' => self::usingDefault($key),
                    'min' => $definition['min'] ?? null,
                    'max' => $definition['max'] ?? null,
                    'step' => $definition['step'] ?? null,
                    'options' => $definition['options'] ?? null,
                    'description' => $definition['description'] ?? null,
                    'description_ar' => $definition['description_ar'] ?? null,
                    'read_by' => $definition['read_by'] ?? null,
                ];
            }

            $groups[] = [
                'key' => $group['key'] ?? '',
                'label' => $group['label'] ?? '',
                'label_ar' => $group['label_ar'] ?? null,
                'description' => $group['description'] ?? null,
                'description_ar' => $group['description_ar'] ?? null,
                'settings' => $rows,
            ];
        }

        return $groups;
    }

    /** @param array<string, mixed> $definition */
    private static function normalize(array $definition, mixed $value): string
    {
        $type = (string) ($definition['type'] ?? 'string');
        $label = (string) ($definition['label'] ?? $definition['key'] ?? '');

        switch ($type) {
            case 'bool':
                if (is_bool($value)) {
                    return $value ? 'true' : 'false';
                }
                $text = strtolower(trim((string) $value));
                if (in_array($text, ['1', 'true', 'on', 'yes'], true)) {
                    return 'true';
                }
                if (in_array($text, ['0', 'false', 'off', 'no', ''], true)) {
                    return 'false';
                }
                throw new InvalidArgumentException("{$label} must be on or off");
            case 'int':
                if (! is_numeric($value) || (float) $value !== (float) (int) $value) {
                    throw new InvalidArgumentException("{$label} must be a whole number");
                }
                $int = (int) $value;
                self::assertRange($definition, $int, $label);

                return (string) $int;

            case 'decimal':
                if (! is_numeric($value)) {
                    throw new InvalidArgumentException("{$label} must be a number");
                }
                $number = round((float) $value, 2);
                self::assertRange($definition, $number, $label);

                return rtrim(rtrim(number_format($number, 2, '.', ''), '0'), '.');

            case 'enum':
                $allowed = array_map(fn ($o) => (string) (is_array($o) ? ($o['value'] ?? '') : $o), (array) ($definition['options'] ?? []));
                if (! in_array((string) $value, $allowed, true)) {
                    throw new InvalidArgumentException("{$label} must be one of: ".implode(', ', $allowed));
                }

                return (string) $value;

            default:
                $text = trim((string) $value);
                if (mb_strlen($text) > 500) {
                    throw new InvalidArgumentException("{$label} is too long");
                }

                return $text;
        }
    }

    /** @param array<string, mixed> $definition */
    private static function assertRange(array $definition, int|float $value, string $label): void
    {
        if (isset($definition['min']) && $value < (float) $definition['min']) {
            throw new InvalidArgumentException("{$label} cannot be below {$definition['min']}");
        }
        if (isset($definition['max']) && $value > (float) $definition['max']) {
            throw new InvalidArgumentException("{$label} cannot be above {$definition['max']}");
        }
    }

    /**
     * The value used when nothing is saved. A definition may point at a config key, so an
     * environment that already sets PAYMENTS_WALLET_ENABLED keeps working until the panel saves
     * a value of its own.
     *
     * @param  array<string, mixed>  $definition
     */
    private static function fallback(array $definition): mixed
    {
        if (! empty($definition['config'])) {
            return config((string) $definition['config'], $definition['default'] ?? null);
        }

        return $definition['default'] ?? null;
    }

    /** @param array<string, mixed> $definition */
    private static function cast(array $definition, string $raw): mixed
    {
        return match ((string) ($definition['type'] ?? 'string')) {
            'bool' => in_array(strtolower($raw), ['1', 'true', 'on', 'yes'], true),
            'int' => (int) $raw,
            'decimal' => (float) $raw,
            default => $raw,
        };
    }

    private static function stringify(mixed $value): string
    {
        if (is_bool($value)) {
            return $value ? 'true' : 'false';
        }

        return (string) $value;
    }
}
