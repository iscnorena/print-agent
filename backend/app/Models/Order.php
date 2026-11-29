<?php

namespace App\Models;

use App\Enums\Channel;
use App\Enums\OrderFileKind;
use App\Enums\OrderStatus;
use Database\Factories\OrderFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Files a customer sent in a row, handled together: one set of questions,
 * one total and one folio.
 */
#[Fillable(['business_id', 'location_id', 'customer_id', 'channel', 'status', 'last_file_at', 'summarized_at'])]
class Order extends Model
{
    /** @use HasFactory<OrderFactory> */
    use HasFactory;

    /**
     * The customer's order that still accepts files, if any.
     */
    public static function openFor(Customer $customer): ?self
    {
        return self::query()
            ->where('customer_id', $customer->id)
            ->whereIn('status', OrderStatus::open())
            ->latest('id')
            ->first();
    }

    /**
     * The files in words, e.g. ["tarea.pdf", "3 fotos"].
     *
     * @return list<string>
     */
    public function filesSummary(): array
    {
        $lines = $this->files
            ->where('kind', OrderFileKind::Pdf)
            ->map(fn (OrderFile $file): string => $file->original_name ?? 'documento.pdf')
            ->values()
            ->all();

        $images = $this->files->where('kind', OrderFileKind::Image)->count();
        if ($images > 0) {
            $lines[] = $images === 1 ? '1 foto' : "{$images} fotos";
        }

        return $lines;
    }

    /**
     * @return BelongsTo<Business, $this>
     */
    public function business(): BelongsTo
    {
        return $this->belongsTo(Business::class);
    }

    /**
     * @return BelongsTo<Location, $this>
     */
    public function location(): BelongsTo
    {
        return $this->belongsTo(Location::class);
    }

    /**
     * @return BelongsTo<Customer, $this>
     */
    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    /**
     * @return HasMany<OrderFile, $this>
     */
    public function files(): HasMany
    {
        return $this->hasMany(OrderFile::class);
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'channel' => Channel::class,
            'status' => OrderStatus::class,
            'last_file_at' => 'datetime',
            'summarized_at' => 'datetime',
        ];
    }
}
