<?php
declare(strict_types=1);
/**
 * Backup lokal konsisten Mikhmon, manifest v2.
 *
 * Pakai:
 *   php scripts/backup.php [--root=/path/folder-backup] [--label=deploy]
 *   php scripts/backup.php /path/folder-backup
 *
 * Argumen folder adalah root backup. Hasil selalu folder baru bertanda
 * waktu UTC di dalamnya, ditulis ke staging .partial lalu rename atomik
 * sesudah manifest, SHA256SUMS, dan penanda COMPLETE selesai. Backup lama
 * tidak pernah ditimpa. Baris terakhir keluaran: BACKUP_PATH=<folder>.
 *
 * Gerbang: kunci flock agar tidak jalan ganda, cek ruang disk, central
 * wajib ada, verifikasi salinan sebelum dinyatakan selesai, retensi hanya
 * menghapus backup lengkap yang sudah lewat umur dan selalu menyisakan
 * jumlah minimum. Kegagalan apa pun keluar nonzero dan staging dibuang.
 */
require dirname(__DIR__) . '/src/bootstrap.php';
require __DIR__ . '/backup_lib.php';

$root = '';
$label = '';
foreach (array_slice($argv, 1) as $arg) {
    if (str_starts_with($arg, '--root=')) $root = substr($arg, 7);
    elseif (str_starts_with($arg, '--label=')) $label = substr($arg, 8);
    elseif (!str_starts_with($arg, '--')) $root = $arg;
    else bk_fail("Argumen tidak dikenal: $arg", 2);
}
$label = preg_replace('/[^A-Za-z0-9_-]/', '', $label) ?: '';
$src = storage_dir();
if ($root === '') $root = envv('MIKHMON_BACKUP_ROOT', $src . '/backups');
if (!is_dir($root) && !mkdir($root, 0770, true)) bk_fail("Folder root backup tidak bisa dibuat: $root");
if (is_link($root)) bk_fail('Root backup berupa symlink ditolak.');
$root = (string)realpath($root);
@chmod($root, 0770);

// Kunci: satu backup pada satu waktu, yang kedua gagal tertutup.
$lockFh = fopen($root . '/.backup.lock', 'c');
if ($lockFh === false || !flock($lockFh, LOCK_EX | LOCK_NB)) {
    bk_fail('Backup lain sedang berjalan, kunci terpegang. Coba lagi nanti.', 3);
}

$central = $src . '/central.sqlite';
if (!is_file($central)) bk_fail('central.sqlite tidak ada, backup ditolak.');

$sources = [];
foreach (array_merge(glob($src . '/*.sqlite') ?: [], glob($src . '/tenants/*.sqlite') ?: []) as $f) {
    if (is_link($f)) bk_fail("Database berupa symlink ditolak: $f");
    $name = str_contains($f, '/tenants/') ? 'tenants/' . basename($f) : basename($f);
    if (!bk_rel_path_ok($name)) bk_fail("Nama database tidak aman untuk backup: $name");
    $sources[$name] = ['path' => $f, 'kind' => $name === 'central.sqlite' ? 'central' : 'tenant'];
}
foreach (['payment_qr', 'payment_proofs'] as $folder) {
    foreach (glob($src . '/' . $folder . '/*') ?: [] as $f) {
        if (!is_file($f) || is_link($f)) continue;
        $name = $folder . '/' . basename($f);
        if (!bk_rel_path_ok($name)) bk_fail("Nama berkas tidak aman untuk backup: $name");
        $sources[$name] = ['path' => $f, 'kind' => $folder];
    }
}
ksort($sources);

// Cek disk: perkiraan ukuran sumber ditambah cadangan ruang bebas minimum.
$estimate = 0;
foreach ($sources as $s) $estimate += (int)filesize($s['path']);
$minFree = max(16, (int)envv('MIKHMON_BACKUP_MIN_FREE_MB', '512')) * 1024 * 1024;
$free = disk_free_space($root);
if ($free === false || $free < (int)($estimate * 1.2) + $minFree) {
    bk_fail('Ruang disk tidak cukup untuk backup yang aman. Bebaskan disk dulu.');
}

$stamp = gmdate('Ymd-His');
$finalName = 'backup-' . $stamp . ($label !== '' ? '-' . $label : '');
$final = $root . '/' . $finalName;
$suffix = 1;
while (file_exists($final)) {
    $suffix++;
    $final = $root . '/' . $finalName . '-' . $suffix;
}
$staging = $root . '/.partial-backup-' . $stamp . '-' . getmypid() . '-' . bin2hex(random_bytes(3));

