<?php

namespace App\Http\Controllers;

use App\Models\Kategorija;
use App\Models\Klijent;
use App\Models\Limit;
use App\Models\Transakcija;
use App\Models\User;
use App\Services\CurrencyConversionService;
use App\Services\RecurringTransactionService;
use App\Services\SubscriptionTransactionService;
use Illuminate\Http\Request;

class TransakcijaController extends Controller
{
    
    // Use case 3 - Unos transakcije
    
    public function store(Request $request, CurrencyConversionService $currencyConversion)
    {
    $request->validate([
        'kategorija_id' => 'required|exists:kategorije,id',
        'kolicina' => 'required|numeric|decimal:0,2',
        'datum' => 'required|date',
        'izvor' => 'required|in:banka,kes',
        'valuta' => ['sometimes', 'nullable', 'string', 'regex:/^[A-Z]{3}$/'],
        'request_id' => 'sometimes|nullable|string|max:64',
    ]);

    /** @var User $user */
    $user = $request->user();
    $klijent = Klijent::where('user_id', $user->id)->first();

    if (!$klijent) {
        return response()->json([
            'message' => 'Korisnik nije klijent.'
        ], 403);
    }

    $kategorija = Kategorija::whereKey($request->kategorija_id)
        ->where(fn ($query) => $query->whereNull('user_id')->orWhere('user_id', $user->id))
        ->first();

    if (!$kategorija) {
        return response()->json([
            'message' => 'Izabrana kategorija nije dostupna.'
        ], 403);
    }

    if ($request->filled('request_id')) {
        $existing = Transakcija::where('request_id', $request->request_id)
            ->where('klijent_id', $klijent->id)
            ->first();
        if ($existing) {
            return response()->json([
                'message' => 'Transakcija je već dodata.',
                'transakcija' => $existing,
            ], 200);
        }
    }

    // Devizni unos: iznos je u stranoj valuti, a u dinarima se pamti vrednost po danasnjem kursu.
    $devizna = $request->filled('valuta') && $request->valuta !== 'RSD' ? $request->valuta : null;
    try {
        $dinari = $currencyConversion->convert(
            (float) $request->kolicina,
            $devizna ?: ($klijent->preferred_currency ?: 'RSD'),
            'RSD',
        );
    } catch (\RuntimeException $exception) {
        return response()->json(['message' => $exception->getMessage()], 422);
    }

    // createOrFirst: ako paralelni zahtev sa istim request_id prvi upise red, vraca taj red.
    $transakcija = Transakcija::createOrFirst([
        'klijent_id' => $klijent->id,
        'request_id' => $request->request_id,
    ], [
        'kategorija_id' => $request->kategorija_id,
        'kolicina' => $dinari,
        'valuta_original' => $devizna,
        'kolicina_original' => $devizna ? $request->kolicina : null,
        'datum' => $request->datum,
        'valuta' => 'RSD',
        'izvor' => $request->izvor,
    ]);

    if (!$transakcija->wasRecentlyCreated) {
        return response()->json([
            'message' => 'Transakcija je već dodata.',
            'transakcija' => $transakcija,
        ], 200);
    }

    $gejmifikacija = new \App\Http\Controllers\GejmifikacijaController();
    $gejmifikacija->proveriRedovanUnos($klijent->id);

        if ($klijent->isPremium()) {
            $klijent->azurirajNetWorth();
        }   

    $limit = Limit::where('user_id', $user->id)
        ->where('kategorija_id', $request->kategorija_id)
        ->first();

    $upozorenje = null;

    if ($limit) {
        $ukupnoPotrošeno = Transakcija::where('klijent_id', $klijent->id)
            ->where('kategorija_id', $request->kategorija_id)
            ->sum('kolicina');

        $procenat = ($ukupnoPotrošeno / $limit->iznos) * 100;

        if ($procenat >= 100) {
            $upozorenje = 'Prešli ste limit za ovu kategoriju!';
        } elseif ($procenat >= 80) {
            $upozorenje = 'Upozorenje: Potrošili ste ' . round($procenat) . '% od vašeg limita!';
        } else {
            $gejmifikacija = new \App\Http\Controllers\GejmifikacijaController();
            $gejmifikacija->dodajPoene($klijent->id, 5);
        }





    }

    // Negativno stanje je dozvoljeno, korisnik samo dobija upozorenje (npr. zaboravio je podizanje sa bankomata).
    if ($kategorija->tip === 'trosak') {
        $stanjeIzvora = app(\App\Services\StanjeService::class)->poValutama($klijent)[$devizna ?: 'RSD'][$request->izvor];
        if ($stanjeIzvora < 0) {
            $nazivIzvora = $request->izvor === 'kes' ? 'kešu' : 'banci';
            $upozorenjeStanje = "Stanje u {$nazivIzvora} je negativno. Proverite da li ste uneli sve prihode.";
            $upozorenje = $upozorenje ? "{$upozorenje} {$upozorenjeStanje}" : $upozorenjeStanje;
        }
    }

    return response()->json([
        'message' => 'Transakcija uspešno dodata!',
        'transakcija' => $transakcija,
        'upozorenje' => $upozorenje,
    ], 201);

    }

