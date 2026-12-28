<?php

namespace Tests\Feature\Security;

use App\Contracts\AuditLogger;
use App\Enums\AuditSource;
use App\Enums\IntegrationKind;
use App\Models\Account;
use App\Models\AuditLog;
use App\Models\Integration;
use App\Models\User;
use App\Services\Audit\AuditEntryPresenter;
use App\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AuditSecretSecurityTest extends TestCase
{
    use RefreshDatabase;

    public function test_audit_entries_are_not_attributed_to_staff_of_another_workspace(): void
    {
        [$outsider] = $this->workspace('Other ISP');
        [$owner, $account] = $this->workspace('Acme ISP');
        app(TenantContext::class)->set($account);

        $this->actingAs($outsider);
        app(AuditLogger::class)->record('portal.login', context: ['subscriber_id' => 1], source: AuditSource::Portal);
        app(AuditLogger::class)->record('system.check');

        $this->assertNull(AuditLog::query()->where('action', 'portal.login')->sole()->user_id);
        $system = AuditLog::query()->where('action', 'system.check')->sole();
        $this->assertNull($system->user_id);
        $this->assertSame(AuditSource::System, $system->source);

        $this->actingAs($owner);
        app(AuditLogger::class)->record('workspace.updated');
        $this->assertSame($owner->id, AuditLog::query()->where('action', 'workspace.updated')->sole()->user_id);
    }

    public function test_callback_keys_are_hidden_from_serialization_and_audit_entries(): void
    {
        [, $account] = $this->workspace('Acme ISP');
        app(TenantContext::class)->set($account);

        $integration = Integration::query()->create(['kind' => IntegrationKind::Sms, 'provider' => 'africastalking']);
        $this->assertNotEmpty($integration->callback_key);
        $this->assertArrayNotHasKey('callback_key', $integration->toArray());
        $this->assertStringNotContainsString($integration->callback_key, $integration->toJson());

        app(AuditLogger::class)->record('integration.checked', $integration, [], ['callback_key' => $integration->callback_key], [
            'callback_key' => $integration->callback_key,
            'voucher_code' => 'ABCD2345',
            'authorization' => 'Bearer abc',
        ]);

        $entry = AuditLog::query()->where('action', 'integration.checked')->sole();
        $this->assertSame('[redacted]', $entry->new_values['callback_key']);
        $this->assertSame(['[redacted]', '[redacted]', '[redacted]'], array_values($entry->context));

        $legacy = new AuditLog(['account_id' => $account->id, 'action' => 'legacy', 'context' => ['callback_key' => 'leaked-key']]);
        $this->assertStringNotContainsString('leaked-key', json_encode(app(AuditEntryPresenter::class)->context($legacy, 'UTC')));
    }

    /** @return array{User, Account} */
    private function workspace(string $name): array
    {
        $account = Account::query()->create(['company_name' => $name, 'status' => 'trial']);

        return [User::factory()->create(['account_id' => $account->id, 'role' => 'owner']), $account];
    }
}
