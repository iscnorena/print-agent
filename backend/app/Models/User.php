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

#[Fillable(['name', 'email', 'password'])]
#[Hidden(['password', 'remember_token'])]
class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasFactory, Notifiable;

    public function isSuperadmin(): bool
    {
        return $this->role === UserRole::Superadmin;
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
            'role' => UserRole::class,
        ];
    }
}
