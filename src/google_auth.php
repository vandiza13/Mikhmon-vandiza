<?php
declare(strict_types=1);

/**
 * Login Google Mikhmon, keputusan Bagus 27 Desember 2026.
 *
 * Aturan yang ditegakkan modul ini:
 * 1. Alur authorization code server side dengan PKCE S256, state, dan
 *    nonce. Redirect URI production persis
 *    https://mikhmon.vandiza.com/auth/google/callback.
 * 2. ID token diverifikasi penuh sebelum dipercaya: tanda tangan RS256
 *    memakai JWKS Google, issuer, audience, masa berlaku, nonce, email
 *    terverifikasi, dan at_hash bila claim itu ada.
 * 3. Subject Google adalah penanda identitas. Email tidak dipakai
 *    sebagai penanda utama karena email Google bisa berubah.
 * 4. Akun baru Google terverifikasi boleh mulai trial. Akun lama hanya
 *    ditautkan bila email Google sama persis dan Google otoritatif atas
 *    email itu, yaitu Gmail atau Google Workspace dengan claim hd yang
 *    cocok, atau bila pemilik sedang masuk kata sandi ke akun yang sama
 *    lalu menautkan Google dari halaman akun atau panel admin. Aturan
 *    terakhir mencegah pengambilalihan akun email domain lain yang
 *    kepemilikannya bisa berubah sesudah akun Google dibuat.
 * 5. Login email kata sandi tetap cadangan. Admin yang masuk Google
 *    tetap melewati sesi terbatas TOTP yang sama seperti login kata
 *    sandi, Google tidak pernah membuka panel langsung.
 * 6. Client secret hanya dibaca dari environment server. Access token
 *    dan refresh token tidak disimpan. Kode callback, ID token, client
 *    secret, dan subject polos tidak ditulis ke audit.
 * 7. Bila client ID atau client secret belum ada, fitur nonaktif aman:
 *    tombol tidak tampil dan route Google menolak tanpa membuat sesi.
 */

function google_client_id(): string {
    return trim(envv('MIKHMON_GOOGLE_CLIENT_ID'));
}
function google_client_secret(): string {
    return trim(envv('MIKHMON_GOOGLE_CLIENT_SECRET'));
}
function google_config_state(): string {
    $clientId = google_client_id();
    $clientSecret = google_client_secret();
    if ($clientId === '' && $clientSecret === '') return 'nonaktif';
    if ($clientId === '' || $clientSecret === '') return 'sebagian';
    if (strlen($clientId) > 255
        || !preg_match('/^[A-Za-z0-9._-]+\.apps\.googleusercontent\.com$/', $clientId)
        || strlen($clientSecret) < 10 || strlen($clientSecret) > 512
        || preg_match('/\s/', $clientSecret)) {
        return 'tidak_valid';
    }
    return 'siap';
}
function google_login_enabled(): bool {
    return google_config_state() === 'siap';
}
function google_redirect_uri(): string {
    if (app_env() === 'production') {
        return 'https://mikhmon.vandiza.com/auth/google/callback';
    }
    return public_base_url() . '/auth/google/callback';
}
function google_authorization_url(string $state, string $nonce, string $codeVerifier,
        bool $reauth = false, string $loginHint = ''): string {
    $challenge = rtrim(strtr(base64_encode(hash('sha256', $codeVerifier, true)), '+/', '-_'), '=');
    $params = [
        'client_id' => google_client_id(),
        'redirect_uri' => google_redirect_uri(),
        'response_type' => 'code',
        'scope' => 'openid email profile',
        'state' => $state,
        'nonce' => $nonce,
        'code_challenge' => $challenge,
        'code_challenge_method' => 'S256',
        'access_type' => 'online',
        // Endpoint OAuth2 Google hanya menerima select_account/consent/none
        // (bukan prompt=login). Reauth meminta select_account + max_age=0 +
        // claims auth_time, lalu callback memeriksa kesegaran auth_time.
        'prompt' => 'select_account',
    ];
    if ($reauth) {
        $params['max_age'] = '0';
        $params['claims'] = json_encode(['id_token' => ['auth_time' => ['essential' => true]]], JSON_UNESCAPED_SLASHES);
    }
    if ($loginHint !== '') $params['login_hint'] = $loginHint;
    return 'https://accounts.google.com/o/oauth2/v2/auth?' . http_build_query(
        $params, '', '&', PHP_QUERY_RFC3986);
}

/**
 * Mulai satu percobaan OAuth pada sesi browser ini. State hanya
 * disimpan sebagai hash, nonce dan PKCE verifier disimpan terenkripsi
 * pada sesi server, semuanya kedaluwarsa 10 menit dan sekali pakai.
 * $linkAccount hanya diisi bila pengguna sudah masuk penuh dan meminta
 * menautkan Google dari halaman akun atau panel admin.
 */
