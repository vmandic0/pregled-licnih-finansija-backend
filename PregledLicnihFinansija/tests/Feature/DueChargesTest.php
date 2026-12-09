<?php

namespace Tests\Feature;

use App\Models\Kategorija;
use App\Models\Klijent;
use App\Models\PonavljajucaTransakcija;
use App\Models\Subskripcija;
use App\Models\Transakcija;
use App\Models\User;
use App\Services\RecurringTransactionService;
use App\Services\SubscriptionTransactionService;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class DueChargesTest extends TestCase
{
    use RefreshDatabase;

    private Kategorija $category;

    protected function setUp(): void
    {
        parent::setUp();
        CarbonImmutable::setTestNow('2026-11-29 10:00:00');
        Cache::flush();
        Http::preventStrayRequests();
        $this->category = Kategorija::create(['naziv' => 'Trosak', 'tip' => 'trosak']);
    }

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();
        parent::tearDown();
    }

    public function test_opening_transactions_charges_an_overdue_subscription_once_with_its_due_date(): void
    {
        [$user, $client] = $this->client();
        $sub = $this->subscription($client, '2026-11-28');

        $this->actingAs($user)->getJson('/api/transakcije')->assertOk()->assertJsonCount(1);
        $this->actingAs($user)->getJson('/api/transakcije')->assertOk()->assertJsonCount(1);
        $this->actingAs($user)->getJson('/api/rezervisana-sredstva')
            ->assertOk()->assertJsonPath('rezervisano', 0);

        $this->assertDatabaseCount('transakcije', 1);
        $this->assertDatabaseHas('transakcije', [
            'subskripcija_id' => $sub->id, 'datum' => '2026-11-28', 'datum_dospeca' => '2026-11-28',
        ]);
        $this->assertSame('2026-12-28', $sub->fresh()->sledeci_datum->toDateString());
    }

    public function test_opening_the_app_only_charges_the_logged_in_client(): void
    {
        [$user, $client] = $this->client();
        [, $other] = $this->client();
        $this->subscription($client, '2026-11-28');
        $this->subscription($other, '2026-11-28');
        $this->recurring($other, '2026-11-28');

        $this->actingAs($user)->getJson('/api/transakcije')->assertOk();

        $this->assertDatabaseCount('transakcije', 1);
        $this->assertDatabaseMissing('transakcije', ['klijent_id' => $other->id]);
    }

    public function test_the_same_due_date_is_never_charged_twice(): void
    {
        [, $client] = $this->client();
        $sub = $this->subscription($client, '2026-11-28');
        $recurring = $this->recurring($client, '2026-11-28');
        $services = [app(SubscriptionTransactionService::class), app(RecurringTransactionService::class)];

        foreach ($services as $service) {
            $this->assertSame(1, $service->generateDue());
        }

        // Datum vracen unazad: postojeca transakcija se ne duplira, datum se samo pomera.
        $sub->update(['sledeci_datum' => '2026-11-28']);
        $recurring->update(['sledeci_datum' => '2026-11-28']);

        foreach ($services as $service) {
            $this->assertSame(0, $service->generateDue());
        }

        $this->assertDatabaseCount('transakcije', 2);
        $this->assertSame('2026-12-28', $sub->fresh()->sledeci_datum->toDateString());
        $this->assertSame('2026-12-28', $recurring->fresh()->sledeci_datum->toDateString());
    }

    public function test_database_rejects_duplicate_due_date_and_request_id(): void
    {
        [, $client] = $this->client();
        $sub = $this->subscription($client, '2026-12-28');
        $row = [
            'klijent_id' => $client->id, 'kategorija_id' => $this->category->id,
            'kolicina' => 1, 'datum' => '2026-11-28', 'valuta' => 'RSD',
        ];

        foreach ([['subskripcija_id' => $sub->id, 'datum_dospeca' => '2026-11-28'], ['request_id' => 'abc']] as $key) {
            Transakcija::create($row + $key);

            try {
                DB::transaction(fn () => Transakcija::create($row + $key));
                $this->fail('Duplikat je upisan.');
            } catch (UniqueConstraintViolationException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_repeating_a_create_request_does_not_create_duplicates(): void
    {
        [$user] = $this->client();
        $requests = [
            ['/api/transakcije', ['kolicina' => 5, 'datum' => '2026-11-29', 'izvor' => 'banka']],
            ['/api/subskripcije', [
                'naziv' => 'iCloud', 'iznos' => 5, 'valuta' => 'RSD',
                'datum_naplate' => '2026-11-29', 'ucestalost' => 'mesecno',
            ]],
            ['/api/ponavljajuce-transakcije', [
                'kolicina' => 5, 'ucestalost' => 'mesecno',
                'interval_vrednost' => 1, 'sledeci_datum' => '2026-12-01', 'izvor' => 'banka',
            ]],
        ];

        foreach ($requests as $i => [$url, $payload]) {
            $payload += ['kategorija_id' => $this->category->id, 'request_id' => "req-{$i}"];
            $this->actingAs($user)->postJson($url, $payload)->assertCreated();
            $this->actingAs($user)->postJson($url, $payload)->assertOk();
        }

        $this->assertDatabaseCount('transakcije', 2); // rucna + prva naplata pretplate
        $this->assertDatabaseCount('subskripcije', 1);
        $this->assertDatabaseCount('ponavljajuce_transakcije', 1);
    }

    public function test_failed_conversion_does_not_block_other_charges_and_is_retried(): void
    {
        Http::fake(['*' => Http::response([], 500)]);
        [$user, $client] = $this->client();
        $foreign = $this->subscription($client, '2026-11-28', 'EUR');
        $this->subscription($client, '2026-11-28');

        $this->actingAs($user)->getJson('/api/transakcije')->assertOk()->assertJsonCount(1);

        $this->assertDatabaseMissing('transakcije', ['subskripcija_id' => $foreign->id]);
        $this->assertSame('2026-11-28', $foreign->fresh()->sledeci_datum->toDateString());
    }

    public function test_billing_day_at_the_end_of_a_month_does_not_skip_months(): void
    {
        [, $client] = $this->client();
        $sub = $this->subscription($client, '2027-01-31');

        app(SubscriptionTransactionService::class)->generateDue(CarbonImmutable::parse('2027-04-30'));

        $this->assertSame(
            ['2027-01-31', '2027-02-28', '2027-03-31', '2027-04-30'],
            Transakcija::orderBy('datum')->get()->map(fn ($t) => $t->datum->toDateString())->all(),
        );
        $this->assertSame('2027-05-31', $sub->fresh()->sledeci_datum->toDateString());
    }

    public function test_recurring_transactions_keep_the_billing_day_after_short_months(): void
    {
        [, $client] = $this->client();
        $monthly = $this->recurring($client, '2027-01-31');
        $service = app(RecurringTransactionService::class);

        // Dva odvojena pokretanja: dan mora ostati zapamcen i posle februara.
        $service->generateDue(CarbonImmutable::parse('2027-02-28'));
        $service->generateDue(CarbonImmutable::parse('2027-04-30'));

        $this->assertSame(
            ['2027-01-31', '2027-02-28', '2027-03-31', '2027-04-30'],
            Transakcija::orderBy('datum')->get()->map(fn ($t) => $t->datum->toDateString())->all(),
        );
        $this->assertSame('2027-05-31', $monthly->fresh()->sledeci_datum->toDateString());
    }

    public function test_yearly_and_weekly_recurring_dates(): void
    {
        [, $client] = $this->client();
        $yearly = $this->recurring($client, '2028-02-29');
        $yearly->update(['ucestalost' => 'godisnje']);
        $weekly = $this->recurring($client, '2032-02-23');
        $weekly->update(['ucestalost' => 'nedeljno', 'interval_vrednost' => 2]);

        app(RecurringTransactionService::class)->generateDue(CarbonImmutable::parse('2032-02-29'));

        $this->assertSame(
            ['2028-02-29', '2029-02-28', '2030-02-28', '2031-02-28', '2032-02-29'],
            Transakcija::where('ponavljajuca_transakcija_id', $yearly->id)->orderBy('datum')->get()
                ->map(fn ($t) => $t->datum->toDateString())->all(),
        );
        $this->assertSame('2032-03-08', $weekly->fresh()->sledeci_datum->toDateString());
    }

    public function test_past_start_date_keeps_the_original_billing_day(): void
    {
        CarbonImmutable::setTestNow('2027-03-01 10:00:00');
        [$user] = $this->client();

        $this->actingAs($user)->postJson('/api/subskripcije', [
            'naziv' => 'Test', 'iznos' => 5, 'valuta' => 'RSD', 'datum_naplate' => '2027-01-31',
            'ucestalost' => 'mesecno', 'kategorija_id' => $this->category->id,
        ])->assertCreated();

        $sub = Subskripcija::firstOrFail();
        $this->assertSame('2027-03-31', $sub->sledeci_datum->toDateString());
        $this->assertSame(31, $sub->dan_naplate);
    }

    public function test_editing_an_overdue_subscription_does_not_lose_the_charge(): void
    {
        [$user, $client] = $this->client();
        $sub = $this->subscription($client, '2026-11-28');

        // Isto sto salje forma: ceo zapis sa nepromenjenim datumom.
        $this->actingAs($user)->putJson("/api/subskripcije/{$sub->id}", [
            'naziv' => 'Novo ime', 'datum_naplate' => '2026-11-28', 'aktivna' => true,
        ])->assertOk();
        $this->actingAs($user)->getJson('/api/transakcije')->assertOk()->assertJsonCount(1);

        $this->assertDatabaseHas('transakcije', ['datum' => '2026-11-28']);
    }

    public function test_reactivating_a_paused_subscription_does_not_charge_paused_months(): void
    {
        [$user, $client] = $this->client();
        $sub = $this->subscription($client, '2026-08-28');
        $sub->update(['aktivna' => false]);

        $this->actingAs($user)->putJson("/api/subskripcije/{$sub->id}", [
            'datum_naplate' => '2026-08-28', 'aktivna' => true,
        ])->assertOk();
        $this->actingAs($user)->getJson('/api/transakcije')->assertOk()->assertJsonCount(0);

        $this->assertSame('2026-12-28', $sub->fresh()->sledeci_datum->toDateString());
    }

    private function client(): array
    {
        $user = User::factory()->create(['type' => 'klijent']);
        $client = Klijent::create([
            'user_id' => $user->id, 'net_worth' => 0,
            'premium_klijent' => false, 'preferred_currency' => 'RSD',
        ]);

        return [$user, $client];
    }

    private function subscription(Klijent $client, string $date, string $currency = 'RSD'): Subskripcija
    {
        return Subskripcija::create([
            'klijent_id' => $client->id, 'kategorija_id' => $this->category->id,
            'naziv' => 'iCloud', 'iznos' => 5, 'valuta' => $currency,
            'dan_naplate' => (int) substr($date, 8), 'ucestalost' => 'mesecno',
            'sledeci_datum' => $date, 'aktivna' => true,
        ]);
    }

    private function recurring(Klijent $client, string $date): PonavljajucaTransakcija
    {
        return PonavljajucaTransakcija::create([
            'klijent_id' => $client->id, 'kategorija_id' => $this->category->id,
            'kolicina' => 10, 'ucestalost' => 'mesecno', 'interval_vrednost' => 1,
            'sledeci_datum' => $date, 'aktivna' => true,
        ]);
    }
}
