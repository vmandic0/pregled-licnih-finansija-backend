<?php

namespace Tests\Feature;

use App\Models\Kategorija;
use App\Models\Klijent;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class BankCashBalanceTest extends TestCase
{
    use RefreshDatabase;

    private User $user;
    private Klijent $klijent;
    private Kategorija $prihod;
    private Kategorija $trosak;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = User::factory()->create(['type' => 'klijent']);
        $this->klijent = Klijent::create([
            'user_id' => $this->user->id,
            'net_worth' => 0,
            'premium_klijent' => true,
            'preferred_currency' => 'RSD',
        ]);
        $this->prihod = Kategorija::create(['naziv' => 'Plata', 'tip' => 'prihod']);
        $this->trosak = Kategorija::create(['naziv' => 'Hrana', 'tip' => 'trosak']);
    }

    private function unesi(Kategorija $kategorija, float $iznos, string $izvor)
    {
        return $this->actingAs($this->user)->postJson('/api/transakcije', [
            'kategorija_id' => $kategorija->id,
            'kolicina' => $iznos,
            'datum' => '2026-12-01',
            'izvor' => $izvor,
        ]);
    }

    public function test_izvor_is_required_and_must_be_banka_or_kes(): void
    {
        $this->unesi($this->trosak, 10, 'kartica')->assertUnprocessable()->assertJsonValidationErrors('izvor');

        $this->actingAs($this->user)->postJson('/api/transakcije', [
            'kategorija_id' => $this->trosak->id, 'kolicina' => 10, 'datum' => '2026-12-01',
        ])->assertUnprocessable()->assertJsonValidationErrors('izvor');
    }

    public function test_balances_are_tracked_separately_with_initial_balance(): void
    {
        $this->actingAs($this->user)->putJson('/api/stanje/pocetno', ['banka' => 1000, 'kes' => 200])->assertOk();

        $this->unesi($this->prihod, 500, 'banka')->assertCreated();
        $this->unesi($this->trosak, 100, 'kes')->assertCreated();
        $this->unesi($this->trosak, 50, 'banka')->assertCreated();

        $this->actingAs($this->user)->getJson('/api/stanje')
            ->assertOk()
            ->assertJsonPath('banka', 1450)
            ->assertJsonPath('kes', 100)
            ->assertJsonPath('ukupno', 1550);
    }

    public function test_group_contribution_reduces_the_chosen_source(): void
    {
        $this->actingAs($this->user)->putJson('/api/stanje/pocetno', ['banka' => 1000, 'kes' => 500])->assertOk();

        $grupaId = $this->actingAs($this->user)->postJson('/api/grupe', [
            'naziv' => 'Poklon', 'ciljIznos' => 1000,
        ])->assertCreated()->json('grupa.id');

        $this->actingAs($this->user)->postJson("/api/grupe/{$grupaId}/uplati", [
            'iznosUdela' => 300, 'datumUplate' => '2026-12-01', 'izvor' => 'kes',
        ])->assertCreated();

        $this->actingAs($this->user)->getJson('/api/stanje')
            ->assertJsonPath('banka', 1000)
            ->assertJsonPath('kes', 200);
    }

    public function test_negative_balance_warns_but_does_not_block(): void
    {
        $this->unesi($this->trosak, 80, 'kes')
            ->assertCreated()
            ->assertJsonPath('upozorenje', fn ($v) => str_contains((string) $v, 'kešu'));

        $this->actingAs($this->user)->getJson('/api/stanje')->assertJsonPath('kes', -80);
    }

    public function test_filter_and_reports_can_be_limited_to_one_source(): void
    {
        $this->unesi($this->trosak, 100, 'kes')->assertCreated();
        $this->unesi($this->trosak, 40, 'banka')->assertCreated();

        $this->actingAs($this->user)->getJson('/api/transakcije/filter?izvor=kes')
            ->assertOk()->assertJsonCount(1);

        $this->actingAs($this->user)->getJson('/api/izvestaj/mesecni?mesec=12&godina=2026')
            ->assertJsonPath('ukupni_troskovi', 140);

        $this->actingAs($this->user)->getJson('/api/izvestaj/mesecni?mesec=12&godina=2026&izvor=banka')
            ->assertJsonPath('ukupni_troskovi', 40);
    }

    public function test_transfer_moves_money_between_sources_without_touching_statistics(): void
    {
        $this->actingAs($this->user)->putJson('/api/stanje/pocetno', ['banka' => 1000, 'kes' => 0])->assertOk();

        $this->actingAs($this->user)->postJson('/api/prenosi', [
            'iz' => 'banka', 'u' => 'kes', 'iznos' => 300, 'datum' => '2026-12-01',
        ])->assertCreated()->assertJsonPath('upozorenje', null);

        $this->actingAs($this->user)->getJson('/api/stanje')
            ->assertJsonPath('banka', 700)
            ->assertJsonPath('kes', 300)
            ->assertJsonPath('ukupno', 1000);

        // Prenos nije prihod ni trosak.
        $this->actingAs($this->user)->getJson('/api/izvestaj/mesecni?mesec=12&godina=2026')
            ->assertJsonPath('ukupni_prihodi', 0)
            ->assertJsonPath('ukupni_troskovi', 0);
        $this->actingAs($this->user)->getJson('/api/transakcije')->assertJsonCount(0);

        $this->actingAs($this->user)->postJson('/api/prenosi', [
            'iz' => 'kes', 'u' => 'banka', 'iznos' => 100, 'datum' => '2026-12-02',
        ])->assertCreated();

        $this->actingAs($this->user)->getJson('/api/stanje')
            ->assertJsonPath('banka', 800)
            ->assertJsonPath('kes', 200);
    }

    public function test_transfer_validation_and_negative_warning_and_delete(): void
    {
        $this->actingAs($this->user)->postJson('/api/prenosi', [
            'iz' => 'kes', 'u' => 'kes', 'iznos' => 10, 'datum' => '2026-12-01',
        ])->assertUnprocessable()->assertJsonValidationErrors('u');

        $this->actingAs($this->user)->postJson('/api/prenosi', [
            'iz' => 'kes', 'u' => 'banka', 'iznos' => 0, 'datum' => '2026-12-01',
        ])->assertUnprocessable()->assertJsonValidationErrors('iznos');

        $id = $this->actingAs($this->user)->postJson('/api/prenosi', [
            'iz' => 'kes', 'u' => 'banka', 'iznos' => 50, 'datum' => '2026-12-01', 'request_id' => 'p-1',
        ])->assertCreated()
            ->assertJsonPath('upozorenje', fn ($v) => str_contains((string) $v, 'kešu'))
            ->json('prenos.id');

        // Ponovljen zahtev ne pravi duplikat.
        $this->actingAs($this->user)->postJson('/api/prenosi', [
            'iz' => 'kes', 'u' => 'banka', 'iznos' => 50, 'datum' => '2026-12-01', 'request_id' => 'p-1',
        ])->assertOk();
        $this->actingAs($this->user)->getJson('/api/prenosi')->assertJsonCount(1);

        $this->actingAs($this->user)->deleteJson("/api/prenosi/{$id}")->assertOk();
        $this->actingAs($this->user)->getJson('/api/stanje')->assertJsonPath('kes', 0)->assertJsonPath('banka', 0);
    }

    public function test_transaction_source_and_amount_can_be_edited(): void
    {
        $id = $this->unesi($this->trosak, 100, 'banka')->assertCreated()->json('transakcija.id');

        // Samo izvor: iznos ostaje isti.
        $this->actingAs($this->user)->putJson("/api/transakcije/{$id}", ['izvor' => 'kes'])->assertOk();
        $this->actingAs($this->user)->getJson('/api/stanje')
            ->assertJsonPath('banka', 0)
            ->assertJsonPath('kes', -100);

        $this->actingAs($this->user)->putJson("/api/transakcije/{$id}", ['kolicina' => 40])
            ->assertOk()
            ->assertJsonPath('upozorenje', fn ($v) => str_contains((string) $v, 'kešu'));
        $this->actingAs($this->user)->getJson('/api/stanje')->assertJsonPath('kes', -40);

        $this->actingAs($this->user)->putJson("/api/transakcije/{$id}", ['izvor' => 'kartica'])
            ->assertUnprocessable();
    }

    public function test_transaction_of_another_client_cannot_be_edited(): void
    {
        $id = $this->unesi($this->trosak, 100, 'banka')->assertCreated()->json('transakcija.id');

        $other = User::factory()->create(['type' => 'klijent']);
        Klijent::create(['user_id' => $other->id, 'net_worth' => 0, 'premium_klijent' => false, 'preferred_currency' => 'RSD']);

        $this->actingAs($other)->putJson("/api/transakcije/{$id}", ['izvor' => 'kes'])->assertNotFound();
    }

    public function test_exports_include_the_source(): void
    {
        $this->unesi($this->trosak, 100, 'kes')->assertCreated();

        $csv = $this->actingAs($this->user)->get('/api/izvestaj/mesecni/csv?mesec=12&godina=2026&izvor=kes')
            ->assertOk()->streamedContent();
        $this->assertStringContainsString('Izvor', $csv);
        $this->assertStringContainsString('Keš', $csv);

        $this->actingAs($this->user)->get('/api/izvestaj/mesecni/pdf?mesec=12&godina=2026&izvor=kes')->assertOk();
        $this->actingAs($this->user)->get('/api/izvestaj/godisnji/pdf?godina=2026')->assertOk();
    }

    public function test_deleting_an_empty_group_removes_it(): void
    {
        $grupaId = $this->actingAs($this->user)->postJson('/api/grupe', [
            'naziv' => 'Prazna', 'ciljIznos' => 1000,
        ])->assertCreated()->json('grupa.id');

        $this->actingAs($this->user)->deleteJson("/api/grupe/{$grupaId}")
            ->assertOk()->assertJsonPath('zatvorena', false);

        $this->assertDatabaseMissing('grupne_transakcije', ['id' => $grupaId]);
    }

    public function test_deleting_a_group_with_contributions_closes_it_and_keeps_money_spent(): void
    {
        $this->actingAs($this->user)->putJson('/api/stanje/pocetno', ['banka' => 1000, 'kes' => 0])->assertOk();

        $grupaId = $this->actingAs($this->user)->postJson('/api/grupe', [
            'naziv' => 'Poklon', 'ciljIznos' => 1000,
        ])->assertCreated()->json('grupa.id');

        $this->actingAs($this->user)->postJson("/api/grupe/{$grupaId}/uplati", [
            'iznosUdela' => 300, 'datumUplate' => '2026-12-01', 'izvor' => 'banka',
        ])->assertCreated();

        $this->actingAs($this->user)->deleteJson("/api/grupe/{$grupaId}")
            ->assertOk()->assertJsonPath('zatvorena', true);

        // Grupa i udeli postoje, novac ostaje potrosen.
        $this->assertDatabaseHas('grupne_transakcije', ['id' => $grupaId]);
        $this->actingAs($this->user)->getJson('/api/stanje')->assertJsonPath('banka', 700);

        // Zatvorena grupa ne prima nove uplate ni clanove.
        $this->actingAs($this->user)->postJson("/api/grupe/{$grupaId}/uplati", [
            'iznosUdela' => 50, 'datumUplate' => '2026-12-02', 'izvor' => 'banka',
        ])->assertUnprocessable();

        $this->actingAs($this->user)->getJson("/api/grupe/{$grupaId}")
            ->assertOk()->assertJsonPath('zatvorena_at', fn ($v) => $v !== null);
    }

    public function test_demo_seeder_fills_both_sources_and_is_idempotent(): void
    {
        $this->seed();
        $this->seed();

        $demo = User::where('email', 'demo@fintrack.test')->firstOrFail();
        $klijent = Klijent::where('user_id', $demo->id)->firstOrFail();

        $this->assertSame(14, $klijent->transakcije()->count());
        $this->assertSame(1, \App\Models\Prenos::where('klijent_id', $klijent->id)->count());
        $this->assertSame(2, \App\Models\PonavljajucaTransakcija::where('klijent_id', $klijent->id)->count());

        $stanje = $klijent->stanje();
        $this->assertGreaterThan(0, $stanje['banka']);
        $this->assertGreaterThan(0, $stanje['kes']);
        $this->assertSame(round($stanje['banka'] + $stanje['kes'] + $stanje['stednja'], 2), $stanje['ukupno']);
    }

    public function test_redistribution_moves_money_between_sources_without_changing_the_total(): void
    {
        // Stare transakcije su sve na banci.
        $this->unesi($this->prihod, 50000, 'banka')->assertCreated();
        $this->actingAs($this->user)->getJson('/api/stanje')->assertJsonPath('ponudi_raspodelu', true);

        $this->actingAs($this->user)->putJson('/api/stanje/raspodela', ['kes' => 10000])
            ->assertOk()
            ->assertJsonPath('banka', 40000)
            ->assertJsonPath('kes', 10000)
            ->assertJsonPath('ukupno', 50000);

        // Ponovna raspodela postavlja novo stanje, ne sabira se sa prethodnom.
        $this->actingAs($this->user)->putJson('/api/stanje/raspodela', ['kes' => 3000])
            ->assertJsonPath('banka', 47000)
            ->assertJsonPath('kes', 3000)
            ->assertJsonPath('ukupno', 50000);

        $this->actingAs($this->user)->getJson('/api/stanje')->assertJsonPath('ponudi_raspodelu', false);
        $this->actingAs($this->user)->getJson('/api/prenosi')->assertJsonCount(0);
        $this->actingAs($this->user)->putJson('/api/stanje/raspodela', ['kes' => -1])->assertUnprocessable();
    }

    public function test_skipping_the_offer_hides_it_without_changing_balances(): void
    {
        $this->actingAs($this->user)->postJson('/api/stanje/raspodela/preskoci')->assertOk();

        $this->actingAs($this->user)->getJson('/api/stanje')
            ->assertJsonPath('ponudi_raspodelu', false)
            ->assertJsonPath('ukupno', 0);
    }
}
