<?php
// admin/ipd_nurse_station.php
$page_title = "Nurse Station (IPD)";
require_once __DIR__ . '/../config/tenant_db.php';
require_once __DIR__ . '/../config/alerts.php';
require_once __DIR__ . '/../config/audit_helper.php';
require_once __DIR__ . '/../config/ipd_billing_helper.php';

if (session_status() === PHP_SESSION_NONE) session_start();
// Use hospital local time (India) for form defaults and saved IPD event times.
date_default_timezone_set('Asia/Kolkata');

$org_id = (int)($_SESSION['org_id'] ?? 1);
$center_id = (int)($_SESSION['center_id'] ?? 1);
$user_id = (int)($_SESSION['user_id'] ?? 1); // Nurse ID
$selected_ipd_id = (int)($_GET['ipd_id'] ?? 0);
$err = '';
$success = '';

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
                   ->execute([$org_id, $center_id, $transferIpdId, (int)$admissionRow['patient_id'], $fromBedId, $targetBedId, $user_id, $transferReason]);
        $transferId = (int)$tenant_pdo->lastInsertId();
        audit_log_event($tenant_pdo, ['org_id'=>$org_id,'center_id'=>$center_id,'user_id'=>$user_id,'action_type'=>'UPDATE','module_name'=>'IPD BED TRANSFER','table_name'=>'ipd_admissions','record_id'=>$transferIpdId,'patient_id'=>(int)$admissionRow['patient_id'],'transaction_id'=>$transferIpdId,'reason'=>$transferReason !== '' ? $transferReason : 'Patient transferred to another bed','changes'=>[['field_name'=>'bed_id','old_value'=>$fromBedId,'new_value'=>$targetBedId]]]);
        $tenant_pdo->commit();
        $_SESSION['swal_success'] = 'Patient transferred to ' . $targetRow['building_name'] . ' / Room ' . $targetRow['room_no'] . ' / Bed ' . $targetRow['bed_no'];
        header('Location: ' . 'ipd_nurse_station.php?ipd_id=' . $transferIpdId); exit;
    } catch (Throwable $e) {
        if ($tenant_pdo->inTransaction()) $tenant_pdo->rollBack();
        $_SESSION['swal_error'] = $e->getMessage();
        header('Location: ' . 'ipd_nurse_station.php?ipd_id=' . $transferIpdId); exit;
    }
}

/* ==========================================================
   SAVE ACTIONS (GIVE MEDICINE & RECORD VITALS)
   ========================================================== */
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['nurse_action'] ?? '';
    $ipd_id = (int)($_POST['ipd_id'] ?? 0);

    // Prevent writes against another tenant/center or a non-admitted IPD record.
    $validAdmission = false;
    $validPatientId = 0;
    if ($ipd_id > 0) {
        $checkAdmission = $tenant_pdo->prepare("SELECT ipd_id, patient_id FROM ipd_admissions WHERE ipd_id = ? AND org_id = ? AND center_id = ? AND status = 1 LIMIT 1");
        $checkAdmission->execute([$ipd_id, $org_id, $center_id]);
        $admissionForNurse = $checkAdmission->fetch(PDO::FETCH_ASSOC);
        $validAdmission = (bool)$admissionForNurse;
        $validPatientId = (int)($admissionForNurse['patient_id'] ?? 0);
    }

    if ($action === 'give_medicine' && $ipd_id > 0 && $validAdmission) {
        $med_name = trim($_POST['medicine_name'] ?? '');
        $dose = trim($_POST['dose'] ?? '');
        $given_time = !empty($_POST['given_time']) ? str_replace('T', ' ', $_POST['given_time']) : date('Y-m-d H:i:s');
        if (strlen($given_time) === 16) $given_time .= ':00';
        if ($med_name === '' || $dose === '') { $err = 'Medicine name and dose are required.'; } else {
        $remarks = trim($_POST['remarks'] ?? '');

        try {
            $tenant_pdo->beginTransaction();
            $tenant_pdo->prepare("INSERT INTO ipd_medication_logs (org_id, center_id, ipd_id, medicine_name, dose_given, given_time, given_by, remarks) VALUES (?, ?, ?, ?, ?, ?, ?, ?)")
                       ->execute([$org_id, $center_id, $ipd_id, $med_name, $dose, $given_time, $user_id, $remarks]);
            $medLogId=(int)$tenant_pdo->lastInsertId();
            audit_log_event($tenant_pdo, ['org_id'=>$org_id,'center_id'=>$center_id,'user_id'=>$user_id,'action_type'=>'INSERT','module_name'=>'IPD NURSE STATION','table_name'=>'ipd_medication_logs','record_id'=>$medLogId,'patient_id'=>$validPatientId,'transaction_id'=>$ipd_id,'reason'=>'Medicine administration recorded','changes'=>[['field_name'=>'medicine_name','old_value'=>null,'new_value'=>$med_name],['field_name'=>'dose_given','old_value'=>null,'new_value'=>$dose],['field_name'=>'given_time','old_value'=>null,'new_value'=>$given_time],['field_name'=>'remarks','old_value'=>null,'new_value'=>$remarks]]]);
            $tenant_pdo->commit();
            $_SESSION['swal_success'] = "Medicine marked as given!";
            header("Location: ipd_nurse_station.php?ipd_id=$ipd_id"); exit;
        } catch (Exception $e) { if($tenant_pdo->inTransaction())$tenant_pdo->rollBack(); $err = $e->getMessage(); }
        }
    }

    if ($action === 'save_vitals' && $ipd_id > 0 && $validAdmission) {
        $vitals_raw = is_array($_POST['vitals'] ?? null) ? $_POST['vitals'] : [];
        $vitals_raw = array_filter($vitals_raw, static function ($value) { return trim((string)$value) !== ''; });
        $vitals_json = json_encode($vitals_raw, JSON_UNESCAPED_UNICODE);
        $recorded_time = !empty($_POST['recorded_time']) ? str_replace('T', ' ', $_POST['recorded_time']) : date('Y-m-d H:i:s');
        if (strlen($recorded_time) === 16) $recorded_time .= ':00';

        if (empty($vitals_raw)) {
            $err = 'Please enter at least one vital value.';
        } else {
            try {
                $tenant_pdo->beginTransaction();
                $tenant_pdo->prepare("INSERT INTO ipd_nursing_vitals (org_id, center_id, ipd_id, vitals_json, recorded_time, recorded_by) VALUES (?, ?, ?, ?, ?, ?)")
                           ->execute([$org_id, $center_id, $ipd_id, $vitals_json, $recorded_time, $user_id]);
                $vitalId=(int)$tenant_pdo->lastInsertId();
                audit_log_event($tenant_pdo, ['org_id'=>$org_id,'center_id'=>$center_id,'user_id'=>$user_id,'action_type'=>'INSERT','module_name'=>'IPD NURSE STATION','table_name'=>'ipd_nursing_vitals','record_id'=>$vitalId,'patient_id'=>$validPatientId,'transaction_id'=>$ipd_id,'reason'=>'Nursing vitals recorded','changes'=>[['field_name'=>'vitals_json','old_value'=>null,'new_value'=>$vitals_raw],['field_name'=>'recorded_time','old_value'=>null,'new_value'=>$recorded_time]]]);
                $tenant_pdo->commit();
                $_SESSION['swal_success'] = "Nursing Vitals recorded!";
                header("Location: ipd_nurse_station.php?ipd_id=$ipd_id"); exit;
            } catch (Exception $e) { if($tenant_pdo->inTransaction())$tenant_pdo->rollBack(); $err = $e->getMessage(); }
        }
    }

    if ($ipd_id > 0 && !$validAdmission) {
        $err = 'Selected IPD admission is not active or does not belong to this center.';
    }
}

