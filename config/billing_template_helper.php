<?php
/**
 * config/billing_template_helper.php
 * Shared schema bootstrap and helpers for configurable IPD Billing Templates & TPA/Bill Metadata.
 */

if (!function_exists('his_billing_default_options')) {
    function his_billing_default_options(): array
    {
        return [
            'show_date_col'   => false,
            'show_serial_col' => true,
            'show_unit_label' => true,
            'show_tpa_section'=> true,
            'show_discount'   => true,
            'show_advance'    => true,
            'show_signatures' => true,
        ];
    }
}

if (!function_exists('his_ensure_billing_template_schema')) {
    function his_ensure_billing_template_schema(PDO $pdo): void
    {
        static $done = false;
        if ($done) {
            return;
        }
        $done = true;

        $pdo->exec("
            CREATE TABLE IF NOT EXISTS billing_template_master (
                template_id INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
                org_id INT NOT NULL DEFAULT 1,
                center_id INT NOT NULL DEFAULT 1,
                template_name VARCHAR(150) NOT NULL,
                bill_title VARCHAR(200) NOT NULL DEFAULT 'FINAL IPD BILL & RECEIPT',
                header_subtitle VARCHAR(255) NULL DEFAULT NULL,
                room_category_id INT NULL DEFAULT NULL,
                department_id INT NULL DEFAULT NULL,
                options_json TEXT NULL,
                default_items_json LONGTEXT NULL,
                signature_labels_json TEXT NULL,
                footer_note TEXT NULL,
                status TINYINT(1) NOT NULL DEFAULT 1,
                created_by INT NULL DEFAULT NULL,
                created_at TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                KEY idx_btm_org_center_status (org_id, center_id, status),
                KEY idx_btm_room_cat (room_category_id),
                KEY idx_btm_dept (department_id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
        ");

        $pdo->exec("
            CREATE TABLE IF NOT EXISTS ipd_billing_meta (
                id INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
                org_id INT NOT NULL DEFAULT 1,
                center_id INT NOT NULL DEFAULT 1,
                ipd_id INT NOT NULL,
                template_id INT NULL DEFAULT NULL,
                tpa_insurer VARCHAR(200) NULL DEFAULT NULL,
                policy_no VARCHAR(100) NULL DEFAULT NULL,
                tpa_preauth_amount DECIMAL(12,2) NOT NULL DEFAULT 0.00,
                bill_notes VARCHAR(255) NULL DEFAULT NULL,
                updated_by INT NULL DEFAULT NULL,
                created_at TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                UNIQUE KEY uq_ipd_bill_meta (org_id, center_id, ipd_id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
        ");

        // Ensure ipd_billing_services supports custom particulars and unit labels
        $svcCols = $pdo->query("
            SELECT COLUMN_NAME
            FROM INFORMATION_SCHEMA.COLUMNS
            WHERE TABLE_SCHEMA = DATABASE()
              AND TABLE_NAME = 'ipd_billing_services'
        ")->fetchAll(PDO::FETCH_COLUMN) ?: [];

        if (!in_array('particulars', $svcCols, true)) {
            $pdo->exec("ALTER TABLE ipd_billing_services ADD COLUMN particulars VARCHAR(255) NULL DEFAULT NULL AFTER service_id");
        }
        if (!in_array('unit_label', $svcCols, true)) {
            $pdo->exec("ALTER TABLE ipd_billing_services ADD COLUMN unit_label VARCHAR(40) NULL DEFAULT 'unit' AFTER quantity");
        }
        try {
            $svcNullCheck = $pdo->query("SHOW COLUMNS FROM ipd_billing_services LIKE 'service_id'")->fetch(PDO::FETCH_ASSOC);
            if ($svcNullCheck && strtoupper((string)($svcNullCheck['Null'] ?? 'NO')) !== 'YES') {
                $pdo->exec("ALTER TABLE ipd_billing_services MODIFY COLUMN service_id INT NULL DEFAULT NULL");
            }
        } catch (Throwable $ignored) {}
    }
}

if (!function_exists('his_decode_billing_template')) {
    function his_decode_billing_template(array $row): array
    {
        $defaults = his_billing_default_options();
        $optRaw = json_decode((string)($row['options_json'] ?? '{}'), true);
        if (!is_array($optRaw)) {
            $optRaw = [];
        }
        $options = [];
        foreach ($defaults as $k => $v) {
            $options[$k] = array_key_exists($k, $optRaw) ? (bool)$optRaw[$k] : $v;
        }

        $items = json_decode((string)($row['default_items_json'] ?? '[]'), true);
        if (!is_array($items)) {
            $items = [];
        }

        $sigs = json_decode((string)($row['signature_labels_json'] ?? '[]'), true);
        if (!is_array($sigs) || empty($sigs)) {
            $sigs = ["PATIENT / RELATIVE SIGNATURE", "AUTHORIZED SIGNATORY"];
        }

        return [
            'template_id'      => (int)($row['template_id'] ?? 0),
            'template_name'    => (string)($row['template_name'] ?? ''),
            'bill_title'       => trim((string)($row['bill_title'] ?? '')) ?: 'FINAL IPD BILL & RECEIPT',
            'header_subtitle'  => trim((string)($row['header_subtitle'] ?? '')),
            'room_category_id' => !empty($row['room_category_id']) ? (int)$row['room_category_id'] : null,
            'department_id'    => !empty($row['department_id']) ? (int)$row['department_id'] : null,
            'options'          => $options,
            'default_items'    => $items,
            'signature_labels' => array_values($sigs),
            'footer_note'      => (string)($row['footer_note'] ?? ''),
            'status'           => (int)($row['status'] ?? 1),
        ];
    }
}

if (!function_exists('his_match_billing_template_id')) {
    function his_match_billing_template_id(PDO $pdo, int $orgId, int $centerId, int $roomCategoryId, int $departmentId): int
    {
        try {
            $stmt = $pdo->prepare("
                SELECT template_id
                FROM billing_template_master
                WHERE org_id = ?
                  AND (center_id = ? OR center_id = 0 OR center_id IS NULL)
                  AND status = 1
                  AND (
                        (? > 0 AND room_category_id = ?)
                     OR (? > 0 AND department_id = ? AND (room_category_id IS NULL OR room_category_id = 0))
                     OR ((room_category_id IS NULL OR room_category_id = 0) AND (department_id IS NULL OR department_id = 0))
                  )
                ORDER BY
                    CASE
                        WHEN (? > 0 AND room_category_id = ?) THEN 1
                        WHEN (? > 0 AND department_id = ? AND (room_category_id IS NULL OR room_category_id = 0)) THEN 2
                        ELSE 3
                    END ASC,
                    template_id DESC
                LIMIT 1
            ");
            $stmt->execute([
                $orgId, $centerId,
                $roomCategoryId, $roomCategoryId,
                $departmentId, $departmentId,
                $roomCategoryId, $roomCategoryId,
                $departmentId, $departmentId,
            ]);
            return (int)($stmt->fetchColumn() ?: 0);
        } catch (Throwable $e) {
            return 0;
        }
    }
}
