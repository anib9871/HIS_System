<?php
// admin/ipd_discharge_summary.php
$page_title = "Discharge Summary Builder";
require_once __DIR__ . '/../config/tenant_db.php';
require_once __DIR__ . '/../config/alerts.php';
require_once __DIR__ . '/../config/audit_helper.php';
require_once __DIR__ . '/../config/discharge_template_helper.php';
require_once __DIR__ . '/../config/ipd_billing_helper.php';

if (session_status() === PHP_SESSION_NONE) session_start();
date_default_timezone_set('Asia/Kolkata');

try {
    his_ensure_discharge_template_schema($tenant_pdo);
    his_ensure_ipd_financial_schema($tenant_pdo);
} catch (Throwable $e) {}

$org_id = (int)($_SESSION['org_id'] ?? 1);
$center_id = (int)($_SESSION['center_id'] ?? 1);
$user_id = (int)($_SESSION['user_id'] ?? 1);
$selected_ipd_id = (int)($_GET['ipd_id'] ?? 0);
$auto_print = isset($_GET['print']) && $_GET['print'] == '1';
$err = ''; $success = '';

/* ==========================================================
   AJAX: REFRESH ACTIVE MEDICINES MASTER
   ========================================================== */
if (isset($_GET['ajax']) && $_GET['ajax'] === 'get_medicines') {
    header('Content-Type: application/json; charset=utf-8');
    $subs = his_fetch_med_submasters($tenant_pdo, $org_id, $center_id);
    echo json_encode([
        'ok'          => true,
        'medicines'   => his_fetch_active_medicines($tenant_pdo, $org_id, $center_id),
        'frequencies' => $subs['frequencies'],
        'durations'   => $subs['durations'],
        'units'       => $subs['units'],
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

/* ==========================================================
   AJAX: FETCH DISCHARGE TEMPLATE DEFINITION
   ========================================================== */
if (isset($_GET['ajax']) && $_GET['ajax'] === 'get_discharge_template') {
    header('Content-Type: application/json; charset=utf-8');
    $tid = (int)($_GET['template_id'] ?? 0);
    try {
        $st = $tenant_pdo->prepare("
            SELECT *
            FROM discharge_template_master
            WHERE template_id = ?
              AND org_id = ?
              AND (center_id = ? OR center_id = 0 OR center_id IS NULL)
              AND status = 1
            LIMIT 1
        ");
        $st->execute([$tid, $org_id, $center_id]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            echo json_encode(['ok' => false, 'message' => 'Discharge template not found.']);
            exit;
        }
        echo json_encode(['ok' => true, 'template' => his_decode_discharge_template($row)], JSON_UNESCAPED_UNICODE);
    } catch (Throwable $e) {
        echo json_encode(['ok' => false, 'message' => $e->getMessage()]);
    }
    exit;
}

/* ==========================================================
   SAVE DISCHARGE SUMMARY
   ========================================================== */
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['save_summary'])) {
    $ipd_id = (int)$_POST['ipd_id'];
    $patient_id = (int)$_POST['patient_id'];
    $doctor_id = (int)$_POST['doctor_id'];
    $template_id = !empty($_POST['template_id']) ? (int)$_POST['template_id'] : null;
    $final_diagnosis = trim($_POST['final_diagnosis'] ?? '');
    $clinical_findings = trim($_POST['clinical_findings'] ?? '');
    $course_in_hospital = trim($_POST['course_in_hospital'] ?? '');
    $discharge_condition = trim($_POST['discharge_condition'] ?? 'Stable');
    $discharge_advice = trim($_POST['discharge_advice'] ?? '');
    $meds_json = trim($_POST['prescription_items_json'] ?? '[]');
    $custom_fields_json = trim((string)($_POST['custom_fields_values_json'] ?? '{}'));
    if ($custom_fields_json === '') $custom_fields_json = '{}';
    $follow_up_date = !empty($_POST['follow_up_date']) ? $_POST['follow_up_date'] : null;

    try {
        $tenant_pdo->beginTransaction();
        $check = $tenant_pdo->prepare("SELECT id, template_id, final_diagnosis, clinical_findings, course_in_hospital, discharge_condition, discharge_advice, discharge_medications_json, custom_fields_json, follow_up_date FROM ipd_discharge_summary WHERE ipd_id = ? AND org_id = ? FOR UPDATE");
        $check->execute([$ipd_id, $org_id]);
        $oldSummary = $check->fetch(PDO::FETCH_ASSOC) ?: null;
        if ($oldSummary) {
            $stmt = $tenant_pdo->prepare("
                UPDATE ipd_discharge_summary 
                SET template_id=?, final_diagnosis=?, clinical_findings=?, course_in_hospital=?, discharge_condition=?, discharge_advice=?, discharge_medications_json=?, custom_fields_json=?, follow_up_date=?
                WHERE ipd_id=? AND org_id=?
            ");
            $stmt->execute([$template_id, $final_diagnosis, $clinical_findings, $course_in_hospital, $discharge_condition, $discharge_advice, $meds_json, $custom_fields_json, $follow_up_date, $ipd_id, $org_id]);
        } else {
            $stmt = $tenant_pdo->prepare("
                INSERT INTO ipd_discharge_summary 
                (org_id, center_id, ipd_id, patient_id, doctor_id, template_id, final_diagnosis, clinical_findings, course_in_hospital, discharge_condition, discharge_advice, discharge_medications_json, custom_fields_json, follow_up_date, created_by) 
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
            ");
            $stmt->execute([$org_id, $center_id, $ipd_id, $patient_id, $doctor_id, $template_id, $final_diagnosis, $clinical_findings, $course_in_hospital, $discharge_condition, $discharge_advice, $meds_json, $custom_fields_json, $follow_up_date, $user_id]);
        }
        $summaryFields=['template_id'=>$template_id,'final_diagnosis'=>$final_diagnosis,'clinical_findings'=>$clinical_findings,'course_in_hospital'=>$course_in_hospital,'discharge_condition'=>$discharge_condition,'discharge_advice'=>$discharge_advice,'discharge_medications_json'=>$meds_json,'custom_fields_json'=>$custom_fields_json,'follow_up_date'=>$follow_up_date];
        $summaryChanges=[]; foreach($summaryFields as $f=>$v){$ov=$oldSummary[$f]??null;if($ov!=$v)$summaryChanges[]=['field_name'=>$f,'old_value'=>$ov,'new_value'=>$v];}
        audit_log_event($tenant_pdo, ['org_id'=>$org_id,'center_id'=>$center_id,'user_id'=>$user_id,'action_type'=>$oldSummary?'UPDATE':'INSERT','module_name'=>'IPD DISCHARGE SUMMARY','table_name'=>'ipd_discharge_summary','record_id'=>$ipd_id,'patient_id'=>$patient_id,'transaction_id'=>$ipd_id,'reason'=>trim((string)($_POST['audit_reason']??'Discharge summary saved')),'changes'=>$summaryChanges]);
        $tenant_pdo->commit();
        
        $_SESSION['swal_success'] = "Discharge Summary Saved Successfully!";
        header("Location: ipd_discharge_summary.php?ipd_id=" . $ipd_id);
        exit;
    } catch (Exception $e) { if($tenant_pdo->inTransaction())$tenant_pdo->rollBack(); $err = $e->getMessage(); }
}

/* ==========================================================
   FETCH ALL PATIENTS FOR LIST VIEW
   ========================================================== */
$patients_list = [];
try {
    $q = $tenant_pdo->prepare("
        SELECT a.*, p.uhid, p.fullname, p.gender, p.age, bd.bed_no, r.room_no, d.full_name AS doctor_name, dept.dept_name, ds.id AS summary_id 
        FROM ipd_admissions a
        JOIN patient_master p ON p.patient_id = a.patient_id
        JOIN master_beds bd ON a.bed_id = bd.id
        JOIN master_rooms r ON bd.room_id = r.id
        LEFT JOIN master_doctors d ON d.id = a.doctor_id
        LEFT JOIN master_departments dept ON dept.id = a.department_id
        LEFT JOIN ipd_discharge_summary ds ON ds.ipd_id = a.ipd_id
        WHERE a.org_id = ? AND a.center_id = ? 
        ORDER BY a.ipd_id DESC
        LIMIT 100
    ");
    $q->execute([$org_id, $center_id]);
    $patients_list = $q->fetchAll(PDO::FETCH_ASSOC) ?: [];
} catch (Exception $e) {}

/* ==========================================================
   FETCH ACTIVE MEDICINES WITH DOSE / FREQ / DURATION
   ========================================================== */
$active_medicines = his_fetch_active_medicines($tenant_pdo, $org_id, $center_id);
$med_submasters = his_fetch_med_submasters($tenant_pdo, $org_id, $center_id);

/* ==========================================================
   FETCH SINGLE SELECTED PATIENT DETAILS (IF ANY)
   ========================================================== */
$selected = null;
$summary_data = null;
$rx_items = [];
$total_charges = 0;
$advance_paid = 0;
$balance_due = 0;
$discharge_templates = [];
$active_template_id = 0;
$active_template_data = null;
$saved_custom_fields = [];
$has_saved_summary = false;

if ($selected_ipd_id > 0) {
    foreach ($patients_list as $pt) {
        if ((int)$pt['ipd_id'] === $selected_ipd_id) { $selected = $pt; break; }
    }

    if ($selected) {
        $ptDeptId = (int)($selected['department_id'] ?? 0);
        $ptDocId  = (int)($selected['doctor_id'] ?? 0);

        // Strict department/doctor template filtering so e.g. Cardiology patients do not see Pediatric templates
        try {
            if ($ptDeptId > 0) {
                $tplStmt = $tenant_pdo->prepare("
                    SELECT dtm.template_id, dtm.template_name, dtm.department_id, dtm.doctor_id, d.dept_name, doc.full_name AS doctor_name
                    FROM discharge_template_master dtm
                    LEFT JOIN master_departments d ON d.id = dtm.department_id
                    LEFT JOIN master_doctors doc ON doc.id = dtm.doctor_id
                    WHERE dtm.org_id = ?
                      AND (dtm.center_id = ? OR dtm.center_id = 0 OR dtm.center_id IS NULL)
                      AND dtm.status = 1
                      AND (dtm.department_id = ? OR (? > 0 AND dtm.doctor_id = ?))
                    ORDER BY dtm.template_name ASC
                ");
                $tplStmt->execute([$org_id, $center_id, $ptDeptId, $ptDocId, $ptDocId]);
                $discharge_templates = $tplStmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
            }
            if (empty($discharge_templates)) {
                $tplStmt = $tenant_pdo->prepare("
                    SELECT dtm.template_id, dtm.template_name, dtm.department_id, dtm.doctor_id, d.dept_name, doc.full_name AS doctor_name
                    FROM discharge_template_master dtm
                    LEFT JOIN master_departments d ON d.id = dtm.department_id
                    LEFT JOIN master_doctors doc ON doc.id = dtm.doctor_id
                    WHERE dtm.org_id = ?
                      AND (dtm.center_id = ? OR dtm.center_id = 0 OR dtm.center_id IS NULL)
                      AND dtm.status = 1
                      AND (
                            ((dtm.department_id IS NULL OR dtm.department_id = 0) AND (dtm.doctor_id IS NULL OR dtm.doctor_id = 0))
                         OR (? > 0 AND dtm.doctor_id = ?)
                      )
                    ORDER BY dtm.template_name ASC
                ");
                $tplStmt->execute([$org_id, $center_id, $ptDocId, $ptDocId]);
                $discharge_templates = $tplStmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
            }
        } catch (Throwable $e) {}
        // Fetch Summary Data
        $sStmt = $tenant_pdo->prepare("SELECT * FROM ipd_discharge_summary WHERE ipd_id = ? AND org_id = ? LIMIT 1");
        $sStmt->execute([$selected_ipd_id, $org_id]);
        $summary_data = $sStmt->fetch(PDO::FETCH_ASSOC);
        $has_saved_summary = !empty($summary_data['id']);

        if ($has_saved_summary) {
            $active_template_id = (int)($summary_data['template_id'] ?? 0);
            $decCf = json_decode((string)($summary_data['custom_fields_json'] ?? '{}'), true);
            if (is_array($decCf)) $saved_custom_fields = $decCf;
        } else {
            $active_template_id = his_match_discharge_template_id(
                $tenant_pdo,
                $org_id,
                $center_id,
                (int)($selected['doctor_id'] ?? 0),
                (int)($selected['department_id'] ?? 0)
            );
        }

        if ($active_template_id > 0) {
            $atStmt = $tenant_pdo->prepare("
                SELECT *
                FROM discharge_template_master
                WHERE template_id = ? AND org_id = ? AND (center_id = ? OR center_id = 0 OR center_id IS NULL)
                LIMIT 1
            ");
            $atStmt->execute([$active_template_id, $org_id, $center_id]);
            $atRow = $atStmt->fetch(PDO::FETCH_ASSOC);
            if ($atRow) {
                $active_template_data = his_decode_discharge_template($atRow);
            } else {
                $active_template_id = 0;
            }
        }

        if ($summary_data && !empty($summary_data['discharge_medications_json'])) {
            $dec = json_decode($summary_data['discharge_medications_json'], true);
            if (is_array($dec)) $rx_items = $dec;
        } else {
            // Auto-fetch last diagnosis from ward rounds
            $wStmt = $tenant_pdo->prepare("SELECT diagnosis FROM ipd_ward_rounds WHERE ipd_id = ? AND diagnosis != '' ORDER BY id DESC LIMIT 1");
            $wStmt->execute([$selected_ipd_id]);
            if ($wd = $wStmt->fetch(PDO::FETCH_ASSOC)) {
                $summary_data['final_diagnosis'] = $wd['diagnosis'];
            }
        }

        // Fetch Billing Data (synced with normalized IPD Billing & Payment Ledger)
        $finSummary = his_get_ipd_financial_summary($tenant_pdo, $org_id, $center_id, $selected_ipd_id);
        $total_charges     = $finSummary['gross_charges'];
        $discount_amount   = $finSummary['discount_amount'];
        $advance_paid      = $finSummary['net_paid'];
        $tpa_preauth       = $finSummary['tpa_preauth'];
        $balance_due       = $finSummary['balance_payable'];
        $refundable_amount = $finSummary['refundable_amount'];
        $charge_head_totals = his_get_ipd_charge_head_totals($tenant_pdo, $org_id, $center_id, $selected_ipd_id);
    }
}

$charge_head_totals = $charge_head_totals ?? [];

require_once __DIR__ . '/layout_header.php';
?>

<style>
body, .card, .form-control, .btn, .badge, th, td, label, select { text-transform: uppercase; }
input[type="date"], textarea { text-transform: none; }
.dd-patient-banner { background:linear-gradient(135deg,#f0fdf4,#ffffff); border:1px solid #bbf7d0; border-radius:9px; padding:12px 15px; margin-bottom: 1rem; }
.compact-input { min-height: 28px; height: 28px; font-size: 11px; padding: 2px 8px; }
.form-label { font-size: 10px; font-weight: 800; color: #475569; }
.ds-sub-heading { font-size: 11px; font-weight: 900; color: #173b67; background: #eef4fb; border-left: 4px solid #2563eb; padding: 5px 10px; border-radius: 4px; letter-spacing: .4px; text-transform: uppercase; margin-top: 4px; }
.cf-value { text-transform: none !important; }
.ds-alert-box { border-radius: 6px; padding: 10px 12px; font-size: 12px; }
.ds-alert-danger { background: #fef2f2; border: 1px solid #fca5a5; border-left: 4px solid #dc2626; color: #7f1d1d; }
.ds-alert-warning { background: #fffbeb; border: 1px solid #fcd34d; border-left: 4px solid #d97706; color: #78350f; }
.ds-alert-info { background: #eff6ff; border: 1px solid #93c5fd; border-left: 4px solid #2563eb; color: #1e3a8a; }
.ds-custom-table th { font-size: 10px; font-weight: 800; color: #173b67; background: #edf2f7; }
.ds-custom-table td input { border: 1px solid transparent; background: transparent; width: 100%; font-size: 11px; padding: 2px 4px; }
.ds-custom-table td input:focus { border-color: #93c5fd; background: #fff; outline: none; }
.print-only { display: none; }

/* ==========================================================
   CLEAN, COMPACT & SINGLE-PAGE PRINT CSS
   ========================================================== */
@media print {
    @page { margin: 8mm; size: A4 portrait; }
    body { background: #fff !important; font-size: 10pt; color: #000; font-family: 'Helvetica Neue', Helvetica, Arial, sans-serif; line-height: 1.2; }
    
    .print-hide, .sidebar, .topbar, header, nav, footer, .btn, .card-header, .add-med-section { 
        display: none !important; 
    }
    
    .col-md-11, .col-lg-10 { width: 100% !important; max-width: 100% !important; padding: 0 !important; }
    .card { border: none !important; box-shadow: none !important; margin: 0 !important; }
    .card-body { padding: 0 !important; }
    
    .print-only { display: block !important; }
    
    /* Compact Header */
    .invoice-header { text-align: center; border-bottom: 2px solid #222; padding-bottom: 5px; margin-bottom: 10px; }
    .invoice-header h2 { margin: 0; font-size: 16pt; font-weight: 900; color: #111; }
    .invoice-header h6 { margin: 2px 0 0 0; font-size: 10pt; font-weight: 600; color: #444; letter-spacing: 1px; }

    /* Compact Patient Banner */
    .dd-patient-banner { 
        background: transparent !important; border: none !important; border-radius: 0 !important; 
        padding: 0 0 5px 0 !important; margin-bottom: 10px !important; border-bottom: 1px dashed #aaa !important;
    }
    
    /* Remove padding from form elements */
    .form-control, .form-select { 
        border: none !important; background: transparent !important; padding: 0 !important; 
        font-weight: bold; font-size: 9.5pt !important; color: #000 !important; height: auto !important;
        resize: none; overflow: hidden; margin-bottom: 3px !important;
    }
    .form-label { font-size: 8pt; color: #555; margin-bottom: 1px; border-bottom: 1px solid #ddd; display: inline-block; padding-bottom: 1px; }
    
    /* Shrink Bootstrap Gaps */
    .row.g-4 { --bs-gutter-y: 0.5rem !important; }
    .mt-4 { margin-top: 10px !important; }
    .mb-3 { margin-bottom: 5px !important; }
    .p-3 { padding: 8px !important; }
    
    /* Compact Tables */
    .table { border-collapse: collapse !important; width: 100% !important; margin-bottom: 10px !important; }
    .table th, .table td { border: 1px solid #000 !important; padding: 4px 6px !important; font-size: 9pt !important; color: #000 !important; }
    .table th { background: #f8f9fa !important; font-weight: bold; }
    
    /* Compact Billing Summary */
    .print-bill-container { background: transparent !important; border: 1px solid #000 !important; border-radius: 0 !important; padding: 5px 10px !important; margin-top: 10px !important; }
    .print-bill-container h6 { font-size: 9pt; margin-bottom: 5px !important; }
    .print-bill-container .border-start, .print-bill-container .border-end { border-color: #000 !important; }
    .text-success, .text-danger { color: #000 !important; }
    
    /* Professional hospital discharge document (margin:0 hides browser URL/IP header & footer) */
    @page { size: A4 portrait; margin: 0; }
    * { -webkit-print-color-adjust: exact !important; print-color-adjust: exact !important; }
    body { font-family: Arial, Helvetica, sans-serif !important; font-size: 9.5pt !important; line-height: 1.42 !important; color: #172033 !important; padding: 12mm 14mm !important; }
    .row.justify-content-center, .col-md-11, .col-lg-10 { display: block !important; width: 100% !important; max-width: 100% !important; margin: 0 !important; padding: 0 !important; }
    .card, .card-body { border: 0 !important; box-shadow: none !important; padding: 0 !important; margin: 0 !important; }
    .invoice-header { display: block !important; text-align: left !important; position: relative; border: 0 !important; border-bottom: 3px solid #173b67 !important; padding: 0 0 11px !important; margin: 0 0 15px !important; }
    .invoice-header h2 { color: #173b67 !important; font-size: 21pt !important; font-weight: 800 !important; letter-spacing: .2px !important; margin: 0 0 3px !important; }
    .invoice-header h6 { color: #263b55 !important; font-size: 11pt !important; font-weight: 700 !important; letter-spacing: 1.1px !important; margin: 0 !important; }
    .invoice-header:after { content: "INPATIENT DEPARTMENT  |  CLINICAL RECORD"; display: block; color: #64748b; font-size: 7.5pt; font-weight: 700; letter-spacing: .8px; margin-top: 5px; }
    .dd-patient-banner { display: flex !important; justify-content: space-between !important; align-items: flex-start !important; gap: 16px !important; flex-wrap: nowrap !important; background: #f1f5f9 !important; border: 1px solid #cbd5e1 !important; border-left: 4px solid #2563eb !important; border-radius: 5px !important; padding: 11px 13px !important; margin: 0 0 15px !important; page-break-inside: avoid; }
    .dd-patient-banner .fs-5 { font-size: 13pt !important; color: #14243a !important; margin-bottom: 3px !important; }
    .dd-patient-banner .text-success { color: #334155 !important; font-size: 8.5pt !important; }
    .dd-patient-banner .text-danger { color: #173b67 !important; font-size: 9pt !important; }
    .dd-patient-banner .text-muted, .dd-patient-banner .text-dark { color: #475569 !important; }
    .dd-patient-banner .print-only { display: block !important; margin-top: 5px !important; }
    .row.g-4 { --bs-gutter-x: 12px !important; --bs-gutter-y: 10px !important; margin-top: 0 !important; }
    .row.g-4 > [class*="col-"], .row.g-3 > .col-md-6 { width: 50% !important; flex: 0 0 50% !important; }
    .row.g-4 > .col-md-12, .row.g-3 > .col-md-12, .row.g-3 > .col-12 { width: 100% !important; flex: 0 0 100% !important; }
    .row.g-3 > .col-md-4 { width: 33.333% !important; flex: 0 0 33.333% !important; }
    .form-label { display: block !important; color: #173b67 !important; font-size: 8pt !important; font-weight: 800 !important; letter-spacing: .45px !important; border: 0 !important; margin: 0 0 4px !important; padding: 0 0 3px !important; border-bottom: 1px solid #dbe3ec !important; }
    .print-mirror { display: block !important; width: 100% !important; min-height: 24px !important; height: auto !important; border: 1px solid #d9e1ea !important; border-radius: 3px !important; background: #fff !important; color: #1e293b !important; padding: 5px 7px !important; font-size: 9pt !important; font-weight: 500 !important; line-height: 1.4 !important; white-space: pre-wrap !important; word-break: break-word !important; overflow: visible !important; }
    .ds-alert-box .print-mirror { border: 0 !important; background: transparent !important; padding: 2px 0 0 !important; min-height: 0 !important; color: inherit !important; }
    .ds-custom-table td .print-mirror { border: 0 !important; background: transparent !important; padding: 0 !important; min-height: 0 !important; font-size: 8.5pt !important; }
    textarea, select, input.cf-value, input.cf-table-cell { overflow: visible !important; }
    .print-only { display: block !important; }
    .print-hide, .sidebar, .topbar, header, nav, footer, .btn, .card-header, .add-med-section, .print-hide, .table .print-hide { display: none !important; }
    .mt-4 { margin-top: 12px !important; }
    .mb-3 { margin-bottom: 9px !important; }
    .p-3 { padding: 9px !important; }
    .print-med-container, .print-bill-container { background: #fff !important; border: 1px solid #cbd5e1 !important; border-radius: 5px !important; padding: 10px 11px !important; margin-top: 13px !important; page-break-inside: avoid; }
    .print-med-container h6, .print-bill-container h6 { color: #173b67 !important; font-size: 9pt !important; font-weight: 800 !important; letter-spacing: .35px !important; border-bottom: 1px solid #dbe3ec; padding-bottom: 6px; margin-bottom: 7px !important; }
    #medTable { width: 100% !important; border-collapse: collapse !important; margin: 0 !important; }
    #medTable th { background: #edf2f7 !important; color: #173b67 !important; font-size: 8pt !important; font-weight: 800 !important; border: 1px solid #cbd5e1 !important; padding: 6px 7px !important; }
    #medTable td { color: #1e293b !important; font-size: 8.5pt !important; border: 1px solid #dbe3ec !important; padding: 6px 7px !important; }
    .print-bill-container .row { display: flex !important; align-items: stretch !important; }
    .print-bill-container .row > div { flex: 1 1 33.333% !important; width: 33.333% !important; }
    .print-bill-container .fw-bold.text-muted { color: #64748b !important; font-size: 7.5pt !important; letter-spacing: .35px; }
    .print-bill-container .fs-6 { color: #14243a !important; font-size: 12pt !important; font-weight: 800 !important; }
    .print-bill-container .border-start, .print-bill-container .border-end { border-color: #dbe3ec !important; }
    .text-success, .text-danger { color: #172033 !important; }
    .print-signatures { display: flex !important; justify-content: space-between !important; gap: 35px !important; margin-top: 42px !important; page-break-inside: avoid; }
    .print-signatures > div { width: 42% !important; text-align: center !important; }
    .print-signatures hr { border: 0 !important; border-top: 1px solid #64748b !important; margin: 0 0 6px !important; }
    .print-signatures span { color: #334155 !important; font-size: 7.5pt !important; font-weight: 700 !important; letter-spacing: .3px; }
    .auto-resize, .print-med-container, .print-bill-container, .print-signatures, .print-footer-note { page-break-inside: avoid; }
    .d-none { display: none !important; }
    .ds-sub-heading { background: #edf2f7 !important; color: #173b67 !important; border-left: 3px solid #173b67 !important; padding: 4px 8px !important; font-size: 8.5pt !important; margin: 6px 0 2px !important; page-break-after: avoid; }
    .ds-alert-danger { background: #fef2f2 !important; border: 1px solid #fca5a5 !important; border-left: 4px solid #dc2626 !important; color: #7f1d1d !important; padding: 7px 9px !important; page-break-inside: avoid; }
    .ds-alert-warning { background: #fffbeb !important; border: 1px solid #fcd34d !important; border-left: 4px solid #d97706 !important; color: #78350f !important; padding: 7px 9px !important; page-break-inside: avoid; }
    .ds-alert-info { background: #eff6ff !important; border: 1px solid #93c5fd !important; border-left: 4px solid #2563eb !important; color: #1e3a8a !important; padding: 7px 9px !important; page-break-inside: avoid; }
    .ds-alert-box textarea { background: transparent !important; border: 0 !important; padding: 2px 0 0 !important; font-size: 8.5pt !important; color: inherit !important; }
    .ds-custom-table { width: 100% !important; border-collapse: collapse !important; margin: 2px 0 !important; page-break-inside: avoid; }
    .ds-custom-table th { background: #edf2f7 !important; color: #173b67 !important; border: 1px solid #cbd5e1 !important; padding: 5px 7px !important; font-size: 8pt !important; font-weight: 800 !important; }
    .ds-custom-table td { border: 1px solid #dbe3ec !important; padding: 4px 6px !important; font-size: 8.5pt !important; color: #1e293b !important; }
    .ds-custom-table td input { border: 0 !important; padding: 0 !important; font-size: 8.5pt !important; color: #1e293b !important; }
    .print-signatures { display: flex !important; justify-content: space-between !important; gap: 24px !important; margin-top: 38px !important; page-break-inside: avoid; }
    .print-signatures > div { flex: 1 1 0 !important; width: auto !important; text-align: center !important; }
    .print-footer-note { border: 1px dashed #94a3b8; background: #f8fafc !important; padding: 7px 10px; border-radius: 4px; font-size: 8.5pt; color: #1e293b; margin-top: 12px; }
}
</style>

<!-- FULL WIDTH CONTAINER -->
<div class="row justify-content-center">
    <div class="col-md-11 col-lg-10">
        
        <?php if(!$selected): ?>
            <!-- LIST VIEW (WHEN NO PATIENT IS SELECTED) -->
            <div class="card border-0 shadow-sm mt-3">
                <div class="card-header bg-white py-2 px-3 border-bottom d-flex flex-wrap justify-content-between align-items-center gap-2">
                    <h6 class="mb-0 fw-bold text-dark small"><i class="bi bi-list-check text-primary me-2"></i>ALL DISCHARGE SUMMARIES</h6>
                    <div class="d-flex align-items-center gap-2">
                        <input type="text" id="summarySearch" class="form-control form-control-sm compact-input" style="width: 240px;" placeholder="SEARCH PATIENT OR IPD NO...">
                        <a href="discharge_template_master.php" class="btn btn-sm btn-outline-primary fw-bold text-nowrap" style="font-size: 11px;">
                            <i class="bi bi-layout-text-window-reverse me-1"></i> TEMPLATES
                        </a>
                    </div>
                </div>
                <div class="card-body p-0">
                    <div class="table-responsive" style="max-height: 75vh; overflow-y: auto;">
                        <table class="table table-hover align-middle mb-0 small" id="summaryTable">
                            <thead class="table-light sticky-top">
                                <tr>
                                    <th class="ps-3">IPD No.</th>
                                    <th>Patient Details</th>
                                    <th>Bed / Doctor</th>
                                    <th>Admission Status</th>
                                    <th>Summary Status</th>
                                    <th class="text-end pe-3">Action</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php if(empty($patients_list)): ?>
                                    <tr><td colspan="6" class="text-center py-4 text-muted fw-bold">NO PATIENTS FOUND.</td></tr>
                                <?php else: ?>
                                    <?php foreach($patients_list as $pt): ?>
                                        <tr>
                                            <td class="ps-3 fw-bold text-primary font-monospace"><?= htmlspecialchars($pt['ipd_no']) ?></td>
                                            <td>
                                                <div class="fw-bold text-dark"><?= htmlspecialchars($pt['fullname']) ?></div>
                                                <div class="text-muted" style="font-size: 10px;"><?= htmlspecialchars($pt['uhid']) ?> | <?= !empty($pt['age']) ? $pt['age'].' Yrs' : '' ?></div>
                                            </td>
                                            <td>
                                                <div class="fw-bold text-secondary"><?= htmlspecialchars($pt['room_no'] . ' - ' . $pt['bed_no']) ?></div>
                                                <div class="text-muted" style="font-size: 10px;">DR. <?= htmlspecialchars($pt['doctor_name'] ?? 'N/A') ?></div>
                                            </td>
                                            <td>
                                                <?php if((int)$pt['status'] === 1): ?>
                                                    <span class="badge bg-warning-subtle text-warning border border-warning px-2">ADMITTED</span>
                                                <?php else: ?>
                                                    <span class="badge bg-success-subtle text-success border border-success px-2">DISCHARGED</span>
                                                <?php endif; ?>
                                            </td>
                                            <td>
                                                <?php if($pt['summary_id']): ?>
                                                    <span class="badge bg-success"><i class="bi bi-check2-all"></i> SAVED</span>
                                                <?php else: ?>
                                                    <span class="badge bg-secondary">PENDING</span>
                                                <?php endif; ?>
                                            </td>
                                            <td class="text-end pe-3">
                                                <div class="d-flex justify-content-end align-items-center gap-2 flex-nowrap">
                                                    <a href="?ipd_id=<?= $pt['ipd_id'] ?>" class="btn btn-sm btn-outline-primary py-1 px-2 fw-bold" style="font-size: 10px; white-space: nowrap;" title="Edit Summary">
                                                        <i class="bi bi-pencil me-1"></i> BUILD
                                                    </a>
                                                    <a href="?ipd_id=<?= $pt['ipd_id'] ?>&print=1" class="btn btn-sm btn-outline-dark py-1 px-2 fw-bold" style="font-size: 10px; white-space: nowrap;" title="Print Summary">
                                                        <i class="bi bi-printer me-1"></i> PRINT
                                                    </a>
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
            
        <?php else: ?>
            <!-- SUMMARY BUILDER VIEW -->
            <div class="card border-0 shadow-sm mb-3 mt-3">
                <div class="card-header bg-white py-2 px-3 border-bottom d-flex flex-wrap justify-content-between align-items-center gap-2 print-hide">
                    <h6 class="mb-0 fw-bold text-dark small"><i class="bi bi-journal-medical text-primary me-2"></i>DISCHARGE SUMMARY BUILDER</h6>
                    <div class="d-flex flex-wrap align-items-center gap-2">
                        <div class="input-group input-group-sm" style="width: auto;">
                            <span class="input-group-text bg-light fw-bold" style="font-size: 10px;">TEMPLATE</span>
                            <select id="discharge_template_id" class="form-select form-select-sm fw-semibold" style="max-width: 240px; font-size: 11px;" onchange="onTemplateDropdownChange()">
                                <option value="">-- DEFAULT STANDARD FORMAT --</option>
                                <?php foreach ($discharge_templates as $dt): ?>
                                    <?php
                                        $scopeTag = !empty($dt['doctor_name'])
                                            ? ('Dr. ' . $dt['doctor_name'])
                                            : (!empty($dt['dept_name']) ? $dt['dept_name'] : 'General');
                                    ?>
                                    <option value="<?= (int)$dt['template_id'] ?>" <?= ($active_template_id === (int)$dt['template_id']) ? 'selected' : '' ?>>
                                        <?= htmlspecialchars($dt['template_name'] . ' (' . $scopeTag . ')') ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                            <button type="button" class="btn btn-outline-primary fw-bold" style="font-size: 10px;" onclick="onTemplateDropdownChange(true)">APPLY</button>
                        </div>
                        <a href="discharge_template_master.php" class="btn btn-sm btn-outline-secondary fw-bold px-2 py-1" style="font-size: 11px;" title="Create or edit custom discharge templates">
                            <i class="bi bi-layout-text-window-reverse me-1"></i> MANAGE TEMPLATES
                        </a>
                        <a href="ipd_discharge_summary.php" class="btn btn-sm btn-outline-dark fw-bold px-3 py-1" style="font-size: 11px;"><i class="bi bi-arrow-left me-1"></i> BACK TO LIST</a>
                    </div>
                </div>
                <div class="card-body p-4">
                    
                    <!-- HOSPITAL PRINT HEADER -->
                    <div class="print-only invoice-header">
                        <div style="display:flex; justify-content:space-between; align-items:flex-start; gap:12px;">
                            <div>
                                <h2><?= htmlspecialchars($_SESSION['org_name'] ?? 'HOSPITAL') ?></h2>
                                <h6 id="printDocumentTitle"><?= htmlspecialchars($active_template_data['document_title'] ?? 'CLINICAL DISCHARGE SUMMARY') ?></h6>
                                <div id="printHeaderSubtitle" style="font-size:8.5pt;color:#475569;margin-top:4px;font-weight:600;"><?= htmlspecialchars(($active_template_data['header_subtitle'] ?? '') ?: 'INPATIENT CARE & MEDICAL RECORD') ?></div>
                            </div>
                            <div style="text-align:right; font-size:8pt; color:#475569; font-weight:700; white-space:nowrap;">
                                <div>PRINTED ON:</div>
                                <div class="print-datetime-now" style="color:#172033;"><?= date('d-M-Y h:i A') ?></div>
                            </div>
                        </div>
                    </div>

                    <?php
                        $cleanDocName = preg_replace('/^DR\.?\s*/i', '', trim((string)($selected['doctor_name'] ?? '')));
                        $pdfSaveTitle = preg_replace('/\s+/', '_', preg_replace('/[\/\\\\:*?"<>|]+/', '-', trim((string)$selected['fullname']) . '_' . trim((string)$selected['ipd_no']) . '_' . trim((string)$selected['uhid'])));
                    ?>
                    <!-- PATIENT BANNER -->
                    <div class="dd-patient-banner d-flex justify-content-between gap-3 flex-wrap align-items-center">
                        <div>
                            <div class="fw-bold fs-5 text-dark">NAME:- <?= htmlspecialchars($selected['fullname']) ?></div>
                            <div class="text-success font-monospace fw-bold" style="font-size: 12px;">IPD NO.: <?= htmlspecialchars($selected['ipd_no']) ?> | UHID: <?= htmlspecialchars($selected['uhid']) ?></div>
                            <div class="small text-muted mt-1 print-only" style="font-size:10px;">
                                <strong>ADMITTED:</strong> <?= date('d-M-Y h:i A', strtotime($selected['admission_date'])) ?><br>
                                <?php if(!empty($selected['discharge_date'])): ?>
                                    <strong>DISCHARGED:</strong> <?= date('d-M-Y h:i A', strtotime($selected['discharge_date'])) ?><br>
                                <?php endif; ?>
                                <strong>GENDER / AGE:</strong> <?= htmlspecialchars($selected['gender']) ?> / <?= htmlspecialchars($selected['age']) ?> YRS
                            </div>
                        </div>
                        <div class="text-end d-flex flex-column align-items-end">
                            <div class="fw-bold text-danger fs-6">BED: <?= htmlspecialchars($selected['room_no'] . ' - ' .$selected['bed_no']) ?></div>
                            <div class="small text-dark fw-bold mb-1" style="font-size:10px;">
                                DR. <?= htmlspecialchars(strtoupper($cleanDocName ?: 'N/A')) ?>
                                <?= !empty($selected['dept_name']) ? (' | ' . htmlspecialchars(strtoupper($selected['dept_name']))) : '' ?>
                            </div>
                            
                            <?php if($summary_data): ?>
                                <button type="button" class="btn btn-dark btn-sm fw-bold mt-1 print-hide" style="font-size:10px; padding:4px 10px;" onclick="triggerPrintSummary()"><i class="bi bi-printer me-1"></i> PRINT SUMMARY</button>
                            <?php endif; ?>
                        </div>
                    </div>

                    <form method="POST" id="dischargeForm" onsubmit="return prepareDischargeSave();">
                        <input type="hidden" name="save_summary" value="1">
                        <input type="hidden" name="ipd_id" value="<?= $selected_ipd_id ?>">
                        <input type="hidden" name="patient_id" value="<?= $selected['patient_id'] ?>">
                        <input type="hidden" name="doctor_id" value="<?= $selected['doctor_id'] ?: $user_id ?>">
                        <input type="hidden" id="form_template_id" name="template_id" value="<?= $active_template_id > 0 ? (int)$active_template_id : '' ?>">
                        <input type="hidden" id="prescription_items_json" name="prescription_items_json" value="<?= htmlspecialchars(json_encode($rx_items)) ?>">
                        <input type="hidden" id="custom_fields_values_json" name="custom_fields_values_json" value="<?= htmlspecialchars(json_encode($saved_custom_fields, JSON_UNESCAPED_UNICODE), ENT_QUOTES) ?>">

                        <div class="row g-4" id="standardSectionsGrid">
                            <div class="col-md-6" id="secWrap_final_diagnosis">
                                <label class="form-label">FINAL DIAGNOSIS *</label>
                                <textarea name="final_diagnosis" id="final_diagnosis" class="form-control text-uppercase auto-resize print-hide mirror-src" rows="2" required placeholder="E.G. ACUTE APPENDICITIS"><?= htmlspecialchars($summary_data['final_diagnosis'] ?? '') ?></textarea>
                                <div class="print-only print-mirror" data-mirror-for="final_diagnosis"></div>
                            </div>
                            <div class="col-md-6" id="secWrap_clinical_findings">
                                <label class="form-label">CLINICAL FINDINGS (ON ADMISSION)</label>
                                <textarea name="clinical_findings" id="clinical_findings" class="form-control text-uppercase auto-resize print-hide mirror-src" rows="2" placeholder="PRESENTING COMPLAINTS AND INITIAL VITALS..."><?= htmlspecialchars($summary_data['clinical_findings'] ?? '') ?></textarea>
                                <div class="print-only print-mirror" data-mirror-for="clinical_findings"></div>
                            </div>
                            
                            <div class="col-md-12" id="secWrap_course_in_hospital">
                                <label class="form-label">COURSE IN HOSPITAL *</label>
                                <textarea name="course_in_hospital" id="course_in_hospital" class="form-control text-uppercase auto-resize print-hide mirror-src" rows="3" required placeholder="DETAIL THE TREATMENT GIVEN, SURGERIES PERFORMED, AND PATIENT'S RESPONSE..."><?= htmlspecialchars($summary_data['course_in_hospital'] ?? '') ?></textarea>
                                <div class="print-only print-mirror" data-mirror-for="course_in_hospital"></div>
                            </div>

                            <div class="col-md-6" id="secWrap_discharge_advice">
                                <label class="form-label">DISCHARGE ADVICE / DIET</label>
                                <textarea name="discharge_advice" id="discharge_advice" class="form-control text-uppercase auto-resize print-hide mirror-src" rows="2" placeholder="E.G. SOFT DIET, AVOID HEAVY LIFTING..."><?= htmlspecialchars($summary_data['discharge_advice'] ?? '') ?></textarea>
                                <div class="print-only print-mirror" data-mirror-for="discharge_advice"></div>
                            </div>
                            <div class="col-md-3" id="secWrap_discharge_condition">
                                <label class="form-label">DISCHARGE CONDITION *</label>
                                <select name="discharge_condition" id="discharge_condition" class="form-select text-uppercase fw-bold print-hide mirror-src" required>
                                    <?php $cond = $summary_data['discharge_condition'] ?? 'Stable/Cured'; ?>
                                    <option value="Stable/Cured" <?= $cond=='Stable/Cured'?'selected':'' ?>>STABLE / CURED</option>
                                    <option value="LAMA" <?= $cond=='LAMA'?'selected':'' ?>>LAMA (LEFT AGAINST MEDICAL ADVICE)</option>
                                    <option value="Referred" <?= $cond=='Referred'?'selected':'' ?>>REFERRED TO HIGHER CENTER</option>
                                    <option value="Absconded" <?= $cond=='Absconded'?'selected':'' ?>>ABSCONDED</option>
                                    <option value="Death" <?= $cond=='Death'?'selected':'' ?>>DEATH</option>
                                </select>
                                <div class="print-only print-mirror fw-bold" data-mirror-for="discharge_condition"></div>
                            </div>
                            <div class="col-md-3" id="secWrap_follow_up_date">
                                <label class="form-label">FOLLOW UP DATE</label>
                                <?php 
                                    $fu_date = $summary_data['follow_up_date'] ?? ''; 
                                    $display_date = $fu_date ? date('d-M-Y', strtotime($fu_date)) : '';
                                ?>
                                <input type="date" name="follow_up_date" id="follow_up_date" class="form-control print-hide" value="<?= htmlspecialchars($fu_date) ?>">
                                <div class="print-only fw-bold mt-1" id="printFollowUpDate"><?= $display_date ?></div>
                            </div>
                        </div>

                        <!-- CUSTOM TEMPLATE FIELDS -->
                        <div class="row g-4 mt-1 d-none" id="secWrap_custom_fields">
                            <div class="col-12" id="customFieldsContainer"></div>
                        </div>

                        <!-- DISCHARGE MEDICATIONS (MASTER SEARCH LIST) -->
                        <datalist id="medicineMasterList">
                            <?php foreach($active_medicines as $m): ?>
                                <option value="<?= htmlspecialchars($m['medicine_name'], ENT_QUOTES) ?>"></option>
                            <?php endforeach; ?>
                        </datalist>
                        <datalist id="unitMasterList">
                            <?php foreach($med_submasters['units'] as $u): ?>
                                <option value="<?= htmlspecialchars($u['unit_name'], ENT_QUOTES) ?>"></option>
                            <?php endforeach; ?>
                        </datalist>

                        <div class="mt-4 border rounded p-3 bg-light print-med-container" id="secWrap_medications">
                            <div class="d-flex justify-content-between align-items-center mb-2">
                                <h6 class="fw-bold text-dark small mb-0"><i class="bi bi-capsule text-primary me-2"></i>DISCHARGE MEDICATIONS (TO TAKE AT HOME)</h6>
                                <button type="button" class="btn btn-sm btn-outline-secondary py-0 px-2 print-hide" style="font-size:10px;" onclick="refreshDischargeMedicines(this)" title="Reload latest medicines, frequencies &amp; durations from Masters">
                                    <i class="bi bi-arrow-clockwise"></i> REFRESH MEDS
                                </button>
                            </div>
                            <div class="row g-2 mb-2 add-med-section print-hide">
                                <div class="col-md-4">
                                    <input type="text" id="med_name" list="medicineMasterList" autocomplete="off" class="form-control compact-input text-uppercase" placeholder="SEARCH MEDICINE FROM MASTER" oninput="autoFillDischargeMed()" onchange="autoFillDischargeMed()">
                                </div>
                                <div class="col-md-2">
                                    <input type="text" id="med_dose" list="unitMasterList" autocomplete="off" class="form-control compact-input text-uppercase" placeholder="DOSE / UNIT">
                                </div>
                                <div class="col-md-2">
                                    <select id="med_freq" class="form-select compact-input text-uppercase">
                                        <option value="">-- FREQUENCY --</option>
                                        <?php foreach($med_submasters['frequencies'] as $f): ?>
                                            <option value="<?= htmlspecialchars(strtoupper($f['frequency_name']), ENT_QUOTES) ?>"><?= htmlspecialchars(strtoupper($f['frequency_name'])) ?></option>
                                        <?php endforeach; ?>
                                    </select>
                                </div>
                                <div class="col-md-2">
                                    <select id="med_duration" class="form-select compact-input text-uppercase">
                                        <option value="">-- DURATION --</option>
                                        <?php foreach($med_submasters['durations'] as $d): ?>
                                            <option value="<?= htmlspecialchars(strtoupper($d['duration_name']), ENT_QUOTES) ?>"><?= htmlspecialchars(strtoupper($d['duration_name'])) ?></option>
                                        <?php endforeach; ?>
                                    </select>
                                </div>
                                <div class="col-md-2">
                                    <button type="button" class="btn btn-primary compact-input w-100 fw-bold" onclick="addMedicine()">ADD MEDS</button>
                                </div>
                            </div>
                            <div class="table-responsive">
                                <table class="table table-bordered bg-white table-sm mb-0" style="font-size: 11px;" id="medTable">
                                    <thead class="table-light"><tr><th>MEDICINE / SUPPLEMENT</th><th>DOSE / ROUTE</th><th>FREQUENCY</th><th>DURATION / NOTES</th><th class="text-center print-hide">ACTION</th></tr></thead>
                                    <tbody></tbody>
                                </table>
                            </div>
                        </div>
                        
                        <!-- BILLING SUMMARY SECTION -->
                        <div class="mt-4 border rounded p-3 bg-light print-bill-container" id="secWrap_billing_summary">
                            <h6 class="fw-bold text-dark small mb-2"><i class="bi bi-receipt text-primary me-2"></i>BILLING SUMMARY</h6>
                            <div class="row g-2">
                                <div class="col text-center">
                                    <div class="fw-bold text-muted" style="font-size: 10px;">GROSS CHARGES</div>
                                    <div class="fs-6 fw-bold text-dark mt-1">₹<?= number_format($total_charges, 2) ?></div>
                                </div>
                                <?php if (!empty($discount_amount) && $discount_amount > 0): ?>
                                <div class="col text-center border-start">
                                    <div class="fw-bold text-muted" style="font-size: 10px;">DISCOUNT</div>
                                    <div class="fs-6 fw-bold text-warning mt-1">-₹<?= number_format($discount_amount, 2) ?></div>
                                </div>
                                <?php endif; ?>
                                <?php if (!empty($tpa_preauth) && $tpa_preauth > 0): ?>
                                <div class="col text-center border-start">
                                    <div class="fw-bold text-muted" style="font-size: 10px;">TPA PRE-AUTH</div>
                                    <div class="fs-6 fw-bold text-info mt-1">-₹<?= number_format($tpa_preauth, 2) ?></div>
                                </div>
                                <?php endif; ?>
                                <div class="col text-center border-start border-end">
                                    <div class="fw-bold text-muted" style="font-size: 10px;">NET PAID (ADV + PAYMENTS)</div>
                                    <div class="fs-6 fw-bold text-success mt-1">₹<?= number_format($advance_paid, 2) ?></div>
                                </div>
                                <div class="col text-center">
                                    <?php if (!empty($refundable_amount) && $refundable_amount > 0): ?>
                                        <div class="fw-bold text-muted" style="font-size: 10px;">REFUNDABLE</div>
                                        <div class="fs-6 fw-bold text-success mt-1">₹<?= number_format($refundable_amount, 2) ?></div>
                                    <?php else: ?>
                                        <div class="fw-bold text-muted" style="font-size: 10px;">BALANCE DUE</div>
                                        <div class="fs-6 fw-bold <?= $balance_due > 0 ? 'text-danger' : 'text-success' ?> mt-1">₹<?= number_format($balance_due, 2) ?></div>
                                    <?php endif; ?>
                                </div>
                            </div>
                            <?php if (!empty($charge_head_totals)): ?>
                            <div class="mt-2 pt-2 border-top d-flex flex-wrap gap-2">
                                <span class="text-muted fw-bold align-self-center" style="font-size:10px;">CHARGES BREAKDOWN:</span>
                                <?php foreach ($charge_head_totals as $ht): ?>
                                    <span class="badge bg-white text-dark border" style="font-size:10px;">
                                        <?= htmlspecialchars($ht['label']) ?>: ₹<?= number_format((float)$ht['total_amount'], 2) ?>
                                    </span>
                                <?php endforeach; ?>
                            </div>
                            <?php endif; ?>
                        </div>
                        
                        <!-- TEMPLATE FOOTER / EMERGENCY NOTE -->
                        <div id="printFooterNote" class="mt-3 p-2 rounded border bg-warning-subtle text-dark small print-footer-note d-none"></div>

                        <!-- PRINT SIGNATURE AREA (ONLY IN PRINT) -->
                        <div class="print-only print-signatures" id="secWrap_signatures">
                            <div>
                                <hr>
                                <span>DOCTOR'S SIGNATURE</span>
                            </div>
                            <div>
                                <hr>
                                <span>PATIENT / RELATIVE SIGNATURE</span>
                            </div>
                        </div>

                        <div class="text-end mt-4 border-top pt-3 print-hide">
                            <button type="submit" class="btn btn-success fw-bold px-4 py-2"><i class="bi bi-check-circle me-2"></i> SAVE DISCHARGE SUMMARY</button>
                        </div>
                    </form>
                </div>
            </div>
        <?php endif; ?>
    </div>
</div>

<script src="https://cdn.jsdelivr.net/npm/sweetalert2@11"></script>
<script>
<?php if (isset($_SESSION['swal_success'])): ?>
    Swal.fire({icon: 'success', title: 'Saved!', text: '<?= $_SESSION['swal_success'] ?>', timer: 2000, showConfirmButton: false});
    <?php unset($_SESSION['swal_success']); ?>
<?php endif; ?>

<?php if ($err): ?>
    Swal.fire({icon: 'error', title: 'Error', text: '<?= $err ?>'});
<?php endif; ?>

<?php if ($auto_print): ?>
    window.onload = function() { syncAllPrintMirrors(); window.print(); };
<?php endif; ?>

// Medication Logic + Master Auto-Fill + Dropdown Submasters
let ACTIVE_MEDICINES_MASTER = <?= json_encode($active_medicines, JSON_UNESCAPED_UNICODE) ?>;
let FREQUENCY_MASTER_LIST   = <?= json_encode(array_values(array_map(fn($f) => strtoupper((string)$f['frequency_name']), $med_submasters['frequencies'])), JSON_UNESCAPED_UNICODE) ?>;
let DURATION_MASTER_LIST    = <?= json_encode(array_values(array_map(fn($d) => strtoupper((string)$d['duration_name']), $med_submasters['durations'])), JSON_UNESCAPED_UNICODE) ?>;
let UNIT_MASTER_LIST        = <?= json_encode(array_values(array_map(fn($u) => strtoupper((string)$u['unit_name']), $med_submasters['units'])), JSON_UNESCAPED_UNICODE) ?>;
let medicineList = <?= json_encode($rx_items) ?>;

function setSelectOrAddOption(selectEl, value) {
    if (!selectEl) return;
    const val = String(value || '').trim().toUpperCase();
    if (!val) {
        selectEl.value = '';
        return;
    }
    const exists = Array.from(selectEl.options).some(o => o.value.toUpperCase() === val);
    if (!exists) {
        const opt = document.createElement('option');
        opt.value = val;
        opt.textContent = val;
        selectEl.appendChild(opt);
    }
    selectEl.value = val;
}

function buildMasterSelectOptions(masterArr, currentVal, emptyLabel) {
    const val = String(currentVal || '').trim().toUpperCase();
    const list = Array.isArray(masterArr) ? [...masterArr] : [];
    if (val && !list.some(v => v.toUpperCase() === val)) {
        list.unshift(val);
    }
    let html = `<option value="">${emptyLabel}</option>`;
    list.forEach(item => {
        const upper = String(item || '').trim().toUpperCase();
        if (!upper) return;
        html += `<option value="${escHtml(upper)}" ${upper === val ? 'selected' : ''}>${escHtml(upper)}</option>`;
    });
    return html;
}

function rebuildAddMedDropdowns() {
    const freqSel = document.getElementById('med_freq');
    const durSel  = document.getElementById('med_duration');
    if (freqSel) {
        const prev = freqSel.value;
        freqSel.innerHTML = buildMasterSelectOptions(FREQUENCY_MASTER_LIST, prev, '-- FREQUENCY --');
    }
    if (durSel) {
        const prev = durSel.value;
        durSel.innerHTML = buildMasterSelectOptions(DURATION_MASTER_LIST, prev, '-- DURATION --');
    }
    const uDl = document.getElementById('unitMasterList');
    if (uDl) {
        uDl.innerHTML = UNIT_MASTER_LIST.map(u => `<option value="${escHtml(u)}"></option>`).join('');
    }
}

function autoFillDischargeMed() {
    const val = (document.getElementById('med_name')?.value || '').trim().toUpperCase();
    if (!val) return;
    const match = ACTIVE_MEDICINES_MASTER.find(m => String(m.medicine_name || '').trim().toUpperCase() === val);
    if (!match) return;
    const doseEl = document.getElementById('med_dose');
    const freqEl = document.getElementById('med_freq');
    const durEl  = document.getElementById('med_duration');
    if (doseEl && match.dose_display) doseEl.value = match.dose_display;
    if (freqEl && (match.frequency_name || match.frequency_code)) {
        setSelectOrAddOption(freqEl, match.frequency_name || match.frequency_code);
    }
    if (durEl && match.duration_name) {
        setSelectOrAddOption(durEl, match.duration_name);
    }
}

function refreshDischargeMedicines(btn) {
    if (btn) btn.disabled = true;
    fetch('?ajax=get_medicines')
        .then(r => r.json())
        .then(res => {
            if (res.ok && Array.isArray(res.medicines)) {
                ACTIVE_MEDICINES_MASTER = res.medicines;
                if (Array.isArray(res.frequencies)) FREQUENCY_MASTER_LIST = res.frequencies.map(f => String(f.frequency_name || '').trim().toUpperCase()).filter(Boolean);
                if (Array.isArray(res.durations)) DURATION_MASTER_LIST = res.durations.map(d => String(d.duration_name || '').trim().toUpperCase()).filter(Boolean);
                if (Array.isArray(res.units)) UNIT_MASTER_LIST = res.units.map(u => String(u.unit_name || '').trim().toUpperCase()).filter(Boolean);

                const dl = document.getElementById('medicineMasterList');
                if (dl) {
                    dl.innerHTML = ACTIVE_MEDICINES_MASTER.map(m => `<option value="${escHtml(m.medicine_name)}"></option>`).join('');
                }
                rebuildAddMedDropdowns();
                renderMedicineTable();
                Swal.fire({ icon: 'success', title: 'Masters Refreshed', text: ACTIVE_MEDICINES_MASTER.length + ' medicines, ' + FREQUENCY_MASTER_LIST.length + ' frequencies loaded.', timer: 1300, showConfirmButton: false });
            }
        })
        .catch(() => {})
        .finally(() => { if (btn) btn.disabled = false; });
}

function syncAllPrintMirrors() {
    // 1. Sync standard form textareas & select boxes
    document.querySelectorAll('.mirror-src').forEach(src => {
        const mirror = document.querySelector(`[data-mirror-for="${src.id}"]`);
        if (!mirror) return;
        let text = '';
        if (src.tagName === 'SELECT') {
            text = src.selectedOptions[0]?.textContent?.trim() || src.value || '';
        } else {
            text = src.value || '';
        }
        mirror.textContent = text;
    });

    // 2. Sync custom fields & custom tables
    document.querySelectorAll('#customFieldsContainer .cf-value').forEach(el => {
        const mirror = el.parentElement?.querySelector('.cf-print-mirror');
        if (!mirror) return;
        if (el.multiple) {
            mirror.textContent = Array.from(el.selectedOptions).map(o => o.value).filter(Boolean).join(', ');
        } else if (el.tagName === 'SELECT') {
            mirror.textContent = el.value ? (el.selectedOptions[0]?.textContent?.trim() || el.value) : '';
        } else {
            mirror.textContent = el.value || '';
        }
    });

    document.querySelectorAll('#customFieldsContainer .cf-table-cell').forEach(inp => {
        const mirror = inp.parentElement?.querySelector('.cf-cell-mirror');
        if (mirror) mirror.textContent = inp.value || '';
    });
}

const PDF_SAVE_TITLE = <?= json_encode($selected ? $pdfSaveTitle : '') ?>;
if (PDF_SAVE_TITLE) {
    document.title = PDF_SAVE_TITLE;
}

function updatePrintTimestamp() {
    const now = new Date();
    const months = ['Jan','Feb','Mar','Apr','May','Jun','Jul','Aug','Sep','Oct','Nov','Dec'];
    let h = now.getHours();
    const ampm = h >= 12 ? 'PM' : 'AM';
    h = h % 12 || 12;
    const formatted = String(now.getDate()).padStart(2, '0') + '-' + months[now.getMonth()] + '-' + now.getFullYear()
        + ' ' + String(h).padStart(2, '0') + ':' + String(now.getMinutes()).padStart(2, '0') + ' ' + ampm;
    document.querySelectorAll('.print-datetime-now').forEach(el => { el.textContent = formatted; });
    if (PDF_SAVE_TITLE) document.title = PDF_SAVE_TITLE;
}

function triggerPrintSummary() {
    updatePrintTimestamp();
    syncAllPrintMirrors();
    window.print();
}

window.addEventListener('beforeprint', function () {
    updatePrintTimestamp();
    syncAllPrintMirrors();
});

function addMedicine() {
    let name = document.getElementById('med_name').value.trim().toUpperCase();
    let dose = document.getElementById('med_dose').value.trim().toUpperCase();
    let freq = document.getElementById('med_freq').value.trim().toUpperCase();
    let duration = document.getElementById('med_duration')?.value.trim().toUpperCase() || '';

    if(!name) { alert('Please enter medicine name'); return; }

    medicineList.push({name: name, dose: dose, freq: freq, duration: duration});
    renderMedicineTable();
    
    document.getElementById('med_name').value = '';
    document.getElementById('med_dose').value = '';
    document.getElementById('med_freq').value = '';
    if (document.getElementById('med_duration')) document.getElementById('med_duration').value = '';
    document.getElementById('med_name').focus();
}

function removeMedicine(index) {
    medicineList.splice(index, 1);
    renderMedicineTable();
}

function updateDischargeMedField(index, field, value) {
    if (!medicineList[index]) return;
    medicineList[index][field] = String(value || '').trim().toUpperCase();
    const jsonField = document.getElementById('prescription_items_json');
    if (jsonField) jsonField.value = JSON.stringify(medicineList);
    const row = document.querySelector(`#medTable tbody tr[data-med-idx="${index}"]`);
    if (row) {
        const mirror = row.querySelector(`[data-med-mirror="${field}"]`);
        if (mirror) mirror.textContent = medicineList[index][field];
    }
}

function renderMedicineTable() {
    let tbody = document.querySelector('#medTable tbody');
    let jsonField = document.getElementById('prescription_items_json');
    if (jsonField) { jsonField.value = JSON.stringify(medicineList); }

    if (!tbody) return;

    if(medicineList.length === 0) {
        tbody.innerHTML = '<tr><td colspan="5" class="text-center text-muted py-2 fw-bold" style="font-size: 9pt;">NO MEDICINES ADDED.</td></tr>';
        return;
    }

    let html = '';
    medicineList.forEach((med, index) => {
        const doseVal = String(med.dose || '').trim().toUpperCase();
        const freqVal = String(med.freq || '').trim().toUpperCase();
        const durVal  = String(med.duration || '').trim().toUpperCase();
        html += `<tr data-med-idx="${index}">
            <td class="fw-bold align-middle">${escHtml(med.name || '')}</td>
            <td class="align-middle">
                <input type="text" list="unitMasterList" class="form-control form-control-sm compact-input text-uppercase print-hide" value="${escHtml(doseVal)}" oninput="updateDischargeMedField(${index}, 'dose', this.value)" onchange="updateDischargeMedField(${index}, 'dose', this.value)">
                <span class="print-only" data-med-mirror="dose">${escHtml(doseVal)}</span>
            </td>
            <td class="align-middle">
                <select class="form-select form-select-sm compact-input text-uppercase print-hide" onchange="updateDischargeMedField(${index}, 'freq', this.value)">
                    ${buildMasterSelectOptions(FREQUENCY_MASTER_LIST, freqVal, '-- SELECT --')}
                </select>
                <span class="print-only" data-med-mirror="freq">${escHtml(freqVal)}</span>
            </td>
            <td class="align-middle">
                <select class="form-select form-select-sm compact-input text-uppercase print-hide" onchange="updateDischargeMedField(${index}, 'duration', this.value)">
                    ${buildMasterSelectOptions(DURATION_MASTER_LIST, durVal, '-- SELECT --')}
                </select>
                <span class="print-only" data-med-mirror="duration">${escHtml(durVal)}</span>
            </td>
            <td class="text-center print-hide"><button type="button" class="btn btn-sm btn-outline-danger py-0 px-2" onclick="removeMedicine(${index})"><i class="bi bi-trash"></i></button></td>
        </tr>`;
    });
    tbody.innerHTML = html;
}

// Auto-resize textareas for print layout
function autoResizeTextarea(textarea) {
    textarea.style.height = 'auto';
    textarea.style.height = textarea.scrollHeight + 'px';
}

document.addEventListener('DOMContentLoaded', function() {
    renderMedicineTable();

    // Auto-resize all textareas
    document.querySelectorAll('.auto-resize').forEach(textarea => {
        autoResizeTextarea(textarea);
        textarea.addEventListener('input', function() { autoResizeTextarea(this); });
    });

    // Sync mirrors when user edits standard fields
    document.querySelectorAll('.mirror-src').forEach(src => {
        src.addEventListener('input', syncAllPrintMirrors);
        src.addEventListener('change', syncAllPrintMirrors);
    });
    syncAllPrintMirrors();
    document.getElementById('follow_up_date')?.addEventListener('change', function() {
        syncPrintFollowUp(this.value);
    });

    // Initialize selected or auto-matched discharge template
    if (ACTIVE_TEMPLATE_DATA && ACTIVE_TEMPLATE_DATA.template_id) {
        applyTemplatePayload(ACTIVE_TEMPLATE_DATA, {
            fillEmptyOnly: !HAS_SAVED_SUMMARY,
            layoutOnly: HAS_SAVED_SUMMARY,
            savedCustomFields: SAVED_CUSTOM_FIELDS
        });
    } else if (Object.keys(SAVED_CUSTOM_FIELDS || {}).length > 0) {
        // Fallback if summary has saved custom fields even if template was deactivated/removed
        const fallbackSchema = Object.keys(SAVED_CUSTOM_FIELDS).map(k => ({
            field_id: k,
            label: k.replace(/^cf_/, '').replace(/_/g, ' ').toUpperCase(),
            type: 'textarea',
            grid_width: 6
        }));
        renderCustomFields(fallbackSchema, SAVED_CUSTOM_FIELDS);
    }

    // Table Search Filter
    document.getElementById('summarySearch')?.addEventListener('keyup', function() {
        let filter = this.value.toUpperCase();
        let rows = document.querySelectorAll('#summaryTable tbody tr');
        rows.forEach(row => {
            let text = row.innerText.toUpperCase();
            row.style.display = text.indexOf(filter) > -1 ? '' : 'none';
        });
    });
});

const ACTIVE_TEMPLATE_DATA = <?= json_encode($active_template_data, JSON_UNESCAPED_UNICODE) ?>;
const SAVED_CUSTOM_FIELDS = <?= json_encode($saved_custom_fields, JSON_UNESCAPED_UNICODE) ?>;
const HAS_SAVED_SUMMARY = <?= $has_saved_summary ? 'true' : 'false' ?>;

function escHtml(val) {
    return String(val ?? '')
        .replace(/&/g, '&amp;')
        .replace(/</g, '&lt;')
        .replace(/>/g, '&gt;')
        .replace(/"/g, '&quot;');
}

function syncPrintFollowUp(dateStr) {
    const out = document.getElementById('printFollowUpDate');
    if (!out) return;
    if (!dateStr) { out.textContent = ''; return; }
    const d = new Date(dateStr + 'T00:00:00');
    if (isNaN(d.getTime())) { out.textContent = dateStr; return; }
    const months = ['Jan','Feb','Mar','Apr','May','Jun','Jul','Aug','Sep','Oct','Nov','Dec'];
    out.textContent = String(d.getDate()).padStart(2, '0') + '-' + months[d.getMonth()] + '-' + d.getFullYear();
}

function customFieldId(field, index) {
    return String(field.field_id || String(field.label || 'field_' + index).toLowerCase().replace(/[^a-z0-9]+/g, '_').replace(/^_+|_+$/g, '') || ('cf_field_' + index));
}

function addTableBlockRow(btn, colCount) {
    const tbody = btn.closest('.ds-table-block')?.querySelector('tbody');
    if (!tbody) return;
    const tr = document.createElement('tr');
    for (let c = 0; c < colCount; c++) {
        tr.innerHTML += `<td><input type="text" class="cf-table-cell print-hide" value=""><div class="print-only cf-cell-mirror"></div></td>`;
    }
    tr.innerHTML += `<td class="text-center print-hide" style="width:36px;"><button type="button" class="btn btn-sm btn-link text-danger p-0" onclick="this.closest('tr').remove(); syncCustomFields();"><i class="bi bi-x-lg"></i></button></td>`;
    tbody.appendChild(tr);
    tr.querySelectorAll('.cf-table-cell').forEach(inp => inp.addEventListener('input', () => { syncCustomFields(); syncAllPrintMirrors(); }));
    syncCustomFields();
    syncAllPrintMirrors();
}

function renderCustomFields(schema, values = {}) {
    const wrap = document.getElementById('secWrap_custom_fields');
    const container = document.getElementById('customFieldsContainer');
    if (!wrap || !container) return;

    const fields = Array.isArray(schema) ? schema : [];
    if (!fields.length) {
        container.innerHTML = '';
        wrap.classList.add('d-none');
        syncCustomFields();
        return;
    }

    wrap.classList.remove('d-none');
    container.innerHTML = '<div class="row g-3" id="customFieldsGrid"></div>';
    const grid = document.getElementById('customFieldsGrid');
    const valObj = (values && typeof values === 'object') ? values : {};

    fields.forEach((field, index) => {
        const type = field.type || 'text';
        const id = customFieldId(field, index);
        const label = String(field.label || id);

        if (type === 'heading') {
            const hCol = document.createElement('div');
            hCol.className = 'col-md-12';
            hCol.innerHTML = `<div class="ds-sub-heading">${escHtml(label)}</div>`;
            grid.appendChild(hCol);
            return;
        }

        if (type === 'table') {
            const cols = Array.isArray(field.columns) && field.columns.length ? field.columns : ['Parameter', 'Value'];
            const presetRows = Array.isArray(field.preset_rows) ? field.preset_rows : [];
            let savedRows = Array.isArray(valObj[id]) ? valObj[id] : null;
            if (!savedRows || !savedRows.length) {
                savedRows = presetRows.length
                    ? presetRows.map(r => [r, ...cols.slice(1).map(() => '')])
                    : [cols.map(() => '')];
            }
            const allowAdd = field.allow_add_rows !== false;

            const tCol = document.createElement('div');
            tCol.className = 'col-md-12 ds-table-block cf-table-wrapper';
            tCol.setAttribute('data-field-id', id);

            let rowsHtml = savedRows.map(rowArr => {
                const cells = cols.map((_, ci) => `<td><input type="text" class="cf-table-cell print-hide ${ci === 0 ? 'fw-semibold' : ''}" value="${escHtml(rowArr[ci] ?? '')}"><div class="print-only cf-cell-mirror ${ci === 0 ? 'fw-semibold' : ''}">${escHtml(rowArr[ci] ?? '')}</div></td>`).join('');
                const delBtn = allowAdd ? `<td class="text-center print-hide" style="width:36px;"><button type="button" class="btn btn-sm btn-link text-danger p-0" onclick="this.closest('tr').remove(); syncCustomFields();"><i class="bi bi-x-lg"></i></button></td>` : '';
                return `<tr>${cells}${delBtn}</tr>`;
            }).join('');

            tCol.innerHTML = `
                <div class="d-flex justify-content-between align-items-center mb-1">
                    <label class="form-label mb-0">${escHtml(label)}</label>
                    ${allowAdd ? `<button type="button" class="btn btn-sm btn-outline-primary py-0 px-2 print-hide" style="font-size:10px;" onclick="addTableBlockRow(this, ${cols.length})">+ ADD ROW</button>` : ''}
                </div>
                <div class="table-responsive">
                    <table class="table table-bordered table-sm ds-custom-table mb-0">
                        <thead><tr>${cols.map(c => `<th>${escHtml(c)}</th>`).join('')}${allowAdd ? '<th class="print-hide" style="width:36px;"></th>' : ''}</tr></thead>
                        <tbody>${rowsHtml}</tbody>
                    </table>
                </div>
            `;
            grid.appendChild(tCol);
            return;
        }

        if (type === 'alert') {
            const tone = ['danger', 'warning', 'info'].includes(field.tone) ? field.tone : 'danger';
            const alertText = valObj[id] !== undefined ? valObj[id] : (field.default_value || '');
            const aCol = document.createElement('div');
            aCol.className = 'col-md-12';
            aCol.innerHTML = `
                <div class="ds-alert-box ds-alert-${tone}">
                    <div class="fw-bold small mb-1">${escHtml(label)}</div>
                    <textarea class="form-control form-control-sm auto-resize cf-value print-hide border-0 bg-transparent p-0" data-field-id="${escHtml(id)}" data-field-label="${escHtml(label)}" data-required="0" rows="2">${escHtml(alertText)}</textarea>
                    <div class="print-only print-mirror cf-print-mirror">${escHtml(alertText)}</div>
                </div>
            `;
            grid.appendChild(aCol);
            return;
        }

        const width = [4, 6, 12].includes(Number(field.grid_width)) ? Number(field.grid_width) : 6;
        const colClass = width === 12 ? 'col-md-12' : (width === 4 ? 'col-md-4' : 'col-md-6');
        const value = valObj[id] !== undefined ? valObj[id] : (field.default_value || '');
        const options = Array.isArray(field.options) ? field.options : [];
        const placeholder = String(field.placeholder || '');
        const reqFlag = field.required ? '1' : '0';

        const col = document.createElement('div');
        col.className = colClass;
        let control = '';
        if (type === 'textarea') {
            const txt = Array.isArray(value) ? value.join(', ') : value;
            control = `<textarea class="form-control auto-resize cf-value print-hide" data-field-id="${escHtml(id)}" data-field-label="${escHtml(label)}" data-required="${reqFlag}" placeholder="${escHtml(placeholder)}" rows="2">${escHtml(txt)}</textarea><div class="print-only print-mirror cf-print-mirror">${escHtml(txt)}</div>`;
        } else if (type === 'date') {
            const dv = Array.isArray(value) ? '' : value;
            control = `<input type="date" class="form-control cf-value print-hide" data-field-id="${escHtml(id)}" data-field-label="${escHtml(label)}" data-required="${reqFlag}" value="${escHtml(dv)}"><div class="print-only print-mirror cf-print-mirror">${escHtml(dv)}</div>`;
        } else if (type === 'select') {
            control = `<select class="form-select cf-value print-hide" data-field-id="${escHtml(id)}" data-field-label="${escHtml(label)}" data-required="${reqFlag}"><option value="">-- SELECT --</option>${options.map(o => `<option value="${escHtml(o)}" ${String(value) === String(o) ? 'selected' : ''}>${escHtml(o)}</option>`).join('')}</select><div class="print-only print-mirror cf-print-mirror">${escHtml(String(value || ''))}</div>`;
        } else if (type === 'multiselect') {
            const vals = Array.isArray(value) ? value.map(String) : String(value || '').split(/[\r\n,]+/).map(v => v.trim()).filter(Boolean);
            control = `
                <select class="form-select cf-value print-hide" data-field-id="${escHtml(id)}" data-field-label="${escHtml(label)}" data-required="${reqFlag}" multiple size="3">${options.map(o => `<option value="${escHtml(o)}" ${vals.includes(String(o)) ? 'selected' : ''}>${escHtml(o)}</option>`).join('')}</select>
                <div class="print-only print-mirror cf-print-mirror">${escHtml(vals.join(', '))}</div>
            `;
        } else {
            const tv = Array.isArray(value) ? value.join(', ') : value;
            control = `<input type="text" class="form-control cf-value print-hide" data-field-id="${escHtml(id)}" data-field-label="${escHtml(label)}" data-required="${reqFlag}" placeholder="${escHtml(placeholder)}" value="${escHtml(tv)}"><div class="print-only print-mirror cf-print-mirror">${escHtml(tv)}</div>`;
        }

        col.innerHTML = `<label class="form-label">${escHtml(label)}${field.required ? ' *' : ''}</label>${control}`;
        grid.appendChild(col);
    });

    container.querySelectorAll('.cf-value').forEach(el => {
        if (el.classList.contains('auto-resize')) {
            autoResizeTextarea(el);
            el.addEventListener('input', () => { autoResizeTextarea(el); syncCustomFields(); syncAllPrintMirrors(); });
        } else {
            el.addEventListener('input', () => { syncCustomFields(); syncAllPrintMirrors(); });
            el.addEventListener('change', () => {
                syncCustomFields();
                syncAllPrintMirrors();
            });
        }
    });
    container.querySelectorAll('.cf-table-cell').forEach(inp => {
        inp.addEventListener('input', () => { syncCustomFields(); syncAllPrintMirrors(); });
    });
    syncCustomFields();
    syncAllPrintMirrors();
}

function collectCustomFieldValues() {
    const values = {};
    document.querySelectorAll('#customFieldsContainer .cf-value').forEach(el => {
        const id = el.dataset.fieldId;
        if (!id) return;
        if (el.multiple) values[id] = Array.from(el.selectedOptions).map(o => o.value).filter(Boolean);
        else values[id] = el.value.trim();
    });
    document.querySelectorAll('#customFieldsContainer .cf-table-wrapper').forEach(tblWrap => {
        const id = tblWrap.getAttribute('data-field-id');
        if (!id) return;
        const matrix = [];
        tblWrap.querySelectorAll('tbody tr').forEach(tr => {
            const rowVals = Array.from(tr.querySelectorAll('.cf-table-cell')).map(inp => inp.value.trim());
            matrix.push(rowVals);
        });
        values[id] = matrix;
    });
    return values;
}

function syncCustomFields() {
    const target = document.getElementById('custom_fields_values_json');
    if (target) target.value = JSON.stringify(collectCustomFieldValues());
}

const STANDARD_SECTION_REQUIRED_FIELDS = {
    final_diagnosis: 'final_diagnosis',
    course_in_hospital: 'course_in_hospital',
    discharge_condition: 'discharge_condition'
};

function applySectionVisibility(visMap) {
    const sections = ['final_diagnosis','clinical_findings','course_in_hospital','discharge_advice','discharge_condition','follow_up_date','medications','billing_summary','signatures'];
    sections.forEach(key => {
        const wrap = document.getElementById('secWrap_' + key);
        const show = !visMap || visMap[key] !== false;
        if (wrap) wrap.classList.toggle('d-none', !show);
        const reqId = STANDARD_SECTION_REQUIRED_FIELDS[key];
        if (reqId) {
            const ctrl = document.getElementById(reqId);
            if (ctrl) ctrl.required = show;
        }
    });
}

function renderSignatures(labels) {
    const wrap = document.getElementById('secWrap_signatures');
    if (!wrap) return;
    const list = (Array.isArray(labels) && labels.length) ? labels : ["DOCTOR'S SIGNATURE", "PATIENT / RELATIVE SIGNATURE"];
    wrap.innerHTML = list.map(lbl => `<div><hr><span>${escHtml(lbl)}</span></div>`).join('');
}

function applyTemplatePayload(t, opts = {}) {
    const hiddenTpl = document.getElementById('form_template_id');
    if (hiddenTpl) hiddenTpl.value = String(t.template_id || '');

    const titleEl = document.getElementById('printDocumentTitle');
    if (titleEl) titleEl.textContent = t.document_title || 'CLINICAL DISCHARGE SUMMARY';

    const subEl = document.getElementById('printHeaderSubtitle');
    if (subEl) subEl.textContent = (t.header_subtitle && t.header_subtitle.trim() !== '') ? t.header_subtitle.trim() : 'INPATIENT CARE & MEDICAL RECORD';

    renderSignatures(t.signature_labels || []);

    const footerEl = document.getElementById('printFooterNote');
    if (footerEl) {
        if (t.footer_note && t.footer_note.trim() !== '') {
            footerEl.innerHTML = '<strong>NOTE:</strong> ' + escHtml(t.footer_note.trim());
            footerEl.classList.remove('d-none');
        } else {
            footerEl.innerHTML = '';
            footerEl.classList.add('d-none');
        }
    }

    applySectionVisibility(t.visible_sections || {});

    const currentCf = opts.savedCustomFields
        ? opts.savedCustomFields
        : (opts.overwrite ? {} : collectCustomFieldValues());
    renderCustomFields(t.custom_fields_schema || [], currentCf);

    if (opts.layoutOnly) return;

    const applyField = (elId, newVal) => {
        const el = document.getElementById(elId);
        if (!el || !newVal) return;
        if (opts.overwrite || (opts.fillEmptyOnly && el.value.trim() === '')) {
            el.value = newVal;
            if (el.classList.contains('auto-resize')) autoResizeTextarea(el);
        }
    };

    applyField('final_diagnosis', t.default_final_diagnosis);
    applyField('clinical_findings', t.default_clinical_findings);
    applyField('course_in_hospital', t.default_course_in_hospital);
    applyField('discharge_advice', t.default_discharge_advice);

    const condEl = document.getElementById('discharge_condition');
    if (condEl && t.default_discharge_condition && (opts.overwrite || opts.fillEmptyOnly)) {
        condEl.value = t.default_discharge_condition;
    }

    const fuEl = document.getElementById('follow_up_date');
    if (fuEl && Number(t.default_follow_up_days) > 0 && (opts.overwrite || (opts.fillEmptyOnly && fuEl.value === ''))) {
        const d = new Date();
        d.setDate(d.getDate() + Number(t.default_follow_up_days));
        const iso = d.getFullYear() + '-' + String(d.getMonth() + 1).padStart(2, '0') + '-' + String(d.getDate()).padStart(2, '0');
        fuEl.value = iso;
        syncPrintFollowUp(iso);
    }

    const tMeds = Array.isArray(t.default_medications) ? t.default_medications : [];
    if (tMeds.length > 0 && (opts.overwrite || (opts.fillEmptyOnly && medicineList.length === 0))) {
        medicineList = tMeds.map(m => ({
            name: String(m.name || '').toUpperCase(),
            dose: String(m.dose || '').toUpperCase(),
            freq: String(m.freq || '').toUpperCase(),
            duration: String(m.duration || '').toUpperCase()
        }));
        renderMedicineTable();
    }
    syncAllPrintMirrors();
}

function onTemplateDropdownChange(explicitApply = false) {
    const sel = document.getElementById('discharge_template_id');
    const tid = sel ? sel.value : '';
    if (!tid) {
        document.getElementById('form_template_id').value = '';
        const titleEl = document.getElementById('printDocumentTitle');
        if (titleEl) titleEl.textContent = 'CLINICAL DISCHARGE SUMMARY';
        const subEl = document.getElementById('printHeaderSubtitle');
        if (subEl) subEl.textContent = 'INPATIENT CARE & MEDICAL RECORD';
        renderSignatures([]);
        const footerEl = document.getElementById('printFooterNote');
        if (footerEl) { footerEl.innerHTML = ''; footerEl.classList.add('d-none'); }
        applySectionVisibility(null);
        renderCustomFields([], {});
        return;
    }

    fetch('?ajax=get_discharge_template&template_id=' + encodeURIComponent(tid))
        .then(r => r.json())
        .then(res => {
            if (!res.ok || !res.template) {
                Swal.fire('Error', res.message || 'Unable to load discharge template.', 'error');
                return;
            }
            const t = res.template;
            const hasExistingText = ['final_diagnosis','clinical_findings','course_in_hospital','discharge_advice']
                .some(id => (document.getElementById(id)?.value.trim() || '') !== '') || medicineList.length > 0;

            if (!hasExistingText) {
                applyTemplatePayload(t, { overwrite: true });
                if (explicitApply) {
                    Swal.fire({ icon: 'success', title: 'Template Applied', timer: 1200, showConfirmButton: false });
                }
                return;
            }

            Swal.fire({
                title: 'Apply Discharge Template?',
                text: 'Do you want to overwrite existing notes and medications with template defaults, or apply layout & custom fields only?',
                icon: 'question',
                showCancelButton: true,
                showDenyButton: true,
                confirmButtonText: 'Overwrite with Defaults',
                denyButtonText: 'Layout & Custom Fields Only',
                cancelButtonText: 'Cancel'
            }).then(choice => {
                if (choice.isConfirmed) {
                    applyTemplatePayload(t, { overwrite: true });
                } else if (choice.isDenied) {
                    applyTemplatePayload(t, { layoutOnly: true });
                }
            });
        })
        .catch(() => Swal.fire('Error', 'Unable to load discharge template.', 'error'));
}

function prepareDischargeSave() {
    syncCustomFields();
    const missing = Array.from(document.querySelectorAll('#customFieldsContainer .cf-value[data-required="1"]')).find(el => {
        if (el.closest('.d-none')) return false;
        return el.multiple ? el.selectedOptions.length === 0 : el.value.trim() === '';
    });
    if (missing) {
        Swal.fire({ icon: 'warning', title: 'Required Field', text: (missing.dataset.fieldLabel || 'Field') + ' is required.' });
        missing.focus();
        return false;
    }
    return true;
}
</script>

<?php require_once __DIR__ . '/layout_footer.php'; ?>
