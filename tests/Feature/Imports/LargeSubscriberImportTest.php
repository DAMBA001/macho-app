<?php

namespace Tests\Feature\Imports;

use App\Models\Package;
use App\Models\Subscriber;
use App\Models\SubscriberImport;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Commits each row as a queue worker would. Wrapping a thousand rows in one
 * test transaction piles up savepoints and slows PostgreSQL down.
 */
class LargeSubscriberImportTest extends TestCase
{
    use CreatesImports, DatabaseMigrations;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpImports();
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
}
