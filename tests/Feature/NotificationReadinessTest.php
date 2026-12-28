<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Tests\Concerns\BypassesTenancyOutsideRequests;
use Tests\TestCase;

class NotificationReadinessTest extends TestCase
{
    use BypassesTenancyOutsideRequests, RefreshDatabase;

    public function test_notification_settings_placeholder_is_authenticated_and_read_only(): void
    {
        $this->get(route('notification-settings.index'))
            ->assertRedirect(route('login'));

        $user = $this->createUser('owner');

        $this->actingAs($user)
            ->get(route('notification-settings.index'))
            ->assertOk()
            ->assertSee('In-app alerts are active today')
            ->assertSee('Email alerts')
            ->assertSee('WhatsApp alerts')
            ->assertSee('SMS alerts')
            ->assertSee('Push/mobile app')
            ->assertSee('External notifications are not connected yet')
            ->assertSee('no external provider is connected yet');
    }

    public function test_viewer_can_view_notification_readiness_but_no_mutation_route_exists(): void
    {
        $viewer = $this->createUser('viewer');

        $this->actingAs($viewer)
            ->get(route('notification-settings.index'))
            ->assertOk()
            ->assertSee('in-app alert center')
            ->assertDontSee('Save notification settings')
            ->assertDontSee('Send test SMS');

        $this->assertFalse(Route::has('notification-settings.update'));
        $this->assertFalse(Route::has('notifications.update'));
        $this->assertFalse(Route::has('notifications.test'));
    }

    public function test_no_external_notification_provider_config_is_required(): void
    {
        config([
            'services.twilio' => null,
            'services.whatsapp' => null,
            'services.sms' => null,
        ]);

        $this->actingAs($this->createUser())
            ->get(route('notification-settings.index'))
            ->assertOk()
            ->assertSee('does not send messages')
            ->assertSee('or require SMS/WhatsApp/email secrets');
    }

    private function createUser(string $role = 'owner'): User
    {
        $account = Account::create([
            'company_name' => 'NotifyCo',
            'status' => 'trial',
        ]);

        return User::factory()->create([
            'account_id' => $account->id,
            'role' => $role,
            'email_verified_at' => now(),
        ]);
    }
}
