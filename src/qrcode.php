<?php
declare(strict_types=1);

/**
 * Pembuat QR Code asli untuk voucher dan tautan masuk hotspot.
 *
 * Implementasi ditulis sendiri mengikuti algoritma QR: mode byte,
 * koreksi galat level M, versi dipilih otomatis dari versi 1 sampai 10.
 * Kapasitas terbesar 213 byte sehingga URL masuk berisi nama pengguna
 * dan kata sandi sekitar 180 byte masih muat dengan ruang sisa.
 * Keluaran berupa SVG hitam putih dengan zona tenang empat modul.
 * Teks diperlakukan sebagai byte apa adanya, cocok untuk URL ASCII.
 */
function qr_svg(string $text, int $size = 160): string
{
    if ($text === '') {
        throw new InvalidArgumentException('Teks QR tidak boleh kosong.');
    }
    if ($size <= 0) {
        throw new InvalidArgumentException('Ukuran QR harus lebih dari nol.');
    }

    $version = qr_internal_pilih_versi(strlen($text));
    $codewords = qr_internal_codewords($text, $version);
    $modules = qr_internal_matriks($codewords, $version);

    $count = count($modules);
    $canvas = $count + 8;
    $path = '';
    for ($y = 0; $y < $count; $y++) {
        $x = 0;
        while ($x < $count) {
            if (!$modules[$y][$x]) {
                $x++;
                continue;
            }
            $start = $x;
            while ($x < $count && $modules[$y][$x]) {
                $x++;
            }
            $length = $x - $start;
            $path .= 'M' . ($start + 4) . ' ' . ($y + 4) . 'h' . $length . 'v1h' . (-$length) . 'z';
        }
    }

    return '<svg xmlns="http://www.w3.org/2000/svg" width="' . $size . '" height="' . $size
        . '" viewBox="0 0 ' . $canvas . ' ' . $canvas
        . '" role="img" aria-label="QR Code" shape-rendering="crispEdges">'
        . '<rect width="' . $canvas . '" height="' . $canvas . '" fill="#ffffff"/>'
        . '<path d="' . $path . '" fill="#000000"/></svg>';
}

/**
 * Tabel spesifikasi level M per versi.
 * Isi tiap baris: codeword koreksi per blok, daftar kelompok blok
 * berupa pasangan jumlah blok dan codeword data per blok, titik pusat
 * pola penjajaran, lalu jumlah bit sisa.
 */
function qr_internal_spesifikasi(int $version): array
{
    $table = [
        1 => [10, [[1, 16]], [], 0],
        2 => [16, [[1, 28]], [6, 18], 7],
        3 => [26, [[1, 44]], [6, 22], 7],
        4 => [18, [[2, 32]], [6, 26], 7],
        5 => [24, [[2, 43]], [6, 30], 7],
        6 => [16, [[4, 27]], [6, 34], 7],
        7 => [18, [[4, 31]], [6, 22, 38], 0],
        8 => [22, [[2, 38], [2, 39]], [6, 24, 42], 0],
        9 => [22, [[3, 36], [2, 37]], [6, 26, 46], 0],
        10 => [26, [[4, 43], [1, 44]], [6, 28, 50], 0],
    ];
    return $table[$version];
}

function qr_internal_kapasitas_byte(int $version): int
{
    [, $groups] = qr_internal_spesifikasi($version);
    $dataCodewords = 0;
    foreach ($groups as [$blocks, $perBlock]) {
        $dataCodewords += $blocks * $perBlock;
    }
    // Kepala mode byte: 4 bit penanda mode ditambah bit panjang.
    // Panjang memakai 8 bit sampai versi 9 dan 16 bit mulai versi 10.
    $headerBits = 4 + ($version < 10 ? 8 : 16);
    return intdiv($dataCodewords * 8 - $headerBits, 8);
}

function qr_internal_pilih_versi(int $length): int
{
    for ($version = 1; $version <= 10; $version++) {
        if ($length <= qr_internal_kapasitas_byte($version)) {
            return $version;
        }
    }
    throw new InvalidArgumentException(
        'Teks QR melebihi kapasitas terbesar ' . qr_internal_kapasitas_byte(10) . ' byte.'
    );
}

/**
 * Susun codeword data lalu sisipkan codeword koreksi antarblok.
 * Hasilnya urutan codeword final yang siap ditaruh ke matriks.
 */
