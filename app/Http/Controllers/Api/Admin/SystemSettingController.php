<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Support\LoginGuard;
use App\Support\SystemSettings;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class SystemSettingController extends Controller
{
    public function show(): JsonResponse
    {
        return response()->json([
            'success' => true,
            'message' => 'System settings retrieved.',
            'data' => SystemSettings::all(),
            'updated_at' => DB::table('system_settings')->max('updated_at'),
        ]);
    }

    public function update(Request $request): JsonResponse
    {
        $v = $request->validate([
            'general' => ['required', 'array'],
            'general.system_name' => ['required', 'string', 'max:80'],
            'general.timezone' => ['required', Rule::in(['Asia/Manila'])],
            'general.date_format' => ['required', Rule::in(['MMM D, YYYY', 'MM/DD/YYYY', 'DD/MM/YYYY', 'YYYY-MM-DD'])],
            'general.time_format' => ['required', Rule::in(['12h', '24h'])],
            'general.week_starts_on' => ['required', Rule::in(['sunday', 'monday'])],
            'general.currency' => ['required', Rule::in(['PHP'])],

            'security' => ['required', 'array'],
            'security.session_timeout_minutes' => ['required', 'integer', 'between:5,1440'],
            'security.password_min_length' => ['required', 'integer', 'between:6,64'],
            'security.require_uppercase' => ['required', 'boolean'],
            'security.require_number' => ['required', 'boolean'],
            'security.require_symbol' => ['required', 'boolean'],
            'security.password_expiry_days' => ['required', 'integer', 'between:0,365'],
            'security.max_login_attempts' => ['required', 'integer', 'between:3,20'],
            'security.lockout_minutes' => ['required', 'integer', 'between:1,1440'],
            'security.two_factor_for_admins' => ['required', 'boolean'],

            'audit' => ['required', 'array'],
            'audit.enabled' => ['required', 'boolean'],
            'audit.log_logins' => ['required', 'boolean'],
            'audit.log_data_changes' => ['required', 'boolean'],
            'audit.log_exports' => ['required', 'boolean'],
            'audit.retention_days' => ['required', 'integer', 'between:30,3650'],

            'maintenance' => ['required', 'array'],
            'maintenance.enabled' => ['required', 'boolean'],
            'maintenance.message' => ['required_if:maintenance.enabled,true', 'nullable', 'string', 'max:300'],
        ]);

        $wasOn = (bool) SystemSettings::get('maintenance.enabled');
        $settings = SystemSettings::save($v, $request->user()?->id);
        $signedOut = 0;

        // Turning maintenance on signs out everyone except administrators.
        if (! $wasOn && $settings['maintenance']['enabled']) {
            $signedOut = $this->signOutNonAdministrators();
        }

        return response()->json([
            'success' => true,
            'message' => $signedOut
                ? "System settings saved. Maintenance mode is on; {$signedOut} session(s) were signed out."
                : 'System settings saved.',
            'data' => $settings,
        ]);
    }

    /** Public: used by the sign-in pages and password forms. */
    public function status(): JsonResponse
    {
        $s = SystemSettings::all();

        return response()->json([
            'success' => true,
            'data' => [
                'system_name' => $s['general']['system_name'],
                'maintenance' => $s['maintenance'],
                'session_timeout_minutes' => $s['security']['session_timeout_minutes'],
                'password' => [
                    'min_length' => $s['security']['password_min_length'],
                    'require_uppercase' => $s['security']['require_uppercase'],
                    'require_number' => $s['security']['require_number'],
                    'require_symbol' => $s['security']['require_symbol'],
                    'hints' => SystemSettings::passwordHints(),
                ],
            ],
        ]);
    }

    public function unlock(User $user): JsonResponse
    {
        LoginGuard::unlock($user);

        return response()->json(['success' => true, 'message' => "{$user->name} can sign in again."]);
    }

    private function signOutNonAdministrators(): int
    {
        $adminRoleIds = DB::table('roles')->get(['id', 'name'])
            ->filter(fn ($role) => \App\Support\PrivilegeCatalog::isAdminRole((string) $role->name))
            ->pluck('id');

        $userIds = DB::table('users')
            ->where(fn ($q) => $q->whereNull('role_id')->orWhereNotIn('role_id', $adminRoleIds))
            ->pluck('id');

        return DB::table('personal_access_tokens')
            ->where('tokenable_type', User::class)
            ->whereIn('tokenable_id', $userIds)
            ->delete();
    }
}
