<?php

namespace App\Models;

use App\Enums\Channel;
use App\Enums\OrderFileKind;
use App\Enums\OrderStatus;
use App\Enums\OrderStep;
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
#[Fillable([
    'business_id', 'location_id', 'customer_id', 'folio', 'channel', 'status', 'step', 'last_file_at', 'summarized_at',
    'images_per_sheet', 'color', 'copies', 'paper_note', 'images_pdf_path', 'images_pdf_areas', 'total', 'confirmed_at', 'cancelled_at',
    'last_message_at', 'reminded_at', 'abandoned_at',
])]
class Order extends Model
{
    /** @use HasFactory<OrderFactory> */
    use HasFactory;

    /**
     * The customer's order that still accepts files or answers, if any. An
     * abandoned one whose files are still kept counts: writing again resumes it.
     */
    public static function openFor(Customer $customer): ?self
    {
        return self::query()
            ->where('customer_id', $customer->id)
            ->whereIn('status', OrderStatus::resumable())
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
     * @return HasMany<PrintJob, $this>
     */
    public function printJobs(): HasMany
    {
        return $this->hasMany(PrintJob::class);
    }

    /**
     * Whether the order has photos, so the bot asks how many per sheet.
     */
    public function hasImages(): bool
    {
        return $this->files->contains('kind', OrderFileKind::Image);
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
            'step' => OrderStep::class,
            'last_file_at' => 'datetime',
            'summarized_at' => 'datetime',
            'color' => 'boolean',
            'images_pdf_areas' => 'array',
            'total' => 'decimal:2',
            'confirmed_at' => 'datetime',
            'cancelled_at' => 'datetime',
            'last_message_at' => 'datetime',
            'reminded_at' => 'datetime',
            'abandoned_at' => 'datetime',
        ];
    }
}