function qr_internal_codewords(string $text, int $version): array
{
    [$ecPerBlock, $groups] = qr_internal_spesifikasi($version);
    $dataCapacity = 0;
    foreach ($groups as [$blocks, $perBlock]) {
        $dataCapacity += $blocks * $perBlock;
    }

    $bits = [];
    $push = static function (int $value, int $width) use (&$bits): void {
        for ($i = $width - 1; $i >= 0; $i--) {
            $bits[] = ($value >> $i) & 1;
        }
    };
    $push(0b0100, 4);
    $push(strlen($text), $version < 10 ? 8 : 16);
    for ($i = 0; $i < strlen($text); $i++) {
        $push(ord($text[$i]), 8);
    }

    // Penutup, perataan ke batas byte, lalu byte pengisi bergantian.
    $capacityBits = $dataCapacity * 8;
    $push(0, min(4, $capacityBits - count($bits)));
    while (count($bits) % 8 !== 0) {
        $bits[] = 0;
    }
    $padBytes = [0xEC, 0x11];
    for ($i = 0; count($bits) < $capacityBits; $i++) {
        $push($padBytes[$i % 2], 8);
    }

    $data = [];
    for ($i = 0; $i < count($bits); $i += 8) {
        $byte = 0;
        for ($j = 0; $j < 8; $j++) {
            $byte = ($byte << 1) | $bits[$i + $j];
        }
        $data[] = $byte;
    }

    // Potong data menjadi blok, hitung koreksi tiap blok.
    $blocksData = [];
    $blocksEc = [];
    $offset = 0;
    foreach ($groups as [$blockCount, $perBlock]) {
        for ($b = 0; $b < $blockCount; $b++) {
            $block = array_slice($data, $offset, $perBlock);
            $offset += $perBlock;
            $blocksData[] = $block;
            $blocksEc[] = qr_internal_reed_solomon($block, $ecPerBlock);
        }
    }

    // Penyisipan: ambil codeword ke i dari tiap blok bergiliran.
    $result = [];
    $longest = max(array_map('count', $blocksData));
    for ($i = 0; $i < $longest; $i++) {
        foreach ($blocksData as $block) {
            if ($i < count($block)) {
                $result[] = $block[$i];
            }
        }
    }
    for ($i = 0; $i < $ecPerBlock; $i++) {
        foreach ($blocksEc as $block) {
            $result[] = $block[$i];
        }
    }
    return $result;
}

/** Tabel pangkat dan logaritma medan Galois GF(256) polinom 0x11D. */
function qr_internal_galois(): array
{
    static $tables = null;
    if ($tables !== null) {
        return $tables;
    }
    $exp = array_fill(0, 512, 0);
    $log = array_fill(0, 256, 0);
    $value = 1;
    for ($i = 0; $i < 255; $i++) {
        $exp[$i] = $value;
        $log[$value] = $i;
        $value <<= 1;
        if ($value & 0x100) {
            $value ^= 0x11D;
        }
    }
    for ($i = 255; $i < 512; $i++) {
        $exp[$i] = $exp[$i - 255];
    }
    $tables = [$exp, $log];
    return $tables;
}

function qr_internal_gf_kali(int $a, int $b): int
{
    if ($a === 0 || $b === 0) {
        return 0;
    }
    [$exp, $log] = qr_internal_galois();
    return $exp[$log[$a] + $log[$b]];
}

/**
 * Sisa pembagian polinom data oleh polinom pembangkit Reed Solomon
 * yang akarnya pangkat berurutan dari elemen primitif medan.
 */
function qr_internal_reed_solomon(array $data, int $degree): array
{
    static $genCache = [];
    if (!isset($genCache[$degree])) {
        [$exp] = qr_internal_galois();
        // Polinom pembangkit, koefisien pangkat tertinggi lebih dulu.
        $generator = [1];
        for ($i = 0; $i < $degree; $i++) {
            $root = $exp[$i];
            $next = array_fill(0, count($generator) + 1, 0);
            foreach ($generator as $j => $coef) {
                $next[$j] ^= $coef;
                $next[$j + 1] ^= qr_internal_gf_kali($coef, $root);
            }
            $generator = $next;
        }
        $genCache[$degree] = $generator;
    }
    $generator = $genCache[$degree];

    $remainder = array_fill(0, $degree, 0);
    foreach ($data as $byte) {
        $factor = $byte ^ $remainder[0];
        array_shift($remainder);
        $remainder[] = 0;
        if ($factor !== 0) {
            for ($j = 0; $j < $degree; $j++) {
                $remainder[$j] ^= qr_internal_gf_kali($generator[$j + 1], $factor);
            }
        }
    }
    return $remainder;
}

/**
 * Bangun matriks modul. Delapan pola topeng dicoba, yang nilai
 * hukumannya paling kecil menurut aturan penilaian QR yang dipakai.
 */
