<?php
declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, private');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: same-origin');

$secure = !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off';
ini_set('session.use_strict_mode', '1');
session_set_cookie_params([
    'httponly' => true,
    'secure' => $secure,
    // Lax (bukan Strict): callback OAuth Google adalah navigasi GET top-level
    // lintas-situs — Strict akan menahan cookie session sehingga state OAuth
    // tidak pernah cocok. POST lintas-situs tetap diblokir, dan endpoint POST
    // kita sudah diproteksi CSRF token tersendiri.
    'samesite' => 'Lax',
    'path' => '/',
]);
session_start();

function respond(array $body, int $status = 200): never
{
    http_response_code($status);
    echo json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function notificationStatePath(string $storageDirectory, int $clientId): string
{
    return $storageDirectory . '/notifications/' . $clientId . '.state.json';
}

function readNotificationState(string $storageDirectory, int $clientId): array
{
    $file = notificationStatePath($storageDirectory, $clientId);
    $state = is_file($file) ? json_decode((string) file_get_contents($file), true) : null;
    $read = is_array($state) && is_array($state['read'] ?? null) ? $state['read'] : [];
    return [
        'read' => (object) $read,
        'cleared' => is_array($state) ? (int) ($state['cleared'] ?? 0) : 0,
    ];
}

function csrfIsValid(): bool
{
    $provided = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '';
    return is_string($provided)
        && isset($_SESSION['csrf_token'])
        && hash_equals($_SESSION['csrf_token'], $provided);
}

function authBaseUrl(): string
{
    $baseUrl = rtrim(trim(getenv('FOSSBILLING_BASE_URL') ?: 'http://localhost:8086'), '/');
    $parts = parse_url($baseUrl);
    $host = is_array($parts) ? ($parts['host'] ?? '') : '';
    $scheme = is_array($parts) ? strtolower((string) ($parts['scheme'] ?? '')) : '';
    $isPrivateIp = filter_var($host, FILTER_VALIDATE_IP) !== false
        && filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false;
    $isLoopbackHost = in_array(strtolower((string) $host), ['localhost', '127.0.0.1', '::1'], true);

    if (
        !is_array($parts)
        || !in_array($scheme, ['https', 'http'], true)
        || ($scheme !== 'https' && !$isPrivateIp && !$isLoopbackHost)
        || isset($parts['user'])
        || isset($parts['pass'])
        || isset($parts['query'])
        || isset($parts['fragment'])
        || !in_array($parts['path'] ?? '', ['', '/'], true)
        || $host === ''
    ) {
        throw new RuntimeException('FOSSBILLING_BASE_URL is invalid.');
    }

    return $baseUrl;
}

function loginIsRateLimited(string $storageDirectory): bool
{
    if (!is_dir($storageDirectory) && !mkdir($storageDirectory, 0750, true) && !is_dir($storageDirectory)) {
        throw new RuntimeException('Unable to create auth storage directory.');
    }

    $address = $_SERVER['REMOTE_ADDR'] ?? 'unknown';
    $file = $storageDirectory . '/.auth-login-' . hash('sha256', $address);
    $handle = fopen($file, 'c+');
    if ($handle === false) {
        throw new RuntimeException('Unable to check auth login rate limit.');
    }

    try {
        chmod($file, 0600);
        if (!flock($handle, LOCK_EX)) {
            throw new RuntimeException('Unable to lock auth login rate limit.');
        }
        $attempts = json_decode(stream_get_contents($handle) ?: '[]', true);
        if (!is_array($attempts)) {
            $attempts = [];
        }
        $attempts = array_values(array_filter(
            $attempts,
            static fn ($time) => is_int($time) && $time > time() - 900
        ));
        ftruncate($handle, 0);
        rewind($handle);
        fwrite($handle, json_encode($attempts));
        return count($attempts) >= 5;
    } finally {
        flock($handle, LOCK_UN);
        fclose($handle);
    }
}

function recordLoginFailure(string $storageDirectory): void
{
    if (!is_dir($storageDirectory) && !mkdir($storageDirectory, 0750, true) && !is_dir($storageDirectory)) {
        throw new RuntimeException('Unable to create auth storage directory.');
    }

    $address = $_SERVER['REMOTE_ADDR'] ?? 'unknown';
    $file = $storageDirectory . '/.auth-login-' . hash('sha256', $address);
    $handle = fopen($file, 'c+');
    if ($handle === false || !flock($handle, LOCK_EX)) {
        if (is_resource($handle)) {
            fclose($handle);
        }
        throw new RuntimeException('Unable to record auth login attempt.');
    }

    try {
        chmod($file, 0600);
        $attempts = json_decode(stream_get_contents($handle) ?: '[]', true);
        if (!is_array($attempts)) {
            $attempts = [];
        }
        $attempts = array_values(array_filter(
            $attempts,
            static fn ($time) => is_int($time) && $time > time() - 900
        ));
        $attempts[] = time();
        ftruncate($handle, 0);
        rewind($handle);
        fwrite($handle, json_encode($attempts));
    } finally {
        flock($handle, LOCK_UN);
        fclose($handle);
    }
}

function fossBillingCookies(CurlHandle $curl): array
{
    $cookies = [];
    foreach (curl_getinfo($curl, CURLINFO_COOKIELIST) ?: [] as $cookie) {
        $parts = explode("\t", $cookie);
        if (count($parts) !== 7 || !in_array($parts[5], ['fossbilling_session', 'fossbilling_csrf'], true)) {
            continue;
        }

        $value = $parts[6];
        if ($value !== '' && strlen($value) <= 4096 && preg_match('/[\x00-\x20\x7f;,]/', $value) !== 1) {
            $cookies[$parts[5]] = $value;
        }
    }

    return $cookies;
}

function callFossBilling(string $baseUrl, string $action, array $payload): array
{
    if (!function_exists('curl_init')) {
        throw new RuntimeException('The PHP cURL extension is unavailable.');
    }

    $body = '';
    $curl = curl_init($baseUrl . '/');
    if ($curl === false) {
        throw new RuntimeException('Unable to initialize FossBilling request.');
    }

    curl_setopt_array($curl, [
        CURLOPT_CONNECTTIMEOUT => 3,
        CURLOPT_TIMEOUT => 8,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_COOKIEFILE => '',
        CURLOPT_HTTPGET => true,
        CURLOPT_HTTPHEADER => ['Accept: application/json'],
        CURLOPT_WRITEFUNCTION => static function ($handle, string $chunk) use (&$body): int {
            if (strlen($body) + strlen($chunk) > 1048576) {
                return 0;
            }

            $body .= $chunk;
            return strlen($chunk);
        },
    ]);

    $result = curl_exec($curl);
    $status = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
    $curlError = curl_error($curl);

    if ($result === false) {
        curl_close($curl);
        throw new RuntimeException('FossBilling request failed: ' . $curlError);
    }

    if ($status !== 200) {
        curl_close($curl);
        throw new RuntimeException('FossBilling CSRF bootstrap returned HTTP ' . $status . '.');
    }

    $csrfToken = null;
    foreach (curl_getinfo($curl, CURLINFO_COOKIELIST) ?: [] as $cookie) {
        $parts = explode("\t", $cookie);
        if (count($parts) === 7 && $parts[5] === 'fossbilling_csrf') {
            $csrfToken = rawurldecode($parts[6]);
            break;
        }
    }
    if (!is_string($csrfToken) || $csrfToken === '' || strlen($csrfToken) > 4096
        || preg_match('/[\r\n]/', $csrfToken) === 1) {
        curl_close($curl);
        throw new RuntimeException('FossBilling did not provide a valid CSRF cookie.');
    }

    $body = '';
    curl_setopt_array($curl, [
        CURLOPT_URL => $baseUrl . '/api/guest/client/' . $action,
        CURLOPT_POST => true,
        CURLOPT_HTTPGET => false,
        CURLOPT_HTTPHEADER => [
            'Accept: application/json',
            'Content-Type: application/json',
            'X-CSRF-Token: ' . $csrfToken,
        ],
        CURLOPT_POSTFIELDS => json_encode($payload, JSON_THROW_ON_ERROR),
    ]);

    $result = curl_exec($curl);
    $status = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
    $curlError = curl_error($curl);
    $cookies = fossBillingCookies($curl);
    curl_close($curl);

    if ($result === false) {
        throw new RuntimeException('FossBilling request failed: ' . $curlError);
    }

    try {
        $decoded = json_decode($body, true, 512, JSON_THROW_ON_ERROR);
    } catch (JsonException $exception) {
        throw new RuntimeException('FossBilling returned invalid JSON.');
    }

    if (!is_array($decoded)) {
        throw new RuntimeException('FossBilling returned an unexpected response.');
    }

    if (!empty($decoded['error'])) {
        $error = $decoded['error'];
        $message = is_string($error)
            ? $error
            : (is_array($error) && is_string($error['message'] ?? null)
                ? $error['message']
                : 'Permintaan tidak dapat diproses.');
        $errorStatus = $status >= 500
            ? 502
            : ($action === 'login' ? 401 : 422);
        throw new DomainException(substr($message, 0, 500), $errorStatus);
    }

    $loginResult = $decoded['result'] ?? null;
    $validLoginName = is_array($loginResult)
        && (is_string($loginResult['name'] ?? null)
            || (is_string($loginResult['first_name'] ?? null)
                && is_string($loginResult['last_name'] ?? null)));
    $validResult = $action === 'login'
        ? is_array($loginResult)
            && (is_int($loginResult['id'] ?? null) || is_string($loginResult['id'] ?? null))
            && trim((string) $loginResult['id']) !== ''
            && is_string($loginResult['email'] ?? null)
            && filter_var($loginResult['email'], FILTER_VALIDATE_EMAIL)
            && $validLoginName
            && ($decoded['error'] ?? null) === null
        : (($decoded['result'] ?? null) === true
            || (is_int($decoded['result'] ?? null) && $decoded['result'] > 0)
            || (is_string($decoded['result'] ?? null) && ctype_digit($decoded['result'])));

    if (($status !== 200 && $status !== 201) || !$validResult) {
        if ($action === 'login' && $status === 401) {
            throw new DomainException('Email atau kata sandi tidak valid.', 401);
        }
        if (!$validResult) {
            throw new DomainException('Permintaan tidak dapat diproses. Periksa kembali data yang dimasukkan.', 422);
        }
        throw new RuntimeException('FossBilling returned an unexpected auth response.');
    }

    return ['response' => $decoded, 'cookies' => $cookies];
}

function callFossBillingClient(string $endpoint, array $payload, string $area = 'client'): array
{
    if (!function_exists('curl_init')) {
        throw new RuntimeException('The PHP cURL extension is unavailable.');
    }

    $cookies = $_SESSION['fossbilling_cookies'] ?? [];
    if (!is_array($cookies) || !isset($cookies['fossbilling_session'])) {
        throw new DomainException('Sesi FossBilling tidak tersedia. Silakan masuk kembali.', 401);
    }

    $cookieHeader = [];
    foreach (['fossbilling_session', 'fossbilling_csrf'] as $name) {
        $value = $cookies[$name] ?? null;
        if (is_string($value) && $value !== ''
            && strlen($value) <= 4096
            && preg_match('/[\x00-\x20\x7f;,]/', $value) !== 1) {
            $cookieHeader[] = $name . '=' . $value;
        }
    }
    if (!isset($cookies['fossbilling_session']) || $cookieHeader === []) {
        throw new DomainException('Sesi FossBilling tidak valid. Silakan masuk kembali.', 401);
    }

    $headers = ['Accept: application/json', 'Content-Type: application/json'];
    if (isset($cookies['fossbilling_csrf'])) {
        $csrfToken = rawurldecode($cookies['fossbilling_csrf']);
        if ($csrfToken !== '' && strlen($csrfToken) <= 4096 && preg_match('/[\r\n]/', $csrfToken) !== 1) {
            $headers[] = 'X-CSRF-Token: ' . $csrfToken;
        }
    }

    $body = '';
    $curl = curl_init(authBaseUrl() . '/api/' . $area . '/' . $endpoint);
    if ($curl === false) {
        throw new RuntimeException('Unable to initialize FossBilling request.');
    }
    curl_setopt_array($curl, [
        CURLOPT_CONNECTTIMEOUT => 3,
        CURLOPT_TIMEOUT => 8,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_COOKIEFILE => '',
        CURLOPT_COOKIE => implode('; ', $cookieHeader),
        CURLOPT_POST => true,
        CURLOPT_HTTPHEADER => $headers,
        CURLOPT_POSTFIELDS => json_encode((object) $payload, JSON_THROW_ON_ERROR),
        CURLOPT_WRITEFUNCTION => static function ($handle, string $chunk) use (&$body): int {
            if (strlen($body) + strlen($chunk) > 1048576) {
                return 0;
            }
            $body .= $chunk;
            return strlen($chunk);
        },
    ]);

    $result = curl_exec($curl);
    $status = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
    $curlError = curl_error($curl);
    $updatedCookies = fossBillingCookies($curl);
    curl_close($curl);

    if ($result === false) {
        throw new RuntimeException('FossBilling request failed: ' . $curlError);
    }

    try {
        $decoded = json_decode($body, true, 512, JSON_THROW_ON_ERROR);
    } catch (JsonException $exception) {
        throw new RuntimeException('FossBilling returned invalid JSON.');
    }
    if (!is_array($decoded)) {
        throw new RuntimeException('FossBilling returned an unexpected response.');
    }
    if ($status === 401 || $status === 403) {
        throw new DomainException('Sesi FossBilling tidak valid. Silakan masuk kembali.', 401);
    }
    if ($status < 200 || $status >= 300 || !array_key_exists('result', $decoded)
        || ($decoded['error'] ?? null) !== null) {
        $error = $decoded['error'] ?? null;
        $message = is_string($error)
            ? $error
            : (is_array($error) && is_string($error['message'] ?? null)
                ? $error['message']
                : 'Permintaan profil ke FossBilling gagal.');
        throw new DomainException(substr($message, 0, 500), $status >= 500 ? 502 : 422);
    }

    if ($updatedCookies !== []) {
        $_SESSION['fossbilling_cookies'] = array_merge($cookies, $updatedCookies);
    }

    return $decoded;
}

function fetchFossBillingInvoicePdf(string $hash): array
{
    if (!function_exists('curl_init')) {
        throw new RuntimeException('The PHP cURL extension is unavailable.');
    }

    if (preg_match('/^[a-f0-9]{30,60}$/', $hash) !== 1) {
        throw new DomainException('Tagihan ini tidak memiliki tautan unduhan yang valid.', 422);
    }

    $cookies = $_SESSION['fossbilling_cookies'] ?? [];
    $cookieHeader = [];
    foreach (['fossbilling_session', 'fossbilling_csrf'] as $name) {
        $value = $cookies[$name] ?? null;
        if (is_string($value) && $value !== ''
            && strlen($value) <= 4096
            && preg_match('/[\x00-\x20\x7f;,]/', $value) !== 1) {
            $cookieHeader[] = $name . '=' . $value;
        }
    }
    if (!isset($cookies['fossbilling_session']) || $cookieHeader === []) {
        throw new DomainException('Sesi FossBilling tidak tersedia. Silakan masuk kembali.', 401);
    }

    $body = '';
    $contentType = '';
    $contentDisposition = '';
    $curl = curl_init(authBaseUrl() . '/invoice/pdf/' . rawurlencode($hash));
    if ($curl === false) {
        throw new RuntimeException('Unable to initialize FossBilling request.');
    }
    curl_setopt_array($curl, [
        CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_TIMEOUT => 20,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_COOKIEFILE => '',
        CURLOPT_COOKIE => implode('; ', $cookieHeader),
        CURLOPT_HTTPGET => true,
        CURLOPT_HTTPHEADER => ['Accept: application/pdf'],
        CURLOPT_HEADERFUNCTION => static function ($handle, string $header) use (&$contentType, &$contentDisposition): int {
            $parts = explode(':', $header, 2);
            if (count($parts) === 2) {
                $name = strtolower(trim($parts[0]));
                $value = trim($parts[1]);
                if ($name === 'content-type') {
                    $contentType = $value;
                } elseif ($name === 'content-disposition') {
                    $contentDisposition = $value;
                }
            }

            return strlen($header);
        },
        CURLOPT_WRITEFUNCTION => static function ($handle, string $chunk) use (&$body): int {
            if (strlen($body) + strlen($chunk) > 16777216) {
                return 0;
            }

            $body .= $chunk;
            return strlen($chunk);
        },
    ]);

    $result = curl_exec($curl);
    $status = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
    $curlError = curl_error($curl);
    curl_close($curl);

    if ($result === false) {
        throw new RuntimeException('FossBilling request failed: ' . $curlError);
    }
    if ($status === 401 || $status === 403) {
        throw new DomainException('Sesi FossBilling tidak valid. Silakan masuk kembali.', 401);
    }
    if ($status !== 200
        || stripos($contentType, 'application/pdf') !== 0
        || strlen($body) < 64
        || strncmp($body, '%PDF-', 5) !== 0) {
        throw new DomainException('File PDF tagihan belum tersedia.', 422);
    }

    return ['body' => $body, 'disposition' => $contentDisposition];
}

function findClientInvoiceById(string $invoiceId): array
{
    $response = callFossBillingClient('invoice/get_list', ['per_page' => 100]);
    $list = $response['result']['list'] ?? null;
    if (!is_array($list)) {
        throw new RuntimeException('FossBilling returned an invalid invoice list.');
    }

    foreach ($list as $invoice) {
        if (is_array($invoice) && isset($invoice['id']) && (string) $invoice['id'] === $invoiceId) {
            return $invoice;
        }
    }

    throw new DomainException('Tagihan tidak ditemukan pada akun ini.', 404);
}

function buildInvoiceDetail(array $invoice): array
{
    if (!is_array($invoice)
        || (!is_int($invoice['id'] ?? null) && !is_string($invoice['id'] ?? null))
        || trim((string) $invoice['id']) === ''
        || !is_string($invoice['status'] ?? null)
        || trim($invoice['status']) === ''
        || (isset($invoice['currency']) && !is_string($invoice['currency']))) {
        throw new RuntimeException('FossBilling returned an invalid invoice record.');
    }

    $status = strtolower(trim($invoice['status']));
    $currency = is_string($invoice['currency'] ?? null) && preg_match('/^[A-Za-z]{3}$/', $invoice['currency']) === 1
        ? strtoupper($invoice['currency'])
        : null;
    $hash = is_string($invoice['hash'] ?? null) && preg_match('/^[a-f0-9]{30,60}$/', $invoice['hash']) === 1
        ? $invoice['hash']
        : null;

    $lines = [];
    $titles = [];
    $period = null;
    foreach (is_array($invoice['lines'] ?? null) ? $invoice['lines'] : [] as $line) {
        if (!is_array($line)) {
            continue;
        }
        $title = trim((string) ($line['title'] ?? ''));
        if ($title === '') {
            continue;
        }
        $quantity = is_numeric($line['quantity'] ?? null) ? (float) $line['quantity'] : 1.0;
        $price = is_numeric($line['price'] ?? null) ? (float) $line['price'] : 0.0;
        $lineTotal = is_numeric($line['total'] ?? null) ? (float) $line['total'] : $price * $quantity;
        $linePeriod = is_string($line['period'] ?? null) && $line['period'] !== '' ? $line['period'] : null;
        if ($period === null && $linePeriod !== null) {
            $period = $linePeriod;
        }
        $titles[] = $title;
        $lines[] = [
            'title' => $title,
            'period' => $linePeriod,
            'quantity' => $quantity,
            'unit' => is_string($line['unit'] ?? null) && $line['unit'] !== '' ? $line['unit'] : null,
            'price' => $price,
            'total' => $lineTotal,
            'taxed' => (int) ($line['taxed'] ?? 0) === 1,
        ];
    }

    $text = static function ($value): ?string {
        if (!is_string($value)) {
            return null;
        }
        $trimmed = trim($value);

        return $trimmed === '' ? null : $trimmed;
    };
    $date = static function ($value): ?string {
        if (!is_string($value)) {
            return null;
        }
        $trimmed = trim($value);

        return $trimmed === '' ? null : $trimmed;
    };

    $buyer = is_array($invoice['buyer'] ?? null) ? $invoice['buyer'] : [];
    $seller = is_array($invoice['seller'] ?? null) ? $invoice['seller'] : [];

    return [
        'id' => (string) $invoice['id'],
        'number' => is_string($invoice['serie_nr'] ?? null) && $invoice['serie_nr'] !== ''
            ? $invoice['serie_nr']
            : (string) $invoice['id'],
        'hash' => $hash,
        'status' => $status,
        'currency' => $currency,
        'subtotal' => is_numeric($invoice['subtotal'] ?? null) ? (float) $invoice['subtotal'] : null,
        'tax' => is_numeric($invoice['tax'] ?? null) ? (float) $invoice['tax'] : null,
        'taxrate' => is_numeric($invoice['taxrate'] ?? null) ? (float) $invoice['taxrate'] : null,
        'taxname' => $text($invoice['taxname'] ?? null),
        'total' => is_numeric($invoice['total'] ?? null) ? (float) $invoice['total'] : null,
        'notes' => $text($invoice['notes'] ?? null),
        'text_1' => $text($invoice['text_1'] ?? null),
        'text_2' => $text($invoice['text_2'] ?? null),
        'due_at' => $date($invoice['due_at'] ?? null),
        'paid_at' => $date($invoice['paid_at'] ?? null),
        'created_at' => $date($invoice['created_at'] ?? null),
        'period' => $period,
        'title' => $titles === [] ? null : implode(', ', array_slice($titles, 0, 3)),
        'lines' => $lines,
        'buyer' => [
            'first_name' => $text($buyer['first_name'] ?? null),
            'last_name' => $text($buyer['last_name'] ?? null),
            'company' => $text($buyer['company'] ?? null),
            'company_vat' => $text($buyer['company_vat'] ?? null),
            'company_number' => $text($buyer['company_number'] ?? null),
            'address' => $text($buyer['address'] ?? null),
            'city' => $text($buyer['city'] ?? null),
            'state' => $text($buyer['state'] ?? null),
            'country' => $text($buyer['country'] ?? null),
            'zip' => $text($buyer['zip'] ?? null),
            'phone' => $text($buyer['phone'] ?? null),
            'email' => $text($buyer['email'] ?? null),
        ],
        'seller' => [
            'company' => $text($seller['company'] ?? null),
            'company_vat' => $text($seller['company_vat'] ?? null),
            'company_number' => $text($seller['company_number'] ?? null),
            'address' => $text($seller['address'] ?? null),
            'phone' => $text($seller['phone'] ?? null),
            'email' => $text($seller['email'] ?? null),
        ],
    ];
}

function cancelFossBillingInvoice(int $invoiceId, string $reason): bool
{
    $token = trim((string) getenv('FOSSBILLING_ADMIN_TOKEN'));
    if ($token === '') {
        return false;
    }
    $baseUrl = rtrim(trim(getenv('FOSSBILLING_BASE_URL') ?: 'http://localhost:8086'), '/');
    $curl = curl_init($baseUrl . '/api/admin/invoice/cancel');
    curl_setopt_array($curl, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 15,
        CURLOPT_POST => true,
        CURLOPT_USERPWD => 'admin:' . $token,
        CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'Accept: application/json'],
        CURLOPT_POSTFIELDS => json_encode(['id' => $invoiceId, 'reason' => 'Dibatalkan pelanggan: ' . $reason]),
    ]);
    $body = curl_exec($curl);
    curl_close($curl);
    $json = is_string($body) ? json_decode($body, true) : null;

    return is_array($json) && ($json['result'] ?? null) === true && empty($json['error']);
}

function payFossBillingInvoiceWithCredits(int $invoiceId): bool
{
    $token = trim((string) getenv('FOSSBILLING_ADMIN_TOKEN'));
    if ($token === '') {
        return false;
    }
    $baseUrl = rtrim(trim(getenv('FOSSBILLING_BASE_URL') ?: 'http://localhost:8086'), '/');
    $curl = curl_init($baseUrl . '/api/admin/invoice/pay_with_credits');
    curl_setopt_array($curl, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 15,
        CURLOPT_POST => true,
        CURLOPT_USERPWD => 'admin:' . $token,
        CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'Accept: application/json'],
        CURLOPT_POSTFIELDS => json_encode(['id' => $invoiceId]),
    ]);
    $body = curl_exec($curl);
    curl_close($curl);
    $json = is_string($body) ? json_decode($body, true) : null;

    return is_array($json) && ($json['result'] ?? null) === true && empty($json['error']);
}

function callFossBillingAdmin(string $action, array $payload): array
{
    $token = trim((string) getenv('FOSSBILLING_ADMIN_TOKEN'));
    if ($token === '' || !function_exists('curl_init')) {
        return [];
    }
    $baseUrl = rtrim(trim(getenv('FOSSBILLING_BASE_URL') ?: 'http://localhost:8086'), '/');
    $curl = curl_init($baseUrl . '/api/admin/' . ltrim($action, '/'));
    if ($curl === false) {
        return [];
    }
    curl_setopt_array($curl, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 20,
        CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_POST => true,
        CURLOPT_USERPWD => 'admin:' . $token,
        CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'Accept: application/json'],
        CURLOPT_POSTFIELDS => json_encode($payload),
    ]);
    $body = curl_exec($curl);
    curl_close($curl);
    $json = is_string($body) ? json_decode($body, true) : null;

    return is_array($json) ? $json : [];
}

// Varian callFossBillingAdmin yang ikut mengembalikan cookie sesi FossBilling
// (dipakai alur bridge login Google, di mana admin client/login menerbitkan
// session cookie untuk client yang baru login).
function callFossBillingAdminSession(string $action, array $payload): array
{
    $token = trim((string) getenv('FOSSBILLING_ADMIN_TOKEN'));
    if ($token === '' || !function_exists('curl_init')) {
        return ['response' => null, 'cookies' => []];
    }
    $baseUrl = rtrim(trim(getenv('FOSSBILLING_BASE_URL') ?: 'http://localhost:8086'), '/');
    $curl = curl_init($baseUrl . '/api/admin/' . ltrim($action, '/'));
    if ($curl === false) {
        return ['response' => null, 'cookies' => []];
    }
    curl_setopt_array($curl, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 20,
        CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_POST => true,
        CURLOPT_USERPWD => 'admin:' . $token,
        CURLOPT_COOKIEFILE => '',
        CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'Accept: application/json'],
        CURLOPT_POSTFIELDS => json_encode($payload),
    ]);
    $body = curl_exec($curl);
    $cookies = fossBillingCookies($curl);
    curl_close($curl);
    $json = is_string($body) ? json_decode($body, true) : null;

    return ['response' => is_array($json) ? $json : null, 'cookies' => $cookies];
}

// Mengambil cookie fossbilling_csrf untuk session client yang baru diterbitkan
// admin client/login, dengan melakukan bootstrap GET / memakai session cookie
// tersebut — pola yang sama dengan callFossBilling().
function fossBillingSessionCsrfToken(string $sessionCookie): ?string
{
    if (!function_exists('curl_init')) {
        return null;
    }
    $baseUrl = rtrim(trim(getenv('FOSSBILLING_BASE_URL') ?: 'http://localhost:8086'), '/');
    $curl = curl_init($baseUrl . '/');
    if ($curl === false) {
        return null;
    }
    curl_setopt_array($curl, [
        CURLOPT_CONNECTTIMEOUT => 3,
        CURLOPT_TIMEOUT => 8,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPGET => true,
        CURLOPT_COOKIEFILE => '',
        CURLOPT_COOKIE => 'fossbilling_session=' . $sessionCookie,
        CURLOPT_HTTPHEADER => ['Accept: text/html'],
    ]);
    curl_exec($curl);
    $status = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
    $csrfToken = null;
    foreach (curl_getinfo($curl, CURLINFO_COOKIELIST) ?: [] as $cookie) {
        $parts = explode("\t", $cookie);
        if (count($parts) === 7 && $parts[5] === 'fossbilling_csrf') {
            $csrfToken = rawurldecode($parts[6]);
            break;
        }
    }
    curl_close($curl);

    if ($status !== 200 || !is_string($csrfToken) || $csrfToken === ''
        || strlen($csrfToken) > 4096 || preg_match('/[\r\n]/', $csrfToken) === 1) {
        return null;
    }

    return $csrfToken;
}

// --- Google OAuth langsung (tanpa extension FOSSBilling) ---
// OAuth code flow ditangani backend ini: google-start membangun URL consent,
// google-callback menukar code, memverifikasi identitas via userinfo endpoint
// Google, lalu login/ membuat client FossBilling lewat admin API.

function googleOAuthConfig(): ?array
{
    $clientId = trim((string) getenv('GOOGLE_OAUTH_CLIENT_ID'));
    $clientSecret = trim((string) getenv('GOOGLE_OAUTH_CLIENT_SECRET'));
    if ($clientId === '' || $clientSecret === '') {
        return null;
    }

    return ['client_id' => $clientId, 'client_secret' => $clientSecret];
}

// Redirect URI harus sama persis dengan yang didaftarkan di Google Console.
// Dibangun dari host request agar konsisten dengan URL yang dipakai browser
// (vite :5173 atau API :8001 sama-sama bisa, selama terdaftar di console).
function googleOAuthRedirectUri(): string
{
    // Env override: harus sama persis dengan URI terdaftar di Google Console.
    $envUri = trim((string) getenv('GOOGLE_OAUTH_REDIRECT_URI'));
    if ($envUri !== '') {
        return $envUri;
    }

    $scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
    $host = trim((string) ($_SERVER['HTTP_HOST'] ?? ''));

    // Host bisa jadi 0.0.0.0:8001 saat request lewat reverse proxy vite —
    // tidak valid untuk Google. Fallback ke APP_PUBLIC_URL.
    if ($host === '' || in_array(strtolower(explode(':', $host)[0]), ['0.0.0.0', '::'], true)) {
        $appUrl = appPublicUrl();
        if ($appUrl === null) {
            return '';
        }
        $parts = parse_url($appUrl);
        $scheme = strtolower((string) ($parts['scheme'] ?? $scheme));
        $host = trim((string) ($parts['host'] ?? ''));
        $port = isset($parts['port']) ? ':' . $parts['port'] : '';
        $host .= $port;
    }

    if ($host === '' || preg_match('/[\x00-\x20\x7F]/', $host) === 1) {
        return '';
    }

    return $scheme . '://' . $host . '/api/fossbilling-auth.php?action=google-callback';
}

function googleOAuthHttp(string $method, string $url, array $options = []): array
{
    if (!function_exists('curl_init')) {
        throw new RuntimeException('The PHP cURL extension is unavailable.');
    }
    $curl = curl_init($url);
    if ($curl === false) {
        throw new RuntimeException('Unable to initialize Google OAuth request.');
    }
    $defaults = [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 15,
        CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_HTTPHEADER => ['Accept: application/json'],
    ];
    if ($method === 'POST') {
        $defaults[CURLOPT_POST] = true;
        $defaults[CURLOPT_HTTPHEADER][] = 'Content-Type: application/x-www-form-urlencoded';
        $defaults[CURLOPT_POSTFIELDS] = http_build_query($options['form'] ?? []);
    } elseif (isset($options['bearer'])) {
        $defaults[CURLOPT_HTTPHEADER][] = 'Authorization: Bearer ' . $options['bearer'];
    }
    curl_setopt_array($curl, $defaults);
    $body = curl_exec($curl);
    $status = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
    curl_close($curl);
    $json = is_string($body) ? json_decode($body, true) : null;

    return ['status' => $status, 'json' => is_array($json) ? $json : null];
}

