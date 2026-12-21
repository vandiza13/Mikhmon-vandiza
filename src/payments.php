<?php
declare(strict_types=1);

function create_payment_order(array $account, string $plan, int $months = 1): array {
    $plan = $plan === 'plus' ? 'plus' : 'standar';
    $months = max(1, min(12, $months));
    $amount = plan_price($plan) * $months;
    $reference = 'MIK-' . date('Ymd') . '-' . strtoupper(bin2hex(random_bytes(5)));
    $provider = strtolower(envv('MIKHMON_PAYMENT_PROVIDER', 'manual'));
    if (!in_array($provider, ['manual', 'tripay', 'duitku'], true)) $provider = 'manual';
    $now = date('c');
    central_db()->prepare("INSERT INTO payment_orders(account_id,reference,plan,amount,months,provider,status,expires_at,created_at,updated_at) VALUES(?,?,?,?,?,?,'pending',?,?,?)")
        ->execute([(int)$account['id'], $reference, $plan, $amount, $months, $provider,
            date('c', time() + 86400), $now, $now]);
    $order = payment_order_by_reference($reference);
    if ($provider !== 'manual') {
        $checkout = create_gateway_checkout($order, $account);
        if (!empty($checkout['checkout_url']) || !empty($checkout['provider_reference'])) {
            central_db()->prepare("UPDATE payment_orders SET checkout_url=?, provider_reference=?, updated_at=? WHERE id=?")
                ->execute([$checkout['checkout_url'] ?? null, $checkout['provider_reference'] ?? null, date('c'), (int)$order['id']]);
            $order = payment_order_by_reference($reference);
        } elseif (empty($checkout['ok'])) {
            central_db()->prepare("UPDATE payment_orders SET provider='manual', updated_at=? WHERE id=?")
                ->execute([date('c'), (int)$order['id']]);
            $order = payment_order_by_reference($reference);
            $order['gateway_error'] = $checkout['message'] ?? 'Gateway belum siap.';
        }
    }
    audit((int)$account['id'], 'payment_order', $reference . ' ' . $plan . ' ' . $amount);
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
        if ($order['status'] !== 'pending') { $db->rollBack(); return ['ok' => false, 'message' => 'Order tidak bisa dilunasi.']; }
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
        $method = envv('MIKHMON_DUITKU_METHOD', 'SP');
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
