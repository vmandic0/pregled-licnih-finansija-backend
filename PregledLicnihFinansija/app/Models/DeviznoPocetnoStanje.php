<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class DeviznoPocetnoStanje extends Model
{
    protected $table = 'devizna_pocetna_stanja';

    protected $fillable = ['klijent_id', 'valuta', 'izvor', 'iznos'];

    protected function casts(): array
    {
        return ['iznos' => 'decimal:2'];
    }
}
