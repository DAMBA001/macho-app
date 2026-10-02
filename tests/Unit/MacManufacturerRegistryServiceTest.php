<?php

namespace Tests\Unit;

use App\Services\MacManufacturerRegistryService;
use PHPUnit\Framework\TestCase;
use UnexpectedValueException;

class MacManufacturerRegistryServiceTest extends TestCase
{
    private string $directory;

    private string $cachePath;

    protected function setUp(): void
    {
        parent::setUp();

        $this->directory = sys_get_temp_dir().DIRECTORY_SEPARATOR.'macho-registry-'.bin2hex(random_bytes(6));
        mkdir($this->directory, 0775, true);
        $this->cachePath = $this->directory.DIRECTORY_SEPARATOR.'registry.json';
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

    public function test_imports_all_supported_registries_and_uses_longest_prefix(): void
    {
        $service = new MacManufacturerRegistryService($this->cachePath);
        $result = $service->import([
            'MA-L' => $this->csv('mal.csv', [['MA-L', '102030', 'Mock MA-L', 'Discarded Postal Address']]),
            'MA-M' => $this->csv('mam.csv', [['MA-M', '1020304', 'Mock MA-M', 'Discarded Postal Address']]),
            'MA-S' => $this->csv('mas.csv', [['MA-S', '102030405', 'Mock MA-S', 'Discarded Postal Address']]),
            'IAB' => $this->csv('iab.csv', [['IAB', '506070809', 'Mock IAB', 'Discarded Postal Address']]),
        ]);

        $this->assertSame(4, $result['total']);
        $this->assertSame('Mock MA-S', $service->resolve('10:20:30:40:5A:BC')['organization']);
        $this->assertSame(36, $service->resolve('10:20:30:40:5A:BC')['prefix_length']);
        $this->assertSame('MA-S', $service->resolve('10:20:30:40:5A:BC')['registry']);
        $this->assertSame('Mock IAB', $service->resolve('50:60:70:80:9A:BC')['organization']);
        $this->assertSame('IAB', $service->resolve('50:60:70:80:9A:BC')['registry']);
        $this->assertStringNotContainsString('Discarded Postal Address', file_get_contents($this->cachePath));
    }

    public function test_resolves_ma_l_and_ma_m_when_no_more_specific_assignment_exists(): void
    {
        $service = new MacManufacturerRegistryService($this->cachePath);
        $service->import([
            'MA-L' => $this->csv('mal.csv', [['MA-L', '203040', 'Mock MA-L', 'Private Address']]),
            'MA-M' => $this->csv('mam.csv', [['MA-M', '3040506', 'Mock MA-M', 'Private Address']]),
        ]);

        $maL = $service->resolve('20:30:40:AA:BB:CC');
        $maM = $service->resolve('30:40:50:6A:BB:CC');

        $this->assertSame('MA-L', $maL['registry']);
        $this->assertSame(24, $maL['prefix_length']);
        $this->assertSame('MA-M', $maM['registry']);
        $this->assertSame(28, $maM['prefix_length']);
    }

    public function test_duplicate_identical_assignment_is_deduplicated(): void
    {
        $service = new MacManufacturerRegistryService($this->cachePath);
        $result = $service->import([
            'MA-L' => $this->csv('duplicates.csv', [
                ['MA-L', '203040', 'Mock Organization', 'Address One'],
                ['MA-L', '203040', 'Mock Organization', 'Address Two'],
            ]),
        ]);

        $this->assertSame(1, $result['total']);
    }

    public function test_malformed_or_conflicting_import_leaves_existing_cache_unchanged(): void
    {
        $service = new MacManufacturerRegistryService($this->cachePath);
        $service->import([
            'MA-L' => $this->csv('good.csv', [['MA-L', '203040', 'Known Good', 'Private Address']]),
        ]);
        $goodCache = file_get_contents($this->cachePath);

        try {
            $service->import([
                'MA-L' => $this->csv('bad.csv', [['MA-L', 'GG203040', 'Malformed', 'Private Address']]),
            ]);
            $this->fail('Malformed assignment should fail import.');
        } catch (UnexpectedValueException) {
            $this->assertSame($goodCache, file_get_contents($this->cachePath));
        }

        try {
            $service->import([
                'MA-L' => $this->csv('conflict.csv', [
                    ['MA-L', '203040', 'First', 'Private Address'],
                    ['MA-L', '203040', 'Second', 'Private Address'],
                ]),
            ]);
            $this->fail('Conflicting duplicate should fail import.');
        } catch (UnexpectedValueException) {
            $this->assertSame($goodCache, file_get_contents($this->cachePath));
        }
    }

    public function test_atomic_replacement_updates_an_existing_cache(): void
    {
        $service = new MacManufacturerRegistryService($this->cachePath);
        $service->import(['MA-L' => $this->csv('first.csv', [['MA-L', '203040', 'First', 'Address']])]);
        $service->import(['MA-L' => $this->csv('second.csv', [['MA-L', '203040', 'Second', 'Address']])]);

        $freshService = new MacManufacturerRegistryService($this->cachePath);
        $this->assertSame('Second', $freshService->resolve('20:30:40:AA:BB:CC')['organization']);
        $this->assertSame([], glob($this->directory.DIRECTORY_SEPARATOR.'mac-registry-*') ?: []);
    }

    public function test_missing_or_malformed_cache_is_graceful(): void
    {
        $missing = new MacManufacturerRegistryService($this->cachePath);
        $this->assertSame('registry_unavailable', $missing->resolve('20:30:40:AA:BB:CC')['status']);

        file_put_contents($this->cachePath, '{bad json');
        $malformed = new MacManufacturerRegistryService($this->cachePath);
        $this->assertSame('registry_unavailable', $malformed->resolve('20:30:40:AA:BB:CC')['status']);

        file_put_contents($this->cachePath, json_encode([
            'schema_version' => 1,
            'assignments' => ['24' => ['203040' => ['unexpected' => 'shape']], '28' => [], '36' => []],
        ]));
        $badEntry = new MacManufacturerRegistryService($this->cachePath);
        $this->assertSame('unresolved', $badEntry->resolve('20:30:40:AA:BB:CC')['status']);
    }

    public function test_local_multicast_unknown_and_malformed_macs_are_distinct(): void
    {
        $service = new MacManufacturerRegistryService($this->cachePath);
        $service->import(['MA-L' => $this->csv('mal.csv', [['MA-L', '102030', 'Global Match', 'Address']])]);

        $this->assertSame('local', $service->resolve('12:20:30:40:50:60')['status']);
        $this->assertSame('multicast', $service->resolve('11:20:30:40:50:60')['status']);
        $this->assertSame('unresolved', $service->resolve('20:30:40:50:60:70')['status']);
        $this->assertSame('invalid', $service->resolve('10:20-30:40:50:60')['status']);
        $this->assertArrayNotHasKey('organization', $service->resolve('12:20:30:40:50:60'));
        $this->assertArrayNotHasKey('organization', $service->resolve('11:20:30:40:50:60'));
    }

    private function csv(string $name, array $rows): string
    {
        $path = $this->directory.DIRECTORY_SEPARATOR.$name;
        $handle = fopen($path, 'wb');
        fputcsv($handle, ['Registry', 'Assignment', 'Organization Name', 'Organization Address'], escape: '');

        foreach ($rows as $row) {
            fputcsv($handle, $row, escape: '');
        }

        fclose($handle);

        return $path;
    }
}
