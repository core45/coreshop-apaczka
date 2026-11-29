<?php

declare(strict_types=1);

namespace Core45\Apaczka\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * One Apaczka pickup point as last fetched by apaczka:sync-points. Rows are never deleted: a
 * point missing from a healthy list is flagged not operating and returns when it reappears.
 *
 * @property string $points_type
 * @property string $code Apaczka foreign_address_id
 * @property string $supplier
 * @property string $name
 * @property string $street
 * @property string $postcode
 * @property string $city
 * @property string $country_code
 * @property bool $cod
 * @property bool $operating
 * @property Carbon|null $missing_since
 * @property Carbon|null $synced_at
 */
final class ApaczkaPoint extends Model
{
    protected $table = 'apaczka_points';

    protected $guarded = [];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'cod' => 'boolean',
            'operating' => 'boolean',
            'missing_since' => 'datetime',
            'synced_at' => 'datetime',
        ];
    }
}
