<?php
// admin/master_ipd_units.php
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

require_once __DIR__ . '/../config/tenant_db.php';
require_once __DIR__ . '/../config/audit_helper.php';
require_once __DIR__ . '/../config/ipd_billing_helper.php';

$page_title = "IPD Unit Master";

$org_id     = (int)($_SESSION['org_id'] ?? 1);
$center_id  = (int)($_SESSION['center_id'] ?? 1);
$created_by = (int)($_SESSION['user_id'] ?? 0);

try {
    his_ensure_default_ipd_units($tenant_pdo, $org_id, $center_id, $created_by);
} catch (Throwable $e) {
    $_SESSION['swal_error'] = 'Database setup error: ' . $e->getMessage();
}

// Save / Update
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action_ipd_unit'])) {
    $unit_name = strtoupper(preg_replace('/\s+/', ' ', trim((string)($_POST['unit_name'] ?? ''))));
    $status    = isset($_POST['status']) ? 1 : 0;
    $edit_id   = (int)($_POST['edit_id'] ?? 0);

    if ($unit_name === '') {
        $_SESSION['swal_error'] = 'IPD Unit Name is required.';
    } else {
        try {
            $dupStmt = $tenant_pdo->prepare("
                SELECT id
                FROM master_ipd_units
                WHERE org_id = ? AND center_id = ? AND UPPER(TRIM(unit_name)) = UPPER(TRIM(?)) AND id != ?
                LIMIT 1
            ");
            $dupStmt->execute([$org_id, $center_id, $unit_name, $edit_id]);
            if ($dupStmt->fetch()) {
                $_SESSION['swal_error'] = 'This IPD unit already exists. Please enter a different name.';
            } else {
                if ($edit_id > 0) {
                    $oldSt = $tenant_pdo->prepare("SELECT unit_name, status FROM master_ipd_units WHERE id = ? AND org_id = ? AND center_id = ? LIMIT 1");
                    $oldSt->execute([$edit_id, $org_id, $center_id]);
                    $oldRow = $oldSt->fetch(PDO::FETCH_ASSOC) ?: [];

                    $stmt = $tenant_pdo->prepare("
                        UPDATE master_ipd_units
                        SET unit_name = ?, status = ?
                        WHERE id = ? AND org_id = ? AND center_id = ?
                    ");
                    $stmt->execute([$unit_name, $status, $edit_id, $org_id, $center_id]);

                    audit_log_event($tenant_pdo, [
                        'org_id' => $org_id,
                        'center_id' => $center_id,
                        'user_id' => $created_by,
                        'action_type' => 'UPDATE',
                        'module_name' => 'IPD UNIT MASTER',
                        'table_name' => 'master_ipd_units',
                        'record_id' => $edit_id,
                        'reason' => 'IPD unit updated',
                        'changes' => [
                            ['field_name' => 'unit_name', 'old_value' => $oldRow['unit_name'] ?? null, 'new_value' => $unit_name],
                            ['field_name' => 'status', 'old_value' => $oldRow['status'] ?? null, 'new_value' => $status],
                        ],
                    ]);
                    $_SESSION['swal_success'] = 'IPD unit updated successfully.';
                } else {
                    $stmt = $tenant_pdo->prepare("
                        INSERT INTO master_ipd_units (org_id, center_id, unit_name, status, created_by)
                        VALUES (?, ?, ?, ?, ?)
                    ");
                    $stmt->execute([$org_id, $center_id, $unit_name, $status, $created_by ?: null]);
                    $newId = (int)$tenant_pdo->lastInsertId();

                    audit_log_event($tenant_pdo, [
                        'org_id' => $org_id,
                        'center_id' => $center_id,
                        'user_id' => $created_by,
                        'action_type' => 'INSERT',
                        'module_name' => 'IPD UNIT MASTER',
                        'table_name' => 'master_ipd_units',
                        'record_id' => $newId,
                        'reason' => 'New IPD unit added',
                        'changes' => [
                            ['field_name' => 'unit_name', 'old_value' => null, 'new_value' => $unit_name],
                            ['field_name' => 'status', 'old_value' => null, 'new_value' => $status],
                        ],
                    ]);
                    $_SESSION['swal_success'] = 'IPD unit added successfully.';
                }

                header("Location: master_ipd_units.php");
                exit;
            }
        } catch (PDOException $e) {
            $_SESSION['swal_error'] = 'Database Error: ' . $e->getMessage();
        }
    }
}

// Toggle Status
if (isset($_GET['toggle_status'])) {
    $id = (int)$_GET['toggle_status'];
    $st = ((int)($_GET['st'] ?? 1) === 1) ? 0 : 1;

    $tenant_pdo->prepare("
        UPDATE master_ipd_units
        SET status = ?
        WHERE id = ? AND org_id = ? AND center_id = ?
    ")->execute([$st, $id, $org_id, $center_id]);

    $_SESSION['swal_success'] = 'IPD unit status updated successfully.';
    header("Location: master_ipd_units.php");
    exit;
}

// List
$listStmt = $tenant_pdo->prepare("
    SELECT *
    FROM master_ipd_units
    WHERE org_id = ? AND center_id = ?
    ORDER BY id DESC
");
$listStmt->execute([$org_id, $center_id]);
$ipd_units = $listStmt->fetchAll(PDO::FETCH_ASSOC) ?: [];

require_once __DIR__ . '/layout_header.php';
?>

<script src="https://cdn.jsdelivr.net/npm/sweetalert2@11"></script>

<div class="row g-3">
    <!-- Left Column: Add / Edit IPD Unit -->
    <div class="col-lg-4">
        <div class="card border shadow-sm">
            <div class="card-header bg-white py-2 px-3 border-bottom d-flex justify-content-between align-items-center">
                <span class="fw-bold small text-dark" id="formTitle">
                    <i class="bi bi-rulers text-primary me-1"></i> Add IPD Unit
                </span>
                <a href="master_ipd_tariff.php" class="btn btn-outline-secondary btn-sm py-0 px-2" style="font-size:11px;">
                    <i class="bi bi-hospital me-1"></i> IPD Tariff Master
                </a>
            </div>
            <div class="card-body p-3">
                <form method="POST" action="" id="ipdUnitForm">
                    <input type="hidden" name="action_ipd_unit" value="1">
                    <input type="hidden" name="edit_id" id="edit_id" value="0">

                    <div class="mb-3">
                        <label class="form-label small fw-semibold text-secondary mb-1">IPD Unit Name *</label>
                        <input
                            type="text"
                            name="unit_name"
                            id="unit_name"
                            class="form-control form-control-sm text-uppercase"
                            placeholder="E.G. DAY, HOUR, SHIFT, VISIT"
                            maxlength="60"
                            required
                            autofocus
                        >
                        <div id="unitNameFeedback" class="small mt-1"></div>
                    </div>

                    <div class="form-check form-switch mb-3">
                        <input class="form-check-input" type="checkbox" name="status" id="status" checked>
                        <label class="form-check-label small fw-semibold text-secondary" for="status">Active Status</label>
                    </div>

                    <div class="d-flex gap-2 border-top pt-2">
                        <button type="reset" class="btn btn-light btn-sm border px-3" onclick="resetForm()">Reset</button>
                        <button type="submit" class="btn btn-primary btn-sm flex-fill fw-semibold" id="btnSubmit">Save IPD Unit</button>
                    </div>
                </form>
            </div>
        </div>
    </div>

    <!-- Right Column: IPD Units Directory -->
    <div class="col-lg-8">
        <div class="card border shadow-sm">
            <div class="card-header bg-white py-2 px-3 border-bottom d-flex justify-content-between align-items-center flex-wrap gap-2">
                <div class="d-flex align-items-center gap-2">
                    <span class="fw-bold small text-dark"><i class="bi bi-list-task text-primary me-1"></i> IPD Units Directory</span>
                    <span class="badge bg-light text-secondary border" id="recordCount"><?= count($ipd_units) ?> Records</span>
                </div>
                <div style="width: 240px;">
                    <input type="text" id="searchUnit" class="form-control form-control-sm" placeholder="Search IPD units...">
                </div>
            </div>
            <div class="card-body p-0">
                <div class="table-responsive" style="max-height: 70vh; overflow-y: auto;">
                    <table class="table table-hover align-middle mb-0 small" id="unitsTable">
                        <thead class="table-light sticky-top">
                            <tr>
                                <th class="ps-3" style="width: 70px;">#</th>
                                <th>Unit Name</th>
                                <th style="width: 120px;">Status</th>
                                <th class="text-end pe-3" style="width: 90px;">Action</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php if (empty($ipd_units)): ?>
                                <tr><td colspan="4" class="text-center py-4 text-muted">No IPD units found.</td></tr>
                            <?php else: ?>
                                <?php foreach ($ipd_units as $u): ?>
                                    <?php $isAct = ((int)$u['status'] === 1); ?>
                                    <tr>
                                        <td class="ps-3 font-monospace">#<?= (int)$u['id'] ?></td>
                                        <td class="fw-bold text-dark text-uppercase"><?= htmlspecialchars($u['unit_name']) ?></td>
                                        <td>
                                            <a href="javascript:void(0)"
                                               onclick="confirmToggle(<?= (int)$u['id'] ?>, <?= (int)$u['status'] ?>)"
                                               class="badge text-decoration-none <?= $isAct ? 'bg-success-subtle text-success border border-success-subtle' : 'bg-danger-subtle text-danger border border-danger-subtle' ?>">
                                                <?= $isAct ? 'Active' : 'Inactive' ?>
                                            </a>
                                        </td>
                                        <td class="text-end pe-3">
                                            <button type="button"
                                                    class="btn btn-outline-primary btn-sm py-0 px-2"
                                                    data-row='<?= htmlspecialchars(json_encode($u), ENT_QUOTES, 'UTF-8') ?>'
                                                    onclick="editRowFromBtn(this)"
                                                    title="Edit">
                                                <i class="bi bi-pencil"></i>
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

<script>
const unitInput = document.getElementById('unit_name');
const unitForm = document.getElementById('ipdUnitForm');
const unitFeedback = document.getElementById('unitNameFeedback');
const unitSubmit = document.getElementById('btnSubmit');

function checkDuplicateUnit() {
    const value = (unitInput.value || '').trim().replace(/\s+/g, ' ').toUpperCase();
    const editingId = parseInt(document.getElementById('edit_id').value || '0', 10);
    let duplicate = false;
    if (value) {
        document.querySelectorAll('#unitsTable tbody tr').forEach(row => {
            if (row.cells.length < 2) return;
            const rowId = parseInt((row.cells[0].textContent || '').replace('#', '').trim(), 10) || 0;
            const existingName = (row.cells[1].textContent || '').trim().replace(/\s+/g, ' ').toUpperCase();
            if (existingName === value && rowId !== editingId) {
                duplicate = true;
            }
        });
    }
    if (duplicate) {
        unitInput.classList.add('is-invalid');
        unitFeedback.textContent = 'This IPD unit already exists. Please enter a different name.';
        unitFeedback.className = 'small mt-1 text-danger fw-semibold';
        unitSubmit.disabled = true;
    } else {
        unitInput.classList.remove('is-invalid');
        unitFeedback.textContent = '';
        unitFeedback.className = 'small mt-1';
        unitSubmit.disabled = false;
    }
    return !duplicate;
}

unitInput.addEventListener('input', checkDuplicateUnit);
unitForm.addEventListener('submit', function (event) {
    if (!checkDuplicateUnit()) {
        event.preventDefault();
        unitInput.focus();
    }
});

function editRowFromBtn(btn) {
    const raw = btn.getAttribute('data-row');
    if (!raw) return;
    const d = JSON.parse(raw);
    document.getElementById('edit_id').value = d.id || '0';
    document.getElementById('unit_name').value = d.unit_name || '';
    document.getElementById('status').checked = parseInt(d.status, 10) === 1;
    document.getElementById('formTitle').innerHTML = '<i class="bi bi-pencil-square text-warning me-1"></i> Edit IPD Unit';
    document.getElementById('btnSubmit').innerText = 'Update IPD Unit';
    checkDuplicateUnit();
    document.getElementById('unit_name').focus();
}

function resetForm() {
    setTimeout(() => {
        document.getElementById('edit_id').value = '0';
        document.getElementById('formTitle').innerHTML = '<i class="bi bi-rulers text-primary me-1"></i> Add IPD Unit';
        document.getElementById('btnSubmit').innerText = 'Save IPD Unit';
        checkDuplicateUnit();
        document.getElementById('unit_name').focus();
    }, 10);
}

document.getElementById('searchUnit').addEventListener('keyup', function () {
    const filter = this.value.toUpperCase().trim();
    let visibleCount = 0;
    document.querySelectorAll('#unitsTable tbody tr').forEach(row => {
        if (row.cells.length < 2) return;
        const unitCell = row.querySelector('td:nth-child(2)');
        const txt = (unitCell ? unitCell.textContent : '').toUpperCase();
        const match = txt.indexOf(filter) > -1;
        row.style.display = match ? '' : 'none';
        if (match) visibleCount++;
    });
    document.getElementById('recordCount').innerText = visibleCount + ' Records';
});

function confirmToggle(id, currentStatus) {
    const actionTxt = (currentStatus === 1) ? 'Deactivate' : 'Activate';
    Swal.fire({
        title: actionTxt + ' IPD Unit?',
        text: 'This will ' + actionTxt.toLowerCase() + ' the selected IPD unit.',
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

document.addEventListener('DOMContentLoaded', function () {
    <?php if (isset($_SESSION['swal_success'])): ?>
        Swal.fire({
            icon: 'success',
            title: 'Success!',
            text: <?= json_encode($_SESSION['swal_success']) ?>,
            timer: 2500,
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
