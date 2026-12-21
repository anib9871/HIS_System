<?php
// superadmin/lan_authorizations.php
require_once __DIR__ . '/cloud_only_guard.php';
require_once __DIR__ . '/../config/master_db.php';
require_once __DIR__ . '/../config/alerts.php';

his_ensure_lan_installations_table($master_pdo);

function his_generate_hospital_code(PDO $pdo, int $orgId): string
{
    for ($i = 0; $i < 10; $i++) {
        $suffix = strtoupper(bin2hex(random_bytes(2)));
        $code = sprintf('HOSP-%03d-%s', $orgId, $suffix);
        $chk = $pdo->prepare("SELECT COUNT(*) FROM lan_installations WHERE hospital_code = ?");
        $chk->execute([$code]);
        if ((int)$chk->fetchColumn() === 0) {
            return $code;
        }
    }
    return 'HOSP-' . strtoupper(bin2hex(random_bytes(4)));
}

function his_generate_license_key(): string
{
    $chars = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
    $groups = [];
    for ($g = 0; $g < 3; $g++) {
        $seg = '';
        for ($i = 0; $i < 4; $i++) {
            $seg .= $chars[random_int(0, strlen($chars) - 1)];
        }
        $groups[] = $seg;
    }
    return 'HIS-' . implode('-', $groups);
}

function his_generate_admin_pass(): string
{
    $chars = 'ABCDEFGHJKLMNPQRSTUVWXYZabcdefghjkmnpqrstuvwxyz23456789@#';
    $p = 'His@';
    for ($i = 0; $i < 6; $i++) {
        $p .= $chars[random_int(0, strlen($chars) - 1)];
    }
    return $p;
}

// 1. Toggle Authorization (Authorize / Revoke)
if (isset($_GET['toggle_auth'])) {
    $id = (int)$_GET['toggle_auth'];
    $current = (int)($_GET['current'] ?? 1);
    $next = ($current === 1) ? 0 : 1;
    try {
        $stmt = $master_pdo->prepare("UPDATE lan_installations SET is_authorized = ? WHERE install_id = ?");
        $stmt->execute([$next, $id]);
        set_flash_msg($next === 1 ? "LAN Installation authorized!" : "LAN Installation revoked!");
    } catch (PDOException $e) {
        set_flash_err("Update failed: " . $e->getMessage());
    }
    header("Location: lan_authorizations.php");
    exit;
}

