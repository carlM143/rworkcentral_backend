<?php

namespace App\Support;

use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\Rules\Password;
use Throwable;

class SystemSettings
{
    public const GROUPS = ['general', 'security', 'audit', 'maintenance'];

    private const CACHE_KEY = 'system_settings.v1';

    public static function defaults(): array
    {
        return [
            'general' => [
                'system_name' => 'RWorkCentral HRIS',
                'timezone' => 'Asia/Manila',
                'date_format' => 'MMM D, YYYY',
                'time_format' => '12h',
                'week_starts_on' => 'monday',
                'currency' => 'PHP',
            ],
            'security' => [
                'session_timeout_minutes' => 60,
                'password_min_length' => 8,
                'require_uppercase' => true,
                'require_number' => true,
                'require_symbol' => false,
                'password_expiry_days' => 0,
                'max_login_attempts' => 5,
                'lockout_minutes' => 15,
                'two_factor_for_admins' => false,
            ],
            'audit' => [
                'enabled' => true,
                'log_logins' => true,
                'log_data_changes' => true,
                'log_exports' => true,
                'retention_days' => 365,
            ],
            'maintenance' => [
                'enabled' => false,
                'message' => 'RWorkCentral is under scheduled maintenance. Please try again later.',
            ],
        ];
    }

    /** All settings: saved values over the defaults. */
    public static function all(): array
    {
        return Cache::rememberForever(self::CACHE_KEY, function () {
            $values = self::defaults();

            try {
                if (! Schema::hasTable('system_settings')) {
                    return $values;
                }

                foreach (DB::table('system_settings')->get(['group', 'value']) as $row) {
                    if (isset($values[$row->group])) {
                        $values[$row->group] = array_replace(
                            $values[$row->group],
                            Arr::only(json_decode($row->value, true) ?: [], array_keys($values[$row->group])),
                        );
                    }
                }
            } catch (Throwable) {
                // Database unavailable: fall back to the defaults.
            }

            return $values;
        });
    }

    public static function get(string $key, mixed $default = null): mixed
    {
        return Arr::get(self::all(), $key, $default);
    }

    public static function save(array $settings, ?int $userId = null): array
    {
        foreach (self::GROUPS as $group) {
            if (! array_key_exists($group, $settings)) {
                continue;
            }

            DB::table('system_settings')->updateOrInsert(
                ['group' => $group],
                [
                    'value' => json_encode(Arr::only($settings[$group], array_keys(self::defaults()[$group]))),
                    'updated_by' => $userId,
                    'updated_at' => now(),
                    'created_at' => now(),
                ],
            );
        }

        self::forget();

        return self::all();
    }

    public static function forget(): void
    {
        Cache::forget(self::CACHE_KEY);
    }

    public static function maintenance(): array
    {
        return self::all()['maintenance'];
    }

    /**
     * Password rule from Sign-in & Passwords, for every place a password is
     * set: ['required', 'confirmed', SystemSettings::passwordRule()]
     */
    public static function passwordRule(): Password
    {
        $s = self::all()['security'];
        $rule = Password::min(max(6, (int) $s['password_min_length']));

        if ($s['require_uppercase']) {
            $rule->mixedCase();
        }
        if ($s['require_number']) {
            $rule->numbers();
        }
        if ($s['require_symbol']) {
            $rule->symbols();
        }

        return $rule;
    }

    /** Plain-language rules, shown under password fields. */
    public static function passwordHints(): array
    {
        $s = self::all()['security'];

        return array_values(array_filter([
            'At least '.(int) $s['password_min_length'].' characters',
            $s['require_uppercase'] ? 'An uppercase and a lowercase letter' : null,
            $s['require_number'] ? 'A number' : null,
            $s['require_symbol'] ? 'A symbol (e.g. ! @ # $)' : null,
        ]));
    }
}
