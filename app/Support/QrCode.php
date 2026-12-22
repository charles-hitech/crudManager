<?php

namespace App\Support;

/**
 * Small QR code encoder (ISO 18004): byte mode, error correction level L, versions 1-10 (up to 271 bytes).
 * Enough for the 2FA otpauth:// link. Output is an SVG string or the plain module matrix.
 */
final class QrCode
{
    /** Per version (index = version): [data codewords per block of group 1, blocks g1, data cw per block g2, blocks g2, EC codewords per block] */
    private const BLOCKS = [
        1 => [19, 1, 0, 0, 7],
        2 => [34, 1, 0, 0, 10],
        3 => [55, 1, 0, 0, 15],
        4 => [80, 1, 0, 0, 20],
        5 => [108, 1, 0, 0, 26],
        6 => [68, 2, 0, 0, 18],
        7 => [78, 2, 0, 0, 20],
        8 => [97, 2, 0, 0, 24],
        9 => [116, 2, 0, 0, 30],
        10 => [68, 2, 69, 2, 18],
    ];

    private const ALIGNMENT = [
        1 => [], 2 => [6, 18], 3 => [6, 22], 4 => [6, 26], 5 => [6, 30], 6 => [6, 34],
        7 => [6, 22, 38], 8 => [6, 24, 42], 9 => [6, 26, 46], 10 => [6, 28, 50],
    ];

    private const EC_LEVEL_L_BITS = 0b01;

    /** @var array<int,int>|null */
    private static ?array $exp = null;

    /** @var array<int,int>|null */
    private static ?array $log = null;

    /** The module matrix: rows of bool (true = dark), without quiet zone. */
    public static function matrix(string $text): array
    {
        if ($text === '') {
            throw new \InvalidArgumentException('Nothing to encode.');
        }
        $version = self::chooseVersion(strlen($text));
        $codewords = self::interleave(self::dataCodewords($text, $version), $version);

        return self::build($codewords, $version);
    }

    /** The QR code as an SVG string: $size px square with a quiet zone of $margin modules. */
    public static function svg(string $text, int $size = 192, int $margin = 1): string
    {
        $matrix = self::matrix($text);
        $n = count($matrix);
        $total = $n + 2 * $margin;
        $path = '';
        foreach ($matrix as $y => $row) {
            $x = 0;
            while ($x < $n) {
                if (! $row[$x]) {
                    $x++;

                    continue;
                }
                $start = $x;
                while ($x < $n && $row[$x]) {
                    $x++;
                }
                $path .= 'M'.($start + $margin).' '.($y + $margin).'h'.($x - $start).'v1h-'.($x - $start).'z';
            }
        }

        return '<?xml version="1.0" encoding="UTF-8"?>'."\n"
            .'<svg xmlns="http://www.w3.org/2000/svg" version="1.1" width="'.$size.'" height="'.$size.'" viewBox="0 0 '.$total.' '.$total.'" shape-rendering="crispEdges">'
            .'<rect x="0" y="0" width="'.$total.'" height="'.$total.'" fill="#fefefe"/>'
            .'<path fill="#000000" d="'.$path.'"/></svg>'."\n";
    }

    private static function chooseVersion(int $bytes): int
    {
        foreach (self::BLOCKS as $version => $b) {
            $dataBytes = $b[0] * $b[1] + $b[2] * $b[3];
            $countBits = $version <= 9 ? 8 : 16;
            if ((4 + $countBits + 8 * $bytes + 7) >> 3 <= $dataBytes && 4 + $countBits + 8 * $bytes <= 8 * $dataBytes) {
                return $version;
            }
        }
        throw new \InvalidArgumentException('Text is too long for the QR encoder (max 271 bytes).');
    }

