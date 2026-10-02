<?php

namespace Tests\Feature;

use App\Services\MacManufacturerRegistryService;
use Tests\TestCase;

class MacRegistryCommandTest extends TestCase
{
    private string $directory;

    protected function setUp(): void
    {
        parent::setUp();
        $this->directory = sys_get_temp_dir().DIRECTORY_SEPARATOR.'macho-command-'.bin2hex(random_bytes(6));
        mkdir($this->directory, 0775, true);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->directory.DIRECTORY_SEPARATOR.'*') ?: [] as $path) {
            if (is_file($path)) {
                unlink($path);
            }
        }

        if (is_dir($this->directory)) {
            rmdir($this->directory);
        }

        parent::tearDown();
    }

    public function test_import_command_uses_explicit_local_file_and_populates_bound_cache(): void
    {
        $cache = $this->directory.DIRECTORY_SEPARATOR.'registry.json';
        $csv = $this->directory.DIRECTORY_SEPARATOR.'mal.csv';
        file_put_contents($csv, implode("\n", [
            'Registry,Assignment,Organization Name,Organization Address',
            'MA-L,203040,Command Fixture Organization,Discarded Address',
        ]));
        $this->app->instance(MacManufacturerRegistryService::class, new MacManufacturerRegistryService($cache));

        $this->artisan('macho:import-mac-registry', ['--ma-l' => $csv])
            ->expectsOutput('MAC manufacturer registry cache replaced successfully.')
            ->expectsOutput('Assignments imported: 1')
            ->assertExitCode(0);

        $this->assertFileExists($cache);
        $this->assertStringNotContainsString('Discarded Address', file_get_contents($cache));
    }

    public function test_import_command_requires_at_least_one_explicit_file(): void
    {
        $cache = $this->directory.DIRECTORY_SEPARATOR.'registry.json';
        $this->app->instance(MacManufacturerRegistryService::class, new MacManufacturerRegistryService($cache));

        $this->artisan('macho:import-mac-registry')
            ->expectsOutputToContain('At least one local IEEE registry CSV file is required.')
            ->assertExitCode(1);

        $this->assertFileDoesNotExist($cache);
    }
}
