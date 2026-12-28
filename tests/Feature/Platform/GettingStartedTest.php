<?php

namespace Tests\Feature\Platform;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Workspace\CreatesWorkspace;
use Tests\TestCase;

class GettingStartedTest extends TestCase
{
    use CreatesWorkspace, RefreshDatabase;

    private const STEPS = [
        'workspace.settings',
        'packages.create',
        'routers.index',
        'subscribers.create',
        'payments.gateway.edit',
        'messages.provider.edit',
        'payments.create',
        'sessions.index',
    ];

    public function test_every_checklist_link_opens_for_an_owner(): void
    {
        $owner = $this->staff($this->workspace());

        $this->assertSame(url('/getting-started'), route('getting-started.index'));

        $response = $this->actingAs($owner)->get(route('getting-started.index'))
            ->assertOk()
            ->assertSeeInOrder(array_map(fn (string $step) => 'data-step="'.$step.'"', self::STEPS), false);

        preg_match('/<ol[^>]*data-getting-started.*?<\/ol>/s', $response->getContent(), $list);
        preg_match_all('/href="([^"]+)"/', $list[0], $links);

        $this->assertSame(array_map(fn (string $step) => route($step), self::STEPS), $links[1]);

        foreach ($links[1] as $link) {
            $this->get($link)->assertOk();
        }
    }

    public function test_checklist_requires_workspace_manage(): void
    {
        $this->get(route('getting-started.index'))->assertRedirect(route('login'));

        $account = $this->workspace();

        $this->actingAs($this->staff($account, 'admin'))->get(route('getting-started.index'))->assertOk();

        foreach (['finance', 'support', 'sales', 'technician', 'viewer'] as $role) {
            $this->actingAs($this->staff($account, $role))->get(route('getting-started.index'))->assertForbidden();
        }

        $this->actingAs(User::factory()->create(['role' => 'owner']))->get(route('getting-started.index'))->assertNotFound();
    }

    public function test_dashboard_links_to_the_checklist_for_workspace_managers(): void
    {
        $account = $this->workspace();

        $this->actingAs($this->staff($account))->get(route('dashboard'))
            ->assertOk()
            ->assertSee('data-onboarding-link', false)
            ->assertSee('href="'.route('getting-started.index').'"', false);

        $this->actingAs($this->staff($account, 'viewer'))->get(route('dashboard'))
            ->assertOk()
            ->assertDontSee('data-onboarding-link', false)
            ->assertDontSee(route('getting-started.index'), false);
    }

    public function test_monitoring_setup_is_unchanged(): void
    {
        $this->actingAs($this->staff($this->workspace()))->get('/setup')->assertOk();
    }
}
