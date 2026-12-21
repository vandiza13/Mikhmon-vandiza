<?php
declare(strict_types=1);
/** Uji struktur QR Code. Jalankan: php tests/qrcode_test.php */
require dirname(__DIR__) . '/src/qrcode.php';

$pass = 0;
$fail = 0;
function qr_check(string $name, bool $ok): void
{
    global $pass, $fail;
    echo ($ok ? 'LULUS ' : 'GAGAL ') . $name . "\n";
    $ok ? $pass++ : $fail++;
}

/** Baca SVG menjadi matriks modul tanpa zona tenang. */
function qr_matrix(string $svg): array
{
    if (!preg_match('/viewBox="0 0 (\d+) \1"/', $svg, $m)) {
        return [[], 0];
    }
    $canvas = (int) $m[1];
    $size = $canvas - 8;
    $matrix = array_fill(0, $size, array_fill(0, $size, false));
    preg_match_all('/M(\d+) (\d+)h(\d+)v1h-\d+z/', $svg, $runs, PREG_SET_ORDER);
    foreach ($runs as $run) {
        $x = (int) $run[1] - 4;
        $y = (int) $run[2] - 4;
        for ($i = 0; $i < (int) $run[3]; $i++) {
            if ($y >= 0 && $y < $size && $x + $i >= 0 && $x + $i < $size) {
                $matrix[$y][$x + $i] = true;
            }
        }
    }
    return [$matrix, $canvas];
}

function qr_version_of(string $svg): int
{
    [, $canvas] = qr_matrix($svg);
    return intdiv($canvas - 8 - 17, 4);
}

// Bentuk dasar SVG.
$svg = qr_svg('http://hotspot.local/login?username=AB3K9XYZ&password=AB3K9XYZ');
qr_check('keluaran berupa svg', str_starts_with($svg, '<svg ') && str_ends_with($svg, '</svg>'));
qr_check('ukuran bawaan 160', str_contains($svg, 'width="160" height="160"'));
qr_check('ukuran khusus dihormati', str_contains(qr_svg('A', 96), 'width="96" height="96"'));
qr_check('hanya hitam dan putih', substr_count($svg, '#') === 2
    && str_contains($svg, 'fill="#ffffff"') && str_contains($svg, 'fill="#000000"'));
qr_check('hasil tetap untuk teks sama', qr_svg('tetap') === qr_svg('tetap'));
qr_check('teks beda hasil beda', qr_svg('satu') !== qr_svg('dua'));

// Zona tenang empat modul: tidak ada modul gelap di tepi kanvas.
preg_match_all('/M(\d+) (\d+)h(\d+)v1h-\d+z/', $svg, $runs, PREG_SET_ORDER);
[, $canvas] = qr_matrix($svg);
$quiet = $runs !== [];
foreach ($runs as $run) {
    if ((int) $run[1] < 4 || (int) $run[2] < 4
        || (int) $run[1] + (int) $run[3] > $canvas - 4
        || (int) $run[2] > $canvas - 5) {
        $quiet = false;
    }
}
qr_check('zona tenang empat modul bersih', $quiet);

// Pola penemu tiga sudut, garis pewaktu, dan modul gelap pada versi 1.
[$matrix] = qr_matrix(qr_svg('A'));
$size = count($matrix);
$finder = static function (int $cx, int $cy) use ($matrix): bool {
    for ($dy = -3; $dy <= 3; $dy++) {
        for ($dx = -3; $dx <= 3; $dx++) {
            $dist = max(abs($dx), abs($dy));
            if ($matrix[$cy + $dy][$cx + $dx] !== ($dist !== 2)) {
                return false;
            }
        }
    }
    return true;
};
qr_check('versi satu berukuran 21 modul', $size === 21);
qr_check('pola penemu tiga sudut benar',
    $finder(3, 3) && $finder($size - 4, 3) && $finder(3, $size - 4));
$timing = true;
for ($i = 8; $i < $size - 8; $i++) {
    if ($matrix[6][$i] !== ($i % 2 === 0) || $matrix[$i][6] !== ($i % 2 === 0)) {
        $timing = false;
    }
}
qr_check('garis pewaktu berselang seling', $timing);
qr_check('modul gelap selalu hitam', $matrix[$size - 8][8] === true);