function google_oauth_begin_session(?array $linkAccount = null, ?array $reauthIntent = null): string {
    $state = bin2hex(random_bytes(32));
    $nonce = bin2hex(random_bytes(32));
    $verifier = rtrim(strtr(base64_encode(random_bytes(48)), '+/', '-_'), '=');
    $_SESSION['google_oauth_state_hash'] = hash('sha256', $state);
    $_SESSION['google_oauth_nonce_enc'] = encrypt_secret($nonce);
    $_SESSION['google_oauth_verifier_enc'] = encrypt_secret($verifier);
    $_SESSION['google_oauth_expires_at'] = time() + 600;
    if ($linkAccount) {
        $_SESSION['google_oauth_link_account'] = (int)$linkAccount['id'];
        $_SESSION['google_oauth_link_version'] = (int)($linkAccount['session_version'] ?? 1);
    } else {
        unset($_SESSION['google_oauth_link_account'], $_SESSION['google_oauth_link_version']);
    }
    $loginHint = '';
    if ($reauthIntent) {
        $_SESSION['google_oauth_reauth_account'] = (int)$reauthIntent['account_id'];
        $_SESSION['google_oauth_reauth_version'] = (int)$reauthIntent['session_version'];
        $_SESSION['google_oauth_reauth_purpose'] = (string)$reauthIntent['purpose'];
        $loginHint = (string)($reauthIntent['email'] ?? '');
    } else {
        unset($_SESSION['google_oauth_reauth_account'],
            $_SESSION['google_oauth_reauth_version'],
            $_SESSION['google_oauth_reauth_purpose']);
    }
    return google_authorization_url($state, $nonce, $verifier,
        $reauthIntent !== null, $loginHint);
}
function google_oauth_clear_session(): void {
    unset($_SESSION['google_oauth_state_hash'], $_SESSION['google_oauth_nonce_enc'],
        $_SESSION['google_oauth_verifier_enc'], $_SESSION['google_oauth_expires_at'],
        $_SESSION['google_oauth_link_account'], $_SESSION['google_oauth_link_version'],
        $_SESSION['google_oauth_reauth_account'], $_SESSION['google_oauth_reauth_version'],
        $_SESSION['google_oauth_reauth_purpose']);
}
/**
 * Periksa state callback dan habiskan percobaan OAuth ini sebelum token
 * ditukar. State yang sama tidak bisa dipakai ulang walau penukaran
 * token gagal.
 *
 * @return array{ok:bool,message:string,nonce:string,code_verifier:string,link_intent:?array,reauth_intent:?array}
 */
function google_oauth_consume_session(string $state): array {
    $fail = ['ok' => false, 'message' => 'Login Google kedaluwarsa atau tidak valid. Coba lagi dari halaman masuk.',
        'nonce' => '', 'code_verifier' => '', 'link_intent' => null, 'reauth_intent' => null];
    $storedHash = (string)($_SESSION['google_oauth_state_hash'] ?? '');
    $expiresAt = (int)($_SESSION['google_oauth_expires_at'] ?? 0);
    $nonce = decrypt_secret((string)($_SESSION['google_oauth_nonce_enc'] ?? ''));
    $verifier = decrypt_secret((string)($_SESSION['google_oauth_verifier_enc'] ?? ''));
    $linkIntent = null;
    if (!empty($_SESSION['google_oauth_link_account'])) {
        $linkIntent = [
            'account_id' => (int)$_SESSION['google_oauth_link_account'],
            'session_version' => (int)($_SESSION['google_oauth_link_version'] ?? -1),
        ];
    }
    $reauthIntent = null;
    if (!empty($_SESSION['google_oauth_reauth_account'])) {
        $reauthIntent = [
            'account_id' => (int)$_SESSION['google_oauth_reauth_account'],
            'session_version' => (int)($_SESSION['google_oauth_reauth_version'] ?? -1),
            'purpose' => (string)($_SESSION['google_oauth_reauth_purpose'] ?? ''),
        ];
    }
    google_oauth_clear_session();
    if ($storedHash === '' || $state === '' || strlen($state) > 256
        || !hash_equals($storedHash, hash('sha256', $state))
        || $expiresAt <= time() || $nonce === '' || $verifier === '') {
        return $fail;
    }
    return ['ok' => true, 'message' => '', 'nonce' => $nonce,
        'code_verifier' => $verifier, 'link_intent' => $linkIntent,
        'reauth_intent' => $reauthIntent];
}

function google_base64url_decode(string $value): ?string {
    if ($value === '' || preg_match('/[^A-Za-z0-9_-]/', $value)) return null;
    $padded = strtr($value, '-_', '+/');
    $remainder = strlen($padded) % 4;
    if ($remainder === 1) return null;
    if ($remainder > 0) $padded .= str_repeat('=', 4 - $remainder);
    $decoded = base64_decode($padded, true);
    return $decoded === false ? null : $decoded;
}

/**
 * Permintaan HTTP hanya ke endpoint Google tetap yang dipanggil modul
 * ini. TLS diverifikasi, redirect tidak diikuti, waktu dan ukuran
 * respons dibatasi, dan isi respons tidak pernah dicatat ke log.
 *
 * @return array{status:int,body:string,headers:array<string,string>}
 */