function qr_internal_matriks(array $codewords, int $version): array
{
    [, , , $remainderBits] = qr_internal_spesifikasi($version);
    $bits = [];
    foreach ($codewords as $byte) {
        for ($i = 7; $i >= 0; $i--) {
            $bits[] = ($byte >> $i) & 1;
        }
    }
    for ($i = 0; $i < $remainderBits; $i++) {
        $bits[] = 0;
    }

    $best = null;
    $bestScore = null;
    for ($mask = 0; $mask < 8; $mask++) {
        [$modules, $isFunction] = qr_internal_pola_fungsi($version);
        qr_internal_isi_data($modules, $isFunction, $bits, $mask);
        qr_internal_info_format($modules, $mask);
        $score = qr_internal_hukuman($modules);
        if ($bestScore === null || $score < $bestScore) {
            $bestScore = $score;
            $best = $modules;
        }
    }
    return $best;
}

/**
 * Gambar pola fungsi: penemu sudut, penjajaran, pewaktu, modul gelap,
 * tempat info format, dan info versi untuk versi 7 ke atas.
 * Mengembalikan matriks modul dan penanda sel fungsi.
 */
function qr_internal_pola_fungsi(int $version): array
{
    static $cache = [];
    if (isset($cache[$version])) {
        return $cache[$version];
    }
    $size = 17 + 4 * $version;
    $modules = array_fill(0, $size, array_fill(0, $size, false));
    $isFunction = array_fill(0, $size, array_fill(0, $size, false));
    $set = static function (int $x, int $y, bool $dark) use (&$modules, &$isFunction, $size): void {
        if ($x >= 0 && $x < $size && $y >= 0 && $y < $size) {
            $modules[$y][$x] = $dark;
            $isFunction[$y][$x] = true;
        }
    };

    // Tiga pola penemu beserta pemisah putih di sekelilingnya.
    foreach ([[3, 3], [$size - 4, 3], [3, $size - 4]] as [$cx, $cy]) {
        for ($dy = -4; $dy <= 4; $dy++) {
            for ($dx = -4; $dx <= 4; $dx++) {
                $dist = max(abs($dx), abs($dy));
                $set($cx + $dx, $cy + $dy, $dist !== 2 && $dist !== 4);
            }
        }
    }

    // Pola penjajaran, kecuali tiga sudut yang ditempati penemu.
    [, , $centers] = qr_internal_spesifikasi($version);
    $last = count($centers) - 1;
    foreach ($centers as $i => $cy) {
        foreach ($centers as $j => $cx) {
            if (($i === 0 && $j === 0) || ($i === 0 && $j === $last) || ($i === $last && $j === 0)) {
                continue;
            }
            for ($dy = -2; $dy <= 2; $dy++) {
                for ($dx = -2; $dx <= 2; $dx++) {
                    $set($cx + $dx, $cy + $dy, max(abs($dx), abs($dy)) !== 1);
                }
            }
        }
    }

    // Garis pewaktu pada baris dan kolom keenam.
    for ($i = 0; $i < $size; $i++) {
        if (!$isFunction[6][$i]) {
            $set($i, 6, $i % 2 === 0);
        }
        if (!$isFunction[$i][6]) {
            $set(6, $i, $i % 2 === 0);
        }
    }

    // Tempat info format disiapkan, nilainya diisi sesudah topeng dipilih.
    for ($i = 0; $i <= 5; $i++) {
        $set(8, $i, false);
    }
    $set(8, 7, false);
    $set(8, 8, false);
    $set(7, 8, false);
    for ($i = 0; $i <= 5; $i++) {
        $set($i, 8, false);
    }
    for ($i = 0; $i < 8; $i++) {
        $set($size - 1 - $i, 8, false);
    }
    for ($i = 0; $i < 7; $i++) {
        $set(8, $size - 1 - $i, false);
    }
    $set(8, $size - 8, true);

    // Info versi dua salinan untuk versi 7 ke atas.
    if ($version >= 7) {
        $bits = qr_internal_bit_versi($version);
        for ($i = 0; $i < 18; $i++) {
            $dark = (($bits >> $i) & 1) === 1;
            $set($size - 11 + $i % 3, intdiv($i, 3), $dark);
            $set(intdiv($i, 3), $size - 11 + $i % 3, $dark);
        }
    }

    $cache[$version] = [$modules, $isFunction];
    return $cache[$version];
}

/** Taruh bit data zigzag dari kanan bawah, lewati kolom pewaktu. */
function qr_internal_isi_data(array &$modules, array $isFunction, array $bits, int $mask): void
{
    $size = count($modules);
    $index = 0;
    for ($right = $size - 1; $right >= 1; $right -= 2) {
        if ($right === 6) {
            $right = 5;
        }
        $upward = (($right + 1) & 2) === 0;
        for ($vert = 0; $vert < $size; $vert++) {
            $y = $upward ? $size - 1 - $vert : $vert;
            for ($j = 0; $j < 2; $j++) {
                $x = $right - $j;
                if ($isFunction[$y][$x]) {
                    continue;
                }
                $dark = $index < count($bits) && $bits[$index] === 1;
                $index++;
                if (qr_internal_topeng($mask, $x, $y)) {
                    $dark = !$dark;
                }
                $modules[$y][$x] = $dark;
            }
        }
    }
}