// Menerbitkan session FossBilling untuk client id tertentu (dipakai login
// Google direct; pola sama dengan google-bridge-confirm).
function establishFossBillingClientSession(int $clientId): void
{
    $login = callFossBillingAdminSession('client/login', ['id' => $clientId]);
    $client = $login['response']['result'] ?? null;
    $sessionCookie = $login['cookies']['fossbilling_session'] ?? null;
    if (!is_array($client) || !is_string($sessionCookie) || $sessionCookie === '') {
        throw new RuntimeException('FossBilling tidak dapat menerbitkan sesi client.');
    }

    $csrfToken = fossBillingSessionCsrfToken($sessionCookie);
    $cookies = ['fossbilling_session' => $sessionCookie];
    if (is_string($csrfToken) && $csrfToken !== '') {
        $cookies['fossbilling_csrf'] = $csrfToken;
    }

    session_regenerate_id(true);
    $_SESSION['fossbilling_authenticated'] = true;
    $_SESSION['fossbilling_client'] = [
        'id' => (int) ($client['id'] ?? $clientId),
        'name' => $client['name'] ?? '',
        'first_name' => '',
        'last_name' => '',
        'email' => $client['email'] ?? '',
    ];
    $_SESSION['fossbilling_cookies'] = $cookies;
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));

    try {
        $profile = profileResponse();
        if (profileBelongsToSession($profile)) {
            $_SESSION['fossbilling_client'] = [
                'id' => (int) ($profile['id'] ?? $clientId),
                'name' => trim(($profile['first_name'] ?? '') . ' ' . ($profile['last_name'] ?? '')) ?: ($client['name'] ?? ''),
                'first_name' => $profile['first_name'] ?? '',
                'last_name' => $profile['last_name'] ?? '',
                'email' => $profile['email'] ?? ($client['email'] ?? ''),
            ];
        }
    } catch (Throwable $error) {
        error_log('FossBilling google session profile enrich error: ' . $error->getMessage());
    }
}

function googleOAuthFail(string $reason): never
{
    error_log('FossBilling Google OAuth error: ' . $reason);
    $appUrl = appPublicUrl();
    header('Location: ' . ($appUrl !== null ? $appUrl : '') . '/login?google_error=1', true, 302);
    exit;
}

const QRISLY_PREFIX = 'QRISLY-';
const GOPAY_PREFIX = 'GOPAY-';

function gopayRequest(string $method, string $path, array $query = []): array
{
    $baseUrl = rtrim(trim(getenv('GOPAY_GATEWAY_URL') ?: 'http://localhost:3000'), '/');
    if (preg_match('#^https?://#', $baseUrl) !== 1) {
        respond(['error' => 'GOPAY_GATEWAY_URL tidak valid.'], 500);
    }
    $apiKey = trim((string) getenv('GOPAY_API_KEY'));
    $url = $baseUrl . $path . ($query === [] ? '' : '?' . http_build_query($query));

    $headers = ['Accept: application/json'];
    if ($apiKey !== '') {
        $headers[] = 'X-Api-Key: ' . $apiKey;
    }
    $curl = curl_init($url);
    curl_setopt_array($curl, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 25,
        CURLOPT_CUSTOMREQUEST => $method,
        CURLOPT_HTTPHEADER => $headers,
    ]);
    $body = curl_exec($curl);
    $status = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
    curl_close($curl);

    $json = is_string($body) ? json_decode($body, true) : null;
    if (!is_array($json)) {
        respond(['error' => 'Gateway QRIS GoPay tidak merespons dengan benar.'], 502);
    }
    if ($status < 200 || $status >= 300) {
        $message = is_string($json['message'] ?? null) ? $json['message'] : 'Permintaan ke gateway QRIS GoPay ditolak.';
        respond(['error' => $message], $status === 409 ? 409 : 502);
    }

    return $json;
}

function normalizeGopayStatus(array $data, string $paymentId, ?string $orderId): array
{
    $status = match (strtoupper((string) ($data['status'] ?? ''))) {
        'PAID' => 'PAID',
        'PENDING' => 'PENDING',
        'EXPIRED' => 'EXPIRED',
        default => strtoupper((string) ($data['status'] ?? 'EXPIRED')),
    };
    $transaction = is_array($data['transaction'] ?? null) ? $data['transaction'] : [];

    return [
        'payment_id' => $paymentId,
        'order_id' => $orderId,
        'payment_type' => 'gopay',
        'amount' => $data['total_amount'] ?? $data['amount'] ?? null,
        'currency' => 'IDR',
        'status' => $status,
        'sender_name' => $transaction['payer_issuer'] ?? null,
        'paid_at' => $data['paid_at'] ?? null,
        'created_at' => $data['created_at'] ?? null,
        'expired_at' => $data['expires_at'] ?? null,
    ];
}

function qrisFee(int $subtotal): int
{
    return (int) round(($subtotal > 100000 ? $subtotal * 0.007 : 0) + $subtotal * 0.0029);
}

function normalizeQrislyStatus(array $data, string $paymentId, ?string $orderId): array
{
    $status = match (strtolower((string) ($data['payment_status'] ?? ''))) {
        'paid' => 'PAID',
        'unpaid', 'pending' => 'PENDING',
        'cancelled', 'canceled' => 'CANCELED',
        default => strtoupper((string) ($data['payment_status'] ?? '')),
    };

    return [
        'payment_id' => $paymentId,
        'order_id' => $orderId,
        'payment_type' => 'qris',
        'amount' => $data['amount'] ?? null,
        'currency' => 'IDR',
        'status' => $status,
        'sender_name' => $data['name'] ?? null,
        'paid_at' => $data['paid_at'] ?? null,
        'created_at' => $data['created_at'] ?? null,
    ];
}

// QRISLY tidak punya webhook, jadi saat status PAID terlihat kita memicu IPN FossBilling
// sendiri. Adapter tetap memverifikasi ulang ke Komerce sebelum melunasi invoice.
function notifyFossBillingPaid(string $paymentId, int $gatewayId, int $invoiceId, ?string $orderId): bool
{
    $apiKey = trim((string) getenv('KOMERCE_API_KEY'));
    $baseUrl = rtrim(trim(getenv('FOSSBILLING_BASE_URL') ?: 'http://localhost:8086'), '/');
    if ($apiKey === '' || preg_match('#^https?://#', $baseUrl) !== 1) {
        return false;
    }
    $body = json_encode(['payment_id' => $paymentId, 'order_id' => $orderId], JSON_UNESCAPED_SLASHES);
    $curl = curl_init($baseUrl . '/ipn.php?' . http_build_query(['gateway_id' => $gatewayId, 'invoice_id' => $invoiceId]));
    curl_setopt_array($curl, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 20,
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => $body,
        CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'X-Callback-Api-Key: ' . hash_hmac('sha256', (string) $body, $apiKey)],
    ]);
    $response = curl_exec($curl);
    $status = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
    curl_close($curl);
    $json = is_string($response) ? json_decode($response, true) : null;
    if ($status < 200 || $status >= 300 || !is_array($json) || !empty($json['error'])) {
        error_log('FossBilling IPN sync failed for ' . $paymentId . ': ' . (is_string($response) ? substr($response, 0, 300) : 'no response'));

        return false;
    }

    return true;
}

function komerceRequest(string $method, string $path, ?array $payload = null): array
{
    $apiKey = trim((string) getenv('KOMERCE_API_KEY'));
    if ($apiKey === '') {
        respond(['error' => 'KOMERCE_API_KEY belum diatur di server.'], 503);
    }
    $baseUrl = rtrim(trim(getenv('KOMERCE_BASE_URL') ?: 'https://api-sandbox.collaborator.komerce.id/user'), '/');
    if (preg_match('#^https://#', $baseUrl) !== 1) {
        respond(['error' => 'KOMERCE_BASE_URL harus HTTPS.'], 500);
    }

    $headers = ['x-api-key: ' . $apiKey, 'Accept: application/json'];
    $options = [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 20, CURLOPT_CUSTOMREQUEST => $method];
    if ($payload !== null) {
        $headers[] = 'Content-Type: application/json';
        $options[CURLOPT_POSTFIELDS] = json_encode($payload, JSON_UNESCAPED_SLASHES);
    }
    $options[CURLOPT_HTTPHEADER] = $headers;

    $curl = curl_init($baseUrl . $path);
    curl_setopt_array($curl, $options);
    $body = curl_exec($curl);
    $status = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
    curl_close($curl);

    $json = is_string($body) ? json_decode($body, true) : null;
    if (!is_array($json)) {
        respond(['error' => 'Komerce tidak merespons dengan benar.'], 502);
    }
    if ($status < 200 || $status >= 300) {
        $message = is_string($json['meta']['message'] ?? null) ? $json['meta']['message'] : 'Permintaan ke Komerce ditolak.';
        respond(['error' => $message], $status === 429 ? 429 : 502);
    }

    return $json;
}

function cartResponse(array $response): array
{
    $cart = $response['result'] ?? null;
    if (!is_array($cart) || !is_array($cart['items'] ?? null)) {
        throw new RuntimeException('FossBilling returned an invalid cart.');
    }

    $items = [];
    foreach ($cart['items'] as $item) {
        if (!is_array($item) || !is_scalar($item['id'] ?? null) || !is_string($item['title'] ?? null)) {
            continue;
        }
        $items[] = [
            'id' => (string) $item['id'],
            'product_id' => is_scalar($item['product_id'] ?? null) ? (string) $item['product_id'] : null,
            'title' => $item['title'],
            'period' => is_string($item['period'] ?? null) ? $item['period'] : null,
            'quantity' => is_numeric($item['quantity'] ?? null) ? (int) $item['quantity'] : 1,
            'price' => is_numeric($item['price'] ?? null) ? $item['price'] + 0 : null,
            'total' => is_numeric($item['total'] ?? null) ? $item['total'] + 0 : null,
        ];
    }

    $currency = $cart['currency']['code'] ?? null;

    return [
        'items' => $items,
        'total' => is_numeric($cart['total'] ?? null) ? $cart['total'] + 0 : 0,
        'currency' => is_string($currency) && preg_match('/^[A-Z]{3}$/', $currency) === 1 ? $currency : 'IDR',
    ];
}

function fetchHelpdesks(): array
{
    if (!function_exists('curl_init') || !class_exists('DOMDocument')) {
        throw new RuntimeException('Required PHP extensions are unavailable.');
    }

    $cookies = $_SESSION['fossbilling_cookies'] ?? [];
    $cookieHeader = [];
    foreach (['fossbilling_session', 'fossbilling_csrf'] as $name) {
        $value = is_array($cookies) ? ($cookies[$name] ?? null) : null;
        if (is_string($value) && $value !== '' && strlen($value) <= 4096
            && preg_match('/[\x00-\x20\x7f;,]/', $value) !== 1) {
            $cookieHeader[] = $name . '=' . $value;
        }
    }
    if (!isset($cookies['fossbilling_session']) || $cookieHeader === []) {
        throw new DomainException('Sesi FossBilling tidak valid. Silakan masuk kembali.', 401);
    }

    $body = '';
    $curl = curl_init(authBaseUrl() . '/support');
    if ($curl === false) {
        throw new RuntimeException('Unable to initialize FossBilling request.');
    }
    curl_setopt_array($curl, [
        CURLOPT_CONNECTTIMEOUT => 3,
        CURLOPT_TIMEOUT => 8,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_COOKIE => implode('; ', $cookieHeader),
        CURLOPT_HTTPHEADER => ['Accept: text/html'],
        CURLOPT_WRITEFUNCTION => static function ($handle, string $chunk) use (&$body): int {
            if (strlen($body) + strlen($chunk) > 2097152) {
                return 0;
            }
            $body .= $chunk;
            return strlen($chunk);
        },
    ]);
    $result = curl_exec($curl);
    $status = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
    curl_close($curl);

    if ($result === false) {
        throw new RuntimeException('FossBilling support page request failed.');
    }
    if ($status >= 300 && $status < 400 || $status === 401 || $status === 403) {
        throw new DomainException('Sesi FossBilling tidak valid. Silakan masuk kembali.', 401);
    }
    if ($status !== 200) {
        throw new RuntimeException('FossBilling support page returned HTTP ' . $status);
    }

    $document = new DOMDocument();
    $previous = libxml_use_internal_errors(true);
    $document->loadHTML('<?xml encoding="UTF-8">' . $body);
    libxml_clear_errors();
    libxml_use_internal_errors($previous);

    $select = (new DOMXPath($document))->query('//select[@name="support_helpdesk_id"]')->item(0);
    if (!$select instanceof DOMElement) {
        throw new RuntimeException('Helpdesk select was not found.');
    }

    $helpdesks = [];
    foreach ($select->getElementsByTagName('option') as $option) {
        $helpdesks[] = [
            'value' => $option->getAttribute('value'),
            'label' => trim($option->textContent),
        ];
    }

    return $helpdesks;
}

function profileBelongsToSession(array $profile): bool
{
    $ownerId = $_SESSION['fossbilling_client']['id'] ?? null;
    $profileId = $profile['id'] ?? null;
    return (is_int($ownerId) || is_string($ownerId))
        && trim((string) $ownerId) !== ''
        && (is_int($profileId) || is_string($profileId))
        && trim((string) $profileId) !== ''
        && hash_equals((string) $ownerId, (string) $profileId);
}

function profileResponse(): array
{
    $response = callFossBillingClient('profile/get', []);
    $profile = $response['result'] ?? null;
    if (!is_array($profile) || !profileBelongsToSession($profile)) {
        throw new DomainException('Profil yang diterima tidak sesuai dengan akun yang sedang masuk.', 403);
    }

    if (!is_string($profile['email'] ?? null) || !filter_var($profile['email'], FILTER_VALIDATE_EMAIL)) {
        throw new RuntimeException('FossBilling returned an invalid client profile.');
    }

    $fields = [
        'id', 'email', 'email_approved', 'type', 'first_name', 'last_name', 'gender',
        'birthday', 'phone_cc', 'phone', 'company', 'company_vat', 'company_number',
        'address_1', 'address_2', 'city', 'state', 'postcode', 'country', 'currency',
        'lang', 'timezone', 'billing_email', 'balance',
    ];
    $numericFields = ['id', 'balance'];
    $normalized = [];
    foreach ($fields as $field) {
        $value = $profile[$field] ?? null;
        $validType = $value === null
            || ($field === 'email_approved' && is_bool($value))
            || (in_array($field, $numericFields, true)
                && (is_string($value) || is_int($value) || is_float($value)))
            || (!in_array($field, $numericFields, true)
                && $field !== 'email_approved'
                && is_string($value));
        if (!$validType) {
            throw new RuntimeException('FossBilling returned an invalid client profile field.');
        }
        $normalized[$field] = $value;
    }

    return $normalized;
}

function validateProfileInput(array $input): array
{
    $textLimits = [
        'first_name' => 100,
        'last_name' => 100,
        'phone_cc' => 8,
        'phone' => 32,
        'company' => 255,
        'company_vat' => 64,
        'company_number' => 64,
        'address_1' => 255,
        'address_2' => 255,
        'city' => 100,
        'state' => 100,
        'postcode' => 32,
        'country' => 2,
    ];
    $payload = [];
    foreach ($textLimits as $field => $limit) {
        $value = $input[$field] ?? '';
        if (!is_string($value) || strlen($value) > $limit || preg_match('/[\x00-\x1f\x7f]/', $value) === 1) {
            throw new DomainException('Periksa kembali format data profil.', 422);
        }
        $value = trim($value);
        if ($field === 'first_name' && $value === '') {
            throw new DomainException('Nama depan wajib diisi.', 422);
        }
        if ($field === 'phone' && $value !== '' && preg_match('/^[+0-9() .-]+$/', $value) !== 1) {
            throw new DomainException('Format nomor telepon tidak valid.', 422);
        }
        if ($field === 'phone_cc' && $value !== '' && preg_match('/^\+?[0-9]{1,7}$/', $value) !== 1) {
            throw new DomainException('Kode negara nomor telepon tidak valid.', 422);
        }
        if ($field === 'country' && $value !== '' && preg_match('/^[A-Za-z]{2}$/', $value) !== 1) {
            throw new DomainException('Pilih kode negara yang valid (2 huruf).', 422);
        }
        $payload[$field] = $value === '' ? null : $value;
    }

    foreach (['email', 'billing_email'] as $field) {
        $value = $input[$field] ?? '';
        if (!is_string($value) || strlen($value) > 254 || preg_match('/[\x00-\x20\x7f]/', $value) === 1) {
            throw new DomainException('Format email tidak valid.', 422);
        }
        $value = trim($value);
        if (($field === 'email' || $value !== '') && !filter_var($value, FILTER_VALIDATE_EMAIL)) {
            throw new DomainException('Masukkan alamat email yang valid.', 422);
        }
        $payload[$field] = $value === '' ? null : $value;
    }

    $birthday = $input['birthday'] ?? '';
    if (!is_string($birthday) || ($birthday !== '' && (
        preg_match('/^\d{4}-\d{2}-\d{2}$/', $birthday) !== 1
        || !checkdate((int) substr($birthday, 5, 2), (int) substr($birthday, 8, 2), (int) substr($birthday, 0, 4))
    ))) {
        throw new DomainException('Tanggal lahir tidak valid.', 422);
    }
    $payload['birthday'] = $birthday === '' ? null : $birthday;

    $gender = $input['gender'] ?? '';
    if (!is_string($gender) || !in_array($gender, ['', 'male', 'female', 'other'], true)) {
        throw new DomainException('Pilih jenis kelamin yang valid.', 422);
    }
    $payload['gender'] = $gender === '' ? null : $gender;

    $timezone = $input['timezone'] ?? '';
    if (!is_string($timezone) || !in_array($timezone, DateTimeZone::listIdentifiers(), true)) {
        throw new DomainException('Pilih zona waktu yang valid.', 422);
    }
    $payload['timezone'] = $timezone;

    return $payload;
}

// URL publik frontend (SPA). Dipakai redirect pasca bridge login Google agar
// tidak nyasar ke root server API (mis. php -S :8001 di dev). Kosong = relatif.
function appPublicUrl(): ?string
{
    $url = trim((string) getenv('APP_PUBLIC_URL'));
    if ($url === '' || strlen($url) > 2048 || preg_match('/[\x00-\x20\x7F]/', $url) === 1) {
        return null;
    }
    $parts = parse_url($url);
    $scheme = strtolower((string) ($parts['scheme'] ?? ''));
    if (!in_array($scheme, ['http', 'https'], true) || trim((string) ($parts['host'] ?? '')) === '') {
        return null;
    }

    return rtrim($url, '/');
}

function fossbillingPublicUrl(): string
{
    $url = trim((string) getenv('FOSSBILLING_PUBLIC_URL'));
    if ($url === '') {
        // Fallback deployment default; env FOSSBILLING_PUBLIC_URL tetap diprioritaskan.
        $url = 'https://fossbilling.danijh.my.id';
    }

    return rtrim($url, '/');
}

function parsePaymentMethod(string $method): array
{
    [$methodType, $bankCode] = array_pad(explode(':', $method, 2), 2, '');
    $isGopay = $methodType === 'gopay';
    $isQris = $methodType === 'qris';
    $isVa = $methodType === 'va';

    if (!$isGopay && !$isQris && !$isVa) {
        respond(['error' => 'Metode ini belum tersedia. Pilih bank Virtual Account atau QRIS.'], 422);
    }
    if ($isVa && ($bankCode === '' || $bankCode === null)) {
        respond(['error' => 'Pilih bank Virtual Account terlebih dahulu.'], 422);
    }

    return [$methodType, $bankCode, $isGopay, $isQris, $isVa];
}

function currentFossClientId(): int
{
    $id = $_SESSION['fossbilling_client']['id'] ?? null;

    return is_scalar($id) ? (int) $id : 0;
}

function filebrowserConfig(): array
{
    static $config = null;
    if ($config === null) {
        $file = dirname(__DIR__, 2) . '/storage/filebrowser.php';
        $fileConfig = is_file($file) ? (array) include $file : [];
        $config = $fileConfig + [
            'url' => '',
            'jwt_secret' => '',
            'jwt_ttl' => 600,
            'source' => '/juicefs',
            'source_paths' => [],
            'products' => [],
        ];
        foreach ([
            'url' => 'FILEBROWSER_URL',
            'jwt_secret' => 'FILEBROWSER_JWT_SECRET',
            'source' => 'FILEBROWSER_SOURCE',
        ] as $key => $env) {
            $value = trim((string) getenv($env));
            if ($value !== '') {
                $config[$key] = $value;
            }
        }
        $jwtTtl = trim((string) getenv('FILEBROWSER_JWT_TTL'));
        if ($jwtTtl !== '' && ctype_digit($jwtTtl)) {
            $config['jwt_ttl'] = (int) $jwtTtl;
        }
        if (!is_int($config['jwt_ttl']) || $config['jwt_ttl'] < 60) {
            $config['jwt_ttl'] = 600;
        }
    }

    return $config;
}

function fossProductConfigs(): array
{
    static $cache = null;
    if ($cache !== null) {
        return $cache;
    }
    $cache = [];
    $token = trim((string) getenv('FOSSBILLING_ADMIN_TOKEN'));
    if ($token === '' || !function_exists('curl_init')) {
        return $cache;
    }
    $baseUrl = rtrim(trim(getenv('FOSSBILLING_BASE_URL') ?: 'http://localhost:8086'), '/');
    $curl = curl_init($baseUrl . '/api/admin/product/get_list');
    if ($curl === false) {
        return $cache;
    }
    curl_setopt_array($curl, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 8,
        CURLOPT_CONNECTTIMEOUT => 3,
        CURLOPT_POST => true,
        CURLOPT_USERPWD => 'admin:' . $token,
        CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'Accept: application/json'],
        CURLOPT_POSTFIELDS => json_encode(['per_page' => 100]),
    ]);
    $body = curl_exec($curl);
    curl_close($curl);
    $json = is_string($body) ? json_decode($body, true) : null;
    $list = $json['result']['list'] ?? null;
    if (!is_array($list)) {
        return $cache;
    }
    foreach ($list as $product) {
        if (!is_array($product) || !isset($product['id'])) {
            continue;
        }
        $cache[(string) $product['id']] = $product;
    }

    return $cache;
}

// Harga katalog terbaru untuk periode order. Dipakai agar menu Layanan
// menampilkan harga produk saat ini, bukan harga historis saat order dibuat.
function latestProductPrice(array $fbProduct, $period): ?float
{
    $pricing = $fbProduct['pricing'] ?? null;
    if (!is_array($pricing)) {
        return null;
    }
    $type = $pricing['type'] ?? '';
    if ($type === 'recurrent' || is_array($pricing['recurrent'] ?? null)) {
        $recurrent = is_array($pricing['recurrent'] ?? null) ? $pricing['recurrent'] : [];
        if (is_string($period) && $period !== ''
            && isset($recurrent[$period]) && is_array($recurrent[$period])
            && is_numeric($recurrent[$period]['price'] ?? null)) {
            return (float) $recurrent[$period]['price'];
        }

        return null;
    }
    if ($type === 'once') {
        $price = $pricing['once']['price'] ?? null;

        return is_numeric($price) ? (float) $price : null;
    }
    if ($type === 'free') {
        return 0.0;
    }

    return null;
}

function storageProductInfo(array $order): ?array
{
    $productId = isset($order['product_id']) ? (string) $order['product_id'] : null;

    // Sumber utama: config produk di FossBilling admin API.
    // Field yang dikenali di product.config:
    //   storage            — kuota, mis. "100 GB" (wajib untuk produk storage)
    //   storage_scope      — nama tampilan scope/produk (default: slug produk)
    //   storage_mount      — alias storage_scope (kompat config lama)
    //   storage_group      — alias storage_scope (kompat config lama)
    //   storage_source     — slug folder/source FileBrowser (default: slug kategori produk)
    //   storage_grace_hours— grace period setelah expired (default: 720)
    if ($productId !== null) {
        $fbProduct = fossProductConfigs()[$productId] ?? null;
        if (is_array($fbProduct)) {
            $resolved = storageInfoFromFbProduct($fbProduct);
            if ($resolved !== null) {
                return $resolved;
            }
        }
    }

    // Fallback: map manual di storage/filebrowser.php.
    $products = filebrowserConfig()['products'];
    if (!is_array($products) || $products === []) {
        return null;
    }

    $title = isset($order['title']) && is_string($order['title'])
        ? mb_strtolower(trim($order['title']))
        : null;

    foreach ($products as $key => $info) {
        if (!is_array($info)) {
            continue;
        }
        $normalizedKey = is_int($key)
            ? (string) $key
            : mb_strtolower(trim((string) $key));
        if (($productId !== null && $normalizedKey === $productId)
            || ($title !== null && $normalizedKey === $title)) {
            $scopeName = $info['scope'] ?? $info['mount'] ?? $info['group'] ?? null;
            if (!is_string($scopeName) || trim($scopeName) === '') {
                continue;
            }
            $scopeName = trim($scopeName, '/');
            $info['group'] = $scopeName;
            $info['scope'] = '/' . $scopeName;
            $info['mount'] = $scopeName;
            $info['source_slug'] = trim((string) ($info['source_slug'] ?? $info['source'] ?? '')) !== ''
                ? trim((string) ($info['source_slug'] ?? $info['source']))
                : filebrowserSlugify($scopeName);
            $info['quota_bytes'] = storageQuotaBytes($info['quota'] ?? null);
            return $info;
        }
    }

    return null;
}

function storageQuotaBytes($quota): int
{
    if (!is_string($quota) && !is_int($quota) && !is_float($quota)) {
        return 0;
    }
    if (preg_match('/^\s*(\d+(?:\.\d+)?)\s*(b|kb|mb|gb|tb|kib|mib|gib|tib)?\s*$/i', (string) $quota, $m) !== 1) {
        return 0;
    }
    $unit = strtolower($m[2] ?? 'b');
    $factor = match ($unit) {
        'tb', 'tib' => 1099511627776,
        'gb', 'gib' => 1073741824,
        'mb', 'mib' => 1048576,
        'kb', 'kib' => 1024,
        default => 1,
    };

    return (int) round(((float) $m[1]) * $factor);
}


// ---- FileBrowser Quantum storage ----
// Akun filebrowser dibuat otomatis oleh provisioning pipeline
// (filebrowser-provision.php + filebrowser-storage-sync.sh). Di sini kita hanya
// menghitung state keinginan per client lalu menuliskannya ke spec JSON yang
// dikonsumsi script sinkronisasi.

function filebrowserSpecDir(): string
{
    return dirname(__DIR__, 2) . '/storage/filebrowser-storage';
}

function filebrowserStateDir(): string
{
    return dirname(__DIR__, 2) . '/storage/filebrowser-state';
}

function filebrowserWriteJson(string $file, array $payload): void
{
    $dir = dirname($file);
    if (!is_dir($dir)) {
        @mkdir($dir, 0770, true);
    }
    $tmp = $file . '.tmp';
    $encoded = json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
    if ($encoded === false || @file_put_contents($tmp, $encoded, LOCK_EX) === false) {
        return;
    }
    @rename($tmp, $file);
}

// Slug aman untuk nama folder/source: huruf kecil, non [a-z0-9] → '-'.
function filebrowserSlugify(string $value): string
{
    $slug = strtolower(trim($value));
    $slug = preg_replace('/[^a-z0-9]+/', '-', $slug) ?? '';
    return trim($slug, '-');
}

// Root berisi satu folder per produk storage (masing-masing = 1 source
// FileBrowser). FILEBROWSER_SOURCE contoh: /juicefs.
function filebrowserSourceRoot(): string
{
    return rtrim((string) (filebrowserConfig()['source'] ?? '/juicefs'), '/');
}

// Backend path source FileBrowser untuk satu produk, mis. /juicefs/global-vault.
function filebrowserSourcePath(string $sourceSlug): string
{
    $paths = filebrowserConfig()['source_paths'] ?? [];
    foreach ([$sourceSlug, filebrowserSlugify($sourceSlug)] as $key) {
        if (is_string($key) && $key !== '' && isset($paths[$key])
            && is_string($paths[$key]) && trim($paths[$key]) !== '') {
            return rtrim(trim($paths[$key]), '/');
        }
    }
    $slug = filebrowserSlugify($sourceSlug);
    if ($slug === '') {
        return filebrowserSourceRoot();
    }
    // Slug kategori produk -> source S3 per kategori (clients/<slug>).
    // Cek SETELAH source_paths agar mapping eksplisit tetap menang.
    if (in_array($slug, filebrowserCategorySlugs(), true)) {
        $s3Root = trim((string) (filebrowserConfig()['s3_category_root'] ?? ''), '/');
        if ($s3Root !== '') {
            return $s3Root . '/' . $slug;
        }
    }
    return filebrowserSourceRoot() . '/' . $slug;
}

// Slug kategori FOSSBilling untuk satu produk storage — dipakai sebagai
// source_slug fallback bila config.storage_source kosong.
function filebrowserCategorySlug(array $fbProduct): string
{
    $category = $fbProduct['category'] ?? null;
    $title = is_array($category)
        ? trim((string) ($category['title'] ?? $category['name'] ?? ''))
        : '';
    return $title !== '' ? filebrowserSlugify($title) : '';
}

// Semua slug kategori yang punya minimal satu produk storage enabled.
function filebrowserCategorySlugs(): array
{
    static $cache = null;
    if ($cache !== null) {
        return $cache;
    }
    $cache = [];
    foreach (fossProductConfigs() as $fbProduct) {
        if (!is_array($fbProduct) || storageProductInfoFromFbProduct($fbProduct) === null) {
            continue;
        }
        $categorySlug = filebrowserCategorySlug($fbProduct);
        if ($categorySlug !== '') {
            $cache[$categorySlug] = true;
        }
    }

    return array_keys($cache);
}

// Scope user di dalam source produk — selalu namespace per client.
function filebrowserClientScope(int $clientId): string
{
    return '/u' . $clientId;
}

// Key kuota di state file: "<source-path>::<scope>".
function filebrowserQuotaKey(int $clientId, string $sourceSlug): string
{
    return filebrowserSourcePath($sourceSlug) . '::' . filebrowserClientScope($clientId);
}

// Semua source path produk storage yang dikenal (untuk coverage revokasi:
// scope-sync me-replace scope per source, jadi client tanpa order aktif di
// source tsb otomatis kehilangan akses).
function filebrowserAllSourcePaths(): array
{
    $paths = [];
    foreach (fossProductConfigs() as $fbProduct) {
        if (!is_array($fbProduct)) {
            continue;
        }
        $info = storageProductInfoFromFbProduct($fbProduct);
        if ($info !== null) {
            $paths[$info['source_slug']] = true;
        }
    }
    $products = filebrowserConfig()['products'] ?? [];
    if (is_array($products)) {
        foreach ($products as $key => $pinfo) {
            if (!is_array($pinfo)) {
                continue;
            }
            $slug = trim((string) ($pinfo['source_slug'] ?? $pinfo['source'] ?? ''));
            if ($slug === '') {
                $scopeName = $pinfo['scope'] ?? $pinfo['mount'] ?? $pinfo['group'] ?? (is_string($key) ? $key : '');
                $slug = filebrowserSlugify(trim((string) $scopeName, '/'));
            }
            if ($slug !== '') {
                $paths[$slug] = true;
            }
        }
    }
    $out = array_map('filebrowserSourcePath', array_keys($paths));
    $revocationPaths = filebrowserConfig()['revocation_source_paths'] ?? [];
    if (is_array($revocationPaths)) {
        foreach ($revocationPaths as $revocationPath) {
            $revocationPath = trim((string) $revocationPath);
            if ($revocationPath !== '' && str_starts_with($revocationPath, '/')) {
                $out[] = $revocationPath;
            }
        }
    }
    $out = array_values(array_unique($out));
    sort($out);
    return $out;
}

