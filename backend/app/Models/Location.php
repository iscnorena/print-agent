<?php

namespace App\Models;

use App\Enums\PrinterStatus;
use App\Enums\PrintMode;
use Database\Factories\LocationFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable(['business_id', 'name', 'address', 'is_active', 'print_mode', 'ready_expiration_days'])]
class Location extends Model
{
    /** @use HasFactory<LocationFactory> */
    use HasFactory;

    /**
     * @return HasMany<Printer, $this>
     */
    public function printers(): HasMany
    {
        return $this->hasMany(Printer::class);
    }

    /**
     * @return BelongsTo<Business, $this>
     */
    public function business(): BelongsTo
    {
        return $this->belongsTo(Business::class);
    }

    /**
     * Printer that takes jobs not assigned to a specific one.
     */
    public function defaultPrinter(): ?Printer
    {
        return $this->printers()->where('status', PrinterStatus::Active)->orderBy('id')->first();
    }

    /**
     * Whether the printer that takes customer jobs prints both sides by itself.
     */
    public function supportsDuplex(): bool
    {
        return $this->defaultPrinter()?->supports_duplex ?? false;
    }

    public function supportsColor(): bool
    {
        // Without a printer on the platform the shop prints by hand, on whatever it has.
        if ($this->printers()->where('status', PrinterStatus::Active)->doesntExist()) {
            return true;
        }

        return $this->printers()
            ->where('status', PrinterStatus::Active)
            ->where('supports_color', true)
            ->exists();
    }

    /**
     * @return HasMany<PrintJob, $this>
     */
    public function printJobs(): HasMany
    {
        return $this->hasMany(PrintJob::class);
    }

    public function readyExpirationDays(): int
    {
        return $this->ready_expiration_days ?? config('printing.ready_expiration_days');
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
            'print_mode' => PrintMode::class,
        ];
    }
}
