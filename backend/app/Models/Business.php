<?php

namespace App\Models;

use App\Enums\PageClass;
use App\Enums\QrSource;
use App\Support\OpeningHours;
use Carbon\CarbonInterface;
use Database\Factories\BusinessFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasManyThrough;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/**
 * A print shop using the platform. Each one gets its own subdomain
 * (gabbana.example.com), optionally a custom domain, and its own look.
 */
#[Fillable(['name', 'subdomain', 'custom_domain', 'whatsapp_phone_number_id', 'bot_whatsapp', 'human_whatsapp', 'primary_color', 'is_active', 'price_bw', 'price_color_half', 'price_color_full', 'price_oficio_extra', 'watermark_text', 'file_retention_days', 'disabled_activities', 'telegram_chat_ids', 'telegram_link_code', 'opening_hours', 'closed_until'])]
class Business extends Model
{
    /** @use HasFactory<BusinessFactory> */
    use HasFactory;

    /**
     * Subdomains that can never belong to a business.
     */
    public const RESERVED_SUBDOMAINS = ['www', 'admin', 'api', 'app', 'mail', 'static'];

    /**
     * White text needs at least this contrast on the primary color (WCAG AA).
     */
    public const MIN_BUTTON_CONTRAST = 4.5;

    public const ACTIVITY_IMAGES = 'images';

    public const ACTIVITY_TOPICS = 'topics';

    public const ACTIVITY_WORD_SEARCH = 'wordsearch';

    public const ACTIVITY_CROSSWORD = 'crossword';

    public const ACTIVITY_RAFFLE = 'raffle';

    /**
     * The bot's extras (homework, raffles), which the superadmin turns on or off per shop.
     */
    public const ACTIVITIES = [
        self::ACTIVITY_IMAGES => 'Buscar imagen',
        self::ACTIVITY_TOPICS => 'Monografías y biografías',
        self::ACTIVITY_WORD_SEARCH => 'Sopa de letras',
        self::ACTIVITY_CROSSWORD => 'Crucigrama',
        self::ACTIVITY_RAFFLE => 'Lista de rifa',
    ];

    /**
     * Validation rules shared by the superadmin form and business:create.
     *
     * @return array<string, array<int, mixed>>
     */
    public static function rules(?self $ignore = null): array
    {
        return [
            'name' => ['required', 'string', 'max:60'],
            'subdomain' => [
                'required', 'string', 'max:63', 'regex:/^[a-z0-9](?:[a-z0-9-]*[a-z0-9])?$/',
                Rule::notIn(self::RESERVED_SUBDOMAINS),
                Rule::unique('businesses', 'subdomain')->ignore($ignore),
            ],
            'custom_domain' => [
                'nullable', 'string', 'max:255', 'regex:/^(?=.{1,255}$)([a-z0-9](?:[a-z0-9-]*[a-z0-9])?\.)+[a-z]{2,}$/',
                Rule::unique('businesses', 'custom_domain')->ignore($ignore),
            ],
            'whatsapp_phone_number_id' => [
                'nullable', 'string', 'regex:/^\d{6,32}$/',
                Rule::unique('businesses', 'whatsapp_phone_number_id')->ignore($ignore),
            ],
            'bot_whatsapp' => ['nullable', 'string', 'regex:/^\d{10}$/'],
            'human_whatsapp' => ['nullable', 'string', 'regex:/^\d{10}$/'],
            'watermark_text' => ['nullable', 'string', 'max:40'],
            'file_retention_days' => ['sometimes', 'integer', 'min:1', 'max:365'],
            'disabled_activities' => ['sometimes', 'nullable', 'array'],
            'disabled_activities.*' => [Rule::in(array_keys(self::ACTIVITIES))],
            'primary_color' => ['required', 'regex:/^#[0-9A-Fa-f]{6}$/'],
            'is_active' => ['boolean'],
            'opening_hours' => ['sometimes', 'array'],
            'opening_hours.*' => ['nullable', 'array:0,1'],
            'opening_hours.*.*' => ['required', 'date_format:H:i'],
        ];
    }

    /**
     * Link that opens a WhatsApp chat with a person at the shop, or null when
     * the shop has not set one.
     */
    public function humanChatLink(): ?string
    {
        return filled($this->human_whatsapp) ? 'https://wa.me/52'.$this->human_whatsapp : null;
    }

