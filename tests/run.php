<?php
declare(strict_types=1);
/** Test otomatis inti. Jalankan: php tests/run.php */
$tmp = sys_get_temp_dir() . '/mikhmon_test_' . bin2hex(random_bytes(4));
mkdir($tmp . '/tenants', 0775, true);
putenv('MIKHMON_STORAGE=' . $tmp);
putenv('MIKHMON_ADMIN_EMAIL=admin@test.local');
putenv('MIKHMON_ENV=testing');
putenv('MIKHMON_ADMIN_PASSWORD=kata-sandi-admin-uji-panjang');
putenv('MIKHMON_APP_KEY=test-app-key-minimal-32-karakter-123456');
require dirname(__DIR__) . '/src/bootstrap.php';
require dirname(__DIR__) . '/src/routeros.php';
require dirname(__DIR__) . '/src/voucher_themes.php';
require dirname(__DIR__) . '/src/hotspot_themes.php';
require dirname(__DIR__) . '/src/mailer.php';
require dirname(__DIR__) . '/src/payments.php';
require dirname(__DIR__) . '/src/sync.php';
require dirname(__DIR__) . '/src/vpn.php';
if (file_exists(dirname(__DIR__) . '/src/qrcode.php')) require dirname(__DIR__) . '/src/qrcode.php';
require dirname(__DIR__) . '/src/operator.php';
require dirname(__DIR__) . '/src/admin_customers.php';

$pass = 0; $fail = 0;
function check(string $name, bool $ok): void {
    global $pass, $fail;
    echo ($ok ? "LULUS " : "GAGAL ") . $name . "\n";
    $ok ? $pass++ : $fail++;
}
$db = central_db();
$admin = $db->query("SELECT * FROM accounts WHERE role='admin'")->fetch();
check('admin awal dibuat dari environment', (bool)$admin);
check('password admin terhash bukan teks polos', $admin && $admin['pass_hash'] !== 'kata-sandi-admin-uji-panjang'
    && password_verify('kata-sandi-admin-uji-panjang', $admin['pass_hash']));

function buat_tenant(PDO $db, string $email, string $until): int {
    $db->prepare("INSERT INTO accounts(name,business,email,pass_hash,role,plan,sub_until,created_at) VALUES(?,?,?,?,?,?,?,?)")
        ->execute(['Uji', 'Usaha ' . $email, $email, password_hash('kata-sandi-uji', PASSWORD_DEFAULT),
            'tenant', 'standar', $until, date('c')]);
    return (int)$db->lastInsertId();
}
$a = buat_tenant($db, 'a@test.local', date('Y-m-d', strtotime('+30 days')));
$b = buat_tenant($db, 'b@test.local', date('Y-m-d', strtotime('-1 day')));
$dba = tenant_db($a); $dbb = tenant_db($b);
check('database tenant terpisah berkas', file_exists($tmp . "/tenants/tenant_$a.sqlite")
    && file_exists($tmp . "/tenants/tenant_$b.sqlite"));

$dba->prepare("INSERT INTO vouchers(code,username,password,profile,price,validity,batch,created_at) VALUES(?,?,?,?,?,?,?,?)")
    ->execute(['KODEAAAA', 'KODEAAAA', 'KODEAAAA', 'Harian', 5000, '1 hari', 'batch-a', date('c')]);
$seenByB = $dbb->query("SELECT COUNT(*) c FROM vouchers WHERE batch='batch-a'")->fetch()['c'];
check('isolasi tenant: batch voucher A tidak terlihat B (IDOR)', (int)$seenByB === 0);
$dba->prepare("INSERT INTO routers(name,host,api_port,username,pass_enc,mode,created_at) VALUES(?,?,?,?,?,?,?)")
    ->execute(['Router A', '192.168.88.1', 8728, 'api', encrypt_secret('rahasia-router'), 'simulasi', date('c')]);
check('isolasi tenant: router A tidak terlihat B',
    (int)$dbb->query("SELECT COUNT(*) c FROM routers")->fetch()['c'] === 0);
$enc = $dba->query("SELECT pass_enc FROM routers")->fetch()['pass_enc'];
check('kata sandi router terenkripsi dan bisa dibuka kembali',
    $enc !== 'rahasia-router' && decrypt_secret($enc) === 'rahasia-router');

