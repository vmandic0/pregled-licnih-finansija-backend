<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use App\Models\Kredit;
use App\Models\Transakcija;
use App\Models\GrupnaTransakcija;
use App\Models\UdeoUGrupnojTransakciji;

class Klijent extends Model
{
    protected $table = 'klijenti';

    protected $fillable = [
        'user_id',
        'net_worth',
        'premium_klijent',
        'preferred_currency',
        'pocetno_stanje_banka',
        'pocetno_stanje_kes',
        'raspodela_ponudjena',
    ];

    protected function casts(): array
    {
        return [
            'net_worth' => 'double',
            'premium_klijent' => 'boolean',
            'pocetno_stanje_banka' => 'decimal:2',
            'pocetno_stanje_kes' => 'decimal:2',
            'raspodela_ponudjena' => 'boolean',
        ];
    }

    protected static function booted(): void
    {
        // Gde god da se premium ukine, klijent izlazi iz grupnih transakcija.
        static::updated(function (self $klijent): void {
            if ($klijent->wasChanged('premium_klijent') && !$klijent->premium_klijent) {
                app(\App\Services\GrupaClanstvoService::class)->ukloniZbogPremiuma($klijent);
            }
        });
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    /**
     * Demo accounts see only other demo accounts, and real users never see them.
     */
    public function scopeVisibleTo($query, Klijent $viewer)
    {
        return $query->whereHas('user', fn ($user) => $user->where('is_demo', (bool) $viewer->user->is_demo));
    }

    public function isPremium(): bool
    {
        return $this->premium_klijent === true;
    }
    public function transakcije()
    {
        return $this->hasMany(Transakcija::class);
    }
    public function krediti()
    {
        return $this->hasMany(Kredit::class);
    }
    public function azurirajNetWorth(): void
    {
        $prihodi = Transakcija::where('klijent_id', $this->id)
            ->whereHas('kategorija', fn($q) => $q->where('tip', 'prihod'))
            ->sum('kolicina');

        $troskovi = Transakcija::where('klijent_id', $this->id)
            ->whereHas('kategorija', fn($q) => $q->where('tip', 'trosak'))
            ->sum('kolicina');

        $dugovi = Kredit::where('klijent_id', $this->id)
            ->get()
            ->sum(fn($k) => $k->pozajmljenaCifra * (1 + $k->kamatnaStopa / 100));

        $pocetno = (float) $this->pocetno_stanje_banka + (float) $this->pocetno_stanje_kes;

        $this->net_worth = round($pocetno + $prihodi - $troskovi - $dugovi, 2);
        $this->save();
    }
    /**
     * Stanje po izvoru sredstava: pocetno stanje + prihodi - troskovi - uplaceni udeli u grupama + prenosi (primljeni - poslati).
     * Sve u RSD. Udeli u grupama nisu transakcije, pa ne ulaze u statistiku prihoda i troskova.
     *
     * @return array{banka: float, kes: float, ukupno: float}
     */
    public function stanje(): array
    {
        $stanje = [];

        foreach (['banka', 'kes'] as $izvor) {
            $prihodi = (float) Transakcija::where('klijent_id', $this->id)
                ->where('izvor', $izvor)
                ->whereHas('kategorija', fn ($q) => $q->where('tip', 'prihod'))
                ->sum('kolicina');
            $troskovi = (float) Transakcija::where('klijent_id', $this->id)
                ->where('izvor', $izvor)
                ->whereHas('kategorija', fn ($q) => $q->where('tip', 'trosak'))
                ->sum('kolicina');
            $udeli = (float) UdeoUGrupnojTransakciji::where('klijent_id', $this->id)
                ->where('izvor', $izvor)
                ->sum('iznosUdela');

            $primljeno = (float) Prenos::where('klijent_id', $this->id)->where('u', $izvor)->sum('iznos');
            $poslato = (float) Prenos::where('klijent_id', $this->id)->where('iz', $izvor)->sum('iznos');

            $stanje[$izvor] = round(
                (float) $this->{"pocetno_stanje_{$izvor}"} + $prihodi - $troskovi - $udeli + $primljeno - $poslato,
                2,
            );
        }

        $stanje['ukupno'] = round($stanje['banka'] + $stanje['kes'], 2);

        return $stanje;
    }

    public function getNetWorth(): float
    {
        $this->azurirajNetWorth();
        return $this->net_worth;
    }

    public function grupneTransakcije()
    {
        return $this->hasMany(GrupnaTransakcija::class, 'kreator_id');
    }

    public function udeli()
    {
        return $this->hasMany(UdeoUGrupnojTransakciji::class);
    }
    public function grupneTransakcijeKaoClan()
    {
        return $this->belongsToMany(GrupnaTransakcija::class, 'udeli_u_grupnoj_transakciji', 'klijent_id', 'grupna_transakcija_id');
    }
}
