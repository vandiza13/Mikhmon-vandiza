<?php
declare(strict_types=1);
require dirname(__DIR__) . '/src/bootstrap.php';
require dirname(__DIR__) . '/src/routeros.php';
require dirname(__DIR__) . '/src/mailer.php';
require dirname(__DIR__) . '/src/sync.php';
require dirname(__DIR__) . '/src/vpn.php';

$once = in_array('--once', $argv, true);
do {
    $email = process_email_outbox();
    $sync = process_all_sync_jobs();
    $vpn = ['changed' => 0];
    if (envv('MIKHMON_VPN_AGENT_URL') !== '') {
        try { $vpn = vpn_reconcile_all(); } catch (Throwable $ex) { error_log('vpn reconcile gagal: ' . $ex->getMessage()); }
    }
    central_db()->prepare("DELETE FROM login_attempts WHERE at<?")->execute([time() - 604800]);
    central_db()->prepare("DELETE FROM password_resets WHERE expires_at<? AND used_at IS NULL")->execute([time() - 86400]);
    @file_put_contents(storage_dir() . '/worker-heartbeat', (string)time());
    echo date('c') . " email terkirim {$email['sent']} gagal {$email['failed']}; sync selesai {$sync['done']} gagal {$sync['failed']}; vpn berubah {$vpn['changed']}\n";
    if (!$once) sleep(30);
} while (!$once);
