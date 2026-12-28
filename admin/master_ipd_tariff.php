<?php
// admin/master_ipd_tariff.php
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

$page_title = "IPD Charge & Tariff Master";
require_once __DIR__ . '/../config/tenant_db.php';
require_once __DIR__ . '/../config/alerts.php';
require_once __DIR__ . '/../config/audit_helper.php';
require_once __DIR__ . '/../config/ipd_billing_helper.php';

$org_id    = (int)($_SESSION['org_id'] ?? 1);
$center_id = (int)($_SESSION['center_id'] ?? 1);
$user_id   = (int)($_SESSION['user_id'] ?? 1);

try {
    his_ensure_ipd_financial_schema($tenant_pdo);
} catch (Throwable $e) {
    $err = $e->getMessage();
}

$chargeHeads = his_ipd_charge_heads();

/* ==========================================================
   POST ACTIONS: CHARGE ITEM MASTER & TARIFF MATRIX
   ========================================================== */
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = (string)($_POST['tariff_action'] ?? '');

    // 1. Load common IPD hospital charge presets cleanly
    if ($action === 'load_presets') {
        $presets = [
            ['ROOM', 'BED RENT', 'day', 1500.00],
            ['NURSING', 'NURSING CARE CHARGES', 'day', 500.00],
            ['OXYGEN', 'OXYGEN (O2) CHARGES', 'hour', 150.00],
            ['MONITOR', 'MULTIPARA MONITOR CHARGES', 'day', 800.00],
            ['MONITOR', 'VENTILATOR CHARGES', 'day', 3500.00],
            ['CONSUMABLES', 'DRESSING & CONSUMABLES', 'unit', 300.00],
            ['PROCEDURE', 'NEBULIZATION', 'unit', 150.00],
        ];
        try {
            $ins = $tenant_pdo->prepare("
                INSERT IGNORE INTO ipd_charge_master (org_id, center_id, charge_head, charge_name, unit_label, default_rate, status, created_by)
                VALUES (?, ?, ?, ?, ?, ?, 1, ?)
            ");
            $added = 0;
            foreach ($presets as [$head, $name, $unit, $rate]) {
                $ins->execute([$org_id, $center_id, $head, $name, $unit, $rate, $user_id]);
                if ($ins->rowCount() > 0) {
                    $added++;
                }
            }
            $_SESSION['swal_success'] = $added > 0
                ? ($added . ' common IPD charge presets loaded.')
                : 'All common presets are already present.';
            header('Location: master_ipd_tariff.php');
            exit;
        } catch (Throwable $e) {
            $err = 'Preset load failed: ' . $e->getMessage();
        }
    }

    // 2. Save / Update Charge Item
    if ($action === 'save_charge_item') {
        $editChargeId = (int)($_POST['edit_charge_id'] ?? 0);
        $head         = strtoupper(trim((string)($_POST['charge_head'] ?? 'MANUAL')));
        if (!isset($chargeHeads[$head])) {
            $head = 'MANUAL';
        }
        $name         = strtoupper(trim((string)($_POST['charge_name'] ?? '')));
        $unit         = strtolower(trim((string)($_POST['unit_label'] ?? 'day'))) ?: 'day';
        $defaultRate  = max(0.0, round((float)($_POST['default_rate'] ?? 0), 2));
        $status       = isset($_POST['charge_status']) ? 1 : 0;

        if ($name === '') {
            $err = 'Charge Name is required.';
        } else {
            try {
                if ($editChargeId > 0) {
                    $tenant_pdo->prepare("
                        UPDATE ipd_charge_master
                        SET charge_head = ?, charge_name = ?, unit_label = ?, default_rate = ?, status = ?
                        WHERE charge_id = ? AND org_id = ? AND center_id = ?
                    ")->execute([$head, $name, $unit, $defaultRate, $status, $editChargeId, $org_id, $center_id]);
                    $_SESSION['swal_success'] = 'IPD charge item updated successfully.';
                } else {
                    $tenant_pdo->prepare("
                        INSERT INTO ipd_charge_master (org_id, center_id, charge_head, charge_name, unit_label, default_rate, status, created_by)
                        VALUES (?, ?, ?, ?, ?, ?, ?, ?)
                    ")->execute([$org_id, $center_id, $head, $name, $unit, $defaultRate, $status, $user_id]);
                    $_SESSION['swal_success'] = 'IPD charge item added successfully.';
                }
                header('Location: master_ipd_tariff.php');
                exit;
            } catch (Throwable $e) {
                $err = 'Could not save charge item: ' . $e->getMessage();
            }
        }
    }

    // 3. Save / Update Rate Tariff Rule (Ward / Patient Category / Insurance)
    if ($action === 'save_tariff_rule') {
        $editTariffId = (int)($_POST['edit_tariff_id'] ?? 0);
        $chargeId     = (int)($_POST['charge_id'] ?? 0);
        $roomCatId    = !empty($_POST['room_category_id']) ? (int)$_POST['room_category_id'] : null;
        $catId        = !empty($_POST['category_id']) ? (int)$_POST['category_id'] : null;
        $insId        = !empty($_POST['insurance_id']) ? (int)$_POST['insurance_id'] : null;
        $rate         = max(0.0, round((float)($_POST['rate'] ?? 0), 2));
        $status       = isset($_POST['tariff_status']) ? 1 : 0;

        if ($chargeId <= 0) {
            $err = 'Please select an IPD Charge Item.';
        } else {
            try {
                if ($editTariffId > 0) {
                    $tenant_pdo->prepare("
                        UPDATE ipd_charge_tariff_master
                        SET charge_id = ?, room_category_id = ?, category_id = ?, insurance_id = ?, rate = ?, status = ?
                        WHERE tariff_id = ? AND org_id = ? AND center_id = ?
                    ")->execute([$chargeId, $roomCatId, $catId, $insId, $rate, $status, $editTariffId, $org_id, $center_id]);
                    $_SESSION['swal_success'] = 'Tariff rate updated successfully.';
                } else {
                    $dup = $tenant_pdo->prepare("
                        SELECT tariff_id FROM ipd_charge_tariff_master
                        WHERE org_id = ? AND center_id = ? AND charge_id = ?
                          AND COALESCE(room_category_id, 0) = ?
                          AND COALESCE(category_id, 0) = ?
                          AND COALESCE(insurance_id, 0) = ?
                        LIMIT 1
                    ");
                    $dup->execute([$org_id, $center_id, $chargeId, (int)($roomCatId ?? 0), (int)($catId ?? 0), (int)($insId ?? 0)]);
                    $existingId = (int)$dup->fetchColumn();
                    if ($existingId > 0) {
                        $tenant_pdo->prepare("UPDATE ipd_charge_tariff_master SET rate = ?, status = ? WHERE tariff_id = ?")
                            ->execute([$rate, $status, $existingId]);
                        $_SESSION['swal_success'] = 'Existing matching tariff rate updated.';
                    } else {
                        $tenant_pdo->prepare("
                            INSERT INTO ipd_charge_tariff_master (org_id, center_id, charge_id, room_category_id, category_id, insurance_id, rate, status, created_by)
                            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)
                        ")->execute([$org_id, $center_id, $chargeId, $roomCatId, $catId, $insId, $rate, $status, $user_id]);
                        $_SESSION['swal_success'] = 'Tariff rate added successfully.';
                    }
                }
                header('Location: master_ipd_tariff.php');
                exit;
            } catch (Throwable $e) {
                $err = 'Could not save tariff rule: ' . $e->getMessage();
            }
        }
    }

    // 4. Delete Tariff Rule
    if ($action === 'delete_tariff_rule') {
        $tid = (int)($_POST['tariff_id'] ?? 0);
        try {
            $tenant_pdo->prepare("DELETE FROM ipd_charge_tariff_master WHERE tariff_id = ? AND org_id = ? AND center_id = ?")
                ->execute([$tid, $org_id, $center_id]);
            $_SESSION['swal_success'] = 'Tariff rule deleted.';
            header('Location: master_ipd_tariff.php');
            exit;
        } catch (Throwable $e) {
            $err = 'Delete failed: ' . $e->getMessage();
        }
    }
}

/* ==========================================================
   FETCH DROPDOWNS & LISTS
   ========================================================== */
$chargeItems = [];
try {
    $st = $tenant_pdo->prepare("SELECT * FROM ipd_charge_master WHERE org_id = ? AND center_id = ? ORDER BY charge_head ASC, charge_name ASC");
    $st->execute([$org_id, $center_id]);
    $chargeItems = $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
} catch (Throwable $e) {}

$roomCategories = [];
try {
    $st = $tenant_pdo->prepare("SELECT id, category_name FROM master_room_categories WHERE org_id = ? AND status = 1 ORDER BY category_name ASC");
    $st->execute([$org_id]);
    $roomCategories = $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
} catch (Throwable $e) {}

$patientCategories = [];
try {
    $st = $tenant_pdo->prepare("SELECT id, category_name FROM master_categories WHERE org_id = ? AND status = 1 ORDER BY category_name ASC");
    $st->execute([$org_id]);
    $patientCategories = $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
} catch (Throwable $e) {}

$insurances = [];
try {
    $st = $tenant_pdo->prepare("SELECT id, insurance_name, category_id FROM insurance WHERE org_id = ? AND status = 1 ORDER BY insurance_name ASC");
    $st->execute([$org_id]);
    $insurances = $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
} catch (Throwable $e) {}

$tariffs = [];
try {
    $st = $tenant_pdo->prepare("
        SELECT t.*, m.charge_head, m.charge_name, m.unit_label,
               rc.category_name AS room_cat_name,
               pc.category_name AS patient_cat_name,
               ins.insurance_name
        FROM ipd_charge_tariff_master t
        JOIN ipd_charge_master m ON m.charge_id = t.charge_id
        LEFT JOIN master_room_categories rc ON rc.id = t.room_category_id
        LEFT JOIN master_categories pc ON pc.id = t.category_id
        LEFT JOIN insurance ins ON ins.id = t.insurance_id
        WHERE t.org_id = ? AND t.center_id = ?
        ORDER BY m.charge_head ASC, m.charge_name ASC, t.tariff_id DESC
    ");
    $st->execute([$org_id, $center_id]);
    $tariffs = $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
} catch (Throwable $e) {}

require_once __DIR__ . '/layout_header.php';
?>

<style>
body, .card, .form-control, .form-select, .btn, .badge, th, td, label { text-transform: uppercase; }
input[type="number"], .keep-case { text-transform: none !important; }
.compact-input { min-height: 30px; font-size: 11.5px; }
</style>

<div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-3">
    <div>
        <h5 class="fw-bold text-dark mb-0"><i class="bi bi-hospital-fill text-primary me-2"></i>IPD CHARGE &amp; TARIFF MASTER</h5>
        <div class="small text-muted keep-case">Configure Bed Rent, Nursing, Oxygen (O2), Monitor, Ventilator &amp; Ward/Category/Insurance tariff rates for automatic IPD billing.</div>
    </div>
    <form method="POST" class="m-0">
        <input type="hidden" name="tariff_action" value="load_presets">
        <button type="submit" class="btn btn-sm btn-outline-primary fw-bold">
            <i class="bi bi-lightning-charge me-1"></i> LOAD COMMON PRESETS
        </button>
    </form>
</div>

<div class="row g-3">
    <!-- LEFT: CHARGE CATALOG -->
    <div class="col-lg-5">
        <div class="card border-0 shadow-sm mb-3">
            <div class="card-header bg-white py-2 px-3 border-bottom d-flex justify-content-between align-items-center">
                <span class="fw-bold small text-dark" id="chargeFormTitle"><i class="bi bi-tag text-primary me-1"></i> ADD IPD CHARGE ITEM</span>
                <button type="button" class="btn btn-sm btn-outline-secondary py-0 px-2" style="font-size:10px;" onclick="resetChargeForm()">RESET</button>
            </div>
            <div class="card-body p-3">
                <form method="POST">
                    <input type="hidden" name="tariff_action" value="save_charge_item">
                    <input type="hidden" name="edit_charge_id" id="edit_charge_id" value="0">
                    <div class="row g-2">
                        <div class="col-md-5">
                            <label class="form-label small fw-bold mb-1">CHARGE HEAD *</label>
                            <select name="charge_head" id="cm_head" class="form-select compact-input" required>
                                <?php foreach ($chargeHeads as $hk => $hl): ?>
                                    <option value="<?= htmlspecialchars($hk) ?>"><?= htmlspecialchars($hl) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-md-7">
                            <label class="form-label small fw-bold mb-1">CHARGE NAME *</label>
                            <input type="text" name="charge_name" id="cm_name" class="form-control compact-input" placeholder="E.G. OXYGEN (O2) CHARGES" required>
                        </div>
                        <div class="col-md-4">
                            <label class="form-label small fw-bold mb-1">UNIT LABEL *</label>
                            <input type="text" name="unit_label" id="cm_unit" class="form-control compact-input keep-case" value="day" placeholder="day / hour / unit" required>
                        </div>
                        <div class="col-md-5">
                            <label class="form-label small fw-bold mb-1">DEFAULT RATE (₹) *</label>
                            <input type="number" name="default_rate" id="cm_rate" class="form-control compact-input fw-bold" min="0" step="0.01" value="0.00" required>
                        </div>
                        <div class="col-md-3 d-flex align-items-end">
                            <div class="form-check form-switch mb-1">
                                <input class="form-check-input" type="checkbox" name="charge_status" id="cm_status" checked>
                                <label class="form-check-label small fw-bold" for="cm_status">ACTIVE</label>
                            </div>
                        </div>
                        <div class="col-12 mt-2">
                            <button type="submit" class="btn btn-primary btn-sm w-100 fw-bold" id="cm_submit_btn">SAVE CHARGE ITEM</button>
                        </div>
                    </div>
                </form>
            </div>
        </div>

        <div class="card border-0 shadow-sm">
            <div class="card-header bg-white py-2 px-3 border-bottom d-flex justify-content-between align-items-center">
                <span class="fw-bold small text-dark"><i class="bi bi-list-ul text-primary me-1"></i> CHARGE ITEMS CATALOG</span>
                <span class="badge bg-light text-secondary border"><?= count($chargeItems) ?> Items</span>
            </div>
            <div class="card-body p-0">
                <div class="table-responsive" style="max-height:360px; overflow-y:auto;">
                    <table class="table table-sm table-hover align-middle mb-0" style="font-size:11px;">
                        <thead class="table-light">
                            <tr>
                                <th class="ps-3">Charge Item</th>
                                <th>Unit</th>
                                <th class="text-end">Default (₹)</th>
                                <th class="text-center">Action</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php if (empty($chargeItems)): ?>
                                <tr><td colspan="4" class="text-center text-muted py-4">NO CHARGE ITEMS YET. CLICK "LOAD COMMON PRESETS" OR ADD ONE ABOVE.</td></tr>
                            <?php else: ?>
                                <?php foreach ($chargeItems as $ci): ?>
                                    <tr class="<?= (int)$ci['status'] === 0 ? 'table-secondary text-muted' : '' ?>">
                                        <td class="ps-3">
                                            <div class="fw-bold text-dark"><?= htmlspecialchars($ci['charge_name']) ?></div>
                                            <span class="badge bg-info-subtle text-info border" style="font-size:9px;"><?= htmlspecialchars($ci['charge_head']) ?></span>
                                            <?php if ((int)$ci['status'] === 0): ?><span class="badge bg-danger ms-1" style="font-size:9px;">INACTIVE</span><?php endif; ?>
                                        </td>
                                        <td class="keep-case"><?= htmlspecialchars($ci['unit_label']) ?></td>
                                        <td class="text-end fw-bold">₹<?= number_format((float)$ci['default_rate'], 2) ?></td>
                                        <td class="text-center">
                                            <button type="button" class="btn btn-sm btn-outline-warning py-0 px-2" onclick='editChargeItem(<?= json_encode($ci) ?>)'><i class="bi bi-pencil"></i></button>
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

    <!-- RIGHT: WARD / CATEGORY / INSURANCE TARIFF RULES -->
    <div class="col-lg-7">
        <div class="card border-0 shadow-sm mb-3">
            <div class="card-header bg-white py-2 px-3 border-bottom d-flex justify-content-between align-items-center">
                <span class="fw-bold small text-dark" id="tariffFormTitle"><i class="bi bi-currency-rupee text-success me-1"></i> ASSIGN WARD / CATEGORY / INSURANCE TARIFF RATE</span>
                <button type="button" class="btn btn-sm btn-outline-secondary py-0 px-2" style="font-size:10px;" onclick="resetTariffForm()">RESET</button>
            </div>
            <div class="card-body p-3">
                <form method="POST">
                    <input type="hidden" name="tariff_action" value="save_tariff_rule">
                    <input type="hidden" name="edit_tariff_id" id="edit_tariff_id" value="0">
                    <div class="row g-2 align-items-end">
                        <div class="col-md-4">
                            <label class="form-label small fw-bold mb-1">CHARGE ITEM *</label>
                            <select name="charge_id" id="tm_charge_id" class="form-select compact-input" required>
                                <option value="">-- SELECT CHARGE --</option>
                                <?php foreach ($chargeItems as $ci): if ((int)$ci['status'] !== 1) continue; ?>
                                    <option value="<?= (int)$ci['charge_id'] ?>"><?= htmlspecialchars($ci['charge_name'] . ' (' . $ci['charge_head'] . ')') ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-md-4">
                            <label class="form-label small fw-bold mb-1">WARD / ROOM CATEGORY</label>
                            <select name="room_category_id" id="tm_room_cat_id" class="form-select compact-input">
                                <option value="">-- ALL WARDS / ROOMS --</option>
                                <?php foreach ($roomCategories as $rc): ?>
                                    <option value="<?= (int)$rc['id'] ?>"><?= htmlspecialchars($rc['category_name']) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-md-4">
                            <label class="form-label small fw-bold mb-1">PATIENT CATEGORY</label>
                            <select name="category_id" id="tm_cat_id" class="form-select compact-input">
                                <option value="">-- ALL CATEGORIES --</option>
                                <?php foreach ($patientCategories as $pc): ?>
                                    <option value="<?= (int)$pc['id'] ?>"><?= htmlspecialchars($pc['category_name']) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-md-5">
                            <label class="form-label small fw-bold mb-1">INSURANCE / TPA (OPTIONAL)</label>
                            <select name="insurance_id" id="tm_ins_id" class="form-select compact-input">
                                <option value="">-- ALL / CASH / SELF-PAY --</option>
                                <?php foreach ($insurances as $ins): ?>
                                    <option value="<?= (int)$ins['id'] ?>"><?= htmlspecialchars($ins['insurance_name']) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-md-3">
                            <label class="form-label small fw-bold mb-1">RATE (₹) *</label>
                            <input type="number" name="rate" id="tm_rate" class="form-control compact-input fw-bold text-success" min="0" step="0.01" value="0.00" required>
                        </div>
                        <div class="col-md-2">
                            <div class="form-check form-switch mb-1">
                                <input class="form-check-input" type="checkbox" name="tariff_status" id="tm_status" checked>
                                <label class="form-check-label small fw-bold" for="tm_status">ACTIVE</label>
                            </div>
                        </div>
                        <div class="col-md-2">
                            <button type="submit" class="btn btn-success btn-sm w-100 fw-bold" id="tm_submit_btn">SAVE</button>
                        </div>
                    </div>
                </form>
            </div>
        </div>

        <div class="card border-0 shadow-sm">
            <div class="card-header bg-white py-2 px-3 border-bottom d-flex justify-content-between align-items-center gap-2">
                <span class="fw-bold small text-dark"><i class="bi bi-table text-success me-1"></i> CONFIGURED TARIFF RATES</span>
                <input type="text" id="tariffSearch" class="form-control form-control-sm w-50 compact-input" placeholder="SEARCH CHARGE / WARD / INSURANCE...">
            </div>
            <div class="card-body p-0">
                <div class="table-responsive" style="max-height:430px; overflow-y:auto;">
                    <table class="table table-sm table-hover align-middle mb-0" style="font-size:11px;" id="tariffTable">
                        <thead class="table-light">
                            <tr>
                                <th class="ps-3">Charge Item</th>
                                <th>Ward / Room Type</th>
                                <th>Category / Insurance</th>
                                <th class="text-end">Rate (₹)</th>
                                <th class="text-center">Actions</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php if (empty($tariffs)): ?>
                                <tr><td colspan="5" class="text-center text-muted py-4">NO CUSTOM WARD/INSURANCE TARIFFS CONFIGURED. DEFAULT RATES WILL APPLY.</td></tr>
                            <?php else: ?>
                                <?php foreach ($tariffs as $t): ?>
                                    <tr class="<?= (int)$t['status'] === 0 ? 'table-secondary text-muted' : '' ?>">
                                        <td class="ps-3">
                                            <div class="fw-bold"><?= htmlspecialchars($t['charge_name']) ?></div>
                                            <span class="badge bg-light text-secondary border" style="font-size:9px;"><?= htmlspecialchars($t['charge_head']) ?> / <?= htmlspecialchars($t['unit_label']) ?></span>
                                        </td>
                                        <td><?= !empty($t['room_cat_name']) ? '<span class="badge bg-primary-subtle text-primary">' . htmlspecialchars($t['room_cat_name']) . '</span>' : '<span class="text-muted">ALL WARDS</span>' ?></td>
                                        <td>
                                            <div><?= htmlspecialchars($t['patient_cat_name'] ?? 'ALL CATEGORIES') ?></div>
                                            <small class="text-info"><?= htmlspecialchars($t['insurance_name'] ?? 'CASH / ALL INSURANCES') ?></small>
                                        </td>
                                        <td class="text-end fw-bold text-success">₹<?= number_format((float)$t['rate'], 2) ?></td>
                                        <td class="text-center text-nowrap">
                                            <button type="button" class="btn btn-sm btn-outline-warning py-0 px-1" onclick='editTariffRule(<?= json_encode($t) ?>)' title="Edit"><i class="bi bi-pencil"></i></button>
                                            <form method="POST" class="d-inline" onsubmit="return confirm('Delete this tariff rule?');">
                                                <input type="hidden" name="tariff_action" value="delete_tariff_rule">
                                                <input type="hidden" name="tariff_id" value="<?= (int)$t['tariff_id'] ?>">
                                                <button type="submit" class="btn btn-sm btn-outline-danger py-0 px-1" title="Delete"><i class="bi bi-trash"></i></button>
                                            </form>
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

<script src="https://cdn.jsdelivr.net/npm/sweetalert2@11"></script>
<script>
<?php if (isset($_SESSION['swal_success'])): ?>
    Swal.fire({ icon: 'success', title: 'Success', text: <?= json_encode($_SESSION['swal_success']) ?>, timer: 1800, showConfirmButton: false });
    <?php unset($_SESSION['swal_success']); ?>
<?php endif; ?>
<?php if (!empty($err)): ?>
    Swal.fire({ icon: 'error', title: 'Error', text: <?= json_encode($err) ?> });
<?php endif; ?>

function editChargeItem(c) {
    document.getElementById('chargeFormTitle').innerHTML = '<i class="bi bi-pencil text-warning me-1"></i> EDIT IPD CHARGE ITEM';
    document.getElementById('edit_charge_id').value = c.charge_id || 0;
    document.getElementById('cm_head').value = c.charge_head || 'MANUAL';
    document.getElementById('cm_name').value = c.charge_name || '';
    document.getElementById('cm_unit').value = c.unit_label || 'day';
    document.getElementById('cm_rate').value = Number(c.default_rate || 0).toFixed(2);
    document.getElementById('cm_status').checked = (Number(c.status) === 1);
    document.getElementById('cm_submit_btn').textContent = 'UPDATE CHARGE ITEM';
    window.scrollTo({ top: 0, behavior: 'smooth' });
}

function resetChargeForm() {
    document.getElementById('chargeFormTitle').innerHTML = '<i class="bi bi-tag text-primary me-1"></i> ADD IPD CHARGE ITEM';
    document.getElementById('edit_charge_id').value = '0';
    document.getElementById('cm_head').value = 'ROOM';
    document.getElementById('cm_name').value = '';
    document.getElementById('cm_unit').value = 'day';
    document.getElementById('cm_rate').value = '0.00';
    document.getElementById('cm_status').checked = true;
    document.getElementById('cm_submit_btn').textContent = 'SAVE CHARGE ITEM';
}

function editTariffRule(t) {
    document.getElementById('tariffFormTitle').innerHTML = '<i class="bi bi-pencil text-warning me-1"></i> EDIT TARIFF RATE';
    document.getElementById('edit_tariff_id').value = t.tariff_id || 0;
    document.getElementById('tm_charge_id').value = t.charge_id || '';
    document.getElementById('tm_room_cat_id').value = t.room_category_id || '';
    document.getElementById('tm_cat_id').value = t.category_id || '';
    document.getElementById('tm_ins_id').value = t.insurance_id || '';
    document.getElementById('tm_rate').value = Number(t.rate || 0).toFixed(2);
    document.getElementById('tm_status').checked = (Number(t.status) === 1);
    document.getElementById('tm_submit_btn').textContent = 'UPDATE';
    window.scrollTo({ top: 0, behavior: 'smooth' });
}

function resetTariffForm() {
    document.getElementById('tariffFormTitle').innerHTML = '<i class="bi bi-currency-rupee text-success me-1"></i> ASSIGN WARD / CATEGORY / INSURANCE TARIFF RATE';
    document.getElementById('edit_tariff_id').value = '0';
    document.getElementById('tm_charge_id').value = '';
    document.getElementById('tm_room_cat_id').value = '';
    document.getElementById('tm_cat_id').value = '';
    document.getElementById('tm_ins_id').value = '';
    document.getElementById('tm_rate').value = '0.00';
    document.getElementById('tm_status').checked = true;
    document.getElementById('tm_submit_btn').textContent = 'SAVE';
}

document.getElementById('tariffSearch')?.addEventListener('keyup', function() {
    const q = this.value.toUpperCase();
    document.querySelectorAll('#tariffTable tbody tr').forEach(tr => {
        tr.style.display = tr.innerText.toUpperCase().includes(q) ? '' : 'none';
    });
});
</script>

<?php require_once __DIR__ . '/layout_footer.php'; ?>
