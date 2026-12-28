<?php

namespace Tests\Feature;

use App\Models\AccessPoint;
use App\Models\Account;
use App\Models\Chain;
use App\Models\Event;
use App\Models\FaultDetection;
use App\Models\ScanResult;
use App\Models\Site;
use App\Models\User;
use Database\Seeders\DemoDataSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Tests\Concerns\BypassesTenancyOutsideRequests;
use Tests\TestCase;

class DemoDataTest extends TestCase
{
    use BypassesTenancyOutsideRequests, RefreshDatabase;

    public function test_seed_demo_creates_demo_account(): void
    {
        $exitCode = Artisan::call('macho:seed-demo');

        $this->assertSame(0, $exitCode);
        $this->assertDatabaseHas('accounts', [
            'company_name' => DemoDataSeeder::DEMO_COMPANY,
        ]);
        $this->assertDatabaseHas('users', [
            'email' => DemoDataSeeder::DEMO_EMAIL,
            'name' => 'Demo Owner',
            'role' => 'owner',
        ]);
    }

    public function test_seed_demo_is_idempotent_for_account_and_user(): void
    {
        Artisan::call('macho:seed-demo');
        Artisan::call('macho:seed-demo');

        $this->assertSame(1, User::where('email', DemoDataSeeder::DEMO_EMAIL)->count());
        $this->assertSame(1, Account::where('company_name', DemoDataSeeder::DEMO_COMPANY)->count());
    }

    public function test_demo_account_has_showcase_data(): void
    {
        Artisan::call('macho:seed-demo');

        $account = Account::where('company_name', DemoDataSeeder::DEMO_COMPANY)->firstOrFail();

        $this->assertGreaterThanOrEqual(2, Site::where('account_id', $account->id)->count());
        $this->assertGreaterThanOrEqual(4, AccessPoint::where('account_id', $account->id)->count());
        $this->assertGreaterThanOrEqual(1, Chain::where('account_id', $account->id)->count());
        $this->assertGreaterThanOrEqual(1, ScanResult::where('account_id', $account->id)->count());
        $this->assertTrue(FaultDetection::where('account_id', $account->id)->where('fault_type', 'healthy')->exists());
        $this->assertTrue(FaultDetection::where('account_id', $account->id)->where('fault_type', 'chain_break')->exists());
        $this->assertTrue(Event::where('account_id', $account->id)->where('is_alert', true)->whereNull('read_at')->exists());
    }

    public function test_reset_demo_only_removes_demo_account_data(): void
    {
        Artisan::call('macho:seed-demo');

        $otherAccount = Account::create([
            'company_name' => 'Real Customer',
            'status' => 'trial',
        ]);
        $otherUser = User::factory()->create([
            'account_id' => $otherAccount->id,
            'email' => 'real@example.test',
            'role' => 'owner',
        ]);

        $exitCode = Artisan::call('macho:reset-demo');
        $output = Artisan::output();

        $this->assertSame(0, $exitCode);
        $this->assertStringContainsString('accounts: deleted 1', $output);
        $this->assertDatabaseMissing('users', ['email' => DemoDataSeeder::DEMO_EMAIL]);
        $this->assertDatabaseMissing('accounts', ['company_name' => DemoDataSeeder::DEMO_COMPANY]);
        $this->assertDatabaseHas('accounts', ['id' => $otherAccount->id]);
        $this->assertDatabaseHas('users', ['id' => $otherUser->id]);
    }

    public function test_reset_demo_refuses_production_without_force(): void
    {
        Artisan::call('macho:seed-demo');
        $this->app['env'] = 'production';

        $exitCode = Artisan::call('macho:reset-demo');

        $this->assertSame(1, $exitCode);
        $this->assertStringContainsString('Refusing to reset demo data in production without --force.', Artisan::output());
        $this->assertDatabaseHas('users', ['email' => DemoDataSeeder::DEMO_EMAIL]);
    }
}
