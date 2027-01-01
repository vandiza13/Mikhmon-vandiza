<?php
declare(strict_types=1);
require dirname(__DIR__) . '/src/bootstrap.php';
require dirname(__DIR__) . '/src/routeros.php';
require dirname(__DIR__) . '/src/mailer.php';
require dirname(__DIR__) . '/src/payments.php';
require dirname(__DIR__) . '/src/sync.php';
require dirname(__DIR__) . '/src/vpn.php';

$once = in_array('--once', $argv, true);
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
    expire_payment_orders();
    $email = process_email_outbox();
    $sync = process_all_sync_jobs();
    $vpn = ['changed' => 0];
    if (envv('MIKHMON_VPN_AGENT_URL') !== '') {
        try { $vpn = vpn_reconcile_all(); } catch (Throwable $ex) { error_log('vpn reconcile gagal: ' . $ex->getMessage()); }
    }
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
    @file_put_contents(storage_dir() . '/worker-heartbeat', (string)time());
    echo date('c') . " email terkirim {$email['sent']} gagal {$email['failed']}; sync selesai {$sync['done']} gagal {$sync['failed']}; vpn berubah {$vpn['changed']}\n";
    if (!$once) sleep(30);
} while (!$once);
