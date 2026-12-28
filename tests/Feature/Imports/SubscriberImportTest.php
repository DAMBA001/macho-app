<?php

namespace Tests\Feature\Imports;

use App\Enums\Permission;
use App\Enums\SubscriberType;
use App\Jobs\Imports\PruneSubscriberImports;
use App\Jobs\Imports\RunSubscriberImport;
use App\Models\Account;
use App\Models\AuditLog;
use App\Models\MikrotikDevice;
use App\Models\Package;
use App\Models\Site;
use App\Models\Subscriber;
use App\Models\SubscriberImport;
use App\Models\User;
use App\Services\Imports\ImportCsv;
use App\Services\Imports\SubscriberImporter;
use App\Tenancy\TenantContext;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class SubscriberImportTest extends TestCase
{
    use RefreshDatabase;

    private Account $account;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        $this->account = Account::query()->create(['company_name' => 'Acme', 'timezone' => 'Africa/Kampala', 'country_code' => 'UG']);
        $this->owner = $this->member($this->account);
        app(TenantContext::class)->set($this->account);
    }

    public function test_every_route_requires_the_import_permission(): void
    {
        $routes = collect(Route::getRoutes())->filter(fn ($route) => str_starts_with((string) $route->getName(), 'imports.'));
        $this->assertCount(7, $routes);
        $this->assertSame('imports', Route::getRoutes()->getByName('imports.create')->uri());

        foreach ($routes as $route) {
            $this->assertContains('can:subscribers.import', $route->gatherMiddleware(), $route->getName());
        }

        $this->assertContains('reconfirm', Route::getRoutes()->getByName('imports.confirm')->gatherMiddleware());
    }

    public function test_staff_without_permission_are_refused(): void
    {
        $import = $this->upload([$this->row()]);

        foreach (['finance', 'support', 'sales', 'technician', 'viewer'] as $role) {
            $this->actingAs($this->member($this->account, $role));
            $this->get(route('imports.create'))->assertForbidden();
            $this->get(route('imports.template'))->assertForbidden();
            $this->post(route('imports.store'), ['file' => $this->file([$this->row()])])->assertForbidden();
            $this->get(route('imports.show', $import))->assertForbidden();
            $this->get(route('imports.progress', $import))->assertForbidden();
            $this->post(route('imports.confirm', $import))->assertForbidden();
            $this->delete(route('imports.destroy', $import))->assertForbidden();
        }

        $this->assertSame(SubscriberImport::PREVIEW, $import->fresh()->status);
        $this->actingAs($this->member($this->account, 'admin'))->get(route('imports.create'))->assertOk();
    }

    public function test_guests_are_sent_to_sign_in(): void
    {
        app(TenantContext::class)->set(null);
        $this->get(route('imports.create'))->assertRedirect(route('login'));
    }

    public function test_another_account_cannot_reach_an_import(): void
    {
        $import = $this->upload([$this->row()]);
        $other = app(TenantContext::class)->acrossAccounts(fn () => Account::query()->create(['company_name' => 'Other']));
        app(TenantContext::class)->set($other);

        $this->actingAs($this->member($other));
        $this->get(route('imports.create'))->assertOk()->assertDontSee('customers.csv');
        $this->get(route('imports.show', $import))->assertNotFound();
        $this->get(route('imports.progress', $import))->assertNotFound();
        $this->post(route('imports.confirm', $import))->assertNotFound();
        $this->delete(route('imports.destroy', $import))->assertNotFound();

        (new RunSubscriberImport($other->id, $import->id))->handle(app(TenantContext::class), app(SubscriberImporter::class));

        app(TenantContext::class)->set($this->account);
        $this->assertSame(SubscriberImport::PREVIEW, $import->fresh()->status);
        $this->assertSame(0, Subscriber::query()->count());
    }

    public function test_the_page_and_template(): void
    {
        $this->actingAs($this->owner)->get(route('subscribers.index'))->assertSee(route('imports.create'));
        $this->get(route('imports.create'))->assertOk()->assertSee('No imports yet')->assertSee('Download template');

        $response = $this->get(route('imports.template'))->assertOk();
        $this->assertStringContainsString('attachment', $response->headers->get('Content-Disposition'));
        $this->assertSame(
            'type,name,username,password,phone,email,address,package,router,expires_at',
            trim($response->getContent()),
        );
    }

    public function test_preview_shows_valid_rows_and_errors_without_creating_subscribers(): void
    {
        Package::factory()->create(['name' => 'Home 10']);
        $this->router($this->account, 'Main Router');

        $import = $this->upload([
            $this->row(['package' => 'home 10', 'router' => 'Main Router', 'expires_at' => '2027-02-01 12:00']),
            $this->row(['username' => 'bad', 'name' => '', 'email' => 'nope', 'package' => 'Missing', 'router' => 'Nowhere', 'expires_at' => '2027-02-30']),
        ]);

        $this->assertSame(0, Subscriber::query()->count());

        $response = $this->get(route('imports.show', $import))->assertOk()
            ->assertSee('Import 1 subscriber')
            ->assertSee('Valid')
            ->assertSee('Name is required.')
            ->assertSee('Email is not a valid email address.')
            ->assertSee('No live or hidden package is named Missing.')
            ->assertSee('No router is named Nowhere.')
            ->assertSee('Expiry must be a date')
            ->assertSee('macho-table-stacked', false)
            ->assertDontSee('s3cret-pass');

        $this->assertSame(1, $response->viewData('valid'));
        $this->assertSame(1, $response->viewData('invalid'));
        $this->assertArrayNotHasKey('attributes', $response->viewData('rows')[0]);

        $this->assertCount(1, $this->get(route('imports.show', [$import, 'rows' => 'invalid']))->viewData('rows'));
        $this->assertSame(2, $this->get(route('imports.show', [$import, 'rows' => 'valid']))->viewData('rows')[0]['row']);
    }

    public function test_confirmed_import_creates_subscribers_and_deletes_the_file(): void
    {
        $package = Package::factory()->hidden()->create(['name' => 'Home 10']);
        $router = $this->router($this->account, 'Main Router');

        $import = $this->upload([
            $this->row(['package' => 'Home 10', 'router' => 'main router', 'expires_at' => '2027-02-01 12:00', 'phone' => '0700123456']),
            $this->row(['type' => 'Hotspot', 'name' => 'Second', 'username' => '', 'password' => '', 'phone' => '', 'email' => '', 'address' => '']),
            $this->row(['username' => 'broken', 'type' => 'fibre']),
        ]);
        $path = $import->path;

        $this->post(route('imports.confirm', $import))->assertRedirect(route('imports.show', $import));
        $import->refresh();

        $this->assertSame(SubscriberImport::COMPLETED, $import->status);
        $this->assertSame(2, $import->created_rows);
        $this->assertSame(0, $import->failed_rows);
        $this->assertSame(1, $import->skipped_rows);
        $this->assertNull($import->path);
        Storage::disk('local')->assertMissing($path);

        $first = Subscriber::query()->where('username', 'jane')->firstOrFail();
        $this->assertSame(SubscriberType::Pppoe, $first->type);
        $this->assertSame('s3cret-pass', $first->access_password);
        $this->assertSame('+256700123456', $first->phone);
        $this->assertSame('jane@example.com', $first->email);
        $this->assertSame('Plot 4', $first->address);
        $this->assertSame($package->id, $first->package_id);
        $this->assertSame($router->id, $first->mikrotik_device_id);
        $this->assertSame('2027-02-01 09:00:00', $first->expires_at->utc()->format('Y-m-d H:i:s'));

        $second = Subscriber::query()->where('name', 'Second')->firstOrFail();
        $this->assertSame(SubscriberType::Hotspot, $second->type);
        $this->assertNotEmpty($second->username);
        $this->assertNotEmpty($second->access_password);
        $this->assertNotNull($second->expires_at);
        $this->assertTrue($second->expires_at->lessThanOrEqualTo(now()));

        $this->get(route('imports.show', $import))->assertOk()
            ->assertSee('Import summary')->assertSee('Rows not imported')->assertSee('broken');

        foreach (['import.previewed', 'import.started', 'import.completed'] as $action) {
            $this->assertTrue(AuditLog::query()->where('action', $action)->where('subject_id', $import->id)->exists(), $action);
        }
    }

    public function test_date_only_expiry_uses_the_workspace_timezone(): void
    {
        $this->account->update(['timezone' => 'America/New_York']);
        $import = $this->upload([$this->row(['expires_at' => '2027-01-15'])]);
        $this->post(route('imports.confirm', $import));

        $this->assertSame('2027-01-15 05:00:00', Subscriber::query()->firstOrFail()->expires_at->utc()->format('Y-m-d H:i:s'));
    }

    public function test_packages_and_routers_are_matched_within_the_account(): void
    {
        $other = app(TenantContext::class)->acrossAccounts(fn () => Account::query()->create(['company_name' => 'Other']));
        app(TenantContext::class)->runAs($other, fn () => Package::factory()->create(['account_id' => $other->id, 'name' => 'Foreign']));
        $this->router($other, 'Foreign Router');

        Package::factory()->off()->create(['name' => 'Off Plan']);
        Package::factory()->create(['name' => 'Old Plan'])->delete();
        Package::factory()->hotspot()->create(['name' => 'Daily']);
        Package::factory()->create(['name' => 'Twin']);
        Package::factory()->create(['name' => 'Twin']);
        $limited = Package::factory()->create(['name' => 'Limited']);
        $limited->routers()->attach($this->router($this->account, 'North')->id);
        $this->router($this->account, 'South');

        $errors = $this->errorsFor([
            $this->row(['username' => 'a', 'package' => 'Foreign']),
            $this->row(['username' => 'b', 'router' => 'Foreign Router']),
            $this->row(['username' => 'c', 'package' => 'Off Plan']),
            $this->row(['username' => 'd', 'package' => 'Old Plan']),
            $this->row(['username' => 'e', 'package' => 'Daily']),
            $this->row(['username' => 'f', 'package' => 'Twin']),
            $this->row(['username' => 'g', 'package' => 'Limited']),
            $this->row(['username' => 'h', 'package' => 'Limited', 'router' => 'South']),
            $this->row(['username' => 'i', 'package' => 'Limited', 'router' => 'North']),
        ]);

        $this->assertStringContainsString('No live or hidden package', $errors[0]);
        $this->assertStringContainsString('No router', $errors[1]);
        $this->assertStringContainsString('No live or hidden package', $errors[2]);
        $this->assertStringContainsString('No live or hidden package', $errors[3]);
        $this->assertStringContainsString('does not support', $errors[4]);
        $this->assertStringContainsString('More than one package', $errors[5]);
        $this->assertStringContainsString('limited to some routers', $errors[6]);
        $this->assertStringContainsString('not available on router', $errors[7]);
        $this->assertSame('', $errors[8]);
    }

    public function test_duplicate_and_existing_usernames_are_rejected(): void
    {
        Subscriber::factory()->create(['username' => 'Taken']);
        Subscriber::factory()->create(['username' => 'gone'])->delete();
        $other = app(TenantContext::class)->acrossAccounts(fn () => Account::query()->create(['company_name' => 'Other']));
        app(TenantContext::class)->runAs($other, fn () => Subscriber::factory()->create(['account_id' => $other->id, 'username' => 'elsewhere']));

        $errors = $this->errorsFor([
            $this->row(['username' => 'dup']),
            $this->row(['username' => 'DUP']),
            $this->row(['username' => 'taken']),
            $this->row(['username' => 'gone']),
            $this->row(['username' => 'elsewhere']),
            $this->row(['username' => '123']),
            $this->row(['username' => 'has space']),
        ]);

        $this->assertStringContainsString('repeated in this file (rows 2, 3)', $errors[0]);
        $this->assertStringContainsString('repeated in this file', $errors[1]);
        $this->assertStringContainsString('already in use', $errors[2]);
        $this->assertStringContainsString('already in use', $errors[3]);
        $this->assertSame('', $errors[4]);
        $this->assertSame('', $errors[5]);
        $this->assertStringContainsString('may contain only', $errors[6]);
    }

    public function test_field_rules(): void
    {
        $errors = $this->errorsFor([
            $this->row(['username' => 'a', 'type' => 'binding']),
            $this->row(['username' => 'b', 'password' => 'abc']),
            $this->row(['username' => 'c', 'phone' => '12']),
            $this->row(['username' => 'd', 'expires_at' => 'tomorrow']),
            $this->row(['username' => 'e', 'type' => '']),
        ]);

        $this->assertStringContainsString('bindings', $errors[0]);
        $this->assertStringContainsString('between 4 and 64', $errors[1]);
        $this->assertStringNotContainsString('abc', $errors[1]);
        $this->assertStringContainsString('Phone:', $errors[2]);
        $this->assertStringContainsString('Expiry must be a date', $errors[3]);
        $this->assertStringContainsString('Type is required', $errors[4]);
    }

    public function test_expiry_needs_the_change_expiry_permission(): void
    {
        Gate::before(fn ($user, $ability) => $ability === Permission::SubscribersChangeExpiry->value ? false : null);

        $errors = $this->errorsFor([
            $this->row(['expires_at' => '2027-01-01']),
            $this->row(['username' => 'other']),
        ]);

        $this->assertStringContainsString('permission to set an expiry', $errors[0]);
        $this->assertSame('', $errors[1]);
    }

    public function test_invalid_files_are_refused(): void
    {
        $header = implode(',', ImportCsv::COLUMNS);
        $cases = [
            '' => 'empty',
            "name,username\nJane,jane\n" => 'missing',
            $header.",extra\n" => 'unknown columns',
            $header.",name\n" => 'repeats',
            str_replace(',', ';', $header)."\n" => 'commas',
            $header."\n" => 'no subscriber rows',
            $header."\n\xFF\xFE\n" => 'UTF-8',
        ];

        $this->actingAs($this->owner);

        foreach ($cases as $contents => $message) {
            $this->post(route('imports.store'), ['file' => UploadedFile::fake()->createWithContent('a.csv', $contents)])
                ->assertSessionHasErrors('file');
            $this->assertStringContainsString($message, session('errors')->first('file'));
        }

        $this->post(route('imports.store'), ['file' => UploadedFile::fake()->createWithContent('a.xlsx', 'x')])
            ->assertSessionHasErrors('file');

        $this->assertSame(0, SubscriberImport::query()->count());
        $this->assertSame([], Storage::disk('local')->allFiles());
    }

    public function test_reordered_columns_bom_and_malformed_rows(): void
    {
        $columns = array_reverse(ImportCsv::COLUMNS);
        $row = $this->row();
        $line = implode(',', array_map(fn ($column) => $row[$column], $columns));
        $contents = "\xEF\xBB\xBF".implode(',', array_map('strtoupper', $columns))."\r\n\r\n".$line."\r\npppoe,Short\r\n";

        $this->actingAs($this->owner)->post(route('imports.store'), ['file' => UploadedFile::fake()->createWithContent('a.csv', $contents)])
            ->assertSessionHasNoErrors();
        $rows = $this->get(route('imports.show', SubscriberImport::query()->firstOrFail()))->viewData('rows');

        $this->assertSame(3, $rows[0]['row']);
        $this->assertSame([], $rows[0]['errors']);
        $this->assertStringContainsString('same number of columns', $rows[1]['errors'][0]);
    }

    public function test_passwords_are_never_stored_in_plain_text(): void
    {
        $import = $this->upload([$this->row(), $this->row(['username' => 'jane'])]);
        $stored = Storage::disk('local')->get($import->path);

        $this->assertStringNotContainsString('s3cret-pass', $stored);
        $this->assertStringNotContainsString('s3cret-pass', json_encode(DB::table('subscriber_imports')->get()));
        $this->assertStringNotContainsString('s3cret-pass', json_encode(session()->all()));

        $second = $this->upload([$this->row(['username' => 'ok']), $this->row(['username' => 'x', 'name' => ''])]);
        $this->post(route('imports.confirm', $second));

        foreach (['subscriber_imports', 'audit_logs', 'subscribers'] as $table) {
            $this->assertStringNotContainsString('s3cret-pass', json_encode(DB::table($table)->get()), $table);
        }
        $this->assertStringNotContainsString('s3cret-pass', json_encode(session()->all()));
    }

    public function test_a_public_disk_is_refused(): void
    {
        config(['imports.disk' => 'public']);

        $this->actingAs($this->owner)->post(route('imports.store'), ['file' => $this->file([$this->row()])])->assertServerError();
        $this->assertSame(0, SubscriberImport::query()->count());
    }

    public function test_import_is_queued_on_default_and_runs_once(): void
    {
        Queue::fake();
        $import = $this->upload([$this->row(['username' => '']), $this->row(['username' => ''])]);

        $this->post(route('imports.confirm', $import))->assertRedirect(route('imports.show', $import));
        $this->post(route('imports.confirm', $import))->assertRedirect(route('imports.show', $import))
            ->assertSessionHas('success', 'This preview was already imported.');

        Queue::assertPushed(RunSubscriberImport::class, 1);
        Queue::assertPushedOn('default', RunSubscriberImport::class);

        $this->get(route('imports.show', $import))->assertOk()->assertSee('Import progress');
        $this->getJson(route('imports.progress', $import))->assertOk()
            ->assertJson(['status' => 'queued', 'active' => true, 'total' => 2, 'processed' => 0, 'percent' => 0]);

        $job = new RunSubscriberImport($this->account->id, $import->id);
        $job->handle(app(TenantContext::class), app(SubscriberImporter::class));
        $job->handle(app(TenantContext::class), app(SubscriberImporter::class));
        $this->post(route('imports.confirm', $import));

        $this->assertSame(2, Subscriber::query()->count());
        $this->getJson(route('imports.progress', $import))
            ->assertJson(['status' => 'completed', 'active' => false, 'created' => 2, 'percent' => 100]);
    }

    public function test_chunks_resume_from_the_last_processed_row(): void
    {
        config(['imports.chunk_size' => 2]);
        Queue::fake();
        $import = $this->upload(array_map(fn ($i) => $this->row(['username' => '', 'name' => "Customer {$i}"]), range(1, 5)));
        $this->post(route('imports.confirm', $import));

        $importer = app(SubscriberImporter::class);
        $this->assertTrue($importer->runChunk($import->id));
        $this->assertSame(2, $import->fresh()->processed_rows);
        $this->assertSame(SubscriberImport::RUNNING, $import->fresh()->status);

        (new RunSubscriberImport($this->account->id, $import->id))->handle(app(TenantContext::class), $importer);

        $this->assertSame(5, Subscriber::query()->count());
        $this->assertSame(SubscriberImport::COMPLETED, $import->fresh()->status);
    }

    public function test_a_queue_worker_hands_each_chunk_to_the_next_job(): void
    {
        config(['imports.chunk_size' => 2, 'queue.default' => 'database']);
        $import = $this->upload(array_map(fn ($i) => $this->row(['username' => "w{$i}"]), range(1, 3)));
        $this->post(route('imports.confirm', $import));

        $this->assertSame(1, DB::table('jobs')->where('queue', 'default')->count());
        $this->assertStringNotContainsString('s3cret-pass', (string) DB::table('jobs')->value('payload'));

        $this->app['auth']->forgetGuards();
        app(TenantContext::class)->set(null);
        $this->artisan('queue:work', ['--once' => true, '--queue' => 'default'])->assertSuccessful();
        $this->assertSame(2, DB::table('subscribers')->count());
        $this->assertSame(1, DB::table('jobs')->count());

        $this->artisan('queue:work', ['--once' => true, '--queue' => 'default'])->assertSuccessful();
        app(TenantContext::class)->set($this->account);

        $this->assertSame(SubscriberImport::COMPLETED, $import->fresh()->status);
        $this->assertSame(3, Subscriber::query()->count());
        $this->assertSame($this->owner->id, AuditLog::query()->where('action', 'subscriber.created')->value('user_id'));
    }

    public function test_rows_that_fail_during_the_import_are_reported(): void
    {
        Queue::fake();
        $package = Package::factory()->create(['name' => 'Home 10']);
        $import = $this->upload([
            $this->row(['username' => 'one']),
            $this->row(['username' => 'two', 'package' => 'Home 10']),
            $this->row(['username' => 'three']),
        ]);
        $this->post(route('imports.confirm', $import));

        Subscriber::factory()->create(['username' => 'one']);
        $package->update(['status' => 'off']);

        (new RunSubscriberImport($this->account->id, $import->id))->handle(app(TenantContext::class), app(SubscriberImporter::class));
        $import->refresh();

        $this->assertSame(1, $import->created_rows);
        $this->assertSame(2, $import->failed_rows);
        $this->assertSame([2, 3], array_column($import->failures, 'row'));
        $this->get(route('imports.show', $import))->assertOk()->assertSee('Failed')->assertSee('already in use');
    }

    public function test_confirming_needs_a_recent_password_confirmation(): void
    {
        $import = $this->upload([$this->row()]);

        $this->actingAs($this->owner)->withoutPasswordConfirmation()
            ->post(route('imports.confirm', $import))->assertRedirect(route('password.confirm'));

        $this->assertSame(SubscriberImport::PREVIEW, $import->fresh()->status);
    }

    public function test_a_file_without_valid_rows_cannot_be_confirmed(): void
    {
        $import = $this->upload([$this->row(['name' => ''])]);

        $this->get(route('imports.show', $import))->assertSee('No rows can be imported.');
        $this->post(route('imports.confirm', $import))->assertSessionHasErrors('import');
        $this->assertSame(SubscriberImport::PREVIEW, $import->fresh()->status);
    }

    public function test_discarding_and_expiry_delete_the_file(): void
    {
        $discarded = $this->upload([$this->row()]);
        $this->delete(route('imports.destroy', $discarded))->assertRedirect(route('imports.create'));
        Storage::disk('local')->assertMissing($discarded->path);
        $this->assertSame(SubscriberImport::DISCARDED, $discarded->fresh()->status);
        $this->post(route('imports.confirm', $discarded))->assertSessionHasErrors('import');

        $stale = $this->upload([$this->row()]);
        $this->travel(61)->minutes();
        app(TenantContext::class)->set(null);
        PruneSubscriberImports::dispatchAll(app(TenantContext::class));
        app(TenantContext::class)->set($this->account);

        Storage::disk('local')->assertMissing($stale->path);
        $this->assertSame(SubscriberImport::EXPIRED, $stale->fresh()->status);
        $this->actingAs($this->owner)->get(route('imports.show', $stale))->assertOk()->assertSee('This preview has expired');

        $this->travel(31)->days();
        PruneSubscriberImports::dispatchAll(app(TenantContext::class));
        $this->assertSame(0, SubscriberImport::query()->count());

        $this->assertTrue(collect(app(Schedule::class)->events())->contains(fn ($event) => $event->description === 'imports:prune'));
    }

    public function test_stopped_imports_delete_the_file(): void
    {
        Queue::fake();
        $stalled = $this->upload([$this->row()]);
        $this->post(route('imports.confirm', $stalled));
        $this->travel(31)->minutes();
        app(SubscriberImporter::class)->prune();

        Storage::disk('local')->assertMissing($stalled->path);
        $this->assertSame(SubscriberImport::FAILED, $stalled->fresh()->status);
        $this->assertSame(1, $stalled->fresh()->failed_rows);
        $this->actingAs($this->owner)->get(route('imports.show', $stalled))->assertOk()->assertSee('stopped making progress');

        $crashed = $this->upload([$this->row()]);
        $this->post(route('imports.confirm', $crashed));
        (new RunSubscriberImport($this->account->id, $crashed->id))->failed(new \RuntimeException('boom'));
        Storage::disk('local')->assertMissing($crashed->path);
        $this->assertSame(SubscriberImport::FAILED, $crashed->fresh()->status);

        $revoked = $this->upload([$this->row()]);
        $this->post(route('imports.confirm', $revoked));
        $this->owner->forceFill(['role' => 'viewer'])->save();
        app(SubscriberImporter::class)->runChunk($revoked->id);
        Storage::disk('local')->assertMissing($revoked->path);
        $this->assertSame(0, Subscriber::query()->count());
    }

    public function test_one_thousand_rows_are_previewed_and_imported(): void
    {
        Package::factory()->create(['name' => 'Home 10']);
        $this->router($this->account, 'Main Router');

        $rows = [];
        for ($i = 1; $i <= 1000; $i++) {
            $rows[] = $this->row([
                'name' => "Customer {$i}",
                'username' => "customer{$i}",
                'email' => "customer{$i}@example.com",
                'package' => 'Home 10',
                'router' => 'Main Router',
                'expires_at' => $i % 2 ? '2027-03-01 08:00' : '',
            ]);
        }

        $import = $this->upload($rows);
        $response = $this->get(route('imports.show', $import))->assertOk()->assertSee('Import 1,000 subscribers');
        $this->assertSame(1000, $response->viewData('valid'));
        $this->assertSame(1000, $response->viewData('rows')->total());

        $this->post(route('imports.confirm', $import))->assertRedirect(route('imports.show', $import));
        $import->refresh();

        $this->assertSame(SubscriberImport::COMPLETED, $import->status);
        $this->assertSame(1000, $import->created_rows);
        $this->assertSame(1000, Subscriber::query()->count());
        $this->assertSame([], Storage::disk('local')->allFiles());
    }

    public function test_files_over_the_row_limit_are_refused(): void
    {
        config(['imports.max_rows' => 10]);
        $this->assertSame(1000, ImportCsv::maxRows());

        $rows = array_map(fn ($i) => $this->row(['username' => "u{$i}"]), range(1, 1001));
        $this->actingAs($this->owner)->post(route('imports.store'), ['file' => $this->file($rows)])
            ->assertSessionHasErrors('file');
    }

    private function upload(array $rows): SubscriberImport
    {
        $response = $this->actingAs($this->owner)->post(route('imports.store'), ['file' => $this->file($rows)]);
        $response->assertSessionHasNoErrors();
        $import = SubscriberImport::query()->latest('id')->firstOrFail();
        $response->assertRedirect(route('imports.show', $import));

        return $import;
    }

    /** @return list<string> */
    private function errorsFor(array $rows): array
    {
        $response = $this->previewOf($this->upload($rows));

        return array_map(fn (array $row) => implode(' ', $row['errors']), $response->viewData('rows')->items());
    }

    private function previewOf(SubscriberImport $import): TestResponse
    {
        return $this->get(route('imports.show', $import))->assertOk();
    }

    private function row(array $overrides = []): array
    {
        return $overrides + [
            'type' => 'pppoe',
            'name' => 'Jane Doe',
            'username' => 'jane',
            'password' => 's3cret-pass',
            'phone' => '+256700123456',
            'email' => 'jane@example.com',
            'address' => 'Plot 4',
            'package' => '',
            'router' => '',
            'expires_at' => '',
        ];
    }

    private function file(array $rows): UploadedFile
    {
        $stream = fopen('php://temp', 'r+');
        fputcsv($stream, ImportCsv::COLUMNS, ',', '"', '');

        foreach ($rows as $row) {
            fputcsv($stream, array_map(fn ($column) => $row[$column], ImportCsv::COLUMNS), ',', '"', '');
        }

        rewind($stream);
        $contents = stream_get_contents($stream);
        fclose($stream);

        return UploadedFile::fake()->createWithContent('customers.csv', $contents);
    }

    private function member(Account $account, string $role = 'owner'): User
    {
        return User::factory()->create(['account_id' => $account->id, 'role' => $role]);
    }

    private function router(Account $account, string $name): MikrotikDevice
    {
        return app(TenantContext::class)->runAs($account, function () use ($account, $name) {
            $site = Site::query()->create(['account_id' => $account->id, 'name' => $name.' Site', 'status' => 'active']);

            return MikrotikDevice::query()->create([
                'account_id' => $account->id,
                'site_id' => $site->id,
                'name' => $name,
                'host' => '8.8.4.4',
                'ssh_port' => 22,
                'username' => 'admin',
                'connection_type' => 'ssh',
                'status' => 'online',
            ]);
        });
    }
}
