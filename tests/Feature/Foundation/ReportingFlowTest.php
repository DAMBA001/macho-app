<?php

namespace Tests\Feature\Foundation;

use App\Models\LedgerEntry;
use App\Models\Payment;
use App\Models\Subscriber;
use App\Models\SubscriberImport;
use App\Services\Developer\ApiAbilities;
use App\Services\Imports\ImportCsv;
use App\Support\Money;
use App\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Portal\BuildsPortal;
use Tests\TestCase;

class ReportingFlowTest extends TestCase
{
    use BuildsPortal, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpPortal();
    }

    public function test_imported_subscribers_pay_and_dashboard_revenue_matches_the_ledger(): void
    {
        Storage::fake('local');
        $owner = $this->member();

        $this->actingAs($owner)->get(route('subscribers.index'))->assertOk()
            ->assertSee(route('imports.create'), false)
            ->assertSee(route('exports.subscribers'), false);

        $csv = implode(',', ImportCsv::COLUMNS)."\npppoe,Brian Okello,brian,secret-pass,+256700765432,,,Home 10,,\n";
        $this->post(route('imports.store'), ['file' => UploadedFile::fake()->createWithContent('customers.csv', $csv)])->assertSessionHasNoErrors();
        $import = SubscriberImport::query()->sole();
        $this->get(route('imports.show', $import))->assertOk()->assertSee('Brian Okello');
        $this->post(route('imports.confirm', $import))->assertRedirect(route('imports.show', $import));
        $this->assertSame(SubscriberImport::COMPLETED, $import->fresh()->status);
        $brian = Subscriber::query()->where('username', 'brian')->sole();

        foreach ([[$brian, '50000'], [$this->subscriber, '20000']] as [$subscriber, $amount]) {
            $this->post(route('payments.store'), [
                'method' => 'cash', 'purpose' => 'renewal', 'subscriber_id' => $subscriber->id,
                'amount' => $amount, 'renews_service' => 1,
            ])->assertSessionHasNoErrors();
        }

        $reversed = Payment::query()->where('subscriber_id', $this->subscriber->id)->sole();
        $this->post(route('payments.reverse', $reversed), ['reason' => 'Entered twice'])->assertSessionHas('success');

        $ledger = (int) LedgerEntry::query()->sum('amount_minor');
        $this->assertSame(50000, $ledger);

        $this->getJson(route('analytics.dashboard'))->assertOk()
            ->assertJsonPath('figures.revenue_today.value', $ledger)
            ->assertJsonPath('figures.revenue_month.value', $ledger);
        $this->get(route('dashboard'))->assertOk()->assertSee((new Money($ledger, 'UGX'))->format());
        $this->get(route('analytics.index'))->assertOk()->assertSee('Home 10');

        $this->get(route('search.index', ['q' => 'Brian']))->assertOk()->assertSee(route('subscribers.show', $brian), false);
        $this->get(route('subscribers.show', [$brian, 'tab' => 'payments']))->assertOk()->assertSee('UGX 50,000');

        $export = $this->get(route('exports.subscribers', ['q' => 'brian']))->assertOk()->streamedContent();
        $this->assertStringContainsString('Brian Okello', $export);
        $this->assertStringNotContainsString('secret-pass', $export);

        $this->get(route('audit.index', ['action' => 'import.completed']))->assertOk()->assertSee('import.completed');
    }

    public function test_an_api_token_reads_only_its_own_workspace(): void
    {
        $owner = $this->member();
        $other = $this->workspace('Other ISP');
        $stranger = $this->customer($other, ['username' => 'stranger', 'name' => 'Stranger']);
        $payment = $this->as($other, fn () => Payment::factory()->confirmed()->create(['subscriber_id' => $stranger->id]));

        $this->actingAs($owner)->post(route('developer.tokens.store'), [
            'name' => 'Reporting', 'abilities' => array_keys(ApiAbilities::all()),
        ])->assertRedirect(route('developer.index'));
        $token = Crypt::decryptString(session('developer.one_time_secret.value'));

        $this->newBrowser();

        $records = [
            'subscribers' => [$this->subscriber->id, $stranger->id],
            'packages' => [$this->package->id, $stranger->package_id],
        ];

        foreach ($records as $resource => [$own, $foreign]) {
            $this->api($resource, $token)->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $own);
            $this->api("{$resource}/{$foreign}", $token)->assertNotFound();
        }

        $this->api('payments', $token)->assertOk()->assertJsonCount(0, 'data');
        $this->api("payments/{$payment->id}", $token)->assertNotFound();
    }

    private function api(string $path, string $token): TestResponse
    {
        app(TenantContext::class)->set(null);

        return $this->get('/api/v1/'.$path, ['Authorization' => 'Bearer '.$token]);
    }
}
