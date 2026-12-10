<?php

namespace App\Http\Controllers;

use App\Models\Klijent;
use App\Models\Menjacnica;
use App\Services\StanjeService;
use Illuminate\Http\Request;

class MenjacnicaController extends Controller
{
    public function index(Request $request)
    {
        return response()->json(
            Menjacnica::where('klijent_id', $this->klijent($request)->id)->orderByDesc('datum')->orderByDesc('id')->get()
        );
    }

    // Unose se oba iznosa, pa vazi stvarni kurs menjacnice.
    public function store(Request $request, StanjeService $stanje)
    {
        $validated = $request->validate([
            'iz_valuta' => ['required', 'string', 'regex:/^[A-Z]{3}$/'],
            'iz_izvor' => 'required|in:banka,kes,stednja',
            'iz_iznos' => 'required|numeric|decimal:0,2|gt:0',
            'u_valuta' => ['required', 'string', 'regex:/^[A-Z]{3}$/', 'different:iz_valuta'],
            'u_izvor' => 'required|in:banka,kes,stednja',
            'u_iznos' => 'required|numeric|decimal:0,2|gt:0',
            'datum' => 'required|date',
            'request_id' => 'sometimes|nullable|string|max:64',
        ]);

        $klijent = $this->klijent($request);

        $podaci = [...$validated, 'klijent_id' => $klijent->id];
        // Ponovljen zahtev sa istim request_id ne pravi duplikat.
        $zamena = empty($validated['request_id'])
            ? Menjacnica::create($podaci)
            : Menjacnica::createOrFirst(['klijent_id' => $klijent->id, 'request_id' => $validated['request_id']], $podaci);

        $upozorenje = null;
        if ($stanje->poValutama($klijent)[$zamena->iz_valuta][$zamena->iz_izvor] < 0) {
            $upozorenje = "Stanje u {$zamena->iz_valuta} je sada negativno. Proverite početno stanje i unose.";
        }

        return response()->json(
            ['message' => 'Zamena je sačuvana.', 'menjacnica' => $zamena, 'upozorenje' => $upozorenje],
            $zamena->wasRecentlyCreated ? 201 : 200,
        );
    }

    public function destroy(Request $request, int $id)
    {
        $zamena = Menjacnica::where('klijent_id', $this->klijent($request)->id)->findOrFail($id);
        $zamena->delete();

        return response()->json(['message' => 'Zamena je obrisana.']);
    }

    private function klijent(Request $request): Klijent
    {
        return Klijent::where('user_id', $request->user()->id)->firstOrFail();
    }
}
