<?php
declare(strict_types=1);

/**
 * Validasi konfigurasi SMTP, fail closed. Nilai secure yang salah
 * ketik tidak pernah jatuh ke koneksi plaintext lalu AUTH LOGIN,
 * konfigurasi tidak valid berarti gagal kirim dan tercatat di log
 * tanpa secret. Hanya tls (STARTTLS) dan ssl (TLS langsung) yang
 * diterima, none hanya di luar production untuk pengembangan lokal.
 */
function smtp_config_error(): ?string {
    $host = trim(envv('MIKHMON_SMTP_HOST'));
    $portRaw = trim(envv('MIKHMON_SMTP_PORT', '587'));
    $user = envv('MIKHMON_SMTP_USER');
    $pass = envv('MIKHMON_SMTP_PASSWORD');
    $from = trim(envv('MIKHMON_MAIL_FROM', 'mikhmon@vandiza.com'));
    $fromName = envv('MIKHMON_MAIL_FROM_NAME', 'Vandiza Tech');
    $secure = strtolower(trim(envv('MIKHMON_SMTP_SECURE', 'tls')));
    $hello = trim(envv('MIKHMON_MAIL_HELO', 'vandiza.com'));
    if ($host === '' || $user === '' || $pass === '') {
        return 'SMTP belum dikonfigurasi.';
    }
    if (!in_array($secure, ['tls', 'ssl'], true)
        && !($secure === 'none' && app_env() !== 'production')) {
        return 'MIKHMON_SMTP_SECURE tidak valid, isi tls atau ssl.';
    }
    if (!preg_match('/^[0-9]{1,5}$/', $portRaw)
        || (int)$portRaw < 1 || (int)$portRaw > 65535) {
        return 'MIKHMON_SMTP_PORT tidak valid.';
    }
    if (!filter_var($host, FILTER_VALIDATE_IP)
        && !preg_match('/^(?=.{1,253}$)[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?(?:\.[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?)*$/i', $host)) {
        return 'MIKHMON_SMTP_HOST tidak valid.';
    }
    if (!filter_var($from, FILTER_VALIDATE_EMAIL)
        || preg_match('/[\r\n]/', $fromName)
        || !preg_match('/^[a-z0-9.-]+$/i', $hello)) {
        return 'Konfigurasi pengirim SMTP tidak valid.';
    }
    return null;
}
function smtp_send(string $recipient, string $subject, string $body): array {
    $configError = smtp_config_error();
    if ($configError !== null) {
        error_log('smtp gagal kirim, konfigurasi tidak valid: ' . $configError);
        return ['ok' => false, 'message' => $configError];
    }
    if (!filter_var($recipient, FILTER_VALIDATE_EMAIL)) {
        error_log('smtp gagal kirim, alamat penerima tidak valid');
        return ['ok' => false, 'message' => 'Alamat penerima email tidak valid.'];
    }
    $host = trim(envv('MIKHMON_SMTP_HOST'));
    $port = (int)envv('MIKHMON_SMTP_PORT', '587');
    $user = envv('MIKHMON_SMTP_USER');
    $pass = envv('MIKHMON_SMTP_PASSWORD');
    $from = trim(envv('MIKHMON_MAIL_FROM', 'mikhmon@vandiza.com'));
    $fromName = envv('MIKHMON_MAIL_FROM_NAME', 'Vandiza Tech');
    $secure = strtolower(trim(envv('MIKHMON_SMTP_SECURE', 'tls')));
    $target = ($secure === 'ssl' ? 'ssl' : 'tcp') . "://$host:$port";
    $errno = 0; $errstr = '';
    $sock = @stream_socket_client($target, $errno, $errstr, 15, STREAM_CLIENT_CONNECT,
        stream_context_create(['ssl' => ['verify_peer' => true, 'verify_peer_name' => true, 'peer_name' => $host]]));
    if (!$sock) return ['ok' => false, 'message' => 'Koneksi SMTP gagal.'];
    stream_set_timeout($sock, 15);
    $read = function () use ($sock): string {
        $out = '';
        $lines = 0;
        while (($line = fgets($sock, 1024)) !== false) {
            $out .= $line;
            if (++$lines > 100 || strlen($out) > 65536) {
                throw new RuntimeException('Respons SMTP terlalu besar.');
            }
            if (strlen($line) >= 4 && $line[3] === ' ') break;
        }
        return $out;
    };
    $cmd = function (string $line, array $okCodes) use ($sock, $read): array {
        fwrite($sock, $line . "\r\n");
        $resp = $read();
        $code = (int)substr($resp, 0, 3);
        return ['ok' => in_array($code, $okCodes, true), 'code' => $code, 'response' => trim($resp)];
    };
    try {
        $greeting = $read();
        if ((int)substr($greeting, 0, 3) !== 220) throw new RuntimeException('SMTP menolak koneksi.');
        $hello = envv('MIKHMON_MAIL_HELO', 'vandiza.com');
        if (!$cmd("EHLO $hello", [250])['ok']) throw new RuntimeException('EHLO SMTP gagal.');
        if ($secure === 'tls') {
            if (!$cmd('STARTTLS', [220])['ok']) throw new RuntimeException('STARTTLS SMTP gagal.');
            if (!stream_socket_enable_crypto($sock, true, STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT | STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT)) {
                throw new RuntimeException('Enkripsi SMTP gagal.');
            }
            if (!$cmd("EHLO $hello", [250])['ok']) throw new RuntimeException('EHLO SMTP sesudah TLS gagal.');
        }
        if (!$cmd('AUTH LOGIN', [334])['ok']) throw new RuntimeException('AUTH SMTP gagal.');
        if (!$cmd(base64_encode($user), [334])['ok']) throw new RuntimeException('Username SMTP ditolak.');
        if (!$cmd(base64_encode($pass), [235])['ok']) throw new RuntimeException('Password SMTP ditolak.');
        if (!$cmd("MAIL FROM:<$from>", [250])['ok']) throw new RuntimeException('Pengirim SMTP ditolak.');
        if (!$cmd("RCPT TO:<$recipient>", [250, 251])['ok']) throw new RuntimeException('Penerima SMTP ditolak.');
        if (!$cmd('DATA', [354])['ok']) throw new RuntimeException('DATA SMTP gagal.');
        $headers = [
            'From: ' . $fromName . ' <' . $from . '>',
            'To: <' . $recipient . '>',
            'Subject: =?UTF-8?B?' . base64_encode($subject) . '?=',
            'MIME-Version: 1.0',
            'Content-Type: text/plain; charset=UTF-8',
            'Content-Transfer-Encoding: 8bit',
            'Date: ' . date(DATE_RFC2822),
            'Message-ID: <' . bin2hex(random_bytes(12)) . '@vandiza.com>',
        ];
        $safeBody = preg_replace('/^\./m', '..', str_replace(["\r\n", "\r"], "\n", $body));
        fwrite($sock, implode("\r\n", $headers) . "\r\n\r\n" . str_replace("\n", "\r\n", $safeBody) . "\r\n.\r\n");
        $resp = $read();
        if ((int)substr($resp, 0, 3) !== 250) throw new RuntimeException('SMTP menolak isi email.');
        $cmd('QUIT', [221]);
        return ['ok' => true, 'message' => 'Email terkirim.'];
    } catch (Throwable $ex) {
        return ['ok' => false, 'message' => $ex->getMessage()];
    } finally {
        fclose($sock);
    }
}