// Info storage lengkap (group/scope/mount/source_slug/quota/quota_bytes/
// grace_hours) dari array product FOSSBilling — dipakai storageProductInfo
// maupun override paket saat downgrade terjadwal.
function storageInfoFromFbProduct(array $fbProduct): ?array
{
    $resolved = storageProductInfoFromFbProduct($fbProduct);
    if ($resolved === null) {
        return null;
    }
    $fbConfig = is_array($fbProduct['config'] ?? null) ? $fbProduct['config'] : [];
    $scopeName = trim((string) ($resolved['scope'] ?? ''), '/');
    $info = [
        'group' => $scopeName,
        'scope' => '/' . $scopeName,
        'mount' => $scopeName,
        'source_slug' => $resolved['source_slug'],
        'quota' => trim((string) ($fbConfig['storage'] ?? '')),
        'quota_bytes' => $resolved['quota_bytes'],
    ];
    if (isset($fbConfig['storage_grace_hours'])
        && is_numeric($fbConfig['storage_grace_hours'])) {
        $info['grace_hours'] = (float) $fbConfig['storage_grace_hours'];
    }

    return $info;
}

// Resolve info storage dari array product FOSSBilling (satu item get_list).
function storageProductInfoFromFbProduct(array $fbProduct): ?array
{
    $status = strtolower(trim((string) ($fbProduct['status'] ?? 'enabled')));
    if ($status !== '' && $status !== 'enabled') {
        return null;
    }
    $fbConfig = is_array($fbProduct['config'] ?? null) ? $fbProduct['config'] : [];
    $quota = $fbConfig['storage'] ?? null;
    if (!is_string($quota) && !is_int($quota) && !is_float($quota)) {
        return null;
    }
    if (trim((string) $quota) === '') {
        return null;
    }
    $slug = trim((string) ($fbProduct['slug'] ?? ''));
    $title = trim((string) ($fbProduct['title'] ?? ''));
    $scopeName = '';
    foreach (['storage_scope', 'storage_mount', 'storage_group'] as $key) {
        $candidate = $fbConfig[$key] ?? null;
        if (is_string($candidate) && trim($candidate) !== '') {
            $scopeName = trim($candidate);
            break;
        }
    }
    if ($scopeName === '') {
        $scopeName = $slug !== '' ? $slug : $title;
    }
    if ($scopeName === '') {
        return null;
    }
    $sourceSlug = trim((string) ($fbConfig['storage_source'] ?? ''));
    if ($sourceSlug === '') {
        // Default: slug kategori produk — satu source FileBrowser per
        // kategori, terisolasi penuh antar kategori.
        $sourceSlug = filebrowserCategorySlug($fbProduct);
    }
    if ($sourceSlug === '') {
        $sourceSlug = $slug !== '' ? $slug : filebrowserSlugify($scopeName);
    }

    return [
        'source_slug' => $sourceSlug,
        'scope' => '/' . trim($scopeName, '/'),
        'quota_bytes' => storageQuotaBytes(trim((string) $quota)),
    ];
}

// ---- Perubahan paket storage (upgrade prorata / downgrade terjadwal) ----
// Spec dispatch: storage/storage-changes/<client_id>.json
//   upgrades:   order_id => {invoice_id, from_product_id, to_product_id, charge, created_at}
//   downgrades: order_id => {from_product_id, to_product_id, effective_at, created_at}
// Upgrade baru diterapkan setelah invoice prorata lunas; downgrade langsung
// menukar product_id order (renewal menagih paket baru) tapi spec storage
// tetap memakai kuota produk lama sampai effective_at (expires_at order).

function storageChangesStoreFile(int $clientId): ?string
{
    if ($clientId <= 0) {
        return null;
    }
    $dir = dirname(__DIR__, 2) . '/storage/storage-changes';
    if (!is_dir($dir) && !mkdir($dir, 0700, true) && !is_dir($dir)) {
        return null;
    }

    return $dir . '/' . $clientId . '.json';
}

function loadStorageChanges(int $clientId): array
{
    $file = storageChangesStoreFile($clientId);
    if ($file === null || !is_file($file)) {
        return ['upgrades' => [], 'downgrades' => [], 'renewals' => []];
    }
    $data = json_decode((string) @file_get_contents($file), true);
    if (!is_array($data)) {
        return ['upgrades' => [], 'downgrades' => [], 'renewals' => []];
    }

    return [
        'upgrades' => is_array($data['upgrades'] ?? null) ? $data['upgrades'] : [],
        'downgrades' => is_array($data['downgrades'] ?? null) ? $data['downgrades'] : [],
        'renewals' => is_array($data['renewals'] ?? null) ? $data['renewals'] : [],
    ];
}

function saveStorageChanges(int $clientId, array $changes): void
{
    $file = storageChangesStoreFile($clientId);
    if ($file === null) {
        return;
    }
    $changes['upgrades'] = array_values($changes['upgrades'] ?? []);
    $changes['downgrades'] = array_values($changes['downgrades'] ?? []);
    $changes['renewals'] = array_values($changes['renewals'] ?? []);
    $tmp = $file . '.tmp';
    $encoded = json_encode($changes);
    if ($encoded !== false && @file_put_contents($tmp, $encoded, LOCK_EX) !== false) {
        @rename($tmp, $file);
    }
}

// Downgrade yang masih menahan kuota produk lama: order_id => from_product_id.
function activeStorageDowngrades(int $clientId, ?int $now = null): array
{
    $now = $now ?? time();
    $map = [];
    foreach (loadStorageChanges($clientId)['downgrades'] as $entry) {
        if (!is_array($entry)) {
            continue;
        }
        $effectiveAt = isset($entry['effective_at']) && is_string($entry['effective_at'])
            ? strtotime($entry['effective_at']) : null;
        $orderId = (string) ($entry['order_id'] ?? '');
        $fromProductId = (string) ($entry['from_product_id'] ?? '');
        if ($orderId === '' || $fromProductId === '' || $effectiveAt === null || $effectiveAt <= $now) {
            continue;
        }
        $map[$orderId] = $fromProductId;
    }

    return $map;
}

// Katalog produk storage: product_id => info + harga per periode.
// Hanya produk dengan config.storage valid (produk storage sungguhan).
function storageCatalog(): array
{
    static $catalog = null;
    if ($catalog !== null) {
        return $catalog;
    }
    $catalog = [];
    foreach (fossProductConfigs() as $productId => $fbProduct) {
        if (!is_array($fbProduct)) {
            continue;
        }
        $info = storageInfoFromFbProduct($fbProduct);
        if ($info === null) {
            continue;
        }
        $prices = [];
        $recurrent = $fbProduct['pricing']['recurrent'] ?? null;
        if (is_array($recurrent)) {
            foreach ($recurrent as $period => $priceInfo) {
                if (is_array($priceInfo) && ($priceInfo['enabled'] ?? false) === true
                    && is_numeric($priceInfo['price'] ?? null)) {
                    $prices[(string) $period] = (float) $priceInfo['price'];
                }
            }
        }
        $catalog[(string) $productId] = [
            'product_id' => (string) $productId,
            'title' => (string) ($fbProduct['title'] ?? ''),
            'slug' => (string) ($fbProduct['slug'] ?? ''),
            'source_slug' => (string) $info['source_slug'],
            'quota' => (string) ($info['quota'] ?? ''),
            'quota_bytes' => (int) ($info['quota_bytes'] ?? 0),
            'prices' => $prices,
        ];
    }

    return $catalog;
}

// Samakan _storage_info order dengan downgrade pending: selama effective_at
// belum lewat, kuota efektif masih produk lama (from_product_id).
function applyStorageDowngradeOverrides(array $orders, array $changes, ?int $now = null): array
{
    $now = $now ?? time();
    foreach ($orders as &$order) {
        if (!is_array($order) || !isset($order['id'])) {
            continue;
        }
        $entry = null;
        foreach ($changes['downgrades'] ?? [] as $candidate) {
            if (is_array($candidate) && (string) ($candidate['order_id'] ?? '') === (string) $order['id']) {
                $entry = $candidate;
                break;
            }
        }
        $effectiveAt = is_array($entry) && isset($entry['effective_at']) && is_string($entry['effective_at'])
            ? strtotime($entry['effective_at']) : null;
        if ($effectiveAt === null || $effectiveAt <= $now) {
            continue;
        }
        $fromProductId = (string) ($entry['from_product_id'] ?? '');
        $fromInfo = $fromProductId !== ''
            ? storageInfoFromFbProduct(fossProductConfigs()[$fromProductId] ?? [])
            : null;
        if ($fromInfo !== null) {
            $order['_storage_info'] = $fromInfo;
        }
    }
    unset($order);

    return $orders;
}

// Produk storage lain dalam source yang sama, diurutkan kuota menaik.
// $currentQuotaBytes dipakai memisahkan upgrade (> ) dan downgrade (< ).
function storageTierOptions(string $sourceSlug, int $currentQuotaBytes): array
{
    $siblings = [];
    foreach (storageCatalog() as $product) {
        if ($product['source_slug'] !== $sourceSlug || $product['quota_bytes'] === $currentQuotaBytes) {
            continue;
        }
        $siblings[] = $product;
    }
    usort($siblings, static fn (array $a, array $b): int => $a['quota_bytes'] <=> $b['quota_bytes']);

    return $siblings;
}

// Tulis spec provisioning untuk satu client FossBilling (format v2 — per source).
// Spec: {"client_id":N,"username":"user@example.com",
//        "sources":["/juicefs/global-vault","/juicefs/global-turbo"],
//        "scopes":[{"source":"/juicefs/global-vault","scope":"/u4",
//                   "name":"Global Vault 1 TB","quotaBytes":1099511627776,
//                   "grace":false}],
//        "decommission":[{"source":"...","scope":"/u4"}],
//        "updated_at":"..."}
// Setiap client mendapat namespace /u<client_id> di dalam source produknya
// masing-masing — folder, scope, dan kuota tidak pernah berbagi antar client
// MAUPUN antar produk. 'scopes' = akses aktif + dalam grace period;
// 'decommission' = scope yang aksesnya harus dicabut (data TIDAK dihapus).
// 'sources' = semua source produk yang dikenal — dipakai sync untuk me-revoke
// scope yang tidak lagi ada di spec (replace semantics per source).
function writeFilebrowserStorageSpec(array $orders, ?int $clientId = null, ?string $username = null): void
{
    $clientId = $clientId ?? currentFossClientId();
    if ($clientId <= 0) {
        return;
    }
    if ($username === null || trim($username) === '') {
        $username = (string) ($_SESSION['fossbilling_client']['email'] ?? '');
    }
    if (!filter_var($username, FILTER_VALIDATE_EMAIL)) {
        // Cron path tidak punya sesi — ambil email via admin API.
        try {
            $client = callFossBillingAdmin('client/get', ['id' => $clientId]);
            $candidate = $client['result']['email'] ?? null;
            if (is_string($candidate) && filter_var($candidate, FILTER_VALIDATE_EMAIL)) {
                $username = $candidate;
            }
        } catch (Throwable $error) {
            error_log('FileBrowser spec: gagal mengambil email client ' . $clientId . ': ' . $error->getMessage());
        }
    }
    if (!filter_var($username, FILTER_VALIDATE_EMAIL)) {
        return;
    }

    $now = time();
    $startOfToday = strtotime('today');
    $clientScope = filebrowserClientScope($clientId);

    // source_slug => ['quota_bytes' => int, 'grace' => bool, 'name' => string]
    $scopes = [];
    $decommission = [];
    // Order dengan downgrade terjadwal tetap memakai kuota/produk lama sampai
    // effective_at — product_id order sudah ditukar agar renewal menagih paket
    // baru, jadi info storage-nya dioverride di sini.
    $downgradeOverrides = activeStorageDowngrades($clientId, $now);
    foreach ($orders as $order) {
        $orderIdKey = (string) ($order['id'] ?? '');
        $overrideProductId = $downgradeOverrides[$orderIdKey] ?? null;
        $info = $overrideProductId !== null
            ? (storageInfoFromFbProduct(fossProductConfigs()[$overrideProductId] ?? []) ?? storageProductInfo($order))
            : storageProductInfo($order);
        if ($info === null) {
            continue;
        }
        $sourceSlug = (string) ($info['source_slug'] ?? '');
        if ($sourceSlug === '' || !preg_match('/^[a-z0-9][a-z0-9-]*$/', $sourceSlug)) {
            continue;
        }

        $status = strtolower((string) ($order['status'] ?? ''));
        $expiresAt = $order['expires_at'] ?? null;
        $expiry = is_string($expiresAt) && $expiresAt !== '' ? strtotime($expiresAt) : null;
        $isActive = in_array($status, ['active', 'paid'], true)
            && ($expiry === null || $expiry >= $startOfToday);

        $graceHours = (float) ($info['grace_hours'] ?? 720);
        $quotaBytes = (int) ($info['quota_bytes'] ?? 0);
        $displayName = (string) ($info['mount'] ?? $info['group'] ?? $sourceSlug);

        if ($isActive) {
            $entry = $scopes[$sourceSlug] ?? ['quota_bytes' => 0, 'grace_quota_bytes' => 0, 'grace' => false, 'active' => false, 'name' => $displayName];
            $entry['quota_bytes'] += $quotaBytes;
            $entry['grace'] = $entry['grace'] || $graceHours > 0;
            $entry['active'] = true;
            $scopes[$sourceSlug] = $entry;
            continue;
        }

        // Order non-aktif: scope tetap diberikan selama grace period.
        // Akses dibatasi read-only (view+download) — upload/modify/delete/
        // create ditolak FileBrowser. Kuota grace hanya dipakai bila tidak
        // ada order aktif di source yang sama (maksimum paket grace, bukan
        // jumlah — order canceled bertumpuk tidak boleh menggelembungkan kuota).
        $anchor = $expiry;
        if ($anchor === null) {
            $anchorCandidate = $order['canceled_at'] ?? $order['created_at'] ?? null;
            $anchor = is_string($anchorCandidate) && $anchorCandidate !== '' ? strtotime($anchorCandidate) : $now;
        }
        if ($anchor + $graceHours * 3600 > $now) {
            $entry = $scopes[$sourceSlug] ?? ['quota_bytes' => 0, 'grace_quota_bytes' => 0, 'grace' => true, 'active' => false, 'name' => $displayName];
            $entry['grace'] = true;
            $entry['grace_quota_bytes'] = max($entry['grace_quota_bytes'], $quotaBytes);
            $scopes[$sourceSlug] = $entry;
        } else {
            $decommission[$sourceSlug] = true;
        }
    }

    $specScopes = [];
    foreach ($scopes as $sourceSlug => $entry) {
        $isActiveSource = !empty($entry['active']);
        $specScope = [
            'source' => filebrowserSourcePath($sourceSlug),
            'scope' => $clientScope,
            'name' => $entry['name'],
            'quotaBytes' => $isActiveSource ? $entry['quota_bytes'] : $entry['grace_quota_bytes'],
            'grace' => $entry['grace'],
        ];
        // Scope murni grace (tanpa order aktif di source yang sama) →
        // read-only. Source lain dengan order aktif tetap full access —
        // permissions di FileBrowser bersifat per source+scope.
        if (!$isActiveSource) {
            $specScope['permissions'] = [
                'view' => true,
                'download' => true,
                'modify' => false,
                'delete' => false,
                'create' => false,
            ];
        }
        $specScopes[] = $specScope;
    }
    usort($specScopes, static fn(array $a, array $b): int => strcmp($a['source'], $b['source']));

    $decomList = [];
    foreach (array_keys($decommission) as $sourceSlug) {
        $decomList[] = [
            'source' => filebrowserSourcePath($sourceSlug),
            'scope' => $clientScope,
        ];
    }

    filebrowserWriteJson(filebrowserSpecDir() . '/' . $clientId . '.json', [
        'client_id' => $clientId,
        'username' => $username,
        'sources' => filebrowserAllSourcePaths(),
        'scopes' => $specScopes,
        'decommission' => $decomList,
        'updated_at' => date('c'),
    ]);
}

// Ringkasan storage untuk dashboard client: dibaca dari state file yang
// ditulis filebrowser-storage-sync.sh (berisi pemakaian kuota aktual).
function filebrowserStorageState(?int $clientId = null): ?array
{
    $clientId = $clientId ?? currentFossClientId();
    if ($clientId <= 0) {
        return null;
    }
    $file = filebrowserStateDir() . '/' . $clientId . '.json';
    if (!is_file($file)) {
        return null;
    }
    $state = json_decode((string) @file_get_contents($file), true);
    return is_array($state) ? $state : null;
}

// Mint JWT HS256 untuk login iframe filebrowser (?jwt=). Klaim minimal:
// sub = username filebrowser (= email FOSSBilling), exp = kedaluwarsa.
function filebrowserMintJwt(string $username): string
{
    $config = filebrowserConfig();
    $secret = (string) ($config['jwt_secret'] ?? '');
    if ($secret === '') {
        throw new DomainException('FileBrowser belum dikonfigurasi (FILEBROWSER_JWT_SECRET).', 503);
    }
    $now = time();
    $ttl = max(60, (int) ($config['jwt_ttl'] ?? 600));
    $encode = static function (array $data): string {
        return rtrim(strtr(base64_encode((string) json_encode($data)), '+/', '-_'), '=');
    };
    $header = $encode(['alg' => 'HS256', 'typ' => 'JWT']);
    $payload = $encode(['sub' => $username, 'iat' => $now, 'exp' => $now + $ttl]);
    $signature = hash_hmac('sha256', $header . '.' . $payload, $secret, true);
    return $header . '.' . $payload . '.' . rtrim(strtr(base64_encode($signature), '+/', '-_'), '=');
}



function clientPaymentsFilePath(int $clientId): string
{
    return dirname(__DIR__, 2) . '/storage/payments/' . $clientId . '.json';
}

function readStoredClientPayments(): array
{
    $clientId = currentFossClientId();
    if ($clientId <= 0) {
        return [];
    }
    $file = clientPaymentsFilePath($clientId);
    $data = is_file($file) ? json_decode((string) @file_get_contents($file), true) : null;
    $payments = is_array($data) && is_array($data['payments'] ?? null) ? $data['payments'] : [];
    $result = [];
    foreach ($payments as $paymentId => $entry) {
        if (is_string($paymentId) && is_array($entry)) {
            $result[$paymentId] = $entry;
        }
    }

    return $result;
}

function writeStoredClientPayment(string $paymentId, array $entry): void
{
    $clientId = currentFossClientId();
    if ($clientId <= 0 || preg_match('#^[A-Za-z0-9._/-]{1,100}$#', $paymentId) !== 1) {
        return;
    }
    if (!is_int($entry['created_at'] ?? null)) {
        $entry['created_at'] = time();
    }

    $payments = readStoredClientPayments();
    // Pangkas entri yang sudah sangat lama — pembayaran gateway tidak berlaku selama itu.
    $cutoff = time() - 30 * 86400;
    foreach ($payments as $existingId => $existing) {
        $created = is_int($existing['created_at'] ?? null) ? $existing['created_at'] : 0;
        if ($created > 0 && $created < $cutoff) {
            unset($payments[$existingId]);
        }
    }
    $payments[$paymentId] = $entry;

    $file = clientPaymentsFilePath($clientId);
    $directory = dirname($file);
    if (!is_dir($directory) && !mkdir($directory, 0750, true) && !is_dir($directory)) {
        return;
    }
    $json = json_encode(['payments' => $payments], JSON_UNESCAPED_SLASHES);
    $tmp = $file . '.tmp.' . bin2hex(random_bytes(4));
    if ($json === false || file_put_contents($tmp, $json, LOCK_EX) === false) {
        @unlink($tmp);
        return;
    }
    rename($tmp, $file);
}

// Simpan pembayaran gateway ke sesi DAN ke file akun, supaya status pembayaran
// (VA/QRIS) tetap bisa dibuka dari browser atau perangkat lain.
function storeKomercePayment(string $paymentId, array $entry): void
{
    $_SESSION['komerce_payments'][$paymentId] = $entry;
    writeStoredClientPayment($paymentId, $entry);
}

function hydrateKomercePayment(string $paymentId): void
{
    if (isset($_SESSION['komerce_payments'][$paymentId]) && is_array($_SESSION['komerce_payments'][$paymentId])) {
        return;
    }
    $stored = readStoredClientPayments()[$paymentId] ?? null;
    if (is_array($stored)) {
        $_SESSION['komerce_payments'][$paymentId] = $stored;
    }
}

function mergeStoredClientPayments(): void
{
    foreach (readStoredClientPayments() as $paymentId => $entry) {
        if (!isset($_SESSION['komerce_payments'][$paymentId])) {
            $_SESSION['komerce_payments'][$paymentId] = $entry;
        }
    }
}

function markKomercePaymentSynced(string $paymentId): void
{
    $entry = $_SESSION['komerce_payments'][$paymentId] ?? null;
    if (!is_array($entry)) {
        $entry = readStoredClientPayments()[$paymentId] ?? null;
    }
    if (!is_array($entry)) {
        return;
    }
    $entry['synced'] = true;
    storeKomercePayment($paymentId, $entry);
}

function paymentExpiryTimestamp($value): ?int
{
    if (is_int($value)) {
        return $value;
    }
    if (is_string($value) && $value !== '') {
        if (preg_match('/^\d{9,11}$/', $value) === 1) {
            return (int) $value;
        }
        $time = strtotime($value);
        return $time === false ? null : $time;
    }

    return null;
}

function gatewayPaymentLiveStatus(string $paymentId, array $stored): ?array
{
    try {
        if (str_starts_with($paymentId, GOPAY_PREFIX)) {
            $query = ['qris_id' => substr($paymentId, strlen(GOPAY_PREFIX))];
            if (is_string($stored['trx_id'] ?? null) && $stored['trx_id'] !== '') {
                $query['trx_id'] = $stored['trx_id'];
            }
            $data = gopayRequest('GET', '/check-payment', $query);
            $payment = normalizeGopayStatus($data, $paymentId, null);

            return ['status' => $payment['status'], 'expired_at' => $payment['expired_at'], 'raw' => $data];
        }
        if (str_starts_with($paymentId, QRISLY_PREFIX)) {
            $data = komerceRequest('GET', '/api/v1/qrisly/payment-status/' . rawurlencode(substr($paymentId, strlen(QRISLY_PREFIX))))['data'] ?? null;
            if (!is_array($data)) {
                return null;
            }
            $payment = normalizeQrislyStatus($data, $paymentId, null);
            $expiredAt = $data['expiry_time'] ?? $data['expired_at'] ?? null;

            return ['status' => $payment['status'], 'expired_at' => is_string($expiredAt) ? $expiredAt : null, 'raw' => $data];
        }
        $data = komerceRequest('GET', '/api/v1/user/payment/status/' . rawurlencode($paymentId))['data'] ?? null;
        if (!is_array($data)) {
            return null;
        }
        $expiredAt = $data['expired_at'] ?? $data['expired_time'] ?? $data['expiry_time'] ?? null;

        return [
            'status' => strtoupper((string) ($data['status'] ?? '')),
            'expired_at' => is_string($expiredAt) || is_int($expiredAt) ? $expiredAt : null,
            'raw' => $data,
        ];
    } catch (Throwable) {
        return null;
    }
}

function qrisStringFromGatewayData(array $data): ?string
{
    foreach (['qris_string', 'qr_string', 'qris_code', 'qr_code', 'qris'] as $key) {
        $value = $data[$key] ?? null;
        if (is_string($value) && trim($value) !== '') {
            return $value;
        }
    }

    return null;
}

// Untuk entri lama yang belum menyimpan payload payment, susun ulang payload
// tampilan dari respons status gateway. Return null bila tidak memungkinkan.
// $bankCode kosong berarti tidak ada pilihan bank — verifikasi bank dilewati.
function legacyGatewayPaymentPayload(string $paymentId, array $stored, array $live, string $methodType, string $bankCode): ?array
{
    $raw = is_array($live['raw'] ?? null) ? $live['raw'] : [];
    $orderRef = is_string($stored['order_ref'] ?? null) ? $stored['order_ref'] : null;

    if (str_starts_with($paymentId, GOPAY_PREFIX)) {
        $qrisString = qrisStringFromGatewayData($raw);
        if ($qrisString === null) {
            return null;
        }

        return [
            'payment_id' => $paymentId,
            'payment_type' => 'gopay',
            'qris_string' => $qrisString,
            'amount' => $raw['total_amount'] ?? $raw['amount'] ?? null,
            'expired_at' => $live['expired_at'] ?? null,
            'status' => 'PENDING',
            'order_id' => $orderRef,
        ];
    }
    if (str_starts_with($paymentId, QRISLY_PREFIX)) {
        $qrisString = qrisStringFromGatewayData($raw);
        if ($qrisString === null) {
            return null;
        }

        return [
            'payment_id' => $paymentId,
            'payment_type' => 'qris',
            'qris_string' => $qrisString,
            'amount' => $raw['amount'] ?? $raw['final_amount'] ?? null,
            'expired_at' => $live['expired_at'] ?? null,
            'status' => 'PENDING',
            'order_id' => $orderRef,
        ];
    }
    // VA Komerce: respons status dipakai apa adanya, tapi bank harus cocok
    // dengan metode yang dipilih ulang oleh pengguna.
    $rawBank = $raw['bank_code'] ?? $raw['channel_code'] ?? $raw['bank'] ?? $raw['channel'] ?? $raw['payment_channel'] ?? $raw['va_bank'] ?? null;
    if ($bankCode !== '' && (!is_string($rawBank) || strtoupper($rawBank) !== strtoupper($bankCode))) {
        return null;
    }
    $payment = $raw;
    $payment['payment_id'] = $paymentId;
    $payment['status'] = 'PENDING';
    if ($live['expired_at'] !== null) {
        $payment['expired_at'] = $live['expired_at'];
    }

    return $payment;
}

// Cari pembayaran gateway yang masih PENDING untuk invoice + metode yang sama
// (sesi + file akun), supaya tombol Bayar melanjutkan pembayaran lama alih-alih
// membuat payment_id Komerce baru. Return null bila tidak ada yang masih berlaku.
function resumeInvoiceGatewayPayment(array $invoice, ?string $method = null): ?array
{
    mergeStoredClientPayments();
    $payments = $_SESSION['komerce_payments'] ?? null;
    if (!is_array($payments)) {
        return null;
    }
    $invoiceId = (int) $invoice['id'];
    // $method null = resume pembayaran pending apa pun untuk invoice ini.
    [$methodType, $bankCode] = $method !== null ? parsePaymentMethod($method) : [null, ''];

    foreach (array_reverse($payments, true) as $paymentId => $stored) {
        if (!is_string($paymentId) || !is_array($stored)
            || (int) ($stored['invoice_id'] ?? 0) !== $invoiceId
            || !empty($stored['synced'])) {
            continue;
        }

        $storedMethod = $stored['method'] ?? null;
        $isLegacy = $storedMethod === null;
        if ($method !== null && !$isLegacy && $storedMethod !== $method) {
            continue;
        }
        // Tipe/metode kandidat untuk payload legacy & penyimpanan ulang.
        $candidateType = str_starts_with($paymentId, GOPAY_PREFIX) ? 'gopay'
            : (str_starts_with($paymentId, QRISLY_PREFIX) ? 'qris' : 'va');
        $candidateBank = '';
        if ($method !== null) {
            if ($isLegacy) {
                // Entri lama tanpa method: cocokkan lewat prefix payment_id;
                // untuk VA bank diverifikasi dari respons status gateway.
                if ($candidateType === 'gopay' && $methodType !== 'gopay') {
                    continue;
                }
                if ($candidateType === 'qris' && $methodType !== 'qris') {
                    continue;
                }
                if ($candidateType === 'va' && $methodType !== 'va') {
                    continue;
                }
                $candidateBank = $bankCode;
            }
        }

        $payment = is_array($stored['payment'] ?? null) ? $stored['payment'] : null;
        if ($payment !== null && !is_string($payment['payment_id'] ?? null)) {
            $payment = null;
        }

        // Buang kandidat yang jelas sudah kedaluwarsa sebelum memanggil gateway.
        if ($payment !== null) {
            $expired = false;
            $expiryTime = paymentExpiryTimestamp($payment['expired_at'] ?? null);
            if ($expiryTime !== null) {
                $expired = $expiryTime <= time();
            }
            if (!$expired && is_int($stored['created_at'] ?? null)
                && !str_starts_with($paymentId, GOPAY_PREFIX)
                && !str_starts_with($paymentId, QRISLY_PREFIX)) {
                // VA Komerce dibuat dengan expiry_duration 86400 detik.
                $expired = $stored['created_at'] + 86400 <= time();
            }
            if ($expired) {
                continue;
            }
        }

        $live = gatewayPaymentLiveStatus($paymentId, $stored);
        if ($live === null || $live['status'] !== 'PENDING') {
            continue;
        }
        $expiryTime = paymentExpiryTimestamp($live['expired_at'] ?? null);
        if ($expiryTime !== null && $expiryTime <= time()) {
            continue;
        }

        if ($payment === null) {
            $payment = legacyGatewayPaymentPayload($paymentId, $stored, $live, $candidateType, $candidateBank);
            if ($payment === null) {
                continue;
            }
        }
        $payment['status'] = 'PENDING';
        if ($live['expired_at'] !== null) {
            $payment['expired_at'] = $live['expired_at'];
        }

        // Lengkapi entri lama agar berikutnya bisa di-resume dari perangkat lain.
        if ($isLegacy || !is_int($stored['created_at'] ?? null) || !is_string($stored['method'] ?? null)) {
            $resolvedMethod = $method;
            if ($resolvedMethod === null) {
                if ($candidateType === 'va') {
                    $payBank = strtoupper((string) ($payment['bank_code'] ?? $payment['channel_code'] ?? $payment['bank'] ?? $payment['channel'] ?? $payment['va_bank'] ?? ''));
                    $resolvedMethod = $payBank !== '' ? 'va:' . $payBank : null;
                } else {
                    $resolvedMethod = $candidateType . ':';
                }
            }
            if ($resolvedMethod !== null) {
                $stored['method'] = $resolvedMethod;
            }
            $stored['created_at'] = is_int($stored['created_at'] ?? null) ? $stored['created_at'] : time();
            $stored['payment'] = $payment;
            storeKomercePayment($paymentId, $stored);
        }

        return [
            'payment' => $payment,
            'invoice' => ['id' => $invoiceId, 'total' => (int) round((float) ($invoice['total'] ?? 0))],
            'error' => null,
            'resumed' => true,
        ];
    }

    return null;
}

