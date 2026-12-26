<?php
/**
 * config/discharge_template_helper.php
 * Shared schema bootstrap and query helpers for customizable IPD Discharge Summary templates.
 */

if (!function_exists('his_discharge_standard_sections')) {
    function his_discharge_standard_sections(): array
    {
        return [
            'final_diagnosis'     => 'Final Diagnosis',
            'clinical_findings'   => 'Clinical Findings (On Admission)',
            'course_in_hospital'  => 'Course in Hospital',
            'discharge_advice'    => 'Discharge Advice / Diet',
            'discharge_condition' => 'Discharge Condition',
            'follow_up_date'      => 'Follow-up Date',
            'medications'         => 'Discharge Medications',
            'billing_summary'     => 'Billing Summary',
            'signatures'          => 'Print Signatures',
        ];
    }
}

if (!function_exists('his_discharge_default_visible_sections')) {
    function his_discharge_default_visible_sections(): array
    {
        $out = [];
        foreach (array_keys(his_discharge_standard_sections()) as $key) {
            $out[$key] = true;
        }
        return $out;
    }
}

if (!function_exists('his_ensure_discharge_template_schema')) {
    function his_ensure_discharge_template_schema(PDO $pdo): void
    {
        static $done = false;
        if ($done) {
            return;
        }
        $done = true;

        $pdo->exec("
            CREATE TABLE IF NOT EXISTS discharge_template_master (
                template_id INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
                org_id INT NOT NULL DEFAULT 1,
                center_id INT NOT NULL DEFAULT 1,
                template_name VARCHAR(150) NOT NULL,
                department_id INT NULL DEFAULT NULL,
                doctor_id INT NULL DEFAULT NULL,
                document_title VARCHAR(200) NOT NULL DEFAULT 'CLINICAL DISCHARGE SUMMARY',
                header_subtitle VARCHAR(255) NULL DEFAULT NULL,
                layout_style VARCHAR(40) NOT NULL DEFAULT 'clinical_grid',
                default_final_diagnosis TEXT NULL,
                default_clinical_findings TEXT NULL,
                default_course_in_hospital TEXT NULL,
                default_discharge_condition VARCHAR(100) NULL DEFAULT 'Stable/Cured',
                default_discharge_advice TEXT NULL,
                default_follow_up_days INT NOT NULL DEFAULT 0,
                visible_sections_json TEXT NULL,
                custom_fields_schema LONGTEXT NULL,
                default_medications_json LONGTEXT NULL,
                signature_labels_json TEXT NULL,
                footer_note TEXT NULL,
                status TINYINT(1) NOT NULL DEFAULT 1,
                created_by INT NULL DEFAULT NULL,
                created_at TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                KEY idx_dtm_org_center_status (org_id, center_id, status),
                KEY idx_dtm_dept (department_id),
                KEY idx_dtm_doc (doctor_id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
        ");

        $cols = $pdo->query("
            SELECT COLUMN_NAME
            FROM INFORMATION_SCHEMA.COLUMNS
            WHERE TABLE_SCHEMA = DATABASE()
              AND TABLE_NAME = 'ipd_discharge_summary'
        ")->fetchAll(PDO::FETCH_COLUMN) ?: [];

        if (!in_array('template_id', $cols, true)) {
            $pdo->exec("ALTER TABLE ipd_discharge_summary ADD COLUMN template_id INT NULL DEFAULT NULL AFTER doctor_id");
        }
        if (!in_array('custom_fields_json', $cols, true)) {
            $pdo->exec("ALTER TABLE ipd_discharge_summary ADD COLUMN custom_fields_json LONGTEXT NULL AFTER discharge_medications_json");
        }

        $tplCols = $pdo->query("
            SELECT COLUMN_NAME
            FROM INFORMATION_SCHEMA.COLUMNS
            WHERE TABLE_SCHEMA = DATABASE()
              AND TABLE_NAME = 'discharge_template_master'
        ")->fetchAll(PDO::FETCH_COLUMN) ?: [];

        if (!in_array('header_subtitle', $tplCols, true)) {
            $pdo->exec("ALTER TABLE discharge_template_master ADD COLUMN header_subtitle VARCHAR(255) NULL DEFAULT NULL AFTER document_title");
        }
        if (!in_array('layout_style', $tplCols, true)) {
            $pdo->exec("ALTER TABLE discharge_template_master ADD COLUMN layout_style VARCHAR(40) NOT NULL DEFAULT 'clinical_grid' AFTER header_subtitle");
        }
        if (!in_array('signature_labels_json', $tplCols, true)) {
            $pdo->exec("ALTER TABLE discharge_template_master ADD COLUMN signature_labels_json TEXT NULL AFTER default_medications_json");
        }
    }
}

if (!function_exists('his_decode_discharge_template')) {
    function his_decode_discharge_template(array $row): array
    {
        $defaults = his_discharge_default_visible_sections();
        $vis = json_decode((string)($row['visible_sections_json'] ?? '{}'), true);
        if (!is_array($vis)) {
            $vis = [];
        }
        $mergedVis = [];
        foreach ($defaults as $k => $v) {
            $mergedVis[$k] = array_key_exists($k, $vis) ? (bool)$vis[$k] : $v;
        }

        $customFields = json_decode((string)($row['custom_fields_schema'] ?? '[]'), true);
        if (!is_array($customFields)) {
            $customFields = [];
        }

        $meds = json_decode((string)($row['default_medications_json'] ?? '[]'), true);
        if (!is_array($meds)) {
            $meds = [];
        }

        $sigLabels = json_decode((string)($row['signature_labels_json'] ?? '[]'), true);
        if (!is_array($sigLabels) || empty($sigLabels)) {
            $sigLabels = ["DOCTOR'S SIGNATURE", "PATIENT / RELATIVE SIGNATURE"];
        }

        return [
            'template_id'                => (int)($row['template_id'] ?? 0),
            'template_name'              => (string)($row['template_name'] ?? ''),
            'department_id'              => !empty($row['department_id']) ? (int)$row['department_id'] : null,
            'doctor_id'                  => !empty($row['doctor_id']) ? (int)$row['doctor_id'] : null,
            'document_title'             => trim((string)($row['document_title'] ?? '')) ?: 'CLINICAL DISCHARGE SUMMARY',
            'header_subtitle'            => trim((string)($row['header_subtitle'] ?? '')),
            'layout_style'               => trim((string)($row['layout_style'] ?? '')) ?: 'clinical_grid',
            'default_final_diagnosis'    => (string)($row['default_final_diagnosis'] ?? ''),
            'default_clinical_findings'  => (string)($row['default_clinical_findings'] ?? ''),
            'default_course_in_hospital' => (string)($row['default_course_in_hospital'] ?? ''),
            'default_discharge_condition'=> trim((string)($row['default_discharge_condition'] ?? '')) ?: 'Stable/Cured',
            'default_discharge_advice'   => (string)($row['default_discharge_advice'] ?? ''),
            'default_follow_up_days'     => (int)($row['default_follow_up_days'] ?? 0),
            'visible_sections'           => $mergedVis,
            'custom_fields_schema'       => $customFields,
            'default_medications'        => $meds,
            'signature_labels'           => array_values($sigLabels),
            'footer_note'                => (string)($row['footer_note'] ?? ''),
            'status'                     => (int)($row['status'] ?? 1),
        ];
    }
}

if (!function_exists('his_match_discharge_template_id')) {
    function his_match_discharge_template_id(PDO $pdo, int $orgId, int $centerId, int $doctorId, int $departmentId): int
    {
        try {
            $stmt = $pdo->prepare("
                SELECT template_id
                FROM discharge_template_master
                WHERE org_id = ?
                  AND (center_id = ? OR center_id = 0 OR center_id IS NULL)
                  AND status = 1
                  AND (
                        (? > 0 AND doctor_id = ?)
                     OR (? > 0 AND department_id = ? AND (doctor_id IS NULL OR doctor_id = 0))
                     OR ((doctor_id IS NULL OR doctor_id = 0) AND (department_id IS NULL OR department_id = 0))
                  )
                ORDER BY
                    CASE
                        WHEN (? > 0 AND doctor_id = ?) THEN 1
                        WHEN (? > 0 AND department_id = ? AND (doctor_id IS NULL OR doctor_id = 0)) THEN 2
                        ELSE 3
                    END ASC,
                    template_id DESC
                LIMIT 1
            ");
            $stmt->execute([
                $orgId, $centerId,
                $doctorId, $doctorId,
                $departmentId, $departmentId,
                $doctorId, $doctorId,
                $departmentId, $departmentId,
            ]);
            return (int)($stmt->fetchColumn() ?: 0);
        } catch (Throwable $e) {
            return 0;
        }
    }
}

if (!function_exists('his_fetch_active_medicines')) {
    function his_fetch_active_medicines(PDO $pdo, int $orgId, int $centerId): array
    {
        try {
            $st = $pdo->prepare("
                SELECT mm.id,
                       mm.medicine_name,
                       mm.generic_name,
                       mm.strength,
                       mm.default_qty,
                       mm.dosage_form,
                       mu.unit_name,
                       fm.frequency_name,
                       fm.frequency_code,
                       md.duration_name
                FROM master_medicines mm
                LEFT JOIN master_units mu ON mu.id = mm.unit_id
                LEFT JOIN frequency_master fm ON fm.id = mm.frequency_id
                LEFT JOIN master_durations md ON md.id = mm.default_duration_id
                WHERE mm.org_id = ?
                  AND (mm.center_id = ? OR mm.center_id = 0 OR mm.center_id IS NULL)
                  AND mm.status = 1
                ORDER BY mm.medicine_name ASC
            ");
            $st->execute([$orgId, $centerId]);
            $rows = $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
            foreach ($rows as &$r) {
                $parts = [];
                $strength = trim((string)($r['strength'] ?? ''));
                $qty = trim((string)($r['default_qty'] ?? ''));
                $unit = trim((string)($r['unit_name'] ?? ''));
                $form = trim((string)($r['dosage_form'] ?? ''));
                if ($strength !== '') $parts[] = $strength;
                if ($qty !== '' && $qty !== '0') $parts[] = $qty . ($unit !== '' ? ' ' . $unit : '');
                elseif ($unit !== '') $parts[] = $unit;
                elseif ($form !== '') $parts[] = $form;
                $r['dose_display'] = strtoupper(trim(implode(' / ', $parts)));
            }
            return $rows;
        } catch (Throwable $e) {
            return [];
        }
    }
}

if (!function_exists('his_fetch_med_submasters')) {
    function his_fetch_med_submasters(PDO $pdo, int $orgId, int $centerId): array
    {
        $out = ['frequencies' => [], 'durations' => [], 'units' => []];
        try {
            $st = $pdo->prepare("
                SELECT id, frequency_name, frequency_code
                FROM frequency_master
                WHERE org_id = ? AND (center_id = ? OR center_id = 0 OR center_id IS NULL) AND status = 1
                ORDER BY frequency_name ASC
            ");
            $st->execute([$orgId, $centerId]);
            $out['frequencies'] = $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
        } catch (Throwable $e) {}

        try {
            $st = $pdo->prepare("
                SELECT id, duration_name
                FROM master_durations
                WHERE org_id = ? AND (center_id = ? OR center_id = 0 OR center_id IS NULL) AND status = 1
                ORDER BY duration_name ASC
            ");
            $st->execute([$orgId, $centerId]);
            $out['durations'] = $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
        } catch (Throwable $e) {}

        try {
            $st = $pdo->prepare("
                SELECT id, unit_name
                FROM master_units
                WHERE org_id = ? AND (center_id = ? OR center_id = 0 OR center_id IS NULL) AND status = 1
                ORDER BY unit_name ASC
            ");
            $st->execute([$orgId, $centerId]);
            $out['units'] = $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
        } catch (Throwable $e) {}

        return $out;
    }
}


