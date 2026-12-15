<?php
require_once __DIR__ . '/config/runtime_config.php';

if (his_is_lan_mode() && !his_is_lan_installed()) {
    header('Location: setup/index.php');
    exit;
}

header('Location: login.php');
exit;
