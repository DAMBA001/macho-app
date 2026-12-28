<?php

namespace Tests\Feature\Exchange;

use App\Models\AuditLog;
use App\Models\Package;
use App\Models\User;
use App\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class ExportTest extends TestCase
{
    use CreatesExchange, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpExchange();
    }

    private function download(string $export, array $filters = [], ?User $user = null): TestResponse
    {
        return $this->actingAs($user ?? $this->owner)->get(route("exports.{$export}", $filters));
    }

    /** @return list<array<string, string>> */
    private function rows(string $export, array $filters = [], ?User $user = null): array
    {
        $response = $this->download($export, $filters, $user)->assertOk();
        $this->assertStringContainsString('text/csv', $response->headers->get('Content-Type'));
        $this->assertStringContainsString("attachment; filename={$export}-", $response->headers->get('Content-Disposition'));

        $handle = fopen('php://temp', 'r+');
        fwrite($handle, $response->streamedContent());
        rewind($handle);

        $headers = fgetcsv($handle, escape: '');
        $rows = [];

        while (($row = fgetcsv($handle, escape: '')) !== false) {
            $this->assertCount(count($headers), $row);
            $rows[] = array_combine($headers, $row);
        }

        fclose($handle);

        return $rows;
    }

    private function ids(string $export, array $filters = []): array
    {
        return array_map('intval', array_column($this->rows($export, $filters), 'id'));
    }

    private function invalid(string $export, array $filters, string $field): void
    {
        $this->download($export, $filters)
            ->assertRedirect(route('exports.index').'#export-'.$export)
            ->assertSessionHasErrorsIn($export, [$field]);
    }

    public function test_exports_page_shows_the_allowed_exports(): void
    {
        $this->actingAs($this->owner)->get(route('exports.index'))->assertOk()
            ->assertSee('Download subscribers CSV')
            ->assertSee('Download payments CSV')
            ->assertSee('Download sessions CSV');

        $this->actingAs($this->member('finance'))->get(route('exports.index'))->assertOk()
            ->assertSee('Download subscribers CSV')
            ->assertSee('Download payments CSV')
            ->assertDontSee('Download sessions CSV');
    }

    public function test_permissions_guard_every_export_route(): void
    {
        $support = $this->member('support');

        foreach (['index', 'subscribers', 'payments', 'sessions'] as $route) {
            $this->actingAs($support)->get(route("exports.{$route}"))->assertForbidden();
        }

        $this->download('sessions', [], $this->member('finance'))->assertForbidden();
        $this->assertSame(0, AuditLog::query()->where('action', 'like', 'export.%')->count());
    }

    public function test_downloads_require_password_confirmation(): void
    {
        foreach (['subscribers', 'payments', 'sessions'] as $export) {
            $this->actingAs($this->owner)->withoutPasswordConfirmation()
                ->get(route("exports.{$export}"))
                ->assertRedirect(route('password.confirm'));
        }
    }

    public function test_subscriber_export_leaves_out_passwords_and_escapes_formulas(): void
    {
        $router = $this->router('Edge');
        $subscriber = $this->subscriber([
            'name' => '=HYPERLINK("http://evil")',
            'access_password' => 'never-export-me',
            'mikrotik_device_id' => $router->id,
            'expires_at' => CarbonImmutable::parse('2027-01-01 21:00:00', 'UTC'),
        ]);
        $subscriber->package->delete();

        $raw = $this->download('subscribers')->assertOk()->streamedContent();
        $this->assertStringNotContainsString('never-export-me', $raw);
        $this->assertStringNotContainsString('password', $raw);
        $this->assertStringNotContainsString('router-secret', $raw);

        [$row] = $this->rows('subscribers');
        $this->assertSame('\'=HYPERLINK("http://evil")', $row['name']);
        $this->assertSame('Edge', $row['router']);
        $this->assertSame($subscriber->package->name, $row['package']);
        $this->assertSame('2027-01-02T00:00:00+03:00', $row['expires_at']);
    }

    public function test_subscriber_export_applies_the_list_filters(): void
    {
        $router = $this->router();
        $match = $this->subscriber(['name' => 'Filter Me', 'type' => 'hotspot', 'status' => 'paused', 'mikrotik_device_id' => $router->id]);
        $other = $this->subscriber(['name' => 'Another']);

        $this->assertSame([$other->id, $match->id], $this->ids('subscribers'));
        $this->assertSame([$match->id], $this->ids('subscribers', ['q' => 'filter me']));
        $this->assertSame([$match->id], $this->ids('subscribers', ['type' => 'hotspot']));
        $this->assertSame([$match->id], $this->ids('subscribers', ['status' => 'paused']));
        $this->assertSame([$match->id], $this->ids('subscribers', ['package_id' => $match->package_id]));
        $this->assertSame([$match->id], $this->ids('subscribers', ['mikrotik_device_id' => $router->id]));

        $filters = ['q' => 'filter', 'type' => 'hotspot', 'status' => 'paused', 'package_id' => $match->package_id, 'mikrotik_device_id' => $router->id];
        $this->actingAs($this->owner)->get(route('subscribers.index', $filters))
            ->assertSee(e(route('exports.subscribers', $filters)), false);
        $this->assertSame([$match->id], $this->ids('subscribers', $filters));
    }

    public function test_payment_export_applies_the_list_filters(): void
    {
        $subscriber = $this->subscriber(['name' => 'Payer One']);
        $match = $this->payment([
            'subscriber_id' => $subscriber->id,
            'status' => 'confirmed',
            'method' => 'mobile_money',
            'purpose' => 'installation',
            'provider' => 'simulator',
            'provider_reference' => 'gw-123',
            'receipt_number' => 'RCPT-1',
            'recorded_by' => $this->owner->id,
            'metadata' => ['raw' => 'gateway-payload-secret'],
            'checkout_url' => 'https://checkout.example/secret-link',
            'created_at' => CarbonImmutable::parse('2026-11-30 22:00:00', 'UTC'),
        ]);
        $other = $this->payment([
            'provider_reference' => 'internal-key',
            'created_at' => CarbonImmutable::parse('2026-11-30 20:00:00', 'UTC'),
        ]);

        $rows = $this->rows('payments');
        $this->assertSame('', $rows[0]['provider_reference']);
        $this->assertSame('gw-123', $rows[1]['provider_reference']);
        $this->assertSame('50000', $rows[1]['amount']);
        $this->assertSame('Payer One', $rows[1]['subscriber_name']);
        $this->assertSame($this->owner->name, $rows[1]['recorded_by']);

        $raw = $this->download('payments')->streamedContent();
        $this->assertStringNotContainsString('gateway-payload-secret', $raw);
        $this->assertStringNotContainsString('secret-link', $raw);

        $this->assertSame([$match->id], $this->ids('payments', ['q' => 'payer one']));
        $this->assertSame([$match->id], $this->ids('payments', ['q' => $match->reference]));
        $this->assertSame([$match->id], $this->ids('payments', ['status' => 'confirmed']));
        $this->assertSame([$match->id], $this->ids('payments', ['method' => 'mobile_money']));
        $this->assertSame([$match->id], $this->ids('payments', ['purpose' => 'installation']));
        $this->assertSame([$match->id], $this->ids('payments', ['provider' => 'simulator']));
        $this->assertSame([$match->id], $this->ids('payments', ['subscriber_id' => $subscriber->id]));
        // 22:00 UTC is the next day in Kampala.
        $this->assertSame([$match->id], $this->ids('payments', ['from' => '2026-12-01', 'to' => '2026-12-01']));
        $this->assertSame([$other->id], $this->ids('payments', ['to' => '2026-11-30']));

        $filters = ['q' => 'payer', 'status' => 'confirmed', 'method' => 'mobile_money', 'purpose' => 'installation',
            'provider' => 'simulator', 'subscriber_id' => $subscriber->id, 'from' => '2026-12-01', 'to' => '2026-12-01'];
        $this->actingAs($this->owner)->get(route('payments.index', $filters))
            ->assertSee(e(route('exports.payments', $filters)), false);
        $this->assertSame([$match->id], $this->ids('payments', $filters));
    }

    public function test_session_export_uses_the_date_range_and_filters(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-20 09:00:00', 'UTC'));

        $router = $this->router('North');
        $second = $this->router('South');
        $hotspot = $this->subscriber(['name' => 'Hotspot User', 'type' => 'hotspot']);
        $pppoe = $this->subscriber(['name' => 'Pppoe User']);

        $match = $this->networkSession($router, $hotspot, [
            'framed_ip' => '10.9.9.9',
            'started_at' => CarbonImmutable::parse('2026-12-10 08:00:00', 'UTC'),
            'last_update_at' => CarbonImmutable::parse('2026-12-10 09:00:00', 'UTC'),
            'stopped_at' => CarbonImmutable::parse('2026-12-10 09:00:00', 'UTC'),
        ]);
        $online = $this->networkSession($second, $pppoe);
        $old = $this->networkSession($second, $pppoe, ['started_at' => now()->subMonths(6), 'last_update_at' => now()->subMonths(6)]);
        $hotspot->delete();

        $this->assertSame([$online->id, $match->id], $this->ids('sessions'));
        $this->assertSame([$old->id, $online->id, $match->id], $this->ids('sessions', ['from' => '2026-01-01', 'to' => '2026-12-20']));

        $range = ['from' => '2026-12-01', 'to' => '2026-12-20'];
        $this->assertSame([$match->id], $this->ids('sessions', ['from' => '2026-12-10', 'to' => '2026-12-10']));
        $this->assertSame([$match->id], $this->ids('sessions', $range + ['q' => '10.9.9.9']));
        $this->assertSame([$match->id], $this->ids('sessions', $range + ['q' => 'hotspot user']));
        $this->assertSame([$match->id], $this->ids('sessions', $range + ['type' => 'hotspot']));
        $this->assertSame([$match->id], $this->ids('sessions', $range + ['mikrotik_device_id' => $router->id]));
        $this->assertSame([$match->id], $this->ids('sessions', $range + ['subscriber_id' => $hotspot->id]));

        [$row] = $this->rows('sessions', ['from' => '2026-12-10', 'to' => '2026-12-10']);
        $this->assertSame('Hotspot User', $row['subscriber_name']);
        $this->assertSame('North', $row['router']);
        $this->assertSame('3600', $row['duration_seconds']);
        $this->assertSame('6000', $row['total_bytes']);

        $this->invalid('sessions', ['from' => '2026-12-10', 'to' => '2026-12-01'], 'to');
        $this->invalid('sessions', ['from' => '2025-01-01', 'to' => '2026-12-01'], 'to');
    }

    public function test_exports_stay_inside_the_account(): void
    {
        $other = $this->makeAccount('Other');
        $foreign = $this->subscriber(['name' => 'Foreign Customer'], $other);
        $foreignRouter = $this->router('Foreign Router', [], $other);
        $this->payment(['subscriber_id' => $foreign->id], $other);
        $this->networkSession($foreignRouter, $foreign);
        $foreignPackage = $this->as($other, fn () => Package::factory()->create(['name' => 'Foreign Package']));

        $mine = $this->subscriber();
        $this->assertSame([$mine->id], $this->ids('subscribers'));
        $this->assertSame([], $this->ids('payments'));
        $this->assertSame([], $this->ids('sessions'));

        $this->invalid('subscribers', ['package_id' => $foreignPackage->id], 'package_id');
        $this->invalid('subscribers', ['mikrotik_device_id' => $foreignRouter->id], 'mikrotik_device_id');
        $this->invalid('payments', ['subscriber_id' => $foreign->id], 'subscriber_id');
        $this->invalid('sessions', ['subscriber_id' => $foreign->id], 'subscriber_id');
        $this->invalid('sessions', ['mikrotik_device_id' => $foreignRouter->id], 'mikrotik_device_id');

        $this->actingAs($this->owner)->get(route('exports.index'))
            ->assertDontSee('Foreign Customer')
            ->assertDontSee('Foreign Router')
            ->assertDontSee($foreignPackage->name);

        app(TenantContext::class)->set($other);
        $this->assertSame([$foreign->id], array_map('intval', array_column($this->rows('subscribers', [], $this->member('owner', $other)), 'id')));
    }

    public function test_invalid_filters_are_rejected_and_shown(): void
    {
        $this->invalid('subscribers', ['type' => 'nope'], 'type');
        $this->invalid('subscribers', ['package_id' => '99999999999999999999'], 'package_id');
        $this->invalid('payments', ['q' => ['x']], 'q');
        $this->invalid('payments', ['from' => 'yesterday'], 'from');

        $this->actingAs($this->owner)
            ->followingRedirects()
            ->get(route('exports.sessions', ['from' => '2026-12-10', 'to' => '2026-12-01', 'q' => 'kept']))
            ->assertOk()
            ->assertSee('The end date must be on or after the start date.')
            ->assertSee('value="kept"', false);
    }

    public function test_rows_stream_in_chunks_up_to_the_cap(): void
    {
        config(['exchange.exports.chunk_size' => 2, 'exchange.exports.max_rows' => 5]);

        $ids = collect(range(1, 5))->map(fn () => $this->payment()->id)->reverse()->values()->all();

        $selects = 0;
        DB::listen(function ($query) use (&$selects): void {
            if (str_contains($query->sql, '"payments"') && str_contains($query->sql, 'order by "payments"."id" desc')) {
                $selects++;
            }
        });

        $this->assertSame($ids, $this->ids('payments'));
        $this->assertSame(3, $selects);

        $this->payment();
        $this->invalid('payments', [], 'export');
        $this->assertSame(1, AuditLog::query()->where('action', 'export.payments')->count());
    }

    public function test_each_export_is_audited(): void
    {
        $this->subscriber(['name' => 'Audited']);

        $this->rows('subscribers', ['q' => 'audited']);
        $this->rows('payments');
        $this->rows('sessions');

        $entry = AuditLog::query()->where('action', 'export.subscribers')->sole();
        $this->assertSame($this->owner->id, (int) $entry->user_id);
        $this->assertSame(['q' => 'audited'], $entry->context['filters']);
        $this->assertSame(1, $entry->context['rows']);

        $this->assertSame(1, AuditLog::query()->where('action', 'export.payments')->count());
        $sessions = AuditLog::query()->where('action', 'export.sessions')->sole();
        $this->assertArrayHasKey('from', $sessions->context['filters']);
        $this->assertArrayHasKey('to', $sessions->context['filters']);
    }
}
