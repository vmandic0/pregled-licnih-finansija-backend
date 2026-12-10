<?php

namespace Tests\Feature;

use App\Models\GrupnaTransakcija;
use App\Models\Kategorija;
use App\Models\Klijent;
use App\Models\UdeoUGrupnojTransakciji;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class AccountTest extends TestCase
{
    use RefreshDatabase;

    private function client(string $name = 'Pera'): User
    {
        $user = User::factory()->create(['name' => $name, 'type' => 'klijent', 'password' => Hash::make('Lozinka-12345')]);
        Klijent::create(['user_id' => $user->id, 'net_worth' => 0, 'premium_klijent' => true, 'preferred_currency' => 'RSD']);

        return $user->fresh();
    }

    private function request_deletion(User $user)
    {
        return $this->actingAs($user)->postJson('/api/nalog/obrisi', ['lozinka' => 'Lozinka-12345']);
    }

    public function test_name_can_be_changed_and_data_exported(): void
    {
        $user = $this->client();

        $this->actingAs($user)->putJson('/api/profil', ['name' => 'Novo Ime'])->assertOk();
        $this->assertSame('Novo Ime', $user->fresh()->name);

        $this->actingAs($user)->getJson('/api/profil/izvoz')
            ->assertOk()
            ->assertHeader('Content-Disposition', 'attachment; filename="fintrack-podaci.json"')
            ->assertJsonPath('nalog.email', $user->email)
            ->assertJsonMissingPath('nalog.password');
    }

    public function test_deletion_needs_password_and_no_active_groups(): void
    {
        $user = $this->client();
        $this->actingAs($user)->postJson('/api/nalog/obrisi', ['lozinka' => 'pogresna'])->assertUnprocessable();

        $groupId = $this->actingAs($user)->postJson('/api/grupe', ['naziv' => 'Put', 'ciljIznos' => 100])->json('grupa.id');
        $this->request_deletion($user)->assertUnprocessable()->assertJsonPath('aktivne_grupe.0.naziv', 'Put');

        $this->actingAs($user)->deleteJson("/api/grupe/{$groupId}")->assertOk();
        $this->request_deletion($user)->assertOk();
        $this->assertNotNull($user->fresh()->zakazano_brisanje_at);
    }

    public function test_pending_account_is_locked_until_restored(): void
    {
        $user = $this->client();
        $this->request_deletion($user)->assertOk();
        $user = $user->fresh();

        $this->actingAs($user)->getJson('/api/transakcije')->assertStatus(423);
        $this->actingAs($user)->getJson('/api/user')->assertOk();
        $this->actingAs($user)->postJson('/api/nalog/vrati')->assertOk();
        $this->actingAs($user->fresh())->getJson('/api/transakcije')->assertOk();
    }

    public function test_account_is_removed_only_after_thirty_days(): void
    {
        $user = $this->client();
        $category = Kategorija::create(['naziv' => 'Hrana', 'tip' => 'trosak']);
        $this->actingAs($user)->postJson('/api/transakcije', [
            'kategorija_id' => $category->id, 'kolicina' => 10, 'datum' => '2026-12-01', 'izvor' => 'kes',
        ])->assertCreated();
        $this->request_deletion($user)->assertOk();

        $this->travel(29)->days();
        $this->artisan('accounts:purge')->assertSuccessful();
        $this->assertDatabaseHas('users', ['id' => $user->id]);

        $this->travel(2)->days();
        $this->artisan('accounts:purge')->assertSuccessful();
        $this->assertDatabaseMissing('users', ['id' => $user->id]);
        $this->assertDatabaseCount('transakcije', 0);
    }

    public function test_shared_group_history_is_kept_under_an_anonymous_name(): void
    {
        $user = $this->client('Mika');
        $category = Kategorija::create(['naziv' => 'Hrana', 'tip' => 'trosak']);
        $this->actingAs($user)->postJson('/api/transakcije', [
            'kategorija_id' => $category->id, 'kolicina' => 10, 'datum' => '2026-12-01', 'izvor' => 'kes',
        ])->assertCreated();
        $groupId = $this->actingAs($user)->postJson('/api/grupe', ['naziv' => 'Poklon', 'ciljIznos' => 100])->json('grupa.id');
        $this->actingAs($user)->postJson("/api/grupe/{$groupId}/uplati", [
            'iznosUdela' => 50, 'datumUplate' => '2026-12-01', 'izvor' => 'kes',
        ])->assertCreated();
        $this->actingAs($user)->deleteJson("/api/grupe/{$groupId}")->assertOk(); // zatvara se

        $this->request_deletion($user)->assertOk();
        $this->travel(31)->days();
        $this->artisan('accounts:purge')->assertSuccessful();

        $user = $user->fresh();
        $this->assertSame('Obrisan korisnik', $user->name);
        $this->assertStringEndsWith('@obrisan.invalid', $user->email);
        $this->assertNotNull(GrupnaTransakcija::find($groupId));
        $this->assertSame(50.0, (float) UdeoUGrupnojTransakciji::where('grupna_transakcija_id', $groupId)->sum('iznosUdela'));
        $this->assertDatabaseCount('transakcije', 0);
    }

    public function test_purge_route_requires_the_secret(): void
    {
        $this->postJson('/api/odrzavanje/obrisi-naloge')->assertNotFound();

        config(['services.cron.secret' => 'tajna-za-test']);
        $this->postJson('/api/odrzavanje/obrisi-naloge', [], ['X-Cron-Secret' => 'pogresna'])->assertNotFound();
        $this->postJson('/api/odrzavanje/obrisi-naloge', [], ['X-Cron-Secret' => 'tajna-za-test'])->assertOk();
    }

    public function test_demo_account_cannot_be_deleted_or_renamed(): void
    {
        $user = $this->client();
        $user->forceFill(['is_demo' => true])->save();

        $this->request_deletion($user)->assertForbidden();
        $this->actingAs($user)->putJson('/api/profil', ['name' => 'X'])->assertForbidden();
    }
}