function qr_internal_topeng(int $mask, int $x, int $y): bool
{
    switch ($mask) {
        case 0:
            return ($x + $y) % 2 === 0;
        case 1:
            return $y % 2 === 0;
        case 2:
            return $x % 3 === 0;
        case 3:
            return ($x + $y) % 3 === 0;
        case 4:
            return (intdiv($y, 2) + intdiv($x, 3)) % 2 === 0;
        case 5:
            return ($x * $y) % 2 + ($x * $y) % 3 === 0;
        case 6:
            return (($x * $y) % 2 + ($x * $y) % 3) % 2 === 0;
        default:
            return (($x + $y) % 2 + ($x * $y) % 3) % 2 === 0;
    }
}

/** Info format level M: penanda level 00, nomor topeng, sisa BCH, topeng tetap. */
function qr_internal_info_format(array &$modules, int $mask): void
{
    $size = count($modules);
    $data = (0b00 << 3) | $mask;
    $remainder = $data;
    for ($i = 0; $i < 10; $i++) {
        $remainder = ($remainder << 1) ^ ((($remainder >> 9) & 1) * 0x537);
    }
    $bits = (($data << 10) | ($remainder & 0x3FF)) ^ 0x5412;
    $bit = static fn(int $i): bool => (($bits >> $i) & 1) === 1;

    for ($i = 0; $i <= 5; $i++) {
        $modules[$i][8] = $bit($i);
    }
    $modules[7][8] = $bit(6);
    $modules[8][8] = $bit(7);
    $modules[8][7] = $bit(8);
    for ($i = 9; $i < 15; $i++) {
        $modules[8][14 - $i] = $bit($i);
    }
    for ($i = 0; $i < 8; $i++) {
        $modules[8][$size - 1 - $i] = $bit($i);
    }
    for ($i = 8; $i < 15; $i++) {
        $modules[$size - 15 + $i][8] = $bit($i);
    }
    $modules[$size - 8][8] = true;
}

/** Info versi: nomor versi enam bit ditambah sisa BCH dua belas bit. */
function qr_internal_bit_versi(int $version): int
{
    $remainder = $version;
    for ($i = 0; $i < 12; $i++) {
        $remainder = ($remainder << 1) ^ ((($remainder >> 11) & 1) * 0x1F25);
    }
    return ($version << 12) | ($remainder & 0xFFF);
}

/** Nilai hukuman empat aturan penilaian pola topeng. */
function qr_internal_hukuman(array $modules): int
{
    $size = count($modules);
    $score = 0;

    // Aturan satu dan tiga dibaca per baris dan per kolom.
    $lines = [];
    for ($y = 0; $y < $size; $y++) {
        $row = '';
        $column = '';
        for ($x = 0; $x < $size; $x++) {
            $row .= $modules[$y][$x] ? '1' : '0';
            $column .= $modules[$x][$y] ? '1' : '0';
        }
        $lines[] = $row;
        $lines[] = $column;
    }
    foreach ($lines as $line) {
        $run = 1;
        for ($i = 1; $i <= $size; $i++) {
            if ($i < $size && $line[$i] === $line[$i - 1]) {
                $run++;
                continue;
            }
            if ($run >= 5) {
                $score += 3 + ($run - 5);
            }
            $run = 1;
        }
        foreach (['00001011101', '10111010000'] as $pattern) {
            $pos = 0;
            while (($found = strpos($line, $pattern, $pos)) !== false) {
                $score += 40;
                $pos = $found + 1;
            }
        }
    }

    // Aturan dua: blok dua kali dua sewarna.
    for ($y = 0; $y < $size - 1; $y++) {
        for ($x = 0; $x < $size - 1; $x++) {
            $color = $modules[$y][$x];
            if ($modules[$y][$x + 1] === $color
                && $modules[$y + 1][$x] === $color
                && $modules[$y + 1][$x + 1] === $color) {
                $score += 3;
            }
        }
    }

    // Aturan empat: penyimpangan proporsi modul gelap dari separuh.
    $dark = 0;
    foreach ($modules as $row) {
        foreach ($row as $cell) {
            if ($cell) {
                $dark++;
            }
        }
    }
    $total = $size * $size;
    $steps = (int) ceil(abs($dark * 20 - $total * 10) / $total) - 1;
    if ($steps > 0) {
        $score += $steps * 10;
    }

    return $score;
}
