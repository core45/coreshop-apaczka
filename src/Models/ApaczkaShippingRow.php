<?php

declare(strict_types=1);

namespace Core45\Apaczka\Models;

use App\Models\Shipping;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * The per-row markup on top of the live Apaczka price of one shipping row.
 *
 * @property int $id
 * @property int $shipping_id
 * @property int $markup_fixed Minor units of the main currency, added once per shipment.
 * @property string $markup_percent Percent with two decimals.
 */
final class ApaczkaShippingRow extends Model
{
    protected $table = 'apaczka_shipping_rows';

    protected $guarded = [];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'shipping_id' => 'integer',
            'markup_fixed' => 'integer',
            'markup_percent' => 'decimal:2',
        ];
    }

    /**
     * @return BelongsTo<Shipping, $this>
     */
    public function shipping(): BelongsTo
    {
        return $this->belongsTo(Shipping::class);
    }
}
