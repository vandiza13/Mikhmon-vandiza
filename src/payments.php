<?php
declare(strict_types=1);

function create_payment_order(array $account, string $plan, int $months = 1): array {
    $plan = $plan === 'plus' ? 'plus' : 'standar';
    $months = max(1, min(12, $months));
    $amount = plan_price($plan) * $months;
    expire_payment_orders();
    $st = central_db()->prepare("SELECT * FROM payment_orders WHERE account_id=? AND plan=? AND months=? AND status IN ('pending','awaiting_verification') ORDER BY id DESC LIMIT 1");
    $st->execute([(int)$account['id'], $plan, $months]);
    $existing = $st->fetch();
    if ($existing) return $existing;
    $reference = 'MIK-' . date('Ymd') . '-' . strtoupper(bin2hex(random_bytes(5)));
    $provider = strtolower(envv('MIKHMON_PAYMENT_PROVIDER', 'manual'));
    if ($provider === 'manual') $provider = 'manual_qris_shopeepay';
    if (!in_array($provider, ['manual_qris_shopeepay', 'tripay', 'duitku'], true)) $provider = 'manual_qris_shopeepay';
    $now = date('c');
    central_db()->prepare("INSERT INTO payment_orders(account_id,reference,plan,amount,months,provider,status,expires_at,created_at,updated_at) VALUES(?,?,?,?,?,?,'pending',?,?,?)")
        ->execute([(int)$account['id'], $reference, $plan, $amount, $months, $provider,
            date('c', time() + 86400), $now, $now]);
    $order = payment_order_by_reference($reference);
    if ($provider !== 'manual_qris_shopeepay') {
        $checkout = create_gateway_checkout($order, $account);
        if (!empty($checkout['checkout_url']) || !empty($checkout['provider_reference'])) {
            central_db()->prepare("UPDATE payment_orders SET checkout_url=?, provider_reference=?, updated_at=? WHERE id=?")
                ->execute([$checkout['checkout_url'] ?? null, $checkout['provider_reference'] ?? null, date('c'), (int)$order['id']]);
            $order = payment_order_by_reference($reference);
        } elseif (empty($checkout['ok'])) {
            central_db()->prepare("UPDATE payment_orders SET provider='manual_qris_shopeepay', updated_at=? WHERE id=?")
                ->execute([date('c'), (int)$order['id']]);
            $order = payment_order_by_reference($reference);
            $order['gateway_error'] = $checkout['message'] ?? 'Gateway belum siap.';
        }
    }
    audit((int)$account['id'], 'payment_order', $reference . ' ' . $plan . ' ' . $amount);
    queue_email((string)$account['email'], 'Order pembayaran Mikhmon ' . $reference,
        "Halo {$account['name']},\n\nOrder $reference sebesar " . rupiah($amount) . " sudah dibuat. Pembayaran berlaku 20 menit dan wajib kirim bukti bayar untuk verifikasi di menu Langganan.\n\nVandiza Tech");
    $adminEmail = envv('MIKHMON_ADMIN_EMAIL');
    if ($adminEmail !== '') queue_email($adminEmail, 'Order QRIS ShopeePay baru ' . $reference,
        "Order $reference dari {$account['business']} sebesar " . rupiah($amount) . " menunggu QRIS dinamis ShopeePay Merchant nomor Vandiza Tech.");
    return $order;
}
function payment_order_by_reference(string $reference): ?array {
    $st = central_db()->prepare("SELECT * FROM payment_orders WHERE reference=?");
    $st->execute([$reference]);
    return $st->fetch() ?: null;
}
function mark_payment_paid(string $reference, string $provider, string $providerReference = ''): array {
    $db = central_db();
    $db->beginTransaction();
    try {
        $st = $db->prepare("SELECT * FROM payment_orders WHERE reference=?");
        $st->execute([$reference]);
        $order = $st->fetch();
        if (!$order) { $db->rollBack(); return ['ok' => false, 'message' => 'Order tidak ditemukan.']; }
        if ($order['status'] === 'paid') { $db->commit(); return ['ok' => true, 'message' => 'Order sudah lunas.', 'order' => $order]; }
        if (!in_array($order['status'], ['pending','awaiting_verification'], true)) { $db->rollBack(); return ['ok' => false, 'message' => 'Order tidak bisa dilunasi.']; }
        $st = $db->prepare("SELECT * FROM accounts WHERE id=?");
        $st->execute([(int)$order['account_id']]);
        $account = $st->fetch();
        if (!$account) { $db->rollBack(); return ['ok' => false, 'message' => 'Akun tidak ditemukan.']; }
        $base = max(strtotime((string)$account['sub_until']), strtotime(date('Y-m-d')));
        $until = date('Y-m-d', strtotime('+' . (30 * (int)$order['months']) . ' days', $base));
        $db->prepare("UPDATE accounts SET plan=?, sub_until=?, status='active' WHERE id=?")
            ->execute([$order['plan'], $until, (int)$account['id']]);
        $db->prepare("UPDATE payment_orders SET status='paid', provider=?, provider_reference=?, paid_at=?, updated_at=? WHERE id=?")
            ->execute([$provider, $providerReference !== '' ? $providerReference : $order['provider_reference'], date('c'), date('c'), (int)$order['id']]);
        $db->commit();
        audit((int)$account['id'], 'payment_paid', $reference . ' sampai ' . $until);
        queue_email((string)$account['email'], 'Pembayaran Mikhmon diterima',
            "Halo {$account['name']},\n\nPembayaran {$reference} sudah diterima. Paket " . plan_label((string)$order['plan']) .
            " aktif sampai $until.\n\nTerima kasih.\nVandiza Tech");
        return ['ok' => true, 'message' => 'Pembayaran lunas, masa aktif sampai ' . $until . '.', 'order' => payment_order_by_reference($reference)];
    } catch (Throwable $ex) {
        if ($db->inTransaction()) $db->rollBack();
        throw $ex;
    }
}
function http_json_post(string $url, array $payload, array $headers = []): array {
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => json_encode($payload),
        CURLOPT_HTTPHEADER => array_merge(['Content-Type: application/json', 'Accept: application/json'], $headers),
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 20,
        CURLOPT_CONNECTTIMEOUT => 8,
    ]);
    $raw = curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    $error = curl_error($ch);
    curl_close($ch);
    $data = is_string($raw) ? json_decode($raw, true) : null;
    return ['ok' => $code >= 200 && $code < 300 && is_array($data), 'code' => $code, 'data' => $data, 'error' => $error];
}
function create_gateway_checkout(array $order, array $account): array {
    $provider = (string)$order['provider'];
    if ($provider === 'tripay') {
        $apiKey = envv('MIKHMON_TRIPAY_API_KEY');
        $privateKey = envv('MIKHMON_TRIPAY_PRIVATE_KEY');
        $merchantCode = envv('MIKHMON_TRIPAY_MERCHANT_CODE');
        $channel = envv('MIKHMON_TRIPAY_CHANNEL', 'QRIS');
        if ($apiKey === '' || $privateKey === '' || $merchantCode === '') {
            return ['ok' => false, 'message' => 'Kredensial Tripay belum lengkap.'];
        }
        $amount = (int)$order['amount'];
        $signature = hash_hmac('sha256', $merchantCode . $order['reference'] . $amount, $privateKey);
        $base = envv('MIKHMON_TRIPAY_BASE_URL', 'https://tripay.co.id/api');
        $r = http_json_post(rtrim($base, '/') . '/transaction/create', [
            'method' => $channel,
            'merchant_ref' => $order['reference'],
            'amount' => $amount,
            'customer_name' => $account['name'],
            'customer_email' => $account['email'],
            'order_items' => [[
                'sku' => 'MIKHMON-' . strtoupper((string)$order['plan']),
                'name' => 'Mikhmon ' . plan_label((string)$order['plan']) . ' ' . (int)$order['months'] . ' bulan',
                'price' => $amount,
                'quantity' => 1,
            ]],
            'return_url' => public_base_url() . '/app/langganan',
            'expired_time' => time() + 86400,
            'signature' => $signature,
        ], ['Authorization: Bearer ' . $apiKey]);
        $data = $r['data']['data'] ?? null;
        if (!$r['ok'] || !is_array($data)) return ['ok' => false, 'message' => 'Tripay menolak membuat transaksi.'];
        return ['ok' => true, 'checkout_url' => $data['checkout_url'] ?? null,
            'provider_reference' => $data['reference'] ?? null];
    }
    if ($provider === 'duitku') {
        $merchantCode = envv('MIKHMON_DUITKU_MERCHANT_CODE');
        $apiKey = envv('MIKHMON_DUITKU_API_KEY');
        $method = envv('MIKHMON_DUITKU_METHOD', 'SQ');
        if ($method === 'SP') $method = 'SQ';
        if ($merchantCode === '' || $apiKey === '') {
            return ['ok' => false, 'message' => 'Kredensial Duitku belum lengkap.'];
        }
        $amount = (int)$order['amount'];
        $signature = md5($merchantCode . $order['reference'] . $amount . $apiKey);
        $base = envv('MIKHMON_DUITKU_BASE_URL', 'https://passport.duitku.com/webapi');
        $r = http_json_post(rtrim($base, '/') . '/api/merchant/v2/inquiry', [
            'merchantCode' => $merchantCode,
            'paymentAmount' => $amount,
            'paymentMethod' => $method,
            'merchantOrderId' => $order['reference'],
            'productDetails' => 'Mikhmon ' . plan_label((string)$order['plan']) . ' ' . (int)$order['months'] . ' bulan',
            'email' => $account['email'],
            'customerVaName' => $account['name'],
            'callbackUrl' => public_base_url() . '/webhook/duitku',
            'returnUrl' => public_base_url() . '/app/langganan',
            'signature' => $signature,
            'expiryPeriod' => 1440,
        ]);
        $data = $r['data'] ?? null;
        if (!$r['ok'] || !is_array($data) || empty($data['paymentUrl'])) {
            return ['ok' => false, 'message' => 'Duitku menolak membuat transaksi.'];
        }
        return ['ok' => true, 'checkout_url' => $data['paymentUrl'],
            'provider_reference' => $data['reference'] ?? null];
    }
    return ['ok' => false, 'message' => 'Provider pembayaran tidak dikenal.'];
}
function record_payment_event(string $provider, string $eventKey, string $reference, string $rawBody, string $status): bool {
    try {
        central_db()->prepare("INSERT INTO payment_events(provider,event_key,reference,payload_hash,status,created_at) VALUES(?,?,?,?,?,?)")
            ->execute([$provider, $eventKey, $reference, hash('sha256', $rawBody), $status, date('c')]);
        return true;
    } catch (PDOException $ex) {
        return false;
    }
}