function google_http_request(string $method, string $url, array $form = []): array {
    $allowed = [
        'https://oauth2.googleapis.com/token',
        'https://www.googleapis.com/oauth2/v3/certs',
    ];
    if (!in_array($url, $allowed, true) || !function_exists('curl_init')) {
        return ['status' => 0, 'body' => '', 'headers' => []];
    }
    $body = '';
    $headers = [];
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => false,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_TIMEOUT => 10,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2,
        CURLOPT_HTTPHEADER => ['Accept: application/json'],
        CURLOPT_HEADERFUNCTION => function ($ch, string $line) use (&$headers): int {
            $parts = explode(':', $line, 2);
            if (count($parts) === 2) {
                $headers[strtolower(trim($parts[0]))] = trim($parts[1]);
            }
            return strlen($line);
        },
        CURLOPT_WRITEFUNCTION => function ($ch, string $chunk) use (&$body): int {
            if (strlen($body) + strlen($chunk) > 262144) return 0;
            $body .= $chunk;
            return strlen($chunk);
        },
    ]);
    if ($method === 'POST') {
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($form, '', '&', PHP_QUERY_RFC3986));
        curl_setopt($ch, CURLOPT_HTTPHEADER, [
            'Accept: application/json',
            'Content-Type: application/x-www-form-urlencoded',
        ]);
    }
    $ok = curl_exec($ch);
    $status = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    curl_close($ch);
    if ($ok === false) return ['status' => 0, 'body' => '', 'headers' => []];
    return ['status' => $status, 'body' => $body, 'headers' => $headers];
}

function google_jwks_cache_path(): string {
    return storage_dir() . '/google_jwks_cache.json';
}
function google_jwks_valid(array $jwks): bool {
    if (!isset($jwks['keys']) || !is_array($jwks['keys'])
        || count($jwks['keys']) < 1 || count($jwks['keys']) > 20) {
        return false;
    }
    $validRsa = 0;
    foreach ($jwks['keys'] as $key) {
        if (!is_array($key) || empty($key['kid']) || empty($key['kty'])) {
            return false;
        }
        if ($key['kty'] === 'RSA') {
            if (empty($key['n']) || empty($key['e'])) return false;
            $validRsa++;
        }
    }
    return $validRsa > 0;
}
/**
 * Ambil JWKS Google dengan cache sesuai Cache-Control, dibatasi paling
 * lama satu jam. Cache basi hanya dipakai bila Google tidak terjangkau
 * dan umurnya belum lewat 24 jam. $transport hanya untuk test lokal.
 */
function google_fetch_jwks(bool $forceRefresh = false, ?callable $transport = null): ?array {
    $cachePath = google_jwks_cache_path();
    $cached = null;
    if (is_file($cachePath)) {
        $decoded = json_decode((string)file_get_contents($cachePath), true);
        if (is_array($decoded) && isset($decoded['jwks']) && is_array($decoded['jwks'])
            && google_jwks_valid($decoded['jwks'])) {
            $cached = $decoded;
            if (!$forceRefresh && (int)($decoded['expires_at'] ?? 0) > time()) {
                return $decoded['jwks'];
            }
        }
    }
    $response = $transport
        ? $transport('GET', 'https://www.googleapis.com/oauth2/v3/certs', [])
        : google_http_request('GET', 'https://www.googleapis.com/oauth2/v3/certs');
    if (($response['status'] ?? 0) === 200) {
        $jwks = json_decode((string)($response['body'] ?? ''), true);
        if (is_array($jwks) && google_jwks_valid($jwks)) {
            $maxAge = 3600;
            $cacheControl = (string)($response['headers']['cache-control'] ?? '');
            if (preg_match('/max-age=(\d+)/', $cacheControl, $m)) {
                $maxAge = max(300, min(3600, (int)$m[1]));
            }
            $payload = json_encode([
                'fetched_at' => time(),
                'expires_at' => time() + $maxAge,
                'jwks' => $jwks,
            ], JSON_UNESCAPED_SLASHES);
            if ($payload !== false) {
                $tmp = $cachePath . '.tmp.' . bin2hex(random_bytes(4));
                if (file_put_contents($tmp, $payload, LOCK_EX) !== false) {
                    @chmod($tmp, 0600);
                    @rename($tmp, $cachePath);
                }
            }
            return $jwks;
        }
    }
    if ($cached && (int)($cached['fetched_at'] ?? 0) > time() - 86400) {
        return $cached['jwks'];
    }
    return null;
}

function google_der_length(int $length): string {
    if ($length < 128) return chr($length);
    $bytes = '';
    while ($length > 0) {
        $bytes = chr($length & 0xFF) . $bytes;
        $length >>= 8;
    }
    return chr(0x80 | strlen($bytes)) . $bytes;
}
function google_der_tlv(int $tag, string $content): string {
    return chr($tag) . google_der_length(strlen($content)) . $content;
}
function google_rsa_jwk_pem(array $jwk): ?string {
    $modulus = google_base64url_decode((string)($jwk['n'] ?? ''));
    $exponent = google_base64url_decode((string)($jwk['e'] ?? ''));
    if ($modulus === null || $exponent === null || $modulus === '' || $exponent === '') {
        return null;
    }
    $modulus = ltrim($modulus, "\x00");
    $exponent = ltrim($exponent, "\x00");
    if ($modulus === '' || $exponent === '' || strlen($modulus) < 256 || strlen($modulus) > 1024) {
        return null;
    }
    if ((ord($modulus[0]) & 0x80) !== 0) $modulus = "\x00" . $modulus;
    if ((ord($exponent[0]) & 0x80) !== 0) $exponent = "\x00" . $exponent;
    $rsaPublicKey = google_der_tlv(0x30,
        google_der_tlv(0x02, $modulus) . google_der_tlv(0x02, $exponent));
    $algorithm = google_der_tlv(0x30,
        google_der_tlv(0x06, "\x2a\x86\x48\x86\xf7\x0d\x01\x01\x01")
        . google_der_tlv(0x05, ''));
    $subjectPublicKeyInfo = google_der_tlv(0x30,
        $algorithm . google_der_tlv(0x03, "\x00" . $rsaPublicKey));
    return "-----BEGIN PUBLIC KEY-----\n"
        . chunk_split(base64_encode($subjectPublicKeyInfo), 64, "\n")
        . "-----END PUBLIC KEY-----\n";
}

