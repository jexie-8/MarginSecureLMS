<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

/**
 * Platform settings a platform administrator may change at run time.
 *
 * Only the keys listed in DEFINITIONS exist. Each has a validation rule and a
 * fallback from config/margin.php (the deployment's environment), which applies
 * until a platform administrator saves a value. Bounds keep the settings safe:
 * audit records are kept for at least 30 days, and session and token lifetimes
 * cannot be made unlimited.
 */
class SystemSettings
{
    /** @var array<string, array{config: string, type: string, rules: array<int, mixed>, label: string}> */
    public const DEFINITIONS = [
        'audit_retention_days' => [
            'config' => 'margin.audit_retention_days',
            'type' => 'int',
            'rules' => ['integer', 'min:30', 'max:3650'],
            'label' => 'Audit log retention (days)',
        ],
        'session_absolute_minutes' => [
            'config' => 'margin.session_absolute_minutes',
            'type' => 'int',
            'rules' => ['integer', 'min:30', 'max:1440'],
            'label' => 'Maximum browser session length (minutes)',
        ],
        'mobile_token_hours' => [
            'config' => 'margin.mobile_token_hours',
            'type' => 'int',
            'rules' => ['integer', 'min:1', 'max:24'],
            'label' => 'Mobile sign-in lifetime (hours)',
        ],
        'check_breached_passwords' => [
            'config' => 'margin.check_breached_passwords',
            'type' => 'bool',
            'rules' => ['boolean'],
            'label' => 'Reject passwords found in public breach lists',
        ],
    ];

    public static function get(string $key): mixed
    {
        $definition = self::DEFINITIONS[$key];
        $stored = self::stored()[$key] ?? null;

        if ($stored === null) {
            return self::cast($definition['type'], config($definition['config']));
        }

        return self::cast($definition['type'], $stored);
    }

    /** @return array<string, mixed> */
    public static function all(): array
    {
        $values = [];
        foreach (self::DEFINITIONS as $key => $definition) {
            $values[] = [
                'key' => $key,
                'label' => $definition['label'],
                'type' => $definition['type'],
                'value' => self::get($key),
                'customised' => array_key_exists($key, self::stored()),
            ];
        }

        return $values;
    }

    /** @return array<string, array<int, mixed>> */
    public static function rules(): array
    {
        $rules = ['settings' => ['required', 'array', 'min:1']];
        $rules['settings.*'] = [];
        foreach (self::DEFINITIONS as $key => $definition) {
            $rules["settings.{$key}"] = ['sometimes', ...$definition['rules']];
        }

        return $rules;
    }

    /**
     * Saves the given values and returns [key => [from, to]] for those that changed.
     *
     * @param  array<string, mixed>  $values
     * @return array<string, array{from: mixed, to: mixed}>
     */
    public static function save(array $values, int $actorId): array
    {
        $changes = [];
        foreach ($values as $key => $value) {
            if (! array_key_exists($key, self::DEFINITIONS)) {
                continue;
            }
            $type = self::DEFINITIONS[$key]['type'];
            $new = self::cast($type, $value);
            $old = self::get($key);
            if ($old === $new && array_key_exists($key, self::stored())) {
                continue;
            }
            DB::table('system_settings')->updateOrInsert(
                ['key' => $key],
                ['value' => $type === 'bool' ? ($new ? '1' : '0') : (string) $new, 'updated_by' => $actorId, 'updated_at' => now(), 'created_at' => now()],
            );
            if ($old !== $new) {
                $changes[$key] = ['from' => $old, 'to' => $new];
            }
        }
        return $changes;
    }

    /**
     * Read on every call (a single small query) rather than cached, so a change
     * takes effect on the next request in every worker process.
     *
     * @return array<string, string>
     */
    private static function stored(): array
    {
        return DB::table('system_settings')->pluck('value', 'key')->all();
    }

    private static function cast(string $type, mixed $value): mixed
    {
        return match ($type) {
            'int' => (int) $value,
            'bool' => filter_var($value, FILTER_VALIDATE_BOOLEAN),
            default => (string) $value,
        };
    }
}
