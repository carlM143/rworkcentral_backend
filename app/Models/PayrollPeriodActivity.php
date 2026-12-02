<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One step in a pay period's history (append-only): who did what, and when.
 */
class PayrollPeriodActivity extends Model
{
    public const UPDATED_AT = null;

    public const LABELS = [
        'created' => 'Created the period',
        'edited' => 'Edited the period',
        'opened' => 'Opened the period',
        'back_to_draft' => 'Moved the period back to draft',
        'reopened' => 'Reopened the period',
        'generated' => 'Generated payroll',
        'regenerated' => 'Regenerated payroll',
        'individual_generated' => 'Generated individual payroll',
        'individual_deleted' => 'Deleted individual draft payroll',
        'finalized' => 'Finalized payroll and closed the period',
        'status_changed' => 'Changed the period status',
    ];

    protected $fillable = [
        'payroll_period_id',
        'action',
        'user_id',
        'user_name',
        'details',
    ];

    protected function casts(): array
    {
        return [
            'details' => 'array',
            'created_at' => 'datetime',
        ];
    }

    public function period(): BelongsTo
    {
        return $this->belongsTo(PayrollPeriod::class, 'payroll_period_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