function respondInvoiceGatewayPayment(array $invoice, string $method, array $extra = []): never
{
    [$methodType, $bankCode, $isGopay, $isQris, $isVa] = parsePaymentMethod($method);

    $profile = callFossBillingClient('profile/get', [])['result'] ?? null;
    $phone = preg_replace('/[^0-9]/', '', (string) ($profile['phone'] ?? ''));
    $phoneCc = preg_replace('/[^0-9]/', '', (string) ($profile['phone_cc'] ?? ''));
    if ($phone !== '' && $phone[0] !== '0') {
        $phone = ($phoneCc === '62' || $phoneCc === '') ? '0' . $phone : '+' . $phoneCc . $phone;
    }
    if ($phone === '') {
        respond(['error' => 'Lengkapi nomor telepon di menu Profil sebelum melakukan pembayaran.'], 422);
    }
    if (preg_match('/^[0-9]{5,15}$/', preg_replace('/[^0-9]/', '', $phone)) !== 1) {
        respond(['error' => 'Format nomor telepon di profil tidak valid.'], 422);
    }

    // Cari gateway ID Komerce dari FossBilling (sama seperti flow checkout)
    $gateways = callFossBillingClient('invoice/gateways', [], 'guest')['result'] ?? [];
    $gatewayId = null;
    foreach (is_array($gateways) ? $gateways : [] as $gateway) {
        if (is_array($gateway) && ($gateway['code'] ?? null) === 'Komerce' && is_scalar($gateway['id'] ?? null)) {
            $gatewayId = (int) $gateway['id'];
        }
    }
    if (!$isGopay && $gatewayId === null) {
        respond(['error' => 'Gateway pembayaran Komerce belum aktif di sistem.'], 503);
    }

    // Validasi bank VA tersedia di Komerce (khusus VA)
    if ($isVa) {
        $blockedBanks = ['BJB', 'SMBC', 'DBS'];
        if (in_array(strtoupper($bankCode), $blockedBanks, true)) {
            respond(['error' => 'Bank yang dipilih tidak tersedia.'], 422);
        }
        $available = komerceRequest('GET', '/api/v1/user/methods')['data'] ?? [];
        $validBank = false;
        foreach (is_array($available) ? $available : [] as $item) {
            if (is_array($item) && ($item['payment_type'] ?? null) === 'va' && strtoupper((string) ($item['bank_code'] ?? '')) === strtoupper($bankCode)) {
                $validBank = true;
            }
        }
        if (!$validBank) {
            respond(['error' => 'Bank yang dipilih tidak tersedia.'], 422);
        }
    }

    $invoiceTotal = (int) round((float) $invoice['total']);
    $vaFee = 4440;
    $fee = $isGopay ? 0 : ($isQris ? qrisFee($invoiceTotal) : $vaFee);
    $amount = $invoiceTotal + $fee;
    if ($amount < 10000) {
        respond(['error' => 'Nominal pembayaran minimal Rp 10.000.'], 422);
    }

    $invoiceNumber = is_string($invoice['serie_nr'] ?? null) && $invoice['serie_nr'] !== ''
        ? $invoice['serie_nr']
        : 'INV' . $invoice['id'];

    if ($isGopay) {
        $generated = gopayRequest('POST', '/create-qris', ['amount' => $amount, 'unique_code' => 'true']);
        $qris = is_array($generated['data'] ?? null) ? $generated['data'] : null;
        if ($qris === null || !is_string($qris['qris_id'] ?? null) || preg_match('/^[A-Za-z0-9._-]{1,64}$/', $qris['qris_id']) !== 1
            || !is_string($qris['qris_code'] ?? null) || $qris['qris_code'] === '') {
            throw new RuntimeException('Gateway QRIS GoPay mengembalikan respons yang tidak dikenali.');
        }
        $paymentId = GOPAY_PREFIX . $qris['qris_id'];
        $paymentPayload = [
            'payment_id' => $paymentId,
            'payment_type' => 'gopay',
            'qris_string' => $qris['qris_code'],
            'amount' => (int) ($qris['total_amount'] ?? $amount),
            'original_amount' => (int) ($qris['amount'] ?? $amount),
            'unique_code' => $qris['unique_code'] ?? null,
            'trx_id' => $qris['trx_id'] ?? null,
            'expired_at' => $qris['expires_at'] ?? null,
            'status' => 'PENDING',
            'order_id' => mb_substr($invoiceNumber, 0, 100),
        ];
        storeKomercePayment($paymentId, [
            'invoice_id' => (int) $invoice['id'],
            'order_id' => null,
            'order_ref' => mb_substr($invoiceNumber, 0, 100),
            'gateway_id' => 0,
            'trx_id' => is_string($qris['trx_id'] ?? null) ? $qris['trx_id'] : null,
            'method' => $method,
            'created_at' => time(),
            'payment' => $paymentPayload,
        ]);
        respond([
            'payment' => $paymentPayload,
            'invoice' => ['id' => (int) $invoice['id'], 'total' => $invoiceTotal],
            'error' => null,
        ] + $extra);
    }

    if ($isQris) {
        $qrisId = (int) (getenv('KOMERCE_QRIS_ID') ?: 1438);
        $generated = komerceRequest('POST', '/api/v1/qrisly/generate-qris', [
            'qris_id' => $qrisId,
            'amount' => $amount,
            'output_type' => 'string',
            'unique_amount' => true,
        ]);
        $qris = $generated['data'] ?? null;
        if (!is_array($qris) || !is_numeric($qris['history_id'] ?? null) || !is_string($qris['qris_string'] ?? null) || $qris['qris_string'] === '') {
            throw new RuntimeException('Komerce returned an unexpected QRIS response.');
        }
        $paymentId = QRISLY_PREFIX . (int) $qris['history_id'];
        $paymentPayload = [
            'payment_id' => $paymentId,
            'payment_type' => 'qris',
            'qris_string' => $qris['qris_string'],
            'amount' => (int) ($qris['final_amount'] ?? $amount),
            'original_amount' => (int) ($qris['original_amount'] ?? $amount),
            'expired_at' => $qris['expiry_time'] ?? null,
            'status' => 'PENDING',
            'order_id' => mb_substr($invoiceNumber, 0, 100),
        ];
        storeKomercePayment($paymentId, [
            'invoice_id' => (int) $invoice['id'],
            'order_id' => null,
            'order_ref' => mb_substr($invoiceNumber, 0, 100),
            'gateway_id' => $gatewayId,
            'method' => $method,
            'created_at' => time(),
            'payment' => $paymentPayload,
        ]);
        respond([
            'payment' => $paymentPayload,
            'invoice' => ['id' => (int) $invoice['id'], 'total' => $invoiceTotal],
            'error' => null,
        ] + $extra);
    }

    // Virtual Account
    $buyer = is_array($invoice['buyer'] ?? null) ? $invoice['buyer'] : [];
    $sessionClient = $_SESSION['fossbilling_client'] ?? [];
    $name = trim((string) ($buyer['first_name'] ?? '') . ' ' . (string) ($buyer['last_name'] ?? ''));
    if ($name === '') {
        $name = trim((string) ($sessionClient['first_name'] ?? '') . ' ' . (string) ($sessionClient['last_name'] ?? ''));
    }
    if ($name === '') {
        $name = (string) ($sessionClient['name'] ?? '');
    }
    $email = (string) ($buyer['email'] ?? ($sessionClient['email'] ?? ($_SESSION['fossbilling_client']['email'] ?? '')));
    $lines = is_array($invoice['lines'] ?? null) ? $invoice['lines'] : [];
    $items = [];
    foreach ($lines as $line) {
        if (!is_array($line)) {
            continue;
        }
        $lineTitle = mb_substr(trim((string) ($line['title'] ?? 'Item')), 0, 100);
        $items[] = [
            'name' => $lineTitle !== '' ? $lineTitle : 'Item',
            'quantity' => max(1, (int) ($line['quantity'] ?? 1)),
            'price' => (int) round((float) ($line['price'] ?? 0)),
        ];
    }
    if ($items === []) {
        $items[] = ['name' => mb_substr($invoiceNumber, 0, 100), 'quantity' => 1, 'price' => $invoiceTotal];
    }
    $items[] = ['name' => 'Biaya transaksi virtual account', 'quantity' => 1, 'price' => $vaFee];

    $payload = [
        'order_id' => mb_substr($invoiceNumber, 0, 100),
        'payment_type' => 'bank_transfer',
        'channel_code' => $bankCode,
        'amount' => $amount,
        'customer' => [
            'name' => $name !== '' ? $name : 'Pelanggan',
            'email' => $email,
            'phone' => $phone,
        ],
        'items' => $items,
        'expiry_duration' => 86400,
    ];

    $publicUrl = fossbillingPublicUrl();
    if ($publicUrl !== '' && preg_match('#^https://#', $publicUrl) === 1) {
        $payload['callback_url'] = $publicUrl . '/ipn.php?' . http_build_query(['gateway_id' => $gatewayId, 'invoice_id' => (int) $invoice['id']]);
        $payload['callback_api_key'] = hash_hmac('sha256', 'komerce-callback', trim((string) getenv('KOMERCE_API_KEY')));
    }

    $created = komerceRequest('POST', '/api/v1/user/payment/create', $payload);
    $payment = $created['data'] ?? null;
    $paymentId = is_array($payment) ? ($payment['payment_id'] ?? null) : null;
    if (!is_string($paymentId) || preg_match('#^[A-Za-z0-9._/-]{1,100}$#', $paymentId) !== 1) {
        throw new RuntimeException('Komerce returned an unexpected payment response.');
    }
    storeKomercePayment($paymentId, [
        'invoice_id' => (int) $invoice['id'],
        'order_id' => null,
        'order_ref' => mb_substr($invoiceNumber, 0, 100),
        'gateway_id' => $gatewayId,
        'method' => $method,
        'created_at' => time(),
        'payment' => is_array($payment) ? $payment : [],
    ]);

    respond(['payment' => $payment, 'invoice' => ['id' => (int) $invoice['id'], 'total' => $invoiceTotal], 'error' => null] + $extra);
}

$action = $_GET['action'] ?? '';
$storageDirectory = dirname(__DIR__, 2) . '/storage';

if ($action === 'status' && $_SERVER['REQUEST_METHOD'] === 'GET') {
    $_SESSION['csrf_token'] ??= bin2hex(random_bytes(32));
    $fossbillingPublic = fossbillingPublicUrl();
    respond([
        'authenticated' => !empty($_SESSION['fossbilling_authenticated']),
        'client' => !empty($_SESSION['fossbilling_authenticated'])
            ? ($_SESSION['fossbilling_client'] ?? null)
            : null,
        'csrfToken' => $_SESSION['csrf_token'],
        'googleBridgePending' => !empty($_SESSION['google_bridge_client_id']),
        'googleAuth' => [
            'direct_url' => googleOAuthConfig() !== null
                ? ((appPublicUrl() ?? '') . '/api/fossbilling-auth.php?action=google-start')
                : null,
            'login_url' => $fossbillingPublic . '/googleauth/login?redirect=' . rawurlencode('/googleauth/bridge'),
            'signup_url' => $fossbillingPublic . '/googleauth/signup?redirect=' . rawurlencode('/googleauth/bridge'),
        ],
    ]);
}

if ($action === 'profile' && $_SERVER['REQUEST_METHOD'] === 'GET') {
    if (empty($_SESSION['fossbilling_authenticated'])) {
        respond(['error' => 'Sesi akun tidak valid. Silakan masuk kembali.'], 401);
    }

    try {
        respond(['profile' => profileResponse()]);
    } catch (DomainException $error) {
        if ($error->getCode() === 401) {
            $_SESSION = [];
        }
        respond(['error' => $error->getMessage()], $error->getCode() ?: 422);
    } catch (Throwable $error) {
        error_log('FossBilling profile API error: ' . $error->getMessage());
        respond(['error' => 'Profil tidak dapat dimuat dari server akun. Coba lagi nanti.'], 502);
    }
}

// --- Penggabungan order untuk produk yang sama ---
// Setiap cart/checkout membuat baris order baru di FossBilling. Secara bisnis,
// membeli ulang produk yang masih aktif harus menambah masa aktif order yang
// ada — bukan menampilkan order ganda di menu Layanan. Rekonsiliasi dilakukan
// lazy di sini karena pembayaran bisa dikonfirmasi lewat beberapa jalur
// (polling payment-status, callback Komerce, pembayaran saldo).

function fossBillingOrderTs($value): ?int
{
    if (!is_string($value) || trim($value) === '') {
        return null;
    }
    $ts = strtotime($value);

    return $ts === false ? null : $ts;
}

function fossBillingAdminWriteOk(array $response): bool
{
    return !isset($response['error'])
        && array_key_exists('result', $response)
        && ($response['result'] === true || $response['result'] === 1 || $response['result'] === '1');
}

function orderMergeStoreFile(int $clientId): ?string
{
    if ($clientId <= 0) {
        return null;
    }
    $dir = dirname(__DIR__, 2) . '/storage/order-merges';
    if (!is_dir($dir) && !mkdir($dir, 0700, true) && !is_dir($dir)) {
        return null;
    }

    return $dir . '/' . $clientId . '.json';
}

function loadOrderMerges(int $clientId): array
{
    $file = orderMergeStoreFile($clientId);
    if ($file === null || !is_file($file)) {
        return [];
    }
    $data = json_decode((string) @file_get_contents($file), true);

    return is_array($data['absorbed'] ?? null) ? $data['absorbed'] : [];
}

function recordOrderMerges(int $clientId, array $absorbed): void
{
    $file = orderMergeStoreFile($clientId);
    if ($file === null || $absorbed === []) {
        return;
    }
    $existing = loadOrderMerges($clientId);
    foreach ($absorbed as $orderId => $primaryId) {
        $existing[(string) $orderId] = ['primary' => (int) $primaryId, 'at' => time()];
    }
    $tmp = $file . '.tmp';
    if (@file_put_contents($tmp, json_encode(['absorbed' => $existing])) !== false) {
        @rename($tmp, $file);
    }
}

function mergeDuplicateServiceOrders(array $orders): array
{
    $clientId = currentFossClientId();
    if ($clientId <= 0) {
        return $orders;
    }
    $absorbedIds = loadOrderMerges($clientId);

    // Order yang sudah tercatat sebagai hasil gabungan selalu disembunyikan;
    // bila pembatalan FossBilling sebelumnya gagal, coba lagi di sini.
    $visible = [];
    foreach ($orders as $order) {
        $id = (string) ($order['id'] ?? '');
        if ($id !== '' && isset($absorbedIds[$id])) {
            $status = strtolower((string) ($order['status'] ?? ''));
            if (in_array($status, ['active', 'paid'], true)) {
                $retry = callFossBillingAdmin('order/update', [
                    'id' => (int) $id,
                    'status' => 'canceled',
                    'reason' => 'Digabung ke order #' . (int) ($absorbedIds[$id]['primary'] ?? 0) . ' (perpanjangan produk yang sama)',
                ]);
                if (!fossBillingAdminWriteOk($retry)) {
                    error_log('FossBilling order merge retry cancel gagal untuk order #' . $id . ': ' . json_encode($retry));
                }
            }
            continue;
        }
        $visible[] = $order;
    }
    $orders = $visible;

    // Kelompokkan order aktif per product_id.
    $groups = [];
    foreach ($orders as $index => $order) {
        if (!in_array(strtolower((string) ($order['status'] ?? '')), ['active', 'paid'], true)) {
            continue;
        }
        $productId = $order['product_id'] ?? null;
        $expiresTs = fossBillingOrderTs($order['expires_at'] ?? null);
        // Order lifetime (tanpa expires_at) atau sudah kedaluwarsa tidak digabung.
        if ($productId === null || $productId === '' || $expiresTs === null || $expiresTs < strtotime('today')) {
            continue;
        }
        $groups[(string) $productId][] = $index;
    }

    $newAbsorbed = [];
    $expiryPatches = [];
    foreach ($groups as $indexes) {
        if (count($indexes) < 2) {
            continue;
        }
        usort($indexes, static function (int $a, int $b) use ($orders): int {
            $orderA = $orders[$a];
            $orderB = $orders[$b];
            $timeA = fossBillingOrderTs($orderA['activated_at'] ?? null)
                ?? fossBillingOrderTs($orderA['created_at'] ?? null)
                ?? (int) ($orderA['id'] ?? 0);
            $timeB = fossBillingOrderTs($orderB['activated_at'] ?? null)
                ?? fossBillingOrderTs($orderB['created_at'] ?? null)
                ?? (int) ($orderB['id'] ?? 0);

            return $timeA <=> $timeB;
        });

        $primaryIndex = $indexes[0];
        $primary = $orders[$primaryIndex];
        $cumulativeExpiry = fossBillingOrderTs($primary['expires_at']);
        $absorbed = [];
        foreach (array_slice($indexes, 1) as $index) {
            $order = $orders[$index];
            $anchor = fossBillingOrderTs($order['activated_at'] ?? null)
                ?? fossBillingOrderTs($order['created_at'] ?? null)
                ?? 0;
            $expires = fossBillingOrderTs($order['expires_at']);
            // Berhenti saat ada jeda masa non-aktif, atau data tanggal tidak valid.
            if ($expires === null || $anchor > $cumulativeExpiry || $expires <= $anchor) {
                break;
            }
            $absorbed[] = $index;
            $cumulativeExpiry += $expires - $anchor;
        }
        if ($absorbed === []) {
            continue;
        }

        $primaryId = (int) $primary['id'];
        $newExpiry = date('Y-m-d H:i:s', $cumulativeExpiry);
        $update = callFossBillingAdmin('order/update', [
            'id' => $primaryId,
            'expires_at' => $newExpiry,
        ]);
        if (!fossBillingAdminWriteOk($update)) {
            error_log('FossBilling order merge gagal update expires_at order #' . $primaryId . ': ' . json_encode($update));
            continue;
        }

        // Catat semua order yang diserap agar tidak memperpanjang berulang;
        // pembatalan di FossBilling tetap dicoba (best effort).
        foreach ($absorbed as $index) {
            $orderId = (int) $orders[$index]['id'];
            $newAbsorbed[$orderId] = $primaryId;
            $cancel = callFossBillingAdmin('order/update', [
                'id' => $orderId,
                'status' => 'canceled',
                'reason' => 'Digabung ke order #' . $primaryId . ' (perpanjangan produk yang sama)',
            ]);
            if (!fossBillingAdminWriteOk($cancel)) {
                error_log('FossBilling order merge gagal cancel order #' . $orderId . ': ' . json_encode($cancel));
            }
        }
        $expiryPatches[$primaryId] = $newExpiry;
    }

    if ($newAbsorbed !== []) {
        recordOrderMerges($clientId, $newAbsorbed);
    }
    if ($expiryPatches === [] && $newAbsorbed === []) {
        return $orders;
    }

    $result = [];
    foreach ($orders as $order) {
        $id = (string) ($order['id'] ?? '');
        if ($id !== '' && isset($newAbsorbed[(int) $id])) {
            continue;
        }
        if (isset($expiryPatches[(int) $id])) {
            $order['expires_at'] = $expiryPatches[(int) $id];
        }
        $result[] = $order;
    }

    return $result;
}

// ---- Upgrade/downgrade paket storage ----

// Order storage milik client untuk aksi perubahan paket. Mengembalikan baris
// order mentah FOSSBilling (field id/product_id/status/period/expires_at/dst).
function clientOrderRows(): array
{
    $response = callFossBillingClient('order/get_list', ['per_page' => 100]);
    $list = $response['result']['list'] ?? null;

    return is_array($list) ? $list : [];
}

// Order aktif yang produknya adalah produk storage (config.storage valid).
function activeStorageOrderRows(array $orders): array
{
    $out = [];
    foreach ($orders as $order) {
        if (!is_array($order)) {
            continue;
        }
        if (!in_array(strtolower((string) ($order['status'] ?? '')), ['active', 'paid'], true)) {
            continue;
        }
        $info = storageProductInfo($order);
        if ($info === null || !isset($order['id'])) {
            continue;
        }
        $order['_storage_info'] = $info;
        $out[] = $order;
    }

    return $out;
}

// Per order storage, pilih target produk dalam source yang sama.
// Arah ditentukan perbandingan quota_bytes: > upgrade, < downgrade.
function storageChangeTarget(array $order, string $targetProductId): ?array
{
    $info = is_array($order['_storage_info'] ?? null) ? $order['_storage_info'] : storageProductInfo($order);
    $sourceSlug = (string) ($info['source_slug'] ?? '');
    $currentQuota = (int) ($info['quota_bytes'] ?? 0);
    if ($sourceSlug === '' || $currentQuota <= 0) {
        return null;
    }
    $target = storageCatalog()[$targetProductId] ?? null;
    if (!is_array($target) || $target['source_slug'] !== $sourceSlug) {
        return null;
    }
    if ($target['quota_bytes'] === $currentQuota) {
        return null;
    }

    return $target;
}

// Order storage aktif client dikelompokkan per source_slug. Info storage
// sudah efektif (override downgrade pending diterapkan), jadi paket yang
// sedang berjalan tetap dianggap "aktif" untuk keperluan deteksi konflik.
function activeStorageOrdersBySource(int $clientId): array
{
    static $cache = [];
    if ($clientId <= 0) {
        return [];
    }
    if (isset($cache[$clientId])) {
        return $cache[$clientId];
    }
    $orders = activeStorageOrderRows(applyPaidStorageUpgrades($clientId, clientOrderRows()));
    $orders = applyStorageDowngradeOverrides($orders, loadStorageChanges($clientId));
    $bySource = [];
    foreach ($orders as $order) {
        // Order kedaluwarsa tidak menghalangi pembelian paket baru.
        $expiresTs = fossBillingOrderTs($order['expires_at'] ?? null);
        if ($expiresTs !== null && $expiresTs < strtotime('today')) {
            continue;
        }
        $info = $order['_storage_info'] ?? null;
        $sourceSlug = is_array($info) ? (string) ($info['source_slug'] ?? '') : '';
        if ($sourceSlug === '') {
            continue;
        }
        $bySource[$sourceSlug][] = $order;
    }

    return $cache[$clientId] = $bySource;
}

// Satu kategori storage (source_slug yang sama) hanya boleh punya SATU order
// aktif — paket berbeda harus lewat ubah paket (upgrade/downgrade), bukan
// order baru yang kuotanya menjumlah. Produk yang SAMA tetap boleh dibeli
// (perpanjangan/tambah durasi, digabung mergeDuplicateServiceOrders).
//
// $cartItems = item keranjang hasil cartResponse() — diperiksa juga agar dua
// paket berbeda dalam satu kategori tidak bisa masuk keranjang bersamaan.
// Return payload konflik untuk respons 409, atau null bila boleh lanjut.
function storagePurchaseConflict(int $clientId, string $productId, array $cartItems): ?array
{
    $target = storageCatalog()[$productId] ?? null;
    if (!is_array($target)) {
        return null;
    }
    $sourceSlug = (string) ($target['source_slug'] ?? '');
    if ($sourceSlug === '') {
        return null;
    }

    // Konflik di dalam keranjang: item lain dengan source_slug sama tapi
    // product_id berbeda.
    foreach ($cartItems as $item) {
        $itemProductId = isset($item['product_id']) ? (string) $item['product_id'] : '';
        if ($itemProductId === '' || $itemProductId === $productId) {
            continue;
        }
        $itemTarget = storageCatalog()[$itemProductId] ?? null;
        if (is_array($itemTarget) && (string) ($itemTarget['source_slug'] ?? '') === $sourceSlug) {
            return [
                'kind' => 'cart',
                'source_slug' => $sourceSlug,
                'existing_product_id' => $itemProductId,
                'existing_title' => (string) ($item['title'] ?? ($itemTarget['title'] ?? '')),
                'target_product_id' => $productId,
                'target_title' => (string) ($target['title'] ?? ''),
            ];
        }
    }

    $orders = activeStorageOrdersBySource($clientId)[$sourceSlug] ?? [];
    if ($orders === []) {
        return null;
    }
    foreach ($orders as $order) {
        if ((string) ($order['product_id'] ?? '') === $productId) {
            // Produk yang sama dengan order aktif = perpanjangan, diizinkan.
            return null;
        }
    }

    // Order representatif = kuota efektif terbesar (pakai yang sedang berlaku
    // bila masih ada sisa order ganda warisan bug lama).
    usort($orders, static function (array $a, array $b): int {
        $qa = (int) ($a['_storage_info']['quota_bytes'] ?? 0);
        $qb = (int) ($b['_storage_info']['quota_bytes'] ?? 0);
        if ($qa !== $qb) {
            return $qb <=> $qa;
        }
        $ea = fossBillingOrderTs($a['expires_at'] ?? null) ?? 0;
        $eb = fossBillingOrderTs($b['expires_at'] ?? null) ?? 0;

        return $eb <=> $ea;
    });
    $order = $orders[0];
    $info = is_array($order['_storage_info'] ?? null) ? $order['_storage_info'] : [];
    $currentQuota = (int) ($info['quota_bytes'] ?? 0);

    return [
        'kind' => 'order',
        'order_id' => (string) ($order['id'] ?? ''),
        'order_title' => (string) ($order['title'] ?? ''),
        'source_slug' => $sourceSlug,
        'current_product_id' => (string) ($order['product_id'] ?? ''),
        'current_title' => (string) ($order['title'] ?? ''),
        'current_quota' => (string) ($info['quota'] ?? ''),
        'target_product_id' => $productId,
        'target_title' => (string) ($target['title'] ?? ''),
        'target_quota' => (string) ($target['quota'] ?? ''),
        'direction' => $target['quota_bytes'] > $currentQuota ? 'upgrade' : 'downgrade',
    ];
}

// Pesan error untuk konflik pembelian paket storage.
function storagePurchaseConflictMessage(array $conflict): string
{
    if (($conflict['kind'] ?? '') === 'cart') {
        return 'Keranjang sudah berisi "' . ($conflict['existing_title'] ?? '')
            . '" yang satu kategori storage dengan "' . ($conflict['target_title'] ?? '')
            . '". Hapus salah satu, atau gunakan Ubah Paket untuk ganti kapasitas.';
    }

    return 'Paket "' . ($conflict['target_title'] ?? '') . '" masih satu kategori dengan paket aktif Anda.'
        . ' Gunakan Ubah Paket untuk upgrade/downgrade — paket yang sama tetap bisa dibeli untuk menambah durasi.';
}

// Konsolidasi order storage ganda warisan bug lama: kategori yang sama hanya
// boleh punya satu order aktif. Pemenang = kuota terbesar (seri: expires_at
// terjauh), sisanya dibatalkan. Dipanggil di services & storage-refresh.
function reconcileDuplicateStorageOrders(array $orders, int $clientId): array
{
    $groups = [];
    foreach ($orders as $index => $order) {
        if (!is_array($order) || !isset($order['id'])) {
            continue;
        }
        if (!in_array(strtolower((string) ($order['status'] ?? '')), ['active', 'paid'], true)) {
            continue;
        }
        // Order kedaluwarsa (status belum di-update cron) tidak ikut
        // direkonsiliasi — jangan biarkan ia "menang" atas order yang valid.
        $expiresTs = fossBillingOrderTs($order['expires_at'] ?? null);
        if ($expiresTs !== null && $expiresTs < strtotime('today')) {
            continue;
        }
        $info = storageProductInfo($order);
        $sourceSlug = is_array($info) ? (string) ($info['source_slug'] ?? '') : '';
        if ($sourceSlug === '') {
            continue;
        }
        $groups[$sourceSlug][] = $index;
    }

    $cancelIds = [];
    foreach ($groups as $indexes) {
        // Hanya rekonsiliasi bila ada produk BERBEDA dalam satu kategori.
        // Duplikat produk yang sama dibiarkan — ditangani
        // mergeDuplicateServiceOrders (perpanjangan expires_at).
        $productIds = [];
        foreach ($indexes as $index) {
            $productIds[(string) ($orders[$index]['product_id'] ?? '')] = true;
        }
        if (count($productIds) < 2) {
            continue;
        }
        usort($indexes, static function (int $a, int $b) use ($orders): int {
            $infoA = storageProductInfo($orders[$a]);
            $infoB = storageProductInfo($orders[$b]);
            $qa = (int) (is_array($infoA) ? ($infoA['quota_bytes'] ?? 0) : 0);
            $qb = (int) (is_array($infoB) ? ($infoB['quota_bytes'] ?? 0) : 0);
            if ($qa !== $qb) {
                return $qb <=> $qa;
            }
            $ea = fossBillingOrderTs($orders[$a]['expires_at'] ?? null) ?? 0;
            $eb = fossBillingOrderTs($orders[$b]['expires_at'] ?? null) ?? 0;

            return $eb <=> $ea;
        });
        $winner = $orders[$indexes[0]];
        $winnerId = (int) ($winner['id'] ?? 0);
        $winnerProductId = (string) ($winner['product_id'] ?? '');
        foreach (array_slice($indexes, 1) as $index) {
            $order = $orders[$index];
            $orderId = (int) ($order['id'] ?? 0);
            // Order dengan product_id sama dengan pemenang = perpanjangan
            // durasi — biarkan untuk digabung mergeDuplicateServiceOrders.
            if ($orderId <= 0 || $orderId === $winnerId
                || (string) ($order['product_id'] ?? '') === $winnerProductId) {
                continue;
            }
            $cancelIds[$orderId] = $winnerId;
        }
    }

    foreach ($cancelIds as $orderId => $winnerId) {
        $cancel = callFossBillingAdmin('order/update', [
            'id' => $orderId,
            'status' => 'canceled',
            'reason' => 'Konsolidasi paket storage: digabung ke order #' . $winnerId . ' (satu paket aktif per kategori)',
        ]);
        if (!fossBillingAdminWriteOk($cancel)) {
            error_log('Storage reconcile gagal cancel order #' . $orderId . ' (client ' . $clientId . '): ' . json_encode($cancel));
            unset($cancelIds[$orderId]);
        }
    }
    if ($cancelIds === []) {
        return $orders;
    }

    return array_values(array_filter($orders, static function ($order) use ($cancelIds): bool {
        $id = (int) ($order['id'] ?? 0);

        return $id <= 0 || !isset($cancelIds[$id]);
    }));
}

// Panjang satu periode billing dalam detik. activated_at TIDAK di-reset oleh
// renewFromOrder (hanya expires_at yang bergeser), jadi expires_at-activated_at
// bisa mencakup >1 periode setelah renewal — prorata harus pakai panjang
// periode, bukan selisih tanggal order.
function storagePeriodSeconds(string $period): ?int
{
    if (!preg_match('/^(\d+)([DWMY])$/', strtoupper(trim($period)), $m)) {
        return null;
    }
    $qty = (int) $m[1];
    return match ($m[2]) {
        'D' => $qty * 86400,
        'W' => $qty * 7 * 86400,
        'M' => $qty * 30 * 86400,
        'Y' => $qty * 365 * 86400,
        default => null,
    };
}

// Sisa periode & fraksi untuk prorata: [expires_ts, total_seconds, remaining_seconds, days_remaining].
function storageOrderProration(array $order): ?array
{
    $expiresTs = fossBillingOrderTs($order['expires_at'] ?? null);
    $period = isset($order['period']) && is_string($order['period']) ? $order['period'] : null;
    $total = $period !== null ? storagePeriodSeconds($period) : null;
    if ($expiresTs === null || $total === null || $total <= 0) {
        return null;
    }
    $remaining = $expiresTs - time();
    if ($remaining <= 0) {
        return null;
    }

    return [$expiresTs, $total, $remaining, (int) ceil($remaining / 86400)];
}

// Harga katalog target untuk periode order; fallback periode lain yang enabled.
function storageTargetPrice(array $target, ?string $period): ?float
{
    $prices = $target['prices'] ?? [];
    if (is_string($period) && isset($prices[$period]) && is_numeric($prices[$period])) {
        return (float) $prices[$period];
    }
    foreach (['30D', '1M', '1Y'] as $fallback) {
        if (isset($prices[$fallback]) && is_numeric($prices[$fallback])) {
            return (float) $prices[$fallback];
        }
    }

    return null;
}

// Payload order/update untuk tukar paket storage: product_id/title saja tidak
// cukup — renewal invoice memakai order.price, jadi harga periode produk baru
// harus ikut ditulis agar perpanjangan menagih paket yang benar.
function storageOrderUpdatePayload(array $order, array $product): array
{
    $payload = [
        'id' => (int) ($order['id'] ?? 0),
        'product_id' => (int) ($product['product_id'] ?? 0),
    ];
    if (($product['title'] ?? '') !== '') {
        $payload['title'] = (string) $product['title'];
    }
    $period = isset($order['period']) && is_string($order['period']) ? $order['period'] : null;
    $price = storageTargetPrice($product, $period);
    if ($price !== null) {
        $payload['price'] = $price;
    }

    return $payload;
}

// Harga target untuk periode order beserta periode yang benar-benar dipakai
// (bisa fallback). Return [price, period_seconds, period_code] atau null.
function storageTargetPricePeriod(array $target, ?string $period): ?array
{
    $prices = is_array($target['prices'] ?? null) ? $target['prices'] : [];
    $candidates = [];
    if (is_string($period) && $period !== '') {
        $candidates[] = $period;
    }
    foreach (['30D', '1M', '1Y'] as $fallback) {
        $candidates[] = $fallback;
    }
    foreach ($candidates as $candidate) {
        if (!isset($prices[$candidate]) || !is_numeric($prices[$candidate])) {
            continue;
        }
        $seconds = storagePeriodSeconds($candidate);
        if ($seconds !== null && $seconds > 0) {
            return [(float) $prices[$candidate], $seconds, $candidate];
        }
    }

    return null;
}

