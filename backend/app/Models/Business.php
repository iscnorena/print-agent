<?php

namespace App\Models;

use App\Enums\BusinessPlan;
use App\Enums\CashierMenu;
use App\Enums\ModuleLevel;
use App\Enums\PageClass;
use App\Enums\QrSource;
use App\Rules\Clabe;
use App\Services\Bot\Stickers;
use App\Support\OpeningHours;
use Carbon\CarbonInterface;
use Database\Factories\BusinessFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasManyThrough;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/**
 * A print shop using the platform. Each one gets its own subdomain
 * (gabbana.example.com), optionally a custom domain, and its own look.
 *
 * A shop may be served by another shop's bot (its "host"): customers write to the
 * host's WhatsApp number and pick up at this shop, which sets the price at its
 * counter. On the "Apoyo" plan it also lives inside the host's address.
 */
#[Fillable(['name', 'plan', 'host_business_id', 'address', 'subdomain', 'custom_domain', 'whatsapp_phone_number_id', 'bot_whatsapp', 'bot_name', 'sticker_set', 'human_whatsapp', 'primary_color', 'is_active', 'price_bw', 'price_color_half', 'price_color_full', 'price_oficio_extra', 'watermark_text', 'file_retention_days', 'disabled_activities', 'beta_modules', 'guests_only', 'cashier_menus', 'telegram_chat_ids', 'telegram_link_code', 'opening_hours', 'closed_until', 'offers_translation', 'price_translation', 'offers_logo', 'price_logo', 'transfer_bank', 'transfer_clabe', 'transfer_holder'])]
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

    public const MODULE_TRANSLATION = 'translation';

    public const MODULE_LOGO = 'logo';

    /**
     * Everything the bot does besides printing, each one off, for beta testers, or for everybody.
     */
    public const MODULES = self::ACTIVITIES + [
        self::MODULE_TRANSLATION => 'Traducir al español',
        self::MODULE_LOGO => 'Animar mi logo',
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
            'plan' => ['sometimes', Rule::enum(BusinessPlan::class)],
            'host_business_id' => [
                'nullable', 'integer', Rule::requiredIf(fn (): bool => request()->input('plan') === BusinessPlan::Support->value),
                Rule::exists('businesses', 'id')->whereNull('host_business_id')->whereNotNull('whatsapp_phone_number_id'),
                ...($ignore?->exists ? [Rule::notIn([$ignore->id])] : []),
            ],
            'address' => ['nullable', 'string', 'max:160'],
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
            'bot_name' => ['nullable', 'string', 'max:30'],
            'sticker_set' => ['sometimes', 'nullable', Rule::in(array_keys(Stickers::SETS))],
            'human_whatsapp' => ['nullable', 'string', 'regex:/^\d{10}$/'],
            'watermark_text' => ['nullable', 'string', 'max:40'],
            'file_retention_days' => ['sometimes', 'integer', 'min:1', 'max:365'],
            'disabled_activities' => ['sometimes', 'nullable', 'array'],
            'disabled_activities.*' => [Rule::in(array_keys(self::ACTIVITIES))],
            'guests_only' => ['sometimes', 'boolean'],
            'beta_modules' => ['sometimes', 'nullable', 'array'],
            'beta_modules.*' => [Rule::in(array_keys(self::MODULES))],
            'primary_color' => ['required', 'regex:/^#[0-9A-Fa-f]{6}$/'],
            'is_active' => ['boolean'],
            'offers_translation' => ['sometimes', 'boolean'],
            'price_translation' => ['sometimes', 'numeric', 'min:0.5', 'max:1000'],
            'offers_logo' => ['sometimes', 'boolean'],
            'price_logo' => ['sometimes', 'numeric', 'min:10', 'max:10000'],
            'transfer_bank' => ['nullable', 'required_with:transfer_clabe,transfer_holder', 'string', 'max:40'],
            'transfer_clabe' => ['nullable', 'required_with:transfer_bank,transfer_holder', new Clabe],
            'transfer_holder' => ['nullable', 'required_with:transfer_bank,transfer_clabe', 'string', 'max:80'],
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
        return filled($this->botNumber()) ? 'https://wa.me/52'.$this->botNumber() : null;
    }

    /**
     * The 10 digits customers write to: the host's bot for a shop it serves.
     */
    public function botNumber(): ?string
    {
        return $this->sender()->bot_whatsapp;
    }

    /**
     * Link for a printed QR: counts the scan, then opens the bot's chat. Null when its number is not set.
     * A shop served by another's bot gets its pickup link: the chat opens already choosing it.
     */
    public function qrLink(QrSource $source): ?string
    {
        if ($this->isHosted()) {
            return $this->pickupLink();
        }

        return filled($this->bot_whatsapp) ? $this->url('/q/'.$source->code()) : null;
    }

    /**
     * Link for the shop's own QR: opens the host bot's chat saying the customer picks up here.
     */
    public function pickupLink(): ?string
    {
        return $this->isHosted() && filled($this->botNumber()) ? $this->url('/s/'.$this->subdomain) : null;
    }

    /**
     * The chat's first message from the pickup link. The bot reads the code in it.
     */
    public function pickupMessage(): string
    {
        return "Hola, voy a recoger en {$this->name} (código de papelería: {$this->subdomain})";
    }

    /**
     * The shop a customer's message names with its code: one this bot serves, or its own.
     *
     * @return array{self, string}|null the shop and the rest of the message
     */
    public function pickupInMessage(string $text): ?array
    {
        $pattern = '/(hola[\s,.!]*)?(voy a recoger en .*?)?\(?\s*c(o|ó)digo de papeler(i|í)a:?\s*([a-z0-9-]+)\s*\)?[\s,.!]*/iu';
        if (preg_match($pattern, $text, $match) !== 1) {
            return null;
        }

        $code = strtolower($match[5]);
        $shop = $code === $this->subdomain ? $this : $this->hostedShops()->where('is_active', true)->where('subdomain', $code)->first();

        return $shop === null ? null : [$shop, trim((string) preg_replace($pattern, '', $text, 1))];
    }

    public function planEnum(): BusinessPlan
    {
        return $this->plan ?? BusinessPlan::Package;
    }

    /**
     * Served by another shop's bot: customers write to its number and get no price.
     */
    public function isHosted(): bool
    {
        return $this->host_business_id !== null;
    }

    /**
     * "Apoyo": lives inside its host's address and stays anonymous on what the bot makes.
     */
    public function isSupport(): bool
    {
        return $this->isHosted() && $this->planEnum() === BusinessPlan::Support;
    }

    /**
     * Whether the bot tells this shop's customers a price. The shops it serves set theirs at the counter.
     */
    public function showsPrices(): bool
    {
        return ! $this->isHosted();
    }

    /**
     * The shop whose WhatsApp number talks to this shop's customers.
     */
    public function sender(): self
    {
        return $this->isHosted() && $this->host !== null ? $this->host : $this;
    }

    /**
     * Where customers of this bot can pick up: the shop itself first, then the
     * active shops it serves. WhatsApp lists hold 10.
     *
     * @return Collection<int, self>
     */
    public function pickupChoices(): Collection
    {
        return collect([$this])->concat($this->hostedShops()->where('is_active', true)->orderBy('name')->limit(9)->get());
    }

    /**
     * What the bot promises after making a sheet: the shops it serves give no price in the chat.
     */
    public function previewPromise(): string
    {
        return $this->showsPrices() ? 'cómo queda y cuánto cuesta' : 'cómo queda';
    }

    public function servesOtherShops(): bool
    {
        return $this->hostedShops()->where('is_active', true)->exists();
    }

    /**
     * "Papelería Lupita, Av. Juárez 12": for the customer's pickup message.
     */
    public function pickupPlace(): string
    {
        return filled($this->address) ? "*{$this->name}* ({$this->address})" : "*{$this->name}*";
    }

    /**
     * Whether one of the homework and raffle extras is on here, for everybody or for beta testers. New ones start on.
     */
    public function offers(string $activity): bool
    {
        return ! in_array($activity, $this->disabled_activities ?? [], true);
    }

    /**
     * Who gets one of the bot's extras at this shop.
     */
    public function moduleLevel(string $module): ModuleLevel
    {
        $on = match ($module) {
            self::MODULE_TRANSLATION => (bool) $this->offers_translation,
            self::MODULE_LOGO => (bool) $this->offers_logo,
            default => $this->offers($module),
        };

        return match (true) {
            ! $on => ModuleLevel::Off,
            in_array($module, $this->beta_modules ?? [], true) => ModuleLevel::Beta,
            default => ModuleLevel::On,
        };
    }

    /**
     * Whether an extra is still being tested for this shop's customers. Translations and logos are made
     * and charged by the shop whose bot serves them, so its level counts too.
     */
    public function isTesting(string $module): bool
    {
        return in_array(ModuleLevel::Beta, $this->moduleLevels($module), true);
    }

    /**
     * Whether the bot offers one of its extras to this customer. All of it goes through here:
     * the menu, the greeting and what they ask for in words.
     */
    public function offersTo(string $module, Customer $customer): bool
    {
        return ! in_array(ModuleLevel::Off, $this->moduleLevels($module), true)
            && (! $this->isTesting($module) || $this->isBetaTester($customer));
    }

    /**
     * On this shop's list, or on that of the shop whose bot serves it.
     */
    public function isBetaTester(Customer $customer): bool
    {
        return $customer->phone !== null && BetaTester::query()
            ->whereIn('business_id', [$this->id, $this->sender()->id])
            ->where('phone', $customer->phone)
            ->exists();
    }

    /**
     * @return array<int, ModuleLevel>
     */
    private function moduleLevels(string $module): array
    {
        $shops = in_array($module, [self::MODULE_TRANSLATION, self::MODULE_LOGO], true) ? [$this, $this->sender()] : [$this];

        return array_map(fn (self $shop): ModuleLevel => $shop->moduleLevel($module), $shops);
    }

    /**
     * Whether translations are on here, for everybody or for beta testers. The shop whose bot serves them does the
     * translating and gets the money, so it has to offer them too.
     */
    public function translates(): bool
    {
        return $this->offers_translation && $this->sender()->offers_translation;
    }

    /**
     * Whether the counter shows "Logos": the shop that charges them, also with orders from when it was on.
     */
    public function sellsLogos(): bool
    {
        return ! $this->isHosted() && ($this->offers_logo || LogoOrder::query()->where('provider_id', $this->id)->exists());
    }

    /**
     * Whether customers can pay this business by transfer: its account is filled in.
     */
    public function acceptsTransfers(): bool
    {
        return filled($this->transfer_bank) && filled($this->transfer_clabe) && filled($this->transfer_holder);
    }

    /**
     * How the bot introduces itself: "soy Gabbana Bot, el asistente de Papelería Gabbana".
     */
    public function botIntroduction(): string
    {
        return (filled($this->bot_name) ? "{$this->bot_name}, " : '')."el asistente de {$this->name}";
    }

    /**
     * Second line of the "VISTA PREVIA" watermark on WhatsApp previews.
     */
    public function watermarkText(): string
    {
        if ($this->isSupport()) {
            return 'Papelería';
        }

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

        // "Apoyo" shops live inside their host's address.
        $query = self::query()->where('is_active', true)
            ->where(fn ($query) => $query->whereNull('host_business_id')->orWhere('plan', '!=', BusinessPlan::Support->value));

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
        if ($this->isSupport() && $this->host !== null) {
            return $this->host->url($path);
        }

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
     * @return BelongsTo<Business, $this>
     */
    public function host(): BelongsTo
    {
        return $this->belongsTo(self::class, 'host_business_id');
    }

    /**
     * @return HasMany<Business, $this>
     */
    public function hostedShops(): HasMany
    {
        return $this->hasMany(self::class, 'host_business_id');
    }

    /**
     * Whether a menu is turned on for this shop's cashier accounts. They start with the counter and the cash.
     */
    public function hasCashierMenu(CashierMenu $menu): bool
    {
        return in_array($menu->value, $this->cashier_menus ?? [CashierMenu::Counter->value, CashierMenu::Cash->value], true);
    }

    /**
     * The menus its cashiers see: turned on and offered by the shop, never none.
     *
     * @return array<int, CashierMenu>
     */
    public function cashierMenus(): array
    {
        $menus = array_filter(CashierMenu::cases(), fn (CashierMenu $menu): bool => $this->hasCashierMenu($menu) && $menu->isOfferedBy($this));

        return $menus === [] ? [CashierMenu::Counter] : array_values($menus);
    }

    /**
     * People the counter registered to use the bot.
     *
     * @return HasMany<Guest, $this>
     */
    public function guests(): HasMany
    {
        return $this->hasMany(Guest::class);
    }

    /**
     * Phones that get the extras still being tested.
     *
     * @return HasMany<BetaTester, $this>
     */
    public function betaTesters(): HasMany
    {
        return $this->hasMany(BetaTester::class);
    }

    /**
     * @return HasMany<Cashier, $this>
     */
    public function cashiers(): HasMany
    {
        return $this->hasMany(Cashier::class)->orderBy('name');
    }

    /**
     * @return HasMany<CashShift, $this>
     */
    public function cashShifts(): HasMany
    {
        return $this->hasMany(CashShift::class);
    }

    /**
     * Whether the shop's closing time for today has passed (in its time zone).
     */
    public function pastClosingTime(?CarbonInterface $at = null): bool
    {
        $local = self::local($at ?? now());
        $hours = $this->openingHours()->on($local);

        return $hours === null || $this->isClosedToday($at) || $local->format('H:i') >= $hours[1];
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
            'plan' => BusinessPlan::class,
            'is_active' => 'boolean',
            'price_bw' => 'decimal:2',
            'price_color_half' => 'decimal:2',
            'price_color_full' => 'decimal:2',
            'price_oficio_extra' => 'decimal:2',
            'offers_translation' => 'boolean',
            'offers_logo' => 'boolean',
            'price_logo' => 'decimal:2',
            'price_translation' => 'decimal:2',
            'file_retention_days' => 'integer',
            'disabled_activities' => 'array',
            'beta_modules' => 'array',
            'guests_only' => 'boolean',
            'cashier_menus' => 'array',
            'telegram_chat_ids' => 'array',
            'opening_hours' => 'array',
            'closed_until' => 'datetime',
        ];
    }
}
