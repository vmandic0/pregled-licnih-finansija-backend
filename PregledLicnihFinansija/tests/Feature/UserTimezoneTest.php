<?php

namespace Tests\Feature;

use App\Models\Kategorija;
use App\Models\Klijent;
use App\Models\Subskripcija;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Tests\TestCase;

class UserTimezoneTest extends TestCase
{
    use RefreshDatabase;

    private Kategorija $category;

    protected function setUp(): void
    {
        parent::setUp();
        $this->category = Kategorija::create(['naziv' => 'Trosak', 'tip' => 'trosak']);
    }

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();
        parent::tearDown();
    }

    public function test_valid_browser_timezone_is_saved_and_invalid_one_is_ignored(): void
    {
        $user = $this->client();

        foreach (['America/New_York' => 'America/New_York', 'Nije/Zona' => 'America/New_York',
            '+01:00' => 'America/New_York', 'Asia/Calcutta' => 'Asia/Calcutta'] as $sent => $saved) {
            $this->actingAs($user)->getJson('/api/user', ['X-Timezone' => $sent])->assertOk();
            $this->assertSame($saved, $user->fresh()->timezone);
        }
    }

    public function test_charge_is_due_at_midnight_in_the_users_zone_in_winter_and_summer(): void
    {
        // [datum naplate, minut pre ponoci u Beogradu (UTC), pola sata posle ponoci (UTC)]
        $cases = [
            ['2026-12-05', '2026-12-04 22:59:00', '2026-12-04 23:30:00'],
            ['2027-06-05', '2027-06-04 21:59:00', '2027-06-04 22:30:00'],
        ];

        foreach ($cases as [$due, $before, $after]) {
            $user = $this->client(); // bez sacuvane zone: Europe/Belgrade
            $sub = $this->subscription($user, $due);

            CarbonImmutable::setTestNow($before);
            $this->actingAs($user)->getJson('/api/rezervisana-sredstva')->assertOk();
            $this->assertDatabaseMissing('transakcije', ['subskripcija_id' => $sub->id]);

            CarbonImmutable::setTestNow($after);
            $this->actingAs($user)->getJson('/api/rezervisana-sredstva')
                ->assertOk()->assertJsonPath('rezervisano', 0);
            $this->assertDatabaseHas('transakcije', ['subskripcija_id' => $sub->id, 'datum' => $due]);
        }
    }

    public function test_background_command_uses_each_users_saved_zone(): void
    {
        // U Tokiju i Beogradu je vec 5.12, u Njujorku jos 4.12.
        CarbonImmutable::setTestNow('2026-12-04 23:30:00');
        $subs = [];

        foreach (['Asia/Tokyo', 'Europe/Belgrade', 'America/New_York'] as $zone) {
            $subs[$zone] = $this->subscription($this->client($zone), '2026-12-05');
        }

        Artisan::call('transactions:generate-recurring');

        $this->assertDatabaseCount('transakcije', 2);
        $this->assertDatabaseMissing('transakcije', ['subskripcija_id' => $subs['America/New_York']->id]);
        $this->assertSame('2026-12-05', $subs['America/New_York']->fresh()->sledeci_datum->toDateString());
    }

    public function test_current_month_and_immediate_charge_follow_the_users_date(): void
    {
        CarbonImmutable::setTestNow('2026-11-30 23:30:00'); // u Beogradu 1.12.
        $user = $this->client();

        $this->actingAs($user)->getJson('/api/rezervisana-sredstva')
            ->assertOk()->assertJsonPath('period.od', '2026-12-01');

        $this->actingAs($user)->postJson('/api/subskripcije', [
            'naziv' => 'Test', 'iznos' => 5, 'valuta' => 'RSD', 'datum_naplate' => '2026-12-01',
            'ucestalost' => 'mesecno', 'kategorija_id' => $this->category->id,
        ])->assertCreated();

        $this->assertDatabaseHas('transakcije', ['datum' => '2026-12-01']);
    }

    public function test_group_deadline_cannot_be_before_the_users_today(): void
    {
        CarbonImmutable::setTestNow('2026-12-04 23:30:00'); // u Beogradu 5.12.
        $user = $this->client();
        $user->klijent->update(['premium_klijent' => true]);
        $group = ['naziv' => 'Test', 'ciljIznos' => 100];

        $this->actingAs($user)->postJson('/api/grupe', $group + ['rok' => '2026-12-04'])
            ->assertJsonValidationErrors('rok');
        $this->actingAs($user)->postJson('/api/grupe', $group + ['rok' => '2026-12-05'])->assertCreated();
    }

    public function test_daily_points_are_given_once_per_users_local_day(): void
    {
        $user = $this->client();
        $add = fn () => $this->actingAs($user)->postJson('/api/transakcije', [
            'kategorija_id' => $this->category->id, 'kolicina' => 1, 'datum' => '2026-12-05', 'izvor' => 'banka',
        ])->assertCreated();

        // Prvi unos 5.12. u 00:30, drugi istog lokalnog dana, ali sledeceg dana po UTC.
        CarbonImmutable::setTestNow('2026-12-04 23:30:00');
        $add();
        CarbonImmutable::setTestNow('2026-12-05 10:00:00');
        $add();

        $this->assertEquals(3, $user->klijent->fresh()->poeni);
    }

    private function client(?string $zone = null): User
    {
        $user = User::factory()->create(['type' => 'klijent']);
        $user->forceFill(['timezone' => $zone])->save();
        Klijent::create([
            'user_id' => $user->id, 'net_worth' => 0,
            'premium_klijent' => false, 'preferred_currency' => 'RSD',
        ]);

        return $user;
    }

    private function subscription(User $user, string $date): Subskripcija
    {
        return Subskripcija::create([
            'klijent_id' => $user->klijent->id, 'kategorija_id' => $this->category->id,
            'naziv' => 'Test', 'iznos' => 5, 'valuta' => 'RSD',
            'dan_naplate' => (int) substr($date, 8), 'ucestalost' => 'mesecno',
            'sledeci_datum' => $date, 'aktivna' => true,
        ]);
    }
}