    /** @return list<int> data codewords including padding */
    private static function dataCodewords(string $text, int $version): array
    {
        $b = self::BLOCKS[$version];
        $capacityBits = 8 * ($b[0] * $b[1] + $b[2] * $b[3]);
        $bits = '0100'.str_pad(decbin(strlen($text)), $version <= 9 ? 8 : 16, '0', STR_PAD_LEFT);
        foreach (str_split($text) as $char) {
            $bits .= str_pad(decbin(ord($char)), 8, '0', STR_PAD_LEFT);
        }
        $bits .= str_repeat('0', min(4, $capacityBits - strlen($bits)));
        $bits .= str_repeat('0', (8 - strlen($bits) % 8) % 8);
        $words = array_map('bindec', str_split($bits, 8));
        for ($pad = 0xEC; count($words) < $capacityBits / 8; $pad ^= 0xEC ^ 0x11) {
            $words[] = $pad;
        }

        return $words;
    }

    /** @return list<int> data blocks and their Reed-Solomon codewords, interleaved */
    private static function interleave(array $data, int $version): array
    {
        [$d1, $n1, $d2, $n2, $ecLen] = self::BLOCKS[$version];
        $blocks = [];
        $pos = 0;
        foreach ([[$d1, $n1], [$d2, $n2]] as [$len, $count]) {
            for ($i = 0; $i < $count; $i++) {
                $blocks[] = array_slice($data, $pos, $len);
                $pos += $len;
            }
        }
        $ecBlocks = array_map(fn (array $blk) => self::reedSolomon($blk, $ecLen), $blocks);

        $out = [];
        $maxData = max($d1, $d2);
        for ($i = 0; $i < $maxData; $i++) {
            foreach ($blocks as $blk) {
                if (isset($blk[$i])) {
                    $out[] = $blk[$i];
                }
            }
        }
        for ($i = 0; $i < $ecLen; $i++) {
            foreach ($ecBlocks as $ec) {
                $out[] = $ec[$i];
            }
        }

        return $out;
    }

    private static function initField(): void
    {
        if (self::$exp !== null) {
            return;
        }
        $exp = [];
        $log = array_fill(0, 256, 0);
        $x = 1;
        for ($i = 0; $i < 255; $i++) {
            $exp[$i] = $x;
            $log[$x] = $i;
            $x <<= 1;
            if ($x & 0x100) {
                $x ^= 0x11D;
            }
        }
        for ($i = 255; $i < 512; $i++) {
            $exp[$i] = $exp[$i - 255];
        }
        self::$exp = $exp;
        self::$log = $log;
    }

    /** @return list<int> $ecLen error correction codewords of the block */
    private static function reedSolomon(array $block, int $ecLen): array
    {
        self::initField();
        // generator polynomial: (x - a^0)(x - a^1)...(x - a^(ecLen-1)), highest degree first, leading 1 implied
        $gen = [1];
        for ($i = 0; $i < $ecLen; $i++) {
            $next = array_fill(0, count($gen) + 1, 0);
            foreach ($gen as $j => $coef) {
                $next[$j] ^= $coef;
                $next[$j + 1] ^= $coef === 0 ? 0 : self::$exp[self::$log[$coef] + $i];
            }
            $gen = $next;
        }

        $rem = array_fill(0, $ecLen, 0);
        foreach ($block as $byte) {
            $factor = $byte ^ array_shift($rem);
            $rem[] = 0;
            if ($factor !== 0) {
                for ($i = 0; $i < $ecLen; $i++) {
                    $g = $gen[$i + 1];
                    if ($g !== 0) {
                        $rem[$i] ^= self::$exp[self::$log[$g] + self::$log[$factor]];
                    }
                }
            }
        }

        return $rem;
    }

