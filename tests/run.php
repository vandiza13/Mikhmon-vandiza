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
file_put_contents($tmp . '/qris-statis-uji.png', base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8Xw8AAwMCAO+ip1sAAAAASUVORK5CYII='));
putenv('MIKHMON_QRIS_STATIC_IMAGE=' . $tmp . '/qris-statis-uji.png');
putenv('MIKHMON_QRIS_MERCHANT_NAME=Vandiza Tech');
putenv('MIKHMON_QRIS_CODE_QUARANTINE_DAYS=14');
require dirname(__DIR__) . '/src/bootstrap.php';
require dirname(__DIR__) . '/src/routeros.php';
require dirname(__DIR__) . '/src/voucher_themes.php';
require dirname(__DIR__) . '/src/hotspot_themes.php';
require dirname(__DIR__) . '/src/mailer.php';
require dirname(__DIR__) . '/src/auth.php';
require dirname(__DIR__) . '/src/google_auth.php';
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
    // Tenant uji bawaan dianggap sudah terverifikasi emailnya dan masa
    // cobanya sudah pernah berjalan, seperti pelanggan lama.
    $db->prepare("INSERT INTO accounts(name,business,email,pass_hash,role,plan,sub_until,created_at,email_verified_at,trial_started_at) VALUES(?,?,?,?,?,?,?,?,?,?)")
        ->execute(['Uji', 'Usaha ' . $email, $email, password_hash('kata-sandi-uji', PASSWORD_DEFAULT),
            'tenant', 'standar', $until, date('c'), date('c'), date('c')]);
    return (int)$db->lastInsertId();
}
function buat_tenant_belum_verifikasi(PDO $db, string $email): int {
    $db->prepare("INSERT INTO accounts(name,business,email,pass_hash,role,plan,sub_until,created_at,status) VALUES(?,?,?,?,?,?,?,?,?)")
        ->execute(['Uji', 'Usaha ' . $email, $email, password_hash('kata-sandi-uji-panjang', PASSWORD_DEFAULT),
            'tenant', 'plus', date('Y-m-d', strtotime('-1 day')), date('c'), 'active']);
    return (int)$db->lastInsertId();
}
function token_dari_outbox(PDO $db, string $email, string $kind): string {
    $st = $db->prepare("SELECT body FROM email_outbox WHERE recipient=? AND kind=? ORDER BY id DESC LIMIT 1");
    $st->execute([$email, $kind]);
    $rawBody = (string)($st->fetch()['body'] ?? '');
    $body = email_outbox_decrypt_body($rawBody, $kind);
    return preg_match('/#token=([a-f0-9]{64})/', $body, $m) ? $m[1] : '';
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
check('kata sandi voucher dapat disimpan terenkripsi', is_encrypted_secret($encryptedVoucher) && decrypt_secret($encryptedVoucher) === 'KODEUJI1');


// Harga tetap sesuai keputusan Bagus.
check('harga Standar tetap Rp10.000', plan_price('standar') === 10000);
check('harga Plus Remote tetap Rp15.000', plan_price('plus') === 15000);

// Pembayaran QRIS statis kode unik, keputusan Bagus 24 Desember 2026.
check('QR statis terbaca dari konfigurasi aman', qris_static_config()['ready'] === true
    && qris_static_config()['merchant_name'] === 'Vandiza Tech');
check('karantina kode unik 14 hari', qris_code_quarantine_days() === 14);
check('nama pembayar cocok persis dan tertopeng', payer_names_match('Bagus Pratama', 'BAGUS PRATAMA')
    && payer_names_match('Bagus Pratama', 'Bag*** P') === true
    && payer_names_match('Bagus Pratama', 'Siti Aminah') === false);
$accForPay = $db->query("SELECT * FROM accounts WHERE id=$a")->fetch();
$order = create_payment_order($accForPay, 'plus', 1);
check('order Plus Remote total harga ditambah kode unik 1 sampai 999',
    (int)$order['base_amount'] === 15000
    && (int)$order['unique_code'] >= 1 && (int)$order['unique_code'] <= 999
    && (int)$order['amount'] === 15000 + (int)$order['unique_code']
    && (int)$order['amount'] % 1000 === (int)$order['unique_code']
    && $order['status'] === 'pending' && $order['provider'] === 'manual_qris_shopeepay');
$orderAgain = create_payment_order($accForPay, 'plus', 1);
check('anti order ganda memakai order terbuka yang sama', $orderAgain['reference'] === $order['reference']
    && (int)$orderAgain['unique_code'] === (int)$order['unique_code']);
$payTenant2 = buat_tenant($db, 'pay2@test.local', date('Y-m-d', strtotime('+30 days')));
$accPay2 = $db->query("SELECT * FROM accounts WHERE id=$payTenant2")->fetch();
$orderOther = create_payment_order($accPay2, 'plus', 1);
check('kode unik order terbuka lain berbeda', (int)$orderOther['unique_code'] !== (int)$order['unique_code']
    && (int)$orderOther['amount'] !== (int)$order['amount']);
check('setujui tanpa bukti dan nama pembayar ditolak',
    approve_manual_qris($order['reference'], (int)$admin['id'], [
        'merchant_txn_id' => 'TXN-UJI-001', 'matched_amount' => (int)$order['amount'],
        'matched_payer_name' => 'Bagus Pratama', 'matched_paid_at' => date('Y-m-d\TH:i'),
    ])['ok'] === false);
function pasang_bukti_uji(PDO $db, array $order, string $payer, string $isiBukti): string {
    $hash = hash('sha256', $isiBukti);
    $db->prepare("INSERT OR IGNORE INTO payment_proof_hashes(proof_hash,order_id,account_id,created_at) VALUES(?,?,?,?)")
        ->execute([$hash, (int)$order['id'], (int)$order['account_id'], date('c')]);
    $db->prepare("UPDATE payment_orders SET status='awaiting_verification', payer_name=?,
            proof_file='bukti-uji.png', proof_mime='image/png', proof_hash=?, proof_uploaded_at=? WHERE id=?")
        ->execute([$payer, $hash, date('c'), (int)$order['id']]);
    return $hash;
}
$proofHash1 = pasang_bukti_uji($db, $order, 'Bagus Pratama', 'bukti-order-pertama');
$untilBefore = $db->query("SELECT sub_until FROM accounts WHERE id=$a")->fetch()['sub_until'];
$wrongAmount = approve_manual_qris($order['reference'], (int)$admin['id'], [
    'merchant_txn_id' => 'TXN-UJI-001', 'matched_amount' => 15000,
    'matched_payer_name' => 'Bagus Pratama', 'matched_paid_at' => date('Y-m-d\TH:i'),
]);
check('nominal dibulatkan masuk pemeriksaan manual tanpa aktivasi', $wrongAmount['ok'] === false
    && !empty($wrongAmount['manual_review'])
    && payment_order_by_reference($order['reference'])['status'] === 'manual_review'
    && $db->query("SELECT sub_until FROM accounts WHERE id=$a")->fetch()['sub_until'] === $untilBefore);
$paid1 = approve_manual_qris($order['reference'], (int)$admin['id'], [
    'merchant_txn_id' => 'TXN-UJI-001', 'matched_amount' => (int)$order['amount'],
    'matched_payer_name' => 'Bagus Pratama', 'matched_paid_at' => date('Y-m-d\TH:i'),
]);
$until1 = $db->query("SELECT sub_until FROM accounts WHERE id=$a")->fetch()['sub_until'];
$paid2 = approve_manual_qris($order['reference'], (int)$admin['id'], [
    'merchant_txn_id' => 'TXN-UJI-001', 'matched_amount' => (int)$order['amount'],
    'matched_payer_name' => 'Bagus Pratama', 'matched_paid_at' => date('Y-m-d\TH:i'),
]);
$until2 = $db->query("SELECT sub_until FROM accounts WHERE id=$a")->fetch()['sub_until'];
check('setujui QRIS statis idempotent dan masa aktif bertambah sekali',
    $paid1['ok'] && $paid2['ok'] && $until1 === $until2 && $until1 !== $untilBefore
    && payment_order_by_reference($order['reference'])['merchant_txn_id'] === 'TXN-UJI-001');
$planRow = $db->query("SELECT plan,pending_plan,pending_plan_at FROM accounts WHERE id=$a")->fetch();
check('ganti paket di tengah masa aktif menunggu masa lama habis',
    $planRow['plan'] === 'standar' && $planRow['pending_plan'] === 'plus'
    && $planRow['pending_plan_at'] === $untilBefore);
$paidOtherTxn = approve_manual_qris($order['reference'], (int)$admin['id'], [
    'merchant_txn_id' => 'TXN-UJI-LAIN', 'matched_amount' => (int)$order['amount'],
    'matched_payer_name' => 'Bagus Pratama', 'matched_paid_at' => date('Y-m-d\TH:i'),
]);
check('order lunas ditolak disetujui ulang dengan ID merchant lain', $paidOtherTxn['ok'] === false
    && $db->query("SELECT sub_until FROM accounts WHERE id=$a")->fetch()['sub_until'] === $until1);

// Bukti yang sama dan ID transaksi yang sama tidak bisa dipakai order lain.
pasang_bukti_uji($db, $orderOther, 'Bagus Pratama', 'bukti-order-kedua');
$db->prepare("UPDATE payment_orders SET proof_hash=? WHERE id=?")->execute([$proofHash1, (int)$orderOther['id']]);
$reuseProof = approve_manual_qris($orderOther['reference'], (int)$admin['id'], [
    'merchant_txn_id' => 'TXN-UJI-002', 'matched_amount' => (int)$orderOther['amount'],
    'matched_payer_name' => 'Bagus Pratama', 'matched_paid_at' => date('Y-m-d\TH:i'),
]);
check('bukti order lain masuk pemeriksaan manual', $reuseProof['ok'] === false
    && payment_order_by_reference($orderOther['reference'])['status'] === 'manual_review');
$orderReuseTxn = create_payment_order($accPay2, 'standar', 1);
pasang_bukti_uji($db, $orderReuseTxn, 'Siti Aminah', 'bukti-order-ketiga');
$reuseTxn = approve_manual_qris($orderReuseTxn['reference'], (int)$admin['id'], [
    'merchant_txn_id' => 'txn-uji-001', 'matched_amount' => (int)$orderReuseTxn['amount'],
    'matched_payer_name' => 'Siti Aminah', 'matched_paid_at' => date('Y-m-d\TH:i'),
]);
check('ID transaksi merchant tidak bisa dipakai ulang', $reuseTxn['ok'] === false
    && payment_order_by_reference($orderReuseTxn['reference'])['status'] === 'manual_review');
$dupHashBlocked = false;
try {
    $db->prepare("INSERT INTO payment_proof_hashes(proof_hash,order_id,account_id,created_at) VALUES(?,?,?,?)")
        ->execute([$proofHash1, (int)$orderReuseTxn['id'], $payTenant2, date('c')]);
} catch (PDOException $ex) { $dupHashBlocked = true; }
check('hash bukti tercatat permanen satu order', $dupHashBlocked);

// Nama tidak cocok butuh catatan, waktu sebelum order masuk pemeriksaan manual.
$nameMismatch = approve_manual_qris($orderReuseTxn['reference'], (int)$admin['id'], [
    'merchant_txn_id' => 'TXN-UJI-003', 'matched_amount' => (int)$orderReuseTxn['amount'],
    'matched_payer_name' => 'Budi Santoso', 'matched_paid_at' => date('Y-m-d\TH:i'),
]);
check('nama pembayar tidak cocok tanpa catatan masuk pemeriksaan manual', $nameMismatch['ok'] === false
    && payment_order_by_reference($orderReuseTxn['reference'])['status'] === 'manual_review');
$earlyTime = approve_manual_qris($orderReuseTxn['reference'], (int)$admin['id'], [
    'merchant_txn_id' => 'TXN-UJI-003', 'matched_amount' => (int)$orderReuseTxn['amount'],
    'matched_payer_name' => 'Siti Aminah', 'matched_paid_at' => date('Y-m-d\TH:i', time() - 86400),
]);
check('waktu transaksi sebelum order masuk pemeriksaan manual', $earlyTime['ok'] === false
    && payment_order_by_reference($orderReuseTxn['reference'])['status'] === 'manual_review');
$nameWithNote = approve_manual_qris($orderReuseTxn['reference'], (int)$admin['id'], [
    'merchant_txn_id' => 'TXN-UJI-003', 'matched_amount' => (int)$orderReuseTxn['amount'],
    'matched_payer_name' => 'Budi Santoso', 'matched_paid_at' => date('Y-m-d\TH:i'),
    'note' => 'Dibayar suami pelanggan, bukti dan nominal cocok.',
]);
check('nama beda dengan catatan pemeriksaan bisa disetujui teraudit', $nameWithNote['ok'] === true
    && str_contains((string)payment_order_by_reference($orderReuseTxn['reference'])['review_note'], 'Catatan admin'));

// Tolak, kedaluwarsa, dan karantina kode unik.
$orderReject = create_payment_order($accForPay, 'standar', 3);
check('total Standar tiga bulan harga ditambah kode unik',
    (int)$orderReject['amount'] === 30000 + (int)$orderReject['unique_code']);
$reject = reject_payment($orderReject['reference'], (int)$admin['id'], 'Nominal tidak cocok.');
$rejectedRow = payment_order_by_reference($orderReject['reference']);
check('penolakan tercatat dengan alasan dan waktu tutup', $reject['ok']
    && $rejectedRow['status'] === 'rejected' && !empty($rejectedRow['closed_at']));
check('kode order tertutup baru masuk karantina',
    isset(qris_used_unique_codes($db)[(int)$orderReject['unique_code']])
    && isset(qris_used_unique_codes($db)[(int)$order['unique_code']]));
$db->prepare("UPDATE payment_orders SET closed_at=? WHERE id=?")
    ->execute([date('c', time() - 15 * 86400), (int)$orderReject['id']]);
check('kode lepas sesudah karantina lewat',
    !isset(qris_used_unique_codes($db)[(int)$orderReject['unique_code']]));
$usedBefore = qris_used_unique_codes($db, 60000);
$orderAfterQuarantine = create_payment_order($accForPay, 'standar', 6);
check('order baru tidak memakai total terbuka atau karantina untuk harga dasarnya',
    !isset($usedBefore[(int)$orderAfterQuarantine['unique_code']]));
$orderExpire = create_payment_order($accForPay, 'plus', 3);
$db->prepare("UPDATE payment_orders SET expires_at=? WHERE reference=?")
    ->execute([date('c', time() - 60), $orderExpire['reference']]);
expire_payment_orders();
$expiredRow = payment_order_by_reference($orderExpire['reference']);
check('order tanpa bukti kedaluwarsa dan masuk karantina', $expiredRow['status'] === 'expired'
    && !empty($expiredRow['closed_at'])
    && isset(qris_used_unique_codes($db)[(int)$orderExpire['unique_code']]));
$orderAwaiting = create_payment_order($accForPay, 'plus', 6);
pasang_bukti_uji($db, $orderAwaiting, 'Bagus Pratama', 'bukti-menunggu-verifikasi');
$db->prepare("UPDATE payment_orders SET expires_at=? WHERE reference=?")
    ->execute([date('c', time() - 60), $orderAwaiting['reference']]);
expire_payment_orders();
check('order berbukti tidak kedaluwarsa sendiri',
    payment_order_by_reference($orderAwaiting['reference'])['status'] === 'awaiting_verification');

// Race transisi pembayaran. Salinan order lama dari admin yang
// memeriksa bersamaan tidak boleh menimpa order tertutup, dan masa
// aktif tidak boleh bertambah dua kali.
$raceTenantId = buat_tenant($db, 'race@test.local', date('Y-m-d', strtotime('+10 days')));
$accRace = account_by_id_auth($raceTenantId);
$orderRace = create_payment_order($accRace, 'standar', 1);
pasang_bukti_uji($db, $orderRace, 'Bagus Pratama', 'bukti-race-pertama');
$staleAwaiting = payment_order_by_reference($orderRace['reference']);
$racePaid = approve_manual_qris($orderRace['reference'], (int)$admin['id'], [
    'merchant_txn_id' => 'TXN-RACE-001', 'matched_amount' => (int)$orderRace['amount'],
    'matched_payer_name' => 'Bagus Pratama', 'matched_paid_at' => date('Y-m-d\TH:i'),
]);
$raceUntil1 = account_by_id_auth($raceTenantId)['sub_until'];
$flagStale = flag_payment_manual_review($staleAwaiting, (int)$admin['id'],
    ['pemeriksaan bersamaan sesudah lunas']);
check('flag manual review salinan lama tidak menimpa order lunas',
    $racePaid['ok'] && $flagStale['ok'] === false
    && empty($flagStale['manual_review'])
    && payment_order_by_reference($orderRace['reference'])['status'] === 'paid'
    && account_by_id_auth($raceTenantId)['sub_until'] === $raceUntil1);
$rejectPaid = reject_payment($orderRace['reference'], (int)$admin['id'], 'Tolak sesudah lunas.');
check('order lunas tidak bisa ditolak sesudahnya',
    $rejectPaid['ok'] === false
    && payment_order_by_reference($orderRace['reference'])['status'] === 'paid'
    && account_by_id_auth($raceTenantId)['sub_until'] === $raceUntil1);
$racePaidAgain = approve_manual_qris($orderRace['reference'], (int)$admin['id'], [
    'merchant_txn_id' => 'TXN-RACE-001', 'matched_amount' => (int)$orderRace['amount'],
    'matched_payer_name' => 'Bagus Pratama', 'matched_paid_at' => date('Y-m-d\TH:i'),
]);
check('aktivasi kedua sesudah flag dan tolak gagal tidak menambah masa aktif',
    $racePaidAgain['ok']
    && account_by_id_auth($raceTenantId)['sub_until'] === $raceUntil1);

// Bukti diganti di tengah pemeriksaan admin. Snapshot hash dan nama
// pembayar yang diperiksa wajib sama saat pelunasan, bila berubah
// order masuk pemeriksaan manual dan tidak dilunasi.
$orderSnapshot = create_payment_order(account_by_id_auth($raceTenantId), 'plus', 1);
$hashSnapshotAwal = pasang_bukti_uji($db, $orderSnapshot, 'Bagus Pratama', 'bukti-snapshot-awal');
$hashSnapshotBaru = hash('sha256', 'bukti-snapshot-diganti');
$db->prepare("UPDATE payment_orders SET payer_name=?, proof_hash=? WHERE id=?")
    ->execute(['Orang Lain', $hashSnapshotBaru, (int)$orderSnapshot['id']]);
$snapshotConflict = mark_payment_paid($orderSnapshot['reference'],
    'manual_qris_shopeepay', 'merchant:TXN-RACE-002', [
        'expected_proof_hash' => $hashSnapshotAwal,
        'expected_payer_name' => 'Bagus Pratama',
        'merchant_txn_id' => 'TXN-RACE-002',
        'matched_amount' => (int)$orderSnapshot['amount'],
        'matched_payer_name' => 'Bagus Pratama',
        'matched_paid_at' => date('c'),
        'reviewed_by' => (int)$admin['id'],
    ]);
check('bukti berubah sesudah diperiksa menolak pelunasan snapshot lama',
    $snapshotConflict['ok'] === false
    && ($snapshotConflict['conflict'] ?? '') === 'proof_changed'
    && payment_order_by_reference($orderSnapshot['reference'])['status'] === 'awaiting_verification'
    && account_by_id_auth($raceTenantId)['sub_until'] === $raceUntil1);
$db->prepare("INSERT INTO payment_proof_hashes(proof_hash,order_id,account_id,created_at) VALUES(?,?,?,?)")
    ->execute([$hashSnapshotBaru, (int)$orderSnapshot['id'], $raceTenantId, date('c')]);
$snapshotManual = approve_manual_qris($orderSnapshot['reference'], (int)$admin['id'], [
    'merchant_txn_id' => 'TXN-RACE-002', 'matched_amount' => (int)$orderSnapshot['amount'],
    'matched_payer_name' => 'Bagus Pratama', 'matched_paid_at' => date('Y-m-d\TH:i'),
]);
$staleManual = payment_order_by_reference($orderSnapshot['reference']);
$snapshotPaid = approve_manual_qris($orderSnapshot['reference'], (int)$admin['id'], [
    'merchant_txn_id' => 'TXN-RACE-002', 'matched_amount' => (int)$orderSnapshot['amount'],
    'matched_payer_name' => 'Orang Lain', 'matched_paid_at' => date('Y-m-d\TH:i'),
]);
$raceUntil2 = account_by_id_auth($raceTenantId)['sub_until'];
$flagStaleManual = flag_payment_manual_review($staleManual, (int)$admin['id'],
    ['flag bersamaan sesudah lunas']);
check('manual review lalu lunas tidak bisa dibuka lagi oleh flag lama',
    $snapshotManual['ok'] === false && !empty($snapshotManual['manual_review'])
    && $snapshotPaid['ok'] && $raceUntil2 !== $raceUntil1
    && $flagStaleManual['ok'] === false
    && payment_order_by_reference($orderSnapshot['reference'])['status'] === 'paid'
    && account_by_id_auth($raceTenantId)['sub_until'] === $raceUntil2);

// Order ditolak dan kedaluwarsa tidak bisa dibuka lagi transisi lain.
$orderRaceReject = create_payment_order(account_by_id_auth($raceTenantId), 'standar', 2);
pasang_bukti_uji($db, $orderRaceReject, 'Bagus Pratama', 'bukti-race-ditolak');
$staleReject = payment_order_by_reference($orderRaceReject['reference']);
$raceReject = reject_payment($orderRaceReject['reference'], (int)$admin['id'], 'Bukti tidak cocok.');
$flagRejected = flag_payment_manual_review($staleReject, (int)$admin['id'], ['buka lagi']);
$approveRejected = approve_manual_qris($orderRaceReject['reference'], (int)$admin['id'], [
    'merchant_txn_id' => 'TXN-RACE-003', 'matched_amount' => (int)$orderRaceReject['amount'],
    'matched_payer_name' => 'Bagus Pratama', 'matched_paid_at' => date('Y-m-d\TH:i'),
]);
$rejectAgain = reject_payment($orderRaceReject['reference'], (int)$admin['id'], 'Tolak lagi.');
check('order ditolak tidak bisa dibuka disetujui atau ditolak lagi',
    $raceReject['ok'] && $flagRejected['ok'] === false
    && $approveRejected['ok'] === false && $rejectAgain['ok'] === false
    && payment_order_by_reference($orderRaceReject['reference'])['status'] === 'rejected'
    && account_by_id_auth($raceTenantId)['sub_until'] === $raceUntil2);
$flagExpired = flag_payment_manual_review($expiredRow, (int)$admin['id'], ['buka lagi']);
check('order kedaluwarsa tidak bisa masuk pemeriksaan manual',
    $flagExpired['ok'] === false
    && payment_order_by_reference($orderExpire['reference'])['status'] === 'expired');
$auditActions = array_column($db->query("SELECT action FROM audit_log WHERE action LIKE 'payment_%'")->fetchAll(), 'action');
check('langkah pembayaran teraudit', in_array('payment_order', $auditActions, true)
    && in_array('payment_manual_review', $auditActions, true)
    && in_array('payment_paid', $auditActions, true)
    && in_array('payment_rejected', $auditActions, true)
    && in_array('payment_expired', $auditActions, true));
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
check('script firewall VPN memakai address-list bukan src-address daftar koma',
    str_contains($scriptA, 'src-address-list="vandiza-mikhmon-api"')
    && str_contains($scriptA, 'list="vandiza-mikhmon-api" address="10.77.0.3"')
    && !str_contains($scriptA, 'src-address="10.77.0.2,'));
check('script VPN memastikan service api port tenant dan winbox tanpa menimpa port kustom',
    str_contains($scriptA, 'set [find name="api"] port=1011 disabled=no')
    && str_contains($scriptA, 'set [find name="winbox"] disabled=no')
    && !str_contains($scriptA, 'set [find name="winbox"] port=')
    && str_contains($scriptA, 'dst-port=[/ip service get [/ip service find name="winbox"] port]'));
check('script VPN tidak memakai variabel local lintas baris terminal',
    !str_contains($scriptA, ':local winboxPort') && !str_contains($scriptA, '$winboxPort'));
check('script VPN menggabung batasan address service tanpa menghapus lama',
    str_contains($scriptA, 'foreach need in={"10.77.0.2";"10.77.0.3";')
    && str_contains($scriptA, 'address=$addr'));
check('script VPN memperbaiki route dan address yang sudah ada',
    str_contains($scriptA, 'set [find dst-address="10.77.0.0/16" comment="Vandiza Mikhmon"] gateway="vandiza-mikhmon" distance=1 disabled=no')
    && str_contains($scriptA, 'disabled=no comment="Vandiza Mikhmon"'));
check('script firewall VPN aman urutan apa pun, Drop tidak match API Winbox established',
    !preg_match('/(?<![a-z])move \[find comment="Vandiza Mikhmon/', $scriptA)
    && !str_contains($scriptA, 'place-before=0')
    && str_contains($scriptA, 'remove [find comment="Vandiza Mikhmon Drop"]')
    && str_contains($scriptA, 'action=drop protocol=tcp connection-state=new,invalid dst-port=$ranges')
    && str_contains($scriptA, ':local p2 1011')
    && str_contains($scriptA, 'action=drop protocol=!tcp connection-state=new,invalid')
    && str_contains($scriptA, 'dst-port=1011 src-address-list="!vandiza-mikhmon-api"')
    && str_contains($scriptA, 'src-address-list="!vandiza-mikhmon-winbox"')
    && str_contains($scriptA, 'action=accept protocol=tcp dst-port=1011 src-address-list="vandiza-mikhmon-api"')
    && str_contains($scriptA, 'action=accept connection-state=established,related'));
check('script VPN menghapus hanya aturan comment sendiri sebelum tambah ulang',
    substr_count($scriptA, 'remove [find comment="Vandiza Mikhmon') === 10
    && !str_contains($scriptA, 'remove [find chain='));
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
$allocAActive = vpn_allocation($a);
$keputusanSendiri = vpn_router_host_decision($allocAActive, $allocA['router_ip'], 'nyata');
check('IP VPN router sendiri diterima dan otomatis mode VPN',
    $keputusanSendiri['ok'] && $keputusanSendiri['mode'] === 'vpn'
    && $keputusanSendiri['host'] === $allocA['router_ip'] && $keputusanSendiri['api_port'] === 1011);
$keputusanKosong = vpn_router_host_decision($allocAActive, '', 'vpn');
check('mode VPN alamat kosong memakai alokasi sendiri',
    $keputusanKosong['ok'] && $keputusanKosong['host'] === $allocA['router_ip']);
$keputusanTenantLain = vpn_router_host_decision($allocAActive, $allocC['router_ip'], 'vpn');
check('IP VPN tenant lain ditolak demi isolasi',
    !$keputusanTenantLain['ok'] && str_contains($keputusanTenantLain['message'], 'bukan alamat router Anda'));
foreach (['10.77.0.1', '10.77.0.2', '10.77.0.3', $allocA['owner_ip']] as $alamatTerlarang) {
    $keputusanTerlarang = vpn_router_host_decision($allocAActive, $alamatTerlarang, 'nyata');
    check("alamat VPN terlarang $alamatTerlarang ditolak", !$keputusanTerlarang['ok']);
}
$keputusanTanpaAlokasi = vpn_router_host_decision(null, $allocA['router_ip'], 'nyata');
check('IP VPN tanpa alokasi sendiri ditolak', !$keputusanTanpaAlokasi['ok']);
$keputusanPublik = vpn_router_host_decision($allocAActive, '203.0.113.10', 'nyata');
check('alamat publik tanpa VPN tetap mode nyata',
    $keputusanPublik['ok'] && $keputusanPublik['mode'] === 'nyata' && $keputusanPublik['host'] === '203.0.113.10');

// Regresi screenshot 1 Januari 2027: router peer generation 1 sudah
// dicabut, lalu Buat VPN memilih generation 1 lagi dan menabrak
// UNIQUE(account_id,kind,generation) sampai SQL mentah tampil.
$db->prepare("INSERT INTO vpn_peers(account_id,kind,protocol,address,generation,status,created_at,updated_at,revoked_at)
    VALUES(?,?,?,?,?,'revoked',?,?,?)")
    ->execute([$tenantC, 'router', 'wireguard', $allocC['router_ip'], 1,
        date('c'), date('c'), date('c')]);
$db->prepare("UPDATE vpn_allocations SET status='revoked' WHERE account_id=?")
    ->execute([$tenantC]);
check('peer router dicabut tidak dianggap peer aktif',
    vpn_peer($tenantC, 'router') === null
    && (int)vpn_latest_peer($tenantC, 'router')['generation'] === 1);
$reservasiRouter = vpn_reserve_peer($tenantC, 'router', 'wireguard', $allocC['router_ip']);
check('buat ulang sesudah dicabut memakai generation berikutnya',
    (int)$reservasiRouter['generation'] === 2
    && $reservasiRouter['status'] === 'pending'
    && vpn_peer($tenantC, 'router') === null);
$dbKedua = new PDO('sqlite:' . $tmp . '/central.sqlite');
$dbKedua->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$dbKedua->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
$dbKedua->exec('PRAGMA busy_timeout=10000');
$reservasiBersamaanDitolak = false;
try {
    vpn_reserve_peer($tenantC, 'router', 'wireguard', $allocC['router_ip'], $dbKedua);
} catch (RuntimeException $ex) {
    $reservasiBersamaanDitolak = str_contains($ex->getMessage(), 'VPN sedang dibuat')
        && !str_contains($ex->getMessage(), 'SQLSTATE');
}
check('reservasi VPN bersamaan ditolak ramah tanpa generation ganda',
    $reservasiBersamaanDitolak
    && (int)$db->query("SELECT COUNT(*) c FROM vpn_peers
        WHERE account_id=$tenantC AND kind='router' AND status='pending'")->fetch()['c'] === 1);
vpn_fail_reserved_peer((int)$reservasiRouter['id']);
$reservasiRouterBaru = vpn_reserve_peer($tenantC, 'router', 'wireguard', $allocC['router_ip']);
check('generation reservasi gagal tidak dipakai ulang',
    (int)$reservasiRouterBaru['generation'] === 3);
$peerRouterBaru = vpn_activate_reserved_peer($reservasiRouterBaru, [
    'private_key' => 'private-c-baru',
    'preshared_key' => 'psk-c-baru',
    'public_key' => str_repeat('C', 43) . '=',
    'hub_public_key' => str_repeat('B', 43) . '=',
], 100);
check('peer buat ulang aktif dan alokasi hidup lagi',
    (int)$peerRouterBaru['generation'] === 3
    && $peerRouterBaru['status'] === 'active'
    && vpn_allocation($tenantC)['status'] === 'active'
    && (int)$db->query("SELECT COUNT(*) c FROM vpn_peers
        WHERE account_id=$tenantC AND kind='router' AND status='revoked'")->fetch()['c'] === 2);
$db->prepare("INSERT INTO vpn_peers(account_id,kind,protocol,address,generation,status,created_at,updated_at,revoked_at)
    VALUES(?,?,?,?,?,'revoked',?,?,?)")
    ->execute([$tenantC, 'owner', 'wireguard', $allocC['owner_ip'], 1,
        date('c'), date('c'), date('c')]);
$reservasiOwner = vpn_reserve_peer($tenantC, 'owner', 'wireguard', $allocC['owner_ip']);
check('owner buat ulang sesudah dicabut memakai generation berikutnya',
    (int)$reservasiOwner['generation'] === 2);
vpn_fail_reserved_peer((int)$reservasiOwner['id']);
$db->prepare("INSERT INTO vpn_peers(account_id,kind,protocol,address,generation,status,created_at,updated_at)
    VALUES(?,?,?,?,?,'pending',?,?)")
    ->execute([$tenantC, 'owner', 'wireguard', $allocC['owner_ip'], 3,
        date('c', time() - 121), date('c', time() - 121)]);
$reservasiOwnerBaru = vpn_reserve_peer($tenantC, 'owner', 'wireguard', $allocC['owner_ip']);
check('reservasi pending basi dicabut dan generation tetap naik',
    (int)$reservasiOwnerBaru['generation'] === 4
    && $db->query("SELECT status FROM vpn_peers
        WHERE account_id=$tenantC AND kind='owner' AND generation=3")->fetch()['status'] === 'revoked');
vpn_fail_reserved_peer((int)$reservasiOwnerBaru['id']);
$pesanSqlRamah = vpn_friendly_error_message(new PDOException(
    'SQLSTATE[23000]: Integrity constraint violation: 19 UNIQUE constraint failed: vpn_peers.account_id'));
$pesanAgentRamah = vpn_friendly_error_message(new RuntimeException(
    'Agent VPN tidak terjangkau: Failed to connect to 127.0.0.1 port 8797'));
check('error VPN ke pengguna tidak memuat SQL atau alamat agent mentah',
    !str_contains($pesanSqlRamah, 'SQLSTATE')
    && !str_contains($pesanSqlRamah, 'vpn_peers')
    && !str_contains($pesanAgentRamah, '127.0.0.1')
    && str_contains($pesanAgentRamah, 'belum bisa dihubungi'));


// Area operator setara Mikhmon asli.
$profileCols = array_column($dba->query("PRAGMA table_info(profiles)")->fetchAll(), 'name');
check('profil punya selling price expired burst quota lock server',
    count(array_intersect(['selling_price','expired_mode','burst_limit','quota_bytes','lock_server'], $profileCols)) === 5);
$userCols = array_column($dba->query("PRAGMA table_info(hotspot_users)")->fetchAll(), 'name');
check('user punya server disable limit MAC batch',
    count(array_intersect(['server','disabled','limit_bytes','mac_address','batch'], $userCols)) === 5);
$snapshot = op_sim_snapshot($dba, $dba->query("SELECT * FROM routers LIMIT 1")->fetch());
check('snapshot simulasi tanpa data tidak mengarang user demo',
    $snapshot['active'] === [] && $snapshot['hosts'] === [] && $snapshot['logs'] === []
    && $snapshot['leases'] === [] && $snapshot['bindings'] === []
    && !str_contains(json_encode($snapshot), 'demo-'));
$emptySnap = op_empty_snapshot();
check('tanpa router snapshot kosong jujur',
    $emptySnap['active'] === [] && $emptySnap['resource'] === []
    && str_contains($emptySnap['message'], 'Belum ada router'));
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


// Verifikasi email pendaftaran dan keamanan reset serta sesi.
$belumId = buat_tenant_belum_verifikasi($db, 'belum@test.local');
$belum = account_by_id_auth($belumId);
check('akun baru belum terverifikasi dan trial belum mulai',
    !account_email_verified($belum) && empty($belum['trial_started_at'])
    && strtotime($belum['sub_until']) < strtotime(date('Y-m-d')));
check('belum terverifikasi tidak bisa membuat order pembayaran',
    !empty(create_payment_order($belum, 'plus', 1)['error'])
    && (int)$db->query("SELECT COUNT(*) c FROM payment_orders WHERE account_id=$belumId")->fetch()['c'] === 0);
$db->prepare("INSERT INTO payment_orders(account_id,reference,plan,amount,base_amount,unique_code,months,provider,status,created_at,updated_at)
    VALUES(?,?,?,?,?,?,?,?,?,?,?)")
    ->execute([$belumId, 'MIK-TEST-BELUM', 'plus', 15123, 15000, 123, 1,
        'manual_qris_shopeepay', 'pending', date('c'), date('c')]);
check('belum terverifikasi tidak bisa unggah bukti pembayaran',
    upload_payment_proof('MIK-TEST-BELUM', $belumId, [], 'Penguji')['ok'] === false);
check('order lama belum terverifikasi tidak bisa dilunasi',
    mark_payment_paid('MIK-TEST-BELUM', 'manual_qris_shopeepay', 'merchant:TXN-BELUM',
        ['merchant_txn_id' => 'TXN-BELUM'])['ok'] === false
    && payment_order_by_reference('MIK-TEST-BELUM')['status'] === 'pending');
$vpnDitolak = false;
try { vpn_provision($belum, 'router', 'wireguard', 8728); }
catch (RuntimeException $ex) { $vpnDitolak = str_contains($ex->getMessage(), 'Verifikasi email'); }
check('belum terverifikasi tidak bisa membuat VPN', $vpnDitolak
    && vpn_subscription_active($belum) === false);
check('sinkronisasi router akun belum terverifikasi diblokir tanpa gagal',
    process_sync_jobs_for_tenant($belumId)['blocked'] === 1);
check('status admin belum verifikasi email dibedakan dari trial',
    customer_status(customer_by_id($belumId))['key'] === 'belum_verifikasi');

check('terbitkan token verifikasi', issue_email_verification($belum, 'uji'));
$verifToken = token_dari_outbox($db, 'belum@test.local', 'email_verification');
$verifRow = $db->query("SELECT * FROM email_verifications WHERE account_id=$belumId ORDER BY id DESC LIMIT 1")->fetch();
check('token verifikasi hanya hash yang disimpan dan tautan memakai fragment',
    $verifToken !== '' && $verifRow['token_hash'] === hash('sha256', $verifToken)
    && $verifRow['token_hash'] !== $verifToken
    && (int)$verifRow['expires_at'] > time() + 23 * 3600);
check('kirim ulang verifikasi langsung ditahan jeda',
    request_email_verification_resend('belum@test.local', '198.51.100.10') === false);
$db->prepare("UPDATE email_verifications SET created_at=? WHERE account_id=?")
    ->execute([date('c', time() - 120), $belumId]);
check('kirim ulang verifikasi sesudah jeda menerbitkan token baru',
    request_email_verification_resend('belum@test.local', '198.51.100.10') === true);
$verifTokenBaru = token_dari_outbox($db, 'belum@test.local', 'email_verification');
check('token verifikasi lama gugur sesudah kirim ulang',
    $verifTokenBaru !== '' && $verifTokenBaru !== $verifToken
    && consume_email_verification($verifToken)['ok'] === false);
$verifHasil = consume_email_verification($verifTokenBaru);
$belumSesudah = account_by_id_auth($belumId);
check('verifikasi memulai trial gratis full 1 bulan sejak hari verifikasi',
    $verifHasil['ok'] && $verifHasil['trial_started']
    && !empty($belumSesudah['email_verified_at']) && !empty($belumSesudah['trial_started_at'])
    && $belumSesudah['sub_until'] === trial_until_date());
check('token verifikasi tidak bisa dipakai dua kali',
    consume_email_verification($verifTokenBaru)['ok'] === false);
$outboxVerif = $db->query("SELECT COUNT(*) c FROM email_outbox WHERE recipient='belum@test.local'
    AND kind='email_verification' AND status IN ('pending','failed') AND body LIKE '%#token=%'")->fetch()['c'];
check('isi email verifikasi pending dihapus sesudah token terpakai', (int)$outboxVerif === 0);
check('kirim ulang untuk email tidak terdaftar tidak menerbitkan apa pun',
    request_email_verification_resend('tidak-ada@test.local', '198.51.100.11') === false);
check('kirim ulang untuk email sudah terverifikasi tidak menerbitkan apa pun',
    request_email_verification_resend('belum@test.local', '198.51.100.12') === false);

// Batas laju kirim ulang per email.
$rateId = buat_tenant_belum_verifikasi($db, 'rate@test.local');
$rateHasil = [];
for ($i = 0; $i < 4; $i++) {
    $rateHasil[] = request_email_verification_resend('rate@test.local', '198.51.100.' . (20 + $i));
    $db->prepare("UPDATE email_verifications SET created_at=? WHERE account_id=?")
        ->execute([date('c', time() - 120), $rateId]);
}
check('kirim ulang verifikasi dibatasi 3 kali per jam per email',
    $rateHasil === [true, true, true, false]);

// Token kedaluwarsa dan pembersihan outbox sensitif.
$expId = buat_tenant_belum_verifikasi($db, 'kedaluwarsa-token@test.local');
issue_email_verification(account_by_id_auth($expId), 'uji');
$expToken = token_dari_outbox($db, 'kedaluwarsa-token@test.local', 'email_verification');
$db->prepare("UPDATE email_verifications SET expires_at=? WHERE account_id=?")
    ->execute([time() - 60, $expId]);
$db->prepare("UPDATE email_outbox SET sensitive_expires_at=? WHERE recipient='kedaluwarsa-token@test.local' AND kind='email_verification'")
    ->execute([time() - 60]);
check('token verifikasi kedaluwarsa ditolak', consume_email_verification($expToken)['ok'] === false);
purge_sensitive_email_outbox();
$expOutbox = $db->query("SELECT status, body FROM email_outbox WHERE recipient='kedaluwarsa-token@test.local'
    AND kind='email_verification' ORDER BY id DESC LIMIT 1")->fetch();
check('outbox token kedaluwarsa dimatikan dan isinya dihapus',
    $expOutbox['status'] === 'dead' && !str_contains($expOutbox['body'], $expToken));
$db->prepare("INSERT INTO email_outbox(recipient,subject,body,status,available_at,created_at,sent_at,kind,sensitive_expires_at)
    VALUES(?,?,?,?,?,?,?,?,?)")
    ->execute(['terkirim@test.local', 'Reset kata sandi Mikhmon', 'tautan #token=' . str_repeat('a', 64),
        'sent', time(), date('c'), date('c'), 'password_reset', time() + 1800]);
purge_sensitive_email_outbox();
$sentOutbox = $db->query("SELECT body FROM email_outbox WHERE recipient='terkirim@test.local'")->fetch();
check('isi email bertoken yang sudah terkirim dihapus dari outbox',
    !str_contains($sentOutbox['body'], str_repeat('a', 64)));

// Pendaftaran duplikat memberi tahu pemilik email tanpa akun baru.
$dupOutboxSebelum = (int)$db->query("SELECT COUNT(*) c FROM email_outbox WHERE recipient='a@test.local'")->fetch()['c'];
notify_duplicate_registration(account_by_id_auth($a), '198.51.100.30');
$dupMail = $db->query("SELECT body FROM email_outbox WHERE recipient='a@test.local' ORDER BY id DESC LIMIT 1")->fetch();
check('pendaftaran duplikat memberi tahu pemilik email tanpa token',
    (int)$db->query("SELECT COUNT(*) c FROM email_outbox WHERE recipient='a@test.local'")->fetch()['c'] === $dupOutboxSebelum + 1
    && str_contains($dupMail['body'], 'Tidak ada akun baru')
    && !str_contains($dupMail['body'], '#token='));

// Reset kata sandi, pencabutan sesi, dan verifikasi sekalian.
$resetId = buat_tenant_belum_verifikasi($db, 'reset-belum@test.local');
check('reset untuk email tidak terdaftar tidak menerbitkan apa pun',
    request_password_reset('tidak-ada-reset@test.local', '198.51.100.40') === false);
check('reset untuk akun belum terverifikasi diterbitkan',
    request_password_reset('reset-belum@test.local', '198.51.100.40') === true);
$resetToken = token_dari_outbox($db, 'reset-belum@test.local', 'password_reset');
$resetRow = $db->query("SELECT * FROM password_resets WHERE account_id=$resetId ORDER BY id DESC LIMIT 1")->fetch();
check('token reset hash saja, fragment, dan berlaku 30 menit',
    $resetToken !== '' && $resetRow['token_hash'] === hash('sha256', $resetToken)
    && (int)$resetRow['expires_at'] <= time() + 1800
    && (int)$resetRow['expires_at'] > time() + 1500);
$versiSebelumReset = (int)account_by_id_auth($resetId)['session_version'];
$resetHasil = consume_password_reset($resetToken, 'kata-sandi-baru-panjang');
$resetSesudah = account_by_id_auth($resetId);
check('reset mengganti kata sandi, mencabut sesi lain, memverifikasi, dan memulai trial',
    $resetHasil['ok'] && password_verify('kata-sandi-baru-panjang', $resetSesudah['pass_hash'])
    && (int)$resetSesudah['session_version'] === $versiSebelumReset + 1
    && !empty($resetSesudah['email_verified_at']) && !empty($resetSesudah['trial_started_at'])
    && $resetSesudah['sub_until'] === trial_until_date());
check('token reset tidak bisa dipakai dua kali',
    consume_password_reset($resetToken, 'kata-sandi-lain-panjang')['ok'] === false);
$outboxReset = $db->query("SELECT COUNT(*) c FROM email_outbox WHERE recipient='reset-belum@test.local'
    AND kind='password_reset' AND status IN ('pending','failed') AND body LIKE '%#token=%'")->fetch()['c'];
check('isi email reset pending dihapus sesudah token terpakai', (int)$outboxReset === 0);

// Ganti kata sandi mencabut sesi lain dan menggugurkan token reset lama.
issue_password_reset(account_by_id_auth($resetId));
$resetTokenLama = token_dari_outbox($db, 'reset-belum@test.local', 'password_reset');
$versiSebelumGanti = (int)account_by_id_auth($resetId)['session_version'];
$versiBaru = change_account_password($resetId, 'kata-sandi-ganti-panjang');
check('ganti kata sandi menaikkan versi sesi',
    $versiBaru === $versiSebelumGanti + 1
    && (int)account_by_id_auth($resetId)['session_version'] === $versiBaru);
check('token reset lama gugur sesudah kata sandi diganti',
    consume_password_reset($resetTokenLama, 'kata-sandi-lain-panjang')['ok'] === false);

// Base URL production terkunci, header Host tidak dipakai.
putenv('MIKHMON_ENV=production');
putenv('MIKHMON_BASE_URL=https://penyerang.example');
$_SERVER['HTTP_HOST'] = 'penyerang.example';
$baseDitolak = false;
try { public_base_url(); } catch (RuntimeException $ex) { $baseDitolak = true; }
putenv('MIKHMON_BASE_URL=https://mikhmon.vandiza.com');
check('base URL production menolak domain lain dan mengabaikan header Host',
    $baseDitolak && public_base_url() === 'https://mikhmon.vandiza.com');
putenv('MIKHMON_ENV=testing');
putenv('MIKHMON_BASE_URL=');
unset($_SERVER['HTTP_HOST']);


// Manajemen Pelanggan admin.
$trialId = buat_tenant($db, 'trial@test.local', date('Y-m-d', strtotime('+5 days')));
$paidId = buat_tenant($db, 'paid@test.local', date('Y-m-d', strtotime('+40 days')));
$soonId = buat_tenant($db, 'soon@test.local', date('Y-m-d', strtotime('+3 days')));
$expiredId = buat_tenant($db, 'expired@test.local', date('Y-m-d', strtotime('-2 days')));
foreach ([$paidId, $soonId] as $pid) {
    $db->prepare("INSERT INTO payment_orders(account_id,reference,plan,amount,months,provider,status,paid_at,created_at,updated_at) VALUES(?,?,?,?,1,'manual_qris_shopeepay','paid',?,?,?)")
        ->execute([$pid, 'MIK-TEST-' . $pid, 'standar', 10123, date('c'), date('c'), date('c')]);
}
$db->prepare("INSERT INTO payment_orders(account_id,reference,plan,amount,months,provider,status,created_at,updated_at) VALUES(?,?,?,?,1,'manual_qris_shopeepay','awaiting_verification',?,?)")
    ->execute([$trialId, 'MIK-TEST-WAIT', 'standar', 10456, date('c'), date('c')]);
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
$adminVerifId = buat_tenant_belum_verifikasi($db, 'admin-verif@test.local');
$adminVerif = admin_send_customer_verification($adminVerifId, (int)$admin['id']);
$adminVerifMail = $db->query("SELECT COUNT(*) c FROM email_outbox WHERE recipient='admin-verif@test.local' AND kind='email_verification'")->fetch()['c'];
check('admin kirim tautan verifikasi email', $adminVerif['ok'] && (int)$adminVerifMail === 1
    && customer_status(customer_by_id($adminVerifId))['key'] === 'belum_verifikasi');
check('ringkasan dan filter belum verifikasi email bekerja',
    customer_summary()['belum_verifikasi'] >= 1
    && customer_list('admin-verif@test', 'belum_verifikasi', '', 1)['total'] === 1);
$expire = admin_expire_customer($soonId, (int)$admin['id']);
check('tandai kedaluwarsa dari detail', $expire['ok'] && customer_status(customer_by_id($soonId))['key'] === 'kedaluwarsa');



// Gerbang trusted proxy, rate limit endpoint mahal, dan pengerasan admin.
putenv('MIKHMON_TRUSTED_PROXIES=172.30.77.1/32,127.0.0.1/32,::1/128');
$_SERVER['REMOTE_ADDR'] = '203.0.113.9';
$_SERVER['HTTP_X_FORWARDED_FOR'] = '198.51.100.7';
$_SERVER['HTTP_X_FORWARDED_PROTO'] = 'https';
unset($_SERVER['HTTPS']);
check('proxy tidak tepercaya tidak bisa memalsukan IP klien dan HTTPS',
    client_ip() === '203.0.113.9' && request_is_https() === false);
$_SERVER['REMOTE_ADDR'] = '172.30.77.1';
check('gateway Caddy tepercaya meneruskan IP klien dan HTTPS',
    client_ip() === '198.51.100.7' && request_is_https() === true);
$_SERVER['HTTP_X_FORWARDED_FOR'] = '1.2.3.4, 198.51.100.7';
check('alamat palsu di kiri rantai forwarded diabaikan',
    client_ip() === '198.51.100.7');
$_SERVER['HTTP_X_FORWARDED_FOR'] = '198.51.100.7, 127.0.0.1';
check('rantai proxy tepercaya dibaca sampai klien pertama',
    client_ip() === '198.51.100.7');
$_SERVER['HTTP_X_FORWARDED_FOR'] = 'bukan-ip';
check('header forwarded rusak jatuh ke alamat TCP langsung',
    client_ip() === '172.30.77.1');
$_SERVER['HTTP_X_FORWARDED_FOR'] = '198.51.100.7';

$bucketUji = 'uji-batas-' . bin2hex(random_bytes(4));
check('rate limit atomik menolak sesudah batas',
    rate_limit_allow([[$bucketUji, 2, 3600]])
    && rate_limit_allow([[$bucketUji, 2, 3600]])
    && !rate_limit_allow([[$bucketUji, 2, 3600]]));
$bucketBobot = 'uji-bobot-' . bin2hex(random_bytes(4));
check('rate limit berbobot untuk jumlah voucher',
    rate_limit_allow([[$bucketBobot, 10, 3600, 7]])
    && !rate_limit_allow([[$bucketBobot, 10, 3600, 4]])
    && rate_limit_allow([[$bucketBobot, 10, 3600, 3]]));
check('rate limit endpoint mahal per akun dan IP',
    expensive_rate_allow('uji-mahal', 424242, 1, 3600, 10, 3600)
    && !expensive_rate_allow('uji-mahal', 424242, 1, 3600, 10, 3600));

check('generate voucher dibatasi jumlah voucher per jam',
    generate_voucher_rate_allow(987654, 15000)
    && !generate_voucher_rate_allow(987654, 1));

$_SESSION = [];
$adminSegar = account_by_id_auth((int)$admin['id']);
check('konfirmasi kata sandi admin salah ditolak',
    !admin_step_up_confirm($adminSegar, 'kata-sandi-salah-panjang')
    && !admin_step_up_fresh($adminSegar));
check('konfirmasi kata sandi admin membuka jendela aksi sensitif',
    admin_step_up_confirm($adminSegar, 'kata-sandi-admin-uji-panjang')
    && admin_step_up_fresh($adminSegar));
$_SESSION['admin_step_up_until'] = time() - 1;
check('jendela konfirmasi admin kedaluwarsa',
    !admin_step_up_fresh($adminSegar));
check('faktor kedua admin mode off darurat siap',
    admin_access_mode() === 'off' && admin_second_factor_ready()
    && admin_second_factor_satisfied($adminSegar));

$versiSebelumSuspend = (int)customer_by_id($paidId)['session_version'];
admin_set_customer_suspend($paidId, true, (int)$admin['id']);
check('suspend mencabut sesi berjalan lewat versi sesi',
    (int)customer_by_id($paidId)['session_version'] === $versiSebelumSuspend + 1
    && customer_by_id($paidId)['status'] === 'suspended');
admin_set_customer_suspend($paidId, false, (int)$admin['id']);
check('aktifkan kembali tidak menghidupkan sesi lama',
    (int)customer_by_id($paidId)['session_version'] === $versiSebelumSuspend + 1
    && customer_by_id($paidId)['status'] === 'active');

$godKey1 = base64_encode(str_repeat("\x01", 32));
$godKey2 = base64_encode(str_repeat("\x02", 32));
$godSidik1 = vpn_public_key_fingerprint($godKey1);
check('sidik kunci god berbentuk SHA-256 berkelompok',
    strlen($godSidik1) === 79 && str_contains($godSidik1, ':'));
$godPending = false;
try { vpn_set_god_public_key($godKey1, (int)$admin['id']); }
catch (Throwable $ex) { $godPending = true; }
$auditGod = $db->query("SELECT detail FROM audit_log WHERE action='vpn_god_rotate_pending' ORDER BY id DESC LIMIT 1")->fetch();
check('rotasi god tanpa agent teraudit sidik lama dan baru',
    $godPending && $auditGod && str_contains((string)$auditGod['detail'], 'sidik lama belum ada')
    && str_contains((string)$auditGod['detail'], 'sidik baru ' . $godSidik1));
$godSamaDitolak = false;
try { vpn_set_god_public_key($godKey1, (int)$admin['id']); }
catch (InvalidArgumentException $ex) { $godSamaDitolak = true; }
check('rotasi god dengan kunci yang sama ditolak', $godSamaDitolak);
try { vpn_set_god_public_key($godKey2, (int)$admin['id']); } catch (Throwable $ex) {}
$auditGod2 = $db->query("SELECT detail FROM audit_log WHERE action='vpn_god_rotate_pending' ORDER BY id DESC LIMIT 1")->fetch();
check('rotasi god kedua mencatat sidik lama dan baru',
    $auditGod2 && str_contains((string)$auditGod2['detail'], 'sidik lama ' . $godSidik1)
    && str_contains((string)$auditGod2['detail'], 'sidik baru ' . vpn_public_key_fingerprint($godKey2)));
$db->exec("UPDATE vpn_peers SET status='revoked', revoked_at='" . date('c')
    . "' WHERE account_id=0 AND kind='god' AND status IN ('active','frozen')");
$godKey3 = base64_encode(str_repeat("\x03", 32));
try { vpn_set_god_public_key($godKey3, (int)$admin['id']); } catch (Throwable $ex) {}
check('god buat ulang sesudah dicabut memakai generation berikutnya',
    (int)vpn_latest_peer(0, 'god')['generation'] === 3
    && vpn_peer(0, 'god')['public_key'] === $godKey3);

// Rotasi admin lewat environment tidak meninggalkan admin lama.
$adminLamaId = (int)$admin['id'];
$versiAdminLama = (int)account_by_id_auth($adminLamaId)['session_version'];
putenv('MIKHMON_ADMIN_EMAIL=admin-baru@test.local');
putenv('MIKHMON_ADMIN_PASSWORD=kata-sandi-admin-baru-panjang');
ensure_admin_from_env($db);
$adminLama = account_by_id_auth($adminLamaId);
$adminBaru = account_by_email('admin-baru@test.local');
check('rotasi email admin menonaktifkan admin lama',
    $adminBaru && $adminBaru['role'] === 'admin' && $adminBaru['status'] === 'active'
    && $adminLama['role'] === 'tenant' && $adminLama['status'] === 'suspended'
    && (int)$adminLama['session_version'] === $versiAdminLama + 1
    && (int)$db->query("SELECT COUNT(*) c FROM accounts WHERE role='admin' AND status='active'")->fetch()['c'] === 1);
$versiAdminBaru = (int)$adminBaru['session_version'];
putenv('MIKHMON_ADMIN_PASSWORD=kata-sandi-admin-rotasi-panjang');
ensure_admin_from_env($db);
$adminBaru2 = account_by_email('admin-baru@test.local');
check('rotasi kata sandi admin environment mencabut sesi lama',
    password_verify('kata-sandi-admin-rotasi-panjang', (string)$adminBaru2['pass_hash'])
    && (int)$adminBaru2['session_version'] === $versiAdminBaru + 1);
putenv('MIKHMON_ADMIN_EMAIL=trial@test.local');
$tenantJadiAdminDitolak = false;
try { ensure_admin_from_env($db); }
catch (RuntimeException $ex) { $tenantJadiAdminDitolak = true; }
check('email tenant tidak dinaikkan menjadi admin lewat environment',
    $tenantJadiAdminDitolak && customer_by_id($trialId)['role'] === 'tenant');
putenv('MIKHMON_ADMIN_EMAIL=admin@test.local');
putenv('MIKHMON_ADMIN_PASSWORD=kata-sandi-admin-uji-panjang');
ensure_admin_from_env($db);
$adminPulih = account_by_id_auth($adminLamaId);
$adminBaruTurun = account_by_email('admin-baru@test.local');
check('rotasi balik memulihkan admin lama dan menonaktifkan penggantinya',
    $adminPulih['role'] === 'admin' && $adminPulih['status'] === 'active'
    && password_verify('kata-sandi-admin-uji-panjang', (string)$adminPulih['pass_hash'])
    && $adminBaruTurun['role'] === 'tenant' && $adminBaruTurun['status'] === 'suspended'
    && (int)$db->query("SELECT COUNT(*) c FROM accounts WHERE role='admin' AND status='active'")->fetch()['c'] === 1);


// Faktor kedua admin TOTP, keputusan Bagus 27 Desember 2026.
// Secret dan recovery codes uji tidak pernah dicetak ke keluaran test.
putenv('MIKHMON_ADMIN_ACCESS_MODE=totp');
$_SESSION = [];
$_SERVER['REMOTE_ADDR'] = '198.51.100.77';
unset($_SERVER['HTTP_X_FORWARDED_FOR'], $_SERVER['HTTP_X_FORWARDED_PROTO']);
$adminTotp = account_by_id_auth((int)$admin['id']);
$sensitifUji = [];
check('mode totp siap dan admin tanpa TOTP tidak satisfied',
    admin_access_mode() === 'totp' && admin_second_factor_ready()
    && !admin_totp_is_active((int)$adminTotp['id'])
    && !admin_second_factor_satisfied($adminTotp));
check('TOTP sesuai vektor RFC 6238 SHA1',
    admin_totp_code('12345678901234567890', 59) === '287082'
    && admin_totp_code('12345678901234567890', 1111111109) === '081804'
    && admin_totp_base32_encode('12345678901234567890') === 'GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ'
    && admin_totp_base32_decode('GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ') === '12345678901234567890');
$t0 = intdiv(time(), 30) * 30;
$pending1 = admin_totp_begin_pending($adminTotp, false, $t0);
$sensitifUji[] = $pending1['secret_base32'] ?? '';
$secretRaw1 = admin_totp_base32_decode($pending1['secret_base32'] ?? '');
$rowPending1 = admin_totp_row((int)$adminTotp['id']);
check('pending TOTP secret 20 byte terenkripsi bukan plaintext',
    $pending1['ok'] && strlen($secretRaw1) === 20
    && strlen($pending1['secret_base32']) === 32
    && is_encrypted_secret((string)$rowPending1['pending_secret_enc'])
    && !str_contains((string)$rowPending1['pending_secret_enc'], $pending1['secret_base32'])
    && !str_contains((string)$rowPending1['pending_secret_enc'], $secretRaw1)
    && decrypt_secret((string)$rowPending1['pending_secret_enc']) === $secretRaw1
    && str_contains($pending1['otpauth_uri'], 'otpauth://totp/')
    && (int)$rowPending1['pending_expires_at'] === $t0 + 600);
$db->prepare("UPDATE admin_totp SET pending_expires_at=? WHERE account_id=?")
    ->execute([$t0 - 1, (int)$adminTotp['id']]);
check('pending TOTP kedaluwarsa ditolak dan dibersihkan',
    !admin_totp_confirm_pending($adminTotp, admin_totp_code($secretRaw1, $t0), $t0)['ok']
    && empty(admin_totp_row((int)$adminTotp['id'])['pending_secret_enc'])
    && !admin_totp_is_active((int)$adminTotp['id']));
$pending2 = admin_totp_begin_pending($adminTotp, false, $t0);
$sensitifUji[] = $pending2['secret_base32'] ?? '';
$secretRaw = admin_totp_base32_decode($pending2['secret_base32'] ?? '');
$kodeBenar = admin_totp_code($secretRaw, $t0);
$kodeSalah = $kodeBenar === '000000' ? '111111' : '000000';
foreach ([-30, 0, 30] as $geser) {
    if (admin_totp_code($secretRaw, $t0 + $geser) === $kodeSalah) $kodeSalah = '222222';
}
check('aktivasi TOTP kode salah ditolak',
    !admin_totp_confirm_pending($adminTotp, $kodeSalah, $t0)['ok']
    && !admin_totp_is_active((int)$adminTotp['id']));
$aktivasi = admin_totp_confirm_pending($adminTotp, $kodeBenar, $t0);
$recoveryCodes = $aktivasi['recovery_codes'] ?? [];
$sensitifUji = array_merge($sensitifUji, $recoveryCodes);
$rowAktif = admin_totp_row((int)$adminTotp['id']);
$hashRecoveryDb = array_column($db->query(
    "SELECT code_hash FROM admin_recovery_codes WHERE account_id=" . (int)$adminTotp['id']
)->fetchAll(), 'code_hash');
$recoveryPlainDiDb = false;
foreach ($recoveryCodes as $codeUji) {
    if (in_array($codeUji, $hashRecoveryDb, true)
        || in_array(admin_recovery_code_normalize($codeUji), $hashRecoveryDb, true)) {
        $recoveryPlainDiDb = true;
    }
}
check('aktivasi TOTP benar membuat 10 recovery codes hash HMAC saja',
    $aktivasi['ok'] && count($recoveryCodes) === 10
    && count(array_unique($recoveryCodes)) === 10
    && admin_totp_is_active((int)$adminTotp['id'])
    && is_encrypted_secret((string)$rowAktif['secret_enc'])
    && !str_contains((string)$rowAktif['secret_enc'], $pending2['secret_base32'])
    && !str_contains((string)$rowAktif['secret_enc'], $secretRaw)
    && !$recoveryPlainDiDb
    && in_array(admin_recovery_code_hash($recoveryCodes[0]), $hashRecoveryDb, true)
    && admin_recovery_codes_remaining((int)$adminTotp['id']) === 10);
$_SESSION = [];
admin_totp_mark_session_verified($adminTotp, $t0);
check('sesi TOTP terikat akun dan versi sesi satisfied',
    admin_second_factor_satisfied($adminTotp));
$_SESSION['admin_totp_version'] = (int)$adminTotp['session_version'] + 99;
check('sesi TOTP versi sesi lain tidak satisfied',
    !admin_second_factor_satisfied($adminTotp));
admin_totp_mark_session_verified($adminTotp, $t0);
check('replay kode aktivasi untuk login ditolak',
    !admin_totp_login_verify($adminTotp, $kodeBenar, $t0)['ok']);
check('login TOTP kode benar diterima',
    admin_totp_login_verify($adminTotp, admin_totp_code($secretRaw, $t0 + 30), $t0 + 30)['ok']);
check('replay kode login yang sama ditolak',
    !admin_totp_login_verify($adminTotp, admin_totp_code($secretRaw, $t0 + 30), $t0 + 30)['ok']);
check('kode langkah tetangga plus satu diterima',
    admin_totp_login_verify($adminTotp, admin_totp_code($secretRaw, $t0 + 120), $t0 + 90)['ok']);
check('kode langkah lebih lama sesudah tetangga ditolak',
    !admin_totp_login_verify($adminTotp, admin_totp_code($secretRaw, $t0 + 90), $t0 + 90)['ok']);
$kodeSalahLogin = '000000';
foreach ([120, 150, 180] as $geser) {
    if (admin_totp_code($secretRaw, $t0 + $geser) === $kodeSalahLogin) $kodeSalahLogin = '111111';
}
check('login TOTP kode salah ditolak',
    !admin_totp_login_verify($adminTotp, $kodeSalahLogin, $t0 + 150)['ok']);
$recoveryDipakai = admin_totp_login_verify($adminTotp, $recoveryCodes[0], $t0 + 150);
check('recovery code benar diterima sekali dan secret lama masih ada sebelum aktivasi baru',
    $recoveryDipakai['ok'] && $recoveryDipakai['kind'] === 'recovery'
    && admin_recovery_codes_remaining((int)$adminTotp['id']) === 9
    && admin_totp_is_active((int)$adminTotp['id']));
check('recovery code dipakai ulang gagal',
    !admin_totp_login_verify($adminTotp, $recoveryCodes[0], $t0 + 150)['ok']);
$pendingBaru = admin_totp_begin_pending($adminTotp, true, $t0 + 180);
$sensitifUji[] = $pendingBaru['secret_base32'] ?? '';
$secretRawBaru = admin_totp_base32_decode($pendingBaru['secret_base32'] ?? '');
$aktivasiBaru = admin_totp_confirm_pending(
    $adminTotp, admin_totp_code($secretRawBaru, $t0 + 180), $t0 + 180);
$recoveryBaru = $aktivasiBaru['recovery_codes'] ?? [];
$sensitifUji = array_merge($sensitifUji, $recoveryBaru);
check('aktivasi sesudah recovery menggugurkan secret dan recovery lama',
    $aktivasiBaru['ok'] && count($recoveryBaru) === 10
    && admin_recovery_codes_remaining((int)$adminTotp['id']) === 10
    && decrypt_secret((string)admin_totp_row((int)$adminTotp['id'])['secret_enc']) === $secretRawBaru);
check('recovery lama gugur sesudah aktivasi baru terkonfirmasi',
    !admin_totp_login_verify($adminTotp, $recoveryCodes[1], $t0 + 180)['ok']);

// Rotasi god dan regenerasi recovery meminta kata sandi dan TOTP segar.
$_SESSION = [];
admin_totp_mark_session_verified($adminTotp);
$kodeGod = admin_totp_code($secretRawBaru, $t0 + 210);
check('rotasi god butuh kata sandi dan kode TOTP segar',
    admin_password_fresh_confirm($adminTotp, 'kata-sandi-admin-uji-panjang', $kodeGod, $t0 + 210));
check('rotasi god replay kode TOTP yang sama ditolak',
    !admin_password_fresh_confirm($adminTotp, 'kata-sandi-admin-uji-panjang', $kodeGod, $t0 + 210));
check('rotasi god tanpa kode TOTP ditolak pada mode totp',
    !admin_password_fresh_confirm($adminTotp, 'kata-sandi-admin-uji-panjang', '', $t0 + 240));
check('rotasi god kata sandi salah tidak menghabiskan kode segar',
    !admin_password_fresh_confirm($adminTotp, 'kata-sandi-salah-panjang',
        admin_totp_code($secretRawBaru, $t0 + 240), $t0 + 240)
    && admin_password_fresh_confirm($adminTotp, 'kata-sandi-admin-uji-panjang',
        admin_totp_code($secretRawBaru, $t0 + 240), $t0 + 240));
$regen = admin_totp_regenerate_recovery($adminTotp, 'kata-sandi-admin-uji-panjang',
    admin_totp_code($secretRawBaru, $t0 + 270), $t0 + 270);
$recoveryRegen = $regen['recovery_codes'] ?? [];
$sensitifUji = array_merge($sensitifUji, $recoveryRegen);
check('regenerasi recovery dengan kata sandi dan TOTP segar',
    $regen['ok'] && count($recoveryRegen) === 10
    && admin_recovery_codes_remaining((int)$adminTotp['id']) === 10);
check('regenerasi recovery replay kode ditolak',
    !admin_totp_regenerate_recovery($adminTotp, 'kata-sandi-admin-uji-panjang',
        admin_totp_code($secretRawBaru, $t0 + 270), $t0 + 270)['ok']);
check('regenerasi recovery kata sandi salah ditolak',
    !admin_totp_regenerate_recovery($adminTotp, 'kata-sandi-salah-panjang',
        admin_totp_code($secretRawBaru, $t0 + 300), $t0 + 300)['ok']);

// Batas laju verifikasi per akun dan IP.
$dibatasi = false;
for ($i = 0; $i < 15; $i++) {
    $hasilBatas = admin_totp_login_verify($adminTotp, 'XXXX-XXXX-XXXX', $t0 + 330);
    if (!$hasilBatas['ok'] && str_contains($hasilBatas['message'], 'dibatasi')) {
        $dibatasi = true;
        break;
    }
}
check('verifikasi TOTP dan recovery dibatasi laju', $dibatasi);

// Audit ada dan tidak memuat secret atau kode.
$auditTotp = $db->query("SELECT action, detail FROM audit_log
    WHERE account_id=" . (int)$adminTotp['id'] . " AND action LIKE 'admin_totp%'")->fetchAll();
$auditActionsTotp = array_column($auditTotp, 'action');
$auditBocor = false;
foreach ($auditTotp as $barisAudit) {
    foreach ($sensitifUji as $sensitif) {
        if ($sensitif !== '' && str_contains((string)$barisAudit['detail'], (string)$sensitif)) {
            $auditBocor = true;
        }
    }
}
check('audit TOTP lengkap tanpa secret dan tanpa kode',
    in_array('admin_totp_aktivasi', $auditActionsTotp, true)
    && in_array('admin_totp_login_berhasil', $auditActionsTotp, true)
    && in_array('admin_totp_login_gagal', $auditActionsTotp, true)
    && in_array('admin_totp_recovery_dipakai', $auditActionsTotp, true)
    && in_array('admin_totp_recovery_regenerasi', $auditActionsTotp, true)
    && !$auditBocor);

// Mode tidak valid gagal tertutup, mode off hanya darurat.
putenv('MIKHMON_ADMIN_ACCESS_MODE=mode-aneh');
check('mode faktor kedua tidak valid fail closed',
    !admin_second_factor_ready() && !admin_second_factor_satisfied($adminTotp)
    && !admin_totp_login_verify($adminTotp, admin_totp_code($secretRawBaru, $t0 + 360), $t0 + 360)['ok']
    && !admin_totp_begin_pending($adminTotp, true, $t0 + 360)['ok']);
putenv('MIKHMON_ADMIN_ACCESS_MODE=off');
$_SESSION = [];
check('mode off darurat satisfied hanya dengan kata sandi admin',
    admin_second_factor_ready() && admin_second_factor_satisfied($adminTotp));
putenv('MIKHMON_ADMIN_ACCESS_MODE=totp');

// Reset darurat menghapus TOTP dan mencabut sesi.
$versiSebelumResetTotp = (int)account_by_id_auth((int)$adminTotp['id'])['session_version'];
check('reset darurat TOTP menghapus secret recovery dan menaikkan versi sesi',
    admin_totp_reset_account((int)$adminTotp['id'], 'uji cli lokal')
    && admin_totp_row((int)$adminTotp['id']) === null
    && admin_recovery_codes_remaining((int)$adminTotp['id']) === 0
    && (int)account_by_id_auth((int)$adminTotp['id'])['session_version'] === $versiSebelumResetTotp + 1
    && (int)$db->query("SELECT COUNT(*) c FROM audit_log WHERE account_id="
        . (int)$adminTotp['id'] . " AND action='admin_totp_reset_darurat'")->fetch()['c'] === 1);
$adminTotp = account_by_id_auth((int)$adminTotp['id']);

// Rotasi email menghapus TOTP lama dan tujuan, rotasi kata sandi email
// sama mempertahankan TOTP tetapi sesi lama tetap gugur.
$pendingRotasi = admin_totp_begin_pending($adminTotp, false, $t0 + 600);
$sensitifUji[] = $pendingRotasi['secret_base32'] ?? '';
$secretRotasi = admin_totp_base32_decode($pendingRotasi['secret_base32'] ?? '');
$aktivasiRotasi = admin_totp_confirm_pending(
    $adminTotp, admin_totp_code($secretRotasi, $t0 + 600), $t0 + 600);
$sensitifUji = array_merge($sensitifUji, $aktivasiRotasi['recovery_codes'] ?? []);
check('aktivasi ulang sesudah reset darurat', $aktivasiRotasi['ok']
    && admin_totp_is_active((int)$adminTotp['id']));
putenv('MIKHMON_ADMIN_EMAIL=admin-totp-rotasi@test.local');
putenv('MIKHMON_ADMIN_PASSWORD=kata-sandi-admin-totp-rotasi');
ensure_admin_from_env($db);
$adminRotasi = account_by_email('admin-totp-rotasi@test.local');
check('rotasi email admin menghapus TOTP admin lama dan akun tujuan',
    $adminRotasi && $adminRotasi['role'] === 'admin'
    && admin_totp_row((int)$adminTotp['id']) === null
    && admin_recovery_codes_remaining((int)$adminTotp['id']) === 0
    && admin_totp_row((int)$adminRotasi['id']) === null
    && !admin_totp_is_active((int)$adminRotasi['id']));
$pendingAdminRotasi = admin_totp_begin_pending($adminRotasi, false, $t0 + 630);
$sensitifUji[] = $pendingAdminRotasi['secret_base32'] ?? '';
$secretAdminRotasi = admin_totp_base32_decode($pendingAdminRotasi['secret_base32'] ?? '');
$aktivasiAdminRotasi = admin_totp_confirm_pending(
    $adminRotasi, admin_totp_code($secretAdminRotasi, $t0 + 630), $t0 + 630);
$sensitifUji = array_merge($sensitifUji, $aktivasiAdminRotasi['recovery_codes'] ?? []);
$versiAdminRotasi = (int)account_by_id_auth((int)$adminRotasi['id'])['session_version'];
putenv('MIKHMON_ADMIN_PASSWORD=kata-sandi-admin-totp-rotasi-baru');
ensure_admin_from_env($db);
$adminRotasi2 = account_by_email('admin-totp-rotasi@test.local');
check('rotasi kata sandi email sama mempertahankan TOTP dan menggugurkan sesi lama',
    $aktivasiAdminRotasi['ok']
    && admin_totp_is_active((int)$adminRotasi['id'])
    && admin_recovery_codes_remaining((int)$adminRotasi['id']) === 10
    && (int)$adminRotasi2['session_version'] === $versiAdminRotasi + 1
    && password_verify('kata-sandi-admin-totp-rotasi-baru', (string)$adminRotasi2['pass_hash']));
putenv('MIKHMON_ADMIN_EMAIL=admin@test.local');
putenv('MIKHMON_ADMIN_PASSWORD=kata-sandi-admin-uji-panjang');
ensure_admin_from_env($db);
$adminAkhir = account_by_email('admin@test.local');
check('rotasi balik menghapus TOTP pengganti dan admin yang dipulihkan wajib aktivasi',
    $adminAkhir && $adminAkhir['role'] === 'admin'
    && admin_totp_row((int)$adminRotasi['id']) === null
    && admin_totp_row((int)$adminAkhir['id']) === null
    && !admin_totp_is_active((int)$adminAkhir['id']));
putenv('MIKHMON_ADMIN_ACCESS_MODE=off');
$_SESSION = [];

// Login bersamaan, uji beban 27 Desember 2026. Helper hasil login
// menutup cursor baca dan menulis dalam transaksi BEGIN IMMEDIATE,
// batas laju tetap 5 per email dan 20 per IP dalam 15 menit.
$loginUji = buat_tenant($db, 'login-bersamaan@test.local', date('Y-m-d', strtotime('+30 days')));
$accLoginUji = account_by_id_auth($loginUji);
login_record_failure('login-bersamaan@test.local', '203.0.113.10', $loginUji);
login_record_failure('login-bersamaan@test.local', '203.0.113.10', $loginUji);
$countsLoginUji = login_attempt_counts('login-bersamaan@test.local', '203.0.113.10', time() - 900);
check('catatan login gagal terhitung untuk batas laju',
    $countsLoginUji === ['email' => 2, 'ip' => 2]);
login_record_success('login-bersamaan@test.local', $accLoginUji, 'login');
$countsSesudahSukses = login_attempt_counts('login-bersamaan@test.local', '203.0.113.10', time() - 900);
$accLoginSesudah = account_by_id_auth($loginUji);
check('login sukses membersihkan catatan gagal dan mencatat login terakhir',
    $countsSesudahSukses === ['email' => 0, 'ip' => 0]
    && !empty($accLoginSesudah['last_login_at']));
check('audit login gagal dan sukses tercatat',
    (int)$db->query("SELECT COUNT(*) c FROM audit_log WHERE account_id=$loginUji AND action='login_gagal'")->fetch()['c'] === 2
    && (int)$db->query("SELECT COUNT(*) c FROM audit_log WHERE account_id=$loginUji AND action='login'")->fetch()['c'] === 1);

// Login Google, keputusan Bagus 27 Desember 2026. Kunci RSA dan
// kredensial di bawah hanya untuk test lokal, bukan kredensial Google
// asli, dan transport token serta JWKS diganti fungsi lokal agar test
// tidak menyentuh jaringan.
putenv('MIKHMON_GOOGLE_CLIENT_ID=');
putenv('MIKHMON_GOOGLE_CLIENT_SECRET=');
check('login Google nonaktif aman saat kredensial kosong',
    google_config_state() === 'nonaktif' && !google_login_enabled());
putenv('MIKHMON_GOOGLE_CLIENT_ID=uji-client.apps.googleusercontent.com');
check('login Google menolak konfigurasi sebagian',
    google_config_state() === 'sebagian' && !google_login_enabled());
putenv('MIKHMON_GOOGLE_CLIENT_SECRET=secret-uji-lokal-bukan-asli');
check('login Google siap hanya bila client ID dan secret lengkap',
    google_config_state() === 'siap' && google_login_enabled()
    && google_redirect_uri() === public_base_url() . '/auth/google/callback');

$googleKey = openssl_pkey_new([
    'private_key_bits' => 2048,
    'private_key_type' => OPENSSL_KEYTYPE_RSA,
]);
$googleKeyDetails = openssl_pkey_get_details($googleKey);
$base64urlUji = fn(string $value): string =>
    rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
$googleJwksUji = ['keys' => [[
    'kid' => 'kunci-uji-google',
    'kty' => 'RSA',
    'use' => 'sig',
    'alg' => 'RS256',
    'n' => $base64urlUji($googleKeyDetails['rsa']['n']),
    'e' => $base64urlUji($googleKeyDetails['rsa']['e']),
]]];
$buatIdTokenGoogle = function (array $claims, string $nonce) use ($googleKey, $base64urlUji): string {
    $now = time();
    $payload = array_merge([
        'iss' => 'https://accounts.google.com',
        'aud' => 'uji-client.apps.googleusercontent.com',
        'sub' => 'subject-uji-utama',
        'email' => 'operator.uji@gmail.com',
        'email_verified' => true,
        'name' => 'Operator Uji',
        'iat' => $now,
        'exp' => $now + 3600,
        'nonce' => $nonce,
    ], $claims);
    $header = $base64urlUji(json_encode(['alg' => 'RS256', 'kid' => 'kunci-uji-google', 'typ' => 'JWT']));
    $body = $base64urlUji(json_encode($payload));
    openssl_sign($header . '.' . $body, $signature, $googleKey, OPENSSL_ALGO_SHA256);
    return $header . '.' . $body . '.' . $base64urlUji($signature);
};
$nonceUji = bin2hex(random_bytes(16));
$idTokenUji = $buatIdTokenGoogle([], $nonceUji);
$claimsUji = google_verify_id_token($idTokenUji, $nonceUji, $googleJwksUji);
check('ID token Google RS256 issuer audience nonce dan email terverifikasi lulus',
    $claimsUji !== null && $claimsUji['email'] === 'operator.uji@gmail.com'
    && $claimsUji['sub'] === 'subject-uji-utama');
check('ID token Google nonce salah ditolak',
    google_verify_id_token($idTokenUji, 'nonce-lain', $googleJwksUji) === null);
check('ID token Google issuer salah ditolak',
    google_verify_id_token($buatIdTokenGoogle(['iss' => 'https://penyerang.example'], $nonceUji),
        $nonceUji, $googleJwksUji) === null);
check('ID token Google audience salah ditolak',
    google_verify_id_token($buatIdTokenGoogle(['aud' => 'client-lain.apps.googleusercontent.com'], $nonceUji),
        $nonceUji, $googleJwksUji) === null);
check('ID token Google kedaluwarsa ditolak',
    google_verify_id_token($buatIdTokenGoogle(['iat' => time() - 7200, 'exp' => time() - 3600], $nonceUji),
        $nonceUji, $googleJwksUji) === null);
check('ID token Google email belum terverifikasi ditolak',
    google_verify_id_token($buatIdTokenGoogle(['email_verified' => false], $nonceUji),
        $nonceUji, $googleJwksUji) === null);
$tokenRusak = substr($idTokenUji, 0, -2) . 'aa';
check('ID token Google tanda tangan rusak ditolak',
    google_verify_id_token($tokenRusak, $nonceUji, $googleJwksUji) === null);

// Authorization URL dan sesi OAuth sekali pakai.
$_SESSION = [];
$urlGoogleUji = google_oauth_begin_session();
parse_str((string)parse_url($urlGoogleUji, PHP_URL_QUERY), $queryGoogleUji);
$verifierUji = decrypt_secret((string)$_SESSION['google_oauth_verifier_enc']);
$nonceSesiUji = decrypt_secret((string)$_SESSION['google_oauth_nonce_enc']);
check('authorization Google memakai code PKCE S256 state nonce dan scope minimal',
    str_starts_with($urlGoogleUji, 'https://accounts.google.com/o/oauth2/v2/auth?')
    && ($queryGoogleUji['response_type'] ?? '') === 'code'
    && ($queryGoogleUji['scope'] ?? '') === 'openid email profile'
    && ($queryGoogleUji['redirect_uri'] ?? '') === google_redirect_uri()
    && ($queryGoogleUji['code_challenge_method'] ?? '') === 'S256'
    && ($queryGoogleUji['code_challenge'] ?? '') === $base64urlUji(hash('sha256', $verifierUji, true))
    && ($queryGoogleUji['nonce'] ?? '') === $nonceSesiUji
    && strlen((string)($queryGoogleUji['state'] ?? '')) === 64);
$stateSalah = google_oauth_consume_session('state-salah');
check('state Google salah ditolak dan percobaan dihabiskan',
    !$stateSalah['ok'] && empty($_SESSION['google_oauth_state_hash']));
$urlGoogleUji = google_oauth_begin_session();
parse_str((string)parse_url($urlGoogleUji, PHP_URL_QUERY), $queryGoogleUji);
$oauthUji = google_oauth_consume_session((string)$queryGoogleUji['state']);
$oauthUjiLagi = google_oauth_consume_session((string)$queryGoogleUji['state']);
check('state Google benar sekali pakai',
    $oauthUji['ok'] && !$oauthUjiLagi['ok'] && $oauthUji['code_verifier'] !== '');

// Penukaran code memakai transport lokal, secret hanya dikirim ke
// endpoint token Google dan tidak masuk hasil atau audit.
$formTokenUji = [];
$transportTokenUji = function (string $method, string $url, array $form) use (
        &$formTokenUji, $buatIdTokenGoogle, $oauthUji): array {
    $formTokenUji = $form;
    return ['status' => 200, 'headers' => [], 'body' => json_encode([
        'access_token' => 'access-token-uji-tidak-disimpan',
        'token_type' => 'Bearer',
        'expires_in' => 3600,
        'scope' => 'openid email profile',
        'id_token' => $buatIdTokenGoogle([], $oauthUji['nonce']),
    ])];
};
$exchangeUji = google_exchange_code('code-uji-sekali-pakai', $oauthUji['code_verifier'],
    $oauthUji['nonce'], $transportTokenUji, $googleJwksUji);
check('penukaran code Google memakai PKCE redirect persis dan ID token terverifikasi',
    $exchangeUji['ok'] && $exchangeUji['claims']['email'] === 'operator.uji@gmail.com'
    && ($formTokenUji['grant_type'] ?? '') === 'authorization_code'
    && ($formTokenUji['code_verifier'] ?? '') === $oauthUji['code_verifier']
    && ($formTokenUji['redirect_uri'] ?? '') === google_redirect_uri());

// Cache JWKS tidak memanggil jaringan berulang selama belum kedaluwarsa.
@unlink(google_jwks_cache_path());
$panggilanJwksUji = 0;
$transportJwksUji = function () use (&$panggilanJwksUji, $googleJwksUji): array {
    $panggilanJwksUji++;
    return ['status' => 200, 'headers' => ['cache-control' => 'public, max-age=3600'],
        'body' => json_encode($googleJwksUji)];
};
$jwksPertama = google_fetch_jwks(false, $transportJwksUji);
$jwksKedua = google_fetch_jwks(false, $transportJwksUji);
check('JWKS Google dicache sesuai masa berlaku',
    $jwksPertama === $googleJwksUji && $jwksKedua === $googleJwksUji
    && $panggilanJwksUji === 1);

// Akun baru Google terverifikasi mulai trial, login berikutnya memakai
// subject walau email Google berubah, email akun tidak diganti diam diam.
$claimsBaru = ['sub' => 'subject-google-baru', 'email' => 'baru.google@gmail.com',
    'email_verified' => true, 'name' => 'Baru Google', 'hd' => ''];
$hasilBaru = google_resolve_identity($claimsBaru, null, '203.0.113.20');
$akunBaruGoogle = $hasilBaru['account'];
check('akun baru Google terverifikasi dibuat dan trial gratis full 1 bulan mulai',
    $hasilBaru['ok'] && $hasilBaru['action'] === 'daftar' && $hasilBaru['trial_started']
    && $akunBaruGoogle['plan'] === 'standar'
    && !empty($akunBaruGoogle['email_verified_at'])
    && !empty($akunBaruGoogle['trial_started_at'])
    && $akunBaruGoogle['sub_until'] === trial_until_date()
    && google_identity_for_account((int)$akunBaruGoogle['id']) !== null);
$hasilLoginLagi = google_resolve_identity(
    array_merge($claimsBaru, ['email' => 'baru.google.berubah@gmail.com']),
    null, '203.0.113.20');
check('login Google berikutnya memakai subject dan email akun tidak berubah diam diam',
    $hasilLoginLagi['ok'] && $hasilLoginLagi['action'] === 'login'
    && (int)$hasilLoginLagi['account']['id'] === (int)$akunBaruGoogle['id']
    && $hasilLoginLagi['account']['email'] === 'baru.google@gmail.com'
    && google_identity_for_account((int)$akunBaruGoogle['id'])['email_snapshot']
        === 'baru.google.berubah@gmail.com');

// Regresi akun Google tanpa kata sandi: UI tidak boleh meminta kata
// sandi yang tidak pernah dibuat pemilik. Buat sandi lewat tautan
// email khusus mempertahankan tautan Google, beda dari reset publik.
$akunGoogleSegar = account_by_id_auth((int)$akunBaruGoogle['id']);
check('akun daftar Google ditandai belum punya kata sandi Mikhmon',
    !account_password_is_set($akunGoogleSegar)
    && !account_password_fresh_confirm($akunGoogleSegar, 'apa-pun-123456', 'uji_google'));
check('verifikasi Google segar wajib subject sama dan auth_time segar',
    google_reauth_fresh_matches($akunGoogleSegar,
        array_merge($claimsBaru, ['auth_time' => time()]))
    && !google_reauth_fresh_matches($akunGoogleSegar,
        array_merge($claimsBaru, ['auth_time' => time() - 3600]))
    && !google_reauth_fresh_matches($akunGoogleSegar,
        array_merge($claimsBaru, ['sub' => 'subject-lain', 'auth_time' => time()]))
    && !google_reauth_fresh_matches($akunGoogleSegar, $claimsBaru));
check('tautan buat sandi akun Google diterbitkan ke email akun',
    issue_password_setup($akunGoogleSegar));
$tokenBuatSandi = token_dari_outbox($db, 'baru.google@gmail.com', 'password_setup');
$hasilBuatSandi = consume_password_setup($tokenBuatSandi, 'kata-sandi-google-123');
$akunGoogleBersandi = account_by_id_auth((int)$akunBaruGoogle['id']);
check('buat sandi lewat tautan email mempertahankan tautan Google',
    $hasilBuatSandi['ok'] && account_password_is_set($akunGoogleBersandi)
    && password_verify('kata-sandi-google-123', $akunGoogleBersandi['pass_hash'])
    && google_identity_for_account((int)$akunBaruGoogle['id']) !== null
    && !consume_password_setup($tokenBuatSandi, 'kata-sandi-lain-123')['ok']
    && !issue_password_setup($akunGoogleBersandi));
$claimsGoogleKedua = ['sub' => 'subject-google-kedua',
    'email' => 'kedua.google@gmail.com', 'email_verified' => true,
    'name' => 'Kedua Google', 'hd' => ''];
$akunGoogleKedua = google_resolve_identity($claimsGoogleKedua, null, '203.0.113.26')['account'];
$versiGoogleKedua = set_first_password_after_google_reauth(
    (int)$akunGoogleKedua['id'], 'kata-sandi-kedua-123',
    (int)$akunGoogleKedua['session_version']);
$akunGoogleKeduaSegar = account_by_id_auth((int)$akunGoogleKedua['id']);
check('buat sandi sesudah verifikasi Google segar mempertahankan tautan Google',
    $versiGoogleKedua === (int)$akunGoogleKedua['session_version'] + 1
    && account_password_is_set($akunGoogleKeduaSegar)
    && google_identity_for_account((int)$akunGoogleKedua['id']) !== null
    && set_first_password_after_google_reauth((int)$akunGoogleKedua['id'],
        'kata-sandi-lagi-123', $versiGoogleKedua) === 0);
$urlReauthUji = google_oauth_begin_session(null, [
    'account_id' => (int)$akunGoogleKedua['id'],
    'session_version' => $versiGoogleKedua,
    'purpose' => 'reveal_script',
    'email' => 'kedua.google@gmail.com',
]);
parse_str((string)parse_url($urlReauthUji, PHP_URL_QUERY), $queryReauthUji);
$oauthReauthUji = google_oauth_consume_session((string)$queryReauthUji['state']);
check('OAuth verifikasi ulang meminta select_account max_age 0 claims auth_time dan intent sekali pakai',
    ($queryReauthUji['prompt'] ?? '') === 'select_account'
    && ($queryReauthUji['max_age'] ?? '') === '0'
    && str_contains((string)($queryReauthUji['claims'] ?? ''), 'auth_time')
    && $oauthReauthUji['ok']
    && ($oauthReauthUji['reauth_intent']['purpose'] ?? '') === 'reveal_script'
    && !google_oauth_consume_session((string)$queryReauthUji['state'])['ok']);

// Akun lama Gmail belum terverifikasi ditautkan dan trial mulai.
$lamaGmailId = buat_tenant_belum_verifikasi($db, 'lama.google@gmail.com');
$hasilLamaGmail = google_resolve_identity(
    ['sub' => 'subject-lama-gmail', 'email' => 'lama.google@gmail.com',
     'email_verified' => true, 'name' => 'Lama Gmail', 'hd' => ''],
    null, '203.0.113.21');
check('akun lama Gmail sama persis ditautkan dan trial mulai',
    $hasilLamaGmail['ok'] && $hasilLamaGmail['trial_started']
    && (int)$hasilLamaGmail['account']['id'] === $lamaGmailId
    && !empty($hasilLamaGmail['account']['email_verified_at']));
check('klaim Google mencabut kata sandi dan sesi pra-verifikasi penyerang',
    !empty($hasilLamaGmail['credentials_revoked'])
    && !password_verify('kata-sandi-uji-panjang', $hasilLamaGmail['account']['pass_hash'])
    && (int)$hasilLamaGmail['account']['session_version'] === 2);

// Akun lama domain lain tidak ditautkan otomatis, tetapi pemilik yang
// sudah masuk kata sandi ke akun sama boleh menautkan.
$lamaDomainId = buat_tenant_belum_verifikasi($db, 'operator@usaha-sendiri.example');
$claimsDomain = ['sub' => 'subject-domain-sendiri', 'email' => 'operator@usaha-sendiri.example',
    'email_verified' => true, 'name' => 'Operator Domain', 'hd' => ''];
$hasilDomainDitolak = google_resolve_identity($claimsDomain, null, '203.0.113.22');
check('akun lama domain lain tidak ditautkan otomatis demi cegah pengambilalihan',
    !$hasilDomainDitolak['ok'] && google_identity_for_account($lamaDomainId) === null
    && str_contains($hasilDomainDitolak['message'], 'Masuk dulu dengan email dan kata sandi'));
$akunDomain = account_by_id_auth($lamaDomainId);
$hasilDomainTaut = google_resolve_identity($claimsDomain, [
    'account_id' => $lamaDomainId,
    'session_version' => (int)$akunDomain['session_version'],
], '203.0.113.22');
check('pemilik yang sudah masuk kata sandi boleh menautkan Google email sama',
    $hasilDomainTaut['ok'] && $hasilDomainTaut['action'] === 'tertaut'
    && $hasilDomainTaut['trial_started']
    && google_identity_for_account($lamaDomainId) !== null);
check('penautan dari sesi kata sandi mempertahankan kata sandi pemilik',
    empty($hasilDomainTaut['credentials_revoked'])
    && password_verify('kata-sandi-uji-panjang', $hasilDomainTaut['account']['pass_hash']));
$hasilDomainSubjekLain = google_resolve_identity(
    array_merge($claimsDomain, ['sub' => 'subject-domain-lain']), null, '203.0.113.22');
check('akun yang sudah punya identitas Google menolak subject lain',
    !$hasilDomainSubjekLain['ok']);

// Google Workspace dengan hd cocok boleh menautkan akun lama.
$lamaWorkspaceId = buat_tenant_belum_verifikasi($db, 'operator@perusahaan.example');
$hasilWorkspace = google_resolve_identity(
    ['sub' => 'subject-workspace', 'email' => 'operator@perusahaan.example',
     'email_verified' => true, 'name' => 'Operator Workspace', 'hd' => 'perusahaan.example'],
    null, '203.0.113.23');
check('akun lama Google Workspace hd cocok ditautkan',
    $hasilWorkspace['ok'] && (int)$hasilWorkspace['account']['id'] === $lamaWorkspaceId);

// Penautan dari sesi masuk menolak email Google yang tidak sama.
$akunEmailBedaId = buat_tenant($db, 'email.beda@test.local', date('Y-m-d', strtotime('+30 days')));
$akunEmailBeda = account_by_id_auth($akunEmailBedaId);
$hasilEmailBeda = google_resolve_identity(
    ['sub' => 'subject-email-beda', 'email' => 'lain@gmail.com',
     'email_verified' => true, 'name' => 'Lain', 'hd' => ''],
    ['account_id' => $akunEmailBedaId,
     'session_version' => (int)$akunEmailBeda['session_version']],
    '203.0.113.24');
check('penautan Google email tidak sama ditolak',
    !$hasilEmailBeda['ok'] && google_identity_for_account($akunEmailBedaId) === null);

// Admin menautkan dari sesi penuh, login Google berikutnya hanya
// menghasilkan akun admin untuk sesi terbatas TOTP di route callback.
$adminGoogle = account_by_email('admin@test.local');
$claimsAdminGoogle = ['sub' => 'subject-admin-google', 'email' => 'admin@test.local',
    'email_verified' => true, 'name' => 'Admin Uji', 'hd' => ''];
$hasilTautAdmin = google_resolve_identity($claimsAdminGoogle, [
    'account_id' => (int)$adminGoogle['id'],
    'session_version' => (int)$adminGoogle['session_version'],
], '203.0.113.25');
$hasilLoginAdminGoogle = google_resolve_identity($claimsAdminGoogle, null, '203.0.113.25');
check('login Google admin dikenali tanpa membuka panel dari modul identitas',
    $hasilTautAdmin['ok'] && $hasilLoginAdminGoogle['ok']
    && $hasilLoginAdminGoogle['action'] === 'login_admin'
    && $hasilLoginAdminGoogle['account']['role'] === 'admin');

// Akun suspend yang sudah tertaut tetap ditolak masuk Google.
$db->prepare("UPDATE accounts SET status='suspended', session_version=session_version+1 WHERE id=?")
    ->execute([(int)$akunBaruGoogle['id']]);
$hasilSuspendGoogle = google_resolve_identity($claimsBaru, null, '203.0.113.20');
check('akun suspend ditolak masuk Google', !$hasilSuspendGoogle['ok']);
$db->prepare("UPDATE accounts SET status='active' WHERE id=?")
    ->execute([(int)$akunBaruGoogle['id']]);

// Reset kata sandi lewat email menghapus tautan Google lama.
$resetGoogleId = buat_tenant($db, 'reset.google@gmail.com', date('Y-m-d', strtotime('+30 days')));
$hasilResetTaut = google_resolve_identity(
    ['sub' => 'subject-reset-google', 'email' => 'reset.google@gmail.com',
     'email_verified' => true, 'name' => 'Reset Google', 'hd' => ''],
    null, '203.0.113.26');
$tokenResetGoogle = bin2hex(random_bytes(32));
$db->prepare("INSERT INTO password_resets(account_id,token_hash,expires_at,created_at) VALUES(?,?,?,?)")
    ->execute([$resetGoogleId, hash('sha256', $tokenResetGoogle), time() + 1800, date('c')]);
$hasilResetGoogle = consume_password_reset($tokenResetGoogle, 'kata-sandi-baru-uji-panjang');
check('reset kata sandi menghapus tautan Google lama',
    $hasilResetTaut['ok'] && $hasilResetGoogle['ok']
    && google_identity_for_account($resetGoogleId) === null);

// Account pre-hijacking, penyerang melawan pemilik email. Penyerang
// mendaftar email korban dengan kata sandi sendiri dan memegang sesi
// pra-verifikasi. Pemilik membuktikan kotak masuk, sesudah itu kata
// sandi dan sesi penyerang wajib mati pada semua jalan verifikasi.
function buat_tenant_penyerang(PDO $db, string $email, string $password): int {
    $db->prepare("INSERT INTO accounts(name,business,email,pass_hash,role,plan,sub_until,created_at,status) VALUES(?,?,?,?,?,?,?,?,?)")
        ->execute(['Penyerang', 'Usaha Penyerang', $email,
            password_hash($password, PASSWORD_DEFAULT), 'tenant', 'plus',
            date('Y-m-d', strtotime('-1 day')), date('c'), 'active']);
    return (int)$db->lastInsertId();
}
$korbanId = buat_tenant_penyerang($db, 'korban.verifikasi@gmail.com', 'kata-sandi-penyerang-1');
$db->prepare("INSERT INTO oauth_identities(account_id,provider,subject,email_snapshot,created_at,last_login_at) VALUES(?,?,?,?,?,?)")
    ->execute([$korbanId, 'google', 'subject-penyerang-lama',
        'korban.verifikasi@gmail.com', date('c'), date('c')]);
$versiPenyerang = (int)account_by_id_auth($korbanId)['session_version'];
issue_email_verification(account_by_id_auth($korbanId), 'uji');
$tokenKorban = token_dari_outbox($db, 'korban.verifikasi@gmail.com', 'email_verification');
$verifPendek = consume_email_verification($tokenKorban, 'pendek');
$verifKorban = consume_email_verification($tokenKorban, 'kata-sandi-pemilik-1');
$korbanSesudah = account_by_id_auth($korbanId);
check('verifikasi pemilik mencabut kata sandi sesi dan tautan Google penyerang',
    $verifPendek['ok'] === false && $verifKorban['ok']
    && !empty($verifKorban['credentials_revoked'])
    && !empty($verifKorban['password_set'])
    && !password_verify('kata-sandi-penyerang-1', $korbanSesudah['pass_hash'])
    && password_verify('kata-sandi-pemilik-1', $korbanSesudah['pass_hash'])
    && (int)$korbanSesudah['session_version'] === $versiPenyerang + 1
    && google_identity_for_account($korbanId) === null
    && !empty($korbanSesudah['email_verified_at'])
    && !empty($korbanSesudah['trial_started_at']));

$korbanResetId = buat_tenant_penyerang($db, 'korban.reset@gmail.com', 'kata-sandi-penyerang-2');
$versiPenyerangReset = (int)account_by_id_auth($korbanResetId)['session_version'];
issue_email_verification(account_by_id_auth($korbanResetId), 'uji');
$tokenKorbanReset = token_dari_outbox($db, 'korban.reset@gmail.com', 'email_verification');
$verifTanpaSandi = consume_email_verification($tokenKorbanReset);
$korbanResetSesudah = account_by_id_auth($korbanResetId);
$tokenResetKorban = token_dari_outbox($db, 'korban.reset@gmail.com', 'password_reset');
$resetKorban = consume_password_reset($tokenResetKorban, 'kata-sandi-pemilik-2');
check('verifikasi tanpa kata sandi baru mengacak kata sandi penyerang dan mengirim reset pemilik',
    $verifTanpaSandi['ok'] && !empty($verifTanpaSandi['credentials_revoked'])
    && !empty($verifTanpaSandi['password_reset_sent'])
    && !password_verify('kata-sandi-penyerang-2', $korbanResetSesudah['pass_hash'])
    && (int)$korbanResetSesudah['session_version'] === $versiPenyerangReset + 1
    && $tokenResetKorban !== '' && $resetKorban['ok']
    && password_verify('kata-sandi-pemilik-2',
        account_by_id_auth($korbanResetId)['pass_hash']));

$korbanGoogleId = buat_tenant_penyerang($db, 'korban.google@gmail.com', 'kata-sandi-penyerang-3');
$versiPenyerangGoogle = (int)account_by_id_auth($korbanGoogleId)['session_version'];
$klaimGoogle = google_resolve_identity(
    ['sub' => 'subject-pemilik-google', 'email' => 'korban.google@gmail.com',
     'email_verified' => true, 'name' => 'Pemilik Google', 'hd' => ''],
    null, '203.0.113.30');
check('klaim Google pemilik mencabut kata sandi dan sesi penyerang',
    $klaimGoogle['ok'] && !empty($klaimGoogle['credentials_revoked'])
    && (int)$klaimGoogle['account']['id'] === $korbanGoogleId
    && !password_verify('kata-sandi-penyerang-3', $klaimGoogle['account']['pass_hash'])
    && (int)$klaimGoogle['account']['session_version'] === $versiPenyerangGoogle + 1
    && google_identity_for_account($korbanGoogleId) !== null
    && !empty($klaimGoogle['account']['email_verified_at']));

// Migrasi satu kali mencabut tenant belum terverifikasi yang sudah
// ada, tanpa menyentuh tenant terverifikasi.
$migrasiId = buat_tenant_penyerang($db, 'korban.migrasi@gmail.com', 'kata-sandi-penyerang-4');
$db->prepare("INSERT INTO oauth_identities(account_id,provider,subject,email_snapshot,created_at,last_login_at) VALUES(?,?,?,?,?,?)")
    ->execute([$migrasiId, 'google', 'subject-penyerang-migrasi',
        'korban.migrasi@gmail.com', date('c'), date('c')]);
$versiMigrasi = (int)account_by_id_auth($migrasiId)['session_version'];
$db->exec('BEGIN IMMEDIATE');
$jumlahDicabut = revoke_unverified_tenant_credentials($db);
$db->exec('COMMIT');
$migrasiSesudah = account_by_id_auth($migrasiId);
check('migrasi mencabut kredensial tenant belum terverifikasi saja',
    $jumlahDicabut >= 1
    && !password_verify('kata-sandi-penyerang-4', $migrasiSesudah['pass_hash'])
    && (int)$migrasiSesudah['session_version'] === $versiMigrasi + 1
    && google_identity_for_account($migrasiId) === null
    && password_verify('kata-sandi-pemilik-1', account_by_id_auth($korbanId)['pass_hash']));

// Audit Google tidak memuat subject polos, code, access token, atau secret.
$auditGoogle = $db->query("SELECT detail FROM audit_log WHERE action LIKE '%google%'")->fetchAll();
$auditGoogleBocor = false;
foreach ($auditGoogle as $barisAuditGoogle) {
    foreach (['subject-google-baru', 'subject-admin-google', 'code-uji-sekali-pakai',
              'access-token-uji-tidak-disimpan', 'secret-uji-lokal-bukan-asli'] as $sensitifGoogle) {
        if (str_contains((string)$barisAuditGoogle['detail'], $sensitifGoogle)) {
            $auditGoogleBocor = true;
        }
    }
}
check('audit Google tanpa subject polos code token dan secret', !$auditGoogleBocor);
putenv('MIKHMON_GOOGLE_CLIENT_ID=');
putenv('MIKHMON_GOOGLE_CLIENT_SECRET=');
$_SESSION = [];


// Regresi audit keamanan sisa: TOTP production, SMTP, SSRF, QRIS per
// total, batas order, sync kedaluwarsa, dan reveal secret.
putenv('MIKHMON_ENV=production');
putenv('MIKHMON_ADMIN_ACCESS_MODE=');
putenv('MIKHMON_ADMIN_ACCESS_EMERGENCY_OFF=');
check('TOTP production environment kosong berarti totp bukan off',
    admin_access_mode() === 'totp' && admin_access_preflight_error() === null);
putenv('MIKHMON_ADMIN_ACCESS_MODE=off');
check('TOTP production off tanpa darurat gagal tertutup dengan pesan jelas',
    admin_access_mode() !== 'off' && !admin_second_factor_ready()
    && str_contains((string)admin_access_preflight_error(), 'EMERGENCY_OFF'));
putenv('MIKHMON_ADMIN_ACCESS_EMERGENCY_OFF=1');
check('TOTP production off darurat butuh dua environment',
    admin_access_mode() === 'off' && admin_access_preflight_error() === null);
putenv('MIKHMON_ADMIN_ACCESS_MODE=mode-aneh');
check('TOTP production mode salah ketik gagal tertutup',
    admin_access_preflight_error() !== null && !admin_second_factor_ready());
putenv('MIKHMON_ENV=testing');
putenv('MIKHMON_ADMIN_ACCESS_MODE=off');
putenv('MIKHMON_ADMIN_ACCESS_EMERGENCY_OFF=');

putenv('MIKHMON_SMTP_HOST=smtp.contoh.test');
putenv('MIKHMON_SMTP_USER=pengirim@contoh.test');
putenv('MIKHMON_SMTP_PASSWORD=rahasia-uji');
putenv('MIKHMON_SMTP_PORT=587');
putenv('MIKHMON_SMTP_SECURE=tlss');
check('SMTP secure salah ketik gagal tertutup bukan plaintext',
    smtp_config_error() !== null
    && smtp_send('tujuan@contoh.test', 'Uji', 'Isi')['ok'] === false);
putenv('MIKHMON_SMTP_SECURE=tls');
check('SMTP secure tls konfigurasi valid', smtp_config_error() === null);
putenv('MIKHMON_SMTP_SECURE=none');
putenv('MIKHMON_ENV=production');
check('SMTP plaintext ditolak pada production', smtp_config_error() !== null);
putenv('MIKHMON_ENV=testing');
putenv('MIKHMON_SMTP_SECURE=tls');
putenv('MIKHMON_SMTP_PORT=abc');
check('SMTP port salah ketik gagal tertutup', smtp_config_error() !== null);
putenv('MIKHMON_SMTP_HOST=');
putenv('MIKHMON_SMTP_USER=');
putenv('MIKHMON_SMTP_PASSWORD=');
putenv('MIKHMON_SMTP_PORT=');
putenv('MIKHMON_SMTP_SECURE=');

check('SSRF denylist CGNAT multicast link-local metadata dan mapped',
    host_is_public('100.64.1.1') === false
    && host_is_public('100.100.100.200') === false
    && host_is_public('224.0.0.1') === false
    && host_is_public('169.254.169.254') === false
    && host_is_public('fe80::1') === false
    && host_is_public('fd00:ec2::254') === false
    && host_is_public('::ffff:127.0.0.1') === false
    && host_is_public('192.0.2.1') === false
    && host_is_public('metadata.google.internal') === false);
putenv('MIKHMON_OWN_IPS=8.8.4.4');
check('SSRF alamat host sendiri ditolak', host_is_public('8.8.4.4') === false);
putenv('MIKHMON_OWN_IPS=');
check('SSRF alamat publik biasa tetap diterima', host_is_public('8.8.4.4') === true);
check('batas respons RouterOS deadline baris dan byte terpasang',
    routeros_response_limits()['deadline_seconds'] > 0
    && routeros_response_limits()['max_rows'] > 0
    && routeros_response_limits()['max_bytes'] > 0);

$syncExpiredId = buat_tenant($db, 'sync-kedaluwarsa@test.local',
    date('Y-m-d', strtotime('-1 day')));
$dbSyncExpired = tenant_db($syncExpiredId);
enqueue_sync_job($dbSyncExpired, 'voucher_batch', ['batch' => 'batch-kedaluwarsa']);
check('sync worker tidak menyentuh router tenant kedaluwarsa',
    process_sync_jobs_for_tenant($syncExpiredId)['blocked'] === 1
    && $dbSyncExpired->query("SELECT status FROM sync_jobs ORDER BY id DESC LIMIT 1")
        ->fetch()['status'] === 'pending');

$limitTenantId = buat_tenant($db, 'limit-order@test.local',
    date('Y-m-d', strtotime('+30 days')));
$accLimit = account_by_id_auth($limitTenantId);
$limitOrders = [];
foreach ([1, 3, 6, 12] as $bulanUji) {
    $limitOrders[] = create_payment_order($accLimit, 'standar', $bulanUji);
}
$orderKelima = create_payment_order($accLimit, 'plus', 1);
$orderSamaLagi = create_payment_order($accLimit, 'standar', 1);
check('order terbuka per akun dibatasi tetapi order sama tetap dipakai ulang',
    count(array_filter($limitOrders, fn($o) => empty($o['error'])))
        === payment_max_open_orders_per_account()
    && !empty($orderKelima['error'])
    && $orderSamaLagi['reference'] === $limitOrders[0]['reference']);

$fillTenantId = buat_tenant($db, 'penuh-total@test.local',
    date('Y-m-d', strtotime('+30 days')));
// Tutup order terbuka lama pada rentang total ini agar 999 total palsu
// bisa dipasang, karantinanya tetap ikut menghalangi alokasi.
$db->exec("UPDATE payment_orders SET status='expired', closed_at=datetime('now') WHERE amount BETWEEN 10001 AND 10999 AND status IN ('pending','awaiting_verification','manual_review')");
$db->beginTransaction();
$insFake = $db->prepare("INSERT INTO payment_orders(account_id,reference,plan,amount,base_amount,unique_code,months,provider,status,expires_at,created_at,updated_at) VALUES(?,?,?,?,?,?,1,'manual_qris_shopeepay','pending',?,?,?)");
for ($kodeUji = 1; $kodeUji <= 999; $kodeUji++) {
    $insFake->execute([900000 + $kodeUji, 'MIK-FAKE-' . $kodeUji, 'standar',
        10000 + $kodeUji, 10000, $kodeUji,
        date('c', time() + 86400), date('c'), date('c')]);
}
$db->commit();
$orderTotalPenuh = create_payment_order(account_by_id_auth($fillTenantId), 'standar', 1);
$orderTotalLain = create_payment_order(account_by_id_auth($fillTenantId), 'plus', 1);
check('kode unik penuh per total tidak menghalangi harga dasar lain',
    !empty($orderTotalPenuh['error']) && empty($orderTotalLain['error'])
    && (int)$orderTotalLain['amount'] === 15000 + (int)$orderTotalLain['unique_code']);
$db->exec("DELETE FROM payment_orders WHERE reference LIKE 'MIK-FAKE-%'");
pasang_bukti_uji($db, $orderTotalLain, 'Bagus Pratama', 'bukti-tenggang-verifikasi');
$db->prepare("UPDATE payment_orders SET expires_at=? WHERE id=?")
    ->execute([date('c', time() - (payment_review_grace_days() + 1) * 86400),
        (int)$orderTotalLain['id']]);
expire_payment_orders();
check('order berbukti melewati masa tenggang dibersihkan kedaluwarsa',
    payment_order_by_reference($orderTotalLain['reference'])['status'] === 'expired');

check('reveal secret wajib kata sandi segar yang benar',
    account_password_fresh_confirm($accLimit, 'kata-sandi-uji', 'uji_reveal')
    && !account_password_fresh_confirm($accLimit, 'kata-sandi-salah', 'uji_reveal'));
$accVpnExpired = $accVpnA;
$accVpnExpired['sub_until'] = date('Y-m-d', strtotime('-1 day'));
check('tenant kedaluwarsa tidak bisa mengambil script router atau konfigurasi owner',
    vpn_router_script($accVpnExpired) === ''
    && vpn_owner_config($accVpnExpired) === '');
$db->prepare("UPDATE vpn_allocations SET status='frozen', frozen_reason='admin' WHERE account_id=?")
    ->execute([$a]);
$freezeDitolak = false;
try { vpn_provision($accVpnA, 'router', 'wireguard', 1011); }
catch (Throwable $ex) { $freezeDitolak = str_contains($ex->getMessage(), 'dibekukan admin'); }
check('tenant tidak bisa melewati freeze VPN admin dengan rotasi', $freezeDitolak
    && vpn_router_script($accVpnA) === '');
$db->prepare("UPDATE vpn_allocations SET status='active', frozen_reason=NULL WHERE account_id=?")
    ->execute([$a]);
check('konfigurasi owner ditolak untuk paket Standar',
    vpn_owner_config($accVpnA) === '');
try { vpn_revoke($accVpnA, 'router'); } catch (Throwable $ignored) {}
check('cabut router ikut mencabut owner',
    vpn_peer($a, 'router') === null && vpn_peer($a, 'owner') === null);
// Regresi sisa audit ulang: MIKHMON_ENV fail closed, deadline
// RouterOS keseluruhan, dan order gateway satu transaksi.
putenv('MIKHMON_ENV= Production ');
check('MIKHMON_ENV dinormalisasi trim dan huruf kecil',
    app_env() === 'production');
putenv('MIKHMON_ENV=STAGING ');
check('MIKHMON_ENV staging eksplisit tetap staging',
    app_env() === 'staging');
putenv('MIKHMON_ENV=prodution');
check('MIKHMON_ENV salah ketik diperlakukan production',
    app_env() === 'production');
putenv('MIKHMON_ENV=');
check('MIKHMON_ENV kosong diperlakukan production',
    app_env() === 'production');
putenv('MIKHMON_ENV= testing ');
check('MIKHMON_ENV testing lokal tetap jalan', app_env() === 'testing');
putenv('MIKHMON_ENV=testing');

$routerDeadline = new RouterOsClient('router.example.test', 8728, 'api', 'secret-uji');
$deadlineProp = new ReflectionProperty(RouterOsClient::class, 'deadline');
$deadlineProp->setAccessible(true);
$deadlineLampau = microtime(true) - 1;
$deadlineProp->setValue($routerDeadline, $deadlineLampau);
$deadlineDitolak = false;
try {
    $routerDeadline->talk(['/system/identity/print']);
} catch (Throwable $ex) {
    $deadlineDitolak = str_contains($ex->getMessage(), 'batas waktu total');
}
check('deadline RouterOS keseluruhan tidak di-reset talk berikutnya',
    $deadlineDitolak
    && $deadlineProp->getValue($routerDeadline) === $deadlineLampau);

putenv('MIKHMON_PAYMENT_PROVIDER=tripay');
$gatewayTenantId = buat_tenant($db, 'gateway-limit@test.local',
    date('Y-m-d', strtotime('+30 days')));
$accGateway = account_by_id_auth($gatewayTenantId);
$gatewayOrders = [];
foreach ([1, 3, 6, 12] as $bulanGateway) {
    $gatewayOrders[] = create_payment_order($accGateway, 'standar', $bulanGateway);
}
$gatewayKelima = create_payment_order($accGateway, 'plus', 1);
$gatewaySamaLagi = create_payment_order($accGateway, 'standar', 1);
// Tanpa kredensial gateway di test lokal, order gateway jatuh ke
// fallback QRIS statis. Yang dibuktikan di sini jalur gateway tetap
// menghormati batas empat order terbuka dan order sama dipakai ulang,
// pemeriksaan otoritatifnya berada di BEGIN IMMEDIATE yang sama
// dengan jalur manual.
check('order gateway dibatasi empat dan order sama dipakai ulang',
    count(array_filter($gatewayOrders, fn($o) => empty($o['error'])
        && !empty($o['gateway_error'])))
        === payment_max_open_orders_per_account()
    && !empty($gatewayKelima['error'])
    && ($gatewayKelima['provider'] ?? '') === 'tripay'
    && $gatewaySamaLagi['reference'] === $gatewayOrders[0]['reference']);
putenv('MIKHMON_PAYMENT_PROVIDER=manual');

// ---------- Test Regresi Audit v0.14.8 (Fase 0-2) ----------
// C2: Reset kata sandi publik ditolak untuk akun admin.
$adminAcc = $db->query("SELECT * FROM accounts WHERE role='admin' LIMIT 1")->fetch();
check('C2 reset kata sandi publik menolak akun admin',
    $adminAcc && !issue_password_reset($adminAcc)
    && !request_password_reset((string)$adminAcc['email'], '198.51.100.88'));

// C3: Auto-link Google ditolak untuk akun admin tanpa linkIntent, dan reset TOTP mencabut oauth_identities.
$db->prepare("DELETE FROM oauth_identities WHERE account_id=?")->execute([(int)$adminAcc['id']]);
$adminDomain = substr((string)$adminAcc['email'], strrpos((string)$adminAcc['email'], '@') + 1);
$autoLinkAdmin = google_resolve_identity([
    'sub' => 'subject-admin-autolink-test',
    'email' => (string)$adminAcc['email'],
    'email_verified' => true,
    'name' => 'Admin Auto',
    'hd' => $adminDomain,
], null, '198.51.100.89');
check('C3 auto-link Google akun admin tanpa sesi panel ditolak',
    !$autoLinkAdmin['ok'] && google_identity_for_account((int)$adminAcc['id']) === null);
$db->prepare("INSERT INTO oauth_identities(account_id,provider,subject,email_snapshot,created_at,last_login_at) VALUES(?,?,?,?,?,?)")
    ->execute([(int)$adminAcc['id'], 'google', 'subject-admin-reset-totp', (string)$adminAcc['email'], date('c'), date('c')]);
admin_totp_reset_account((int)$adminAcc['id'], 'uji reset totp');
check('C3 reset TOTP darurat ikut menghapus tautan Google admin',
    google_identity_for_account((int)$adminAcc['id']) === null);

// H3: subscription_segments mencegah manipulasi pending_plan (double standar & standar-lalu-plus).
$segTenantId = buat_tenant($db, 'segmen-uji@test.local', date('Y-m-d', strtotime('+10 days')));
$db->prepare("UPDATE accounts SET plan='plus' WHERE id=?")->execute([$segTenantId]);
$segAcc = account_by_id_auth($segTenantId);
$awalUntil = (string)$segAcc['sub_until'];
$ordS1 = create_payment_order($segAcc, 'standar', 1);
$resS1 = mark_payment_paid($ordS1['reference'], 'manual_qris_shopeepay', 'merchant:SEG-1');
$afterS1 = account_by_id_auth($segTenantId);
$ordS2 = create_payment_order($afterS1, 'standar', 1);
$resS2 = mark_payment_paid($ordS2['reference'], 'manual_qris_shopeepay', 'merchant:SEG-2');
$afterS2 = account_by_id_auth($segTenantId);
$ordP1 = create_payment_order($afterS2, 'plus', 1);
$resP1 = mark_payment_paid($ordP1['reference'], 'manual_qris_shopeepay', 'merchant:SEG-3');
$afterP1 = account_by_id_auth($segTenantId);
check('H3 segmen langganan tidak menimpa pending_plan_at pada order standar ganda atau plus berikutnya',
    $resS1['ok'] && $resS2['ok'] && $resP1['ok']
    && $afterS1['plan'] === 'plus' && $afterS1['pending_plan'] === 'standar' && $afterS1['pending_plan_at'] === $awalUntil
    && $afterS2['plan'] === 'plus' && $afterS2['pending_plan'] === 'standar' && $afterS2['pending_plan_at'] === $awalUntil
    && $afterP1['plan'] === 'plus' && $afterP1['pending_plan'] === 'standar' && $afterP1['pending_plan_at'] === $awalUntil);
// Simulasikan tanggal bergeser melewati awalUntil -> harus turun ke standar, dan masih punya pending plus!
$dayAfterPlus = date('Y-m-d', strtotime('+11 days'));
promote_due_subscription_segments($dayAfterPlus);
$afterSwitch = account_by_id_auth($segTenantId);
check('H3 promosi segmen otomatis turun ke standar lalu tetap menjadwalkan plus berikutnya',
    $afterSwitch['plan'] === 'standar' && $afterSwitch['pending_plan'] === 'plus'
    && $afterSwitch['pending_plan_at'] === date('Y-m-d', strtotime('+70 days')));

// H4: approve_manual_qris menolak bila expected_proof_hash dari form admin tidak cocok.
$toctouAcc = account_by_id_auth($segTenantId);
$ordToctou = create_payment_order($toctouAcc, 'standar', 1);
$fakeProofHash = hash('sha256', 'bukti-lama-admin');
$db->prepare("INSERT INTO payment_proof_hashes(proof_hash,order_id,account_id,created_at) VALUES(?,?,?,?)")
    ->execute([$fakeProofHash, (int)$ordToctou['id'], $segTenantId, date('c')]);
$db->prepare("UPDATE payment_orders SET status='awaiting_verification', payer_name='Budi Santoso', proof_file='dummy.png', proof_hash=? WHERE id=?")
    ->execute([$fakeProofHash, (int)$ordToctou['id']]);
$toctouBlocked = approve_manual_qris($ordToctou['reference'], (int)$adminAcc['id'], [
    'merchant_txn_id' => 'TXN-TOCTOU-1',
    'matched_amount' => (int)$ordToctou['amount'],
    'matched_payer_name' => 'Budi Santoso',
    'matched_paid_at' => date('Y-m-d\TH:i'),
    'expected_proof_hash' => hash('sha256', 'bukti-berbeda-sebelumnya'),
    'expected_payer_name' => 'Budi Santoso',
]);
check('H4 approve_manual_qris menolak bila expected_proof_hash dari snapshot form admin berubah',
    !$toctouBlocked['ok'] && payment_order_by_reference($ordToctou['reference'])['status'] === 'manual_review');

// H6: google_verify_id_token mempertahankan auth_time untuk google_reauth_fresh_matches.
putenv('MIKHMON_GOOGLE_CLIENT_ID=uji-client.apps.googleusercontent.com');
putenv('MIKHMON_GOOGLE_CLIENT_SECRET=secret-uji-lokal-bukan-asli');
$authTimeNow = time();
$jwtWithAuthTime = $buatIdTokenGoogle([
    'sub' => 'sub-reauth-auth-time',
    'email' => 'reauth.authtime@gmail.com',
    'email_verified' => true,
    'name' => 'Reauth Uji',
    'iat' => $authTimeNow - 5,
    'exp' => $authTimeNow + 3600,
    'auth_time' => $authTimeNow - 10,
], 'nonce-reauth-auth-time');
$verifiedWithAuthTime = google_verify_id_token($jwtWithAuthTime, 'nonce-reauth-auth-time', $googleJwksUji, $authTimeNow);
check('H6 google_verify_id_token mengembalikan auth_time untuk verifikasi segar',
    is_array($verifiedWithAuthTime) && ($verifiedWithAuthTime['auth_time'] ?? null) === $authTimeNow - 10);
putenv('MIKHMON_GOOGLE_CLIENT_ID=');
putenv('MIKHMON_GOOGLE_CLIENT_SECRET=');

// M7: Fallback CBC tak terautentikasi ditolak oleh decrypt_secret().
$cbcFake = base64_encode(random_bytes(16) . openssl_encrypt('rahasia', 'aes-256-cbc', app_key(), OPENSSL_RAW_DATA, str_repeat("\x01", 16)));
check('M7 decrypt_secret menolak ciphertext CBC tak terautentikasi',
    decrypt_secret($cbcFake) === '');

// M10: client_ip() scan murni kanan-ke-kiri dan tidak jatuh ke proxy IP karena kiri rusak.
putenv('MIKHMON_TRUSTED_PROXIES=172.30.77.1/32');
$_SERVER['REMOTE_ADDR'] = '172.30.77.1';
$_SERVER['HTTP_X_FORWARDED_FOR'] = 'sampah-palsu, 203.0.113.45';
$ipKanan = client_ip();
$_SERVER['HTTP_X_FORWARDED_FOR'] = '2001:0db8:0000:0000:0000:0000:0000:0001';
$ipV6Canon = client_ip();
unset($_SERVER['REMOTE_ADDR'], $_SERVER['HTTP_X_FORWARDED_FOR']);
putenv('MIKHMON_TRUSTED_PROXIES=');
check('M10 client_ip membaca kanan-ke-kiri dan mengkanonisasi IPv6',
    $ipKanan === '203.0.113.45' && $ipV6Canon === '2001:db8::1');

// M18: valid_gateway_checkout_url menolak javascript: dan domain asing.
check('M18 valid_gateway_checkout_url hanya menerima HTTPS domain gateway sah',
    valid_gateway_checkout_url('https://tripay.co.id/checkout/T123', 'tripay')
    && valid_gateway_checkout_url('https://passport.duitku.com/topup/1', 'duitku')
    && !valid_gateway_checkout_url('javascript:alert(1)', 'tripay')
    && !valid_gateway_checkout_url('https://evil.example/pay', 'tripay')
    && !valid_gateway_checkout_url('http://tripay.co.id/checkout/T123', 'tripay'));

// M26: email_outbox mengenkripsi isi email bertoken di DB.
$encMailTenant = buat_tenant($db, 'enc-outbox@test.local', date('Y-m-d', strtotime('+30 days')));
issue_password_reset(account_by_id_auth($encMailTenant));
$rawOutboxRow = $db->query("SELECT body FROM email_outbox WHERE recipient='enc-outbox@test.local' AND kind='password_reset' ORDER BY id DESC LIMIT 1")->fetch();
check('M26 isi email bertoken di email_outbox tersimpan terenkripsi bukan plaintext',
    $rawOutboxRow && is_encrypted_secret((string)$rawOutboxRow['body'])
    && !str_contains((string)$rawOutboxRow['body'], '#token=')
    && strlen(token_dari_outbox($db, 'enc-outbox@test.local', 'password_reset')) === 64);

// M1: vpn_fallback_port_ranges & script OpenVPN verify-server-certificate=yes & ROS 7 blackhole=yes.
check('M1/H11 script VPN RouterOS 7 blackhole=yes dan rentang fallback port 65535 aman',
    str_contains($scriptA, 'blackhole=yes')
    && vpn_fallback_port_ranges(65535, 8291) === '0-8290,8292-65534'
    && vpn_fallback_port_ranges(8291, 8291) === '0-8290,8292-65535');

// Regresi sesudah audit v0.14.8: material tanpa secret ditolak,
// promosi segmen yang sudah sinkron tidak mengubah apa apa, login
// sah mengembalikan catatan burst, dan ganti sandi admin ditolak jelas.
check('material VPN tanpa private key tidak lengkap dan tidak diaktifkan',
    !vpn_material_complete(['public_key' => 'x', 'preshared_key' => 'y', 'hub_public_key' => 'z'], 'wireguard')
    && vpn_material_complete(['private_key' => 'a', 'preshared_key' => 'b', 'public_key' => 'c', 'hub_public_key' => 'd'], 'wireguard')
    && !vpn_material_complete(['username' => 'u'], 'openvpn'));
check('promosi segmen yang sudah sinkron tidak mengubah akun lagi',
    promote_due_subscription_segments($dayAfterPlus) === 0
    && account_by_id_auth($segTenantId)['plan'] === 'standar');
$burstUji = [['masuk-burst-uji:' . bin2hex(random_bytes(4)), 1, 900]];
$burstPertama = rate_limit_allow($burstUji);
$burstKedua = rate_limit_allow($burstUji);
rate_limit_refund($burstUji);
check('login sah mengembalikan catatan burst, kegagalan tetap mengunci',
    $burstPertama && !$burstKedua && rate_limit_allow($burstUji));
$hashAdminSebelum = (string)$db->query("SELECT pass_hash FROM accounts WHERE role='admin' LIMIT 1")->fetch()['pass_hash'];
$adminGantiDitolak = false;
try {
    change_account_password((int)$adminAcc['id'], 'kata-sandi-admin-baru-panjang');
} catch (InvalidArgumentException $ex) {
    $adminGantiDitolak = true;
}
check('ganti kata sandi admin dari halaman akun ditolak jelas, hash tidak berubah',
    $adminGantiDitolak
    && (string)$db->query("SELECT pass_hash FROM accounts WHERE role='admin' LIMIT 1")->fetch()['pass_hash'] === $hashAdminSebelum);

echo "\nHasil: $pass lulus, $fail gagal\n";
exit($fail === 0 ? 0 : 1);