// Harga yang benar-benar dibayar order; fallback harga katalog produk saat
// ini untuk periode order (untuk order lama yang price-nya kosong).
function storageOrderPaidPrice(array $order, ?string $period): float
{
    if (isset($order['price']) && is_numeric($order['price']) && (float) $order['price'] > 0) {
        return (float) $order['price'];
    }
    $productId = isset($order['product_id']) ? (string) $order['product_id'] : '';
    $fromProduct = $productId !== '' ? (storageCatalog()[$productId] ?? null) : null;
    $fallback = is_array($fromProduct) ? storageTargetPrice($fromProduct, $period) : null;

    return $fallback !== null ? $fallback : 0.0;
}

// Bonus durasi tukar paket: nilai sisa periode paket lama
// (order.price × sisa/periode) dikonversi ke detik paket baru berdasarkan
// harga per-detik target. Return [bonus_seconds, period_seconds] atau null.
// Dipakai untuk expires_at baru = now + period_seconds + bonus_seconds.
function storageBonusSeconds(array $order, array $target): ?array
{
    $period = isset($order['period']) && is_string($order['period']) ? $order['period'] : null;
    $priceInfo = storageTargetPricePeriod($target, $period);
    $pro = storageOrderProration($order);
    if ($priceInfo === null || $pro === null) {
        return null;
    }
    [$targetPrice, $targetSeconds] = $priceInfo;
    if ($targetPrice <= 0) {
        return null;
    }
    $paidPrice = storageOrderPaidPrice($order, $period);
    if ($paidPrice <= 0) {
        return null;
    }
    [, $total, $remaining] = $pro;
    $creditValue = $paidPrice * ($remaining / $total);
    $bonus = (int) round($creditValue * $targetSeconds / $targetPrice);

    return [$bonus, $targetSeconds];
}

// expires_at untuk order setelah tukar paket berbayar: periode paket baru
// penuh + bonus konversi sisa paket lama, dihitung dari saat aktivasi.
function storageChangeExpiresAt(array $order, array $target): ?string
{
    $bonusInfo = storageBonusSeconds($order, $target);
    if ($bonusInfo === null) {
        return null;
    }
    [$bonus, $periodSeconds] = $bonusInfo;

    return date('Y-m-d H:i:s', time() + $periodSeconds + $bonus);
}

// Terapkan upgrade yang invoice-nya sudah lunas: tukar product_id order ke
// produk target (expires_at tetap → siklus tagihan mengikuti tanggal awal).
function applyPaidStorageUpgrades(int $clientId, array $orders): array
{
    $changes = loadStorageChanges($clientId);
    $pending = $changes['upgrades'] ?? [];
    if ($pending === []) {
        return $orders;
    }

    $orderIndex = [];
    foreach ($orders as $i => $order) {
        if (!is_array($order) || !isset($order['id'])) {
            continue;
        }
        // Order batal/non-aktif dianggap hilang — pending upgrade dibuang.
        $status = strtolower((string) ($order['status'] ?? ''));
        if (in_array($status, ['canceled', 'cancelled'], true)) {
            continue;
        }
        $orderIndex[(string) $order['id']] = $i;
    }

    $dirty = false;
    $remainingPending = [];
    foreach ($pending as $entry) {
        if (!is_array($entry)) {
            continue;
        }
        $orderId = (string) ($entry['order_id'] ?? '');
        $invoiceId = (int) ($entry['invoice_id'] ?? 0);
        $toProductId = (string) ($entry['to_product_id'] ?? '');
        if ($orderId === '' || $invoiceId <= 0 || $toProductId === '') {
            continue;
        }
        if (!isset($orderIndex[$orderId])) {
            // Order hilang/dibatalkan → buang pending.
            $dirty = true;
            continue;
        }
        $invoice = callFossBillingAdmin('invoice/get', ['id' => $invoiceId]);
        $status = strtolower((string) ($invoice['result']['status'] ?? ''));
        if ($status === 'paid') {
            $target = storageCatalog()[$toProductId] ?? null;
            $orderRow = $orders[$orderIndex[$orderId]];
            $payload = is_array($target)
                ? storageOrderUpdatePayload($orderRow, $target)
                : ['id' => (int) $orderId, 'product_id' => (int) $toProductId];
            // Periode paket baru = periode penuh + bonus konversi sisa paket
            // lama, mulai dari saat invoice lunas.
            $newExpiresAt = is_array($target) ? storageChangeExpiresAt($orderRow, $target) : null;
            if ($newExpiresAt !== null) {
                $payload['expires_at'] = $newExpiresAt;
            }
            $update = callFossBillingAdmin('order/update', $payload);
            if (fossBillingAdminWriteOk($update)) {
                $idx = $orderIndex[$orderId];
                $orders[$idx]['product_id'] = $toProductId;
                if (isset($payload['title'])) {
                    $orders[$idx]['title'] = $payload['title'];
                }
                if (isset($payload['price'])) {
                    $orders[$idx]['price'] = $payload['price'];
                }
                if (isset($payload['expires_at'])) {
                    $orders[$idx]['expires_at'] = $payload['expires_at'];
                }
                // Upgrade membatalkan downgrade terjadwal untuk order yang sama.
                $changes['downgrades'] = array_values(array_filter(
                    is_array($changes['downgrades'] ?? null) ? $changes['downgrades'] : [],
                    static fn ($e) => !is_array($e) || (string) ($e['order_id'] ?? '') !== $orderId
                ));
                $dirty = true;
                continue;
            }
            error_log('Storage upgrade apply gagal order #' . $orderId . ': ' . json_encode($update));
        } elseif (in_array($status, ['canceled', 'cancelled', 'refunded'], true)) {
            $dirty = true;
            continue;
        }
        $remainingPending[] = $entry;
    }

    if ($dirty) {
        $changes['upgrades'] = $remainingPending;
        saveStorageChanges($clientId, $changes);
    }

    return $orders;
}

// ---- Perpanjangan layanan (perpanjang manual 1/3/6/12 bulan) ----

// Harga bulanan paket: periode '1M' atau '30D' yang enabled di pricing
// recurrent produk. Return null bila produk tidak punya harga bulanan.
function renewalMonthlyPrice(array $order): ?float
{
    $productId = isset($order['product_id']) ? (string) $order['product_id'] : '';
    $fbProduct = $productId !== '' ? (fossProductConfigs()[$productId] ?? null) : null;
    $recurrent = is_array($fbProduct) && is_array($fbProduct['pricing']['recurrent'] ?? null)
        ? $fbProduct['pricing']['recurrent'] : [];
    foreach (['1M', '30D'] as $code) {
        $info = $recurrent[$code] ?? null;
        if (is_array($info) && ($info['enabled'] ?? false) === true && is_numeric($info['price'] ?? null)) {
            return (float) $info['price'];
        }
    }

    return null;
}

// Opsi perpanjangan: 1/3/6/12 bulan @ 30 hari/bulan, harga = bulan × bulanan.
function renewalMonthOptions(float $monthlyPrice): array
{
    $options = [];
    foreach ([1, 3, 6, 12] as $months) {
        $options[] = [
            'months' => $months,
            'days' => $months * 30,
            'price' => (int) round($monthlyPrice * $months),
        ];
    }

    return $options;
}

// Terapkan perpanjangan yang invoice-nya sudah lunas: expires_at order
// diperpanjang N×30 hari dari titik akhir masa aktif (atau sekarang bila
// sudah kedaluwarsa). order.price tidak diubah — tagihan renewal reguler
// tetap mengikuti periode paket.
function applyPaidRenewals(int $clientId, array $orders): array
{
    $changes = loadStorageChanges($clientId);
    $pending = $changes['renewals'] ?? [];
    if ($pending === []) {
        return $orders;
    }

    $orderIndex = [];
    foreach ($orders as $i => $order) {
        if (!is_array($order) || !isset($order['id'])) {
            continue;
        }
        $status = strtolower((string) ($order['status'] ?? ''));
        if (in_array($status, ['canceled', 'cancelled'], true)) {
            continue;
        }
        $orderIndex[(string) $order['id']] = $i;
    }

    $dirty = false;
    $remainingPending = [];
    foreach ($pending as $entry) {
        if (!is_array($entry)) {
            continue;
        }
        $orderId = (string) ($entry['order_id'] ?? '');
        $invoiceId = (int) ($entry['invoice_id'] ?? 0);
        $months = (int) ($entry['months'] ?? 0);
        if ($orderId === '' || $invoiceId <= 0 || $months <= 0) {
            continue;
        }
        if (!isset($orderIndex[$orderId])) {
            $dirty = true;
            continue;
        }
        $invoice = callFossBillingAdmin('invoice/get', ['id' => $invoiceId]);
        $status = strtolower((string) ($invoice['result']['status'] ?? ''));
        if ($status === 'paid') {
            $orderRow = $orders[$orderIndex[$orderId]];
            $expiresTs = fossBillingOrderTs($orderRow['expires_at'] ?? null);
            if ($expiresTs === null) {
                // Order lifetime tidak punya masa aktif untuk diperpanjang.
                $dirty = true;
                continue;
            }
            $newExpiresTs = max(time(), $expiresTs) + $months * 30 * 86400;
            $newExpiresAt = date('Y-m-d H:i:s', $newExpiresTs);
            $update = callFossBillingAdmin('order/update', [
                'id' => (int) $orderId,
                'expires_at' => $newExpiresAt,
            ]);
            if (fossBillingAdminWriteOk($update)) {
                $idx = $orderIndex[$orderId];
                $orders[$idx]['expires_at'] = $newExpiresAt;
                $dirty = true;
                continue;
            }
            error_log('Renewal apply gagal order #' . $orderId . ': ' . json_encode($update));
        } elseif (in_array($status, ['canceled', 'cancelled', 'refunded'], true)) {
            $dirty = true;
            continue;
        }
        $remainingPending[] = $entry;
    }

    if ($dirty) {
        $changes['renewals'] = $remainingPending;
        saveStorageChanges($clientId, $changes);
    }

    return $orders;
}

// Buang record downgrade yang effective_at-nya sudah lewat atau order-nya
// sudah tidak aktif — dipanggil agar store tidak menumpuk.
function pruneStorageChanges(int $clientId, array $orders): void
{
    $changes = loadStorageChanges($clientId);
    if (($changes['upgrades'] ?? []) === [] && ($changes['downgrades'] ?? []) === [] && ($changes['renewals'] ?? []) === []) {
        return;
    }
    $activeIds = [];
    foreach ($orders as $order) {
        if (is_array($order) && isset($order['id'])) {
            $activeIds[(string) $order['id']] = true;
        }
    }
    $now = time();
    $dirty = false;
    foreach (['upgrades', 'downgrades', 'renewals'] as $kind) {
        $kept = [];
        foreach ($changes[$kind] ?? [] as $entry) {
            if (!is_array($entry)) {
                $dirty = true;
                continue;
            }
            $orderId = (string) ($entry['order_id'] ?? '');
            if ($orderId === '' || !isset($activeIds[$orderId])) {
                $dirty = true;
                continue;
            }
            if ($kind === 'downgrades') {
                $effectiveAt = isset($entry['effective_at']) && is_string($entry['effective_at'])
                    ? strtotime($entry['effective_at']) : null;
                if ($effectiveAt !== null && $effectiveAt <= $now) {
                    $dirty = true;
                    continue;
                }
            }
            $kept[] = $entry;
        }
        if (count($kept) !== count($changes[$kind] ?? [])) {
            $changes[$kind] = $kept;
        }
    }
    if ($dirty) {
        saveStorageChanges($clientId, $changes);
    }
}

if ($action === 'renew-options' && $_SERVER['REQUEST_METHOD'] === 'GET') {
    if (empty($_SESSION['fossbilling_authenticated'])) {
        respond(['error' => 'Sesi akun tidak valid. Silakan masuk kembali.'], 401);
    }

    $orderId = isset($_GET['order_id']) ? (string) $_GET['order_id'] : '';
    if (preg_match('/^[0-9]{1,18}$/', $orderId) !== 1) {
        respond(['error' => 'Parameter tidak valid.'], 422);
    }

    try {
        $clientId = currentFossClientId();
        $orders = applyPaidRenewals($clientId, clientOrderRows());
        $order = null;
        foreach ($orders as $candidate) {
            if (is_array($candidate) && (string) ($candidate['id'] ?? '') === $orderId) {
                $order = $candidate;
                break;
            }
        }
        $status = is_array($order) ? strtolower((string) ($order['status'] ?? '')) : '';
        if (!is_array($order) || !in_array($status, ['active', 'paid'], true)) {
            respond(['error' => 'Layanan tidak ditemukan atau tidak aktif.'], 404);
        }
        $monthly = renewalMonthlyPrice($order);
        if ($monthly === null || $monthly <= 0) {
            respond(['error' => 'Harga paket tidak tersedia untuk perpanjangan.'], 422);
        }
        if (fossBillingOrderTs($order['expires_at'] ?? null) === null) {
            respond(['error' => 'Layanan ini tidak memiliki masa aktif yang dapat diperpanjang.'], 422);
        }

        $pending = null;
        foreach (loadStorageChanges($clientId)['renewals'] as $entry) {
            if (is_array($entry) && (string) ($entry['order_id'] ?? '') === $orderId) {
                $pending = [
                    'invoice_id' => isset($entry['invoice_id']) ? (int) $entry['invoice_id'] : null,
                    'months' => isset($entry['months']) ? (int) $entry['months'] : null,
                ];
                break;
            }
        }

        respond([
            'order_id' => $orderId,
            'title' => $order['title'] ?? null,
            'expires_at' => $order['expires_at'] ?? null,
            'monthly_price' => $monthly,
            'options' => renewalMonthOptions($monthly),
            'pending' => $pending,
        ]);
    } catch (Throwable $error) {
        error_log('renew-options error: ' . $error->getMessage());
        respond(['error' => 'Gagal memuat opsi perpanjangan. Coba lagi nanti.'], 502);
    }
}

if ($action === 'storage-options' && $_SERVER['REQUEST_METHOD'] === 'GET') {
    if (empty($_SESSION['fossbilling_authenticated'])) {
        respond(['error' => 'Sesi akun tidak valid. Silakan masuk kembali.'], 401);
    }

    try {
        $orders = activeStorageOrderRows(clientOrderRows());
        $changes = loadStorageChanges(currentFossClientId());
        // Order dengan downgrade pending masih menikmati kuota produk lama —
        // options harus dihitung dari kuota efektif (produk dari), bukan
        // product_id order yang sudah tertukar.
        $orders = applyStorageDowngradeOverrides($orders, $changes);
        $pendingUpgrades = [];
        foreach ($changes['upgrades'] as $entry) {
            if (is_array($entry) && isset($entry['order_id'])) {
                $pendingUpgrades[(string) $entry['order_id']] = $entry;
            }
        }
        $pendingDowngrades = [];
        foreach ($changes['downgrades'] as $entry) {
            if (is_array($entry) && isset($entry['order_id'])) {
                $pendingDowngrades[(string) $entry['order_id']] = $entry;
            }
        }

        $result = [];
        foreach ($orders as $order) {
            $info = $order['_storage_info'];
            $orderId = (string) $order['id'];
            $sourceSlug = (string) ($info['source_slug'] ?? '');
            $currentQuota = (int) ($info['quota_bytes'] ?? 0);
            if ($sourceSlug === '' || $currentQuota <= 0) {
                continue;
            }

            $options = [];
            $orderPeriod = isset($order['period']) && is_string($order['period']) ? $order['period'] : null;
            foreach (storageTierOptions($sourceSlug, $currentQuota) as $sibling) {
                $isUpgrade = $sibling['quota_bytes'] > $currentQuota;
                $options[] = [
                    'direction' => $isUpgrade ? 'upgrade' : 'downgrade',
                    'product_id' => $sibling['product_id'],
                    'title' => $sibling['title'],
                    'quota' => $sibling['quota'],
                    // Harga penuh periode order — ditagihkan apa adanya.
                    'period_price' => storageTargetPrice($sibling, $orderPeriod),
                ];
            }

            $result[] = [
                'order_id' => $orderId,
                'title' => $order['title'] ?? null,
                'status' => $order['status'] ?? null,
                'period' => $order['period'] ?? null,
                'expires_at' => $order['expires_at'] ?? null,
                'quota' => $info['quota'] ?? null,
                'quota_bytes' => $currentQuota,
                'pending_upgrade' => $pendingUpgrades[$orderId] ?? null,
                'pending_downgrade' => $pendingDowngrades[$orderId] ?? null,
                'options' => $options,
            ];
        }

        respond(['orders' => $result]);
    } catch (DomainException $error) {
        if ($error->getCode() === 401) {
            $_SESSION = [];
        }
        respond(['error' => $error->getMessage()], $error->getCode() ?: 422);
    } catch (Throwable $error) {
        error_log('FossBilling storage-options error: ' . $error->getMessage());
        respond(['error' => 'Opsi perubahan paket tidak dapat dimuat. Coba lagi nanti.'], 502);
    }
}

if ($action === 'services' && $_SERVER['REQUEST_METHOD'] === 'GET') {
    if (empty($_SESSION['fossbilling_authenticated'])) {
        respond(['error' => 'Sesi akun tidak valid. Silakan masuk kembali.'], 401);
    }

    try {
        $response = callFossBillingClient('order/get_list', ['per_page' => 100]);
        $list = $response['result']['list'] ?? null;
        if (!is_array($list)) {
            throw new RuntimeException('FossBilling returned an invalid order list.');
        }

        // Terapkan upgrade storage yang invoice-nya sudah lunas sebelum
        // order dinormalisasi — product_id harus baru saat storageProductInfo
        // dihitung di bawah.
        try {
            $list = reconcileDuplicateStorageOrders(
                applyPaidRenewals(currentFossClientId(),
                    applyPaidStorageUpgrades(currentFossClientId(), $list)),
                currentFossClientId()
            );
        } catch (Throwable $error) {
            error_log('Storage reconcile error: ' . $error->getMessage());
        }

        $orders = [];
        foreach ($list as $order) {
            if (!is_array($order)
                || (!is_int($order['id'] ?? null) && !is_string($order['id'] ?? null))
                || trim((string) $order['id']) === ''
                || !is_string($order['title'] ?? null)
                || !is_string($order['status'] ?? null)
                || (isset($order['currency']) && !is_string($order['currency']))
                || (isset($order['price'])
                    && ((!is_string($order['price'])
                            && !is_int($order['price'])
                            && !is_float($order['price']))
                        || !is_numeric((string) $order['price'])))
                || (isset($order['period']) && !is_string($order['period']))
                || (isset($order['expires_at']) && !is_string($order['expires_at']))
                || (isset($order['product_id']) && !is_scalar($order['product_id']))
                || (isset($order['activated_at']) && !is_string($order['activated_at']))
                || (isset($order['created_at']) && !is_string($order['created_at']))
                || (isset($order['canceled_at']) && !is_string($order['canceled_at']))
                || (isset($order['reason']) && !is_string($order['reason']))
                || (isset($order['notes']) && !is_string($order['notes']))
                || (isset($order['service_type']) && !is_string($order['service_type']))
                || (isset($order['unpaid_invoice_id']) && !is_scalar($order['unpaid_invoice_id']))
                || (isset($order['active_tickets'])
                    && !is_int($order['active_tickets'])
                    && !(is_string($order['active_tickets']) && ctype_digit($order['active_tickets'])))
                || (isset($order['total'])
                    && ((!is_string($order['total'])
                            && !is_int($order['total'])
                            && !is_float($order['total']))
                        || !is_numeric((string) $order['total'])))) {
                throw new RuntimeException('FossBilling returned an invalid order record.');
            }

            $orderProductId = isset($order['product_id']) ? (string) $order['product_id'] : null;
            $fbProduct = $orderProductId !== null ? (fossProductConfigs()[$orderProductId] ?? null) : null;
            $latestPrice = is_array($fbProduct)
                ? latestProductPrice($fbProduct, $order['period'] ?? null)
                : null;

            $orders[] = [
                'id' => (string) $order['id'],
                'title' => $order['title'],
                'status' => $order['status'],
                'currency' => $order['currency'] ?? null,
                'price' => $latestPrice ?? ($order['price'] ?? null),
                'paid_price' => $order['price'] ?? null,
                'period' => $order['period'] ?? null,
                'expires_at' => $order['expires_at'] ?? null,
                'product_id' => isset($order['product_id']) ? (string) $order['product_id'] : null,
                'activated_at' => $order['activated_at'] ?? null,
                'created_at' => $order['created_at'] ?? null,
                'canceled_at' => $order['canceled_at'] ?? null,
                'reason' => $order['reason'] ?? null,
                'notes' => $order['notes'] ?? null,
                'service_type' => $order['service_type'] ?? null,
                'unpaid_invoice_id' => isset($order['unpaid_invoice_id']) ? (string) $order['unpaid_invoice_id'] : null,
                'active_tickets' => isset($order['active_tickets']) ? (int) $order['active_tickets'] : 0,
                'total' => $order['total'] ?? null,
                'storage' => storageProductInfo($order),
            ];
        }

        try {
            pruneStorageChanges(currentFossClientId(), $orders);
        } catch (Throwable $error) {
            error_log('Storage change prune error: ' . $error->getMessage());
        }

        $orders = mergeDuplicateServiceOrders($orders);

        try {
            writeFilebrowserStorageSpec($orders);
        } catch (Throwable $error) {
            error_log('FileBrowser storage spec error: ' . $error->getMessage());
        }
        $storageSummary = filebrowserStorageState();

        // Usage per scope diisi filebrowser-storage-sync.sh
        // (storage/filebrowser-state/<client_id>.json).
        $fbQuotas = is_array($storageSummary['quotas'] ?? null) ? $storageSummary['quotas'] : [];
        foreach ($orders as &$order) {
            $info = $order['storage'] ?? null;
            if (!is_array($info) || !is_string($info['scope'] ?? null)) {
                continue;
            }
            $fbKey = filebrowserQuotaKey(currentFossClientId(), (string) ($info['source_slug'] ?? ''));
            $quota = $fbQuotas[$fbKey] ?? null;
            if (is_array($quota) && isset($quota['used_bytes'])
                && (is_int($quota['used_bytes']) || (is_string($quota['used_bytes']) && ctype_digit($quota['used_bytes'])))) {
                $order['storage']['used_bytes'] = (int) $quota['used_bytes'];
            }
        }
        unset($order);

        respond(['orders' => $orders, 'storage' => $storageSummary]);
    } catch (DomainException $error) {
        if ($error->getCode() === 401) {
            $_SESSION = [];
        }
        respond(['error' => $error->getMessage()], $error->getCode() ?: 422);
    } catch (Throwable $error) {
        error_log('FossBilling order API error: ' . $error->getMessage());
        respond(['error' => 'Daftar layanan tidak dapat dimuat dari server akun. Coba lagi nanti.'], 502);
    }
}

// Refresh storage spec untuk SEMUA client FossBilling — dipakai cron/admin
// job agar paket expired tetap dicabut tanpa menunggu user login.
// Akses: GET ?action=storage-refresh&token=<FOSSBILLING_ADMIN_TOKEN>
// Opsional: &client_id=<id> untuk refresh satu client saja.
if ($action === 'storage-refresh' && $_SERVER['REQUEST_METHOD'] === 'GET') {
    $adminToken = trim((string) getenv('FOSSBILLING_ADMIN_TOKEN'));
    // Header diprioritaskan agar token tidak tercatat di access log web server.
    $givenToken = (string) ($_SERVER['HTTP_X_ADMIN_TOKEN'] ?? $_GET['token'] ?? '');
    if ($adminToken === '' || $givenToken === '' || !hash_equals($adminToken, $givenToken)) {
        respond(['error' => 'Token tidak valid.'], 403);
    }

    $onlyClientId = isset($_GET['client_id']) && ctype_digit((string) $_GET['client_id'])
        ? (int) $_GET['client_id'] : null;

    // Kumpulkan semua order admin, dikelompokkan per client_id.
    $ordersByClient = [];
    $page = 1;
    $perPage = 100;
    $maxPages = 100;
    while ($page <= $maxPages) {
        $response = callFossBillingAdmin('order/get_list', [
            'per_page' => $perPage,
            'page' => $page,
        ]);
        $list = $response['result']['list'] ?? null;
        if (!is_array($list) || $list === []) {
            break;
        }
        foreach ($list as $order) {
            if (!is_array($order)) {
                continue;
            }
            $cid = $order['client_id'] ?? null;
            if ($cid === null || !is_numeric($cid)) {
                continue;
            }
            $cid = (int) $cid;
            if ($onlyClientId !== null && $cid !== $onlyClientId) {
                continue;
            }
            $ordersByClient[$cid][] = $order;
        }
        if (count($list) < $perPage) {
            break;
        }
        $page++;
    }

    $processed = 0;
    $errors = 0;
    foreach ($ordersByClient as $cid => $clientOrders) {
        try {
            $clientOrders = reconcileDuplicateStorageOrders(
                applyPaidRenewals($cid, applyPaidStorageUpgrades($cid, $clientOrders)),
                $cid
            );
            pruneStorageChanges($cid, $clientOrders);
            writeFilebrowserStorageSpec($clientOrders, $cid);
            $processed++;
        } catch (Throwable $error) {
            $errors++;
            error_log('storage-refresh spec error client ' . $cid . ': ' . $error->getMessage());
        }
    }

    respond([
        'ok' => true,
        'clients' => $processed,
        'errors' => $errors,
        'orders_seen' => array_sum(array_map('count', $ordersByClient)),
    ]);
}

if ($action === 'invoices' && $_SERVER['REQUEST_METHOD'] === 'GET') {
    if (empty($_SESSION['fossbilling_authenticated'])) {
        respond(['error' => 'Sesi akun tidak valid. Silakan masuk kembali.'], 401);
    }

    try {
        $response = callFossBillingClient('invoice/get_list', ['per_page' => 100]);
        $list = $response['result']['list'] ?? null;
        if (!is_array($list)) {
            throw new RuntimeException('FossBilling returned an invalid invoice list.');
        }

        $invoices = [];
        foreach ($list as $invoice) {
            if (!is_array($invoice)
                || (!is_int($invoice['id'] ?? null) && !is_string($invoice['id'] ?? null))
                || trim((string) $invoice['id']) === ''
                || !is_string($invoice['status'] ?? null)
                || (isset($invoice['currency']) && !is_string($invoice['currency']))
                || (isset($invoice['total']) && !is_numeric($invoice['total']))
                || (isset($invoice['due_at']) && !is_string($invoice['due_at']))
                || (isset($invoice['paid_at']) && !is_string($invoice['paid_at']))
                || (isset($invoice['created_at']) && !is_string($invoice['created_at']))) {
                throw new RuntimeException('FossBilling returned an invalid invoice record.');
            }

            $status = strtolower(trim($invoice['status']));
            if ($status === '') {
                throw new RuntimeException('FossBilling returned an invalid invoice status.');
            }

            $lines = is_array($invoice['lines'] ?? null) ? $invoice['lines'] : [];
            $titles = [];
            $period = null;
            foreach ($lines as $line) {
                if (!is_array($line)) {
                    continue;
                }
                $title = trim((string) ($line['title'] ?? ''));
                if ($title !== '') {
                    $titles[] = $title;
                }
                if ($period === null && is_string($line['period'] ?? null) && $line['period'] !== '') {
                    $period = $line['period'];
                }
            }

            $invoices[] = [
                'id' => (string) $invoice['id'],
                'number' => is_string($invoice['serie_nr'] ?? null) && $invoice['serie_nr'] !== ''
                    ? $invoice['serie_nr']
                    : (string) $invoice['id'],
                'status' => $status,
                'currency' => is_string($invoice['currency'] ?? null) ? strtoupper($invoice['currency']) : null,
                'total' => is_numeric($invoice['total'] ?? null) ? (float) $invoice['total'] : null,
                'subtotal' => is_numeric($invoice['subtotal'] ?? null) ? (float) $invoice['subtotal'] : null,
                'due_at' => is_string($invoice['due_at'] ?? null) && $invoice['due_at'] !== '' ? $invoice['due_at'] : null,
                'paid_at' => is_string($invoice['paid_at'] ?? null) && $invoice['paid_at'] !== '' ? $invoice['paid_at'] : null,
                'created_at' => is_string($invoice['created_at'] ?? null) && $invoice['created_at'] !== '' ? $invoice['created_at'] : null,
                'period' => $period,
                'title' => $titles === [] ? null : implode(', ', array_slice($titles, 0, 3)),
            ];
        }

        respond(['invoices' => $invoices]);
    } catch (DomainException $error) {
        if ($error->getCode() === 401) {
            $_SESSION = [];
        }
        respond(['error' => $error->getMessage()], $error->getCode() ?: 422);
    } catch (Throwable $error) {
        error_log('FossBilling invoice API error: ' . $error->getMessage());
        respond(['error' => 'Daftar tagihan tidak dapat dimuat dari server akun. Coba lagi nanti.'], 502);
    }
}

if ($action === 'wallet' && $_SERVER['REQUEST_METHOD'] === 'GET') {
    if (empty($_SESSION['fossbilling_authenticated'])) {
        respond(['error' => 'Sesi akun tidak valid. Silakan masuk kembali.'], 401);
    }

    try {
        $totalResponse = callFossBillingClient('client/balance_get_total', []);
        $balance = $totalResponse['result'] ?? null;
        if ((!is_int($balance) && !is_float($balance) && !is_string($balance))
            || !is_numeric((string) $balance)) {
            throw new RuntimeException('FossBilling returned an invalid balance.');
        }

        $listResponse = callFossBillingClient('client/balance_get_list', ['per_page' => 50]);
        $list = $listResponse['result']['list'] ?? null;
        if (!is_array($list)) {
            throw new RuntimeException('FossBilling returned an invalid balance list.');
        }

        $transactions = [];
        $currency = null;
        foreach ($list as $entry) {
            if (!is_array($entry)
                || (!is_int($entry['id'] ?? null) && !is_string($entry['id'] ?? null))
                || trim((string) $entry['id']) === ''
                || !is_numeric($entry['amount'] ?? null)
                || !is_string($entry['created_at'] ?? null)) {
                throw new RuntimeException('FossBilling returned an invalid balance record.');
            }
            $entryCurrency = is_string($entry['currency'] ?? null)
                && preg_match('/^[A-Za-z]{3}$/', $entry['currency']) === 1
                ? strtoupper($entry['currency'])
                : null;
            if ($currency === null) {
                $currency = $entryCurrency;
            }
            $transactions[] = [
                'id' => (string) $entry['id'],
                'description' => is_string($entry['description'] ?? null) ? $entry['description'] : '',
                'amount' => (float) $entry['amount'],
                'currency' => $entryCurrency,
                'created_at' => $entry['created_at'],
            ];
        }

        respond([
            'balance' => (float) $balance,
            'currency' => $currency ?? 'IDR',
            'transactions' => $transactions,
        ]);
    } catch (DomainException $error) {
        if ($error->getCode() === 401) {
            $_SESSION = [];
        }
        respond(['error' => $error->getMessage()], $error->getCode() ?: 422);
    } catch (Throwable $error) {
        error_log('FossBilling wallet API error: ' . $error->getMessage());
        respond(['error' => 'Dompet tidak dapat dimuat dari server akun. Coba lagi nanti.'], 502);
    }
}

