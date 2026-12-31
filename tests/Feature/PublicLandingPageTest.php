<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\BypassesTenancyOutsideRequests;
use Tests\TestCase;

class PublicLandingPageTest extends TestCase
{
    use BypassesTenancyOutsideRequests, RefreshDatabase;

    public function test_public_homepage_has_product_positioning_and_auth_links(): void
    {
        $this->get(route('home'))
            ->assertOk()
            ->assertSee('MikroTik and AP chain monitoring for small ISPs')
            ->assertSee('Detect offline APs, monitor gateway health')
            ->assertSee('Read-only by design')
            ->assertDontSee('demo@macho.test')
            ->assertDontSee('Try demo account')
            ->assertSee(route('login'), false)
            ->assertSee(route('register'), false);
    }

    public function test_public_product_pages_are_available_without_operational_data(): void
    {
        $this->get(route('features'))->assertOk()->assertSee('Read-only discovery');
        $this->get(route('pricing'))
            ->assertOk()
            ->assertSee('Starter')
            ->assertSee('Growth ISP')
            ->assertSee('Pro ISP')
            ->assertSee('1 site')
            ->assertSee('3 MikroTik gateways')
            ->assertSee('Payment integration is coming later')
            ->assertSee('Contact sales');
        $this->get(route('about'))->assertOk()->assertSee('customer MikroTik configuration stays untouched');
    }

    public function test_dashboard_remains_authenticated(): void
    {
        $this->get(route('dashboard'))->assertRedirect(route('login'));

        $user = User::factory()->create(['email_verified_at' => now()]);
        $this->actingAs($user)->get(route('dashboard'))->assertOk();
    }
}
