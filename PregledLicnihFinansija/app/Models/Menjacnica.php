<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

// Zamena valute po stvarnom kursu. Nije ni prihod ni trosak.
class Menjacnica extends Model
{
    protected $table = 'menjacnice';

    protected $fillable = [
        'klijent_id', 'iz_valuta', 'iz_izvor', 'iz_iznos',
        'u_valuta', 'u_izvor', 'u_iznos', 'datum', 'request_id',
    ];

    protected function casts(): array
    {
        return ['iz_iznos' => 'decimal:2', 'u_iznos' => 'decimal:2', 'datum' => 'date'];
    }
}
