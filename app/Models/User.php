<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Sanctum\HasApiTokens;

class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasApiTokens, HasFactory, Notifiable;

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'role_id',
        'name',
        'email',
        'password',
    ];

    /**
     * The attributes that should be hidden for serialization.
     *
     * @var list<string>
     */
    protected $hidden = [
        'password',
        'remember_token',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'locked_until' => 'datetime',
            'password_changed_at' => 'datetime',
        ];
    }

    public function role(): BelongsTo
    {
        return $this->belongsTo(Role::class);
    }

    public function employee(): HasOne
    {
        return $this->hasOne(Employee::class);
    }

    public function companies()
    {
        return $this->hasMany(Company::class, 'admin_id');
    }

    public function departments()
    {
        return $this->hasMany(Department::class, 'admin_id');
    }

    public function createdLeaveTypes()
    {
        return $this->hasMany(LeaveType::class, 'user_id');
    }

    public function approvedLeaveRequests()
    {
        return $this->hasMany(LeaveRequest::class, 'approved_by');
    }

    public function lifecyclePolicies()
    {
        return $this->hasMany(EmployeeLifecyclePolicy::class);
    }

    public function approvedOvertimeRequests()
    {
        return $this->hasMany(OvertimeRequest::class, 'approved_by');
    }

    public function approvedUndertimeRequests()
    {
        return $this->hasMany(UndertimeRequest::class, 'approved_by');
    }

    public function payrollPeriods()
    {
        return $this->hasMany(PayrollPeriod::class);
    }

    public function holidayTypes()
    {
        return $this->hasMany(HolidayType::class);
    }

    public function holidays()
    {
        return $this->hasMany(Holiday::class);
    }
    public function createdLeaveCreditTransactions()
    {
        return $this->hasMany(LeaveCreditTransaction::class, 'created_by');
    }

    public function createdEmployeeLoans()
    {
        return $this->hasMany(EmployeeLoan::class, 'created_by');
    }

    public function createdLoanTransactions()
    {
        return $this->hasMany(EmployeeLoanTransaction::class, 'created_by');
    }

    public function hasPrivilege(
        string $module,
        string $name
    ): bool {
        if (\App\Support\PrivilegeCatalog::isAdminRole($this->role?->name)) {
            return true;
        }

        if (!$this->role_id) {
            return false;
        }
        
        return $this->role()
            ->whereHas('privileges', function ($query) use (
                $module,
                $name
            ) {
                $query->where('module', $module)
                    ->where('name', $name);
            })
            ->exists();
    }
    public function createdAttendanceQrSessions(): HasMany
    {
        return $this->hasMany(AttendanceQrSession::class, 'created_by');
    }
}
