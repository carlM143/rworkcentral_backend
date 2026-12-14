<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class WfhTracker extends Model
{
    protected $table = 'wfh_tracker';

    protected $fillable = [
        'employee_id',
        'work_from_home_id',
        'date_attendance',
        'doc_path',
        'approved_by',
        'status',
        'supervisor_status',
        'supervisor_approved_by',
        'supervisor_reviewed_at',
        'supervisor_remarks',
        'remarks',
        'end_of_day_summary',
        'employee_certified',
        'certified_at',
        'total_worked_minutes',
        'entries_edited_by',
        'entries_edited_at',
        'progress_verified_by',
        'progress_verified_at',
        'submitted_at',
        'reviewed_at',
    ];

    protected function casts(): array
    {
        return [
            'date_attendance' => 'date',
            'employee_certified' => 'boolean',
            'certified_at' => 'datetime',
            'supervisor_reviewed_at' => 'datetime',
            'total_worked_minutes' => 'integer',
            'entries_edited_at' => 'datetime',
            'progress_verified_at' => 'datetime',
            'submitted_at' => 'datetime',
            'reviewed_at' => 'datetime',
        ];
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    public function workFromHome(): BelongsTo
    {
        return $this->belongsTo(WorkFromHome::class, 'work_from_home_id');
    }

    public function approvedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    public function supervisorApprovedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'supervisor_approved_by');
    }

    public function entriesEditedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'entries_edited_by');
    }

    public function progressVerifiedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'progress_verified_by');
    }

    public function images(): HasMany
    {
        return $this->hasMany(WfhImage::class, 'wfh_tracker_id');
    }

    public function entries(): HasMany
    {
        return $this->hasMany(WfhActivityLogEntry::class, 'wfh_tracker_id')->orderBy('sort_order')->orderBy('id');
    }
}