    /**
     * Link that opens the chat with the bot, or null when its number is not set.
     */
    public function botChatLink(): ?string
    {
        return filled($this->bot_whatsapp) ? 'https://wa.me/52'.$this->bot_whatsapp : null;
    }

    /**
     * Link for a printed QR: counts the scan, then opens the bot's chat. Null when its number is not set.
     */
    public function qrLink(QrSource $source): ?string
    {
        return filled($this->bot_whatsapp) ? $this->url('/q/'.$source->code()) : null;
    }

    /**
     * Whether the bot offers one of its extras here. New ones start turned on.
     */
    public function offers(string $activity): bool
    {
        return ! in_array($activity, $this->disabled_activities ?? [], true);
    }

    /**
     * Second line of the "VISTA PREVIA" watermark on WhatsApp previews.
     */
    public function watermarkText(): string
    {
        return filled($this->watermark_text) ? $this->watermark_text : $this->name;
    }

    public function openingHours(): OpeningHours
    {
        return OpeningHours::from($this->opening_hours);
    }

    /**
     * Whether the shop is open now: within its hours and not closed for the day from the counter.
     * Printer alerts only go out then.
     */
    public function isOpen(?CarbonInterface $at = null): bool
    {
        $at ??= now();

        return ! $this->isClosedToday($at) && $this->openingHours()->isOpenAt(self::local($at));
    }

    /**
     * Whether someone pressed "Cerrar hoy" at the counter (until the day ends).
     */
    public function isClosedToday(?CarbonInterface $at = null): bool
    {
        return $this->closed_until !== null && $this->closed_until->isAfter($at ?? now());
    }

    /**
     * "Cerrar hoy": closed until midnight, the bot says when it opens again.
     */
    public function closeToday(): void
    {
        $this->update(['closed_until' => self::local(now())->addDay()->startOfDay()->utc()]);
    }

    public function reopen(): void
    {
        $this->update(['closed_until' => null]);
    }

    /**
     * "mañana a las 9 am": when it opens next. Null when it is open, or never opens.
     */
    public function nextOpeningText(?CarbonInterface $at = null): ?string
    {
        $at ??= now();
        if ($this->isOpen($at)) {
            return null;
        }

        $from = $this->isClosedToday($at) ? $this->closed_until : $at;
        $opening = $this->openingHours()->nextOpening(self::local($from));

        return $opening === null ? null : OpeningHours::when($opening, self::local($at));
    }

    /**
     * "Hoy cerramos a las 6 pm" while open, for the bot and the counter.
     */
    public function closingTodayText(?CarbonInterface $at = null): ?string
    {
        $at ??= now();
        $hours = $this->openingHours()->on(self::local($at));

        return $this->isOpen($at) && $hours !== null ? 'hoy cerramos a las '.OpeningHours::time($hours[1]) : null;
    }

    public function hoursText(): string
    {
        return $this->openingHours()->text();
    }

    private static function local(CarbonInterface $at): CarbonInterface
    {
        return $at->copy()->timezone(config('printing.display_timezone'));
    }

    /**
     * The code in the counter's "Conectar mi Telegram" link, made on first use.
     */
    public function telegramLinkCode(): string
    {
        if ($this->telegram_link_code === null) {
            $this->update(['telegram_link_code' => Str::random(24)]);
        }

        return $this->telegram_link_code;
    }

    /**
     * The price for one printed side of a class, on letter or on oficio paper.
     */
    public function pagePrice(PageClass $class, bool $oficio = false): float
    {
        $price = (float) match ($class) {
            PageClass::Gray => $this->price_bw,
            PageClass::ColorHalf => $this->price_color_half,
            PageClass::ColorFull => $this->price_color_full,
        };

        return $oficio ? $price + (float) $this->price_oficio_extra : $price;
    }

    /**
     * The active business that owns a WhatsApp number (Meta's phone_number_id).
     */
    public static function forWhatsAppNumber(string $phoneNumberId): ?self
    {
        return self::query()
            ->where('is_active', true)
            ->where('whatsapp_phone_number_id', $phoneNumberId)
            ->first();
    }

    /**
     * The bare base domain, where the platform itself (superadmin) lives.
     */
    public static function isPlatformHost(string $host): bool
    {
        return strtolower($host) === strtolower(config('printing.base_domain'));
    }

