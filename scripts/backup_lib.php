<?php
declare(strict_types=1);
/**
 * Pustaka bersama backup dan restore Mikhmon.
 * Berdiri sendiri tanpa bootstrap aplikasi agar restore tetap bisa jalan
 * walau aplikasi sedang rusak. Tidak membaca secret apa pun.
 */

function bk_fail(string $msg, int $code = 1): never
{
    fwrite(STDERR, $msg . "\n");
    exit($code);
}

/** Nama berkas relatif yang boleh ada di dalam backup. Selain pola ini ditolak. */
function bk_rel_path_ok(string $name): bool
{
    if ($name === '' || str_contains($name, '\\') || str_contains($name, "\0")) return false;
    if (str_starts_with($name, '/') || str_contains($name, '..')) return false;
    $patterns = [
        '#^[A-Za-z0-9][A-Za-z0-9._-]*\.sqlite$#',
        '#^tenants/[A-Za-z0-9][A-Za-z0-9._-]*\.sqlite$#',
        '#^payment_qr/[A-Za-z0-9][A-Za-z0-9._-]*$#',
        '#^payment_proofs/[A-Za-z0-9][A-Za-z0-9._-]*$#',
    ];
    foreach ($patterns as $p) {
        if (preg_match($p, $name) === 1) return true;
    }
    return false;
}

function bk_inside(string $path, string $base): bool
{
    $rp = realpath($path);
    $rb = realpath($base);
    if ($rp === false || $rb === false) return false;
    return $rp === $rb || str_starts_with($rp, rtrim($rb, '/') . '/');
}

function bk_open_ro(string $path): PDO
{
    $uriPath = str_replace(['%', '?', '#'], ['%25', '%3F', '%23'], $path);
    $pdo = new PDO('sqlite:file:' . $uriPath . '?mode=ro');
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
    return $pdo;
}

/** Tabel yang dihitung untuk manifest dan laporan isi. Hanya hitungan, tanpa isi baris. */
function bk_count_tables(): array
{
    return ['accounts', 'payment_orders', 'payment_events', 'email_outbox',
        'subscription_events', 'audit_log', 'profiles', 'routers', 'vouchers',
        'sync_jobs', 'hotspot_users', 'router_backups'];
}

function bk_table_counts(PDO $pdo): array
{
    $existing = [];
    foreach ($pdo->query("SELECT name FROM sqlite_master WHERE type='table'") as $row) {
        $existing[(string)$row['name']] = true;
    }
    $counts = [];
    foreach (bk_count_tables() as $table) {
        if (!isset($existing[$table])) continue;
        $counts[$table] = (int)$pdo->query('SELECT COUNT(*) FROM "' . $table . '"')->fetchColumn();
    }
    return $counts;
}

function bk_queue_counts(PDO $central, array $tenantPdos): array
{
    $queue = ['email_pending' => 0, 'email_failed' => 0,
        'sync_pending' => 0, 'sync_failed' => 0];
    try {
        foreach ($central->query("SELECT status, COUNT(*) AS n FROM email_outbox GROUP BY status") as $row) {
            if ($row['status'] === 'pending') $queue['email_pending'] = (int)$row['n'];
            if ($row['status'] === 'failed') $queue['email_failed'] = (int)$row['n'];
        }
    } catch (Throwable) {
        // Tabel belum ada pada database lama, hitungan tetap nol.
    }
    foreach ($tenantPdos as $pdo) {
        try {
            foreach ($pdo->query("SELECT status, COUNT(*) AS n FROM sync_jobs GROUP BY status") as $row) {
                if ($row['status'] === 'pending') $queue['sync_pending'] += (int)$row['n'];
                if ($row['status'] === 'failed') $queue['sync_failed'] += (int)$row['n'];
            }
        } catch (Throwable) {
        }
    }
    return $queue;
}

function bk_verify_db(string $path, string $label): array
{
    $pdo = bk_open_ro($path);
    $check = (string)$pdo->query('PRAGMA integrity_check')->fetchColumn();
    if ($check !== 'ok') throw new RuntimeException("Integrity check gagal: $label");
    $fk = $pdo->query('PRAGMA foreign_key_check')->fetchAll();
    if ($fk !== []) throw new RuntimeException("Foreign key check gagal: $label");
    return [$pdo, bk_table_counts($pdo)];
}

function bk_fsync(string $path): void
{
    $fh = @fopen($path, 'r');
    if ($fh !== false) {
        if (function_exists('fsync')) @fsync($fh);
        fclose($fh);
    }
}

