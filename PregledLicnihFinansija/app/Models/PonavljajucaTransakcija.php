<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class PonavljajucaTransakcija extends Model
{
    protected $table = 'ponavljajuce_transakcije';

    protected $fillable = [
        'klijent_id',
        'kategorija_id',
        'kolicina',
        'valuta',
        'ucestalost',
        'interval_vrednost',
        'dan_naplate',
        'sledeci_datum',
        'aktivna',
        'request_id',
        'izvor',
    ];

    protected static function booted(): void
    {
        // Prvobitni dan se pamti pri kreiranju, da kraci mesec ne pomeri sve sledece datume.
        static::creating(function (self $ponavljajuca): void {
            $ponavljajuca->dan_naplate ??= $ponavljajuca->sledeci_datum->day;
        });
    }

    protected function casts(): array
    {
        return [
            'kolicina' => 'double',
            'interval_vrednost' => 'integer',
            'dan_naplate' => 'integer',
            'sledeci_datum' => 'date',
            'aktivna' => 'boolean',
        ];
    }

    public function klijent()
    {
        return $this->belongsTo(Klijent::class);
    }

    public function kategorija()
    {
        return $this->belongsTo(Kategorija::class);
    }
}