/**
 * Verifikasi ID token Google. Mengembalikan claim yang sudah
 * dinormalisasi, atau null bila satu pemeriksaan saja gagal.
 * $jwks dan $now hanya untuk test lokal dengan kunci uji.
 */
function google_verify_id_token(string $idToken, string $expectedNonce,
        ?array $jwks = null, ?int $now = null, string $accessToken = ''): ?array {
    $now ??= time();
    if (!google_login_enabled() || $expectedNonce === '' || strlen($idToken) > 16384) {
        return null;
    }
    $parts = explode('.', $idToken);
    if (count($parts) !== 3) return null;
    [$headerPart, $payloadPart, $signaturePart] = $parts;
    $headerJson = google_base64url_decode($headerPart);
    $payloadJson = google_base64url_decode($payloadPart);
    $signature = google_base64url_decode($signaturePart);
    if ($headerJson === null || $payloadJson === null || $signature === null) return null;
    $header = json_decode($headerJson, true);
    $claims = json_decode($payloadJson, true);
    if (!is_array($header) || !is_array($claims)
        || ($header['alg'] ?? '') !== 'RS256'
        || !is_string($header['kid'] ?? null) || $header['kid'] === ''
        || strlen($header['kid']) > 256) {
        return null;
    }
    if ($jwks === null) {
        $jwks = google_fetch_jwks(false);
        $kidFound = false;
        foreach (($jwks['keys'] ?? []) as $key) {
            if (is_array($key) && hash_equals((string)($key['kid'] ?? ''), $header['kid'])) {
                $kidFound = true;
                break;
            }
        }
        if (!$kidFound) $jwks = google_fetch_jwks(true);
    }
    if (!is_array($jwks) || !google_jwks_valid($jwks)) return null;
    $pem = null;
    foreach ($jwks['keys'] as $key) {
        if (!is_array($key) || !hash_equals((string)($key['kid'] ?? ''), $header['kid'])) continue;
        if (($key['kty'] ?? '') !== 'RSA'
            || (isset($key['use']) && $key['use'] !== 'sig')
            || (isset($key['alg']) && $key['alg'] !== 'RS256')) {
            return null;
        }
        $pem = google_rsa_jwk_pem($key);
        break;
    }
    if ($pem === null) return null;
    $verified = openssl_verify($headerPart . '.' . $payloadPart, $signature,
        $pem, OPENSSL_ALGO_SHA256);
    if ($verified !== 1) return null;

    $issuer = (string)($claims['iss'] ?? '');
    if (!in_array($issuer, ['https://accounts.google.com', 'accounts.google.com'], true)) {
        return null;
    }
    $audience = $claims['aud'] ?? null;
    $audienceOk = is_string($audience) && hash_equals(google_client_id(), $audience);
    if (is_array($audience)) {
        $audienceOk = in_array(google_client_id(), $audience, true)
            && is_string($claims['azp'] ?? null)
            && hash_equals(google_client_id(), (string)$claims['azp']);
    }
    if (!$audienceOk) return null;
    if (isset($claims['azp']) && (!is_string($claims['azp'])
        || !hash_equals(google_client_id(), $claims['azp']))) {
        return null;
    }
    $exp = $claims['exp'] ?? null;
    $iat = $claims['iat'] ?? null;
    if (!is_int($exp) || !is_int($iat) || $exp <= $now || $iat > $now + 300
        || $exp - $iat > 86400 || $iat < $now - 86400) {
        return null;
    }
    if (isset($claims['nbf']) && (!is_int($claims['nbf']) || $claims['nbf'] > $now + 300)) {
        return null;
    }
    if (!is_string($claims['nonce'] ?? null)
        || !hash_equals($expectedNonce, (string)$claims['nonce'])) {
        return null;
    }
    $subject = $claims['sub'] ?? null;
    if (!is_string($subject) || $subject === '' || strlen($subject) > 255
        || preg_match('/[^\x21-\x7E]/', $subject)) {
        return null;
    }
    $email = strtolower(trim((string)($claims['email'] ?? '')));
    $emailVerified = ($claims['email_verified'] ?? null) === true
        || ($claims['email_verified'] ?? null) === 'true';
    if (!filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 254 || !$emailVerified) {
        return null;
    }
    if (isset($claims['at_hash'])) {
        if ($accessToken === '' || !is_string($claims['at_hash'])) return null;
        $expectedAtHash = rtrim(strtr(base64_encode(
            substr(hash('sha256', $accessToken, true), 0, 16)), '+/', '-_'), '=');
        if (!hash_equals($expectedAtHash, $claims['at_hash'])) return null;
    }
    $name = is_string($claims['name'] ?? null) ? trim($claims['name']) : '';
    $name = trim((string)preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $name));
    if (mb_strlen($name) > 80) $name = mb_substr($name, 0, 80);
    $hostedDomain = is_string($claims['hd'] ?? null)
        ? strtolower(trim((string)$claims['hd'])) : '';
    if ($hostedDomain !== ''
        && !preg_match('/^(?=.{1,253}$)([a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$/', $hostedDomain)) {
        return null;
    }
    $authTime = null;
    if (array_key_exists('auth_time', $claims)) {
        $rawAuthTime = $claims['auth_time'];
        if (!is_int($rawAuthTime) || $rawAuthTime <= 0 || $rawAuthTime > $now + 300) {
            return null;
        }
        $authTime = $rawAuthTime;
    }
    return [
        'sub' => $subject,
        'email' => $email,
        'email_verified' => true,
        'name' => $name,
        'hd' => $hostedDomain,
        'iat' => $iat,
        'exp' => $exp,
        'auth_time' => $authTime,
    ];
}

