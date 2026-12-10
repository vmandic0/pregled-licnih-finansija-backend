<?php

namespace Tests\Feature;

use App\Models\GrupnaTransakcija;
use App\Models\Klijent;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class SettingsAndGroupMembershipTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();
        \Carbon\Carbon::setTestNow();
        parent::tearDown();
    }

    private function client(): User
    {
        $user = User::factory()->create(['type' => 'klijent', 'password' => Hash::make('staralozinka1')]);
        Klijent::create(['user_id' => $user->id, 'net_worth' => 0, 'premium_klijent' => true, 'preferred_currency' => 'RSD']);

        return $user->fresh();
    }

    private function group(User $owner, User ...$members): int
    {
        $id = $this->actingAs($owner)->postJson('/api/grupe', [
            'naziv' => 'Poklon', 'ciljIznos' => 1000, 'clanovi' => array_map(fn ($m) => $m->klijent->id, $members),
        ])->assertCreated()->json('grupa.id');

        foreach ($members as $member) {
            $this->accept($member);
        }

        return $id;
    }

    private function accept(User $member): void
    {
        $invite = $this->actingAs($member)->getJson('/api/grupni-pozivi')->json('0.id');
        $this->actingAs($member)->postJson("/api/grupni-pozivi/{$invite}/prihvati")->assertOk();
    }

    private function pay(User $user, int $groupId, int $amount): void
    {
        $this->actingAs($user)->postJson("/api/grupe/{$groupId}/uplati", [
            'iznosUdela' => $amount, 'datumUplate' => '2026-12-01', 'izvor' => 'banka',
        ])->assertCreated();
    }

    private function removePremium(User $user): void
    {
        $user->klijent->update(['premium_klijent' => false]);
    }

    public function test_member_losing_premium_leaves_but_contribution_stays_spent(): void
    {
        [$owner, $member] = [$this->client(), $this->client()];
        $id = $this->group($owner, $member);
        $this->pay($member, $id, 300);

        $this->removePremium($member);

        $this->assertSame(-300.0, $member->klijent->fresh()->stanje()['banka']);
        $this->assertFalse(app(\App\Services\GrupaClanstvoService::class)->jeAktivanClan($id, $member->klijent->id));
        $this->assertSame($owner->klijent->id, GrupnaTransakcija::find($id)->kreator_id);
    }

    public function test_owner_losing_premium_hands_the_group_to_a_member(): void
    {
        [$owner, $member] = [$this->client(), $this->client()];
        $id = $this->group($owner, $member);

        $this->removePremium($owner);

        $group = GrupnaTransakcija::find($id);
        $this->assertSame($member->klijent->id, $group->kreator_id);
        $this->assertNull($group->zatvorena_at);
        $this->assertFalse(app(\App\Services\GrupaClanstvoService::class)->jeAktivanClan($id, $owner->klijent->id));
    }

    public function test_group_is_closed_when_its_only_member_loses_premium(): void
    {
        $owner = $this->client();
        $id = $this->group($owner);

        $this->removePremium($owner);

        $this->assertNotNull(GrupnaTransakcija::find($id)->zatvorena_at);
    }

    public function test_owner_transfers_then_leaves_and_can_be_invited_again(): void
    {
        [$owner, $member] = [$this->client(), $this->client()];
        $id = $this->group($owner, $member);

        $this->actingAs($owner)->postJson("/api/grupe/{$id}/napusti")->assertUnprocessable();
        $this->actingAs($member)->postJson("/api/grupe/{$id}/vlasnik", ['klijent_id' => $owner->klijent->id])->assertForbidden();
        $this->actingAs($owner)->postJson("/api/grupe/{$id}/vlasnik", ['klijent_id' => $member->klijent->id])->assertOk();
        $this->actingAs($owner)->postJson("/api/grupe/{$id}/napusti")->assertOk();
        $this->actingAs($owner)->getJson('/api/grupe')->assertJsonCount(0);

        $this->actingAs($member)->postJson("/api/grupe/{$id}/dodaj-clana", ['klijent_id' => $owner->klijent->id])->assertOk();
        $this->accept($owner);
        $this->actingAs($owner)->getJson('/api/grupe')->assertJsonCount(1);
    }

    public function test_password_change_needs_old_password_and_a_fresh_link(): void
    {
        $user = $this->client();
        $data = ['password' => 'NovaLozinka-123', 'password_confirmation' => 'NovaLozinka-123'];

        $token = $this->actingAs($user)->postJson('/api/lozinka/link')->assertOk()->json('token');

        $this->actingAs($user)->postJson('/api/lozinka/promeni', $data + ['token' => $token, 'trenutna_lozinka' => 'pogresna'])
            ->assertUnprocessable();
        $this->actingAs($user)->postJson('/api/lozinka/promeni', $data + ['token' => $token, 'trenutna_lozinka' => 'staralozinka1'])
            ->assertOk();
        $this->assertTrue(Hash::check('NovaLozinka-123', $user->fresh()->password));

        // Token je jednokratan.
        $this->actingAs($user->fresh())->postJson('/api/lozinka/promeni', [
            'token' => $token, 'trenutna_lozinka' => 'NovaLozinka-123',
            'password' => 'JosTreca-12345', 'password_confirmation' => 'JosTreca-12345',
        ])->assertStatus(410);
    }

    public function test_password_link_expires_after_two_minutes(): void
    {
        $user = $this->client();
        $token = $this->actingAs($user)->postJson('/api/lozinka/link')->json('token');

        $this->travel(121)->seconds();

        $this->actingAs($user)->postJson('/api/lozinka/promeni', [
            'token' => $token, 'trenutna_lozinka' => 'staralozinka1',
            'password' => 'NovaLozinka-123', 'password_confirmation' => 'NovaLozinka-123',
        ])->assertStatus(410);
    }

    public function test_demo_password_cannot_be_changed(): void
    {
        $user = $this->client();
        $user->forceFill(['is_demo' => true])->save();

        $this->actingAs($user)->postJson('/api/lozinka/link')->assertForbidden();
    }

    public function test_new_passwords_must_meet_all_requirements(): void
    {
        $register = fn (string $password) => $this->withHeader('Origin', 'http://localhost:5173')->postJson('/api/register', [
            'name' => 'Novi', 'email' => 'novi@example.com', 'password' => $password,
            'password_confirmation' => $password, 'age_confirmed' => true,
        ]);

        // Prekratka, bez velikog, bez malog, bez broja, bez simbola.
        foreach (['Abcdef-1234', 'abcdefgh-123', 'ABCDEFGH-123', 'Abcdefgh-ijk', 'Abcdefgh1234'] as $slaba) {
            $register($slaba)->assertUnprocessable()->assertJsonValidationErrors('password');
        }

        $register('Abcdefgh-123')->assertCreated();
    }
}
