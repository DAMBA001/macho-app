<?php

namespace Tests\Feature\Foundation;

use App\Contracts\AuditLogger;
use App\Contracts\SequenceGenerator;
use App\Enums\DurationUnit;
use App\Enums\LedgerEntryType;
use App\Enums\Permission;
use App\Models\Account;
use App\Models\AuditLog;
use App\Models\Concerns\BelongsToAccount;
use App\Models\Invoice;
use App\Models\LedgerEntry;
use App\Models\Package;
use App\Models\Payment;
use App\Models\Subscriber;
use App\Models\User;
use App\Support\Money;
use App\Tenancy\MissingTenantException;
use App\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;
use LogicException;
use ReflectionClass;
use ReflectionMethod;
use Tests\TestCase;

class SharedSchemaTest extends TestCase
{
    use RefreshDatabase;

    private function account(string $name = 'Acme'): Account
    {
        return Account::query()->create(['company_name' => $name]);
    }

    public function test_every_tenant_model_matches_its_table(): void
    {
        foreach (glob(app_path('Models/*.php')) as $file) {
            $class = 'App\\Models\\'.basename($file, '.php');
            $model = new $class;

            if (! in_array(BelongsToAccount::class, class_uses($model), true)) {
                continue;
            }

            $columns = Schema::getColumnListing($model->getTable());
            $this->assertNotEmpty($columns, $class);
            $this->assertSame([], array_values(array_diff($model->getFillable(), $columns)), $class);
            $this->assertSame([], array_values(array_diff(array_keys($model->getCasts()), $columns)), $class);

            foreach ((new ReflectionClass($model))->getMethods(ReflectionMethod::IS_PUBLIC) as $method) {
                $type = $method->getReturnType();
                if ($method->class === $class && $type && str_starts_with($type->getName(), 'Illuminate\\Database\\Eloquent\\Relations\\') && $type->getName() !== MorphTo::class) {
                    $model->{$method->getName()}()->getQuery()->limit(1)->get();
                }
            }
        }
    }

    public function test_migrations_roll_back_and_rerun(): void
    {
        $steps = DB::table('migrations')->where('migration', '>=', '2026_12_28_000001')->count();
        $this->artisan('migrate:rollback', ['--step' => $steps])->assertSuccessful();
        $this->assertFalse(Schema::hasTable('subscribers'));
        $this->artisan('migrate')->assertSuccessful();
        $this->assertTrue(Schema::hasTable('subscribers'));
    }

    public function test_tenant_models_are_isolated(): void
    {
        $a = $this->account('A');
        $b = $this->account('B');
        $mine = Subscriber::factory()->create(['account_id' => $a->id]);
        Subscriber::factory()->create(['account_id' => $b->id]);

        $this->assertSame(0, Subscriber::query()->count());

        $this->actingAs(User::factory()->create(['account_id' => $a->id, 'role' => 'owner']));
        $this->assertSame([$mine->id], Subscriber::query()->pluck('id')->all());

        $this->assertSame(2, app(TenantContext::class)->acrossAccounts(fn () => Subscriber::query()->count()));

        $this->expectException(MissingTenantException::class);
        Package::factory()->create(['account_id' => $b->id]);
    }

    public function test_run_as_restores_the_previous_account(): void
    {
        $context = app(TenantContext::class);
        $a = $this->account('A');
        $b = $this->account('B');
        $context->set($a);

        $this->assertSame($b->id, $context->runAs($b, fn () => $context->id()));
        $this->assertSame($a->id, $context->id());
    }

    public function test_subscriber_credentials_are_encrypted_and_hidden(): void
    {
        $subscriber = Subscriber::factory()->create();

        $this->assertNotSame('secret-pass', DB::table('subscribers')->value('access_password'));
        $this->assertArrayNotHasKey('access_password', $subscriber->toArray());
        $this->assertTrue($subscriber->hasAccess());
        $this->assertFalse(Subscriber::factory()->expired()->create()->hasAccess());
    }

    public function test_duplicate_provider_reference_is_rejected(): void
    {
        $account = $this->account();
        $attributes = ['account_id' => $account->id, 'provider' => 'iotec', 'provider_reference' => 'abc'];
        Payment::factory()->create($attributes);
        Invoice::factory()->create(['account_id' => $account->id]);

        $this->expectException(QueryException::class);
        Payment::factory()->create($attributes);
    }

    public function test_ledger_entries_cannot_change(): void
    {
        $entry = LedgerEntry::query()->create([
            'account_id' => $this->account()->id,
            'type' => LedgerEntryType::Payment,
            'amount_minor' => 1000,
            'currency' => 'UGX',
            'idempotency_key' => 'payment:1',
            'occurred_at' => now(),
        ]);

        $this->expectException(LogicException::class);
        $entry->update(['amount_minor' => 5]);
    }

    public function test_money_uses_minor_units(): void
    {
        $this->assertSame(1500, Money::fromDecimal('1500', 'UGX')->minor);
        $this->assertSame(1250, Money::fromDecimal('12.5', 'USD')->minor);
        $this->assertSame('USD 1,234.50', (new Money(123450, 'USD'))->format());
        $this->assertSame(180, (new Money(1000, 'UGX'))->percentage(1800)->minor);

        $this->expectException(InvalidArgumentException::class);
        Money::fromDecimal('10.5', 'UGX');
    }

    public function test_monthly_duration_clamps_to_month_end(): void
    {
        $next = DurationUnit::Month->addTo(CarbonImmutable::parse('2027-01-31'), 1);

        $this->assertSame('2027-02-28', $next->toDateString());
    }

    public function test_roles_grant_permissions(): void
    {
        $account = $this->account();
        $owner = User::factory()->create(['account_id' => $account->id, 'role' => 'owner']);
        $technician = User::factory()->create(['account_id' => $account->id, 'role' => 'technician']);
        $unknown = User::factory()->create(['account_id' => $account->id, 'role' => 'mystery']);

        $this->assertTrue($owner->can(Permission::RevenueView->value));
        $this->assertFalse($technician->can(Permission::RevenueView->value));
        $this->assertTrue($technician->hasPermission(Permission::RoutersOperate));
        $this->assertFalse($unknown->hasPermission(Permission::SubscribersView));
    }

    public function test_audit_log_redacts_secrets(): void
    {
        $subscriber = Subscriber::factory()->create();
        $context = app(TenantContext::class);

        $log = $context->runAs($subscriber->account_id, function () use ($subscriber) {
            app(AuditLogger::class)->record('subscriber.updated', $subscriber, [], ['access_password' => 'x', 'name' => 'Ann']);

            return AuditLog::query()->sole();
        });

        $this->assertSame('[redacted]', $log->new_values['access_password']);
        $this->assertSame('Ann', $log->new_values['name']);
    }

    public function test_sequences_are_per_account(): void
    {
        $sequences = app(SequenceGenerator::class);
        $a = $this->account('A');
        $b = $this->account('B');

        $this->assertSame('INV-000001', $sequences->next($a, 'invoice', 'INV-'));
        $this->assertSame('INV-000002', $sequences->next($a, 'invoice', 'INV-'));
        $this->assertSame('INV-000001', $sequences->next($b, 'invoice', 'INV-'));
    }
}
