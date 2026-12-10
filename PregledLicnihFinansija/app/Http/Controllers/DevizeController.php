<?php

namespace App\Http\Controllers;

use App\Models\DeviznoPocetnoStanje;
use App\Models\Klijent;
use App\Services\CurrencyConversionService;
use App\Services\StanjeService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Throwable;

class DevizeController extends Controller
{
    public function index(Request $request, StanjeService $stanje, CurrencyConversionService $conversion)
    {
        $klijent = $this->klijent($request);
        $pocetna = DeviznoPocetnoStanje::where('klijent_id', $klijent->id)->get()->groupBy('valuta');

        $devize = collect($stanje->poValutama($klijent))
            ->except('RSD')
            ->sortKeys()
            ->map(function (array $mesta, string $valuta) use ($pocetna, $conversion): array {
                $ukupno = round(array_sum($mesta), 2);

                // Dinarska vrednost je samo informativna; bez kursa se ne prikazuje.
                try {
                    $uDinarima = $conversion->convert($ukupno, $valuta, 'RSD');
                } catch (Throwable $exception) {
                    report($exception);
                    $uDinarima = null;
                }

                return [
                    'valuta' => $valuta,
                    ...$mesta,
                    'ukupno' => $ukupno,
                    'u_dinarima' => $uDinarima,
                    'pocetno' => array_map(
                        fn (string $mesto) => (float) ($pocetna->get($valuta)?->firstWhere('izvor', $mesto)?->iznos ?? 0),
                        array_combine(StanjeService::MESTA, StanjeService::MESTA),
                    ),
                ];
            })
            ->values();

        return response()->json($devize);
    }

    public function postaviPocetno(Request $request)
    {
        $validated = $request->validate([
            'valuta' => ['required', 'string', 'regex:/^[A-Z]{3}$/', 'not_in:RSD'],
            'banka' => 'required|numeric|decimal:0,2',
            'kes' => 'required|numeric|decimal:0,2',
            'stednja' => 'required|numeric|decimal:0,2',
        ]);

        $klijent = $this->klijent($request);

        DB::transaction(function () use ($klijent, $validated): void {
            foreach (StanjeService::MESTA as $mesto) {
                DeviznoPocetnoStanje::updateOrCreate(
                    ['klijent_id' => $klijent->id, 'valuta' => $validated['valuta'], 'izvor' => $mesto],
                    ['iznos' => $validated[$mesto]],
                );
            }
        });

        return response()->json(['message' => 'Početno stanje je sačuvano.']);
    }

    private function klijent(Request $request): Klijent
    {
        return Klijent::where('user_id', $request->user()->id)->firstOrFail();
    }
}
