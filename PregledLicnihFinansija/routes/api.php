<?php

use App\Http\Controllers\GejmifikacijaController;
use App\Http\Controllers\SubskripcijaController;
use App\Http\Controllers\AuthController;
use App\Http\Controllers\KategorijaController;
use App\Http\Controllers\TransakcijaController;
use App\Http\Controllers\PrenosController;
use App\Http\Controllers\NalogController;
use App\Http\Middleware\BlokirajNalogZaBrisanje;
use App\Http\Controllers\DevizeController;
use App\Http\Controllers\MenjacnicaController;
use App\Http\Controllers\LozinkaController;
use App\Http\Controllers\LimitController;
use App\Http\Controllers\KreditController;
use App\Http\Controllers\KlijentController;
use App\Http\Controllers\KonverzijaController;
use App\Http\Controllers\IzvestajController;
use App\Http\Controllers\GrupnaTransakcijaController;
use App\Http\Controllers\ProfilnaSlikaController;
use App\Http\Controllers\AdminController;
use Illuminate\Http\Request;
use App\Services\FinanceNotificationService;
use App\Services\CurrencyConversionService;
use Illuminate\Support\Facades\Route;
use App\Http\Middleware\IsAdmin;
use App\Http\Middleware\SyncUserTimezone;


use App\Http\Middleware\IsPremium;
use App\Models\PonavljajucaTransakcija;
use App\Models\Klijent;
use Illuminate\Validation\Rule;

// Poziva ga spoljasnji cron jednom dnevno (Render nema scheduler na besplatnom planu).
Route::post('/odrzavanje/obrisi-naloge', function (Request $request, App\Services\NalogService $nalozi) {
    $tajna = (string) config('services.cron.secret');
    abort_if($tajna === '' || !hash_equals($tajna, (string) $request->header('X-Cron-Secret')), 404);

    return response()->json(['obrisano' => $nalozi->obrisiDospele()]);
})->middleware('throttle:password-reset');

Route::post('/register', [AuthController::class, 'register'])->middleware('throttle:register');
Route::post('/login', [AuthController::class, 'login'])->middleware('throttle:login');
Route::get('/csrf-token', function (Request $request) {
    return response()->json(['token' => $request->session()->token()]);
});

//Zaboravljena lozinka
Route::post('/zaboravljena-lozinka', [AuthController::class, 'zaboravljenaLozinka'])->middleware('throttle:password-reset');
Route::post('/reset-lozinka', [AuthController::class, 'resetujLozinku'])->middleware('throttle:password-reset');


