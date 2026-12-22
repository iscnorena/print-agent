<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use App\Enums\UserRole;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Str;

#[Fillable(['name', 'email', 'password'])]
#[Hidden(['password', 'remember_token'])]
class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasFactory, Notifiable;

    /** Every cashier account starts with it, and it only serves to choose another. */
    public const FIRST_PIN = '1234';

    /** Wrong PINs in a row before the account is locked until the counter resets it. */
    public const PIN_TRIES = 10;

    /** Where a cashier's session remembers which PIN opened it. */
    public const PIN_SESSION_KEY = 'cashier_pin';

    public function isSuperadmin(): bool
    {
        return $this->role === UserRole::Superadmin;
    }

    public function isCashier(): bool
    {
        return $this->role === UserRole::Cashier;
    }

    /**
     * Give this cashier account a PIN: the first one, or the one she chose. Unlocks it.
     */
    public function setPin(string $pin, bool $first): void
    {
        $this->password = $pin;
        $this->must_change_pin = $first;
        $this->pin_failures = 0;
        $this->remember_token = Str::random(60);
        $this->save();
    }

    public function pinLocked(): bool
    {
        return $this->isCashier() && $this->pin_failures >= self::PIN_TRIES;
    }

    /**
     * Tells apart a session opened with another PIN, such as from before it was reset.
     */
    public function pinMark(): string
    {
        return hash('sha256', (string) $this->password);
    }

    /**
     * Operators work only their own business; the superadmin may work any. An
     * "Apoyo" shop's operators work at its host's address, on their own counter.
     */
    public function canOperate(Business $business): bool
    {
        return $this->isSuperadmin() || $this->business_id === $business->id || $this->counterAt($business)->isNot($business);
    }

    /**
     * The business whose counter this account sees on a host's address: its own
     * "Apoyo" shop served by that host, or the host itself.
     */
    public function counterAt(Business $host): Business
    {
        $own = $this->business;

        return $own !== null && $own->is_active && $own->isSupport() && $own->host_business_id === $host->id ? $own : $host;
    }

    /**
     * @return BelongsTo<Business, $this>
     */
    public function business(): BelongsTo
    {
        return $this->belongsTo(Business::class);
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'must_change_pin' => 'boolean',
            'role' => UserRole::class,
        ];
    }
}
