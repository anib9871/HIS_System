<?php
// admin/org_profile.php
error_reporting(E_ALL);
ini_set('display_errors', 1);

// Start session if not already started
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

$page_title = "Organization Profile";

require_once __DIR__ . '/../config/tenant_db.php';
require_once __DIR__ . '/../config/uhid_helper.php';

// 1. Ensure table and columns exist safely
try {
    $tenant_pdo->exec("
        CREATE TABLE IF NOT EXISTS org_profile (
            id INT AUTO_INCREMENT PRIMARY KEY,
            org_name VARCHAR(150) NOT NULL,
            mnemonic VARCHAR(4) NULL,
            tagline VARCHAR(255) NULL,
            email VARCHAR(100) NULL,
            phone VARCHAR(30) NULL,
            address TEXT NULL,
            state_id INT NULL,
            city_id INT NULL,
            pincode VARCHAR(20) NULL,
            gst_no VARCHAR(30) NULL,
            status TINYINT(1) DEFAULT 1,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
        ) ENGINE=InnoDB;
    ");

    $ensureOrgCol = function (string $col, string $def) use ($tenant_pdo): void {
        $chkCol = $tenant_pdo->prepare("SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'org_profile' AND COLUMN_NAME = ?");
        $chkCol->execute([$col]);
        if ((int)$chkCol->fetchColumn() === 0) {
            $tenant_pdo->exec("ALTER TABLE `org_profile` ADD COLUMN `{$col}` {$def}");
        }
    };
    $ensureOrgCol('mnemonic', 'VARCHAR(4) NULL AFTER org_name');
    $ensureOrgCol('gst_no', 'VARCHAR(30) NULL AFTER pincode');
    $ensureOrgCol('state_id', 'INT NULL AFTER address');
    $ensureOrgCol('city_id', 'INT NULL AFTER state_id');

    $hasLegacyCity = $tenant_pdo->query("SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'org_profile' AND COLUMN_NAME = 'city'")->fetchColumn();
    if ((int)$hasLegacyCity > 0) {
        $tenant_pdo->exec("
            UPDATE org_profile o
            INNER JOIN master_city mc ON UPPER(TRIM(mc.city_name)) = UPPER(TRIM(o.city))
            SET o.city_id = mc.id
            WHERE o.city_id IS NULL AND o.city IS NOT NULL AND TRIM(o.city) <> ''
        ");
        $tenant_pdo->exec("ALTER TABLE `org_profile` DROP COLUMN `city`");
    }
} catch (Exception $e) {}

// 2. Handle Form Submission & Update
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['save_org'])) {
    $org_name = trim($_POST['org_name'] ?? '');
    $mnemonic = strtoupper(preg_replace('/[^A-Z0-9]/i', '', trim($_POST['mnemonic'] ?? '')));
    $tagline  = trim($_POST['tagline'] ?? '');
    $email    = trim($_POST['email'] ?? '');
    $phone    = trim($_POST['phone'] ?? '');
    $address  = trim($_POST['address'] ?? '');
    
    $state_id = !empty($_POST['state_id']) ? (int)$_POST['state_id'] : null; 
    $city_id  = !empty($_POST['city_id']) ? (int)$_POST['city_id'] : null; 
    
    $pincode  = trim($_POST['pincode'] ?? '');
    $gst_no   = trim($_POST['gst_no'] ?? '');

    if (empty($org_name)) {
        $_SESSION['swal_error'] = "Hospital / Organization Name is required.";
    } elseif (mb_strlen($mnemonic) > 4) {
        $_SESSION['swal_error'] = "Mnemonic code cannot exceed 4 characters.";
    } else {
        try {
            // A. Update in Tenant DB
            $chk = $tenant_pdo->query("SELECT COUNT(*) FROM org_profile WHERE id = 1")->fetchColumn();
            
            if ($chk > 0) {
                $stmt = $tenant_pdo->prepare("
                    UPDATE org_profile 
                    SET org_name = ?, mnemonic = ?, tagline = ?, email = ?, phone = ?, address = ?, state_id = ?, city_id = ?, pincode = ?, gst_no = ?
                    WHERE id = 1
                ");
                $stmt->execute([$org_name, $mnemonic, $tagline, $email, $phone, $address, $state_id, $city_id, $pincode, $gst_no]);
            } else {
                $stmt = $tenant_pdo->prepare("
                    INSERT INTO org_profile (id, org_name, mnemonic, tagline, email, phone, address, state_id, city_id, pincode, gst_no)
                    VALUES (1, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
                ");
                $stmt->execute([$org_name, $mnemonic, $tagline, $email, $phone, $address, $state_id, $city_id, $pincode, $gst_no]);
            }
            
            // B. UPDATE SESSION SO IT REFLECTS IN UI INSTANTLY (Header & Sidebar)
            $_SESSION['org_name'] = $org_name;
            $_SESSION['mnemonic'] = $mnemonic;

            // C. SYNC WITH MASTER DB (Cloud mode only)
            if (function_exists('his_is_cloud_mode') && his_is_cloud_mode()) {
                try {
                    require_once __DIR__ . '/../config/master_db.php';
                    if (isset($master_pdo) && isset($_SESSION['org_id'])) {
                        $master_stmt = $master_pdo->prepare("UPDATE master_organization SET org_name = ? WHERE org_id = ?");
                        $master_stmt->execute([$org_name, $_SESSION['org_id']]);
                    }
                } catch (Exception $em) {}
            }

            $_SESSION['swal_success'] = "Hospital profile details successfully updated!";
            header("Location: org_profile.php");
            exit;
        } catch (PDOException $e) {
            $_SESSION['swal_error'] = "Database Error: " . $e->getMessage();
        }
    }
}

// 3. Fetch Current Tenant Profile Data
$org = $tenant_pdo->query("SELECT * FROM org_profile WHERE id = 1")->fetch() ?: [];

// 4. Fetch Active States from master_states for Dropdown
$states = [];
try {
    $states = $tenant_pdo->query("SELECT id, state_name FROM master_states WHERE status = 1 ORDER BY state_name ASC")->fetchAll();
} catch (Exception $e) {}

// 5. Fetch Active Cities from master_city to be filtered via JS
$cities = [];
try {
    $cities = $tenant_pdo->query("SELECT id, state_id, city_name FROM master_city WHERE status = 1 ORDER BY city_name ASC")->fetchAll();
} catch (Exception $e) {}

$val_org_name = $org['org_name'] ?? ($_SESSION['org_name'] ?? '');
$val_mnemonic = $org['mnemonic'] ?? ($_SESSION['mnemonic'] ?? '');
$preview_center_code = his_get_center_code($tenant_pdo, (int)($_SESSION['center_id'] ?? 1));
$preview_fy_code = his_get_fy_code($tenant_pdo, (int)($_SESSION['org_id'] ?? 1), (int)($_SESSION['center_id'] ?? 1));
$preview_org_code = his_clean_uhid_segment($val_mnemonic, his_get_org_mnemonic($tenant_pdo), 4);

require_once __DIR__ . '/layout_header.php';
?>

<!-- SweetAlert2 CDN -->
<script src="https://cdn.jsdelivr.net/npm/sweetalert2@11"></script>

<div class="row justify-content-center">
    <div class="col-xl-9 col-lg-10">
        <div class="card border-0 shadow-sm rounded-3">
            
            <div class="card-header bg-white py-2 px-3 border-bottom d-flex align-items-center">
                <span class="fw-bold text-dark small d-flex align-items-center gap-2">
                    <i class="bi bi-hospital text-primary fs-6"></i>
                    <span>Hospital / Facility Master Configuration</span>
                </span>
            </div>

            <div class="card-body p-3">
                <form method="POST" action="" onsubmit="return validateMnemonicForm()">
                    <input type="hidden" name="save_org" value="1">

                    <div class="p-3 mb-3 rounded-2 bg-light border">
                        <div class="d-flex align-items-center gap-2 mb-2 pb-1 border-bottom">
                            <i class="bi bi-info-circle-fill text-primary" style="font-size: 0.85rem;"></i>
                            <span class="text-uppercase fw-bold text-secondary" style="font-size: 0.72rem; letter-spacing: 0.5px;">Identity & Registration</span>
                        </div>
                        
                        <div class="row g-2">
                            <div class="col-md-8">
                                <label class="form-label small fw-semibold text-secondary mb-1">
                                    Organization / Hospital Name <span class="text-danger">*</span>
                                </label>
                                <!-- text-uppercase for auto caps -->
                                <input type="text" name="org_name" class="form-control form-control-sm fw-bold text-uppercase" 
                                       value="<?= htmlspecialchars($val_org_name) ?>" required>
                            </div>
                            <div class="col-md-4">
                                <label class="form-label small fw-semibold text-secondary mb-1">
                                    Mnemonic / Code <span class="text-muted font-monospace" style="font-size: 0.7rem;">(Max 4 Chars)</span>
                                </label>
                                <input type="text" name="mnemonic" id="mnemonic_input" class="form-control form-control-sm fw-bold text-primary font-monospace text-uppercase" 
                                       value="<?= htmlspecialchars($val_mnemonic) ?>" maxlength="4" oninput="checkMnemonicLength(this)">
                                <div class="text-muted mt-1" style="font-size: 0.7rem;">
                                    UHID Format: <span id="uhid_preview" class="fw-bold font-monospace text-dark"><?= htmlspecialchars("{$preview_org_code}-{$preview_center_code}-{$preview_fy_code}-1") ?></span>
                                </div>
                            </div>
                        </div>
                    </div>

                    <div class="row g-2 mb-2">
                        <div class="col-md-6">
                            <label class="form-label small fw-semibold text-secondary mb-1">Tagline / Slogan</label>
                            <input type="text" name="tagline" class="form-control form-control-sm" 
                                   value="<?= htmlspecialchars($org['tagline'] ?? '') ?>">
                        </div>
                        <div class="col-md-3">
                            <label class="form-label small fw-semibold text-secondary mb-1">Official Email</label>
                            <input type="email" name="email" class="form-control form-control-sm" 
                                   value="<?= htmlspecialchars($org['email'] ?? '') ?>">
                        </div>
                        <div class="col-md-3">
                            <label class="form-label small fw-semibold text-secondary mb-1">Emergency / Phone</label>
                            <input type="text" name="phone" class="form-control form-control-sm" 
                                   value="<?= htmlspecialchars($org['phone'] ?? '') ?>">
                        </div>
                    </div>

                    <div class="row g-2 mb-2">
                        <div class="col-md-12">
                            <label class="form-label small fw-semibold text-secondary mb-1">Complete Facility Address</label>
                            <input type="text" name="address" class="form-control form-control-sm" 
                                   value="<?= htmlspecialchars($org['address'] ?? '') ?>">
                        </div>
                    </div>

                    <div class="row g-2 mb-3">
                        <div class="col-md-4">
                            <label class="form-label small fw-semibold text-secondary mb-1">State</label>
                            <select name="state_id" id="state_id" class="form-select form-select-sm">
                                <option value="">-- Select State --</option>
                                <?php foreach ($states as $s): ?>
                                    <option value="<?= $s['id'] ?>" <?= (isset($org['state_id']) && $org['state_id'] == $s['id']) ? 'selected' : '' ?>>
                                        <?= htmlspecialchars($s['state_name']) ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        
                        <div class="col-md-3">
                            <label class="form-label small fw-semibold text-secondary mb-1">City</label>
                            <select name="city_id" id="city_id" class="form-select form-select-sm">
                                <option value="">-- Select City --</option>
                            </select>
                        </div>
                        
                        <div class="col-md-2">
                            <label class="form-label small fw-semibold text-secondary mb-1">Pincode</label>
                            <input type="text" name="pincode" class="form-control form-control-sm" 
                                   value="<?= htmlspecialchars($org['pincode'] ?? '') ?>" maxlength="10">
                        </div>
                        <div class="col-md-3">
                            <label class="form-label small fw-semibold text-secondary mb-1">GSTIN / Reg No. (Optional)</label>
                            <input type="text" name="gst_no" class="form-control form-control-sm font-monospace text-uppercase" 
                                   value="<?= htmlspecialchars($org['gst_no'] ?? '') ?>">
                        </div>
                    </div>

                    <div class="d-flex justify-content-end gap-2 pt-2 border-top">
                        <button type="reset" class="btn btn-light btn-sm border px-3">
                            <i class="bi bi-arrow-counterclockwise me-1"></i> Reset
                        </button>
                        <button type="submit" class="btn btn-primary btn-sm px-4 fw-semibold shadow-sm">
                            <i class="bi bi-check2-circle me-1"></i> Save Changes
                        </button>
                    </div>

                </form>
            </div>
        </div>
    </div>
</div>

<script>
// Logic to limit Mnemonic field length using SweetAlert
const previewCenterCode = <?= json_encode($preview_center_code) ?>;
const previewFyCode = <?= json_encode($preview_fy_code) ?>;

function checkMnemonicLength(input) {
    input.value = input.value.toUpperCase().replace(/[^A-Z0-9]/g, '');
    if (input.value.length > 4) {
        Swal.fire({
            icon: 'warning',
            title: 'Limit Exceeded',
            text: 'Mnemonic code cannot exceed 4 characters!',
            timer: 2000,
            showConfirmButton: false,
            toast: true,
            position: 'top-end'
        });
        input.value = input.value.substring(0, 4);
    }
    const prevEl = document.getElementById('uhid_preview');
    if (prevEl) {
        const code = input.value || 'ORG';
        prevEl.textContent = `${code}-${previewCenterCode}-${previewFyCode}-1`;
    }
}

function validateMnemonicForm() {
    let mnemonic = document.getElementById('mnemonic_input').value;
    if (mnemonic.length > 4) {
        Swal.fire({
            icon: 'error',
            title: 'Validation Error',
            text: 'Mnemonic code must be 4 characters or less.',
            confirmButtonColor: '#d33'
        });
        return false;
    }
    return true;
}

// Logic for Dynamic State -> City Dropdown
const allCities = <?= json_encode($cities) ?>;
const stateSelect = document.getElementById('state_id');
const citySelect = document.getElementById('city_id');
const preSelectedCityId = "<?= $org['city_id'] ?? '' ?>";

function loadCities() {
    const selectedStateId = stateSelect.value;
    
    // Clear old options
    citySelect.innerHTML = '<option value="">-- Select City --</option>';
    
    if (selectedStateId) {
        const filteredCities = allCities.filter(city => city.state_id == selectedStateId);
        
        filteredCities.forEach(city => {
            const option = document.createElement('option');
            option.value = city.id;
            option.textContent = city.city_name;
            
            // Auto-select if matches the saved city
            if (city.id == preSelectedCityId) {
                option.selected = true;
            }
            
            citySelect.appendChild(option);
        });
    }
}

// Event listener
stateSelect.addEventListener('change', loadCities);

// Call on page load to pre-fill cities if state is already selected
document.addEventListener('DOMContentLoaded', loadCities);
</script>

<!-- SweetAlert Success/Error Handlers -->
<script>
document.addEventListener("DOMContentLoaded", function() {
    <?php if (isset($_SESSION['swal_success'])): ?>
        Swal.fire({
            icon: 'success',
            title: 'Success!',
            text: '<?= addslashes($_SESSION['swal_success']) ?>',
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
            text: '<?= addslashes($_SESSION['swal_error']) ?>',
            confirmButtonColor: '#d33'
        });
        <?php unset($_SESSION['swal_error']); ?>
    <?php endif; ?>
});
</script>

<?php require_once __DIR__ . '/layout_footer.php'; ?>
