<?php

namespace App\Models;

use Carbon\CarbonImmutable;
// use Illuminate\Contracts\Auth\MustVerifyEmail;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Sanctum\HasApiTokens;

#[Fillable(['name', 'email', 'password', 'type', 'profile_image', 'age_confirmed_at'])]
#[Hidden(['password', 'remember_token'])]
class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasFactory, Notifiable, HasApiTokens;

    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'age_confirmed_at' => 'datetime',
            'password' => 'hashed',
            'is_demo' => 'boolean',
            'zakazano_brisanje_at' => 'datetime',
            'obrisan_at' => 'datetime',
        ];
    }

    public function timezoneName(): string
    {
        return $this->timezone ?: config('app.default_user_timezone');
    }

    /**
     * Danasnji kalendarski datum korisnika, kao ponoc u zoni aplikacije. Tako se moze porediti
     * sa datumima iz baze; ponoc u zoni korisnika bi bila drugi trenutak.
     */
    public function today(): CarbonImmutable
    {
        return CarbonImmutable::parse(CarbonImmutable::now($this->timezoneName())->toDateString());
    }

    public function isAdmin(): bool
    {
        return $this->type === 'administrator';
    }

    public function isKlijent(): bool
    {
        return $this->type === 'klijent';
    }

    public function klijent()
    {
        return $this->hasOne(Klijent::class);
    }

    public function administrator()
    {
        return $this->hasOne(Administrator::class);
    }
}
