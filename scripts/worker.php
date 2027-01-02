<?php
declare(strict_types=1);
require dirname(__DIR__) . '/src/bootstrap.php';
require dirname(__DIR__) . '/src/routeros.php';
require dirname(__DIR__) . '/src/mailer.php';
require dirname(__DIR__) . '/src/payments.php';
require dirname(__DIR__) . '/src/sync.php';
require dirname(__DIR__) . '/src/vpn.php';

$once = in_array('--once', $argv, true);
$lockPath = storage_dir() . '/worker.lock';
$lockFh = @fopen($lockPath, 'c+');
if (!$lockFh || !flock($lockFh, LOCK_EX | LOCK_NB)) {
    fwrite(STDERR, date('c') . " worker lain sudah berjalan, keluar.\n");
    exit($once ? 0 : 1);
}
do {
    // Mode tahan antrean saat backup deploy, rollback, dan sesudah restore.
    // Heartbeat tetap ditulis agar monitoring tahu worker hidup, tetapi
    // email, sinkronisasi, dan VPN tidak dijalankan sampai tahan dilepas.
    if (getenv('MIKHMON_QUEUE_HOLD') === '1' || is_file(storage_dir() . '/.queue-hold')) {
        @file_put_contents(storage_dir() . '/worker-heartbeat', (string)time());
        echo date('c') . " antrean ditahan, worker menunggu pelepasan\n";
        if (!$once) sleep(30);
        continue;
    }
    $email = ['sent' => 0, 'failed' => 0];
    $sync = ['done' => 0, 'failed' => 0];
    $vpn = ['changed' => 0];
    try { promote_due_subscription_segments(); } catch (Throwable $ex) { error_log('promote segments gagal: ' . $ex->getMessage()); }
    try { expire_payment_orders(); } catch (Throwable $ex) { error_log('expire payment gagal: ' . $ex->getMessage()); }
    try { $email = process_email_outbox(); } catch (Throwable $ex) { error_log('email outbox gagal: ' . $ex->getMessage()); }
    try { $sync = process_all_sync_jobs(); } catch (Throwable $ex) { error_log('sync jobs gagal: ' . $ex->getMessage()); }
    if (envv('MIKHMON_VPN_AGENT_URL') !== '') {
        try { $vpn = vpn_reconcile_all(); } catch (Throwable $ex) { error_log('vpn reconcile gagal: ' . $ex->getMessage()); }
    }
    try {
        central_db()->prepare("DELETE FROM login_attempts WHERE at<?")->execute([time() - 604800]);
        central_db()->prepare("DELETE FROM rate_limit_events WHERE at<?")->execute([time() - 604800]);
        // Hash token dan isi email bertoken tidak disimpan lebih lama dari
        // yang dibutuhkan. Baris token dibuang sehari sesudah kedaluwarsa
        // atau terpakai, isi email bertoken yang sudah tidak berlaku dihapus.
        purge_sensitive_email_outbox();
        central_db()->prepare("DELETE FROM password_resets WHERE expires_at<? OR (used_at IS NOT NULL AND used_at<?)")
            ->execute([time() - 86400, time() - 86400]);
        central_db()->prepare("DELETE FROM email_verifications WHERE expires_at<? OR (used_at IS NOT NULL AND used_at<?)")
            ->execute([time() - 86400, time() - 86400]);
    } catch (Throwable $ex) {
        error_log('worker cleanup gagal: ' . $ex->getMessage());
    }
    @file_put_contents(storage_dir() . '/worker-heartbeat', (string)time());
    echo date('c') . " email terkirim {$email['sent']} gagal {$email['failed']}; sync selesai {$sync['done']} gagal {$sync['failed']}; vpn berubah {$vpn['changed']}\n";
    if (!$once) sleep(30);
} while (!$once);
flock($lockFh, LOCK_UN);
fclose($lockFh);