if ($action === 'invoice' && $_SERVER['REQUEST_METHOD'] === 'GET') {
    if (empty($_SESSION['fossbilling_authenticated'])) {
        respond(['error' => 'Sesi akun tidak valid. Silakan masuk kembali.'], 401);
    }

    $invoiceId = isset($_GET['id']) && is_string($_GET['id']) ? trim($_GET['id']) : '';
    if (preg_match('/^[0-9]{1,18}$/', $invoiceId) !== 1) {
        respond(['error' => 'Nomor tagihan tidak valid.'], 422);
    }

    try {
        $invoice = findClientInvoiceById($invoiceId);
        respond(['invoice' => buildInvoiceDetail($invoice)]);
    } catch (DomainException $error) {
        if ($error->getCode() === 401) {
            $_SESSION = [];
        }
        respond(['error' => $error->getMessage()], $error->getCode() ?: 422);
    } catch (Throwable $error) {
        error_log('FossBilling invoice detail API error: ' . $error->getMessage());
        respond(['error' => 'Rincian tagihan tidak dapat dimuat dari server akun. Coba lagi nanti.'], 502);
    }
}

if ($action === 'invoice-pdf' && $_SERVER['REQUEST_METHOD'] === 'GET') {
    if (empty($_SESSION['fossbilling_authenticated'])) {
        respond(['error' => 'Sesi akun tidak valid. Silakan masuk kembali.'], 401);
    }

    $invoiceId = isset($_GET['id']) && is_string($_GET['id']) ? trim($_GET['id']) : '';
    if (preg_match('/^[0-9]{1,18}$/', $invoiceId) !== 1) {
        respond(['error' => 'Nomor tagihan tidak valid.'], 422);
    }

    try {
        $invoice = findClientInvoiceById($invoiceId);
        $hash = is_string($invoice['hash'] ?? null) ? $invoice['hash'] : '';
        if (preg_match('/^[a-f0-9]{30,60}$/', $hash) !== 1) {
            throw new DomainException('Tautan PDF untuk tagihan ini belum tersedia.', 422);
        }

        $pdf = fetchFossBillingInvoicePdf($hash);
        $number = is_string($invoice['serie_nr'] ?? null) && $invoice['serie_nr'] !== ''
            ? $invoice['serie_nr']
            : $invoiceId;
        $filename = trim((string) preg_replace('/[^A-Za-z0-9._-]/', '-', $number), '.-');
        if ($filename === '') {
            $filename = 'invoice-' . $invoiceId;
        }
        if (!str_ends_with(strtolower($filename), '.pdf')) {
            $filename .= '.pdf';
        }

        http_response_code(200);
        header('Content-Type: application/pdf');
        header('Content-Disposition: attachment; filename="' . $filename . '"');
        header('Content-Length: ' . strlen($pdf['body']));
        header('Cache-Control: private, no-store');
        echo $pdf['body'];
        exit;
    } catch (DomainException $error) {
        if ($error->getCode() === 401) {
            $_SESSION = [];
        }
        respond(['error' => $error->getMessage()], $error->getCode() ?: 422);
    } catch (Throwable $error) {
        error_log('FossBilling invoice PDF API error: ' . $error->getMessage());
        respond(['error' => 'File PDF tagihan tidak dapat dibuat. Coba lagi nanti.'], 502);
    }
}

// Cek apakah invoice unpaid ini punya pembayaran gateway yang masih PENDING,
// supaya frontend bisa langsung ke halaman status tanpa pilih metode dulu.
if ($action === 'invoice-payment' && $_SERVER['REQUEST_METHOD'] === 'GET') {
    if (empty($_SESSION['fossbilling_authenticated'])) {
        respond(['error' => 'Sesi akun tidak valid. Silakan masuk kembali.'], 401);
    }

    $invoiceId = isset($_GET['id']) && is_string($_GET['id']) ? trim($_GET['id']) : '';
    if (preg_match('/^[0-9]{1,18}$/', $invoiceId) !== 1) {
        respond(['error' => 'Nomor tagihan tidak valid.'], 422);
    }

    try {
        $invoice = findClientInvoiceById($invoiceId);
        if (strtolower((string) ($invoice['status'] ?? '')) !== 'unpaid') {
            respond(['payment' => null, 'error' => 'Tagihan tidak dalam status belum dibayar.'], 422);
        }
        $resumed = resumeInvoiceGatewayPayment($invoice);
        if ($resumed === null) {
            respond(['payment' => null]);
        }
        respond($resumed);
    } catch (DomainException $error) {
        if ($error->getCode() === 401) {
            $_SESSION = [];
        }
        respond(['error' => $error->getMessage()], $error->getCode() ?: 422);
    } catch (Throwable $error) {
        error_log('FossBilling invoice payment lookup error: ' . $error->getMessage());
        respond(['error' => 'Status pembayaran tagihan tidak dapat diperiksa. Coba lagi nanti.'], 502);
    }
}

if ($action === 'payment-methods' && $_SERVER['REQUEST_METHOD'] === 'GET') {
    if (empty($_SESSION['fossbilling_authenticated'])) {
        respond(['error' => 'Sesi akun tidak valid. Silakan masuk kembali.'], 401);
    }
    session_write_close();

    $json = komerceRequest('GET', '/api/v1/user/methods');
    respond(['methods' => $json['data'] ?? $json]);
}

if ($action === 'payment-status' && $_SERVER['REQUEST_METHOD'] === 'GET') {
    if (empty($_SESSION['fossbilling_authenticated'])) {
        respond(['error' => 'Sesi akun tidak valid. Silakan masuk kembali.'], 401);
    }
    $paymentId = $_GET['payment_id'] ?? null;
    if (is_string($paymentId)) {
        hydrateKomercePayment($paymentId);
    }
    if (!is_string($paymentId) || preg_match('#^[A-Za-z0-9._/-]{1,100}$#', $paymentId) !== 1
        || empty($_SESSION['komerce_payments'][$paymentId])) {
        respond(['error' => 'Pembayaran tidak ditemukan.'], 404);
    }
    $stored = $_SESSION['komerce_payments'][$paymentId];
    if (str_starts_with($paymentId, GOPAY_PREFIX)) {
        $qrisId = substr($paymentId, strlen(GOPAY_PREFIX));
        $orderId = is_array($stored) && is_string($stored['order_ref'] ?? null) ? $stored['order_ref'] : null;
        $trxId = is_array($stored) && is_string($stored['trx_id'] ?? null) ? $stored['trx_id'] : null;
        $query = ['qris_id' => $qrisId];
        if ($trxId !== null) {
            $query['trx_id'] = $trxId;
        }
        $data = gopayRequest('GET', '/check-payment', $query);
        $payment = normalizeGopayStatus($data, $paymentId, $orderId);
        if ($payment['status'] === 'PAID' && is_array($stored) && empty($stored['synced'])) {
            $synced = notifyFossBillingPaid($paymentId, (int) ($stored['gateway_id'] ?? 0), (int) ($stored['invoice_id'] ?? 0), $orderId);
            if ($synced) {
                markKomercePaymentSynced($paymentId);
            }
            $payment['invoice_synced'] = $synced;
        }
        session_write_close();
        respond(['payment' => $payment]);
    }
    if (str_starts_with($paymentId, QRISLY_PREFIX)) {
        $historyId = substr($paymentId, strlen(QRISLY_PREFIX));
        $orderId = is_array($stored) && is_string($stored['order_ref'] ?? null) ? $stored['order_ref'] : null;
        $data = komerceRequest('GET', '/api/v1/qrisly/payment-status/' . rawurlencode($historyId))['data'] ?? null;
        if (!is_array($data)) {
            respond(['error' => 'Status pembayaran QRIS tidak dapat dimuat.'], 502);
        }
        $payment = normalizeQrislyStatus($data, $paymentId, $orderId);
        if ($payment['status'] === 'PAID' && is_array($stored) && empty($stored['synced'])) {
            $synced = notifyFossBillingPaid($paymentId, (int) ($stored['gateway_id'] ?? 0), (int) ($stored['invoice_id'] ?? 0), $orderId);
            if ($synced) {
                markKomercePaymentSynced($paymentId);
            }
            $payment['invoice_synced'] = $synced;
        }
        session_write_close();
        respond(['payment' => $payment]);
    }
    $json = komerceRequest('GET', '/api/v1/user/payment/status/' . rawurlencode($paymentId));
    $data = $json['data'] ?? null;
    $payment = is_array($data) ? $data : null;
    // VA Komerce tetap disinkronkan di sini bila status sudah PAID, sebagai
    // cadangan jika webhook callback_url tidak sampai ke FossBilling.
    if (is_array($payment)
        && strtoupper((string) ($payment['status'] ?? '')) === 'PAID'
        && is_array($stored) && empty($stored['synced'])) {
        $orderId = is_string($stored['order_ref'] ?? null) ? $stored['order_ref'] : null;
        $gatewayId = (int) ($stored['gateway_id'] ?? 0);
        // Sesi lama mungkin belum menyimpan gateway_id; cari gateway Komerce.
        if ($gatewayId <= 0) {
            $gateways = callFossBillingClient('invoice/gateways', [], 'guest')['result'] ?? [];
            foreach (is_array($gateways) ? $gateways : [] as $gateway) {
                if (is_array($gateway) && ($gateway['code'] ?? null) === 'Komerce' && is_scalar($gateway['id'] ?? null)) {
                    $gatewayId = (int) $gateway['id'];
                }
            }
        }
        $synced = $gatewayId > 0
            && notifyFossBillingPaid($paymentId, $gatewayId, (int) ($stored['invoice_id'] ?? 0), $orderId);
        if ($synced) {
            markKomercePaymentSynced($paymentId);
        }
        $payment['invoice_synced'] = $synced;
        session_write_close();
        respond(['payment' => $payment]);
    }
    session_write_close();

    respond(['payment' => $payment]);
}

if ($action === 'cart' && $_SERVER['REQUEST_METHOD'] === 'GET') {
    if (empty($_SESSION['fossbilling_authenticated'])) {
        respond(['error' => 'Sesi akun tidak valid. Silakan masuk kembali.'], 401);
    }

    try {
        respond(['cart' => cartResponse(callFossBillingClient('cart/get', [], 'guest'))]);
    } catch (DomainException $error) {
        respond(['error' => $error->getMessage()], $error->getCode() ?: 422);
    } catch (Throwable $error) {
        error_log('FossBilling cart error: ' . $error->getMessage());
        respond(['error' => 'Keranjang tidak dapat dimuat. Coba lagi nanti.'], 502);
    }
}

if ($action === 'helpdesks' && $_SERVER['REQUEST_METHOD'] === 'GET') {
    if (empty($_SESSION['fossbilling_authenticated'])) {
        respond(['error' => 'Sesi akun tidak valid. Silakan masuk kembali.'], 401);
    }

    try {
        respond(['helpdesks' => fetchHelpdesks()]);
    } catch (DomainException $error) {
        if ($error->getCode() === 401) {
            $_SESSION = [];
        }
        respond(['error' => $error->getMessage()], $error->getCode() ?: 422);
    } catch (Throwable $error) {
        error_log('FossBilling helpdesk error: ' . $error->getMessage());
        respond(['error' => 'Daftar helpdesk tidak dapat dimuat. Coba lagi nanti.'], 502);
    }
}

if ($action === 'tickets' && $_SERVER['REQUEST_METHOD'] === 'GET') {
    if (empty($_SESSION['fossbilling_authenticated'])) {
        respond(['error' => 'Sesi akun tidak valid. Silakan masuk kembali.'], 401);
    }

    try {
        $response = callFossBillingClient('support/ticket_get_list', ['per_page' => 100]);
        $result = $response['result'] ?? null;
        if (!is_array($result) || !is_array($result['list'] ?? null)) {
            throw new RuntimeException('FossBilling returned an invalid ticket list.');
        }
        $text = static fn ($value): string => is_scalar($value) ? substr((string) $value, 0, 500) : '';

        $tickets = [];
        foreach ($result['list'] as $ticket) {
            if (!is_array($ticket) || !is_scalar($ticket['id'] ?? null)) {
                continue;
            }
            $tickets[] = [
                'id' => $text($ticket['id']),
                'subject' => $text($ticket['subject'] ?? ''),
                'status' => $text($ticket['status'] ?? ''),
                'helpdesk' => $text(is_array($ticket['helpdesk'] ?? null) ? ($ticket['helpdesk']['name'] ?? '') : ''),
                'created_at' => $text($ticket['created_at'] ?? ''),
            ];
        }

        respond(['total' => (int) ($result['total'] ?? count($tickets)), 'tickets' => $tickets]);
    } catch (DomainException $error) {
        if ($error->getCode() === 401) {
            $_SESSION = [];
        }
        respond(['error' => $error->getMessage()], $error->getCode() ?: 422);
    } catch (Throwable $error) {
        error_log('FossBilling ticket list error: ' . $error->getMessage());
        respond(['error' => 'Daftar tiket tidak dapat dimuat. Coba lagi nanti.'], 502);
    }
}

if ($action === 'notifications' && $_SERVER['REQUEST_METHOD'] === 'GET') {
    $clientId = $_SESSION['fossbilling_client']['id'] ?? null;
    if (empty($_SESSION['fossbilling_authenticated'])
        || !(is_int($clientId) || is_string($clientId))
        || preg_match('/^[0-9]{1,18}$/', (string) $clientId) !== 1) {
        respond(['error' => 'Sesi akun tidak valid. Silakan masuk kembali.'], 401);
    }
    session_write_close();

    $file = $storageDirectory . '/notifications/' . (int) $clientId . '.json';
    $stored = is_file($file) ? json_decode((string) file_get_contents($file), true) : [];
    $stored = is_array($stored) ? $stored : [];
    $lastId = $stored === [] ? 0 : (int) end($stored)['id'];
    $state = readNotificationState($storageDirectory, (int) $clientId);

    if (!isset($_GET['after']) || !is_string($_GET['after']) || preg_match('/^[0-9]{1,18}$/', $_GET['after']) !== 1) {
        respond(['items' => [], 'lastId' => $lastId, 'state' => $state]);
    }

    $after = (int) $_GET['after'];
    // The first poll (after=0) returns the full history so read/cleared state can be applied to it.
    $items = array_values(array_filter($stored, static fn ($item) => (int) $item['id'] > $after));
    respond(['items' => $items, 'lastId' => max($lastId, $after), 'state' => $state]);
}

if ($action === 'ticket' && $_SERVER['REQUEST_METHOD'] === 'GET') {
    if (empty($_SESSION['fossbilling_authenticated'])) {
        respond(['error' => 'Sesi akun tidak valid. Silakan masuk kembali.'], 401);
    }

    $ticketId = $_GET['id'] ?? '';
    if (!is_string($ticketId) || preg_match('/^[0-9]{1,18}$/', $ticketId) !== 1) {
        respond(['error' => 'ID tiket tidak valid.'], 422);
    }

    try {
        $response = callFossBillingClient('support/ticket_get', ['id' => (int) $ticketId]);
        $ticket = $response['result'] ?? null;
        if (!is_array($ticket) || !is_array($ticket['messages'] ?? null)) {
            throw new RuntimeException('FossBilling returned an invalid ticket.');
        }
        $text = static fn ($value): string => is_scalar($value) ? substr((string) $value, 0, 100000) : '';

        $messages = [];
        foreach ($ticket['messages'] as $message) {
            if (!is_array($message)) {
                continue;
            }
            $author = is_array($message['author'] ?? null) ? $message['author'] : [];
            $messages[] = [
                'id' => $text($message['id'] ?? ''),
                'content' => $text($message['content'] ?? ''),
                'author' => $text($author['name'] ?? ''),
                'is_staff' => ($author['role'] ?? 'client') !== 'client',
                'created_at' => $text($message['created_at'] ?? ''),
            ];
        }

        respond(['ticket' => [
            'id' => $text($ticket['id'] ?? $ticketId),
            'subject' => $text($ticket['subject'] ?? ''),
            'status' => $text($ticket['status'] ?? ''),
            'helpdesk' => $text(is_array($ticket['helpdesk'] ?? null) ? ($ticket['helpdesk']['name'] ?? '') : ''),
            'created_at' => $text($ticket['created_at'] ?? ''),
            'messages' => $messages,
        ]]);
    } catch (DomainException $error) {
        if ($error->getCode() === 401) {
            $_SESSION = [];
        }
        respond(['error' => $error->getMessage()], $error->getCode() ?: 422);
    } catch (Throwable $error) {
        error_log('FossBilling ticket error: ' . $error->getMessage());
        respond(['error' => 'Tiket tidak dapat dimuat. Coba lagi nanti.'], 502);
    }
}

if ($action === 'emails' && $_SERVER['REQUEST_METHOD'] === 'GET') {
    if (empty($_SESSION['fossbilling_authenticated'])) {
        respond(['error' => 'Sesi akun tidak valid. Silakan masuk kembali.'], 401);
    }

    try {
        $response = callFossBillingClient('email/get_list', ['per_page' => 20]);
        $result = $response['result'] ?? null;
        if (!is_array($result) || !is_array($result['list'] ?? null)) {
            throw new RuntimeException('FossBilling returned an invalid email list.');
        }
        $text = static fn ($value, int $max = 500): string => is_scalar($value) ? substr((string) $value, 0, $max) : '';

        $emails = [];
        foreach ($result['list'] as $email) {
            if (!is_array($email) || !is_scalar($email['id'] ?? null)) {
                continue;
            }
            $emails[] = [
                'id' => $text($email['id'], 20),
                'subject' => $text($email['subject'] ?? ''),
                'sender' => $text($email['sender'] ?? ''),
                'recipients' => $text($email['recipients'] ?? ''),
                'created_at' => $text($email['created_at'] ?? '', 40),
                'has_attachment' => !empty($email['has_attachment']),
            ];
        }

        respond(['total' => (int) ($result['total'] ?? count($emails)), 'emails' => $emails]);
    } catch (DomainException $error) {
        if ($error->getCode() === 401) {
            $_SESSION = [];
        }
        respond(['error' => $error->getMessage()], $error->getCode() ?: 422);
    } catch (Throwable $error) {
        error_log('FossBilling email list error: ' . $error->getMessage());
        respond(['error' => 'Daftar email tidak dapat dimuat. Coba lagi nanti.'], 502);
    }
}

if ($action === 'email' && $_SERVER['REQUEST_METHOD'] === 'GET') {
    if (empty($_SESSION['fossbilling_authenticated'])) {
        respond(['error' => 'Sesi akun tidak valid. Silakan masuk kembali.'], 401);
    }

    $emailId = $_GET['id'] ?? '';
    if (!is_string($emailId) || preg_match('/^[0-9]{1,18}$/', $emailId) !== 1) {
        respond(['error' => 'ID email tidak valid.'], 422);
    }

    try {
        $response = callFossBillingClient('email/get', ['id' => (int) $emailId]);
        $email = $response['result'] ?? null;
        if (!is_array($email)) {
            throw new RuntimeException('FossBilling returned an invalid email.');
        }
        $text = static fn ($value, int $max = 500): string => is_scalar($value) ? substr((string) $value, 0, $max) : '';

        respond(['email' => [
            'id' => $text($email['id'] ?? $emailId, 20),
            'subject' => $text($email['subject'] ?? ''),
            'sender' => $text($email['sender'] ?? ''),
            'recipients' => $text($email['recipients'] ?? ''),
            'content_html' => is_string($email['content_html'] ?? null) ? substr($email['content_html'], 0, 500000) : '',
            'content_text' => is_string($email['content_text'] ?? null) ? substr($email['content_text'], 0, 100000) : '',
            'has_attachment' => !empty($email['has_attachment']),
            'created_at' => $text($email['created_at'] ?? '', 40),
            'updated_at' => $text($email['updated_at'] ?? '', 40),
        ]]);
    } catch (DomainException $error) {
        if ($error->getCode() === 401) {
            $_SESSION = [];
        }
        respond(['error' => $error->getMessage()], $error->getCode() ?: 422);
    } catch (Throwable $error) {
        error_log('FossBilling email detail error: ' . $error->getMessage());
        respond(['error' => 'Isi email tidak dapat dimuat. Coba lagi nanti.'], 502);
    }
}

// Login/daftar Google langsung dari web (tanpa extension FOSSBilling).
// google-start menyimpan state di session PHP lalu redirect ke consent Google;
// google-callback menukar code, memverifikasi email lewat userinfo endpoint,
// lalu login existing client atau membuat client baru via admin API.
if ($action === 'google-start' && $_SERVER['REQUEST_METHOD'] === 'GET') {
    $config = googleOAuthConfig();
    $redirectUri = googleOAuthRedirectUri();
    if ($config === null || $redirectUri === '') {
        respond(['error' => 'Login dengan Google belum dikonfigurasi.'], 503);
    }

    $state = bin2hex(random_bytes(16));
    $_SESSION['google_oauth_state'] = $state;

    $query = http_build_query([
        'client_id' => $config['client_id'],
        'redirect_uri' => $redirectUri,
        'response_type' => 'code',
        'scope' => 'openid email profile',
        'state' => $state,
        'prompt' => 'select_account',
    ]);
    header('Location: https://accounts.google.com/o/oauth2/v2/auth?' . $query, true, 302);
    exit;
}

if ($action === 'google-callback' && $_SERVER['REQUEST_METHOD'] === 'GET') {
    $config = googleOAuthConfig();
    if ($config === null) {
        googleOAuthFail('OAuth client belum dikonfigurasi');
    }

    $state = $_GET['state'] ?? null;
    $expectedState = $_SESSION['google_oauth_state'] ?? null;
    unset($_SESSION['google_oauth_state']);
    if (!is_string($state) || !is_string($expectedState) || $state === '' || !hash_equals($expectedState, $state)) {
        googleOAuthFail('state OAuth tidak cocok');
    }

    if (isset($_GET['error'])) {
        googleOAuthFail('user membatalkan consent Google');
    }

    $code = $_GET['code'] ?? null;
    if (!is_string($code) || $code === '' || strlen($code) > 4096) {
        googleOAuthFail('authorization code tidak valid');
    }

    try {
        $token = googleOAuthHttp('POST', 'https://oauth2.googleapis.com/token', [
            'form' => [
                'code' => $code,
                'client_id' => $config['client_id'],
                'client_secret' => $config['client_secret'],
                'redirect_uri' => googleOAuthRedirectUri(),
                'grant_type' => 'authorization_code',
            ],
        ]);
        $accessToken = $token['json']['access_token'] ?? null;
        if ($token['status'] !== 200 || !is_string($accessToken) || $accessToken === '') {
            $googleError = is_array($token['json']) ? ($token['json']['error'] ?? 'unknown') : 'invalid response';
            googleOAuthFail('penukaran token Google gagal (HTTP ' . $token['status'] . ', ' . $googleError . ')');
        }

        $userinfo = googleOAuthHttp('GET', 'https://openidconnect.googleapis.com/v1/userinfo', ['bearer' => $accessToken]);
        $profile = $userinfo['json'] ?? null;
        $email = is_array($profile) ? ($profile['email'] ?? null) : null;
        if ($userinfo['status'] !== 200 || !is_string($email) || !filter_var($email, FILTER_VALIDATE_EMAIL)
            || ($profile['email_verified'] ?? false) !== true) {
            googleOAuthFail('identitas Google tidak terverifikasi');
        }
        $email = strtolower(trim($email));

        // Cari client existing by email (email Google sudah terverifikasi).
        $existing = callFossBillingAdmin('client/get', ['email' => $email]);
        $clientId = (int) ($existing['result']['id'] ?? 0);

        if ($clientId <= 0) {
            $givenName = is_string($profile['given_name'] ?? null) ? trim($profile['given_name']) : '';
            $familyName = is_string($profile['family_name'] ?? null) ? trim($profile['family_name']) : '';
            if ($givenName === '' && $familyName === '') {
                $fullName = is_string($profile['name'] ?? null) ? trim($profile['name']) : '';
                $parts = $fullName === '' ? [] : preg_split('/\s+/', $fullName, 2);
                $givenName = $parts[0] ?? '';
                $familyName = $parts[1] ?? '';
            }
            if ($givenName === '') {
                $givenName = strstr($email, '@', true) ?: 'Pelanggan';
            }

            // Password acak: akun ini hanya dipakai via Google; user bisa
            // reset password lewat email bila ingin login dengan password.
            // Komposisi dijamin punya huruf besar/kecil/angka (validator
            // isPasswordStrong FossBilling menolak hex lowercase saja).
            $alphabet = 'abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789';
            $randomPassword = 'Aa1' . bin2hex(random_bytes(12));
            for ($i = 0; $i < 16; $i++) {
                $randomPassword .= $alphabet[random_int(0, strlen($alphabet) - 1)];
            }
            $create = callFossBillingAdmin('client/create', [
                'email' => $email,
                'first_name' => mb_substr($givenName, 0, 100),
                'last_name' => mb_substr($familyName, 0, 100),
                'password' => $randomPassword,
                'send_welcome_email' => false,
                'currency' => 'IDR',
            ]);
            $clientId = (int) ($create['result'] ?? 0);

            if ($clientId <= 0) {
                error_log('FossBilling Google OAuth client/create gagal: ' . json_encode($create));
                // Kemungkinan race: email baru saja didaftarkan — coba lookup ulang.
                $retry = callFossBillingAdmin('client/get', ['email' => $email]);
                $clientId = (int) ($retry['result']['id'] ?? 0);
            }
            if ($clientId <= 0) {
                googleOAuthFail('pembuatan akun FossBilling gagal');
            }
        }

        establishFossBillingClientSession($clientId);
    } catch (Throwable $error) {
        googleOAuthFail($error->getMessage());
    }

    $appUrl = appPublicUrl();
    header('Location: ' . ($appUrl !== null ? $appUrl : '') . '/dashboard', true, 302);
    exit;
}

// Bridge dari extension Googleauth FOSSBilling: setelah login Google sukses di
// domain FOSSBilling, browser diarahkan ke sini membawa ticket sekali-pakai.
// Ticket ditukar (via admin API) menjadi client id yang disimpan sebagai
// "pending" — login sesungguhnya baru terjadi setelah POST
// google-bridge-confirm dengan CSRF token, supaya tidak ada login-CSRF.
if ($action === 'google-bridge' && $_SERVER['REQUEST_METHOD'] === 'GET') {
    $ticket = (string) ($_GET['ticket'] ?? '');
    if (preg_match('/^[a-f0-9]{64}$/', $ticket) !== 1) {
        respond(['error' => 'Tautan login Google tidak valid. Silakan coba lagi.'], 400);
    }

    try {
        $claim = callFossBillingAdmin('googleauth/bridge_claim', ['ticket' => $ticket]);
    } catch (Throwable $error) {
        error_log('FossBilling google-bridge claim error: ' . $error->getMessage());
        respond(['error' => 'Login Google gagal. Silakan coba lagi.'], 502);
    }

    $clientId = (int) ($claim['result']['client_id'] ?? 0);
    if ($clientId <= 0) {
        respond(['error' => 'Tautan login Google sudah kedaluwarsa atau sudah dipakai. Silakan coba lagi.'], 410);
    }

    $_SESSION['google_bridge_client_id'] = $clientId;

    // Kembali ke halaman login SPA agar konfirmasi pending ditawarkan.
    // APP_PUBLIC_URL dipakai bila frontend dan API beda origin (dev: vite :5173).
    $appUrl = appPublicUrl();
    header('Location: ' . ($appUrl !== null ? $appUrl : '') . '/login', true, 302);
    exit;
}

if (!in_array($action, ['login', 'create', 'logout', 'profile-update', 'password-change', 'ticket-create', 'ticket-reply', 'ticket-close', 'storage-url', 'notification-state', 'cart-add', 'cart-remove', 'checkout', 'checkout-balance', 'pay-invoice', 'wallet-topup', 'pay-invoice-balance', 'payment-cancel', 'email-resend', 'email-delete', 'google-bridge-confirm', 'storage-upgrade', 'storage-downgrade', 'storage-change-cancel', 'renew-pay'], true)
    || $_SERVER['REQUEST_METHOD'] !== 'POST') {
    respond(['error' => 'Permintaan tidak valid.'], 405);
}

if (!csrfIsValid()) {
    respond(['error' => 'Sesi kedaluwarsa. Muat ulang halaman lalu coba lagi.'], 403);
}

if (in_array($action, ['logout', 'profile-update', 'password-change', 'ticket-create', 'ticket-reply', 'ticket-close', 'storage-url', 'notification-state', 'cart-add', 'cart-remove', 'checkout', 'checkout-balance', 'pay-invoice', 'wallet-topup', 'pay-invoice-balance', 'payment-cancel', 'email-resend', 'email-delete', 'storage-upgrade', 'storage-downgrade', 'storage-change-cancel', 'renew-pay'], true)
    && empty($_SESSION['fossbilling_authenticated'])) {
    respond(['error' => 'Sesi akun tidak valid. Silakan masuk kembali.'], 401);
}

if ($action === 'notification-state') {
    $clientId = $_SESSION['fossbilling_client']['id'] ?? null;
    if (!(is_int($clientId) || is_string($clientId)) || preg_match('/^[0-9]{1,18}$/', (string) $clientId) !== 1) {
        respond(['error' => 'Sesi akun tidak valid. Silakan masuk kembali.'], 401);
    }
    $clientId = (int) $clientId;
    session_write_close();

    $body = json_decode((string) file_get_contents('php://input', false, null, 0, 65537), true);
    if (!is_array($body)) {
        respond(['error' => 'Permintaan tidak valid.'], 422);
    }

    $directory = $storageDirectory . '/notifications';
    if (!is_dir($directory) && !mkdir($directory, 0700, true) && !is_dir($directory)) {
        respond(['error' => 'Status notifikasi tidak dapat disimpan.'], 500);
    }
    $handle = fopen(notificationStatePath($storageDirectory, $clientId), 'c+');
    if ($handle === false || !flock($handle, LOCK_EX)) {
        respond(['error' => 'Status notifikasi tidak dapat disimpan.'], 500);
    }

    $state = json_decode(stream_get_contents($handle) ?: '{}', true);
    $read = is_array($state) && is_array($state['read'] ?? null) ? $state['read'] : [];
    $cleared = is_array($state) ? (int) ($state['cleared'] ?? 0) : 0;

    // Values only move forward, so a stale device cannot un-read or restore notifications.
    if (is_array($body['read'] ?? null)) {
        foreach ($body['read'] as $ticketId => $id) {
            if (preg_match('/^[0-9]{1,18}$/', (string) $ticketId) === 1 && is_int($id) && $id > 0) {
                $read[(string) $ticketId] = max((int) ($read[(string) $ticketId] ?? 0), $id);
            }
        }
        $read = array_slice($read, -200, null, true);
    }
    if (is_int($body['cleared'] ?? null)) {
        $cleared = max($cleared, $body['cleared']);
    }

    ftruncate($handle, 0);
    rewind($handle);
    fwrite($handle, json_encode(['read' => (object) $read, 'cleared' => $cleared]));
    fflush($handle);
    flock($handle, LOCK_UN);
    fclose($handle);

    respond(['read' => (object) $read, 'cleared' => $cleared]);
}

if ($action === 'logout') {
    $_SESSION = [];
    if (ini_get('session.use_cookies')) {
        setcookie(session_name(), '', [
            'expires' => time() - 42000,
            'path' => '/',
            'secure' => $secure,
            'httponly' => true,
            'samesite' => 'Strict',
        ]);
    }
    session_destroy();
    respond(['result' => true, 'error' => null]);
}