// 2. Reset Machine Lock
if (isset($_GET['reset_lock'])) {
    $id = (int)$_GET['reset_lock'];
    try {
        $stmt = $master_pdo->prepare("
            UPDATE lan_installations
            SET machine_fingerprint = NULL, server_hostname = NULL, server_lan_ip = NULL,
                auth_token = NULL, activation_count = 0, activated_at = NULL
            WHERE install_id = ?
        ");
        $stmt->execute([$id]);
        set_flash_msg("Server machine lock reset! Technician can now activate on a server PC.");
    } catch (PDOException $e) {
        set_flash_err("Reset failed: " . $e->getMessage());
    }
    header("Location: lan_authorizations.php");
    exit;
}

// 3. Issue New LAN License Key OR Update Admin Password
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = (string)($_POST['action'] ?? '');

    if ($action === 'issue_key') {
        $orgId          = (int)($_POST['org_id'] ?? 0);
        $planId         = !empty($_POST['plan_id']) ? (int)$_POST['plan_id'] : null;
        $maxActivations = max(1, (int)($_POST['max_activations'] ?? 1));
        $expiresAt      = !empty($_POST['expires_at']) ? $_POST['expires_at'] : null;
        $adminFullname  = trim((string)($_POST['admin_fullname'] ?? '')) ?: 'Hospital Administrator';
        $adminUsername  = trim((string)($_POST['admin_username'] ?? ''));
        $adminPassword  = trim((string)($_POST['admin_password'] ?? ''));
        $notes          = trim((string)($_POST['notes'] ?? ''));

        if ($orgId <= 0) {
            set_flash_err("Please select a Hospital / Organization.");
        } else {
            try {
                if ($expiresAt === null && $planId !== null) {
                    $pStmt = $master_pdo->prepare("SELECT duration_days FROM subscription_plans WHERE plan_id = ?");
                    $pStmt->execute([$planId]);
                    $days = (int)($pStmt->fetchColumn() ?: 0);
                    if ($days > 0) {
                        $expiresAt = date('Y-m-d', strtotime("+{$days} days"));
                    }
                }
                if ($adminUsername === '') {
                    $oStmt = $master_pdo->prepare("SELECT org_name FROM master_organization WHERE org_id = ?");
                    $oStmt->execute([$orgId]);
                    $oName = (string)($oStmt->fetchColumn() ?: 'hosp');
                    $adminUsername = 'admin_' . (substr(strtolower(preg_replace('/[^a-zA-Z0-9]/', '', $oName)), 0, 8) ?: 'hosp');
                }
                if ($adminPassword === '') {
                    $adminPassword = his_generate_admin_pass();
                }

                $hospitalCode = his_generate_hospital_code($master_pdo, $orgId);
                $licenseKey   = his_generate_license_key();
                $adminPassEnc = his_encrypt_password($adminPassword);

                $stmt = $master_pdo->prepare("
                    INSERT INTO lan_installations
                    (org_id, hospital_code, license_key, plan_id, max_activations, admin_fullname, admin_username, admin_password_enc, expires_at, is_authorized, notes)
                    VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 1, ?)
                ");
                $stmt->execute([$orgId, $hospitalCode, $licenseKey, $planId, $maxActivations, $adminFullname, $adminUsername, $adminPassEnc, $expiresAt, $notes]);
                set_flash_msg("Issued! Code: {$hospitalCode} | Key: {$licenseKey} | Admin: {$adminUsername} | Pass: {$adminPassword}");
                header("Location: lan_authorizations.php");
                exit;
            } catch (PDOException $e) {
                set_flash_err("Failed to issue key: " . $e->getMessage());
            }
        }
    } elseif ($action === 'update_admin_creds') {
        $installId = (int)($_POST['install_id'] ?? 0);
        $newUser   = trim((string)($_POST['admin_username'] ?? ''));
        $newPass   = trim((string)($_POST['admin_password'] ?? ''));
        if ($installId <= 0 || $newUser === '' || $newPass === '') {
            set_flash_err("Username and Password are required.");
        } else {
            try {
                $stmt = $master_pdo->prepare("UPDATE lan_installations SET admin_username = ?, admin_password_enc = ? WHERE install_id = ?");
                $stmt->execute([$newUser, his_encrypt_password($newPass), $installId]);
                set_flash_msg("Admin credentials updated for installation #{$installId} ({$newUser} / {$newPass}).");
                header("Location: lan_authorizations.php");
                exit;
            } catch (PDOException $e) {
                set_flash_err("Update failed: " . $e->getMessage());
            }
        }
    }
}