function payment_status_label(string $status): string {
    return [
        'pending' => 'Menunggu QR atau pembayaran',
        'awaiting_verification' => 'Menunggu verifikasi',
        'paid' => 'Lunas',
        'rejected' => 'Ditolak',
        'expired' => 'Kedaluwarsa',
    ][$status] ?? $status;
}
function payment_provider_label_customer(string $provider): string {
    return 'Pembayaran';
}
function payment_provider_label(string $provider): string {
    return [
        'manual' => 'QRIS ShopeePay Merchant',
        'manual_qris_shopeepay' => 'QRIS ShopeePay Merchant',
        'duitku' => 'Duitku QRIS',
        'tripay' => 'Tripay QRIS',
    ][$provider] ?? $provider;
}
function expire_payment_orders(): int {
    $db = central_db();
    $st = $db->prepare("SELECT * FROM payment_orders WHERE status IN ('pending','awaiting_verification') AND expires_at IS NOT NULL AND expires_at<?");
    $st->execute([date('c')]);
    $rows = $st->fetchAll();
    foreach ($rows as $order) {
        $db->prepare("UPDATE payment_orders SET status='expired', updated_at=? WHERE id=? AND status IN ('pending','awaiting_verification')")
            ->execute([date('c'), (int)$order['id']]);
        audit((int)$order['account_id'], 'payment_expired', (string)$order['reference']);
    }
    return count($rows);
}
function payment_file_dir(string $kind): string {
    $dir = storage_dir() . '/payment_' . ($kind === 'qr' ? 'qr' : 'proofs');
    if (!is_dir($dir)) mkdir($dir, 0770, true);
    return $dir;
}
function store_payment_upload(array $file, string $kind): array {
    if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || empty($file['tmp_name']) || !is_uploaded_file($file['tmp_name'])) {
        return ['ok' => false, 'message' => 'Berkas tidak terbaca.'];
    }
    $size = (int)($file['size'] ?? 0);
    if ($size <= 0 || $size > 5 * 1024 * 1024) return ['ok' => false, 'message' => 'Ukuran berkas maksimal 5 MB.'];
    $mime = (new finfo(FILEINFO_MIME_TYPE))->file($file['tmp_name']) ?: '';
    $allowed = $kind === 'qr'
        ? ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp']
        : ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp', 'application/pdf' => 'pdf'];
    if (!isset($allowed[$mime])) return ['ok' => false, 'message' => 'Format berkas tidak didukung.'];
    $name = bin2hex(random_bytes(18)) . '.' . $allowed[$mime];
    $target = payment_file_dir($kind) . '/' . $name;
    if (!move_uploaded_file($file['tmp_name'], $target)) return ['ok' => false, 'message' => 'Berkas gagal disimpan.'];
    @chmod($target, 0660);
    return ['ok' => true, 'file' => $name, 'mime' => $mime];
}
function issue_manual_qris(string $reference, array $file, int $adminId): array {
    expire_payment_orders();
    $order = payment_order_by_reference($reference);
    if (!$order || !in_array($order['status'], ['pending','awaiting_verification'], true)) {
        return ['ok' => false, 'message' => 'Order tidak bisa diberi QR.'];
    }
    $stored = store_payment_upload($file, 'qr');
    if (!$stored['ok']) return $stored;
    if (!empty($order['qr_file'])) @unlink(payment_file_dir('qr') . '/' . basename((string)$order['qr_file']));
    $issued = time();
    central_db()->prepare("UPDATE payment_orders SET provider='manual_qris_shopeepay', qr_file=?, qr_mime=?, qr_issued_at=?, qr_expires_at=?, status='pending', updated_at=? WHERE id=?")
        ->execute([$stored['file'], $stored['mime'], date('c', $issued), date('c', $issued + 1200), date('c'), (int)$order['id']]);
    audit((int)$order['account_id'], 'payment_qr_issued', $reference . ' admin ' . $adminId);
    $st = central_db()->prepare("SELECT * FROM accounts WHERE id=?"); $st->execute([(int)$order['account_id']]);
    $account = $st->fetch();
    if ($account) queue_email((string)$account['email'], 'Pembayaran Mikhmon siap ' . $reference,
        "Halo {$account['name']},\\n\\nPembayaran order $reference sudah siap di menu Langganan. Nominal persis " . rupiah((int)$order['amount']) . ". Pembayaran berlaku 20 menit dan wajib kirim bukti bayar untuk verifikasi.\\n\\nVandiza Tech");
    return ['ok' => true, 'message' => 'QRIS dinamis aktif 20 menit.', 'order' => payment_order_by_reference($reference)];
}
function upload_payment_proof(string $reference, int $accountId, array $file): array {
    expire_payment_orders();
    $order = payment_order_by_reference($reference);
    if (!$order || (int)$order['account_id'] !== $accountId) return ['ok' => false, 'message' => 'Order tidak ditemukan.'];
    if (!in_array($order['status'], ['pending','awaiting_verification'], true)) return ['ok' => false, 'message' => 'Order tidak bisa menerima bukti.'];
    if (empty($order['qr_issued_at']) || empty($order['qr_expires_at']) || strtotime((string)$order['qr_expires_at']) < time()) {
        return ['ok' => false, 'message' => 'Pembayaran belum siap atau sudah kedaluwarsa. Buat order baru.'];
    }
    $stored = store_payment_upload($file, 'proof');
    if (!$stored['ok']) return $stored;
    if (!empty($order['proof_file'])) @unlink(payment_file_dir('proof') . '/' . basename((string)$order['proof_file']));
    central_db()->prepare("UPDATE payment_orders SET proof_file=?, proof_mime=?, proof_uploaded_at=?, status='awaiting_verification', updated_at=? WHERE id=?")
        ->execute([$stored['file'], $stored['mime'], date('c'), date('c'), (int)$order['id']]);
    audit($accountId, 'payment_proof_uploaded', $reference);
    $adminEmail = envv('MIKHMON_ADMIN_EMAIL');
    if ($adminEmail !== '') queue_email($adminEmail, 'Bukti QRIS menunggu verifikasi ' . $reference,
        "Bukti pembayaran order $reference sudah diunggah. Cocokkan nominal, waktu, dan riwayat ShopeePay Merchant nomor Vandiza Tech sebelum menyetujui.");
    return ['ok' => true, 'message' => 'Bukti bayar diterima, menunggu verifikasi.', 'order' => payment_order_by_reference($reference)];
}
function reject_payment(string $reference, int $adminId, string $reason): array {
    $order = payment_order_by_reference($reference);
    if (!$order || !in_array($order['status'], ['pending','awaiting_verification'], true)) {
        return ['ok' => false, 'message' => 'Order tidak bisa ditolak.'];
    }
    $reason = trim(mb_substr($reason, 0, 300));
    $reason = trim(str_ireplace(['QRIS dinamis ShopeePay Merchant nomor Vandiza Tech', 'ShopeePay Merchant nomor Vandiza Tech', 'ShopeePay Merchant', 'ShopeePay', 'nomor Vandiza Tech'], 'pembayaran', $reason));
    if ($reason === '') $reason = 'Pembayaran belum bisa diverifikasi.';
    central_db()->prepare("UPDATE payment_orders SET status='rejected', review_note=?, reviewed_by=?, reviewed_at=?, updated_at=? WHERE id=?")
        ->execute([$reason, $adminId, date('c'), date('c'), (int)$order['id']]);
    audit((int)$order['account_id'], 'payment_rejected', $reference . ' admin ' . $adminId);
    $st = central_db()->prepare("SELECT * FROM accounts WHERE id=?"); $st->execute([(int)$order['account_id']]);
    $account = $st->fetch();
    if ($account) queue_email((string)$account['email'], 'Pembayaran Mikhmon perlu diperiksa ' . $reference,
        "Halo {$account['name']},\\n\\nPembayaran order $reference belum bisa diverifikasi. Alasan: $reason\\nBuat order baru atau hubungi Vandiza Tech bila pembayaran sudah masuk.\\n\\nVandiza Tech");
    return ['ok' => true, 'message' => 'Order ditolak.', 'order' => payment_order_by_reference($reference)];
}
function approve_manual_qris(string $reference, int $adminId): array {
    $order = payment_order_by_reference($reference);
    if (!$order) return ['ok' => false, 'message' => 'Order tidak ditemukan.'];
    if ($order['status'] === 'paid') return ['ok' => true, 'message' => 'Order sudah lunas.', 'order' => $order];
    if ($order['status'] !== 'awaiting_verification' || empty($order['proof_file'])) {
        return ['ok' => false, 'message' => 'Bukti pembayaran belum diunggah.'];
    }
    central_db()->prepare("UPDATE payment_orders SET reviewed_by=?, reviewed_at=?, review_note='Terverifikasi dari riwayat ShopeePay Merchant nomor Vandiza Tech.', updated_at=? WHERE id=?")
        ->execute([$adminId, date('c'), date('c'), (int)$order['id']]);
    return mark_payment_paid($reference, 'manual_qris_shopeepay', 'admin:' . $adminId);
}
