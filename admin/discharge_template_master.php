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

// Permission check (allow Hospital Admins or staff granted Discharge Summary / Template access)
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
   AJAX: FETCH SINGLE TEMPLATE FOR EDIT / CLONE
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

            // Validate & normalize custom fields schema
            $rawSchema = trim((string)($_POST['custom_fields_schema'] ?? '[]'));
            $decodedSchema = json_decode($rawSchema, true);
            if (!is_array($decodedSchema)) {
                $decodedSchema = [];
            }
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

                $ftype = in_array((string)($cf['type'] ?? 'text'), ['text', 'textarea', 'select', 'multiselect'], true)
                    ? (string)$cf['type']
                    : 'text';
                $fopts = is_array($cf['options'] ?? null)
                    ? array_values(array_filter(array_map(fn($o) => trim((string)$o), $cf['options']), fn($o) => $o !== ''))
                    : [];
                $width = in_array((int)($cf['grid_width'] ?? 6), [4, 6, 12], true) ? (int)$cf['grid_width'] : 6;

                $cleanSchema[] = [
                    'field_id'      => $fid,
                    'label'         => strtoupper($label),
                    'type'          => $ftype,
                    'options'       => $fopts,
                    'default_value' => trim((string)($cf['default_value'] ?? '')),
                    'required'      => !empty($cf['required']),
                    'grid_width'    => $width,
                ];
            }
            $schemaJson = json_encode($cleanSchema, JSON_UNESCAPED_UNICODE);

            // Validate & normalize default medications
            $rawMeds = trim((string)($_POST['default_medications_json'] ?? '[]'));
            $decodedMeds = json_decode($rawMeds, true);
            $cleanMeds = [];
            if (is_array($decodedMeds)) {
                foreach ($decodedMeds as $m) {
                    if (!is_array($m)) continue;
                    $mName = strtoupper(trim((string)($m['name'] ?? '')));
                    if ($mName === '') continue;
                    $cleanMeds[] = [
                        'name' => $mName,
                        'dose' => strtoupper(trim((string)($m['dose'] ?? ''))),
                        'freq' => strtoupper(trim((string)($m['freq'] ?? ''))),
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
                        default_final_diagnosis = ?,
                        default_clinical_findings = ?,
                        default_course_in_hospital = ?,
                        default_discharge_condition = ?,
                        default_discharge_advice = ?,
                        default_follow_up_days = ?,
                        visible_sections_json = ?,
                        custom_fields_schema = ?,
                        default_medications_json = ?,
                        footer_note = ?,
                        status = ?
                    WHERE template_id = ? AND org_id = ? AND (center_id = ? OR center_id = 0 OR center_id IS NULL)
                ");
                $stmt->execute([
                    $template_name, $department_id, $doctor_id, $document_title,
                    $default_diag, $default_find, $default_course, $default_cond,
                    $default_advice, $follow_up_days, $visibleJson, $schemaJson,
                    $medsJson, $footer_note, $status,
                    $template_id, $org_id, $center_id
                ]);
                $_SESSION['swal_success'] = "Discharge summary template updated successfully.";
            } else {
                $stmt = $tenant_pdo->prepare("
                    INSERT INTO discharge_template_master
                    (org_id, center_id, template_name, department_id, doctor_id, document_title,
                     default_final_diagnosis, default_clinical_findings, default_course_in_hospital,
                     default_discharge_condition, default_discharge_advice, default_follow_up_days,
                     visible_sections_json, custom_fields_schema, default_medications_json,
                     footer_note, status, created_by)
                    VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
                ");
                $stmt->execute([
                    $org_id, $center_id, $template_name, $department_id, $doctor_id, $document_title,
                    $default_diag, $default_find, $default_course,
                    $default_cond, $default_advice, $follow_up_days,
                    $visibleJson, $schemaJson, $medsJson,
                    $footer_note, $status, $user_id ?: null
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

try {
    $st = $tenant_pdo->prepare("SELECT medicine_name FROM master_medicines WHERE org_id = ? AND center_id = ? AND status = 1 ORDER BY medicine_name");
    $st->execute([$org_id, $center_id]);
    $medicines = $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
} catch (Throwable $e) {}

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
.dt-item-row { border: 1px solid #cbd5e1; border-radius: 7px; padding: 8px 10px; background: #fff; margin-bottom: 8px; }
.dt-item-row .form-label { font-size: 10px; font-weight: 700; color: #475569; margin-bottom: 2px; }
.preset-chip { font-size: 11px; font-weight: 600; }
</style>

<div class="container-fluid p-0">
    <div class="d-flex flex-wrap justify-content-between align-items-center mb-3 gap-2">
        <div>
            <h5 class="fw-bold text-dark mb-0"><i class="bi bi-layout-text-window-reverse text-primary me-2"></i>Discharge Summary Templates</h5>
            <small class="text-muted">Create custom discharge formats, toggle standard sections, add specialty fields, and pre-fill medications.</small>
        </div>
        <div class="d-flex gap-2">
            <a href="ipd_discharge_summary.php" class="btn btn-sm btn-outline-primary fw-semibold">
                <i class="bi bi-file-earmark-medical me-1"></i> Open Discharge Summary
            </a>
        </div>
    </div>

    <div class="row g-3">
        <!-- TEMPLATE BUILDER FORM -->
        <div class="col-xl-7">
            <div class="card dt-card">
                <div class="card-header bg-white py-2 px-3 border-bottom d-flex justify-content-between align-items-center">
                    <span class="fw-bold text-dark small" id="formTitle">
                        <i class="bi bi-plus-circle text-primary me-1"></i> Create Discharge Template
                    </span>
                    <button type="button" class="btn btn-sm btn-light border" onclick="resetTemplateForm()">New Template</button>
                </div>
                <div class="card-body p-3">
                    <form method="POST" id="dischargeTemplateForm" onsubmit="return prepareTemplateSubmit();">
                        <input type="hidden" name="action" value="save">
                        <input type="hidden" name="template_id" id="template_id" value="0">
                        <input type="hidden" name="custom_fields_schema" id="custom_fields_schema" value="[]">
                        <input type="hidden" name="default_medications_json" id="default_medications_json" value="[]">

                        <!-- BASIC MAPPING -->
                        <div class="row g-2 mb-3">
                            <div class="col-md-6">
                                <label class="form-label small fw-bold">Template Name *</label>
                                <input type="text" name="template_name" id="template_name" class="form-control form-control-sm text-uppercase" required placeholder="E.G. CARDIOLOGY DISCHARGE SUMMARY">
                            </div>
                            <div class="col-md-6">
                                <label class="form-label small fw-bold">Print Document Heading</label>
                                <input type="text" name="document_title" id="document_title" class="form-control form-control-sm text-uppercase" value="CLINICAL DISCHARGE SUMMARY" placeholder="CLINICAL DISCHARGE SUMMARY">
                            </div>
                            <div class="col-md-5">
                                <label class="form-label small fw-bold">Map to Department (Optional)</label>
                                <select name="department_id" id="department_id" class="form-select form-select-sm" onchange="filterDoctorsByDepartment()">
                                    <option value="">-- All Departments / General --</option>
                                    <?php foreach ($departments as $d): ?>
                                        <option value="<?= (int)$d['id'] ?>"><?= htmlspecialchars($d['dept_name']) ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <div class="col-md-5">
                                <label class="form-label small fw-bold">Map to Doctor (Optional)</label>
                                <select name="doctor_id" id="doctor_id" class="form-select form-select-sm">
                                    <option value="">-- Any Doctor --</option>
                                    <?php foreach ($doctors as $doc): ?>
                                        <option value="<?= (int)$doc['id'] ?>" data-dept="<?= (int)($doc['department_id'] ?? 0) ?>"><?= htmlspecialchars($doc['full_name']) ?></option>
                                    <?php endforeach; ?>
                                </select>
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
                                <div class="dt-section-title mb-0"><i class="bi bi-check2-square text-primary me-1"></i> Standard Sections to Include</div>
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

                        <!-- DEFAULT PRE-FILL TEXT -->
                        <div class="dt-section-box mb-3">
                            <div class="dt-section-title"><i class="bi bi-card-text text-primary me-1"></i> Pre-Filled Clinical Text (Optional)</div>
                            <div class="row g-2">
                                <div class="col-md-6">
                                    <label class="form-label small fw-semibold">Default Final Diagnosis</label>
                                    <textarea name="default_final_diagnosis" id="default_final_diagnosis" class="form-control form-control-sm" rows="2" placeholder="Optional default diagnosis..."></textarea>
                                </div>
                                <div class="col-md-6">
                                    <label class="form-label small fw-semibold">Default Clinical Findings (On Admission)</label>
                                    <textarea name="default_clinical_findings" id="default_clinical_findings" class="form-control form-control-sm" rows="2" placeholder="Presenting complaints, vitals outline..."></textarea>
                                </div>
                                <div class="col-md-12">
                                    <label class="form-label small fw-semibold">Default Course in Hospital</label>
                                    <textarea name="default_course_in_hospital" id="default_course_in_hospital" class="form-control form-control-sm" rows="2" placeholder="Standard hospital course / surgery / treatment outline..."></textarea>
                                </div>
                                <div class="col-md-6">
                                    <label class="form-label small fw-semibold">Default Discharge Advice / Diet</label>
                                    <textarea name="default_discharge_advice" id="default_discharge_advice" class="form-control form-control-sm" rows="2" placeholder="Diet, wound care, activity instructions..."></textarea>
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
                                    <input type="number" min="0" max="365" name="default_follow_up_days" id="default_follow_up_days" class="form-control form-control-sm" value="0" placeholder="e.g. 7">
                                </div>
                                <div class="col-md-12">
                                    <label class="form-label small fw-semibold">Print Footer / Emergency Note</label>
                                    <input type="text" name="footer_note" id="footer_note" class="form-control form-control-sm" placeholder="e.g. Report to Emergency immediately if high fever, severe pain, or bleeding occurs.">
                                </div>
                            </div>
                        </div>

                        <!-- CUSTOM DYNAMIC FIELDS / SECTIONS -->
                        <div class="dt-section-box mb-3">
                            <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-2">
                                <div class="dt-section-title mb-0"><i class="bi bi-sliders text-primary me-1"></i> Custom Discharge Fields / Sections</div>
                                <button type="button" class="btn btn-sm btn-outline-primary fw-bold" onclick="addCustomFieldRow()">
                                    <i class="bi bi-plus-lg"></i> Add Custom Field
                                </button>
                            </div>
                            <div class="d-flex flex-wrap gap-1 mb-2">
                                <span class="small text-muted me-1 align-self-center">Quick Presets:</span>
                                <button type="button" class="btn btn-outline-secondary btn-sm py-0 px-2 preset-chip" onclick="addPresetField('OPERATIVE / PROCEDURE NOTES', 'textarea', 12)">+ Operative Notes</button>
                                <button type="button" class="btn btn-outline-secondary btn-sm py-0 px-2 preset-chip" onclick="addPresetField('SURGERY / PROCEDURE DATE', 'text', 6)">+ Surgery Date</button>
                                <button type="button" class="btn btn-outline-secondary btn-sm py-0 px-2 preset-chip" onclick="addPresetField('KEY INVESTIGATIONS SUMMARY', 'textarea', 12)">+ Investigations Summary</button>
                                <button type="button" class="btn btn-outline-secondary btn-sm py-0 px-2 preset-chip" onclick="addPresetField('CONDITION AT DISCHARGE', 'select', 6, ['AFEBIRILE & VITALS STABLE', 'WOUND CLEAN & DRY', 'IMPROVED'])">+ Condition Note</button>
                            </div>
                            <div id="customFieldRows"></div>
                            <div id="emptyCustomFieldsHint" class="text-center text-muted small py-2">No custom fields added yet. Use presets or click "Add Custom Field".</div>
                        </div>

                        <!-- DEFAULT MEDICATIONS -->
                        <div class="dt-section-box mb-3">
                            <div class="d-flex justify-content-between align-items-center mb-2">
                                <div class="dt-section-title mb-0"><i class="bi bi-capsule text-primary me-1"></i> Default Take-Home Medications</div>
                                <button type="button" class="btn btn-sm btn-outline-primary fw-bold" onclick="addMedRow()">
                                    <i class="bi bi-plus-lg"></i> Add Medicine
                                </button>
                            </div>
                            <datalist id="templateMedMasterList">
                                <?php foreach ($medicines as $m): ?>
                                    <option value="<?= htmlspecialchars($m['medicine_name'], ENT_QUOTES) ?>"></option>
                                <?php endforeach; ?>
                            </datalist>
                            <div id="medRowsContainer"></div>
                            <div id="emptyMedHint" class="text-center text-muted small py-2">No default medications added.</div>
                        </div>

                        <div class="d-flex justify-content-end gap-2 pt-2 border-top">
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
        <div class="col-xl-5">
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
                                                    <?= $cfCount ?> Custom Fields | <?= $medCount ?> Meds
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

function addCustomFieldRow(field = {}) {
    const wrap = document.getElementById('customFieldRows');
    const row = document.createElement('div');
    row.className = 'dt-item-row custom-field-row';
    const type = field.type || 'text';
    const optionsEnabled = ['select', 'multiselect'].includes(type);
    const optsText = Array.isArray(field.options) ? field.options.join(', ') : '';

    row.innerHTML = `
        <input type="hidden" class="cf-id" value="${escHtml(field.field_id || '')}">
        <div class="row g-2 align-items-end">
            <div class="col-md-3">
                <label class="form-label">Field Label *</label>
                <input type="text" class="form-control form-control-sm cf-label text-uppercase" value="${escHtml(field.label || '')}" placeholder="e.g. Operative Notes">
            </div>
            <div class="col-md-2">
                <label class="form-label">Type</label>
                <select class="form-select form-select-sm cf-type" onchange="toggleCfOptions(this)">
                    <option value="text" ${type === 'text' ? 'selected' : ''}>Short Text</option>
                    <option value="textarea" ${type === 'textarea' ? 'selected' : ''}>Long Text</option>
                    <option value="select" ${type === 'select' ? 'selected' : ''}>Dropdown</option>
                    <option value="multiselect" ${type === 'multiselect' ? 'selected' : ''}>Multi-Select</option>
                </select>
            </div>
            <div class="col-md-3">
                <label class="form-label">Options (Comma separated)</label>
                <input type="text" class="form-control form-control-sm cf-options" value="${escHtml(optsText)}" placeholder="Opt 1, Opt 2" ${optionsEnabled ? '' : 'disabled'}>
            </div>
            <div class="col-md-2">
                <label class="form-label">Default Value</label>
                <input type="text" class="form-control form-control-sm cf-default" value="${escHtml(field.default_value || '')}" placeholder="Pre-fill">
            </div>
            <div class="col-md-2">
                <div class="d-flex align-items-end gap-1">
                    <div class="flex-grow-1">
                        <label class="form-label">Width</label>
                        <select class="form-select form-select-sm cf-width">
                            <option value="4" ${Number(field.grid_width) === 4 ? 'selected' : ''}>1/3</option>
                            <option value="6" ${Number(field.grid_width || 6) === 6 ? 'selected' : ''}>1/2</option>
                            <option value="12" ${Number(field.grid_width) === 12 ? 'selected' : ''}>Full</option>
                        </select>
                    </div>
                    <div class="text-center px-1" title="Required">
                        <label class="form-label d-block">Req</label>
                        <input type="checkbox" class="form-check-input cf-req" ${field.required ? 'checked' : ''}>
                    </div>
                    <button type="button" class="btn btn-sm btn-outline-danger py-1 px-2" onclick="this.closest('.custom-field-row').remove(); updateEmptyHints();" title="Remove">
                        <i class="bi bi-trash"></i>
                    </button>
                </div>
            </div>
        </div>
    `;
    wrap.appendChild(row);
    updateEmptyHints();
}

function addPresetField(label, type, width = 6, options = []) {
    addCustomFieldRow({ label, type, grid_width: width, options });
}

function toggleCfOptions(selectEl) {
    const optInput = selectEl.closest('.row').querySelector('.cf-options');
    if (optInput) {
        optInput.disabled = !['select', 'multiselect'].includes(selectEl.value);
    }
}

function addMedRow(med = {}) {
    const wrap = document.getElementById('medRowsContainer');
    const row = document.createElement('div');
    row.className = 'dt-item-row med-template-row';
    row.innerHTML = `
        <div class="row g-2 align-items-end">
            <div class="col-md-5">
                <label class="form-label">Medicine Name *</label>
                <input type="text" list="templateMedMasterList" class="form-control form-control-sm med-name text-uppercase" value="${escHtml(med.name || '')}" placeholder="Search or enter medicine">
            </div>
            <div class="col-md-3">
                <label class="form-label">Dose</label>
                <input type="text" class="form-control form-control-sm med-dose text-uppercase" value="${escHtml(med.dose || '')}" placeholder="e.g. 500 MG / 1 TAB">
            </div>
            <div class="col-md-3">
                <label class="form-label">Frequency</label>
                <input type="text" class="form-control form-control-sm med-freq text-uppercase" value="${escHtml(med.freq || '')}" placeholder="e.g. 1-0-1 X 5 DAYS">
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

function prepareTemplateSubmit() {
    const customFields = [];
    document.querySelectorAll('#customFieldRows .custom-field-row').forEach(row => {
        const label = row.querySelector('.cf-label')?.value.trim() || '';
        if (!label) return;
        const type = row.querySelector('.cf-type')?.value || 'text';
        const rawOpts = row.querySelector('.cf-options')?.value || '';
        const options = ['select', 'multiselect'].includes(type)
            ? rawOpts.split(',').map(v => v.trim()).filter(Boolean)
            : [];
        customFields.push({
            field_id: row.querySelector('.cf-id')?.value.trim() || '',
            label: label.toUpperCase(),
            type,
            options,
            default_value: row.querySelector('.cf-default')?.value.trim() || '',
            required: Boolean(row.querySelector('.cf-req')?.checked),
            grid_width: Number(row.querySelector('.cf-width')?.value || 6)
        });
    });
    document.getElementById('custom_fields_schema').value = JSON.stringify(customFields);

    const meds = [];
    document.querySelectorAll('#medRowsContainer .med-template-row').forEach(row => {
        const name = row.querySelector('.med-name')?.value.trim().toUpperCase() || '';
        if (!name) return;
        meds.push({
            name,
            dose: row.querySelector('.med-dose')?.value.trim().toUpperCase() || '',
            freq: row.querySelector('.med-freq')?.value.trim().toUpperCase() || ''
        });
    });
    document.getElementById('default_medications_json').value = JSON.stringify(meds);
    return true;
}

function resetTemplateForm() {
    document.getElementById('dischargeTemplateForm').reset();
    document.getElementById('template_id').value = '0';
    document.getElementById('document_title').value = 'CLINICAL DISCHARGE SUMMARY';
    document.getElementById('formTitle').innerHTML = '<i class="bi bi-plus-circle text-primary me-1"></i> Create Discharge Template';
    document.getElementById('btnSaveTemplate').innerHTML = '<i class="bi bi-save me-1"></i> Save Template';
    toggleAllSections(true);
    document.getElementById('customFieldRows').innerHTML = '';
    document.getElementById('medRowsContainer').innerHTML = '';
    filterDoctorsByDepartment();
    updateEmptyHints();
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
            document.getElementById('template_id').value = asDuplicate ? '0' : String(t.template_id);
            document.getElementById('template_name').value = asDuplicate ? (t.template_name + ' (COPY)') : t.template_name;
            document.getElementById('document_title').value = t.document_title || 'CLINICAL DISCHARGE SUMMARY';
            document.getElementById('department_id').value = t.department_id ? String(t.department_id) : '';
            filterDoctorsByDepartment();
            document.getElementById('doctor_id').value = t.doctor_id ? String(t.doctor_id) : '';
            document.getElementById('default_final_diagnosis').value = t.default_final_diagnosis || '';
            document.getElementById('default_clinical_findings').value = t.default_clinical_findings || '';
            document.getElementById('default_course_in_hospital').value = t.default_course_in_hospital || '';
            document.getElementById('default_discharge_condition').value = t.default_discharge_condition || 'Stable/Cured';
            document.getElementById('default_discharge_advice').value = t.default_discharge_advice || '';
            document.getElementById('default_follow_up_days').value = String(t.default_follow_up_days || 0);
            document.getElementById('footer_note').value = t.footer_note || '';
            document.getElementById('status').checked = Number(t.status) === 1;

            const vis = t.visible_sections || {};
            document.querySelectorAll('.sec-toggle').forEach(cb => {
                cb.checked = vis[cb.value] !== false;
            });

            document.getElementById('customFieldRows').innerHTML = '';
            (Array.isArray(t.custom_fields_schema) ? t.custom_fields_schema : []).forEach(addCustomFieldRow);

            document.getElementById('medRowsContainer').innerHTML = '';
            (Array.isArray(t.default_medications) ? t.default_medications : []).forEach(addMedRow);

            updateEmptyHints();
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
