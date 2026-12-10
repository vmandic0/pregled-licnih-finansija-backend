<?php

namespace App\Services;

use App\Models\DeviznoPocetnoStanje;
use App\Models\Klijent;
use App\Models\Menjacnica;
use App\Models\Prenos;
use App\Models\Transakcija;
use App\Models\UdeoUGrupnojTransakciji;
use Illuminate\Support\Facades\DB;

/**
 * Stanje po mestu (banka, kes, stednja) i po valuti:
 * pocetno + prihodi - troskovi - udeli u grupama + prenosi + menjacnica.
 */
class StanjeService
{
    public const MESTA = ['banka', 'kes', 'stednja'];

    /** @return array<string, array<string, float>> valuta => mesto => iznos; RSD uvek postoji */
    public function poValutama(Klijent $klijent): array
    {
        $stanja = [];
        $dodaj = function (string $valuta, string $mesto, float $iznos) use (&$stanja): void {
            $stanja[$valuta] ??= array_fill_keys(self::MESTA, 0.0);
            $stanja[$valuta][$mesto] += $iznos;
        };

        foreach (self::MESTA as $mesto) {
            $dodaj('RSD', $mesto, (float) $klijent->{"pocetno_stanje_{$mesto}"});
        }

        foreach (DeviznoPocetnoStanje::where('klijent_id', $klijent->id)->get() as $red) {
            $dodaj($red->valuta, $red->izvor, (float) $red->iznos);
        }

        $transakcije = Transakcija::query()
            ->join('kategorije', 'kategorije.id', '=', 'transakcije.kategorija_id')
            ->where('transakcije.klijent_id', $klijent->id)
            ->groupBy('transakcije.valuta_original', 'transakcije.izvor', 'kategorije.tip')
            ->get([
                'transakcije.valuta_original',
                'transakcije.izvor',
                'kategorije.tip',
                DB::raw('sum(transakcije.kolicina) as dinari'),
                DB::raw('sum(transakcije.kolicina_original) as original'),
            ]);

        foreach ($transakcije as $red) {
            $iznos = (float) ($red->valuta_original ? $red->original : $red->dinari);
            $dodaj($red->valuta_original ?: 'RSD', $red->izvor, $red->tip === 'prihod' ? $iznos : -$iznos);
        }

        // Udeli u grupama su dinarski i nisu transakcije, pa ne ulaze u statistiku.
        foreach (UdeoUGrupnojTransakciji::where('klijent_id', $klijent->id)->get(['izvor', 'iznosUdela']) as $udeo) {
            $dodaj('RSD', $udeo->izvor, -(float) $udeo->iznosUdela);
        }

        foreach (Prenos::where('klijent_id', $klijent->id)->get() as $prenos) {
            $dodaj($prenos->valuta, $prenos->iz, -(float) $prenos->iznos);
            $dodaj($prenos->valuta, $prenos->u, (float) $prenos->iznos);
        }

        foreach (Menjacnica::where('klijent_id', $klijent->id)->get() as $zamena) {
            $dodaj($zamena->iz_valuta, $zamena->iz_izvor, -(float) $zamena->iz_iznos);
            $dodaj($zamena->u_valuta, $zamena->u_izvor, (float) $zamena->u_iznos);
        }

        return array_map(
            fn (array $mesta): array => array_map(fn (float $iznos): float => round($iznos, 2), $mesta),
            $stanja,
        );
    }
}