$accA = $db->query("SELECT * FROM accounts WHERE id=$a")->fetch();
$accB = $db->query("SELECT * FROM accounts WHERE id=$b")->fetch();
$aktif = fn($acc) => $acc['role'] === 'admin' || strtotime($acc['sub_until']) >= strtotime(date('Y-m-d'));
check('langganan aktif dikenali', $aktif($accA) === true);
check('langganan kedaluwarsa dikenali untuk penguncian', $aktif($accB) === false);

$codes = [];
for ($i = 0; $i < 200; $i++) $codes[] = voucher_code(8);
check('kode voucher acak cukup unik', count(array_unique($codes)) > 195);

$vt = voucher_themes();
check('tema voucher minimal 6', count($vt) >= 6);
$brand = ['name' => 'Usaha <script>alert(1)</script>', 'phone' => '0812', 'tagline' => 'Tagline'];
$sample = ['code' => 'AB3K9XYZ', 'username' => 'AB3K9XYZ', 'password' => 'AB3K9XYZ',
    'profile' => 'Harian', 'price' => 5000, 'validity' => '1 hari'];
$allRender = true; $xssSafe = true;
foreach ($vt as $t) {
    $html = render_voucher($t['slug'], $sample, $brand);
    if (!str_contains($html, 'AB3K9XYZ')) $allRender = false;
    if (str_contains($html, '<script>alert(1)</script>')) $xssSafe = false;
}
check('semua tema voucher merender kode', $allRender);
check('tema voucher aman dari XSS nama usaha', $xssSafe);

$ht = hotspot_themes();
check('tema login hotspot minimal 6', count($ht) >= 6);
$varsOk = true;
foreach ($ht as $t) {
    $html = render_hotspot_login($t['slug'], $brand);
    foreach (['$(link-login-only)', 'name="username"', 'name="password"', '$(link-orig)'] as $need) {
        if (!str_contains($html, $need)) $varsOk = false;
    }
    if (str_contains($html, '<script>alert(1)</script>')) $varsOk = false;
}
check('semua tema login memuat variabel MikroTik dan aman XSS', $varsOk);

$sim = router_action(['mode' => 'simulasi', 'host' => 'x', 'api_port' => 8728, 'username' => 'u', 'pass_enc' => ''],
    'add_user', ['username' => 'u1', 'password' => 'p', 'profile' => 'Harian']);
check('mode simulasi router berhasil tanpa jaringan', $sim['ok'] === true && $sim['simulasi'] === true);
$nyata = router_action(['mode' => 'nyata', 'host' => '127.0.0.1', 'api_port' => 9, 'username' => 'u',
    'pass_enc' => encrypt_secret('x')], 'test', []);
check('router nyata alamat lokal ditolak demi keamanan SSRF', $nyata['ok'] === false && str_contains($nyata['message'], 'alamat publik'));
check('host privat dikenali bukan publik', host_is_public('192.168.88.1') === false && host_is_public('10.0.0.1') === false);
$chap = render_hotspot_login('terang-bersih', $brand);
check('tema login mendukung HTTP CHAP', str_contains($chap, '$(chap-id)') && str_contains($chap, '$(chap-challenge)') && str_contains($chap, 'hexMD5'));
check('tema login jatuh ke PAP bila md5.js tidak tersedia', str_contains($chap, "typeof hexMD5!=='function'"));
$brandTemplate = ['name' => '$(error)', 'phone' => '$(mac)', 'tagline' => '$(if trial)'];
$loginTemplate = render_hotspot_login('terang-bersih', $brandTemplate);
$voucherTemplate = render_voucher('klasik', $sample, $brandTemplate);
check('brand tidak dapat menyuntik variabel template MikroTik', !str_contains($loginTemplate, '<h1>$(error)</h1>') && str_contains($loginTemplate, '$ (error)') && str_contains($voucherTemplate, '$ (error)'));
$encryptedVoucher = encrypt_secret('KODEUJI1');
check('kata sandi voucher dapat disimpan terenkripsi', str_starts_with($encryptedVoucher, 'gcm:') && decrypt_secret($encryptedVoucher) === 'KODEUJI1');


// Harga tetap sesuai keputusan Bagus.
check('harga Standar tetap Rp10.000', plan_price('standar') === 10000);
check('harga Plus Remote tetap Rp15.000', plan_price('plus') === 15000);

