<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use App\Models\Kredit;
use App\Services\CurrencyConversionService;
use App\Services\StanjeService;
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
        'pocetno_stanje_stednja',
        'raspodela_ponudjena',
    ];

    protected function casts(): array
    {
        return [
            'net_worth' => 'double',
            'premium_klijent' => 'boolean',
            'pocetno_stanje_banka' => 'decimal:2',
            'pocetno_stanje_kes' => 'decimal:2',
            'pocetno_stanje_stednja' => 'decimal:2',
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
        return $query->whereHas('user', fn ($user) => $user
            ->where('is_demo', (bool) $viewer->user->is_demo)
            ->whereNull('zakazano_brisanje_at')
            ->whereNull('obrisan_at'));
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
        $stanja = app(StanjeService::class)->poValutama($this);
        $ukupno = array_sum($stanja['RSD']);

        // Devize ulaze po trenutnom kursu; ako kurs nije dostupan, preskacu se da unos ne bi pao.
        foreach ($stanja as $valuta => $mesta) {
            if ($valuta === 'RSD') {
                continue;
            }
            try {
                $ukupno += app(CurrencyConversionService::class)->convert(array_sum($mesta), $valuta, 'RSD');
            } catch (\Throwable $exception) {
                report($exception);
            }
        }

        $dugovi = Kredit::where('klijent_id', $this->id)
            ->get()
            ->sum(fn($k) => $k->pozajmljenaCifra * (1 + $k->kamatnaStopa / 100));

        $this->net_worth = round($ukupno - $dugovi, 2);
        $this->save();
    }

    /**
     * Dinarsko stanje po mestu. Devize se vode odvojeno (StanjeService).
     *
     * @return array{banka: float, kes: float, stednja: float, ukupno: float}
     */
    public function stanje(): array
    {
        $stanje = app(StanjeService::class)->poValutama($this)['RSD'];
        $stanje['ukupno'] = round(array_sum($stanje), 2);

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