Route::middleware(['auth:sanctum', 'throttle:authenticated-api', SyncUserTimezone::class, BlokirajNalogZaBrisanje::class])->group(function () {
    Route::post('/logout', [AuthController::class, 'logout'])->name('logout');
    Route::get('/user', function (Request $request) {
        return $request->user()->load('klijent');
    });

    // Kategorije
    Route::get('/kategorije', [KategorijaController::class, 'index']);
    Route::get('/kategorije/{id}', [KategorijaController::class, 'show']);
    Route::post('/kategorije', [KategorijaController::class, 'store']);
    Route::delete('/kategorije/{id}', [KategorijaController::class, 'destroy']);
    
    Route::middleware(IsAdmin::class)->group(function () {
        Route::put('/kategorije/{id}', [KategorijaController::class, 'update']);

        Route::get('/admin/korisnici', [AdminController::class, 'korisnici']);
        Route::put('/admin/korisnici/{id}/uloga', [AdminController::class, 'promeniUlogu']);
        Route::get('/admin/analitika', [AdminController::class, 'analitika']);
        Route::put('/admin/korisnici/{id}/premium', [AdminController::class, 'promeniPremium']);
    });

    // Transakcije
    Route::get('/transakcije', [TransakcijaController::class, 'index']);
    Route::post('/transakcije', [TransakcijaController::class, 'store']);
    Route::get('/transakcije/filter', [TransakcijaController::class, 'filter']);
    Route::get('/stanje', [TransakcijaController::class, 'stanje']);
    Route::get('/prenosi', [PrenosController::class, 'index']);
    Route::post('/prenosi', [PrenosController::class, 'store']);
    Route::delete('/prenosi/{id}', [PrenosController::class, 'destroy']);
    Route::get('/devize', [DevizeController::class, 'index']);
    Route::put('/devize/pocetno', [DevizeController::class, 'postaviPocetno']);
    Route::get('/menjacnice', [MenjacnicaController::class, 'index']);
    Route::post('/menjacnice', [MenjacnicaController::class, 'store']);
    Route::delete('/menjacnice/{id}', [MenjacnicaController::class, 'destroy']);
    Route::put('/stanje/pocetno', [TransakcijaController::class, 'postaviPocetnoStanje']);
    Route::put('/stanje/raspodela', [TransakcijaController::class, 'rasporedi']);
    Route::post('/stanje/raspodela/preskoci', [TransakcijaController::class, 'preskociRaspodelu']);
    Route::put('/transakcije/{id}', [TransakcijaController::class, 'update']);
    Route::delete('/transakcije/{id}', [TransakcijaController::class, 'destroy']);

    Route::get('/subskripcije/popularne', [SubskripcijaController::class, 'popularne']);
    Route::get('/subskripcije', [SubskripcijaController::class, 'index']);
    Route::post('/subskripcije', [SubskripcijaController::class, 'store']);
    Route::put('/subskripcije/{id}', [SubskripcijaController::class, 'update']);
    Route::delete('/subskripcije/{id}', [SubskripcijaController::class, 'destroy']);

    Route::get('/ponavljajuce-transakcije', function (Request $request) {
        $klijent = Klijent::where('user_id', $request->user()->id)->first();

        if (!$klijent) {
            return response()->json(['message' => 'Korisnik nije klijent.'], 403);
        }

        return response()->json(
            PonavljajucaTransakcija::where('klijent_id', $klijent->id)
                ->with('kategorija')
                ->orderBy('aktivna', 'desc')
                ->orderBy('sledeci_datum')
                ->get()
        );
    });

    Route::get('/obavestenja', function (Request $request, FinanceNotificationService $notificationService) {
        $klijent = Klijent::where('user_id', $request->user()->id)->first();

        if (!$klijent) {
            return response()->json(['message' => 'Korisnik nije klijent.'], 403);
        }

        $notificationService->createPending($klijent);

        return response()->json($request->user()->notifications()->latest()->get());
    });

    Route::post('/obavestenja/{id}/procitano', function (Request $request, string $id) {
        $notification = $request->user()->notifications()->whereKey($id)->first();

        if (!$notification) {
            return response()->json(['message' => 'Obaveštenje nije pronađeno.'], 404);
        }

        $notification->markAsRead();

        return response()->json(['message' => 'Obaveštenje je označeno kao pročitano.']);
    });

    // Pozivi su dostupni svakom prijavljenom klijentu; kontroler ograničava
    // rezultate i odgovor na pozive koji pripadaju trenutnom korisniku.
    Route::get('/grupni-pozivi', [GrupnaTransakcijaController::class, 'pozivi']);
    Route::post('/grupni-pozivi/{id}/{odgovor}', [GrupnaTransakcijaController::class, 'odgovorNaPoziv']);

    Route::post('/ponavljajuce-transakcije', function (Request $request, CurrencyConversionService $currencyConversion) {
        $validated = $request->validate([
            'kategorija_id' => ['required', 'exists:kategorije,id'],
            'kolicina' => ['required', 'numeric', 'decimal:0,2', 'gt:0'],
            'ucestalost' => ['required', Rule::in(['nedeljno', 'mesecno', 'godisnje'])],
            'interval_vrednost' => ['required', 'integer', 'min:1', 'max:365'],
            'sledeci_datum' => ['required', 'date'],
            'izvor' => ['required', Rule::in(['banka', 'kes'])],
            'request_id' => ['sometimes', 'nullable', 'string', 'max:64'],
        ]);
        $klijent = Klijent::where('user_id', $request->user()->id)->first();

        if (!$klijent) {
            return response()->json(['message' => 'Korisnik nije klijent.'], 403);
        }

        $kategorija = App\Models\Kategorija::whereKey($validated['kategorija_id'])
            ->where(fn ($query) => $query->whereNull('user_id')->orWhere('user_id', $request->user()->id))
            ->first();

        if (!$kategorija) {
            return response()->json(['message' => 'Izabrana kategorija nije dostupna.'], 403);
        }

        if (!empty($validated['request_id'])) {
            $existing = PonavljajucaTransakcija::where('klijent_id', $klijent->id)
                ->where('request_id', $validated['request_id'])
                ->first();
            if ($existing) {
                return response()->json($existing->load('kategorija'), 200);
            }
        }

        $ponavljajuca = PonavljajucaTransakcija::createOrFirst([
            'klijent_id' => $klijent->id,
            'request_id' => $validated['request_id'] ?? null,
        ], [
            'kategorija_id' => $validated['kategorija_id'],
            'kolicina' => $currencyConversion->convert(
                (float) $validated['kolicina'],
                $klijent->preferred_currency ?: 'RSD',
                'RSD',
            ),
            'valuta' => 'RSD',
            'ucestalost' => $validated['ucestalost'],
            'interval_vrednost' => $validated['interval_vrednost'],
            'sledeci_datum' => $validated['sledeci_datum'],
            'izvor' => $validated['izvor'],
        ]);

        return response()->json(
            $ponavljajuca->load('kategorija'),
            $ponavljajuca->wasRecentlyCreated ? 201 : 200,
        );
    });

    Route::delete('/ponavljajuce-transakcije/{id}', function (Request $request, int $id) {
        $klijent = Klijent::where('user_id', $request->user()->id)->first();
        $ponavljajuca = PonavljajucaTransakcija::where('id', $id)
            ->where('klijent_id', $klijent?->id)
            ->first();

        if (!$ponavljajuca) {
            return response()->json(['message' => 'Ponavljajuća transakcija nije pronađena.'], 404);
        }

        $ponavljajuca->delete();

        return response()->json(['message' => 'Ponavljajuća transakcija je obrisana.']);
    });

    Route::apiResource('limiti', LimitController::class)->except(['create', 'edit']);

    // samo premium korisnici
    Route::middleware(IsPremium::class)->group(function () {
        Route::get('/krediti', [KreditController::class, 'index']);
        Route::post('/krediti', [KreditController::class, 'store']);
        Route::patch('/krediti/{id}', [KreditController::class, 'update']);
        Route::delete('/krediti/{id}', [KreditController::class, 'destroy']);
        Route::get('/net-worth', [KlijentController::class, 'netWorth']);
        Route::get('/izvestaj/mesecni', [IzvestajController::class, 'mesecni']);
        Route::get('/izvestaj/godisnji', [IzvestajController::class, 'godisnji']);
        Route::get('/izvestaj/mesecni/pdf', [IzvestajController::class, 'mesecniPDF']);
        Route::get('/izvestaj/mesecni/csv', [IzvestajController::class, 'mesecniCSV']);
        Route::get('/izvestaj/godisnji/pdf', [IzvestajController::class, 'godisnjiPDF']);
        Route::get('/izvestaj/godisnji/csv', [IzvestajController::class, 'godisnjiCSV']);
        Route::get('/grupe', [GrupnaTransakcijaController::class, 'index']);
        Route::post('/grupe', [GrupnaTransakcijaController::class, 'store']);
        Route::get('/grupe/dostupni-korisnici', [GrupnaTransakcijaController::class, 'dostupniKorisnici']);
        Route::get('/grupe/{id}', [GrupnaTransakcijaController::class, 'show']);
        Route::post('/grupe/{id}/uplati', [GrupnaTransakcijaController::class, 'uplatiUdeo']);
        Route::post('/grupe/{id}/dodaj-clana', [GrupnaTransakcijaController::class, 'dodajClana']);
        Route::delete('/grupe/{id}', [GrupnaTransakcijaController::class, 'destroy']);
        Route::post('/grupe/{id}/napusti', [GrupnaTransakcijaController::class, 'napusti']);
        Route::post('/grupe/{id}/vlasnik', [GrupnaTransakcijaController::class, 'prenesiVlasnistvo']);
    });

    Route::get('/profil', [KlijentController::class, 'profil']);
    Route::get('/rezervisana-sredstva', [KlijentController::class, 'reservedFunds']);

    // Profil i brisanje naloga
    Route::put('/profil', [NalogController::class, 'izmeniProfil']);
    Route::get('/profil/izvoz', [NalogController::class, 'izvoz']);
    Route::get('/nalog/brisanje', [NalogController::class, 'status']);
    Route::post('/nalog/obrisi', [NalogController::class, 'zakaziBrisanje'])->middleware('throttle:password-change');
    Route::post('/nalog/vrati', [NalogController::class, 'vrati']);

    // Promena lozinke
    Route::middleware('throttle:password-change')->group(function () {
        Route::post('/lozinka/link', [LozinkaController::class, 'link']);
        Route::post('/lozinka/promeni', [LozinkaController::class, 'promeni']);
    });

    // Konverzija valuta
    Route::get('/valute', [KonverzijaController::class, 'valute']);
    Route::post('/konvertuj', [KonverzijaController::class, 'konvertuj']);
    Route::post('/promeni-valutu', [KonverzijaController::class, 'promeniValutu']);

    // Profilna slika
    Route::post('/profilna-slika', [ProfilnaSlikaController::class, 'upload']);
    Route::get('/profilna-slika', [ProfilnaSlikaController::class, 'show']);
    Route::delete('/profilna-slika', [ProfilnaSlikaController::class, 'destroy']);

    // Gejmifikacija
    Route::get('/gejmifikacija/status', [GejmifikacijaController::class, 'status']);
    Route::get('/gejmifikacija/mesecni-cilj', [GejmifikacijaController::class, 'mesecniCilj']);

});
