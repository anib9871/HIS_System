<?php
// admin/billing_template_master.php
$page_title = "IPD Billing Templates";
require_once __DIR__ . '/../config/tenant_db.php';
require_once __DIR__ . '/../config/alerts.php';
require_once __DIR__ . '/../config/billing_template_helper.php';

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

$org_id    = (int)($_SESSION['org_id'] ?? 1);
$center_id = (int)($_SESSION['center_id'] ?? 1);
$user_id   = (int)($_SESSION['user_id'] ?? 0);

// Permission check (Hospital Admins or staff granted Billing / Billing Template access)
$sessionMenus = $_SESSION['menu_access'] ?? [];
if (is_string($sessionMenus)) {
    $sessionMenus = json_decode($sessionMenus, true) ?: [];
}
$isFullAdmin = !empty($_SESSION['is_admin']) && (int)$_SESSION['is_admin'] === 1;
$canManage = $isFullAdmin
    || in_array('ipd_bill_templates', $sessionMenus, true)
    || in_array('ipd_bill', $sessionMenus, true);
if (!isset($_SESSION['user_id']) || !$canManage) {
    http_response_code(403);
    exit('Access denied.');
}

try {
    his_ensure_billing_template_schema($tenant_pdo);
} catch (Throwable $e) {
    $_SESSION['swal_error'] = 'Billing template schema error: ' . $e->getMessage();
}

/* ==========================================================
   AJAX: FETCH SINGLE TEMPLATE
   ========================================================== */