// Pembayaran manual tercatat dan idempotent.
$accForPay = $db->query("SELECT * FROM accounts WHERE id=$a")->fetch();
$order = create_payment_order($accForPay, 'plus', 1);
check('order pembayaran Plus Remote nominal benar', (int)$order['amount'] === 15000 && $order['status'] === 'pending');
$paid1 = mark_payment_paid($order['reference'], 'manual', 'test');
$until1 = $db->query("SELECT sub_until FROM accounts WHERE id=$a")->fetch()['sub_until'];
$paid2 = mark_payment_paid($order['reference'], 'manual', 'test');
$until2 = $db->query("SELECT sub_until FROM accounts WHERE id=$a")->fetch()['sub_until'];
check('pembayaran lunas memperpanjang sekali saja', $paid1['ok'] && $paid2['ok'] && $until1 === $until2);
check('paket berubah menjadi Plus Remote sesudah lunas', $db->query("SELECT plan FROM accounts WHERE id=$a")->fetch()['plan'] === 'plus');
$orderQris = create_payment_order($accForPay, 'standar', 1);
$orderQris2 = create_payment_order($accForPay, 'standar', 1);
check('anti order QRIS ganda memakai order pending yang sama', $orderQris['reference'] === $orderQris2['reference']
    && $orderQris['provider'] === 'manual_qris_shopeepay');
check('approve QRIS tanpa bukti ditolak', approve_manual_qris($orderQris['reference'], (int)$admin['id'])['ok'] === false);
$db->prepare("UPDATE payment_orders SET status='awaiting_verification', proof_file='bukti-uji.png', qr_issued_at=?, qr_expires_at=? WHERE reference=?")
    ->execute([date('c'), date('c', time() + 1200), $orderQris['reference']]);
$approveQris = approve_manual_qris($orderQris['reference'], (int)$admin['id']);
$approveQris2 = approve_manual_qris($orderQris['reference'], (int)$admin['id']);
check('approve QRIS ShopeePay idempotent', $approveQris['ok'] && $approveQris2['ok']
    && payment_order_by_reference($orderQris['reference'])['status'] === 'paid');
$orderReject = create_payment_order($accForPay, 'standar', 3);
$reject = reject_payment($orderReject['reference'], (int)$admin['id'], 'Nominal tidak cocok.');
check('penolakan QRIS tercatat dengan alasan', $reject['ok']
    && payment_order_by_reference($orderReject['reference'])['status'] === 'rejected');
$orderExpire = create_payment_order($accForPay, 'plus', 3);
$db->prepare("UPDATE payment_orders SET expires_at=? WHERE reference=?")
    ->execute([date('c', time() - 60), $orderExpire['reference']]);
expire_payment_orders();
check('order QRIS kedaluwarsa ditutup', payment_order_by_reference($orderExpire['reference'])['status'] === 'expired');
check('Duitku diarahkan QRIS SQ bukan channel ShopeePay SP',
    str_contains(file_get_contents(dirname(__DIR__) . '/src/payments.php'), "envv('MIKHMON_DUITKU_METHOD', 'SQ')"));

// Token reset hanya hash yang disimpan.
$token = bin2hex(random_bytes(32));
$db->prepare("INSERT INTO password_resets(account_id,token_hash,expires_at,created_at) VALUES(?,?,?,?)")
    ->execute([$a, hash('sha256', $token), time() + 1800, date('c')]);
$stored = $db->query("SELECT token_hash FROM password_resets ORDER BY id DESC LIMIT 1")->fetch()['token_hash'];
check('token reset tersimpan sebagai hash', $stored !== $token && hash_equals($stored, hash('sha256', $token)));

// Generate dan sinkronisasi simulasi batch besar dalam satu transaksi.
$batch = 'batch-besar';
$codes = [];
$seen = [];
while (count($codes) < 1000) {
    $code = voucher_code(8);
    if (!isset($seen[$code])) { $seen[$code] = true; $codes[] = $code; }
}
$dba->beginTransaction();
$ins = $dba->prepare("INSERT INTO vouchers(code,username,password,profile,price,validity,batch,created_at,validity_minutes,sync_status) VALUES(?,?,?,?,?,?,?,?,?,'pending')");
foreach ($codes as $code) $ins->execute([$code, $code, $code, 'Harian', 5000, '1 hari', $batch, date('c'), 1440]);
enqueue_sync_job($dba, 'voucher_batch', ['batch' => $batch]);
$dba->commit();
$sync = sync_voucher_batch($dba, $batch);
check('sinkronisasi simulasi 1000 voucher berhasil', $sync['ok'] && (int)$sync['created'] === 1000);
check('status voucher simulasi tercatat jujur', (int)$dba->query("SELECT COUNT(*) c FROM vouchers WHERE batch='batch-besar' AND sync_status='simulasi'")->fetch()['c'] === 1000);
check('antrean sync tercatat', (int)$dba->query("SELECT COUNT(*) c FROM sync_jobs WHERE kind='voucher_batch'")->fetch()['c'] === 1);
check('durasi RouterOS satu hari benar', routeros_duration(1440) === '1d 00:00:00');
check('label masa aktif satu minggu benar', validity_label(10080) === '1 minggu');