    // Use case 6 - Istorija aktivnosti
    public function index(
        Request $request,
        RecurringTransactionService $recurringTransactions,
        SubscriptionTransactionService $subscriptions,
    ) {
        /** @var User $user */
        $user = $request->user();
        $klijent = Klijent::where('user_id', $user->id)->first();

        if (!$klijent) {
            return response()->json([
                'message' => 'Korisnik nije klijent.'
            ], 403);
        }

        // Pri otvaranju se obradjuju dospele stavke samo prijavljenog klijenta.
        $recurringTransactions->generateDue(klijentId: $klijent->id);
        $subscriptions->generateDue(klijentId: $klijent->id);

        $transakcije = Transakcija::where('klijent_id', $klijent->id)
            ->with('kategorija')
            ->orderBy('datum', 'desc')
            ->get();

        $transakcije->each(function (Transakcija $transakcija): void {
            $transakcija->valuta = 'RSD';
        });

        return response()->json($transakcije);
    }

    // Use case 6 - Filtriranje
    public function filter(Request $request)
    {
        /** @var User $user */
        $user = $request->user();
        $klijent = Klijent::where('user_id', $user->id)->first();

        if (!$klijent) {
            return response()->json([
                'message' => 'Korisnik nije klijent.'
            ], 403);
        }

        $query = Transakcija::where('klijent_id', $klijent->id)->with('kategorija');

        if ($request->has('kategorija_id')) {
            $query->where('kategorija_id', $request->kategorija_id);
        }

        if (in_array($request->input('izvor'), ['banka', 'kes'], true)) {
            $query->where('izvor', $request->input('izvor'));
        }

        if ($request->has('od') && $request->has('do')) {
            $query->whereBetween('datum', [$request->od, $request->do]);
        }

        $transakcije = $query->orderBy('datum', 'desc')->get();
        $transakcije->each(function (Transakcija $transakcija): void {
            $transakcija->valuta = 'RSD';
        });

        return response()->json($transakcije);
    }

    // Stanje banke i kesa
    public function stanje(Request $request, RecurringTransactionService $recurringTransactions, SubscriptionTransactionService $subscriptions)
    {
        $klijent = Klijent::where('user_id', $request->user()->id)->first();

        if (!$klijent) {
            return response()->json(['message' => 'Korisnik nije klijent.'], 403);
        }

        $recurringTransactions->generateDue(klijentId: $klijent->id);
        $subscriptions->generateDue(klijentId: $klijent->id);

        return response()->json([
            ...$klijent->stanje(),
            'pocetno' => [
                'banka' => (float) $klijent->pocetno_stanje_banka,
                'kes' => (float) $klijent->pocetno_stanje_kes,
                'stednja' => (float) $klijent->pocetno_stanje_stednja,
            ],
            'ponudi_raspodelu' => !$klijent->raspodela_ponudjena,
            'valuta' => 'RSD',
        ]);
    }

    public function postaviPocetnoStanje(Request $request, CurrencyConversionService $currencyConversion)
    {
        $validated = $request->validate([
            'banka' => 'required|numeric|decimal:0,2',
            'kes' => 'required|numeric|decimal:0,2',
            'stednja' => 'sometimes|required|numeric|decimal:0,2',
        ]);

        $klijent = Klijent::where('user_id', $request->user()->id)->first();

        if (!$klijent) {
            return response()->json(['message' => 'Korisnik nije klijent.'], 403);
        }

        $valuta = $klijent->preferred_currency ?: 'RSD';
        $klijent->update([
            'pocetno_stanje_banka' => round($currencyConversion->convert((float) $validated['banka'], $valuta, 'RSD'), 2),
            'pocetno_stanje_kes' => round($currencyConversion->convert((float) $validated['kes'], $valuta, 'RSD'), 2),
            'raspodela_ponudjena' => true,
            ...(isset($validated['stednja'])
                ? ['pocetno_stanje_stednja' => round($currencyConversion->convert((float) $validated['stednja'], $valuta, 'RSD'), 2)]
                : []),
        ]);

        if ($klijent->isPremium()) {
            $klijent->azurirajNetWorth();
        }

        return response()->json([...$klijent->stanje(), 'valuta' => 'RSD']);
    }

