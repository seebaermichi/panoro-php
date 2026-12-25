<?php

namespace Panoro;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * One day's Pan counters for one tracked name, written by PanAnalyticsSnapshotService
 * as it releases them from `pan_analytics`.
 *
 * @property Carbon $date
 * @property string $name
 * @property int $impressions
 * @property int $hovers
 * @property int $clicks
 * @property Carbon|null $created_at
 */
class PanAnalyticsDaily extends Model
{
    protected $table = 'pan_analytics_daily';

    public $timestamps = false;

    protected $fillable = [
        'date',
        'name',
        'impressions',
        'hovers',
        'clicks',
        'created_at',
    ];

    protected function casts(): array
    {
        return [
            'date' => 'date',
            'impressions' => 'integer',
            'hovers' => 'integer',
            'clicks' => 'integer',
            'created_at' => 'datetime',
        ];
    }
}
