<?php
// ============================================================
// MASTER DATABASE CONNECTION (Railway Production + LAN Guard)
// ============================================================
require_once __DIR__ . '/runtime_config.php';

if (his_is_lan_mode()) {
    http_response_code(404);
    exit('Master DB is disabled in LAN mode.');
}

error_reporting(E_ALL);
ini_set('display_errors', '1');
ini_set('display_startup_errors', '1');

$db_host = getenv('MYSQLHOST') ?: (string) his_config('db_host', '');
$db_port = getenv('MYSQLPORT') ?: (string) his_config('db_port', '3306');
$db_name = getenv('MASTER_DB_NAME') ?: (string) his_config('master_db', 'his_master_db');
$db_user = getenv('MYSQLUSER') ?: (string) his_config('db_user', '');
$db_pass = getenv('MYSQLPASSWORD');
if ($db_pass === false || $db_pass === '') {
    $db_pass = (string) his_config('db_pass', '');
}

// ============================================================
// CHECK VARIABLES
// ============================================================
if (empty($db_host)) {
    die("ERROR: MYSQLHOST is missing.");
}
if (empty($db_user)) {
    die("ERROR: MYSQLUSER is missing.");
}
if ($db_pass === '') {
    die("ERROR: MYSQLPASSWORD is missing.");
}
if (empty($db_name)) {
    die("ERROR: MASTER_DB_NAME is missing.");
}

// ============================================================
// CONNECT
// ============================================================
try {
    $master_pdo = new PDO(
        "mysql:host={$db_host};port={$db_port};dbname={$db_name};charset=utf8mb4",
        $db_user,
        $db_pass,
        [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES   => false,
        ]
    );
} catch (PDOException $e) {
    die(
        "<div style='font-family:Arial;padding:30px;background:#fff3f3;color:#b91c1c;min-height:100vh;'>
            <h2>Master Database Connection Failed</h2>
            <p><b>Database:</b> " . htmlspecialchars($db_name) . "</p>
            <p><b>Host:</b> " . htmlspecialchars($db_host) . "</p>
            <p><b>Error:</b><br>" . htmlspecialchars($e->getMessage()) . "</p>
        </div>"
    );
}

if (!function_exists('his_ensure_lan_installations_table')) {
    function his_ensure_lan_installations_table(PDO $pdo): void
    {
        $pdo->exec("
            CREATE TABLE IF NOT EXISTS `lan_installations` (
                `install_id` INT NOT NULL AUTO_INCREMENT,
                `org_id` INT NOT NULL,
                `hospital_code` VARCHAR(32) COLLATE utf8mb4_unicode_ci NOT NULL,
                `license_key` VARCHAR(64) COLLATE utf8mb4_unicode_ci NOT NULL,
                `plan_id` INT DEFAULT NULL,
                `max_activations` INT NOT NULL DEFAULT 1,
                `activation_count` INT NOT NULL DEFAULT 0,
                `machine_fingerprint` VARCHAR(128) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
                `server_hostname` VARCHAR(150) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
                `server_lan_ip` VARCHAR(64) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
                `auth_token` VARCHAR(128) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
                `expires_at` DATE DEFAULT NULL,
                `is_authorized` TINYINT(1) NOT NULL DEFAULT 1,
                `activated_at` DATETIME DEFAULT NULL,
                `last_verified_at` DATETIME DEFAULT NULL,
                `notes` VARCHAR(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
                `created_at` TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY (`install_id`),
                UNIQUE KEY `uq_lan_hospital_code` (`hospital_code`),
                UNIQUE KEY `uq_lan_license_key` (`license_key`),
                KEY `idx_lan_org_id` (`org_id`),
                CONSTRAINT `fk_lan_installations_org` FOREIGN KEY (`org_id`) REFERENCES `master_organization` (`org_id`) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        ");
    }
}