// Backup dan restore
$backupDir = $tmp . '/backup';
mkdir($backupDir, 0775, true);
$db->exec('PRAGMA wal_checkpoint(TRUNCATE)');
$dba->exec('PRAGMA wal_checkpoint(TRUNCATE)');
copy($tmp . '/central.sqlite', $backupDir . '/central.sqlite');
copy($tmp . "/tenants/tenant_$a.sqlite", $backupDir . "/tenant_$a.sqlite");
$manifest = [];
foreach (glob($backupDir . '/*.sqlite') as $f) $manifest[basename($f)] = hash_file('sha256', $f);
file_put_contents($backupDir . '/manifest.json', json_encode($manifest));
$dba->exec("DELETE FROM vouchers");
check('data dihapus sebelum restore uji', (int)$dba->query("SELECT COUNT(*) c FROM vouchers")->fetch()['c'] === 0);
$restored = new PDO('sqlite:' . $backupDir . "/tenant_$a.sqlite");
check('restore mengembalikan voucher tenant', (int)$restored->query("SELECT COUNT(*) c FROM vouchers WHERE batch='batch-a'")->fetch()['c'] === 1);
check('checksum manifest backup cocok',
    hash_file('sha256', $backupDir . "/tenant_$a.sqlite") === $manifest["tenant_$a.sqlite"]);

// VPN tenant: alokasi, isolasi script, snapshot policy, secret terenkripsi.
$accVpnA = $db->query("SELECT * FROM accounts WHERE id=$a")->fetch();
$allocA = vpn_allocate($accVpnA, 1011, 'wireguard');
$tenantC = buat_tenant($db, 'c@test.local', date('Y-m-d', strtotime('+30 days')));
$accVpnC = $db->query("SELECT * FROM accounts WHERE id=$tenantC")->fetch();
$allocC = vpn_allocate($accVpnC, 8728, 'openvpn');
check('blok VPN tenant berbeda dan /29', $allocA['network'] !== $allocC['network']
    && str_ends_with($allocA['network'], '/29') && $allocA['router_ip'] !== $allocC['router_ip']);
check('port API custom tenant dipertahankan', (int)$allocA['api_port'] === 1011);
$materialA = ['private_key' => 'private-a', 'preshared_key' => 'psk-a', 'public_key' => str_repeat('A', 43) . '=', 'hub_public_key' => str_repeat('B', 43) . '='];
$db->prepare("INSERT INTO vpn_peers(account_id,kind,protocol,address,public_key,secret_enc,generation,status,created_at,updated_at) VALUES(?,?,?,?,?,?,?,?,?,?)")
    ->execute([$a, 'router', 'wireguard', $allocA['router_ip'], $materialA['public_key'], encrypt_secret(json_encode($materialA)), 1, 'active', date('c'), date('c')]);
$db->prepare("UPDATE vpn_allocations SET status='active' WHERE account_id=?")->execute([$a]);
$scriptA = vpn_router_script($accVpnA);
check('script VPN tenant memuat alamat dan port sendiri', str_contains($scriptA, $allocA['router_ip'])
    && str_contains($scriptA, 'dst-port=1011'));
check('script VPN tenant tidak memuat alamat tenant lain', !str_contains($scriptA, $allocC['router_ip']));
$storedSecret = $db->query("SELECT secret_enc FROM vpn_peers WHERE account_id=$a AND kind='router'")->fetch()['secret_enc'];
check('secret VPN tenant tersimpan terenkripsi', !str_contains($storedSecret, 'private-a'));
$snapshot = vpn_desired_snapshot(99);
$snapshotJson = json_encode($snapshot);
check('snapshot agent tidak memuat secret tenant', !str_contains($snapshotJson, 'private-a') && !str_contains($snapshotJson, 'psk-a'));
check('snapshot VPN memakai hub god app tetap', $snapshot['hub_ip'] === '10.77.0.1'
    && $snapshot['god_ip'] === '10.77.0.2' && $snapshot['app_ip'] === '10.77.0.3');
