<?php
// superadmin/cloud_only_guard.php
require_once __DIR__ . '/../config/runtime_config.php';

if (his_is_lan_mode()) {
    http_response_code(404);
    exit('Super Admin module is disabled on Hospital LAN servers.');
}