function process_email_outbox(int $limit = 20): array {
    $db = central_db();
    // Tautan token yang sudah kedaluwarsa tidak dikirim dan isinya
    // dihapus dari outbox sebelum antrean diproses.
    $scrubbed = purge_sensitive_email_outbox();
    // Pulihkan baris sending yang macet > 5 menit akibat proses sebelumnya mati.
    $db->prepare("UPDATE email_outbox SET status='failed', available_at=?
        WHERE status='sending' AND available_at<=?")
        ->execute([time(), time() - 300]);
    $st = $db->prepare("SELECT id FROM email_outbox WHERE status IN ('pending','failed') AND available_at<=? ORDER BY id LIMIT ?");
    $st->bindValue(1, time(), PDO::PARAM_INT);
    $st->bindValue(2, $limit, PDO::PARAM_INT);
    $st->execute();
    $candidateIds = array_map(static fn(array $r): int => (int)$r['id'], $st->fetchAll());
    $st->closeCursor();
    $sent = 0; $failed = 0;
    foreach ($candidateIds as $rowId) {
        // Klaim baris atomik sebelum memanggil SMTP agar worker lain tidak
        // mengirim ganda dan scrub konkuren tidak tertimpa balik.
        $db->exec('BEGIN IMMEDIATE');
        try {
            $claim = $db->prepare("UPDATE email_outbox SET status='sending', available_at=?
                WHERE id=? AND status IN ('pending','failed') AND available_at<=?");
            $claim->execute([time(), $rowId, time()]);
            if ($claim->rowCount() !== 1) {
                $db->exec('ROLLBACK');
                continue;
            }
            $stRow = $db->prepare("SELECT * FROM email_outbox WHERE id=?");
            $stRow->execute([$rowId]);
            $row = $stRow->fetch();
            $stRow->closeCursor();
            $db->exec('COMMIT');
        } catch (Throwable $ex) {
            try { $db->exec('ROLLBACK'); } catch (Throwable $ignored) {}
            throw $ex;
        }
        if (!$row) continue;
        $kind = (string)($row['kind'] ?? 'general');
        $sensitive = in_array($kind, sensitive_email_kinds(), true);
        if ($sensitive && !empty($row['sensitive_expires_at'])
            && (int)$row['sensitive_expires_at'] <= time()) {
            $db->prepare("UPDATE email_outbox SET status='dead', body=?, last_error=NULL WHERE id=? AND status='sending'")
                ->execute([email_outbox_scrubbed_body(), $rowId]);
            $scrubbed++;
            continue;
        }
        $plainBody = email_outbox_decrypt_body((string)$row['body'], $kind);
        if ($sensitive && ($plainBody === '' || $plainBody === email_outbox_scrubbed_body())) {
            $db->prepare("UPDATE email_outbox SET status='dead', body=?, last_error=NULL WHERE id=? AND status='sending'")
                ->execute([email_outbox_scrubbed_body(), $rowId]);
            $scrubbed++;
            continue;
        }
        $r = smtp_send((string)$row['recipient'], (string)$row['subject'], $plainBody);
        if ($r['ok']) {
            // Isi email bertoken dihapus begitu terkirim. Outbox hanya
            // menyimpan metadata bahwa email pernah terkirim.
            if ($sensitive) {
                $db->prepare("UPDATE email_outbox SET status='sent', attempts=attempts+1, last_error=NULL, sent_at=?, body=?
                    WHERE id=? AND status='sending'")
                    ->execute([date('c'), email_outbox_scrubbed_body(), $rowId]);
            } else {
                $db->prepare("UPDATE email_outbox SET status='sent', attempts=attempts+1, last_error=NULL, sent_at=?
                    WHERE id=? AND status='sending'")
                    ->execute([date('c'), $rowId]);
            }
            $sent++;
        } else {
            $attempts = (int)$row['attempts'] + 1;
            $delay = min(3600, 60 * (2 ** min(6, $attempts)));
            $dead = $attempts >= 8;
            // Jangan pernah menimpa kolom body kecuali saat scrubbing (dead),
            // dan kondisikan pada status='sending' agar scrub konkuren tidak
            // bisa dibatalkan.
            if ($dead && $sensitive) {
                $db->prepare("UPDATE email_outbox SET status='dead', attempts=?, last_error=?, available_at=?, body=?
                    WHERE id=? AND status='sending'")
                    ->execute([$attempts, mb_substr((string)$r['message'], 0, 200),
                        time() + $delay, email_outbox_scrubbed_body(), $rowId]);
            } else {
                $db->prepare("UPDATE email_outbox SET status=?, attempts=?, last_error=?, available_at=?
                    WHERE id=? AND status='sending'")
                    ->execute([$dead ? 'dead' : 'failed', $attempts,
                        mb_substr((string)$r['message'], 0, 200), time() + $delay, $rowId]);
            }
            $failed++;
        }
    }
    return ['sent' => $sent, 'failed' => $failed, 'scrubbed' => $scrubbed];
}
