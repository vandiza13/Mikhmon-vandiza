<?php
declare(strict_types=1);
/**
 * Mode tahan antrean worker.
 *   php scripts/queue_hold.php on [alasan] | off | status
 * Saat tahan aktif worker tidak mengirim email, tidak sinkronisasi router,
 * dan tidak rekonsiliasi VPN, tetapi heartbeat tetap jalan. Dipakai saat
 * backup deploy, rollback, dan sesudah restore agar antrean lama tidak
 * terkirim sebelum operator memeriksa. Keluar 0 bila tahan aktif pada
 * status, 1 bila tidak.
 */
require dirname(__DIR__) . '/src/bootstrap.php';

$cmd = $argv[1] ?? 'status';
$file = storage_dir() . '/.queue-hold';
if ($cmd === 'on') {
    $reason = trim(implode(' ', array_slice($argv, 2))) ?: 'manual';
    $tmp = $file . '.tmp-' . getmypid();
    file_put_contents($tmp, gmdate('c') . ' ' . $reason . "\n");
    @chmod($tmp, 0660);
    rename($tmp, $file);
    echo "Antrean ditahan: $reason\n";
    exit(0);
}
if ($cmd === 'off') {
    if (is_file($file)) unlink($file);
    echo "Tahan antrean dilepas.\n";
    exit(0);
}
if ($cmd === 'status') {
    $envHold = getenv('MIKHMON_QUEUE_HOLD') === '1';
    if ($envHold || is_file($file)) {
        echo 'Antrean ditahan'
            . ($envHold ? ' lewat MIKHMON_QUEUE_HOLD' : ': ' . trim((string)file_get_contents($file)))
            . "\n";
        exit(0);
    }
    echo "Antrean berjalan.\n";
    exit(1);
}
fwrite(STDERR, "Pakai: php scripts/queue_hold.php on|off|status\n");
exit(2);
