<?php
/**
 * config/runtime_config.php
 * Unified runtime loader for both CLOUD (Railway Super Admin) and LAN (Hospital Local Server).
 */
if (!defined('HIS_RUNTIME_CONFIG_LOADED')) {
    define('HIS_RUNTIME_CONFIG_LOADED', true);

    $hisConfig = [];

    // 1. External LAN server config (outside web root) and local dev override
    $candidates = [
        __DIR__ . '/local_config.php',
        'C:/ProgramData/HIS/config.php',
    ];
    foreach ($candidates as $candidate) {
        if (is_file($candidate) && is_readable($candidate)) {
            $loaded = require $candidate;
            if (is_array($loaded)) {
                $hisConfig = $loaded;
                break;
            }
        }
    }

    // 2. Environment variables (Railway / Docker) override file config when present
    $envMode = getenv('HIS_DEPLOYMENT_MODE');
    if ($envMode !== false && $envMode !== '') {
        $hisConfig['mode'] = strtoupper(trim($envMode));
    } elseif (getenv('RAILWAY_ENVIRONMENT') !== false || getenv('MYSQLHOST') !== false || getenv('DATABASE_URL') !== false) {
        if (empty($hisConfig['mode'])) {
            $hisConfig['mode'] = 'CLOUD';
        }
    }

    // Parse DATABASE_URL / MYSQL_URL if supplied by Railway
    $dbUrl = getenv('DATABASE_URL') ?: getenv('MYSQL_URL') ?: '';
    if ($dbUrl !== '') {
        $parts = parse_url($dbUrl);
        if (is_array($parts)) {
            if (!empty($parts['host'])) $hisConfig['db_host'] = $parts['host'];
            if (!empty($parts['port'])) $hisConfig['db_port'] = (string)$parts['port'];
            if (!empty($parts['user'])) $hisConfig['db_user'] = urldecode($parts['user']);
            if (isset($parts['pass'])) $hisConfig['db_pass'] = urldecode($parts['pass']);
            if (!empty($parts['path'])) $hisConfig['master_db'] = ltrim($parts['path'], '/');
        }
    }

    $envMap = [
        'MYSQLHOST'      => 'db_host',
        'MYSQL_HOST'     => 'db_host',
        'MYSQLPORT'      => 'db_port',
        'MYSQL_PORT'     => 'db_port',
        'MASTER_DB_NAME' => 'master_db',
        'MYSQLDATABASE'  => 'master_db',
        'MYSQL_DATABASE' => 'master_db',
        'MYSQLUSER'      => 'db_user',
        'MYSQL_USER'     => 'db_user',
        'MYSQLPASSWORD'  => 'db_pass',
        'MYSQL_PASSWORD' => 'db_pass',
        'HIS_TENANT_DB'  => 'tenant_db',
        'HIS_CLOUD_URL'  => 'cloud_url',
        'HIS_APP_SECRET' => 'app_secret',
    ];
    foreach ($envMap as $envKey => $cfgKey) {
        $val = getenv($envKey);
        if ($val !== false && $val !== '') {
            $hisConfig[$cfgKey] = $val;
        }
    }

    $GLOBALS['HIS_CONFIG'] = $hisConfig;

    if (!defined('HIS_DEPLOYMENT_MODE')) {
        $mode = strtoupper((string)($hisConfig['mode'] ?? 'CLOUD'));
        if (!in_array($mode, ['CLOUD', 'LAN'], true)) {
            $mode = 'CLOUD';
        }
        define('HIS_DEPLOYMENT_MODE', $mode);
    }
}

function his_config(string $key, $default = null)
{
    return $GLOBALS['HIS_CONFIG'][$key] ?? $default;
}

function his_is_lan_mode(): bool
{
    return HIS_DEPLOYMENT_MODE === 'LAN';
}

function his_is_cloud_mode(): bool
{
    return HIS_DEPLOYMENT_MODE === 'CLOUD';
}

function his_data_dir(): string
{
    $custom = (string)his_config('data_dir', '');
    if ($custom !== '') {
        return rtrim(str_replace('\\', '/', $custom), '/');
    }
    return 'C:/ProgramData/HIS';
}

function his_lock_file(): string
{
    return his_data_dir() . '/install.lock';
}

function his_license_file(): string
{
    return his_data_dir() . '/license.json';
}

function his_is_lan_installed(): bool
{
    return is_file(his_lock_file());
}

function his_read_license(): array
{
    $file = his_license_file();
    if (!is_file($file) || !is_readable($file)) {
        return [];
    }
    $decoded = json_decode((string)file_get_contents($file), true);
    return is_array($decoded) ? $decoded : [];
}

function his_encrypt_password(string $plain): string
{
    if ($plain === '') {
        return '';
    }
    if (!function_exists('openssl_encrypt')) {
        return $plain;
    }
    $key = hash('sha256', his_app_secret(), true);
    $iv  = random_bytes(12);
    $tag = '';
    $cipher = openssl_encrypt($plain, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag);
    if ($cipher === false || $tag === '') {
        return $plain;
    }
    return 'enc:v1:' . base64_encode($iv . $tag . $cipher);
}

function his_decrypt_password(string $stored): string
{
    if ($stored === '') {
        return '';
    }
    if (preg_match('/^\$(2y|2a|2b|argon2i|argon2id)\$/', $stored)) {
        return '';
    }
    if (strpos($stored, 'enc:v1:') !== 0) {
        return $stored;
    }
    if (!function_exists('openssl_decrypt')) {
        return '';
    }
    $raw = base64_decode(substr($stored, 7), true);
    if ($raw === false || strlen($raw) <= 28) {
        return '';
    }
    $iv     = substr($raw, 0, 12);
    $tag    = substr($raw, 12, 16);
    $cipher = substr($raw, 28);
    $key    = hash('sha256', his_app_secret(), true);
    $plain  = openssl_decrypt($cipher, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag);
    return $plain === false ? '' : $plain;
}

function his_password_matches(string $plain, string $stored): bool
{
    if ($stored === '') {
        return false;
    }
    if (strpos($stored, 'enc:v1:') === 0) {
        $decrypted = his_decrypt_password($stored);
        return $decrypted !== '' && hash_equals($decrypted, $plain);
    }
    if (preg_match('/^\$(2y|2a|2b|argon2i|argon2id)\$/', $stored)) {
        return password_verify($plain, $stored);
    }
    return hash_equals($stored, $plain);
}

function his_is_server_pc(): bool
{
    $remote = (string)($_SERVER['REMOTE_ADDR'] ?? '');
    $server = (string)($_SERVER['SERVER_ADDR'] ?? '');
    $allowed = ['127.0.0.1', '::1', 'localhost'];
    if ($server !== '') {
        $allowed[] = $server;
    }
    return in_array($remote, $allowed, true);
}

function his_base_url(): string
{
    $scriptName = str_replace('\\', '/', (string)($_SERVER['SCRIPT_NAME'] ?? '/'));
    foreach (['/superadmin/', '/admin/', '/setup/', '/api/'] as $sub) {
        $pos = strpos($scriptName, $sub);
        if ($pos !== false) {
            return rtrim(substr($scriptName, 0, $pos), '/');
        }
    }
    $dir = rtrim(dirname($scriptName), '/');
    return $dir === '.' ? '' : $dir;
}

function his_app_secret(): string
{
    $secret = (string)his_config('app_secret', '');
    if ($secret !== '') {
        return $secret;
    }
    return 'his-railway-lan-secret-change-in-prod-2026';
}