    /**
     * Find the active business a request host belongs to: its custom domain,
     * or "<subdomain>.<base domain>". The bare base domain belongs to none.
     */
    public static function resolveFromHost(string $host): ?self
    {
        $host = strtolower($host);
        $baseDomain = strtolower(config('printing.base_domain'));

        $query = self::query()->where('is_active', true);

        if (str_ends_with($host, '.'.$baseDomain)) {
            $subdomain = substr($host, 0, -strlen('.'.$baseDomain));

            return str_contains($subdomain, '.') ? null : $query->where('subdomain', $subdomain)->first();
        }

        return $host === $baseDomain ? null : $query->where('custom_domain', $host)->first();
    }

    /**
     * Business named by a console command's --business option (its subdomain),
     * or the only one when the option is omitted and there is exactly one.
     */
    public static function forCommand(?string $subdomain): ?self
    {
        if ($subdomain !== null) {
            return self::firstWhere('subdomain', strtolower($subdomain));
        }

        return self::count() === 1 ? self::first() : null;
    }

    /**
     * Absolute URL on this business's own host, e.g. for the customer QR code.
     */
    public function url(string $path = '/'): string
    {
        $appUrl = parse_url(config('app.url'));
        $host = $this->custom_domain ?? $this->subdomain.'.'.config('printing.base_domain');

        if ($this->custom_domain !== null) {
            return 'https://'.$host.'/'.ltrim($path, '/');
        }

        $port = isset($appUrl['port']) ? ':'.$appUrl['port'] : '';

        return ($appUrl['scheme'] ?? 'https').'://'.$host.$port.'/'.ltrim($path, '/');
    }

    /**
     * Contrast ratio of white text on the primary color (1 to 21).
     */
    public function buttonTextContrast(): float
    {
        return self::contrastWithWhite($this->primary_color);
    }

    public function hasReadableButtons(): bool
    {
        return $this->buttonTextContrast() >= self::MIN_BUTTON_CONTRAST;
    }

    /**
     * WCAG contrast ratio between a "#RRGGBB" color and white.
     */
    public static function contrastWithWhite(string $hex): float
    {
        $channels = array_map(function (string $pair): float {
            $value = hexdec($pair) / 255;

            return $value <= 0.03928 ? $value / 12.92 : (($value + 0.055) / 1.055) ** 2.4;
        }, str_split(ltrim($hex, '#'), 2));

        $luminance = 0.2126 * $channels[0] + 0.7152 * $channels[1] + 0.0722 * $channels[2];

        return round(1.05 / ($luminance + 0.05), 2);
    }

    /**
     * Location that receives uploads from the public customer page. Until a
     * business picks per-location links that is its first active location.
     */
    public function locationForCustomerUploads(): ?Location
    {
        return $this->locations()->where('is_active', true)->orderBy('id')->first();
    }

    /**
     * @return HasMany<Location, $this>
     */
    public function locations(): HasMany
    {
        return $this->hasMany(Location::class);
    }

    /**
     * @return HasManyThrough<Printer, Location, $this>
     */
    public function printers(): HasManyThrough
    {
        return $this->hasManyThrough(Printer::class, Location::class);
    }

    /**
     * @return HasManyThrough<PrintJob, Location, $this>
     */
    public function printJobs(): HasManyThrough
    {
        return $this->hasManyThrough(PrintJob::class, Location::class);
    }

    /**
     * @return HasMany<Order, $this>
     */
    public function orders(): HasMany
    {
        return $this->hasMany(Order::class);
    }

    /**
     * @return HasMany<Customer, $this>
     */
    public function customers(): HasMany
    {
        return $this->hasMany(Customer::class);
    }

    /**
     * @return HasMany<User, $this>
     */
    public function users(): HasMany
    {
        return $this->hasMany(User::class);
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
            'price_bw' => 'decimal:2',
            'price_color_half' => 'decimal:2',
            'price_color_full' => 'decimal:2',
            'price_oficio_extra' => 'decimal:2',
            'file_retention_days' => 'integer',
            'disabled_activities' => 'array',
            'telegram_chat_ids' => 'array',
            'opening_hours' => 'array',
            'closed_until' => 'datetime',
        ];
    }
}
