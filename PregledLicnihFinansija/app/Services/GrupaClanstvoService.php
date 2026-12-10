<?php

namespace App\Services;

use App\Models\GrupnaTransakcija;
use App\Models\GrupnaTransakcijaPoziv;
use App\Models\Klijent;
use App\Models\UdeoUGrupnojTransakciji;
use Illuminate\Support\Facades\DB;
use Throwable;

class GrupaClanstvoService
{
    public function __construct(private FinanceNotificationService $notifications) {}

    public function jeAktivanClan(int $grupaId, int $klijentId): bool
    {
        return UdeoUGrupnojTransakciji::where('grupna_transakcija_id', $grupaId)
            ->where('klijent_id', $klijentId)
            ->whereNull('napustio_at')
            ->exists();
    }

    // Redovi bez uplate se brisu, a uplate ostaju zabelezene kao potrosene.
    public function napusti(GrupnaTransakcija $grupa, int $klijentId): void
    {
        $udeli = fn () => UdeoUGrupnojTransakciji::where('grupna_transakcija_id', $grupa->id)
            ->where('klijent_id', $klijentId)
            ->whereNull('napustio_at');

        $udeli()->where('iznosUdela', '<=', 0)->delete();
        $udeli()->update(['napustio_at' => now()]);
    }

    public function prenesiVlasnistvo(GrupnaTransakcija $grupa, Klijent $noviVlasnik): void
    {
        $grupa->update(['kreator_id' => $noviVlasnik->id]);

        try {
            $this->notifications->sendUnique(
                $noviVlasnik->user,
                "group-owner:{$grupa->id}:{$noviVlasnik->id}",
                'Postali ste vlasnik grupe',
                "Sada ste vlasnik grupe „{$grupa->naziv}“.",
                ['type' => 'group_owner', 'group_id' => $grupa->id, 'group_name' => $grupa->naziv],
            );
        } catch (Throwable $exception) {
            report($exception);
        }
    }

    public function zatvori(GrupnaTransakcija $grupa): void
    {
        if ($grupa->jeZatvorena()) {
            return;
        }

        $grupa->update(['zatvorena_at' => now()]);
        GrupnaTransakcijaPoziv::where('grupna_transakcija_id', $grupa->id)
            ->where('status', 'na_cekanju')
            ->update(['status' => 'istekao', 'odgovoreno_at' => now()]);
    }

    /**
     * Grupe su premium opcija. Kad klijent izgubi premium, izlazi iz svih aktivnih grupa:
     * svoju grupu predaje najstarijem clanu, a ako je sam u njoj, grupa se zatvara.
     */
    public function ukloniZbogPremiuma(Klijent $klijent): void
    {
        DB::transaction(function () use ($klijent): void {
            GrupnaTransakcijaPoziv::where('pozvani_id', $klijent->id)
                ->where('status', 'na_cekanju')
                ->update(['status' => 'istekao', 'odgovoreno_at' => now()]);

            $grupe = GrupnaTransakcija::whereNull('zatvorena_at')
                ->where(fn ($query) => $query
                    ->where('kreator_id', $klijent->id)
                    ->orWhereHas('udeli', fn ($udeli) => $udeli->where('klijent_id', $klijent->id)->whereNull('napustio_at')))
                ->get();

            foreach ($grupe as $grupa) {
                if ($grupa->kreator_id === $klijent->id) {
                    $naslednik = $this->naslednik($grupa, $klijent->id);

                    if (!$naslednik) {
                        $this->zatvori($grupa);
                        continue;
                    }

                    $this->prenesiVlasnistvo($grupa, $naslednik);
                }

                $this->napusti($grupa, $klijent->id);
            }
        });
    }

    private function naslednik(GrupnaTransakcija $grupa, int $bezKlijenta): ?Klijent
    {
        $udeo = UdeoUGrupnojTransakciji::where('grupna_transakcija_id', $grupa->id)
            ->where('klijent_id', '!=', $bezKlijenta)
            ->whereNull('napustio_at')
            ->whereHas('klijent', fn ($query) => $query->where('premium_klijent', true))
            ->orderBy('id')
            ->first();

        return $udeo?->klijent;
    }
}
