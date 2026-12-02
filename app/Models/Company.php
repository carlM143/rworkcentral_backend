<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Company extends Model
{
    /** Locations the company operates in (locations are independent and can be shared). */
    public function locations(): BelongsToMany
    {
        return $this->belongsToMany(Location::class, 'company_location')->withTimestamps();
    }

    protected $fillable = [
        'admin_id',
        'company_name',
        'status',
    ];

    protected function casts(): array
    {
        return [
            'status' => 'boolean',
        ];
    }

    /**
     * The system (e.g. the mother company) can hold several companies.
     * Screens that are not company-aware yet (payroll, holidays, ...) use the first company created,
     * which is what they used when only one company was allowed.
     */
    public static function mainId(): int
    {
        $id = static::query()->orderBy('id')->value('id');

        abort_unless($id, 404, 'No company has been set up yet.');

        return (int) $id;
    }

    public static function main(): self
    {
        return static::query()->findOrFail(static::mainId());
    }

    public function admin(): BelongsTo
    {
        return $this->belongsTo(User::class, 'admin_id');
    }

    public function departments(): HasMany
    {
        return $this->hasMany(Department::class);
    }

    public function payrollPeriods()
    {
        return $this->hasMany(PayrollPeriod::class);
    }

    public function holidays()
    {
        return $this->belongsToMany(Holiday::class, 'holiday_companies')->withTimestamps();
    }

    public function holidayCompanies()
    {
        return $this->hasMany(HolidayCompany::class);
    }
    public function contributionDeductionSettings()
    {
        return $this->hasMany(ContributionDeductionSetting::class);
    }
}
