<?php
// api/authorize_install.php
// Called by Hospital LAN Setup Wizard / Installer to authorize installation online against Railway Super Admin.
header('Content-Type: application/json; charset=utf-8');

require_once __DIR__ . '/../config/master_db.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['ok' => false, 'error' => 'Method not allowed. Use POST.']);
    exit;
}

$raw = file_get_contents('php://input');
$input = json_decode($raw ?: '', true);
if (!is_array($input) || empty($input)) {
    $input = $_POST;
}

$hospitalCode = strtoupper(trim((string)($input['hospital_code'] ?? '')));
$licenseKey   = strtoupper(trim((string)($input['license_key'] ?? '')));
$fingerprint  = trim((string)($input['machine_fingerprint'] ?? ''));
$hostname     = substr(trim((string)($input['server_hostname'] ?? '')), 0, 150);
$lanIp        = substr(trim((string)($input['server_lan_ip'] ?? '')), 0, 64);

if ($hospitalCode === '' || $licenseKey === '' || $fingerprint === '') {
    http_response_code(400);
    echo json_encode([
        'ok' => false,
        'error' => 'hospital_code, license_key, and machine_fingerprint are required.'
    ]);
    exit;
}

try {
    his_ensure_lan_installations_table($master_pdo);

    $stmt = $master_pdo->prepare("
        SELECT li.*, o.org_name, o.report_email, o.status AS org_status
        FROM lan_installations li
        INNER JOIN master_organization o ON o.org_id = li.org_id
        WHERE li.hospital_code = ? AND li.license_key = ?
        LIMIT 1
    ");
    $stmt->execute([$hospitalCode, $licenseKey]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$row) {
        http_response_code(403);
        echo json_encode(['ok' => false, 'error' => 'Invalid Hospital Code or License Key.']);
        exit;
    }

    if ((int)$row['org_status'] !== 1) {
        http_response_code(403);
        echo json_encode(['ok' => false, 'error' => 'Hospital organization is currently inactive.']);
        exit;
    }

    if ((int)$row['is_authorized'] !== 1) {
        http_response_code(403);
        echo json_encode(['ok' => false, 'error' => 'Installation authorization has been revoked by Super Admin.']);
        exit;
    }

    if (!empty($row['expires_at']) && strtotime($row['expires_at'] . ' 23:59:59') < time()) {
        http_response_code(403);
        echo json_encode(['ok' => false, 'error' => 'License key has expired on ' . $row['expires_at'] . '.']);
        exit;
    }

    $existingFingerprint = (string)($row['machine_fingerprint'] ?? '');
    $isSameMachine = ($existingFingerprint !== '' && hash_equals($existingFingerprint, $fingerprint));

    if (!$isSameMachine && (int)$row['activation_count'] >= (int)$row['max_activations']) {
        http_response_code(403);
        echo json_encode([
            'ok' => false,
            'error' => 'Activation limit reached for this License Key. Ask Super Admin to reset machine lock.'
        ]);
        exit;
    }

    $authToken = (string)($row['auth_token'] ?? '');
    if ($authToken === '' || !$isSameMachine) {
        $authToken = hash_hmac(
            'sha256',
            $row['install_id'] . '|' . $hospitalCode . '|' . $fingerprint . '|' . bin2hex(random_bytes(16)),
            his_app_secret()
        );
    }

    $newCount = $isSameMachine ? (int)$row['activation_count'] : ((int)$row['activation_count'] + 1);
    $activatedAt = !empty($row['activated_at']) ? $row['activated_at'] : date('Y-m-d H:i:s');

    $upd = $master_pdo->prepare("
        UPDATE lan_installations
        SET machine_fingerprint = ?,
            server_hostname = ?,
            server_lan_ip = ?,
            auth_token = ?,
            activation_count = ?,
            activated_at = ?,
            last_verified_at = NOW()
        WHERE install_id = ?
    ");
    $upd->execute([
        $fingerprint,
        $hostname !== '' ? $hostname : ($row['server_hostname'] ?? null),
        $lanIp !== '' ? $lanIp : ($row['server_lan_ip'] ?? null),
        $authToken,
        $newCount,
        $activatedAt,
        (int)$row['install_id']
    ]);

    $adminPasswordPlain = '';
    if (!empty($row['admin_password_enc'])) {
        $adminPasswordPlain = his_decrypt_password((string)$row['admin_password_enc']);
    }

    echo json_encode([
        'ok' => true,
        'authorized' => true,
        'install_id' => (int)$row['install_id'],
        'org_id' => (int)$row['org_id'],
        'org_name' => $row['org_name'],
        'report_email' => $row['report_email'] ?? '',
        'hospital_code' => $row['hospital_code'],
        'expires_at' => $row['expires_at'],
        'auth_token' => $authToken,
        'admin_fullname' => (string)($row['admin_fullname'] ?? 'Hospital Administrator'),
        'admin_username' => (string)($row['admin_username'] ?? ''),
        'admin_password' => $adminPasswordPlain,
        'verified_at' => date(DATE_ATOM),
    ]);
} catch (Throwable $e) {
    error_log('authorize_install error: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['ok' => false, 'error' => 'Authorization server error.']);
}