    private static function build(array $codewords, int $version): array
    {
        $n = 17 + 4 * $version;
        $base = array_fill(0, $n, array_fill(0, $n, null));
        $fn = array_fill(0, $n, array_fill(0, $n, false));

        $set = function (int $x, int $y, int $v) use (&$base, &$fn): void {
            $base[$y][$x] = $v;
            $fn[$y][$x] = true;
        };

        // finder patterns + separators
        foreach ([[0, 0], [$n - 7, 0], [0, $n - 7]] as [$ox, $oy]) {
            for ($dy = -1; $dy <= 7; $dy++) {
                for ($dx = -1; $dx <= 7; $dx++) {
                    $x = $ox + $dx;
                    $y = $oy + $dy;
                    if ($x < 0 || $y < 0 || $x >= $n || $y >= $n) {
                        continue;
                    }
                    $inside = $dx >= 0 && $dx <= 6 && $dy >= 0 && $dy <= 6;
                    $dark = $inside && ($dx === 0 || $dx === 6 || $dy === 0 || $dy === 6 || ($dx >= 2 && $dx <= 4 && $dy >= 2 && $dy <= 4));
                    $set($x, $y, $dark ? 1 : 0);
                }
            }
        }
        // timing patterns
        for ($i = 8; $i < $n - 8; $i++) {
            $set($i, 6, $i % 2 === 0 ? 1 : 0);
            $set(6, $i, $i % 2 === 0 ? 1 : 0);
        }
        // alignment patterns
        $pos = self::ALIGNMENT[$version];
        $last = count($pos) - 1;
        foreach ($pos as $i => $cy) {
            foreach ($pos as $j => $cx) {
                if (($i === 0 && $j === 0) || ($i === 0 && $j === $last) || ($i === $last && $j === 0)) {
                    continue;
                }
                for ($dy = -2; $dy <= 2; $dy++) {
                    for ($dx = -2; $dx <= 2; $dx++) {
                        $set($cx + $dx, $cy + $dy, max(abs($dx), abs($dy)) !== 1 ? 1 : 0);
                    }
                }
            }
        }
        // dark module, reserved format and version areas (filled in later)
        $set(8, $n - 8, 1);
        for ($i = 0; $i < 9; $i++) {
            $fn[8][$i] = $fn[$i][8] = true;
        }
        for ($i = 0; $i < 8; $i++) {
            $fn[8][$n - 1 - $i] = true;
            $fn[$n - 1 - $i][8] = true;
        }
        if ($version >= 7) {
            for ($i = 0; $i < 6; $i++) {
                for ($j = 0; $j < 3; $j++) {
                    $fn[$n - 11 + $j][$i] = $fn[$i][$n - 11 + $j] = true;
                }
            }
        }

        // data bits, zigzag from the bottom right, two columns at a time, skipping the vertical timing column
        $bits = [];
        foreach ($codewords as $cw) {
            for ($b = 7; $b >= 0; $b--) {
                $bits[] = ($cw >> $b) & 1;
            }
        }
        $data = $base;
        $k = 0;
        $up = true;
        for ($right = $n - 1; $right >= 1; $right -= 2) {
            if ($right === 6) {
                $right = 5;
            }
            for ($v = 0; $v < $n; $v++) {
                $y = $up ? $n - 1 - $v : $v;
                foreach ([$right, $right - 1] as $x) {
                    if (! $fn[$y][$x]) {
                        $data[$y][$x] = $bits[$k++] ?? 0;
                    }
                }
            }
            $up = ! $up;
        }

        // try the 8 masks, keep the lowest penalty (the first one on a tie)
        $best = null;
        $bestPenalty = PHP_INT_MAX;
        for ($mask = 0; $mask < 8; $mask++) {
            $m = self::applyMask($data, $fn, $n, $mask);
            self::putFormat($m, $n, $mask);
            if ($version >= 7) {
                self::putVersion($m, $n, $version);
            }
            $penalty = self::penalty($m, $n);
            if ($penalty < $bestPenalty) {
                $bestPenalty = $penalty;
                $best = $m;
            }
        }

        return array_map(fn (array $row) => array_map(fn ($v) => $v === 1, $row), $best);
    }

    private static function applyMask(array $data, array $fn, int $n, int $mask): array
    {
        for ($y = 0; $y < $n; $y++) {
            for ($x = 0; $x < $n; $x++) {
                if ($fn[$y][$x]) {
                    continue;
                }
                $flip = match ($mask) {
                    0 => ($y + $x) % 2 === 0,
                    1 => $y % 2 === 0,
                    2 => $x % 3 === 0,
                    3 => ($y + $x) % 3 === 0,
                    4 => (intdiv($y, 2) + intdiv($x, 3)) % 2 === 0,
                    5 => ($y * $x) % 2 + ($y * $x) % 3 === 0,
                    6 => (($y * $x) % 2 + ($y * $x) % 3) % 2 === 0,
                    default => (($y + $x) % 2 + ($y * $x) % 3) % 2 === 0,
                };
                if ($flip) {
                    $data[$y][$x] ^= 1;
                }
            }
        }

        return $data;
    }

