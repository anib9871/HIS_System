<?php
// admin/master_ipd_tariff.php
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

require_once __DIR__ . '/../config/tenant_db.php';
require_once __DIR__ . '/../config/audit_helper.php';
require_once __DIR__ . '/../config/ipd_billing_helper.php';

$page_title = "IPD Service & Tariff Master";

$org_id    = (int)($_SESSION['org_id'] ?? 1);
$center_id = (int)($_SESSION['center_id'] ?? 1);
$user_id   = (int)($_SESSION['user_id'] ?? 1);

try {
    his_ensure_ipd_financial_schema($tenant_pdo);
} catch (Throwable $e) {
    $_SESSION['swal_error'] = 'Schema setup warning: ' . $e->getMessage();
}

$chargeHeads = his_ipd_charge_heads();

/* =========================================================
   AJAX: QUICK ADD MODALS (Category, Service, Room Category)
   ========================================================= */
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['ajax_action'])) {
    header('Content-Type: application/json; charset=utf-8');
    try {
        if ($_POST['ajax_action'] === 'add_category') {
            $name = strtoupper(trim((string)($_POST['category_name'] ?? '')));
            $status = isset($_POST['status']) ? 1 : 0;
            if ($name === '') throw new RuntimeException('Category Name is required.');
            $stmt = $tenant_pdo->prepare("INSERT INTO master_categories (org_id, center_id, category_name, status) VALUES (?, ?, ?, ?)");
            $stmt->execute([$org_id, $center_id, $name, $status]);
            echo json_encode(['success' => true, 'id' => (int)$tenant_pdo->lastInsertId()]);
            exit;
        }
        if ($_POST['ajax_action'] === 'add_service') {
            $name = strtoupper(trim((string)($_POST['service_name'] ?? '')));
            $status = isset($_POST['status']) ? 1 : 0;
            if ($name === '') throw new RuntimeException('Service Name is required.');
            $stmt = $tenant_pdo->prepare("INSERT INTO master_doctor_services (org_id, center_id, service_name, status) VALUES (?, ?, ?, ?)");
            $stmt->execute([$org_id, $center_id, $name, $status]);
            echo json_encode(['success' => true, 'id' => (int)$tenant_pdo->lastInsertId()]);
            exit;
        }
        if ($_POST['ajax_action'] === 'add_room_category') {
            $name = strtoupper(trim((string)($_POST['room_category_name'] ?? '')));
            $status = isset($_POST['status']) ? 1 : 0;
            if ($name === '') throw new RuntimeException('Room Category Name is required.');
            $stmt = $tenant_pdo->prepare("INSERT INTO master_room_categories (org_id, center_id, category_name, status) VALUES (?, ?, ?, ?)");
            $stmt->execute([$org_id, $center_id, $name, $status]);
            echo json_encode(['success' => true, 'id' => (int)$tenant_pdo->lastInsertId()]);
            exit;
        }
        if ($_POST['ajax_action'] === 'add_ipd_unit') {
            $name = strtoupper(preg_replace('/\s+/', ' ', trim((string)($_POST['unit_name'] ?? ''))));
            $status = isset($_POST['status']) ? 1 : 0;
            if ($name === '') throw new RuntimeException('IPD Unit Name is required.');
            $dup = $tenant_pdo->prepare("SELECT id FROM master_ipd_units WHERE org_id = ? AND center_id = ? AND UPPER(TRIM(unit_name)) = UPPER(TRIM(?)) LIMIT 1");
            $dup->execute([$org_id, $center_id, $name]);
            if ($dup->fetch()) throw new RuntimeException('This IPD unit already exists.');
            $stmt = $tenant_pdo->prepare("INSERT INTO master_ipd_units (org_id, center_id, unit_name, status, created_by) VALUES (?, ?, ?, ?, ?)");
            $stmt->execute([$org_id, $center_id, $name, $status, $user_id ?: null]);
            echo json_encode(['success' => true, 'id' => (int)$tenant_pdo->lastInsertId(), 'unit_name' => $name, 'unit_value' => strtolower($name)]);
            exit;
        }
        echo json_encode(['success' => false, 'error' => 'Invalid action.']);
    } catch (Throwable $e) {
        echo json_encode(['success' => false, 'error' => $e->getMessage()]);
    }
    exit;
}

/* =========================================================
   AJAX: FETCH LATEST TARIFF LIST / ALREADY MAPPED INSURANCES
   ========================================================= */
