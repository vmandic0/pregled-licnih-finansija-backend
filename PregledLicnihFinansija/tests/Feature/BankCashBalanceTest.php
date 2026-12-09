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
}
