<?php
declare(strict_types=1);
/**
 * Verifikasi atau restore backup Mikhmon.
 *   php scripts/restore.php --verify /path/backup
 *   php scripts/restore.php [--allow-newer] [--no-queue-hold] /path/backup /path/storage-baru
 *
 * Restore menolak: path manifest di luar pola aman, symlink, backup tanpa
 * central, versi lebih baru dari aplikasi, checksum atau hitungan tidak
 * cocok, berkas asing, dan tujuan yang sudah berisi apa pun. Penyalinan
 * lewat staging saudara lalu rename atomik, jadi tujuan tidak pernah
 * setengah jadi. Sesudah restore antrean ditahan secara bawaan agar email
 * dan sinkronisasi lama tidak terkirim ulang sebelum operator memeriksa.
 * Laporan isi ditulis ke RESTORE-REPORT.json di storage hasil restore.
 */
require __DIR__ . '/backup_lib.php';

$verifyOnly = false;
$allowNewer = false;
$queueHold = true;
$positional = [];
foreach (array_slice($argv, 1) as $arg) {
    if ($arg === '--verify') $verifyOnly = true;
    elseif ($arg === '--allow-newer') $allowNewer = true;
    elseif ($arg === '--no-queue-hold') $queueHold = false;
    elseif (str_starts_with($arg, '--')) bk_fail("Argumen tidak dikenal: $arg", 2);
    else $positional[] = $arg;
}
$backup = $positional[0] ?? '';
$target = $positional[1] ?? '';
if ($backup === '') bk_fail('Folder backup wajib diisi.', 2);

try {
    [$manifest, $report] = bk_verify_backup($backup, $allowNewer);
} catch (Throwable $ex) {
    bk_fail('Backup tidak valid: ' . $ex->getMessage());
}
echo 'Backup valid: ' . $report['files'] . ' berkas, ' . $report['tenants']
    . ' tenant, versi ' . $report['version'] . ', commit ' . $report['git_commit']
    . ', dibuat ' . $report['created_at'] . ".\n";
echo 'Laporan isi: ' . json_encode($report, JSON_UNESCAPED_SLASHES) . "\n";
if ($verifyOnly) exit(0);

if ($target === '') bk_fail('Folder storage tujuan wajib diisi.', 2);
if (is_link($target)) bk_fail('Tujuan restore berupa symlink ditolak.', 2);
if (file_exists($target)) {
    if (!is_dir($target)) bk_fail('Tujuan restore sudah ada dan bukan folder.', 2);
    $isi = array_diff(scandir($target) ?: [], ['.', '..']);
    if ($isi !== []) bk_fail('Restore ditolak, folder tujuan tidak kosong. Pakai folder baru.', 2);
}
$parent = dirname($target);
if (!is_dir($parent)) bk_fail("Folder induk tujuan tidak ada: $parent", 2);
// Tujuan di dalam backup atau backup di dalam tujuan sama sama berbahaya.
$canonicalTarget = rtrim((string)realpath($parent), '/') . '/' . basename($target);
$canonicalBackup = rtrim((string)realpath($backup), '/');
if ($canonicalTarget === $canonicalBackup
    || str_starts_with($canonicalTarget, $canonicalBackup . '/')
    || str_starts_with($canonicalBackup, $canonicalTarget . '/')) {
    bk_fail('Tujuan dan folder backup tidak boleh saling berada di dalam.', 2);
}

$staging = $parent . '/.restore-partial-' . basename($target) . '-'
    . getmypid() . '-' . bin2hex(random_bytes(3));
try {
    if (!mkdir($staging, 0770)) throw new RuntimeException('Staging restore tidak bisa dibuat.');
    mkdir($staging . '/tenants', 0770);
    foreach (array_keys($manifest['files']) as $name) {
        $dest = $staging . '/' . $name;
        if (!is_dir(dirname($dest))) mkdir(dirname($dest), 0770, true);
        $tmp = $dest . '.tmp-' . getmypid();
        if (!copy($backup . '/' . $name, $tmp)) throw new RuntimeException("Gagal menyalin $name");
        bk_fsync($tmp);
        @chmod($tmp, 0660);
        rename($tmp, $dest);
        if (!hash_equals((string)$manifest['files'][$name]['sha256'], (string)hash_file('sha256', $dest))) {
            throw new RuntimeException("Checksum hasil salinan tidak cocok: $name");
        }
    }
    $report['restored_at'] = gmdate('c');
    $report['queue_hold'] = $queueHold;
    bk_atomic_write(
        $staging . '/RESTORE-REPORT.json',
        json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n"
    );
    if ($queueHold) {
        bk_atomic_write(
            $staging . '/.queue-hold',
            'restore ' . gmdate('c') . " antrean lama ditahan sampai operator melepas\n"
        );
    }
    // Tujuan kosong yang sudah ada dilepas dulu agar rename tetap atomik.
    if (is_dir($target)) {
        $isi = array_diff(scandir($target) ?: [], ['.', '..']);
        if ($isi !== []) throw new RuntimeException('Folder tujuan terisi di tengah restore, dibatalkan.');
        rmdir($target);
    }
    if (!rename($staging, $target)) throw new RuntimeException('Rename hasil restore gagal.');
} catch (Throwable $ex) {
    if (is_dir($staging)) {
        try { bk_delete_tree($staging, $parent); } catch (Throwable) { }
    }
    bk_fail('Restore gagal, tujuan tidak diubah: ' . $ex->getMessage());
}
echo "Restore selesai ke $target\n";
if ($queueHold) {
    echo "Antrean ditahan. Periksa antrean lama, lalu lepas dengan php scripts/queue_hold.php off\n";
}
