<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * An independent work location (Admin › Locations).
 * Companies are linked to it through company_location.
 */
class Location extends Model
{
    protected $fillable = [
        'location_name',
        'city',
        'province',
        'region_code',
        'wage_classification',
        'status',
    ];

    protected function casts(): array
    {
        return ['status' => 'boolean'];
    }

    public function companies(): BelongsToMany
    {
        return $this->belongsToMany(Company::class, 'company_location')->withTimestamps();
    }

    public function employments(): HasMany
    {
        return $this->hasMany(Employment::class);
    }
}
