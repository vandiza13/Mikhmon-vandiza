<?php
declare(strict_types=1);
/**
 * Backup database pusat dan semua tenant.
 * Pakai: php scripts/backup.php [folder tujuan]
 * Restore: hentikan aplikasi, salin berkas .sqlite dari folder backup
 * ke folder storage, lalu jalankan aplikasi dan periksa login pelanggan.
 */
require dirname(__DIR__) . '/src/bootstrap.php';
$src = storage_dir();
$dest = $argv[1] ?? (dirname(__DIR__) . '/storage/backup-' . date('Ymd-His'));
if (!is_dir($dest)) mkdir($dest, 0775, true);
$files = array_merge(glob($src . '/*.sqlite') ?: [], glob($src . '/tenants/*.sqlite') ?: []);
$manifest = [];
foreach ($files as $f) {
    $name = str_contains($f, '/tenants/') ? 'tenants/' . basename($f) : basename($f);
    $target = $dest . '/' . $name;
    if (!is_dir(dirname($target))) mkdir(dirname($target), 0775, true);
    copy($f, $target);
    $manifest[$name] = hash_file('sha256', $target);
}
file_put_contents($dest . '/manifest.json', json_encode($manifest, JSON_PRETTY_PRINT));
echo 'Backup selesai: ' . count($manifest) . " berkas ke $dest\n";
