<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class WfhActivityLogEntry extends Model
{
    protected $table = 'wfh_activity_log_entries';

    protected $fillable = [
        'wfh_tracker_id',
        'start_time',
        'end_time',
        'task_description',
        'remarks_output',
        'progress_updated_at',
        'progress_proof_path',
        'duration_minutes',
        'sort_order',
    ];

    protected function casts(): array
    {
        return [
            'duration_minutes' => 'integer',
            'sort_order' => 'integer',
            'progress_updated_at' => 'datetime',
        ];
    }

    public function tracker(): BelongsTo
    {
        return $this->belongsTo(WfhTracker::class, 'wfh_tracker_id');
    }
}
