<?php

namespace App\Services;

use App\Models\Subskripcija;
use App\Models\Transakcija;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Throwable;

class SubscriptionTransactionService
{
    public function __construct(private CurrencyConversionService $currencyConversion)
    {
    }

    public function reservedAmount(
        int $klijentId,
        string $currency,
        CarbonImmutable $from,
        CarbonImmutable $through,
        ?string $izvor = null,
    ): float {
        $total = 0.0;

        Subskripcija::where('klijent_id', $klijentId)
            ->where('aktivna', true)
            ->when($izvor, fn ($query) => $query->where('izvor', $izvor))
            ->whereHas('kategorija', fn ($query) => $query->where('tip', 'trosak'))
            ->with('klijent')
            ->each(function (Subskripcija $sub) use ($currency, $from, $through, &$total): void {
                $nextDate = CarbonImmutable::parse($sub->sledeci_datum);

                while ($nextDate->lessThan($from)) {
                    $nextDate = $this->nextDate($nextDate, $sub->ucestalost, (int) $sub->dan_naplate);
                }

                if ($nextDate->greaterThan($through)) {
                    return;
                }

                $amount = $this->currencyConversion->convert((float) $sub->iznos, $sub->valuta, $currency);

                while ($nextDate->lessThanOrEqualTo($through)) {
                    $total += $amount;
                    $nextDate = $this->nextDate($nextDate, $sub->ucestalost, (int) $sub->dan_naplate);
                }
            });

        return round($total, 2);
    }

    public function generateDue(?CarbonImmutable $today = null, ?int $klijentId = null): int
    {
        $created = 0;
        // Siri izbor kandidata: UTC+14 je najraniji novi dan na svetu. Tacna provera je po klijentu.
        $latest = $today ?? CarbonImmutable::now('Pacific/Kiritimati');

        $dueIds = Subskripcija::where('aktivna', true)
            ->whereDoesntHave('klijent.user', fn ($user) => $user->whereNotNull('zakazano_brisanje_at'))
            ->whereDate('sledeci_datum', '<=', $latest->toDateString())
            ->when($klijentId !== null, fn ($query) => $query->where('klijent_id', $klijentId))
            ->pluck('id');

        foreach ($dueIds as $id) {
            // Greska na jednoj stavci ne sme da zaustavi ostale; ostaje dospela i pokusava se ponovo.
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
        $sub = Subskripcija::whereKey($id)->lockForUpdate()->first();

        if (!$sub || !$sub->aktivna) {
            return 0;
        }

        $today ??= $sub->klijent->user->today();
        $created = 0;
        $date = CarbonImmutable::parse($sub->sledeci_datum);

        while ($date->lessThanOrEqualTo($today)) {
            $created += (int) $this->createTransaction($sub, $date);
            $date = $this->nextDate($date, $sub->ucestalost, (int) $sub->dan_naplate);
        }

        $sub->update(['sledeci_datum' => $date]);

        return $created;
    }

    public function recordInitialCharge(Subskripcija $sub, CarbonImmutable $date): void
    {
        $this->createTransaction($sub, $date);
        $sub->update(['sledeci_datum' => $this->nextDate($date, $sub->ucestalost, (int) $sub->dan_naplate)]);
    }

    /**
     * Sledeci datum naplate. U kracim mesecima uzima poslednji dan, a zatim se vraca na dan naplate.
     */
    public function nextDate(CarbonImmutable $date, string $frequency, int $billingDay): CarbonImmutable
    {
        $next = $frequency === 'godisnje'
            ? $date->addYearsNoOverflow()
            : $date->addMonthNoOverflow();

        return $next->day(min($billingDay, $next->daysInMonth));
    }

    private function createTransaction(Subskripcija $sub, CarbonImmutable $date): bool
    {
        $alreadyCharged = Transakcija::where('subskripcija_id', $sub->id)
            ->whereDate('datum_dospeca', $date)
            ->exists();

        if ($alreadyCharged) {
            return false;
        }

        Transakcija::create([
            'klijent_id' => $sub->klijent_id,
            'kategorija_id' => $sub->kategorija_id,
            'kolicina' => $this->currencyConversion->convert((float) $sub->iznos, $sub->valuta, 'RSD'),
            'datum' => $date,
            'valuta' => 'RSD',
            'subskripcija_id' => $sub->id,
            'datum_dospeca' => $date,
            'izvor' => $sub->izvor ?? 'banka',
        ]);

        return true;
    }
}
