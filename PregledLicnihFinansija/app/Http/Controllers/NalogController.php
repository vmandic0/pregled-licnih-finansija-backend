<?php

namespace App\Http\Controllers;

use App\Models\DeviznoPocetnoStanje;
use App\Models\GrupnaTransakcijaPoziv;
use App\Models\Kategorija;
use App\Models\Klijent;
use App\Models\Kredit;
use App\Models\Limit;
use App\Models\Menjacnica;
use App\Models\PonavljajucaTransakcija;
use App\Models\Prenos;
use App\Models\Subskripcija;
use App\Models\Transakcija;
use App\Models\UdeoUGrupnojTransakciji;
use App\Services\GrupaClanstvoService;
use App\Services\NalogService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

class NalogController extends Controller
{
    public function izmeniProfil(Request $request)
    {
        $user = $request->user();

        if ($user->is_demo) {
            return response()->json(['message' => 'Demo nalog ne može da se menja.'], 403);
        }

        $validated = $request->validate(['name' => 'required|string|max:255']);
        $user->update($validated);

        return response()->json(['message' => 'Ime je sačuvano.']);
    }

    // Svi podaci korisnika u jednom JSON fajlu.
    public function izvoz(Request $request)
    {
        $user = $request->user();
        $klijent = Klijent::where('user_id', $user->id)->first();
        $moje = fn (string $model) => $klijent ? $model::where('klijent_id', $klijent->id)->get() : [];

        $podaci = [
            'izvezeno_at' => now()->toIso8601String(),
            'napomena' => 'Iznosi bez navedene valute su u dinarima (RSD).',
            'nalog' => $user->only(['name', 'email', 'profile_image', 'created_at', 'age_confirmed_at', 'timezone']),
            'klijent' => $klijent,
            'transakcije' => $klijent ? Transakcija::where('klijent_id', $klijent->id)->with('kategorija:id,naziv,tip')->get() : [],
            'prenosi' => $moje(Prenos::class),
            'menjacnice' => $moje(Menjacnica::class),
            'devizna_pocetna_stanja' => $moje(DeviznoPocetnoStanje::class),
            'ponavljajuce_transakcije' => $moje(PonavljajucaTransakcija::class),
            'pretplate' => $moje(Subskripcija::class),
            'krediti' => $moje(Kredit::class),
            'uplate_u_grupe' => $klijent
                ? UdeoUGrupnojTransakciji::where('klijent_id', $klijent->id)->with('grupnaTransakcija:id,naziv')->get()
                : [],
            'limiti' => Limit::where('user_id', $user->id)->get(),
            'moje_kategorije' => Kategorija::where('user_id', $user->id)->get(),
        ];

        return response()->json($podaci, 200, [
            'Content-Disposition' => 'attachment; filename="fintrack-podaci.json"',
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
    }

    public function status(Request $request, NalogService $nalozi)
    {
        $klijent = Klijent::where('user_id', $request->user()->id)->first();

        return response()->json([
            'aktivne_grupe' => $klijent ? $nalozi->aktivneGrupe($klijent) : [],
            'rok_dana' => NalogService::ROK_DANA,
        ]);
    }

    public function zakaziBrisanje(Request $request, NalogService $nalozi, GrupaClanstvoService $clanstvo)
    {
        $user = $request->user();

        if ($user->is_demo || $user->isAdmin()) {
            return response()->json(['message' => 'Demo i administratorski nalog ne mogu da se obrišu.'], 403);
        }

        $request->validate(['lozinka' => 'required|string|current_password:web']);

        $klijent = Klijent::where('user_id', $user->id)->first();

        if ($klijent) {
            // Bez premium-a nema pristupa grupama, pa korisnik ne bi mogao sam da izadje.
            if (!$klijent->isPremium()) {
                $clanstvo->ukloniZbogPremiuma($klijent);
            }

            $grupe = $nalozi->aktivneGrupe($klijent);
            if ($grupe->isNotEmpty()) {
                return response()->json([
                    'message' => 'Prvo izađite iz aktivnih grupa ili ih zatvorite.',
                    'aktivne_grupe' => $grupe,
                ], 422);
            }

            GrupnaTransakcijaPoziv::where('pozvani_id', $klijent->id)
                ->where('status', 'na_cekanju')
                ->update(['status' => 'istekao', 'odgovoreno_at' => now()]);
        }

        $user->forceFill(['zakazano_brisanje_at' => now(), 'remember_token' => null])->save();
        $user->tokens()->delete();
        DB::table('sessions')->where('user_id', $user->id)->delete();

        if ($request->hasSession()) {
            Auth::guard('web')->logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();
        }

        return response()->json([
            'message' => 'Nalog je zakazan za brisanje.',
            'brise_se' => now()->addDays(NalogService::ROK_DANA)->toDateString(),
        ]);
    }

    public function vrati(Request $request)
    {
        $request->user()->forceFill(['zakazano_brisanje_at' => null])->save();

        return response()->json(['message' => 'Nalog je vraćen.']);
    }
}
