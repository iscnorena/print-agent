<?php

namespace App\Models;

use App\Enums\QrSource;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

/**
 * A customer who wrote to the bot from a printed QR.
 */
#[Fillable(['business_id', 'customer_id', 'source', 'is_new_customer'])]
class QrArrival extends Model
{
    public const UPDATED_AT = null;

    /** Orders started this many days after arriving count as the QR's. */
    public const ORDER_DAYS = 7;

    /**
     * @param  bool  $isNew  whether they had never written before
     */
    public static function record(Business $business, Customer $customer, QrSource $source, bool $isNew): void
    {
        self::query()->create([
            'business_id' => $business->id,
            'customer_id' => $customer->id,
            'source' => $source,
            'is_new_customer' => $isNew,
        ]);
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['source' => QrSource::class, 'is_new_customer' => 'boolean'];
    }
}
