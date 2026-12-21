<?php
declare(strict_types=1);
/**
 * Verifikasi atau restore backup.
 * Verifikasi: php scripts/restore.php --verify /path/backup
 * Restore:    php scripts/restore.php /path/backup /path/storage-tujuan
 * Restore menolak menimpa storage yang sudah berisi central.sqlite.
 */
$args = array_slice($argv, 1);
$verifyOnly = ($args[0] ?? '') === '--verify';
if ($verifyOnly) array_shift($args);
$backup = $args[0] ?? '';
$target = $args[1] ?? '';
if ($backup === '' || !is_dir($backup)) {
    fwrite(STDERR, "Folder backup tidak ditemukan.\n");
    exit(2);
}
$manifestFile = $backup . '/manifest.json';
if (!is_file($manifestFile)) {
    fwrite(STDERR, "manifest.json tidak ditemukan.\n");
    exit(2);
}
$manifest = json_decode((string)file_get_contents($manifestFile), true);
if (!is_array($manifest) || empty($manifest['files']) || !is_array($manifest['files'])) {
    fwrite(STDERR, "Manifest backup tidak valid.\n");
    exit(2);
}
foreach ($manifest['files'] as $name => $meta) {
    $file = $backup . '/' . $name;
    if (!is_file($file)) {
        fwrite(STDERR, "Berkas hilang: $name\n");
        exit(1);
    }
    $hash = hash_file('sha256', $file);
    if (!hash_equals((string)($meta['sha256'] ?? ''), $hash)) {
        fwrite(STDERR, "Checksum tidak cocok: $name\n");
        exit(1);
    }
    if (str_ends_with($name, '.sqlite')) {
        $pdo = new PDO('sqlite:' . $file);
        $check = $pdo->query('PRAGMA integrity_check')->fetchColumn();
        if ($check !== 'ok') {
            fwrite(STDERR, "Integrity check gagal: $name\n");
            exit(1);
        }
    }
}
echo 'Backup valid: ' . count($manifest['files']) . " berkas, checksum dan integrity check lulus.\n";
if ($verifyOnly) exit(0);
if ($target === '') {
    fwrite(STDERR, "Folder storage tujuan wajib diisi.\n");
    exit(2);
}
if (is_file($target . '/central.sqlite')) {
    fwrite(STDERR, "Restore ditolak, storage tujuan sudah berisi central.sqlite. Pakai folder kosong.\n");
    exit(2);
}
if (!is_dir($target . '/tenants')) mkdir($target . '/tenants', 0770, true);
foreach (array_keys($manifest['files']) as $name) {
    $dest = $target . '/' . $name;
    if (!is_dir(dirname($dest))) mkdir(dirname($dest), 0770, true);
    if (!copy($backup . '/' . $name, $dest)) {
        fwrite(STDERR, "Gagal menyalin $name\n");
        exit(1);
    }
    @chmod($dest, 0660);
}
echo "Restore selesai ke $target\n";
