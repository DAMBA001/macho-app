<?php

namespace Tests\Feature\Workspace;

use App\Enums\Role;
use App\Models\AuditLog;
use App\Models\Package;
use App\Models\Payment;
use App\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class WorkspaceSettingsTest extends TestCase
{
    use CreatesWorkspace, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('public');
    }

    public function test_owner_and_admin_can_open_settings(): void
    {
        $account = $this->workspace();

        foreach (['owner', 'admin'] as $role) {
            $this->actingAs($this->staff($account, $role))
                ->get('/workspace')
                ->assertOk()
                ->assertSee('Workspace settings')
                ->assertSee('acme-networks');
        }
    }

    public function test_other_roles_cannot_view_or_change_settings(): void
    {
        $account = $this->workspace();

        foreach ([Role::Finance, Role::Support, Role::Sales, Role::Technician, Role::Viewer] as $role) {
            $this->actingAs($this->staff($account, $role->value));
            $this->get(route('workspace.settings'))->assertForbidden();
            $this->patch(route('workspace.settings.update'), $this->payload())->assertForbidden();
        }

        $this->assertSame('Acme Networks', $account->fresh()->company_name);
    }

    public function test_guests_are_sent_to_login(): void
    {
        $this->get(route('workspace.settings'))->assertRedirect(route('login'));
    }

    public function test_settings_require_password_confirmation(): void
    {
        $account = $this->workspace();
        $this->actingAs($this->staff($account))->withoutPasswordConfirmation();

        $this->get(route('workspace.settings'))->assertRedirect(route('password.confirm'));

        $this->patch(route('workspace.settings.update'), $this->payload())
            ->assertRedirect(route('password.confirm'));

        $this->assertSame('Acme Networks', $account->fresh()->company_name);
    }

    public function test_settings_are_saved_and_audited(): void
    {
        $account = $this->workspace();
        $owner = $this->staff($account);

        $this->actingAs($owner)
            ->patch(route('workspace.settings.update'), $this->payload([
                'terms' => "<p>Pay monthly</p><script>alert(1)</script>\r\nSpeed < 10 Mbps",
            ]))
            ->assertRedirect(route('workspace.settings'))
            ->assertSessionHasNoErrors();

        $account->refresh();
        $this->assertSame('Nile Fibre', $account->company_name);
        $this->assertSame('Nile Fibre', $account->displayName());
        $this->assertSame('#aa3300', $account->brand_color);
        $this->assertSame('+256700123456', $account->support_phone);
        $this->assertSame('help@nile.test', $account->support_email);
        $this->assertSame("Pay monthly\n\nSpeed < 10 Mbps", $account->terms);
        $this->assertSame('Africa/Nairobi', $account->timezone);
        $this->assertSame('KES', $account->currency);
        $this->assertSame('acme-networks', $account->slug);

        app(TenantContext::class)->set($account);
        $log = AuditLog::query()->where('action', 'workspace.settings.updated')->sole();
        $this->assertSame($owner->id, (int) $log->user_id);
        $this->assertSame('UGX', $log->old_values['currency']);
        $this->assertSame('KES', $log->new_values['currency']);
    }

    public function test_invalid_values_are_rejected(): void
    {
        $this->actingAs($this->staff($this->workspace()))
            ->patch(route('workspace.settings.update'), $this->payload([
                'name' => '',
                'brand_color' => 'red;background:url(x)',
                'support_phone' => 'call me',
                'support_email' => 'nope',
                'timezone' => 'Mars/Base',
                'currency' => 'ZZZ',
            ]))
            ->assertSessionHasErrors(['name', 'brand_color', 'support_phone', 'support_email', 'timezone', 'currency']);
    }

    public function test_logo_can_be_uploaded_replaced_and_removed(): void
    {
        $account = $this->workspace();
        $this->actingAs($this->staff($account));
        $disk = Storage::disk('public');

        $this->patch(route('workspace.settings.update'), $this->payload([
            'logo' => UploadedFile::fake()->image('logo.png', 64, 64),
        ]))->assertSessionHasNoErrors();

        $first = $account->fresh()->logo_path;
        $this->assertStringStartsWith("workspace/{$account->id}/", $first);
        $this->assertStringEndsWith('.png', $first);
        $disk->assertExists($first);
        $this->actingAs(auth()->user()->fresh())->get(route('dashboard'))->assertSee('/storage/'.$first, false);

        $this->patch(route('workspace.settings.update'), $this->payload([
            'logo' => UploadedFile::fake()->image('next.jpg', 64, 64),
        ]))->assertSessionHasNoErrors();

        $second = $account->fresh()->logo_path;
        $this->assertStringEndsWith('.jpg', $second);
        $disk->assertMissing($first);
        $disk->assertExists($second);

        $this->patch(route('workspace.settings.update'), $this->payload(['remove_logo' => '1']))->assertSessionHasNoErrors();
        $this->assertNull($account->fresh()->logo_path);
        $disk->assertMissing($second);
    }

    public function test_only_small_raster_logos_are_accepted(): void
    {
        $account = $this->workspace();
        $this->actingAs($this->staff($account));

        $svg = '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>';
        $rejected = [
            UploadedFile::fake()->createWithContent('logo.svg', $svg),
            UploadedFile::fake()->createWithContent('logo.png', $svg),
            UploadedFile::fake()->createWithContent('logo.png', 'not an image'),
            UploadedFile::fake()->image('logo.gif', 32, 32),
            UploadedFile::fake()->image('big.png', 32, 32)->size(config('workspace.logo.max_kilobytes') + 1),
        ];

        foreach ($rejected as $file) {
            $this->patch(route('workspace.settings.update'), $this->payload(['logo' => $file]))
                ->assertSessionHasErrors('logo');
        }

        $this->assertNull($account->fresh()->logo_path);
        $this->assertSame([], Storage::disk('public')->allFiles());
    }

    public function test_currency_locks_once_packages_exist(): void
    {
        $account = $this->workspace();
        $package = Package::factory()->create(['account_id' => $account->id]);
        app(TenantContext::class)->runAs($account, fn () => $package->delete());

        $this->actingAs($this->staff($account));
        $this->get(route('workspace.settings'))->assertSee('Currency is locked');

        $this->patch(route('workspace.settings.update'), $this->payload([
            'logo' => UploadedFile::fake()->image('logo.png', 32, 32),
        ]))->assertSessionHasErrors('currency');

        $this->assertSame('UGX', $account->fresh()->currency);
        $this->assertSame([], Storage::disk('public')->allFiles());

        $payload = $this->payload();
        unset($payload['currency']);
        $this->patch(route('workspace.settings.update'), $payload)->assertSessionHasNoErrors();
        $this->assertSame('Nile Fibre', $account->fresh()->company_name);
        $this->assertSame('UGX', $account->fresh()->currency);
    }

    public function test_currency_locks_once_payments_exist(): void
    {
        $account = $this->workspace();
        Payment::factory()->create(['account_id' => $account->id]);

        $this->actingAs($this->staff($account))
            ->patch(route('workspace.settings.update'), $this->payload())
            ->assertSessionHasErrors('currency');

        $this->assertSame('UGX', $account->fresh()->currency);
    }

    public function test_settings_only_touch_the_current_account(): void
    {
        $mine = $this->workspace('Mine');
        $other = $this->workspace('Other ISP', ['terms' => 'Other secret terms']);
        Package::factory()->create(['account_id' => $other->id]);
        Payment::factory()->create(['account_id' => $other->id]);

        $this->actingAs($this->staff($mine));
        $this->get(route('workspace.settings'))
            ->assertOk()
            ->assertDontSee('Other ISP')
            ->assertDontSee('Other secret terms')
            ->assertDontSee('Currency is locked');

        $this->patch(route('workspace.settings.update'), $this->payload([
            'id' => $other->id,
            'account_id' => $other->id,
            'slug' => 'hijack',
            'status' => 'active',
        ]))->assertSessionHasNoErrors();

        $this->assertSame('KES', $mine->fresh()->currency);
        $this->assertSame('mine', $mine->fresh()->slug);
        $this->assertSame('trial', $mine->fresh()->status);
        $this->assertSame('Other ISP', $other->fresh()->company_name);
        $this->assertSame('UGX', $other->fresh()->currency);
    }

    private function payload(array $overrides = []): array
    {
        return [
            'name' => 'Nile Fibre',
            'brand_color' => '#AA3300',
            'support_phone' => '0700 123 456',
            'support_email' => 'Help@Nile.test',
            'terms' => 'Pay monthly.',
            'timezone' => 'Africa/Nairobi',
            'currency' => 'KES',
            ...$overrides,
        ];
    }
}
