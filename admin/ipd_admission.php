<?php
// admin/ipd_admission.php
$page_title = "IPD Admission & Live Bed Dashboard";
require_once __DIR__ . '/../config/tenant_db.php';
require_once __DIR__ . '/../config/alerts.php';
require_once __DIR__ . '/../config/audit_helper.php';
require_once __DIR__ . '/../config/ipd_billing_helper.php';

if (session_status() === PHP_SESSION_NONE) session_start();
$org_id = (int)($_SESSION['org_id'] ?? 1);
$center_id = (int)($_SESSION['center_id'] ?? 1);
$created_by = (int)($_SESSION['user_id'] ?? 1);

try {
    his_ensure_ipd_financial_schema($tenant_pdo);
    his_migrate_legacy_ipd_advances($tenant_pdo, $org_id, $center_id);
} catch (Throwable $ignored) {}

// BED TRANSFER: keep admission active and preserve a complete movement history.
try {
    $tenant_pdo->exec("CREATE TABLE IF NOT EXISTS ipd_bed_transfers (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        org_id INT NOT NULL, center_id INT NOT NULL, ipd_id INT NOT NULL, patient_id INT NOT NULL,
        from_bed_id INT NOT NULL, to_bed_id INT NOT NULL, transferred_by INT NOT NULL,
        transferred_at DATETIME NOT NULL, reason VARCHAR(500) NULL,
        INDEX idx_ipd_bed_transfer (org_id, center_id, ipd_id),
        INDEX idx_transfer_date (transferred_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
} catch (Throwable $e) { }

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['transfer_ipd_bed'])) {
    $transferIpdId = (int)($_POST['transfer_ipd_id'] ?? 0);
    $targetBedId = (int)($_POST['target_bed_id'] ?? 0);
    $transferReason = trim((string)($_POST['transfer_reason'] ?? ''));
    try {
        if ($transferIpdId < 1 || $targetBedId < 1) throw new RuntimeException('Please select a valid patient and destination bed.');
        $tenant_pdo->beginTransaction();
        $lockAdmission = $tenant_pdo->prepare("SELECT ipd_id, patient_id, bed_id FROM ipd_admissions WHERE ipd_id=? AND org_id=? AND center_id=? AND status=1 FOR UPDATE");
        $lockAdmission->execute([$transferIpdId, $org_id, $center_id]);
        $admissionRow = $lockAdmission->fetch(PDO::FETCH_ASSOC);
        if (!$admissionRow) throw new RuntimeException('Active IPD admission not found.');
        $fromBedId = (int)$admissionRow['bed_id'];
        if ($fromBedId === $targetBedId) throw new RuntimeException('Patient is already assigned to this bed.');
        $lockTarget = $tenant_pdo->prepare("SELECT bd.id, r.room_no, bd.bed_no, b.building_name FROM master_beds bd JOIN master_rooms r ON r.id=bd.room_id JOIN master_buildings b ON b.id=r.building_id WHERE bd.id=? AND bd.org_id=? AND bd.status=1 FOR UPDATE");
        $lockTarget->execute([$targetBedId, $org_id]);
        $targetRow = $lockTarget->fetch(PDO::FETCH_ASSOC);
        if (!$targetRow) throw new RuntimeException('Destination bed is unavailable or invalid.');
        $occupied = $tenant_pdo->prepare("SELECT COUNT(*) FROM ipd_admissions WHERE org_id=? AND center_id=? AND status=1 AND bed_id=? AND ipd_id<>?");
        $occupied->execute([$org_id, $center_id, $targetBedId, $transferIpdId]);
        if ((int)$occupied->fetchColumn() > 0) throw new RuntimeException('Selected bed is already occupied. Please refresh and choose another bed.');
        $tenant_pdo->prepare("UPDATE ipd_admissions SET bed_id=? WHERE ipd_id=? AND org_id=? AND center_id=? AND status=1")
                   ->execute([$targetBedId, $transferIpdId, $org_id, $center_id]);
        $tenant_pdo->prepare("INSERT INTO ipd_bed_transfers (org_id, center_id, ipd_id, patient_id, from_bed_id, to_bed_id, transferred_by, transferred_at, reason) VALUES (?, ?, ?, ?, ?, ?, ?, NOW(), ?)")
                   ->execute([$org_id, $center_id, $transferIpdId, (int)$admissionRow['patient_id'], $fromBedId, $targetBedId, $created_by, $transferReason]);
        $transferId = (int)$tenant_pdo->lastInsertId();
        audit_log_event($tenant_pdo, ['org_id'=>$org_id,'center_id'=>$center_id,'user_id'=>$created_by,'action_type'=>'UPDATE','module_name'=>'IPD BED TRANSFER','table_name'=>'ipd_admissions','record_id'=>$transferIpdId,'patient_id'=>(int)$admissionRow['patient_id'],'transaction_id'=>$transferIpdId,'reason'=>$transferReason !== '' ? $transferReason : 'Patient transferred to another bed','changes'=>[['field_name'=>'bed_id','old_value'=>$fromBedId,'new_value'=>$targetBedId]]]);
        $tenant_pdo->commit();
        $_SESSION['swal_success'] = 'Patient transferred to ' . $targetRow['building_name'] . ' / Room ' . $targetRow['room_no'] . ' / Bed ' . $targetRow['bed_no'];
        header('Location: ' . 'ipd_admission.php'); exit;
    } catch (Throwable $e) {
        if ($tenant_pdo->inTransaction()) $tenant_pdo->rollBack();
        $_SESSION['swal_error'] = $e->getMessage();
        header('Location: ' . 'ipd_admission.php'); exit;
    }
}

// ==============================================================
// 0. AJAX: ADD NEW MASTER DATA FROM POP-UP
// ==============================================================
if (isset($_POST['ajax_add_master'])) {
    header('Content-Type: application/json; charset=utf-8');
    $type = trim($_POST['type'] ?? '');
    $name = trim(strtoupper($_POST['name'] ?? ''));
    $parent_id = (int)($_POST['parent_id'] ?? 0);
    
    if (empty($name)) {
        echo json_encode(['success' => false, 'message' => 'Name cannot be empty.']);
        exit;
    }
    
    try {
        $id = 0;
        if ($type === 'department') {
            $stmt = $tenant_pdo->prepare("INSERT INTO master_departments (org_id, dept_name, status) VALUES (?, ?, 1)");
            $stmt->execute([$org_id, $name]);
            $id = $tenant_pdo->lastInsertId();
        } elseif ($type === 'doctor') {
            $stmt = $tenant_pdo->prepare("INSERT INTO master_doctors (org_id, full_name, department_id, status) VALUES (?, ?, ?, 1)");
            $stmt->execute([$org_id, $name, $parent_id]);
            $id = $tenant_pdo->lastInsertId();
        } elseif ($type === 'service') {
            $stmt = $tenant_pdo->prepare("INSERT INTO master_doctor_services (org_id, service_name, status) VALUES (?, ?, 1)");
            $stmt->execute([$org_id, $name]);
            $id = $tenant_pdo->lastInsertId();
        } elseif ($type === 'category') {
            $stmt = $tenant_pdo->prepare("INSERT INTO master_categories (org_id, category_name, status) VALUES (?, ?, 1)");
            $stmt->execute([$org_id, $name]);
            $id = $tenant_pdo->lastInsertId();
        } elseif ($type === 'insurance') {
            $stmt = $tenant_pdo->prepare("INSERT INTO insurance (org_id, insurance_name, category_id, status) VALUES (?, ?, ?, 1)");
            $stmt->execute([$org_id, $name, $parent_id]);
            $id = $tenant_pdo->lastInsertId();
        } else {
            echo json_encode(['success' => false, 'message' => 'Invalid master type.']);
            exit;
        }
        
        echo json_encode(['success' => true, 'id' => $id, 'name' => $name, 'parent_id' => $parent_id]);
    } catch (Exception $e) {
        echo json_encode(['success' => false, 'message' => 'DB Error: ' . $e->getMessage()]);
    }
    exit;
}

// ==============================================================
// 0. AUTO-UPDATE SCHEMA FOR CATEGORY, INSURANCE & SERVICE
// ==============================================================
try {
    $tenant_pdo->exec("ALTER TABLE ipd_admissions ADD COLUMN IF NOT EXISTS service_id INT NULL AFTER doctor_id");
    $tenant_pdo->exec("ALTER TABLE ipd_admissions ADD COLUMN IF NOT EXISTS category_id INT NULL AFTER admission_type");
    $tenant_pdo->exec("ALTER TABLE ipd_admissions ADD COLUMN IF NOT EXISTS insurance_id INT NULL AFTER category_id");
} catch (Exception $e) {}