try {
    if (!mkdir($staging, 0770)) throw new RuntimeException('Staging backup tidak bisa dibuat.');
    mkdir($staging . '/tenants', 0770);
    $manifestFiles = [];
    $centralCounts = [];
    $tenantAgg = [];
    $tenantPdos = [];
    $centralPdo = null;
    $tenants = 0;
    $totalBytes = 0;
    foreach ($sources as $name => $s) {
        $target = $staging . '/' . $name;
        if (!is_dir(dirname($target))) mkdir(dirname($target), 0770, true);
        if (str_ends_with($name, '.sqlite')) {
            $pdo = sqlite_connect($s['path']);
            $pdo->exec('VACUUM INTO ' . $pdo->quote($target));
            $pdo = null;
        } else {
            $tmp = $target . '.tmp-' . getmypid();
            if (!copy($s['path'], $tmp)) throw new RuntimeException("Gagal menyalin $name");
            bk_fsync($tmp);
            rename($tmp, $target);
        }
        @chmod($target, 0660);
        bk_fsync($target);
        $manifestFiles[$name] = [
            'sha256' => (string)hash_file('sha256', $target),
            'bytes' => (int)filesize($target),
            'kind' => $s['kind'],
        ];
        $totalBytes += (int)filesize($target);
        if (str_ends_with($name, '.sqlite')) {
            [$pdo, $counts] = bk_verify_db($target, $name);
            if ($name === 'central.sqlite') {
                $centralPdo = $pdo;
                $centralCounts = $counts;
            } else {
                $tenants++;
                $tenantPdos[] = $pdo;
                foreach ($counts as $table => $n) $tenantAgg[$table] = ($tenantAgg[$table] ?? 0) + $n;
            }
        }
    }
    $manifest = [
        'schema_version' => 2,
        'created_at' => gmdate('c'),
        'version' => app_version(),
        'git_commit' => envv('MIKHMON_GIT_COMMIT', 'tidak tercatat'),
        'image_tag' => envv('MIKHMON_IMAGE_TAG', 'tidak tercatat'),
        // Sidik jari kunci aplikasi, bukan kuncinya. Membuktikan .env
        // hasil restore memakai MIKHMON_APP_KEY yang sama dengan yang
        // mengenkripsi secret di database, tanpa membocorkan kunci.
        'app_key_fingerprint' => substr(hash('sha256', envv('MIKHMON_APP_KEY', '')), 0, 16),
        'counts' => [
            'files' => count($manifestFiles),
            'tenants' => $tenants,
            'total_bytes' => $totalBytes,
            'tables' => ['central' => $centralCounts, 'tenants_aggregate' => $tenantAgg],
            'queue' => bk_queue_counts($centralPdo, $tenantPdos),
        ],
        'files' => $manifestFiles,
    ];
    $manifestJson = json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n";
    bk_atomic_write($staging . '/manifest.json', $manifestJson);
    $sums = '';
    foreach ($manifestFiles as $name => $meta) $sums .= $meta['sha256'] . '  ' . $name . "\n";
    $sums .= hash('sha256', $manifestJson) . "  manifest.json\n";
    bk_atomic_write($staging . '/SHA256SUMS', $sums);
    // Verifikasi staging secara penuh sebelum dinyatakan selesai.
    bk_verify_backup($staging);
    bk_atomic_write($staging . '/COMPLETE', gmdate('c') . "\n");
    if (!rename($staging, $final)) throw new RuntimeException('Rename staging backup gagal.');
} catch (Throwable $ex) {
    if (is_dir($staging)) {
        try { bk_delete_tree($staging, $root); } catch (Throwable) { }
    }
    bk_fail('Backup gagal: ' . $ex->getMessage());
}

echo 'Backup selesai: ' . count($manifestFiles) . " berkas, $tenants tenant.\n";

// Retensi aman: hanya backup lengkap berpenanda COMPLETE, lewat umur,
// dan selalu sisakan minimum terbaru. Staging yatim lama ikut dibersihkan.
$retentionDays = max(1, (int)envv('MIKHMON_BACKUP_RETENTION_DAYS', '14'));
$keepMin = max(1, (int)envv('MIKHMON_BACKUP_KEEP_MIN', '3'));
$complete = [];
foreach (glob($root . '/backup-*', GLOB_ONLYDIR) ?: [] as $dir) {
    if (is_link($dir) || !is_file($dir . '/COMPLETE') || !is_file($dir . '/manifest.json')) continue;
    $complete[] = $dir;
}
usort($complete, fn($a, $b) => filemtime($b) <=> filemtime($a));
foreach ($complete as $i => $dir) {
    if ($i < $keepMin) continue;
    if (realpath($dir) === realpath($final)) continue;
    if (filemtime($dir) < time() - $retentionDays * 86400) {
        bk_delete_tree($dir, $root);
        echo "Backup lama dihapus retensi: $dir\n";
    }
}
foreach (glob($root . '/.partial-backup-*', GLOB_ONLYDIR) ?: [] as $dir) {
    if (!is_link($dir) && filemtime($dir) < time() - 86400) {
        bk_delete_tree($dir, $root);
        echo "Staging backup yatim dihapus: $dir\n";
    }
}

flock($lockFh, LOCK_UN);
fclose($lockFh);
echo "BACKUP_PATH=$final\n";