try {
    if ($action === 'ticket-create') {
        $rawBody = file_get_contents('php://input');
        if ($rawBody === false || strlen($rawBody) > 65536) {
            respond(['error' => 'Permintaan terlalu besar.'], 413);
        }
        $input = json_decode($rawBody ?: '', true, 16, JSON_THROW_ON_ERROR);
        if (!is_array($input) || array_diff(array_keys($input), ['support_helpdesk_id', 'subject', 'content', 'rel_type', 'rel_id']) !== []) {
            respond(['error' => 'Format data tidak valid.'], 400);
        }
        $helpdeskId = $input['support_helpdesk_id'] ?? null;
        $subject = $input['subject'] ?? null;
        $content = $input['content'] ?? null;
        $relType = $input['rel_type'] ?? null;
        $relId = $input['rel_id'] ?? null;
        if (!is_string($helpdeskId) || preg_match('/^[0-9]{1,18}$/', $helpdeskId) !== 1) {
            respond(['error' => 'Helpdesk tidak valid.'], 422);
        }
        if (!is_string($subject) || trim($subject) === '' || strlen($subject) > 255) {
            respond(['error' => 'Subjek wajib diisi (maksimal 255 karakter).'], 422);
        }
        if (!is_string($content) || trim($content) === '' || strlen($content) > 50000) {
            respond(['error' => 'Pesan wajib diisi.'], 422);
        }
        if (($relType === null) !== ($relId === null)
            || ($relType !== null && $relType !== 'order')
            || ($relId !== null && (!is_string($relId) && !is_int($relId) || preg_match('/^[0-9]{1,18}$/', (string) $relId) !== 1))) {
            respond(['error' => 'Relasi tiket tidak valid.'], 422);
        }

        $ticketPayload = [
            'support_helpdesk_id' => (int) $helpdeskId,
            'subject' => trim($subject),
            'content' => $content,
        ];
        if ($relType !== null) {
            // FossBilling memverifikasi rel_id order milik client sesi ini.
            $ticketPayload['rel_type'] = $relType;
            $ticketPayload['rel_id'] = (int) $relId;
        }
        $response = callFossBillingClient('support/ticket_create', $ticketPayload);
        $ticketId = $response['result'] ?? null;
        if (!is_int($ticketId) && !(is_string($ticketId) && ctype_digit($ticketId))) {
            throw new RuntimeException('FossBilling returned an unexpected ticket response.');
        }
        respond(['result' => (int) $ticketId, 'error' => null]);
    }

    if ($action === 'cart-add') {
        $rawBody = file_get_contents('php://input');
        $input = json_decode($rawBody === false ? '' : substr($rawBody, 0, 1024), true, 16, JSON_THROW_ON_ERROR);
        $productId = is_array($input) ? ($input['product_id'] ?? null) : null;
        $period = is_array($input) ? ($input['period'] ?? null) : null;
        $replace = is_array($input) ? ($input['replace'] ?? false) : false;
        if (!is_array($input) || array_diff(array_keys($input), ['product_id', 'period', 'replace']) !== []
            || !is_string($productId) || preg_match('/^[0-9]{1,18}$/', $productId) !== 1
            || !is_string($period) || !in_array($period, ['1M', '1Y', '30D'], true)
            || !is_bool($replace)) {
            respond(['error' => 'Produk atau periode tidak valid.'], 422);
        }

        // Produk yang sama dengan periode berbeda saling menggantikan, bukan menumpuk.
        $current = cartResponse(callFossBillingClient('cart/get', [], 'guest'));

        // Satu kategori storage (source_slug sama) hanya boleh punya satu order
        // aktif: paket berbeda harus lewat ubah paket, bukan order baru.
        $storageConflict = storagePurchaseConflict(currentFossClientId(), $productId, $current['items']);
        if ($storageConflict !== null) {
            respond([
                'error' => storagePurchaseConflictMessage($storageConflict),
                'storage_change' => $storageConflict,
            ], 409);
        }

        $conflicts = [];
        foreach ($current['items'] as $item) {
            if ($item['product_id'] === $productId && $item['period'] !== $period) {
                $conflicts[] = $item;
            }
        }
        if ($conflicts !== [] && !$replace) {
            respond([
                'error' => 'Produk ini sudah ada di keranjang dengan durasi berbeda.',
                'conflict' => [
                    'product_id' => $productId,
                    'title' => $conflicts[0]['title'],
                    'existing_period' => $conflicts[0]['period'],
                    'new_period' => $period,
                    'count' => count($conflicts),
                ],
            ], 409);
        }
        foreach ($conflicts as $item) {
            callFossBillingClient('cart/remove_item', ['id' => (int) $item['id']], 'guest');
        }

        callFossBillingClient('cart/add_item', ['id' => (int) $productId, 'period' => $period, 'quantity' => 1, 'multiple' => true], 'guest');
        respond(['cart' => cartResponse(callFossBillingClient('cart/get', [], 'guest'))]);
    }

    if ($action === 'cart-remove') {
        $rawBody = file_get_contents('php://input');
        $input = json_decode($rawBody === false ? '' : substr($rawBody, 0, 1024), true, 16, JSON_THROW_ON_ERROR);
        $itemId = is_array($input) ? ($input['id'] ?? null) : null;
        if (!is_array($input) || array_diff(array_keys($input), ['id']) !== []
            || !is_string($itemId) || preg_match('/^[0-9]{1,18}$/', $itemId) !== 1) {
            respond(['error' => 'Item keranjang tidak valid.'], 422);
        }

        callFossBillingClient('cart/remove_item', ['id' => (int) $itemId], 'guest');
        respond(['cart' => cartResponse(callFossBillingClient('cart/get', [], 'guest'))]);
    }

    if ($action === 'payment-cancel') {
        $rawBody = file_get_contents('php://input');
        $input = json_decode($rawBody === false ? '' : substr($rawBody, 0, 2048), true, 16, JSON_THROW_ON_ERROR);
        $paymentId = is_array($input) ? ($input['payment_id'] ?? null) : null;
        $reason = is_array($input) ? ($input['reason'] ?? null) : null;
        if (is_string($paymentId)) {
            hydrateKomercePayment($paymentId);
        }
        if (!is_array($input) || array_diff(array_keys($input), ['payment_id', 'reason']) !== []
            || !is_string($paymentId) || preg_match('#^[A-Za-z0-9._/-]{1,100}$#', $paymentId) !== 1
            || empty($_SESSION['komerce_payments'][$paymentId])) {
            respond(['error' => 'Pembayaran tidak ditemukan.'], 404);
        }
        if (!is_string($reason) || trim($reason) === '' || mb_strlen($reason) > 200) {
            respond(['error' => 'Alasan pembatalan wajib diisi (maksimal 200 karakter).'], 422);
        }
        $stored = $_SESSION['komerce_payments'][$paymentId];
        $invoiceId = is_array($stored) ? ($stored['invoice_id'] ?? null) : null;
        $orderId = is_array($stored) ? ($stored['order_id'] ?? null) : null;
        session_write_close();

        $isGopay = str_starts_with($paymentId, GOPAY_PREFIX);
        $isQrisly = str_starts_with($paymentId, QRISLY_PREFIX);
        if ($isGopay) {
            $current = gopayRequest('GET', '/api/qr-status/' . rawurlencode(substr($paymentId, strlen(GOPAY_PREFIX))));
            $currentStatus = normalizeGopayStatus($current, $paymentId, null)['status'];
        } elseif ($isQrisly) {
            $current = komerceRequest('GET', '/api/v1/qrisly/payment-status/' . rawurlencode(substr($paymentId, strlen(QRISLY_PREFIX))))['data'] ?? null;
            $currentStatus = is_array($current) ? normalizeQrislyStatus($current, $paymentId, null)['status'] : '';
        } else {
            $current = komerceRequest('GET', '/api/v1/user/payment/status/' . rawurlencode($paymentId))['data'] ?? null;
            $currentStatus = is_array($current) ? strtoupper((string) ($current['status'] ?? '')) : '';
        }
        if ($currentStatus !== 'PENDING') {
            respond(['error' => 'Hanya pembayaran berstatus PENDING yang dapat dibatalkan.', 'status' => $currentStatus], 409);
        }

        // QRIS kedaluwarsa sendiri dan tidak punya API pembatalan.
        $cancelled = ($isQrisly || $isGopay)
            ? ['data' => ['payment_id' => $paymentId, 'status' => 'CANCELED']]
            : komerceRequest('POST', '/api/v1/user/payment/cancel', ['payment_id' => $paymentId, 'reason' => trim($reason)]);
        $invoiceCancelled = is_int($invoiceId) && cancelFossBillingInvoice($invoiceId, trim($reason));
        if (is_int($orderId)) {
            try {
                callFossBillingClient('order/delete', ['id' => $orderId]);
            } catch (Throwable) {
                // Pesanan yang sudah berjalan tidak bisa dihapus; invoice tetap dibatalkan.
            }
        }

        respond(['result' => $cancelled['data'] ?? true, 'invoice_cancelled' => $invoiceCancelled, 'error' => null]);
    }

    // --- Upgrade/downgrade paket storage ---
    // Body: {"order_id": "123", "target_product_id": "45"}

    // Tukar paket storage (upgrade MAUPUN downgrade): client membayar harga
    // PENUH paket tujuan untuk periode order yang sama. Setelah invoice lunas,
    // order ditukar ke produk baru dan expires_at = now + periode penuh paket
    // baru + bonus konversi nilai sisa periode lama (storageChangeExpiresAt).
    // Body: {"order_id": "123", "target_product_id": "45"}
    if ($action === 'storage-upgrade' || $action === 'storage-downgrade') {
        $rawBody = file_get_contents('php://input');
        if ($rawBody === false || strlen($rawBody) > 4096) {
            respond(['error' => 'Permintaan tidak valid.'], 413);
        }
        $input = json_decode($rawBody, true, 16, JSON_THROW_ON_ERROR);
        $orderId = is_array($input) ? ($input['order_id'] ?? null) : null;
        $targetProductId = is_array($input) ? ($input['target_product_id'] ?? null) : null;
        if ((!is_string($orderId) && !is_int($orderId)) || preg_match('/^[0-9]{1,18}$/', (string) $orderId) !== 1
            || (!is_string($targetProductId) && !is_int($targetProductId)) || preg_match('/^[0-9]{1,18}$/', (string) $targetProductId) !== 1) {
            respond(['error' => 'Parameter tidak valid.'], 422);
        }
        $orderId = (string) $orderId;
        $targetProductId = (string) $targetProductId;

        $clientId = currentFossClientId();
        if ($clientId <= 0) {
            respond(['error' => 'Sesi akun tidak valid. Silakan masuk kembali.'], 401);
        }

        // Muat changes SETELAH applyPaidStorageUpgrades — apply bisa menulis
        // store (upgrade lunas dibersihkan), jadi load sebelumnya akan stale.
        $orderRows = activeStorageOrderRows(applyPaidStorageUpgrades($clientId, clientOrderRows()));
        $changes = loadStorageChanges($clientId);
        $orderRows = applyStorageDowngradeOverrides($orderRows, $changes);
        $order = null;
        foreach ($orderRows as $candidate) {
            if ((string) ($candidate['id'] ?? '') === $orderId) {
                $order = $candidate;
                break;
            }
        }
        if (!is_array($order)) {
            respond(['error' => 'Order storage tidak ditemukan atau tidak aktif.'], 404);
        }
        $target = storageChangeTarget($order, $targetProductId);
        if (!is_array($target)) {
            respond(['error' => 'Paket tujuan tidak tersedia untuk order ini.'], 422);
        }
        $currentQuota = (int) ($order['_storage_info']['quota_bytes'] ?? 0);
        $isUpgrade = $target['quota_bytes'] > $currentQuota;
        if (($action === 'storage-upgrade') !== $isUpgrade) {
            respond(['error' => 'Arah perubahan paket tidak sesuai.', 'hint' => $isUpgrade ? 'upgrade' : 'downgrade'], 422);
        }
        $pendingUpgrades = is_array($changes['upgrades'] ?? null) ? $changes['upgrades'] : [];

        foreach ($pendingUpgrades as $entry) {
            if (is_array($entry) && (string) ($entry['order_id'] ?? '') === $orderId) {
                respond([
                    'error' => 'Masih ada tagihan perubahan paket yang belum dibayar untuk paket ini.',
                    'invoice_id' => isset($entry['invoice_id']) ? (int) $entry['invoice_id'] : null,
                ], 409);
            }
        }

        // Harga tagihan = harga PENUH paket tujuan untuk periode order ini.
        $orderPeriod = isset($order['period']) && is_string($order['period']) ? $order['period'] : null;
        $charge = storageTargetPrice($target, $orderPeriod);
        if ($charge === null) {
            respond(['error' => 'Harga paket tujuan tidak tersedia untuk periode order ini.'], 422);
        }
        $charge = (int) round($charge);

        $fromTitle = (string) ($order['title'] ?? '');
        $fromProductId = isset($order['product_id']) ? (string) $order['product_id'] : '';
        $directionLabel = $isUpgrade ? 'Upgrade' : 'Downgrade';

        // Harga nol → langsung terapkan swap (tanpa invoice).
        if ($charge <= 0) {
            $payload = storageOrderUpdatePayload($order, $target);
            $newExpiresAt = storageChangeExpiresAt($order, $target);
            if ($newExpiresAt !== null) {
                $payload['expires_at'] = $newExpiresAt;
            }
            $update = callFossBillingAdmin('order/update', $payload);
            if (!fossBillingAdminWriteOk($update)) {
                respond(['error' => 'Gagal mengubah paket. Coba lagi nanti.'], 502);
            }
            // Perubahan langsung juga membatalkan downgrade terjadwal (legacy).
            $changes['downgrades'] = array_values(array_filter(
                is_array($changes['downgrades'] ?? null) ? $changes['downgrades'] : [],
                static fn ($e) => !is_array($e) || (string) ($e['order_id'] ?? '') !== $orderId
            ));
            saveStorageChanges($clientId, $changes);
            respond(['result' => true, 'applied' => true, 'charge' => 0]);
        }

        $invoiceTitle = $directionLabel . ' storage: ' . $fromTitle . ' → ' . $target['title']
            . ' (' . $target['quota'] . ')';
        $prepare = callFossBillingAdmin('invoice/prepare', [
            'client_id' => $clientId,
            'text_1' => 'Perubahan paket storage: ' . $target['title'] . ' (' . $target['quota'] . ').',
            'items' => [[
                'title' => $invoiceTitle,
                'price' => $charge,
                'quantity' => 1,
                'taxed' => true,
            ]],
            'issue' => true,
        ]);
        $invoiceId = $prepare['result'] ?? null;
        if (!is_int($invoiceId) && !(is_string($invoiceId) && ctype_digit($invoiceId))) {
            error_log('Storage change invoice/prepare gagal: ' . json_encode($prepare));
            respond(['error' => 'Gagal membuat tagihan perubahan paket. Coba lagi nanti.'], 502);
        }
        $invoiceId = (int) $invoiceId;

        $pendingUpgrades[] = [
            'order_id' => $orderId,
            'invoice_id' => $invoiceId,
            'from_product_id' => $fromProductId,
            'to_product_id' => $targetProductId,
            'charge' => $charge,
            'created_at' => time(),
        ];
        $changes['upgrades'] = $pendingUpgrades;
        saveStorageChanges($clientId, $changes);

        respond([
            'result' => true,
            'invoice_id' => $invoiceId,
            'charge' => $charge,
            'target' => ['product_id' => $targetProductId, 'title' => $target['title'], 'quota' => $target['quota']],
        ]);
    }

    // Perpanjangan layanan: tagih N bulan × harga bulanan paket, perpanjang
    // expires_at setelah invoice lunas (applyPaidRenewals).
    // Body: {"order_id": "123", "months": 3}
    if ($action === 'renew-pay') {
        $rawBody = file_get_contents('php://input');
        if ($rawBody === false || strlen($rawBody) > 4096) {
            respond(['error' => 'Permintaan tidak valid.'], 413);
        }
        $input = json_decode($rawBody, true, 16, JSON_THROW_ON_ERROR);
        $orderId = is_array($input) ? ($input['order_id'] ?? null) : null;
        $months = is_array($input) ? ($input['months'] ?? null) : null;
        if ((!is_string($orderId) && !is_int($orderId)) || preg_match('/^[0-9]{1,18}$/', (string) $orderId) !== 1
            || !is_int($months) || !in_array($months, [1, 3, 6, 12], true)) {
            respond(['error' => 'Parameter tidak valid.'], 422);
        }
        $orderId = (string) $orderId;

        $clientId = currentFossClientId();
        if ($clientId <= 0) {
            respond(['error' => 'Sesi akun tidak valid. Silakan masuk kembali.'], 401);
        }

        // Muat changes SETELAH applyPaidRenewals — apply bisa membersihkan
        // pending yang sudah lunas.
        $orders = applyPaidRenewals($clientId, clientOrderRows());
        $changes = loadStorageChanges($clientId);
        $order = null;
        foreach ($orders as $candidate) {
            if (is_array($candidate) && (string) ($candidate['id'] ?? '') === $orderId) {
                $order = $candidate;
                break;
            }
        }
        $status = is_array($order) ? strtolower((string) ($order['status'] ?? '')) : '';
        if (!is_array($order) || !in_array($status, ['active', 'paid'], true)) {
            respond(['error' => 'Layanan tidak ditemukan atau tidak aktif.'], 404);
        }
        $monthly = renewalMonthlyPrice($order);
        if ($monthly === null || $monthly <= 0) {
            respond(['error' => 'Harga paket tidak tersedia untuk perpanjangan.'], 422);
        }
        if (fossBillingOrderTs($order['expires_at'] ?? null) === null) {
            respond(['error' => 'Layanan ini tidak memiliki masa aktif yang dapat diperpanjang.'], 422);
        }

        foreach ($changes['renewals'] as $entry) {
            if (is_array($entry) && (string) ($entry['order_id'] ?? '') === $orderId) {
                respond([
                    'error' => 'Masih ada tagihan perpanjangan yang belum dibayar untuk layanan ini.',
                    'invoice_id' => isset($entry['invoice_id']) ? (int) $entry['invoice_id'] : null,
                ], 409);
            }
        }

        $charge = (int) round($monthly * $months);
        if ($charge <= 0) {
            respond(['error' => 'Harga perpanjangan tidak valid.'], 422);
        }

        $prepare = callFossBillingAdmin('invoice/prepare', [
            'client_id' => $clientId,
            'text_1' => 'Perpanjangan ' . (string) ($order['title'] ?? 'layanan') . ' selama ' . $months . ' bulan.',
            'items' => [[
                'title' => 'Perpanjangan ' . (string) ($order['title'] ?? '') . ' — ' . $months . ' bulan',
                'price' => $charge,
                'quantity' => 1,
                'taxed' => true,
            ]],
            'issue' => true,
        ]);
        $invoiceId = $prepare['result'] ?? null;
        if (!is_int($invoiceId) && !(is_string($invoiceId) && ctype_digit($invoiceId))) {
            error_log('Renewal invoice/prepare gagal: ' . json_encode($prepare));
            respond(['error' => 'Gagal membuat tagihan perpanjangan. Coba lagi nanti.'], 502);
        }
        $invoiceId = (int) $invoiceId;

        $pending = is_array($changes['renewals'] ?? null) ? $changes['renewals'] : [];
        $pending[] = [
            'order_id' => $orderId,
            'invoice_id' => $invoiceId,
            'months' => $months,
            'charge' => $charge,
            'created_at' => time(),
        ];
        $changes['renewals'] = $pending;
        saveStorageChanges($clientId, $changes);

        respond([
            'result' => true,
            'invoice_id' => $invoiceId,
            'charge' => $charge,
            'months' => $months,
        ]);
    }

    if ($action === 'storage-change-cancel') {
        $rawBody = file_get_contents('php://input');
        if ($rawBody === false || strlen($rawBody) > 4096) {
            respond(['error' => 'Permintaan tidak valid.'], 413);
        }
        $input = json_decode($rawBody, true, 16, JSON_THROW_ON_ERROR);
        $orderId = is_array($input) ? ($input['order_id'] ?? null) : null;
        $kind = is_array($input) ? ($input['kind'] ?? null) : null;
        if ((!is_string($orderId) && !is_int($orderId)) || preg_match('/^[0-9]{1,18}$/', (string) $orderId) !== 1
            || !in_array($kind, ['upgrade', 'downgrade', 'renewal'], true)) {
            respond(['error' => 'Parameter tidak valid.'], 422);
        }
        $orderId = (string) $orderId;
        $kindKey = $kind === 'downgrade' ? 'downgrades' : ($kind === 'renewal' ? 'renewals' : 'upgrades');

        $clientId = currentFossClientId();
        $changes = loadStorageChanges($clientId);
        $entries = is_array($changes[$kindKey] ?? null) ? $changes[$kindKey] : [];
        $found = null;
        $kept = [];
        foreach ($entries as $entry) {
            if (is_array($entry) && (string) ($entry['order_id'] ?? '') === $orderId) {
                $found = $entry;
                continue;
            }
            $kept[] = $entry;
        }
        if (!is_array($found)) {
            respond(['error' => 'Perubahan paket tidak ditemukan.'], 404);
        }

        if ($kind === 'upgrade' || $kind === 'renewal') {
            $invoiceId = (int) ($found['invoice_id'] ?? 0);
            if ($invoiceId > 0) {
                cancelFossBillingInvoice($invoiceId, 'Tagihan dibatalkan oleh pelanggan');
            }
        } else {
            // Kembalikan product_id + harga order ke paket semula.
            $fromProductId = (string) ($found['from_product_id'] ?? '');
            $fromProduct = storageCatalog()[$fromProductId] ?? null;
            $period = $found['period'] ?? null;
            if (!is_string($period)) {
                foreach (clientOrderRows() as $row) {
                    if (is_array($row) && (string) ($row['id'] ?? '') === $orderId) {
                        $period = isset($row['period']) && is_string($row['period']) ? $row['period'] : null;
                        break;
                    }
                }
            }
            $payload = is_array($fromProduct)
                ? storageOrderUpdatePayload(['id' => $orderId, 'period' => $period], $fromProduct)
                : ['id' => (int) $orderId];
            if (!is_array($fromProduct) && $fromProductId !== '') {
                $payload['product_id'] = (int) $fromProductId;
            }
            callFossBillingAdmin('order/update', $payload);
        }

        $changes[$kindKey] = $kept;
        saveStorageChanges($clientId, $changes);
        respond(['result' => true]);
    }

    if ($action === 'checkout') {
        $rawBody = file_get_contents('php://input');
        $input = json_decode($rawBody === false ? '' : substr($rawBody, 0, 1024), true, 16, JSON_THROW_ON_ERROR);
        $method = is_array($input) ? ($input['method'] ?? null) : null;
        if (!is_array($input) || array_diff(array_keys($input), ['method']) !== []
            || !is_string($method) || preg_match('/^(va|qris|gopay):[A-Z_]{0,32}$/', $method) !== 1) {
            respond(['error' => 'Pilih metode pembayaran terlebih dahulu.'], 422);
        }
        [$methodType, $bankCode] = explode(':', $method, 2);
        $isQris = $methodType === 'qris';
        $isGopay = $methodType === 'gopay';
        if ((($isQris || $isGopay) && $bankCode !== '') || (!$isQris && !$isGopay && $bankCode === '')) {
            respond(['error' => 'Pilih metode pembayaran terlebih dahulu.'], 422);
        }

        if (!$isQris && !$isGopay) {
            $blockedBanks = ['BJB', 'SMBC', 'DBS'];
            if (in_array($bankCode, $blockedBanks, true)) {
                respond(['error' => 'Bank yang dipilih tidak tersedia.'], 422);
            }
            $available = komerceRequest('GET', '/api/v1/user/methods')['data'] ?? [];
            $validBank = false;
            foreach (is_array($available) ? $available : [] as $item) {
                if (is_array($item) && ($item['payment_type'] ?? null) === 'va' && ($item['bank_code'] ?? null) === $bankCode) {
                    $validBank = true;
                }
            }
            if (!$validBank) {
                respond(['error' => 'Bank yang dipilih tidak tersedia.'], 422);
            }
        }

        $cart = cartResponse(callFossBillingClient('cart/get', [], 'guest'));
        if ($cart['items'] === []) {
            respond(['error' => 'Keranjang kosong.'], 422);
        }

        // Jaga-jaga: item storage yang konflik dengan order aktif (atau sesama
        // item keranjang) tidak boleh sampai membuat order kedua.
        foreach ($cart['items'] as $item) {
            $itemProductId = isset($item['product_id']) ? (string) $item['product_id'] : '';
            if ($itemProductId === '') {
                continue;
            }
            $storageConflict = storagePurchaseConflict(currentFossClientId(), $itemProductId, $cart['items']);
            if ($storageConflict !== null) {
                respond([
                    'error' => storagePurchaseConflictMessage($storageConflict),
                    'storage_change' => $storageConflict,
                ], 409);
            }
        }

        $profile = callFossBillingClient('profile/get', [])['result'] ?? [];
        $phone = preg_replace('/[^0-9]/', '', (string) ($profile['phone'] ?? ''));
        $phoneCc = preg_replace('/[^0-9]/', '', (string) ($profile['phone_cc'] ?? ''));
        if ($phone !== '' && $phone[0] !== '0') {
            $phone = ($phoneCc === '62' || $phoneCc === '') ? '0' . $phone : '+' . $phoneCc . $phone;
        }
        if ($phone === '') {
            respond(['error' => 'Lengkapi nomor telepon di menu Profil sebelum checkout.'], 422);
        }

        $gateways = callFossBillingClient('invoice/gateways', [], 'guest')['result'] ?? [];
        $gatewayId = null;
        foreach (is_array($gateways) ? $gateways : [] as $gateway) {
            if (is_array($gateway) && ($gateway['code'] ?? null) === 'Komerce' && is_scalar($gateway['id'] ?? null)) {
                $gatewayId = (int) $gateway['id'];
            }
        }
        if ($gatewayId === null) {
            respond(['error' => 'Gateway pembayaran Komerce belum aktif.'], 503);
        }

        $order = callFossBillingClient('cart/checkout', ['gateway_id' => $gatewayId])['result'] ?? null;
        $hash = is_array($order) ? ($order['invoice_hash'] ?? null) : null;
        if (!is_string($hash) || preg_match('/^[a-z0-9]{1,64}$/i', $hash) !== 1) {
            throw new RuntimeException('FossBilling returned an unexpected checkout response.');
        }

        $invoice = callFossBillingClient('invoice/get', ['hash' => $hash])['result'] ?? null;
        if (!is_array($invoice) || !is_numeric($invoice['total'] ?? null) || !is_scalar($invoice['id'] ?? null)) {
            throw new RuntimeException('FossBilling returned an unexpected invoice.');
        }

        // FossBilling otomatis melunasi invoice dari saldo (use_credits) bila
        // saldo mencukupi — jangan buat pembayaran gateway untuk invoice yang
        // sudah lunas agar tidak terjadi bayar ganda.
        if (strtolower((string) ($invoice['status'] ?? '')) === 'paid') {
            respond([
                'result' => true,
                'paid_with_credits' => true,
                'invoice' => ['id' => (int) $invoice['id'], 'hash' => $hash, 'total' => (int) round((float) $invoice['total'])],
                'error' => null,
            ]);
        }

        $invoiceTotal = (int) round((float) $invoice['total']);
        $vaFee = 4440;
        $fee = $isGopay ? 0 : ($isQris ? qrisFee($invoiceTotal) : $vaFee);
        $amount = $invoiceTotal + $fee;
        if ($amount < 10000) {
            respond(['error' => 'Nominal pembayaran minimal Rp 10.000.'], 422);
        }

        if ($isGopay) {
            $orderRef = mb_substr(is_string($invoice['serie_nr'] ?? null) && $invoice['serie_nr'] !== '' ? $invoice['serie_nr'] : 'INV' . $invoice['id'], 0, 100);
            $generated = gopayRequest('POST', '/create-qris', ['amount' => $amount, 'unique_code' => 'true']);
            $qris = is_array($generated['data'] ?? null) ? $generated['data'] : null;
            if ($qris === null || !is_string($qris['qris_id'] ?? null) || preg_match('/^[A-Za-z0-9._-]{1,64}$/', $qris['qris_id']) !== 1
                || !is_string($qris['qris_code'] ?? null) || $qris['qris_code'] === '') {
                throw new RuntimeException('Gateway QRIS GoPay mengembalikan respons yang tidak dikenali.');
            }
            $paymentId = GOPAY_PREFIX . $qris['qris_id'];
            $paymentPayload = [
                'payment_id' => $paymentId,
                'payment_type' => 'gopay',
                'qris_string' => $qris['qris_code'],
                'amount' => (int) ($qris['total_amount'] ?? $amount),
                'original_amount' => (int) ($qris['amount'] ?? $amount),
                'unique_code' => $qris['unique_code'] ?? null,
                'trx_id' => $qris['trx_id'] ?? null,
                'expired_at' => $qris['expires_at'] ?? null,
                'status' => 'PENDING',
                'order_id' => $orderRef,
            ];
            storeKomercePayment($paymentId, [
                'invoice_id' => (int) $invoice['id'],
                'order_id' => is_scalar($order['order_id'] ?? null) ? (int) $order['order_id'] : null,
                'order_ref' => $orderRef,
                'gateway_id' => $gatewayId,
                'trx_id' => is_string($qris['trx_id'] ?? null) ? $qris['trx_id'] : null,
                'method' => $method,
                'created_at' => time(),
                'payment' => $paymentPayload,
            ]);

            respond([
                'payment' => $paymentPayload,
                'invoice' => ['id' => (int) $invoice['id'], 'hash' => $hash, 'total' => $invoiceTotal],
                'error' => null,
            ]);
        }

        if ($isQris) {
            $qrisId = (int) (getenv('KOMERCE_QRIS_ID') ?: 1438);
            $generated = komerceRequest('POST', '/api/v1/qrisly/generate-qris', [
                'qris_id' => $qrisId,
                'amount' => $amount,
                'output_type' => 'string',
                'unique_amount' => true,
            ]);
            $qris = $generated['data'] ?? null;
            if (!is_array($qris) || !is_numeric($qris['history_id'] ?? null) || !is_string($qris['qris_string'] ?? null) || $qris['qris_string'] === '') {
                throw new RuntimeException('Komerce returned an unexpected QRIS response.');
            }
            $paymentId = QRISLY_PREFIX . (int) $qris['history_id'];
            $orderRef = mb_substr(is_string($invoice['serie_nr'] ?? null) && $invoice['serie_nr'] !== '' ? $invoice['serie_nr'] : 'INV' . $invoice['id'], 0, 100);
            $paymentPayload = [
                'payment_id' => $paymentId,
                'payment_type' => 'qris',
                'qris_string' => $qris['qris_string'],
                'amount' => (int) ($qris['final_amount'] ?? $amount),
                'original_amount' => (int) ($qris['original_amount'] ?? $amount),
                'expired_at' => $qris['expiry_time'] ?? null,
                'status' => 'PENDING',
                'order_id' => $orderRef,
            ];
            storeKomercePayment($paymentId, [
                'invoice_id' => (int) $invoice['id'],
                'order_id' => is_scalar($order['order_id'] ?? null) ? (int) $order['order_id'] : null,
                'order_ref' => $orderRef,
                'gateway_id' => $gatewayId,
                'method' => $method,
                'created_at' => time(),
                'payment' => $paymentPayload,
            ]);

            respond([
                'payment' => $paymentPayload,
                'invoice' => ['id' => (int) $invoice['id'], 'hash' => $hash, 'total' => $invoiceTotal],
                'error' => null,
            ]);
        }

        $items = [];
        foreach ($cart['items'] as $item) {
            $items[] = ['name' => mb_substr((string) $item['title'], 0, 100), 'quantity' => max(1, (int) $item['quantity']), 'price' => (int) round((float) $item['price'])];
        }
        $items[] = ['name' => 'Biaya transaksi virtual account', 'quantity' => 1, 'price' => $vaFee];

        $buyer = is_array($invoice['buyer'] ?? null) ? $invoice['buyer'] : [];
        $name = trim((string) ($buyer['first_name'] ?? '') . ' ' . (string) ($buyer['last_name'] ?? ''));
        $payload = [
            'order_id' => mb_substr(is_string($invoice['serie_nr'] ?? null) && $invoice['serie_nr'] !== '' ? $invoice['serie_nr'] : 'INV' . $invoice['id'], 0, 100),
            'payment_type' => 'bank_transfer',
            'channel_code' => $bankCode,
            'amount' => $amount,
            'customer' => [
                'name' => $name !== '' ? $name : 'Pelanggan',
                'email' => (string) ($buyer['email'] ?? ($_SESSION['fossbilling_client']['email'] ?? '')),
                'phone' => $phone,
            ],
            'items' => $items,
            'expiry_duration' => 86400,
        ];

        $publicUrl = fossbillingPublicUrl();
        if ($publicUrl !== '' && preg_match('#^https://#', $publicUrl) === 1) {
            $payload['callback_url'] = $publicUrl . '/ipn.php?' . http_build_query(['gateway_id' => $gatewayId, 'invoice_id' => (int) $invoice['id']]);
            $payload['callback_api_key'] = hash_hmac('sha256', 'komerce-callback', trim((string) getenv('KOMERCE_API_KEY')));
        }

        $created = komerceRequest('POST', '/api/v1/user/payment/create', $payload);
        $payment = $created['data'] ?? null;
        $paymentId = is_array($payment) ? ($payment['payment_id'] ?? null) : null;
        if (!is_string($paymentId) || preg_match('#^[A-Za-z0-9._/-]{1,100}$#', $paymentId) !== 1) {
            throw new RuntimeException('Komerce returned an unexpected payment response.');
        }
        storeKomercePayment($paymentId, [
            'invoice_id' => (int) $invoice['id'],
            'order_id' => is_scalar($order['order_id'] ?? null) ? (int) $order['order_id'] : null,
            'order_ref' => mb_substr(is_string($invoice['serie_nr'] ?? null) && $invoice['serie_nr'] !== '' ? $invoice['serie_nr'] : 'INV' . $invoice['id'], 0, 100),
            'gateway_id' => $gatewayId,
            'method' => $method,
            'created_at' => time(),
            'payment' => is_array($payment) ? $payment : [],
        ]);

        respond(['payment' => $payment, 'invoice' => ['id' => (int) $invoice['id'], 'hash' => $hash, 'total' => (int) round((float) $invoice['total'])], 'error' => null]);
    }

    if ($action === 'checkout-balance') {
        $rawBody = file_get_contents('php://input');
        if ($rawBody === false || strlen($rawBody) > 2048) {
            respond(['error' => 'Permintaan terlalu besar.'], 413);
        }
        $input = json_decode($rawBody === false ? '' : $rawBody, true, 16, JSON_THROW_ON_ERROR);

        $password = is_array($input) ? ($input['password'] ?? null) : null;
        if (!is_string($password) || $password === '' || strlen($password) > 200) {
            respond(['error' => 'Masukkan password akun untuk konfirmasi.'], 422);
        }

        // Verifikasi password dulu — sebelum invoice/order apa pun dibuat.
        $email = (string) ($_SESSION['fossbilling_client']['email'] ?? '');
        if ($email === '') {
            respond(['error' => 'Sesi akun tidak valid. Silakan masuk kembali.'], 401);
        }
        try {
            callFossBilling(authBaseUrl(), 'login', ['email' => $email, 'password' => $password]);
        } catch (DomainException $error) {
            respond(['error' => 'Password salah. Periksa kembali password akun Anda.'], 401);
        }

        $cart = cartResponse(callFossBillingClient('cart/get', [], 'guest'));
        if ($cart['items'] === []) {
            respond(['error' => 'Keranjang masih kosong.'], 422);
        }

        foreach ($cart['items'] as $item) {
            $itemProductId = isset($item['product_id']) ? (string) $item['product_id'] : '';
            if ($itemProductId === '') {
                continue;
            }
            $storageConflict = storagePurchaseConflict(currentFossClientId(), $itemProductId, $cart['items']);
            if ($storageConflict !== null) {
                respond([
                    'error' => storagePurchaseConflictMessage($storageConflict),
                    'storage_change' => $storageConflict,
                ], 409);
            }
        }

        $balance = callFossBillingClient('client/balance_get_total', [])['result'] ?? null;
        if (!is_numeric($balance) || (float) $balance < (float) $cart['total']) {
            respond(['error' => 'Saldo tidak mencukupi untuk total pesanan ini.'], 422);
        }

        $order = callFossBillingClient('cart/checkout', [])['result'] ?? null;
        $hash = is_array($order) ? ($order['invoice_hash'] ?? null) : null;
        if (!is_string($hash) || preg_match('/^[a-z0-9]{1,64}$/i', $hash) !== 1) {
            throw new RuntimeException('FossBilling returned an unexpected checkout response.');
        }

        $invoice = callFossBillingClient('invoice/get', ['hash' => $hash])['result'] ?? null;
        if (!is_array($invoice) || !is_numeric($invoice['total'] ?? null) || !is_scalar($invoice['id'] ?? null)) {
            throw new RuntimeException('FossBilling returned an unexpected invoice.');
        }

        $invoiceId = (int) $invoice['id'];
        if (strtolower((string) ($invoice['status'] ?? '')) !== 'paid') {
            if (!payFossBillingInvoiceWithCredits($invoiceId)) {
                cancelFossBillingInvoice($invoiceId, 'Checkout dengan saldo gagal diproses.');
                respond(['error' => 'Pembayaran dengan saldo gagal diproses. Coba lagi atau gunakan metode lain.'], 502);
            }
            $invoice = callFossBillingClient('invoice/get', ['hash' => $hash])['result'] ?? $invoice;
        }

        if (strtolower((string) ($invoice['status'] ?? '')) !== 'paid') {
            cancelFossBillingInvoice($invoiceId, 'Checkout dengan saldo gagal diproses.');
            respond(['error' => 'Pembayaran dengan saldo gagal diproses. Coba lagi atau gunakan metode lain.'], 502);
        }

        respond([
            'result' => true,
            'invoice' => ['id' => (int) $invoice['id'], 'total' => (float) $invoice['total']],
            'order_id' => is_scalar($order['order_id'] ?? null) ? (int) $order['order_id'] : null,
            'error' => null,
        ]);
    }

    if ($action === 'pay-invoice') {
        $rawBody = file_get_contents('php://input');
        $input = json_decode($rawBody === false ? '' : substr($rawBody, 0, 2048), true, 16, JSON_THROW_ON_ERROR);

        $invoiceId = is_array($input) ? ($input['invoice_id'] ?? null) : null;
        $method = is_array($input) ? ($input['method'] ?? null) : null;

        if (!is_string($invoiceId) && !is_int($invoiceId)) {
            respond(['error' => 'ID tagihan tidak valid.'], 422);
        }
        $invoiceId = (string) $invoiceId;
        if (preg_match('/^[0-9]{1,18}$/', $invoiceId) !== 1) {
            respond(['error' => 'ID tagihan tidak valid.'], 422);
        }
        if (!is_string($method) || $method === '') {
            respond(['error' => 'Pilih metode pembayaran terlebih dahulu.'], 422);
        }
        parsePaymentMethod($method);

        $invoice = null;
        $listResponse = callFossBillingClient('invoice/get_list', ['per_page' => 100, 'status' => 'unpaid'])['result'] ?? null;
        $list = is_array($listResponse) ? ($listResponse['list'] ?? null) : null;
        if (is_array($list)) {
            foreach ($list as $item) {
                if (is_array($item) && is_scalar($item['id'] ?? null) && (string) $item['id'] === $invoiceId) {
                    $invoice = $item;
                    break;
                }
            }
        }
        if (!is_array($invoice) || !is_numeric($invoice['total'] ?? null) || !is_scalar($invoice['id'] ?? null)) {
            respond(['error' => 'Tagihan tidak ditemukan.'], 404);
        }
        if (strtolower((string) ($invoice['status'] ?? '')) !== 'unpaid') {
            respond(['error' => 'Tagihan ini tidak dapat dibayar (sudah lunas atau dibatalkan).'], 422);
        }

        $ownerId = $_SESSION['fossbilling_client']['id'] ?? null;
        $invoiceClientId = $invoice['client_id'] ?? null;
        // client_id mungkin tidak ada di list response; kalau ada, validasi kepemilikan.
        // Kalau tidak ada, invoice/get_list sudah membatasi ke sesi aktif.
        if ($invoiceClientId !== null) {
            if (!is_scalar($ownerId) || !is_scalar($invoiceClientId)
                || trim((string) $ownerId) === '' || trim((string) $invoiceClientId) === ''
                || !hash_equals((string) $ownerId, (string) $invoiceClientId)) {
                respond(['error' => 'Tagihan tidak ditemukan.'], 404);
            }
        }

        $resumed = resumeInvoiceGatewayPayment($invoice, $method);
        if ($resumed !== null) {
            respond($resumed);
        }

        respondInvoiceGatewayPayment($invoice, $method);
    }

    if ($action === 'pay-invoice-balance') {
        $rawBody = file_get_contents('php://input');
        if ($rawBody === false || strlen($rawBody) > 2048) {
            respond(['error' => 'Permintaan terlalu besar.'], 413);
        }
        $input = json_decode($rawBody === false ? '' : $rawBody, true, 16, JSON_THROW_ON_ERROR);

        $invoiceId = is_array($input) ? ($input['invoice_id'] ?? null) : null;

        if (!is_string($invoiceId) && !is_int($invoiceId)) {
            respond(['error' => 'ID tagihan tidak valid.'], 422);
        }
        $invoiceId = (string) $invoiceId;
        if (preg_match('/^[0-9]{1,18}$/', $invoiceId) !== 1) {
            respond(['error' => 'ID tagihan tidak valid.'], 422);
        }

        // Scope ke invoice unpaid milik sesi (sama seperti pay-invoice) — anti BOLA/IDOR.
        $invoice = null;
        $listResponse = callFossBillingClient('invoice/get_list', ['per_page' => 100, 'status' => 'unpaid'])['result'] ?? null;
        $list = is_array($listResponse) ? ($listResponse['list'] ?? null) : null;
        if (is_array($list)) {
            foreach ($list as $item) {
                if (is_array($item) && is_scalar($item['id'] ?? null) && (string) $item['id'] === $invoiceId) {
                    $invoice = $item;
                    break;
                }
            }
        }
        if (!is_array($invoice) || !is_numeric($invoice['total'] ?? null) || !is_scalar($invoice['id'] ?? null)) {
            respond(['error' => 'Tagihan tidak ditemukan.'], 404);
        }
        if (strtolower((string) ($invoice['status'] ?? '')) !== 'unpaid') {
            respond(['error' => 'Tagihan ini tidak dapat dibayar (sudah lunas atau dibatalkan).'], 422);
        }

        $ownerId = $_SESSION['fossbilling_client']['id'] ?? null;
        $invoiceClientId = $invoice['client_id'] ?? null;
        if ($invoiceClientId !== null) {
            if (!is_scalar($ownerId) || !is_scalar($invoiceClientId)
                || trim((string) $ownerId) === '' || trim((string) $invoiceClientId) === ''
                || !hash_equals((string) $ownerId, (string) $invoiceClientId)) {
                respond(['error' => 'Tagihan tidak ditemukan.'], 404);
            }
        }

        // Invoice deposit (top-up) tidak boleh dibayar dari saldo — itu akan
        // membakar saldo tanpa menambah saldo.
        $lines = is_array($invoice['lines'] ?? null) ? $invoice['lines'] : [];
        foreach ($lines as $line) {
            if (is_array($line) && ($line['type'] ?? null) === 'deposit') {
                respond(['error' => 'Tagihan penambahan saldo tidak dapat dibayar dengan saldo.'], 422);
            }
        }

        // Cek saldo cukup sebelum memotong.
        $balance = callFossBillingClient('client/balance_get_total', [])['result'] ?? null;
        $total = (float) $invoice['total'];
        if (!is_numeric($balance) || (float) $balance < $total) {
            respond(['error' => 'Saldo tidak mencukupi untuk tagihan ini.'], 422);
        }

        if (!payFossBillingInvoiceWithCredits((int) $invoice['id'])) {
            respond(['error' => 'Pembayaran dengan saldo gagal diproses. Coba lagi atau gunakan metode lain.'], 502);
        }

        respond(['result' => true, 'invoice' => ['id' => (int) $invoice['id'], 'total' => $total], 'error' => null]);
    }

    if ($action === 'wallet-topup') {
        $rawBody = file_get_contents('php://input');
        if ($rawBody === false || strlen($rawBody) > 2048) {
            respond(['error' => 'Permintaan terlalu besar.'], 413);
        }
        $input = json_decode($rawBody === false ? '' : $rawBody, true, 16, JSON_THROW_ON_ERROR);

        $amount = is_array($input) ? ($input['amount'] ?? null) : null;
        $method = is_array($input) ? ($input['method'] ?? null) : null;

        $amountValue = null;
        if (is_int($amount)) {
            $amountValue = $amount;
        } elseif (is_string($amount) && preg_match('/^[0-9]{1,12}$/', $amount) === 1) {
            $amountValue = (int) $amount;
        }
        if ($amountValue === null || $amountValue < 10000 || $amountValue > 100000000) {
            respond(['error' => 'Nominal penambahan saldo harus antara Rp 10.000 dan Rp 100.000.000.'], 422);
        }
        if (!is_string($method) || $method === '') {
            respond(['error' => 'Pilih metode pembayaran terlebih dahulu.'], 422);
        }
        parsePaymentMethod($method);

        // Cegah invoice deposit menumpuk: satu top-up pending per akun.
        $listResponse = callFossBillingClient('invoice/get_list', ['per_page' => 100, 'status' => 'unpaid'])['result'] ?? null;
        $list = is_array($listResponse) ? ($listResponse['list'] ?? null) : null;
        if (is_array($list)) {
            foreach ($list as $item) {
                $lines = is_array($item) && is_array($item['lines'] ?? null) ? $item['lines'] : [];
                foreach ($lines as $line) {
                    if (is_array($line) && ($line['type'] ?? null) === 'deposit') {
                        respond(['error' => 'Masih ada penambahan saldo yang belum dibayar. Selesaikan atau batalkan pembayaran tersebut terlebih dahulu.'], 409);
                    }
                }
            }
        }

        // Buat invoice deposit "Add Funds" di FossBilling; saldo dikredit otomatis
        // oleh adapter gateway saat invoice lunas (markAsPaid -> addFunds).
        $hash = callFossBillingClient('invoice/funds_invoice', ['amount' => $amountValue])['result'] ?? null;
        if (!is_string($hash) || preg_match('/^[A-Za-z0-9]{8,128}$/', $hash) !== 1) {
            throw new RuntimeException('FossBilling returned an unexpected funds invoice.');
        }

        $invoice = callFossBillingClient('invoice/get', ['hash' => $hash])['result'] ?? null;
        if (!is_array($invoice)
            || !is_numeric($invoice['total'] ?? null)
            || !is_scalar($invoice['id'] ?? null)
            || strtolower((string) ($invoice['status'] ?? '')) !== 'unpaid') {
            throw new RuntimeException('FossBilling returned an invalid funds invoice.');
        }

        // BOLA/IDOR: pastikan invoice benar milik sesi yang sedang login.
        $ownerId = $_SESSION['fossbilling_client']['id'] ?? null;
        $invoiceClientId = $invoice['client_id'] ?? null;
        if (!is_scalar($ownerId) || !is_scalar($invoiceClientId)
            || trim((string) $ownerId) === '' || trim((string) $invoiceClientId) === ''
            || !hash_equals((string) $ownerId, (string) $invoiceClientId)) {
            respond(['error' => 'Tagihan tidak ditemukan.'], 404);
        }

        // Hanya invoice deposit murni dan hanya untuk IDR (Komerce).
        $lines = is_array($invoice['lines'] ?? null) ? $invoice['lines'] : [];
        $depositOnly = $lines !== [];
        foreach ($lines as $line) {
            if (!is_array($line) || ($line['type'] ?? null) !== 'deposit') {
                $depositOnly = false;
                break;
            }
        }
        if (!$depositOnly || strtoupper((string) ($invoice['currency'] ?? '')) !== 'IDR') {
            respond(['error' => 'Tagihan tidak valid untuk penambahan saldo.'], 422);
        }

        respondInvoiceGatewayPayment($invoice, $method, ['wallet_topup' => true]);
    }

    if ($action === 'storage-url') {
        $config = filebrowserConfig();
        $base = rtrim((string) ($config['url'] ?? ''), '/');
        if ($base === '' || preg_match('#^https?://#', $base) !== 1) {
            respond(['error' => 'Storage Area tidak tersedia saat ini.'], 503);
        }
        $username = (string) ($_SESSION['fossbilling_client']['email'] ?? '');
        if (!filter_var($username, FILTER_VALIDATE_EMAIL)) {
            respond(['error' => 'Sesi akun tidak valid. Silakan masuk kembali.'], 401);
        }
        try {
            $jwt = filebrowserMintJwt($username);
        } catch (DomainException $error) {
            respond(['error' => $error->getMessage()], $error->getCode() ?: 503);
        }
        respond(['result' => true, 'url' => $base . '/?jwt=' . rawurlencode($jwt), 'error' => null]);
    }

    if ($action === 'ticket-close') {
        $rawBody = file_get_contents('php://input');
        $input = json_decode($rawBody === false ? '' : substr($rawBody, 0, 1024), true, 16, JSON_THROW_ON_ERROR);
        $ticketId = is_array($input) ? ($input['id'] ?? null) : null;
        if (!is_array($input) || array_diff(array_keys($input), ['id']) !== []
            || !is_string($ticketId) || preg_match('/^[0-9]{1,18}$/', $ticketId) !== 1) {
            respond(['error' => 'ID tiket tidak valid.'], 422);
        }

        callFossBillingClient('support/ticket_close', ['id' => (int) $ticketId]);
        respond(['result' => true, 'error' => null]);
    }

    if ($action === 'email-resend' || $action === 'email-delete') {
        $rawBody = file_get_contents('php://input');
        $input = json_decode($rawBody === false ? '' : substr($rawBody, 0, 1024), true, 16, JSON_THROW_ON_ERROR);
        $emailId = is_array($input) ? ($input['id'] ?? null) : null;
        if (!is_array($input) || array_diff(array_keys($input), ['id']) !== []
            || !is_string($emailId) || preg_match('/^[0-9]{1,18}$/', $emailId) !== 1) {
            respond(['error' => 'ID email tidak valid.'], 422);
        }

        $endpoint = $action === 'email-resend' ? 'email/resend' : 'email/delete';
        callFossBillingClient($endpoint, ['id' => (int) $emailId]);
        respond(['result' => true, 'error' => null]);
    }

    if ($action === 'ticket-reply') {
        $rawBody = file_get_contents('php://input');
        if ($rawBody === false || strlen($rawBody) > 65536) {
            respond(['error' => 'Permintaan terlalu besar.'], 413);
        }
        $input = json_decode($rawBody ?: '', true, 16, JSON_THROW_ON_ERROR);
        if (!is_array($input) || array_diff(array_keys($input), ['id', 'content']) !== []) {
            respond(['error' => 'Format data tidak valid.'], 400);
        }
        $ticketId = $input['id'] ?? null;
        $content = $input['content'] ?? null;
        if (!is_string($ticketId) || preg_match('/^[0-9]{1,18}$/', $ticketId) !== 1) {
            respond(['error' => 'ID tiket tidak valid.'], 422);
        }
        if (!is_string($content) || trim($content) === '' || strlen($content) > 50000) {
            respond(['error' => 'Pesan wajib diisi.'], 422);
        }

        callFossBillingClient('support/ticket_reply', ['id' => (int) $ticketId, 'content' => $content]);
        respond(['result' => true, 'error' => null]);
    }

    if ($action === 'password-change') {
        $rawBody = file_get_contents('php://input');
        if ($rawBody === false || strlen($rawBody) > 8192) {
            respond(['error' => 'Permintaan terlalu besar.'], 413);
        }
        $input = json_decode($rawBody ?: '', true, 16, JSON_THROW_ON_ERROR);
        if (!is_array($input)) {
            respond(['error' => 'Format data tidak valid.'], 400);
        }

        $allowedFields = ['current_password', 'new_password', 'confirm_password'];
        if (array_diff(array_keys($input), $allowedFields) !== []) {
            respond(['error' => 'Permintaan berisi field yang tidak didukung.'], 422);
        }
        $currentPassword = $input['current_password'] ?? null;
        $newPassword = $input['new_password'] ?? null;
        $confirmPassword = $input['confirm_password'] ?? null;
        if (!is_string($currentPassword) || $currentPassword === '' || strlen($currentPassword) > 4096
            || !is_string($newPassword) || strlen($newPassword) > 4096
            || !is_string($confirmPassword) || strlen($confirmPassword) > 4096) {
            respond(['error' => 'Data password tidak valid.'], 422);
        }
        if (strlen($newPassword) < 8
            || preg_match('/[A-Z]/', $newPassword) !== 1
            || preg_match('/[a-z]/', $newPassword) !== 1
            || preg_match('/[^A-Za-z0-9]/', $newPassword) !== 1) {
            respond(['error' => 'Password baru harus minimal 8 karakter dan memiliki huruf uppercase, huruf lowercase, serta simbol.'], 422);
        }
        if (!hash_equals($newPassword, $confirmPassword)) {
            respond(['error' => 'Konfirmasi password baru belum sama.'], 422);
        }

        $result = callFossBillingClient('profile/change_password', [
            'current_password' => $currentPassword,
            'new_password' => $newPassword,
            'confirm_password' => $confirmPassword,
        ]);
        if (($result['result'] ?? null) !== true) {
            throw new RuntimeException('FossBilling returned an unexpected password update response.');
        }
        respond(['result' => true, 'error' => null]);
    }

    if ($action === 'profile-update') {
        $rawBody = file_get_contents('php://input');
        if ($rawBody === false || strlen($rawBody) > 16384) {
            respond(['error' => 'Permintaan terlalu besar.'], 413);
        }
        $input = json_decode($rawBody ?: '', true, 16, JSON_THROW_ON_ERROR);
        if (!is_array($input)) {
            respond(['error' => 'Format data tidak valid.'], 400);
        }

        $allowedFields = [
            'first_name', 'last_name', 'phone_cc', 'phone', 'company', 'company_vat',
            'company_number', 'address_1', 'address_2', 'city', 'state', 'postcode',
            'country', 'email', 'billing_email', 'birthday', 'gender', 'timezone',
        ];
        if (array_diff(array_keys($input), $allowedFields) !== []) {
            respond(['error' => 'Permintaan berisi field profil yang tidak didukung.'], 422);
        }
        $payload = validateProfileInput($input);

        $currentProfile = profileResponse();
        if (!profileBelongsToSession($currentProfile)) {
            respond(['error' => 'Profil tidak dimiliki oleh akun yang sedang masuk.'], 403);
        }
        callFossBillingClient('profile/update', $payload);
        $updatedProfile = profileResponse();
        if (!profileBelongsToSession($updatedProfile)) {
            respond(['error' => 'Profil hasil pembaruan tidak sesuai dengan akun yang sedang masuk.'], 403);
        }
        respond(['profile' => $updatedProfile]);
    }

    if ($action === 'google-bridge-confirm') {
        $clientId = (int) ($_SESSION['google_bridge_client_id'] ?? 0);
        unset($_SESSION['google_bridge_client_id']);
        if ($clientId <= 0) {
            respond(['error' => 'Sesi login Google sudah kedaluwarsa. Silakan login dengan Google lagi.'], 410);
        }

        // admin client/login menerbitkan session FossBilling untuk client tsb;
        // cookie-nya kita simpan di session PHP seperti login biasa.
        $login = callFossBillingAdminSession('client/login', ['id' => $clientId]);
        $client = $login['response']['result'] ?? null;
        $sessionCookie = $login['cookies']['fossbilling_session'] ?? null;
        if (!is_array($client) || !is_string($sessionCookie) || $sessionCookie === '') {
            error_log('FossBilling google-bridge-confirm: admin client/login gagal.');
            respond(['error' => 'Login Google gagal. Silakan coba lagi.'], 502);
        }

        $csrfToken = fossBillingSessionCsrfToken($sessionCookie);
        $cookies = ['fossbilling_session' => $sessionCookie];
        if (is_string($csrfToken) && $csrfToken !== '') {
            $cookies['fossbilling_csrf'] = $csrfToken;
        }

        session_regenerate_id(true);
        $_SESSION['fossbilling_authenticated'] = true;
        $_SESSION['fossbilling_client'] = [
            'id' => (int) ($client['id'] ?? $clientId),
            'name' => $client['name'] ?? '',
            'first_name' => '',
            'last_name' => '',
            'email' => $client['email'] ?? '',
        ];
        $_SESSION['fossbilling_cookies'] = $cookies;
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));

        // Perkaya data nama dari profil bila memungkinkan (best effort).
        try {
            $profile = profileResponse();
            if (profileBelongsToSession($profile)) {
                $_SESSION['fossbilling_client'] = [
                    'id' => (int) ($profile['id'] ?? $clientId),
                    'name' => trim(($profile['first_name'] ?? '') . ' ' . ($profile['last_name'] ?? '')) ?: ($client['name'] ?? ''),
                    'first_name' => $profile['first_name'] ?? '',
                    'last_name' => $profile['last_name'] ?? '',
                    'email' => $profile['email'] ?? ($client['email'] ?? ''),
                ];
            }
        } catch (Throwable $error) {
            error_log('FossBilling google-bridge-confirm profile enrich error: ' . $error->getMessage());
        }

        respond(['result' => true, 'error' => null]);
    }

    if ($action === 'login' && loginIsRateLimited($storageDirectory)) {
        header('Retry-After: 900');
        respond(['error' => 'Terlalu banyak percobaan masuk. Coba lagi dalam 15 menit.'], 429);
    }

    $rawBody = file_get_contents('php://input');
    if ($rawBody === false || strlen($rawBody) > 8192) {
        respond(['error' => 'Permintaan terlalu besar.'], 413);
    }

    $input = json_decode($rawBody ?: '', true, 16, JSON_THROW_ON_ERROR);
    if (!is_array($input)) {
        respond(['error' => 'Format data tidak valid.'], 400);
    }

    $email = $input['email'] ?? null;
    $password = $input['password'] ?? null;
    if (!is_string($email) || strlen($email) > 254 || !filter_var($email, FILTER_VALIDATE_EMAIL)
        || !is_string($password) || $password === '' || strlen($password) > 4096) {
        respond(['error' => 'Email atau kata sandi tidak valid.'], 422);
    }

    if ($action === 'login') {
        try {
            $login = callFossBilling(authBaseUrl(), 'login', ['email' => $email, 'password' => $password]);
        } catch (DomainException $error) {
            recordLoginFailure($storageDirectory);
            usleep(350000);
            respond(['error' => $error->getMessage()], $error->getCode());
        }

        $client = $login['response']['result'];
        if (!isset($login['cookies']['fossbilling_session'])) {
            throw new RuntimeException('FossBilling did not provide an authenticated session cookie.');
        }
        session_regenerate_id(true);
        $_SESSION['fossbilling_authenticated'] = true;
        $_SESSION['fossbilling_client'] = [
            'id' => $client['id'],
            'name' => $client['name'] ?? trim(($client['first_name'] ?? '') . ' ' . ($client['last_name'] ?? '')),
            'first_name' => $client['first_name'] ?? '',
            'last_name' => $client['last_name'] ?? '',
            'email' => $client['email'],
        ];
        $_SESSION['fossbilling_cookies'] = $login['cookies'];
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
        respond(['result' => true, 'error' => null]);
    }

    $firstName = $input['first_name'] ?? null;
    $lastName = $input['last_name'] ?? '';
    $passwordConfirm = $input['password_confirm'] ?? null;
    $phoneCc = $input['phone_cc'] ?? null;
    $phone = $input['phone'] ?? null;
    $currency = $input['currency'] ?? null;
    if (
        !is_string($firstName) || trim($firstName) === '' || strlen($firstName) > 100
        || !is_string($lastName) || strlen($lastName) > 100
        || strlen($password) < 8
        || !is_string($passwordConfirm) || !hash_equals($password, $passwordConfirm)
    ) {
        respond(['error' => 'Periksa kembali data pendaftaran.'], 422);
    }

    // guestCreateClient hanya meneruskan phone/phone_cc; currency di-set
    // terpisah lewat admin API setelah akun dibuat.
    $phoneCcDigits = null;
    if ($phoneCc !== null && $phoneCc !== '') {
        if (!is_string($phoneCc) || strlen($phoneCc) > 8) {
            respond(['error' => 'Kode negara telepon tidak valid.'], 422);
        }
        $phoneCcDigits = preg_replace('/\D/', '', $phoneCc);
        if ($phoneCcDigits === '' || (int) $phoneCcDigits > 999) {
            respond(['error' => 'Kode negara telepon tidak valid.'], 422);
        }
    }
    if ($phone !== null && $phone !== '') {
        $phoneDigits = is_string($phone) ? strlen((string) preg_replace('/\D/', '', $phone)) : 0;
        if (!is_string($phone) || strlen($phone) > 32
            || preg_match('/^[0-9() .-]+$/', $phone) !== 1
            || $phoneDigits < 5 || $phoneDigits > 12) {
            respond(['error' => 'Nomor telepon tidak valid. Gunakan format tanpa tanda +.'], 422);
        }
    }
    if ($currency !== null && $currency !== '') {
        if (!is_string($currency) || !in_array(strtoupper($currency), ['IDR', 'USD'], true)) {
            respond(['error' => 'Mata uang tidak didukung.'], 422);
        }
        $currency = strtoupper($currency);
    } else {
        $currency = null;
    }

    $createPayload = [
        'first_name' => trim($firstName),
        'last_name' => trim($lastName),
        'email' => $email,
        'password' => $password,
        'password_confirm' => $passwordConfirm,
    ];
    if ($phoneCcDigits !== null) {
        $createPayload['phone_cc'] = $phoneCcDigits;
    }
    if (is_string($phone) && trim($phone) !== '') {
        $createPayload['phone'] = trim($phone);
    }
    callFossBilling(authBaseUrl(), 'create', $createPayload);
    $login = callFossBilling(authBaseUrl(), 'login', ['email' => $email, 'password' => $password]);
    $client = $login['response']['result'];
    if (!isset($login['cookies']['fossbilling_session'])) {
        throw new RuntimeException('FossBilling did not provide an authenticated session cookie.');
    }
    session_regenerate_id(true);
    $_SESSION['fossbilling_authenticated'] = true;
    $_SESSION['fossbilling_client'] = [
        'id' => $client['id'],
        'name' => $client['name'] ?? trim(($client['first_name'] ?? '') . ' ' . ($client['last_name'] ?? '')),
        'first_name' => $client['first_name'] ?? '',
        'last_name' => $client['last_name'] ?? '',
        'email' => $client['email'],
    ];
    $_SESSION['fossbilling_cookies'] = $login['cookies'];
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));

    if ($currency !== null) {
        $adminUpdate = callFossBillingAdmin('client/update', [
            'id' => (int) $client['id'],
            'currency' => $currency,
        ]);
        if (($adminUpdate['result'] ?? null) !== true) {
            error_log('FossBilling currency update gagal untuk client ' . ($client['id'] ?? '?') . ': ' . json_encode($adminUpdate));
        }
    }

    respond(['result' => true, 'error' => null]);
} catch (DomainException $error) {
    respond(['error' => $error->getMessage()], $error->getCode() ?: 422);
} catch (JsonException $error) {
    respond(['error' => 'Format data tidak valid.'], 400);
} catch (Throwable $error) {
    error_log('FossBilling auth API error: ' . $error->getMessage());
    respond(['error' => 'Server akun tidak dapat dihubungi. Coba lagi beberapa saat lagi.'], 502);
}
