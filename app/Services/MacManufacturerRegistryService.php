<?php

namespace App\Services;

use InvalidArgumentException;
use RuntimeException;
use UnexpectedValueException;

class MacManufacturerRegistryService
{
    private const CACHE_SCHEMA_VERSION = 1;

    private const REGISTRY_PREFIX_LENGTHS = [
        'MA-L' => 24,
        'MA-M' => 28,
        'MA-S' => 36,
        'IAB' => 36,
    ];

    private ?array $cache = null;

    private bool $cacheLoaded = false;

    public function __construct(private ?string $cachePath = null)
    {
        $this->cachePath ??= dirname(__DIR__, 2).DIRECTORY_SEPARATOR.'storage'
            .DIRECTORY_SEPARATOR.'app'.DIRECTORY_SEPARATOR.'macho'
            .DIRECTORY_SEPARATOR.'mac-manufacturer-registry.json';
    }

    public function cachePath(): string
    {
        return (string) $this->cachePath;
    }

    public function import(array $registryFiles): array
    {
        if ($registryFiles === []) {
            throw new InvalidArgumentException('At least one local IEEE registry CSV file is required.');
        }

        $assignments = ['24' => [], '28' => [], '36' => []];
        $counts = [];

        foreach ($registryFiles as $registry => $path) {
            $registry = strtoupper((string) $registry);
            if (! isset(self::REGISTRY_PREFIX_LENGTHS[$registry])) {
                throw new InvalidArgumentException("Unsupported IEEE registry: {$registry}");
            }

            $counts[$registry] = $this->parseRegistryCsv(
                registry: $registry,
                path: (string) $path,
                assignments: $assignments
            );
        }

        foreach ($assignments as &$entries) {
            ksort($entries);
        }
        unset($entries);
        ksort($counts);

        $cache = [
            'schema_version' => self::CACHE_SCHEMA_VERSION,
            'assignments' => $assignments,
            'counts' => $counts,
        ];

        $this->replaceCacheAtomically($cache);
        $this->cache = $cache;
        $this->cacheLoaded = true;

        return [
            'cache_path' => $this->cachePath(),
            'counts' => $counts,
            'total' => array_sum($counts),
        ];
    }

    public function resolve(string $mac): array
    {
        $normalized = $this->normalizeMac($mac);
        if ($normalized === null) {
            return ['status' => 'invalid'];
        }

        $firstOctet = hexdec(substr($normalized, 0, 2));
        if (($firstOctet & 0x01) !== 0) {
            return ['status' => 'multicast'];
        }

        if (($firstOctet & 0x02) !== 0) {
            return ['status' => 'local'];
        }

        $cache = $this->loadCache();
        if ($cache === null) {
            return ['status' => 'registry_unavailable'];
        }

        $hex = str_replace(':', '', $normalized);

        foreach ([36, 28, 24] as $prefixLength) {
            $prefix = substr($hex, 0, intdiv($prefixLength, 4));
            $assignment = $cache['assignments'][(string) $prefixLength][$prefix] ?? null;

            if (is_array($assignment)
                && is_string($assignment['organization'] ?? null)
                && is_string($assignment['registry'] ?? null)
                && (self::REGISTRY_PREFIX_LENGTHS[$assignment['registry']] ?? null) === $prefixLength) {
                return [
                    'status' => 'matched',
                    'organization' => $assignment['organization'],
                    'registry' => $assignment['registry'],
                    'prefix' => $prefix,
                    'prefix_length' => $prefixLength,
                    'source' => 'ieee',
                ];
            }
        }

        return ['status' => 'unresolved'];
    }

    public function resolveMany(array $macs): array
    {
        $normalizedMacs = [];

        foreach ($macs as $mac) {
            if (! is_string($mac)) {
                continue;
            }

            $normalized = $this->normalizeMac($mac);
            if ($normalized !== null) {
                $normalizedMacs[$normalized] = true;
            }
        }

        ksort($normalizedMacs);
        $resolved = [];

        foreach (array_keys($normalizedMacs) as $mac) {
            $resolved[$mac] = $this->resolve($mac);
        }

        return $resolved;
    }

    public function normalizeMac(string $mac): ?string
    {
        $candidate = trim($mac);

        if (preg_match('/^[A-Fa-f0-9]{12}$/', $candidate)) {
            $hex = $candidate;
        } elseif (preg_match('/^[A-Fa-f0-9]{2}([:-])(?:[A-Fa-f0-9]{2}\1){4}[A-Fa-f0-9]{2}$/', $candidate)) {
            $hex = preg_replace('/[:-]/', '', $candidate);
        } elseif (preg_match('/^[A-Fa-f0-9]{4}(?:\.[A-Fa-f0-9]{4}){2}$/', $candidate)) {
            $hex = str_replace('.', '', $candidate);
        } else {
            return null;
        }

        return implode(':', str_split(strtoupper((string) $hex), 2));
    }

