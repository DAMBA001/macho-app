<?php

namespace Tests\Feature\EndToEnd;

use App\Models\AccessPoint;
use App\Models\AuditLog;
use App\Models\Chain;
use App\Models\Equipment;
use App\Models\Expense;
use App\Models\Invoice;
use App\Models\Lead;
use App\Models\LedgerEntry;
use App\Models\Message;
use App\Models\NetworkSession;
use App\Models\RouterBackup;
use App\Models\RouterOperation;
use App\Models\ScanResult;
use App\Models\SubscriberImport;
use App\Models\Ticket;
use App\Models\Voucher;
use App\Models\Webhook;
use App\Services\Developer\ApiAbilities;
use App\Services\Developer\HostResolver;
use App\Services\Developer\WebhookEvents;
use App\Services\Imports\ImportCsv;
use App\Services\Network\OutageCompensation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class TenantIsolationTest extends TestCase
{
    use DrivesOperator, RefreshDatabase;

    protected bool $subscribeNewAccounts = false;

    private array $alpha;

    private array $beta;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpOperator();
        Storage::fake('local');
        $this->app->instance(HostResolver::class, new class extends HostResolver
        {
            public function resolve(string $host): array
            {
                return ['93.184.216.34'];
            }
        });

        $this->alpha = $this->populate('Alpha', '50000');
        $this->beta = $this->populate('Beta', '70000');
    }

    public function test_console_records_are_hidden_from_the_other_workspace(): void
    {
        $this->assertEveryShowRouteIsCovered();

        $this->enter($this->alpha);
        foreach ($this->consoleRecords($this->alpha) as $name => $parameters) {
            $status = $this->get(route($name, $parameters))->getStatusCode();
            $this->assertSame(200, $status, "{$name} should open the workspace's own record.");
        }

        foreach ([[$this->alpha, $this->beta], [$this->beta, $this->alpha]] as [$mine, $theirs]) {
            $this->enter($mine);

            foreach ($this->consoleRecords($theirs) as $name => $parameters) {
                $this->assertHidden($this->get(route($name, $parameters)), $name);
            }

            // A foreign child record under the workspace's own router.
            $this->assertHidden($this->get(route('routers.compensation.show', [$mine['router'], $theirs['compensation']])), 'routers.compensation.show');
            $this->assertHidden($this->get(route('routers.backups.download', [$mine['router'], $theirs['backup']])), 'routers.backups.download');

            $this->assertHidden($this->post(route('sessions.disconnect', $theirs['session'])), 'sessions.disconnect');
            $this->assertNull($this->as($theirs['account'], fn () => NetworkSession::query()->findOrFail($theirs['session'])->stopped_at));
        }
    }

    public function test_lists_search_exports_and_figures_show_only_the_own_workspace(): void
    {
        foreach ([[$this->alpha, $this->beta], [$this->beta, $this->alpha]] as [$mine, $theirs]) {
            $this->enter($mine);

            $pages = [
                'packages.index' => 'Fibre',
                'subscribers.index' => 'Customer',
                'routers.index' => 'Tower',
                'sessions.index' => 'user',
                'vouchers.index' => 'Batch',
                'tickets.index' => 'Ticket',
                'leads.index' => 'Lead',
                'expenses.index' => 'Expense',
                'equipment.index' => 'Equipment',
                'developer.index' => 'Webhook',
                'payments.index' => 'Customer',
                'invoices.index' => 'Customer',
                'analytics.index' => 'Fibre',
            ];

            foreach ($pages as $name => $label) {
                $this->get(route($name))->assertOk()
                    ->assertSee($this->label($mine['tag'], $label))
                    ->assertDontSee($this->label($theirs['tag'], $label));
            }

            $this->get(route('search.index', ['q' => $theirs['tag']]))->assertOk()
                ->assertDontSee(route('subscribers.show', $theirs['subscriber']), false);

            foreach (['subscribers', 'payments', 'sessions'] as $export) {
                $csv = $this->get(route('exports.'.$export))->assertOk()->streamedContent();
                $this->assertStringContainsString(strtolower($mine['tag']), strtolower($csv), $export);
                $this->assertStringNotContainsString(strtolower($theirs['tag']), strtolower($csv), $export);
            }

            $ledger = $this->as($mine['account'], fn () => (int) LedgerEntry::query()->sum('amount_minor'));
            $this->getJson(route('analytics.dashboard'))->assertOk()->assertJsonPath('figures.revenue_today.value', $ledger);
        }
    }

    public function test_customer_portal_records_are_hidden_from_the_other_workspace(): void
    {
        foreach ([[$this->alpha, $this->beta], [$this->beta, $this->alpha]] as [$mine, $theirs]) {
            $this->leaveConsole();
            $this->post($this->url('login.store', [], $mine['account']), [
                'username' => $theirs['customer']->username,
                'password' => $theirs['customer']->access_password,
            ])->assertSessionHasErrors();

            $this->signIn($mine['customer'], $mine['account']);

            foreach ($this->portalRecords($mine) as $name => $parameters) {
                $this->assertSame(200, $this->get($this->portalUrl($mine, $name, $parameters))->getStatusCode(), $name);
            }

            foreach ($this->portalRecords($theirs) as $name => $parameters) {
                $this->assertHidden($this->get($this->portalUrl($mine, $name, $parameters)), $name);
            }

            // The portal session of one workspace does not carry into the other.
            $this->get($this->url('home', [], $theirs['account']))->assertRedirect($this->url('login', [], $theirs['account']));
        }
    }

    public function test_api_records_are_hidden_from_the_other_workspace(): void
    {
        foreach ([[$this->alpha, $this->beta], [$this->beta, $this->alpha]] as [$mine, $theirs]) {
            $this->leaveConsole();
            $headers = ['Authorization' => 'Bearer '.$mine['token'], 'Accept' => 'application/json'];

            foreach ($this->apiRecords($mine) as $name => $id) {
                $this->get(route($name, $id), $headers)->assertOk()->assertJsonPath('data.id', $id);
            }

            foreach ($this->apiRecords($theirs) as $name => $id) {
                $this->assertHidden($this->get(route($name, $id), $headers), $name);
            }
        }
    }

    public function test_captive_portal_and_radius_stay_inside_one_workspace(): void
    {
        foreach ([[$this->alpha, $this->beta], [$this->beta, $this->alpha]] as [$mine, $theirs]) {
            $this->leaveConsole();
            $captive = fn (int $router, string $name = 'show', array $extra = []) => route('captive.'.$name, ['slug' => $mine['account']->slug, 'router' => $router] + $extra);

            $this->assertHidden($this->get($captive($theirs['router'])), 'captive.show');

            $this->get($captive($mine['router']))->assertOk()
                ->assertSee($mine['tag'].' Wi-Fi')
                ->assertDontSee($theirs['tag'].' Wi-Fi');
            $this->post($captive($mine['router'], 'purchase'), ['package_id' => $theirs['wifi'], 'phone' => '0700555111'])->assertSessionHasErrors();
            $this->post($captive($mine['router'], 'voucher'), ['code' => $theirs['code']])->assertSessionHasErrors('code');

            $page = $this->post($captive($mine['router'], 'purchase'), ['package_id' => $mine['wifi'], 'phone' => '0700555111'])
                ->assertSessionHasNoErrors()->headers->get('Location');
            $this->get($page)->assertOk();
            $purchase = Str::afterLast($page, '/');

            $this->assertHidden($this->get(route('captive.purchase.show', [
                'slug' => $theirs['account']->slug, 'router' => $theirs['router'], 'purchase' => $purchase,
            ])), 'captive.purchase.show');

            $this->radius('authorize', [
                'User-Name' => $theirs['customer']->username,
                'User-Password' => $theirs['customer']->access_password,
                'Service-Type' => 'Framed-User',
            ], $mine['device'])->assertUnauthorized();
        }
    }

    private function assertEveryShowRouteIsCovered(): void
    {
        $covered = [
            ...array_keys($this->consoleRecords($this->alpha)),
            ...array_keys($this->portalRecords($this->alpha)),
            ...array_keys($this->apiRecords($this->alpha)),
            'captive.show',
            'captive.purchase.show',
            // These take no record of another workspace: one is the signed-in
            // user's own page and the other is opened with a secret invitation token.
            'two-factor.show',
            'staff.invitations.show',
        ];

        $registered = collect(Route::getRoutes()->getRoutes())
            ->map(fn ($route) => (string) $route->getName())
            ->filter(fn (string $name) => str_ends_with($name, '.show') && ! str_starts_with($name, 'platform.'))
            ->values()->all();

        $this->assertSame([], array_values(array_diff($registered, $covered)), 'Add the new show route to TenantIsolationTest.');
    }

    private function populate(string $tag, string $price): array
    {
        $this->registerOperator($tag.' Networks');
        $this->package = $this->createPackage(['name' => $tag.' Fibre', 'price' => $price]);
        $wifi = $this->createPackage(['name' => $tag.' Wi-Fi', 'type' => 'hotspot', 'price' => '1500']);
        $this->connectRouter(['pppoe', 'hotspot']);
        $this->patch(route('routers.update', $this->device), ['name' => $tag.' Tower'])->assertSessionHas('success');
        $this->subscriber = $this->createSubscriber(['name' => $tag.' Customer', 'username' => strtolower($tag).'user']);

        $payment = $this->startPayment($this->subscriber, $price);
        $this->simulatorCallback($payment)()->assertSuccessful();
        $this->accounting($this->subscriber, 'Start')->assertNoContent();

        $this->post(route('invoices.renewal'), ['renewal_account_number' => $this->subscriber->account_number])->assertSessionHas('success');
        $this->post(route('vouchers.store'), [
            'package_id' => $wifi->id, 'name' => $tag.' Batch', 'quantity' => 1, 'code_type' => 'alphanumeric', 'length' => 8,
        ])->assertSessionHasNoErrors();
        $this->post(route('tickets.store'), ['subscriber_id' => $this->subscriber->id, 'subject' => $tag.' Ticket'])->assertSessionHasNoErrors();
        $this->post(route('leads.store'), ['name' => $tag.' Lead', 'phone' => '0700765432'])->assertSessionHasNoErrors();

        $csv = implode(',', ImportCsv::COLUMNS)."\npppoe,{$tag} Import,{$tag}import,secret-pass,+256700765432,,,{$tag} Fibre,,\n";
        $this->post(route('imports.store'), ['file' => UploadedFile::fake()->createWithContent('customers.csv', $csv)])->assertSessionHasNoErrors();

        $this->post(route('routers.backups.store', $this->device))->assertSessionHas('success');
        $review = $this->post(route('routers.compensation.preview', $this->device), [
            'subscriber_ids' => [$this->subscriber->id], 'minutes' => 30, 'note' => 'Outage',
        ])->assertSessionHasNoErrors()->headers->get('Location');
        $this->post($review)->assertSessionHas('success');

        $this->post(route('developer.webhooks.store'), [
            'name' => $tag.' Webhook', 'url' => 'https://hooks.example.com/macho', 'events' => [WebhookEvents::PAYMENT_CONFIRMED],
        ])->assertSessionHasNoErrors();
        $this->post(route('developer.tokens.store'), ['name' => $tag.' Token', 'abilities' => array_keys(ApiAbilities::all())])->assertSessionHasNoErrors();
        $token = Crypt::decryptString(session('developer.one_time_secret.value'));

        return $this->as($this->account, function () use ($tag, $wifi, $payment, $token) {
            $site = $this->device->site_id;
            $network = ['site_id' => $site, 'mikrotik_device_id' => $this->device->id];
            $voucher = Voucher::query()->sole();

            return [
                'tag' => $tag,
                'account' => $this->account,
                'owner' => $this->owner,
                'device' => $this->device,
                'customer' => $this->subscriber->fresh(),
                'token' => $token,
                'code' => $voucher->code,
                'wifi' => $wifi->id,
                'package' => $this->package->id,
                'router' => $this->device->id,
                'subscriber' => $this->subscriber->id,
                'payment' => $payment->id,
                'session' => NetworkSession::query()->sole()->id,
                'message' => Message::query()->where('event', 'payment_received')->sole()->id,
                'invoice' => Invoice::query()->sole()->id,
                'voucher' => $voucher->id,
                'batch' => $voucher->voucher_batch_id,
                'ticket' => Ticket::query()->sole()->id,
                'lead' => Lead::query()->sole()->id,
                'import' => SubscriberImport::query()->sole()->id,
                'backup' => RouterBackup::query()->sole()->id,
                'compensation' => RouterOperation::query()->where('operation', OutageCompensation::OPERATION)->sole()->id,
                'webhook' => Webhook::query()->sole()->id,
                'audit' => AuditLog::query()->latest('id')->firstOrFail()->id,
                'expense' => Expense::factory()->create(['description' => $tag.' Expense'])->id,
                'equipment' => Equipment::factory()->create(['name' => $tag.' Equipment'])->id,
                'site' => $site,
                'accessPoint' => AccessPoint::query()->create($network + [
                    'name' => $tag.' AP', 'mac_address' => 'AA:BB:CC:00:00:01', 'status' => 'online', 'confirmed' => true,
                ])->id,
                'chain' => Chain::query()->create($network + ['name' => $tag.' Chain', 'status' => 'active'])->id,
                'scan' => ScanResult::query()->create($network + [
                    'scan_type' => 'manual_scan', 'scan_status' => 'success', 'started_at' => now(), 'finished_at' => now(),
                ])->id,
            ];
        });
    }

    /** Console pages that show one record. */
    private function consoleRecords(array $w): array
    {
        return [
            'audit.show' => $w['audit'],
            'team.members.show' => $w['owner']->id,
            'packages.edit' => $w['package'],
            'packages.archive' => $w['package'],
            'subscribers.show' => $w['subscriber'],
            'subscribers.edit' => $w['subscriber'],
            'subscribers.statement' => [$w['subscriber'], 'from' => now()->subDays(2)->toDateString(), 'to' => now()->addDay()->toDateString()],
            'routers.show' => $w['router'],
            'routers.logs' => $w['router'],
            'routers.backups.download' => [$w['router'], $w['backup']],
            'routers.compensation.create' => $w['router'],
            'routers.compensation.show' => [$w['router'], $w['compensation']],
            'payments.show' => $w['payment'],
            'messages.show' => $w['message'],
            'invoices.show' => $w['invoice'],
            'invoices.pdf' => $w['invoice'],
            'receipts.show' => $w['payment'],
            'receipts.pdf' => $w['payment'],
            'hotspot.login-page' => $w['router'],
            'vouchers.batches.show' => $w['batch'],
            'vouchers.batches.print' => $w['batch'],
            'vouchers.show' => $w['voucher'],
            'tickets.show' => $w['ticket'],
            'leads.show' => $w['lead'],
            'leads.edit' => $w['lead'],
            'expenses.show' => $w['expense'],
            'expenses.edit' => $w['expense'],
            'equipment.show' => $w['equipment'],
            'equipment.edit' => $w['equipment'],
            'imports.show' => $w['import'],
            'imports.progress' => $w['import'],
            'developer.webhooks.show' => $w['webhook'],
            'developer.webhooks.edit' => $w['webhook'],
            'sites.show' => $w['site'],
            'sites.edit' => $w['site'],
            'mikrotik-devices.create' => $w['site'],
            'mikrotik-devices.edit' => [$w['site'], $w['router']],
            'access-points.show' => $w['accessPoint'],
            'chains.show' => $w['chain'],
            'chains.edit' => $w['chain'],
            'scan-results.show' => $w['scan'],
        ];
    }

    private function portalRecords(array $w): array
    {
        return [
            'portal.payments.show' => ['payment' => $w['payment']],
            'portal.payments.status' => ['payment' => $w['payment']],
            'portal.invoices.show' => ['invoice' => $w['invoice']],
            'portal.invoices.pdf' => ['invoice' => $w['invoice']],
            'portal.receipts.show' => ['payment' => $w['payment']],
            'portal.receipts.pdf' => ['payment' => $w['payment']],
            'portal.tickets.show' => ['ticket' => $w['ticket']],
        ];
    }

    private function apiRecords(array $w): array
    {
        return [
            'api.v1.subscribers.show' => $w['subscriber'],
            'api.v1.packages.show' => $w['package'],
            'api.v1.payments.show' => $w['payment'],
        ];
    }

    private function portalUrl(array $w, string $name, array $parameters): string
    {
        return $this->url(Str::after($name, 'portal.'), $parameters, $w['account']);
    }

    private function enter(array $w): void
    {
        $this->owner = $w['owner'];
        $this->account = $w['account'];
        $this->returnToConsole();
    }

    private function label(string $tag, string $label): string
    {
        return $label === 'user' ? strtolower($tag).'user' : "{$tag} {$label}";
    }

    private function assertHidden(TestResponse $response, string $name): void
    {
        $status = $response->getStatusCode();
        $this->assertContains($status, [403, 404], "{$name} returned {$status} for another workspace's record.");
    }
}
