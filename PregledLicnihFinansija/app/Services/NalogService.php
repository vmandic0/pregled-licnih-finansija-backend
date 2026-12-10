<?php

namespace App\Services;

use App\Models\DeviznoPocetnoStanje;
use App\Models\GrupnaTransakcija;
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
use App\Models\User;
use Cloudinary\Cloudinary;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Throwable;

class NalogService
{
    public const ROK_DANA = 30;

    /** Aktivne grupe zbog kojih nalog jos ne moze da se obrise. */
    public function aktivneGrupe(Klijent $klijent)
    {
        return GrupnaTransakcija::whereNull('zatvorena_at')
            ->where(fn ($query) => $query
                ->where('kreator_id', $klijent->id)
                ->orWhereHas('udeli', fn ($udeli) => $udeli->where('klijent_id', $klijent->id)->whereNull('napustio_at')))
            ->get()
            ->map(fn (GrupnaTransakcija $grupa) => [
                'id' => $grupa->id,
                'naziv' => $grupa->naziv,
                'vlasnik' => $grupa->kreator_id === $klijent->id,
            ])
            ->values();
    }

    /** Trajno brise naloge kojima je istekao rok za predomisljanje. */
    public function obrisiDospele(): int
    {
        $obrisano = 0;
        $dospeli = User::whereNotNull('zakazano_brisanje_at')
            ->where('zakazano_brisanje_at', '<=', now()->subDays(self::ROK_DANA))
            ->get();

        foreach ($dospeli as $user) {
            try {
                $this->trajnoObrisi($user);
                $obrisano++;
            } catch (Throwable $exception) {
                report($exception);
            }
        }

        return $obrisano;
    }

    public function trajnoObrisi(User $user): void
    {
        $this->obrisiSliku($user);

        DB::transaction(function () use ($user): void {
            $klijent = Klijent::where('user_id', $user->id)->first();

            DB::table('password_reset_tokens')->where('email', $user->email)->delete();
            DB::table('sessions')->where('user_id', $user->id)->delete();
            $user->tokens()->delete();
            $user->notifications()->delete();

            if (!$klijent || !$this->imaZajednickeTragove($klijent)) {
                $user->delete(); // baza kaskadno brise sve ostalo

                return;
            }

            $this->anonimizuj($user, $klijent);
        });
    }

    // Uplate u grupama su deo evidencije i drugih ljudi, pa se nalog tada samo anonimizuje.
    private function imaZajednickeTragove(Klijent $klijent): bool
    {
        // Sopstvene grupe u kojima niko nista nije uplatio mogu da nestanu.
        GrupnaTransakcija::where('kreator_id', $klijent->id)
            ->whereDoesntHave('udeli', fn ($udeli) => $udeli->where('iznosUdela', '>', 0))
            ->delete();

        return GrupnaTransakcija::where('kreator_id', $klijent->id)->exists()
            || UdeoUGrupnojTransakciji::where('klijent_id', $klijent->id)->where('iznosUdela', '>', 0)->exists();
    }

    private function anonimizuj(User $user, Klijent $klijent): void
    {
        foreach ([Transakcija::class, Prenos::class, Menjacnica::class, DeviznoPocetnoStanje::class,
            PonavljajucaTransakcija::class, Subskripcija::class, Kredit::class] as $model) {
            $model::where('klijent_id', $klijent->id)->delete();
        }
        Limit::where('user_id', $user->id)->delete();
        Kategorija::where('user_id', $user->id)->delete();
        GrupnaTransakcijaPoziv::where('pozvani_id', $klijent->id)->orWhere('pozivalac_id', $klijent->id)->delete();

        // Upit mimo modela: ne treba da pokrene pravila za gubitak premium-a.
        Klijent::whereKey($klijent->id)->update([
            'net_worth' => 0,
            'premium_klijent' => false,
            'preferred_currency' => 'RSD',
            'pocetno_stanje_banka' => 0,
            'pocetno_stanje_kes' => 0,
            'pocetno_stanje_stednja' => 0,
        ]);

        $user->forceFill([
            'name' => 'Obrisan korisnik',
            'email' => "obrisan-{$user->id}@obrisan.invalid",
            'password' => Hash::make(Str::random(64)),
            'remember_token' => null,
            'profile_image' => null,
            'timezone' => null,
            'email_verified_at' => null,
            'age_confirmed_at' => null,
            'zakazano_brisanje_at' => null,
            'obrisan_at' => now(),
        ])->save();
    }

    private function obrisiSliku(User $user): void
    {
        if (!$user->profile_image) {
            return;
        }

        try {
            (new Cloudinary(env('CLOUDINARY_URL')))->uploadApi()->destroy('profilne_slike/user_'.$user->id);
        } catch (Throwable $exception) {
            report($exception);
        }
    }
}