    // Raspodela postojeceg novca: korisnik kaze koliko je od ukupnog iznosa u kesu.
    // Pocetna stanja se pomeraju za isti iznos u suprotnim smerovima, pa ukupno ostaje isto.
    public function rasporedi(Request $request, CurrencyConversionService $currencyConversion)
    {
        $validated = $request->validate([
            'kes' => 'required|numeric|decimal:0,2|min:0',
        ]);

        $klijent = Klijent::where('user_id', $request->user()->id)->first();

        if (!$klijent) {
            return response()->json(['message' => 'Korisnik nije klijent.'], 403);
        }

        $kes = round($currencyConversion->convert(
            (float) $validated['kes'],
            $klijent->preferred_currency ?: 'RSD',
            'RSD',
        ), 2);
        $razlika = round($kes - $klijent->stanje()['kes'], 2);

        $klijent->update([
            'pocetno_stanje_kes' => round((float) $klijent->pocetno_stanje_kes + $razlika, 2),
            'pocetno_stanje_banka' => round((float) $klijent->pocetno_stanje_banka - $razlika, 2),
            'raspodela_ponudjena' => true,
        ]);

        return response()->json([...$klijent->stanje(), 'valuta' => 'RSD']);
    }

    // Korisnik je zatvorio ponudjeni prozor, ne prikazuje se ponovo automatski.
    public function preskociRaspodelu(Request $request)
    {
        Klijent::where('user_id', $request->user()->id)->update(['raspodela_ponudjena' => true]);

        return response()->json(['message' => 'U redu.']);
    }

    // Izmena transakcije (kategorija, iznos, datum, izvor sredstava)
    public function update(Request $request, $id, CurrencyConversionService $currencyConversion)
    {
        $validated = $request->validate([
            'kategorija_id' => 'sometimes|required|exists:kategorije,id',
            'kolicina' => 'sometimes|required|numeric|decimal:0,2|gt:0',
            'datum' => 'sometimes|required|date',
            'izvor' => 'sometimes|required|in:banka,kes',
        ]);

        /** @var User $user */
        $user = $request->user();
        $klijent = Klijent::where('user_id', $user->id)->first();

        if (!$klijent) {
            return response()->json(['message' => 'Korisnik nije klijent.'], 403);
        }

        $transakcija = Transakcija::where('id', $id)->where('klijent_id', $klijent->id)->first();

        if (!$transakcija) {
            return response()->json(['message' => 'Transakcija nije pronađena.'], 404);
        }

        if (isset($validated['kategorija_id'])) {
            $dostupna = Kategorija::whereKey($validated['kategorija_id'])
                ->where(fn ($query) => $query->whereNull('user_id')->orWhere('user_id', $user->id))
                ->exists();

            if (!$dostupna) {
                return response()->json(['message' => 'Izabrana kategorija nije dostupna.'], 403);
            }
        }

        // Iznos se menja samo ako je poslat, da se neizmenjen iznos ne preracunava po novom kursu.
        if (isset($validated['kolicina']) && $transakcija->valuta_original) {
            // Devizna transakcija zadrzava kurs sa unosa.
            $validated['kolicina_original'] = $validated['kolicina'];
            $validated['kolicina'] = round(
                (float) $transakcija->kolicina * (float) $validated['kolicina'] / (float) $transakcija->kolicina_original,
                2,
            );
        } elseif (isset($validated['kolicina'])) {
            $validated['kolicina'] = round($currencyConversion->convert(
                (float) $validated['kolicina'],
                $klijent->preferred_currency ?: 'RSD',
                'RSD',
            ), 2);
        }

        $transakcija->update($validated);

        if ($klijent->isPremium()) {
            $klijent->azurirajNetWorth();
        }

        $upozorenje = null;
        $transakcija->load('kategorija');
        $stanja = app(\App\Services\StanjeService::class)->poValutama($klijent);
        if ($transakcija->kategorija->tip === 'trosak' && $stanja[$transakcija->valuta_original ?: 'RSD'][$transakcija->izvor] < 0) {
            $naziv = $transakcija->izvor === 'kes' ? 'kešu' : 'banci';
            $upozorenje = "Stanje u {$naziv} je negativno. Proverite da li ste uneli sve prihode.";
        }

        return response()->json([
            'message' => 'Transakcija uspešno izmenjena.',
            'transakcija' => $transakcija,
            'upozorenje' => $upozorenje,
        ]);
    }

    // Brisanje transakcije
    public function destroy(Request $request, $id)
    {
        /** @var User $user */
        $user = $request->user();
        $klijent = Klijent::where('user_id', $user->id)->first();

        $transakcija = Transakcija::where('id', $id)
            ->where('klijent_id', $klijent->id)
            ->first();

        if (!$transakcija) {
            return response()->json([
                'message' => 'Transakcija nije pronađena.'
            ], 404);
        }

        $transakcija->delete();

        if ($klijent->isPremium()) {
            $klijent->azurirajNetWorth();
        }

        return response()->json([
            'message' => 'Transakcija uspešno obrisana.'
        ]);

        
















    }














}