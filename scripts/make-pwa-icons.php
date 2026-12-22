<?php

/**
 * One-off helper: makes the sharp app icons (installed app / home screen / splash) from the SyncCare mark in
 * public/assets/img/synccare-icon-256.png. The 256 px picture is pixelated, so the mark is rebuilt from its black and green
 * coverage: each colour is enlarged smoothly, cut at a crisp edge, then drawn on a big canvas and shrunk (anti-aliased).
 *
 *   php scripts/make-pwa-icons.php
 *
 * Writes public/assets/img/pwa/icon-192.png, icon-512.png, icon-maskable-512.png, public/apple-touch-icon.png (180) and public/favicon.png (64).
 */
$root = dirname(__DIR__);
$src = imagecreatefrompng($root.'/public/assets/img/synccare-icon-256.png');
[$w, $h] = [imagesx($src), imagesy($src)];

// Coverage of each colour (0..255), and the box the mark sits in.
$black = imagecreatetruecolor($w, $h);
$green = imagecreatetruecolor($w, $h);
imagefill($black, 0, 0, imagecolorallocate($black, 0, 0, 0));
imagefill($green, 0, 0, imagecolorallocate($green, 0, 0, 0));
[$x0, $y0, $x1, $y1] = [$w, $h, 0, 0];
for ($y = 0; $y < $h; $y++) {
    for ($x = 0; $x < $w; $x++) {
        $p = imagecolorsforindex($src, imagecolorat($src, $x, $y));
        $a = 1 - $p['alpha'] / 127; // GD alpha: 0 opaque .. 127 transparent
        if ($a <= 0.02) {
            continue;
        }
        $isGreen = $p['green'] > $p['red'] + 25 && $p['green'] > $p['blue'] + 25;
        // Light grey fringe pixels are anti-aliasing leftovers of the old picture, not part of the mark: black only counts by how dark it is.
        $lum = (0.3 * $p['red'] + 0.59 * $p['green'] + 0.11 * $p['blue']) / 255;
        $a = $isGreen ? $a : $a * max(0.0, min(1.0, (0.75 - $lum) / 0.5));
        if ($a <= 0.02) {
            continue;
        }
        $v = (int) round($a * 255);
        imagesetpixel($isGreen ? $green : $black, $x, $y, ($v << 16) | ($v << 8) | $v);
        [$x0, $y0, $x1, $y1] = [min($x0, $x), min($y0, $y), max($x1, $x), max($y1, $y)];
    }
}
// A little blur before enlarging smooths the stair-steps of the 256 px picture; the later cut-off keeps the edge crisp.
foreach ([$black, $green] as $m) {
    for ($i = 0; $i < 6; $i++) {
        imagefilter($m, IMG_FILTER_GAUSSIAN_BLUR);
    }
}
$bw = $x1 - $x0 + 1;
$bh = $y1 - $y0 + 1;
$black = imagecrop($black, ['x' => $x0, 'y' => $y0, 'width' => $bw, 'height' => $bh]);
$green = imagecrop($green, ['x' => $x0, 'y' => $y0, 'width' => $bw, 'height' => $bh]);

/** @param string|null $bg 'ffffff' or null for a transparent background */
function render(GdImage $black, GdImage $green, int $bw, int $bh, int $size, float $pad, ?string $bg, int $ss = 3): GdImage
{
    $W = $size * $ss;
    $box = $W * (1 - 2 * $pad);
    $k = $box / max($bw, $bh);
    $mw = (int) round($bw * $k);
    $mh = (int) round($bh * $k);
    $ox = intdiv($W - $mw, 2);
    $oy = intdiv($W - $mh, 2);
    $B = imagescale($black, $mw, $mh, IMG_BICUBIC);
    $G = imagescale($green, $mw, $mh, IMG_BICUBIC);

    $big = imagecreatetruecolor($W, $W);
    imagealphablending($big, false);
    imagesavealpha($big, true);
    $bgc = $bg ? (hexdec(substr($bg, 0, 2)) << 16 | hexdec(substr($bg, 2, 2)) << 8 | hexdec(substr($bg, 4, 2))) : null;
    imagefill($big, 0, 0, $bgc !== null ? $bgc : imagecolorallocatealpha($big, 255, 255, 255, 127));

    $edge = fn (float $v) => $v <= 0.45 ? 0.0 : ($v >= 0.55 ? 1.0 : ($v - 0.45) / 0.10); // crisp, only the last sliver is soft
    for ($y = 0; $y < $mh; $y++) {
        for ($x = 0; $x < $mw; $x++) {
            $cb = $edge((imagecolorat($B, $x, $y) & 0xFF) / 255);
            $cg = $edge((imagecolorat($G, $x, $y) & 0xFF) / 255);
            if ($cb <= 0 && $cg <= 0) {
                continue;
            }
            [$r, $g, $b, $cov] = $cg > $cb ? [0x5A, 0xB0, 0x1A, $cg] : [0, 0, 0, $cb];
            if ($bgc !== null) {
                $r = (int) round($r * $cov + (($bgc >> 16) & 255) * (1 - $cov));
                $g = (int) round($g * $cov + (($bgc >> 8) & 255) * (1 - $cov));
                $b = (int) round($b * $cov + ($bgc & 255) * (1 - $cov));
                imagesetpixel($big, $ox + $x, $oy + $y, ($r << 16) | ($g << 8) | $b);
            } else {
                imagesetpixel($big, $ox + $x, $oy + $y, ($r << 16) | ($g << 8) | $b | ((int) round(127 * (1 - $cov)) << 24));
            }
        }
    }
    $out = imagecreatetruecolor($size, $size);
    imagealphablending($out, false);
    imagesavealpha($out, true);
    imagefill($out, 0, 0, imagecolorallocatealpha($out, 255, 255, 255, 127));
    imagecopyresampled($out, $big, 0, 0, 0, 0, $size, $size, $W, $W);

    return $out;
}

@mkdir($root.'/public/assets/img/pwa', 0775, true);
$jobs = [
    // file, size, padding, background
    ['public/assets/img/pwa/icon-192.png', 192, 0.12, 'ffffff'],
    ['public/assets/img/pwa/icon-512.png', 512, 0.10, 'ffffff'],
    ['public/assets/img/pwa/icon-maskable-512.png', 512, 0.24, 'ffffff'], // mark stays inside the central safe zone
    ['public/apple-touch-icon.png', 180, 0.12, 'ffffff'],                   // iOS wants an opaque square
    ['public/favicon.png', 64, 0.04, null],
];
foreach ($jobs as [$file, $size, $pad, $bg]) {
    $img = render($black, $green, $bw, $bh, $size, $pad, $bg, $size > 256 ? 2 : 4);
    imagepng($img, $root.'/'.$file, 9);
    echo $file, ' ', $size, 'x', $size, ' ', filesize($root.'/'.$file), " bytes\n";
}
