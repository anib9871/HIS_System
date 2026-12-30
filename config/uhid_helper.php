<?php
/**
 * config/uhid_helper.php
 * Centralized UHID & Financial Year code generation based on Organization Mnemonic,
 * Center Code, Financial Year, and atomic numeric sequence: <MNEMONIC>-<CENTER>-<FY>-<SEQ>
 */

if (!function_exists('his_clean_uhid_segment')) {
    function his_clean_uhid_segment(?string $value, string $fallback = '', int $maxLen = 16): string
    {
        $cleaned = strtoupper(preg_replace('/[^A-Z0-9]/i', '', trim((string)$value)));
        if ($cleaned === '') {
            return $fallback;
        }
        return $maxLen > 0 ? substr($cleaned, 0, $maxLen) : $cleaned;
    }
}

if (!function_exists('his_get_fy_code')) {
    function his_get_fy_code(?PDO $pdo = null, int $orgId = 1, int $centerId = 1, ?string $date = null): string
    {
        $targetDate = ($date !== null && trim($date) !== '') ? date('Y-m-d', strtotime($date)) : date('Y-m-d');
        if ($targetDate === '1970-01-01' && $date !== null && strpos($date, '1970') === false) {
            $targetDate = date('Y-m-d');
        }

        if ($pdo instanceof PDO) {
            try {
                $stmt = $pdo->prepare("
                    SELECT fy_name
                    FROM master_financial_year
                    WHERE org_id = ? AND center_id = ? AND status = 1
                      AND ? BETWEEN start_date AND end_date
                    ORDER BY is_current DESC, id DESC
                    LIMIT 1
                ");
                $stmt->execute([$orgId, $centerId, $targetDate]);
                $fyName = his_clean_uhid_segment((string)($stmt->fetchColumn() ?: ''), '', 8);
                if ($fyName !== '') {
                    return $fyName;
                }
            } catch (Throwable $ignored) {
                // Fall back to standard Apr-Mar Indian financial year format
            }
        }

        $ts = strtotime($targetDate) ?: time();
        $m = (int)date('m', $ts);
        $y = (int)date('y', $ts);
        return ($m >= 4) ? sprintf('%02d%02d', $y, $y + 1) : sprintf('%02d%02d', $y - 1, $y);
    }
}

if (!function_exists('his_format_fy_hyphen')) {
    function his_format_fy_hyphen(string $fyCode): string
    {
        $clean = his_clean_uhid_segment($fyCode, '', 8);
        if (strlen($clean) === 4) {
            return substr($clean, 0, 2) . '-' . substr($clean, 2, 2);
        }
        return $fyCode;
    }
}

if (!function_exists('his_get_org_mnemonic')) {
    function his_get_org_mnemonic(?PDO $pdo = null): string
    {
        if ($pdo instanceof PDO) {
            try {
                $row = $pdo->query("SELECT mnemonic, org_name FROM org_profile ORDER BY id ASC LIMIT 1")->fetch(PDO::FETCH_ASSOC);
                if ($row) {
                    $mnemonic = his_clean_uhid_segment($row['mnemonic'] ?? '', '', 4);
                    if ($mnemonic !== '') {
                        return $mnemonic;
                    }
                    $words = preg_split('/\s+/', trim((string)($row['org_name'] ?? ''))) ?: [];
                    $firstWord = his_clean_uhid_segment($words[0] ?? '', '', 4);
                    if ($firstWord !== '') {
                        return $firstWord;
                    }
                }
            } catch (Throwable $ignored) {
                // Keep safe fallback if org_profile is not yet initialized
            }
        }
        return 'ORG';
    }
}

if (!function_exists('his_get_center_code')) {
    function his_get_center_code(?PDO $pdo = null, int $centerId = 0): string
    {
        if ($pdo instanceof PDO) {
            try {
                if ($centerId > 0) {
                    $st = $pdo->prepare("SELECT center_code FROM master_centers WHERE center_id = ? LIMIT 1");
                    $st->execute([$centerId]);
                    $code = his_clean_uhid_segment((string)($st->fetchColumn() ?: ''), '', 16);
                    if ($code !== '') {
                        return $code;
                    }
                }
                $fallbackCode = $pdo->query("SELECT center_code FROM master_centers WHERE status = 1 ORDER BY center_id ASC LIMIT 1")->fetchColumn();
                $cleanFallback = his_clean_uhid_segment((string)($fallbackCode ?: ''), '', 16);
                if ($cleanFallback !== '') {
                    return $cleanFallback;
                }
            } catch (Throwable $ignored) {
                // Fall back cleanly if master_centers is empty
            }
        }
        return 'MAIN';
    }
}

if (!function_exists('his_get_uhid_prefix')) {
    function his_get_uhid_prefix(PDO $pdo, int $orgId = 1, int $centerId = 1, ?string $date = null, ?string $fyCodeOverride = null): string
    {
        $orgPrefix = his_get_org_mnemonic($pdo);
        $centerCode = his_get_center_code($pdo, $centerId);
        $fyCode = ($fyCodeOverride !== null && trim($fyCodeOverride) !== '')
            ? his_clean_uhid_segment($fyCodeOverride, his_get_fy_code($pdo, $orgId, $centerId, $date), 8)
            : his_get_fy_code($pdo, $orgId, $centerId, $date);
        return "{$orgPrefix}-{$centerCode}-{$fyCode}-";
    }
}

if (!function_exists('his_generate_uhid')) {
    /**
     * Generates the next monotonic UHID matching <MNEMONIC>-<CENTER>-<FY>-<SERIAL>.
     * Safe inside an active DB transaction (locks matching suffix rows with FOR UPDATE).
     */
    function his_generate_uhid(PDO $pdo, int $orgId = 1, int $centerId = 1, ?string $date = null, ?string $fyCodeOverride = null): string
    {
        $uhidBase = his_get_uhid_prefix($pdo, $orgId, $centerId, $date, $fyCodeOverride);
        $lockClause = $pdo->inTransaction() ? ' FOR UPDATE' : '';

        $stmt = $pdo->prepare("
            SELECT COALESCE(MAX(CAST(SUBSTRING_INDEX(uhid, '-', -1) AS UNSIGNED)), 0)
            FROM patient_master
            WHERE uhid LIKE ?{$lockClause}
        ");
        $stmt->execute([$uhidBase . '%']);
        $maxPatientSerial = (int)($stmt->fetchColumn() ?: 0);

        $maxApptSerial = 0;
        try {
            $aStmt = $pdo->prepare("
                SELECT COALESCE(MAX(CAST(SUBSTRING_INDEX(uhid, '-', -1) AS UNSIGNED)), 0)
                FROM opd_appointments
                WHERE uhid LIKE ?{$lockClause}
            ");
            $aStmt->execute([$uhidBase . '%']);
            $maxApptSerial = (int)($aStmt->fetchColumn() ?: 0);
        } catch (Throwable $ignored) {
            // opd_appointments.uhid may not exist in older schemas
        }

        return $uhidBase . (max($maxPatientSerial, $maxApptSerial) + 1);
    }
}
