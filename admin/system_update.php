<?php
// admin/system_update.php - 1-Click Software Update from GitHub (Server PC + Full Admin Only)
require_once __DIR__ . '/../config/tenant_db.php';

if (empty($_SESSION['user_id']) || (int)($_SESSION['is_admin'] ?? 0) !== 1) {
    http_response_code(403);
    exit('Only Hospital Administrators can manage system updates.');
}

if (!his_is_server_pc()) {
    http_response_code(403);
    exit('Software updates can only be run directly on the Hospital Server PC.');
}

if (empty($_SESSION['update_csrf'])) {
    $_SESSION['update_csrf'] = bin2hex(random_bytes(32));
}

$repo   = (string)his_config('github_repo', 'anib9871/HIS_System');
$branch = (string)his_config('github_branch', 'main');
$dataDir = his_data_dir();
$versionFile = $dataDir . '/version.json';
$currentVersion = is_file($versionFile) ? (json_decode((string)file_get_contents($versionFile), true) ?: []) : [];

function his_github_get_latest(string $repo, string $branch): array
{
    if (!function_exists('curl_init')) {
        return ['ok' => false, 'error' => 'PHP cURL extension is not enabled.'];
    }
    $url = "https://api.github.com/repos/{$repo}/commits/" . rawurlencode($branch);
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => 20,
        CURLOPT_HTTPHEADER     => [
            'User-Agent: HIS-LAN-Updater/1.0',
            'Accept: application/vnd.github+json',
        ],
    ]);
    $resp = curl_exec($ch);
    $err  = curl_error($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    if ($resp === false) {
        return ['ok' => false, 'error' => 'GitHub connection failed: ' . $err];
    }
    $json = json_decode($resp, true);
    if ($code !== 200 || !is_array($json) || empty($json['sha'])) {
        $msg = is_array($json) && !empty($json['message']) ? $json['message'] : "HTTP {$code}";
        return ['ok' => false, 'error' => 'Could not fetch GitHub release info: ' . $msg];
    }
    return [
        'ok'      => true,
        'sha'     => (string)$json['sha'],
        'short'   => substr((string)$json['sha'], 0, 7),
        'message' => (string)($json['commit']['message'] ?? ''),
        'date'    => (string)($json['commit']['committer']['date'] ?? ''),
    ];
}

function his_recursive_delete_dir(string $dir): void
{
    if (!is_dir($dir)) {
        return;
    }
    $items = @scandir($dir);
    if (!is_array($items)) {
        return;
    }
    foreach ($items as $item) {
        if ($item === '.' || $item === '..') {
            continue;
        }
        $path = $dir . DIRECTORY_SEPARATOR . $item;
        if (is_dir($path) && !is_link($path)) {
            his_recursive_delete_dir($path);
        } else {
            @unlink($path);
        }
    }
    @rmdir($dir);
}

function his_recursive_copy_update(string $src, string $dst, array $skipTopLevel = []): void
{
    $dir = opendir($src);
    if (!$dir) {
        return;
    }
    if (!is_dir($dst)) {
        mkdir($dst, 0755, true);
    }
    while (($file = readdir($dir)) !== false) {
        if ($file === '.' || $file === '..') {
            continue;
        }
        if (in_array($file, $skipTopLevel, true)) {
            continue;
        }
        $srcPath = $src . DIRECTORY_SEPARATOR . $file;
        $dstPath = $dst . DIRECTORY_SEPARATOR . $file;
        if (is_dir($srcPath)) {
            his_recursive_copy_update($srcPath, $dstPath, []);
        } else {
            @copy($srcPath, $dstPath);
        }
    }
    closedir($dir);
}

