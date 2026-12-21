<?php
declare(strict_types=1);
/**
 * Benchmark generate voucher lokal.
 * Pakai: php scripts/benchmark.php [jumlah]
 * Tidak menyentuh router. Storage sementara dihapus sesudah selesai.
 */
$qty = max(1, min(20000, (int)($argv[1] ?? 5000)));
$tmp = sys_get_temp_dir() . '/mikhmon_benchmark_' . bin2hex(random_bytes(4));
mkdir($tmp . '/tenants', 0770, true);
putenv('MIKHMON_ENV=testing');
putenv('MIKHMON_STORAGE=' . $tmp);
putenv('MIKHMON_APP_KEY=benchmark-key-' . bin2hex(random_bytes(16)));
require dirname(__DIR__) . '/src/bootstrap.php';
require dirname(__DIR__) . '/src/routeros.php';
require dirname(__DIR__) . '/src/sync.php';

$start = microtime(true);
$db = tenant_db(1);
$existing = [];
$codes = [];
while (count($codes) < $qty) {
    $code = voucher_code(8);
    if (!isset($existing[$code])) { $existing[$code] = true; $codes[] = $code; }
}
$batch = 'benchmark-' . date('YmdHis');
$db->beginTransaction();
$ins = $db->prepare("INSERT INTO vouchers(code,username,password,profile,price,validity,batch,created_at,validity_minutes,sync_status) VALUES(?,?,?,?,?,?,?,?,?,'pending')");
foreach ($codes as $code) {
    $ins->execute([$code, $code, $code, 'Benchmark', 5000, '1 hari', $batch, date('c'), 1440]);
}
enqueue_sync_job($db, 'voucher_batch', ['batch' => $batch]);
$db->commit();
$elapsed = microtime(true) - $start;
$count = (int)$db->query("SELECT COUNT(*) c FROM vouchers WHERE batch=" . $db->quote($batch))->fetch()['c'];
printf("Generate lokal %d voucher: %.3f detik, %.0f voucher per detik, tersimpan %d.\n",
    $qty, $elapsed, $qty / max($elapsed, 0.001), $count);
$db = null;
$it = new RecursiveIteratorIterator(
    new RecursiveDirectoryIterator($tmp, FilesystemIterator::SKIP_DOTS),
    RecursiveIteratorIterator::CHILD_FIRST
);
foreach ($it as $file) $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
rmdir($tmp);
exit($count === $qty ? 0 : 1);