    private function parseRegistryCsv(string $registry, string $path, array &$assignments): int
    {
        if (! is_file($path) || ! is_readable($path)) {
            throw new InvalidArgumentException("Registry CSV is not readable: {$path}");
        }

        $handle = fopen($path, 'rb');
        if ($handle === false) {
            throw new RuntimeException("Unable to open registry CSV: {$path}");
        }

        try {
            $headers = fgetcsv($handle, escape: '');
            if (! is_array($headers)) {
                throw new UnexpectedValueException("Registry CSV has no header: {$path}");
            }

            $headerMap = [];
            foreach ($headers as $index => $header) {
                $headerMap[strtolower(trim((string) $header))] = $index;
            }

            foreach (['registry', 'assignment', 'organization name'] as $required) {
                if (! array_key_exists($required, $headerMap)) {
                    throw new UnexpectedValueException("Registry CSV is missing '{$required}': {$path}");
                }
            }

            $count = 0;
            while (($row = fgetcsv($handle, escape: '')) !== false) {
                if ($row === [null] || $row === []) {
                    continue;
                }

                $rowRegistry = strtoupper(trim((string) ($row[$headerMap['registry']] ?? '')));
                $assignment = strtoupper(preg_replace('/[-:.\s]/', '', trim((string) ($row[$headerMap['assignment']] ?? ''))) ?? '');
                $organization = trim((string) ($row[$headerMap['organization name']] ?? ''));
                $prefixLength = self::REGISTRY_PREFIX_LENGTHS[$registry];
                $expectedHexLength = intdiv($prefixLength, 4);

                if ($rowRegistry !== $registry || ! preg_match('/^[A-F0-9]+$/', $assignment) || strlen($assignment) !== $expectedHexLength || $organization === '') {
                    throw new UnexpectedValueException("Malformed {$registry} registry row in {$path}");
                }

                $lengthKey = (string) $prefixLength;
                $existing = $assignments[$lengthKey][$assignment] ?? null;
                $entry = [
                    'organization' => $organization,
                    'registry' => $registry,
                ];

                if ($existing !== null && $existing !== $entry) {
                    throw new UnexpectedValueException("Conflicting duplicate assignment {$assignment} in {$path}");
                }

                if ($existing === null) {
                    $assignments[$lengthKey][$assignment] = $entry;
                    $count++;
                }
            }

            return $count;
        } finally {
            fclose($handle);
        }
    }

    private function replaceCacheAtomically(array $cache): void
    {
        $directory = dirname($this->cachePath());
        if (! is_dir($directory) && ! mkdir($directory, 0775, true) && ! is_dir($directory)) {
            throw new RuntimeException("Unable to create manufacturer cache directory: {$directory}");
        }

        $json = json_encode($cache, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR).PHP_EOL;
        $temporary = tempnam($directory, 'mac-registry-');
        if ($temporary === false) {
            throw new RuntimeException('Unable to create temporary manufacturer cache file.');
        }

        try {
            if (file_put_contents($temporary, $json, LOCK_EX) !== strlen($json)) {
                throw new RuntimeException('Unable to write complete manufacturer cache.');
            }

            if (! rename($temporary, $this->cachePath())) {
                throw new RuntimeException('Unable to atomically replace manufacturer cache.');
            }
        } finally {
            if (is_file($temporary)) {
                unlink($temporary);
            }
        }
    }

    private function loadCache(): ?array
    {
        if ($this->cacheLoaded) {
            return $this->cache;
        }

        $this->cacheLoaded = true;
        if (! is_file($this->cachePath()) || ! is_readable($this->cachePath())) {
            return null;
        }

        $decoded = json_decode((string) file_get_contents($this->cachePath()), true);
        if (! is_array($decoded)
            || ($decoded['schema_version'] ?? null) !== self::CACHE_SCHEMA_VERSION
            || ! is_array($decoded['assignments'] ?? null)) {
            return null;
        }

        foreach (['24', '28', '36'] as $length) {
            if (! is_array($decoded['assignments'][$length] ?? null)) {
                return null;
            }
        }

        $this->cache = $decoded;

        return $this->cache;
    }
}