/** Tulis berkas lewat nama sementara lalu rename, tidak pernah setengah jadi. */
function bk_atomic_write(string $path, string $content, int $mode = 0660): void
{
    $tmp = $path . '.tmp-' . getmypid() . '-' . bin2hex(random_bytes(4));
    if (file_put_contents($tmp, $content) === false) {
        throw new RuntimeException("Gagal menulis $path");
    }
    bk_fsync($tmp);
    @chmod($tmp, $mode);
    if (!rename($tmp, $path)) {
        @unlink($tmp);
        throw new RuntimeException("Gagal menyelesaikan $path");
    }
}

/** Bandingkan versi x.y.z. Positif bila $a lebih baru dari $b. */
function bk_version_cmp(string $a, string $b): int
{
    $pa = array_map('intval', explode('.', preg_replace('/[^0-9.].*$/', '', $a) ?: '0'));
    $pb = array_map('intval', explode('.', preg_replace('/[^0-9.].*$/', '', $b) ?: '0'));
    for ($i = 0; $i < 3; $i++) {
        $d = ($pa[$i] ?? 0) <=> ($pb[$i] ?? 0);
        if ($d !== 0) return $d;
    }
    return 0;
}

function bk_current_version(): string
{
    $f = dirname(__DIR__) . '/VERSION';
    return is_file($f) ? trim((string)file_get_contents($f)) : '0.0.0';
}

/**
 * Hapus folder hanya bila benar di dalam $root, bukan symlink, dan namanya
 * pola backup atau staging kita sendiri. Di luar itu menolak.
 */
function bk_delete_tree(string $dir, string $root): void
{
    if (is_link($dir) || !is_dir($dir)) throw new RuntimeException("Menolak menghapus $dir");
    if (!bk_inside($dir, $root) || realpath($dir) === realpath($root)) {
        throw new RuntimeException("Menolak menghapus di luar root backup: $dir");
    }
    $base = basename($dir);
    if (preg_match('/^(\.partial-backup-|\.restore-partial-|backup-)/', $base) !== 1) {
        throw new RuntimeException("Menolak menghapus folder bukan backup: $dir");
    }
    $it = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST
    );
    foreach ($it as $file) {
        $p = $file->getPathname();
        if ($file->isLink() || !$file->isDir()) {
            unlink($p);
        } else {
            rmdir($p);
        }
    }
    rmdir($dir);
}

/**
 * Verifikasi penuh satu folder backup dan kembalikan laporan isi.
 * Melempar RuntimeException pada kegagalan pertama. Tidak mengubah backup.
 */