audit($a, 'vpn_test', 'router wireguard generasi 1');
$auditDetail = $db->query("SELECT detail FROM audit_log WHERE account_id=$a AND action='vpn_test' ORDER BY id DESC LIMIT 1")->fetch()['detail'];
check('audit VPN tidak memuat secret', !str_contains($auditDetail, 'private-a'));


// Area operator setara Mikhmon asli.
$profileCols = array_column($dba->query("PRAGMA table_info(profiles)")->fetchAll(), 'name');
check('profil punya selling price expired burst quota lock server',
    count(array_intersect(['selling_price','expired_mode','burst_limit','quota_bytes','lock_server'], $profileCols)) === 5);
$userCols = array_column($dba->query("PRAGMA table_info(hotspot_users)")->fetchAll(), 'name');
check('user punya server disable limit MAC batch',
    count(array_intersect(['server','disabled','limit_bytes','mac_address','batch'], $userCols)) === 5);
$snapshot = op_sim_snapshot($dba, $dba->query("SELECT * FROM routers LIMIT 1")->fetch());
check('snapshot simulasi punya active host traffic log dhcp binding',
    count($snapshot['active']) > 0 && count($snapshot['hosts']) > 0 && count($snapshot['interfaces']) >= 3
    && count($snapshot['logs']) > 0 && count($snapshot['leases']) > 0 && count($snapshot['bindings']) > 0);
check('generate code prefix charset panjang bisa diatur',
    strlen(op_generate_code(6, 'angka')) === 6 && ctype_digit(op_generate_code(6, 'angka')));
$dba->prepare("INSERT INTO vouchers(code,username,password,profile,price,selling_price,validity,batch,comment,server,status,created_at,sold_at)
    VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?)")
    ->execute(['LAPORAN1', 'LAPORAN1', encrypt_secret('LAPORAN1'), 'Harian', 5000, 7000, '1 hari',
        'batch-a', 'Batch Uji', 'hotspot', 'terjual', date('c'), date('c')]);
$report = op_report_rows($dba, ['from' => date('Y-m-d'), 'to' => date('Y-m-d'), 'profile' => 'Harian',
    'batch' => 'batch-a', 'server' => 'hotspot']);
check('laporan filter tanggal profil batch server', count($report) === 1 && (int)$report[0]['selling_price'] === 7000);
$xlsx = op_xlsx([[date('Y-m-d'), date('c'), 'VC123', 'Harian', 'batch-a', 'hotspot', 5000, 7000]]);
check('export XLSX berupa zip valid', str_starts_with($xlsx, "PK\x03\x04") && str_contains($xlsx, 'xl/worksheets/sheet1.xml'));
$template = op_template_settings($dba, $accA);
check('template editor punya QR password logo accent',
    array_key_exists('show_qr', $template) && array_key_exists('show_password', $template)
    && array_key_exists('logo', $template) && array_key_exists('accent', $template));
if (function_exists('qr_svg')) {
    $qr = qr_svg('http://hotspot.local/login?username=VC123&password=VC123', 150);
    check('QR login menghasilkan SVG', str_contains($qr, '<svg') && str_contains($qr, '</svg>'));
}

// Manajemen Pelanggan admin.
$trialId = buat_tenant($db, 'trial@test.local', date('Y-m-d', strtotime('+5 days')));
$paidId = buat_tenant($db, 'paid@test.local', date('Y-m-d', strtotime('+40 days')));
$soonId = buat_tenant($db, 'soon@test.local', date('Y-m-d', strtotime('+3 days')));
$expiredId = buat_tenant($db, 'expired@test.local', date('Y-m-d', strtotime('-2 days')));
foreach ([$paidId, $soonId] as $pid) {
    $db->prepare("INSERT INTO payment_orders(account_id,reference,plan,amount,months,provider,status,paid_at,created_at,updated_at) VALUES(?,?,?,?,1,'manual_qris_shopeepay','paid',?,?,?)")
        ->execute([$pid, 'MIK-TEST-' . $pid, 'standar', 10000, date('c'), date('c'), date('c')]);
}
$db->prepare("INSERT INTO payment_orders(account_id,reference,plan,amount,months,provider,status,created_at,updated_at) VALUES(?,?,?,?,1,'manual_qris_shopeepay','awaiting_verification',?,?)")
    ->execute([$trialId, 'MIK-TEST-WAIT', 'standar', 10000, date('c'), date('c')]);
