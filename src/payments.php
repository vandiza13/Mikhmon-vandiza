<?php
declare(strict_types=1);

/**
 * Pembayaran Mikhmon.
 *
 * Jalur peluncuran terkunci Bagus 24 Desember 2026: satu QRIS statis
 * ShopeePay Merchant untuk semua order. Total transfer adalah harga paket
 * ditambah kode unik Rp1 sampai Rp999. Kode unik tidak dipakai order terbuka
 * lain dan tidak dipakai ulang selama masa karantina sesudah order tertutup.
 * Pelanggan wajib menulis nama pembayar dan mengunggah bukti. Admin
 * mencocokkan nominal persis, nama pembayar, waktu, dan bukti terhadap
 * riwayat merchant, lalu memasukkan ID transaksi merchant. ID transaksi
 * merchant dan berkas bukti yang sama tidak bisa dipakai untuk order lain.
 * Nominal yang tidak cocok masuk pemeriksaan manual, bukan aktivasi.
 * Aktivasi idempotent dan setiap langkah teraudit. Semua transisi
 * status, lunas, pemeriksaan manual, ditolak, dan unggah bukti,
 * atomik bersyarat status terbuka di dalam BEGIN IMMEDIATE dengan
 * pemeriksaan rowCount, jadi order yang sudah tertutup tidak bisa
 * ditimpa transisi lain dan masa aktif tidak bertambah dua kali.
 *
 * Kolom amount selalu total yang harus ditransfer. Kolom base_amount adalah
 * harga paket sebelum kode unik. Order gateway lama yang belum aktif tetap
 * memakai amount sebagai nominal gateway tanpa kode unik.
 */

function payment_open_statuses(): array {
    return ['pending', 'awaiting_verification', 'manual_review'];
}
function payment_order_ttl_hours(): int {
    return 24;
}
/** Batas order terbuka per akun, semua paket dan durasi digabung. */
function payment_max_open_orders_per_account(): int {
    return 4;
}
/**
 * Order berbukti yang menunggu verifikasi atau pemeriksaan manual
 * tidak kedaluwarsa pada umur order biasa, tetapi juga tidak boleh
 * menahan total nominal selamanya. Sesudah masa tenggang ini sejak
 * expires_at, order ditutup kedaluwarsa dan totalnya masuk karantina.
 */
function payment_review_grace_days(): int {
    return 30;
}
function qris_code_quarantine_days(): int {
    $days = (int)envv('MIKHMON_QRIS_CODE_QUARANTINE_DAYS', '14');
    return max(1, min(90, $days));
}
function qris_merchant_display_name(): string {
    $name = trim(envv('MIKHMON_QRIS_MERCHANT_NAME', 'Vandiza Tech'));
    return $name !== '' ? mb_substr($name, 0, 80) : 'Vandiza Tech';
}
function qris_static_image_path(): string {
    $path = trim(envv('MIKHMON_QRIS_STATIC_IMAGE'));
    if ($path !== '') return $path;
    return storage_dir() . '/payment_qr/qris-statis.png';
}
/** Konfigurasi QR statis dari berkas aman di luar folder publik dan repo. */
function qris_static_config(): array {
    static $config = null;
    if ($config !== null) return $config;
    $path = qris_static_image_path();
    $config = ['ready' => false, 'path' => $path, 'mime' => '',
        'merchant_name' => qris_merchant_display_name()];
    $realPath = is_file($path) ? realpath($path) : false;
    $publicDir = realpath(dirname(__DIR__) . '/public');
    if ($realPath !== false && $publicDir !== false
        && str_starts_with($realPath, $publicDir . DIRECTORY_SEPARATOR)) {
        // QR statis tidak boleh ditaruh di folder publik.
        return $config;
    }
    if (is_file($path)) {
        $size = (int)filesize($path);
        $mime = (new finfo(FILEINFO_MIME_TYPE))->file($path) ?: '';
        if ($size > 0 && $size <= 5 * 1024 * 1024
            && in_array($mime, ['image/jpeg', 'image/png', 'image/webp'], true)) {
            $config['ready'] = true;
            $config['mime'] = $mime;
        }
    }
    return $config;
}
function payment_provider_resolved(): string {
    $provider = strtolower(envv('MIKHMON_PAYMENT_PROVIDER', 'manual'));
    if ($provider === 'manual') $provider = 'manual_qris_shopeepay';
    if (!in_array($provider, ['manual_qris_shopeepay', 'tripay', 'duitku'], true)) {
        $provider = 'manual_qris_shopeepay';
    }
    return $provider;
}
function payment_order_by_reference(string $reference): ?array {
    $st = central_db()->prepare("SELECT * FROM payment_orders WHERE reference=?");
    $st->execute([$reference]);
    return $st->fetch() ?: null;
}
function payment_account_by_id(int $id): ?array {
    $st = central_db()->prepare("SELECT * FROM accounts WHERE id=?");
    $st->execute([$id]);
    return $st->fetch() ?: null;
}

/**
 * Kode yang sedang terpakai order terbuka atau masih karantina.
 *
 * Bila $baseAmount diisi, alokasi per total nominal: kode c dianggap
 * terpakai hanya bila ada order terbuka atau karantina dengan total
 * persis $baseAmount + c. Kode yang sama pada harga dasar lain tidak
 * menghalangi, jadi ruang kode tidak habis global oleh 999 order dari
 * semua harga. Order lama tetap terbaca karena totalnya ada di kolom
 * amount. Tanpa $baseAmount perilaku lama global dipertahankan untuk
 * pemanggil dan test lama.
 */
