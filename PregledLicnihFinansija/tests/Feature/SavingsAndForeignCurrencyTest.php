<?php

namespace Tests\Feature;

use App\Models\Kategorija;
use App\Models\Klijent;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class SavingsAndForeignCurrencyTest extends TestCase
{
    use RefreshDatabase;

    private User $user;
    private Klijent $klijent;
    private Kategorija $trosak;

    protected function setUp(): void
    {
        parent::setUp();

        Http::fake(['*/pair/EUR/RSD' => Http::response(['result' => 'success', 'conversion_rate' => 117])]);

        $this->user = User::factory()->create(['type' => 'klijent']);
        $this->klijent = Klijent::create([
            'user_id' => $this->user->id, 'net_worth' => 0,
            'premium_klijent' => true, 'preferred_currency' => 'RSD',
        ]);
        $this->trosak = Kategorija::create(['naziv' => 'Restorani', 'tip' => 'trosak']);
        $this->actingAs($this->user);

        $this->putJson('/api/stanje/pocetno', ['banka' => 100000, 'kes' => 0, 'stednja' => 0])->assertOk();
    }

    private function eur(): array
    {
        return $this->getJson('/api/devize')->assertOk()->json('0');
    }

    public function test_money_moves_to_savings_by_transfer_but_cannot_be_spent_directly(): void
    {
        $this->postJson('/api/prenosi', ['iz' => 'banka', 'u' => 'stednja', 'iznos' => 30000, 'datum' => '2026-12-01'])->assertCreated();

        $this->getJson('/api/stanje')
            ->assertJsonPath('banka', 70000)->assertJsonPath('stednja', 30000)->assertJsonPath('ukupno', 100000);

        $this->postJson('/api/transakcije', [
            'kategorija_id' => $this->trosak->id, 'kolicina' => 10, 'datum' => '2026-12-01', 'izvor' => 'stednja',
        ])->assertUnprocessable()->assertJsonValidationErrors('izvor');
    }

    public function test_exchange_then_foreign_spending_keeps_original_currency_and_counts_in_statistics(): void
    {
        $this->postJson('/api/menjacnice', [
            'iz_valuta' => 'RSD', 'iz_izvor' => 'banka', 'iz_iznos' => 11750,
            'u_valuta' => 'EUR', 'u_izvor' => 'kes', 'u_iznos' => 100, 'datum' => '2026-12-01',
        ])->assertCreated()->assertJsonPath('upozorenje', null);

        $this->getJson('/api/stanje')->assertJsonPath('banka', 88250)->assertJsonPath('kes', 0);

        $id = $this->postJson('/api/transakcije', [
            'kategorija_id' => $this->trosak->id, 'kolicina' => 20, 'valuta' => 'EUR',
            'datum' => '2026-12-02', 'izvor' => 'kes',
        ])->assertCreated()->json('transakcija.id');

        $eur = $this->eur();
        $this->assertEquals(80, $eur['kes']);
        $this->assertEquals(9360, $eur['u_dinarima']);
        // Dinarski kes se ne menja, a trosak ulazi u statistiku u dinarima.
        $this->getJson('/api/stanje')->assertJsonPath('kes', 0);
        $this->getJson('/api/izvestaj/mesecni?mesec=12&godina=2026')->assertJsonPath('ukupni_troskovi', 2340);

        // Izmena iznosa cuva kurs sa unosa.
        $this->putJson("/api/transakcije/{$id}", ['kolicina' => 30])->assertOk();
        $this->assertEquals(70, $this->eur()['kes']);
        $this->assertDatabaseHas('transakcije', ['id' => $id, 'kolicina' => 3510, 'kolicina_original' => 30]);

        // Net worth: dinari + devize po trenutnom kursu.
        $this->getJson('/api/net-worth')->assertJsonPath('net_worth', 88250 + 70 * 117);
    }

    public function test_foreign_initial_balance_transfer_and_delete_exchange(): void
    {
        $this->putJson('/api/devize/pocetno', ['valuta' => 'EUR', 'banka' => 0, 'kes' => 50, 'stednja' => 500])->assertOk();
        $this->postJson('/api/prenosi', ['iz' => 'stednja', 'u' => 'kes', 'iznos' => 200, 'valuta' => 'EUR', 'datum' => '2026-12-01'])->assertCreated();

        $eur = $this->eur();
        $this->assertEquals([250, 300, 550], [$eur['kes'], $eur['stednja'], $eur['ukupno']]);
        $this->getJson('/api/stanje')->assertJsonPath('ukupno', 100000);

        $data = [
            'iz_valuta' => 'EUR', 'iz_izvor' => 'kes', 'iz_iznos' => 100,
            'u_valuta' => 'RSD', 'u_izvor' => 'kes', 'u_iznos' => 11600, 'datum' => '2026-12-02',
        ];
        $id = $this->postJson('/api/menjacnice', $data)->assertCreated()->json('menjacnica.id');
        $this->postJson('/api/menjacnice', $data)->assertCreated(); // dve iste zamene bez request_id su dozvoljene
        $this->getJson('/api/stanje')->assertJsonPath('kes', 23200);

        $this->deleteJson("/api/menjacnice/{$id}")->assertOk();
        $this->getJson('/api/stanje')->assertJsonPath('kes', 11600);
        $this->assertEquals(150, $this->eur()['kes']);

        $this->postJson('/api/menjacnice', [...$data, 'u_valuta' => 'EUR'])->assertUnprocessable();
    }
}