/* EDIT LATEST DOCTOR ROUND FROM NURSE STATION */
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['nurse_action'] ?? '') === 'update_doctor_update') {
    $editIpdId = (int)($_POST['ipd_id'] ?? 0);
    $editRoundId = (int)($_POST['round_id'] ?? 0);
    $validStmt = $tenant_pdo->prepare("SELECT patient_id FROM ipd_admissions WHERE ipd_id = ? AND org_id = ? AND center_id = ? AND status = 1 LIMIT 1");
    $validStmt->execute([$editIpdId, $org_id, $center_id]);
    $validAdmissionRow = $validStmt->fetch(PDO::FETCH_ASSOC);

    if (!$validAdmissionRow || $editRoundId < 1) {
        $err = 'The selected admission or doctor round is not available.';
    } else {
        try {
            $tenant_pdo->beginTransaction();
            $oldStmt = $tenant_pdo->prepare("SELECT * FROM ipd_ward_rounds WHERE id = ? AND ipd_id = ? AND patient_id = ? AND org_id = ? AND center_id = ? LIMIT 1 FOR UPDATE");
            $oldStmt->execute([$editRoundId, $editIpdId, (int)$validAdmissionRow['patient_id'], $org_id, $center_id]);
            $oldRound = $oldStmt->fetch(PDO::FETCH_ASSOC);
            if (!$oldRound) throw new RuntimeException('Doctor round not found for this admission.');

            $items = json_decode((string)($_POST['prescription_items_json'] ?? '[]'), true);
            if (!is_array($items) || json_last_error() !== JSON_ERROR_NONE) throw new RuntimeException('Medicine details are invalid.');
            $items = array_values(array_filter($items, static function($item) {
                return is_array($item) && trim((string)($item['name'] ?? $item['medicine_name'] ?? '')) !== '';
            }));
            $prescription = json_decode((string)($oldRound['prescription_json'] ?? '{}'), true);
            if (!is_array($prescription)) $prescription = [];
            $prescription['items'] = $items;

            $updates = [
                'symptoms' => trim((string)($_POST['symptoms'] ?? '')),
                'diagnosis' => trim((string)($_POST['diagnosis'] ?? '')),
                'investigations' => trim((string)($_POST['investigations'] ?? '')),
                'advice' => trim((string)($_POST['advice'] ?? '')),
                'doctor_notes' => trim((string)($_POST['doctor_notes'] ?? '')),
                'prescription_json' => json_encode($prescription, JSON_UNESCAPED_UNICODE)
            ];
            $sets = []; $params = []; $changes = [];
            foreach ($updates as $field => $newValue) {
                $oldValue = $oldRound[$field] ?? null;
                if ((string)$oldValue !== (string)$newValue) {
                    $sets[] = "`$field` = ?";
                    $params[] = $newValue;
                    $changes[] = ['field_name'=>$field, 'old_value'=>$oldValue, 'new_value'=>$newValue];
                }
            }
            if ($sets) {
                $params = array_merge($params, [$editRoundId, $editIpdId, (int)$validAdmissionRow['patient_id'], $org_id, $center_id]);
                $upd = $tenant_pdo->prepare("UPDATE ipd_ward_rounds SET " . implode(', ', $sets) . " WHERE id = ? AND ipd_id = ? AND patient_id = ? AND org_id = ? AND center_id = ?");
                $upd->execute($params);
                audit_log_event($tenant_pdo, [
                    'org_id'=>$org_id, 'center_id'=>$center_id, 'user_id'=>$user_id,
                    'action_type'=>'UPDATE', 'module_name'=>'IPD NURSE STATION',
                    'table_name'=>'ipd_ward_rounds', 'record_id'=>$editRoundId,
                    'patient_id'=>(int)$validAdmissionRow['patient_id'], 'transaction_id'=>$editIpdId,
                    'reason'=>'Doctor clinical update and medicine orders edited from Nurse Station',
                    'changes'=>$changes
                ]);
            }
            $tenant_pdo->commit();
            $_SESSION['swal_success'] = 'Doctor clinical update and medicine orders updated successfully.';
            header("Location: ipd_nurse_station.php?ipd_id=" . $editIpdId); exit;
        } catch (Throwable $e) {
            if ($tenant_pdo->inTransaction()) $tenant_pdo->rollBack();
            $err = $e->getMessage();
        }
    }
}

/* ==========================================================
   FETCH ADMITTED PATIENTS (WARD QUEUE)
   ========================================================== */
