<?php
// config/tenant_db.php
require_once __DIR__ . '/runtime_config.php';

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

// ============================================================
// CONNECTION SETTINGS (LAN Config vs Railway Cloud Env)
// ============================================================
if (his_is_lan_mode()) {
    $tenant_host      = (string) his_config('db_host', '127.0.0.1');
    $tenant_port      = (string) his_config('db_port', '3306');
    $tenant_user      = (string) his_config('db_user', 'his_app');
    $tenant_pass      = (string) his_config('db_pass', '');
    $active_tenant_db = (string) his_config('tenant_db', 'his_hospital');
} else {
    $tenant_host = getenv('MYSQLHOST') ?: (string) his_config('db_host', '');
    $tenant_port = getenv('MYSQLPORT') ?: (string) his_config('db_port', '3306');
    $tenant_user = getenv('MYSQLUSER') ?: (string) his_config('db_user', '');
    $tenant_pass = getenv('MYSQLPASSWORD');
    if ($tenant_pass === false || $tenant_pass === '') {
        $tenant_pass = (string) his_config('db_pass', '');
    }
    $active_tenant_db = (string) ($_SESSION['tenant_db_name'] ?? his_config('tenant_db', 'railway'));
}

// ============================================================
// BASIC VALIDATION
// ============================================================
if (empty($tenant_host) || empty($tenant_user) || ($tenant_pass === '' && !his_is_lan_mode())) {
    http_response_code(503);
    die("
        <div style='font-family:sans-serif;padding:20px;color:red;
        background:#ffe6e6;border:1px solid red;border-radius:6px;'>
            <h4>Database Configuration Error</h4>
            <p>Database environment or configuration settings are missing.</p>
        </div>
    ");
}

// ============================================================
// TENANT DATABASE CONNECTION
// ============================================================
try {
    $tenant_pdo = new PDO(
        "mysql:host={$tenant_host};port={$tenant_port};dbname={$active_tenant_db};charset=utf8mb4",
        $tenant_user,
        $tenant_pass,
        [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES   => false,
        ]
    );
} catch (PDOException $e) {
    error_log("Tenant DB ({$active_tenant_db}) connection failed: " . $e->getMessage());
    http_response_code(503);
    die("
        <div style='font-family:sans-serif;padding:20px;color:red;
        background:#ffe6e6;border:1px solid red;border-radius:6px;'>
            <h4>Tenant Database Error</h4>
            <p>Could not connect to database <b>" . htmlspecialchars($active_tenant_db) . "</b>.</p>
            <p>" . htmlspecialchars($e->getMessage()) . "</p>
        </div>
    ");
}