/**
 * Tukar authorization code di server. Access token hanya dipakai untuk
 * memeriksa at_hash pada panggilan ini, lalu dibuang. Refresh token
 * tidak diminta karena Mikhmon tidak memanggil API Google sesudah
 * login. $transport hanya untuk test lokal.
 *
 * @return array{ok:bool,message:string,claims:?array}
 */
function google_exchange_code(string $code, string $codeVerifier, string $expectedNonce,
        ?callable $transport = null, ?array $jwks = null): array {
    $fail = ['ok' => false,
        'message' => 'Login Google belum berhasil. Coba lagi, atau masuk dengan email dan kata sandi.',
        'claims' => null];
    if (!google_login_enabled() || $code === '' || strlen($code) > 2048
        || $codeVerifier === '' || strlen($codeVerifier) > 256) {
        return $fail;
    }
    $form = [
        'code' => $code,
        'client_id' => google_client_id(),
        'client_secret' => google_client_secret(),
        'redirect_uri' => google_redirect_uri(),
        'grant_type' => 'authorization_code',
        'code_verifier' => $codeVerifier,
    ];
    $response = $transport
        ? $transport('POST', 'https://oauth2.googleapis.com/token', $form)
        : google_http_request('POST', 'https://oauth2.googleapis.com/token', $form);
    if (($response['status'] ?? 0) !== 200) return $fail;
    $token = json_decode((string)($response['body'] ?? ''), true);
    if (!is_array($token) || !is_string($token['id_token'] ?? null)
        || strtolower((string)($token['token_type'] ?? '')) !== 'bearer') {
        return $fail;
    }
    $claims = google_verify_id_token((string)$token['id_token'], $expectedNonce,
        $jwks, null, (string)($token['access_token'] ?? ''));
    if ($claims === null) return $fail;
    return ['ok' => true, 'message' => '', 'claims' => $claims];
}

function google_email_authoritative(array $claims): bool {
    $email = strtolower(trim((string)($claims['email'] ?? '')));
    $at = strrpos($email, '@');
    if ($at === false) return false;
    $domain = substr($email, $at + 1);
    if ($domain === 'gmail.com') return true;
    $hostedDomain = strtolower(trim((string)($claims['hd'] ?? '')));
    return $hostedDomain !== ''
        && ($domain === $hostedDomain || str_ends_with($domain, '.' . $hostedDomain));
}
function google_identity_for_account(int $accountId): ?array {
    $st = central_db()->prepare(
        "SELECT * FROM oauth_identities WHERE provider='google' AND account_id=?");
    $st->execute([$accountId]);
    $row = $st->fetch() ?: null;
    $st->closeCursor();
    return $row;
}
/**
 * Verifikasi Google segar untuk aksi sensitif tenant yang belum punya
 * kata sandi. Subject wajib sama persis dengan identitas tertaut,
 * email Google terverifikasi, dan auth_time wajib ada serta segar.
 * Sesi login lama atau SSO Google lama tidak cukup.
 */
function google_reauth_fresh_matches(array $account, array $claims, ?int $now = null): bool {
    $now = $now ?? time();
    if (($account['role'] ?? '') !== 'tenant'
        || ($account['status'] ?? 'active') !== 'active'
        || empty($account['email_verified_at'])
        || ($claims['email_verified'] ?? false) !== true) {
        return false;
    }
    $authTime = $claims['auth_time'] ?? null;
    if (!is_int($authTime) && !(is_string($authTime) && ctype_digit($authTime))) {
        return false;
    }
    $authTime = (int)$authTime;
    if ($authTime < $now - 300 || $authTime > $now + 60) return false;
    $identity = google_identity_for_account((int)$account['id']);
    return $identity !== null
        && hash_equals((string)$identity['subject'], (string)($claims['sub'] ?? ''));
}
function google_identity_by_subject(string $subject): ?array {
    $st = central_db()->prepare(
        "SELECT * FROM oauth_identities WHERE provider='google' AND subject=?");
    $st->execute([$subject]);
    $row = $st->fetch() ?: null;
    $st->closeCursor();
    return $row;
}
function google_account_would_be_new(array $claims): bool {
    return google_identity_by_subject((string)$claims['sub']) === null
        && account_by_email((string)$claims['email']) === null;
}

