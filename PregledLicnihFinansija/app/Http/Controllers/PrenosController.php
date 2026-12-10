<?php

namespace App\Http\Controllers;

use App\Models\Klijent;
use App\Models\Prenos;
use App\Services\CurrencyConversionService;
use Illuminate\Http\Request;

class PrenosController extends Controller
{
    public function index(Request $request)
    {
        $klijent = $this->klijent($request);

        return response()->json(
            Prenos::where('klijent_id', $klijent->id)->orderByDesc('datum')->orderByDesc('id')->get()
        );
    }

    public function store(Request $request, CurrencyConversionService $currencyConversion)
    {
        $validated = $request->validate([
            'iz' => 'required|in:banka,kes,stednja',
            'u' => 'required|in:banka,kes,stednja|different:iz',
            'valuta' => ['sometimes', 'nullable', 'string', 'regex:/^[A-Z]{3}$/'],
            'iznos' => 'required|numeric|decimal:0,2|gt:0',
            'datum' => 'required|date',
            'request_id' => 'sometimes|nullable|string|max:64',
        ]);

        $klijent = $this->klijent($request);

        if (!empty($validated['request_id'])) {
            $existing = Prenos::where('klijent_id', $klijent->id)
                ->where('request_id', $validated['request_id'])
                ->first();
            if ($existing) {
                return response()->json(['message' => 'Prenos je već dodat.', 'prenos' => $existing], 200);
            }
        }

        // Devizni iznos se cuva kakav jeste; dinarski se unosi u preferiranoj valuti.
        $valuta = $validated['valuta'] ?? 'RSD';
        $iznos = $valuta === 'RSD'
            ? $currencyConversion->convert((float) $validated['iznos'], $klijent->preferred_currency ?: 'RSD', 'RSD')
            : (float) $validated['iznos'];

        $prenos = Prenos::createOrFirst([
            'klijent_id' => $klijent->id,
            'request_id' => $validated['request_id'] ?? null,
        ], [
            'iznos' => round($iznos, 2),
            'valuta' => $valuta,
            'iz' => $validated['iz'],
            'u' => $validated['u'],
            'datum' => $validated['datum'],
        ]);

        // Negativno stanje je dozvoljeno, korisnik samo dobija upozorenje.
        $upozorenje = null;
        if (app(\App\Services\StanjeService::class)->poValutama($klijent)[$valuta][$validated['iz']] < 0) {
            $naziv = ['banka' => 'banci', 'kes' => 'kešu', 'stednja' => 'štednji'][$validated['iz']];
            $upozorenje = "Stanje u {$naziv} je negativno. Proverite da li ste uneli sve prihode.";
        }

        return response()->json([
            'message' => 'Prenos uspešno dodat!',
            'prenos' => $prenos,
            'upozorenje' => $upozorenje,
        ], $prenos->wasRecentlyCreated ? 201 : 200);
    }

    public function destroy(Request $request, int $id)
    {
        $klijent = $this->klijent($request);
        $prenos = Prenos::where('klijent_id', $klijent->id)->find($id);

        if (!$prenos) {
            return response()->json(['message' => 'Prenos nije pronađen.'], 404);
        }

        $prenos->delete();

        return response()->json(['message' => 'Prenos je obrisan.']);
    }

    private function klijent(Request $request): Klijent
    {
        return Klijent::where('user_id', $request->user()->id)->firstOrFail();
    }
}
