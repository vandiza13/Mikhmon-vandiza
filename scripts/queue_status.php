<?php
declare(strict_types=1);
/**
 * Status antrean baca saja untuk monitoring, keluaran satu baris JSON.
 * Hanya hitungan dan umur antrean tertua, tanpa isi email atau payload.
 */
require dirname(__DIR__) . '/src/bootstrap.php';
require __DIR__ . '/backup_lib.php';

$src = storage_dir();
$out = ['queue_hold' => getenv('MIKHMON_QUEUE_HOLD') === '1' || is_file($src . '/.queue-hold'),
    'email_pending' => 0, 'email_failed' => 0, 'email_oldest_pending_seconds' => null,
    'sync_pending' => 0, 'sync_failed' => 0, 'sync_oldest_pending_seconds' => null];
$now = time();
if (is_file($src . '/central.sqlite')) {
    $pdo = bk_open_ro($src . '/central.sqlite');
    try {
        foreach ($pdo->query("SELECT status, COUNT(*) AS n, MIN(created_at) AS oldest FROM email_outbox GROUP BY status") as $row) {
            if ($row['status'] === 'pending') {
                $out['email_pending'] = (int)$row['n'];
                if ($row['oldest']) $out['email_oldest_pending_seconds'] = max(0, $now - (int)strtotime((string)$row['oldest']));
            }
            if ($row['status'] === 'failed') $out['email_failed'] = (int)$row['n'];
        }
    } catch (Throwable) {
    }
}
foreach (glob($src . '/tenants/*.sqlite') ?: [] as $f) {
    if (is_link($f)) continue;
    try {
        $pdo = bk_open_ro($f);
        foreach ($pdo->query("SELECT status, COUNT(*) AS n, MIN(created_at) AS oldest FROM sync_jobs GROUP BY status") as $row) {
            if ($row['status'] === 'pending') {
                $out['sync_pending'] += (int)$row['n'];
                if ($row['oldest']) {
                    $age = max(0, $now - (int)strtotime((string)$row['oldest']));
                    $out['sync_oldest_pending_seconds'] = max($out['sync_oldest_pending_seconds'] ?? 0, $age);
                }
            }
            if ($row['status'] === 'failed') $out['sync_failed'] += (int)$row['n'];
        }
    } catch (Throwable) {
    }
}
echo json_encode($out) . "\n";
