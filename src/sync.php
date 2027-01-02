<?php
declare(strict_types=1);

function enqueue_sync_job(PDO $tenantDb, string $kind, array $payload): int {
    $now = date('c');
    $tenantDb->prepare("INSERT INTO sync_jobs(kind,payload,status,available_at,created_at,updated_at) VALUES(?,?,'pending',?,?,?)")
        ->execute([$kind, json_encode($payload), time(), $now, $now]);
    return (int)$tenantDb->lastInsertId();
}
function mark_voucher_sync(PDO $db, array $codes, string $status, string $error = ''): void {
    if (!$codes) return;
    $chunks = array_chunk(array_values($codes), 400);
    foreach ($chunks as $chunk) {
        $placeholders = implode(',', array_fill(0, count($chunk), '?'));
        $st = $db->prepare("UPDATE vouchers SET sync_status=?, sync_error=?, synced_at=? WHERE code IN ($placeholders)");
        $st->execute(array_merge([$status, $error !== '' ? $error : null, $status === 'synced' ? date('c') : null], $chunk));
    }
}
function sync_voucher_batch(PDO $db, string $batch): array {
    $router = $db->query("SELECT * FROM routers ORDER BY id LIMIT 1")->fetch();
    $st = $db->prepare("SELECT * FROM vouchers WHERE batch=? AND sync_status!='synced' ORDER BY id");
    $st->execute([$batch]);
    $vouchers = $st->fetchAll();
    if (!$vouchers) return ['ok' => true, 'created' => 0, 'failed' => [], 'message' => 'Semua voucher batch ini sudah tersinkron.'];
    if (!$router) {
        mark_voucher_sync($db, array_column($vouchers, 'code'), 'pending', 'Belum ada router.');
        return ['ok' => false, 'created' => 0, 'failed' => [], 'message' => 'Belum ada router, voucher menunggu sinkronisasi.'];
    }
    $users = [];
    foreach ($vouchers as $v) {
        $users[] = [
            'username' => $v['username'], 'password' => is_encrypted_secret((string)$v['password']) ? decrypt_secret((string)$v['password']) : $v['password'], 'profile' => $v['profile'],
            'comment' => trim((string)($v['comment'] ?? '')) !== '' ? (string)$v['comment'] : 'voucher ' . $batch,
            'validity_minutes' => (int)($v['validity_minutes'] ?? 1440),
            'extra' => array_filter(['server' => (string)($v['server'] ?? 'all'), 'disabled' => !empty($v['disabled']) ? 'yes' : 'no', 'limit-bytes-total' => !empty($v['limit_bytes']) ? (string)(int)$v['limit_bytes'] : '']),
        ];
    }
    $result = router_action($router, 'add_users', ['users' => $users]);
    $failed = is_array($result['failed'] ?? null) ? $result['failed'] : [];
    if (($router['mode'] ?? '') === 'simulasi') {
        mark_voucher_sync($db, array_column($vouchers, 'code'), 'simulasi', 'Mode simulasi, belum dikirim ke router nyata.');
        return $result;
    }
    $failedCodes = array_keys($failed);
    $okCodes = array_values(array_diff(array_column($vouchers, 'code'), $failedCodes));
    // Bila koneksi putus di tengah batch, kode sesudah titik putus belum tentu
    // dicoba. Tandai hanya yang terbukti dibuat, sisanya tetap pending.
    $created = (int)($result['created'] ?? 0);
    if ($created < count($okCodes)) $okCodes = array_slice($okCodes, 0, $created);
    mark_voucher_sync($db, $okCodes, 'synced');
    foreach ($failed as $code => $error) mark_voucher_sync($db, [$code], 'failed', (string)$error);
    $pendingCodes = array_values(array_diff(array_column($vouchers, 'code'), $okCodes, $failedCodes));
    mark_voucher_sync($db, $pendingCodes, 'pending', 'Sinkronisasi belum selesai, akan dicoba lagi.');
    $db->prepare("UPDATE routers SET last_status=?, last_seen_at=? WHERE id=?")
        ->execute([$result['message'], date('c'), (int)$router['id']]);
    return $result;
}
function process_sync_jobs_for_tenant(int $tenantId, int $limit = 10): array {
    // Sinkronisasi ke router nyata hanya untuk tenant terverifikasi,
    // akun aktif, dan masa langganannya masih berjalan. Job akun yang
    // belum terverifikasi atau langganannya kedaluwarsa dibiarkan
    // menunggu, tidak dihitung gagal dan tidak dikirim ke router,
    // sampai email terverifikasi atau langganan diperpanjang.
    $stAccount = central_db()->prepare("SELECT * FROM accounts WHERE id=? AND role='tenant'");
    $stAccount->execute([$tenantId]);
    $account = $stAccount->fetch();
    if (!$account || ($account['status'] ?? 'active') !== 'active'
        || !account_email_verified($account)
        || strtotime((string)($account['sub_until'] ?? '')) < strtotime(date('Y-m-d'))) {
        return ['done' => 0, 'failed' => 0, 'blocked' => 1];
    }
    $db = tenant_db($tenantId);
    // Pulihkan job running yang macet > 5 menit.
    $db->prepare("UPDATE sync_jobs SET status='failed', available_at=?, updated_at=?
        WHERE status='running' AND available_at<=?")
        ->execute([time(), date('c'), time() - 300]);
    $st = $db->prepare("SELECT id FROM sync_jobs WHERE status IN ('pending','failed') AND available_at<=? ORDER BY id LIMIT ?");
    $st->bindValue(1, time(), PDO::PARAM_INT);
    $st->bindValue(2, $limit, PDO::PARAM_INT);
    $st->execute();
    $jobIds = array_map(static fn(array $r): int => (int)$r['id'], $st->fetchAll());
    $st->closeCursor();
    $done = 0; $failed = 0;
    foreach ($jobIds as $jobId) {
        $db->exec('BEGIN IMMEDIATE');
        try {
            $claim = $db->prepare("UPDATE sync_jobs SET status='running', available_at=?, updated_at=?
                WHERE id=? AND status IN ('pending','failed') AND available_at<=?");
            $claim->execute([time(), date('c'), $jobId, time()]);
            if ($claim->rowCount() !== 1) {
                $db->exec('ROLLBACK');
                continue;
            }
            $stJob = $db->prepare("SELECT * FROM sync_jobs WHERE id=?");
            $stJob->execute([$jobId]);
            $job = $stJob->fetch();
            $stJob->closeCursor();
            $db->exec('COMMIT');
        } catch (Throwable $ex) {
            try { $db->exec('ROLLBACK'); } catch (Throwable $ignored) {}
            throw $ex;
        }
        if (!$job) continue;
        $payload = json_decode((string)$job['payload'], true) ?: [];
        try {
            $result = match ((string)$job['kind']) {
                'voucher_batch' => sync_voucher_batch($db, (string)($payload['batch'] ?? '')),
                default => ['ok' => false, 'message' => 'Jenis job tidak dikenal.'],
            };
        } catch (Throwable $ex) {
            $result = ['ok' => false, 'message' => $ex->getMessage()];
        }
        $attempts = (int)$job['attempts'] + 1;
        if (!empty($result['ok'])) {
            $db->prepare("UPDATE sync_jobs SET status='done', attempts=?, last_error=NULL, updated_at=?, finished_at=? WHERE id=? AND status='running'")
                ->execute([$attempts, date('c'), date('c'), $jobId]);
            $done++;
        } elseif (!empty($result['created']) && (int)$result['created'] > 0) {
            // Batch besar membuat kemajuan nyata sebelum batas waktu koneksi 30 detik;
            // reset percobaan agar dilanjutkan segera tanpa mati sebagai dead.
            $db->prepare("UPDATE sync_jobs SET status='pending', attempts=0, last_error=?, available_at=?, updated_at=? WHERE id=? AND status='running'")
                ->execute([(string)($result['message'] ?? 'Melanjutkan sinkronisasi batch.'), time() + 10, date('c'), $jobId]);
        } else {
            $delay = min(3600, 60 * (2 ** min(6, $attempts)));
            $db->prepare("UPDATE sync_jobs SET status=?, attempts=?, last_error=?, available_at=?, updated_at=? WHERE id=? AND status='running'")
                ->execute([$attempts >= 12 ? 'dead' : 'failed', $attempts, (string)($result['message'] ?? 'Sinkronisasi gagal.'), time() + $delay, date('c'), $jobId]);
            $failed++;
        }
    }
    return ['done' => $done, 'failed' => $failed];
}
function process_all_sync_jobs(int $maxSeconds = 90): array {
    $stAccounts = central_db()->prepare("SELECT id FROM accounts WHERE role='tenant' AND status='active'
        AND email_verified_at IS NOT NULL AND sub_until >= ?");
    $stAccounts->execute([date('Y-m-d')]);
    $accounts = $stAccounts->fetchAll();
    $stAccounts->closeCursor();
    $done = 0; $failed = 0;
    $deadline = microtime(true) + $maxSeconds;
    // Round-robin 1 job per tenant per putaran dengan batas waktu agar
    // tenant ber-router lambat tidak menunda email atau heartbeat worker.
    foreach ($accounts as $a) {
        if (microtime(true) >= $deadline) break;
        try {
            $r = process_sync_jobs_for_tenant((int)$a['id'], 2);
            $done += $r['done']; $failed += $r['failed'];
        } catch (Throwable $ex) {
            error_log('sync tenant ' . (int)$a['id'] . ' gagal: ' . $ex->getMessage());
            $failed++;
        }
    }
    return ['done' => $done, 'failed' => $failed];
}
