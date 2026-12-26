<?php
// admin/discharge_template_master.php
$page_title = "Discharge Summary Templates";
require_once __DIR__ . '/../config/tenant_db.php';
require_once __DIR__ . '/../config/alerts.php';
require_once __DIR__ . '/../config/discharge_template_helper.php';

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

$org_id    = (int)($_SESSION['org_id'] ?? 1);
$center_id = (int)($_SESSION['center_id'] ?? 1);
$user_id   = (int)($_SESSION['user_id'] ?? 0);

// Permission check
$sessionMenus = $_SESSION['menu_access'] ?? [];
if (is_string($sessionMenus)) {
    $sessionMenus = json_decode($sessionMenus, true) ?: [];
}
$isFullAdmin = !empty($_SESSION['is_admin']) && (int)$_SESSION['is_admin'] === 1;
$canManage = $isFullAdmin
    || in_array('ipd_discharge_templates', $sessionMenus, true)
    || in_array('ipd_discharge', $sessionMenus, true);
if (!isset($_SESSION['user_id']) || !$canManage) {
    http_response_code(403);
    exit('Access denied.');
}

try {
    his_ensure_discharge_template_schema($tenant_pdo);
} catch (Throwable $e) {
    $_SESSION['swal_error'] = 'Template schema error: ' . $e->getMessage();
}

$standardSections = his_discharge_standard_sections();

/* ==========================================================
   AJAX: REFRESH MEDICINES MASTER
   ========================================================== */
