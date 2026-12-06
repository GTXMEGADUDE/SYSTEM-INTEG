<?php

namespace App\Models;

use App\Support\EmailNotifications;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;

// An AniBayan account: a buyer (role Consumer), an organization's representative, or an administrator.
class User extends Authenticatable
{
    use Notifiable;

    protected $guarded = [];

    protected $hidden = ['password', 'remember_token'];

    protected function casts(): array
    {
        return [
            'password' => 'hashed',
            'joined_on' => 'date:Y-m-d',
            'last_active_on' => 'date:Y-m-d',
            'privacy' => 'array',
            'preferences' => 'array',
            'roles' => 'array',
            'email_verified_at' => 'datetime',
            'email_otp_expires_at' => 'datetime',
            'banner_x' => 'float',
            'banner_y' => 'float',
        ];
    }

    public function sendPasswordResetNotification($token)
    {
        $query = http_build_query([
            'reset' => 1,
            'token' => $token,
            'email' => $this->getEmailForPasswordReset(),
        ]);
        $url = url('/anibayan/login.html?'.$query.'#reset');

        EmailNotifications::sendPasswordResetLink($this->getEmailForPasswordReset(), $url);
    }

    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }

    // Saved delivery addresses, the default first.
    public function addresses(): HasMany
    {
        return $this->hasMany(Address::class)->orderByDesc('is_default')->orderBy('id');
    }

    public function isBuyer(): bool
    {
        return $this->role === 'Consumer' || in_array('buyer', $this->roles ?? [], true);
    }

    public function isRepresentative(): bool
    {
        return $this->role === 'Representative' || ($this->organization_id !== null && in_array('seller', $this->roles ?? [], true));
    }

    public function isAdmin(): bool
    {
        return $this->role === 'Administrator';
    }

    // What a buyer's profile shows to others; every option is on until the buyer turns it off.
    public function privacySettings(): array
    {
        return array_merge(['profile' => true, 'reviews' => true, 'city' => true, 'growers' => true], $this->privacy ?? []);
    }

    public function identityVerification(): HasOne
    {
        return $this->hasOne(IdentityVerification::class);
    }

    public function fullName(): string
    {
        return trim(implode(' ', array_filter([
            $this->first_name,
            $this->middle_initial ? rtrim($this->middle_initial, '.').'.' : null,
            $this->last_name,
        ])));
    }
}
