<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Premestanje novca izmedju banke i kesa. Nije prihod ni trosak,
 * pa ne ulazi u statistiku, limite i izvestaje, vec samo u stanje po izvoru.
 */
class Prenos extends Model
{
    protected $table = 'prenosi';

    protected $fillable = [
        'klijent_id',
        'iznos',
        'iz',
        'u',
        'datum',
        'request_id',
        'valuta',
    ];

    protected function casts(): array
    {
        return [
            'iznos' => 'decimal:2',
            'datum' => 'date',
        ];
    }

    public function klijent()
    {
        return $this->belongsTo(Klijent::class);
    }
}
