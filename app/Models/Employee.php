<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Employee extends Model
{
    protected $fillable = [
        'user_id',
        'department_id',
        'emp_id',
        'biometric_no',
        'firstname',
        'lastname',
        'middlename',
        'suffix',
        'profile_photo',
        'age',
        'gender',
        'birthday',
        'civil_status',
        'status',
    ];

    protected function casts(): array
    {
        return [
            'birthday' => 'date',
            'status' => 'boolean',
        ];
    }

    public function department()
    {
        return $this->belongsTo(Department::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function governmentRequirements()
    {
        return $this->hasMany(GovernmentRequirement::class);
    }

    public function contactInformation()
    {
        return $this->hasOne(ContactInformation::class);
    }

    public function employments()
    {
        return $this->hasMany(Employment::class);
    }

    public function contactPersons()
    {
        return $this->hasMany(ContactPerson::class);
    }

    public function leaveRequests()
    {
        return $this->hasMany(LeaveRequest::class);
    }

    public function lifecycleMilestones()
    {
        return $this->hasMany(EmployeeLifecycleMilestone::class);
    }

    public function overtimeRequests()
    {
        return $this->hasMany(OvertimeRequest::class);
    }

    public function undertimeRequests()
    {
        return $this->hasMany(UndertimeRequest::class);
    }

    public function documents()
    {
        return $this->hasMany(Document::class);
    }

    public function payrolls()
    {
        return $this->hasMany(Payroll::class);
    }

    public function timeLogs()
    {
        return $this->hasMany(TimeLog::class);
    }

    public function salarySetup(): HasOne
    {
        return $this->hasOne(SalarySetup::class);
    }

    public function leaveCreditTransactions()
    {
        return $this->hasMany(LeaveCreditTransaction::class);
    }

    public function loans()
    {
        return $this->hasMany(EmployeeLoan::class);
    }
    public function payrollContributions()
    {
        return $this->hasMany(PayrollContribution::class);
    }


    public function latestEmployment(): HasOne
    {
        return $this->hasOne(Employment::class)
            ->latestOfMany();
    }
    public function salaryAdjustments(): HasMany
    {
        return $this->hasMany(SalaryAdjustment::class);
    }

    public function payrollGroupAssignments()
    {
        return $this->hasMany(EmployeePayrollGroupAssignment::class);
    }

    public function payrollGroups()
    {
        return $this->belongsToMany(
            PayrollGroup::class,
            'employee_payroll_group_assignments',
            'employee_id',
            'payroll_group_id'
        )
        ->withPivot([
            'id',
            'effective_from',
            'effective_to',
            'assigned_by',
        ])
        ->withTimestamps();
    }
    public function attendanceScans(): HasMany
    {
        return $this->hasMany(AttendanceScan::class);
    }

    public function holidayPays(): HasMany
    {
        return $this->hasMany(PayrollHolidayPay::class);
    }

    public function obaRequests(): HasMany
    {
        return $this->hasMany(ObaRequest::class);
    }

}
