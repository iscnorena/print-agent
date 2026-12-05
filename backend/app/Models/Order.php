<?php

namespace App\Models;

use App\Enums\Channel;
use App\Enums\OrderFileKind;
use App\Enums\OrderStatus;
use App\Enums\OrderStep;
use App\Enums\Paper;
use App\Enums\PaperSize;
use App\Enums\PrintJobStatus;
use App\Services\Documents\ImageSheetComposer;
use Carbon\CarbonInterface;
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
    'last_message_at', 'reminded_at', 'abandoned_at', 'charged_total', 'paid_at', 'files_deleted_at',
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
     * Folder of the customer's files, grouped by month (Mexico time) so a
     * year of orders stays easy to browse: "orders/2026-11/125".
     */
    public function storageDir(): string
    {
        return 'orders/'.self::month($this->created_at ?? now()).'/'.$this->id;
    }

    /**
     * "2026-11" for a moment, in the timezone the business works in.
     */
    public static function month(CarbonInterface $at): string
    {
        return $at->copy()->timezone(config('printing.display_timezone'))->format('Y-m');
    }

    /**
     * What the counter charges: the quote, or the amount the operator set.
     */
    public function amountToCharge(): float
    {
        return (float) ($this->charged_total ?? $this->total);
    }

    /**
     * Where the order is at the counter, from its print jobs (reprints excluded).
     */
    public function counterStatus(): PrintJobStatus
    {
        $statuses = $this->printJobs->whereNull('reprint_of_id')->pluck('status');

        foreach ([PrintJobStatus::Failed, PrintJobStatus::Ready, PrintJobStatus::Printing, PrintJobStatus::Queued, PrintJobStatus::Expired] as $status) {
            if ($statuses->contains($status)) {
                return $status;
            }
        }

        return $statuses->isEmpty() ? PrintJobStatus::Confirmed : PrintJobStatus::Printed;
    }

    /**
     * The customer's choices in words, e.g. "Color · 2 copias · 4 fotos por hoja".
     */
    public function optionsSummary(): string
    {
        return implode(' · ', array_filter([
            $this->color ? 'Color' : 'B/N',
            $this->copies === 1 ? '1 copia' : "{$this->copies} copias",
            $this->hasImages() && $this->images_per_sheet !== null ? "{$this->images_per_sheet} fotos por hoja" : null,
            $this->oficioSummary(),
        ]));
    }

    /**
     * Printed and its files still kept, so the counter may print it again.
     */
    public function canBeReprinted(): bool
    {
        return $this->files_deleted_at === null && $this->counterStatus() === PrintJobStatus::Printed;
    }

    /**
     * The files in words, e.g. ["tarea.pdf", "3 fotos"].
     *
     * @return list<string>
     */
    public function filesSummary(): array
    {
        $lines = $this->files
            ->filter(fn (OrderFile $file): bool => $file->isPaged())
            ->map(fn (OrderFile $file): string => $file->kind === OrderFileKind::Document
                ? ($file->original_name ?? 'documento').' ('.($file->pages === 1 ? '1 página' : "{$file->pages} páginas").')'
                : $file->original_name ?? 'documento.pdf')
            ->values()
            ->all();

        $images = $this->files->where('kind', OrderFileKind::Image)->count();
        if ($images > 0) {
            $lines[] = $images === 1 ? '1 foto' : "{$images} fotos";
        }

        return $lines;
    }

    /**
     * Photos that would print blurry at the chosen number per sheet (below the
     * configured dpi). Photos with no known size are not counted.
     */
    public function lowResolutionImages(): int
    {
        if ($this->images_per_sheet === null) {
            return 0;
        }

        return $this->files
            ->where('kind', OrderFileKind::Image)
            ->filter(fn (OrderFile $file): bool => $file->width !== null && $file->height !== null
                && ImageSheetComposer::isBlurry($file->width, $file->height, $this->images_per_sheet))
            ->count();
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
     * Word, Excel, PowerPoint or Publisher files, which may shift a little when converted.
     */
    public function hasDocuments(): bool
    {
        return $this->files->contains('kind', OrderFileKind::Document);
    }

    public function hasOficio(): bool
    {
        return $this->files->contains('page_size', PaperSize::Oficio);
    }

    /**
     * Whether everything in it is oficio size, so it can all print on oficio
     * paper. An order that mixes sizes prints on letter: the printer holds one paper.
     */
    public function isAllOficio(): bool
    {
        return $this->files->isNotEmpty() && $this->files->every(fn (OrderFile $file): bool => $file->page_size === PaperSize::Oficio);
    }

    /**
     * What printing it on letter instead of oficio paper takes off the total.
     */
    public function oficioSurcharge(): float
    {
        if (! $this->isAllOficio()) {
            return 0.0;
        }

        return round($this->files->sum(fn (OrderFile $file): int => max(1, (int) $file->pages)) * max(1, (int) $this->copies) * (float) $this->business->price_oficio_extra, 2);
    }

    /**
     * Whether some of its jobs go (or went) on oficio paper.
     */
    public function printsOnOficio(): bool
    {
        return $this->printJobs->contains('paper', Paper::Oficio);
    }

    private function oficioSummary(): ?string
    {
        return match (true) {
            ! $this->hasOficio() => null,
            $this->printsOnOficio() => 'papel oficio',
            $this->paid_at !== null => 'oficio en hoja carta',
            default => 'archivo tamaño oficio',
        };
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
            'charged_total' => 'decimal:2',
            'paid_at' => 'datetime',
            'files_deleted_at' => 'datetime',
        ];
    }
}
