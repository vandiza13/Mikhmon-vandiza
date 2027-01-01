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
    $st = $db->prepare("SELECT * FROM email_outbox WHERE status IN ('pending','failed') AND available_at<=? ORDER BY id LIMIT ?");
    $st->bindValue(1, time(), PDO::PARAM_INT);
    $st->bindValue(2, $limit, PDO::PARAM_INT);
    $st->execute();
    $sent = 0; $failed = 0;
    foreach ($st->fetchAll() as $row) {
        $sensitive = in_array((string)($row['kind'] ?? 'general'), sensitive_email_kinds(), true);
        if ($sensitive && !empty($row['sensitive_expires_at'])
            && (int)$row['sensitive_expires_at'] <= time()) {
            $db->prepare("UPDATE email_outbox SET status='dead', body=?, last_error=NULL WHERE id=?")
                ->execute([email_outbox_scrubbed_body(), (int)$row['id']]);
            $scrubbed++;
            continue;
        }
        $r = smtp_send((string)$row['recipient'], (string)$row['subject'], (string)$row['body']);
        if ($r['ok']) {
            // Isi email bertoken dihapus begitu terkirim. Outbox hanya
            // menyimpan metadata bahwa email pernah terkirim.
            $db->prepare("UPDATE email_outbox SET status='sent', attempts=attempts+1, last_error=NULL, sent_at=?, body=? WHERE id=?")
                ->execute([date('c'), $sensitive ? email_outbox_scrubbed_body() : (string)$row['body'], (int)$row['id']]);
            $sent++;
        } else {
            $attempts = (int)$row['attempts'] + 1;
            $delay = min(3600, 60 * (2 ** min(6, $attempts)));
            $dead = $attempts >= 8;
            // Pesan galat SMTP bersifat umum dan tidak memuat isi email
            // atau token. Isi hanya dipertahankan selagi masih akan
            // dicoba kirim ulang dan tokennya belum kedaluwarsa.
            $db->prepare("UPDATE email_outbox SET status=?, attempts=?, last_error=?, available_at=?, body=? WHERE id=?")
                ->execute([$dead ? 'dead' : 'failed', $attempts,
                    mb_substr((string)$r['message'], 0, 200), time() + $delay,
                    $dead && $sensitive ? email_outbox_scrubbed_body() : (string)$row['body'],
                    (int)$row['id']]);
            $failed++;
        }
    }
    return ['sent' => $sent, 'failed' => $failed, 'scrubbed' => $scrubbed];
}
