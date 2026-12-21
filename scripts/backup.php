<?php
declare(strict_types=1);
/**
 * Backup konsisten database pusat dan tenant memakai VACUUM INTO.
 * Pakai: php scripts/backup.php [folder tujuan]
 * Retensi folder backup lama di storage diatur MIKHMON_BACKUP_RETENTION_DAYS.
 */
require dirname(__DIR__) . '/src/bootstrap.php';
$src = storage_dir();
$dest = $argv[1] ?? ($src . '/backup-' . date('Ymd-His'));
if (!is_dir($dest)) mkdir($dest, 0770, true);
if (!is_dir($dest . '/tenants')) mkdir($dest . '/tenants', 0770, true);
$files = array_merge(glob($src . '/*.sqlite') ?: [], glob($src . '/tenants/*.sqlite') ?: []);
$manifest = [
    'created_at' => date('c'),
    'version' => app_version(),
    'files' => [],
];
foreach ($files as $f) {
    $name = str_contains($f, '/tenants/') ? 'tenants/' . basename($f) : basename($f);
    $target = $dest . '/' . $name;
    if (is_file($target)) unlink($target);
    $pdo = sqlite_connect($f);
    $pdo->exec('VACUUM INTO ' . $pdo->quote($target));
    $pdo = null;
    @chmod($target, 0660);
    $manifest['files'][$name] = [
        'sha256' => hash_file('sha256', $target),
        'bytes' => filesize($target),
    ];
}
foreach (['payment_qr','payment_proofs'] as $folder) {
    foreach (glob($src . '/' . $folder . '/*') ?: [] as $f) {
        if (!is_file($f)) continue;
        $name = $folder . '/' . basename($f);
        $target = $dest . '/' . $name;
        if (!is_dir(dirname($target))) mkdir(dirname($target), 0770, true);
        copy($f, $target);
        @chmod($target, 0660);
        $manifest['files'][$name] = ['sha256' => hash_file('sha256', $target), 'bytes' => filesize($target)];
    }
}
file_put_contents($dest . '/manifest.json', json_encode($manifest, JSON_PRETTY_PRINT));
@chmod($dest . '/manifest.json', 0660);
echo 'Backup selesai: ' . count($manifest['files']) . " berkas ke $dest\n";

$retentionDays = max(1, (int)envv('MIKHMON_BACKUP_RETENTION_DAYS', '14'));
foreach (glob($src . '/backup-*', GLOB_ONLYDIR) ?: [] as $dir) {
    if (realpath($dir) === realpath($dest)) continue;
    if (filemtime($dir) < time() - ($retentionDays * 86400)) {
        $it = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($it as $file) $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
        rmdir($dir);
        echo "Backup lama dihapus: $dir\n";
    }
}
