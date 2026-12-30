<?php
/**
 * config/ipd_billing_helper.php
 * Normalized IPD Billing, Payment Ledger, Split Payment Details, Refunds,
 * Dynamic Discount Recalculation, and Legacy Advance Migration Helpers.
 */

require_once __DIR__ . '/billing_template_helper.php';
require_once __DIR__ . '/audit_helper.php';

if (!function_exists('his_ipd_tx_type_label')) {
    function his_ipd_tx_type_label(string $type): string
    {
        $t = strtoupper(trim($type));
        if ($t === 'ADVANCE' || $t === 'INTERIM_DEPOSIT') {
            return 'ADVANCE';
        }
        if ($t === 'FINAL_SETTLEMENT') {
            return 'FINAL SETTLEMENT';
        }
        if ($t === 'REFUND') {
            return 'REFUND';
        }
        return str_replace('_', ' ', $t);
    }
}

if (!function_exists('his_ipd_fy_code')) {
    function his_ipd_fy_code(?string $date = null): string
    {
        $ts = $date ? strtotime($date) : time();
        if ($ts === false) {
            $ts = time();
        }
        $m = (int)date('m', $ts);
        $y = (int)date('y', $ts);
        if ($m >= 4) {
            return sprintf('%02d%02d', $y, $y + 1);
        }
        return sprintf('%02d%02d', $y - 1, $y);
    }
}

if (!function_exists('his_ipd_fy_hyphen')) {
    function his_ipd_fy_hyphen(?string $date = null): string
    {
        $fy = his_ipd_fy_code($date);
        return substr($fy, 0, 2) . '-' . substr($fy, 2, 2);
    }
}

