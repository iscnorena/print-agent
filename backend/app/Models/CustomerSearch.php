<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Something a customer asked the bot to look for: an image ("image"), a monograph
 * ("topic"), or the topic of a word search ("wordsearch") or crossword ("crossword").
 */
#[Fillable(['business_id', 'customer_id', 'kind', 'query'])]
class CustomerSearch extends Model
{
    public const UPDATED_AT = null;

    public const IMAGE = 'image';

    public const TOPIC = 'topic';

    public const WORD_SEARCH = 'wordsearch';

    public const CROSSWORD = 'crossword';

    public static function record(Business $business, ?Customer $customer, string $kind, string $query): void
    {
        $query = trim($query);
        if ($query === '') {
            return;
        }

        self::query()->create([
            'business_id' => $business->id,
            'customer_id' => $customer?->id,
            'kind' => $kind,
            'query' => mb_substr($query, 0, 100),
        ]);
    }

    /**
     * @return BelongsTo<Customer, $this>
     */
    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }
}
