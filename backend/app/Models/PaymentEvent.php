<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphTo;

/**
 * Something that happened to an online charge: its link, a notice that it is not paid yet,
 * an amount that did not match, the payment, or a payment nobody was waiting for.
 */
#[Fillable(['payable_type', 'payable_id', 'event', 'order_id', 'amount', 'detail'])]
class PaymentEvent extends Model
{
    public const UPDATED_AT = null;

    public const LINK = 'link_created';

    public const NOT_PAID = 'not_paid';

    public const WRONG_AMOUNT = 'amount_mismatch';

    public const PAID = 'paid';

    public const UNEXPECTED = 'unexpected';

    public const RECEIPT = 'receipt';

    public const NOT_RECEIPT = 'not_a_receipt';

    protected function casts(): array
    {
        return [
            'amount' => 'decimal:2',
            'detail' => 'array',
        ];
    }

    public function payable(): MorphTo
    {
        return $this->morphTo();
    }
}
