<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * Someone the counter registered to use the bot. Their code only works from their own WhatsApp.
 */
#[Fillable(['business_id', 'name', 'country', 'phone', 'code', 'code_expires_at', 'activated_at'])]
class Guest extends Model
{
    public const COUNTRIES = ['52' => 'México +52', '1' => 'EE. UU. +1'];

    public const CODE_DAYS = 30;

    /** Without those that look or sound alike: O and 0, I, L and 1. */
    private const LETTERS = 'ABCDEFGHJKMNPQRSTUVWXYZ';

    private const DIGITS = '23456789';

    /** Words of a shop's name that say nothing in a code. */
    private const PLAIN_WORDS = ['papeleria', 'papelerias', 'copias', 'ciber', 'la', 'el', 'los', 'las', 'de', 'del', 'y'];

    /**
     * A new code for a shop: "GABBANA-7K4P". The last part always mixes letters and digits.
     *
     * @return array{code: string, code_expires_at: Carbon}
     */
    public static function newCode(Business $business): array
    {
        $words = Str::of($business->name)->ascii()->lower()->replaceMatches('/[^a-z ]/', '')->explode(' ')->filter();
        $word = $words->reject(fn (string $word): bool => in_array($word, self::PLAIN_WORDS, true))->first() ?? 'club';
        $pick = fn (string $from): string => $from[random_int(0, strlen($from) - 1)];
        $mark = str_shuffle($pick(self::LETTERS).$pick(self::DIGITS).$pick(self::LETTERS.self::DIGITS).$pick(self::LETTERS.self::DIGITS));

        return ['code' => strtoupper(substr($word, 0, 10)).'-'.$mark, 'code_expires_at' => now()->addDays(self::CODE_DAYS)];
    }

    /**
     * Whether what they wrote has this code: "gabbana 7k4p", "mi código es GABBANA-7K4P" or just "7K4P".
     */
    public function isCode(string $text): bool
    {
        $upper = Str::of($text)->ascii()->upper()->toString();
        $mark = substr($this->code, -4);

        return preg_match('/\b'.$mark.'\b/', $upper) === 1
            || str_contains((string) preg_replace('/[^A-Z0-9]/', '', $upper), str_replace('-', '', $this->code));
    }

    /**
     * Whether a text is an attempt at a code, right or wrong.
     */
    public static function looksLikeCode(string $text): bool
    {
        return preg_match('/\b(?=[A-Z0-9]*\d)(?=[A-Z0-9]*[A-Z])[A-Z0-9]{4}\b|^[A-Z]{2,10}[ -]?(?=[A-Z0-9]*\d)[A-Z0-9]{4}$/', Str::of($text)->ascii()->upper()->squish()->toString()) === 1;
    }

    /**
     * Country and 10 digits of who writes to the bot: "5217441234567" → ["52", "7441234567"]. Null for other countries.
     *
     * @return array{string, string}|null
     */
    public static function split(string $waId): ?array
    {
        $digits = (string) preg_replace('/\D/', '', $waId);
        if (strlen($digits) === 11 && $digits[0] === '1') {
            return ['1', substr($digits, 1)];
        }
        $phone = Customer::normalizePhone($digits);

        return $phone === null ? null : ['52', $phone];
    }

    /**
     * The guests with this WhatsApp at a bot: of its own shop or of the shops it serves.
     *
     * @return Builder<self>
     */
    public static function writingTo(Business $bot, string $waId): Builder
    {
        [$country, $phone] = self::split($waId) ?? ['', ''];

        return self::query()
            ->where('country', $country)
            ->where('phone', $phone)
            ->whereHas('business', fn ($query) => $query->where('is_active', true)
                ->where(fn ($query) => $query->whereKey($bot->id)->orWhere('host_business_id', $bot->id)))
            ->with('business');
    }

    public function codeExpired(): bool
    {
        return $this->activated_at === null && $this->code_expires_at->isPast();
    }

    public function formattedPhone(): string
    {
        return '+'.$this->country.' '.substr($this->phone, 0, 3).' '.substr($this->phone, 3, 3).' '.substr($this->phone, 6);
    }

    /**
     * @return BelongsTo<Business, $this>
     */
    public function business(): BelongsTo
    {
        return $this->belongsTo(Business::class);
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['code_expires_at' => 'datetime', 'activated_at' => 'datetime'];
    }
}
