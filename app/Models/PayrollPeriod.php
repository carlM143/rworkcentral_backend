<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class PayrollPeriod extends Model
{
    protected $fillable = [
        'user_id',
        'company_id',
        'cutoff_number',
        'period_name',
        'pay_period_start',
        'pay_period_end',
        'cutoff_start',
        'cutoff_end',
        'payment_date',
        'status',
    ];

    protected function casts(): array
    {
        return [
            'cutoff_number' => 'integer',
            'pay_period_start' => 'date',
            'pay_period_end' => 'date',
            'cutoff_start' => 'date',
            'cutoff_end' => 'date',
            'payment_date' => 'date',
            'opened_at' => 'datetime',
            'generated_at' => 'datetime',
            'finalized_at' => 'datetime',
        ];
    }

    /** Who created the period. */
    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function company()
    {
        return $this->belongsTo(Company::class);
    }

    public function payrolls()
    {
        return $this->hasMany(Payroll::class);
    }

    public function openedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'opened_by');
    }

    public function generatedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'generated_by');
    }

    public function finalizedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'finalized_by');
    }

    public function activities(): HasMany
    {
        return $this->hasMany(PayrollPeriodActivity::class)->orderByDesc('created_at')->orderByDesc('id');
    }

    /**
     * Record a payroll step: adds it to the history and keeps the latest
     * opened / generated / finalized "by" and "at" on the period.
     *
     * The *_by / *_at columns are set directly (not fillable), so no request
     * can change them through create() or update().
     */
    public function recordActivity(string $action, ?User $user, array $details = []): PayrollPeriodActivity
    {
        $now = now();

        $columns = match ($action) {
            'opened', 'reopened' => ['opened_by' => $user?->id, 'opened_at' => $now],
            // Back to draft: the period is no longer open
            'back_to_draft' => ['opened_by' => null, 'opened_at' => null],
            'generated', 'regenerated', 'individual_generated' => ['generated_by' => $user?->id, 'generated_at' => $now],
            'finalized' => ['finalized_by' => $user?->id, 'finalized_at' => $now],
            default => [],
        };

        if ($columns) {
            $this->forceFill($columns)->save();
        }

        return $this->activities()->create([
            'action' => $action,
            'user_id' => $user?->id,
            'user_name' => $user?->name,
            'details' => $details ?: null,
        ]);
    }

    /**
     * Accountability block for API responses.
     *
     * @return array<string, array{id: int|null, name: string|null, at: string|null}|null>
     */
    public function accountability(): array
    {
        $this->loadMissing(['user:id,name', 'openedBy:id,name', 'generatedBy:id,name', 'finalizedBy:id,name']);

        $actor = fn (?User $user, ?int $id, $at) => $id || $at
            ? ['id' => $id, 'name' => $user?->name, 'at' => $at?->toIso8601String()]
            : null;

        return [
            'created' => $actor($this->user, $this->user_id, $this->created_at),
            'opened' => $actor($this->openedBy, $this->opened_by, $this->opened_at),
            'generated' => $actor($this->generatedBy, $this->generated_by, $this->generated_at),
            'finalized' => $actor($this->finalizedBy, $this->finalized_by, $this->finalized_at),
        ];
    }
}