// Info format: dua salinan sama, penanda level M, dan sisa BCH sah.
$formatFirst = 0;
$positionsFirst = [[8, 0], [8, 1], [8, 2], [8, 3], [8, 4], [8, 5], [8, 7], [8, 8],
    [7, 8], [5, 8], [4, 8], [3, 8], [2, 8], [1, 8], [0, 8]];
foreach ($positionsFirst as $i => [$x, $y]) {
    if ($matrix[$y][$x]) {
        $formatFirst |= 1 << $i;
    }
}
$formatSecond = 0;
for ($i = 0; $i < 8; $i++) {
    if ($matrix[8][$size - 1 - $i]) {
        $formatSecond |= 1 << $i;
    }
}
for ($i = 8; $i < 15; $i++) {
    if ($matrix[$size - 15 + $i][8]) {
        $formatSecond |= 1 << $i;
    }
}
$unmasked = $formatFirst ^ 0x5412;
$remainder = $unmasked;
for ($i = 14; $i >= 10; $i--) {
    if (($remainder >> $i) & 1) {
        $remainder ^= 0x537 << ($i - 10);
    }
}
qr_check('dua salinan info format sama', $formatFirst === $formatSecond);
qr_check('info format menandai level M', ($unmasked >> 13) === 0);
qr_check('info format lolos pemeriksaan BCH', $remainder === 0);

// Codeword awal mode byte untuk huruf A dapat dihitung tangan:
// mode 0100, panjang 00000001, data 01000001, penutup 0000.
$codewords = qr_internal_codewords('A', 1);
qr_check('codeword data awal mode byte benar',
    array_slice($codewords, 0, 5) === [0x40, 0x14, 0x10, 0xEC, 0x11]);
qr_check('jumlah codeword versi satu 26', count($codewords) === 26);

// Pemilihan versi otomatis di semua batas kapasitas level M.
$boundaries = [1 => 1, 14 => 1, 15 => 2, 26 => 2, 27 => 3, 42 => 3, 43 => 4,
    62 => 4, 63 => 5, 84 => 5, 85 => 6, 106 => 6, 107 => 7, 122 => 7,
    123 => 8, 152 => 8, 153 => 9, 180 => 9, 181 => 10, 213 => 10];
$versionsOk = true;
foreach ($boundaries as $length => $version) {
    if (qr_version_of(qr_svg(str_repeat('x', $length))) !== $version) {
        $versionsOk = false;
    }
}
qr_check('versi otomatis tepat di semua batas kapasitas', $versionsOk);
qr_check('kapasitas terbesar 213 byte', qr_internal_kapasitas_byte(10) === 213);

// URL masuk hotspot panjang sekitar 180 byte tetap muat.
$url = 'http://login.' . str_repeat('a', 40) . '.example.net/login?username='
    . str_repeat('U', 24) . '&password=' . str_repeat('P', 24)
    . '&dst=' . str_repeat('d', 20);
qr_check('url masuk panjang muat', strlen($url) <= 180 && qr_version_of(qr_svg($url)) <= 9);

// Info versi untuk versi tujuh ke atas.
[$matrix7] = qr_matrix(qr_svg(str_repeat('y', 120)));
$size7 = count($matrix7);
$versionBits = 0;
for ($i = 0; $i < 18; $i++) {
    if ($matrix7[intdiv($i, 3)][$size7 - 11 + $i % 3]) {
        $versionBits |= 1 << $i;
    }
}
$versionRemainder = $versionBits;
for ($i = 17; $i >= 12; $i--) {
    if (($versionRemainder >> $i) & 1) {
        $versionRemainder ^= 0x1F25 << ($i - 12);
    }
}
qr_check('info versi menandai versi tujuh', ($versionBits >> 12) === 7);
qr_check('info versi lolos pemeriksaan BCH', $versionRemainder === 0);

// Masukan tidak sah ditolak jelas.
foreach ([['', 160], [str_repeat('x', 214), 160], ['A', 0], ['A', -5]] as [$text, $px]) {
    try {
        qr_svg($text, $px);
        qr_check('masukan tidak sah ditolak', false);
    } catch (InvalidArgumentException) {
        qr_check('masukan tidak sah ditolak', true);
    }
}

echo "\nHasil: $pass lulus, $fail gagal\n";
exit($fail === 0 ? 0 : 1);
