<?php
declare(strict_types=1);
/**
 * Uji batch RouterOS ke mock server lokal.
 * Jalankan mock dulu, lalu: php tests/routeros_mock.php [jumlah]
 */
$qty = max(1, min(5000, (int)($argv[1] ?? 1000)));
$tmp = sys_get_temp_dir() . '/mikhmon_router_mock_' . bin2hex(random_bytes(4));
mkdir($tmp . '/tenants', 0770, true);
putenv('MIKHMON_ENV=testing');
putenv('MIKHMON_STORAGE=' . $tmp);
putenv('MIKHMON_APP_KEY=test-app-key-minimal-32-karakter-123456');
putenv('MIKHMON_ALLOW_PRIVATE_ROUTER=1');
require dirname(__DIR__) . '/src/bootstrap.php';
require dirname(__DIR__) . '/src/routeros.php';
require dirname(__DIR__) . '/src/sync.php';

$db = tenant_db(1);
$db->prepare("INSERT INTO routers(name,host,api_port,username,pass_enc,mode,created_at) VALUES(?,?,?,?,?,?,?)")
    ->execute(['Mock', '127.0.0.1', 18728, 'api', encrypt_secret('secret'), 'nyata', date('c')]);
$batch = 'mock-batch';
$db->beginTransaction();
$ins = $db->prepare("INSERT INTO vouchers(code,username,password,profile,price,validity,batch,created_at,validity_minutes,sync_status) VALUES(?,?,?,?,?,?,?,?,?,'pending')");
$seen = [];
while (count($seen) < $qty) {
    $code = voucher_code(8);
    if (isset($seen[$code])) continue;
    $seen[$code] = true;
    $ins->execute([$code, $code, $code, 'Harian', 5000, '1 hari', $batch, date('c'), 1440]);
}
enqueue_sync_job($db, 'voucher_batch', ['batch' => $batch]);
$db->commit();
$start = microtime(true);
$result = sync_voucher_batch($db, $batch);
$elapsed = microtime(true) - $start;
$synced = (int)$db->query("SELECT COUNT(*) c FROM vouchers WHERE batch='mock-batch' AND sync_status='synced'")->fetch()['c'];
printf("Sinkronisasi mock RouterOS %d user: %.3f detik, tersinkron %d, hasil %s\n",
    $qty, $elapsed, $synced, $result['message']);
exit(!empty($result['ok']) && $synced === $qty ? 0 : 1);