$orgs = $master_pdo->query("SELECT org_id, org_name, status FROM master_organization ORDER BY org_name ASC")->fetchAll();
$plans = $master_pdo->query("SELECT plan_id, plan_name, duration_days FROM subscription_plans WHERE status = 1 ORDER BY plan_name ASC")->fetchAll();
$installations = $master_pdo->query("
    SELECT li.*, o.org_name, sp.plan_name
    FROM lan_installations li
    INNER JOIN master_organization o ON o.org_id = li.org_id
    LEFT JOIN subscription_plans sp ON sp.plan_id = li.plan_id
    ORDER BY li.install_id DESC
")->fetchAll();

$scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
$cloudBaseUrl = $scheme . '://' . ($_SERVER['HTTP_HOST'] ?? 'localhost') . his_base_url();

$page_title = "LAN Authorizations - HIS Super Admin";
require_once __DIR__ . '/layout_header.php';
?>

<div class="container-fluid p-0">
    <div class="d-flex flex-wrap justify-content-between align-items-center mb-3 gap-2">
        <div>
            <h4 class="fw-bold text-dark m-0">LAN Installation Authorizations</h4>
            <small class="text-muted">Issue License Keys + Hospital Admin Passwords &amp; authorize/revoke installations</small>
        </div>
        <div class="badge bg-primary-subtle text-primary border px-3 py-2">
            <i class="bi bi-cloud-check me-1"></i> Cloud API URL: <code class="ms-1"><?= htmlspecialchars($cloudBaseUrl) ?></code>
        </div>
    </div>

    <div class="row g-4">
        <div class="col-xl-4 col-lg-5">
            <div class="card-custom p-4">
                <h6 class="fw-bold text-dark mb-3">
                    <i class="bi bi-key-fill text-primary me-2"></i>Issue New LAN Authorization
                </h6>
                <form method="POST" action="lan_authorizations.php">
                    <input type="hidden" name="action" value="issue_key">

                    <div class="mb-3">
                        <label class="form-label small fw-semibold">Hospital / Organization *</label>
                        <select name="org_id" class="form-select form-select-sm" required>
                            <option value="">-- Select Hospital --</option>
                            <?php foreach ($orgs as $o): ?>
                                <option value="<?= (int)$o['org_id'] ?>">
                                    <?= htmlspecialchars($o['org_name']) ?><?= (int)$o['status'] !== 1 ? ' (Inactive)' : '' ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>

                    <div class="p-2 bg-light rounded border mb-3">
                        <div class="small fw-bold text-primary mb-2">Hospital Admin Login (Leave blank to auto-generate)</div>
                        <div class="mb-2">
                            <input type="text" name="admin_fullname" class="form-control form-control-sm" placeholder="Admin Full Name (default: Hospital Administrator)">
                        </div>
                        <div class="row g-2">
                            <div class="col-6">
                                <input type="text" name="admin_username" class="form-control form-control-sm" placeholder="Username">
                            </div>
                            <div class="col-6">
                                <input type="text" name="admin_password" class="form-control form-control-sm" placeholder="Password">
                            </div>
                        </div>
                    </div>

                    <div class="mb-3">
                        <label class="form-label small fw-semibold">Subscription Plan (Optional)</label>
                        <select name="plan_id" class="form-select form-select-sm">
                            <option value="">-- No Plan / Lifetime --</option>
                            <?php foreach ($plans as $p): ?>
                                <option value="<?= (int)$p['plan_id'] ?>">
                                    <?= htmlspecialchars($p['plan_name']) ?> (<?= (int)$p['duration_days'] ?> days)
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>

                    <div class="row g-2 mb-3">
                        <div class="col-6">
                            <label class="form-label small fw-semibold">Max Server PCs</label>
                            <input type="number" name="max_activations" class="form-control form-control-sm" value="1" min="1" max="50" required>
                        </div>
                        <div class="col-6">
                            <label class="form-label small fw-semibold">Expiry Date</label>
                            <input type="date" name="expires_at" class="form-control form-control-sm">
                        </div>
                    </div>

                    <div class="mb-4">
                        <label class="form-label small fw-semibold">Notes (Optional)</label>
                        <input type="text" name="notes" class="form-control form-control-sm" placeholder="e.g. Main Server PC Reception">
                    </div>

                    <button type="submit" class="btn btn-custom btn-sm w-100">
                        <i class="bi bi-shield-check me-1"></i> Generate &amp; Authorize Key
                    </button>
                </form>
            </div>
        </div>

        <div class="col-xl-8 col-lg-7">
            <div class="card-custom">
                <div class="p-3 border-bottom d-flex justify-content-between align-items-center">
                    <h6 class="fw-bold text-dark m-0"><i class="bi bi-hdd-network text-primary me-2"></i>Authorized Hospital Installations</h6>
                    <span class="badge bg-light text-dark border"><?= count($installations) ?> Keys</span>
                </div>
                <div class="table-responsive">
                    <table class="table table-hover align-middle mb-0">
                        <thead>
                            <tr>
                                <th>Hospital</th>
                                <th>License Credentials</th>
                                <th>Hospital Admin Login</th>
                                <th>Activated Server</th>
                                <th>Status</th>
                                <th class="text-center">Actions</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php if (empty($installations)): ?>
                                <tr><td colspan="6" class="text-center text-muted py-4">No LAN authorizations issued yet.</td></tr>
                            <?php else: ?>
                                <?php foreach ($installations as $row):
                                    $plainPass = !empty($row['admin_password_enc']) ? his_decrypt_password((string)$row['admin_password_enc']) : '';
                                    $adminUser = (string)($row['admin_username'] ?? '');
                                ?>
                                    <tr>
                                        <td>
                                            <div class="fw-semibold text-primary"><?= htmlspecialchars($row['org_name']) ?></div>
                                            <small class="text-muted">
                                                <?= htmlspecialchars($row['plan_name'] ?: 'Standard') ?>
                                                <?= !empty($row['expires_at']) ? ' · Exp: ' . htmlspecialchars($row['expires_at']) : '' ?>
                                            </small>
                                        </td>
                                        <td>
                                            <div><code><?= htmlspecialchars($row['hospital_code']) ?></code></div>
                                            <div><code class="text-dark fw-bold"><?= htmlspecialchars($row['license_key']) ?></code></div>
                                        </td>
                                        <td>
                                            <?php if ($adminUser !== ''): ?>
                                                <div class="small">User: <code><?= htmlspecialchars($adminUser) ?></code></div>
                                                <div class="small d-flex align-items-center gap-1">
                                                    <span>Pass:</span>
                                                    <code id="pw_<?= (int)$row['install_id'] ?>" data-pass="<?= htmlspecialchars($plainPass, ENT_QUOTES) ?>">••••••</code>
                                                    <button type="button" class="btn btn-link btn-sm p-0 text-secondary" title="Show/Hide Password" onclick="togglePass(<?= (int)$row['install_id'] ?>)">
                                                        <i class="bi bi-eye"></i>
                                                    </button>
                                                </div>
                                            <?php else: ?>
                                                <span class="text-muted small">Created locally</span>
                                            <?php endif; ?>
                                        </td>
                                        <td>
                                            <?php if (!empty($row['activated_at'])): ?>
                                                <div class="small fw-semibold"><?= htmlspecialchars($row['server_hostname'] ?: 'Server') ?></div>
                                                <div class="small text-muted">IP: <?= htmlspecialchars($row['server_lan_ip'] ?: '-') ?> (<?= (int)$row['activation_count'] ?>/<?= (int)$row['max_activations'] ?>)</div>
                                            <?php else: ?>
                                                <span class="badge bg-warning-subtle text-warning border">Pending Activation</span>
                                            <?php endif; ?>
                                        </td>
                                        <td>
                                            <span class="badge <?= (int)$row['is_authorized'] === 1 ? 'bg-success' : 'bg-danger' ?>">
                                                <?= (int)$row['is_authorized'] === 1 ? 'Authorized' : 'Revoked' ?>
                                            </span>
                                        </td>
                                        <td class="text-center">
                                            <div class="d-flex align-items-center justify-content-center gap-1">
                                                <button type="button" class="btn btn-sm btn-outline-primary"
                                                    title="Copy Setup & Admin Details"
                                                    onclick="copyLanCreds('<?= htmlspecialchars($cloudBaseUrl, ENT_QUOTES) ?>','<?= htmlspecialchars($row['hospital_code'], ENT_QUOTES) ?>','<?= htmlspecialchars($row['license_key'], ENT_QUOTES) ?>','<?= htmlspecialchars($adminUser, ENT_QUOTES) ?>','<?= htmlspecialchars($plainPass, ENT_QUOTES) ?>')">
                                                    <i class="bi bi-clipboard"></i>
                                                </button>
                                                <button type="button" class="btn btn-sm btn-outline-warning"
                                                    title="Edit/Set Hospital Admin Login"
                                                    onclick="openCredModal(<?= (int)$row['install_id'] ?>, '<?= htmlspecialchars($adminUser, ENT_QUOTES) ?>', '<?= htmlspecialchars($plainPass, ENT_QUOTES) ?>')">
                                                    <i class="bi bi-person-lock"></i>
                                                </button>
                                                <a href="lan_authorizations.php?toggle_auth=<?= (int)$row['install_id'] ?>&current=<?= (int)$row['is_authorized'] ?>"
                                                   class="btn btn-sm <?= (int)$row['is_authorized'] === 1 ? 'btn-outline-danger' : 'btn-outline-success' ?>"
                                                   title="<?= (int)$row['is_authorized'] === 1 ? 'Revoke' : 'Authorize' ?>">
                                                    <i class="bi <?= (int)$row['is_authorized'] === 1 ? 'bi-shield-x' : 'bi-shield-check' ?>"></i>
                                                </a>
                                                <?php if ((int)$row['activation_count'] > 0): ?>
                                                    <a href="lan_authorizations.php?reset_lock=<?= (int)$row['install_id'] ?>"
                                                       class="btn btn-sm btn-outline-secondary"
                                                       title="Reset Machine Lock"
                                                       onclick="return confirm('Reset server machine lock for <?= htmlspecialchars($row['hospital_code'], ENT_QUOTES) ?>?');">
                                                        <i class="bi bi-arrow-counterclockwise"></i>
                                                    </a>
                                                <?php endif; ?>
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

<!-- Modal to Update Admin Credentials -->
<div class="modal fade" id="credModal" tabindex="-1">
  <div class="modal-dialog modal-sm modal-dialog-centered">
    <form method="POST" action="lan_authorizations.php" class="modal-content">
      <div class="modal-header py-2">
        <h6 class="modal-title fw-bold">Set Hospital Admin Login</h6>
        <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
      </div>
      <div class="modal-body">
        <input type="hidden" name="action" value="update_admin_creds">
        <input type="hidden" name="install_id" id="credInstallId">
        <div class="mb-2">
          <label class="form-label small fw-semibold">Admin Username</label>
          <input type="text" name="admin_username" id="credUser" class="form-control form-control-sm" required>
        </div>
        <div class="mb-2">
          <label class="form-label small fw-semibold">Admin Password</label>
          <input type="text" name="admin_password" id="credPass" class="form-control form-control-sm" required>
        </div>
      </div>
      <div class="modal-footer py-2">
        <button type="submit" class="btn btn-primary btn-sm w-100">Save Credentials</button>
      </div>
    </form>
  </div>
</div>

<script>
function togglePass(id) {
    const el = document.getElementById('pw_' + id);
    if (!el) return;
    if (el.textContent === '••••••') {
        el.textContent = el.getAttribute('data-pass') || '(empty)';
    } else {
        el.textContent = '••••••';
    }
}
function copyLanCreds(url, code, key, user, pass) {
    let text = "Cloud URL: " + url + "\nHospital Code: " + code + "\nLicense Key: " + key;
    if (user) text += "\nHospital Admin Username: " + user;
    if (pass) text += "\nHospital Admin Password: " + pass;
    navigator.clipboard.writeText(text).then(() => {
        alert("Copied Setup & Admin Details:\n\n" + text);
    });
}
function openCredModal(id, user, pass) {
    document.getElementById('credInstallId').value = id;
    document.getElementById('credUser').value = user;
    document.getElementById('credPass').value = pass;
    new bootstrap.Modal(document.getElementById('credModal')).show();
}
</script>

<?php require_once __DIR__ . '/layout_footer.php'; ?>