$flash = '';
$flashType = 'info';
$latest = null;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!hash_equals($_SESSION['update_csrf'], (string)($_POST['csrf'] ?? ''))) {
        $flash = 'Invalid CSRF token. Reload and try again.';
        $flashType = 'danger';
    } else {
        $act = (string)($_POST['act'] ?? '');
        if ($act === 'check') {
            $latest = his_github_get_latest($repo, $branch);
            if (empty($latest['ok'])) {
                $flash = (string)$latest['error'];
                $flashType = 'danger';
            } else {
                $curSha = (string)($currentVersion['sha'] ?? '');
                if ($curSha !== '' && $curSha === $latest['sha']) {
                    $flash = "Your HIS System is already up to date ({$latest['short']}).";
                    $flashType = 'success';
                } else {
                    $flash = "Update available! Latest commit: {$latest['short']} ({$latest['message']})";
                    $flashType = 'warning';
                }
            }
        } elseif ($act === 'apply') {
            $latest = his_github_get_latest($repo, $branch);
            if (empty($latest['ok'])) {
                $flash = (string)$latest['error'];
                $flashType = 'danger';
            } else {
                $workDir = $dataDir . '/updates';
                if (!is_dir($workDir)) {
                    mkdir($workDir, 0755, true);
                }
                $zipPath = $workDir . '/his_update_' . date('Ymd_His') . '.zip';
                $zipUrl  = "https://codeload.github.com/{$repo}/zip/refs/heads/" . rawurlencode($branch);

                $fp = fopen($zipPath, 'wb');
                $ch = curl_init($zipUrl);
                curl_setopt_array($ch, [
                    CURLOPT_FILE           => $fp,
                    CURLOPT_FOLLOWLOCATION => true,
                    CURLOPT_TIMEOUT        => 120,
                    CURLOPT_HTTPHEADER     => ['User-Agent: HIS-LAN-Updater/1.0'],
                ]);
                $ok = curl_exec($ch);
                $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
                $err = curl_error($ch);
                curl_close($ch);
                fclose($fp);

                if (!$ok || $code !== 200 || !is_file($zipPath) || filesize($zipPath) < 10240) {
                    @unlink($zipPath);
                    $flash = "Download failed (HTTP {$code}): {$err}";
                    $flashType = 'danger';
                } else {
                    $extractDir = $workDir . '/extract_' . date('Ymd_His');
                    mkdir($extractDir, 0755, true);
                    $extracted = false;

                    if (class_exists('ZipArchive')) {
                        $za = new ZipArchive();
                        if ($za->open($zipPath) === true) {
                            $za->extractTo($extractDir);
                            $za->close();
                            $extracted = true;
                        }
                    } elseif (PHP_OS_FAMILY === 'Windows') {
                        $cmd = 'powershell -NoProfile -Command "Expand-Archive -LiteralPath ' . escapeshellarg($zipPath) . ' -DestinationPath ' . escapeshellarg($extractDir) . ' -Force"';
                        @exec($cmd, $out, $rc);
                        $extracted = ($rc === 0);
                    }

                    if (!$extracted) {
                        $flash = 'Failed to extract update ZIP archive.';
                        $flashType = 'danger';
                    } else {
                        $folders = glob($extractDir . '/*', GLOB_ONLYDIR);
                        $sourceRoot = $folders[0] ?? $extractDir;
                        $appRoot = realpath(__DIR__ . '/..');

                        $skipDirs = ['installer', 'database', '.git'];
                        if (his_is_lan_mode()) {
                            $skipDirs[] = 'superadmin';
                        }

                        // 1. Backup existing code (outside web root)
                        $bakDir = $dataDir . '/backups/code_' . date('Ymd_His');
                        his_recursive_copy_update($appRoot, $bakDir, $skipDirs);

                        // 2. Apply updated code (preserve installer, database, setup; never deploy superadmin on LAN)
                        $applySkip = array_merge($skipDirs, ['setup']);
                        his_recursive_copy_update($sourceRoot, $appRoot, $applySkip);
                        if (his_is_lan_mode()) {
                            his_recursive_delete_dir($appRoot . DIRECTORY_SEPARATOR . 'superadmin');
                        }
                        if (is_file('C:/ProgramData/HIS/config.php')) {
                            @unlink($appRoot . '/config/local_config.php');
                        }

                        // 3. Safe idempotent schema migrations
                        try {
                            $tenant_pdo->exec("
                                CREATE TABLE IF NOT EXISTS `master_departments` (
                                  `id` int NOT NULL AUTO_INCREMENT,
                                  `org_id` int NOT NULL DEFAULT '1',
                                  `center_id` int NOT NULL DEFAULT '1',
                                  `dept_name` varchar(150) NOT NULL,
                                  `dept_prefix` varchar(10) NOT NULL,
                                  `status` tinyint(1) NOT NULL DEFAULT '1',
                                  `created_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP,
                                  PRIMARY KEY (`id`)
                                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
                            ");
                        } catch (Throwable $ignored) {}

                        // 4. Record installed version
                        if (!is_dir($dataDir)) {
                            mkdir($dataDir, 0755, true);
                        }
                        $currentVersion = [
                            'sha'        => $latest['sha'],
                            'short'      => $latest['short'],
                            'message'    => $latest['message'],
                            'updated_at' => date(DATE_ATOM),
                            'repo'       => $repo,
                            'branch'     => $branch,
                        ];
                        file_put_contents($versionFile, json_encode($currentVersion, JSON_PRETTY_PRINT));
                        @unlink($zipPath);

                        $flash = "System updated cleanly to {$latest['short']}! Your hospital database and C:/ProgramData/HIS/config.php remain untouched.";
                        $flashType = 'success';
                    }
                }
            }
        }
    }
}

$page_title = "System Update (GitHub)";
require_once __DIR__ . '/layout_header.php';
?>

<div class="container-fluid p-0">
    <div class="mb-3">
        <h4 class="fw-bold text-dark m-0">System Software Update</h4>
        <small class="text-muted">1-Click update from GitHub (keeps hospital database &amp; license untouched)</small>
    </div>

    <?php if ($flash !== ''): ?>
        <div class="alert alert-<?= htmlspecialchars($flashType) ?> py-2 small"><?= htmlspecialchars($flash) ?></div>
    <?php endif; ?>

    <div class="row g-3">
        <div class="col-lg-6">
            <div class="card border-0 shadow-sm rounded-3">
                <div class="card-body p-4">
                    <h6 class="fw-bold mb-3"><i class="bi bi-cloud-arrow-down text-primary me-2"></i>Update Status</h6>
                    <table class="table table-sm mb-4">
                        <tr>
                            <th class="text-muted" style="width:160px;">GitHub Repo</th>
                            <td><code><?= htmlspecialchars($repo) ?></code> (branch: <code><?= htmlspecialchars($branch) ?></code>)</td>
                        </tr>
                        <tr>
                            <th class="text-muted">Installed Version</th>
                            <td>
                                <?php if (!empty($currentVersion['short'])): ?>
                                    <code><?= htmlspecialchars($currentVersion['short']) ?></code>
                                    <small class="text-muted ms-1">(<?= htmlspecialchars((string)($currentVersion['updated_at'] ?? '')) ?>)</small>
                                <?php else: ?>
                                    <span class="text-muted">Initial Installer Build</span>
                                <?php endif; ?>
                            </td>
                        </tr>
                        <?php if (is_array($latest) && !empty($latest['ok'])): ?>
                        <tr>
                            <th class="text-muted">Latest GitHub</th>
                            <td>
                                <code class="text-success fw-bold"><?= htmlspecialchars($latest['short']) ?></code>
                                <div class="small text-muted"><?= htmlspecialchars($latest['message']) ?></div>
                            </td>
                        </tr>
                        <?php endif; ?>
                    </table>

                    <div class="d-flex gap-2">
                        <form method="POST" class="m-0">
                            <input type="hidden" name="csrf" value="<?= htmlspecialchars($_SESSION['update_csrf']) ?>">
                            <input type="hidden" name="act" value="check">
                            <button type="submit" class="btn btn-outline-primary btn-sm fw-semibold">
                                <i class="bi bi-arrow-repeat me-1"></i> Check for Updates
                            </button>
                        </form>
                        <form method="POST" class="m-0" onsubmit="return confirm('Download and apply latest HIS update from GitHub? A backup will be saved automatically.');">
                            <input type="hidden" name="csrf" value="<?= htmlspecialchars($_SESSION['update_csrf']) ?>">
                            <input type="hidden" name="act" value="apply">
                            <button type="submit" class="btn btn-primary btn-sm fw-semibold">
                                <i class="bi bi-download me-1"></i> Update Now
                            </button>
                        </form>
                    </div>
                </div>
            </div>
        </div>
    </div>
</div>

<?php require_once __DIR__ . '/layout_footer.php'; ?>
