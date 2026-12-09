<?php

namespace App\Models;

use App\Enums\Channel;
use App\Enums\Duplex;
use App\Enums\PageClass;
use App\Enums\Paper;
use App\Enums\PaperSize;
use App\Enums\PrintJobStatus;
use App\Enums\ReprintReason;
use Database\Factories\PrintJobFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable([
    'channel', 'order_id', 'reprint_of_id', 'reprint_reason', 'reprinted_by', 'location_id', 'customer_id', 'printer_id',
    'original_path', 'original_name', 'pdf_path', 'total_pages', 'page_color_areas', 'page_size',
    'page_range', 'copies', 'color', 'duplex', 'paper', 'price',
])]
class PrintJob extends Model
{
    /** @use HasFactory<PrintJobFactory> */
    use HasFactory;

    /**
     * Status starts as "received"; mirrored here so new models see it before saving.
     *
     * @var array<string, mixed>
     */
    protected $attributes = [
        'status' => 'received',
        'paper' => 'letter',
    ];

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
     * @return BelongsTo<Printer, $this>
     */
    public function printer(): BelongsTo
    {
        return $this->belongsTo(Printer::class);
    }

    /**
     * The WhatsApp order this job was made from, if any.
     *
     * @return BelongsTo<Order, $this>
     */
    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    /**
     * The printed job this one prints again, when it is a reprint.
     *
     * @return BelongsTo<PrintJob, $this>
     */
    public function reprintOf(): BelongsTo
    {
        return $this->belongsTo(PrintJob::class, 'reprint_of_id');
    }

    /**
     * Give the job its counter folio once: the job number, plus the last four
     * digits of the customer's phone when there is one (e.g. "125-4521"), so the
     * counter can confirm it is the right person.
     */
    public function assignFolio(): void
    {
        if ($this->folio !== null) {
            return;
        }

        $phone = $this->customer?->phone;
        $this->folio = $phone === null ? (string) $this->id : $this->id.'-'.substr($phone, -4);
        $this->save();
    }

    /**
     * "Reimprimir" at the counter: a printed job (not itself a reprint) whose PDF is still kept.
     */
    public function canBeReprinted(): bool
    {
        return $this->status === PrintJobStatus::Printed && $this->reprint_of_id === null && $this->pdf_path !== null;
    }

    /**
     * The counter user who sent this reprint.
     *
     * @return BelongsTo<User, $this>
     */
    public function reprintedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reprinted_by');
    }

    /**
     * Pages of its PDF it prints, e.g. [1, 2, 3].
     *
     * @return list<int>
     */
    public function printedPages(): array
    {
        return self::pagesInRange($this->page_range, (int) ($this->total_pages ?? count($this->page_color_areas ?? [])));
    }

    /**
     * Sheets of paper it uses: its pages on each copy, half of them on both sides.
     */
    public function sheets(): int
    {
        $pages = count($this->printedPages());
        $perCopy = $this->duplex === Duplex::Simplex ? $pages : (int) ceil($pages / 2);

        return $perCopy * max(1, (int) $this->copies);
    }

    /**
     * Print options in words, e.g. "2 copias · B/N · doble cara · págs. 1-3".
     */
    public function optionsSummary(): string
    {
        $parts = [
            $this->copies.' '.($this->copies === 1 ? 'copia' : 'copias'),
            $this->color ? 'color' : 'B/N',
            $this->duplex === Duplex::Simplex ? 'una cara' : 'doble cara',
        ];
        if ($this->page_range !== null) {
            $parts[] = 'págs. '.$this->page_range;
        }
        if ($this->page_size === PaperSize::Oficio) {
            $parts[] = match (true) {
                $this->paper === Paper::Oficio => 'papel oficio',
                in_array($this->status, [PrintJobStatus::Quoted, PrintJobStatus::Confirmed, PrintJobStatus::Ready], true) => 'archivo tamaño oficio',
                default => 'oficio en hoja carta',
            };
        }

        return implode(' · ', $parts);
    }

    /**
     * What it costs with its current options at the business's rates, or null
     * when its pages were never measured. An oficio file is priced on oficio paper
     * until it prints, unless the paper is given; then on the paper it used.
     */
    public function quote(?Paper $paper = null): ?float
    {
        if ($this->page_color_areas === null) {
            return null;
        }

        $paper ??= $this->paper === Paper::Oficio || in_array($this->status, [null, PrintJobStatus::Received, PrintJobStatus::Processing, PrintJobStatus::Quoted, PrintJobStatus::Confirmed, PrintJobStatus::Ready], true)
            ? Paper::Oficio
            : Paper::Letter;
        $oficio = $this->page_size === PaperSize::Oficio && $paper === Paper::Oficio;

        $business = $this->location->business;
        $perCopy = 0.0;
        foreach (self::pagesInRange($this->page_range, count($this->page_color_areas)) as $page) {
            $perCopy += $business->pagePrice(PageClass::of((float) $this->page_color_areas[$page - 1], (bool) $this->color), $oficio);
        }

        return round($perCopy * max(1, (int) $this->copies), 2);
    }

    /**
     * Pages a range like "1-3,5" selects of a document, e.g. [1, 2, 3, 5]; all without a range.
     *
     * @return list<int>
     */
    public static function pagesInRange(?string $range, int $total): array
    {
        if ($total < 1) {
            return [];
        }
        if ($range === null) {
            return range(1, $total);
        }

        $pages = [];
        foreach (explode(',', $range) as $part) {
            $ends = array_map(intval(...), explode('-', $part));
            $from = max(1, min($ends));
            $to = min($total, max($ends));
            for ($page = $from; $page <= $to; $page++) {
                $pages[$page] = $page;
            }
        }
        ksort($pages);

        return array_values($pages);
    }

    /**
     * Name for downloading the PDF: "Tarea.docx" was converted, so "Tarea.pdf".
     */
    public function pdfName(): string
    {
        $name = $this->original_name ?? 'documento';

        return str_ends_with(strtolower($name), '.pdf') ? $name : preg_replace('/\.[A-Za-z0-9]{2,5}$/', '', $name).'.pdf';
    }

    /**
     * Jobs of any location of the given business.
     */
    #[Scope]
    protected function forBusiness(Builder $query, Business $business): Builder
    {
        return $query->whereRelation('location', 'business_id', $business->id);
    }

    /**
     * Oldest queued job first, so customers are served in order.
     */
    #[Scope]
    protected function queuedFor(Builder $query, Printer $printer): Builder
    {
        return $query->whereBelongsTo($printer)
            ->where('status', PrintJobStatus::Queued)
            ->orderBy('queued_at')
            ->orderBy('id');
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
            'status' => PrintJobStatus::class,
            'duplex' => Duplex::class,
            'reprint_reason' => ReprintReason::class,
            'color' => 'boolean',
            'page_color_areas' => 'array',
            'page_size' => PaperSize::class,
            'paper' => Paper::class,
            'price' => 'decimal:2',
            'confirmed_at' => 'datetime',
            'ready_at' => 'datetime',
            'paid_at' => 'datetime',
            'queued_at' => 'datetime',
            'printed_at' => 'datetime',
        ];
    }
}