// ==============================================================
// 0. PRINT ADMISSION RECEIPT LOGIC (Runs if ?action=print)
// ==============================================================
if (isset($_GET['action']) && $_GET['action'] === 'print' && isset($_GET['ipd_id'])) {
    $ipd_id = (int)$_GET['ipd_id'];
    $stmt = $tenant_pdo->prepare("
        SELECT a.*, p.uhid, p.fullname, p.age, p.gender, p.mobile, p.address,
               bd.bed_no, r.room_no, b.building_name,
               d.full_name AS doctor_name, dept.dept_name,
               cat.category_name, ins.insurance_name
        FROM ipd_admissions a
        JOIN patient_master p ON p.patient_id = a.patient_id
        JOIN master_beds bd ON a.bed_id = bd.id
        JOIN master_rooms r ON bd.room_id = r.id
        JOIN master_buildings b ON r.building_id = b.id
        LEFT JOIN master_doctors d ON d.id = a.doctor_id
        LEFT JOIN master_departments dept ON dept.id = a.department_id
        LEFT JOIN master_categories cat ON cat.id = a.category_id AND cat.org_id = a.org_id
        LEFT JOIN insurance ins ON ins.id = a.insurance_id AND ins.org_id = a.org_id
        WHERE a.ipd_id = ? AND a.org_id = ? AND a.center_id = ?
    ");
    $stmt->execute([$ipd_id, $org_id, $center_id]);
    $adm = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$adm) die("Admission Record Not Found.");
    $hospital_name = $_SESSION['org_name'] ?? 'HOSPITAL NAME';
    $fin_summary = his_get_ipd_financial_summary($tenant_pdo, $org_id, $center_id, $ipd_id);
    $adm_payments = array_values(array_filter($fin_summary['payments'] ?? [], static fn($r) => ($r['status'] ?? '') === 'ACTIVE'));
    $first_receipt = !empty($adm_payments) ? $adm_payments[0]['receipt_no'] : ($adm['receipt_no'] ?? '-');
    $adm_discount = $fin_summary['discount_data'] ?? null;
    $print_doc_title = preg_replace('/\s+/', '_', preg_replace('/[\/\\\\:*?"<>|]+/', '-', trim((string)$adm['fullname']) . '_' . trim((string)$adm['ipd_no']) . '_' . trim((string)$adm['uhid'])));
    $return_to_bed = isset($_GET['back']) && $_GET['back'] === 'dashboard';
    ?>
    <!DOCTYPE html>
    <html lang="en">
    <head>
        <meta charset="UTF-8">
        <title><?= htmlspecialchars($print_doc_title ?: ('IPD Admission - ' . $adm['ipd_no'])) ?></title>
        <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/css/bootstrap.min.css" rel="stylesheet">
        <style>
            @page { margin: 0; size: A4 portrait; }
            body { font-family: Arial, sans-serif; font-size: 12px; text-transform: uppercase; background: #fff; color: #000; padding: 14mm; }
            .print-container { max-width: 800px; margin: 0 auto; padding: 20px; }
            .header { text-align: center; border-bottom: 2px solid #000; padding-bottom: 10px; margin-bottom: 20px; position: relative; }
            .header h3 { margin: 0; font-weight: bold; font-size: 20px; }
            .section-title { font-weight: bold; border-bottom: 1px solid #ccc; padding-bottom: 5px; margin: 15px 0 10px; }
            .info-table { width: 100%; margin-bottom: 15px; }
            .info-table td { padding: 4px 8px; vertical-align: top; border-bottom: 1px solid #f8f9fa; }
            .lbl { font-weight: bold; color: #555; width: 140px; }
            @media print { .no-print { display: none !important; } }
        </style>
    </head>
    <body onload="triggerReceiptPrint()">
        <div class="print-container border">
            <div class="d-flex justify-content-between align-items-center mb-2 no-print">
                <a href="ipd_admission.php#nav-dashboard" class="btn btn-primary btn-sm fw-bold">BACK TO BED DASHBOARD</a>
                <div>
                    <button onclick="triggerReceiptPrint()" class="btn btn-dark btn-sm fw-bold">PRINT RECEIPT</button>
                    <button onclick="returnToBedDashboard()" class="btn btn-secondary btn-sm fw-bold">CLOSE</button>
                </div>
            </div>
            <div class="header">
                <h3><?= htmlspecialchars($hospital_name) ?></h3>
                <div class="mt-1 fw-bold text-secondary">IPD ADMISSION RECORD & ADVANCE RECEIPT</div>
                <div style="font-size:10px; color:#555; margin-top:4px;">PRINTED ON: <span id="admPrintTime"><?= date('d-M-Y h:i A') ?></span></div>
            </div>
            <table class="info-table">
                <tr>
                    <td class="lbl">IPD NO:</td><td class="fw-bold fs-6"><?= htmlspecialchars($adm['ipd_no']) ?></td>
                    <td class="lbl">ADMISSION DATE:</td><td class="fw-bold text-danger"><?= date('d-M-Y h:i A', strtotime($adm['admission_date'])) ?></td>
                </tr>
                <tr>
                    <td class="lbl">PATIENT NAME:</td><td class="fw-bold fs-6"><?= htmlspecialchars($adm['fullname']) ?></td>
                    <td class="lbl">UHID:</td><td class="fw-bold"><?= htmlspecialchars($adm['uhid']) ?></td>
                </tr>
                <tr>
                    <td class="lbl">AGE / GENDER:</td><td><?= htmlspecialchars($adm['age']) ?> YRS / <?= htmlspecialchars($adm['gender']) ?></td>
                    <td class="lbl">MOBILE:</td><td><?= htmlspecialchars($adm['mobile']) ?></td>
                </tr>
            </table>
            <div class="section-title">CLINICAL & WARD DETAILS</div>
            <table class="info-table">
                <tr>
                    <td class="lbl">DEPARTMENT:</td><td><?= htmlspecialchars($adm['dept_name'] ?? 'N/A') ?></td>
                    <td class="lbl">WARD / BED:</td><td class="fw-bold fs-6 text-primary"><?= htmlspecialchars($adm['building_name'] . ' - ' . $adm['room_no'] . ' (BED ' . $adm['bed_no'] . ')') ?></td>
                </tr>
                <tr>
                    <td class="lbl">ADMITTING DOCTOR:</td><td class="fw-bold">DR. <?= htmlspecialchars(preg_replace('/^(?:DR\.?\s*)+/i', '', trim((string)($adm['doctor_name'] ?? 'N/A')))) ?></td>
                    <td class="lbl">ADMISSION TYPE:</td><td><?= htmlspecialchars($adm['admission_type']) ?></td>
                </tr>
                <tr>
                    <td class="lbl">CATEGORY:</td><td><?= htmlspecialchars($adm['category_name'] ?? 'N/A') ?></td>
                    <td class="lbl">INSURANCE / PROVIDER:</td><td><?= htmlspecialchars($adm['insurance_name'] ?? 'CASH / BASE (NO INSURANCE)') ?></td>
                </tr>
            </table>
            <div class="section-title">ADVANCE & PAYMENT RECEIPTS</div>
            <table class="info-table">
                <tr>
                    <td class="lbl">LATEST RECEIPT NO:</td><td><?= htmlspecialchars((string)$first_receipt) ?></td>
                    <td class="lbl">NET PAID AMOUNT:</td><td class="fw-bold fs-5">Rs. <?= number_format((float)$fin_summary['net_paid'], 2) ?></td>
                </tr>
                <tr>
                    <td class="lbl">PAYMENT SUMMARY:</td><td colspan="3"><?= htmlspecialchars(!empty($adm_payments) ? $adm_payments[0]['mode_summary'] : (string)$adm['payment_mode']) ?></td>
                </tr>
                <?php if ($adm_discount && (float)$adm_discount['discount_value'] > 0): ?>
                <tr>
                    <td class="lbl">BILL DISCOUNT:</td>
                    <td colspan="3" class="fw-bold">
                        <?= $adm_discount['discount_type'] === 'percent' ? htmlspecialchars((string)$adm_discount['discount_value']) . '%' : ('Rs. ' . number_format((float)$adm_discount['discount_value'], 2)) ?>
                        <?= !empty($adm_discount['reason']) ? ' (' . htmlspecialchars($adm_discount['reason']) . ')' : '' ?>
                    </td>
                </tr>
                <?php endif; ?>
            </table>
            <?php if (!empty($adm_payments)): ?>
            <table class="table table-bordered table-sm mb-3" style="font-size:11px;">
                <thead class="table-light">
                    <tr>
                        <th>Receipt No.</th>
                        <th>Date / Time</th>
                        <th>Type</th>
                        <th>Mode Breakup</th>
                        <th class="text-end">Amount (Rs.)</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($adm_payments as $pr): ?>
                    <tr>
                        <td class="fw-bold"><?= htmlspecialchars($pr['receipt_no']) ?></td>
                        <td><?= date('d-M-Y h:i A', strtotime($pr['payment_date'])) ?></td>
                        <td><?= htmlspecialchars(his_ipd_tx_type_label((string)$pr['transaction_type'])) ?></td>
                        <td><?= htmlspecialchars($pr['mode_summary']) ?></td>
                        <td class="text-end fw-bold"><?= $pr['transaction_type'] === 'REFUND' ? '-' : '' ?>Rs. <?= number_format((float)$pr['total_amount'], 2) ?></td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
            <?php endif; ?>
            <div class="row mt-5 pt-5">
                <div class="col-6 text-center"><hr style="width: 70%; margin: auto; border-color: #000;"><div class="mt-2 fw-bold text-muted" style="font-size: 10px;">SIGNATURE OF PATIENT / RELATIVE</div></div>
                <div class="col-6 text-center"><hr style="width: 70%; margin: auto; border-color: #000;"><div class="mt-2 fw-bold text-muted" style="font-size: 10px;">AUTHORIZED SIGNATORY</div></div>
            </div>
        </div>
        <script>
            const RETURN_TO_DASHBOARD = <?= $return_to_bed ? 'true' : 'false' ?>;
            function triggerReceiptPrint() {
                const now = new Date();
                const months = ['Jan','Feb','Mar','Apr','May','Jun','Jul','Aug','Sep','Oct','Nov','Dec'];
                let h = now.getHours();
                const ampm = h >= 12 ? 'PM' : 'AM';
                h = h % 12 || 12;
                const ts = String(now.getDate()).padStart(2, '0') + '-' + months[now.getMonth()] + '-' + now.getFullYear()
                    + ' ' + String(h).padStart(2, '0') + ':' + String(now.getMinutes()).padStart(2, '0') + ' ' + ampm;
                const el = document.getElementById('admPrintTime');
                if (el) el.textContent = ts;
                window.print();
            }
            function returnToBedDashboard() {
                if (window.opener && !window.opener.closed && !RETURN_TO_DASHBOARD) {
                    try { window.opener.location.href = 'ipd_admission.php#nav-dashboard'; } catch (e) {}
                    window.close();
                } else {
                    window.location.href = 'ipd_admission.php#nav-dashboard';
                }
            }
            window.addEventListener('afterprint', function() {
                setTimeout(returnToBedDashboard, 250);
            });
        </script>
    </body>
    </html>
    <?php
    exit; 
}

// ==============================================================
// 1. SMART FINANCIAL YEAR & CORE FUNCTIONS
// ==============================================================
function getCurrentFY($tenant_pdo, $org_id, $center_id, $visit_date = null) {
    if (!$visit_date) $visit_date = date('Y-m-d');
    $time = strtotime($visit_date);
    $m = (int)date('m', $time); $y = (int)date('y', $time);
    if ($m >= 4) return sprintf("%02d%02d", $y, $y + 1); 
    return sprintf("%02d%02d", $y - 1, $y); 
}
function formatFYWithHyphen($fy_code) { return (strlen($fy_code) == 4) ? substr($fy_code, 0, 2).'-'.substr($fy_code, 2, 2) : $fy_code; }
function calculateAgeFromDob($dob, $as_of_date = null) {
    $dob = trim((string)$dob); if ($dob === '') return null;
    $dobObj = DateTime::createFromFormat('!Y-m-d', $dob);
    if (!$dobObj || $dobObj->format('Y-m-d') !== $dob) return null;
    $asOfObj = DateTime::createFromFormat('!Y-m-d', $as_of_date ?: date('Y-m-d')) ?: new DateTime('today');
    return ($dobObj > $asOfObj) ? null : (int)$dobObj->diff($asOfObj)->y;
}
function generateSecureUHID($tenant_pdo, $center_id, $fy_code) {
    $org_prefix = 'MAX'; $center_code = 'LKO';
    try {
        if ($f = $tenant_pdo->query("SELECT mnemonic FROM org_profile LIMIT 1")->fetchColumn()) $org_prefix = strtoupper(trim($f));
        $center_stmt = $tenant_pdo->prepare("SELECT center_code FROM master_centers WHERE center_id = ?");
        $center_stmt->execute([$center_id]);
        if ($c = $center_stmt->fetchColumn()) $center_code = strtoupper(trim($c));
    } catch (Exception $e) {}
    $uhid_base = "{$org_prefix}-{$center_code}-{$fy_code}-";
    $stmt = $tenant_pdo->prepare("SELECT uhid FROM patient_master WHERE uhid LIKE ? ORDER BY patient_id DESC LIMIT 1 FOR UPDATE");
    $stmt->execute([$uhid_base . '%']);
    $last_uhid = $stmt->fetchColumn();
    return $uhid_base . ($last_uhid ? ((int)str_replace($uhid_base, '', $last_uhid) + 1) : 1);
}

$msg = ""; $err = "";

// ============================================================
// 2. AJAX: FIND REGISTERED PATIENT BY MOBILE, NAME OR UHID
// ============================================================
if (isset($_GET['lookup_patient_mobile']) || isset($_GET['lookup_patient'])) {
    header('Content-Type: application/json; charset=utf-8');
    $rawQuery = trim((string)($_GET['lookup_patient'] ?? ($_GET['lookup_patient_mobile'] ?? '')));
    $digits = preg_replace('/\D+/', '', $rawQuery);
    $isMobileOnly = isset($_GET['lookup_patient_mobile']) && !isset($_GET['lookup_patient']);

    if ($isMobileOnly && strlen($digits) !== 10) {
        echo json_encode(['success' => false, 'patients' => []]);
        exit;
    }
    if (!$isMobileOnly && mb_strlen($rawQuery) < 2) {
        echo json_encode(['success' => false, 'patients' => []]);
        exit;
    }

    try {
        if (strlen($digits) >= 10) {
            $mob10 = substr($digits, -10);
            $lookup_stmt = $tenant_pdo->prepare("
                SELECT patient_id, uhid, fullname, mobile, dob, age, age_unit, gender, address
                FROM patient_master
                WHERE org_id = ? AND center_id = ? AND status = 1
                  AND (mobile = ? OR FIND_IN_SET(?, REPLACE(mobile, ' ', '')) > 0 OR mobile LIKE ?)
                ORDER BY patient_id DESC
                LIMIT 15
            ");
            $lookup_stmt->execute([$org_id, $center_id, $mob10, $mob10, '%' . $mob10 . '%']);
        } else {
            $like = '%' . $rawQuery . '%';
            $lookup_stmt = $tenant_pdo->prepare("
                SELECT patient_id, uhid, fullname, mobile, dob, age, age_unit, gender, address
                FROM patient_master
                WHERE org_id = ? AND center_id = ? AND status = 1
                  AND (fullname LIKE ? OR uhid LIKE ? OR mobile LIKE ?)
                ORDER BY fullname ASC, patient_id DESC
                LIMIT 15
            ");
            $lookup_stmt->execute([$org_id, $center_id, $like, $like, $like]);
        }

        $patients = $lookup_stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
        $ipdHistStmt = null;
        $opdHistStmt = null;
        try {
            $ipdHistStmt = $tenant_pdo->prepare("SELECT department_id, doctor_id, service_id, category_id, insurance_id FROM ipd_admissions WHERE patient_id = ? AND org_id = ? ORDER BY ipd_id DESC LIMIT 1");
        } catch (Throwable $ignored) {}
        try {
            $opdHistStmt = $tenant_pdo->prepare("SELECT department_id, doctor_id, service_id, category_id, insurance_id FROM opd_visits WHERE patient_id = ? AND org_id = ? ORDER BY visit_id DESC LIMIT 1");
        } catch (Throwable $ignored) {}

        foreach ($patients as &$p) {
            if (($p['dob'] ?? '') === '0000-00-00') $p['dob'] = '';
            $calcAge = calculateAgeFromDob($p['dob'] ?? '');
            if ($calcAge !== null) $p['age'] = $calcAge;

            $meta = [];
            if ($ipdHistStmt) {
                try { $ipdHistStmt->execute([(int)$p['patient_id'], $org_id]); $meta = $ipdHistStmt->fetch(PDO::FETCH_ASSOC) ?: []; } catch (Throwable $ignored) {}
            }
            if (empty($meta) && $opdHistStmt) {
                try { $opdHistStmt->execute([(int)$p['patient_id'], $org_id]); $meta = $opdHistStmt->fetch(PDO::FETCH_ASSOC) ?: []; } catch (Throwable $ignored) {}
            }
            $p['department_id'] = !empty($meta['department_id']) ? (int)$meta['department_id'] : '';
            $p['doctor_id']     = !empty($meta['doctor_id']) ? (int)$meta['doctor_id'] : '';
            $p['service_id']    = !empty($meta['service_id']) ? (int)$meta['service_id'] : '';
            $p['category_id']   = !empty($meta['category_id']) ? (int)$meta['category_id'] : '';
            $p['insurance_id']  = !empty($meta['insurance_id']) ? (int)$meta['insurance_id'] : '';
        }
        unset($p);

        echo json_encode(['success' => true, 'patients' => $patients]);
    } catch (Exception $e) {
        echo json_encode(['success' => false, 'error' => $e->getMessage()]);
    }
    exit;
}

// ============================================================
// 3A. SAVE IPD REGISTRATION (NEW ADMISSION)
// ============================================================
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['admit_patient'])) {
    $fullname = ucwords(strtolower(trim($_POST['fullname'] ?? '')));
    $gender   = $_POST['gender'] ?? 'Male';
    $dob      = trim((string)($_POST['dob'] ?? ''));
    $mobile_post = $_POST['mobile'] ?? [];
    $mobile = is_array($mobile_post) ? implode(', ', array_filter(array_map('trim', $mobile_post), fn($v) => $v !== '')) : trim((string)$mobile_post);
    
    $admission_date = !empty($_POST['visit_date']) ? $_POST['visit_date'] . ' ' . date('H:i:s') : date('Y-m-d H:i:s');
    $age = calculateAgeFromDob($dob, date('Y-m-d', strtotime($admission_date)));
    
    $department_id = !empty($_POST['department_id']) ? (int)$_POST['department_id'] : null;
    $doctor_id     = !empty($_POST['doctor_id']) ? (int)$_POST['doctor_id'] : null;
    $service_id    = !empty($_POST['service_id']) ? (int)$_POST['service_id'] : null;
    $bed_id        = !empty($_POST['bed_id']) ? (int)$_POST['bed_id'] : null;
    
    $admission_type= 'Planned'; // Hardcoded since removed from UI
    $category_id   = !empty($_POST['category_id']) ? (int)$_POST['category_id'] : null;
    $insurance_id  = !empty($_POST['insurance_id']) ? (int)$_POST['insurance_id'] : null;
    
    $advance_paid    = (float)($_POST['modal_total_paid'] ?? 0);
    $pay_mode        = trim($_POST['summary_payment_mode'] ?? 'Unpaid (₹0)');
    $pay_breakdown   = trim($_POST['payment_breakdown_json'] ?? '');
    $payment_mode_id = !empty($_POST['primary_payment_mode_id']) ? (int)$_POST['primary_payment_mode_id'] : null;

    $current_fy_code = getCurrentFY($tenant_pdo, $org_id, $center_id, date('Y-m-d', strtotime($admission_date)));
    $existing_patient_id = (int)($_POST['existing_patient_id'] ?? 0);

    if (empty($fullname) || empty($mobile) || $dob === '' || empty($bed_id)) {
        $err = "Please fill all mandatory fields and select a bed.";
    } else {
        try {
            $tenant_pdo->beginTransaction();
            if ($existing_patient_id > 0) {
                $patient_id = $existing_patient_id;
                $oldPatientStmt = $tenant_pdo->prepare("SELECT fullname, dob, gender, age, mobile FROM patient_master WHERE patient_id=? AND org_id=? FOR UPDATE");
                $oldPatientStmt->execute([$patient_id, $org_id]);
                $oldPatient = $oldPatientStmt->fetch(PDO::FETCH_ASSOC) ?: [];
                $tenant_pdo->prepare("UPDATE patient_master SET fullname=?, dob=?, gender=?, age=?, mobile=? WHERE patient_id=? AND org_id=?")
                           ->execute([$fullname, $dob, $gender, $age, $mobile, $patient_id, $org_id]);
                audit_log_event($tenant_pdo, ['org_id'=>$org_id,'center_id'=>$center_id,'user_id'=>$created_by,'action_type'=>'UPDATE','module_name'=>'IPD ADMISSION','table_name'=>'patient_master','record_id'=>$patient_id,'patient_id'=>$patient_id,'reason'=>'Patient details updated during IPD admission','changes'=>array_map(static fn($f)=>['field_name'=>$f,'old_value'=>$oldPatient[$f]??null,'new_value'=>$$f],['fullname','dob','gender','age','mobile'])]);
            } else {
                $uhid = generateSecureUHID($tenant_pdo, $center_id, $current_fy_code);
                $stmt = $tenant_pdo->prepare("INSERT INTO patient_master (org_id, center_id, uhid, fullname, dob, gender, age, mobile, status) VALUES (?, ?, ?, ?, ?, ?, ?, ?, 1)");
                $stmt->execute([$org_id, $center_id, $uhid, $fullname, $dob, $gender, $age, $mobile]);
                $patient_id = (int)$tenant_pdo->lastInsertId();
                audit_log_event($tenant_pdo, ['org_id'=>$org_id,'center_id'=>$center_id,'user_id'=>$created_by,'action_type'=>'INSERT','module_name'=>'IPD ADMISSION','table_name'=>'patient_master','record_id'=>$patient_id,'patient_id'=>$patient_id,'reason'=>'New patient registered during IPD admission','changes'=>[['field_name'=>'fullname','old_value'=>null,'new_value'=>$fullname],['field_name'=>'dob','old_value'=>null,'new_value'=>$dob],['field_name'=>'gender','old_value'=>null,'new_value'=>$gender],['field_name'=>'mobile','old_value'=>null,'new_value'=>$mobile]]]);
            }

            $ipd_stmt = $tenant_pdo->prepare("SELECT COUNT(*) FROM ipd_admissions WHERE org_id = ? AND center_id = ? AND admission_date >= ?");
            $ipd_stmt->execute([$org_id, $center_id, date('Y') . '-01-01']); 
            $ipd_serial = ((int)$ipd_stmt->fetchColumn()) + 1;
            
            // Format IPD No. like IPD-26-27/1
            $ipd_no = "IPD-" . formatFYWithHyphen($current_fy_code) . "/" . $ipd_serial;

            $receipt_stmt = $tenant_pdo->query("SELECT COALESCE(MAX(receipt_no), 0) FROM ipd_admissions WHERE org_id=$org_id");
            $next_receipt_no = ((int)$receipt_stmt->fetchColumn()) + 1;

            $adm_stmt = $tenant_pdo->prepare("
                INSERT INTO ipd_admissions (org_id, center_id, patient_id, ipd_no, receipt_no, admission_date, department_id, doctor_id, service_id, bed_id, admission_type, category_id, insurance_id, advance_paid, payment_mode_id, payment_mode, payment_breakdown, status, created_by)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 1, ?)
            ");
            $adm_stmt->execute([$org_id, $center_id, $patient_id, $ipd_no, $next_receipt_no, $admission_date, $department_id, $doctor_id, $service_id, $bed_id, $admission_type, $category_id, $insurance_id, $advance_paid, $payment_mode_id, $pay_mode, $pay_breakdown, $created_by]);
            
            $newIpdId = (int)$tenant_pdo->lastInsertId();
            audit_log_event($tenant_pdo, ['org_id'=>$org_id,'center_id'=>$center_id,'user_id'=>$created_by,'action_type'=>'INSERT','module_name'=>'IPD ADMISSION','table_name'=>'ipd_admissions','record_id'=>$newIpdId,'patient_id'=>$patient_id,'transaction_id'=>$ipd_no,'reason'=>'Patient admitted','changes'=>[['field_name'=>'ipd_no','old_value'=>null,'new_value'=>$ipd_no],['field_name'=>'admission_date','old_value'=>null,'new_value'=>$admission_date],['field_name'=>'bed_id','old_value'=>null,'new_value'=>$bed_id],['field_name'=>'advance_paid','old_value'=>null,'new_value'=>$advance_paid],['field_name'=>'status','old_value'=>null,'new_value'=>1]]]);

            $admReceiptMsg = '';
            $admReceiptNo  = '';
            if ($advance_paid > 0) {
                $payLines = [];
                $bdDecoded = json_decode($pay_breakdown, true);
                if (is_array($bdDecoded) && !empty($bdDecoded)) {
                    foreach ($bdDecoded as $bdInfo) {
                        if (!is_array($bdInfo)) continue;
                        $amt = round((float)($bdInfo['amount'] ?? 0), 2);
                        $mId = (int)($bdInfo['mode_id'] ?? 0);
                        if ($amt > 0 && $mId > 0) {
                            $payLines[] = [
                                'payment_mode_id' => $mId,
                                'amount' => $amt,
                                'reference_no' => trim((string)($bdInfo['ref'] ?? '')),
                            ];
                        }
                    }
                }
                if (empty($payLines)) {
                    $fallbackModeId = $payment_mode_id ?: (int)($tenant_pdo->query("SELECT id FROM master_payment_modes WHERE status = 1 ORDER BY id ASC LIMIT 1")->fetchColumn() ?: 1);
                    $payLines[] = [
                        'payment_mode_id' => $fallbackModeId,
                        'amount' => round($advance_paid, 2),
                        'reference_no' => '',
                    ];
                }
                $payRes = his_record_ipd_payment($tenant_pdo, [
                    'org_id' => $org_id,
                    'center_id' => $center_id,
                    'ipd_id' => $newIpdId,
                    'user_id' => $created_by,
                    'transaction_type' => 'ADVANCE',
                    'payment_date' => $admission_date,
                    'remarks' => 'Admission Advance Deposit',
                    'lines' => $payLines,
                ]);
                $admReceiptNo  = (string)$payRes['receipt_no'];
                $admReceiptMsg = ' | Receipt: ' . $admReceiptNo;
            }

            // Optional Admission / Bill Discount from Payment Modal
            $admDiscType   = (($_POST['adm_discount_type'] ?? 'fixed') === 'percent') ? 'percent' : 'fixed';
            $admDiscValue  = max(0.0, round((float)($_POST['adm_discount_value'] ?? 0), 2));
            if ($admDiscType === 'percent' && $admDiscValue > 100.0) {
                $admDiscValue = 100.0;
            }
            $admDiscReason = trim((string)($_POST['adm_discount_reason'] ?? ''));
            $admDiscText   = '';
            if ($admDiscValue > 0) {
                $tenant_pdo->prepare("
                    INSERT INTO ipd_billing_discounts (org_id, center_id, ipd_id, discount_type, discount_value, discount_amount, reason, created_by)
                    VALUES (?, ?, ?, ?, ?, 0.00, ?, ?)
                    ON DUPLICATE KEY UPDATE
                        discount_type = VALUES(discount_type),
                        discount_value = VALUES(discount_value),
                        reason = VALUES(reason),
                        created_by = VALUES(created_by),
                        updated_at = CURRENT_TIMESTAMP
                ")->execute([
                    $org_id, $center_id, $newIpdId, $admDiscType, $admDiscValue,
                    $admDiscReason !== '' ? $admDiscReason : 'Admission discount',
                    $created_by
                ]);
                his_recalc_ipd_discount($tenant_pdo, $org_id, $center_id, $newIpdId);
                $admDiscText = $admDiscType === 'percent'
                    ? ($admDiscValue . '%')
                    : ('₹' . number_format($admDiscValue, 2));
            }

            $tenant_pdo->commit();
            $_SESSION['admit_receipt_popup'] = [
                'ipd_id' => $newIpdId,
                'ipd_no' => $ipd_no,
                'patient_name' => $fullname,
                'receipt_no' => $admReceiptNo,
                'advance_paid' => round($advance_paid, 2),
                'discount_text' => $admDiscText,
            ];
            header("Location: ipd_admission.php#nav-dashboard"); exit;
        } catch (Exception $e) { if ($tenant_pdo->inTransaction()) $tenant_pdo->rollBack(); $err = "Admission Error: " . $e->getMessage(); }
    }
}

// ============================================================
// 3B. UPDATE IPD REGISTRATION (INLINE EDIT)
// ============================================================
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['update_full_admission'])) {
    $edit_ipd_id     = (int)$_POST['edit_ipd_id'];
    $edit_patient_id = (int)$_POST['edit_patient_id'];
    
    $fullname = ucwords(strtolower(trim($_POST['fullname'] ?? '')));
    $gender   = $_POST['gender'] ?? 'Male';
    $dob      = trim((string)($_POST['dob'] ?? ''));
    $mobile_post = $_POST['mobile'] ?? [];
    $mobile = is_array($mobile_post) ? implode(', ', array_filter(array_map('trim', $mobile_post), fn($v) => $v !== '')) : trim((string)$mobile_post);
    
    $admission_date = !empty($_POST['visit_date']) ? $_POST['visit_date'] . ' ' . date('H:i:s') : date('Y-m-d H:i:s');
    $age = calculateAgeFromDob($dob, date('Y-m-d', strtotime($admission_date)));
    
    $department_id = !empty($_POST['department_id']) ? (int)$_POST['department_id'] : null;
    $doctor_id     = !empty($_POST['doctor_id']) ? (int)$_POST['doctor_id'] : null;
    $service_id    = !empty($_POST['service_id']) ? (int)$_POST['service_id'] : null;
    $bed_id        = !empty($_POST['bed_id']) ? (int)$_POST['bed_id'] : null;
    $admission_type= 'Planned';
    $category_id   = !empty($_POST['category_id']) ? (int)$_POST['category_id'] : null;
    $insurance_id  = !empty($_POST['insurance_id']) ? (int)$_POST['insurance_id'] : null;

    try {
        $tenant_pdo->beginTransaction();
        $oldPatientStmt = $tenant_pdo->prepare("SELECT fullname, dob, gender, age, mobile FROM patient_master WHERE patient_id=? AND org_id=? FOR UPDATE");
        $oldPatientStmt->execute([$edit_patient_id, $org_id]);
        $oldPatient = $oldPatientStmt->fetch(PDO::FETCH_ASSOC) ?: [];
        $oldAdmissionStmt = $tenant_pdo->prepare("SELECT admission_date, department_id, doctor_id, service_id, bed_id, admission_type, category_id, insurance_id FROM ipd_admissions WHERE ipd_id=? AND org_id=? AND center_id=? FOR UPDATE");
        $oldAdmissionStmt->execute([$edit_ipd_id, $org_id, $center_id]);
        $oldAdmission = $oldAdmissionStmt->fetch(PDO::FETCH_ASSOC) ?: [];
        
        $tenant_pdo->prepare("UPDATE patient_master SET fullname=?, dob=?, gender=?, age=?, mobile=? WHERE patient_id=? AND org_id=?")
                   ->execute([$fullname, $dob, $gender, $age, $mobile, $edit_patient_id, $org_id]);
                   
        $tenant_pdo->prepare("UPDATE ipd_admissions SET admission_date=?, department_id=?, doctor_id=?, service_id=?, bed_id=?, admission_type=?, category_id=?, insurance_id=? WHERE ipd_id=? AND org_id=?")
                   ->execute([$admission_date, $department_id, $doctor_id, $service_id, $bed_id, $admission_type, $category_id, $insurance_id, $edit_ipd_id, $org_id]);
                   
        audit_log_event($tenant_pdo, ['org_id'=>$org_id,'center_id'=>$center_id,'user_id'=>$created_by,'action_type'=>'UPDATE','module_name'=>'IPD ADMISSION','table_name'=>'patient_master','record_id'=>$edit_patient_id,'patient_id'=>$edit_patient_id,'reason'=>trim((string)($_POST['audit_reason']??'Admission details edited')),'changes'=>array_map(static fn($f)=>['field_name'=>$f,'old_value'=>$oldPatient[$f]??null,'new_value'=>$$f],['fullname','dob','gender','age','mobile'])]);
        $newAdmission = ['admission_date'=>$admission_date,'department_id'=>$department_id,'doctor_id'=>$doctor_id,'service_id'=>$service_id,'bed_id'=>$bed_id,'admission_type'=>$admission_type,'category_id'=>$category_id,'insurance_id'=>$insurance_id];
        $admissionChanges=[]; foreach($newAdmission as $field=>$value){if(($oldAdmission[$field]??null)!=$value)$admissionChanges[]=['field_name'=>$field,'old_value'=>$oldAdmission[$field]??null,'new_value'=>$value];}
        if($admissionChanges) audit_log_event($tenant_pdo, ['org_id'=>$org_id,'center_id'=>$center_id,'user_id'=>$created_by,'action_type'=>'UPDATE','module_name'=>'IPD ADMISSION','table_name'=>'ipd_admissions','record_id'=>$edit_ipd_id,'patient_id'=>$edit_patient_id,'reason'=>trim((string)($_POST['audit_reason']??'Admission details edited')),'changes'=>$admissionChanges]);
        $tenant_pdo->commit();
        if(function_exists('set_flash_msg')) set_flash_msg("Admission Updated Successfully!");
        header("Location: ipd_admission.php#nav-dashboard"); exit;
    } catch (Exception $e) { if ($tenant_pdo->inTransaction()) $tenant_pdo->rollBack(); $err = "Update Error: " . $e->getMessage(); }
}

// ============================================================
// 4. FETCH EDIT DATA IF ?edit_id IS SET
// ============================================================
$edit_id = isset($_GET['edit_id']) ? (int)$_GET['edit_id'] : 0;
$edit_adm = null;
$is_edit = false;

if ($edit_id > 0) {
    $stmt = $tenant_pdo->prepare("
        SELECT a.*, p.fullname, p.uhid, p.mobile, p.dob, p.gender, p.age, r.room_no, bd.bed_no
        FROM ipd_admissions a
        JOIN patient_master p ON a.patient_id = p.patient_id
        JOIN master_beds bd ON a.bed_id = bd.id
        JOIN master_rooms r ON bd.room_id = r.id
        WHERE a.ipd_id = ? AND a.org_id = ? AND a.center_id = ?
    ");
    $stmt->execute([$edit_id, $org_id, $center_id]);
    $edit_adm = $stmt->fetch(PDO::FETCH_ASSOC);
    if ($edit_adm) {
        $is_edit = true;
        $edit_fin_summary = his_get_ipd_financial_summary($tenant_pdo, $org_id, $center_id, $edit_id);
    }
}

// ============================================================
// 5. EXACT SCHEMA MATCH FETCHING
// ============================================================
$departments = $tenant_pdo->query("SELECT id, dept_name FROM master_departments WHERE org_id = $org_id AND status = 1 ORDER BY dept_name ASC")->fetchAll(PDO::FETCH_ASSOC);
$doctors = $tenant_pdo->query("SELECT id, full_name, department_id FROM master_doctors WHERE org_id = $org_id AND status = 1 ORDER BY full_name ASC")->fetchAll(PDO::FETCH_ASSOC);

$services = [];
try { 
    $services = $tenant_pdo->query("SELECT id, service_name FROM master_doctor_services WHERE org_id = $org_id AND status = 1 ORDER BY service_name ASC")->fetchAll(PDO::FETCH_ASSOC); 
} catch (Exception $e) {}

$categories = [];
try { 
    $categories = $tenant_pdo->query("SELECT id, category_name FROM master_categories WHERE org_id = $org_id AND status = 1 ORDER BY category_name ASC")->fetchAll(PDO::FETCH_ASSOC); 
} catch (Exception $e) {}

$insurances = [];
try { 
    $insurances = $tenant_pdo->query("SELECT id, insurance_name, category_id FROM insurance WHERE org_id = $org_id AND status = 1 ORDER BY insurance_name ASC")->fetchAll(PDO::FETCH_ASSOC); 
} catch (Exception $e) {}

$payment_modes = $tenant_pdo->query("SELECT id, mode_name FROM master_payment_modes WHERE status = 1 ORDER BY id ASC")->fetchAll(PDO::FETCH_ASSOC);
$default_mode_id = !empty($payment_modes) ? $payment_modes[0]['id'] : 0;
$default_mode_name = !empty($payment_modes) ? strtoupper($payment_modes[0]['mode_name']) : 'CASH';

// Ensure the currently assigned bed is available in the dropdown if editing
$current_bed_id = $is_edit ? (int)$edit_adm['bed_id'] : 0;
$available_beds = $tenant_pdo->prepare("
    SELECT b.building_name, bd.id, bd.bed_no, r.room_no 
    FROM master_beds bd 
    JOIN master_rooms r ON bd.room_id = r.id 
    JOIN master_buildings b ON r.building_id = b.id 
    WHERE bd.status = 1 AND bd.org_id = ? 
    AND (bd.id NOT IN (SELECT bed_id FROM ipd_admissions WHERE status = 1 AND org_id = ?) OR bd.id = ?)
    ORDER BY b.building_name, r.room_no, bd.bed_no
");
$available_beds->execute([$org_id, $org_id, $current_bed_id]);
$beds = $available_beds->fetchAll(PDO::FETCH_GROUP|PDO::FETCH_ASSOC);

$today_admissions = $tenant_pdo->query("
    SELECT a.*, p.uhid, p.fullname, p.mobile, bd.bed_no, r.room_no,
           ins.insurance_name, cat.category_name,
           COALESCE((SELECT COUNT(*) FROM ipd_payments ip WHERE ip.ipd_id = a.ipd_id AND ip.org_id = a.org_id AND ip.center_id = a.center_id AND ip.status = 'ACTIVE'), 0) AS payment_count,
           COALESCE((SELECT SUM(CASE WHEN ip.transaction_type = 'REFUND' THEN -ip.total_amount ELSE ip.total_amount END) FROM ipd_payments ip WHERE ip.ipd_id = a.ipd_id AND ip.org_id = a.org_id AND ip.center_id = a.center_id AND ip.status = 'ACTIVE'), a.advance_paid) AS net_paid
    FROM ipd_admissions a
    JOIN patient_master p ON a.patient_id = p.patient_id
    JOIN master_beds bd ON a.bed_id = bd.id
    JOIN master_rooms r ON bd.room_id = r.id
    LEFT JOIN insurance ins ON a.insurance_id = ins.id AND ins.org_id = a.org_id
    LEFT JOIN master_categories cat ON a.category_id = cat.id AND cat.org_id = a.org_id
    WHERE a.org_id = $org_id AND a.status = 1
    ORDER BY a.ipd_id DESC
")->fetchAll(PDO::FETCH_ASSOC);

// ============================================================
// 6. DASHBOARD STATISTICS & BED STATUS QUERY
// ============================================================

try { 
    $tenant_pdo->exec("ALTER TABLE master_rooms ADD COLUMN IF NOT EXISTS category_id INT NULL AFTER building_id");
} catch (Exception $e) { }

$room_categories = [];
try { 
    $room_categories = $tenant_pdo->query("SELECT id, category_name FROM master_room_categories WHERE org_id = $org_id AND status = 1")->fetchAll(PDO::FETCH_ASSOC); 
} catch (Exception $e) { }

$bed_status_query = $tenant_pdo->prepare("
    SELECT 
        b.building_name AS ward_name, 
        r.room_no, 
        bd.id AS bed_id, 
        bd.bed_no, 
        dept.dept_name AS department_name,
        a.ipd_no,
        a.ipd_id,
        p.fullname AS patient_name,
        p.age,
        p.gender,
        a.admission_date,
        d.full_name AS doctor_name,
        rc.category_name AS room_category_name,
        rc.id AS room_category_id,
        patient_cat.category_name AS patient_category_name,
        patient_ins.insurance_name AS patient_insurance_name
    FROM master_beds bd
    JOIN master_rooms r ON bd.room_id = r.id
    JOIN master_buildings b ON r.building_id = b.id
    LEFT JOIN master_room_categories rc ON r.category_id = rc.id
    LEFT JOIN ipd_admissions a ON bd.id = a.bed_id AND a.status = 1 AND a.org_id = bd.org_id
    LEFT JOIN patient_master p ON a.patient_id = p.patient_id
    LEFT JOIN master_doctors d ON a.doctor_id = d.id
    LEFT JOIN master_departments dept ON a.department_id = dept.id
    LEFT JOIN master_categories patient_cat ON patient_cat.id = a.category_id AND patient_cat.org_id = a.org_id
    LEFT JOIN insurance patient_ins ON patient_ins.id = a.insurance_id AND patient_ins.org_id = a.org_id
    WHERE bd.org_id = ? AND bd.status = 1
    ORDER BY b.building_name, rc.category_name, r.room_no, bd.bed_no
");
$bed_status_query->execute([$org_id]);
$all_beds_status = $bed_status_query->fetchAll(PDO::FETCH_ASSOC);

$total_beds = count($all_beds_status);
$occupied_beds = 0;
foreach($all_beds_status as $bed) {
    if(!empty($bed['patient_name'])) $occupied_beds++;
}
$available_beds = $total_beds - $occupied_beds;

require_once __DIR__ . '/layout_header.php';
?>

<style>
/* =========================================================
   GLOBAL UI: DISPLAY TEXT IN UPPERCASE
   ========================================================= */
body, .card, .card-header, .card-body, .form-label, .form-select, .form-control,
.form-check-label, .btn, .badge, .table, .modal, .modal-title, .modal-body,
.modal-footer, .alert, .small, .text-muted, .text-secondary, .text-primary,
.text-danger, .text-success, label, th, td { text-transform: uppercase; }

input[type="number"], input[type="date"], input[type="datetime-local"], input[inputmode="numeric"],
.mob-input, #visit_date_display { text-transform: none; }
.tariff-box { background-color: #f8fafc; border: 1px dashed #cbd5e1; border-radius: 8px; padding: 15px; text-align: center; }
.tariff-box-ipd { background-color: #f0fdf4; border: 1px dashed #86efac; } 

.visit-date-picker-wrap { position: relative; }
.native-date-picker { position: absolute; right: 0; top: 0; width: 38px; height: 31px; opacity: 0; cursor: pointer; z-index: 10; pointer-events: auto; }
#patientSelectionModal .modal-content { border: 0; border-radius: 14px; box-shadow: 0 15px 45px rgba(15, 23, 42, .22); }
#patientSelectionModal .modal-header { background: #eff6ff; border-bottom: 1px solid #dbeafe; }
.patient-popup-item { width: 100%; text-align: left; border: 1px solid #e2e8f0; border-radius: 10px; background: #fff; padding: 10px 12px; margin-bottom: 8px; transition: .15s ease; cursor: pointer; }
.patient-popup-item:hover { border-color: #60a5fa; background: #f8fbff; transform: translateY(-1px); }
.patient-popup-item .name { font-weight: 900; font-size: 12px; color: #0f172a; }
.patient-popup-item .meta { font-size: 10px; color: #64748b; margin-top: 3px; }
.patient-popup-item .uhid { font-size: 10px; color: #2563eb; font-weight: 800; margin-top: 4px; }

/* Dashboard Cards UI */
.nav-pills .nav-link { font-weight: 600; color: #475569; border-radius: 8px; }
.nav-pills .nav-link.active { background-color: #0284c7; color: #fff; }
.bed-stats-box { border-radius: 10px; padding: 15px; color: #fff; display: flex; align-items: center; gap: 15px; }
.status-blink { animation: statusBlink 1.5s infinite; font-weight: 800 !important; }
@keyframes statusBlink { 0%, 100% { opacity: 1; } 50% { opacity: 0.35; } }
</style>

<?php if (!empty($err)): ?>
    <div id="opdRegistrationErrorMessage" class="d-none"><?= htmlspecialchars($err) ?></div>
<?php endif; ?>

<!-- TOP TABS NAVIGATION & FILTERS -->
<div class="bg-white p-2 rounded-3 shadow-sm border mb-3 d-flex justify-content-between align-items-center flex-wrap gap-2">
    <!-- Tabs (Left) -->
    <ul class="nav nav-pills" id="pills-tab" role="tablist" style="margin: 0;">
        <li class="nav-item" role="presentation">
            <button class="nav-link <?= !$is_edit ? 'active' : '' ?> px-4" id="nav-dashboard-tab" data-bs-toggle="pill" data-bs-target="#nav-dashboard" type="button" role="tab"><i class="bi bi-grid-fill me-2"></i>Live Bed Dashboard</button>
        </li>
        <li class="nav-item d-none" role="presentation">
            <button class="nav-link <?= $is_edit ? 'active' : '' ?> px-4" id="nav-admission-tab" data-bs-toggle="pill" data-bs-target="#nav-admission" type="button" role="tab"><i class="bi bi-hospital me-2"></i>Admission Desk & List</button>
        </li>
    </ul>

    <!-- Filters (Right) -->
    <div class="d-flex gap-2 align-items-center <?= $is_edit ? 'd-none' : '' ?>">
        <select id="filterStatus" class="form-select form-select-sm w-auto border-secondary fw-bold" onchange="filterBedTable()">
            <option value="">All Status</option>
            <option value="occupied">Occupied</option>
            <option value="available">Available</option>
        </select>
        <select id="filterRoomCategory" class="form-select form-select-sm w-auto fw-bold" onchange="filterBedTable()">
            <option value="">All Categories</option>
            <?php foreach($room_categories as $rcat): ?>
                <option value="<?= $rcat['id'] ?>"><?= htmlspecialchars($rcat['category_name']) ?></option>
            <?php endforeach; ?>
        </select>
        <input type="text" id="searchBed" class="form-control form-control-sm w-auto" style="min-width: 220px;" placeholder="Search Bed, Room, Patient..." onkeyup="filterBedTable()">
    </div>
</div>

<div class="tab-content" id="pills-tabContent">

    <!-- ========================================== -->
    <!-- TAB 1: LIVE BED DASHBOARD (LIST VIEW) -->
    <!-- ========================================== -->
    <div class="tab-pane fade <?= !$is_edit ? 'show active' : '' ?>" id="nav-dashboard" role="tabpanel">
        <div class="card border-0 shadow-sm rounded-3">
            <div class="card-header bg-white py-2 px-3 border-bottom">
                <h6 class="mb-0 fw-bold text-dark small text-nowrap"><i class="bi bi-hospital-fill text-primary me-2"></i>Live Ward & Bed Status</h6>
            </div>
            <div class="table-responsive" style="max-height: 500px;">
                <table class="table table-hover align-middle mb-0 small" id="bedTable">
                    <thead class="table-light sticky-top">
                        <tr>
                            <th class="ps-3">Room No.</th>
                            <th>Bed No.</th>
                            <th>Department</th>
                            <th>Patient Details</th>
                            <th>Admitting Doctor</th>
                            <th>Admission Date</th>
                            <th class="text-end pe-3">Action</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if(empty($all_beds_status)): ?>
                            <tr><td colspan="7" class="text-center py-4 text-muted">No beds found. Add beds in master settings.</td></tr>
                        <?php else: ?>
                            <?php 
                            $current_group = "";
                            foreach($all_beds_status as $room): 
                                // Grouping Logic by Category & Ward
                                $group_name = strtoupper($room['ward_name'] . ' - ' . ($room['room_category_name'] ?? 'GENERAL WARD'));
                                if ($current_group !== $group_name):
                                    $current_group = $group_name;
                            ?>
                                <tr class="table-secondary group-header border-top border-dark" data-category-id="<?= $room['room_category_id'] ?? '' ?>">
                                    <td colspan="7" class="fw-bold text-dark py-2 ps-3">
                                        <i class="bi bi-diagram-3-fill text-primary me-2"></i><?= htmlspecialchars($group_name) ?>
                                    </td>
                                </tr>
                            <?php endif; ?>
                            
                                <tr class="bed-row <?= !empty($room['patient_name']) ? 'table-danger bg-opacity-10' : '' ?>" data-category-id="<?= $room['room_category_id'] ?? '' ?>" data-status="<?= !empty($room['patient_name']) ? 'occupied' : 'available' ?>">
                                    <td class="ps-3 fw-semibold text-secondary"><?= htmlspecialchars($room['room_no']) ?></td>
                                    <td class="fw-bold text-primary font-monospace"><?= htmlspecialchars($room['bed_no']) ?></td>
                                    <td class="fw-bold text-secondary"><?= htmlspecialchars($room['department_name'] ?? 'N/A') ?></td>
                                    <td>
                                        <?php if(!empty($room['patient_name'])): ?>
                                            <div class="fw-bold text-dark"><?= htmlspecialchars($room['patient_name']) ?></div>
                                            <div class="text-muted" style="font-size: 10px;">
                                                <span class="text-danger fw-bold">#<?= htmlspecialchars($room['ipd_no']) ?></span> | 
                                                <?= !empty($room['age']) ? $room['age'].' Yrs' : '' ?> <?= !empty($room['gender']) ? '• '.$room['gender'] : '' ?>
                                            </div>
                                            <div class=\"mt-1\" style=\"font-size: 10px;\">
                                                <span class=\"text-primary fw-semibold\">CATEGORY:</span> <?= htmlspecialchars($room['patient_category_name'] ?? 'N/A') ?>
                                                <span class=\"text-muted mx-1\">|</span>
                                                <span class=\"text-success fw-semibold\">INSURANCE:</span> <?= htmlspecialchars($room['patient_insurance_name'] ?? 'CASH / BASE') ?>
                                            </div>
                                        <?php else: ?>
                                            <span class="text-muted fst-italic">Empty</span>
                                        <?php endif; ?>
                                    </td>
                                    <td class="fw-semibold text-secondary"><?= !empty($room['doctor_name']) ? 'DR. '.htmlspecialchars(preg_replace('/^(?:DR\.?\s*)+/i', '', trim((string)$room['doctor_name']))) : '-' ?></td>
                                    <td class="text-muted font-monospace"><?= !empty($room['admission_date']) ? date('d-M-Y h:i A', strtotime($room['admission_date'])) : '-' ?></td>
                                    <td class="text-end pe-3">
                                        <?php if(empty($room['patient_name'])): ?>
                                            <button type="button" class="btn btn-sm btn-outline-primary py-0 px-2 fw-bold d-inline-flex align-items-center" style="font-size: 10px;" onclick="admitToBed(<?= $room['bed_id'] ?>)">
                                                <i class="bi bi-plus-circle me-1"></i> ADMIT
                                            </button>
                                        <?php else: ?>
                                            <div class="dropdown">
                                                <button class="btn btn-sm btn-primary dropdown-toggle py-0 px-2 fw-bold" style="font-size: 10px;" type="button" data-bs-toggle="dropdown">
                                                    MANAGE PATIENT
                                                </button>
                                                <ul class="dropdown-menu dropdown-menu-end shadow-sm border-0 mt-1" style="font-size: 11px;">
                                                    <li><a class="dropdown-item fw-bold py-2 text-dark" href="ipd_nurse_station.php?ipd_id=<?= $room['ipd_id'] ?>"><i class="bi bi-heart-pulse text-danger me-2"></i>Nurse Station</a></li>
                                                    <li><a class="dropdown-item fw-bold py-2 text-success" href="ipd_billing.php?ipd_id=<?= $room['ipd_id'] ?>&focus=advance#paymentsLedgerCard"><i class="bi bi-wallet2 text-success me-2"></i>Add Advance</a></li>
                                                    <li><button type="button" class="dropdown-item fw-bold py-2 text-dark" onclick="openBedTransfer(<?= (int)$room['ipd_id'] ?>, <?= (int)$room['bed_id'] ?>, <?= htmlspecialchars(json_encode($room['patient_name']), ENT_QUOTES, 'UTF-8') ?>)"><i class="bi bi-arrow-left-right text-warning me-2"></i>Transfer Bed</button></li>
                                                    <li><a class="dropdown-item fw-bold py-2 text-dark" href="ipd_billing.php?ipd_id=<?= $room['ipd_id'] ?>"><i class="bi bi-receipt text-primary me-2"></i>Billing & Discharge</a></li>
                                                    <li><a class="dropdown-item fw-bold py-2 text-dark" href="ipd_discharge_summary.php?ipd_id=<?= $room['ipd_id'] ?>"><i class="bi bi-journal-text text-success me-2"></i>Discharge Summary</a></li>
                                                </ul>
                                            </div>
                                        <?php endif; ?>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>

    <!-- ========================================== -->
    <!-- TAB 2: ADMISSION DESK & LIST -->
    <!-- ========================================== -->
    <div class="tab-pane fade <?= $is_edit ? 'show active' : '' ?>" id="nav-admission" role="tabpanel">
        <div class="row g-3">
            <div class="col-12">
                <div class="card border-0 shadow-sm rounded-3 <?= $is_edit ? 'border-top border-warning border-3' : '' ?>">
                    <div class="card-header bg-white py-2 px-3 border-bottom d-flex justify-content-between align-items-center">
                        <?php if($is_edit): ?>
                            <h6 class="mb-0 fw-bold text-dark small"><i class="bi bi-pencil-square text-warning me-2 fs-6"></i>EDIT ADMISSION - <span class="text-primary"><?= htmlspecialchars($edit_adm['ipd_no']) ?></span></h6>
                            <a href="ipd_admission.php" class="btn btn-sm btn-outline-secondary fw-bold px-2 py-0" style="font-size: 10px;">CANCEL EDIT</a>
                        <?php else: ?>
                            <h6 class="mb-0 fw-bold text-dark small"><i class="bi bi-hospital text-primary me-2"></i>New IPD Admission</h6>
                            <button type="button" class="btn btn-sm btn-outline-dark fw-bold px-2 py-0" style="font-size: 10px;" onclick="document.getElementById('nav-dashboard-tab').click()">
                                <i class="bi bi-arrow-left me-1"></i> BACK TO BEDS
                            </button>
                        <?php endif; ?>
                    </div>
                    <div class="card-body p-3">
                        <form method="POST" id="opdForm">
                            <?php if($is_edit): ?>
                                <input type="hidden" name="update_full_admission" value="1">
                                <input type="hidden" name="edit_ipd_id" value="<?= $edit_adm['ipd_id'] ?>">
                                <input type="hidden" name="edit_patient_id" value="<?= $edit_adm['patient_id'] ?>">
                            <?php else: ?>
                                <input type="hidden" name="admit_patient" value="1">
                                <input type="hidden" name="existing_patient_id" id="existing_patient_id" value="0">
                                <input type="hidden" name="modal_total_paid" id="modal_total_paid" value="0">
                                <input type="hidden" name="payment_breakdown_json" id="payment_breakdown_json" value="">
                                <input type="hidden" name="summary_payment_mode" id="summary_payment_mode" value="Unpaid (₹0)">
                                <input type="hidden" name="primary_payment_mode_id" id="primary_payment_mode_id" value="<?= $default_mode_id ?>">
                                <input type="hidden" name="adm_discount_type" id="adm_discount_type" value="fixed">
                                <input type="hidden" name="adm_discount_value" id="adm_discount_value" value="0">
                                <input type="hidden" name="adm_discount_reason" id="adm_discount_reason" value="">
                            <?php endif; ?>

                            <!-- Patient Info Row -->
                            <div class="d-flex flex-wrap gap-2 mb-3 pb-3 border-bottom">
                                <div style="flex: 1 1 13%; min-width: 120px;">
                                    <label class="form-label small fw-semibold text-secondary mb-1">Admission Date *</label>
                                    <div class="visit-date-picker-wrap">
                                        <?php $def_date = $is_edit ? date('Y-m-d', strtotime($edit_adm['admission_date'])) : date('Y-m-d'); ?>
                                        <input type="hidden" name="visit_date" id="visit_date" value="<?= $def_date ?>">
                                        <input type="date" id="visit_date_display" class="form-control form-control-sm text-dark fw-bold" value="<?= $def_date ?>" required>
                                    </div>
                                </div>
                                <div style="flex: 1 1 17%; min-width: 150px;">
                                    <label class="form-label small fw-semibold mb-1">Mobile Number(s) *</label>
                                    <div id="mobile_wrapper" style="width:100%;">
                                        <?php 
                                            $mobs = $is_edit && !empty($edit_adm['mobile']) ? explode(',', $edit_adm['mobile']) : [''];
                                            foreach($mobs as $idx => $m):
                                                $m = trim($m);
                                        ?>
                                        <div class="input-group input-group-sm mb-1 mob-row">
                                            <input type="text" name="mobile[]" <?= $idx===0?'id="primary_mobile"':'' ?> class="form-control form-control-sm mob-input" value="<?= htmlspecialchars($m) ?>" placeholder="Mobile No" maxlength="10" oninput="this.value = this.value.replace(/[^0-9]/g, ''); updateMobCount(this, <?= $idx ?>); <?= $idx===0?'lookupPatientByMobile(this.value)':'' ?>" required>
                                            <span class="input-group-text <?= strlen($m)==10?'text-success fw-bold':'text-muted' ?>" id="mob_count_<?= $idx ?>" style="font-size:0.7rem; min-width:45px; text-align:center;"><?= strlen($m) ?>/10</span>
                                            <?php if($idx===0): ?>
                                                <button type="button" class="btn btn-outline-primary" onclick="addMobileField()"><i class="bi bi-plus-lg"></i></button>
                                            <?php else: ?>
                                                <button type="button" class="btn btn-outline-danger" onclick="this.closest('.mob-row').remove()"><i class="bi bi-trash"></i></button>
                                            <?php endif; ?>
                                        </div>
                                        <?php endforeach; ?>
                                    </div>
                                </div>
                                <div style="flex: 1 1 18%; min-width: 170px;">
                                    <label class="form-label small fw-semibold mb-1">Patient Full Name *</label>
                                    <div class="input-group input-group-sm">
                                        <input type="text" name="fullname" id="fullname_input" class="form-control form-control-sm text-capitalize" value="<?= $is_edit ? htmlspecialchars($edit_adm['fullname']) : '' ?>" placeholder="Search by Name or Type" required <?= !$is_edit ? 'oninput="lookupPatientByName(this.value)"' : '' ?>>
                                        <?php if (!$is_edit): ?>
                                            <button type="button" class="btn btn-outline-primary" onclick="lookupPatientByName(document.getElementById('fullname_input').value, true)" title="Search Patient Master"><i class="bi bi-search"></i></button>
                                        <?php endif; ?>
                                    </div>
                                </div>
                                <div style="flex: 1 1 14%; min-width: 130px;">
                                    <label class="form-label small fw-semibold text-secondary mb-1">UHID</label>
                                    <input type="text" id="patient_uhid" class="form-control form-control-sm bg-light font-monospace <?= $is_edit ? 'text-success fw-bold' : 'text-muted' ?>" value="<?= $is_edit ? htmlspecialchars($edit_adm['uhid']) : '' ?>" placeholder="AUTO GENERATED" readonly>
                                </div>
                                <div style="flex: 1 1 10%; min-width: 90px;">
                                    <label class="form-label small fw-semibold mb-1">Gender *</label>
                                    <select name="gender" id="gender" class="form-select form-select-sm px-2" required>
                                        <option value="" disabled <?= !$is_edit ? 'selected' : '' ?>>Select</option>
                                        <option value="Male" <?= ($is_edit && $edit_adm['gender']=='Male') ? 'selected' : '' ?>>Male</option>
                                        <option value="Female" <?= ($is_edit && $edit_adm['gender']=='Female') ? 'selected' : '' ?>>Female</option>
                                        <option value="Other" <?= ($is_edit && $edit_adm['gender']=='Other') ? 'selected' : '' ?>>Other</option>
                                    </select>
                                </div>
                                <div style="flex: 1 1 23%; min-width: 200px;">
                                    <label class="form-label small fw-semibold mb-1">DOB / Age *</label>
                                    <div class="d-flex align-items-center gap-1">
                                        <div class="visit-date-picker-wrap flex-grow-1" style="min-width: 0;">
                                            <div class="input-group input-group-sm w-100">
                                                <input type="hidden" name="dob" id="dob" value="<?= $is_edit ? htmlspecialchars($edit_adm['dob']) : '' ?>">
                                                <input type="text" id="dob_display" class="form-control text-dark fw-bold px-1 text-center" value="<?= $is_edit && !empty($edit_adm['dob']) ? date('d-m-Y', strtotime($edit_adm['dob'])) : '' ?>" placeholder="DD-MM-YYYY" maxlength="10" autocomplete="off" inputmode="text">
                                                <button type="button" class="btn btn-outline-primary px-2" id="dob_calendar_btn" title="Select Date of Birth" onclick="openDobPicker()"><i class="bi bi-calendar3"></i></button>
                                            </div>
                                            <input type="date" id="dob_picker" class="native-date-picker" value="<?= $is_edit ? htmlspecialchars($edit_adm['dob']) : '' ?>" max="<?= date('Y-m-d') ?>">
                                        </div>
                                        <div class="input-group input-group-sm" style="width: 85px; flex-shrink: 0;">
                                            <input type="number" id="age" name="age" class="form-control form-control-sm px-1 text-center" value="<?= $is_edit ? (int)$edit_adm['age'] : '' ?>" placeholder="Age" min="0" max="150" step="1">
                                            <span class="input-group-text px-1" style="font-size: 10px;">YRS</span>
                                        </div>
                                    </div>
                                </div>
                            </div>

                            <!-- Clinic Info & Advance Row -->
                            <div class="row g-2 mb-2">
                                <div class="col-md-8">
                                    <!-- Row 1 of inputs -->
                                    <div class="row g-2">
                                        <div class="col-md-4">
                                            <div class="d-flex justify-content-between align-items-center mb-1">
                                                <label class="form-label small fw-semibold text-primary mb-0">Department</label>
                                                <button type="button" class="btn btn-sm py-0 px-1 btn-outline-primary" style="font-size: 10px; line-height: 1;" onclick="openMasterPopup('department', 'Add New Department')" title="Quick Add"><i class="bi bi-plus-lg"></i></button>
                                            </div>
                                            <select name="department_id" id="department_id" class="form-select form-select-sm" onchange="filterDoctors()">
                                                <option value="">-- Select --</option>
                                                <?php foreach ($departments as $dept): ?>
                                                    <option value="<?= $dept['id'] ?>" <?= ($is_edit && $edit_adm['department_id']==$dept['id']) ? 'selected' : '' ?>><?= htmlspecialchars($dept['dept_name']) ?></option>
                                                <?php endforeach; ?>
                                            </select>
                                        </div>
                                        <div class="col-md-4">
                                            <div class="d-flex justify-content-between align-items-center mb-1">
                                                <label class="form-label small fw-semibold text-primary mb-0">Admitting Doctor *</label>
                                                <button type="button" class="btn btn-sm py-0 px-1 btn-outline-primary" style="font-size: 10px; line-height: 1;" onclick="openMasterPopup('doctor', 'Add New Doctor')" title="Quick Add"><i class="bi bi-plus-lg"></i></button>
                                            </div>
                                            <select name="doctor_id" id="doctor_id" class="form-select form-select-sm" required>
                                                <option value="">-- Select --</option>
                                                <?php foreach ($doctors as $doc): ?>
                                                    <option value="<?= $doc['id'] ?>" data-dept="<?= $doc['department_id'] ?>" <?= ($is_edit && $edit_adm['doctor_id']==$doc['id']) ? 'selected' : '' ?>><?= htmlspecialchars($doc['full_name']) ?></option>
                                                <?php endforeach; ?>
                                            </select>
                                        </div>
                                        <div class="col-md-4">
                                            <div class="d-flex justify-content-between align-items-center mb-1">
                                                <label class="form-label small fw-semibold text-primary mb-0">Service *</label>
                                                <button type="button" class="btn btn-sm py-0 px-1 btn-outline-primary" style="font-size: 10px; line-height: 1;" onclick="openMasterPopup('service', 'Add New Service')" title="Quick Add"><i class="bi bi-plus-lg"></i></button>
                                            </div>
                                            <select name="service_id" id="service_id" class="form-select form-select-sm" required>
                                                <option value="">-- Select --</option>
                                                <?php foreach ($services as $srv): 
                                                    $s_name = trim(strtoupper($srv['service_name']));
                                                    if(empty($s_name) || $s_name === '-- SELECT --' || $s_name === 'SELECT') continue;
                                                ?>
                                                    <option value="<?= $srv['id'] ?>" <?= ($is_edit && ($edit_adm['service_id'] ?? 0)==$srv['id']) ? 'selected' : '' ?>><?= htmlspecialchars($srv['service_name']) ?></option>
                                                <?php endforeach; ?>
                                            </select>
                                        </div>
                                    </div>
                                    
                                    <!-- Row 2 of inputs -->
                                    <div class="row g-2 mt-3">
                                        <div class="col-md-4">
                                            <div class="d-flex justify-content-between align-items-center mb-1">
                                                <label class="form-label small fw-semibold text-primary mb-0">Category *</label>
                                                <button type="button" class="btn btn-sm py-0 px-1 btn-outline-primary" style="font-size: 10px; line-height: 1;" onclick="openMasterPopup('category', 'Add New Category')" title="Quick Add"><i class="bi bi-plus-lg"></i></button>
                                            </div>
                                            <select name="category_id" id="category_id" class="form-select form-select-sm" required>
                                                <option value="">-- Select --</option>
                                                <?php foreach ($categories as $cat): ?>
                                                    <option value="<?= $cat['id'] ?>" <?= ($is_edit && $edit_adm['category_id']==$cat['id']) ? 'selected' : '' ?>><?= htmlspecialchars($cat['category_name']) ?></option>
                                                <?php endforeach; ?>
                                            </select>
                                        </div>
                                        <div class="col-md-4">
                                            <div class="d-flex justify-content-between align-items-center mb-1">
                                                <label class="form-label small fw-semibold text-primary mb-0">Insurance / Provider</label>
                                                <button type="button" class="btn btn-sm py-0 px-1 btn-outline-primary" style="font-size: 10px; line-height: 1;" onclick="openMasterPopup('insurance', 'Add New Insurance')" title="Quick Add"><i class="bi bi-plus-lg"></i></button>
                                            </div>
                                            <select name="insurance_id" id="insurance_id" class="form-select form-select-sm">
                                                <option value="">-- BASE (NO INSURANCE) --</option>
                                                <?php foreach ($insurances as $ins): ?>
                                                    <option value="<?= $ins['id'] ?>" data-cat="<?= $ins['category_id'] ?>" <?= ($is_edit && $edit_adm['insurance_id']==$ins['id']) ? 'selected' : '' ?>><?= htmlspecialchars($ins['insurance_name']) ?></option>
                                                <?php endforeach; ?>
                                            </select>
                                        </div>
                                        <div class="col-md-4">
                                            <label class="form-label small fw-bold text-success mb-1">Assign Bed / Room *</label>
                                            <select name="bed_id" class="form-select form-select-sm border-success fw-bold" required>
                                                <option value="">-- Select Bed --</option>
                                                <?php foreach ($beds as $building_name => $bed_list): ?>
                                                    <optgroup label="<?= htmlspecialchars($building_name) ?>">
                                                        <?php foreach ($bed_list as $b): ?>
                                                            <option value="<?= $b['id'] ?>" <?= ($is_edit && $edit_adm['bed_id']==$b['id']) ? 'selected' : '' ?>><?= htmlspecialchars($b['room_no'] . ' - ' . $b['bed_no']) ?></option>
                                                        <?php endforeach; ?>
                                                    </optgroup>
                                                <?php endforeach; ?>
                                            </select>
                                        </div>
                                    </div>
                                </div>

                                <div class="col-md-4">
                                    <?php if($is_edit): ?>
                                        <?php $editNetPaid = isset($edit_fin_summary) ? (float)$edit_fin_summary['net_paid'] : (float)$edit_adm['advance_paid']; ?>
                                        <div class="tariff-box tariff-box-ipd h-100 d-flex flex-column align-items-center justify-content-center bg-light border-warning border p-2">
                                            <span class="d-block text-secondary small fw-bold mb-1">Total Net Paid (Advance / Deposits)</span>
                                            <h3 class="text-success fw-bold m-0">₹<?= number_format($editNetPaid, 2) ?></h3>
                                            <span class="badge bg-white text-dark border mt-1"><?= htmlspecialchars($edit_adm['payment_mode']) ?></span>
                                            <a href="ipd_billing.php?ipd_id=<?= (int)$edit_id ?>#paymentsLedgerCard" class="btn btn-outline-primary btn-sm w-100 fw-semibold mt-2 mb-auto" style="font-size: 11px;">
                                                <i class="bi bi-receipt me-1"></i> Manage Payments / Receipts
                                            </a>
                                            <button type="submit" class="btn btn-warning btn-sm w-100 fw-bold shadow-sm py-2 mt-2">
                                                <i class="bi bi-save me-1"></i> UPDATE ADMISSION
                                            </button>
                                        </div>
                                    <?php else: ?>
                                        <div class="tariff-box tariff-box-ipd h-100 d-flex flex-column align-items-center justify-content-center p-2">
                                            <span class="d-block text-secondary small fw-bold mb-1">Initial Advance Deposit</span>
                                            <div class="input-group mb-2 px-3">
                                                <span class="input-group-text fw-bold">₹</span>
                                                <input type="number" id="input_advance" class="form-control text-center fw-bold fs-5" placeholder="0.00" value="0.00" min="0" step="0.01" oninput="updateSummaryMode()" onkeyup="updateSummaryMode()">
                                            </div>
                                            <button type="button" class="btn btn-outline-success btn-sm w-100 fw-semibold mb-2" data-bs-toggle="modal" data-bs-target="#paymentModal" onclick="syncModalFromAdvance()" style="font-size: 11px;">
                                                <i class="bi bi-wallet2 me-1"></i> <span id="paymentSummaryText">MAKE PAYMENT</span>
                                            </button>
                                            <button type="submit" class="btn btn-success btn-sm w-100 fw-bold shadow-sm py-2">
                                                <i class="bi bi-check-circle-fill me-1"></i> Admit Patient
                                            </button>
                                        </div>
                                    <?php endif; ?>
                                </div>
                            </div>
                        </form>
                    </div>
                </div>
            </div>

            <!-- CURRENT ADMITTED PATIENTS TABLE -->
            <div class="col-12 mt-2">
                <div class="card border-0 shadow-sm rounded-3">
                    <div class="py-2 px-3 border-bottom bg-white rounded-top-3 d-flex justify-content-between align-items-center">
                        <h6 class="fw-bold text-dark m-0 small"><i class="bi bi-list-check text-primary me-2"></i>Currently Admitted Patients</h6>
                        <input type="text" id="searchAdmitted" class="form-control form-control-sm w-25" placeholder="Search Name, UHID, IPD No...">
                    </div>
                    <div class="table-responsive">
                        <table class="table table-hover align-middle mb-0 small" id="admittedPatientsTable">
                            <thead class="table-light">
                                <tr>
                                    <th class="ps-3">IPD No.</th>
                                    <th>Date / Time</th>
                                    <th>Patient Details</th>
                                    <th>Bed Allocated</th>
                                    <th>Advance Paid</th>
                                    <th>Status</th>
                                    <th class="text-end pe-3">Action</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php if (empty($today_admissions)): ?>
                                    <tr><td colspan="7" class="text-center py-4 text-muted">No admitted patients.</td></tr>
                                <?php else: ?>
                                    <?php foreach ($today_admissions as $adm): ?>
                                    <tr class="<?= ($edit_id == $adm['ipd_id']) ? 'table-warning' : '' ?>">
                                        <td class="ps-3 fw-bold text-primary font-monospace"><?= htmlspecialchars($adm['ipd_no']) ?></td>
                                        <td><?= date('d-m-Y h:i A', strtotime($adm['admission_date'])) ?></td>
                                        <td>
                                            <div class="fw-bold"><?= htmlspecialchars($adm['fullname']) ?></div>
                                            <small class="text-muted"><?= htmlspecialchars($adm['uhid']) ?> | <?= htmlspecialchars($adm['mobile']) ?></small><br>
                                            <!-- Insurance Display -->
                                            <div class="mt-1 d-flex flex-wrap gap-1 align-items-center">
                                                <span class="badge bg-primary-subtle text-primary border border-primary px-1" style="font-size: 9px;">CATEGORY: <?= !empty($adm['category_name']) ? htmlspecialchars($adm['category_name']) : 'N/A' ?></span>
                                                <span class="badge bg-info-subtle text-info border border-info px-1" style="font-size: 9px;"><i class="bi bi-shield-check me-1"></i><?= !empty($adm['insurance_name']) ? htmlspecialchars($adm['insurance_name']) : 'CASH / BASE (NO INSURANCE)' ?></span>
                                            </div>
                                        </td>
                                        <td><span class="badge bg-primary-subtle text-primary border border-primary px-2"><?= htmlspecialchars($adm['room_no'] . ' - ' . $adm['bed_no']) ?></span></td>
                                        <td>
                                            <div class="fw-bold text-success">₹<?= number_format((float)$adm['net_paid'], 2) ?></div>
                                            <small class="text-secondary d-block"><?= htmlspecialchars($adm['payment_mode']) ?></small>
                                            <?php if ((int)$adm['payment_count'] > 0): ?>
                                                <span class="badge bg-success-subtle text-success border border-success" style="font-size:9px;"><?= (int)$adm['payment_count'] ?> Receipt<?= (int)$adm['payment_count'] > 1 ? 's' : '' ?></span>
                                            <?php endif; ?>
                                        </td>
                                        <td>
                                            <?php if((int)$adm['status'] === 1): ?>
                                                <span class="badge bg-warning-subtle text-warning border border-warning px-2">Admitted</span>
                                            <?php else: ?>
                                                <span class="badge bg-success-subtle text-success border border-success px-2">Discharged</span>
                                            <?php endif; ?>
                                        </td>
                                        <td class="text-end pe-3 align-middle">
                                            <div class="dropdown">
                                                <button class="btn btn-sm btn-outline-dark dropdown-toggle py-1 px-2 fw-bold" style="font-size: 10px;" type="button" data-bs-toggle="dropdown">
                                                    OPTIONS
                                                </button>
                                                <ul class="dropdown-menu dropdown-menu-end shadow-sm border-0 mt-1" style="font-size: 11px;">
                                                    <li><a class="dropdown-item fw-bold py-2 text-dark" href="ipd_nurse_station.php?ipd_id=<?= $adm['ipd_id'] ?>"><i class="bi bi-heart-pulse text-danger me-2"></i>Nurse Station</a></li>
                                                    <li><a class="dropdown-item fw-bold py-2 text-success" href="ipd_billing.php?ipd_id=<?= $adm['ipd_id'] ?>&focus=advance#paymentsLedgerCard"><i class="bi bi-wallet2 text-success me-2"></i>Add Advance</a></li>
                                                    <li><a class="dropdown-item fw-bold py-2 text-dark" href="ipd_billing.php?ipd_id=<?= $adm['ipd_id'] ?>"><i class="bi bi-receipt text-primary me-2"></i>Billing & Discharge</a></li>
                                                    <li><a class="dropdown-item fw-bold py-2 text-dark" href="ipd_discharge_summary.php?ipd_id=<?= $adm['ipd_id'] ?>"><i class="bi bi-journal-text text-success me-2"></i>Discharge Summary</a></li>
                                                    <li><hr class="dropdown-divider"></li>
                                                    <li><a class="dropdown-item fw-bold py-2 text-warning bg-warning-subtle" href="?edit_id=<?= $adm['ipd_id'] ?>"><i class="bi bi-pencil me-2"></i>Edit Admission</a></li>
                                                    <li><a class="dropdown-item fw-bold py-2 text-secondary bg-light" href="?action=print&ipd_id=<?= $adm['ipd_id'] ?>" target="_blank"><i class="bi bi-printer me-2"></i>Print Receipt</a></li>
                                                </ul>
                                            </div>
                                        </td>
                                    </tr>
                                    <?php endforeach; ?>
                                <?php endif; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
        </div>
    </div>
</div>

<!-- ============================================================== -->
<!-- MODALS (PAYMENT, SEARCH & MASTER QUICK ADD) -->
<!-- ============================================================== -->

<!-- Payment Modal -->
<div class="modal fade" id="paymentModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content border-0 shadow rounded-3">
            <div class="modal-header bg-light py-2 px-3 border-bottom">
                <h6 class="modal-title fw-bold m-0"><i class="bi bi-wallet2 text-primary me-2"></i>Make Payment &amp; Discount</h6>
                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body p-3">
                <div class="small fw-bold text-secondary mb-2">SELECT PAYMENT MODE(S)</div>
                <?php foreach($payment_modes as $pm): ?>
                    <?php 
                        $pm_id = $pm['id'];
                        $pm_name = htmlspecialchars(strtoupper($pm['mode_name']));
                        $is_cash = (strtolower($pm['mode_name']) === 'cash'); 
                    ?>
                    <div class="mb-2 pb-2 border-bottom">
                        <div class="form-check mb-1">
                            <input class="form-check-input pay-check" type="checkbox" id="check_mode_<?= $pm_id ?>" value="<?= $pm_id ?>" data-name="<?= $pm_name ?>" onchange="togglePaymentInputs(<?= $pm_id ?>)">
                            <label class="form-check-label fw-bold small" for="check_mode_<?= $pm_id ?>"><?= $pm_name ?></label>
                        </div>
                        <div id="div_input_mode_<?= $pm_id ?>" class="ps-4" style="display: none;">
                            <div class="input-group input-group-sm mb-1">
                                <span class="input-group-text bg-white fw-bold">₹</span>
                                <input type="number" id="amt_mode_<?= $pm_id ?>" class="form-control pay-amt fw-bold text-dark" placeholder="0.00" min="0" step="0.01" oninput="calculateModalTotals()" onkeyup="calculateModalTotals()">
                            </div>
                            <?php if(!$is_cash): ?>
                                <input type="text" id="ref_mode_<?= $pm_id ?>" class="form-control form-control-sm font-monospace mt-1" style="font-size: 0.75rem;" placeholder="Ref / UTR No.">
                            <?php endif; ?>
                        </div>
                    </div>
                <?php endforeach; ?>

                <div class="border rounded-2 p-2 bg-warning-subtle mb-3 mt-2">
                    <div class="small fw-bold text-dark mb-1"><i class="bi bi-percent text-warning me-1"></i>DISCOUNT (OPTIONAL)</div>
                    <div class="row g-2">
                        <div class="col-4">
                            <select id="modal_disc_type" class="form-select form-select-sm fw-semibold" onchange="calculateModalTotals()">
                                <option value="fixed">₹ Fixed</option>
                                <option value="percent">% Percent</option>
                            </select>
                        </div>
                        <div class="col-4">
                            <input type="number" id="modal_disc_value" class="form-control form-control-sm fw-bold" min="0" step="0.01" placeholder="0.00" oninput="calculateModalTotals()">
                        </div>
                        <div class="col-4">
                            <input type="text" id="modal_disc_reason" class="form-control form-control-sm" maxlength="255" placeholder="Reason">
                        </div>
                    </div>
                </div>

                <div class="bg-light p-2 rounded-2 small border mb-3">
                    <div class="d-flex justify-content-between">
                        <span class="text-secondary fw-semibold">Total Payment Received:</span>
                        <strong class="text-success" id="modalTotalPaid">₹0.00</strong>
                    </div>
                    <div class="d-flex justify-content-between mt-1">
                        <span class="text-secondary fw-semibold">Discount Applied:</span>
                        <strong class="text-warning" id="modalDiscountPreview">₹0.00</strong>
                    </div>
                </div>
                <button type="button" class="btn btn-primary btn-sm w-100 fw-semibold" data-bs-dismiss="modal" onclick="applyModalPayment()">Confirm Payment</button>
            </div>
        </div>
    </div>
</div>

<!-- Patient Selection Modal -->
<div class="modal fade" id="patientSelectionModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered modal-sm">
        <div class="modal-content overflow-hidden">
            <div class="modal-header py-3">
                <div><div class="fw-bold text-primary">REGISTERED PATIENTS FOUND</div><div class="small text-muted">MULTIPLE FAMILY MEMBERS.</div></div>
                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body p-3"><div id="patientSelectionList"></div></div>
        </div>
    </div>
</div>

<!-- IPD BED TRANSFER MODAL -->
<div class="modal fade" id="bedTransferModal" tabindex="-1" aria-hidden="true">
  <div class="modal-dialog modal-dialog-centered"><div class="modal-content border-0 shadow">
    <div class="modal-header bg-light py-2"><h6 class="modal-title fw-bold"><i class="bi bi-arrow-left-right text-warning me-2"></i>TRANSFER PATIENT BED</h6><button type="button" class="btn-close" data-bs-dismiss="modal"></button></div>
    <form method="POST"><div class="modal-body">
      <input type="hidden" name="transfer_ipd_bed" value="1"><input type="hidden" name="transfer_ipd_id" id="transfer_ipd_id"><input type="hidden" name="current_bed_id" id="transfer_current_bed_id">
      <div class="mb-2"><label class="form-label small fw-bold">PATIENT</label><input id="transfer_patient_name" class="form-control form-control-sm bg-light" readonly></div>
      <div class="mb-2"><label class="form-label small fw-bold">DESTINATION BED *</label><select name="target_bed_id" id="transfer_target_bed_id" class="form-select form-select-sm" required><option value="">SELECT AVAILABLE BED</option>
      <?php foreach ($all_beds_status as $bedOption): if (empty($bedOption['patient_name'])): ?>
        <option value="<?= (int)$bedOption['bed_id'] ?>"><?= htmlspecialchars(($bedOption['ward_name'] ?? 'WARD').' / ROOM '.($bedOption['room_no'] ?? '').' / BED '.($bedOption['bed_no'] ?? '')) ?></option>
      <?php endif; endforeach; ?>
      </select></div>
      <div><label class="form-label small fw-bold">REASON (OPTIONAL)</label><textarea name="transfer_reason" class="form-control form-control-sm" rows="2" placeholder="E.G. SHIFT TO ICU / BED MAINTENANCE"></textarea></div>
      <div class="alert alert-warning small mt-3 mb-0 py-2">PATIENT ADMISSION AND BILLING WILL REMAIN ACTIVE. ONLY BED ASSIGNMENT WILL CHANGE.</div>
    </div><div class="modal-footer py-2"><button type="button" class="btn btn-light btn-sm" data-bs-dismiss="modal">CANCEL</button><button type="submit" class="btn btn-warning btn-sm fw-bold">CONFIRM TRANSFER</button></div></form>
  </div></div>
</div>

<!-- Quick Add Master Modal -->
<div class="modal fade" id="quickMasterModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-sm modal-dialog-centered">
        <div class="modal-content border-0 shadow rounded-3">
            <div class="modal-header bg-light py-2 px-3 border-bottom">
                <h6 class="modal-title fw-bold text-primary m-0" id="quickMasterTitle">Add New Master</h6>
                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body p-3">
                <form id="quickMasterForm" onsubmit="submitQuickMaster(event)">
                    <input type="hidden" id="quickMasterType" name="type">
                    <input type="hidden" id="quickMasterParentId" name="parent_id">
                    <div class="mb-3">
                        <label class="form-label small fw-semibold">Name *</label>
                        <input type="text" id="quickMasterName" name="name" class="form-control form-control-sm text-uppercase" required placeholder="Enter Name">
                    </div>
                    <button type="submit" class="btn btn-primary btn-sm w-100 fw-bold" id="quickMasterSaveBtn">SAVE</button>
                </form>
            </div>
        </div>
    </div>
</div>

<script src="https://cdn.jsdelivr.net/npm/sweetalert2@11"></script>
<script>
<?php if (isset($_SESSION['swal_success'])): ?>Swal.fire({icon:'success',title:'Success',text:<?= json_encode($_SESSION['swal_success']) ?>,timer:2200,showConfirmButton:false});<?php unset($_SESSION['swal_success']); endif; ?>
<?php if (isset($_SESSION['swal_error'])): ?>Swal.fire({icon:'error',title:'Transfer Failed',text:<?= json_encode($_SESSION['swal_error']) ?>});<?php unset($_SESSION['swal_error']); endif; ?>
function openBedTransfer(ipdId, currentBedId, patientName) {
    document.getElementById('transfer_ipd_id').value = ipdId;
    document.getElementById('transfer_current_bed_id').value = currentBedId;
    document.getElementById('transfer_patient_name').value = patientName || '';
    const target = document.getElementById('transfer_target_bed_id');
    Array.from(target.options).forEach(opt => { opt.disabled = opt.value === String(currentBedId); });
    target.value = '';
    bootstrap.Modal.getOrCreateInstance(document.getElementById('bedTransferModal')).show();
}
// =========================================================
// QUICK ADD MASTER FUNCTIONALITY
// =========================================================
function openMasterPopup(type, title) {
    let parentId = 0;
    
    // Dependency Checks
    if (type === 'doctor') {
        let deptId = document.getElementById('department_id').value;
        if (!deptId) {
            Swal.fire({icon: 'warning', title: 'Action Required', text: 'Please select a Department first before adding a Doctor.'});
            return;
        }
        parentId = deptId;
    } else if (type === 'insurance') {
        let catId = document.getElementById('category_id').value;
        if (!catId) {
            Swal.fire({icon: 'warning', title: 'Action Required', text: 'Please select a Category first before adding Insurance.'});
            return;
        }
        parentId = catId;
    }

    document.getElementById('quickMasterType').value = type;
    document.getElementById('quickMasterParentId').value = parentId;
    document.getElementById('quickMasterTitle').innerText = title;
    document.getElementById('quickMasterName').value = '';
    
    let m = new bootstrap.Modal(document.getElementById('quickMasterModal'));
    m.show();
    
    document.getElementById('quickMasterModal').addEventListener('shown.bs.modal', function () {
        document.getElementById('quickMasterName').focus();
    }, {once: true});
}

function submitQuickMaster(e) {
    e.preventDefault();
    let btn = document.getElementById('quickMasterSaveBtn');
    let form = document.getElementById('quickMasterForm');
    let type = document.getElementById('quickMasterType').value;
    let formData = new FormData(form);
    formData.append('ajax_add_master', '1');

    btn.disabled = true;
    btn.innerHTML = '<span class="spinner-border spinner-border-sm me-1" role="status" aria-hidden="true"></span> Saving...';

    fetch(window.location.href, {
        method: 'POST',
        body: formData,
        headers: {'X-Requested-With': 'XMLHttpRequest'}
    })
    .then(res => res.json())
    .then(data => {
        btn.disabled = false;
        btn.innerHTML = 'SAVE';
        
        if (data.success) {
            let selectEl = document.getElementById(type + '_id');
            if (selectEl) {
                let opt = document.createElement('option');
                opt.value = data.id;
                opt.text = data.name.toUpperCase();
                opt.selected = true;
                
                if (type === 'doctor') opt.setAttribute('data-dept', data.parent_id);
                if (type === 'insurance') opt.setAttribute('data-cat', data.parent_id);
                
                selectEl.appendChild(opt);
                
                // Trigger change to update UI dependencies
                let evt = new Event('change');
                selectEl.dispatchEvent(evt);
            }
            bootstrap.Modal.getInstance(document.getElementById('quickMasterModal')).hide();
            
            Swal.fire({
                toast: true,
                position: 'top-end',
                icon: 'success',
                title: data.name + ' Added Successfully!',
                showConfirmButton: false,
                timer: 2000
            });
        } else {
            Swal.fire({icon: 'error', title: 'Error', text: data.message});
        }
    })
    .catch(err => {
        btn.disabled = false;
        btn.innerHTML = 'SAVE';
        Swal.fire({icon: 'error', title: 'Error', text: 'Network request failed. Please try again.'});
    });
}


// =========================================================
// Category to Insurance Automation Logic
// =========================================================
document.getElementById('category_id')?.addEventListener('change', function() {
    let catId = this.value;
    let catText = this.options[this.selectedIndex]?.text.toUpperCase().trim() || '';
    let insSelect = document.getElementById('insurance_id');
    
    if(!insSelect) return;
    
    let visibleCount = 0;
    let autoSelectVal = "";
    
    for(let i = 0; i < insSelect.options.length; i++) {
        let opt = insSelect.options[i];
        
        if(opt.value === "") {
            opt.style.display = '';
            continue;
        }
        
        let optCat = opt.getAttribute('data-cat');
        if(catId === "" || optCat == catId) {
            opt.style.display = '';
            visibleCount++;
            autoSelectVal = opt.value;
        } else {
            opt.style.display = 'none';
        }
    }
    
    if (catText === 'GENERAL' || catText === 'NORMAL') {
        insSelect.value = ""; 
    } else if (visibleCount === 1) {
        insSelect.value = autoSelectVal; 
    } else {
        insSelect.value = ""; 
    }
});

// Filtering Doctors by Department
function filterDoctors() {
    let deptId = document.getElementById('department_id').value; 
    let docSelect = document.getElementById('doctor_id');
    for (let i = 0; i < docSelect.options.length; i++) {
        let opt = docSelect.options[i]; if (opt.value === "") continue; 
        opt.style.display = (!deptId || opt.getAttribute('data-dept') === deptId) ? '' : 'none';
    } 
    docSelect.value = "";
}

// Function for Custom Category, Status & Text Search in Bed Table
function filterBedTable() {
    let textVal = (document.getElementById('searchBed')?.value || '').toLowerCase();
    let catVal = document.getElementById('filterRoomCategory')?.value || '';
    let statusVal = document.getElementById('filterStatus')?.value || '';

    document.querySelectorAll('#bedTable tbody tr.bed-row').forEach(row => {
        let matchesText = row.innerText.toLowerCase().includes(textVal);
        let matchesCat = catVal === '' || row.getAttribute('data-category-id') === catVal;
        let matchesStatus = statusVal === '' || row.getAttribute('data-status') === statusVal;
        
        row.style.display = (matchesText && matchesCat && matchesStatus) ? '' : 'none';
    });

    // Hide/Show Group Headers based on Category Filter
    document.querySelectorAll('#bedTable tbody tr.group-header').forEach(header => {
        let matchesCat = catVal === '' || header.getAttribute('data-category-id') === catVal;
        header.style.display = matchesCat ? '' : 'none';
    });
}

// Direct Admit Button logic
function admitToBed(bedId) {
    let tabBtn = document.querySelector('button[data-bs-target="#nav-admission"]');
    if (tabBtn) {
        let tabInstance = bootstrap.Tab.getOrCreateInstance(tabBtn);
        tabInstance.show();
    }
    
    let bedSelect = document.querySelector('select[name="bed_id"]');
    if (bedSelect) {
        bedSelect.value = bedId;
        bedSelect.focus();
        bedSelect.classList.add('border-danger', 'bg-danger-subtle');
        setTimeout(() => {
            bedSelect.classList.remove('border-danger', 'bg-danger-subtle');
        }, 1500);
    }
    window.scrollTo({ top: 0, behavior: 'smooth' });
}


// Search for Admitted Patients Table
document.getElementById('searchAdmitted')?.addEventListener('keyup', function() {
    let val = this.value.toLowerCase();
    document.querySelectorAll('#admittedPatientsTable tbody tr').forEach(row => {
        row.style.display = row.innerText.toLowerCase().includes(val) ? '' : 'none';
    });
});

document.addEventListener('DOMContentLoaded', function () {
    const errorNode = document.getElementById('opdRegistrationErrorMessage');
    if (errorNode && errorNode.textContent.trim()) {
        Swal.fire({ icon: 'error', title: 'Unable to Complete', text: errorNode.textContent.trim(), confirmButtonColor: '#2563eb' });
    }
});

<?php if (isset($_SESSION['admit_receipt_popup'])): $adPop = $_SESSION['admit_receipt_popup']; unset($_SESSION['admit_receipt_popup']); ?>
    document.addEventListener('DOMContentLoaded', function() {
        const popData = <?= json_encode($adPop) ?>;
        const lines = [
            `<div class="text-start small border rounded p-2 bg-light">`,
            `<div><strong>Patient:</strong> ${escapePatientHtml(popData.patient_name || '')}</div>`,
            `<div><strong>IPD No.:</strong> ${escapePatientHtml(popData.ipd_no || '')}</div>`,
            popData.receipt_no ? `<div><strong>Receipt No.:</strong> ${escapePatientHtml(popData.receipt_no)}</div>` : '',
            `<div><strong>Advance Paid:</strong> ₹${Number(popData.advance_paid || 0).toFixed(2)}</div>`,
            popData.discount_text ? `<div><strong>Discount:</strong> ${escapePatientHtml(popData.discount_text)}</div>` : '',
            `</div>`
        ].join('');

        Swal.fire({
            icon: 'success',
            title: 'Patient Admitted Successfully!',
            html: lines,
            showCancelButton: true,
            confirmButtonColor: '#0d6efd',
            cancelButtonColor: '#198754',
            confirmButtonText: '<i class="bi bi-printer me-1"></i> Print Receipt',
            cancelButtonText: 'Back to Bed Dashboard',
            allowOutsideClick: false
        }).then((result) => {
            if (result.isConfirmed) {
                const url = 'ipd_admission.php?action=print&ipd_id=' + encodeURIComponent(popData.ipd_id) + '&back=dashboard';
                window.location.href = url;
            }
        });
    });
<?php elseif (isset($_SESSION['swal_success'])): ?>
    Swal.fire({icon: 'success', title: 'Success!', text: '<?= $_SESSION['swal_success'] ?>', timer:2000, showConfirmButton:false});
    <?php unset($_SESSION['swal_success']); ?>
<?php endif; ?>

const defaultModeId = <?= json_encode($default_mode_id) ?>;
const defaultModeName = <?= json_encode($default_mode_name) ?>;

function syncModalFromAdvance() {
    const advanceVal = parseFloat(document.getElementById('input_advance')?.value || '0') || 0;
    const anyChecked = document.querySelectorAll('.pay-check:checked').length > 0;
    if (advanceVal > 0 && !anyChecked) {
        const defChk = document.getElementById('check_mode_' + defaultModeId);
        const defInp = document.getElementById('amt_mode_' + defaultModeId);
        const defDiv = document.getElementById('div_input_mode_' + defaultModeId);
        if (defChk && defInp && defDiv) {
            defChk.checked = true;
            defDiv.style.display = 'block';
            defInp.value = advanceVal.toFixed(2);
        }
    }
    calculateModalTotals();
}

function togglePaymentInputs(modeId) {
    let isChecked = document.getElementById('check_mode_' + modeId).checked;
    document.getElementById('div_input_mode_' + modeId).style.display = isChecked ? 'block' : 'none';
    if (!isChecked) { document.getElementById('amt_mode_' + modeId).value = ''; } 
    else {
        let advance = parseFloat(document.getElementById('input_advance').value) || 0;
        let currentTotal = 0;
        document.querySelectorAll('.pay-check:checked').forEach(chk => { if(chk.value != modeId) currentTotal += parseFloat(document.getElementById('amt_mode_' + chk.value).value) || 0; });
        let remaining = advance - currentTotal;
        if (remaining > 0) {
            document.getElementById('amt_mode_' + modeId).value = remaining.toFixed(2);
        }
    }
    calculateModalTotals();
}

function calculateModalTotals() {
    let totalPaid = 0;
    document.querySelectorAll('.pay-check:checked').forEach(chk => { totalPaid += parseFloat(document.getElementById('amt_mode_' + chk.value).value) || 0; });
    document.getElementById('modalTotalPaid').innerText = '₹' + totalPaid.toFixed(2);

    const discType = document.getElementById('modal_disc_type')?.value || 'fixed';
    let discVal = parseFloat(document.getElementById('modal_disc_value')?.value || '0') || 0;
    if (discType === 'percent' && discVal > 100) discVal = 100;
    if (discVal < 0) discVal = 0;
    const discOut = document.getElementById('modalDiscountPreview');
    if (discOut) {
        discOut.innerText = discType === 'percent' ? (discVal + '%') : ('₹' + discVal.toFixed(2));
    }
}

function updateSummaryMode() {
    let advanceNum = parseFloat(document.getElementById('input_advance').value || '0') || 0;
    if (advanceNum < 0) advanceNum = 0;
    let defaultCheck = document.getElementById('check_mode_' + defaultModeId);
    let defaultAmtInput = document.getElementById('amt_mode_' + defaultModeId);
    
    if (advanceNum > 0) {
        if (defaultCheck && defaultAmtInput) {
            defaultCheck.checked = true;
            document.getElementById('div_input_mode_' + defaultModeId).style.display = 'block';
            defaultAmtInput.value = advanceNum;
        }
        const txt = defaultModeName + ': ₹' + advanceNum.toFixed(2);
        document.getElementById('paymentSummaryText').innerText = txt;
        document.getElementById('summary_payment_mode').value = txt;
        document.getElementById('modal_total_paid').value = advanceNum;
        document.getElementById('primary_payment_mode_id').value = defaultModeId;
        let directBreakdown = {};
        directBreakdown[defaultModeName] = { amount: advanceNum, ref: '', mode_id: defaultModeId };
        document.getElementById('payment_breakdown_json').value = JSON.stringify(directBreakdown);
    } else {
        document.querySelectorAll('.pay-check').forEach(chk => {
            chk.checked = false;
            const d = document.getElementById('div_input_mode_' + chk.value);
            const a = document.getElementById('amt_mode_' + chk.value);
            if (d) d.style.display = 'none';
            if (a) a.value = '';
        });
        document.getElementById('paymentSummaryText').innerText = 'MAKE PAYMENT';
        document.getElementById('summary_payment_mode').value = 'Unpaid (₹0)';
        document.getElementById('modal_total_paid').value = '0';
        document.getElementById('payment_breakdown_json').value = '';
    }
    calculateModalTotals();
}

function applyModalPayment() {
    let totalPaid = 0; let modesSummary = []; let breakdown = {}; let primaryModeId = defaultModeId; let maxAmt = 0;

    document.querySelectorAll('.pay-check:checked').forEach(chk => {
        let id = chk.value; let name = chk.getAttribute('data-name');
        let amt = parseFloat(document.getElementById('amt_mode_' + id).value) || 0;
        let refInput = document.getElementById('ref_mode_' + id); let ref = refInput ? refInput.value : '';

        if (amt > 0) {
            totalPaid += amt;
            let summTxt = name + ': ₹' + amt.toFixed(2); if(ref) summTxt += ' (Ref: '+ref+')';
            modesSummary.push(summTxt); breakdown[name] = { amount: amt, ref: ref, mode_id: id };
            if(amt > maxAmt) { maxAmt = amt; primaryModeId = id; }
        }
    });

    const discType = document.getElementById('modal_disc_type')?.value || 'fixed';
    let discVal = parseFloat(document.getElementById('modal_disc_value')?.value || '0') || 0;
    if (discType === 'percent' && discVal > 100) discVal = 100;
    if (discVal < 0) discVal = 0;
    const discReason = document.getElementById('modal_disc_reason')?.value.trim() || '';

    document.getElementById('adm_discount_type').value = discType;
    document.getElementById('adm_discount_value').value = discVal.toFixed(2);
    document.getElementById('adm_discount_reason').value = discReason;

    let discBadge = discVal > 0 ? (' | Disc: ' + (discType === 'percent' ? discVal + '%' : '₹' + discVal.toFixed(2))) : '';
    let summaryStr = modesSummary.length > 0 ? modesSummary.join(' | ') : 'Unpaid (₹0)';
    let btnLabel = modesSummary.length > 0 ? (modesSummary.join(' | ') + discBadge) : ('MAKE PAYMENT' + discBadge);

    document.getElementById('input_advance').value = totalPaid.toFixed(2);
    document.getElementById('paymentSummaryText').innerText = btnLabel;
    document.getElementById('summary_payment_mode').value = summaryStr;
    document.getElementById('modal_total_paid').value = totalPaid;
    document.getElementById('primary_payment_mode_id').value = primaryModeId;
    document.getElementById('payment_breakdown_json').value = JSON.stringify(breakdown);
}

function formatDisplayDateDMY(isoDate) {
    if (!isoDate) return ''; const parts = String(isoDate).split('-'); if (parts.length !== 3) return ''; return `${parts[2]}-${parts[1].padStart(2, '0')}-${parts[0]}`;
}

function formatIsoDate(dateText) {
    const value = String(dateText || '').trim(); let m = value.match(/^(\d{1,2})-(\d{1,2})-(\d{4})$/); if (!m) return ''; return `${m[3]}-${m[2].padStart(2, '0')}-${m[1].padStart(2, '0')}`;
}

function setupDobField() {
    const display = document.getElementById('dob_display'); const hidden = document.getElementById('dob'); const picker = document.getElementById('dob_picker');
    if (!display || !hidden || !picker) return;

    function syncFromIso(iso) { hidden.value = iso || ''; picker.value = iso || ''; display.value = iso ? formatDisplayDateDMY(iso) : ''; calculateAgeFromDobUI(); }
    display.addEventListener('input', function () {
        this.value = this.value.replace(/[^0-9-]/g, '').slice(0, 10); const iso = formatIsoDate(this.value);
        if (iso) { hidden.value = iso; picker.value = iso; calculateAgeFromDobUI(); } else { hidden.value = ''; }
    });
    display.addEventListener('blur', function () { const iso = formatIsoDate(this.value); if (iso) syncFromIso(iso); });
    picker.addEventListener('change', function () { if (this.value) syncFromIso(this.value); });
}

function openDobPicker() {
    const picker = document.getElementById('dob_picker'); if (picker) { try { picker.showPicker(); } catch (e) { picker.click(); } }
}

function setupAgeField() {
    const ageInput = document.getElementById('age'); const dobInput = document.getElementById('dob'); const dobDisplay = document.getElementById('dob_display'); const dobPicker = document.getElementById('dob_picker');
    if (!ageInput || !dobInput) return;
    ageInput.addEventListener('input', function () {
        this.value = this.value.replace(/[^0-9]/g, '').slice(0, 3);
        if (this.value === '') { dobInput.value = ''; if (dobDisplay) dobDisplay.value = ''; if (dobPicker) dobPicker.value = ''; return; }
        const age = parseInt(this.value, 10); if (Number.isNaN(age) || age < 0 || age > 150) return;
        const visitIso = document.getElementById('visit_date')?.value || ''; const base = visitIso ? new Date(visitIso + 'T00:00:00') : new Date();
        const dob = new Date(base.getFullYear() - age, base.getMonth(), base.getDate());
        const iso = [dob.getFullYear(), String(dob.getMonth() + 1).padStart(2, '0'), String(dob.getDate()).padStart(2, '0')].join('-');
        dobInput.value = iso; if (dobPicker) dobPicker.value = iso; if (dobDisplay) dobDisplay.value = formatDisplayDateDMY(iso);
    });
}

function calculateAgeFromDobUI() {
    const dobInput = document.getElementById('dob'); const ageInput = document.getElementById('age'); if (!dobInput || !ageInput) return null;
    const dobValue = String(dobInput.value || '').trim(); if (!dobValue) { ageInput.value = ''; return null; }
    const dob = new Date(dobValue + 'T00:00:00'); if (Number.isNaN(dob.getTime())) return null;
    const today = new Date(); let age = today.getFullYear() - dob.getFullYear();
    if (today.getMonth() - dob.getMonth() < 0 || (today.getMonth() - dob.getMonth() === 0 && today.getDate() < dob.getDate())) age--;
    if (age >= 0 && age <= 150) { ageInput.value = String(age); }
    return age;
}

let mobIndexCounter = 1000;
function addMobileField() {
    mobIndexCounter++; let wrapper = document.getElementById('mobile_wrapper');
    let html = `
        <div class="input-group input-group-sm mb-1 mob-row">
            <input type="text" name="mobile[]" class="form-control form-control-sm mob-input" placeholder="Alternate Mobile" maxlength="10" oninput="this.value = this.value.replace(/[^0-9]/g, ''); updateMobCount(this, ${mobIndexCounter})">
            <span class="input-group-text text-muted" id="mob_count_${mobIndexCounter}" style="font-size:0.7rem; min-width: 45px; text-align:center;">0/10</span>
            <button type="button" class="btn btn-outline-danger" onclick="this.closest('.mob-row').remove()"><i class="bi bi-trash"></i></button>
        </div>`;
    wrapper.insertAdjacentHTML('beforeend', html);
}

function updateMobCount(input, index) {
    let countSpan = document.getElementById('mob_count_' + index);
    if(countSpan) {
        let len = input.value.length; countSpan.innerText = len + '/10';
        if(len === 10) { countSpan.classList.remove('text-muted'); countSpan.classList.add('text-success', 'fw-bold'); } 
        else { countSpan.classList.remove('text-success', 'fw-bold'); countSpan.classList.add('text-muted'); }
    }
}

let patientLookupTimer = null; let patientLookupCache = {};
function escapePatientHtml(value) { return String(value ?? '').replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#039;' }[c])); }
function clearPatientSelection(preserveName = false) {
    document.getElementById('existing_patient_id').value = '';
    document.getElementById('patient_uhid').value = '';
    document.getElementById('patient_uhid').className = 'form-control form-control-sm bg-light font-monospace text-muted';
    if (!preserveName) document.querySelector('input[name="fullname"]').value = '';
    document.getElementById('dob').value = '';
    document.getElementById('dob_display').value = '';
    document.getElementById('dob_picker').value = '';
    document.getElementById('age').value = '';
    document.getElementById('gender').value = '';
}
function fillExistingPatient(patient) {
    document.getElementById('existing_patient_id').value = patient.patient_id || '';
    let uhidEl = document.getElementById('patient_uhid');
    uhidEl.value = patient.uhid || '';
    uhidEl.className = 'form-control form-control-sm bg-light font-monospace text-success fw-bold';
    document.querySelector('input[name="fullname"]').value = (patient.fullname || '').toUpperCase();

    // Fill DOB and Age cleanly (fallback to approximate DOB if only age is stored in Patient Master)
    let rawDob = (patient.dob && patient.dob !== '0000-00-00') ? String(patient.dob).trim() : '';
    let rawAge = (patient.age !== undefined && patient.age !== null && String(patient.age).trim() !== '') ? parseInt(patient.age, 10) : NaN;
    if (rawDob) {
        document.getElementById('dob').value = rawDob;
        document.getElementById('dob_picker').value = rawDob;
        document.getElementById('dob_display').value = formatDisplayDateDMY(rawDob);
        calculateAgeFromDobUI();
    } else if (!Number.isNaN(rawAge) && rawAge >= 0 && rawAge <= 150) {
        const visitIso = document.getElementById('visit_date')?.value || '';
        const base = visitIso ? new Date(visitIso + 'T00:00:00') : new Date();
        const approxDob = new Date(base.getFullYear() - rawAge, base.getMonth(), base.getDate());
        const iso = [approxDob.getFullYear(), String(approxDob.getMonth() + 1).padStart(2, '0'), String(approxDob.getDate()).padStart(2, '0')].join('-');
        document.getElementById('age').value = String(rawAge);
        document.getElementById('dob').value = iso;
        document.getElementById('dob_picker').value = iso;
        document.getElementById('dob_display').value = formatDisplayDateDMY(iso);
    } else {
        document.getElementById('dob').value = '';
        document.getElementById('dob_picker').value = '';
        document.getElementById('dob_display').value = '';
        document.getElementById('age').value = '';
    }

    let g = String(patient.gender || '').trim().toLowerCase();
    document.getElementById('gender').value = g === 'male' ? 'Male' : (g === 'female' ? 'Female' : (g ? 'Other' : ''));

    // Fill primary + alternate mobile numbers
    if (patient.mobile) {
        const mobiles = String(patient.mobile).split(',').map(v => v.replace(/\D/g, '').slice(-10)).filter(Boolean);
        const wrap = document.getElementById('mobile_wrapper');
        if (wrap && mobiles.length) {
            wrap.querySelectorAll('.mob-row').forEach((row, idx) => { if (idx > 0) row.remove(); });
            const primaryInput = document.getElementById('primary_mobile');
            if (primaryInput) {
                primaryInput.value = mobiles[0];
                updateMobCount(primaryInput, 0);
            }
            for (let mIdx = 1; mIdx < mobiles.length; mIdx++) {
                addMobileField();
                const allInputs = wrap.querySelectorAll('.mob-input');
                const lastInp = allInputs[allInputs.length - 1];
                if (lastInp) {
                    lastInp.value = mobiles[mIdx];
                    updateMobCount(lastInp, mobIndexCounter);
                }
            }
        }
    }

    // Fill latest clinical / category / insurance defaults if recorded
    if (patient.department_id) {
        const deptEl = document.getElementById('department_id');
        if (deptEl) {
            deptEl.value = String(patient.department_id);
            filterDoctors();
        }
    }
    if (patient.doctor_id) {
        const docEl = document.getElementById('doctor_id');
        if (docEl) docEl.value = String(patient.doctor_id);
    }
    if (patient.service_id) {
        const srvEl = document.getElementById('service_id');
        if (srvEl) srvEl.value = String(patient.service_id);
    }
    if (patient.category_id) {
        const catEl = document.getElementById('category_id');
        if (catEl) {
            catEl.value = String(patient.category_id);
            catEl.dispatchEvent(new Event('change'));
        }
    }
    if (patient.insurance_id) {
        const insEl = document.getElementById('insurance_id');
        if (insEl) insEl.value = String(patient.insurance_id);
    }
}
function renderPatientLookupResults(patients, fromNameSearch = false) {
    patientLookupCache = {};
    patients.forEach(p => patientLookupCache[String(p.patient_id)] = p);
    if (!patients.length) {
        if (fromNameSearch) {
            document.getElementById('existing_patient_id').value = '';
        } else {
            clearPatientSelection(true);
        }
        return;
    }
    if (patients.length === 1 && !fromNameSearch) {
        fillExistingPatient(patients[0]);
        return;
    }
    const list = document.getElementById('patientSelectionList');
    if (list) {
        list.innerHTML = patients.map(p => `<button type="button" class="patient-popup-item" data-patient-id="${escapePatientHtml(p.patient_id)}"><div class="name">${escapePatientHtml(p.fullname)}</div><div class="meta">${escapePatientHtml(p.mobile || '')} ${p.gender ? ' • ' + escapePatientHtml(p.gender) : ''} ${p.age !== '' && p.age !== null ? ' • ' + escapePatientHtml(p.age) + ' YRS' : ''}</div><div class="uhid">UHID: ${escapePatientHtml(p.uhid || '')}</div></button>`).join('');
        list.querySelectorAll('.patient-popup-item').forEach(btn => {
            btn.addEventListener('click', function() {
                fillExistingPatient(patientLookupCache[this.dataset.patientId]);
                bootstrap.Modal.getInstance(document.getElementById('patientSelectionModal')).hide();
            });
        });
    }
    bootstrap.Modal.getOrCreateInstance(document.getElementById('patientSelectionModal')).show();
}

function lookupPatientByMobile(mobile) {
    clearTimeout(patientLookupTimer);
    mobile = String(mobile || '').replace(/\D/g, '');
    if (mobile.length !== 10) { document.getElementById('existing_patient_id').value = ''; return; }
    patientLookupTimer = setTimeout(function() {
        fetch('ipd_admission.php?lookup_patient_mobile=' + encodeURIComponent(mobile), { headers: { 'X-Requested-With': 'XMLHttpRequest' } })
            .then(res => res.json())
            .then(data => { if (data.success) renderPatientLookupResults(data.patients || [], false); })
            .catch(err => console.error(err));
    }, 300);
}

function lookupPatientByName(query, immediate = false) {
    clearTimeout(patientLookupTimer);
    query = String(query || '').trim();
    const minLen = immediate ? 2 : 3;
    if (query.length < minLen) return;
    const delay = immediate ? 0 : 450;
    patientLookupTimer = setTimeout(function() {
        fetch('ipd_admission.php?lookup_patient=' + encodeURIComponent(query), { headers: { 'X-Requested-With': 'XMLHttpRequest' } })
            .then(res => res.json())
            .then(data => {
                if (data.success && (data.patients || []).length > 0) {
                    renderPatientLookupResults(data.patients || [], true);
                } else if (immediate) {
                    Swal.fire({ icon: 'info', title: 'No Match', text: 'No registered patient found matching "' + query + '".', timer: 1600, showConfirmButton: false });
                }
            })
            .catch(err => console.error(err));
    }, delay);
}

// Always land on Live Bed Dashboard after admission save unless editing an admission
document.addEventListener("DOMContentLoaded", function() {
    const isEditMode = <?= $is_edit ? 'true' : 'false' ?>;
    if (!isEditMode) {
        let dashTrigger = document.querySelector('button[data-bs-target="#nav-dashboard"]');
        if (dashTrigger) bootstrap.Tab.getOrCreateInstance(dashTrigger).show();
        if (window.location.hash && window.location.hash !== '#nav-dashboard') {
            history.replaceState(null, '', window.location.pathname + window.location.search + '#nav-dashboard');
        }
    }
});

document.addEventListener('DOMContentLoaded', function () {
    setupDobField(); setupAgeField(); calculateAgeFromDobUI();
    
    document.querySelectorAll('input[type="text"]:not(#dob_display):not(.mob-input), textarea').forEach(field => {
        field.addEventListener('input', function () { 
            const start = this.selectionStart; 
            const end = this.selectionEnd; 
            this.value = this.value.toUpperCase(); 
            if (document.activeElement === this && start !== null && end !== null) {
                try { this.setSelectionRange(start, end); } catch (e) {} 
            }
        });
    });
});


// =========================================================
// Prevent Multiple Form Submissions (Double Click Lock)
// =========================================================
document.getElementById('opdForm')?.addEventListener('submit', function(e) {
    let submitBtn = this.querySelector('button[type="submit"]');
    if (submitBtn) {
        if (submitBtn.disabled) {
            e.preventDefault();
            return false;
        }
        submitBtn.disabled = true;
        submitBtn.innerHTML = '<span class="spinner-border spinner-border-sm me-1" role="status" aria-hidden="true"></span> Please Wait...';
    }
});

</script>

<?php require_once __DIR__ . '/layout_footer.php'; ?>