/**
 * Selesaikan identitas Google menjadi akun Mikhmon dalam satu transaksi
 * tulis. Fungsi ini tidak membuat sesi. Pemanggil membuat sesi tenant,
 * sesi terbatas TOTP admin, atau mempertahankan sesi penautan yang
 * sudah masuk penuh sesuai hasil dan peran akun.
 *
 * @return array{ok:bool,message:string,account:?array,action:string,trial_started:bool,credentials_revoked:bool}
 */
function google_resolve_identity(array $claims, ?array $linkIntent, string $ip): array {
    $fail = fn(string $message): array => [
        'ok' => false, 'message' => $message, 'account' => null,
        'action' => 'ditolak', 'trial_started' => false,
        'credentials_revoked' => false,
    ];
    $subject = (string)($claims['sub'] ?? '');
    $email = strtolower(trim((string)($claims['email'] ?? '')));
    if ($subject === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)
        || ($claims['email_verified'] ?? false) !== true) {
        return $fail('Email Google belum terverifikasi. Verifikasi email di Google dulu, atau masuk dengan email dan kata sandi.');
    }
    $db = central_db();
    $db->exec('BEGIN IMMEDIATE');
    try {
        $now = date('c');
        $audit = function (?int $accountId, string $action, string $detail) use ($db, $now): void {
            $db->prepare("INSERT INTO audit_log(account_id,action,detail,at) VALUES(?,?,?,?)")
                ->execute([$accountId, $action, mb_substr($detail, 0, 500), $now]);
        };
        $fetchAccount = function (int $accountId) use ($db): ?array {
            $st = $db->prepare("SELECT * FROM accounts WHERE id=?");
            $st->execute([$accountId]);
            $row = $st->fetch() ?: null;
            $st->closeCursor();
            return $row;
        };
        $subjectHash = substr(hash('sha256', $subject), 0, 16);

        $st = $db->prepare(
            "SELECT * FROM oauth_identities WHERE provider='google' AND subject=?");
        $st->execute([$subject]);
        $identity = $st->fetch() ?: null;
        $st->closeCursor();

        if ($identity) {
            $account = $fetchAccount((int)$identity['account_id']);
            if (!$account || ($account['status'] ?? 'active') !== 'active') {
                $db->exec('ROLLBACK');
                return $fail('Akun Mikhmon ini sedang tidak aktif. Hubungi bantuan Vandiza pada pukul 08.00 sampai 21.00 WIB.');
            }
            if ($linkIntent && (int)$linkIntent['account_id'] !== (int)$account['id']) {
                $audit((int)$linkIntent['account_id'], 'google_taut_ditolak',
                    'identitas_sudah_tertaut_akun_lain ip ' . $ip);
                $db->exec('COMMIT');
                return $fail('Akun Google ini sudah tertaut ke akun Mikhmon lain. Masuk dengan akun Google yang emailnya sama dengan akun ini.');
            }
            $trialStarted = false;
            $credentialsRevoked = false;
            if (($account['role'] ?? '') === 'tenant'
                && strtolower((string)$account['email']) === $email
                && (google_email_authoritative($claims) || $linkIntent !== null)) {
                // Klaim lewat Google tanpa sesi kata sandi mencabut
                // kredensial pra-verifikasi. Penautan dari sesi yang
                // sudah masuk kata sandi membuktikan kata sandi dan
                // kotak masuk sekaligus, jadi kata sandi dipertahankan.
                $credentialsRevoked = empty($account['email_verified_at'])
                    && $linkIntent === null;
                $trialStarted = mark_email_verified($db, $account,
                    $credentialsRevoked);
                $account = $fetchAccount((int)$account['id']);
            }
            $db->prepare("UPDATE oauth_identities SET email_snapshot=?, last_login_at=? WHERE id=?")
                ->execute([$email, $now, (int)$identity['id']]);
            if ($linkIntent) {
                $audit((int)$account['id'], 'google_taut_berhasil',
                    'sudah_tertaut subjek_hash ' . $subjectHash . ' ip ' . $ip);
                $action = 'sudah_tertaut';
            } elseif (($account['role'] ?? '') === 'admin') {
                $db->prepare("DELETE FROM login_attempts WHERE email=?")->execute([$email]);
                $audit((int)$account['id'], 'admin_login_google',
                    'menunggu_totp subjek_hash ' . $subjectHash . ' ip ' . $ip);
                $action = 'login_admin';
            } else {
                $db->prepare("DELETE FROM login_attempts WHERE email=?")->execute([$email]);
                $db->prepare("UPDATE accounts SET last_login_at=? WHERE id=?")
                    ->execute([$now, (int)$account['id']]);
                $audit((int)$account['id'], 'google_login',
                    'subjek_hash ' . $subjectHash . ' ip ' . $ip
                    . ($trialStarted ? ' trial_mulai' : '')
                    . ($credentialsRevoked ? ' kredensial_praverifikasi_dicabut' : ''));
                $action = 'login';
                $account = $fetchAccount((int)$account['id']);
            }
            $db->exec('COMMIT');
            return ['ok' => true, 'message' => '', 'account' => $account,
                'action' => $action, 'trial_started' => $trialStarted,
                'credentials_revoked' => $credentialsRevoked];
        }

        if ($linkIntent) {
            $account = $fetchAccount((int)$linkIntent['account_id']);
            if (!$account || ($account['status'] ?? 'active') !== 'active'
                || (int)$linkIntent['session_version'] !== (int)($account['session_version'] ?? 1)) {
                $db->exec('ROLLBACK');
                return $fail('Sesi akun berubah. Masuk lagi dengan email dan kata sandi, lalu tautkan Google dari halaman akun.');
            }
            if (strtolower((string)$account['email']) !== $email) {
                $audit((int)$account['id'], 'google_taut_ditolak',
                    'email_tidak_sama ip ' . $ip);
                $db->exec('COMMIT');
                return $fail('Email Google harus sama persis dengan email akun Mikhmon ini. Akun Google yang dipilih belum sama.');
            }
            $st = $db->prepare(
                "SELECT id FROM oauth_identities WHERE provider='google' AND account_id=?");
            $st->execute([(int)$account['id']]);
            $alreadyLinked = $st->fetch();
            $st->closeCursor();
            if ($alreadyLinked) {
                $audit((int)$account['id'], 'google_taut_ditolak',
                    'akun_sudah_punya_identitas_google ip ' . $ip);
                $db->exec('COMMIT');
                return $fail('Akun Mikhmon ini sudah tertaut ke akun Google lain. Masuk dengan akun Google yang sudah tertaut.');
            }
            $db->prepare("INSERT INTO oauth_identities(account_id,provider,subject,email_snapshot,created_at,last_login_at) VALUES(?,?,?,?,?,?)")
                ->execute([(int)$account['id'], 'google', $subject, $email, $now, $now]);
            // Sesi kata sandi akun yang sama dan email Google yang
            // sama persis membuktikan kedua faktor sekaligus, jadi
            // kata sandi yang sedang dipakai tidak dicabut.
            $trialStarted = ($account['role'] ?? '') === 'tenant'
                ? mark_email_verified($db, $account) : false;
            $audit((int)$account['id'], 'google_taut_berhasil',
                'dari_sesi_masuk subjek_hash ' . $subjectHash . ' ip ' . $ip
                . ($trialStarted ? ' trial_mulai' : ''));
            $account = $fetchAccount((int)$account['id']);
            $db->exec('COMMIT');
            if (($account['role'] ?? '') === 'tenant') {
                $tenantDb = tenant_db((int)$account['id']);
                if (setting_get($tenantDb, 'brand_name', '') === '') {
                    setting_set($tenantDb, 'brand_name', (string)$account['business']);
                    setting_set($tenantDb, 'voucher_theme', 'klasik-rapi');
                    setting_set($tenantDb, 'hotspot_theme', 'terang-bersih');
                }
            }
            return ['ok' => true, 'message' => '', 'account' => $account,
                'action' => 'tertaut', 'trial_started' => $trialStarted,
                'credentials_revoked' => false];
        }

        $st = $db->prepare("SELECT * FROM accounts WHERE email=?");
        $st->execute([$email]);
        $existing = $st->fetch() ?: null;
        $st->closeCursor();
        if ($existing) {
            if (($existing['status'] ?? 'active') !== 'active') {
                $db->exec('ROLLBACK');
                return $fail('Akun Mikhmon ini sedang tidak aktif. Hubungi bantuan Vandiza pada pukul 08.00 sampai 21.00 WIB.');
            }
            if (($existing['role'] ?? '') === 'admin') {
                // Admin tidak pernah ditautkan otomatis lewat login Google:
                // rotasi kata sandi/email/reset TOTP mencabut tautan Google
                // lama dan mewajibkan login kata sandi + TOTP lalu menautkan
                // ulang secara eksplisit dari Panel Admin.
                $audit((int)$existing['id'], 'google_taut_ditolak',
                    'admin_wajib_taut_dari_panel ip ' . $ip);
                $db->exec('COMMIT');
                return $fail('Akun admin tidak ditautkan otomatis. Masuk dengan email, kata sandi admin, dan TOTP lalu tautkan Google dari Panel Admin.');
            }
            $st = $db->prepare(
                "SELECT id FROM oauth_identities WHERE provider='google' AND account_id=?");
            $st->execute([(int)$existing['id']]);
            $alreadyLinked = $st->fetch();
            $st->closeCursor();
            if ($alreadyLinked) {
                $audit((int)$existing['id'], 'google_taut_ditolak',
                    'akun_sudah_punya_identitas_google ip ' . $ip);
                $db->exec('COMMIT');
                return $fail('Akun Mikhmon ini sudah tertaut ke akun Google lain. Masuk dengan akun Google yang sudah tertaut, atau masuk dengan email dan kata sandi.');
            }
            if (!google_email_authoritative($claims)) {
                $audit((int)$existing['id'], 'google_taut_ditolak',
                    'email_domain_lain_perlu_masuk_kata_sandi ip ' . $ip);
                $db->exec('COMMIT');
                return $fail('Demi keamanan, akun lama dengan email ini belum ditautkan otomatis. Masuk dulu dengan email dan kata sandi, lalu tautkan Google dari halaman Akun.');
            }
            $db->prepare("INSERT INTO oauth_identities(account_id,provider,subject,email_snapshot,created_at,last_login_at) VALUES(?,?,?,?,?,?)")
                ->execute([(int)$existing['id'], 'google', $subject, $email, $now, $now]);
            // Klaim otomatis akun tenant yang belum terverifikasi
            // mencabut kata sandi dan sesi pra-verifikasi pada
            // transaksi yang sama. Tanpa ini pendaftar pertama yang
            // memakai email korban tetap bisa masuk sesudah pemilik
            // email masuk Google. Akun admin tidak dicabut karena
            // kata sandinya bersumber dari environment server dan
            // panelnya tetap wajib TOTP.
            $credentialsRevoked = ($existing['role'] ?? '') === 'tenant'
                && empty($existing['email_verified_at']);
            $trialStarted = ($existing['role'] ?? '') === 'tenant'
                ? mark_email_verified($db, $existing, true) : false;
            $db->prepare("DELETE FROM login_attempts WHERE email=?")->execute([$email]);
            if (($existing['role'] ?? '') !== 'admin') {
                $db->prepare("UPDATE accounts SET last_login_at=? WHERE id=?")
                    ->execute([$now, (int)$existing['id']]);
            }
            $audit((int)$existing['id'],
                ($existing['role'] ?? '') === 'admin' ? 'admin_login_google' : 'google_login',
                'tautan_baru subjek_hash ' . $subjectHash . ' ip ' . $ip
                . (($existing['role'] ?? '') === 'admin' ? ' menunggu_totp' : '')
                . ($trialStarted ? ' trial_mulai' : '')
                . ($credentialsRevoked ? ' kredensial_praverifikasi_dicabut' : ''));
            $account = $fetchAccount((int)$existing['id']);
            $db->exec('COMMIT');
            if (($account['role'] ?? '') === 'tenant') {
                $tenantDb = tenant_db((int)$account['id']);
                if (setting_get($tenantDb, 'brand_name', '') === '') {
                    setting_set($tenantDb, 'brand_name', (string)$account['business']);
                    setting_set($tenantDb, 'voucher_theme', 'klasik-rapi');
                    setting_set($tenantDb, 'hotspot_theme', 'terang-bersih');
                }
            }
            return ['ok' => true, 'message' => '', 'account' => $account,
                'action' => ($account['role'] ?? '') === 'admin' ? 'login_admin' : 'login',
                'trial_started' => $trialStarted,
                'credentials_revoked' => $credentialsRevoked];
        }

        $adminEmail = strtolower(trim(envv('MIKHMON_ADMIN_EMAIL')));
        if ($adminEmail !== '' && hash_equals($adminEmail, $email)) {
            $audit(null, 'google_taut_ditolak', 'email_admin_belum_siap ip ' . $ip);
            $db->exec('COMMIT');
            return $fail('Akun admin belum siap memakai login Google. Masuk dengan email dan kata sandi admin.');
        }

        $name = trim((string)($claims['name'] ?? ''));
        if (mb_strlen($name) < 2) {
            $name = trim(str_replace(['.', '_', '-'], ' ', strstr($email, '@', true) ?: 'Operator'));
            $name = mb_convert_case($name, MB_CASE_TITLE, 'UTF-8');
        }
        if (mb_strlen($name) < 2) $name = 'Operator Mikhmon';
        if (mb_strlen($name) > 80) $name = mb_substr($name, 0, 80);
        $trialUntil = trial_until_date();
        $db->prepare("INSERT INTO accounts(name,business,email,pass_hash,role,plan,sub_until,created_at,email_verified_at,status,trial_started_at,last_login_at,password_changed_at,password_is_set) VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?,?)")
            ->execute([$name, $name, $email,
                password_hash(bin2hex(random_bytes(32)), PASSWORD_DEFAULT),
                'tenant', 'standar', $trialUntil, $now, $now, 'active', $now, $now, null, 0]);
        $accountId = (int)$db->lastInsertId();
        $db->prepare("INSERT INTO oauth_identities(account_id,provider,subject,email_snapshot,created_at,last_login_at) VALUES(?,?,?,?,?,?)")
            ->execute([$accountId, 'google', $subject, $email, $now, $now]);
        $db->prepare("DELETE FROM login_attempts WHERE email=?")->execute([$email]);
        $audit($accountId, 'daftar_google',
            'standar trial_mulai subjek_hash ' . $subjectHash . ' ip ' . $ip);
        $audit($accountId, 'google_login',
            'akun_baru subjek_hash ' . $subjectHash . ' ip ' . $ip);
        $account = $fetchAccount($accountId);
        $db->exec('COMMIT');
        $tenantDb = tenant_db($accountId);
        setting_set($tenantDb, 'brand_name', $name);
        setting_set($tenantDb, 'voucher_theme', 'klasik-rapi');
        setting_set($tenantDb, 'hotspot_theme', 'terang-bersih');
        return ['ok' => true, 'message' => '', 'account' => $account,
            'action' => 'daftar', 'trial_started' => true,
            'credentials_revoked' => false];
    } catch (Throwable $ex) {
        try { $db->exec('ROLLBACK'); } catch (Throwable $ignored) {}
        throw $ex;
    }
}