if (isset($_GET['ajax']) && $_GET['ajax'] === 'get_template') {
    header('Content-Type: application/json; charset=utf-8');
    $tid = (int)($_GET['template_id'] ?? 0);
    try {
        $st = $tenant_pdo->prepare("
            SELECT *
            FROM billing_template_master
            WHERE template_id = ? AND org_id = ? AND (center_id = ? OR center_id = 0 OR center_id IS NULL)
            LIMIT 1
        ");
        $st->execute([$tid, $org_id, $center_id]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            echo json_encode(['ok' => false, 'message' => 'Billing template not found.']);
            exit;
        }
        echo json_encode(['ok' => true, 'template' => his_decode_billing_template($row)], JSON_UNESCAPED_UNICODE);
    } catch (Throwable $e) {
        echo json_encode(['ok' => false, 'message' => $e->getMessage()]);
    }
    exit;
}

/* ==========================================================
   POST: SAVE / TOGGLE / DELETE
   ========================================================== */
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action'])) {
    $action = (string)$_POST['action'];

    try {
        if ($action === 'save') {
            $template_id      = (int)($_POST['template_id'] ?? 0);
            $template_name    = strtoupper(trim((string)($_POST['template_name'] ?? '')));
            $bill_title       = strtoupper(trim((string)($_POST['bill_title'] ?? ''))) ?: 'FINAL IPD BILL & RECEIPT';
            $header_subtitle  = trim((string)($_POST['header_subtitle'] ?? ''));
            $room_category_id = !empty($_POST['room_category_id']) ? (int)$_POST['room_category_id'] : null;
            $department_id    = !empty($_POST['department_id']) ? (int)$_POST['department_id'] : null;
            $footer_note      = trim((string)($_POST['footer_note'] ?? ''));
            $status           = isset($_POST['status']) ? 1 : 0;

            if ($template_name === '') {
                throw new RuntimeException('Template Name is required.');
            }

            $postedOpts = (array)($_POST['bill_options'] ?? []);
            $options = [];
            foreach (array_keys(his_billing_default_options()) as $ok) {
                $options[$ok] = in_array($ok, $postedOpts, true);
            }
            $optionsJson = json_encode($options, JSON_UNESCAPED_UNICODE);

            $rawSig = trim((string)($_POST['signature_labels_text'] ?? ''));
            $sigArray = array_values(array_filter(array_map('trim', explode(',', $rawSig)), fn($v) => $v !== ''));
            if (empty($sigArray)) {
                $sigArray = ["PATIENT / RELATIVE SIGNATURE", "AUTHORIZED SIGNATORY"];
            }
            $sigJson = json_encode($sigArray, JSON_UNESCAPED_UNICODE);

            $rawItems = trim((string)($_POST['default_items_json'] ?? '[]'));
            $decodedItems = json_decode($rawItems, true);
            $cleanItems = [];
            if (is_array($decodedItems)) {
                foreach ($decodedItems as $it) {
                    if (!is_array($it)) continue;
                    $part = trim((string)($it['particulars'] ?? ''));
                    if ($part === '') continue;
                    $cleanItems[] = [
                        'particulars'  => $part,
                        'service_id'   => !empty($it['service_id']) ? (int)$it['service_id'] : null,
                        'default_qty'  => max(1, (int)($it['default_qty'] ?? 1)),
                        'use_stay_days'=> !empty($it['use_stay_days']),
                        'unit_label'   => trim((string)($it['unit_label'] ?? '')) ?: 'unit',
                        'default_rate' => max(0, round((float)($it['default_rate'] ?? 0), 2)),
                    ];
                }
            }
            $itemsJson = json_encode($cleanItems, JSON_UNESCAPED_UNICODE);

            if ($template_id > 0) {
                $stmt = $tenant_pdo->prepare("
                    UPDATE billing_template_master
                    SET template_name = ?,
                        bill_title = ?,
                        header_subtitle = ?,
                        room_category_id = ?,
                        department_id = ?,
                        options_json = ?,
                        default_items_json = ?,
                        signature_labels_json = ?,
                        footer_note = ?,
                        status = ?
                    WHERE template_id = ? AND org_id = ? AND (center_id = ? OR center_id = 0 OR center_id IS NULL)
                ");
                $stmt->execute([
                    $template_name, $bill_title, $header_subtitle, $room_category_id, $department_id,
                    $optionsJson, $itemsJson, $sigJson, $footer_note, $status,
                    $template_id, $org_id, $center_id
                ]);
                $_SESSION['swal_success'] = 'Billing template updated successfully.';
            } else {
                $stmt = $tenant_pdo->prepare("
                    INSERT INTO billing_template_master
                    (org_id, center_id, template_name, bill_title, header_subtitle, room_category_id, department_id,
                     options_json, default_items_json, signature_labels_json, footer_note, status, created_by)
                    VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
                ");
                $stmt->execute([
                    $org_id, $center_id, $template_name, $bill_title, $header_subtitle, $room_category_id, $department_id,
                    $optionsJson, $itemsJson, $sigJson, $footer_note, $status, $user_id ?: null
                ]);
                $_SESSION['swal_success'] = 'Billing template created successfully.';
            }

            header('Location: billing_template_master.php');
            exit;
        } elseif ($action === 'toggle') {
            $tid = (int)($_POST['template_id'] ?? 0);
            $newSt = ((int)($_POST['status'] ?? 0) === 1) ? 1 : 0;
            $tenant_pdo->prepare("
                UPDATE billing_template_master
                SET status = ?
                WHERE template_id = ? AND org_id = ? AND (center_id = ? OR center_id = 0 OR center_id IS NULL)
            ")->execute([$newSt, $tid, $org_id, $center_id]);
            $_SESSION['swal_success'] = 'Billing template status updated.';
            header('Location: billing_template_master.php');
            exit;
        } elseif ($action === 'delete') {
            $tid = (int)($_POST['template_id'] ?? 0);
            $tenant_pdo->prepare("
                DELETE FROM billing_template_master
                WHERE template_id = ? AND org_id = ? AND (center_id = ? OR center_id = 0 OR center_id IS NULL)
            ")->execute([$tid, $org_id, $center_id]);
            $_SESSION['swal_success'] = 'Billing template deleted.';
            header('Location: billing_template_master.php');
            exit;
        }
    } catch (Throwable $e) {
        $_SESSION['swal_error'] = $e->getMessage();
    }
}

/* ==========================================================
   LOAD MASTERS & EXISTING TEMPLATES
   ========================================================== */
$room_categories = [];
$departments = [];
$master_services = [];
$templates = [];

try {
    $st = $tenant_pdo->prepare("SELECT id, category_name FROM master_room_categories WHERE org_id = ? AND center_id = ? AND status = 1 ORDER BY category_name");
    $st->execute([$org_id, $center_id]);
    $room_categories = $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
} catch (Throwable $e) {}

try {
    $st = $tenant_pdo->prepare("SELECT id, dept_name FROM master_departments WHERE org_id = ? AND center_id = ? AND status = 1 ORDER BY dept_name");
    $st->execute([$org_id, $center_id]);
    $departments = $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
} catch (Throwable $e) {}

try {
    $st = $tenant_pdo->prepare("SELECT id, service_name FROM master_doctor_services WHERE org_id = ? AND status = 1 ORDER BY service_name");
    $st->execute([$org_id]);
    $master_services = $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
} catch (Throwable $e) {}

try {
    $st = $tenant_pdo->prepare("
        SELECT btm.*, rc.category_name, d.dept_name
        FROM billing_template_master btm
        LEFT JOIN master_room_categories rc ON rc.id = btm.room_category_id
        LEFT JOIN master_departments d ON d.id = btm.department_id
        WHERE btm.org_id = ? AND (btm.center_id = ? OR btm.center_id = 0 OR btm.center_id IS NULL)
        ORDER BY btm.template_id DESC
    ");
    $st->execute([$org_id, $center_id]);
    $templates = $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
} catch (Throwable $e) {}

require_once __DIR__ . '/layout_header.php';
?>

<style>
.bt-card { border: 0; border-radius: 10px; box-shadow: 0 2px 10px rgba(15, 23, 42, .06); }
.bt-section-box { border: 1px solid #e2e8f0; border-radius: 8px; padding: 12px; background: #f8fafc; }
.bt-section-title { font-size: 11px; font-weight: 800; color: #0f172a; letter-spacing: .4px; text-transform: uppercase; margin-bottom: 8px; }
.bt-item-row { border: 1px solid #cbd5e1; border-radius: 7px; padding: 8px 10px; background: #fff; margin-bottom: 8px; }
.bt-item-row .form-label { font-size: 10px; font-weight: 700; color: #475569; margin-bottom: 2px; }
</style>

<div class="container-fluid p-0">
    <div class="d-flex flex-wrap justify-content-between align-items-center mb-3 gap-2">
        <div>
            <h5 class="fw-bold text-dark mb-0"><i class="bi bi-receipt-cutoff text-primary me-2"></i>IPD Billing Templates & Packages</h5>
            <small class="text-muted">Configure ward-wise / department bill formats, line-item charges, units, TPA deductions, and invoice signatures.</small>
        </div>
        <div class="d-flex gap-2">
            <button type="button" class="btn btn-sm btn-outline-info fw-semibold" onclick="openBillPreview()">
                <i class="bi bi-eye me-1"></i> Preview Invoice
            </button>
            <a href="ipd_billing.php" class="btn btn-sm btn-outline-primary fw-semibold">
                <i class="bi bi-calculator me-1"></i> Open IPD Billing
            </a>
        </div>
    </div>

    <div class="row g-3">
        <!-- TEMPLATE DESIGNER FORM -->
        <div class="col-xl-8">
            <div class="card bt-card">
                <div class="card-header bg-white py-2 px-3 border-bottom d-flex flex-wrap justify-content-between align-items-center gap-2">
                    <span class="fw-bold text-dark small" id="formTitle">
                        <i class="bi bi-plus-circle text-primary me-1"></i> Create Billing Template
                    </span>
                    <div class="d-flex flex-wrap align-items-center gap-1">
                        <select id="billPresetSelector" class="form-select form-select-sm" style="width: 220px;">
                            <option value="">-- Load Ready Billing Preset --</option>
                            <option value="PRIVATE_WARD">Private Ward Standard Bill</option>
                            <option value="ICU_CARE">ICU / NICU / PICU Care Bill</option>
                            <option value="GENERAL_WARD">General Ward Bill</option>
                            <option value="SURGICAL_PKG">Surgical / OT Package Bill</option>
                        </select>
                        <button type="button" class="btn btn-sm btn-outline-primary fw-semibold" onclick="applyBillPreset()">Load Preset</button>
                        <button type="button" class="btn btn-sm btn-light border" onclick="resetBillTemplateForm()">New Blank</button>
                    </div>
                </div>
                <div class="card-body p-3">
                    <form method="POST" id="billTemplateForm" onsubmit="return prepareBillTemplateSubmit();">
                        <input type="hidden" name="action" value="save">
                        <input type="hidden" name="template_id" id="template_id" value="0">
                        <input type="hidden" name="default_items_json" id="default_items_json" value="[]">

                        <!-- BASIC SETTINGS -->
                        <div class="row g-2 mb-3">
                            <div class="col-md-5">
                                <label class="form-label small fw-bold">Template Name *</label>
                                <input type="text" name="template_name" id="template_name" class="form-control form-control-sm text-uppercase" required placeholder="E.G. PRIVATE WARD BILL TEMPLATE">
                            </div>
                            <div class="col-md-7">
                                <label class="form-label small fw-bold">Print Bill Heading</label>
                                <input type="text" name="bill_title" id="bill_title" class="form-control form-control-sm text-uppercase" value="FINAL IPD BILL & RECEIPT">
                            </div>
                            <div class="col-md-6">
                                <label class="form-label small fw-bold">Header Subtitle (Optional)</label>
                                <input type="text" name="header_subtitle" id="header_subtitle" class="form-control form-control-sm" placeholder="e.g. Inpatient Final Bill & Itemized Receipt | GST/Reg No.">
                            </div>
                            <div class="col-md-3">
                                <label class="form-label small fw-bold">Room Category Scope</label>
                                <select name="room_category_id" id="room_category_id" class="form-select form-select-sm">
                                    <option value="">-- Any Ward / Room --</option>
                                    <?php foreach ($room_categories as $rc): ?>
                                        <option value="<?= (int)$rc['id'] ?>"><?= htmlspecialchars($rc['category_name']) ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <div class="col-md-3">
                                <label class="form-label small fw-bold">Department Scope</label>
                                <select name="department_id" id="department_id" class="form-select form-select-sm">
                                    <option value="">-- Any Department --</option>
                                    <?php foreach ($departments as $d): ?>
                                        <option value="<?= (int)$d['id'] ?>"><?= htmlspecialchars($d['dept_name']) ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <div class="col-md-10">
                                <label class="form-label small fw-bold">Print Signature Boxes (Comma Separated)</label>
                                <input type="text" name="signature_labels_text" id="signature_labels_text" class="form-control form-control-sm" value="PATIENT / RELATIVE SIGNATURE, AUTHORIZED SIGNATORY">
                            </div>
                            <div class="col-md-2 d-flex align-items-end">
                                <div class="form-check form-switch mb-1">
                                    <input class="form-check-input" type="checkbox" name="status" id="status" checked>
                                    <label class="form-check-label small fw-semibold" for="status">Active</label>
                                </div>
                            </div>
                        </div>

                        <!-- BILL DISPLAY OPTIONS -->
                        <div class="bt-section-box mb-3">
                            <div class="bt-section-title"><i class="bi bi-sliders text-primary me-1"></i> Invoice Layout & Calculation Sections</div>
                            <div class="row g-2">
                                <div class="col-md-3 col-6">
                                    <div class="form-check"><input class="form-check-input opt-cb" type="checkbox" name="bill_options[]" value="show_serial_col" id="opt_serial" checked><label class="form-check-label small fw-semibold" for="opt_serial">Show # Serial Col</label></div>
                                </div>
                                <div class="col-md-3 col-6">
                                    <div class="form-check"><input class="form-check-input opt-cb" type="checkbox" name="bill_options[]" value="show_date_col" id="opt_date"><label class="form-check-label small fw-semibold" for="opt_date">Show Date Column</label></div>
                                </div>
                                <div class="col-md-3 col-6">
                                    <div class="form-check"><input class="form-check-input opt-cb" type="checkbox" name="bill_options[]" value="show_unit_label" id="opt_unit" checked><label class="form-check-label small fw-semibold" for="opt_unit">Show Unit (days/visits)</label></div>
                                </div>
                                <div class="col-md-3 col-6">
                                    <div class="form-check"><input class="form-check-input opt-cb" type="checkbox" name="bill_options[]" value="show_tpa_section" id="opt_tpa" checked><label class="form-check-label small fw-semibold" for="opt_tpa">Show TPA / Pre-Auth</label></div>
                                </div>
                                <div class="col-md-3 col-6">
                                    <div class="form-check"><input class="form-check-input opt-cb" type="checkbox" name="bill_options[]" value="show_discount" id="opt_disc" checked><label class="form-check-label small fw-semibold" for="opt_disc">Show Discount Row</label></div>
                                </div>
                                <div class="col-md-3 col-6">
                                    <div class="form-check"><input class="form-check-input opt-cb" type="checkbox" name="bill_options[]" value="show_advance" id="opt_adv" checked><label class="form-check-label small fw-semibold" for="opt_adv">Show Advance Deposit</label></div>
                                </div>
                                <div class="col-md-3 col-6">
                                    <div class="form-check"><input class="form-check-input opt-cb" type="checkbox" name="bill_options[]" value="show_signatures" id="opt_sig" checked><label class="form-check-label small fw-semibold" for="opt_sig">Show Print Signatures</label></div>
                                </div>
                            </div>
                        </div>

                        <!-- DEFAULT CHARGE LINE ITEMS -->
                        <div class="bt-section-box mb-3">
                            <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-2">
                                <div class="bt-section-title mb-0"><i class="bi bi-list-check text-primary me-1"></i> Standard Charge Schedule / Particulars</div>
                                <button type="button" class="btn btn-sm btn-outline-primary fw-bold" onclick="addChargeItemRow()">
                                    <i class="bi bi-plus-lg"></i> Add Charge Row
                                </button>
                            </div>
                            <div class="small text-muted mb-2">
                                Tip: Tick <strong>Stay Days</strong> on daily charges (Room Rent, Nursing, Diet, Rounds) so qty automatically equals the patient's admitted days when applied!
                            </div>
                            <div id="chargeRowsContainer"></div>
                            <div id="emptyChargeHint" class="text-center text-muted small py-3">No charge items added yet. Click <strong>Add Charge Row</strong> or load a preset.</div>
                        </div>

                        <!-- FOOTER NOTE -->
                        <div class="mb-3">
                            <label class="form-label small fw-bold">Bill Footer / Annexure Note (Optional)</label>
                            <input type="text" name="footer_note" id="footer_note" class="form-control form-control-sm" placeholder="e.g. Subject to local jurisdiction. Consumables & pharmacy breakups attached in annexure.">
                        </div>

                        <div class="d-flex justify-content-end gap-2 pt-2 border-top">
                            <button type="button" class="btn btn-sm btn-outline-info fw-semibold px-3" onclick="openBillPreview()"><i class="bi bi-eye me-1"></i> Preview</button>
                            <button type="button" class="btn btn-sm btn-light border px-3" onclick="resetBillTemplateForm()">Reset</button>
                            <button type="submit" class="btn btn-sm btn-primary fw-bold px-4" id="btnSaveTemplate">
                                <i class="bi bi-save me-1"></i> Save Template
                            </button>
                        </div>
                    </form>
                </div>
            </div>
        </div>

        <!-- SAVED BILLING TEMPLATES DIRECTORY -->
        <div class="col-xl-4">
            <div class="card bt-card">
                <div class="card-header bg-white py-2 px-3 border-bottom d-flex justify-content-between align-items-center">
                    <span class="fw-bold text-dark small"><i class="bi bi-folder2-open text-primary me-1"></i> Saved Billing Templates</span>
                    <span class="badge bg-light text-secondary border"><?= count($templates) ?> Templates</span>
                </div>
                <div class="card-body p-0">
                    <div class="p-2 border-bottom bg-light">
                        <input type="text" id="templateSearch" class="form-control form-control-sm" placeholder="Search template, ward category, dept...">
                    </div>
                    <div class="table-responsive" style="max-height: 75vh; overflow-y: auto;">
                        <table class="table table-hover align-middle mb-0 small" id="templateTable">
                            <thead class="table-light sticky-top">
                                <tr>
                                    <th class="ps-3">Template</th>
                                    <th>Scope</th>
                                    <th>Status</th>
                                    <th class="text-end pe-3">Actions</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php if (empty($templates)): ?>
                                    <tr><td colspan="4" class="text-center py-4 text-muted">No billing templates created yet.</td></tr>
                                <?php else: ?>
                                    <?php foreach ($templates as $t): ?>
                                        <?php
                                            $cnt = count(json_decode((string)($t['default_items_json'] ?? '[]'), true) ?: []);
                                            $isActive = (int)$t['status'] === 1;
                                        ?>
                                        <tr>
                                            <td class="ps-3">
                                                <div class="fw-bold text-dark"><?= htmlspecialchars($t['template_name']) ?></div>
                                                <div class="text-muted" style="font-size: 11px;"><?= $cnt ?> Charge Items</div>
                                            </td>
                                            <td>
                                                <?php if (!empty($t['category_name'])): ?>
                                                    <span class="badge bg-info-subtle text-dark border"><?= htmlspecialchars($t['category_name']) ?></span>
                                                <?php elseif (!empty($t['dept_name'])): ?>
                                                    <span class="badge bg-primary-subtle text-primary border"><?= htmlspecialchars($t['dept_name']) ?></span>
                                                <?php else: ?>
                                                    <span class="badge bg-light text-secondary border">General</span>
                                                <?php endif; ?>
                                            </td>
                                            <td>
                                                <form method="POST" class="m-0">
                                                    <input type="hidden" name="action" value="toggle">
                                                    <input type="hidden" name="template_id" value="<?= (int)$t['template_id'] ?>">
                                                    <input type="hidden" name="status" value="<?= $isActive ? 0 : 1 ?>">
                                                    <button type="submit" class="btn btn-sm py-0 px-2 <?= $isActive ? 'btn-outline-success' : 'btn-outline-secondary' ?>">
                                                        <?= $isActive ? 'Active' : 'Inactive' ?>
                                                    </button>
                                                </form>
                                            </td>
                                            <td class="text-end pe-3">
                                                <div class="d-inline-flex gap-1">
                                                    <button type="button" class="btn btn-sm btn-outline-primary py-0 px-2" onclick="loadTemplateForEdit(<?= (int)$t['template_id'] ?>, false)" title="Edit"><i class="bi bi-pencil"></i></button>
                                                    <button type="button" class="btn btn-sm btn-outline-secondary py-0 px-2" onclick="loadTemplateForEdit(<?= (int)$t['template_id'] ?>, true)" title="Duplicate"><i class="bi bi-files"></i></button>
                                                    <form method="POST" class="m-0" onsubmit="return confirm('Delete this billing template?');">
                                                        <input type="hidden" name="action" value="delete">
                                                        <input type="hidden" name="template_id" value="<?= (int)$t['template_id'] ?>">
                                                        <button type="submit" class="btn btn-sm btn-outline-danger py-0 px-2" title="Delete"><i class="bi bi-trash"></i></button>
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

<!-- LIVE BILL PREVIEW MODAL -->
<div class="modal fade" id="billPreviewModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-lg modal-dialog-scrollable">
        <div class="modal-content">
            <div class="modal-header py-2">
                <h6 class="modal-title fw-bold"><i class="bi bi-eye text-primary me-1"></i> Invoice Layout Preview (Sample 3-Day Stay)</h6>
                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body bg-light" id="billPreviewBody"></div>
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

const MASTER_SERVICES = <?= json_encode($master_services, JSON_UNESCAPED_UNICODE) ?>;

function escHtml(v) {
    return String(v ?? '').replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;');
}

function updateEmptyHint() {
    const cnt = document.querySelectorAll('#chargeRowsContainer .bt-item-row').length;
    document.getElementById('emptyChargeHint').classList.toggle('d-none', cnt > 0);
}

function moveChargeRow(btn, dir) {
    const row = btn.closest('.bt-item-row');
    if (!row) return;
    const p = row.parentElement;
    if (dir < 0 && row.previousElementSibling) p.insertBefore(row, row.previousElementSibling);
    else if (dir > 0 && row.nextElementSibling) p.insertBefore(row.nextElementSibling, row);
}

function addChargeItemRow(item = {}) {
    const wrap = document.getElementById('chargeRowsContainer');
    const row = document.createElement('div');
    row.className = 'bt-item-row';

    const svcOpts = `<option value="">-- Optional Master Link --</option>` + MASTER_SERVICES.map(s =>
        `<option value="${s.id}" ${Number(item.service_id) === Number(s.id) ? 'selected' : ''}>${escHtml(s.service_name)}</option>`
    ).join('');

    row.innerHTML = `
        <div class="row g-2 align-items-end">
            <div class="col-md-4">
                <label class="form-label">Particulars / Charge Description *</label>
                <input type="text" class="form-control form-control-sm item-particulars" value="${escHtml(item.particulars || '')}" placeholder="e.g. Private ward room rent (AC single room)">
            </div>
            <div class="col-md-2">
                <label class="form-label">Master Service</label>
                <select class="form-select form-select-sm item-service-id">${svcOpts}</select>
            </div>
            <div class="col-md-1">
                <label class="form-label">Qty</label>
                <input type="number" min="1" class="form-control form-control-sm item-qty" value="${Number(item.default_qty || 1)}">
            </div>
            <div class="col-md-2">
                <label class="form-label">Unit Label</label>
                <input type="text" class="form-control form-control-sm item-unit" value="${escHtml(item.unit_label || 'days')}" placeholder="days / visits / set">
            </div>
            <div class="col-md-1">
                <label class="form-label">Rate (₹)</label>
                <input type="number" min="0" step="0.01" class="form-control form-control-sm item-rate" value="${Number(item.default_rate || 0)}">
            </div>
            <div class="col-md-2 text-end">
                <div class="d-flex align-items-center justify-content-end gap-1">
                    <div class="form-check me-1" title="Auto multiply by admitted stay days">
                        <input type="checkbox" class="form-check-input item-stay-days" ${item.use_stay_days ? 'checked' : ''}>
                        <label class="form-check-label" style="font-size:10px;">Stay</label>
                    </div>
                    <div class="btn-group btn-group-sm">
                        <button type="button" class="btn btn-outline-secondary" onclick="moveChargeRow(this,-1)"><i class="bi bi-arrow-up"></i></button>
                        <button type="button" class="btn btn-outline-secondary" onclick="moveChargeRow(this,1)"><i class="bi bi-arrow-down"></i></button>
                        <button type="button" class="btn btn-outline-danger" onclick="this.closest('.bt-item-row').remove(); updateEmptyHint();"><i class="bi bi-trash"></i></button>
                    </div>
                </div>
            </div>
        </div>
    `;
    wrap.appendChild(row);
    updateEmptyHint();
}

function collectChargeItems() {
    const items = [];
    document.querySelectorAll('#chargeRowsContainer .bt-item-row').forEach(row => {
        const part = row.querySelector('.item-particulars')?.value.trim() || '';
        if (!part) return;
        items.push({
            particulars: part,
            service_id: Number(row.querySelector('.item-service-id')?.value || 0) || null,
            default_qty: Math.max(1, Number(row.querySelector('.item-qty')?.value || 1)),
            use_stay_days: Boolean(row.querySelector('.item-stay-days')?.checked),
            unit_label: row.querySelector('.item-unit')?.value.trim() || 'unit',
            default_rate: Math.max(0, Number(row.querySelector('.item-rate')?.value || 0))
        });
    });
    return items;
}

function prepareBillTemplateSubmit() {
    document.getElementById('default_items_json').value = JSON.stringify(collectChargeItems());
    return true;
}

function resetBillTemplateForm() {
    document.getElementById('billTemplateForm').reset();
    document.getElementById('template_id').value = '0';
    document.getElementById('bill_title').value = 'FINAL IPD BILL & RECEIPT';
    document.getElementById('signature_labels_text').value = 'PATIENT / RELATIVE SIGNATURE, AUTHORIZED SIGNATORY';
    document.querySelectorAll('.opt-cb').forEach(cb => {
        cb.checked = cb.value !== 'show_date_col';
    });
    document.getElementById('chargeRowsContainer').innerHTML = '';
    document.getElementById('formTitle').innerHTML = '<i class="bi bi-plus-circle text-primary me-1"></i> Create Billing Template';
    document.getElementById('btnSaveTemplate').innerHTML = '<i class="bi bi-save me-1"></i> Save Template';
    updateEmptyHint();
}

const BILL_PRESETS = {
    PRIVATE_WARD: {
        template_name: 'PRIVATE WARD BILL TEMPLATE',
        bill_title: 'PRIVATE WARD — FINAL IPD BILL & RECEIPT',
        header_subtitle: 'AC Single Private Room Inpatient Statement',
        signature_labels: ['PATIENT / RELATIVE SIGNATURE', 'BILLING EXECUTIVE', 'AUTHORIZED SIGNATORY'],
        options: { show_serial_col: true, show_date_col: false, show_unit_label: true, show_tpa_section: true, show_discount: true, show_advance: true, show_signatures: true },
        footer_note: 'Consumables & pharmacy detailed breakups enclosed in annexure.',
        default_items: [
            { particulars: 'Private ward room rent (AC single room)', default_qty: 1, use_stay_days: true, unit_label: 'days', default_rate: 4500 },
            { particulars: 'Nursing & attendant care charges', default_qty: 1, use_stay_days: true, unit_label: 'days', default_rate: 800 },
            { particulars: 'Daily consultant rounds', default_qty: 1, use_stay_days: true, unit_label: 'visits', default_rate: 1200 },
            { particulars: 'Diagnostics & lab (CBC, LFT/KFT, CRP, X-Ray)', default_qty: 1, use_stay_days: false, unit_label: 'set', default_rate: 2850 },
            { particulars: 'IV fluids, injections & consumables (see annexure)', default_qty: 1, use_stay_days: false, unit_label: 'lot', default_rate: 4200 },
            { particulars: 'Diet / meal charges (patient)', default_qty: 1, use_stay_days: true, unit_label: 'days', default_rate: 650 }
        ]
    },
    ICU_CARE: {
        template_name: 'ICU / CRITICAL CARE BILL TEMPLATE',
        bill_title: 'INTENSIVE CARE UNIT (ICU) — FINAL IPD BILL',
        header_subtitle: 'ICU / NICU / PICU Critical Care Billing Statement',
        signature_labels: ['PATIENT / GUARDIAN SIGNATURE', 'BILLING EXECUTIVE', 'MEDICAL SUPERINTENDENT'],
        options: { show_serial_col: true, show_date_col: true, show_unit_label: true, show_tpa_section: true, show_discount: true, show_advance: true, show_signatures: true },
        default_items: [
            { particulars: 'ICU bed & multipara monitoring charges', default_qty: 1, use_stay_days: true, unit_label: 'days', default_rate: 7500 },
            { particulars: 'Intensivist & specialist consultation', default_qty: 1, use_stay_days: true, unit_label: 'visits', default_rate: 1800 },
            { particulars: '1:1 Critical care nursing charges', default_qty: 1, use_stay_days: true, unit_label: 'days', default_rate: 1500 },
            { particulars: 'Ventilator / CPAP / HFNC support charges', default_qty: 1, use_stay_days: false, unit_label: 'days', default_rate: 3000 },
            { particulars: 'ABG, cultures & bedside diagnostics', default_qty: 1, use_stay_days: false, unit_label: 'set', default_rate: 3500 }
        ]
    },
    GENERAL_WARD: {
        template_name: 'GENERAL WARD BILL TEMPLATE',
        bill_title: 'GENERAL WARD — FINAL IPD BILL',
        header_subtitle: 'Standard Inpatient Billing Statement',
        signature_labels: ['PATIENT / RELATIVE SIGNATURE', 'AUTHORIZED SIGNATORY'],
        options: { show_serial_col: true, show_date_col: false, show_unit_label: true, show_tpa_section: true, show_discount: true, show_advance: true, show_signatures: true },
        default_items: [
            { particulars: 'General ward bed & linen charges', default_qty: 1, use_stay_days: true, unit_label: 'days', default_rate: 1200 },
            { particulars: 'Nursing care charges', default_qty: 1, use_stay_days: true, unit_label: 'days', default_rate: 400 },
            { particulars: 'Doctor ward visit charges', default_qty: 1, use_stay_days: true, unit_label: 'visits', default_rate: 600 },
            { particulars: 'Routine lab & diagnostics', default_qty: 1, use_stay_days: false, unit_label: 'set', default_rate: 1500 }
        ]
    },
    SURGICAL_PKG: {
        template_name: 'SURGICAL / OT PACKAGE BILL',
        bill_title: 'SURGICAL PACKAGE — FINAL IPD BILL',
        header_subtitle: 'Operation Theatre & Post-Op Care Summary',
        signature_labels: ['PATIENT / RELATIVE SIGNATURE', 'BILLING OFFICER', 'AUTHORIZED SIGNATORY'],
        options: { show_serial_col: true, show_date_col: false, show_unit_label: true, show_tpa_section: true, show_discount: true, show_advance: true, show_signatures: true },
        default_items: [
            { particulars: 'Operation theatre (OT) & equipment charges', default_qty: 1, use_stay_days: false, unit_label: 'pkg', default_rate: 15000 },
            { particulars: 'Surgeon & assistant surgeon fees', default_qty: 1, use_stay_days: false, unit_label: 'pkg', default_rate: 20000 },
            { particulars: 'Anesthetist & anesthesia gas charges', default_qty: 1, use_stay_days: false, unit_label: 'pkg', default_rate: 6500 },
            { particulars: 'Post-op room & nursing care', default_qty: 1, use_stay_days: true, unit_label: 'days', default_rate: 3500 },
            { particulars: 'OT consumables, sutures & pharmacy', default_qty: 1, use_stay_days: false, unit_label: 'lot', default_rate: 5500 }
        ]
    }
};

function applyPresetData(p) {
    document.getElementById('template_name').value = p.template_name || '';
    document.getElementById('bill_title').value = p.bill_title || 'FINAL IPD BILL & RECEIPT';
    document.getElementById('header_subtitle').value = p.header_subtitle || '';
    document.getElementById('signature_labels_text').value = (p.signature_labels || ['PATIENT / RELATIVE SIGNATURE', 'AUTHORIZED SIGNATORY']).join(', ');
    document.getElementById('footer_note').value = p.footer_note || '';
    const opts = p.options || {};
    document.querySelectorAll('.opt-cb').forEach(cb => {
        cb.checked = opts[cb.value] !== false;
    });
    document.getElementById('chargeRowsContainer').innerHTML = '';
    (p.default_items || []).forEach(addChargeItemRow);
    updateEmptyHint();
}

function applyBillPreset() {
    const key = document.getElementById('billPresetSelector')?.value || '';
    if (!key || !BILL_PRESETS[key]) {
        Swal.fire({ icon: 'info', title: 'Select Preset', text: 'Choose a billing preset first.' });
        return;
    }
    document.getElementById('template_id').value = '0';
    applyPresetData(BILL_PRESETS[key]);
    Swal.fire({ icon: 'success', title: 'Preset Loaded', text: 'Review rates/items and click Save Template.', timer: 1800, showConfirmButton: false });
}

function loadTemplateForEdit(tid, asDuplicate = false) {
    fetch('?ajax=get_template&template_id=' + encodeURIComponent(tid))
        .then(r => r.json())
        .then(res => {
            if (!res.ok || !res.template) {
                Swal.fire('Error', res.message || 'Unable to load billing template.', 'error');
                return;
            }
            const t = res.template;
            applyPresetData(t);
            document.getElementById('template_id').value = asDuplicate ? '0' : String(t.template_id);
            document.getElementById('template_name').value = asDuplicate ? (t.template_name + ' (COPY)') : t.template_name;
            document.getElementById('room_category_id').value = t.room_category_id ? String(t.room_category_id) : '';
            document.getElementById('department_id').value = t.department_id ? String(t.department_id) : '';
            document.getElementById('status').checked = Number(t.status) === 1;
            document.getElementById('formTitle').innerHTML = asDuplicate
                ? '<i class="bi bi-files text-primary me-1"></i> Duplicate Billing Template'
                : '<i class="bi bi-pencil-square text-primary me-1"></i> Edit Billing Template';
            document.getElementById('btnSaveTemplate').innerHTML = asDuplicate
                ? '<i class="bi bi-save me-1"></i> Save as New Template'
                : '<i class="bi bi-check2-circle me-1"></i> Update Template';
            window.scrollTo({ top: 0, behavior: 'smooth' });
        })
        .catch(() => Swal.fire('Error', 'Unable to load billing template.', 'error'));
}

function openBillPreview() {
    const title = document.getElementById('bill_title').value.trim() || 'FINAL IPD BILL & RECEIPT';
    const sub = document.getElementById('header_subtitle').value.trim();
    const showSerial = document.getElementById('opt_serial')?.checked;
    const showDate = document.getElementById('opt_date')?.checked;
    const showUnit = document.getElementById('opt_unit')?.checked;
    const showTpa = document.getElementById('opt_tpa')?.checked;
    const showDisc = document.getElementById('opt_disc')?.checked;
    const showAdv = document.getElementById('opt_adv')?.checked;
    const showSig = document.getElementById('opt_sig')?.checked;
    const footer = document.getElementById('footer_note').value.trim();
    const sigs = (document.getElementById('signature_labels_text').value || 'PATIENT / RELATIVE SIGNATURE, AUTHORIZED SIGNATORY').split(',').map(s => s.trim()).filter(Boolean);
    const items = collectChargeItems();

    let subTotal = 0;
    const sampleStay = 3;
    let rowsHtml = items.map((it, idx) => {
        const q = it.use_stay_days ? sampleStay : it.default_qty;
        const amt = q * it.default_rate;
        subTotal += amt;
        return `<tr>
            ${showSerial ? `<td>${idx + 1}</td>` : ''}
            ${showDate ? `<td>26-Dec-2026</td>` : ''}
            <td>${escHtml(it.particulars)}</td>
            <td class="text-end">${q}${showUnit ? ' ' + escHtml(it.unit_label) : ''}</td>
            <td class="text-end">${it.default_rate.toLocaleString('en-IN')}</td>
            <td class="text-end fw-bold">${amt.toLocaleString('en-IN')}</td>
        </tr>`;
    }).join('') || `<tr><td colspan="6" class="text-center text-muted">No charge rows added</td></tr>`;

    const sampleAdv = 10000;
    const balance = Math.max(0, subTotal - sampleAdv);
    const colSpan = 3 + (showSerial ? 1 : 0) + (showDate ? 1 : 0);

    let html = `<div class="bg-white border rounded p-4" style="font-family:Arial,sans-serif;">
        <div class="border-bottom pb-2 mb-3">
            <h5 class="fw-bold mb-0">HOSPITAL NAME</h5>
            <div class="fw-bold small text-secondary">${escHtml(title)}</div>
            ${sub ? `<div class="small text-muted">${escHtml(sub)}</div>` : ''}
        </div>
        <div class="small mb-3">
            <strong>Patient:</strong> Rajesh Verma (48/M) | <strong>UHID / IP No.:</strong> MAX-MAIN-2627-5 / IP-4092<br>
            <strong>Admission – Discharge:</strong> 23 Dec 2026 – 26 Dec 2026 (3 days)<br>
            <strong>Treating Consultant:</strong> Dr. A. K. Srivastava<br>
            ${showTpa ? `<strong>TPA / Insurer &amp; Policy:</strong> Star Health / POL-994812 (or Self-Pay)` : ''}
        </div>
        <table class="table table-sm small mb-0">
            <thead class="table-light"><tr>
                ${showSerial ? '<th>#</th>' : ''}
                ${showDate ? '<th>Date</th>' : ''}
                <th>Particulars</th>
                <th class="text-end">${showUnit ? 'Qty / Unit' : 'Qty'}</th>
                <th class="text-end">Rate (₹)</th>
                <th class="text-end">Amount (₹)</th>
            </tr></thead>
            <tbody>
                ${rowsHtml}
                <tr class="border-top"><td colspan="${colSpan}" class="text-end fw-bold">Subtotal</td><td class="text-end fw-bold">${subTotal.toLocaleString('en-IN')}</td></tr>
                ${showDisc ? `<tr><td colspan="${colSpan}" class="text-end">Less: Discount</td><td class="text-end">0</td></tr>` : ''}
                ${showAdv ? `<tr><td colspan="${colSpan}" class="text-end">Less: Advance Deposit</td><td class="text-end">-${sampleAdv.toLocaleString('en-IN')}</td></tr>` : ''}
                ${showTpa ? `<tr><td colspan="${colSpan}" class="text-end">Less: TPA Pre-Auth / Approved Amount</td><td class="text-end">0</td></tr>` : ''}
                <tr class="table-light border-top border-bottom"><td colspan="${colSpan}" class="text-end fw-bold">Balance Payable</td><td class="text-end fw-bold">${balance.toLocaleString('en-IN')}</td></tr>
            </tbody>
        </table>
        ${footer ? `<div class="small text-muted mt-3">${escHtml(footer)}</div>` : ''}
        ${showSig ? `<div class="d-flex justify-content-between gap-4 mt-5">${sigs.map(s => `<div class="flex-fill text-center"><hr class="mb-1"><span class="small fw-semibold">${escHtml(s)}</span></div>`).join('')}</div>` : ''}
    </div>`;

    document.getElementById('billPreviewBody').innerHTML = html;
    bootstrap.Modal.getOrCreateInstance(document.getElementById('billPreviewModal')).show();
}

document.addEventListener('DOMContentLoaded', function () {
    updateEmptyHint();
    document.getElementById('templateSearch')?.addEventListener('keyup', function () {
        const q = this.value.trim().toUpperCase();
        document.querySelectorAll('#templateTable tbody tr').forEach(tr => {
            tr.style.display = tr.innerText.toUpperCase().includes(q) ? '' : 'none';
        });
    });
});
</script>

<?php require_once __DIR__ . '/layout_footer.php'; ?>
