<?php

namespace App\Support;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class LoginGuard
{
    public static function isAdministrator(?User $user): bool
    {
        if (! $user || ! $user->role_id) {
            return false;
        }

        $name = (string) DB::table('roles')->where('id', $user->role_id)->value('name');

        return PrivilegeCatalog::isAdminRole($name);
    }

    /** Locked after too many wrong passwords: tell the user how long to wait. */
    public static function ensureNotLocked(?User $user, string $field = 'email'): void
    {
        if (! $user || ! $user->locked_until || now()->greaterThanOrEqualTo($user->locked_until)) {
            return;
        }

        $minutes = max(1, (int) ceil(now()->diffInSeconds($user->locked_until) / 60));

        throw ValidationException::withMessages([
            $field => "Too many failed sign-in attempts. Try again in {$minutes} minute(s), or ask an administrator to unlock your account.",
        ]);
    }

    /** A wrong password: count it, and lock the account at the limit. */
    public static function failed(?User $user): void
    {
        if (! $user) {
            return;
        }

        $max = max(1, (int) SystemSettings::get('security.max_login_attempts', 5));
        $attempts = (int) $user->failed_login_attempts + 1;

        $values = ['failed_login_attempts' => $attempts];

        if ($attempts >= $max) {
            $values = [
                'failed_login_attempts' => 0,
                'locked_until' => now()->addMinutes(max(1, (int) SystemSettings::get('security.lockout_minutes', 15))),
            ];
        }

        $user->forceFill($values)->saveQuietly();
    }

    /** A successful sign-in clears the counter and any lock. */
    public static function succeeded(User $user): void
    {
        if ((int) $user->failed_login_attempts === 0 && ! $user->locked_until) {
            return;
        }

        $user->forceFill(['failed_login_attempts' => 0, 'locked_until' => null])->saveQuietly();
    }

    /** Maintenance mode: only administrators may sign in. */
    public static function ensureNotInMaintenance(User $user, string $field = 'email'): void
    {
        $maintenance = SystemSettings::maintenance();

        if ($maintenance['enabled'] && ! self::isAdministrator($user)) {
            throw ValidationException::withMessages([$field => $maintenance['message']]);
        }
    }

    /** "Require a new password every N days" (0 = never). */
    public static function passwordExpired(User $user): bool
    {
        $days = (int) SystemSettings::get('security.password_expiry_days', 0);

        if ($days <= 0) {
            return false;
        }

        $changed = $user->password_changed_at ?? $user->created_at;

        return $changed && now()->greaterThan($changed->copy()->addDays($days));
    }

    /** Call wherever a user's password is changed. */
    public static function passwordChanged(User $user): void
    {
        $user->forceFill([
            'password_changed_at' => now(),
            'failed_login_attempts' => 0,
            'locked_until' => null,
        ])->saveQuietly();
    }

    /** Unlock an account (System Users). */
    public static function unlock(User $user): void
    {
        $user->forceFill(['failed_login_attempts' => 0, 'locked_until' => null])->saveQuietly();
    }
}