if (isset($_GET['ajax']) && $_GET['ajax'] === 'get_medicines') {
    header('Content-Type: application/json; charset=utf-8');
    $submasters = his_fetch_med_submasters($tenant_pdo, $org_id, $center_id);
    echo json_encode([
        'ok' => true,
        'medicines' => his_fetch_active_medicines($tenant_pdo, $org_id, $center_id),
        'frequencies' => $submasters['frequencies'],
        'durations' => $submasters['durations'],
        'units' => $submasters['units'],
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

/* ==========================================================
   AJAX: FETCH SINGLE TEMPLATE FOR EDIT / DUPLICATE
   ========================================================== */
if (isset($_GET['ajax']) && $_GET['ajax'] === 'get_template') {
    header('Content-Type: application/json; charset=utf-8');
    $tid = (int)($_GET['template_id'] ?? 0);
    try {
        $st = $tenant_pdo->prepare("
            SELECT *
            FROM discharge_template_master
            WHERE template_id = ? AND org_id = ? AND (center_id = ? OR center_id = 0 OR center_id IS NULL)
            LIMIT 1
        ");
        $st->execute([$tid, $org_id, $center_id]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            echo json_encode(['ok' => false, 'message' => 'Template not found.']);
            exit;
        }
        echo json_encode(['ok' => true, 'template' => his_decode_discharge_template($row)], JSON_UNESCAPED_UNICODE);
    } catch (Throwable $e) {
        echo json_encode(['ok' => false, 'message' => $e->getMessage()]);
    }
    exit;
}

/* ==========================================================
   POST ACTIONS: SAVE / TOGGLE / DELETE
   ========================================================== */
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action'])) {
    $action = (string)$_POST['action'];

    try {
        if ($action === 'save') {
            $template_id     = (int)($_POST['template_id'] ?? 0);
            $template_name   = strtoupper(trim((string)($_POST['template_name'] ?? '')));
            $department_id   = !empty($_POST['department_id']) ? (int)$_POST['department_id'] : null;
            $doctor_id       = !empty($_POST['doctor_id']) ? (int)$_POST['doctor_id'] : null;
            $document_title  = strtoupper(trim((string)($_POST['document_title'] ?? ''))) ?: 'CLINICAL DISCHARGE SUMMARY';
            $header_subtitle = trim((string)($_POST['header_subtitle'] ?? ''));
            $layout_style    = in_array((string)($_POST['layout_style'] ?? 'clinical_grid'), ['clinical_grid', 'card_grid'], true)
                ? (string)$_POST['layout_style']
                : 'clinical_grid';
            $default_diag    = trim((string)($_POST['default_final_diagnosis'] ?? ''));
            $default_find    = trim((string)($_POST['default_clinical_findings'] ?? ''));
            $default_course  = trim((string)($_POST['default_course_in_hospital'] ?? ''));
            $default_cond    = trim((string)($_POST['default_discharge_condition'] ?? 'Stable/Cured')) ?: 'Stable/Cured';
            $default_advice  = trim((string)($_POST['default_discharge_advice'] ?? ''));
            $follow_up_days  = max(0, (int)($_POST['default_follow_up_days'] ?? 0));
            $footer_note     = trim((string)($_POST['footer_note'] ?? ''));
            $status          = isset($_POST['status']) ? 1 : 0;

            if ($template_name === '') {
                throw new RuntimeException('Template Name is required.');
            }

            // Visible standard sections map
            $postedSections = $_POST['visible_sections'] ?? [];
            $visibleMap = [];
            foreach (array_keys($standardSections) as $secKey) {
                $visibleMap[$secKey] = in_array($secKey, (array)$postedSections, true);
            }
            $visibleJson = json_encode($visibleMap, JSON_UNESCAPED_UNICODE);

            // Signature labels
            $rawSig = trim((string)($_POST['signature_labels_text'] ?? ''));
            $sigArray = array_values(array_filter(array_map('trim', explode(',', $rawSig)), fn($v) => $v !== ''));
            if (empty($sigArray)) {
                $sigArray = ["DOCTOR'S SIGNATURE", "PATIENT / RELATIVE SIGNATURE"];
            }
            $sigJson = json_encode($sigArray, JSON_UNESCAPED_UNICODE);

            // Validate & normalize modular blocks / custom fields schema
            $rawSchema = trim((string)($_POST['custom_fields_schema'] ?? '[]'));
            $decodedSchema = json_decode($rawSchema, true);
            if (!is_array($decodedSchema)) {
                $decodedSchema = [];
            }
            $allowedTypes = ['heading', 'text', 'textarea', 'date', 'select', 'multiselect', 'table', 'alert'];
            $cleanSchema = [];
            $usedIds = [];
            foreach ($decodedSchema as $idx => $cf) {
                if (!is_array($cf)) {
                    continue;
                }
                $label = trim((string)($cf['label'] ?? ''));
                if ($label === '') {
                    continue;
                }
                $fid = trim((string)($cf['field_id'] ?? ''));
                if ($fid === '') {
                    $fid = 'cf_' . strtolower(trim(preg_replace('/[^a-zA-Z0-9]+/', '_', $label), '_'));
                }
                if ($fid === 'cf_' || $fid === '') {
                    $fid = 'cf_field_' . ($idx + 1);
                }
                $baseFid = $fid;
                $suffix = 2;
                while (in_array($fid, $usedIds, true)) {
                    $fid = $baseFid . '_' . $suffix++;
                }
                $usedIds[] = $fid;

                $ftype = in_array((string)($cf['type'] ?? 'text'), $allowedTypes, true)
                    ? (string)$cf['type']
                    : 'text';

                $fopts = is_array($cf['options'] ?? null)
                    ? array_values(array_filter(array_map(fn($o) => trim((string)$o), $cf['options']), fn($o) => $o !== ''))
                    : [];

                $cols = is_array($cf['columns'] ?? null)
                    ? array_values(array_filter(array_map(fn($c) => trim((string)$c), $cf['columns']), fn($c) => $c !== ''))
                    : [];

                $presetRows = is_array($cf['preset_rows'] ?? null)
                    ? array_values(array_filter(array_map(fn($r) => trim((string)$r), $cf['preset_rows']), fn($r) => $r !== ''))
                    : [];

                $isFullBlock = in_array($ftype, ['heading', 'table', 'alert'], true);
                $width = $isFullBlock ? 12 : (in_array((int)($cf['grid_width'] ?? 6), [4, 6, 12], true) ? (int)$cf['grid_width'] : 6);
                $tone = in_array((string)($cf['tone'] ?? 'danger'), ['danger', 'warning', 'info'], true)
                    ? (string)$cf['tone']
                    : 'danger';

                $cleanSchema[] = [
                    'field_id'       => $fid,
                    'label'          => ($ftype === 'heading' || $ftype === 'alert') ? strtoupper($label) : $label,
                    'type'           => $ftype,
                    'options'        => $fopts,
                    'columns'        => $cols,
                    'preset_rows'    => $presetRows,
                    'allow_add_rows' => !empty($cf['allow_add_rows']),
                    'tone'           => $tone,
                    'placeholder'    => trim((string)($cf['placeholder'] ?? '')),
                    'default_value'  => $ftype === 'heading' ? '' : trim((string)($cf['default_value'] ?? '')),
                    'required'       => $isFullBlock ? false : !empty($cf['required']),
                    'grid_width'     => $width,
                ];
            }
            $schemaJson = json_encode($cleanSchema, JSON_UNESCAPED_UNICODE);

            // Validate & normalize default medications (4 columns)
            $rawMeds = trim((string)($_POST['default_medications_json'] ?? '[]'));
            $decodedMeds = json_decode($rawMeds, true);
            $cleanMeds = [];
            if (is_array($decodedMeds)) {
                foreach ($decodedMeds as $m) {
                    if (!is_array($m)) continue;
                    $mName = strtoupper(trim((string)($m['name'] ?? '')));
                    if ($mName === '') continue;
                    $cleanMeds[] = [
                        'name'     => $mName,
                        'dose'     => strtoupper(trim((string)($m['dose'] ?? ''))),
                        'freq'     => strtoupper(trim((string)($m['freq'] ?? ''))),
                        'duration' => strtoupper(trim((string)($m['duration'] ?? ''))),
                    ];
                }
            }
            $medsJson = json_encode($cleanMeds, JSON_UNESCAPED_UNICODE);

            if ($template_id > 0) {
                $stmt = $tenant_pdo->prepare("
                    UPDATE discharge_template_master
                    SET template_name = ?,
                        department_id = ?,
                        doctor_id = ?,
                        document_title = ?,
                        header_subtitle = ?,
                        layout_style = ?,
                        default_final_diagnosis = ?,
                        default_clinical_findings = ?,
                        default_course_in_hospital = ?,
                        default_discharge_condition = ?,
                        default_discharge_advice = ?,
                        default_follow_up_days = ?,
                        visible_sections_json = ?,
                        custom_fields_schema = ?,
                        default_medications_json = ?,
                        signature_labels_json = ?,
                        footer_note = ?,
                        status = ?
                    WHERE template_id = ? AND org_id = ? AND (center_id = ? OR center_id = 0 OR center_id IS NULL)
                ");
                $stmt->execute([
                    $template_name, $department_id, $doctor_id, $document_title, $header_subtitle, $layout_style,
                    $default_diag, $default_find, $default_course, $default_cond,
                    $default_advice, $follow_up_days, $visibleJson, $schemaJson,
                    $medsJson, $sigJson, $footer_note, $status,
                    $template_id, $org_id, $center_id
                ]);
                $_SESSION['swal_success'] = "Discharge summary template updated successfully.";
            } else {
                $stmt = $tenant_pdo->prepare("
                    INSERT INTO discharge_template_master
                    (org_id, center_id, template_name, department_id, doctor_id, document_title, header_subtitle, layout_style,
                     default_final_diagnosis, default_clinical_findings, default_course_in_hospital,
                     default_discharge_condition, default_discharge_advice, default_follow_up_days,
                     visible_sections_json, custom_fields_schema, default_medications_json,
                     signature_labels_json, footer_note, status, created_by)
                    VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
                ");
                $stmt->execute([
                    $org_id, $center_id, $template_name, $department_id, $doctor_id, $document_title, $header_subtitle, $layout_style,
                    $default_diag, $default_find, $default_course,
                    $default_cond, $default_advice, $follow_up_days,
                    $visibleJson, $schemaJson, $medsJson,
                    $sigJson, $footer_note, $status, $user_id ?: null
                ]);
                $_SESSION['swal_success'] = "Discharge summary template created successfully.";
            }

            header("Location: discharge_template_master.php");
            exit;
        } elseif ($action === 'toggle') {
            $tid = (int)($_POST['template_id'] ?? 0);
            $newStatus = ((int)($_POST['status'] ?? 0) === 1) ? 1 : 0;
            $tenant_pdo->prepare("
                UPDATE discharge_template_master
                SET status = ?
                WHERE template_id = ? AND org_id = ? AND (center_id = ? OR center_id = 0 OR center_id IS NULL)
            ")->execute([$newStatus, $tid, $org_id, $center_id]);
            $_SESSION['swal_success'] = "Template status updated.";
            header("Location: discharge_template_master.php");
            exit;
        } elseif ($action === 'delete') {
            $tid = (int)($_POST['template_id'] ?? 0);
            $tenant_pdo->prepare("
                DELETE FROM discharge_template_master
                WHERE template_id = ? AND org_id = ? AND (center_id = ? OR center_id = 0 OR center_id IS NULL)
            ")->execute([$tid, $org_id, $center_id]);
            $_SESSION['swal_success'] = "Discharge summary template deleted.";
            header("Location: discharge_template_master.php");
            exit;
        }
    } catch (Throwable $e) {
        $_SESSION['swal_error'] = $e->getMessage();
    }
}

/* ==========================================================
   LOAD MASTERS & TEMPLATE DIRECTORY
   ========================================================== */
$departments = [];
$doctors = [];
$medicines = [];
$templates = [];

try {
    $st = $tenant_pdo->prepare("SELECT id, dept_name FROM master_departments WHERE org_id = ? AND center_id = ? AND status = 1 ORDER BY dept_name");
    $st->execute([$org_id, $center_id]);
    $departments = $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
} catch (Throwable $e) {}

try {
    $st = $tenant_pdo->prepare("SELECT id, full_name, department_id FROM master_doctors WHERE org_id = ? AND center_id = ? AND status = 1 ORDER BY full_name");
    $st->execute([$org_id, $center_id]);
    $doctors = $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
} catch (Throwable $e) {}

$medicines = his_fetch_active_medicines($tenant_pdo, $org_id, $center_id);
$med_submasters = his_fetch_med_submasters($tenant_pdo, $org_id, $center_id);

try {
    $st = $tenant_pdo->prepare("
        SELECT dtm.*, d.dept_name, doc.full_name AS doctor_name
        FROM discharge_template_master dtm
        LEFT JOIN master_departments d ON d.id = dtm.department_id
        LEFT JOIN master_doctors doc ON doc.id = dtm.doctor_id
        WHERE dtm.org_id = ? AND (dtm.center_id = ? OR dtm.center_id = 0 OR dtm.center_id IS NULL)
        ORDER BY dtm.template_id DESC
    ");
    $st->execute([$org_id, $center_id]);
    $templates = $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
} catch (Throwable $e) {}

require_once __DIR__ . '/layout_header.php';
?>

<style>
.dt-card { border: 0; border-radius: 10px; box-shadow: 0 2px 10px rgba(15, 23, 42, .06); }
.dt-section-box { border: 1px solid #e2e8f0; border-radius: 8px; padding: 12px; background: #f8fafc; }
.dt-section-title { font-size: 11px; font-weight: 800; color: #0f172a; letter-spacing: .4px; text-transform: uppercase; margin-bottom: 8px; }
.dt-item-row { border: 1px solid #cbd5e1; border-radius: 7px; padding: 9px 10px; background: #fff; margin-bottom: 8px; }
.dt-item-row.is-heading { background: #eff6ff; border-color: #93c5fd; border-left: 4px solid #2563eb; }
.dt-item-row.is-table { background: #f8fafc; border-color: #94a3b8; border-left: 4px solid #0f766e; }
.dt-item-row.is-alert { background: #fef2f2; border-color: #fca5a5; border-left: 4px solid #dc2626; }
.dt-item-row .form-label { font-size: 10px; font-weight: 700; color: #475569; margin-bottom: 2px; }
.pv-doc { font-family: Arial, Helvetica, sans-serif; color: #172033; background: #fff; border: 1px solid #cbd5e1; border-radius: 8px; padding: 20px; }
.pv-header { border-bottom: 3px solid #173b67; padding-bottom: 8px; margin-bottom: 14px; }
.pv-heading { font-size: 11px; font-weight: 900; color: #173b67; background: #edf2f7; border-left: 4px solid #2563eb; padding: 5px 10px; margin: 12px 0 8px; text-transform: uppercase; }
.pv-alert-danger { background: #fef2f2; border: 1px solid #fca5a5; border-left: 4px solid #dc2626; padding: 8px 10px; border-radius: 4px; margin-top: 10px; font-size: 11px; }
.pv-alert-warning { background: #fffbeb; border: 1px solid #fcd34d; border-left: 4px solid #d97706; padding: 8px 10px; border-radius: 4px; margin-top: 10px; font-size: 11px; }
.pv-alert-info { background: #eff6ff; border: 1px solid #93c5fd; border-left: 4px solid #2563eb; padding: 8px 10px; border-radius: 4px; margin-top: 10px; font-size: 11px; }
</style>

<div class="container-fluid p-0">
    <div class="d-flex flex-wrap justify-content-between align-items-center mb-3 gap-2">
        <div>
            <h5 class="fw-bold text-dark mb-0"><i class="bi bi-layout-text-window-reverse text-primary me-2"></i>Universal Discharge Template Designer</h5>
            <small class="text-muted">Build any specialty template (NICU, PICU, Cardiology, Ortho, OBG, Surgery, ICU) with custom sections, tables, alert boxes, and signature blocks.</small>
        </div>
        <div class="d-flex flex-wrap gap-2">
            <button type="button" class="btn btn-sm btn-outline-dark fw-semibold" onclick="openSmartImportModal()">
                <i class="bi bi-magic me-1"></i> Paste Text Format
            </button>
            <button type="button" class="btn btn-sm btn-outline-info fw-semibold" onclick="openLivePreview()">
                <i class="bi bi-eye me-1"></i> Preview Document
            </button>
            <a href="ipd_discharge_summary.php" class="btn btn-sm btn-outline-primary fw-semibold">
                <i class="bi bi-file-earmark-medical me-1"></i> Open Discharge Summary
            </a>
        </div>
    </div>

    <div class="row g-3">
        <!-- TEMPLATE BUILDER FORM -->
        <div class="col-xl-8">
            <div class="card dt-card">
                <div class="card-header bg-white py-2 px-3 border-bottom d-flex flex-wrap justify-content-between align-items-center gap-2">
                    <span class="fw-bold text-dark small" id="formTitle">
                        <i class="bi bi-plus-circle text-primary me-1"></i> Create Discharge Template
                    </span>
                    <div class="d-flex flex-wrap align-items-center gap-1">
                        <select id="presetSelector" class="form-select form-select-sm" style="width: 215px;">
                            <option value="">-- Load Ready Specialty Preset --</option>
                            <option value="NICU">NICU Complete (Tables + Screenings)</option>
                            <option value="PICU">PICU / Pediatric Intensive Care</option>
                            <option value="SURGERY">General Surgery / Post-Op</option>
                            <option value="CARDIOLOGY">Cardiology / Cath Lab</option>
                            <option value="OBG">OBG / Maternity & Delivery</option>
                            <option value="ORTHO">Orthopedics / Trauma & Implant</option>
                            <option value="MEDICINE">General Medicine / Adult ICU</option>
                        </select>
                        <button type="button" class="btn btn-sm btn-outline-primary fw-semibold" onclick="applySelectedPreset()">Load Preset</button>
                        <button type="button" class="btn btn-sm btn-light border" onclick="resetTemplateForm()">New Blank</button>
                    </div>
                </div>

                <div class="card-body p-3">
                    <form method="POST" id="dischargeTemplateForm" onsubmit="return prepareTemplateSubmit();">
                        <input type="hidden" name="action" value="save">
                        <input type="hidden" name="template_id" id="template_id" value="0">
                        <input type="hidden" name="custom_fields_schema" id="custom_fields_schema" value="[]">
                        <input type="hidden" name="default_medications_json" id="default_medications_json" value="[]">

                        <!-- DOCUMENT HEADER & MAPPING -->
                        <div class="row g-2 mb-3">
                            <div class="col-md-5">
                                <label class="form-label small fw-bold">Template Name *</label>
                                <input type="text" name="template_name" id="template_name" class="form-control form-control-sm text-uppercase" required placeholder="E.G. NICU DISCHARGE SUMMARY">
                            </div>
                            <div class="col-md-7">
                                <label class="form-label small fw-bold">Print Document Heading</label>
                                <input type="text" name="document_title" id="document_title" class="form-control form-control-sm text-uppercase" value="CLINICAL DISCHARGE SUMMARY">
                            </div>
                            <div class="col-md-6">
                                <label class="form-label small fw-bold">Header Subtitle (Department / Unit Line)</label>
                                <input type="text" name="header_subtitle" id="header_subtitle" class="form-control form-control-sm" placeholder="e.g. Department of Neonatology & Pediatrics | Helpline: ...">
                            </div>
                            <div class="col-md-3">
                                <label class="form-label small fw-bold">Department Scope</label>
                                <select name="department_id" id="department_id" class="form-select form-select-sm" onchange="filterDoctorsByDepartment()">
                                    <option value="">-- All / General --</option>
                                    <?php foreach ($departments as $d): ?>
                                        <option value="<?= (int)$d['id'] ?>"><?= htmlspecialchars($d['dept_name']) ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <div class="col-md-3">
                                <label class="form-label small fw-bold">Doctor Scope</label>
                                <select name="doctor_id" id="doctor_id" class="form-select form-select-sm">
                                    <option value="">-- Any Doctor --</option>
                                    <?php foreach ($doctors as $doc): ?>
                                        <option value="<?= (int)$doc['id'] ?>" data-dept="<?= (int)($doc['department_id'] ?? 0) ?>"><?= htmlspecialchars($doc['full_name']) ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <div class="col-md-4">
                                <label class="form-label small fw-bold">Document Print Style</label>
                                <select name="layout_style" id="layout_style" class="form-select form-select-sm">
                                    <option value="clinical_grid">Structured Medical Table Grid (PDF Style)</option>
                                    <option value="card_grid">Clean Form Boxes</option>
                                </select>
                            </div>
                            <div class="col-md-6">
                                <label class="form-label small fw-bold">Print Signature Boxes (Comma Separated)</label>
                                <input type="text" name="signature_labels_text" id="signature_labels_text" class="form-control form-control-sm" value="DOCTOR'S SIGNATURE, PATIENT / RELATIVE SIGNATURE" placeholder="Prepared By, Verified By, Parent / Guardian Acknowledgment">
                            </div>
                            <div class="col-md-2 d-flex align-items-end">
                                <div class="form-check form-switch mb-1">
                                    <input class="form-check-input" type="checkbox" name="status" id="status" checked>
                                    <label class="form-check-label small fw-semibold" for="status">Active</label>
                                </div>
                            </div>
                        </div>

                        <!-- VISIBLE STANDARD SECTIONS -->
                        <div class="dt-section-box mb-3">
                            <div class="d-flex justify-content-between align-items-center mb-2">
                                <div class="dt-section-title mb-0"><i class="bi bi-check2-square text-primary me-1"></i> Standard Built-in Sections (Turn Off if Using Custom Sections Below)</div>
                                <div class="d-flex gap-2">
                                    <button type="button" class="btn btn-link btn-sm p-0 text-decoration-none" onclick="toggleAllSections(true)">Select All</button>
                                    <button type="button" class="btn btn-link btn-sm p-0 text-decoration-none text-secondary" onclick="toggleAllSections(false)">Clear</button>
                                </div>
                            </div>
                            <div class="row g-2">
                                <?php foreach ($standardSections as $secKey => $secLabel): ?>
                                    <div class="col-md-4 col-sm-6">
                                        <div class="form-check">
                                            <input class="form-check-input sec-toggle" type="checkbox" name="visible_sections[]" value="<?= htmlspecialchars($secKey) ?>" id="sec_<?= htmlspecialchars($secKey) ?>" checked>
                                            <label class="form-check-label small fw-semibold" for="sec_<?= htmlspecialchars($secKey) ?>"><?= htmlspecialchars($secLabel) ?></label>
                                        </div>
                                    </div>
                                <?php endforeach; ?>
                            </div>
                        </div>

                        <!-- DEFAULT PRE-FILL TEXT FOR STANDARD SECTIONS -->
                        <div class="dt-section-box mb-3">
                            <div class="dt-section-title"><i class="bi bi-card-text text-primary me-1"></i> Standard Section Defaults & Footer Note (Optional)</div>
                            <div class="row g-2">
                                <div class="col-md-6">
                                    <label class="form-label small fw-semibold">Default Final Diagnosis</label>
                                    <textarea name="default_final_diagnosis" id="default_final_diagnosis" class="form-control form-control-sm" rows="2" placeholder="Optional default diagnosis..."></textarea>
                                </div>
                                <div class="col-md-6">
                                    <label class="form-label small fw-semibold">Default Clinical Findings</label>
                                    <textarea name="default_clinical_findings" id="default_clinical_findings" class="form-control form-control-sm" rows="2" placeholder="Presenting complaints outline..."></textarea>
                                </div>
                                <div class="col-md-12">
                                    <label class="form-label small fw-semibold">Default Course in Hospital</label>
                                    <textarea name="default_course_in_hospital" id="default_course_in_hospital" class="form-control form-control-sm" rows="2" placeholder="Standard treatment outline..."></textarea>
                                </div>
                                <div class="col-md-6">
                                    <label class="form-label small fw-semibold">Default Discharge Advice / Diet</label>
                                    <textarea name="default_discharge_advice" id="default_discharge_advice" class="form-control form-control-sm" rows="2" placeholder="Care, feeding, activity instructions..."></textarea>
                                </div>
                                <div class="col-md-3">
                                    <label class="form-label small fw-semibold">Discharge Condition</label>
                                    <select name="default_discharge_condition" id="default_discharge_condition" class="form-select form-select-sm">
                                        <option value="Stable/Cured">STABLE / CURED</option>
                                        <option value="LAMA">LAMA</option>
                                        <option value="Referred">REFERRED</option>
                                        <option value="Absconded">ABSCONDED</option>
                                        <option value="Death">DEATH</option>
                                    </select>
                                </div>
                                <div class="col-md-3">
                                    <label class="form-label small fw-semibold">Follow-Up (Days)</label>
                                    <input type="number" min="0" max="365" name="default_follow_up_days" id="default_follow_up_days" class="form-control form-control-sm" value="0">
                                </div>
                                <div class="col-md-12">
                                    <label class="form-label small fw-semibold">Print Footer / Emergency Note</label>
                                    <input type="text" name="footer_note" id="footer_note" class="form-control form-control-sm" placeholder="Optional emergency helpline or general note at the bottom of print...">
                                </div>
                            </div>
                        </div>

                        <!-- CUSTOM MODULAR BLOCKS BUILDER -->
                        <div class="dt-section-box mb-3">
                            <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-2">
                                <div class="dt-section-title mb-0"><i class="bi bi-grid-1x2 text-primary me-1"></i> Custom Template Blocks (Headings, Fields, Multi-Column Tables & Alert Boxes)</div>
                                <div class="d-flex flex-wrap gap-1">
                                    <button type="button" class="btn btn-sm btn-outline-primary fw-bold" onclick="addCustomFieldRow({ type: 'heading', label: 'NEW SECTION', grid_width: 12 })">
                                        + Heading
                                    </button>
                                    <button type="button" class="btn btn-sm btn-outline-secondary fw-bold" onclick="addCustomFieldRow({ type: 'text', grid_width: 6 })">
                                        + Field
                                    </button>
                                    <button type="button" class="btn btn-sm btn-outline-success fw-bold" onclick="addCustomFieldRow({ type: 'table', label: 'DATA TABLE', columns: ['Parameter', 'Value', 'Remarks'], preset_rows: ['Row 1', 'Row 2'], allow_add_rows: true, grid_width: 12 })">
                                        + Data Table
                                    </button>
                                    <button type="button" class="btn btn-sm btn-outline-danger fw-bold" onclick="addCustomFieldRow({ type: 'alert', label: 'RETURN TO EMERGENCY IMMEDIATELY IF ANY RED FLAGS APPEAR:', tone: 'danger', grid_width: 12 })">
                                        + Alert Box
                                    </button>
                                </div>
                            </div>
                            <div id="customFieldRows"></div>
                            <div id="emptyCustomFieldsHint" class="text-center text-muted small py-3">
                                No custom blocks yet. Add headings, fields, multi-column tables, or alert boxes — or use <strong>Load Preset</strong> / <strong>Paste Text Format</strong> above.
                            </div>
                        </div>

                        <!-- DEFAULT MEDICATIONS -->
                        <div class="dt-section-box mb-3">
                            <div class="d-flex justify-content-between align-items-center mb-2">
                                <div class="dt-section-title mb-0"><i class="bi bi-capsule text-primary me-1"></i> Default Take-Home Medications / Supplements</div>
                                <div class="d-flex gap-1">
                                    <button type="button" class="btn btn-sm btn-outline-secondary fw-semibold" onclick="refreshTemplateMedicines(this)" title="Reload latest medicines from Medicine Master">
                                        <i class="bi bi-arrow-clockwise"></i> Refresh Meds
                                    </button>
                                    <button type="button" class="btn btn-sm btn-outline-primary fw-bold" onclick="addMedRow()">
                                        <i class="bi bi-plus-lg"></i> Add Medicine
                                    </button>
                                </div>
                            </div>
                            <datalist id="templateMedMasterList">
                                <?php foreach ($medicines as $m): ?>
                                    <option value="<?= htmlspecialchars($m['medicine_name'], ENT_QUOTES) ?>"></option>
                                <?php endforeach; ?>
                            </datalist>
                            <datalist id="templateUnitMasterList">
                                <?php foreach ($med_submasters['units'] as $u): ?>
                                    <option value="<?= htmlspecialchars(strtoupper((string)$u['unit_name']), ENT_QUOTES) ?>"></option>
                                <?php endforeach; ?>
                            </datalist>
                            <datalist id="templateFreqMasterList">
                                <?php foreach ($med_submasters['frequencies'] as $f): ?>
                                    <option value="<?= htmlspecialchars(strtoupper((string)$f['frequency_name']), ENT_QUOTES) ?>"></option>
                                <?php endforeach; ?>
                            </datalist>
                            <datalist id="templateDurationMasterList">
                                <?php foreach ($med_submasters['durations'] as $d): ?>
                                    <option value="<?= htmlspecialchars(strtoupper((string)$d['duration_name']), ENT_QUOTES) ?>"></option>
                                <?php endforeach; ?>
                            </datalist>
                            <div id="medRowsContainer"></div>
                            <div id="emptyMedHint" class="text-center text-muted small py-2">No default medications added.</div>
                        </div>

                        <div class="d-flex justify-content-end gap-2 pt-2 border-top">
                            <button type="button" class="btn btn-sm btn-outline-info fw-semibold px-3" onclick="openLivePreview()"><i class="bi bi-eye me-1"></i> Preview</button>
                            <button type="button" class="btn btn-sm btn-light border px-3" onclick="resetTemplateForm()">Reset</button>
                            <button type="submit" class="btn btn-sm btn-primary fw-bold px-4" id="btnSaveTemplate">
                                <i class="bi bi-save me-1"></i> Save Template
                            </button>
                        </div>
                    </form>
                </div>
            </div>
        </div>

        <!-- SAVED TEMPLATES DIRECTORY -->
        <div class="col-xl-4">
            <div class="card dt-card">
                <div class="card-header bg-white py-2 px-3 border-bottom d-flex justify-content-between align-items-center">
                    <span class="fw-bold text-dark small"><i class="bi bi-folder2-open text-primary me-1"></i> Saved Discharge Templates</span>
                    <span class="badge bg-light text-secondary border"><?= count($templates) ?> Templates</span>
                </div>
                <div class="card-body p-0">
                    <div class="p-2 border-bottom bg-light">
                        <input type="text" id="templateSearch" class="form-control form-control-sm" placeholder="Search template, department, or doctor...">
                    </div>
                    <div class="table-responsive" style="max-height: 75vh; overflow-y: auto;">
                        <table class="table table-hover align-middle mb-0 small" id="templateTable">
                            <thead class="table-light sticky-top">
                                <tr>
                                    <th class="ps-3">Template Details</th>
                                    <th>Scope</th>
                                    <th>Status</th>
                                    <th class="text-end pe-3">Actions</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php if (empty($templates)): ?>
                                    <tr><td colspan="4" class="text-center py-4 text-muted">No discharge templates created yet.</td></tr>
                                <?php else: ?>
                                    <?php foreach ($templates as $t): ?>
                                        <?php
                                            $cfCount = count(json_decode((string)($t['custom_fields_schema'] ?? '[]'), true) ?: []);
                                            $medCount = count(json_decode((string)($t['default_medications_json'] ?? '[]'), true) ?: []);
                                            $isActive = (int)$t['status'] === 1;
                                        ?>
                                        <tr>
                                            <td class="ps-3">
                                                <div class="fw-bold text-dark"><?= htmlspecialchars($t['template_name']) ?></div>
                                                <div class="text-muted" style="font-size: 11px;">
                                                    <?= $cfCount ?> Blocks | <?= $medCount ?> Meds
                                                </div>
                                            </td>
                                            <td>
                                                <?php if (!empty($t['doctor_name'])): ?>
                                                    <span class="badge bg-primary-subtle text-primary border">DR. <?= htmlspecialchars($t['doctor_name']) ?></span>
                                                <?php elseif (!empty($t['dept_name'])): ?>
                                                    <span class="badge bg-info-subtle text-dark border"><?= htmlspecialchars($t['dept_name']) ?></span>
                                                <?php else: ?>
                                                    <span class="badge bg-light text-secondary border">General</span>
                                                <?php endif; ?>
                                            </td>
                                            <td>
                                                <form method="POST" class="m-0">
                                                    <input type="hidden" name="action" value="toggle">
                                                    <input type="hidden" name="template_id" value="<?= (int)$t['template_id'] ?>">
                                                    <input type="hidden" name="status" value="<?= $isActive ? 0 : 1 ?>">
                                                    <button type="submit" class="btn btn-sm py-0 px-2 <?= $isActive ? 'btn-outline-success' : 'btn-outline-secondary' ?>" title="Click to toggle status">
                                                        <?= $isActive ? 'Active' : 'Inactive' ?>
                                                    </button>
                                                </form>
                                            </td>
                                            <td class="text-end pe-3">
                                                <div class="d-inline-flex gap-1">
                                                    <button type="button" class="btn btn-sm btn-outline-primary py-0 px-2" onclick="loadTemplateForEdit(<?= (int)$t['template_id'] ?>, false)" title="Edit">
                                                        <i class="bi bi-pencil"></i>
                                                    </button>
                                                    <button type="button" class="btn btn-sm btn-outline-secondary py-0 px-2" onclick="loadTemplateForEdit(<?= (int)$t['template_id'] ?>, true)" title="Duplicate">
                                                        <i class="bi bi-files"></i>
                                                    </button>
                                                    <form method="POST" class="m-0" onsubmit="return confirm('Delete this discharge template?');">
                                                        <input type="hidden" name="action" value="delete">
                                                        <input type="hidden" name="template_id" value="<?= (int)$t['template_id'] ?>">
                                                        <button type="submit" class="btn btn-sm btn-outline-danger py-0 px-2" title="Delete">
                                                            <i class="bi bi-trash"></i>
                                                        </button>
                                                    </form>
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

<!-- SMART TEXT IMPORTER MODAL -->
<div class="modal fade" id="smartImportModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-lg">
        <div class="modal-content">
            <div class="modal-header py-2">
                <h6 class="modal-title fw-bold"><i class="bi bi-magic text-primary me-1"></i> Paste Text Format & Auto-Generate Blocks</h6>
                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body">
                <p class="small text-muted mb-2">
                    Paste any specialty format (numbered/uppercase headings like <code>1. DIAGNOSES</code> and lines like <code>• Respiratory: [Details...]</code>).
                    Table rows separated by <code>|</code> or tabs (with at least 2 columns) will automatically become <strong>Data Tables</strong>.
                </p>
                <textarea id="smartImportText" class="form-control form-control-sm" rows="11" placeholder="1. HOSPITAL COURSE&#10;• Procedures Performed: [Procedure details and date]&#10;• Post-Op Recovery: [Clinical progress]&#10;&#10;2. VITALS AT DISCHARGE&#10;Parameter | Reading | Remarks&#10;Blood Pressure | [mmHg] | [Normal/High]&#10;Pulse | [bpm] | [Regular]"></textarea>
                <div class="form-check mt-2">
                    <input class="form-check-input" type="checkbox" id="smartImportReplace">
                    <label class="form-check-label small" for="smartImportReplace">Replace existing custom blocks (unchecked = append below existing blocks)</label>
                </div>
            </div>
            <div class="modal-footer py-2">
                <button type="button" class="btn btn-sm btn-light border" data-bs-dismiss="modal">Cancel</button>
                <button type="button" class="btn btn-sm btn-primary fw-bold" onclick="runSmartImport()">Convert to Template Blocks</button>
            </div>
        </div>
    </div>
</div>

<!-- LIVE DOCUMENT PREVIEW MODAL -->
<div class="modal fade" id="livePreviewModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-xl modal-dialog-scrollable">
        <div class="modal-content">
            <div class="modal-header py-2">
                <h6 class="modal-title fw-bold"><i class="bi bi-eye text-primary me-1"></i> Template Print Layout Preview</h6>
                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body bg-light" id="livePreviewBody"></div>
            <div class="modal-footer py-2">
                <button type="button" class="btn btn-sm btn-secondary" data-bs-dismiss="modal">Close</button>
            </div>
        </div>
    </div>
</div>

<script src="https://cdn.jsdelivr.net/npm/sweetalert2@11"></script>
<script>
<?php if (isset($_SESSION['swal_success'])): ?>
    Swal.fire({icon: 'success', title: 'Success', text: <?= json_encode($_SESSION['swal_success']) ?>, timer: 1800, showConfirmButton: false});
    <?php unset($_SESSION['swal_success']); ?>
<?php endif; ?>
<?php if (isset($_SESSION['swal_error'])): ?>
    Swal.fire({icon: 'error', title: 'Error', text: <?= json_encode($_SESSION['swal_error']) ?>});
    <?php unset($_SESSION['swal_error']); ?>
<?php endif; ?>

function escHtml(val) {
    return String(val ?? '')
        .replace(/&/g, '&amp;')
        .replace(/</g, '&lt;')
        .replace(/>/g, '&gt;')
        .replace(/"/g, '&quot;');
}

function toggleAllSections(checked) {
    document.querySelectorAll('.sec-toggle').forEach(cb => cb.checked = checked);
}

function filterDoctorsByDepartment() {
    const deptId = document.getElementById('department_id').value;
    const docSelect = document.getElementById('doctor_id');
    Array.from(docSelect.options).forEach(opt => {
        if (!opt.value) { opt.hidden = false; return; }
        const optDept = opt.getAttribute('data-dept') || '';
        opt.hidden = Boolean(deptId && optDept && optDept !== deptId);
    });
    if (docSelect.selectedOptions[0]?.hidden) {
        docSelect.value = '';
    }
}

function updateEmptyHints() {
    const cfCount = document.querySelectorAll('#customFieldRows .custom-field-row').length;
    document.getElementById('emptyCustomFieldsHint').classList.toggle('d-none', cfCount > 0);
    const medCount = document.querySelectorAll('#medRowsContainer .med-template-row').length;
    document.getElementById('emptyMedHint').classList.toggle('d-none', medCount > 0);
}

function moveBlockRow(btn, dir) {
    const row = btn.closest('.custom-field-row');
    if (!row) return;
    const parent = row.parentElement;
    if (dir < 0 && row.previousElementSibling) {
        parent.insertBefore(row, row.previousElementSibling);
    } else if (dir > 0 && row.nextElementSibling) {
        parent.insertBefore(row.nextElementSibling, row);
    }
}

function addCustomFieldRow(field = {}) {
    const wrap = document.getElementById('customFieldRows');
    const row = document.createElement('div');
    const type = field.type || 'text';
    row.className = 'dt-item-row custom-field-row'
        + (type === 'heading' ? ' is-heading' : (type === 'table' ? ' is-table' : (type === 'alert' ? ' is-alert' : '')));

    const optsText = Array.isArray(field.options) ? field.options.join(', ') : '';
    const colsText = Array.isArray(field.columns) ? field.columns.join(', ') : '';
    const rowsText = Array.isArray(field.preset_rows) ? field.preset_rows.join(', ') : '';

    row.innerHTML = `
        <input type="hidden" class="cf-id" value="${escHtml(field.field_id || '')}">
        <div class="row g-2 align-items-end">
            <div class="col-md-4">
                <label class="form-label cf-main-label">Block / Field Label *</label>
                <input type="text" class="form-control form-control-sm cf-label fw-semibold" value="${escHtml(field.label || '')}" placeholder="e.g. Respiratory / Anthropometry">
            </div>
            <div class="col-md-2">
                <label class="form-label">Block Type</label>
                <select class="form-select form-select-sm cf-type" onchange="syncBlockRowUI(this)">
                    <option value="heading" ${type === 'heading' ? 'selected' : ''}>Section Heading</option>
                    <option value="text" ${type === 'text' ? 'selected' : ''}>Short Text</option>
                    <option value="textarea" ${type === 'textarea' ? 'selected' : ''}>Long Text</option>
                    <option value="date" ${type === 'date' ? 'selected' : ''}>Date Input</option>
                    <option value="select" ${type === 'select' ? 'selected' : ''}>Dropdown</option>
                    <option value="multiselect" ${type === 'multiselect' ? 'selected' : ''}>Multi-Select</option>
                    <option value="table" ${type === 'table' ? 'selected' : ''}>Data Table</option>
                    <option value="alert" ${type === 'alert' ? 'selected' : ''}>Alert / Red-Flag Box</option>
                </select>
            </div>
            <div class="col-md-2 cf-width-col">
                <label class="form-label">Width</label>
                <select class="form-select form-select-sm cf-width">
                    <option value="4" ${Number(field.grid_width) === 4 ? 'selected' : ''}>1/3 Row</option>
                    <option value="6" ${Number(field.grid_width || 6) === 6 ? 'selected' : ''}>Half Row</option>
                    <option value="12" ${Number(field.grid_width) === 12 ? 'selected' : ''}>Full Row</option>
                </select>
            </div>
            <div class="col-md-1 text-center cf-req-col">
                <label class="form-label d-block">Req</label>
                <input type="checkbox" class="form-check-input cf-req" ${field.required ? 'checked' : ''}>
            </div>
            <div class="col-md-3 text-end">
                <div class="btn-group btn-group-sm">
                    <button type="button" class="btn btn-outline-secondary" onclick="moveBlockRow(this, -1)" title="Move Up"><i class="bi bi-arrow-up"></i></button>
                    <button type="button" class="btn btn-outline-secondary" onclick="moveBlockRow(this, 1)" title="Move Down"><i class="bi bi-arrow-down"></i></button>
                    <button type="button" class="btn btn-outline-danger" onclick="this.closest('.custom-field-row').remove(); updateEmptyHints();" title="Remove"><i class="bi bi-trash"></i></button>
                </div>
            </div>

            <!-- FIELD EXTRAS (Text/Textarea/Date/Select) -->
            <div class="col-md-4 cf-field-extra cf-hint-wrap">
                <label class="form-label">Hint / Placeholder</label>
                <input type="text" class="form-control form-control-sm cf-placeholder" value="${escHtml(field.placeholder || '')}" placeholder="e.g. [DD/MM/YYYY] or [e.g., ...]">
            </div>
            <div class="col-md-4 cf-field-extra cf-default-wrap">
                <label class="form-label cf-default-label">Pre-filled Default Value (Optional)</label>
                <textarea rows="1" class="form-control form-control-sm cf-default" placeholder="Leave blank or pre-fill">${escHtml(field.default_value || '')}</textarea>
            </div>
            <div class="col-md-4 cf-options-wrap">
                <label class="form-label">Dropdown Options (Comma separated)</label>
                <input type="text" class="form-control form-control-sm cf-options" value="${escHtml(optsText)}" placeholder="Pass, Refer, Pending">
            </div>

            <!-- TABLE EXTRAS -->
            <div class="col-md-5 cf-table-extra">
                <label class="form-label">Table Columns (Comma separated) *</label>
                <input type="text" class="form-control form-control-sm cf-columns" value="${escHtml(colsText)}" placeholder="Timepoint, Weight (g), Length (cm), HC (cm)">
            </div>
            <div class="col-md-5 cf-table-extra">
                <label class="form-label">Preset Row Labels (Comma separated, Col 1)</label>
                <input type="text" class="form-control form-control-sm cf-preset-rows" value="${escHtml(rowsText)}" placeholder="At Birth, At Discharge">
            </div>
            <div class="col-md-2 cf-table-extra d-flex align-items-end">
                <div class="form-check mb-1">
                    <input type="checkbox" class="form-check-input cf-allow-add" ${field.allow_add_rows !== false ? 'checked' : ''}>
                    <label class="form-check-label small fw-semibold">Add Rows</label>
                </div>
            </div>

            <!-- ALERT BOX EXTRAS -->
            <div class="col-md-3 cf-alert-extra">
                <label class="form-label">Alert Color</label>
                <select class="form-select form-select-sm cf-tone">
                    <option value="danger" ${(field.tone || 'danger') === 'danger' ? 'selected' : ''}>Red (Emergency)</option>
                    <option value="warning" ${field.tone === 'warning' ? 'selected' : ''}>Amber (Caution)</option>
                    <option value="info" ${field.tone === 'info' ? 'selected' : ''}>Blue (Note)</option>
                </select>
            </div>
            <div class="col-md-9 cf-alert-extra">
                <label class="form-label">Alert / Red-Flag Text</label>
                <textarea rows="2" class="form-control form-control-sm cf-alert-body" placeholder="Enter red-flag symptoms or emergency instructions...">${escHtml(type === 'alert' ? (field.default_value || '') : '')}</textarea>
            </div>
        </div>
    `;
    wrap.appendChild(row);
    syncBlockRowUI(row.querySelector('.cf-type'));
    updateEmptyHints();
}

function syncBlockRowUI(selectEl) {
    const row = selectEl.closest('.custom-field-row');
    if (!row) return;
    const type = selectEl.value;
    row.classList.remove('is-heading', 'is-table', 'is-alert');
    if (type === 'heading') row.classList.add('is-heading');
    if (type === 'table') row.classList.add('is-table');
    if (type === 'alert') row.classList.add('is-alert');

    const isHeading = type === 'heading';
    const isTable   = type === 'table';
    const isAlert   = type === 'alert';
    const isField   = !isHeading && !isTable && !isAlert;
    const hasOpts   = ['select', 'multiselect'].includes(type);

    row.querySelector('.cf-main-label').textContent = isHeading
        ? 'Section Heading Title *'
        : (isTable ? 'Table Title (Optional Header) *' : (isAlert ? 'Alert Box Heading *' : 'Field Label *'));

    row.querySelector('.cf-width-col').classList.toggle('d-none', !isField);
    row.querySelector('.cf-req-col').classList.toggle('d-none', !isField);
    row.querySelectorAll('.cf-field-extra').forEach(el => el.classList.toggle('d-none', !isField));
    row.querySelector('.cf-options-wrap').classList.toggle('d-none', !hasOpts);
    row.querySelectorAll('.cf-table-extra').forEach(el => el.classList.toggle('d-none', !isTable));
    row.querySelectorAll('.cf-alert-extra').forEach(el => el.classList.toggle('d-none', !isAlert));
}

function addMedRow(med = {}) {
    const wrap = document.getElementById('medRowsContainer');
    const row = document.createElement('div');
    row.className = 'dt-item-row med-template-row';
    row.innerHTML = `
        <div class="row g-2 align-items-end">
            <div class="col-md-4">
                <label class="form-label">Medication / Supplement *</label>
                <input type="text" list="templateMedMasterList" class="form-control form-control-sm med-name text-uppercase" value="${escHtml(med.name || '')}" placeholder="Search or enter medicine" oninput="autoFillTemplateMed(this)" onchange="autoFillTemplateMed(this)">
            </div>
            <div class="col-md-2">
                <label class="form-label">Dose / Route</label>
                <input type="text" list="templateUnitMasterList" class="form-control form-control-sm med-dose text-uppercase" value="${escHtml(med.dose || '')}" placeholder="400 IU / PO">
            </div>
            <div class="col-md-2">
                <label class="form-label">Frequency</label>
                <input type="text" list="templateFreqMasterList" class="form-control form-control-sm med-freq text-uppercase" value="${escHtml(med.freq || '')}" placeholder="Select / Type Frequency">
            </div>
            <div class="col-md-3">
                <label class="form-label">Duration / Notes</label>
                <input type="text" list="templateDurationMasterList" class="form-control form-control-sm med-duration text-uppercase" value="${escHtml(med.duration || '')}" placeholder="Select / Type Duration">
            </div>
            <div class="col-md-1 text-end">
                <button type="button" class="btn btn-sm btn-outline-danger w-100" onclick="this.closest('.med-template-row').remove(); updateEmptyHints();" title="Remove">
                    <i class="bi bi-trash"></i>
                </button>
            </div>
        </div>
    `;
    wrap.appendChild(row);
    updateEmptyHints();
}

let TEMPLATE_MEDS_MASTER = <?= json_encode($medicines, JSON_UNESCAPED_UNICODE) ?>;

function autoFillTemplateMed(inputEl) {
    const val = inputEl.value.trim().toUpperCase();
    const row = inputEl.closest('.med-template-row');
    if (!row || !val) return;
    const match = TEMPLATE_MEDS_MASTER.find(m => String(m.medicine_name || '').trim().toUpperCase() === val);
    if (!match) return;
    const doseEl = row.querySelector('.med-dose');
    const freqEl = row.querySelector('.med-freq');
    const durEl  = row.querySelector('.med-duration');
    if (doseEl && match.dose_display) doseEl.value = match.dose_display;
    if (freqEl && (match.frequency_name || match.frequency_code)) freqEl.value = String(match.frequency_name || match.frequency_code).toUpperCase();
    if (durEl && match.duration_name) durEl.value = String(match.duration_name).toUpperCase();
}

function refreshTemplateMedicines(btn) {
    if (btn) btn.disabled = true;
    fetch('?ajax=get_medicines')
        .then(r => r.json())
        .then(res => {
            if (res.ok && Array.isArray(res.medicines)) {
                TEMPLATE_MEDS_MASTER = res.medicines;
                const dl = document.getElementById('templateMedMasterList');
                if (dl) {
                    dl.innerHTML = TEMPLATE_MEDS_MASTER.map(m => `<option value="${escHtml(m.medicine_name)}"></option>`).join('');
                }
                const ul = document.getElementById('templateUnitMasterList');
                if (ul && Array.isArray(res.units)) {
                    ul.innerHTML = res.units.map(u => `<option value="${escHtml(String(u.unit_name || '').toUpperCase())}"></option>`).join('');
                }
                const fl = document.getElementById('templateFreqMasterList');
                if (fl && Array.isArray(res.frequencies)) {
                    fl.innerHTML = res.frequencies.map(f => `<option value="${escHtml(String(f.frequency_name || '').toUpperCase())}"></option>`).join('');
                }
                const drl = document.getElementById('templateDurationMasterList');
                if (drl && Array.isArray(res.durations)) {
                    drl.innerHTML = res.durations.map(d => `<option value="${escHtml(String(d.duration_name || '').toUpperCase())}"></option>`).join('');
                }
                Swal.fire({ icon: 'success', title: 'Medicines Refreshed', text: TEMPLATE_MEDS_MASTER.length + ' medicines loaded.', timer: 1200, showConfirmButton: false });
            }
        })
        .catch(() => {})
        .finally(() => { if (btn) btn.disabled = false; });
}

function collectBuilderSchema() {
    const blocks = [];
    document.querySelectorAll('#customFieldRows .custom-field-row').forEach(row => {
        const label = row.querySelector('.cf-label')?.value.trim() || '';
        if (!label) return;
        const type = row.querySelector('.cf-type')?.value || 'text';
        const rawOpts = row.querySelector('.cf-options')?.value || '';
        const rawCols = row.querySelector('.cf-columns')?.value || '';
        const rawRows = row.querySelector('.cf-preset-rows')?.value || '';

        blocks.push({
            field_id: row.querySelector('.cf-id')?.value.trim() || '',
            label: (type === 'heading' || type === 'alert') ? label.toUpperCase() : label,
            type,
            options: ['select', 'multiselect'].includes(type) ? rawOpts.split(',').map(v => v.trim()).filter(Boolean) : [],
            columns: type === 'table' ? rawCols.split(',').map(v => v.trim()).filter(Boolean) : [],
            preset_rows: type === 'table' ? rawRows.split(',').map(v => v.trim()).filter(Boolean) : [],
            allow_add_rows: type === 'table' ? Boolean(row.querySelector('.cf-allow-add')?.checked) : false,
            tone: type === 'alert' ? (row.querySelector('.cf-tone')?.value || 'danger') : 'danger',
            placeholder: !['heading', 'table', 'alert'].includes(type) ? (row.querySelector('.cf-placeholder')?.value.trim() || '') : '',
            default_value: type === 'alert'
                ? (row.querySelector('.cf-alert-body')?.value.trim() || '')
                : (type === 'heading' ? '' : (row.querySelector('.cf-default')?.value.trim() || '')),
            required: !['heading', 'table', 'alert'].includes(type) ? Boolean(row.querySelector('.cf-req')?.checked) : false,
            grid_width: ['heading', 'table', 'alert'].includes(type) ? 12 : Number(row.querySelector('.cf-width')?.value || 6)
        });
    });
    return blocks;
}

function collectBuilderMeds() {
    const meds = [];
    document.querySelectorAll('#medRowsContainer .med-template-row').forEach(row => {
        const name = row.querySelector('.med-name')?.value.trim().toUpperCase() || '';
        if (!name) return;
        meds.push({
            name,
            dose: row.querySelector('.med-dose')?.value.trim().toUpperCase() || '',
            freq: row.querySelector('.med-freq')?.value.trim().toUpperCase() || '',
            duration: row.querySelector('.med-duration')?.value.trim().toUpperCase() || ''
        });
    });
    return meds;
}

function prepareTemplateSubmit() {
    document.getElementById('custom_fields_schema').value = JSON.stringify(collectBuilderSchema());
    document.getElementById('default_medications_json').value = JSON.stringify(collectBuilderMeds());
    return true;
}

function resetTemplateForm() {
    document.getElementById('dischargeTemplateForm').reset();
    document.getElementById('template_id').value = '0';
    document.getElementById('document_title').value = 'CLINICAL DISCHARGE SUMMARY';
    document.getElementById('header_subtitle').value = '';
    document.getElementById('layout_style').value = 'clinical_grid';
    document.getElementById('signature_labels_text').value = "DOCTOR'S SIGNATURE, PATIENT / RELATIVE SIGNATURE";
    document.getElementById('formTitle').innerHTML = '<i class="bi bi-plus-circle text-primary me-1"></i> Create Discharge Template';
    document.getElementById('btnSaveTemplate').innerHTML = '<i class="bi bi-save me-1"></i> Save Template';
    toggleAllSections(true);
    document.getElementById('customFieldRows').innerHTML = '';
    document.getElementById('medRowsContainer').innerHTML = '';
    filterDoctorsByDepartment();
    updateEmptyHints();
}

function applyPresetObject(p) {
    document.getElementById('template_id').value = '0';
    document.getElementById('template_name').value = p.template_name || '';
    document.getElementById('document_title').value = p.document_title || 'CLINICAL DISCHARGE SUMMARY';
    document.getElementById('header_subtitle').value = p.header_subtitle || '';
    document.getElementById('layout_style').value = p.layout_style || 'clinical_grid';
    document.getElementById('signature_labels_text').value = (p.signature_labels || ["DOCTOR'S SIGNATURE", "PATIENT / RELATIVE SIGNATURE"]).join(', ');
    document.getElementById('default_final_diagnosis').value = p.default_final_diagnosis || '';
    document.getElementById('default_clinical_findings').value = p.default_clinical_findings || '';
    document.getElementById('default_course_in_hospital').value = p.default_course_in_hospital || '';
    document.getElementById('default_discharge_advice').value = p.default_discharge_advice || '';
    document.getElementById('default_discharge_condition').value = p.default_discharge_condition || 'Stable/Cured';
    document.getElementById('default_follow_up_days').value = String(p.default_follow_up_days || 0);
    document.getElementById('footer_note').value = p.footer_note || '';
    document.getElementById('status').checked = true;

    const vis = p.visible_sections || {};
    document.querySelectorAll('.sec-toggle').forEach(cb => {
        cb.checked = vis[cb.value] !== false;
    });

    document.getElementById('customFieldRows').innerHTML = '';
    (p.custom_fields_schema || []).forEach(addCustomFieldRow);

    document.getElementById('medRowsContainer').innerHTML = '';
    (p.default_medications || []).forEach(addMedRow);

    updateEmptyHints();
}

const SPECIALTY_PRESETS = {
    NICU: {
        template_name: 'NICU DISCHARGE SUMMARY',
        document_title: 'NEONATAL INTENSIVE CARE UNIT (NICU) — DISCHARGE SUMMARY',
        header_subtitle: 'Department of Neonatology & Pediatrics',
        layout_style: 'clinical_grid',
        signature_labels: ['Prepared By (Resident / Fellow)', 'Verified By (Attending Neonatologist)', 'Parent / Guardian Acknowledgment'],
        visible_sections: {
            final_diagnosis: false, clinical_findings: false, course_in_hospital: false,
            discharge_advice: false, discharge_condition: true, follow_up_date: true,
            medications: true, billing_summary: false, signatures: true
        },
        default_discharge_condition: 'Stable/Cured',
        default_follow_up_days: 7,
        custom_fields_schema: [
            { label: '1. PATIENT & NEONATAL ADMISSION DETAILS', type: 'heading', grid_width: 12 },
            { label: 'Date & Time of Birth', type: 'text', placeholder: 'DD/MM/YYYY, HH:MM', grid_width: 6 },
            { label: 'Blood Group (Baby / Mother)', type: 'text', placeholder: 'Baby: [Type] | Mother: [Type]', grid_width: 6 },
            { label: 'Gestational Age at Birth', type: 'text', placeholder: 'Weeks + Days', grid_width: 6 },
            { label: 'Postmenstrual Age at Discharge', type: 'text', placeholder: 'Weeks + Days', grid_width: 6 },
            { label: 'Attending Neonatologist', type: 'text', placeholder: 'Dr. Name', grid_width: 6 },
            { label: 'Disposition', type: 'select', options: ['Discharged Home', 'Step-down Unit', 'Transferred'], grid_width: 6 },

            { label: '2. ANTHROPOMETRY (GROWTH PARAMETERS)', type: 'heading', grid_width: 12 },
            { label: 'Growth Measurements', type: 'table', columns: ['Timepoint', 'Weight (g)', 'Length (cm)', 'Head Circumference (cm)'], preset_rows: ['At Birth', 'At Discharge'], allow_add_rows: false, grid_width: 12 },

            { label: '3. DIAGNOSES', type: 'heading', grid_width: 12 },
            { label: 'Primary Diagnosis', type: 'textarea', placeholder: 'e.g., Preterm (32+4 weeks), Very Low Birth Weight (VLBW), Respiratory Distress Syndrome', grid_width: 12 },
            { label: 'Secondary / Resolved Diagnoses', type: 'textarea', placeholder: 'e.g., Neonatal Hyperbilirubinemia, Culture-negative Sepsis, Apnea of Prematurity', grid_width: 12 },

            { label: '4. MATERNAL & PERINATAL HISTORY', type: 'heading', grid_width: 12 },
            { label: 'Maternal Details', type: 'textarea', placeholder: 'Age, Gravida/Para, Antenatal complications (GDM/PIH/PPROM), Antenatal steroids: Yes/No, Serology/GBS status', grid_width: 12 },
            { label: 'Delivery & Resuscitation', type: 'textarea', placeholder: 'Mode of delivery, Indication, APGAR scores (1 / 5 / 10 min), Resuscitation steps required at birth', grid_width: 12 },

            { label: '5. HOSPITAL COURSE (BY SYSTEM)', type: 'heading', grid_width: 12 },
            { label: 'Respiratory', type: 'textarea', placeholder: 'Initial support, Surfactant doses, Days on MV / CPAP / HFNC / O2, Date weaned to room air', grid_width: 6 },
            { label: 'Cardiovascular', type: 'textarea', placeholder: 'Hemodynamic stability, Inotropes used, PDA status / Echocardiogram findings', grid_width: 6 },
            { label: 'Fluids, Electrolytes & Nutrition', type: 'textarea', placeholder: 'TPN days, Enteral feed progression, Fortification, Current mode (Direct BF / EBM / Formula)', grid_width: 6 },
            { label: 'Gastrointestinal / Hepatobiliary', type: 'textarea', placeholder: 'Peak Total/Direct Bilirubin, Phototherapy duration, Exchange transfusion if any', grid_width: 6 },
            { label: 'Infectious Disease', type: 'textarea', placeholder: 'Blood/CSF culture results, Lumbar puncture findings, Antibiotics administered with duration', grid_width: 6 },
            { label: 'Neurology & Hematology', type: 'textarea', placeholder: 'Seizures if any, Cranial USG / MRI findings, Transfusions received, Discharge Hb / Hct', grid_width: 6 },

            { label: '6. MANDATORY SCREENINGS & IMMUNIZATIONS', type: 'heading', grid_width: 12 },
            { label: 'Screening & Vaccine Record', type: 'table', columns: ['Screening / Vaccine', 'Date', 'Result / Next Due Date'], preset_rows: ['ROP Screen', 'Hearing (OAE / BERA)', 'Metabolic (NBS) & CCHD', 'Birth Immunizations'], allow_add_rows: true, grid_width: 12 },

            { label: '7. HOME CARE, FEEDING & FOLLOW-UP', type: 'heading', grid_width: 12 },
            { label: 'Condition & Systemic Exam at Discharge', type: 'textarea', placeholder: 'Active, alert, thermoregulating in open crib, tolerating full feeds; CVS/RS/Abd/CNS/AF', grid_width: 12 },
            { label: 'Feeding & Care Plan', type: 'textarea', placeholder: 'Exclusive breastfeeding / EBM volume every 2-3 hrs; Kangaroo Mother Care (KMC), thermal protection, hygiene', grid_width: 6 },
            { label: 'Follow-Up Schedule & Pending Reports', type: 'textarea', placeholder: 'High-Risk NICU / Pediatric Clinic date; Ophthalmology ROP review date; Pending labs/cultures', grid_width: 6 },

            { label: 'RETURN TO EMERGENCY IMMEDIATELY IF ANY RED FLAG SIGNS APPEAR:', type: 'alert', tone: 'danger', default_value: 'Lethargy or poor feeding • Fast breathing (>60/min) or chest indrawing • Fever (>38°C / 100.4°F) or hypothermia (<36.5°C / 97.7°F) • Bluish discoloration (cyanosis) • Persistent vomiting/abdominal distension • Yellowing of palms or soles.', grid_width: 12 }
        ],
        default_medications: [
            { name: 'VITAMIN D3 DROPS', dose: '400 IU', freq: 'ONCE DAILY', duration: 'CONTINUE TILL 1 YEAR OF AGE' },
            { name: 'ELEMENTAL IRON / MULTIVITAMIN', dose: 'AS ADVISED', freq: 'ONCE DAILY', duration: 'START AT 2 WEEKS / AS DIRECTED' }
        ]
    },
    PICU: {
        template_name: 'PICU DISCHARGE SUMMARY',
        document_title: 'PEDIATRIC INTENSIVE CARE UNIT (PICU) — DISCHARGE SUMMARY',
        header_subtitle: 'Department of Pediatric Critical Care',
        layout_style: 'clinical_grid',
        signature_labels: ['Prepared By (Resident / Fellow)', 'Verified By (Attending Intensivist)', 'Parent / Guardian Acknowledgment'],
        visible_sections: {
            final_diagnosis: false, clinical_findings: false, course_in_hospital: false,
            discharge_advice: false, discharge_condition: true, follow_up_date: true,
            medications: true, billing_summary: false, signatures: true
        },
        default_discharge_condition: 'Stable/Cured',
        default_follow_up_days: 5,
        custom_fields_schema: [
            { label: '1. PICU ADMISSION & REFERRAL DETAILS', type: 'heading', grid_width: 12 },
            { label: 'Discharge Weight (kg)', type: 'text', placeholder: 'kg', grid_width: 4 },
            { label: 'Attending Intensivist', type: 'text', placeholder: 'Dr. Name', grid_width: 4 },
            { label: 'Primary Pediatrician / Referrer', type: 'text', placeholder: 'Dr. Name', grid_width: 4 },

            { label: '2. DIAGNOSES & ALLERGIES', type: 'heading', grid_width: 12 },
            { label: 'Admission Diagnosis', type: 'textarea', placeholder: 'e.g., Acute Severe Asthma, Septic Shock, Status Epilepticus, Severe Dengue', grid_width: 6 },
            { label: 'Final Discharge Diagnoses', type: 'textarea', placeholder: 'Primary and secondary resolved/ongoing diagnoses', grid_width: 6 },
            { label: 'Comorbidities & Known Allergies', type: 'textarea', placeholder: 'Chronic illnesses; Known Drug/Food Allergies or NKDA', grid_width: 12 },

            { label: '3. HISTORY OF PRESENT ILLNESS (HPI)', type: 'heading', grid_width: 12 },
            { label: 'Clinical Presentation', type: 'textarea', placeholder: 'Concise summary of presenting complaints, duration, pre-hospital care, and indication for PICU admission', grid_width: 12 },

            { label: '4. HOSPITAL & PICU COURSE (BY SYSTEM)', type: 'heading', grid_width: 12 },
            { label: 'Airway & Respiratory', type: 'textarea', placeholder: 'Intubation/MV dates, NIV/HFNC support, O2 requirement, Chest imaging highlights', grid_width: 6 },
            { label: 'Cardiovascular', type: 'textarea', placeholder: 'Fluid resuscitation, Vasopressors/Inotropes used & weaned off dates, Echocardiogram findings', grid_width: 6 },
            { label: 'Neurology', type: 'textarea', placeholder: 'GCS trend, Sedation/analgesia weaning, Antiepileptic therapy, EEG / CT / MRI findings', grid_width: 6 },
            { label: 'Infectious Disease', type: 'textarea', placeholder: 'Significant cultures (Blood, Urine, ET aspirate), Antimicrobials with start/stop dates', grid_width: 6 },
            { label: 'Renal, Fluids & GI', type: 'textarea', placeholder: 'Urine output, AKI/RRT if any, Stress ulcer prophylaxis, Enteral/Parenteral nutrition', grid_width: 6 },
            { label: 'Procedures Performed', type: 'textarea', placeholder: 'Central venous line, Arterial line, Lumbar puncture, Intercostal drain — with dates', grid_width: 6 },

            { label: '5. KEY INVESTIGATIONS & CONDITION AT DISCHARGE', type: 'heading', grid_width: 12 },
            { label: 'Key Labs & Imaging', type: 'textarea', placeholder: 'Summary of abnormal/trending CBC, Electrolytes, RFT/LFT, ABG, Radiographs', grid_width: 6 },
            { label: 'Pending Reports at Discharge', type: 'textarea', placeholder: 'Pending cultures/tests and responsible follow-up team', grid_width: 6 },
            { label: 'Disposition', type: 'select', options: ['Discharged Home', 'Transferred to Pediatric Ward', 'Step-down Unit'], grid_width: 4 },
            { label: 'Vitals at Discharge', type: 'text', placeholder: 'HR: __ bpm | RR: __/min | BP: __/__ mmHg | SpO2: __% on RA | Temp: __°C', grid_width: 8 },
            { label: 'Physical Exam Summary', type: 'textarea', placeholder: 'Brief head-to-toe exam at discharge', grid_width: 12 },

            { label: '6. DISCHARGE INSTRUCTIONS & FOLLOW-UP', type: 'heading', grid_width: 12 },
            { label: 'Diet, Activity & Device Care', type: 'textarea', placeholder: 'Diet plan, school/activity timeline; Tracheostomy, NG/G-tube, or wound care if applicable', grid_width: 6 },
            { label: 'Follow-Up Appointments', type: 'textarea', placeholder: 'Primary Pediatrician within X days; Subspecialty clinics (Neurology/Cardiology/Pulmonology)', grid_width: 6 },

            { label: 'SEEK EMERGENCY MEDICAL CARE IMMEDIATELY IF ANY RED FLAGS OCCUR:', type: 'alert', tone: 'danger', default_value: 'Difficulty or fast breathing • Persistent high fever • Altered consciousness or excessive drowsiness • Inability to keep fluids down / signs of dehydration • Seizures • Redness, swelling, or discharge at surgical/line sites.', grid_width: 12 }
        ],
        default_medications: []
    },
    SURGERY: {
        template_name: 'GENERAL SURGERY / POST-OP DISCHARGE',
        document_title: 'DEPARTMENT OF SURGERY — DISCHARGE SUMMARY',
        header_subtitle: 'Department of General & Laparoscopic Surgery',
        layout_style: 'clinical_grid',
        signature_labels: ['Resident / Medical Officer', 'Operating Surgeon', 'Patient / Attendant Signature'],
        visible_sections: {
            final_diagnosis: true, clinical_findings: true, course_in_hospital: true,
            discharge_advice: true, discharge_condition: true, follow_up_date: true,
            medications: true, billing_summary: false, signatures: true
        },
        default_follow_up_days: 7,
        custom_fields_schema: [
            { label: 'OPERATIVE / PROCEDURE DETAILS', type: 'heading', grid_width: 12 },
            { label: 'Procedure / Surgery Performed', type: 'text', placeholder: 'Exact procedure name', grid_width: 8 },
            { label: 'Date of Surgery', type: 'date', grid_width: 4 },
            { label: 'Anesthesia Type & Operating Surgeon', type: 'text', placeholder: 'GA / SA / LA • Dr. Name', grid_width: 6 },
            { label: 'Histopathology / Biopsy Sent', type: 'text', placeholder: 'Sample sent / Pending date', grid_width: 6 },
            { label: 'Intra-Operative Findings & Notes', type: 'textarea', placeholder: 'Key surgical findings, drain placement, hemostasis, recovery', grid_width: 12 },
            { label: 'Wound & Suture Care', type: 'textarea', placeholder: 'Dressing schedule, suture/staple removal date, bathing advice', grid_width: 12 },
            { label: 'SURGICAL RED FLAGS — REPORT IMMEDIATELY IF:', type: 'alert', tone: 'danger', default_value: 'High-grade fever (>101°F) • Severe or worsening pain • Wound redness, swelling, foul-smelling pus or bleeding • Persistent vomiting or inability to pass stool/flatus.', grid_width: 12 }
        ],
        default_medications: []
    },
    CARDIOLOGY: {
        template_name: 'CARDIOLOGY DISCHARGE SUMMARY',
        document_title: 'DEPARTMENT OF CARDIOLOGY — DISCHARGE SUMMARY',
        header_subtitle: 'Department of Cardiology & Interventional Care',
        layout_style: 'clinical_grid',
        signature_labels: ['Senior Resident', 'Consultant Cardiologist', 'Patient / Attendant Signature'],
        visible_sections: {
            final_diagnosis: true, clinical_findings: true, course_in_hospital: true,
            discharge_advice: true, discharge_condition: true, follow_up_date: true,
            medications: true, billing_summary: false, signatures: true
        },
        default_follow_up_days: 7,
        custom_fields_schema: [
            { label: 'CARDIAC RISK FACTORS & VITALS AT DISCHARGE', type: 'heading', grid_width: 12 },
            { label: 'Risk Factors / Comorbidities', type: 'text', placeholder: 'DM, HTN, Dyslipidemia, Smoking, Family History', grid_width: 6 },
            { label: 'Discharge Vitals', type: 'text', placeholder: 'BP: __/__ mmHg | HR: __/min | SpO2: __%', grid_width: 6 },
            { label: 'CARDIAC INVESTIGATIONS & PROCEDURES', type: 'heading', grid_width: 12 },
            { label: 'Cardiac Summary Table', type: 'table', columns: ['Investigation / Procedure', 'Date', 'Key Findings'], preset_rows: ['ECG', '2D Echocardiography (LVEF %)', 'Troponin / Lipid / Renal Profile', 'CAG / PTCA / Procedure'], allow_add_rows: true, grid_width: 12 },
            { label: 'CARDIAC EMERGENCY WARNING:', type: 'alert', tone: 'danger', default_value: 'Chest pain/heaviness radiating to arm/jaw • Breathlessness • Palpitations or dizziness/syncope • Any unusual bleeding while on antiplatelets/anticoagulants.', grid_width: 12 }
        ],
        default_medications: []
    },
    OBG: {
        template_name: 'OBG / MATERNITY DISCHARGE SUMMARY',
        document_title: 'OBSTETRICS & GYNAECOLOGY — DISCHARGE SUMMARY',
        header_subtitle: 'Department of Obstetrics, Gynaecology & Maternity Care',
        layout_style: 'clinical_grid',
        signature_labels: ['Resident Doctor', 'Consultant Obstetrician / Gynaecologist', 'Patient / Attendant Signature'],
        visible_sections: {
            final_diagnosis: true, clinical_findings: true, course_in_hospital: true,
            discharge_advice: true, discharge_condition: true, follow_up_date: true,
            medications: true, billing_summary: false, signatures: true
        },
        default_follow_up_days: 7,
        custom_fields_schema: [
            { label: 'OBSTETRIC / DELIVERY SUMMARY', type: 'heading', grid_width: 12 },
            { label: 'Obstetric Formula / Parity', type: 'text', placeholder: 'G__ P__ L__ A__', grid_width: 4 },
            { label: 'Mode of Delivery / Procedure', type: 'select', options: ['Normal Vaginal Delivery (NVD)', 'Emergency LSCS', 'Elective LSCS', 'Gynaec Surgery', 'Conservative'], grid_width: 4 },
            { label: 'Date & Time of Delivery', type: 'text', placeholder: 'DD/MM/YYYY, HH:MM', grid_width: 4 },
            { label: 'Baby Details', type: 'table', columns: ['Baby #', 'Sex', 'Birth Weight (g)', 'APGAR (1/5 min)', 'Status / Immunizations'], preset_rows: ['Baby 1'], allow_add_rows: true, grid_width: 12 },
            { label: 'Post-Partum / Post-Op Advice', type: 'textarea', placeholder: 'Breastfeeding, perineal/wound hygiene, lochia watch, contraception & pelvic floor exercises', grid_width: 12 },
            { label: 'MATERNAL RED FLAGS — REPORT IMMEDIATELY:', type: 'alert', tone: 'danger', default_value: 'Heavy vaginal bleeding • High fever or foul-smelling discharge • Severe abdominal/wound pain or leg swelling • Severe headache or visual blurring.', grid_width: 12 }
        ],
        default_medications: []
    },
    ORTHO: {
        template_name: 'ORTHOPEDIC SURGERY DISCHARGE SUMMARY',
        document_title: 'DEPARTMENT OF ORTHOPEDICS — DISCHARGE SUMMARY',
        header_subtitle: 'Department of Orthopedics, Trauma & Joint Replacement',
        layout_style: 'clinical_grid',
        signature_labels: ['Resident Doctor', 'Consultant Orthopedic Surgeon', 'Patient / Relative Signature'],
        visible_sections: {
            final_diagnosis: true, clinical_findings: true, course_in_hospital: true,
            discharge_advice: true, discharge_condition: true, follow_up_date: true,
            medications: true, billing_summary: false, signatures: true
        },
        default_follow_up_days: 10,
        custom_fields_schema: [
            { label: 'INJURY, SURGERY & IMPLANT DETAILS', type: 'heading', grid_width: 12 },
            { label: 'Side & Site Involved', type: 'text', placeholder: 'Right / Left, Bone / Joint', grid_width: 4 },
            { label: 'Procedure & Date', type: 'text', placeholder: 'ORIF / TKR / THR / Arthroscopy — Date', grid_width: 8 },
            { label: 'Implant / Prosthesis Details', type: 'textarea', placeholder: 'Make, size, batch/serial number (if applicable)', grid_width: 12 },
            { label: 'REHABILITATION & WEIGHT BEARING PROTOCOL', type: 'heading', grid_width: 12 },
            { label: 'Weight Bearing Status', type: 'select', options: ['Non-Weight Bearing (NWB)', 'Toe-Touch Weight Bearing', 'Partial Weight Bearing', 'Full Weight Bearing'], grid_width: 4 },
            { label: 'Physiotherapy & Mobilization Plan', type: 'textarea', placeholder: 'ROM exercises, walker/brace use, DVT prophylaxis', grid_width: 8 }
        ],
        default_medications: []
    },
    MEDICINE: {
        template_name: 'GENERAL MEDICINE / ADULT ICU DISCHARGE',
        document_title: 'DEPARTMENT OF MEDICINE — DISCHARGE SUMMARY',
        header_subtitle: 'Department of Internal Medicine & Critical Care',
        layout_style: 'clinical_grid',
        signature_labels: ['Resident Medical Officer', 'Consultant Physician', 'Patient / Relative Signature'],
        visible_sections: {
            final_diagnosis: true, clinical_findings: true, course_in_hospital: true,
            discharge_advice: true, discharge_condition: true, follow_up_date: true,
            medications: true, billing_summary: false, signatures: true
        },
        default_follow_up_days: 7,
        custom_fields_schema: [
            { label: 'KEY INVESTIGATIONS SUMMARY', type: 'heading', grid_width: 12 },
            { label: 'Lab & Imaging Trends', type: 'table', columns: ['Investigation', 'At Admission', 'At Discharge'], preset_rows: ['Hemoglobin / TLC / Platelets', 'Blood Urea / Creatinine', 'LFT / Electrolytes', 'Imaging (X-Ray / CT / USG)'], allow_add_rows: true, grid_width: 12 },
            { label: 'Condition & Vitals at Discharge', type: 'text', placeholder: 'BP: __/__ mmHg | Pulse: __/min | SpO2: __% | Temp: __°F', grid_width: 12 }
        ],
        default_medications: []
    }
};

const PRESET_DEPT_KEYWORDS = {
    NICU: ['NICU', 'NEONAT', 'PAED', 'PEDIAT'],
    PICU: ['PICU', 'PAED', 'PEDIAT', 'CHILD'],
    CARDIOLOGY: ['CARDIO', 'HEART'],
    SURGERY: ['SURG', 'GENERAL SURG'],
    OBG: ['OBG', 'GYN', 'OBSTET', 'MATERN'],
    ORTHO: ['ORTHO'],
    MEDICINE: ['MEDICINE', 'INTERNAL', 'ICU', 'GENERAL MED']
};

function autoLinkDepartmentForPreset(key) {
    const deptSelect = document.getElementById('department_id');
    if (!deptSelect) return;
    const keywords = PRESET_DEPT_KEYWORDS[key] || [];
    let matchedVal = '';
    for (const opt of Array.from(deptSelect.options)) {
        if (!opt.value) continue;
        const txt = opt.textContent.trim().toUpperCase();
        if (keywords.some(kw => txt.includes(kw))) {
            matchedVal = opt.value;
            break;
        }
    }
    deptSelect.value = matchedVal;
    filterDoctorsByDepartment();
}

function applySelectedPreset() {
    const key = document.getElementById('presetSelector')?.value || '';
    if (!key || !SPECIALTY_PRESETS[key]) {
        Swal.fire({ icon: 'info', title: 'Choose a Preset', text: 'Please select a specialty preset from the dropdown first.' });
        return;
    }
    applyPresetObject(SPECIALTY_PRESETS[key]);
    autoLinkDepartmentForPreset(key);
    Swal.fire({ icon: 'success', title: key + ' Preset Loaded', text: 'Department linked automatically where matched. Review and click Save Template.', timer: 2000, showConfirmButton: false });
}

function loadTemplateForEdit(templateId, asDuplicate = false) {
    fetch('?ajax=get_template&template_id=' + encodeURIComponent(templateId))
        .then(r => r.json())
        .then(res => {
            if (!res.ok || !res.template) {
                Swal.fire('Error', res.message || 'Unable to load template.', 'error');
                return;
            }
            const t = res.template;
            applyPresetObject(t);
            document.getElementById('template_id').value = asDuplicate ? '0' : String(t.template_id);
            document.getElementById('template_name').value = asDuplicate ? (t.template_name + ' (COPY)') : t.template_name;
            document.getElementById('department_id').value = t.department_id ? String(t.department_id) : '';
            filterDoctorsByDepartment();
            document.getElementById('doctor_id').value = t.doctor_id ? String(t.doctor_id) : '';
            document.getElementById('status').checked = Number(t.status) === 1;

            document.getElementById('formTitle').innerHTML = asDuplicate
                ? '<i class="bi bi-files text-primary me-1"></i> Duplicate Discharge Template'
                : '<i class="bi bi-pencil-square text-primary me-1"></i> Edit Discharge Template';
            document.getElementById('btnSaveTemplate').innerHTML = asDuplicate
                ? '<i class="bi bi-save me-1"></i> Save as New Template'
                : '<i class="bi bi-check2-circle me-1"></i> Update Template';

            window.scrollTo({ top: 0, behavior: 'smooth' });
        })
        .catch(() => Swal.fire('Error', 'Failed to load template.', 'error'));
}

function openSmartImportModal() {
    bootstrap.Modal.getOrCreateInstance(document.getElementById('smartImportModal')).show();
}

function runSmartImport() {
    const raw = document.getElementById('smartImportText')?.value || '';
    const replace = Boolean(document.getElementById('smartImportReplace')?.checked);
    const lines = raw.split(/\r?\n/);
    if (!raw.trim()) {
        Swal.fire({ icon: 'warning', title: 'Empty Text', text: 'Paste a discharge format first.' });
        return;
    }

    if (replace) document.getElementById('customFieldRows').innerHTML = '';

    let i = 0;
    while (i < lines.length) {
        const line = lines[i].trim();
        i++;
        if (!line) continue;

        // Detect pipe or tab table (2+ rows containing delimiter)
        const delim = line.includes('|') ? '|' : (line.includes('\t') ? '\t' : '');
        if (delim && line.split(delim).filter(s => s.trim() !== '').length >= 2) {
            const cols = line.split(delim).map(s => s.trim()).filter(Boolean);
            const presetRows = [];
            while (i < lines.length && lines[i].includes(delim)) {
                const cells = lines[i].trim().split(delim).map(s => s.trim());
                if (cells[0]) presetRows.push(cells[0]);
                i++;
            }
            addCustomFieldRow({ type: 'table', label: 'DATA TABLE', columns: cols, preset_rows: presetRows, allow_add_rows: true, grid_width: 12 });
            continue;
        }

        // Detect Red Flag / Alert header line
        if (/^(return to emergency|seek emergency|red flags|warning signs)/i.test(line)) {
            let body = '';
            while (i < lines.length && lines[i].trim() !== '' && !/^\d+[\.\)]\s+/.test(lines[i].trim())) {
                body += (body ? ' ' : '') + lines[i].trim().replace(/^[•\-*]\s*/, '');
                i++;
            }
            addCustomFieldRow({ type: 'alert', label: line.replace(/:$/, ''), tone: 'danger', default_value: body, grid_width: 12 });
            continue;
        }

        // Detect heading (numbered "1. SOMETHING" or ALL CAPS heading without colon)
        const cleanHeading = line.replace(/^[•\-*]\s*/, '');
        const isNumberedHeading = /^\d+[\.\)]\s+/.test(cleanHeading) && !cleanHeading.includes(':');
        const isAllCapsHeading = cleanHeading.length >= 4 && cleanHeading === cleanHeading.toUpperCase() && /[A-Z]/.test(cleanHeading) && !cleanHeading.includes(':');
        if (isNumberedHeading || isAllCapsHeading) {
            addCustomFieldRow({ type: 'heading', label: cleanHeading, grid_width: 12 });
            continue;
        }

        // Detect "Label: Hint" bullet or key-value line
        const cleaned = line.replace(/^[•\-*\d\.\)\s]+/, '').trim();
        const colonIdx = cleaned.indexOf(':');
        if (colonIdx > 0 && colonIdx < 65) {
            const lbl = cleaned.slice(0, colonIdx).trim();
            const rest = cleaned.slice(colonIdx + 1).trim();
            const hint = rest.replace(/^\[|\]$/g, '').trim();
            const isDate = /date/i.test(lbl) && !/follow/i.test(lbl) && hint.length <= 20;
            const isLong = hint.length > 45 || /notes|course|details|history|exam|advice|diagnosis|findings|plan|schedule/i.test(lbl);
            addCustomFieldRow({
                type: isDate ? 'date' : (isLong ? 'textarea' : 'text'),
                label: lbl,
                placeholder: hint,
                grid_width: isLong ? 12 : 6
            });
        } else if (cleaned) {
            addCustomFieldRow({ type: 'textarea', label: cleaned.slice(0, 60), grid_width: 12 });
        }
    }

    bootstrap.Modal.getInstance(document.getElementById('smartImportModal'))?.hide();
    updateEmptyHints();
    Swal.fire({ icon: 'success', title: 'Format Converted', text: 'Review or tweak the generated blocks and click Save Template.', timer: 2000, showConfirmButton: false });
}

function openLivePreview() {
    const title = document.getElementById('document_title').value.trim() || 'CLINICAL DISCHARGE SUMMARY';
    const sub = document.getElementById('header_subtitle').value.trim();
    const blocks = collectBuilderSchema();
    const meds = collectBuilderMeds();
    const sigs = (document.getElementById('signature_labels_text').value || "DOCTOR'S SIGNATURE, PATIENT / RELATIVE SIGNATURE")
        .split(',').map(s => s.trim()).filter(Boolean);
    const footer = document.getElementById('footer_note').value.trim();

    let html = `<div class="pv-doc">
        <div class="pv-header">
            <h4 class="fw-bold mb-1" style="color:#173b67;">HOSPITAL NAME</h4>
            <div class="fw-bold text-uppercase" style="color:#263b55; font-size:13px;">${escHtml(title)}</div>
            ${sub ? `<div class="small text-muted">${escHtml(sub)}</div>` : ''}
        </div>
        <div class="row g-2 mb-2">`;

    blocks.forEach(b => {
        if (b.type === 'heading') {
            html += `<div class="col-12"><div class="pv-heading">${escHtml(b.label)}</div></div>`;
        } else if (b.type === 'table') {
            const cols = b.columns.length ? b.columns : ['Column 1', 'Column 2'];
            const rows = b.preset_rows.length ? b.preset_rows : ['Row 1'];
            html += `<div class="col-12 mt-1">
                ${b.label ? `<div class="small fw-bold mb-1">${escHtml(b.label)}</div>` : ''}
                <table class="table table-sm table-bordered mb-1" style="font-size:11px;">
                    <thead class="table-light"><tr>${cols.map(c => `<th>${escHtml(c)}</th>`).join('')}</tr></thead>
                    <tbody>${rows.map(r => `<tr><td class="fw-semibold">${escHtml(r)}</td>${cols.slice(1).map(() => `<td class="text-muted">[Enter value]</td>`).join('')}</tr>`).join('')}</tbody>
                </table>
            </div>`;
        } else if (b.type === 'alert') {
            html += `<div class="col-12"><div class="pv-alert-${escHtml(b.tone || 'danger')}"><strong>${escHtml(b.label)}</strong><div class="mt-1">${escHtml(b.default_value || '')}</div></div></div>`;
        } else {
            const colClass = Number(b.grid_width) === 12 ? 'col-12' : (Number(b.grid_width) === 4 ? 'col-4' : 'col-6');
            html += `<div class="${colClass}">
                <div class="border rounded p-2 bg-light-subtle h-100" style="font-size:11px;">
                    <div class="fw-bold text-secondary">${escHtml(b.label)}${b.required ? ' *' : ''}</div>
                    <div class="text-muted mt-1">${escHtml(b.default_value || b.placeholder || '[Input]')}</div>
                </div>
            </div>`;
        }
    });

    if (document.getElementById('sec_medications')?.checked) {
        html += `<div class="col-12 mt-2">
            <div class="pv-heading">DISCHARGE MEDICATIONS</div>
            <table class="table table-sm table-bordered mb-1" style="font-size:11px;">
                <thead class="table-light"><tr><th>Medication</th><th>Dose / Route</th><th>Frequency</th><th>Duration / Notes</th></tr></thead>
                <tbody>${meds.length ? meds.map(m => `<tr><td>${escHtml(m.name)}</td><td>${escHtml(m.dose)}</td><td>${escHtml(m.freq)}</td><td>${escHtml(m.duration)}</td></tr>`).join('') : '<tr><td colspan="4" class="text-muted text-center">Medications added during discharge</td></tr>'}</tbody>
            </table>
        </div>`;
    }

    html += `</div>`;
    if (footer) html += `<div class="border rounded p-2 bg-warning-subtle small mt-2"><strong>NOTE:</strong> ${escHtml(footer)}</div>`;
    if (document.getElementById('sec_signatures')?.checked && sigs.length) {
        html += `<div class="d-flex justify-content-between gap-4 mt-4 pt-3">${sigs.map(s => `<div class="flex-fill text-center"><hr class="mb-1"><span class="small fw-semibold">${escHtml(s)}</span></div>`).join('')}</div>`;
    }
    html += `</div>`;

    document.getElementById('livePreviewBody').innerHTML = html;
    bootstrap.Modal.getOrCreateInstance(document.getElementById('livePreviewModal')).show();
}

document.addEventListener('DOMContentLoaded', function () {
    updateEmptyHints();
    document.getElementById('templateSearch')?.addEventListener('keyup', function () {
        const q = this.value.trim().toUpperCase();
        document.querySelectorAll('#templateTable tbody tr').forEach(tr => {
            tr.style.display = tr.innerText.toUpperCase().includes(q) ? '' : 'none';
        });
    });
});
</script>

<?php require_once __DIR__ . '/layout_footer.php'; ?>