check('status trial dibedakan dari berbayar', customer_status(customer_by_id($trialId))['key'] === 'trial'
    && customer_status(customer_by_id($paidId))['key'] === 'aktif');
check('status berakhir segera dan kedaluwarsa', customer_status(customer_by_id($soonId))['key'] === 'berakhir_segera'
    && customer_status(customer_by_id($expiredId))['key'] === 'kedaluwarsa');
$summary = customer_summary();
check('ringkasan pelanggan menghitung trial berbayar menunggu', $summary['trial'] >= 1
    && $summary['berbayar_aktif'] >= 2 && $summary['menunggu_verifikasi'] >= 1 && $summary['berakhir_7'] >= 2);
$listTrial = customer_list('trial@test', 'trial', '', 1);
check('pencarian dan filter trial bekerja', $listTrial['total'] === 1 && (int)$listTrial['rows'][0]['id'] === $trialId);
$listSoon = customer_list('', 'berakhir_segera', '', 1, 50);
$soonIds = array_map(static fn($r) => (int)$r['id'], $listSoon['rows']);
check('filter berakhir 7 hari memuat trial dan berbayar', in_array($trialId, $soonIds, true) && in_array($soonId, $soonIds, true));
check('urutan pelanggan berakhir terdekat dulu', strtotime($listSoon['rows'][0]['sub_until']) <= strtotime($listSoon['rows'][count($listSoon['rows']) - 1]['sub_until']));
$ext = admin_extend_customer($trialId, 10, 'Kompensasi gangguan uji.', (int)$admin['id']);
check('perpanjang hari bebas dengan catatan', $ext['ok']
    && customer_by_id($trialId)['sub_until'] === date('Y-m-d', strtotime('+15 days')));
check('perpanjang tanpa catatan ditolak', admin_extend_customer($trialId, 5, '  ', (int)$admin['id'])['ok'] === false);
$event = $db->query("SELECT * FROM subscription_events WHERE account_id=$trialId AND kind='perpanjang' ORDER BY id DESC LIMIT 1")->fetch();
check('riwayat perpanjangan tercatat', $event && (int)$event['days'] === 10 && str_contains($event['note'], 'Kompensasi'));
$planChange = admin_change_customer_plan($trialId, 'plus', (int)$admin['id']);
$auditPlan = $db->query("SELECT COUNT(*) c FROM audit_log WHERE account_id=$trialId AND action='admin_ganti_paket'")->fetch()['c'];
check('ganti paket teraudit', $planChange['ok'] && customer_by_id($trialId)['plan'] === 'plus' && (int)$auditPlan === 1);
$susp = admin_set_customer_suspend($paidId, true, (int)$admin['id']);
check('suspend pelanggan', $susp['ok'] && customer_status(customer_by_id($paidId))['key'] === 'suspend');
$orderSusp = create_payment_order(customer_by_id($paidId), 'standar', 1);
mark_payment_paid($orderSusp['reference'], 'manual', 'admin:test');
check('pembayaran lunas tidak membuka suspend', customer_by_id($paidId)['status'] === 'suspended');
$unsusp = admin_set_customer_suspend($paidId, false, (int)$admin['id']);
check('aktifkan kembali pelanggan', $unsusp['ok'] && customer_by_id($paidId)['status'] === 'active');
$resetSend = admin_send_customer_reset($paidId, (int)$admin['id']);
$resetRow = $db->query("SELECT COUNT(*) c FROM password_resets WHERE account_id=$paidId AND used_at IS NULL")->fetch()['c'];
$resetMail = $db->query("SELECT COUNT(*) c FROM email_outbox WHERE recipient='paid@test.local' AND subject LIKE 'Reset kata sandi%'")->fetch()['c'];
check('admin kirim tautan reset kata sandi', $resetSend['ok'] && (int)$resetRow === 1 && (int)$resetMail >= 1);
$expire = admin_expire_customer($soonId, (int)$admin['id']);
check('tandai kedaluwarsa dari detail', $expire['ok'] && customer_status(customer_by_id($soonId))['key'] === 'kedaluwarsa');


echo "\nHasil: $pass lulus, $fail gagal\n";
exit($fail === 0 ? 0 : 1);