function bk_verify_backup(string $backup, bool $allowNewer = false): array
{
    if (!is_dir($backup) || is_link($backup)) {
        throw new RuntimeException('Folder backup tidak ditemukan atau berupa symlink.');
    }
    $manifestFile = $backup . '/manifest.json';
    if (!is_file($manifestFile) || is_link($manifestFile)) {
        throw new RuntimeException('manifest.json tidak ditemukan.');
    }
    $manifest = json_decode((string)file_get_contents($manifestFile), true);
    if (!is_array($manifest) || empty($manifest['files']) || !is_array($manifest['files'])) {
        throw new RuntimeException('Manifest backup tidak valid.');
    }
    $schema = (int)($manifest['schema_version'] ?? 1);
    if ($schema < 1 || $schema > 2) {
        throw new RuntimeException("Versi skema manifest tidak dikenal: $schema");
    }
    $version = (string)($manifest['version'] ?? '');
    if ($version === '') throw new RuntimeException('Manifest tanpa versi aplikasi.');
    if (!$allowNewer && bk_version_cmp($version, bk_current_version()) > 0) {
        throw new RuntimeException(
            "Backup dari versi lebih baru ($version) daripada aplikasi ini ("
            . bk_current_version() . '). Tolak restore turun versi, atau pakai --allow-newer sesudah yakin.'
        );
    }
    if (!isset($manifest['files']['central.sqlite'])) {
        throw new RuntimeException('Backup tanpa central.sqlite ditolak.');
    }

    // Checksum terpisah wajib pada manifest v2, termasuk hash manifest itu sendiri.
    $sumsFile = $backup . '/SHA256SUMS';
    if ($schema >= 2) {
        if (!is_file($sumsFile) || is_link($sumsFile)) {
            throw new RuntimeException('SHA256SUMS tidak ditemukan pada backup v2.');
        }
        $listed = [];
        foreach (explode("\n", trim((string)file_get_contents($sumsFile))) as $line) {
            if ($line === '') continue;
            if (preg_match('/^([0-9a-f]{64})  (.+)$/', $line, $m) !== 1) {
                throw new RuntimeException('Baris SHA256SUMS tidak valid.');
            }
            $listed[$m[2]] = $m[1];
        }
        foreach (array_keys($manifest['files']) as $name) {
            if (!isset($listed[$name])) throw new RuntimeException("SHA256SUMS tidak memuat $name");
        }
        if (!isset($listed['manifest.json'])
            || !hash_equals($listed['manifest.json'], (string)hash_file('sha256', $manifestFile))) {
            throw new RuntimeException('Checksum manifest.json tidak cocok dengan SHA256SUMS.');
        }
    }

    $centralCounts = [];
    $tenantAgg = [];
    $tenantPdos = [];
    $centralPdo = null;
    $tenants = 0;
    $totalBytes = 0;
    foreach ($manifest['files'] as $name => $meta) {
        $name = (string)$name;
        if (!bk_rel_path_ok($name)) {
            throw new RuntimeException("Nama berkas manifest ditolak: $name");
        }
        $file = $backup . '/' . $name;
        if (is_link($file) || is_link(dirname($file)) || !is_file($file)) {
            throw new RuntimeException("Berkas hilang atau symlink: $name");
        }
        if (!bk_inside($file, $backup)) {
            throw new RuntimeException("Berkas keluar folder backup: $name");
        }
        $bytes = (int)filesize($file);
        if (isset($meta['bytes']) && (int)$meta['bytes'] !== $bytes) {
            throw new RuntimeException("Ukuran tidak cocok: $name");
        }
        $hash = (string)hash_file('sha256', $file);
        if (!hash_equals((string)($meta['sha256'] ?? ''), $hash)) {
            throw new RuntimeException("Checksum tidak cocok: $name");
        }
        $totalBytes += $bytes;
        if (str_ends_with($name, '.sqlite')) {
            [$pdo, $counts] = bk_verify_db($file, $name);
            if ($name === 'central.sqlite') {
                $centralPdo = $pdo;
                $centralCounts = $counts;
            } else {
                $tenants++;
                $tenantPdos[] = $pdo;
                foreach ($counts as $table => $n) {
                    $tenantAgg[$table] = ($tenantAgg[$table] ?? 0) + $n;
                }
            }
        }
    }

    // Berkas asing di dalam backup ditolak, kecuali berkas penanda kita.
    $allowedExtra = ['manifest.json' => true, 'SHA256SUMS' => true, 'COMPLETE' => true];
    $it = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($backup, FilesystemIterator::SKIP_DOTS)
    );
    foreach ($it as $file) {
        if ($file->isDir()) continue;
        $rel = substr($file->getPathname(), strlen(rtrim($backup, '/')) + 1);
        if (!isset($allowedExtra[$rel]) && !isset($manifest['files'][$rel])) {
            throw new RuntimeException("Berkas asing di dalam backup: $rel");
        }
    }

    $queue = $centralPdo !== null ? bk_queue_counts($centralPdo, $tenantPdos) : [];
    $report = [
        'schema_version' => $schema,
        'version' => $version,
        'git_commit' => (string)($manifest['git_commit'] ?? 'tidak tercatat'),
        'created_at' => (string)($manifest['created_at'] ?? 'tidak tercatat'),
        'files' => count($manifest['files']),
        'tenants' => $tenants,
        'total_bytes' => $totalBytes,
        'tables' => ['central' => $centralCounts, 'tenants_aggregate' => $tenantAgg],
        'queue' => $queue,
    ];

    // Hitungan manifest v2 wajib cocok dengan isi nyata.
    if ($schema >= 2 && isset($manifest['counts']) && is_array($manifest['counts'])) {
        $c = $manifest['counts'];
        if ((int)($c['files'] ?? -1) !== $report['files']
            || (int)($c['tenants'] ?? -1) !== $tenants
            || (int)($c['total_bytes'] ?? -1) !== $totalBytes) {
            throw new RuntimeException('Hitungan manifest tidak cocok dengan isi backup.');
        }
        $mt = $c['tables'] ?? [];
        if (($mt['central'] ?? null) != $centralCounts
            || ($mt['tenants_aggregate'] ?? null) != $tenantAgg) {
            throw new RuntimeException('Hitungan tabel manifest tidak cocok dengan isi backup.');
        }
        if (isset($c['queue']) && $c['queue'] != $queue) {
            throw new RuntimeException('Hitungan antrean manifest tidak cocok dengan isi backup.');
        }
    }
    return [$manifest, $report];
}

