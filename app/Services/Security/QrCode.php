<?php

namespace App\Services\Security;

use InvalidArgumentException;

/**
 * Small byte-mode QR encoder (versions 1-12, error correction level M).
 * Runs locally so setup secrets never leave the server.
 */
class QrCode
{
    /** version => [ec codewords per block, [blocks, data codewords], [blocks, data codewords]] */
    private const BLOCKS = [
        1 => [10, [1, 16], [0, 0]],
        2 => [16, [1, 28], [0, 0]],
        3 => [26, [1, 44], [0, 0]],
        4 => [18, [2, 32], [0, 0]],
        5 => [24, [2, 43], [0, 0]],
        6 => [16, [4, 27], [0, 0]],
        7 => [18, [4, 31], [0, 0]],
        8 => [22, [2, 38], [2, 39]],
        9 => [22, [3, 36], [2, 37]],
        10 => [26, [4, 43], [1, 44]],
        11 => [30, [1, 50], [4, 51]],
        12 => [22, [6, 36], [2, 37]],
    ];

    private const ALIGNMENT = [
        1 => [], 2 => [6, 18], 3 => [6, 22], 4 => [6, 26], 5 => [6, 30], 6 => [6, 34],
        7 => [6, 22, 38], 8 => [6, 24, 42], 9 => [6, 26, 46], 10 => [6, 28, 50],
        11 => [6, 30, 54], 12 => [6, 32, 58],
    ];

    private array $modules = [];

    private array $reserved = [];

    private int $size = 0;

    public function svg(string $data, int $pixels = 192): string
    {
        $matrix = $this->matrix($data);
        $size = count($matrix);
        $path = '';

        foreach ($matrix as $y => $row) {
            foreach ($row as $x => $dark) {
                if ($dark) {
                    $path .= 'M'.($x + 4).' '.($y + 4).'h1v1h-1z';
                }
            }
        }

        $box = $size + 8;

        return '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 '.$box.' '.$box.'" width="'.$pixels.'" height="'.$pixels.'" shape-rendering="crispEdges" role="img" aria-label="QR code">'
            .'<rect width="100%" height="100%" fill="#fff"/><path d="'.$path.'" fill="#000"/></svg>';
    }

    /**
     * @return list<list<bool>>
     */
    public function matrix(string $data): array
    {
        $version = $this->versionFor(strlen($data));
        $codewords = $this->codewords($data, $version);

        $this->size = 17 + 4 * $version;
        $this->modules = array_fill(0, $this->size, array_fill(0, $this->size, false));
        $this->reserved = $this->modules;

        $this->drawFunctionPatterns($version);
        $this->drawCodewords($codewords);

        $best = null;
        $bestPenalty = PHP_INT_MAX;
        for ($mask = 0; $mask < 8; $mask++) {
            $this->applyMask($mask);
            $this->drawFormat($mask);
            $penalty = $this->penalty();
            if ($penalty < $bestPenalty) {
                [$best, $bestPenalty] = [$mask, $penalty];
            }
            $this->applyMask($mask);
        }

        $this->applyMask($best);
        $this->drawFormat($best);

        return $this->modules;
    }

    private function capacity(int $version): int
    {
        [, [$a, $b], [$c, $d]] = self::BLOCKS[$version];

        return $a * $b + $c * $d;
    }

    private function versionFor(int $length): int
    {
        foreach (array_keys(self::BLOCKS) as $version) {
            $header = 4 + ($version < 10 ? 8 : 16);
            if ($header + 8 * $length <= 8 * $this->capacity($version)) {
                return $version;
            }
        }

        throw new InvalidArgumentException('Data is too long for this QR encoder.');
    }

