<?php
declare(strict_types=1);

// Receives client-created webhooks from the FOSSBilling "Filebrowserhook"
// module and queues them for deploy/filebrowser-provision.sh, which creates the
// matching filebrowser-quantum account on the host.
//
// Auth: X-Signature: sha256=<HMAC-SHA256(raw body, FILEBROWSER_PROVISION_SECRET)>

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');

function fbReject(int $status): never
{
    http_response_code($status);
    exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    header('Allow: POST');
    fbReject(405);
}

$secret = trim((string) getenv('FILEBROWSER_PROVISION_SECRET'));
if ($secret === '') {
    error_log('filebrowser-provision rejected: FILEBROWSER_PROVISION_SECRET is not configured.');
    fbReject(503);
}

$raw = file_get_contents('php://input', false, null, 0, 16385);
if ($raw === false || $raw === '' || strlen($raw) > 16384) {
    fbReject(413);
}

$signature = $_SERVER['HTTP_X_SIGNATURE'] ?? '';
if (!hash_equals('sha256=' . hash_hmac('sha256', $raw, $secret), $signature)) {
    fbReject(401);
}

$payload = json_decode($raw, true);
$clientId = $payload['client_id'] ?? null;
$email = $payload['email'] ?? null;
$passHash = $payload['pass_hash'] ?? null;

if (!is_int($clientId) || $clientId < 1
    || !is_string($email) || filter_var($email, FILTER_VALIDATE_EMAIL) === false
    || !is_string($passHash) || preg_match('/^\$2[aby]\$\d{2}\$[.\/A-Za-z0-9]{53}$/', $passHash) !== 1) {
    fbReject(400);
}

$firstName = is_string($payload['first_name'] ?? null) ? substr($payload['first_name'], 0, 100) : '';
$lastName = is_string($payload['last_name'] ?? null) ? substr($payload['last_name'], 0, 100) : '';

$directory = dirname(__DIR__, 2) . '/storage/filebrowser-provision';
if (!is_dir($directory) && !mkdir($directory, 0700, true) && !is_dir($directory)) {
    error_log('filebrowser-provision: cannot create queue directory.');
    fbReject(500);
}

$record = [
    'client_id' => $clientId,
    'email' => $email,
    'first_name' => $firstName,
    'last_name' => $lastName,
    'pass_hash' => $passHash,
    'received_at' => time(),
];

// Satu file per client → idempotent; request ulang hanya menimpa antrean.
$file = $directory . '/' . $clientId . '.json';
$tmp = $file . '.tmp.' . bin2hex(random_bytes(6));
if (file_put_contents($tmp, json_encode($record, JSON_THROW_ON_ERROR), LOCK_EX) === false
    || !rename($tmp, $file)) {
    @unlink($tmp);
    error_log('filebrowser-provision: cannot write queue file for client ' . $clientId);
    fbReject(500);
}

http_response_code(204);