/**
 * Verifikasi bundle backup lengkap dari backup_host.sh: backup aplikasi,
 * state agent VPN, dan host/.env termasuk MIKHMON_APP_KEY. Mengembalikan
 * [folder backup aplikasi di dalam bundle, laporan bundle].
 * Tidak mencetak nilai secret apa pun, hanya keberadaan kuncinya.
 */
function bk_verify_bundle(string $bundle): array
{
    if (!is_dir($bundle) || is_link($bundle)) {
        throw new RuntimeException('Folder bundle tidak ditemukan atau berupa symlink.');
    }
    foreach (['bundle-manifest.txt', 'SHA256SUMS', 'COMPLETE'] as $marker) {
        if (!is_file($bundle . '/' . $marker) || is_link($bundle . '/' . $marker)) {
            throw new RuntimeException("Bundle tanpa $marker ditolak.");
        }
    }
    $listed = [];
    foreach (explode("\n", trim((string)file_get_contents($bundle . '/SHA256SUMS'))) as $line) {
        if ($line === '') continue;
        if (preg_match('/^([0-9a-f]{64})  (.+)$/', $line, $m) !== 1) {
            throw new RuntimeException('Baris SHA256SUMS bundle tidak valid.');
        }
        $rel = preg_replace('#^\./#', '', $m[2]);
        if ($rel === '' || str_contains($rel, '..') || str_starts_with($rel, '/')) {
            throw new RuntimeException("Path bundle ditolak: {$m[2]}");
        }
        $listed[$rel] = $m[1];
    }
    if ($listed === []) throw new RuntimeException('SHA256SUMS bundle kosong.');
    foreach ($listed as $rel => $hash) {
        $file = $bundle . '/' . $rel;
        if (is_link($file) || !is_file($file) || !bk_inside($file, $bundle)) {
            throw new RuntimeException("Berkas bundle hilang atau keluar folder: $rel");
        }
        if (!hash_equals($hash, (string)hash_file('sha256', $file))) {
            throw new RuntimeException("Checksum bundle tidak cocok: $rel");
        }
    }
    // Berkas asing di bundle ditolak, kecuali penanda kita sendiri.
    $allowed = ['SHA256SUMS' => true, 'COMPLETE' => true];
    $it = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($bundle, FilesystemIterator::SKIP_DOTS)
    );
    foreach ($it as $file) {
        if ($file->isDir()) continue;
        $rel = substr($file->getPathname(), strlen(rtrim($bundle, '/')) + 1);
        // Penanda backup aplikasi di dalam bundle ikut diizinkan,
        // bundle lama tidak memasukkannya ke SHA256SUMS luar.
        if (preg_match('#^app-backup/backup-[^/]+/(COMPLETE|SHA256SUMS)$#', $rel) === 1) {
            continue;
        }
        if (!isset($allowed[$rel]) && !isset($listed[$rel])) {
            throw new RuntimeException("Berkas asing di dalam bundle: $rel");
        }
    }

    $manifestText = (string)file_get_contents($bundle . '/bundle-manifest.txt');
    $profile = '';
    if (preg_match('/^profile=(.+)$/m', $manifestText, $m) === 1) {
        $profile = trim($m[1]);
    }

    $appBackups = glob($bundle . '/app-backup/backup-*', GLOB_ONLYDIR) ?: [];
    if (count($appBackups) !== 1) {
        throw new RuntimeException('Bundle wajib memuat tepat satu backup aplikasi.');
    }
    $appBackup = $appBackups[0];

    $envFile = $bundle . '/host/.env';
    if (!is_file($envFile)) {
        throw new RuntimeException('Bundle tanpa host/.env ditolak, MIKHMON_APP_KEY ikut hilang.');
    }
    $envKeys = [];
    $appKey = '';
    foreach (explode("\n", (string)file_get_contents($envFile)) as $line) {
        if (preg_match('/^([A-Z0-9_]+)=(.+)$/', trim($line), $m) === 1) {
            $envKeys[$m[1]] = true;
            if ($m[1] === 'MIKHMON_APP_KEY') $appKey = trim($m[2]);
        }
    }
    // Sidik jari di manifest aplikasi membuktikan .env ini pasangan
    // database di bundle, tanpa mencetak kuncinya.
    $innerManifest = json_decode(
        (string)@file_get_contents($appBackup . '/manifest.json'), true);
    $fingerprint = is_array($innerManifest)
        ? (string)($innerManifest['app_key_fingerprint'] ?? '') : '';
    if ($fingerprint !== '' && $appKey !== ''
        && !hash_equals($fingerprint, substr(hash('sha256', $appKey), 0, 16))) {
        throw new RuntimeException('MIKHMON_APP_KEY di host/.env bukan pasangan backup aplikasi bundle.');
    }
    foreach (['MIKHMON_APP_KEY', 'MIKHMON_ADMIN_PASSWORD', 'MIKHMON_VPN_AGENT_TOKEN'] as $key) {
        if (empty($envKeys[$key])) {
            throw new RuntimeException("host/.env bundle tanpa $key terisi.");
        }
    }

    $vpnFiles = [];
    foreach (glob($bundle . '/vpn-state/*') ?: [] as $f) {
        if (is_file($f)) $vpnFiles[] = basename($f);
    }
    sort($vpnFiles);
    $bundleSchema = 1;
    if (preg_match('/^bundle_schema=(\d+)$/m', $manifestText, $m) === 1) {
        $bundleSchema = (int)$m[1];
    }
    if (str_ends_with($profile, '-vpn')) {
        // State VPN wajib lengkap: kunci hub, CA, sertifikat dan
        // kunci server OpenVPN, desired state, dan material tiap
        // peer aktif. Tanpa CA atau kunci server, tenant OpenVPN
        // lama tidak bisa tersambung ke hub hasil restore.
        foreach (['hub.key', 'desired.json', 'ca.crt', 'ca.key',
                  'server.crt', 'server.key'] as $wajib) {
            if (!in_array($wajib, $vpnFiles, true)) {
                throw new RuntimeException("State VPN bundle tanpa $wajib.");
            }
        }
        $desired = json_decode(
            (string)file_get_contents($bundle . '/vpn-state/desired.json'), true);
        if (!is_array($desired) || !isset($desired['peers']) || !is_array($desired['peers'])) {
            throw new RuntimeException('desired.json state VPN bundle tidak valid.');
        }
        $hasOpenVpn = false;
        foreach ($desired['peers'] as $peer) {
            if (!is_array($peer) || empty($peer['enabled'])) continue;
            if (($peer['protocol'] ?? '') === 'openvpn') $hasOpenVpn = true;
            $material = sprintf('materials/%d-%s-%d.json',
                (int)($peer['account_id'] ?? 0),
                preg_replace('/[^a-z]/', '', (string)($peer['kind'] ?? '')),
                (int)($peer['generation'] ?? 0));
            if (!is_file($bundle . '/vpn-state/' . $material)) {
                throw new RuntimeException("State VPN bundle tanpa material peer aktif: $material");
            }
        }
        if ($hasOpenVpn && !in_array('auth.json', $vpnFiles, true)) {
            throw new RuntimeException('State VPN bundle OpenVPN tanpa auth.json.');
        }
    }
    // Bundle schema 2 wajib memuat perlengkapan ops host lengkap.
    // Bundle lama schema 1 tetap bisa diverifikasi untuk pemulihan
    // data, kekurangannya terlihat dari laporan, bukan ditolak.
    $hostFiles = [];
    foreach (glob($bundle . '/host/*') ?: [] as $f) {
        if (is_file($f)) $hostFiles[] = basename($f);
    }
    sort($hostFiles);
    if ($bundleSchema >= 2 && str_starts_with($profile, 'production-')) {
        foreach (['monitor.env', 'backup-ssh-key', 'gpg-public.asc'] as $wajib) {
            if (!in_array($wajib, $hostFiles, true)) {
                throw new RuntimeException("Bundle schema 2 tanpa host/$wajib.");
            }
        }
        foreach (['mikhmon-backup.service', 'mikhmon-backup.timer',
                  'mikhmon-monitor.service', 'mikhmon-monitor.timer'] as $unit) {
            if (!is_file($bundle . '/host/systemd/' . $unit)) {
                throw new RuntimeException("Bundle schema 2 tanpa unit host/systemd/$unit.");
            }
        }
    }

    $report = [
        'bundle' => basename($bundle),
        'profile' => $profile,
        'files' => count($listed),
        'app_backup' => 'app-backup/' . basename($appBackup),
        'env_keys' => count($envKeys),
        'vpn_state_files' => $vpnFiles,
        'bundle_schema' => $bundleSchema,
        'host_files' => $hostFiles,
    ];
    return [$appBackup, $report];
}
