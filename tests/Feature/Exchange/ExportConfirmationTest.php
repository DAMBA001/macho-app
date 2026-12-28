<?php

namespace Tests\Feature\Exchange;

use App\Models\AuditLog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class ExportConfirmationTest extends TestCase
{
    use CreatesExchange, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpExchange();
    }

    public static function exports(): array
    {
        return [['subscribers'], ['payments'], ['sessions']];
    }

    #[DataProvider('exports')]
    public function test_confirming_the_password_lands_on_a_page_that_starts_the_download(string $export): void
    {
        $download = route("exports.{$export}", ['q' => 'alice']);
        $ready = route("exports.{$export}.ready", ['q' => 'alice']);

        $this->actingAs($this->owner)->withoutPasswordConfirmation()
            ->get($download)
            ->assertRedirect(route('password.confirm'));

        $this->assertSame(0, AuditLog::query()->where('action', "export.{$export}")->count());

        $this->post(route('password.confirm'), ['password' => 'password'])->assertRedirect($ready);

        $this->get($ready)->assertOk()
            ->assertSee('Download started')
            ->assertSee('href="'.e($download).'"', false);

        $this->get($download)->assertOk()->assertDownload();
    }

    public function test_the_landing_page_needs_permission_and_confirmation(): void
    {
        $this->actingAs($this->member('support'))->get(route('exports.payments.ready'))->assertForbidden();
        $this->actingAs($this->member('finance'))->get(route('exports.sessions.ready'))->assertForbidden();

        $this->actingAs($this->owner)->withoutPasswordConfirmation()
            ->get(route('exports.subscribers.ready'))
            ->assertRedirect(route('password.confirm'));
    }

    public function test_json_requests_get_the_confirmation_status(): void
    {
        $this->actingAs($this->owner)->withoutPasswordConfirmation()
            ->getJson(route('exports.subscribers'))
            ->assertStatus(423);
    }

    public function test_the_sessions_page_links_to_its_export(): void
    {
        $this->actingAs($this->owner)->get(route('sessions.index', ['q' => 'alice', 'state' => 'all']))
            ->assertOk()
            ->assertSee('href="'.e(route('exports.sessions', ['q' => 'alice'])).'"', false);

        $this->actingAs($this->member('technician'))->get(route('sessions.index'))
            ->assertOk()
            ->assertDontSee(route('exports.sessions'), false);
    }
}