    private function codewords(string $data, int $version): array
    {
        $capacity = $this->capacity($version);
        $bits = '0100'.str_pad(decbin(strlen($data)), $version < 10 ? 8 : 16, '0', STR_PAD_LEFT);
        foreach (str_split($data) as $byte) {
            $bits .= str_pad(decbin(ord($byte)), 8, '0', STR_PAD_LEFT);
        }
        $bits .= str_repeat('0', min(4, 8 * $capacity - strlen($bits)));
        $bits .= str_repeat('0', (8 - strlen($bits) % 8) % 8);

        $bytes = array_map('bindec', str_split($bits, 8));
        for ($pad = 0xEC; count($bytes) < $capacity; $pad ^= 0xEC ^ 0x11) {
            $bytes[] = $pad;
        }

        [$ecLength, $group1, $group2] = self::BLOCKS[$version];
        $generator = $this->generator($ecLength);
        $blocks = [];
        $ecBlocks = [];
        $offset = 0;
        foreach ([$group1, $group2] as [$count, $length]) {
            for ($i = 0; $i < $count; $i++) {
                $block = array_slice($bytes, $offset, $length);
                $offset += $length;
                $blocks[] = $block;
                $ecBlocks[] = $this->remainder($block, $generator);
            }
        }

        $result = [];
        foreach ([$blocks, $ecBlocks] as $set) {
            $longest = max(array_map('count', $set));
            for ($i = 0; $i < $longest; $i++) {
                foreach ($set as $block) {
                    if (isset($block[$i])) {
                        $result[] = $block[$i];
                    }
                }
            }
        }

        return $result;
    }

    private function multiply(int $x, int $y): int
    {
        $z = 0;
        for ($i = 7; $i >= 0; $i--) {
            $z = ($z << 1) ^ (($z >> 7) * 0x11D);
            $z ^= (($y >> $i) & 1) * $x;
        }

        return $z;
    }

    private function generator(int $degree): array
    {
        $result = array_fill(0, $degree, 0);
        $result[$degree - 1] = 1;
        $root = 1;
        for ($i = 0; $i < $degree; $i++) {
            for ($j = 0; $j < $degree; $j++) {
                $result[$j] = $this->multiply($result[$j], $root);
                if ($j + 1 < $degree) {
                    $result[$j] ^= $result[$j + 1];
                }
            }
            $root = $this->multiply($root, 2);
        }

        return $result;
    }

    private function remainder(array $data, array $generator): array
    {
        $result = array_fill(0, count($generator), 0);
        foreach ($data as $byte) {
            $factor = $byte ^ array_shift($result);
            $result[] = 0;
            foreach ($generator as $i => $coefficient) {
                $result[$i] ^= $this->multiply($coefficient, $factor);
            }
        }

        return $result;
    }

    private function set(int $x, int $y, bool $dark): void
    {
        $this->modules[$y][$x] = $dark;
        $this->reserved[$y][$x] = true;
    }

    private function drawFunctionPatterns(int $version): void
    {
        for ($i = 0; $i < $this->size; $i++) {
            $this->set(6, $i, $i % 2 === 0);
            $this->set($i, 6, $i % 2 === 0);
        }

        foreach ([[3, 3], [$this->size - 4, 3], [3, $this->size - 4]] as [$cx, $cy]) {
            for ($dy = -4; $dy <= 4; $dy++) {
                for ($dx = -4; $dx <= 4; $dx++) {
                    [$x, $y] = [$cx + $dx, $cy + $dy];
                    $distance = max(abs($dx), abs($dy));
                    if ($x >= 0 && $x < $this->size && $y >= 0 && $y < $this->size) {
                        $this->set($x, $y, $distance !== 2 && $distance !== 4);
                    }
                }
            }
        }

        $positions = self::ALIGNMENT[$version];
        $last = count($positions) - 1;
        foreach ($positions as $i => $cx) {
            foreach ($positions as $j => $cy) {
                if (($i === 0 && $j === 0) || ($i === 0 && $j === $last) || ($i === $last && $j === 0)) {
                    continue;
                }
                for ($dy = -2; $dy <= 2; $dy++) {
                    for ($dx = -2; $dx <= 2; $dx++) {
                        $this->set($cx + $dx, $cy + $dy, max(abs($dx), abs($dy)) !== 1);
                    }
                }
            }
        }

        $this->drawFormat(0);

        if ($version >= 7) {
            $remainder = $version;
            for ($i = 0; $i < 12; $i++) {
                $remainder = ($remainder << 1) ^ (($remainder >> 11) * 0x1F25);
            }
            $bits = ($version << 12) | $remainder;
            for ($i = 0; $i < 18; $i++) {
                $dark = (($bits >> $i) & 1) === 1;
                $a = $this->size - 11 + $i % 3;
                $b = intdiv($i, 3);
                $this->set($a, $b, $dark);
                $this->set($b, $a, $dark);
            }
        }
    }