    private static function bch(int $value, int $poly, int $shift): int
    {
        $msb = static fn (int $v): int => $v === 0 ? 0 : (int) floor(log($v, 2));
        $result = $value << $shift;
        $polyMsb = $msb($poly);
        while ($result !== 0 && $msb($result) >= $polyMsb) {
            $result ^= $poly << ($msb($result) - $polyMsb);
        }

        return ($value << $shift) | $result;
    }

    private static function putFormat(array &$m, int $n, int $mask): void
    {
        $bits = self::bch((self::EC_LEVEL_L_BITS << 3) | $mask, 0x537, 10) ^ 0x5412;
        $coords = [[8, 0], [8, 1], [8, 2], [8, 3], [8, 4], [8, 5], [8, 7], [8, 8], [7, 8], [5, 8], [4, 8], [3, 8], [2, 8], [1, 8], [0, 8]];
        for ($i = 0; $i < 15; $i++) {
            $bit = ($bits >> $i) & 1;
            [$x, $y] = $coords[$i];
            $m[$y][$x] = $bit;
            if ($i < 8) {
                $m[8][$n - $i - 1] = $bit;
            } else {
                $m[$n - 7 + ($i - 8)][8] = $bit;
            }
        }
    }

    private static function putVersion(array &$m, int $n, int $version): void
    {
        $bits = self::bch($version, 0x1F25, 12);
        $k = 0;
        for ($i = 0; $i < 6; $i++) {
            for ($j = 0; $j < 3; $j++) {
                $bit = ($bits >> $k++) & 1;
                $m[$n - 11 + $j][$i] = $bit;
                $m[$i][$n - 11 + $j] = $bit;
            }
        }
    }

    private static function penalty(array $m, int $n): int
    {
        $score = 0;
        // rule 1: runs of 5 or more equal modules, in rows and columns
        for ($a = 0; $a < $n; $a++) {
            foreach ([false, true] as $col) {
                $run = 1;
                for ($b = 1; $b < $n; $b++) {
                    $cur = $col ? $m[$b][$a] : $m[$a][$b];
                    $prev = $col ? $m[$b - 1][$a] : $m[$a][$b - 1];
                    if ($cur === $prev) {
                        $run++;
                    } else {
                        if ($run >= 5) {
                            $score += 3 + $run - 5;
                        }
                        $run = 1;
                    }
                }
                if ($run >= 5) {
                    $score += 3 + $run - 5;
                }
            }
        }
        // rule 2: 2x2 blocks of one colour
        for ($y = 0; $y < $n - 1; $y++) {
            for ($x = 0; $x < $n - 1; $x++) {
                $v = $m[$y][$x];
                if ($v === $m[$y][$x + 1] && $v === $m[$y + 1][$x] && $v === $m[$y + 1][$x + 1]) {
                    $score += 3;
                }
            }
        }
        // rule 3: finder-like 1:1:3:1:1 pattern (1011101) with four light modules on at least one side; counted once per position
        $core = [1, 0, 1, 1, 1, 0, 1];
        $light = static function (array $line, int $from, int $len) use ($n): bool {
            if ($from < 0 || $from + $len > $n) {
                return false;
            }
            for ($i = $from; $i < $from + $len; $i++) {
                if ($line[$i] !== 0) {
                    return false;
                }
            }

            return true;
        };
        for ($a = 0; $a < $n; $a++) {
            $row = $m[$a];
            $col = array_column($m, $a);
            for ($b = 0; $b + 7 <= $n; $b++) {
                if (array_slice($row, $b, 7) === $core && ($light($row, $b + 7, 4) || $light($row, $b - 4, 4))) {
                    $score += 40;
                }
                if (array_slice($col, $b, 7) === $core && ($light($col, $b + 7, 4) || $light($col, $b - 4, 4))) {
                    $score += 40;
                }
            }
        }
        // rule 4: balance of dark and light modules
        $dark = 0;
        foreach ($m as $row) {
            $dark += array_sum($row);
        }
        $score += (int) floor(abs($dark / ($n * $n) - 0.5) * 20) * 10;

        return $score;
    }
}
