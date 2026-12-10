<?php

namespace App\Services;

use App\Models\PonavljajucaTransakcija;
use App\Models\Transakcija;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Throwable;

class RecurringTransactionService
{
    public function reservedAmount(int $klijentId, CarbonImmutable $from, CarbonImmutable $through, ?string $izvor = null): float
    {
        $total = 0.0;

        PonavljajucaTransakcija::where('klijent_id', $klijentId)
            ->where('aktivna', true)
            ->when($izvor, fn ($query) => $query->where('izvor', $izvor))
            ->whereHas('kategorija', fn ($query) => $query->where('tip', 'trosak'))
            ->each(function (PonavljajucaTransakcija $ponavljajuca) use ($from, $through, &$total): void {
                $nextDate = CarbonImmutable::parse($ponavljajuca->sledeci_datum);

                while ($nextDate->lessThan($from)) {
                    $nextDate = $this->nextDate($nextDate, $ponavljajuca);
                }

                while ($nextDate->lessThanOrEqualTo($through)) {
                    $total += round((float) $ponavljajuca->kolicina, 2);
                    $nextDate = $this->nextDate($nextDate, $ponavljajuca);
                }
            });

        return round($total, 2);
    }

    public function generateDue(?CarbonImmutable $today = null, ?int $klijentId = null): int
    {
        $created = 0;
        // Siri izbor kandidata: UTC+14 je najraniji novi dan na svetu. Tacna provera je po klijentu.
        $latest = $today ?? CarbonImmutable::now('Pacific/Kiritimati');

        $dueIds = PonavljajucaTransakcija::where('aktivna', true)
            ->whereDoesntHave('klijent.user', fn ($user) => $user->whereNotNull('zakazano_brisanje_at'))
            ->whereDate('sledeci_datum', '<=', $latest->toDateString())
            ->when($klijentId !== null, fn ($query) => $query->where('klijent_id', $klijentId))
            ->pluck('id');

        foreach ($dueIds as $id) {
            try {
                $created += DB::transaction(fn (): int => $this->chargeDue($id, $today));
            } catch (Throwable $exception) {
                report($exception);
            }
        }

        return $created;
    }

    private function chargeDue(int $id, ?CarbonImmutable $today): int
    {
        // Zakljucava red i ponovo ga cita: paralelni zahtev ceka i zatim vidi novi datum.
        $ponavljajuca = PonavljajucaTransakcija::whereKey($id)->lockForUpdate()->first();

        if (!$ponavljajuca || !$ponavljajuca->aktivna) {
            return 0;
        }

        $today ??= $ponavljajuca->klijent->user->today();
        $created = 0;
        $date = CarbonImmutable::parse($ponavljajuca->sledeci_datum);

        while ($date->lessThanOrEqualTo($today)) {
            $alreadyCharged = Transakcija::where('ponavljajuca_transakcija_id', $ponavljajuca->id)
                ->whereDate('datum_dospeca', $date)
                ->exists();

            if (!$alreadyCharged) {
                Transakcija::create([
                    'klijent_id' => $ponavljajuca->klijent_id,
                    'kategorija_id' => $ponavljajuca->kategorija_id,
                    'kolicina' => round((float) $ponavljajuca->kolicina, 2),
                    'datum' => $date,
                    'valuta' => 'RSD',
                    'ponavljajuca_transakcija_id' => $ponavljajuca->id,
                    'datum_dospeca' => $date,
                    'izvor' => $ponavljajuca->izvor ?? 'banka',
                ]);
                $created++;
            }

            $date = $this->nextDate($date, $ponavljajuca);
        }

        $ponavljajuca->update(['sledeci_datum' => $date]);

        return $created;
    }

    private function nextDate(CarbonImmutable $date, PonavljajucaTransakcija $ponavljajuca): CarbonImmutable
    {
        $interval = max(1, (int) $ponavljajuca->interval_vrednost);

        if ($ponavljajuca->ucestalost === 'nedeljno') {
            return $date->addWeeks($interval);
        }

        $next = match ($ponavljajuca->ucestalost) {
            'mesecno' => $date->addMonthsNoOverflow($interval),
            'godisnje' => $date->addYearsNoOverflow($interval),
        };

        // U kracim mesecima uzima poslednji dan, a zatim se vraca na dan naplate.
        return $next->day(min((int) $ponavljajuca->dan_naplate, $next->daysInMonth));
    }
}