if (!function_exists('his_ensure_index')) {
    function his_ensure_index(PDO $pdo, string $table, string $indexName, string $ddl): void
    {
        try {
            $st = $pdo->prepare("
                SELECT COUNT(*)
                FROM INFORMATION_SCHEMA.STATISTICS
                WHERE TABLE_SCHEMA = DATABASE()
                  AND TABLE_NAME = ?
                  AND INDEX_NAME = ?
            ");
            $st->execute([$table, $indexName]);
            if ((int)$st->fetchColumn() === 0) {
                $pdo->exec($ddl);
            }
        } catch (Throwable $ignored) {
            // Keep running if duplicate or legacy data blocks optional index creation
        }
    }
}

if (!function_exists('his_ensure_ipd_financial_schema')) {
    function his_ensure_ipd_financial_schema(PDO $pdo): void
    {
        static $done = false;
        if ($done) {
            return;
        }
        $done = true;

        his_ensure_billing_template_schema($pdo);

        $pdo->exec("
            CREATE TABLE IF NOT EXISTS ipd_billing_discounts (
                id INT AUTO_INCREMENT PRIMARY KEY,
                org_id INT NOT NULL,
                center_id INT NOT NULL,
                ipd_id INT NOT NULL,
                discount_type VARCHAR(20) NOT NULL DEFAULT 'fixed',
                discount_value DECIMAL(10,2) NOT NULL DEFAULT 0.00,
                discount_amount DECIMAL(10,2) NOT NULL DEFAULT 0.00,
                reason VARCHAR(255) NULL,
                created_by INT NULL,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                UNIQUE KEY uq_ipd_bill_discount (org_id, center_id, ipd_id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
        ");

        $pdo->exec("
            CREATE TABLE IF NOT EXISTS ipd_payments (
                payment_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
                org_id INT NOT NULL DEFAULT 1,
                center_id INT NOT NULL DEFAULT 1,
                ipd_id INT NOT NULL,
                patient_id INT NOT NULL,
                receipt_no VARCHAR(50) NOT NULL,
                transaction_type ENUM('ADVANCE','INTERIM_DEPOSIT','FINAL_SETTLEMENT','REFUND') NOT NULL DEFAULT 'ADVANCE',
                payment_date DATETIME NOT NULL,
                total_amount DECIMAL(12,2) NOT NULL DEFAULT 0.00,
                remarks VARCHAR(255) NULL DEFAULT NULL,
                status ENUM('ACTIVE','CANCELLED') NOT NULL DEFAULT 'ACTIVE',
                legacy_source VARCHAR(60) NULL DEFAULT NULL,
                created_by INT NULL DEFAULT NULL,
                created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                UNIQUE KEY uq_ipd_pay_receipt (org_id, center_id, receipt_no),
                UNIQUE KEY uq_ipd_pay_legacy (legacy_source),
                KEY idx_ipd_pay_ipd (org_id, center_id, ipd_id, status),
                KEY idx_ipd_pay_date (org_id, center_id, payment_date, status),
                KEY idx_ipd_pay_patient (patient_id),
                CONSTRAINT fk_ipd_pay_admission FOREIGN KEY (ipd_id) REFERENCES ipd_admissions (ipd_id) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
        ");

        $pdo->exec("
            CREATE TABLE IF NOT EXISTS ipd_payment_details (
                detail_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
                payment_id BIGINT UNSIGNED NOT NULL,
                payment_mode_id INT NOT NULL,
                amount DECIMAL(12,2) NOT NULL DEFAULT 0.00,
                reference_no VARCHAR(150) NULL DEFAULT NULL,
                KEY idx_ipd_pd_pay (payment_id),
                KEY idx_ipd_pd_mode (payment_mode_id),
                CONSTRAINT fk_ipd_pd_payment FOREIGN KEY (payment_id) REFERENCES ipd_payments (payment_id) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
        ");

        $pdo->exec("
            CREATE TABLE IF NOT EXISTS opd_payment_transactions (
                transaction_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
                org_id INT NOT NULL DEFAULT 1,
                center_id INT NOT NULL DEFAULT 1,
                source_type VARCHAR(10) NOT NULL DEFAULT 'OPD',
                source_id BIGINT UNSIGNED NOT NULL,
                transaction_type VARCHAR(10) NOT NULL DEFAULT 'PAYMENT',
                payment_date DATE NOT NULL,
                payment_mode VARCHAR(50) NOT NULL,
                amount DECIMAL(10,2) NOT NULL DEFAULT 0.00,
                transaction_ref VARCHAR(150) NULL DEFAULT NULL,
                remarks TEXT NULL,
                received_by INT NULL DEFAULT NULL,
                status VARCHAR(12) NOT NULL DEFAULT 'ACTIVE',
                legacy_key VARCHAR(100) NULL DEFAULT NULL,
                created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                UNIQUE KEY uq_opd_payment_legacy (legacy_key),
                KEY idx_payment_day (org_id, center_id, payment_date, status),
                KEY idx_payment_source (org_id, center_id, source_type, source_id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        ");

        $pdo->exec("
            CREATE TABLE IF NOT EXISTS ipd_charge_master (
                charge_id INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
                org_id INT NOT NULL DEFAULT 1,
                center_id INT NOT NULL DEFAULT 1,
                charge_head VARCHAR(30) NOT NULL DEFAULT 'MANUAL',
                charge_name VARCHAR(200) NOT NULL,
                unit_label VARCHAR(40) NOT NULL DEFAULT 'day',
                default_rate DECIMAL(10,2) NOT NULL DEFAULT 0.00,
                status TINYINT(1) NOT NULL DEFAULT 1,
                created_by INT NULL DEFAULT NULL,
                created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                UNIQUE KEY uq_ipd_charge_name (org_id, center_id, charge_name),
                KEY idx_ipd_cm_lookup (org_id, center_id, status, charge_head)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
        ");

        $pdo->exec("
            CREATE TABLE IF NOT EXISTS master_ipd_units (
                id INT AUTO_INCREMENT PRIMARY KEY,
                org_id INT NOT NULL DEFAULT 1,
                center_id INT NOT NULL DEFAULT 1,
                unit_name VARCHAR(60) NOT NULL,
                status TINYINT(1) NOT NULL DEFAULT 1,
                created_by INT NULL DEFAULT NULL,
                created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                UNIQUE KEY uq_ipd_unit_name (org_id, center_id, unit_name),
                KEY idx_ipd_unit_scope (org_id, center_id, status)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
        ");

        $pdo->exec("
            CREATE TABLE IF NOT EXISTS ipd_charge_tariff_master (
                tariff_id INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
                org_id INT NOT NULL DEFAULT 1,
                center_id INT NOT NULL DEFAULT 1,
                charge_id INT NULL DEFAULT NULL,
                service_id INT NULL DEFAULT NULL,
                charge_head VARCHAR(30) NOT NULL DEFAULT 'MANUAL',
                unit_label VARCHAR(40) NOT NULL DEFAULT 'day',
                room_category_id INT NULL DEFAULT NULL,
                room_id INT NULL DEFAULT NULL,
                category_id INT NULL DEFAULT NULL,
                insurance_id INT NULL DEFAULT NULL,
                rate DECIMAL(10,2) NOT NULL DEFAULT 0.00,
                status TINYINT(1) NOT NULL DEFAULT 1,
                created_by INT NULL DEFAULT NULL,
                created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                KEY idx_ipd_ctm_lookup (org_id, center_id, charge_id, status),
                KEY idx_ipd_ctm_service (org_id, center_id, service_id, status),
                KEY idx_ipd_ctm_scope (room_category_id, room_id, category_id, insurance_id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
        ");

        // Upgrade existing ipd_charge_tariff_master if created with older schema
        $ctmCols = $pdo->query("
            SELECT COLUMN_NAME
            FROM INFORMATION_SCHEMA.COLUMNS
            WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'ipd_charge_tariff_master'
        ")->fetchAll(PDO::FETCH_COLUMN) ?: [];

        if (!in_array('service_id', $ctmCols, true)) {
            $pdo->exec("ALTER TABLE ipd_charge_tariff_master ADD COLUMN service_id INT NULL DEFAULT NULL AFTER charge_id");
        }
        if (!in_array('charge_head', $ctmCols, true)) {
            $pdo->exec("ALTER TABLE ipd_charge_tariff_master ADD COLUMN charge_head VARCHAR(30) NOT NULL DEFAULT 'MANUAL' AFTER service_id");
        }
        if (!in_array('unit_label', $ctmCols, true)) {
            $pdo->exec("ALTER TABLE ipd_charge_tariff_master ADD COLUMN unit_label VARCHAR(40) NOT NULL DEFAULT 'day' AFTER charge_head");
        }
        if (!in_array('room_id', $ctmCols, true)) {
            $pdo->exec("ALTER TABLE ipd_charge_tariff_master ADD COLUMN room_id INT NULL DEFAULT NULL AFTER room_category_id");
        }
        try {
            $fkCheck = $pdo->query("
                SELECT CONSTRAINT_NAME
                FROM INFORMATION_SCHEMA.TABLE_CONSTRAINTS
                WHERE TABLE_SCHEMA = DATABASE()
                  AND TABLE_NAME = 'ipd_charge_tariff_master'
                  AND CONSTRAINT_NAME = 'fk_ipd_ctm_charge'
            ")->fetchColumn();
            if ($fkCheck) {
                $pdo->exec("ALTER TABLE ipd_charge_tariff_master DROP FOREIGN KEY fk_ipd_ctm_charge");
            }
            $pdo->exec("ALTER TABLE ipd_charge_tariff_master MODIFY COLUMN charge_id INT NULL DEFAULT NULL");
        } catch (Throwable $ignored) {}
        his_ensure_index($pdo, 'ipd_charge_tariff_master', 'idx_ipd_ctm_service', 'ALTER TABLE ipd_charge_tariff_master ADD INDEX idx_ipd_ctm_service (org_id, center_id, service_id, status)');

        // Normalize ipd_billing_services columns & indexes
        $svcCols = $pdo->query("
            SELECT COLUMN_NAME
            FROM INFORMATION_SCHEMA.COLUMNS
            WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'ipd_billing_services'
        ")->fetchAll(PDO::FETCH_COLUMN) ?: [];

        if (!in_array('charge_head', $svcCols, true)) {
            $pdo->exec("ALTER TABLE ipd_billing_services ADD COLUMN charge_head VARCHAR(30) NOT NULL DEFAULT 'MANUAL' AFTER service_id");
        }
        if (!in_array('source_module', $svcCols, true)) {
            $pdo->exec("ALTER TABLE ipd_billing_services ADD COLUMN source_module VARCHAR(30) NULL DEFAULT NULL AFTER charge_head");
        }
        if (!in_array('source_ref_id', $svcCols, true)) {
            $pdo->exec("ALTER TABLE ipd_billing_services ADD COLUMN source_ref_id BIGINT NULL DEFAULT NULL AFTER source_module");
        }
        if (!in_array('tax_amount', $svcCols, true)) {
            $pdo->exec("ALTER TABLE ipd_billing_services ADD COLUMN tax_amount DECIMAL(10,2) NOT NULL DEFAULT 0.00 AFTER rate");
        }
        if (!in_array('status', $svcCols, true)) {
            $pdo->exec("ALTER TABLE ipd_billing_services ADD COLUMN status TINYINT(1) NOT NULL DEFAULT 1 AFTER amount");
        }

        his_ensure_index($pdo, 'ipd_billing_services', 'idx_ipd_bs_lookup', 'ALTER TABLE ipd_billing_services ADD INDEX idx_ipd_bs_lookup (org_id, center_id, ipd_id, status)');
        his_ensure_index($pdo, 'ipd_billing_services', 'idx_ipd_bs_service', 'ALTER TABLE ipd_billing_services ADD INDEX idx_ipd_bs_service (service_id)');
        his_ensure_index($pdo, 'ipd_billing_services', 'uq_ipd_bs_source', 'ALTER TABLE ipd_billing_services ADD UNIQUE INDEX uq_ipd_bs_source (org_id, center_id, ipd_id, source_module, source_ref_id)');

        // Normalize ipd_billing_meta bill header columns
        $metaCols = $pdo->query("
            SELECT COLUMN_NAME
            FROM INFORMATION_SCHEMA.COLUMNS
            WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'ipd_billing_meta'
        ")->fetchAll(PDO::FETCH_COLUMN) ?: [];

        if (!in_array('bill_no', $metaCols, true)) {
            $pdo->exec("ALTER TABLE ipd_billing_meta ADD COLUMN bill_no VARCHAR(50) NULL DEFAULT NULL AFTER ipd_id");
        }
        if (!in_array('bill_status', $metaCols, true)) {
            $pdo->exec("ALTER TABLE ipd_billing_meta ADD COLUMN bill_status ENUM('OPEN','FINALIZED','SETTLED') NOT NULL DEFAULT 'OPEN' AFTER tpa_preauth_amount");
        }
        if (!in_array('finalized_at', $metaCols, true)) {
            $pdo->exec("ALTER TABLE ipd_billing_meta ADD COLUMN finalized_at DATETIME NULL DEFAULT NULL AFTER bill_notes");
        }
        his_ensure_index($pdo, 'ipd_billing_meta', 'idx_ipd_meta_bill_no', 'ALTER TABLE ipd_billing_meta ADD INDEX idx_ipd_meta_bill_no (org_id, center_id, bill_no)');

        // Normalize ipd_admissions indexes
        his_ensure_index($pdo, 'ipd_admissions', 'idx_ipd_adm_lookup', 'ALTER TABLE ipd_admissions ADD INDEX idx_ipd_adm_lookup (org_id, center_id, status, admission_date)');
        his_ensure_index($pdo, 'ipd_admissions', 'idx_ipd_adm_patient', 'ALTER TABLE ipd_admissions ADD INDEX idx_ipd_adm_patient (patient_id)');
        his_ensure_index($pdo, 'ipd_admissions', 'idx_ipd_adm_bed', 'ALTER TABLE ipd_admissions ADD INDEX idx_ipd_adm_bed (bed_id)');
        his_ensure_index($pdo, 'ipd_admissions', 'idx_ipd_adm_dept', 'ALTER TABLE ipd_admissions ADD INDEX idx_ipd_adm_dept (department_id)');
    }
}

if (!function_exists('his_canonical_collection_mode')) {
    function his_canonical_collection_mode(string $modeName): string
    {
        $raw = strtolower(trim($modeName));
        if (strpos($raw, 'upi') !== false) {
            return 'UPI';
        }
        if (strpos($raw, 'card') !== false) {
            return 'Card';
        }
        if (strpos($raw, 'net') !== false || strpos($raw, 'bank') !== false || strpos($raw, 'neft') !== false || strpos($raw, 'rtgs') !== false) {
            return 'Net Banking';
        }
        return 'Cash';
    }
}

if (!function_exists('his_next_ipd_receipt_no')) {
    function his_next_ipd_receipt_no(PDO $pdo, int $orgId, int $centerId, ?string $date = null): string
    {
        $prefix = 'IPD-REC-' . his_ipd_fy_hyphen($date) . '/';
        $st = $pdo->prepare("
            SELECT receipt_no
            FROM ipd_payments
            WHERE org_id = ? AND center_id = ? AND receipt_no LIKE ?
            ORDER BY payment_id DESC
            LIMIT 100
        ");
        $st->execute([$orgId, $centerId, $prefix . '%']);
        $maxSeq = 0;
        foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $rNo) {
            $suffix = substr((string)$rNo, strlen($prefix));
            if (ctype_digit($suffix)) {
                $maxSeq = max($maxSeq, (int)$suffix);
            }
        }
        return $prefix . ($maxSeq + 1);
    }
}

if (!function_exists('his_ensure_ipd_bill_header')) {
    function his_ensure_ipd_bill_header(PDO $pdo, int $orgId, int $centerId, int $ipdId, int $userId = 0): ?array
    {
        $st = $pdo->prepare("SELECT * FROM ipd_billing_meta WHERE org_id = ? AND center_id = ? AND ipd_id = ? LIMIT 1");
        $st->execute([$orgId, $centerId, $ipdId]);
        $row = $st->fetch(PDO::FETCH_ASSOC) ?: null;
        if ($row && !empty($row['bill_no'])) {
            return $row;
        }

        $prefix = 'BILL-' . his_ipd_fy_hyphen() . '/';
        $seqSt = $pdo->prepare("SELECT bill_no FROM ipd_billing_meta WHERE org_id = ? AND center_id = ? AND bill_no LIKE ?");
        $seqSt->execute([$orgId, $centerId, $prefix . '%']);
        $maxSeq = 0;
        foreach ($seqSt->fetchAll(PDO::FETCH_COLUMN) as $bNo) {
            $suffix = substr((string)$bNo, strlen($prefix));
            if (ctype_digit($suffix)) {
                $maxSeq = max($maxSeq, (int)$suffix);
            }
        }
        $billNo = $prefix . ($maxSeq + 1);

        $pdo->prepare("
            INSERT INTO ipd_billing_meta (org_id, center_id, ipd_id, bill_no, updated_by)
            VALUES (?, ?, ?, ?, ?)
            ON DUPLICATE KEY UPDATE bill_no = COALESCE(bill_no, VALUES(bill_no))
        ")->execute([$orgId, $centerId, $ipdId, $billNo, $userId ?: null]);

        $st->execute([$orgId, $centerId, $ipdId]);
        return $st->fetch(PDO::FETCH_ASSOC) ?: null;
    }
}

if (!function_exists('his_sync_ipd_admission_payment_cache')) {
    function his_sync_ipd_admission_payment_cache(PDO $pdo, int $orgId, int $centerId, int $ipdId): void
    {
        $st = $pdo->prepare("
            SELECT COALESCE(SUM(CASE
                WHEN transaction_type = 'REFUND' THEN -total_amount
                ELSE total_amount
            END), 0) AS net_paid
            FROM ipd_payments
            WHERE org_id = ? AND center_id = ? AND ipd_id = ? AND status = 'ACTIVE'
        ");
        $st->execute([$orgId, $centerId, $ipdId]);
        $netPaid = max(0.0, round((float)$st->fetchColumn(), 2));

        // Build readable summary from active ADVANCE / latest payment
        $detSt = $pdo->prepare("
            SELECT m.mode_name, SUM(pd.amount) AS mode_total
            FROM ipd_payment_details pd
            JOIN ipd_payments p ON p.payment_id = pd.payment_id
            LEFT JOIN master_payment_modes m ON m.id = pd.payment_mode_id
            WHERE p.org_id = ? AND p.center_id = ? AND p.ipd_id = ? AND p.status = 'ACTIVE' AND p.transaction_type != 'REFUND'
            GROUP BY pd.payment_mode_id, m.mode_name
            ORDER BY mode_total DESC
        ");
        $detSt->execute([$orgId, $centerId, $ipdId]);
        $parts = [];
        $primaryModeId = null;
        foreach ($detSt->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $amt = round((float)$r['mode_total'], 2);
            if ($amt <= 0) {
                continue;
            }
            $label = strtoupper(trim((string)($r['mode_name'] ?? 'CASH')));
            $parts[] = $label . ': ₹' . number_format($amt, 2, '.', '');
        }
        $summaryStr = !empty($parts) ? implode(' | ', $parts) : 'Unpaid (₹0)';

        $lastModeSt = $pdo->prepare("
            SELECT pd.payment_mode_id
            FROM ipd_payment_details pd
            JOIN ipd_payments p ON p.payment_id = pd.payment_id
            WHERE p.org_id = ? AND p.center_id = ? AND p.ipd_id = ? AND p.status = 'ACTIVE' AND p.transaction_type != 'REFUND'
            ORDER BY pd.amount DESC, p.payment_id DESC
            LIMIT 1
        ");
        $lastModeSt->execute([$orgId, $centerId, $ipdId]);
        $primaryModeId = $lastModeSt->fetchColumn();
        $primaryModeId = $primaryModeId ? (int)$primaryModeId : null;

        $pdo->prepare("
            UPDATE ipd_admissions
            SET advance_paid = ?, payment_mode = ?, payment_mode_id = COALESCE(?, payment_mode_id)
            WHERE ipd_id = ? AND org_id = ? AND center_id = ?
        ")->execute([$netPaid, substr($summaryStr, 0, 150), $primaryModeId, $ipdId, $orgId, $centerId]);
    }
}

if (!function_exists('his_migrate_legacy_ipd_advances')) {
    function his_migrate_legacy_ipd_advances(PDO $pdo, int $orgId, int $centerId): void
    {
        static $migrated = [];
        $key = $orgId . ':' . $centerId;
        if (isset($migrated[$key])) {
            return;
        }
        $migrated[$key] = true;

        try {
            // Normalize older legacy receipt numbers like IPD-REC-26-27/L4-4 -> IPD-REC-26-27/4 cleanly
            $legacyFixRows = $pdo->prepare("
                SELECT payment_id, receipt_no
                FROM ipd_payments
                WHERE org_id = ? AND center_id = ? AND receipt_no LIKE 'IPD-REC-%/L%-%'
            ");
            $legacyFixRows->execute([$orgId, $centerId]);
            foreach ($legacyFixRows->fetchAll(PDO::FETCH_ASSOC) ?: [] as $lr) {
                if (preg_match('/^(IPD-REC-[^\/]+)\/L(\d+)-(\d+)$/', (string)$lr['receipt_no'], $m)) {
                    $cleanNo = $m[1] . '/' . (int)$m[2];
                    $dupChk = $pdo->prepare("SELECT COUNT(*) FROM ipd_payments WHERE org_id = ? AND center_id = ? AND receipt_no = ? AND payment_id != ?");
                    $dupChk->execute([$orgId, $centerId, $cleanNo, (int)$lr['payment_id']]);
                    if ((int)$dupChk->fetchColumn() === 0) {
                        $pdo->prepare("UPDATE ipd_payments SET receipt_no = ? WHERE payment_id = ?")
                            ->execute([$cleanNo, (int)$lr['payment_id']]);
                        $pdo->prepare("UPDATE opd_payment_transactions SET remarks = ? WHERE org_id = ? AND center_id = ? AND legacy_key LIKE ?")
                            ->execute(['IPD Advance Receipt ' . $cleanNo, $orgId, $centerId, 'IPD_PAY:' . (int)$lr['payment_id'] . ':%']);
                    }
                }
            }

            $modes = $pdo->query("SELECT id, mode_name FROM master_payment_modes WHERE status = 1 ORDER BY id ASC")->fetchAll(PDO::FETCH_ASSOC) ?: [];
            $modeMap = [];
            $defaultModeId = 1;
            $defaultModeName = 'Cash';
            foreach ($modes as $idx => $m) {
                if ($idx === 0) {
                    $defaultModeId = (int)$m['id'];
                    $defaultModeName = (string)$m['mode_name'];
                }
                $modeMap[strtolower(trim((string)$m['mode_name']))] = [
                    'id' => (int)$m['id'],
                    'name' => (string)$m['mode_name'],
                ];
            }

            $rows = $pdo->prepare("
                SELECT a.ipd_id, a.patient_id, a.ipd_no, a.receipt_no, a.admission_date, a.advance_paid, a.payment_mode_id, a.payment_mode, a.payment_breakdown, a.created_by
                FROM ipd_admissions a
                WHERE a.org_id = ? AND a.center_id = ? AND COALESCE(a.advance_paid, 0) > 0
                  AND NOT EXISTS (
                      SELECT 1 FROM ipd_payments p
                      WHERE p.org_id = a.org_id AND p.center_id = a.center_id AND p.ipd_id = a.ipd_id
                  )
                ORDER BY a.ipd_id ASC
            ");
            $rows->execute([$orgId, $centerId]);
            $legacyAdmissions = $rows->fetchAll(PDO::FETCH_ASSOC) ?: [];
            if (empty($legacyAdmissions)) {
                return;
            }

            foreach ($legacyAdmissions as $adm) {
                $ipdId = (int)$adm['ipd_id'];
                $patientId = (int)$adm['patient_id'];
                $advPaid = round((float)$adm['advance_paid'], 2);
                if ($advPaid <= 0) {
                    continue;
                }

                $admDate = !empty($adm['admission_date']) ? (string)$adm['admission_date'] : date('Y-m-d H:i:s');
                $fyHyphen = his_ipd_fy_hyphen($admDate);
                if (!empty($adm['receipt_no'])) {
                    $candidateRec = 'IPD-REC-' . $fyHyphen . '/' . (int)$adm['receipt_no'];
                    $dupRecStmt = $pdo->prepare("SELECT COUNT(*) FROM ipd_payments WHERE org_id = ? AND center_id = ? AND receipt_no = ?");
                    $dupRecStmt->execute([$orgId, $centerId, $candidateRec]);
                    $recNo = ((int)$dupRecStmt->fetchColumn() === 0)
                        ? $candidateRec
                        : his_next_ipd_receipt_no($pdo, $orgId, $centerId, $admDate);
                } else {
                    $recNo = his_next_ipd_receipt_no($pdo, $orgId, $centerId, $admDate);
                }

                $lines = [];
                $bd = json_decode((string)($adm['payment_breakdown'] ?? ''), true);
                if (is_array($bd) && !empty($bd)) {
                    foreach ($bd as $label => $info) {
                        $amt = is_array($info) ? round((float)($info['amount'] ?? 0), 2) : round((float)$info, 2);
                        if ($amt <= 0) {
                            continue;
                        }
                        $mId = is_array($info) && !empty($info['mode_id']) ? (int)$info['mode_id'] : 0;
                        $mName = (string)$label;
                        if ($mId <= 0) {
                            $k = strtolower(trim($mName));
                            if (isset($modeMap[$k])) {
                                $mId = $modeMap[$k]['id'];
                                $mName = $modeMap[$k]['name'];
                            } else {
                                $mId = !empty($adm['payment_mode_id']) ? (int)$adm['payment_mode_id'] : $defaultModeId;
                            }
                        }
                        $ref = is_array($info) ? trim((string)($info['ref'] ?? ($info['utr'] ?? ''))) : '';
                        $lines[] = [
                            'payment_mode_id' => $mId,
                            'mode_name' => $mName,
                            'amount' => $amt,
                            'reference_no' => $ref,
                        ];
                    }
                }

                $lineSum = array_sum(array_column($lines, 'amount'));
                if (empty($lines) || abs($lineSum - $advPaid) > 0.01) {
                    $fallbackId = !empty($adm['payment_mode_id']) ? (int)$adm['payment_mode_id'] : $defaultModeId;
                    $fallbackName = trim((string)($adm['payment_mode'] ?? ''));
                    foreach ($modeMap as $mInfo) {
                        if ($mInfo['id'] === $fallbackId) {
                            $fallbackName = $mInfo['name'];
                            break;
                        }
                    }
                    if ($fallbackName === '' || stripos($fallbackName, 'unpaid') !== false) {
                        $fallbackName = $defaultModeName;
                    }
                    $lines = [[
                        'payment_mode_id' => $fallbackId,
                        'mode_name' => $fallbackName,
                        'amount' => $advPaid,
                        'reference_no' => '',
                    ]];
                }

                $insPay = $pdo->prepare("
                    INSERT IGNORE INTO ipd_payments
                        (org_id, center_id, ipd_id, patient_id, receipt_no, transaction_type, payment_date, total_amount, remarks, status, legacy_source, created_by)
                    VALUES (?, ?, ?, ?, ?, 'ADVANCE', ?, ?, 'Imported from admission advance', 'ACTIVE', ?, ?)
                ");
                $insPay->execute([
                    $orgId, $centerId, $ipdId, $patientId, $recNo, $admDate, $advPaid,
                    'LEGACY_ADM:' . $ipdId, !empty($adm['created_by']) ? (int)$adm['created_by'] : null
                ]);
                $payId = (int)$pdo->lastInsertId();
                if ($payId <= 0) {
                    continue;
                }

                $insDet = $pdo->prepare("INSERT INTO ipd_payment_details (payment_id, payment_mode_id, amount, reference_no) VALUES (?, ?, ?, ?)");
                $insTx = $pdo->prepare("
                    INSERT IGNORE INTO opd_payment_transactions
                        (org_id, center_id, source_type, source_id, transaction_type, payment_date, payment_mode, amount, transaction_ref, remarks, received_by, status, legacy_key)
                    VALUES (?, ?, 'IPD', ?, 'PAYMENT', ?, ?, ?, ?, ?, ?, 'ACTIVE', ?)
                ");
                $payDateOnly = substr($admDate, 0, 10);
                foreach ($lines as $i => $ln) {
                    $insDet->execute([$payId, $ln['payment_mode_id'], $ln['amount'], $ln['reference_no'] !== '' ? $ln['reference_no'] : null]);
                    $canonMode = his_canonical_collection_mode((string)$ln['mode_name']);
                    $insTx->execute([
                        $orgId, $centerId, $ipdId, $payDateOnly, $canonMode, $ln['amount'],
                        $ln['reference_no'] !== '' ? $ln['reference_no'] : null,
                        'IPD Advance Receipt ' . $recNo,
                        !empty($adm['created_by']) ? (int)$adm['created_by'] : null,
                        'IPD_PAY:' . $payId . ':' . ($i + 1)
                    ]);
                }
            }
        } catch (Throwable $ignored) {
            // Do not crash clinical workflow if legacy import encounters partial row
        }
    }
}

if (!function_exists('his_record_ipd_payment')) {
    function his_record_ipd_payment(PDO $pdo, array $payload): array
    {
        his_ensure_ipd_financial_schema($pdo);

        $orgId = (int)($payload['org_id'] ?? 1);
        $centerId = (int)($payload['center_id'] ?? 1);
        $ipdId = (int)($payload['ipd_id'] ?? 0);
        $userId = (int)($payload['user_id'] ?? 0);
        $type = strtoupper(trim((string)($payload['transaction_type'] ?? 'INTERIM_DEPOSIT')));
        if (!in_array($type, ['ADVANCE', 'INTERIM_DEPOSIT', 'FINAL_SETTLEMENT', 'REFUND'], true)) {
            $type = 'INTERIM_DEPOSIT';
        }

        $paymentDate = trim((string)($payload['payment_date'] ?? date('Y-m-d H:i:s')));
        if (strlen($paymentDate) === 10) {
            $paymentDate .= ' ' . date('H:i:s');
        } elseif (strpos($paymentDate, 'T') !== false) {
            $paymentDate = str_replace('T', ' ', $paymentDate) . (strlen($paymentDate) === 16 ? ':00' : '');
        }
        $remarks = trim((string)($payload['remarks'] ?? ''));
        $rawLines = $payload['lines'] ?? [];
        if (!is_array($rawLines)) {
            $rawLines = [];
        }

        $lines = [];
        $totalAmount = 0.0;
        foreach ($rawLines as $ln) {
            $mId = (int)($ln['payment_mode_id'] ?? 0);
            $amt = round((float)($ln['amount'] ?? 0), 2);
            $ref = trim((string)($ln['reference_no'] ?? ''));
            if ($mId <= 0 || $amt <= 0) {
                continue;
            }
            $lines[] = [
                'payment_mode_id' => $mId,
                'amount' => $amt,
                'reference_no' => $ref,
            ];
            $totalAmount += $amt;
        }
        $totalAmount = round($totalAmount, 2);

        if ($ipdId <= 0 || empty($lines) || $totalAmount <= 0) {
            throw new RuntimeException('Please select at least one payment mode with a valid amount greater than zero.');
        }

        $manageTx = !$pdo->inTransaction();
        if ($manageTx) {
            $pdo->beginTransaction();
        }

        try {
            $admSt = $pdo->prepare("
                SELECT ipd_id, patient_id, ipd_no, status
                FROM ipd_admissions
                WHERE ipd_id = ? AND org_id = ? AND center_id = ?
                LIMIT 1 FOR UPDATE
            ");
            $admSt->execute([$ipdId, $orgId, $centerId]);
            $adm = $admSt->fetch(PDO::FETCH_ASSOC);
            if (!$adm) {
                throw new RuntimeException('IPD admission record not found.');
            }
            $patientId = (int)$adm['patient_id'];

            if ($type === 'REFUND') {
                $netSt = $pdo->prepare("
                    SELECT COALESCE(SUM(CASE WHEN transaction_type = 'REFUND' THEN -total_amount ELSE total_amount END), 0)
                    FROM ipd_payments
                    WHERE org_id = ? AND center_id = ? AND ipd_id = ? AND status = 'ACTIVE'
                ");
                $netSt->execute([$orgId, $centerId, $ipdId]);
                $netPaidBefore = round((float)$netSt->fetchColumn(), 2);
                if ($totalAmount > $netPaidBefore + 0.009) {
                    throw new RuntimeException('Refund amount (₹' . number_format($totalAmount, 2) . ') cannot exceed net paid amount (₹' . number_format($netPaidBefore, 2) . ').');
                }
            }

            $receiptNo = his_next_ipd_receipt_no($pdo, $orgId, $centerId, $paymentDate);

            $insPay = $pdo->prepare("
                INSERT INTO ipd_payments
                    (org_id, center_id, ipd_id, patient_id, receipt_no, transaction_type, payment_date, total_amount, remarks, status, created_by)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 'ACTIVE', ?)
            ");
            $insPay->execute([
                $orgId, $centerId, $ipdId, $patientId, $receiptNo, $type, $paymentDate,
                $totalAmount, $remarks !== '' ? $remarks : null, $userId ?: null
            ]);
            $paymentId = (int)$pdo->lastInsertId();

            $modeNames = [];
            $modeSt = $pdo->query("SELECT id, mode_name FROM master_payment_modes");
            foreach ($modeSt->fetchAll(PDO::FETCH_ASSOC) as $mr) {
                $modeNames[(int)$mr['id']] = (string)$mr['mode_name'];
            }

            $insDet = $pdo->prepare("INSERT INTO ipd_payment_details (payment_id, payment_mode_id, amount, reference_no) VALUES (?, ?, ?, ?)");
            $insTx = $pdo->prepare("
                INSERT INTO opd_payment_transactions
                    (org_id, center_id, source_type, source_id, transaction_type, payment_date, payment_mode, amount, transaction_ref, remarks, received_by, status, legacy_key)
                VALUES (?, ?, 'IPD', ?, ?, ?, ?, ?, ?, ?, ?, 'ACTIVE', ?)
            ");

            $txType = ($type === 'REFUND') ? 'REFUND' : 'PAYMENT';
            $payDateOnly = substr($paymentDate, 0, 10);
            $summaryLabel = $type . ' (' . $receiptNo . ')' . ($remarks !== '' ? ': ' . $remarks : '');

            foreach ($lines as $idx => $ln) {
                $insDet->execute([
                    $paymentId,
                    $ln['payment_mode_id'],
                    $ln['amount'],
                    $ln['reference_no'] !== '' ? $ln['reference_no'] : null
                ]);
                $modeLabel = $modeNames[$ln['payment_mode_id']] ?? 'Cash';
                $canonMode = his_canonical_collection_mode($modeLabel);
                $insTx->execute([
                    $orgId, $centerId, $ipdId, $txType, $payDateOnly, $canonMode,
                    $ln['amount'], $ln['reference_no'] !== '' ? $ln['reference_no'] : null,
                    $summaryLabel, $userId ?: null, 'IPD_PAY:' . $paymentId . ':' . ($idx + 1)
                ]);
            }

            his_sync_ipd_admission_payment_cache($pdo, $orgId, $centerId, $ipdId);

            audit_log_event($pdo, [
                'org_id' => $orgId,
                'center_id' => $centerId,
                'user_id' => $userId,
                'action_type' => 'INSERT',
                'module_name' => 'IPD PAYMENTS',
                'table_name' => 'ipd_payments',
                'record_id' => $paymentId,
                'patient_id' => $patientId,
                'transaction_id' => $receiptNo,
                'reason' => $remarks !== '' ? $remarks : ('IPD ' . str_replace('_', ' ', $type) . ' recorded'),
                'changes' => [
                    ['field_name' => 'transaction_type', 'old_value' => null, 'new_value' => $type],
                    ['field_name' => 'receipt_no', 'old_value' => null, 'new_value' => $receiptNo],
                    ['field_name' => 'total_amount', 'old_value' => null, 'new_value' => $totalAmount],
                ],
            ]);

            if ($manageTx) {
                $pdo->commit();
            }

            return [
                'payment_id' => $paymentId,
                'receipt_no' => $receiptNo,
                'total_amount' => $totalAmount,
            ];
        } catch (Throwable $e) {
            if ($manageTx && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }
}

if (!function_exists('his_cancel_ipd_payment')) {
    function his_cancel_ipd_payment(PDO $pdo, int $orgId, int $centerId, int $paymentId, int $userId, string $reason = ''): void
    {
        his_ensure_ipd_financial_schema($pdo);
        $manageTx = !$pdo->inTransaction();
        if ($manageTx) {
            $pdo->beginTransaction();
        }

        try {
            $st = $pdo->prepare("
                SELECT p.*, a.status AS adm_status, a.ipd_no
                FROM ipd_payments p
                JOIN ipd_admissions a ON a.ipd_id = p.ipd_id
                WHERE p.payment_id = ? AND p.org_id = ? AND p.center_id = ?
                LIMIT 1 FOR UPDATE
            ");
            $st->execute([$paymentId, $orgId, $centerId]);
            $pay = $st->fetch(PDO::FETCH_ASSOC);
            if (!$pay) {
                throw new RuntimeException('Payment receipt not found.');
            }
            if ((int)$pay['adm_status'] !== 1) {
                throw new RuntimeException('Receipts cannot be cancelled after patient is discharged.');
            }
            if ($pay['status'] !== 'ACTIVE') {
                throw new RuntimeException('This receipt is already cancelled.');
            }

            $ipdId = (int)$pay['ipd_id'];
            if ($pay['transaction_type'] !== 'REFUND') {
                $netOtherSt = $pdo->prepare("
                    SELECT COALESCE(SUM(CASE WHEN transaction_type = 'REFUND' THEN -total_amount ELSE total_amount END), 0)
                    FROM ipd_payments
                    WHERE org_id = ? AND center_id = ? AND ipd_id = ? AND status = 'ACTIVE' AND payment_id != ?
                ");
                $netOtherSt->execute([$orgId, $centerId, $ipdId, $paymentId]);
                $netAfterCancel = round((float)$netOtherSt->fetchColumn(), 2);
                if ($netAfterCancel < -0.009) {
                    throw new RuntimeException('Cannot cancel this receipt because refunds already exceed the remaining paid amount.');
                }
            }

            $pdo->prepare("UPDATE ipd_payments SET status = 'CANCELLED' WHERE payment_id = ? AND org_id = ? AND center_id = ?")
                ->execute([$paymentId, $orgId, $centerId]);

            $pdo->prepare("UPDATE opd_payment_transactions SET status = 'CANCELLED' WHERE org_id = ? AND center_id = ? AND source_type = 'IPD' AND legacy_key LIKE ?")
                ->execute([$orgId, $centerId, 'IPD_PAY:' . $paymentId . ':%']);

            his_sync_ipd_admission_payment_cache($pdo, $orgId, $centerId, $ipdId);

            audit_log_event($pdo, [
                'org_id' => $orgId,
                'center_id' => $centerId,
                'user_id' => $userId,
                'action_type' => 'UPDATE',
                'module_name' => 'IPD PAYMENTS',
                'table_name' => 'ipd_payments',
                'record_id' => $paymentId,
                'patient_id' => (int)$pay['patient_id'],
                'transaction_id' => $pay['receipt_no'],
                'reason' => $reason !== '' ? $reason : 'IPD receipt cancelled',
                'changes' => [
                    ['field_name' => 'status', 'old_value' => 'ACTIVE', 'new_value' => 'CANCELLED'],
                ],
            ]);

            if ($manageTx) {
                $pdo->commit();
            }
        } catch (Throwable $e) {
            if ($manageTx && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }
}

if (!function_exists('his_recalc_ipd_discount')) {
    function his_recalc_ipd_discount(PDO $pdo, int $orgId, int $centerId, int $ipdId): float
    {
        $grossSt = $pdo->prepare("
            SELECT COALESCE(SUM(amount), 0)
            FROM ipd_billing_services
            WHERE ipd_id = ? AND org_id = ? AND center_id = ? AND status = 1
        ");
        $grossSt->execute([$ipdId, $orgId, $centerId]);
        $gross = round((float)$grossSt->fetchColumn(), 2);

        $dSt = $pdo->prepare("
            SELECT id, discount_type, discount_value, discount_amount
            FROM ipd_billing_discounts
            WHERE org_id = ? AND center_id = ? AND ipd_id = ?
            LIMIT 1
        ");
        $dSt->execute([$orgId, $centerId, $ipdId]);
        $disc = $dSt->fetch(PDO::FETCH_ASSOC);
        if (!$disc) {
            return 0.0;
        }

        $val = max(0.0, (float)$disc['discount_value']);
        $newAmt = ($disc['discount_type'] === 'percent')
            ? round($gross * min(100.0, $val) / 100.0, 2)
            : round(min($gross, $val), 2);

        if (abs($newAmt - (float)$disc['discount_amount']) > 0.005) {
            $pdo->prepare("UPDATE ipd_billing_discounts SET discount_amount = ? WHERE id = ?")
                ->execute([$newAmt, (int)$disc['id']]);
        }

        return $newAmt;
    }
}

if (!function_exists('his_get_ipd_financial_summary')) {
    function his_get_ipd_financial_summary(PDO $pdo, int $orgId, int $centerId, int $ipdId): array
    {
        his_ensure_ipd_financial_schema($pdo);
        his_migrate_legacy_ipd_advances($pdo, $orgId, $centerId);

        $grossSt = $pdo->prepare("
            SELECT COALESCE(SUM(amount), 0)
            FROM ipd_billing_services
            WHERE ipd_id = ? AND org_id = ? AND center_id = ? AND status = 1
        ");
        $grossSt->execute([$ipdId, $orgId, $centerId]);
        $grossCharges = round((float)$grossSt->fetchColumn(), 2);

        $dSt = $pdo->prepare("SELECT * FROM ipd_billing_discounts WHERE ipd_id = ? AND org_id = ? AND center_id = ? LIMIT 1");
        $dSt->execute([$ipdId, $orgId, $centerId]);
        $discountData = $dSt->fetch(PDO::FETCH_ASSOC) ?: null;
        $discountAmount = 0.0;
        if ($discountData) {
            $val = max(0.0, (float)$discountData['discount_value']);
            $discountAmount = ($discountData['discount_type'] === 'percent')
                ? round($grossCharges * min(100.0, $val) / 100.0, 2)
                : round(min($grossCharges, $val), 2);
            $discountData['discount_amount'] = $discountAmount;
        }
        $netCharges = max(0.0, round($grossCharges - $discountAmount, 2));

        $mSt = $pdo->prepare("SELECT * FROM ipd_billing_meta WHERE ipd_id = ? AND org_id = ? AND center_id = ? LIMIT 1");
        $mSt->execute([$ipdId, $orgId, $centerId]);
        $billMeta = $mSt->fetch(PDO::FETCH_ASSOC) ?: null;
        $tpaPreauth = $billMeta ? max(0.0, round((float)$billMeta['tpa_preauth_amount'], 2)) : 0.0;

        $pSt = $pdo->prepare("
            SELECT p.*, u.fullname AS collector_name
            FROM ipd_payments p
            LEFT JOIN tenant_users u ON u.user_id = p.created_by
            WHERE p.org_id = ? AND p.center_id = ? AND p.ipd_id = ?
            ORDER BY p.payment_date ASC, p.payment_id ASC
        ");
        $pSt->execute([$orgId, $centerId, $ipdId]);
        $payments = $pSt->fetchAll(PDO::FETCH_ASSOC) ?: [];

        $detailsByPayId = [];
        if (!empty($payments)) {
            $payIds = array_map(static fn($r) => (int)$r['payment_id'], $payments);
            $in = implode(',', array_fill(0, count($payIds), '?'));
            $detSt = $pdo->prepare("
                SELECT pd.*, COALESCE(m.mode_name, 'Cash') AS mode_name
                FROM ipd_payment_details pd
                LEFT JOIN master_payment_modes m ON m.id = pd.payment_mode_id
                WHERE pd.payment_id IN ($in)
                ORDER BY pd.detail_id ASC
            ");
            $detSt->execute($payIds);
            foreach ($detSt->fetchAll(PDO::FETCH_ASSOC) as $dr) {
                $detailsByPayId[(int)$dr['payment_id']][] = $dr;
            }
        }

        $advancePaid = 0.0;
        $interimPaid = 0.0;
        $finalPaid = 0.0;
        $totalRefunded = 0.0;

        foreach ($payments as &$pay) {
            $pid = (int)$pay['payment_id'];
            $dets = $detailsByPayId[$pid] ?? [];
            $pay['details'] = $dets;
            $modeParts = [];
            foreach ($dets as $d) {
                $txt = strtoupper(trim((string)$d['mode_name'])) . ': ₹' . number_format((float)$d['amount'], 2);
                if (!empty($d['reference_no'])) {
                    $txt .= ' (Ref: ' . $d['reference_no'] . ')';
                }
                $modeParts[] = $txt;
            }
            $pay['mode_summary'] = !empty($modeParts) ? implode(' | ', $modeParts) : 'N/A';

            if ($pay['status'] === 'ACTIVE') {
                $amt = round((float)$pay['total_amount'], 2);
                switch ($pay['transaction_type']) {
                    case 'ADVANCE':
                        $advancePaid += $amt;
                        break;
                    case 'INTERIM_DEPOSIT':
                        $interimPaid += $amt;
                        break;
                    case 'FINAL_SETTLEMENT':
                        $finalPaid += $amt;
                        break;
                    case 'REFUND':
                        $totalRefunded += $amt;
                        break;
                }
            }
        }
        unset($pay);

        $totalPaid = round($advancePaid + $interimPaid + $finalPaid, 2);
        $totalRefunded = round($totalRefunded, 2);
        $netPaid = round($totalPaid - $totalRefunded, 2);
        $rawBalance = round($netCharges - $netPaid - $tpaPreauth, 2);

        return [
            'gross_charges' => $grossCharges,
            'discount_data' => $discountData,
            'discount_amount' => $discountAmount,
            'net_charges' => $netCharges,
            'bill_meta' => $billMeta,
            'tpa_preauth' => $tpaPreauth,
            'payments' => $payments,
            'advance_paid' => round($advancePaid, 2),
            'interim_paid' => round($interimPaid, 2),
            'final_paid' => round($finalPaid, 2),
            'total_paid' => $totalPaid,
            'total_refunded' => $totalRefunded,
            'net_paid' => $netPaid,
            'raw_balance' => $rawBalance,
            'balance_payable' => max(0.0, $rawBalance),
            'refundable_amount' => $rawBalance < 0 ? abs($rawBalance) : 0.0,
        ];
    }
}

if (!function_exists('his_ipd_charge_heads')) {
    function his_ipd_charge_heads(): array
    {
        return [
            'ROOM' => 'Bed / Room Rent',
            'NURSING' => 'Nursing Care',
            'OXYGEN' => 'Oxygen (O2) / Gases',
            'MONITOR' => 'Monitor / Ventilator',
            'DOCTOR' => 'Doctor / Consultation',
            'PROCEDURE' => 'Procedure / OT',
            'CONSUMABLES' => 'Consumables / Dressing',
            'LAB' => 'Pathology / Lab',
            'RADIOLOGY' => 'Radiology',
            'PHARMACY' => 'Pharmacy',
            'MANUAL' => 'General / Other',
        ];
    }
}

if (!function_exists('his_resolve_ipd_charge_rate')) {
    function his_resolve_ipd_charge_rate(
        PDO $pdo,
        int $orgId,
        int $centerId,
        int $chargeId,
        int $roomCategoryId = 0,
        int $categoryId = 0,
        int $insuranceId = 0
    ): ?array {
        $cSt = $pdo->prepare("
            SELECT charge_id, charge_head, charge_name, unit_label, default_rate
            FROM ipd_charge_master
            WHERE charge_id = ? AND org_id = ? AND (center_id = ? OR center_id = 0) AND status = 1
            LIMIT 1
        ");
        $cSt->execute([$chargeId, $orgId, $centerId]);
        $item = $cSt->fetch(PDO::FETCH_ASSOC);
        if (!$item) {
            return null;
        }

        $tSt = $pdo->prepare("
            SELECT rate, room_category_id, category_id, insurance_id
            FROM ipd_charge_tariff_master
            WHERE org_id = ? AND (center_id = ? OR center_id = 0) AND charge_id = ? AND status = 1
              AND (room_category_id IS NULL OR room_category_id = 0 OR room_category_id = ?)
              AND (category_id IS NULL OR category_id = 0 OR category_id = ?)
              AND (insurance_id IS NULL OR insurance_id = 0 OR insurance_id = ?)
            ORDER BY
                ((CASE WHEN room_category_id IS NOT NULL AND room_category_id = ? THEN 4 ELSE 0 END)
               + (CASE WHEN category_id IS NOT NULL AND category_id = ? THEN 2 ELSE 0 END)
               + (CASE WHEN insurance_id IS NOT NULL AND insurance_id = ? THEN 1 ELSE 0 END)) DESC,
                tariff_id DESC
            LIMIT 1
        ");
        $tSt->execute([
            $orgId, $centerId, $chargeId,
            $roomCategoryId, $categoryId, $insuranceId,
            $roomCategoryId, $categoryId, $insuranceId,
        ]);
        $tariff = $tSt->fetch(PDO::FETCH_ASSOC);

        $rate = $tariff ? round((float)$tariff['rate'], 2) : round((float)$item['default_rate'], 2);
        return [
            'charge_id' => (int)$item['charge_id'],
            'charge_head' => (string)$item['charge_head'],
            'charge_name' => (string)$item['charge_name'],
            'unit_label' => (string)$item['unit_label'],
            'rate' => $rate,
            'source' => $tariff ? 'Tariff Master' : 'Default Rate',
        ];
    }
}

if (!function_exists('his_resolve_ipd_service_rate')) {
    function his_resolve_ipd_service_rate(
        PDO $pdo,
        int $orgId,
        int $centerId,
        int $serviceId,
        int $roomCategoryId = 0,
        int $categoryId = 0,
        int $insuranceId = 0,
        int $roomId = 0
    ): ?array {
        $sSt = $pdo->prepare("
            SELECT id, service_name
            FROM master_doctor_services
            WHERE id = ? AND org_id = ? AND status = 1
            LIMIT 1
        ");
        $sSt->execute([$serviceId, $orgId]);
        $srv = $sSt->fetch(PDO::FETCH_ASSOC);
        if (!$srv) {
            return null;
        }

        $tSt = $pdo->prepare("
            SELECT rate, charge_head, unit_label, room_category_id, room_id, category_id, insurance_id
            FROM ipd_charge_tariff_master
            WHERE org_id = ? AND (center_id = ? OR center_id = 0) AND service_id = ? AND status = 1
              AND (room_id IS NULL OR room_id = 0 OR room_id = ?)
              AND (room_category_id IS NULL OR room_category_id = 0 OR room_category_id = ?)
              AND (category_id IS NULL OR category_id = 0 OR category_id = ?)
              AND (insurance_id IS NULL OR insurance_id = 0 OR insurance_id = ?)
            ORDER BY
                ((CASE WHEN room_id IS NOT NULL AND room_id = ? THEN 8 ELSE 0 END)
               + (CASE WHEN room_category_id IS NOT NULL AND room_category_id = ? THEN 4 ELSE 0 END)
               + (CASE WHEN category_id IS NOT NULL AND category_id = ? THEN 2 ELSE 0 END)
               + (CASE WHEN insurance_id IS NOT NULL AND insurance_id = ? THEN 1 ELSE 0 END)) DESC,
                tariff_id DESC
            LIMIT 1
        ");
        $tSt->execute([
            $orgId, $centerId, $serviceId,
            $roomId, $roomCategoryId, $categoryId, $insuranceId,
            $roomId, $roomCategoryId, $categoryId, $insuranceId,
        ]);
        $tariff = $tSt->fetch(PDO::FETCH_ASSOC);

        // Fallback when admission has no category assigned (category_id = 0/NULL) or
        // when no exact category/insurance match was found: pick the closest active
        // room/wildcard tariff rather than defaulting straight to Rs. 0.00.
        if (!$tariff) {
            $fbSql = "
                SELECT rate, charge_head, unit_label, room_category_id, room_id, category_id, insurance_id
                FROM ipd_charge_tariff_master
                WHERE org_id = ? AND (center_id = ? OR center_id = 0) AND service_id = ? AND status = 1
                  AND (room_id IS NULL OR room_id = 0 OR room_id = ?)
                  AND (room_category_id IS NULL OR room_category_id = 0 OR room_category_id = ?)
            ";
            $fbParams = [$orgId, $centerId, $serviceId, $roomId, $roomCategoryId];
            if ($categoryId > 0) {
                $fbSql .= " AND (category_id IS NULL OR category_id = 0 OR category_id = ?)";
                $fbParams[] = $categoryId;
            }
            $fbSql .= "
                ORDER BY
                    ((CASE WHEN room_id IS NOT NULL AND room_id = ? THEN 16 ELSE 0 END)
                   + (CASE WHEN room_category_id IS NOT NULL AND room_category_id = ? THEN 8 ELSE 0 END)
                   + (CASE WHEN insurance_id IS NULL OR insurance_id = 0 THEN 4 WHEN insurance_id = ? THEN 2 ELSE 0 END)
                   + (CASE WHEN category_id IS NULL OR category_id = 0 THEN 2 WHEN category_id = ? THEN 1 ELSE 0 END)) DESC,
                    tariff_id DESC
                LIMIT 1
            ";
            $fbParams[] = $roomId;
            $fbParams[] = $roomCategoryId;
            $fbParams[] = $insuranceId;
            $fbParams[] = $categoryId;

            $fbSt = $pdo->prepare($fbSql);
            $fbSt->execute($fbParams);
            $tariff = $fbSt->fetch(PDO::FETCH_ASSOC);
        }

        $uName = strtoupper((string)$srv['service_name']);
        $inferredHead = 'MANUAL';
        if (strpos($uName, 'ROOM') !== false || strpos($uName, 'BED') !== false || strpos($uName, 'WARD') !== false) {
            $inferredHead = 'ROOM';
        } elseif (strpos($uName, 'NURS') !== false) {
            $inferredHead = 'NURSING';
        } elseif (strpos($uName, 'O2') !== false || strpos($uName, 'OXYGEN') !== false) {
            $inferredHead = 'OXYGEN';
        } elseif (strpos($uName, 'MONITOR') !== false || strpos($uName, 'VENTILATOR') !== false) {
            $inferredHead = 'MONITOR';
        } elseif (strpos($uName, 'CONSUM') !== false || strpos($uName, 'DRESS') !== false) {
            $inferredHead = 'CONSUMABLES';
        } elseif (strpos($uName, 'ICU') !== false || strpos($uName, 'VISIT') !== false || strpos($uName, 'CONSULT') !== false || strpos($uName, 'IPD') !== false) {
            $inferredHead = 'DOCTOR';
        }

        return [
            'charge_id' => 0,
            'service_id' => (int)$srv['id'],
            'charge_head' => $tariff ? (string)($tariff['charge_head'] ?: $inferredHead) : $inferredHead,
            'charge_name' => (string)$srv['service_name'],
            'unit_label' => $tariff ? (string)($tariff['unit_label'] ?: 'day') : 'day',
            'rate' => $tariff ? round((float)$tariff['rate'], 2) : 0.0,
            'has_tariff' => (bool)$tariff,
            'source' => $tariff ? 'IPD Tariff Master' : 'Service Catalog',
        ];
    }
}

if (!function_exists('his_fetch_patient_ipd_charges_catalog')) {
    function his_fetch_patient_ipd_charges_catalog(
        PDO $pdo,
        int $orgId,
        int $centerId,
        int $roomCategoryId = 0,
        int $categoryId = 0,
        int $insuranceId = 0,
        int $roomId = 0
    ): array {
        $out = [];
        // 1. Primary source: Services Master (master_doctor_services) + IPD Tariff Master rates
        $st = $pdo->prepare("
            SELECT id, service_name
            FROM master_doctor_services
            WHERE org_id = ? AND status = 1
            ORDER BY service_name ASC
        ");
        $st->execute([$orgId]);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) ?: [] as $srv) {
            $res = his_resolve_ipd_service_rate(
                $pdo,
                $orgId,
                $centerId,
                (int)$srv['id'],
                $roomCategoryId,
                $categoryId,
                $insuranceId,
                $roomId
            );
            if ($res) {
                $out[] = $res;
            }
        }
        return $out;
    }
}

if (!function_exists('his_ensure_default_ipd_units')) {
    function his_ensure_default_ipd_units(PDO $pdo, int $orgId, int $centerId, int $userId = 0): void
    {
        his_ensure_ipd_financial_schema($pdo);
        $countStmt = $pdo->prepare("SELECT COUNT(*) FROM master_ipd_units WHERE org_id = ? AND center_id = ?");
        $countStmt->execute([$orgId, $centerId]);
        if ((int)$countStmt->fetchColumn() > 0) {
            return;
        }

        $defaults = ['DAY', 'HOUR', 'SHIFT', 'VISIT', 'UNIT', 'BED DAY', 'CYCLE', 'SESSION', 'TEST', 'PROCEDURE', 'BOTTLE', 'PACK'];
        try {
            $usedStmt = $pdo->prepare("
                SELECT DISTINCT UPPER(TRIM(unit_label)) AS u
                FROM ipd_charge_tariff_master
                WHERE org_id = ? AND center_id = ? AND unit_label IS NOT NULL AND TRIM(unit_label) != ''
            ");
            $usedStmt->execute([$orgId, $centerId]);
            foreach ($usedStmt->fetchAll(PDO::FETCH_COLUMN) as $existingUnit) {
                $clean = strtoupper(trim((string)$existingUnit));
                if ($clean !== '' && !in_array($clean, $defaults, true)) {
                    $defaults[] = $clean;
                }
            }
        } catch (Throwable $ignored) {}

        $ins = $pdo->prepare("
            INSERT IGNORE INTO master_ipd_units (org_id, center_id, unit_name, status, created_by)
            VALUES (?, ?, ?, 1, ?)
        ");
        foreach ($defaults as $unitName) {
            $ins->execute([$orgId, $centerId, $unitName, $userId > 0 ? $userId : null]);
        }
    }
}

if (!function_exists('his_fetch_ipd_units')) {
    function his_fetch_ipd_units(PDO $pdo, int $orgId, int $centerId, bool $activeOnly = true, int $userId = 0): array
    {
        his_ensure_default_ipd_units($pdo, $orgId, $centerId, $userId);
        $sql = "SELECT id, unit_name, status FROM master_ipd_units WHERE org_id = ? AND center_id = ?";
        if ($activeOnly) {
            $sql .= " AND status = 1";
        }
        $sql .= " ORDER BY unit_name ASC";
        $st = $pdo->prepare($sql);
        $st->execute([$orgId, $centerId]);
        return $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
    }
}

if (!function_exists('his_resolve_doctor_ipd_rate')) {
    function his_resolve_doctor_ipd_rate(
        PDO $pdo,
        int $orgId,
        int $centerId,
        int $doctorId,
        int $serviceId,
        int $categoryId = 0,
        int $insuranceId = 0
    ): ?array {
        if ($doctorId <= 0 || $serviceId <= 0) {
            return null;
        }
        $sSt = $pdo->prepare("
            SELECT id, service_name
            FROM master_doctor_services
            WHERE id = ? AND org_id = ? AND status = 1
            LIMIT 1
        ");
        $sSt->execute([$serviceId, $orgId]);
        $srv = $sSt->fetch(PDO::FETCH_ASSOC);
        if (!$srv) {
            return null;
        }

        $tSt = $pdo->prepare("
            SELECT dtm.rate, dtm.category_id, dtm.insurance_id
            FROM doctor_tariff_master dtm
            WHERE dtm.org_id = ? AND (dtm.center_id = ? OR dtm.center_id = 0)
              AND dtm.doctor_id = ? AND dtm.service_id = ? AND dtm.status = 1
              AND (dtm.category_id IS NULL OR dtm.category_id = 0 OR dtm.category_id = ?)
              AND (dtm.insurance_id IS NULL OR dtm.insurance_id = 0 OR dtm.insurance_id = ?)
            ORDER BY
                ((CASE WHEN dtm.category_id IS NOT NULL AND dtm.category_id = ? THEN 4 ELSE 0 END)
               + (CASE WHEN dtm.insurance_id IS NOT NULL AND dtm.insurance_id = ? THEN 2 ELSE 0 END)) DESC,
                dtm.id DESC
            LIMIT 1
        ");
        $tSt->execute([$orgId, $centerId, $doctorId, $serviceId, $categoryId, $insuranceId, $categoryId, $insuranceId]);
        $tariff = $tSt->fetch(PDO::FETCH_ASSOC);

        if (!$tariff) {
            $fbSql = "
                SELECT dtm.rate, dtm.category_id, dtm.insurance_id
                FROM doctor_tariff_master dtm
                LEFT JOIN master_categories mc ON mc.id = dtm.category_id
                WHERE dtm.org_id = ? AND (dtm.center_id = ? OR dtm.center_id = 0)
                  AND dtm.doctor_id = ? AND dtm.service_id = ? AND dtm.status = 1
            ";
            $fbParams = [$orgId, $centerId, $doctorId, $serviceId];
            if ($categoryId > 0) {
                $fbSql .= " AND (dtm.category_id IS NULL OR dtm.category_id = 0 OR dtm.category_id = ?)";
                $fbParams[] = $categoryId;
            }
            $fbSql .= "
                ORDER BY
                    ((CASE WHEN dtm.category_id IS NOT NULL AND dtm.category_id = ? THEN 8 ELSE 0 END)
                   + (CASE WHEN UPPER(COALESCE(mc.category_name, '')) IN ('GENERAL', 'GEN') THEN 4 ELSE 0 END)
                   + (CASE WHEN dtm.insurance_id IS NULL OR dtm.insurance_id = 0 THEN 2 WHEN dtm.insurance_id = ? THEN 1 ELSE 0 END)) DESC,
                    dtm.id DESC
                LIMIT 1
            ";
            $fbParams[] = $categoryId;
            $fbParams[] = $insuranceId;
            $fbSt = $pdo->prepare($fbSql);
            $fbSt->execute($fbParams);
            $tariff = $fbSt->fetch(PDO::FETCH_ASSOC);
        }

        if (!$tariff || (float)$tariff['rate'] <= 0) {
            return null;
        }

        return [
            'doctor_id'    => $doctorId,
            'service_id'   => (int)$srv['id'],
            'charge_head'  => 'DOCTOR',
            'charge_name'  => (string)$srv['service_name'],
            'unit_label'   => 'visit',
            'rate'         => round((float)$tariff['rate'], 2),
            'has_tariff'   => true,
            'source'       => 'Doctor Tariff Master',
        ];
    }
}

if (!function_exists('his_fetch_patient_doctor_tariffs_map')) {
    function his_fetch_patient_doctor_tariffs_map(
        PDO $pdo,
        int $orgId,
        int $centerId,
        int $categoryId = 0,
        int $insuranceId = 0
    ): array {
        $pairsStmt = $pdo->prepare("
            SELECT DISTINCT dtm.doctor_id, dtm.service_id
            FROM doctor_tariff_master dtm
            WHERE dtm.org_id = ? AND (dtm.center_id = ? OR dtm.center_id = 0) AND dtm.status = 1
        ");
        $pairsStmt->execute([$orgId, $centerId]);
        $map = [];
        foreach ($pairsStmt->fetchAll(PDO::FETCH_ASSOC) ?: [] as $pair) {
            $docId = (int)$pair['doctor_id'];
            $srvId = (int)$pair['service_id'];
            $res = his_resolve_doctor_ipd_rate($pdo, $orgId, $centerId, $docId, $srvId, $categoryId, $insuranceId);
            if ($res && $res['rate'] > 0) {
                $map[$docId . '_' . $srvId] = $res;
            }
        }
        return $map;
    }
}

if (!function_exists('his_auto_generate_ipd_charges')) {
    function his_auto_generate_ipd_charges(
        PDO $pdo,
        int $orgId,
        int $centerId,
        int $ipdId,
        int $userId,
        bool $dryRun = false
    ): array {
        $admStmt = $pdo->prepare("
            SELECT a.ipd_id, a.patient_id, a.admission_date, a.discharge_date, a.doctor_id,
                   a.category_id, a.insurance_id, a.status,
                   b.room_id, r.category_id AS room_category_id,
                   rc.category_name AS room_category_name, r.room_no, b.bed_no
            FROM ipd_admissions a
            LEFT JOIN master_beds b ON b.id = a.bed_id
            LEFT JOIN master_rooms r ON r.id = b.room_id
            LEFT JOIN master_room_categories rc ON rc.id = r.category_id
            WHERE a.ipd_id = ? AND a.org_id = ? AND a.center_id = ?
            LIMIT 1
        ");
        $admStmt->execute([$ipdId, $orgId, $centerId]);
        $adm = $admStmt->fetch(PDO::FETCH_ASSOC);
        if (!$adm) {
            throw new RuntimeException('IPD admission not found.');
        }

        $roomCatId = (int)($adm['room_category_id'] ?? 0);
        $roomId    = (int)($adm['room_id'] ?? 0);
        $catId     = (int)($adm['category_id'] ?? 0);
        $insId     = (int)($adm['insurance_id'] ?? 0);
        $endTs     = !empty($adm['discharge_date']) ? strtotime((string)$adm['discharge_date']) : time();
        $startTs   = strtotime((string)$adm['admission_date']) ?: time();
        $stayDays  = max(1, (int)ceil(max(1, $endTs - $startTs) / 86400));

        $items = [];

        // 1. Bed / Room Rent based on stay_days
        $catalog = his_fetch_patient_ipd_charges_catalog($pdo, $orgId, $centerId, $roomCatId, $catId, $insId, $roomId);
        foreach ($catalog as $ci) {
            if ($ci['charge_head'] === 'ROOM' && (float)$ci['rate'] > 0) {
                $roomLabel = strtoupper(trim((string)$ci['charge_name']));
                if (!empty($adm['room_category_name'])) {
                    $roomLabel .= ' (' . strtoupper(trim((string)$adm['room_category_name'])) . ')';
                }
                $items[] = [
                    'source_module' => 'AUTO_BED_RENT',
                    'source_ref_id' => 1,
                    'service_id'    => (int)$ci['service_id'],
                    'charge_head'   => 'ROOM',
                    'particulars'   => $roomLabel,
                    'quantity'      => $stayDays,
                    'unit_label'    => (string)($ci['unit_label'] ?: 'day'),
                    'rate'          => round((float)$ci['rate'], 2),
                    'amount'        => round($stayDays * (float)$ci['rate'], 2),
                ];
                break;
            }
        }

        // 2. Doctor Visit Charges per ward round count grouped by doctor
        $roundsStmt = $pdo->prepare("
            SELECT wr.doctor_id, d.full_name AS doctor_name, COUNT(*) AS visit_count
            FROM ipd_ward_rounds wr
            INNER JOIN master_doctors d ON d.id = wr.doctor_id
            WHERE wr.org_id = ? AND wr.center_id = ? AND wr.ipd_id = ?
            GROUP BY wr.doctor_id, d.full_name
            ORDER BY visit_count DESC, d.full_name ASC
        ");
        $roundsStmt->execute([$orgId, $centerId, $ipdId]);
        $roundGroups = $roundsStmt->fetchAll(PDO::FETCH_ASSOC) ?: [];

        if (!empty($roundGroups)) {
            $srvListStmt = $pdo->prepare("
                SELECT id, service_name
                FROM master_doctor_services
                WHERE org_id = ? AND status = 1
                ORDER BY
                    (CASE
                        WHEN UPPER(service_name) = 'VISIT CHARGES' THEN 1
                        WHEN UPPER(service_name) LIKE '%VISIT%' THEN 2
                        WHEN UPPER(service_name) LIKE '%ROUND%' THEN 3
                        ELSE 4
                    END), id ASC
            ");
            $srvListStmt->execute([$orgId]);
            $candidateServices = $srvListStmt->fetchAll(PDO::FETCH_ASSOC) ?: [];

            foreach ($roundGroups as $rg) {
                $docId = (int)$rg['doctor_id'];
                $visitCount = max(1, (int)$rg['visit_count']);
                $docResolved = null;
                foreach ($candidateServices as $cs) {
                    $uSrv = strtoupper((string)$cs['service_name']);
                    if (strpos($uSrv, 'VISIT') === false && strpos($uSrv, 'ROUND') === false && strpos($uSrv, 'CONSULT') === false) {
                        continue;
                    }
                    $try = his_resolve_doctor_ipd_rate($pdo, $orgId, $centerId, $docId, (int)$cs['id'], $catId, $insId);
                    if ($try && $try['rate'] > 0) {
                        $docResolved = $try;
                        break;
                    }
                }
                if ($docResolved) {
                    $docName = preg_replace('/^DR\.?\s*/i', '', trim((string)$rg['doctor_name']));
                    $items[] = [
                        'source_module' => 'AUTO_DOC_VISIT',
                        'source_ref_id' => $docId,
                        'service_id'    => (int)$docResolved['service_id'],
                        'charge_head'   => 'DOCTOR',
                        'particulars'   => strtoupper(trim((string)$docResolved['charge_name']) . ' (DR. ' . $docName . ')'),
                        'quantity'      => $visitCount,
                        'unit_label'    => 'visit',
                        'rate'          => round((float)$docResolved['rate'], 2),
                        'amount'        => round($visitCount * (float)$docResolved['rate'], 2),
                    ];
                }
            }
        }

        if ($dryRun) {
            return ['items' => $items, 'applied' => 0];
        }

        if (empty($items)) {
            return ['items' => [], 'applied' => 0];
        }

        if ((int)$adm['status'] !== 1) {
            throw new RuntimeException('Cannot auto-generate charges on an already finalized/discharged bill.');
        }

        $nowDt = date('Y-m-d H:i:s');
        $applied = 0;

        $chkStmt = $pdo->prepare("
            SELECT id, quantity, rate, amount
            FROM ipd_billing_services
            WHERE org_id = ? AND center_id = ? AND ipd_id = ? AND source_module = ? AND source_ref_id = ?
            LIMIT 1
        ");
        $insStmt = $pdo->prepare("
            INSERT INTO ipd_billing_services
                (org_id, center_id, ipd_id, service_id, charge_head, source_module, source_ref_id, particulars, service_date, quantity, unit_label, rate, amount, status, created_by)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 1, ?)
        ");
        $updStmt = $pdo->prepare("
            UPDATE ipd_billing_services
            SET service_id = ?, charge_head = ?, particulars = ?, quantity = ?, unit_label = ?, rate = ?, amount = ?, status = 1
            WHERE id = ?
        ");

        foreach ($items as $it) {
            $chkStmt->execute([$orgId, $centerId, $ipdId, $it['source_module'], $it['source_ref_id']]);
            $existing = $chkStmt->fetch(PDO::FETCH_ASSOC);
            if ($existing) {
                if ((int)$existing['quantity'] !== (int)$it['quantity'] || abs((float)$existing['rate'] - (float)$it['rate']) > 0.01) {
                    $updStmt->execute([
                        $it['service_id'], $it['charge_head'], $it['particulars'],
                        $it['quantity'], $it['unit_label'], $it['rate'], $it['amount'],
                        (int)$existing['id']
                    ]);
                    $applied++;
                }
            } else {
                $insStmt->execute([
                    $orgId, $centerId, $ipdId, $it['service_id'], $it['charge_head'],
                    $it['source_module'], $it['source_ref_id'], $it['particulars'],
                    $nowDt, $it['quantity'], $it['unit_label'], $it['rate'], $it['amount'], $userId
                ]);
                $applied++;
            }
        }

        his_ensure_ipd_bill_header($pdo, $orgId, $centerId, $ipdId, $userId);
        his_recalc_ipd_discount($pdo, $orgId, $centerId, $ipdId);

        return ['items' => $items, 'applied' => $applied];
    }
}

if (!function_exists('his_get_ipd_daily_ledger')) {
    function his_get_ipd_daily_ledger(PDO $pdo, int $orgId, int $centerId, int $ipdId): array
    {
        $byDate = [];

        $cSt = $pdo->prepare("
            SELECT DATE(bs.service_date) AS tx_day,
                   COALESCE(NULLIF(TRIM(bs.particulars), ''), mds.service_name, bs.charge_head) AS label,
                   bs.charge_head,
                   bs.quantity,
                   bs.unit_label,
                   bs.amount
            FROM ipd_billing_services bs
            LEFT JOIN master_doctor_services mds ON mds.id = bs.service_id
            WHERE bs.org_id = ? AND bs.center_id = ? AND bs.ipd_id = ? AND bs.status = 1
            ORDER BY bs.service_date ASC, bs.id ASC
        ");
        $cSt->execute([$orgId, $centerId, $ipdId]);
        foreach ($cSt->fetchAll(PDO::FETCH_ASSOC) as $cr) {
            $d = (string)$cr['tx_day'];
            if (!isset($byDate[$d])) {
                $byDate[$d] = [
                    'date' => $d,
                    'charges_total' => 0.0,
                    'charge_items' => [],
                    'advance_total' => 0.0,
                    'settlement_total' => 0.0,
                    'refund_total' => 0.0,
                    'receipts' => [],
                ];
            }
            $amt = round((float)$cr['amount'], 2);
            $byDate[$d]['charges_total'] += $amt;
            $byDate[$d]['charge_items'][] = trim((string)$cr['label']) . ' (₹' . number_format($amt, 2) . ')';
        }

        $pSt = $pdo->prepare("
            SELECT DATE(payment_date) AS tx_day, receipt_no, transaction_type, total_amount
            FROM ipd_payments
            WHERE org_id = ? AND center_id = ? AND ipd_id = ? AND status = 'ACTIVE'
            ORDER BY payment_date ASC, payment_id ASC
        ");
        $pSt->execute([$orgId, $centerId, $ipdId]);
        foreach ($pSt->fetchAll(PDO::FETCH_ASSOC) as $pr) {
            $d = (string)$pr['tx_day'];
            if (!isset($byDate[$d])) {
                $byDate[$d] = [
                    'date' => $d,
                    'charges_total' => 0.0,
                    'charge_items' => [],
                    'advance_total' => 0.0,
                    'settlement_total' => 0.0,
                    'refund_total' => 0.0,
                    'receipts' => [],
                ];
            }
            $amt = round((float)$pr['total_amount'], 2);
            $t = strtoupper((string)$pr['transaction_type']);
            if ($t === 'REFUND') {
                $byDate[$d]['refund_total'] += $amt;
            } elseif ($t === 'FINAL_SETTLEMENT') {
                $byDate[$d]['settlement_total'] += $amt;
            } else {
                $byDate[$d]['advance_total'] += $amt;
            }
            $byDate[$d]['receipts'][] = (string)$pr['receipt_no'] . ' (' . his_ipd_tx_type_label($t) . ': ₹' . number_format($amt, 2) . ')';
        }

        if (empty($byDate)) {
            return [];
        }
        ksort($byDate);

        $ledger = [];
        $dayNo = 0;
        $runCharges = 0.0;
        $runPaid = 0.0;
        foreach ($byDate as $d => $row) {
            $dayNo++;
            $chargesTotal = round($row['charges_total'], 2);
            $paidDay = round($row['advance_total'] + $row['settlement_total'], 2);
            $refundDay = round($row['refund_total'], 2);
            $netPaidDay = round($paidDay - $refundDay, 2);
            $runCharges = round($runCharges + $chargesTotal, 2);
            $runPaid = round($runPaid + $netPaidDay, 2);
            $ledger[] = [
                'day_no' => $dayNo,
                'date' => $d,
                'charges_total' => $chargesTotal,
                'charge_items' => $row['charge_items'],
                'advance_total' => round($row['advance_total'], 2),
                'settlement_total' => round($row['settlement_total'], 2),
                'refund_total' => $refundDay,
                'net_paid_day' => $netPaidDay,
                'receipts' => $row['receipts'],
                'running_charges' => $runCharges,
                'running_paid' => $runPaid,
                'running_balance' => round($runCharges - $runPaid, 2),
            ];
        }
        return $ledger;
    }
}

if (!function_exists('his_get_ipd_charge_head_totals')) {
    function his_get_ipd_charge_head_totals(PDO $pdo, int $orgId, int $centerId, int $ipdId): array
    {
        $st = $pdo->prepare("
            SELECT charge_head, COUNT(*) AS item_count, COALESCE(SUM(amount), 0) AS total_amount
            FROM ipd_billing_services
            WHERE org_id = ? AND center_id = ? AND ipd_id = ? AND status = 1
            GROUP BY charge_head
            ORDER BY total_amount DESC
        ");
        $st->execute([$orgId, $centerId, $ipdId]);
        $labels = his_ipd_charge_heads();
        $out = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $head = strtoupper((string)$r['charge_head']);
            $out[] = [
                'charge_head' => $head,
                'label' => $labels[$head] ?? $head,
                'item_count' => (int)$r['item_count'],
                'total_amount' => round((float)$r['total_amount'], 2),
            ];
        }
        return $out;
    }
}

if (!function_exists('his_ensure_default_ipd_units')) {
    function his_ensure_default_ipd_units(PDO $pdo, int $orgId, int $centerId, int $userId = 0): void
    {
        his_ensure_ipd_financial_schema($pdo);
        $countStmt = $pdo->prepare("SELECT COUNT(*) FROM master_ipd_units WHERE org_id = ? AND center_id = ?");
        $countStmt->execute([$orgId, $centerId]);
        if ((int)$countStmt->fetchColumn() > 0) {
            return;
        }

        $defaults = ['DAY', 'HOUR', 'SHIFT', 'VISIT', 'UNIT', 'BED DAY', 'CYCLE', 'SESSION', 'TEST', 'PROCEDURE', 'BOTTLE', 'PACK'];
        try {
            $usedStmt = $pdo->prepare("
                SELECT DISTINCT UPPER(TRIM(unit_label)) AS u
                FROM ipd_charge_tariff_master
                WHERE org_id = ? AND center_id = ? AND unit_label IS NOT NULL AND TRIM(unit_label) != ''
            ");
            $usedStmt->execute([$orgId, $centerId]);
            foreach ($usedStmt->fetchAll(PDO::FETCH_COLUMN) as $existingUnit) {
                $clean = strtoupper(trim((string)$existingUnit));
                if ($clean !== '' && !in_array($clean, $defaults, true)) {
                    $defaults[] = $clean;
                }
            }
        } catch (Throwable $ignored) {}

        $ins = $pdo->prepare("
            INSERT IGNORE INTO master_ipd_units (org_id, center_id, unit_name, status, created_by)
            VALUES (?, ?, ?, 1, ?)
        ");
        foreach ($defaults as $unitName) {
            $ins->execute([$orgId, $centerId, $unitName, $userId > 0 ? $userId : null]);
        }
    }
}

if (!function_exists('his_fetch_ipd_units')) {
    function his_fetch_ipd_units(PDO $pdo, int $orgId, int $centerId, bool $activeOnly = true, int $userId = 0): array
    {
        his_ensure_default_ipd_units($pdo, $orgId, $centerId, $userId);
        $sql = "SELECT id, unit_name, status FROM master_ipd_units WHERE org_id = ? AND center_id = ?";
        if ($activeOnly) {
            $sql .= " AND status = 1";
        }
        $sql .= " ORDER BY unit_name ASC";
        $st = $pdo->prepare($sql);
        $st->execute([$orgId, $centerId]);
        return $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
    }
}
