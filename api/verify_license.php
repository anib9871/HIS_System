<?php
// api/verify_license.php
// Periodic / on-demand license check from Hospital LAN Server to Railway Super Admin.
header('Content-Type: application/json; charset=utf-8');

require_once __DIR__ . '/../config/master_db.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['ok' => false, 'error' => 'Method not allowed.']);
    exit;
}

$raw = file_get_contents('php://input');
$input = json_decode($raw ?: '', true);
if (!is_array($input) || empty($input)) {
    $input = $_POST;
}

$hospitalCode = strtoupper(trim((string)($input['hospital_code'] ?? '')));
$authToken    = trim((string)($input['auth_token'] ?? ''));
$fingerprint  = trim((string)($input['machine_fingerprint'] ?? ''));

if ($hospitalCode === '' || $authToken === '') {
    http_response_code(400);
    echo json_encode(['ok' => false, 'authorized' => false, 'error' => 'hospital_code and auth_token required.']);
    exit;
}

try {
    his_ensure_lan_installations_table($master_pdo);

    $stmt = $master_pdo->prepare("
        SELECT li.*, o.org_name, o.status AS org_status
        FROM lan_installations li
        INNER JOIN master_organization o ON o.org_id = li.org_id
        WHERE li.hospital_code = ?
        LIMIT 1
    ");
    $stmt->execute([$hospitalCode]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$row || empty($row['auth_token']) || !hash_equals((string)$row['auth_token'], $authToken)) {
        http_response_code(403);
        echo json_encode(['ok' => false, 'authorized' => false, 'error' => 'Invalid installation token.']);
        exit;
    }

    if ($fingerprint !== '' && !empty($row['machine_fingerprint']) && !hash_equals((string)$row['machine_fingerprint'], $fingerprint)) {
        http_response_code(403);
        echo json_encode(['ok' => false, 'authorized' => false, 'error' => 'Server machine mismatch.']);
        exit;
    }

    $expired = !empty($row['expires_at']) && strtotime($row['expires_at'] . ' 23:59:59') < time();
    $authorized = ((int)$row['org_status'] === 1) && ((int)$row['is_authorized'] === 1) && !$expired;

    $upd = $master_pdo->prepare("UPDATE lan_installations SET last_verified_at = NOW() WHERE install_id = ?");
    $upd->execute([(int)$row['install_id']]);

    echo json_encode([
        'ok' => true,
        'authorized' => $authorized,
        'org_name' => $row['org_name'],
        'expires_at' => $row['expires_at'],
        'reason' => $authorized ? 'Active' : ($expired ? 'Expired' : 'Revoked or Inactive'),
        'checked_at' => date(DATE_ATOM),
    ]);
} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode(['ok' => false, 'error' => 'Server verification error.']);
}
