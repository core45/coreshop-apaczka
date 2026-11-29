<?php

declare(strict_types=1);

namespace Core45\Apaczka\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * One Apaczka service of the configured account, as returned by service_structure/.
 *
 * @property string $service_id
 * @property string $name
 * @property string $supplier
 * @property bool $domestic
 * @property bool $pickup_courier
 * @property bool $door_to_door
 * @property bool $door_to_point
 * @property bool $point_to_point
 * @property bool $point_to_door
 * @property bool $cod_capable
 * @property bool $active
 * @property string|null $points_type
 * @property array<string, mixed>|null $flags
 * @property Carbon|null $synced_at
 */
final class ApaczkaService extends Model
{
    protected $table = 'apaczka_services';

    protected $guarded = [];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'domestic' => 'boolean',
            'pickup_courier' => 'boolean',
            'door_to_door' => 'boolean',
            'door_to_point' => 'boolean',
            'point_to_point' => 'boolean',
            'point_to_door' => 'boolean',
            'cod_capable' => 'boolean',
            'active' => 'boolean',
            'flags' => 'array',
            'synced_at' => 'datetime',
        ];
    }
}