$admitted_patients = [];
try {
    $q = $tenant_pdo->prepare("
        SELECT a.*, p.uhid, p.fullname, p.gender, p.age,
               bd.bed_no, r.room_no, b.building_name,
               d.full_name AS doctor_name, dept.dept_name,
               cat.category_name, ins.insurance_name
        FROM ipd_admissions a
        JOIN patient_master p ON p.patient_id = a.patient_id
        JOIN master_beds bd ON a.bed_id = bd.id
        JOIN master_rooms r ON bd.room_id = r.id
        LEFT JOIN master_buildings b ON b.id = r.building_id
        LEFT JOIN master_doctors d ON d.id = a.doctor_id
        LEFT JOIN master_departments dept ON dept.id = a.department_id
        LEFT JOIN master_categories cat ON cat.id = a.category_id AND cat.org_id = a.org_id
        LEFT JOIN insurance ins ON ins.id = a.insurance_id AND ins.org_id = a.org_id
        WHERE a.org_id = ? AND a.center_id = ? AND a.status = 1
        ORDER BY r.room_no ASC, bd.bed_no ASC
    ");
    $q->execute([$org_id, $center_id]);
    $admitted_patients = $q->fetchAll(PDO::FETCH_ASSOC) ?: [];
} catch (Exception $e) {}

$transfer_beds = [];
try {
    $bedStmt = $tenant_pdo->prepare("SELECT bd.id AS bed_id, bd.bed_no, r.room_no, b.building_name FROM master_beds bd JOIN master_rooms r ON r.id=bd.room_id JOIN master_buildings b ON b.id=r.building_id WHERE bd.org_id=? AND bd.status=1 AND bd.id NOT IN (SELECT bed_id FROM ipd_admissions WHERE org_id=? AND center_id=? AND status=1) ORDER BY b.building_name, r.room_no, bd.bed_no");
    $bedStmt->execute([$org_id, $org_id, $center_id]);
    $transfer_beds = $bedStmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
} catch (Exception $e) {}

/* ==========================================================
   SELECTED PATIENT DETAILS & CLINICAL DATA
   ========================================================== */
$selected = null;
$latest_rx_items = [];
$latest_notes = '';
$latest_doctor_round = [];
$latest_doctor_vitals = [];
$medication_logs = [];
$nursing_vitals = [];
$active_vitals = [];

if ($selected_ipd_id > 0) {
    foreach ($admitted_patients as $pt) {
        if ((int)$pt['ipd_id'] === $selected_ipd_id) { $selected = $pt; break; }
    }

    if ($selected) {
        // Fetch Latest Doctor's Orders
        $stmt = $tenant_pdo->prepare("SELECT id, prescription_json, doctor_notes, round_date, vitals_json, symptoms, diagnosis, investigations, advice FROM ipd_ward_rounds WHERE ipd_id = ? AND org_id = ? AND center_id = ? ORDER BY round_date DESC, id DESC LIMIT 1");
        $stmt->execute([$selected_ipd_id, $org_id, $center_id]);
        if ($latest = $stmt->fetch(PDO::FETCH_ASSOC)) {
            $latest_doctor_round = $latest;
            $latest_notes = $latest['doctor_notes'] ?? '';
            $latest_doctor_vitals = json_decode($latest['vitals_json'] ?? '{}', true) ?: [];
            $dec = json_decode($latest['prescription_json'] ?? '{}', true);
            if (isset($dec['items']) && is_array($dec['items'])) $latest_rx_items = $dec['items'];
        }

        // Fetch Medication Logs
        $logStmt = $tenant_pdo->prepare("SELECT * FROM ipd_medication_logs WHERE ipd_id = ? AND org_id = ? AND center_id = ? ORDER BY given_time DESC, id DESC LIMIT 20");
        $logStmt->execute([$selected_ipd_id, $org_id, $center_id]);
        $medication_logs = $logStmt->fetchAll(PDO::FETCH_ASSOC);

        // Fetch Nursing Vitals
        $nvStmt = $tenant_pdo->prepare("SELECT * FROM ipd_nursing_vitals WHERE ipd_id = ? AND org_id = ? AND center_id = ? ORDER BY recorded_time DESC, id DESC LIMIT 10");
        $nvStmt->execute([$selected_ipd_id, $org_id, $center_id]);
        $nursing_vitals = $nvStmt->fetchAll(PDO::FETCH_ASSOC);

        // Active Vitals Master
        $activeVitalsStmt = $tenant_pdo->prepare("SELECT vital_name, vital_key, unit, placeholder FROM master_vitals WHERE org_id = ? AND center_id = ? AND status = 1 ORDER BY sort_order ASC, vital_name ASC");
        $activeVitalsStmt->execute([$org_id, $center_id]);
        $active_vitals = $activeVitalsStmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
    }
}

require_once __DIR__ . '/layout_header.php';
?>

<style>
body, .card, .form-control, .btn, .badge, th, td, label { text-transform: uppercase; }
input[type="datetime-local"], input[type="text"] { text-transform: none; }
.patient-list-item { cursor: pointer; transition: 0.2s; border-left: 4px solid transparent; }
.patient-list-item:hover { background-color: #f8fbff; border-left-color: #cbd5e1; }
.patient-list-item.active { background-color: #eff6ff; border-left-color: #0d6efd; }
.dd-patient-banner { background:linear-gradient(135deg,#eff6ff,#ffffff); border:1px solid #dbeafe; border-radius:9px; padding:12px 15px; margin-bottom: 1rem; }
.vital-box { background: #f1f5f9; border: 1px solid #e2e8f0; border-radius: 6px; padding: 10px; height: 100%; }
.vital-label { font-size: 9px; font-weight: 800; color: #475569; margin-bottom: 5px; display: block; }
.compact-input { min-height: 28px; height: 28px; font-size: 11px; padding: 2px 8px; }
.rx-card { border: 1px solid #e2e8f0; background: #fff; border-radius: 8px; padding: 12px; margin-bottom: 10px; transition: 0.2s; }
.rx-card:hover { border-color: #93c5fd; box-shadow: 0 2px 4px rgba(0,0,0,0.05); }
.doctor-notes-box { background: #fffbeb; border: 1px solid #fde68a; border-radius: 8px; padding: 12px; margin-bottom: 15px; }
</style>

<div class="row g-3">
    <!-- LEFT: WARD QUEUE -->
    <div class="col-md-3">
        <div class="card border-0 shadow-sm h-100">
            <div class="card-header bg-white py-2 px-3 border-bottom d-flex justify-content-between align-items-center">
                <h6 class="mb-0 fw-bold text-dark small"><i class="bi bi-people-fill text-primary me-2"></i>WARD PATIENTS</h6>
                <span class="badge bg-primary-subtle text-primary border"><?= count($admitted_patients) ?></span>
            </div>
            <div class="card-body p-0" style="max-height: 85vh; overflow-y: auto;">
                <div class="p-2 border-bottom">
                    <input type="text" id="patientSearch" class="form-control form-control-sm compact-input" placeholder="SEARCH PATIENT...">
                </div>
                <?php if(empty($admitted_patients)): ?>
                    <div class="p-4 text-center text-muted small fw-bold">NO PATIENTS IN WARD</div>
                <?php else: ?>
                    <div class="list-group list-group-flush" id="patientListContainer">
                        <?php foreach($admitted_patients as $pt): ?>
                            <a href="?ipd_id=<?= $pt['ipd_id'] ?>" class="list-group-item list-group-item-action patient-list-item p-3 <?= $selected_ipd_id == $pt['ipd_id'] ? 'active' : '' ?>">
                                <div class="d-flex justify-content-between align-items-center mb-1">
                                    <span class="fw-bold text-dark" style="font-size: 12px;"><?= htmlspecialchars($pt['fullname']) ?></span>
                                    <span class="badge bg-primary-subtle text-primary border border-primary" style="font-size: 9px;"><?= htmlspecialchars($pt['room_no'] . ' - ' . $pt['bed_no']) ?></span>
                                </div>
                                <div class="text-secondary" style="font-size: 10px;">
                                    IPD: <?= htmlspecialchars($pt['ipd_no'] ?? 'N/A') ?> | UHID: <?= htmlspecialchars($pt['uhid']) ?>
                                </div>
                                <div class="text-secondary mt-1" style="font-size: 10px;">
                                    <?= htmlspecialchars($pt['building_name'] ?? 'WARD') ?> /
                                    ROOM <?= htmlspecialchars($pt['room_no']) ?> /
                                    BED <?= htmlspecialchars($pt['bed_no']) ?>
                                </div>
                                <div class="text-muted mt-1" style="font-size: 9px;">
                                    DR. <?= htmlspecialchars(strtoupper($pt['doctor_name'] ?? 'N/A')) ?>
                                </div>
                            </a>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>
            </div>
        </div>
    </div>

    <!-- RIGHT: NURSE DASHBOARD -->
    <div class="col-md-9">
        <?php if(!$selected): ?>
            <div class="card border-0 shadow-sm h-100 d-flex justify-content-center align-items-center bg-light">
                <div class="text-center text-muted">
                    <i class="bi bi-clipboard2-pulse display-4 text-primary"></i>
                    <h6 class="mt-3 fw-bold text-secondary">SELECT A PATIENT</h6>
                    <p class="small">Choose a patient to manage medicines and vitals.</p>
                </div>
            </div>
        <?php else: ?>
            <div class="card border-0 shadow-sm mb-3">
                <div class="card-body" style="padding:.65rem;">
                    
                    <!-- PATIENT BANNER -->
                    <div class="dd-patient-banner d-flex justify-content-between gap-3 flex-wrap align-items-center">
                        <div>
                            <div class="fw-bold fs-5 text-dark mb-1">
                                <?= htmlspecialchars($selected['fullname']) ?> 
                                <span class="text-secondary fs-6 ms-1">(<?= $selected['age'] ?> Y, <?= substr($selected['gender'], 0, 1) ?>)</span>
                            </div>
                            <div class="text-primary font-monospace fw-bold" style="font-size: 11px;"><?= htmlspecialchars($selected['uhid']) ?></div>
                        </div>
                        <div class="text-end d-flex flex-column align-items-end">
                            <div class="fw-bold text-danger fs-6 mb-1">BED: <?= htmlspecialchars(($selected['room_no'] ?? '') . ' - ' . ($selected['bed_no'] ?? '')) ?></div>
                            <div class="small text-dark fw-bold" style="font-size:10px;">DR. <?= htmlspecialchars(strtoupper($selected['doctor_name'] ?? 'N/A')) ?></div>
                            <div class="d-flex gap-1 mt-1"><button type="button" class="btn btn-sm btn-warning fw-bold" style="font-size:10px;" onclick="openNurseBedTransfer(<?= (int)$selected['ipd_id'] ?>, <?= (int)$selected['bed_id'] ?>)"><i class="bi bi-arrow-left-right me-1"></i>TRANSFER BED</button><a class="btn btn-sm btn-outline-primary" style="font-size:10px;" href="ipd_nurse_station.php?ipd_id=<?= (int)$selected_ipd_id ?>"><i class="bi bi-arrow-clockwise me-1"></i>REFRESH CLINICAL DATA</a></div>
                        </div>
                    </div>

                    <!-- ADMISSION & BED DETAILS FROM IPD ADMISSION -->
                    <div class="card border mb-3">
                        <div class="card-header bg-light py-2 px-3 d-flex justify-content-between align-items-center">
                            <h6 class="mb-0 fw-bold text-dark small">
                                <i class="bi bi-hospital text-primary me-2"></i>ADMISSION &amp; BED DETAILS
                            </h6>
                            <span class="badge bg-success-subtle text-success border">ADMITTED</span>
                        </div>
                        <div class="card-body py-2 px-3">
                            <div class="row g-2">
                                <div class="col-6 col-lg-3">
                                    <div class="text-muted" style="font-size:9px;">IPD NUMBER</div>
                                    <div class="fw-bold small"><?= htmlspecialchars($selected['ipd_no'] ?? 'N/A') ?></div>
                                </div>
                                <div class="col-6 col-lg-3">
                                    <div class="text-muted" style="font-size:9px;">ADMISSION DATE</div>
                                    <div class="fw-bold small"><?= !empty($selected['admission_date']) ? htmlspecialchars(date('d M Y h:i A', strtotime($selected['admission_date']))) : 'N/A' ?></div>
                                </div>
                                <div class="col-6 col-lg-3">
                                    <div class="text-muted" style="font-size:9px;">DEPARTMENT</div>
                                    <div class="fw-bold small"><?= htmlspecialchars($selected['dept_name'] ?? 'N/A') ?></div>
                                </div>
                                <div class="col-6 col-lg-3">
                                    <div class="text-muted" style="font-size:9px;">ADMITTING DOCTOR</div>
                                    <div class="fw-bold small"><?= htmlspecialchars($selected['doctor_name'] ?? 'N/A') ?></div>
                                </div>
                                <div class="col-6 col-lg-3">
                                    <div class="text-muted" style="font-size:9px;">BUILDING / WARD</div>
                                    <div class="fw-bold small"><?= htmlspecialchars($selected['building_name'] ?? 'N/A') ?></div>
                                </div>
                                <div class="col-6 col-lg-3">
                                    <div class="text-muted" style="font-size:9px;">ROOM NUMBER</div>
                                    <div class="fw-bold small"><?= htmlspecialchars($selected['room_no'] ?? 'N/A') ?></div>
                                </div>
                                <div class="col-6 col-lg-3">
                                    <div class="text-muted" style="font-size:9px;">BED NUMBER</div>
                                    <div class="fw-bold small"><?= htmlspecialchars($selected['bed_no'] ?? 'N/A') ?></div>
                                </div>
                                <div class="col-6 col-lg-3">
                                    <div class="text-muted" style="font-size:9px;">ADMISSION TYPE</div>
                                    <div class="fw-bold small"><?= htmlspecialchars($selected['admission_type'] ?? 'N/A') ?></div>
                                </div>
                                <div class="col-6 col-lg-3">
                                    <div class="text-muted" style="font-size:9px;">CATEGORY</div>
                                    <div class="fw-bold small"><?= htmlspecialchars($selected['category_name'] ?? 'N/A') ?></div>
                                </div>
                                <div class="col-6 col-lg-3">
                                    <div class="text-muted" style="font-size:9px;">INSURANCE / PROVIDER</div>
                                    <div class="fw-bold small"><?= htmlspecialchars($selected['insurance_name'] ?? 'CASH / BASE (NO INSURANCE)') ?></div>
                                </div>
                                <?php
                                    $nurseFin = his_get_ipd_financial_summary($tenant_pdo, $org_id, $center_id, (int)$selected['ipd_id']);
                                    $nurseNetPaid = (float)($nurseFin['net_paid'] ?? ($selected['advance_paid'] ?? 0));
                                ?>
                                <div class="col-6 col-lg-3">
                                    <div class="text-muted" style="font-size:9px;">NET PAID (ADV + DEPOSITS)</div>
                                    <div class="fw-bold small">₹<?= number_format($nurseNetPaid, 2) ?></div>
                                </div>
                            </div>
                        </div>
                    </div>

                    <?php if(!empty($latest_doctor_round)): ?>
                        <div class="doctor-notes-box">
                            <div class="d-flex justify-content-between align-items-center mb-2 flex-wrap gap-2">
                                <h6 class="fw-bold text-dark small mb-0"><i class="bi bi-clipboard2-pulse-fill text-warning me-2"></i>LATEST DOCTOR CLINICAL UPDATE</h6>
                                <div class="d-flex align-items-center gap-2">
                                    <span class="badge bg-warning-subtle text-dark"><?= htmlspecialchars(date('d M Y h:i A', strtotime($latest_doctor_round['round_date']))) ?></span>
                                    <button type="button" class="btn btn-sm btn-outline-primary py-1 px-2" style="font-size:10px;" onclick="openDoctorUpdateEditor('clinical')"><i class="bi bi-pencil-square me-1"></i>EDIT DOCTOR UPDATE</button>
                                </div>
                            </div>
                            <?php foreach (['symptoms' => 'SYMPTOMS', 'diagnosis' => 'DIAGNOSIS', 'investigations' => 'INVESTIGATIONS', 'advice' => 'ADVICE', 'doctor_notes' => 'DOCTOR NOTES / INSTRUCTIONS'] as $field => $label): ?>
                                <?php if (trim((string)($latest_doctor_round[$field] ?? '')) !== ''): ?>
                                    <div class="mb-1 text-dark" style="font-size:11px;text-transform:none;"><strong style="text-transform:uppercase;"><?= $label ?>:</strong> <?= nl2br(htmlspecialchars($latest_doctor_round[$field])) ?></div>
                                <?php endif; ?>
                            <?php endforeach; ?>
                            <?php if (!empty($latest_doctor_vitals)): ?>
                                <div class="mt-2 pt-2 border-top">
                                    <strong class="small text-dark">DOCTOR-RECORDED VITALS:</strong>
                                    <div class="d-flex flex-wrap gap-1 mt-1">
                                        <?php foreach ($latest_doctor_vitals as $key => $value): if (trim((string)$value) !== ''): ?>
                                            <span class="badge bg-white text-dark border"><?= htmlspecialchars(strtoupper(str_replace('_', ' ', $key))) ?>: <?= htmlspecialchars((string)$value) ?></span>
                                        <?php endif; endforeach; ?>
                                    </div>
                                </div>
                            <?php endif; ?>
                        </div>
                    <?php endif; ?>

                    <div class="row g-3">
                        <!-- DOCTOR'S ACTIVE ORDERS & MAR -->
                        <div class="col-md-6">
                            <div class="card border h-100">
                                <div class="card-header bg-light py-2 px-3 border-bottom d-flex justify-content-between align-items-center">
                                    <h6 class="mb-0 fw-bold text-dark small"><i class="bi bi-capsule text-danger me-2"></i>ACTIVE DOCTOR ORDERS</h6>
                                    <?php if (!empty($latest_doctor_round['id'])): ?>
                                        <button type="button" class="btn btn-sm btn-outline-primary py-1 px-2" style="font-size:10px;" onclick="openDoctorUpdateEditor('medicines')"><i class="bi bi-pencil-square me-1"></i>EDIT ORDERS</button>
                                    <?php endif; ?>
                                </div>
                                <div class="card-body p-3" style="background: #f8fafc; max-height: 450px; overflow-y: auto;">
                                    <?php if(empty($latest_rx_items)): ?>
                                        <div class="text-center text-muted small py-4 fw-bold">NO ACTIVE MEDICINES PRESCRIBED.</div>
                                    <?php else: ?>
                                        <?php foreach($latest_rx_items as $rx): ?>
                                            <?php
                                                // Prescription JSON may use different keys depending on the doctor-desk version.
                                                $rxName = trim((string)($rx['name'] ?? $rx['medicine_name'] ?? $rx['medicine'] ?? $rx['med_name'] ?? ''));
                                                $rxDose = trim((string)($rx['dose'] ?? $rx['dosage'] ?? $rx['dose_strength'] ?? $rx['strength'] ?? ''));
                                                $rxFrequency = trim((string)($rx['freq'] ?? $rx['frequency'] ?? $rx['frequency_name'] ?? ''));
                                                $rxNameSafe = htmlspecialchars($rxName !== '' ? $rxName : 'Medicine not specified', ENT_QUOTES, 'UTF-8');
                                                $rxDoseSafe = htmlspecialchars($rxDose !== '' ? $rxDose : 'Not specified', ENT_QUOTES, 'UTF-8');
                                                $rxFrequencySafe = htmlspecialchars($rxFrequency !== '' ? $rxFrequency : 'Not specified', ENT_QUOTES, 'UTF-8');
                                            ?>
                                            <div class="rx-card d-flex justify-content-between align-items-center shadow-sm">
                                                <div>
                                                    <div class="fw-bold text-primary" style="font-size: 13px;"><?= $rxNameSafe ?></div>
                                                    <div class="text-dark fw-bold mt-1" style="font-size: 11px;">DOSE: <?= $rxDoseSafe ?></div>
                                                    <span class="badge bg-secondary mt-1" style="font-size: 9px;"><?= $rxFrequencySafe ?></span>
                                                </div>
                                                <button type="button" class="btn btn-sm btn-success fw-bold px-3 py-1" style="font-size: 11px;"
                                                    onclick='openGiveModal(<?= json_encode($rxName !== "" ? $rxName : "Medicine not specified", JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_TAG | JSON_HEX_AMP) ?>, <?= json_encode($rxDose !== "" ? $rxDose : "Not specified", JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_TAG | JSON_HEX_AMP) ?>)'>
                                                    <i class="bi bi-check2-circle me-1"></i> GIVE
                                                </button>
                                            </div>
                                        <?php endforeach; ?>
                                    <?php endif; ?>
                                </div>
                            </div>
                        </div>

                        <!-- RECORD VITALS -->
                        <div class="col-md-6">
                            <div class="card border h-100">
                                <div class="card-header bg-light py-2 px-3 border-bottom d-flex justify-content-between align-items-center">
                                    <h6 class="mb-0 fw-bold text-dark small"><i class="bi bi-heart-pulse-fill text-danger me-2"></i>RECORD NURSING VITALS</h6>
                                </div>
                                <div class="card-body p-3">
                                    <form method="POST">
                                        <input type="hidden" name="nurse_action" value="save_vitals">
                                        <input type="hidden" name="ipd_id" value="<?= $selected_ipd_id ?>">
                                        <div class="mb-3">
                                            <label class="form-label" style="font-size: 10px; font-weight: 800;">RECORD TIME *</label>
                                            <input type="text" name="recorded_time" class="form-control compact-input fw-bold js-datetime-picker" value="<?= date('Y-m-d H:i:S') ?>" placeholder="DD-MM-YYYY HH:MM AM/PM" autocomplete="off" required>
                                        </div>
                                        <div class="row g-2 mb-3">
                                            <?php foreach($active_vitals as $v): ?>
                                                <div class="col-6">
                                                    <div class="vital-box">
                                                        <span class="vital-label"><?= htmlspecialchars($v['vital_name']) ?> <?= $v['unit'] ? '('.htmlspecialchars($v['unit']).')' : '' ?></span>
                                                        <input type="text" inputmode="text" name="vitals[<?= htmlspecialchars($v['vital_key']) ?>]" class="form-control compact-input border-0 bg-white shadow-sm fw-bold text-dark text-uppercase" placeholder="<?= htmlspecialchars($v['placeholder']) ?>">
                                                    </div>
                                                </div>
                                            <?php endforeach; ?>
                                        </div>
                                        <button type="submit" class="btn btn-primary btn-sm w-100 fw-bold py-2 shadow-sm"><i class="bi bi-save me-1"></i> SAVE VITALS</button>
                                    </form>
                                </div>
                            </div>
                        </div>
                    </div>

                    <!-- HISTORY TIMELINES -->
                    <div class="row g-3 mt-2">
                        <div class="col-md-6">
                            <div class="card border shadow-none">
                                <div class="card-header bg-white py-2 px-3 border-bottom"><h6 class="mb-0 fw-bold small text-secondary">MEDICATION HISTORY (LAST 20)</h6></div>
                                <div class="card-body p-0" style="max-height: 250px; overflow-y: auto;">
                                    <table class="table table-sm table-hover mb-0" style="font-size: 11px;">
                                        <thead class="table-light sticky-top"><tr><th class="ps-3">TIME</th><th>MEDICINE</th><th>DOSE</th></tr></thead>
                                        <tbody>
                                            <?php if(empty($medication_logs)): ?>
                                                <tr><td colspan="3" class="text-center text-muted py-3 fw-bold">NO RECORDS FOUND.</td></tr>
                                            <?php else: foreach($medication_logs as $log): ?>
                                                <tr>
                                                    <td class="text-nowrap fw-bold text-success ps-3"><?= date('d M Y h:i A', strtotime($log['given_time'])) ?></td>
                                                    <td class="fw-bold text-dark"><?= htmlspecialchars($log['medicine_name']) ?></td>
                                                    <td class="text-secondary fw-semibold"><?= htmlspecialchars($log['dose_given']) ?></td>
                                                </tr>
                                            <?php endforeach; endif; ?>
                                        </tbody>
                                    </table>
                                </div>
                            </div>
                        </div>

                        <div class="col-md-6">
                            <div class="card border shadow-none">
                                <div class="card-header bg-white py-2 px-3 border-bottom"><h6 class="mb-0 fw-bold small text-secondary">VITALS HISTORY (LAST 10)</h6></div>
                                <div class="card-body p-2" style="max-height: 250px; overflow-y: auto;">
                                    <?php if(empty($nursing_vitals)): ?>
                                        <div class="text-center text-muted small py-3 fw-bold">NO VITALS RECORDED YET.</div>
                                    <?php else: foreach($nursing_vitals as $nv): ?>
                                        <div class="border rounded p-2 mb-2 bg-light">
                                            <div class="fw-bold text-primary mb-2" style="font-size: 11px;"><i class="bi bi-clock me-1"></i> <?= date('d M Y h:i A', strtotime($nv['recorded_time'])) ?></div>
                                            <div class="d-flex flex-wrap gap-1">
                                                <?php 
                                                $vDecoded = json_decode($nv['vitals_json'], true); 
                                                if($vDecoded) {
                                                    foreach($vDecoded as $k => $v) {
                                                        if(trim((string)$v) !== '') echo '<span class="badge bg-white text-dark border border-secondary" style="font-size:9px;"><strong>'.strtoupper(str_replace('_', ' ', $k)).':</strong> '.htmlspecialchars($v).'</span>';
                                                    }
                                                }
                                                ?>
                                            </div>
                                        </div>
                                    <?php endforeach; endif; ?>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        <?php endif; ?>
    </div>
</div>

<!-- EDIT LATEST DOCTOR CLINICAL UPDATE AND MEDICINES -->
<?php if ($selected && !empty($latest_doctor_round['id'])): ?>
<?php $editRx = json_decode((string)($latest_doctor_round['prescription_json'] ?? '{}'), true); $editItems = is_array($editRx['items'] ?? null) ? $editRx['items'] : []; ?>
<div class="modal fade" id="editDoctorUpdateModal" tabindex="-1" aria-hidden="true">
 <div class="modal-dialog modal-xl modal-dialog-scrollable"><div class="modal-content">
  <form method="POST" id="editDoctorUpdateForm">
   <input type="hidden" name="nurse_action" value="update_doctor_update">
   <input type="hidden" name="ipd_id" value="<?= (int)$selected_ipd_id ?>">
   <input type="hidden" name="round_id" value="<?= (int)$latest_doctor_round['id'] ?>">
   <input type="hidden" name="prescription_items_json" id="edit_prescription_items_json" value="[]">
   <div class="modal-header py-2 bg-light"><h6 class="modal-title fw-bold"><i class="bi bi-pencil-square text-primary me-2"></i>EDIT DOCTOR UPDATE & ORDERS</h6><button type="button" class="btn-close" data-bs-dismiss="modal"></button></div>
   <div class="modal-body">
    <div class="row g-2 mb-3">
     <?php foreach (['symptoms'=>'Symptoms / Complaints','diagnosis'=>'Diagnosis','investigations'=>'Investigations','advice'=>'Advice','doctor_notes'=>'Doctor Notes / Instructions'] as $field=>$label): ?>
      <div class="col-md-6"><label class="form-label small fw-bold"><?= htmlspecialchars($label) ?></label><textarea class="form-control form-control-sm" rows="2" name="<?= $field ?>" id="edit_doctor_<?= $field ?>" style="text-transform:none;"><?= htmlspecialchars((string)($latest_doctor_round[$field] ?? '')) ?></textarea></div>
     <?php endforeach; ?>
    </div>
    <div class="d-flex justify-content-between align-items-center mb-2"><h6 class="fw-bold small mb-0"><i class="bi bi-capsule text-danger me-1"></i>MEDICINE ORDERS</h6><button type="button" class="btn btn-sm btn-outline-success" onclick="addEditMedicineRow()"><i class="bi bi-plus-lg me-1"></i>ADD MEDICINE</button></div>
    <div class="table-responsive border rounded"><table class="table table-sm align-middle mb-0" style="min-width:850px;font-size:11px;">
     <thead class="table-light"><tr><th>MEDICINE</th><th>STRENGTH</th><th>DOSE</th><th>FREQUENCY</th><th>MEAL</th><th>FORM</th><th>DURATION</th><th>QTY</th><th></th></tr></thead>
     <tbody id="editMedicineRows">
      <?php foreach ($editItems as $med): if (!is_array($med)) continue; ?>
       <tr class="edit-med-row" data-original="<?= htmlspecialchars(json_encode($med, JSON_UNESCAPED_UNICODE | JSON_HEX_APOS | JSON_HEX_QUOT), ENT_QUOTES, 'UTF-8') ?>">
        <td><input class="form-control form-control-sm" data-field="name" value="<?= htmlspecialchars((string)($med['name'] ?? $med['medicine_name'] ?? '')) ?>"></td>
        <td><input class="form-control form-control-sm" data-field="strength" value="<?= htmlspecialchars((string)($med['strength'] ?? '')) ?>"></td>
        <td><input class="form-control form-control-sm" data-field="dose" value="<?= htmlspecialchars((string)($med['dose'] ?? $med['dosage'] ?? '')) ?>"></td>
        <td><input class="form-control form-control-sm" data-field="freq" value="<?= htmlspecialchars((string)($med['freq'] ?? $med['frequency'] ?? '')) ?>"></td>
        <td><input class="form-control form-control-sm" data-field="meal" value="<?= htmlspecialchars((string)($med['meal'] ?? '')) ?>"></td>
        <td><input class="form-control form-control-sm" data-field="form" value="<?= htmlspecialchars((string)($med['form'] ?? '')) ?>"></td>
        <td><input class="form-control form-control-sm" data-field="duration" value="<?= htmlspecialchars((string)($med['duration'] ?? '')) ?>"></td>
        <td><input class="form-control form-control-sm" data-field="qty" value="<?= htmlspecialchars((string)($med['qty'] ?? $med['quantity'] ?? '')) ?>"></td>
        <td><button type="button" class="btn btn-sm btn-outline-danger" onclick="this.closest('tr').remove()"><i class="bi bi-trash"></i></button></td>
       </tr>
      <?php endforeach; ?>
     </tbody></table></div>
    <small class="text-muted d-block mt-2">This updates the existing latest doctor round. Changes are recorded in System Audit Trail.</small>
   </div>
   <div class="modal-footer py-2"><button type="button" class="btn btn-sm btn-secondary" data-bs-dismiss="modal">CANCEL</button><button type="submit" class="btn btn-sm btn-primary fw-bold"><i class="bi bi-save me-1"></i>UPDATE DOCTOR RECORD</button></div>
  </form>
 </div></div>
</div>
<?php endif; ?>

<!-- IPD BED TRANSFER MODAL -->
<div class="modal fade" id="nurseBedTransferModal" tabindex="-1" aria-hidden="true"><div class="modal-dialog modal-dialog-centered"><div class="modal-content border-0 shadow">
  <div class="modal-header bg-light py-2"><h6 class="modal-title fw-bold"><i class="bi bi-arrow-left-right text-warning me-2"></i>TRANSFER PATIENT BED</h6><button type="button" class="btn-close" data-bs-dismiss="modal"></button></div>
  <form method="POST"><div class="modal-body"><input type="hidden" name="transfer_ipd_bed" value="1"><input type="hidden" name="transfer_ipd_id" id="nurse_transfer_ipd_id"><input type="hidden" name="current_bed_id" id="nurse_transfer_current_bed">
    <div class="mb-2"><label class="form-label small fw-bold">DESTINATION BED *</label><select name="target_bed_id" class="form-select form-select-sm" required><option value="">SELECT AVAILABLE BED</option><?php foreach ($transfer_beds as $bedOption): ?><option value="<?= (int)$bedOption['bed_id'] ?>"><?= htmlspecialchars($bedOption['building_name'].' / ROOM '.$bedOption['room_no'].' / BED '.$bedOption['bed_no']) ?></option><?php endforeach; ?></select></div>
    <div><label class="form-label small fw-bold">REASON (OPTIONAL)</label><textarea name="transfer_reason" class="form-control form-control-sm" rows="2" placeholder="E.G. SHIFT TO ICU / BED MAINTENANCE"></textarea></div>
    <div class="alert alert-warning small mt-3 mb-0 py-2">ADMISSION, CLINICAL NOTES AND BILLING WILL REMAIN LINKED TO THE SAME IPD NUMBER.</div>
  </div><div class="modal-footer py-2"><button type="button" class="btn btn-light btn-sm" data-bs-dismiss="modal">CANCEL</button><button type="submit" class="btn btn-warning btn-sm fw-bold">CONFIRM TRANSFER</button></div></form>
</div></div></div>

<!-- GIVE MEDICINE MODAL -->
<div class="modal fade" id="giveMedicineModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered modal-sm">
        <div class="modal-content border-0 shadow-lg rounded-3">
            <div class="modal-header py-2 bg-success text-white">
                <h6 class="modal-title fw-bold"><i class="bi bi-check-circle me-1"></i> CONFIRM MEDICATION</h6>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body p-3">
                <form method="POST">
                    <input type="hidden" name="nurse_action" value="give_medicine">
                    <input type="hidden" name="ipd_id" value="<?= $selected_ipd_id ?>">
                    
                    <div class="mb-2">
                        <label class="form-label small fw-bold text-secondary">MEDICINE</label>
                        <input type="text" name="medicine_name" id="modal_med_name" class="form-control form-control-sm fw-bold text-primary bg-light" readonly>
                    </div>
                    <div class="mb-2">
                        <label class="form-label small fw-bold text-secondary">DOSE</label>
                        <input type="text" name="dose" id="modal_med_dose" class="form-control form-control-sm text-uppercase bg-light fw-bold" readonly>
                    </div>
                    <div class="mb-2">
                        <label class="form-label small fw-bold text-secondary">GIVEN TIME *</label>
                        <input type="text" name="given_time" class="form-control form-control-sm fw-bold js-datetime-picker" value="<?= date('Y-m-d H:i:S') ?>" placeholder="DD-MM-YYYY HH:MM AM/PM" autocomplete="off" required>
                    </div>
                    <div class="mb-3">
                        <label class="form-label small fw-bold text-secondary">REMARKS (OPTIONAL)</label>
                        <input type="text" name="remarks" class="form-control form-control-sm" placeholder="E.g., After food" style="text-transform: none;">
                    </div>
                    <button type="submit" class="btn btn-success btn-sm w-100 fw-bold py-2"><i class="bi bi-check2-all me-1"></i> MARK AS GIVEN</button>
                </form>
            </div>
        </div>
    </div>
</div>

<script src="https://cdn.jsdelivr.net/npm/sweetalert2@11"></script>
<script>
<?php if (isset($_SESSION['swal_success'])): ?>Swal.fire({icon:'success',title:'Success',text:<?= json_encode($_SESSION['swal_success']) ?>,timer:2200,showConfirmButton:false});<?php unset($_SESSION['swal_success']); endif; ?>
<?php if (isset($_SESSION['swal_error'])): ?>Swal.fire({icon:'error',title:'Transfer Failed',text:<?= json_encode($_SESSION['swal_error']) ?>});<?php unset($_SESSION['swal_error']); endif; ?>
function openNurseBedTransfer(ipdId, currentBedId) {
    document.getElementById('nurse_transfer_ipd_id').value = ipdId;
    document.getElementById('nurse_transfer_current_bed').value = currentBedId;
    const modal = document.getElementById('nurseBedTransferModal');
    const select = modal.querySelector('select[name="target_bed_id"]');
    Array.from(select.options).forEach(opt => { opt.disabled = opt.value === String(currentBedId); });
    select.value = '';
    bootstrap.Modal.getOrCreateInstance(modal).show();
}
<?php if (isset($_SESSION['swal_success'])): ?>
    Swal.fire({
        icon: 'success', 
        title: 'Success', 
        text: <?= json_encode($_SESSION['swal_success']) ?>, 
        timer: 2000, 
        showConfirmButton: false
    });
    <?php unset($_SESSION['swal_success']); ?>
<?php endif; ?>

<?php if (!empty($err)): ?>
    Swal.fire({
        icon: 'error', 
        title: 'Error', 
        text: <?= json_encode($err) ?>
    });
<?php endif; ?>

function openGiveModal(medName, medDose) {
    document.getElementById('modal_med_name').value = medName;
    document.getElementById('modal_med_dose').value = medDose;
    bootstrap.Modal.getOrCreateInstance(document.getElementById('giveMedicineModal')).show();
}

function openDoctorUpdateEditor(tab) {
    const el = document.getElementById('editDoctorUpdateModal');
    if (!el) return;
    bootstrap.Modal.getOrCreateInstance(el).show();
    setTimeout(() => {
        if (tab === 'medicines') document.querySelector('#editMedicineRows input')?.focus();
        else document.getElementById('edit_doctor_symptoms')?.focus();
    }, 200);
}
function addEditMedicineRow() {
    const tbody = document.getElementById('editMedicineRows');
    if (!tbody) return;
    const tr = document.createElement('tr');
    tr.className = 'edit-med-row'; tr.dataset.original = '{}';
    ['name','strength','dose','freq','meal','form','duration','qty'].forEach(field => {
        const td = document.createElement('td'), input = document.createElement('input');
        input.className = 'form-control form-control-sm'; input.dataset.field = field; input.placeholder = field.toUpperCase();
        td.appendChild(input); tr.appendChild(td);
    });
    const td = document.createElement('td'), btn = document.createElement('button');
    btn.type = 'button'; btn.className = 'btn btn-sm btn-outline-danger'; btn.innerHTML = '<i class="bi bi-trash"></i>';
    btn.addEventListener('click', () => tr.remove()); td.appendChild(btn); tr.appendChild(td); tbody.appendChild(tr);
}
document.getElementById('editDoctorUpdateForm')?.addEventListener('submit', function () {
    const items = [];
    document.querySelectorAll('#editMedicineRows .edit-med-row').forEach(row => {
        let item = {}; try { item = JSON.parse(row.dataset.original || '{}'); } catch (e) {}
        row.querySelectorAll('[data-field]').forEach(input => {
            const field = input.dataset.field, value = input.value.trim();
            const aliases = {name:['name','medicine_name'], dose:['dose','dosage'], freq:['freq','frequency'], qty:['qty','quantity']};
            const keys = aliases[field] || [field];
            const key = keys.find(k => Object.prototype.hasOwnProperty.call(item,k)) || keys[0];
            if (value !== '' || Object.prototype.hasOwnProperty.call(item,key)) item[key] = value;
        });
        if (String(item.name || item.medicine_name || '').trim() !== '') items.push(item);
    });
    document.getElementById('edit_prescription_items_json').value = JSON.stringify(items);
});


// Simple search for left panel
document.getElementById('patientSearch')?.addEventListener('keyup', function() {
    let filter = this.value.toUpperCase();
    let items = document.querySelectorAll('.patient-list-item');
    items.forEach(item => {
        let text = item.innerText.toUpperCase();
        item.style.display = text.indexOf(filter) > -1 ? '' : 'none';
    });
});
</script>

<?php require_once __DIR__ . '/layout_footer.php'; ?>