    private function drawFormat(int $mask): void
    {
        $data = $mask; // Level M has format bits 00.
        $remainder = $data;
        for ($i = 0; $i < 10; $i++) {
            $remainder = ($remainder << 1) ^ (($remainder >> 9) * 0x537);
        }
        $bits = (($data << 10) | $remainder) ^ 0x5412;
        $bit = fn (int $i): bool => (($bits >> $i) & 1) === 1;

        for ($i = 0; $i <= 5; $i++) {
            $this->set(8, $i, $bit($i));
        }
        $this->set(8, 7, $bit(6));
        $this->set(8, 8, $bit(7));
        $this->set(7, 8, $bit(8));
        for ($i = 9; $i < 15; $i++) {
            $this->set(14 - $i, 8, $bit($i));
        }

        for ($i = 0; $i < 8; $i++) {
            $this->set($this->size - 1 - $i, 8, $bit($i));
        }
        for ($i = 8; $i < 15; $i++) {
            $this->set(8, $this->size - 15 + $i, $bit($i));
        }
        $this->set(8, $this->size - 8, true);
    }

    private function drawCodewords(array $codewords): void
    {
        $i = 0;
        $total = count($codewords) * 8;

        for ($right = $this->size - 1; $right >= 1; $right -= 2) {
            if ($right === 6) {
                $right = 5;
            }
            for ($vertical = 0; $vertical < $this->size; $vertical++) {
                for ($j = 0; $j < 2; $j++) {
                    $x = $right - $j;
                    $upward = (($right + 1) & 2) === 0;
                    $y = $upward ? $this->size - 1 - $vertical : $vertical;
                    if (! $this->reserved[$y][$x] && $i < $total) {
                        $this->modules[$y][$x] = (($codewords[$i >> 3] >> (7 - ($i & 7))) & 1) === 1;
                        $i++;
                    }
                }
            }
        }
    }

    private function applyMask(int $mask): void
    {
        for ($y = 0; $y < $this->size; $y++) {
            for ($x = 0; $x < $this->size; $x++) {
                if ($this->reserved[$y][$x]) {
                    continue;
                }
                $invert = match ($mask) {
                    0 => ($x + $y) % 2 === 0,
                    1 => $y % 2 === 0,
                    2 => $x % 3 === 0,
                    3 => ($x + $y) % 3 === 0,
                    4 => (intdiv($x, 3) + intdiv($y, 2)) % 2 === 0,
                    5 => $x * $y % 2 + $x * $y % 3 === 0,
                    6 => ($x * $y % 2 + $x * $y % 3) % 2 === 0,
                    7 => (($x + $y) % 2 + $x * $y % 3) % 2 === 0,
                };
                if ($invert) {
                    $this->modules[$y][$x] = ! $this->modules[$y][$x];
                }
            }
        }
    }

    private function penalty(): int
    {
        $penalty = 0;
        $dark = 0;
        $n = $this->size;

        for ($a = 0; $a < $n; $a++) {
            $rowRun = $colRun = 1;
            for ($b = 0; $b < $n; $b++) {
                $dark += (int) $this->modules[$a][$b];
                if ($b > 0) {
                    $rowRun = $this->modules[$a][$b] === $this->modules[$a][$b - 1] ? $rowRun + 1 : 1;
                    $colRun = $this->modules[$b][$a] === $this->modules[$b - 1][$a] ? $colRun + 1 : 1;
                    foreach ([$rowRun, $colRun] as $run) {
                        $penalty += $run === 5 ? 3 : ($run > 5 ? 1 : 0);
                    }
                }
                if ($a > 0 && $b > 0) {
                    $c = $this->modules[$a][$b];
                    if ($c === $this->modules[$a - 1][$b] && $c === $this->modules[$a][$b - 1] && $c === $this->modules[$a - 1][$b - 1]) {
                        $penalty += 3;
                    }
                }
            }
        }

        return $penalty + 10 * intdiv(abs($dark * 20 - $n * $n * 10), $n * $n);
    }
}