if (isset($_GET['ajax_tariffs'])) {
    header('Content-Type: application/json; charset=utf-8');
    try {
        $serviceId = isset($_GET['service_id']) ? (int)$_GET['service_id'] : 0;
        $roomCatId = isset($_GET['room_category_id']) ? (int)$_GET['room_category_id'] : 0;
        $roomId    = isset($_GET['room_id']) ? (int)$_GET['room_id'] : 0;
        $catId     = isset($_GET['category_id']) ? (int)$_GET['category_id'] : 0;

        if ($serviceId > 0 && $catId > 0) {
            $usedStmt = $tenant_pdo->prepare("
                SELECT insurance_id
                FROM ipd_charge_tariff_master
                WHERE org_id = ? AND center_id = ?
                  AND service_id = ?
                  AND COALESCE(room_category_id, 0) = ?
                  AND COALESCE(room_id, 0) = ?
                  AND category_id = ?
            ");
            $usedStmt->execute([$org_id, $center_id, $serviceId, $roomCatId, $roomId, $catId]);
            $rows = $usedStmt->fetchAll(PDO::FETCH_COLUMN);

            $usedIds = [];
            $baseExists = false;
            foreach ($rows as $insId) {
                if ($insId === null || (int)$insId === 0) {
                    $baseExists = true;
                } else {
                    $usedIds[] = (int)$insId;
                }
            }
            echo json_encode([
                'success' => true,
                'used_insurance_ids' => $usedIds,
                'base_exists' => $baseExists,
            ]);
            exit;
        }

        $stmt = $tenant_pdo->prepare("
            SELECT t.*,
                   s.service_name,
                   rc.category_name AS room_category_name,
                   r.room_no,
                   c.category_name,
                   i.insurance_name
            FROM ipd_charge_tariff_master t
            INNER JOIN master_doctor_services s ON s.id = t.service_id
            LEFT JOIN master_room_categories rc ON rc.id = t.room_category_id
            LEFT JOIN master_rooms r ON r.id = t.room_id
            LEFT JOIN master_categories c ON c.id = t.category_id
            LEFT JOIN insurance i ON i.id = t.insurance_id
            WHERE t.org_id = ? AND t.center_id = ?
            ORDER BY t.tariff_id DESC
        ");
        $stmt->execute([$org_id, $center_id]);
        echo json_encode(['success' => true, 'rows' => $stmt->fetchAll(PDO::FETCH_ASSOC) ?: []]);
    } catch (Throwable $e) {
        echo json_encode(['success' => false, 'message' => $e->getMessage()]);
    }
    exit;
}

/* =========================================================
   AJAX: REFRESH ALL MASTER DROPDOWNS
   ========================================================= */
if (isset($_GET['ajax_masters'])) {
    header('Content-Type: application/json; charset=utf-8');
    try {
        $srvs = $tenant_pdo->query("SELECT id, service_name FROM master_doctor_services WHERE org_id = $org_id AND status = 1 ORDER BY service_name")->fetchAll(PDO::FETCH_ASSOC) ?: [];
        $rcSt = $tenant_pdo->prepare("SELECT id, category_name FROM master_room_categories WHERE org_id = ? AND (center_id = ? OR center_id = 0 OR center_id IS NULL) AND status = 1 ORDER BY category_name");
        $rcSt->execute([$org_id, $center_id]);
        $roomCats = $rcSt->fetchAll(PDO::FETCH_ASSOC) ?: [];

        $rmSt = $tenant_pdo->prepare("SELECT id, category_id, room_no FROM master_rooms WHERE org_id = ? AND (center_id = ? OR center_id = 0 OR center_id IS NULL) AND status = 1 ORDER BY room_no");
        $rmSt->execute([$org_id, $center_id]);
        $rooms = $rmSt->fetchAll(PDO::FETCH_ASSOC) ?: [];

        $cats = $tenant_pdo->query("SELECT id, category_name FROM master_categories WHERE org_id = $org_id AND status = 1 ORDER BY category_name")->fetchAll(PDO::FETCH_ASSOC) ?: [];
        $ins  = $tenant_pdo->query("SELECT id, category_id, insurance_name FROM insurance WHERE org_id = $org_id AND status = 1 AND insurance_name IS NOT NULL AND insurance_name != '' ORDER BY insurance_name")->fetchAll(PDO::FETCH_ASSOC) ?: [];
        $ipdUnits = his_fetch_ipd_units($tenant_pdo, $org_id, $center_id, true, $user_id);

        echo json_encode([
            'success' => true,
            'services' => $srvs,
            'room_categories' => $roomCats,
            'rooms' => $rooms,
            'categories' => $cats,
            'insurances' => $ins,
            'ipd_units' => $ipdUnits,
        ]);
    } catch (Throwable $e) {
        echo json_encode(['success' => false, 'message' => $e->getMessage()]);
    }
    exit;
}

/* =========================================================
   1. SAVE / UPDATE IPD TARIFF
   ========================================================= */
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action_ipd_tariff'])) {
    $serviceId  = (int)($_POST['service_id'] ?? 0);
    $chargeHead = strtoupper(trim((string)($_POST['charge_head'] ?? 'MANUAL')));
    if (!isset($chargeHeads[$chargeHead])) {
        $chargeHead = 'MANUAL';
    }
    $unitLabel  = strtolower(trim((string)($_POST['unit_label'] ?? 'day'))) ?: 'day';
    $roomCatId  = !empty($_POST['room_category_id']) ? (int)$_POST['room_category_id'] : null;
    $roomId     = !empty($_POST['room_id']) ? (int)$_POST['room_id'] : null;
    $categoryId = (int)($_POST['category_id'] ?? 0);
    $rate       = max(0.0, round((float)($_POST['rate'] ?? 0), 2));
    $status     = isset($_POST['status']) ? 1 : 0;
    $editId     = (int)($_POST['edit_id'] ?? 0);
    $insuranceIds = $_POST['insurance_ids'] ?? [];
    if (!is_array($insuranceIds)) {
        $insuranceIds = [];
    }
    $insuranceIds = array_values(array_filter(array_map('intval', $insuranceIds), static fn($id) => $id > 0));

    if ($serviceId <= 0 || $categoryId <= 0) {
        $_SESSION['swal_error'] = 'Service and Category are mandatory!';
    } else {
        try {
            if ($editId > 0) {
                $insId = !empty($insuranceIds) ? (int)$insuranceIds[0] : null;
                $tenant_pdo->prepare("
                    UPDATE ipd_charge_tariff_master
                    SET service_id = ?, charge_head = ?, unit_label = ?,
                        room_category_id = ?, room_id = ?, category_id = ?, insurance_id = ?,
                        rate = ?, status = ?
                    WHERE tariff_id = ? AND org_id = ? AND center_id = ?
                ")->execute([
                    $serviceId, $chargeHead, $unitLabel,
                    $roomCatId, $roomId, $categoryId, $insId,
                    $rate, $status, $editId, $org_id, $center_id
                ]);
                $_SESSION['swal_success'] = 'IPD Tariff updated successfully.';
            } else {
                $insStmt = $tenant_pdo->prepare("
                    INSERT INTO ipd_charge_tariff_master
                        (org_id, center_id, service_id, charge_head, unit_label, room_category_id, room_id, category_id, insurance_id, rate, status, created_by)
                    VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
                ");
                if (empty($insuranceIds)) {
                    $insStmt->execute([
                        $org_id, $center_id, $serviceId, $chargeHead, $unitLabel,
                        $roomCatId, $roomId, $categoryId, null, $rate, $status, $user_id
                    ]);
                } else {
                    foreach ($insuranceIds as $insId) {
                        $insStmt->execute([
                            $org_id, $center_id, $serviceId, $chargeHead, $unitLabel,
                            $roomCatId, $roomId, $categoryId, $insId, $rate, $status, $user_id
                        ]);
                    }
                }
                $_SESSION['swal_success'] = 'IPD Tariff rate(s) added successfully.';
            }
            header('Location: master_ipd_tariff.php');
            exit;
        } catch (Throwable $e) {
            $_SESSION['swal_error'] = 'Database Error: ' . $e->getMessage();
        }
    }
}

/* =========================================================
   2. STATUS TOGGLE & DELETE
   ========================================================= */
if (isset($_GET['toggle_status'])) {
    $tid = (int)$_GET['toggle_status'];
    $newSt = ((int)($_GET['st'] ?? 1) === 1) ? 0 : 1;
    $tenant_pdo->prepare("UPDATE ipd_charge_tariff_master SET status = ? WHERE tariff_id = ? AND org_id = ? AND center_id = ?")
        ->execute([$newSt, $tid, $org_id, $center_id]);
    $_SESSION['swal_success'] = 'Tariff status updated successfully.';
    header('Location: master_ipd_tariff.php');
    exit;
}

if (isset($_GET['delete_id'])) {
    $did = (int)$_GET['delete_id'];
    $tenant_pdo->prepare("DELETE FROM ipd_charge_tariff_master WHERE tariff_id = ? AND org_id = ? AND center_id = ?")
        ->execute([$did, $org_id, $center_id]);
    $_SESSION['swal_success'] = 'Tariff rule deleted.';
    header('Location: master_ipd_tariff.php');
    exit;
}

/* =========================================================
   3. FETCH DROPDOWNS & TARIFF LIST
   ========================================================= */
$services = $tenant_pdo->query("SELECT id, service_name FROM master_doctor_services WHERE org_id = $org_id AND status = 1 ORDER BY service_name")->fetchAll(PDO::FETCH_ASSOC) ?: [];

$rcStmt = $tenant_pdo->prepare("SELECT id, category_name FROM master_room_categories WHERE org_id = ? AND (center_id = ? OR center_id = 0 OR center_id IS NULL) AND status = 1 ORDER BY category_name");
$rcStmt->execute([$org_id, $center_id]);
$room_categories = $rcStmt->fetchAll(PDO::FETCH_ASSOC) ?: [];

$rmStmt = $tenant_pdo->prepare("SELECT id, category_id, room_no FROM master_rooms WHERE org_id = ? AND (center_id = ? OR center_id = 0 OR center_id IS NULL) AND status = 1 ORDER BY room_no");
$rmStmt->execute([$org_id, $center_id]);
$rooms = $rmStmt->fetchAll(PDO::FETCH_ASSOC) ?: [];

$categories = $tenant_pdo->query("SELECT id, category_name FROM master_categories WHERE org_id = $org_id AND status = 1 ORDER BY category_name")->fetchAll(PDO::FETCH_ASSOC) ?: [];
$insurances = $tenant_pdo->query("SELECT id, category_id, insurance_name FROM insurance WHERE org_id = $org_id AND status = 1 AND insurance_name IS NOT NULL AND insurance_name != '' ORDER BY insurance_name")->fetchAll(PDO::FETCH_ASSOC) ?: [];
$ipd_units = his_fetch_ipd_units($tenant_pdo, $org_id, $center_id, true, $user_id);

$tStmt = $tenant_pdo->prepare("
    SELECT t.*,
           s.service_name,
           rc.category_name AS room_category_name,
           r.room_no,
           c.category_name,
           i.insurance_name
    FROM ipd_charge_tariff_master t
    INNER JOIN master_doctor_services s ON s.id = t.service_id
    LEFT JOIN master_room_categories rc ON rc.id = t.room_category_id
    LEFT JOIN master_rooms r ON r.id = t.room_id
    LEFT JOIN master_categories c ON c.id = t.category_id
    LEFT JOIN insurance i ON i.id = t.insurance_id
    WHERE t.org_id = ? AND t.center_id = ?
    ORDER BY t.tariff_id DESC
");
$tStmt->execute([$org_id, $center_id]);
$tariff_list = $tStmt->fetchAll(PDO::FETCH_ASSOC) ?: [];

require_once __DIR__ . '/layout_header.php';
?>

<script src="https://cdn.jsdelivr.net/npm/sweetalert2@11"></script>

<div class="row g-3">
    <!-- TOP : ADD / EDIT IPD TARIFF FORM (Doctor Tariff Master Layout) -->
    <div class="col-12">
        <div class="card border shadow-sm">
            <div class="card-header bg-white py-2 px-3 border-bottom d-flex justify-content-between align-items-center">
                <span class="fw-bold small text-dark" id="formTitle">
                    <i class="bi bi-hospital text-primary me-1"></i>
                    Add IPD Service Tariff (Bed, Nursing, Oxygen, Procedures)
                </span>
                <div class="d-flex gap-2">
                    <a href="master_ipd_units.php" class="btn btn-outline-secondary btn-sm py-0 px-2" style="font-size:11px;">
                        <i class="bi bi-rulers me-1"></i> Manage IPD Units
                    </a>
                    <a href="master_doctor_services.php" class="btn btn-outline-secondary btn-sm py-0 px-2" style="font-size:11px;">
                        <i class="bi bi-gear me-1"></i> Manage Services Master
                    </a>
                </div>
            </div>

            <div class="card-body p-3">
                <form method="POST" action="" id="ipdTariffForm">
                    <input type="hidden" name="action_ipd_tariff" value="1">
                    <input type="hidden" name="edit_id" id="edit_id" value="0">

                    <div class="row g-3 align-items-end">
                        <!-- Service (from master_doctor_services) -->
                        <div class="col-lg-3 col-md-6">
                            <label class="form-label small fw-semibold text-secondary mb-1">Select Service *</label>
                            <div class="input-group input-group-sm">
                                <select name="service_id" id="service_id" class="form-select" required autofocus onchange="onServiceOrScopeChange()">
                                    <option value="">-- Choose Service --</option>
                                    <?php foreach ($services as $srv): ?>
                                        <option value="<?= (int)$srv['id'] ?>"><?= htmlspecialchars($srv['service_name']) ?></option>
                                    <?php endforeach; ?>
                                </select>
                                <button type="button" class="btn btn-outline-primary px-2" data-bs-toggle="modal" data-bs-target="#addSrvModal" title="Add New Service">
                                    <i class="bi bi-plus-lg"></i>
                                </button>
                                <button type="button" class="btn btn-outline-secondary px-2" onclick="refreshDropdownMasters()" title="Refresh Dropdowns">
                                    <i class="bi bi-arrow-clockwise"></i>
                                </button>
                            </div>
                        </div>

                        <!-- Charge Head & Unit -->
                        <div class="col-lg-2 col-md-4">
                            <label class="form-label small fw-semibold text-secondary mb-1">Charge Head *</label>
                            <select name="charge_head" id="charge_head" class="form-select form-select-sm" required onchange="onChargeHeadChange()">
                                <?php foreach ($chargeHeads as $hk => $hl): ?>
                                    <option value="<?= htmlspecialchars($hk) ?>" <?= $hk === 'MANUAL' ? 'selected' : '' ?>><?= htmlspecialchars($hl) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>

                        <div class="col-lg-2 col-md-4">
                            <label class="form-label small fw-semibold text-secondary mb-1">Unit *</label>
                            <div class="input-group input-group-sm">
                                <select name="unit_label" id="unit_label" class="form-select" required>
                                    <?php foreach ($ipd_units as $u): ?>
                                        <?php $uVal = strtolower(trim((string)$u['unit_name'])); ?>
                                        <option value="<?= htmlspecialchars($uVal) ?>" <?= $uVal === 'day' ? 'selected' : '' ?>>
                                            <?= htmlspecialchars(strtoupper((string)$u['unit_name'])) ?>
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                                <button type="button" class="btn btn-outline-primary px-2" data-bs-toggle="modal" data-bs-target="#addIpdUnitModal" title="Add New IPD Unit">
                                    <i class="bi bi-plus-lg"></i>
                                </button>
                                <button type="button" class="btn btn-outline-secondary px-2" onclick="refreshDropdownMasters()" title="Refresh Dropdowns">
                                    <i class="bi bi-arrow-clockwise"></i>
                                </button>
                            </div>
                        </div>

                        <!-- Room-Wise Option B Toggle -->
                        <div class="col-lg-2 col-md-3 d-flex align-items-center mb-1">
                            <div class="form-check form-switch m-0">
                                <input class="form-check-input" type="checkbox" id="room_wise_toggle" onchange="onRoomWiseToggle(this.checked)">
                                <label class="form-check-label small fw-semibold text-secondary" for="room_wise_toggle">Room-Wise Rate</label>
                            </div>
                        </div>

                        <!-- Room Category (from master_room_categories - Option B auto-hidden unless Room-Wise enabled) -->
                        <div class="col-lg-3 col-md-6" id="room_category_col" style="display:none;">
                            <label class="form-label small fw-semibold text-secondary mb-1">Room Category (Facility Master)</label>
                            <div class="input-group input-group-sm">
                                <select name="room_category_id" id="room_category_id" class="form-select" onchange="onRoomCategoryChange()">
                                    <option value="">-- All Room Categories --</option>
                                    <?php foreach ($room_categories as $rc): ?>
                                        <option value="<?= (int)$rc['id'] ?>"><?= htmlspecialchars($rc['category_name']) ?></option>
                                    <?php endforeach; ?>
                                </select>
                                <button type="button" class="btn btn-outline-primary px-2" data-bs-toggle="modal" data-bs-target="#addRoomCatModal" title="Add New Room Category">
                                    <i class="bi bi-plus-lg"></i>
                                </button>
                                <button type="button" class="btn btn-outline-secondary px-2" onclick="refreshDropdownMasters()" title="Refresh Dropdowns">
                                    <i class="bi bi-arrow-clockwise"></i>
                                </button>
                            </div>
                        </div>

                        <!-- Specific Room (from master_rooms - Option B auto-hidden unless Room-Wise enabled) -->
                        <div class="col-lg-3 col-md-6" id="room_col" style="display:none;">
                            <label class="form-label small fw-semibold text-secondary mb-1">Specific Room (Optional)</label>
                            <select name="room_id" id="room_id" class="form-select form-select-sm" onchange="onCategoryChange()">
                                <option value="">-- All Rooms in Category --</option>
                                <?php foreach ($rooms as $rm): ?>
                                    <option value="<?= (int)$rm['id'] ?>" data-cat="<?= (int)$rm['category_id'] ?>"><?= htmlspecialchars($rm['room_no']) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>

                        <!-- Patient Category -->
                        <div class="col-lg-3 col-md-6">
                            <label class="form-label small fw-semibold text-secondary mb-1">Select Category *</label>
                            <div class="input-group input-group-sm">
                                <select name="category_id" id="category_id" class="form-select" required onchange="onCategoryChange()">
                                    <option value="">-- Choose Category --</option>
                                    <?php foreach ($categories as $cat): ?>
                                        <option value="<?= (int)$cat['id'] ?>"><?= htmlspecialchars($cat['category_name']) ?></option>
                                    <?php endforeach; ?>
                                </select>
                                <button type="button" class="btn btn-outline-primary px-2" data-bs-toggle="modal" data-bs-target="#addCatModal" title="Add New Category">
                                    <i class="bi bi-plus-lg"></i>
                                </button>
                                <button type="button" class="btn btn-outline-secondary px-2" onclick="refreshDropdownMasters()" title="Refresh Dropdowns">
                                    <i class="bi bi-arrow-clockwise"></i>
                                </button>
                            </div>
                        </div>

                        <!-- Rate -->
                        <div class="col-lg-2 col-md-4">
                            <label class="form-label small fw-semibold text-secondary mb-1">Tariff Rate (₹) *</label>
                            <input type="number" step="0.01" min="0" name="rate" id="rate" class="form-control form-control-sm" placeholder="0.00" required>
                        </div>

                        <!-- Status -->
                        <div class="col-lg-2 col-md-2 d-flex align-items-center mb-1">
                            <div class="form-check form-switch m-0">
                                <input class="form-check-input" type="checkbox" name="status" id="status" checked>
                                <label class="form-check-label small fw-semibold text-secondary" for="status">Active</label>
                            </div>
                        </div>

                        <!-- Insurance Mappings Block (Filtered Strictly by Selected Category) -->
                        <div class="col-12 mt-3">
                            <div class="p-2 border rounded bg-light" id="insurance_container" style="display:none; max-height:200px; overflow-y:auto;">
                                <span class="d-block small fw-bold text-dark mb-2 border-bottom pb-1">
                                    Map Insurances / Providers (Selected Category Only)
                                </span>
                                <div id="insurance_list" class="row g-2"></div>
                            </div>
                        </div>
                    </div>

                    <!-- Buttons -->
                    <div class="d-flex justify-content-end gap-2 pt-3 mt-3 border-top">
                        <button type="reset" class="btn btn-light btn-sm border px-4" onclick="resetForm()">Reset</button>
                        <button type="submit" class="btn btn-primary btn-sm px-4 fw-semibold" id="btnSubmit">Save Tariff</button>
                    </div>
                </form>
            </div>
        </div>
    </div>

    <!-- BOTTOM : TARIFF LIST -->
    <div class="col-12">
        <div class="card border shadow-sm">
            <div class="card-header bg-white py-2 px-3 border-bottom d-flex justify-content-between align-items-center">
                <span class="fw-bold small text-dark">
                    <i class="bi bi-list-columns text-primary me-1"></i> IPD Tariff List
                </span>
                <input type="text" id="searchInput" class="form-control form-control-sm" style="max-width:320px;" placeholder="Search service, room category, insurance...">
            </div>

            <div class="card-body p-0">
                <div class="table-responsive">
                    <table class="table table-hover align-middle mb-0 small" id="tariffTable">
                        <thead class="table-light">
                            <tr>
                                <th class="ps-3" style="width:60px;">#</th>
                                <th>Service</th>
                                <th>Head / Unit</th>
                                <th>Room Category / Room</th>
                                <th>Category</th>
                                <th>Insurance</th>
                                <th style="width:120px;">Rate (₹)</th>
                                <th style="width:100px;">Status</th>
                                <th class="text-end pe-3" style="width:100px;">Action</th>
                            </tr>
                        </thead>
                        <tbody id="tariffTableBody">
                            <?php if (empty($tariff_list)): ?>
                                <tr>
                                    <td colspan="9" class="text-center py-4 text-muted">No IPD tariffs mapped yet.</td>
                                </tr>
                            <?php else: ?>
                                <?php foreach ($tariff_list as $row): ?>
                                    <?php $is_act = ((int)$row['status'] === 1); ?>
                                    <tr>
                                        <td class="ps-3 font-monospace">#<?= (int)$row['tariff_id'] ?></td>
                                        <td><div class="fw-bold text-dark"><?= htmlspecialchars($row['service_name']) ?></div></td>
                                        <td>
                                            <span class="badge bg-info-subtle text-dark border"><?= htmlspecialchars($row['charge_head'] ?? 'MANUAL') ?></span>
                                            <small class="text-muted ms-1">/ <?= htmlspecialchars($row['unit_label'] ?? 'day') ?></small>
                                        </td>
                                        <td>
                                            <?php if (!empty($row['room_category_name']) || !empty($row['room_no'])): ?>
                                                <span class="badge bg-secondary-subtle text-dark border">
                                                    <?= htmlspecialchars($row['room_category_name'] ?: 'All Categories') ?>
                                                    <?= !empty($row['room_no']) ? ' (' . htmlspecialchars($row['room_no']) . ')' : '' ?>
                                                </span>
                                            <?php else: ?>
                                                <small class="text-muted">All Wards / Rooms</small>
                                            <?php endif; ?>
                                        </td>
                                        <td><div class="fw-semibold text-primary"><?= htmlspecialchars($row['category_name'] ?? 'All') ?></div></td>
                                        <td><small class="text-muted"><?= !empty($row['insurance_name']) ? htmlspecialchars($row['insurance_name']) : 'Base Category' ?></small></td>
                                        <td class="fw-bold text-success">₹<?= number_format((float)$row['rate'], 2) ?></td>
                                        <td>
                                            <a href="javascript:void(0);" onclick="confirmToggle(<?= (int)$row['tariff_id'] ?>, <?= $is_act ? 1 : 0 ?>)" class="badge text-decoration-none <?= $is_act ? 'bg-success-subtle text-success border border-success' : 'bg-danger-subtle text-danger border border-danger' ?>">
                                                <?= $is_act ? 'Active' : 'Inactive' ?>
                                            </a>
                                        </td>
                                        <td class="text-end pe-3 text-nowrap">
                                            <button type="button" class="btn btn-outline-primary btn-sm py-0 px-2" onclick="editRowFromJson(this); return false;" data-row='<?= htmlspecialchars(json_encode($row, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP), ENT_QUOTES, "UTF-8") ?>' title="Edit">
                                                <i class="bi bi-pencil"></i>
                                            </button>
                                            <button type="button" class="btn btn-outline-danger btn-sm py-0 px-2" onclick="confirmDelete(<?= (int)$row['tariff_id'] ?>)" title="Delete">
                                                <i class="bi bi-trash"></i>
                                            </button>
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

<!-- AJAX QUICK ADD MODALS -->
<div class="modal fade" id="addCatModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-sm modal-dialog-centered">
        <div class="modal-content shadow">
            <div class="modal-header bg-light py-2 px-3 border-bottom">
                <h6 class="modal-title fw-bold text-primary"><i class="bi bi-tags"></i> Add Category</h6>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <form onsubmit="submitAjaxForm(event, 'add_category')">
                <div class="modal-body p-3">
                    <div class="mb-3">
                        <label class="form-label small text-secondary fw-semibold mb-1">Category Name *</label>
                        <input type="text" name="category_name" class="form-control form-control-sm text-uppercase" required>
                    </div>
                    <div class="form-check form-switch m-0 pb-3 border-bottom">
                        <input class="form-check-input" type="checkbox" name="status" id="catStatus" checked>
                        <label class="form-check-label small fw-semibold text-secondary" for="catStatus">Active Status</label>
                    </div>
                </div>
                <div class="modal-footer p-2 bg-light d-flex justify-content-between border-top-0">
                    <button type="reset" class="btn btn-light border btn-sm">Reset</button>
                    <button type="submit" class="btn btn-primary btn-sm fw-semibold">Save</button>
                </div>
            </form>
        </div>
    </div>
</div>

<div class="modal fade" id="addSrvModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-sm modal-dialog-centered">
        <div class="modal-content shadow">
            <div class="modal-header bg-light py-2 px-3 border-bottom">
                <h6 class="modal-title fw-bold text-primary"><i class="bi bi-briefcase-medical"></i> Add Service</h6>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <form onsubmit="submitAjaxForm(event, 'add_service')">
                <div class="modal-body p-3">
                    <div class="mb-3">
                        <label class="form-label small text-secondary fw-semibold mb-1">Service Name *</label>
                        <input type="text" name="service_name" class="form-control form-control-sm text-uppercase" placeholder="E.G. OXYGEN (O2) CHARGES" required>
                    </div>
                    <div class="form-check form-switch m-0 pb-3 border-bottom">
                        <input class="form-check-input" type="checkbox" name="status" id="srvStatus" checked>
                        <label class="form-check-label small fw-semibold text-secondary" for="srvStatus">Active Status</label>
                    </div>
                </div>
                <div class="modal-footer p-2 bg-light d-flex justify-content-between border-top-0">
                    <button type="reset" class="btn btn-light border btn-sm">Reset</button>
                    <button type="submit" class="btn btn-primary btn-sm fw-semibold">Save</button>
                </div>
            </form>
        </div>
    </div>
</div>

<div class="modal fade" id="addRoomCatModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-sm modal-dialog-centered">
        <div class="modal-content shadow">
            <div class="modal-header bg-light py-2 px-3 border-bottom">
                <h6 class="modal-title fw-bold text-primary"><i class="bi bi-building"></i> Add Room Category</h6>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <form onsubmit="submitAjaxForm(event, 'add_room_category')">
                <div class="modal-body p-3">
                    <div class="mb-3">
                        <label class="form-label small text-secondary fw-semibold mb-1">Room Category Name *</label>
                        <input type="text" name="room_category_name" class="form-control form-control-sm text-uppercase" placeholder="E.G. PRIVATE AC / ICU" required>
                    </div>
                    <div class="form-check form-switch m-0 pb-3 border-bottom">
                        <input class="form-check-input" type="checkbox" name="status" id="roomCatStatus" checked>
                        <label class="form-check-label small fw-semibold text-secondary" for="roomCatStatus">Active Status</label>
                    </div>
                </div>
                <div class="modal-footer p-2 bg-light d-flex justify-content-between border-top-0">
                    <button type="reset" class="btn btn-light border btn-sm">Reset</button>
                    <button type="submit" class="btn btn-primary btn-sm fw-semibold">Save</button>
                </div>
            </form>
        </div>
    </div>
</div>

<div class="modal fade" id="addIpdUnitModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-sm modal-dialog-centered">
        <div class="modal-content shadow">
            <div class="modal-header bg-light py-2 px-3 border-bottom">
                <h6 class="modal-title fw-bold text-primary"><i class="bi bi-rulers"></i> Add IPD Unit</h6>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <form onsubmit="submitAjaxForm(event, 'add_ipd_unit')">
                <div class="modal-body p-3">
                    <div class="mb-3">
                        <label class="form-label small text-secondary fw-semibold mb-1">Unit Name *</label>
                        <input type="text" name="unit_name" class="form-control form-control-sm text-uppercase" placeholder="E.G. DAY, HOUR, SESSION" maxlength="60" required>
                    </div>
                    <div class="form-check form-switch m-0 pb-3 border-bottom">
                        <input class="form-check-input" type="checkbox" name="status" id="ipdUnitStatus" checked>
                        <label class="form-check-label small fw-semibold text-secondary" for="ipdUnitStatus">Active Status</label>
                    </div>
                </div>
                <div class="modal-footer p-2 bg-light d-flex justify-content-between border-top-0">
                    <button type="reset" class="btn btn-light border btn-sm">Reset</button>
                    <button type="submit" class="btn btn-primary btn-sm fw-semibold">Save</button>
                </div>
            </form>
        </div>
    </div>
</div>

<script>
let allInsurances = <?= json_encode($insurances, JSON_UNESCAPED_UNICODE) ?>;
let allRooms = <?= json_encode($rooms, JSON_UNESCAPED_UNICODE) ?>;

function escapeHtml(value) {
    const div = document.createElement('div');
    div.textContent = value ?? '';
    return div.innerHTML;
}

function submitAjaxForm(e, action) {
    e.preventDefault();
    const form = e.target;
    const data = new FormData(form);
    data.append('ajax_action', action);

    fetch('master_ipd_tariff.php', { method: 'POST', body: data })
        .then(r => r.json())
        .then(res => {
            if (res.success) {
                const modalEl = form.closest('.modal');
                const modal = bootstrap.Modal.getInstance(modalEl);
                if (modal) modal.hide();
                form.reset();
                refreshDropdownMasters(res.unit_value || '');
                Swal.fire({
                    icon: 'success',
                    title: 'Added Successfully',
                    toast: true,
                    position: 'top-end',
                    showConfirmButton: false,
                    timer: 2000
                });
            } else {
                Swal.fire('Error', res.error || 'Could not save', 'error');
            }
        })
        .catch(() => Swal.fire('Error', 'Network error occurred', 'error'));
}

function refreshDropdownMasters(selectUnitVal = '') {
    fetch('?ajax_masters=1', { cache: 'no-store' })
        .then(r => r.json())
        .then(data => {
            if (!data.success) return;

            const srvSel = document.getElementById('service_id');
            const srvVal = srvSel.value;
            let srvHtml = '<option value="">-- Choose Service --</option>';
            (data.services || []).forEach(s => { srvHtml += `<option value="${s.id}">${escapeHtml(s.service_name)}</option>`; });
            srvSel.innerHTML = srvHtml;
            srvSel.value = srvVal;

            const unitSel = document.getElementById('unit_label');
            if (unitSel && Array.isArray(data.ipd_units)) {
                const chosenNew = (typeof selectUnitVal === 'string') ? selectUnitVal : '';
                const targetUnit = chosenNew || unitSel.value || 'day';
                let unitHtml = '';
                data.ipd_units.forEach(u => {
                    const name = String(u.unit_name || '').trim();
                    if (!name) return;
                    unitHtml += `<option value="${escapeHtml(name.toLowerCase())}">${escapeHtml(name.toUpperCase())}</option>`;
                });
                unitSel.innerHTML = unitHtml;
                const wanted = String(targetUnit).trim().toLowerCase();
                if (wanted && !Array.from(unitSel.options).some(o => o.value === wanted)) {
                    const extra = document.createElement('option');
                    extra.value = wanted;
                    extra.textContent = wanted.toUpperCase();
                    unitSel.appendChild(extra);
                }
                if (wanted) {
                    unitSel.value = wanted;
                    try { sessionStorage.setItem('ipd_tariff_form_unit_label', wanted); } catch (e) {}
                }
            }

            const rcSel = document.getElementById('room_category_id');
            const rcVal = rcSel.value;
            let rcHtml = '<option value="">-- All Room Categories --</option>';
            (data.room_categories || []).forEach(rc => { rcHtml += `<option value="${rc.id}">${escapeHtml(rc.category_name)}</option>`; });
            rcSel.innerHTML = rcHtml;
            rcSel.value = rcVal;

            allRooms = data.rooms || [];
            filterRoomDropdown(document.getElementById('room_id').value);

            const catSel = document.getElementById('category_id');
            const catVal = catSel.value;
            let catHtml = '<option value="">-- Choose Category --</option>';
            (data.categories || []).forEach(c => { catHtml += `<option value="${c.id}">${escapeHtml(c.category_name)}</option>`; });
            catSel.innerHTML = catHtml;
            catSel.value = catVal;

            allInsurances = data.insurances || [];
            if (catVal) onCategoryChange();
        })
        .catch(err => console.error('Dropdown refresh error:', err));
}

function toggleRoomFields(show) {
    const chk = document.getElementById('room_wise_toggle');
    const rcCol = document.getElementById('room_category_col');
    const rmCol = document.getElementById('room_col');
    if (chk) chk.checked = !!show;
    if (rcCol) rcCol.style.display = show ? '' : 'none';
    if (rmCol) rmCol.style.display = show ? '' : 'none';
    if (!show) {
        const rcSel = document.getElementById('room_category_id');
        const rmSel = document.getElementById('room_id');
        if (rcSel) rcSel.value = '';
        if (rmSel) rmSel.value = '';
    }
}

function onRoomWiseToggle(checked) {
    toggleRoomFields(checked);
    onCategoryChange();
}

function onChargeHeadChange() {
    const head = document.getElementById('charge_head')?.value || '';
    if (head === 'ROOM') {
        toggleRoomFields(true);
    } else if (Number(document.getElementById('edit_id').value || 0) === 0) {
        const rcVal = document.getElementById('room_category_id')?.value || '';
        const rmVal = document.getElementById('room_id')?.value || '';
        if (!rcVal && !rmVal) toggleRoomFields(false);
    }
    onCategoryChange();
}

function onServiceOrScopeChange() {
    const srvSel = document.getElementById('service_id');
    const opt = srvSel.options[srvSel.selectedIndex];
    const headSel = document.getElementById('charge_head');
    if (opt && srvSel.value && headSel && Number(document.getElementById('edit_id').value || 0) === 0) {
        const u = opt.text.toUpperCase();
        if (u.includes('ROOM') || u.includes('BED') || u.includes('WARD')) headSel.value = 'ROOM';
        else if (u.includes('NURS')) headSel.value = 'NURSING';
        else if (u.includes('O2') || u.includes('OXYGEN')) headSel.value = 'OXYGEN';
        else if (u.includes('MONITOR') || u.includes('VENTILATOR')) headSel.value = 'MONITOR';
        else if (u.includes('CONSUM') || u.includes('DRESS')) headSel.value = 'CONSUMABLES';
        else if (u.includes('ICU') || u.includes('VISIT') || u.includes('CONSULT') || u.includes('IPD')) headSel.value = 'DOCTOR';
        else headSel.value = 'MANUAL';
        toggleRoomFields(headSel.value === 'ROOM');
    }
    onCategoryChange();
}

function filterRoomDropdown(preserveRoomId = '') {
    const rcId = document.getElementById('room_category_id').value;
    const roomSel = document.getElementById('room_id');
    const curVal = preserveRoomId || roomSel.value;
    let html = '<option value="">-- All Rooms in Category --</option>';
    allRooms.forEach(rm => {
        if (!rcId || String(rm.category_id) === String(rcId)) {
            html += `<option value="${rm.id}" data-cat="${rm.category_id}">${escapeHtml(rm.room_no)}</option>`;
        }
    });
    roomSel.innerHTML = html;
    if (curVal && Array.from(roomSel.options).some(o => o.value === String(curVal))) {
        roomSel.value = curVal;
    } else {
        roomSel.value = '';
    }
}

function onRoomCategoryChange() {
    filterRoomDropdown();
    onCategoryChange();
}

function isAutoCheckInsuranceCategory() {
    const catSel = document.getElementById('category_id');
    if (!catSel || catSel.selectedIndex < 0) return false;
    const catText = String(catSel.options[catSel.selectedIndex].text || '').trim().toUpperCase();
    return /\b(GENERAL|GEN)\b/.test(catText);
}

function onCategoryChange(selectedInsIds = null) {
    const catId     = document.getElementById('category_id').value;
    const serviceId = document.getElementById('service_id').value;
    const roomCatId = document.getElementById('room_category_id').value || 0;
    const roomId    = document.getElementById('room_id').value || 0;
    const container = document.getElementById('insurance_container');
    const listDiv   = document.getElementById('insurance_list');

    listDiv.innerHTML = '';
    if (!catId) {
        container.style.display = 'none';
        return;
    }

    const filtered = allInsurances.filter(ins => String(ins.category_id) === String(catId));
    if (filtered.length === 0) {
        listDiv.innerHTML = '<div class="text-muted small">No specific insurances found for this category. Rate will apply to Base Category.</div>';
        container.style.display = 'block';
        return;
    }

    renderInsuranceList(filtered, selectedInsIds, [], false);
    container.style.display = 'block';

    if (serviceId && catId) {
        fetch('?ajax_tariffs=1'
            + '&service_id=' + encodeURIComponent(serviceId)
            + '&room_category_id=' + encodeURIComponent(roomCatId)
            + '&room_id=' + encodeURIComponent(roomId)
            + '&category_id=' + encodeURIComponent(catId), { cache: 'no-store' })
            .then(r => r.json())
            .then(data => {
                if (!data.success) return;
                renderInsuranceList(filtered, selectedInsIds, data.used_insurance_ids || [], !!data.base_exists);
            })
            .catch(() => {});
    }
}

function renderInsuranceList(filtered, selectedInsIds, usedInsuranceIds, baseExists) {
    const listDiv = document.getElementById('insurance_list');
    const isEdit = Number(document.getElementById('edit_id').value || 0) > 0;
    const usedSet = new Set((usedInsuranceIds || []).map(String));
    const autoCheckAll = !isEdit && selectedInsIds === null && isAutoCheckInsuranceCategory();
    const explicitSet = Array.isArray(selectedInsIds)
        ? new Set(selectedInsIds.map(String))
        : (selectedInsIds ? new Set([String(selectedInsIds)]) : null);

    let html = `
        <div class="col-12 mb-1">
            <div class="form-check border-bottom pb-2">
                <input class="form-check-input" type="checkbox" id="selectAllIns" onchange="toggleAllIns(this)" ${baseExists && !isEdit ? 'disabled' : ''}>
                <label class="form-check-label fw-bold text-dark small" for="selectAllIns">
                    Select All Available Insurances
                </label>
            </div>
        </div>
    `;

    filtered.forEach(ins => {
        const alreadyUsed = usedSet.has(String(ins.id));
        const isSelectedExplicit = explicitSet ? explicitSet.has(String(ins.id)) : false;
        const disabled = !isEdit && alreadyUsed && !isSelectedExplicit;
        const checked = (!disabled && (isSelectedExplicit || autoCheckAll)) ? 'checked' : '';

        html += `
            <div class="col-lg-3 col-md-4 col-sm-6">
                <div class="form-check">
                    <input class="form-check-input ins-chk" type="checkbox" name="insurance_ids[]" value="${ins.id}" id="ins_${ins.id}" ${checked} ${disabled ? 'disabled' : ''}>
                    <label class="form-check-label small ${disabled ? 'text-muted' : ''}" for="ins_${ins.id}">
                        ${escapeHtml(ins.insurance_name)}
                        ${disabled ? '<span class="badge bg-secondary ms-1">Already Added</span>' : ''}
                    </label>
                </div>
            </div>
        `;
    });

    if (baseExists && !isEdit) {
        html += `
            <div class="col-12 mt-2">
                <div class="alert alert-warning py-2 mb-0 small">
                    Base Category tariff already exists for this Service + Room + Category. Select specific remaining insurances to map.
                </div>
            </div>
        `;
    }

    listDiv.innerHTML = html;
    updateSelectAll();
}

function toggleAllIns(source) {
    document.querySelectorAll('.ins-chk:not(:disabled)').forEach(cb => { cb.checked = source.checked; });
    saveIpdFormInsuranceState();
}

function updateSelectAll() {
    const selectAll = document.getElementById('selectAllIns');
    if (!selectAll) return;
    const enabled = document.querySelectorAll('.ins-chk:not(:disabled)');
    if (enabled.length === 0) {
        selectAll.checked = false;
        selectAll.disabled = true;
        return;
    }
    const checked = document.querySelectorAll('.ins-chk:not(:disabled):checked');
    selectAll.checked = (checked.length === enabled.length);
}

document.addEventListener('change', e => {
    if (e.target.classList.contains('ins-chk')) {
        updateSelectAll();
        saveIpdFormInsuranceState();
    }
});

document.getElementById('searchInput')?.addEventListener('keyup', function () {
    const val = this.value.toLowerCase().trim();
    document.querySelectorAll('#tariffTable tbody tr').forEach(tr => {
        tr.style.display = tr.innerText.toLowerCase().includes(val) ? '' : 'none';
    });
});

function editRowFromJson(button) {
    const raw = button?.getAttribute('data-row');
    if (!raw) return;
    editRow(JSON.parse(raw));
}

function editRow(data) {
    if (!data || !data.tariff_id) return;
    document.getElementById('edit_id').value = data.tariff_id;
    document.getElementById('service_id').value = data.service_id || '';
    document.getElementById('charge_head').value = data.charge_head || 'MANUAL';
    const unitSel = document.getElementById('unit_label');
    const unitVal = String(data.unit_label || 'day').trim().toLowerCase() || 'day';
    if (unitSel) {
        if (!Array.from(unitSel.options).some(o => o.value === unitVal)) {
            const extraOpt = document.createElement('option');
            extraOpt.value = unitVal;
            extraOpt.textContent = unitVal.toUpperCase();
            unitSel.appendChild(extraOpt);
        }
        unitSel.value = unitVal;
    }
    const hasRoomScope = !!(data.room_category_id || data.room_id || data.charge_head === 'ROOM');
    toggleRoomFields(hasRoomScope);
    document.getElementById('room_category_id').value = data.room_category_id || '';
    filterRoomDropdown(data.room_id ? String(data.room_id) : '');
    document.getElementById('category_id').value = data.category_id || '';
    document.getElementById('rate').value = data.rate ?? '0.00';
    document.getElementById('status').checked = parseInt(data.status, 10) === 1;

    document.getElementById('formTitle').innerHTML = '<i class="bi bi-pencil-square text-warning me-1"></i> Edit IPD Service Tariff';
    document.getElementById('btnSubmit').innerText = 'Update Tariff';
    onCategoryChange(data.insurance_id ? [parseInt(data.insurance_id, 10)] : []);
    window.scrollTo({ top: 0, behavior: 'smooth' });
}

function resetForm() {
    const PREFIX = 'ipd_tariff_form_';
    const clearStorage = () => {
        ['service_id', 'charge_head', 'unit_label', 'room_wise_toggle', 'room_category_id', 'room_id', 'category_id', 'rate', 'status', 'edit_id', 'insurance_ids'].forEach(k => {
            try { sessionStorage.removeItem(PREFIX + k); } catch (e) {}
        });
    };
    clearStorage();
    document.getElementById('edit_id').value = '0';
    document.getElementById('formTitle').innerHTML = '<i class="bi bi-hospital text-primary me-1"></i> Add IPD Service Tariff (Bed, Nursing, Oxygen, Procedures)';
    document.getElementById('btnSubmit').innerText = 'Save Tariff';
    document.getElementById('insurance_container').style.display = 'none';
    document.getElementById('insurance_list').innerHTML = '';
    setTimeout(() => {
        clearStorage();
        toggleRoomFields(false);
        filterRoomDropdown();
    }, 10);
}

function saveIpdFormInsuranceState() {
    try {
        const selected = [];
        document.querySelectorAll('.ins-chk:checked').forEach(cb => selected.push(parseInt(cb.value, 10)));
        sessionStorage.setItem('ipd_tariff_form_insurance_ids', JSON.stringify(selected));
    } catch (e) {}
}

(function () {
    const form = document.getElementById('ipdTariffForm');
    if (!form) return;

    const STORAGE_PREFIX = 'ipd_tariff_form_';
    const fieldIds = ['service_id', 'charge_head', 'unit_label', 'room_wise_toggle', 'room_category_id', 'room_id', 'category_id', 'rate', 'status', 'edit_id'];
    let restoring = true;

    function saveFormState() {
        if (restoring) return;
        try {
            fieldIds.forEach(id => {
                const el = document.getElementById(id);
                if (!el) return;
                const value = el.type === 'checkbox' ? (el.checked ? '1' : '0') : el.value;
                sessionStorage.setItem(STORAGE_PREFIX + id, value);
            });
        } catch (e) {}
    }

    function restoreFormState() {
        try {
            const editSaved = sessionStorage.getItem(STORAGE_PREFIX + 'edit_id');
            const isEditRestored = editSaved && parseInt(editSaved, 10) > 0;

            ['service_id', 'charge_head', 'unit_label', 'room_wise_toggle', 'room_category_id', 'category_id', 'rate', 'status'].forEach(id => {
                const el = document.getElementById(id);
                if (!el) return;
                const saved = sessionStorage.getItem(STORAGE_PREFIX + id);
                if (saved === null) return;
                if (el.type === 'checkbox') {
                    el.checked = (saved === '1');
                } else {
                    el.value = saved;
                }
            });

            const roomToggle = document.getElementById('room_wise_toggle');
            toggleRoomFields(!!(roomToggle && roomToggle.checked));

            const savedRoomId = sessionStorage.getItem(STORAGE_PREFIX + 'room_id') || '';
            filterRoomDropdown(savedRoomId);

            if (isEditRestored) {
                document.getElementById('edit_id').value = editSaved;
                document.getElementById('formTitle').innerHTML = '<i class="bi bi-pencil-square text-warning me-1"></i> Edit IPD Service Tariff';
                document.getElementById('btnSubmit').innerText = 'Update Tariff';
            } else {
                document.getElementById('edit_id').value = '0';
            }

            const catSel = document.getElementById('category_id');
            if (catSel && catSel.value) {
                let explicitIds = null;
                if (isEditRestored) {
                    const savedIns = sessionStorage.getItem(STORAGE_PREFIX + 'insurance_ids');
                    try { explicitIds = savedIns ? JSON.parse(savedIns) : []; } catch (e) { explicitIds = []; }
                }
                onCategoryChange(explicitIds);
            }
        } catch (e) {}
    }

    fieldIds.forEach(id => {
        const el = document.getElementById(id);
        if (!el) return;
        el.addEventListener('change', saveFormState);
        el.addEventListener('input', saveFormState);
    });

    const origRoomToggle = window.onRoomWiseToggle;
    window.onRoomWiseToggle = function (checked) {
        if (typeof origRoomToggle === 'function') origRoomToggle(checked);
        saveFormState();
    };

    const origRoomCatChange = window.onRoomCategoryChange;
    window.onRoomCategoryChange = function () {
        if (typeof origRoomCatChange === 'function') origRoomCatChange();
        saveFormState();
    };

    const origServiceScope = window.onServiceOrScopeChange;
    window.onServiceOrScopeChange = function () {
        if (typeof origServiceScope === 'function') origServiceScope();
        saveFormState();
    };

    const origChargeHead = window.onChargeHeadChange;
    window.onChargeHeadChange = function () {
        if (typeof origChargeHead === 'function') origChargeHead();
        saveFormState();
    };

    const origCatChange = window.onCategoryChange;
    window.onCategoryChange = function (selectedInsIds = null) {
        if (typeof origCatChange === 'function') origCatChange(selectedInsIds);
        setTimeout(() => {
            saveFormState();
            saveIpdFormInsuranceState();
            updateSelectAll();
        }, 40);
    };

    form.addEventListener('submit', function () {
        saveFormState();
        try {
            // After updating or saving, return cleanly to Add mode while preserving service/room/category/rate
            sessionStorage.setItem(STORAGE_PREFIX + 'edit_id', '0');
            sessionStorage.removeItem(STORAGE_PREFIX + 'insurance_ids');
        } catch (e) {}
    });

    restoreFormState();
    restoring = false;
})();

window.addEventListener('focus', refreshDropdownMasters);

function confirmToggle(id, currentStatus) {
    const actionTxt = (currentStatus === 1) ? 'Deactivate' : 'Activate';
    Swal.fire({
        title: actionTxt + ' Tariff?',
        text: 'This will ' + actionTxt.toLowerCase() + ' the selected IPD tariff rate.',
        icon: 'warning',
        showCancelButton: true,
        confirmButtonColor: currentStatus === 1 ? '#dc3545' : '#198754',
        confirmButtonText: 'Yes, ' + actionTxt + '!'
    }).then(res => {
        if (res.isConfirmed) {
            window.location.href = '?toggle_status=' + id + '&st=' + currentStatus;
        }
    });
}

function confirmDelete(id) {
    Swal.fire({
        title: 'Delete Tariff Rule?',
        text: 'This cannot be undone.',
        icon: 'warning',
        showCancelButton: true,
        confirmButtonColor: '#dc3545',
        confirmButtonText: 'Yes, Delete!'
    }).then(res => {
        if (res.isConfirmed) {
            window.location.href = '?delete_id=' + id;
        }
    });
}

document.addEventListener('DOMContentLoaded', function () {
    <?php if (isset($_SESSION['swal_success'])): ?>
        Swal.fire({
            icon: 'success',
            title: 'Success!',
            text: <?= json_encode($_SESSION['swal_success']) ?>,
            timer: 3000,
            showConfirmButton: false,
            toast: true,
            position: 'top-end'
        });
        <?php unset($_SESSION['swal_success']); ?>
    <?php endif; ?>
    <?php if (isset($_SESSION['swal_error'])): ?>
        Swal.fire({
            icon: 'error',
            title: 'Error!',
            text: <?= json_encode($_SESSION['swal_error']) ?>,
            confirmButtonColor: '#d33'
        });
        <?php unset($_SESSION['swal_error']); ?>
    <?php endif; ?>
});
</script>

<?php require_once __DIR__ . '/layout_footer.php'; ?>