function qris_used_unique_codes(PDO $db, ?int $baseAmount = null): array {
    $used = [];
    if ($baseAmount !== null) {
        $st = $db->prepare("SELECT amount FROM payment_orders
            WHERE unique_code IS NOT NULL
            AND status IN ('pending','awaiting_verification','manual_review')
            AND amount > ? AND amount <= ?");
        $st->execute([$baseAmount, $baseAmount + 999]);
        foreach ($st->fetchAll() as $row) {
            $used[(int)$row['amount'] - $baseAmount] = true;
        }
        $cutoff = time() - qris_code_quarantine_days() * 86400;
        $st = $db->prepare("SELECT amount, COALESCE(closed_at, updated_at) AS closed_ref
            FROM payment_orders
            WHERE unique_code IS NOT NULL
            AND status IN ('paid','rejected','expired')
            AND amount > ? AND amount <= ?
            AND COALESCE(closed_at, updated_at) >= ?");
        $st->execute([$baseAmount, $baseAmount + 999,
            date('Y-m-d', $cutoff - 2 * 86400)]);
        foreach ($st->fetchAll() as $row) {
            $closedAt = strtotime((string)$row['closed_ref']);
            if ($closedAt !== false && $closedAt >= $cutoff) {
                $used[(int)$row['amount'] - $baseAmount] = true;
            }
        }
        return $used;
    }
    $rows = $db->query("SELECT unique_code FROM payment_orders
        WHERE unique_code IS NOT NULL
        AND status IN ('pending','awaiting_verification','manual_review')")->fetchAll();
    foreach ($rows as $row) $used[(int)$row['unique_code']] = true;
    $cutoff = time() - qris_code_quarantine_days() * 86400;
    $st = $db->prepare("SELECT unique_code, COALESCE(closed_at, updated_at) AS closed_ref
        FROM payment_orders
        WHERE unique_code IS NOT NULL
        AND status IN ('paid','rejected','expired')
        AND COALESCE(closed_at, updated_at) >= ?");
    $st->execute([date('Y-m-d', $cutoff - 2 * 86400)]);
    foreach ($st->fetchAll() as $row) {
        $closedAt = strtotime((string)$row['closed_ref']);
        if ($closedAt !== false && $closedAt >= $cutoff) {
            $used[(int)$row['unique_code']] = true;
        }
    }
    return $used;
}
function payment_open_order_count(PDO $db, int $accountId): int {
    $st = $db->prepare("SELECT COUNT(*) c FROM payment_orders
        WHERE account_id=?
        AND status IN ('pending','awaiting_verification','manual_review')");
    $st->execute([$accountId]);
    return (int)$st->fetch()['c'];
}

function create_payment_order(array $account, string $plan, int $months = 1): array {
    // Baca ulang akun dari database, jangan percaya salinan lama di sesi.
    // Akun yang emailnya belum terverifikasi tidak boleh membuat order.
    $freshAccount = payment_account_by_id((int)($account['id'] ?? 0));
    if (!$freshAccount || !account_email_verified($freshAccount)) {
        return ['error' => 'Verifikasi email Anda dulu sebelum membuat order pembayaran.',
            'reference' => '', 'amount' => 0, 'base_amount' => 0,
            'unique_code' => null, 'status' => 'pending',
            'provider' => payment_provider_resolved()];
    }
    $account = $freshAccount;
    $plan = $plan === 'plus' ? 'plus' : 'standar';
    $months = max(1, min(12, $months));
    $baseAmount = plan_price($plan) * $months;
    $provider = payment_provider_resolved();
    expire_payment_orders();
    $db = central_db();
    $findOpen = static function () use ($db, $account, $plan, $months) {
        $st = $db->prepare("SELECT * FROM payment_orders WHERE account_id=? AND plan=? AND months=?
            AND status IN ('pending','awaiting_verification','manual_review') ORDER BY id DESC LIMIT 1");
        $st->execute([(int)$account['id'], $plan, $months]);
        return $st->fetch() ?: null;
    };
    $existing = $findOpen();
    if ($existing) return $existing;
    if (payment_open_order_count($db, (int)$account['id'])
        >= payment_max_open_orders_per_account()) {
        audit((int)$account['id'], 'payment_order_limit',
            $plan . ' ' . $months . ' bulan');
        return ['error' => 'Anda masih punya order pembayaran terbuka. '
            . 'Selesaikan atau tunggu order itu kedaluwarsa sebelum membuat order baru.',
            'reference' => '', 'amount' => $baseAmount, 'base_amount' => $baseAmount,
            'unique_code' => null, 'status' => 'pending', 'provider' => $provider];
    }

    $reference = 'MIK-' . date('Ymd') . '-' . strtoupper(bin2hex(random_bytes(5)));
    $now = date('c');
    $expiresAt = date('c', time() + payment_order_ttl_hours() * 3600);
    $uniqueCode = null;
    $amount = $baseAmount;

    // Manual dan gateway memakai transaksi tulis yang sama. Pemeriksaan
    // order terbuka yang sama dan batas order terbuka per akun diulang
    // di dalam BEGIN IMMEDIATE, pemeriksaan sebelum transaksi hanya
    // jalan cepat. Tanpa ini dua permintaan gateway bersamaan bisa
    // sama sama lolos pemeriksaan awal lalu membuat order ganda atau
    // melewati batas. Alokasi kode unik manual juga di transaksi ini
    // agar dua order bersamaan tidak mendapat kode yang sama.
    $db->exec('BEGIN IMMEDIATE');
    try {
        $existing = $findOpen();
        if ($existing) {
            $db->exec('COMMIT');
            return $existing;
        }
        if (payment_open_order_count($db, (int)$account['id'])
            >= payment_max_open_orders_per_account()) {
            $db->exec('ROLLBACK');
            audit((int)$account['id'], 'payment_order_limit',
                $plan . ' ' . $months . ' bulan');
            return ['error' => 'Anda masih punya order pembayaran terbuka. '
                . 'Selesaikan atau tunggu order itu kedaluwarsa sebelum membuat order baru.',
                'reference' => '', 'amount' => $baseAmount, 'base_amount' => $baseAmount,
                'unique_code' => null, 'status' => 'pending', 'provider' => $provider];
        }
        if ($provider === 'manual_qris_shopeepay') {
            $used = qris_used_unique_codes($db, $baseAmount);
            $free = [];
            for ($code = 1; $code <= 999; $code++) {
                if (!isset($used[$code])) $free[] = $code;
            }
            if ($free === []) {
                $db->exec('ROLLBACK');
                audit((int)$account['id'], 'payment_code_exhausted', $plan . ' ' . $months . ' bulan');
                return ['error' => 'Kode pembayaran untuk total paket ini sedang penuh. Coba lagi nanti atau hubungi Vandiza Tech.',
                    'reference' => '', 'amount' => $baseAmount, 'base_amount' => $baseAmount,
                    'unique_code' => null, 'status' => 'pending', 'provider' => $provider];
            }
            $uniqueCode = $free[random_int(0, count($free) - 1)];
            $amount = $baseAmount + $uniqueCode;
        }
        $db->prepare("INSERT INTO payment_orders(account_id,reference,plan,amount,base_amount,unique_code,months,provider,status,expires_at,created_at,updated_at)
            VALUES(?,?,?,?,?,?,?,?,'pending',?,?,?)")
            ->execute([(int)$account['id'], $reference, $plan, $amount, $baseAmount, $uniqueCode,
                $months, $provider, $expiresAt, $now, $now]);
        $db->exec('COMMIT');
    } catch (Throwable $ex) {
        try { $db->exec('ROLLBACK'); } catch (Throwable $ignored) {}
        throw $ex;
    }
    $order = payment_order_by_reference($reference);

    if ($provider !== 'manual_qris_shopeepay') {
        $checkout = create_gateway_checkout($order, $account);
        if (!empty($checkout['checkout_url']) || !empty($checkout['provider_reference'])) {
            $db->prepare("UPDATE payment_orders SET checkout_url=?, provider_reference=?, updated_at=? WHERE id=?")
                ->execute([$checkout['checkout_url'] ?? null, $checkout['provider_reference'] ?? null, date('c'), (int)$order['id']]);
            $order = payment_order_by_reference($reference);
        } elseif (empty($checkout['ok'])) {
            // Gateway belum siap berarti order ini belum punya jalur bayar.
            // Tutup order gateway dan buat order QRIS statis berkode unik.
            $db->prepare("UPDATE payment_orders SET status='expired', closed_at=?, review_note=?, updated_at=? WHERE id=?")
                ->execute([date('c'), 'Gateway belum siap, diganti QRIS statis kode unik.', date('c'), (int)$order['id']]);
            audit((int)$account['id'], 'payment_gateway_fallback', $reference);
            putenv('MIKHMON_PAYMENT_PROVIDER=manual');
            try {
                $fallback = create_payment_order($account, $plan, $months);
            } finally {
                putenv('MIKHMON_PAYMENT_PROVIDER=' . $provider);
            }
            if (empty($fallback['error'])) {
                $fallback['gateway_error'] = $checkout['message'] ?? 'Gateway belum siap.';
            }
            return $fallback;
        }
    }

    audit((int)$account['id'], 'payment_order', $reference . ' ' . $plan . ' total ' . $amount
        . ($uniqueCode !== null ? ' kode unik ' . $uniqueCode : ''));
    if ($provider === 'manual_qris_shopeepay') {
        queue_email((string)$account['email'], 'Order pembayaran Mikhmon ' . $reference,
            "Halo {$account['name']},\n\nOrder $reference untuk paket " . plan_label($plan) . " $months bulan sudah dibuat.\n"
            . 'Harga paket ' . rupiah($baseAmount) . ' ditambah kode unik ' . rupiah((int)$uniqueCode)
            . ' menjadi total ' . rupiah($amount) . ".\n"
            . 'Pindai kode QRIS di menu Langganan lalu transfer persis ' . rupiah($amount)
            . '. Jangan dibulatkan, tiga digit terakhir adalah penanda order Anda. Periksa nama penerima '
            . qris_merchant_display_name() . " sebelum membayar.\n"
            . 'Order berlaku sampai ' . date('d M Y H:i', strtotime($expiresAt)) . " WIB. Sesudah membayar, wajib isi nama pembayar dan unggah bukti bayar di menu Langganan. Masa aktif bertambah sesudah pembayaran terverifikasi pada pukul 08.00 sampai 21.00 WIB.\n\nVandiza Tech");
        $adminEmail = envv('MIKHMON_ADMIN_EMAIL');
        if ($adminEmail !== '') {
            $qrNote = qris_static_config()['ready']
                ? 'QRIS statis sudah terpasang.'
                : 'PERINGATAN, berkas QRIS statis belum terpasang pada konfigurasi server.';
            queue_email($adminEmail, 'Order QRIS statis kode unik baru ' . $reference,
                "Order $reference dari {$account['business']} paket " . plan_label($plan) . " $months bulan. "
                . 'Harga ' . rupiah($baseAmount) . ' kode unik ' . rupiah((int)$uniqueCode)
                . ' total persis ' . rupiah($amount) . '. Berlaku sampai '
                . date('d M Y H:i', strtotime($expiresAt)) . " WIB. $qrNote");
        }
    } else {
        queue_email((string)$account['email'], 'Order pembayaran Mikhmon ' . $reference,
            "Halo {$account['name']},\n\nOrder $reference sebesar " . rupiah($amount)
            . " sudah dibuat. Selesaikan pembayaran di menu Langganan.\n\nVandiza Tech");
    }
    return $order;
}

/**
 * Tandai order lunas tepat satu kali. Pemanggilan ulang pada order yang
 * sudah lunas tidak menambah masa aktif lagi. Bila ID transaksi merchant
 * disertakan, ID itu wajib belum pernah dipakai order lain.
 */
function mark_payment_paid(string $reference, string $provider, string $providerReference = '', array $match = []): array {
    $db = central_db();
    $merchantTxnId = trim((string)($match['merchant_txn_id'] ?? ''));
    $db->exec('BEGIN IMMEDIATE');
    try {
        $st = $db->prepare("SELECT * FROM payment_orders WHERE reference=?");
        $st->execute([$reference]);
        $order = $st->fetch();
        if (!$order) {
            $db->exec('ROLLBACK');
            return ['ok' => false, 'message' => 'Order tidak ditemukan.'];
        }
        if ($order['status'] === 'paid') {
            $storedTxn = trim((string)($order['merchant_txn_id'] ?? ''));
            if ($merchantTxnId !== '' && $storedTxn !== ''
                && strtoupper($merchantTxnId) !== strtoupper($storedTxn)) {
                $db->exec('ROLLBACK');
                return ['ok' => false, 'conflict' => 'already_paid_other_txn',
                    'message' => 'Order sudah lunas dengan ID transaksi merchant lain.', 'order' => $order];
            }
            $db->exec('COMMIT');
            return ['ok' => true, 'message' => 'Order sudah lunas.', 'order' => $order];
        }
        if (!in_array($order['status'], payment_open_statuses(), true)) {
            $db->exec('ROLLBACK');
            return ['ok' => false, 'message' => 'Order tidak bisa dilunasi.'];
        }
        // Snapshot bukti yang sudah diperiksa admin wajib sama dengan
        // bukti pada order saat transaksi pelunasan berjalan. Bila
        // pelanggan mengganti bukti atau nama pembayar di tengah
        // pemeriksaan, pelunasan berhenti dan admin memeriksa ulang,
        // bukan melunasi bukti yang belum pernah ia lihat.
        if (array_key_exists('expected_proof_hash', $match)
            && (string)($order['proof_hash'] ?? '') !== (string)$match['expected_proof_hash']) {
            $db->exec('ROLLBACK');
            return ['ok' => false, 'conflict' => 'proof_changed',
                'message' => 'Bukti pembayaran berubah sesudah diperiksa. Periksa bukti terbaru dulu.',
                'order' => $order];
        }
        if (array_key_exists('expected_payer_name', $match)
            && (string)($order['payer_name'] ?? '') !== (string)$match['expected_payer_name']) {
            $db->exec('ROLLBACK');
            return ['ok' => false, 'conflict' => 'proof_changed',
                'message' => 'Nama pembayar berubah sesudah diperiksa. Periksa bukti terbaru dulu.',
                'order' => $order];
        }
        if ($merchantTxnId !== '') {
            $st = $db->prepare("SELECT reference FROM payment_orders
                WHERE merchant_txn_id IS NOT NULL AND UPPER(merchant_txn_id)=UPPER(?) AND id<>?");
            $st->execute([$merchantTxnId, (int)$order['id']]);
            $other = $st->fetch();
            if ($other) {
                $db->exec('ROLLBACK');
                return ['ok' => false, 'conflict' => 'merchant_txn_reused',
                    'message' => 'ID transaksi merchant sudah dipakai order ' . $other['reference'] . '.',
                    'order' => $order];
            }
        }
        $account = payment_account_by_id((int)$order['account_id']);
        if (!$account) {
            $db->exec('ROLLBACK');
            return ['ok' => false, 'message' => 'Akun tidak ditemukan.'];
        }
        if (!account_email_verified($account)) {
            // Order lama dari sebelum gerbang verifikasi tidak boleh
            // mengaktifkan masa aktif sebelum email pemilik terverifikasi.
            $db->exec('ROLLBACK');
            return ['ok' => false,
                'message' => 'Email pelanggan belum terverifikasi. Minta pelanggan memverifikasi email dulu, lalu setujui lagi.'];
        }
        sync_account_plan_projection($db, (int)$account['id'], date('Y-m-d'));
        $account = payment_account_by_id((int)$order['account_id']);
        $today = date('Y-m-d');
        $days = 30 * (int)$order['months'];
        $stillActive = strtotime((string)$account['sub_until']) >= strtotime($today);
        $now = date('c');
        // Hitung tanggal akhir berdasarkan ujung segmen terakhir (atau sub_until)
        // agar perubahan paket berlapis tidak saling menimpa.
        $stTail = $db->prepare("SELECT MAX(ends_at) max_end FROM subscription_segments WHERE account_id=?");
        $stTail->execute([(int)$account['id']]);
        $maxSegEnd = (string)($stTail->fetch()['max_end'] ?? '');
        $stTail->closeCursor();
        $tailDate = $stillActive ? max((string)$account['sub_until'], $maxSegEnd) : $today;
        $base = strtotime($tailDate);
        $until = date('Y-m-d', strtotime('+' . $days . ' days', $base));
        // Transisi order lebih dulu dan bersyarat status terbuka.
        // Masa aktif hanya bertambah bila transisi ini yang menang,
        // jadi pelunasan bersamaan tidak menambah masa aktif dua kali.
        $st = $db->prepare("UPDATE payment_orders SET status='paid', provider=?, provider_reference=?,
                merchant_txn_id=?, matched_amount=?, matched_payer_name=?, matched_paid_at=?,
                review_note=?, reviewed_by=?, reviewed_at=?, paid_at=?, closed_at=?, updated_at=?
            WHERE id=? AND status IN ('pending','awaiting_verification','manual_review')");
        $st->execute([$provider,
            $providerReference !== '' ? $providerReference : $order['provider_reference'],
            $merchantTxnId !== '' ? $merchantTxnId : $order['merchant_txn_id'],
            isset($match['matched_amount']) ? (int)$match['matched_amount'] : $order['matched_amount'],
            isset($match['matched_payer_name']) ? (string)$match['matched_payer_name'] : $order['matched_payer_name'],
            isset($match['matched_paid_at']) ? (string)$match['matched_paid_at'] : $order['matched_paid_at'],
            isset($match['review_note']) ? (string)$match['review_note'] : $order['review_note'],
            isset($match['reviewed_by']) ? (int)$match['reviewed_by'] : $order['reviewed_by'],
            isset($match['reviewed_by']) ? $now : $order['reviewed_at'],
            $now, $now, $now, (int)$order['id']]);
        if ($st->rowCount() !== 1) {
            $db->exec('ROLLBACK');
            return ['ok' => false, 'conflict' => 'status_changed',
                'message' => 'Status order berubah sesudah diperiksa. Muat ulang order ini.',
                'order' => payment_order_by_reference($reference)];
        }
        if ($stillActive) {
            if ($maxSegEnd === '' || $maxSegEnd < $today) {
                $db->prepare("INSERT INTO subscription_segments(account_id,plan,starts_at,ends_at,order_id,created_at) VALUES(?,?,?,?,NULL,?)")
                    ->execute([(int)$account['id'], (string)$account['plan'], $today, (string)$account['sub_until'], $now]);
            }
            $segStart = date('Y-m-d', strtotime('+1 day', strtotime($tailDate)));
            $db->prepare("INSERT INTO subscription_segments(account_id,plan,starts_at,ends_at,order_id,created_at) VALUES(?,?,?,?,?,?)")
                ->execute([(int)$account['id'], (string)$order['plan'], $segStart, $until, (int)$order['id'], $now]);
            sync_account_plan_projection($db, (int)$account['id'], $today);
        } else {
            $db->prepare("DELETE FROM subscription_segments WHERE account_id=?")->execute([(int)$account['id']]);
            $db->prepare("INSERT INTO subscription_segments(account_id,plan,starts_at,ends_at,order_id,created_at) VALUES(?,?,?,?,?,?)")
                ->execute([(int)$account['id'], (string)$order['plan'], $today, $until, (int)$order['id'], $now]);
            $db->prepare("UPDATE accounts SET plan=?, sub_until=?, pending_plan=NULL, pending_plan_at=NULL WHERE id=?")
                ->execute([$order['plan'], $until, (int)$account['id']]);
        }
        $db->exec('COMMIT');
    } catch (Throwable $ex) {
        try { $db->exec('ROLLBACK'); } catch (Throwable $ignored) {}
        throw $ex;
    }
    audit((int)$account['id'], 'payment_paid', $reference . ' total ' . (int)$order['amount']
        . ($merchantTxnId !== '' ? ' id merchant ' . $merchantTxnId : '')
        . ' sampai ' . $until);
    queue_email((string)$account['email'], 'Pembayaran Mikhmon diterima',
        "Halo {$account['name']},\n\nPembayaran {$reference} sebesar " . rupiah((int)$order['amount'])
        . ' sudah diterima. Paket ' . plan_label((string)$order['plan'])
        . " aktif sampai $until.\n\nTerima kasih.\nVandiza Tech");
    return ['ok' => true, 'message' => 'Pembayaran lunas, masa aktif sampai ' . $until . '.',
        'order' => payment_order_by_reference($reference)];
}

function sync_account_plan_projection(PDO $db, int $accountId, ?string $today = null): bool {
    $today ??= date('Y-m-d');
    $st = $db->prepare("SELECT id, plan, sub_until, pending_plan, pending_plan_at FROM accounts WHERE id=? AND role='tenant'");
    $st->execute([$accountId]);
    $acc = $st->fetch();
    $st->closeCursor();
    if (!$acc) return false;
    $stSeg = $db->prepare("SELECT * FROM subscription_segments WHERE account_id=? ORDER BY starts_at ASC, id ASC");
    $stSeg->execute([$accountId]);
    $segments = $stSeg->fetchAll();
    $stSeg->closeCursor();
    $currentPlan = (string)$acc['plan'];
    $newPlan = $currentPlan;
    $subUntil = (string)$acc['sub_until'];
    $pendingPlan = $acc['pending_plan'] ? (string)$acc['pending_plan'] : null;
    $pendingAt = $acc['pending_plan_at'] ? (string)$acc['pending_plan_at'] : null;
    if ($segments) {
        foreach ($segments as $seg) {
            if ((string)$seg['ends_at'] > $subUntil) {
                $subUntil = (string)$seg['ends_at'];
            }
            if ((string)$seg['starts_at'] <= $today && (string)$seg['ends_at'] >= $today) {
                $newPlan = (string)$seg['plan'];
            }
        }
        $pendingPlan = null;
        $pendingAt = null;
        foreach ($segments as $seg) {
            if ((string)$seg['starts_at'] > $today && (string)$seg['plan'] !== $newPlan) {
                $pendingPlan = (string)$seg['plan'];
                $pendingAt = date('Y-m-d', strtotime('-1 day', strtotime((string)$seg['starts_at'])));
                break;
            }
        }
    } elseif ($pendingPlan !== null && $pendingAt !== null && $pendingAt < $today) {
        $newPlan = $pendingPlan;
        $pendingPlan = null;
        $pendingAt = null;
    }
    if ($newPlan !== $currentPlan || $subUntil !== (string)$acc['sub_until']
        || $pendingPlan !== ($acc['pending_plan'] ? (string)$acc['pending_plan'] : null)
        || $pendingAt !== ($acc['pending_plan_at'] ? (string)$acc['pending_plan_at'] : null)) {
        $db->prepare("UPDATE accounts SET plan=?, sub_until=?, pending_plan=?, pending_plan_at=? WHERE id=?")
            ->execute([$newPlan, $subUntil, $pendingPlan, $pendingAt, $accountId]);
    }
    return $newPlan !== $currentPlan;
}

function promote_due_subscription_segments(?string $today = null): int {
    $today ??= date('Y-m-d');
    $db = central_db();
    // Hanya akun yang proyeksinya benar benar basi. Memilih semua
    // akun bersegmen aktif membuat worker mengambil lock tulis
    // SQLite per tenant tiap putaran 30 detik walau tidak ada
    // perubahan paket sama sekali.
    $st = $db->prepare("SELECT DISTINCT a.id FROM accounts a WHERE a.role='tenant' AND (
        (a.pending_plan IS NOT NULL AND a.pending_plan_at IS NOT NULL AND a.pending_plan_at < ?)
        OR EXISTS (SELECT 1 FROM subscription_segments s WHERE s.account_id=a.id
            AND s.starts_at <= ? AND s.ends_at >= ? AND s.plan <> a.plan)
        OR EXISTS (SELECT 1 FROM subscription_segments s WHERE s.account_id=a.id
            AND s.starts_at > ? AND s.plan <> a.plan
            AND (a.pending_plan IS NULL OR a.pending_plan <> s.plan
                OR a.pending_plan_at IS NULL
                OR a.pending_plan_at <> date(s.starts_at, '-1 day')))
    )");
    $st->execute([$today, $today, $today, $today]);
    $ids = array_map(static fn(array $r): int => (int)$r['id'], $st->fetchAll());
    $st->closeCursor();
    $changed = 0;
    foreach ($ids as $id) {
        $db->exec('BEGIN IMMEDIATE');
        try {
            if (sync_account_plan_projection($db, $id, $today)) {
                $changed++;
            }
            $db->exec('COMMIT');
        } catch (Throwable $ex) {
            try { $db->exec('ROLLBACK'); } catch (Throwable $ignored) {}
            throw $ex;
        }
    }
    return $changed;
}

function valid_gateway_checkout_url(string $url, string $provider = ''): bool {
    $parts = parse_url($url);
    if (!is_array($parts) || strtolower((string)($parts['scheme'] ?? '')) !== 'https') {
        return false;
    }
    $host = strtolower((string)($parts['host'] ?? ''));
    if ($host === '' || isset($parts['user']) || isset($parts['pass'])) {
        return false;
    }
    $allowedSuffixes = match ($provider) {
        'tripay' => ['tripay.co.id'],
        'duitku' => ['duitku.com'],
        default => ['tripay.co.id', 'duitku.com'],
    };
    foreach ($allowedSuffixes as $suffix) {
        if ($host === $suffix || str_ends_with($host, '.' . $suffix)) {
            return true;
        }
    }
    return false;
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
        $checkoutUrl = isset($data['checkout_url']) ? (string)$data['checkout_url'] : '';
        if ($checkoutUrl !== '' && !valid_gateway_checkout_url($checkoutUrl, 'tripay')) {
            return ['ok' => false, 'message' => 'URL pembayaran Tripay tidak valid.'];
        }
        return ['ok' => true, 'checkout_url' => $checkoutUrl !== '' ? $checkoutUrl : null,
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
        if (!$r['ok'] || !is_array($data) || empty($data['paymentUrl'])
            || !valid_gateway_checkout_url((string)$data['paymentUrl'], 'duitku')) {
            return ['ok' => false, 'message' => 'Duitku menolak membuat transaksi.'];
        }
        return ['ok' => true, 'checkout_url' => (string)$data['paymentUrl'],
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
        'pending' => 'Menunggu pembayaran dan bukti',
        'awaiting_verification' => 'Menunggu verifikasi',
        'manual_review' => 'Pemeriksaan manual',
        'paid' => 'Lunas',
        'rejected' => 'Ditolak',
        'expired' => 'Kedaluwarsa',
    ][$status] ?? $status;
}
function payment_provider_label_customer(string $provider): string {
    return 'Pembayaran QRIS';
}
function payment_provider_label(string $provider): string {
    return [
        'manual' => 'QRIS statis ShopeePay Merchant',
        'manual_qris_shopeepay' => 'QRIS statis ShopeePay Merchant',
        'duitku' => 'Duitku QRIS',
        'tripay' => 'Tripay QRIS',
    ][$provider] ?? $provider;
}
/**
 * Order pending tanpa bukti kedaluwarsa pada expires_at. Order
 * berbukti yang menunggu verifikasi atau pemeriksaan manual diberi
 * masa tenggang payment_review_grace_days() sejak expires_at, lalu
 * ditutup kedaluwarsa agar total nominalnya tidak tertahan selamanya.
 * Dipanggil berkala worker dan pada jalur order, jadi order lama
 * dibersihkan walau tidak ada pelanggan yang membuka halaman.
 */
function expire_payment_orders(): int {
    $db = central_db();
    // Syarat kedaluwarsa yang sama dipakai SELECT dan UPDATE. UPDATE
    // penutup wajib mengulanginya di WHERE, bukan hanya memeriksa
    // status terbuka: bukti yang diunggah, status yang berubah, atau
    // expires_at yang bergeser di antara SELECT dan UPDATE membuat
    // order tidak lagi memenuhi syarat dan tidak boleh ikut tertutup.
    $expiryCondition = "((status='pending' AND (proof_file IS NULL OR proof_file='')
            AND expires_at IS NOT NULL AND expires_at<?)
        OR (status IN ('awaiting_verification','manual_review')
            AND ((expires_at IS NOT NULL AND expires_at<?)
                OR (expires_at IS NULL AND created_at<?))))";
    $nowCutoff = date('c');
    $graceCutoff = date('c', time() - payment_review_grace_days() * 86400);
    $st = $db->prepare("SELECT * FROM payment_orders WHERE $expiryCondition");
    $st->execute([$nowCutoff, $graceCutoff, $graceCutoff]);
    $rows = $st->fetchAll();
    $closed = 0;
    foreach ($rows as $order) {
        $now = date('c');
        $st = $db->prepare("UPDATE payment_orders SET status='expired', closed_at=?, updated_at=?
            WHERE id=? AND $expiryCondition");
        $st->execute([$now, $now, (int)$order['id'],
            $nowCutoff, $graceCutoff, $graceCutoff]);
        if ($st->rowCount() > 0) {
            $closed++;
            audit((int)$order['account_id'], 'payment_expired', (string)$order['reference']
                . ' kode unik ' . (int)($order['unique_code'] ?? 0) . ' masuk karantina');
        }
    }
    return $closed;
}
function payment_file_dir(string $kind): string {
    $dir = storage_dir() . '/payment_' . ($kind === 'qr' ? 'qr' : 'proofs');
    if (!is_dir($dir)) mkdir($dir, 0770, true);
    return $dir;
}
function store_payment_upload(array $file): array {
    if (!is_int($file['error'] ?? null) || ($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK
        || !is_string($file['tmp_name'] ?? null) || $file['tmp_name'] === ''
        || !is_uploaded_file($file['tmp_name'])) {
        return ['ok' => false, 'message' => 'Berkas tidak terbaca.'];
    }
    $size = (int)($file['size'] ?? 0);
    if ($size <= 0 || $size > 5 * 1024 * 1024) return ['ok' => false, 'message' => 'Ukuran berkas maksimal 5 MB.'];
    $mime = (new finfo(FILEINFO_MIME_TYPE))->file($file['tmp_name']) ?: '';
    $allowed = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp', 'application/pdf' => 'pdf'];
    if (!isset($allowed[$mime])) return ['ok' => false, 'message' => 'Format berkas tidak didukung.'];
    $hash = hash_file('sha256', $file['tmp_name']);
    if ($hash === false) return ['ok' => false, 'message' => 'Berkas tidak terbaca.'];
    $name = bin2hex(random_bytes(18)) . '.' . $allowed[$mime];
    $target = payment_file_dir('proof') . '/' . $name;
    if (!move_uploaded_file($file['tmp_name'], $target)) return ['ok' => false, 'message' => 'Berkas gagal disimpan.'];
    @chmod($target, 0660);
    return ['ok' => true, 'file' => $name, 'mime' => $mime, 'hash' => $hash];
}
function normalize_payer_name(string $name): string {
    $name = mb_strtolower(trim($name));
    $name = preg_replace('/[^\p{L}\p{N}]+/u', ' ', $name) ?? '';
    return trim(preg_replace('/\s+/', ' ', $name) ?? '');
}
function clean_payer_name(string $name): string {
    return trim(preg_replace('/\s+/', ' ', $name) ?? '');
}
/**
 * Nama di riwayat merchant bisa terpotong atau tertopeng. Cocok bila sama
 * sesudah normalisasi, satu nama memuat nama lain, atau kata pertama yang
 * satu adalah awalan kata pertama yang lain. Selain itu admin wajib menulis
 * catatan pemeriksaan agar persetujuan tetap teraudit.
 */
function payer_names_match(string $declared, string $inHistory): bool {
    $a = normalize_payer_name($declared);
    $b = normalize_payer_name($inHistory);
    if ($a === '' || $b === '') return false;
    if ($a === $b) return true;
    $short = mb_strlen($a) <= mb_strlen($b) ? $a : $b;
    $long = $short === $a ? $b : $a;
    if (mb_strlen($short) >= 4 && str_contains($long, $short)) return true;
    $firstA = explode(' ', $a)[0];
    $firstB = explode(' ', $b)[0];
    $shortFirst = mb_strlen($firstA) <= mb_strlen($firstB) ? $firstA : $firstB;
    $longFirst = $shortFirst === $firstA ? $firstB : $firstA;
    return mb_strlen($shortFirst) >= 3 && str_starts_with($longFirst, $shortFirst);
}

/**
 * Pelanggan mengunggah bukti beserta nama pembayar. Berkas bukti yang sama
 * tidak pernah bisa dipakai order lain, termasuk sesudah order ditolak atau
 * bukti diganti, karena hash bukti tercatat permanen per order.
 */
function upload_payment_proof(string $reference, int $accountId, array $file, string $payerName = ''): array {
    expire_payment_orders();
    $order = payment_order_by_reference($reference);
    if (!$order || (int)$order['account_id'] !== $accountId) return ['ok' => false, 'message' => 'Order tidak ditemukan.'];
    $owner = payment_account_by_id($accountId);
    if (!$owner || !account_email_verified($owner)) {
        return ['ok' => false, 'message' => 'Verifikasi email Anda dulu sebelum mengirim bukti pembayaran.'];
    }
    if (!in_array($order['status'], payment_open_statuses(), true)) {
        return ['ok' => false, 'message' => 'Order tidak bisa menerima bukti.'];
    }
    $payerName = clean_payer_name($payerName);
    if (mb_strlen($payerName) < 2 || mb_strlen($payerName) > 80
        || !preg_match('/\p{L}/u', $payerName)) {
        return ['ok' => false, 'message' => 'Isi nama pembayar persis seperti nama pada aplikasi pembayaran Anda.'];
    }
    $stored = store_payment_upload($file);
    if (!$stored['ok']) return $stored;
    $db = central_db();
    $oldFile = '';
    $db->exec('BEGIN IMMEDIATE');
    try {
        $st = $db->prepare("SELECT * FROM payment_orders WHERE id=?");
        $st->execute([(int)$order['id']]);
        $fresh = $st->fetch();
        $st->closeCursor();
        if (!$fresh || !in_array($fresh['status'], payment_open_statuses(), true)) {
            $db->exec('ROLLBACK');
            @unlink(payment_file_dir('proof') . '/' . $stored['file']);
            return ['ok' => false, 'message' => 'Order tidak bisa menerima bukti.'];
        }
        $oldFile = (string)($fresh['proof_file'] ?? '');
        $st = $db->prepare("SELECT order_id FROM payment_proof_hashes WHERE proof_hash=?");
        $st->execute([$stored['hash']]);
        $registered = $st->fetch();
        $st->closeCursor();
        if ($registered && (int)$registered['order_id'] !== (int)$order['id']) {
            $db->exec('ROLLBACK');
            @unlink(payment_file_dir('proof') . '/' . $stored['file']);
            audit($accountId, 'payment_proof_reuse_blocked', $reference);
            return ['ok' => false,
                'message' => 'Bukti ini sudah pernah dipakai untuk order lain. Unggah bukti pembayaran order ini.'];
        }
        $oldExistsOnDisk = $oldFile !== '' && is_file(payment_file_dir('proof') . '/' . basename($oldFile));
        $sameProof = $registered && (int)$registered['order_id'] === (int)$order['id']
            && $oldExistsOnDisk && ($fresh['proof_hash'] ?? '') === $stored['hash'];
        if (!$registered) {
            $db->prepare("INSERT INTO payment_proof_hashes(proof_hash,order_id,account_id,created_at) VALUES(?,?,?,?)")
                ->execute([$stored['hash'], (int)$order['id'], $accountId, date('c')]);
        }
        $now = date('c');
        // Order yang sudah ditandai manual_review tetap berstatus manual_review
        // agar catatan pemeriksaan admin tidak tertutup re-upload pelanggan.
        $nextStatus = ($fresh['status'] === 'manual_review') ? 'manual_review' : 'awaiting_verification';
        if ($sameProof) {
            @unlink(payment_file_dir('proof') . '/' . $stored['file']);
            $st = $db->prepare("UPDATE payment_orders SET payer_name=?, status=?, updated_at=?
                WHERE id=? AND status IN ('pending','awaiting_verification','manual_review')");
            $st->execute([$payerName, $nextStatus, $now, (int)$order['id']]);
        } else {
            $st = $db->prepare("UPDATE payment_orders SET payer_name=?, proof_file=?, proof_mime=?, proof_hash=?,
                    proof_uploaded_at=?, status=?, updated_at=?
                WHERE id=? AND status IN ('pending','awaiting_verification','manual_review')");
            $st->execute([$payerName, $stored['file'], $stored['mime'], $stored['hash'],
                $now, $nextStatus, $now, (int)$order['id']]);
        }
        if ($st->rowCount() !== 1) {
            $db->exec('ROLLBACK');
            @unlink(payment_file_dir('proof') . '/' . $stored['file']);
            return ['ok' => false, 'message' => 'Order tidak bisa menerima bukti.'];
        }
        $db->exec('COMMIT');
    } catch (Throwable $ex) {
        try { $db->exec('ROLLBACK'); } catch (Throwable $ignored) {}
        @unlink(payment_file_dir('proof') . '/' . $stored['file']);
        throw $ex;
    }
    if (!$sameProof && $oldFile !== '' && $oldFile !== $stored['file']) {
        @unlink(payment_file_dir('proof') . '/' . basename($oldFile));
    }
    audit($accountId, 'payment_proof_uploaded', $reference . ' total ' . (int)$order['amount']);
    $adminEmail = envv('MIKHMON_ADMIN_EMAIL');
    if ($adminEmail !== '') {
        $account = payment_account_by_id($accountId);
        queue_email($adminEmail, 'Bukti QRIS menunggu verifikasi ' . $reference,
            "Bukti pembayaran order $reference sudah diunggah.\n"
            . 'Pelanggan ' . ($account['business'] ?? '') . ' nama pembayar ' . $payerName . ".\n"
            . 'Harga ' . rupiah((int)($order['base_amount'] ?? $order['amount']))
            . ' kode unik ' . rupiah((int)($order['unique_code'] ?? 0))
            . ' total persis ' . rupiah((int)$order['amount']) . ".\n"
            . 'Cocokkan nominal persis, nama pembayar, waktu, dan bukti terhadap riwayat ShopeePay Merchant, lalu masukkan ID transaksi merchant saat menyetujui. Nominal tidak cocok masuk pemeriksaan manual.');
    }
    return ['ok' => true, 'message' => 'Bukti bayar diterima, menunggu verifikasi.',
        'order' => payment_order_by_reference($reference)];
}

/**
 * Masukkan order terbuka ke pemeriksaan manual secara atomik. Order
 * dibaca ulang di dalam transaksi dan transisi bersyarat status
 * terbuka, jadi salinan order lama tidak bisa menimpa order yang
 * sudah lunas, ditolak, atau kedaluwarsa. Tanpa ini order lunas bisa
 * kembali terbuka lalu disetujui lagi dan masa aktif bertambah dua
 * kali.
 */
function flag_payment_manual_review(array $order, int $adminId, array $problems): array {
    $note = implode('; ', $problems);
    $db = central_db();
    $db->exec('BEGIN IMMEDIATE');
    try {
        $st = $db->prepare("SELECT * FROM payment_orders WHERE id=?");
        $st->execute([(int)($order['id'] ?? 0)]);
        $fresh = $st->fetch() ?: null;
        $st->closeCursor();
        if (!$fresh || !in_array($fresh['status'], payment_open_statuses(), true)) {
            $db->exec('ROLLBACK');
            return ['ok' => false, 'manual_review' => false,
                'conflict' => 'status_changed',
                'message' => 'Order sudah tertutup dan tidak bisa masuk pemeriksaan manual.',
                'order' => $fresh];
        }
        $wasManualReview = $fresh['status'] === 'manual_review';
        $now = date('c');
        $st = $db->prepare("UPDATE payment_orders SET status='manual_review', review_note=?,
                reviewed_by=?, reviewed_at=?, updated_at=?
            WHERE id=? AND status IN ('pending','awaiting_verification','manual_review')");
        $st->execute([mb_substr($note, 0, 500), $adminId, $now, $now, (int)$fresh['id']]);
        if ($st->rowCount() !== 1) {
            $db->exec('ROLLBACK');
            return ['ok' => false, 'manual_review' => false,
                'conflict' => 'status_changed',
                'message' => 'Status order berubah sesudah diperiksa. Muat ulang order ini.',
                'order' => payment_order_by_reference((string)$fresh['reference'])];
        }
        $db->exec('COMMIT');
    } catch (Throwable $ex) {
        try { $db->exec('ROLLBACK'); } catch (Throwable $ignored) {}
        throw $ex;
    }
    audit((int)$fresh['account_id'], 'payment_manual_review',
        $fresh['reference'] . ' admin ' . $adminId . ' ' . $note);
    if (!$wasManualReview) {
        $account = payment_account_by_id((int)$fresh['account_id']);
        if ($account) {
            queue_email((string)$account['email'], 'Pembayaran Mikhmon sedang diperiksa ' . $fresh['reference'],
                "Halo {$account['name']},\n\nPembayaran order {$fresh['reference']} sedang kami periksa manual. "
                . "Jangan membayar lagi untuk order ini. Kami kabari hasil pemeriksaannya, atau hubungi Vandiza Tech pada pukul 08.00 sampai 21.00 WIB bila perlu.\n\nVandiza Tech");
        }
    }
    return ['ok' => false, 'manual_review' => true,
        'message' => 'Order masuk pemeriksaan manual: ' . $note,
        'order' => payment_order_by_reference((string)$fresh['reference'])];
}

/**
 * Tolak order terbuka secara atomik. Order dibaca ulang di dalam
 * transaksi dan transisi bersyarat status terbuka, jadi penolakan
 * yang balapan dengan pelunasan tidak menimpa order yang sudah
 * lunas dan tidak membuka jalan aktivasi kedua.
 */
function reject_payment(string $reference, int $adminId, string $reason): array {
    $reason = trim(mb_substr($reason, 0, 300));
    $reason = trim(str_ireplace(['QRIS statis ShopeePay Merchant', 'QRIS dinamis ShopeePay Merchant nomor Vandiza Tech', 'ShopeePay Merchant nomor Vandiza Tech', 'ShopeePay Merchant', 'ShopeePay', 'nomor Vandiza Tech'], 'pembayaran', $reason));
    if ($reason === '') $reason = 'Pembayaran belum bisa diverifikasi.';
    $db = central_db();
    $db->exec('BEGIN IMMEDIATE');
    try {
        $st = $db->prepare("SELECT * FROM payment_orders WHERE reference=?");
        $st->execute([$reference]);
        $order = $st->fetch() ?: null;
        $st->closeCursor();
        if (!$order || !in_array($order['status'], payment_open_statuses(), true)) {
            $db->exec('ROLLBACK');
            return ['ok' => false, 'message' => 'Order tidak bisa ditolak.',
                'order' => $order];
        }
        $now = date('c');
        $st = $db->prepare("UPDATE payment_orders SET status='rejected', review_note=?, reviewed_by=?, reviewed_at=?, closed_at=?, updated_at=?
            WHERE id=? AND status IN ('pending','awaiting_verification','manual_review')");
        $st->execute([$reason, $adminId, $now, $now, $now, (int)$order['id']]);
        if ($st->rowCount() !== 1) {
            $db->exec('ROLLBACK');
            return ['ok' => false, 'message' => 'Order tidak bisa ditolak.',
                'order' => payment_order_by_reference($reference)];
        }
        $db->exec('COMMIT');
    } catch (Throwable $ex) {
        try { $db->exec('ROLLBACK'); } catch (Throwable $ignored) {}
        throw $ex;
    }
    audit((int)$order['account_id'], 'payment_rejected', $reference . ' admin ' . $adminId
        . ' kode unik ' . (int)($order['unique_code'] ?? 0) . ' masuk karantina');
    $account = payment_account_by_id((int)$order['account_id']);
    if ($account) queue_email((string)$account['email'], 'Pembayaran Mikhmon perlu diperiksa ' . $reference,
        "Halo {$account['name']},\n\nPembayaran order $reference belum bisa diverifikasi. Alasan: $reason\nBuat order baru atau hubungi Vandiza Tech bila pembayaran sudah masuk.\n\nVandiza Tech");
    return ['ok' => true, 'message' => 'Order ditolak.', 'order' => payment_order_by_reference($reference)];
}

/**
 * Admin menyetujui sesudah mencocokkan riwayat merchant.
 * $match wajib berisi merchant_txn_id, matched_amount, matched_payer_name,
 * dan matched_paid_at dari riwayat merchant. note wajib bila nama pembayar
 * di riwayat tidak cocok dengan nama yang ditulis pelanggan.
 * Ketidakcocokan apa pun masuk pemeriksaan manual tanpa aktivasi.
 */
function approve_manual_qris(string $reference, int $adminId, array $match = []): array {
    expire_payment_orders();
    $order = payment_order_by_reference($reference);
    if (!$order) return ['ok' => false, 'message' => 'Order tidak ditemukan.'];
    $merchantTxnId = trim(preg_replace('/\s+/', ' ', (string)($match['merchant_txn_id'] ?? '')) ?? '');
    if ($order['status'] === 'paid') {
        $storedTxn = trim((string)($order['merchant_txn_id'] ?? ''));
        if ($merchantTxnId !== '' && $storedTxn !== ''
            && strtoupper($merchantTxnId) !== strtoupper($storedTxn)) {
            audit((int)$order['account_id'], 'payment_approve_conflict',
                $reference . ' admin ' . $adminId . ' sudah lunas dengan ID merchant lain');
            return ['ok' => false, 'message' => 'Order sudah lunas dengan ID transaksi merchant lain.', 'order' => $order];
        }
        return ['ok' => true, 'message' => 'Order sudah lunas.', 'order' => $order];
    }
    if (!in_array($order['status'], ['awaiting_verification', 'manual_review'], true)
        || empty($order['proof_file'])) {
        return ['ok' => false, 'message' => 'Bukti pembayaran belum diunggah.'];
    }
    $problems = [];
    $orderAccount = payment_account_by_id((int)$order['account_id']);
    if (!$orderAccount || !account_email_verified($orderAccount)) {
        $problems[] = 'email pelanggan belum terverifikasi, minta pelanggan memverifikasi email dulu sebelum masa aktif ditambah';
    }
    if (empty($order['payer_name'])) {
        $problems[] = 'nama pembayar dari pelanggan belum ada, minta pelanggan mengunggah ulang bukti beserta nama pembayar';
    }
    if (empty($order['proof_hash'])) {
        $problems[] = 'bukti belum terdaftar hashnya, minta pelanggan mengunggah ulang bukti';
    } else {
        $st = central_db()->prepare("SELECT order_id FROM payment_proof_hashes WHERE proof_hash=?");
        $st->execute([(string)$order['proof_hash']]);
        $registered = $st->fetch();
        if (!$registered || (int)$registered['order_id'] !== (int)$order['id']) {
            $problems[] = 'bukti tidak terdaftar untuk order ini';
        }
    }
    if (mb_strlen($merchantTxnId) < 4 || mb_strlen($merchantTxnId) > 80) {
        $problems[] = 'ID transaksi merchant wajib diisi dari riwayat merchant';
    } else {
        $st = central_db()->prepare("SELECT reference FROM payment_orders
            WHERE merchant_txn_id IS NOT NULL AND UPPER(merchant_txn_id)=UPPER(?) AND id<>?");
        $st->execute([$merchantTxnId, (int)$order['id']]);
        $other = $st->fetch();
        if ($other) {
            $problems[] = 'ID transaksi merchant sudah dipakai order ' . $other['reference'];
        }
    }
    $matchedAmount = (int)preg_replace('/\D/', '', (string)($match['matched_amount'] ?? ''));
    if ($matchedAmount <= 0) {
        $problems[] = 'nominal di riwayat merchant wajib diisi';
    } elseif ($matchedAmount !== (int)$order['amount']) {
        $problems[] = 'nominal di riwayat ' . rupiah($matchedAmount)
            . ' tidak sama dengan total order ' . rupiah((int)$order['amount']);
    }
    $matchedPayer = clean_payer_name((string)($match['matched_payer_name'] ?? ''));
    $note = trim(mb_substr((string)($match['note'] ?? ''), 0, 300));
    if (mb_strlen($matchedPayer) < 2) {
        $problems[] = 'nama pembayar di riwayat merchant wajib diisi';
    } elseif (!empty($order['payer_name'])
        && !payer_names_match((string)$order['payer_name'], $matchedPayer)
        && $note === '') {
        $problems[] = 'nama pembayar di riwayat tidak cocok dengan nama dari pelanggan, isi catatan pemeriksaan bila memang orang yang sama';
    }
    $matchedPaidAtRaw = trim((string)($match['matched_paid_at'] ?? ''));
    $matchedPaidAt = $matchedPaidAtRaw !== '' ? strtotime($matchedPaidAtRaw) : false;
    if ($matchedPaidAt === false) {
        $problems[] = 'waktu transaksi di riwayat merchant wajib diisi';
    } else {
        $createdAt = strtotime((string)$order['created_at']);
        if ($createdAt !== false && $matchedPaidAt < $createdAt - 600) {
            $problems[] = 'waktu transaksi lebih awal dari order dibuat';
        }
        if ($matchedPaidAt > time() + 600) {
            $problems[] = 'waktu transaksi berada di masa depan';
        }
    }
    if ($problems !== []) {
        return flag_payment_manual_review($order, $adminId, $problems);
    }
    $reviewNote = 'Terverifikasi dari riwayat ShopeePay Merchant. Nominal persis '
        . rupiah($matchedAmount) . ', nama pembayar cocok, waktu '
        . date('d M Y H:i', $matchedPaidAt) . ' WIB.'
        . ($note !== '' ? ' Catatan admin: ' . $note : '');
    $expectedProofHash = array_key_exists('expected_proof_hash', $match)
        ? (string)$match['expected_proof_hash']
        : (string)($order['proof_hash'] ?? '');
    $expectedPayerName = array_key_exists('expected_payer_name', $match)
        ? (string)$match['expected_payer_name']
        : (string)($order['payer_name'] ?? '');
    $result = mark_payment_paid($reference, 'manual_qris_shopeepay', 'merchant:' . $merchantTxnId, [
        'expected_proof_hash' => $expectedProofHash,
        'expected_payer_name' => $expectedPayerName,
        'merchant_txn_id' => $merchantTxnId,
        'matched_amount' => $matchedAmount,
        'matched_payer_name' => $matchedPayer,
        'matched_paid_at' => date('c', $matchedPaidAt),
        'review_note' => $reviewNote,
        'reviewed_by' => $adminId,
    ]);
    if (!$result['ok'] && !empty($result['conflict'])) {
        $fresh = payment_order_by_reference($reference);
        if ($fresh && in_array($fresh['status'], ['awaiting_verification', 'manual_review'], true)) {
            return flag_payment_manual_review($fresh, $adminId, [$result['message']]);
        }
    }
    return $result;
}
