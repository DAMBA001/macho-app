<?php

namespace Tests\Feature\Ui;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Workspace\CreatesWorkspace;
use Tests\TestCase;

class UiLayoutTest extends TestCase
{
    use CreatesWorkspace, RefreshDatabase;

    public function test_every_empty_state_has_a_label(): void
    {
        foreach ($this->bladeViews() as $path) {
            $source = file_get_contents($path);

            foreach ($this->tags($source, 'x-ui.empty-state') as $match) {
                $this->assertMatchesRegularExpression(
                    '/\s:label\s*=|\slabel\s*=/',
                    $match,
                    'Every x-ui.empty-state must pass a label ('.$path.').'
                );
            }
        }
    }

    public function test_wide_console_tables_stack_and_label_cells_below_1280px(): void
    {
        foreach ($this->bladeViews() as $path) {
            $source = file_get_contents($path);

            foreach ($this->tags($source, 'div', 'macho-table') as $match) {
                if (str_contains($match, 'macho-table-actions') || str_contains($match, 'hidden lg:block')) {
                    continue;
                }

                $this->assertStringContainsString(
                    'macho-table-stacked',
                    $match,
                    'Wide tables must stack at mobile widths ('.$path.').'
                );
            }

            preg_match_all('/<div\b[^>]*class="([^"]*\bmacho-table\b[^"]*)"[^>]*>(.*?)<\/table>/s', $source, $tables, PREG_SET_ORDER);

            foreach ($tables as $table) {
                if (! str_contains($table[1], 'macho-table-stacked')) {
                    continue;
                }

                preg_match_all('/<td\b([^>]*)>/s', $table[2], $cells);

                foreach ($cells[1] as $attributes) {
                    if (str_contains($attributes, 'colspan')) {
                        continue;
                    }

                    $this->assertStringContainsString(
                        'data-label',
                        $attributes,
                        'Stacked table cells need a data-label ('.$path.').'
                    );
                }
            }
        }
    }

    public function test_dashboard_hides_create_links_the_role_cannot_open_and_labels_empty_states(): void
    {
        $account = $this->workspace();

        foreach (['viewer', 'finance', 'support', 'technician'] as $role) {
            $this->actingAs($this->staff($account, $role))
                ->get(route('dashboard'))
                ->assertOk()
                ->assertDontSee('href="'.route('sites.create').'"', false);
        }

        foreach (['viewer', 'technician'] as $role) {
            $this->actingAs($this->staff($account, $role))
                ->get(route('dashboard'))
                ->assertOk()
                ->assertSee('Priority alerts')
                ->assertSee('Recent activity');
        }

        $this->actingAs($this->staff($account, 'owner'))->get(route('dashboard'))
            ->assertOk()
            ->assertSee('href="'.route('sites.create').'"', false);
    }

    public function test_forms_display_validation_errors_and_retain_entered_values(): void
    {
        $owner = $this->staff($this->workspace());

        $this->actingAs($owner)
            ->from(route('sites.create'))
            ->post(route('sites.store'), ['location' => 'Retained Location']);

        $this->get(route('sites.create'))
            ->assertOk()
            ->assertSee('The name field is required.')
            ->assertSee('value="Retained Location"', false);
    }

    public function test_ui_review_is_documented(): void
    {
        $this->assertFileExists(base_path('docs/UI_REVIEW.md'));
    }

    /** @return list<string> */
    private function bladeViews(): array
    {
        $files = [];
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(resource_path('views')));

        foreach ($iterator as $file) {
            if ($file->isFile() && str_ends_with($file->getFilename(), '.blade.php')) {
                $files[] = $file->getPathname();
            }
        }

        sort($files);

        return $files;
    }

    /** @return list<string> */
    private function tags(string $source, string $name, ?string $requiringClass = null): array
    {
        $quoted = preg_quote($name, '/');
        preg_match_all('/<'.$quoted.'\b([^>]*)>/s', $source, $matches);

        $tags = [];
        foreach ($matches[1] as $attributes) {
            if ($requiringClass !== null && ! str_contains($attributes, $requiringClass)) {
                continue;
            }

            $tags[] = $attributes;
        }

        return $tags;
    }
}
