<?php

namespace Database\Seeders;

use App\Models\Kategorija;
use App\Models\Klijent;
use App\Models\Limit;
use App\Models\PonavljajucaTransakcija;
use App\Models\Prenos;
use App\Models\Transakcija;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Seeder;

/**
 * Primer podataka za demo nalog: stanje u banci i kesu, transakcije iz oba izvora,
 * jedan prenos i ponavljajuce transakcije. Idempotentno, jer se seeder pokrece pri svakom startu.
 */
class DemoFinansijeSeeder extends Seeder
{
    public function run(): void
    {
        $demo = User::where('email', 'demo@fintrack.test')->first();
        $klijent = $demo ? Klijent::where('user_id', $demo->id)->first() : null;

        // Posetiocima demo naloga se prozor za raspodelu ne otvara sam.
        $klijent?->update(['raspodela_ponudjena' => true]);

        // Ako demo nalog vec ima podataka, ne dira se ono sto je posetilac uneo.
        if (!$klijent || Transakcija::where('klijent_id', $klijent->id)->exists()) {
            return;
        }

        $kategorije = Kategorija::whereNull('user_id')->pluck('id', 'naziv');
        $today = $demo->today();

        $klijent->update([
            'pocetno_stanje_banka' => 85000,
            'pocetno_stanje_kes' => 12000,
            'pocetno_stanje_stednja' => 60000,
        ]);

        foreach ([['EUR', 'stednja', 500], ['EUR', 'kes', 120]] as [$valuta, $mesto, $iznos]) {
            \App\Models\DeviznoPocetnoStanje::firstOrCreate(
                ['klijent_id' => $klijent->id, 'valuta' => $valuta, 'izvor' => $mesto],
                ['iznos' => $iznos],
            );
        }

        // [dana unazad, kategorija, iznos, izvor]
        $transakcije = [
            [25, 'Plata', 120000, 'banka'],
            [24, 'Kirija', 35000, 'banka'],
            [22, 'Namirnice', 6400, 'banka'],
            [20, 'Reskorani i kafici', 1800, 'kes'],
            [18, 'Gorivo', 5200, 'banka'],
            [16, 'Honorar', 15000, 'kes'],
            [14, 'Namirnice', 3100, 'kes'],
            [12, 'Racuni', 9800, 'banka'],
            [10, 'Izlasci', 2600, 'kes'],
            [8, 'Odeca', 7900, 'banka'],
            [6, 'Namirnice', 4200, 'banka'],
            [4, 'Reskorani i kafici', 950, 'kes'],
            [3, 'Sport', 4000, 'kes'],
            [1, 'Namirnice', 2300, 'kes'],
        ];

        foreach ($transakcije as [$dana, $naziv, $iznos, $izvor]) {
            if (!isset($kategorije[$naziv])) {
                continue;
            }

            Transakcija::create([
                'klijent_id' => $klijent->id,
                'kategorija_id' => $kategorije[$naziv],
                'kolicina' => $iznos,
                'datum' => $today->subDays($dana),
                'valuta' => 'RSD',
                'izvor' => $izvor,
            ]);
        }

        // Podizanje sa bankomata: nije prihod ni trosak.
        Prenos::create([
            'klijent_id' => $klijent->id,
            'iznos' => 10000,
            'iz' => 'banka',
            'u' => 'kes',
            'datum' => $today->subDays(15),
        ]);

        $this->recurring($klijent, $kategorije['Kirija'] ?? null, 35000, 'banka', $today);
        $this->recurring($klijent, $kategorije['Sport'] ?? null, 4000, 'kes', $today);

        if (isset($kategorije['Namirnice'])) {
            Limit::firstOrCreate(
                ['user_id' => $demo->id, 'kategorija_id' => $kategorije['Namirnice']],
                ['iznos' => 30000, 'valuta' => 'RSD'],
            );
        }

        $klijent->azurirajNetWorth();
    }

    private function recurring(Klijent $klijent, ?int $kategorijaId, float $iznos, string $izvor, CarbonImmutable $today): void
    {
        if (!$kategorijaId) {
            return;
        }

        PonavljajucaTransakcija::create([
            'klijent_id' => $klijent->id,
            'kategorija_id' => $kategorijaId,
            'kolicina' => $iznos,
            'valuta' => 'RSD',
            'ucestalost' => 'mesecno',
            'interval_vrednost' => 1,
            'sledeci_datum' => $today->addMonthNoOverflow()->startOfMonth(),
            'aktivna' => true,
            'izvor' => $izvor,
        ]);
    }
}
