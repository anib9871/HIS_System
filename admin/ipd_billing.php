<?php
// admin/ipd_billing.php
$page_title = "IPD Billing & Discharge";
require_once __DIR__ . '/../config/tenant_db.php';
require_once __DIR__ . '/../config/alerts.php';
require_once __DIR__ . '/../config/audit_helper.php';
require_once __DIR__ . '/../config/ipd_billing_helper.php';

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}
date_default_timezone_set('Asia/Kolkata');

$org_id = (int)($_SESSION['org_id'] ?? 1);
$center_id = (int)($_SESSION['center_id'] ?? 1);
$user_id = (int)($_SESSION['user_id'] ?? 1);
$selected_ipd_id = (int)($_GET['ipd_id'] ?? 0);
$err = '';
$success = '';

/* Normalized billing, payment ledger, discount & template schema setup */
try {
    his_ensure_ipd_financial_schema($tenant_pdo);
    his_migrate_legacy_ipd_advances($tenant_pdo, $org_id, $center_id);
} catch (Throwable $e) {
    $err = 'Billing schema setup failed: ' . $e->getMessage();
}

/* ==========================================================
   PRINT SINGLE IPD PAYMENT / REFUND RECEIPT
   ========================================================== */
if (isset($_GET['action']) && $_GET['action'] === 'print_receipt' && isset($_GET['payment_id'])) {
    $printPayId = (int)$_GET['payment_id'];
    $recStmt = $tenant_pdo->prepare("
        SELECT p.*, a.ipd_no, a.admission_date, pt.fullname, pt.uhid, pt.mobile, pt.age, pt.gender,
               bd.bed_no, r.room_no, d.full_name AS doctor_name, u.fullname AS collector_name,
               bm.bill_no
        FROM ipd_payments p
        JOIN ipd_admissions a ON a.ipd_id = p.ipd_id
        JOIN patient_master pt ON pt.patient_id = a.patient_id
        LEFT JOIN master_beds bd ON bd.id = a.bed_id
        LEFT JOIN master_rooms r ON r.id = bd.room_id
        LEFT JOIN master_doctors d ON d.id = a.doctor_id
        LEFT JOIN tenant_users u ON u.user_id = p.created_by
        LEFT JOIN ipd_billing_meta bm ON bm.ipd_id = p.ipd_id AND bm.org_id = p.org_id AND bm.center_id = p.center_id
        WHERE p.payment_id = ? AND p.org_id = ? AND p.center_id = ?
        LIMIT 1
    ");
    $recStmt->execute([$printPayId, $org_id, $center_id]);
    $rec = $recStmt->fetch(PDO::FETCH_ASSOC);
    if (!$rec) {
        die('Receipt not found.');
    }
    $detStmt = $tenant_pdo->prepare("
        SELECT pd.*, COALESCE(m.mode_name, 'Cash') AS mode_name
        FROM ipd_payment_details pd
        LEFT JOIN master_payment_modes m ON m.id = pd.payment_mode_id
        WHERE pd.payment_id = ?
        ORDER BY pd.detail_id ASC
    ");
    $detStmt->execute([$printPayId]);
    $recDetails = $detStmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
    $hospitalName = $_SESSION['org_name'] ?? 'HOSPITAL RECEIPT';
    $recTitle = ($rec['transaction_type'] === 'REFUND') ? 'IPD REFUND VOUCHER' : 'IPD PAYMENT RECEIPT';
    $recSaveName = preg_replace('/\s+/', '_', preg_replace('/[\/\\\\:*?"<>|]+/', '-', trim((string)$rec['fullname']) . '_' . trim((string)$rec['receipt_no'])));
    ?>
    <!DOCTYPE html>
    <html lang="en">
    <head>
        <meta charset="UTF-8">
        <title><?= htmlspecialchars($recSaveName) ?></title>
        <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/css/bootstrap.min.css" rel="stylesheet">
        <style>
            @page { margin: 0; size: A4 portrait; }
            body { font-family: Arial, Helvetica, sans-serif; font-size: 12px; color: #111; background: #fff; padding: 14mm; }
            .rec-box { max-width: 760px; margin: 0 auto; border: 1.5px solid #222; padding: 18px 22px; }
            .rec-head { border-bottom: 2px solid #222; padding-bottom: 10px; margin-bottom: 14px; display: flex; justify-content: space-between; align-items: flex-start; }
            @media print { .no-print { display: none !important; } }
        </style>
    </head>
    <body onload="window.print()">
        <div class="text-end mb-2 no-print" style="max-width:760px; margin:0 auto;">
            <button onclick="window.print()" class="btn btn-dark btn-sm fw-bold">PRINT RECEIPT</button>
            <button onclick="window.close()" class="btn btn-secondary btn-sm fw-bold">CLOSE</button>
        </div>
        <div class="rec-box">
            <div class="rec-head">
                <div>
                    <h4 class="fw-bold m-0"><?= htmlspecialchars($hospitalName) ?></h4>
                    <div class="fw-bold text-primary small mt-1"><?= htmlspecialchars($recTitle) ?></div>
                </div>
                <div class="text-end small">
                    <div><strong>RECEIPT NO:</strong> <?= htmlspecialchars($rec['receipt_no']) ?></div>
                    <div><strong>DATE:</strong> <?= date('d M Y h:i A', strtotime($rec['payment_date'])) ?></div>
                    <?php if (!empty($rec['bill_no'])): ?>
                        <div><strong>BILL NO:</strong> <?= htmlspecialchars($rec['bill_no']) ?></div>
                    <?php endif; ?>
                </div>
            </div>
            <table class="table table-sm table-borderless mb-3">
                <tr>
                    <td style="width:120px;"><strong>NAME:-</strong></td>
                    <td class="fw-bold"><?= htmlspecialchars($rec['fullname']) ?> (<?= htmlspecialchars(($rec['age'] ?? '') . '/' . substr((string)($rec['gender'] ?? ''), 0, 1)) ?>)</td>
                    <td style="width:120px;"><strong>IPD NO:</strong></td>
                    <td class="fw-bold"><?= htmlspecialchars($rec['ipd_no']) ?></td>
                </tr>
                <tr>
                    <td><strong>UHID:</strong></td>
                    <td><?= htmlspecialchars($rec['uhid']) ?></td>
                    <td><strong>WARD / BED:</strong></td>
                    <td><?= htmlspecialchars(($rec['room_no'] ?? '-') . ' - ' . ($rec['bed_no'] ?? '-')) ?></td>
                </tr>
                <tr>
                    <td><strong>TXN TYPE:</strong></td>
                    <td class="fw-bold"><?= htmlspecialchars(his_ipd_tx_type_label((string)$rec['transaction_type'])) ?></td>
                    <td><strong>STATUS:</strong></td>
                    <td class="fw-bold"><?= htmlspecialchars($rec['status']) ?></td>
                </tr>
            </table>
            <table class="table table-bordered table-sm mb-3">
                <thead class="table-light">
                    <tr>
                        <th style="width:45px;">#</th>
                        <th>Payment Mode</th>
                        <th>Reference / UTR</th>
                        <th class="text-end">Amount (₹)</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($recDetails as $i => $d): ?>
                    <tr>
                        <td><?= $i + 1 ?></td>
                        <td class="fw-bold"><?= htmlspecialchars(strtoupper((string)$d['mode_name'])) ?></td>
                        <td><?= htmlspecialchars($d['reference_no'] ?? '-') ?></td>
                        <td class="text-end fw-bold">₹<?= number_format((float)$d['amount'], 2) ?></td>
                    </tr>
                    <?php endforeach; ?>
                    <tr class="table-light">
                        <td colspan="3" class="text-end fw-bold">TOTAL <?= $rec['transaction_type'] === 'REFUND' ? 'REFUNDED' : 'RECEIVED' ?></td>
                        <td class="text-end fw-bold fs-6">₹<?= number_format((float)$rec['total_amount'], 2) ?></td>
                    </tr>
                </tbody>
            </table>
            <?php if (!empty($rec['remarks'])): ?>
                <div class="small mb-3"><strong>Remarks:</strong> <?= htmlspecialchars($rec['remarks']) ?></div>
            <?php endif; ?>
            <div class="d-flex justify-content-between pt-4 mt-4 border-top small">
                <div>Received By: <strong><?= htmlspecialchars($rec['collector_name'] ?? 'Staff') ?></strong></div>
                <div class="text-end">
                    <div class="mb-4">&nbsp;</div>
                    <div style="border-top:1px solid #333; padding-top:4px; min-width:180px;">AUTHORIZED SIGNATORY</div>
                </div>
            </div>
        </div>
    </body>
    </html>
    <?php
    exit;
}

/* ==========================================================
   AJAX: REFRESH SERVICES, DOCTORS & TARRIFF CATALOG
   ========================================================== */
if (isset($_GET['ajax_refresh_services'])) {
    header('Content-Type: application/json; charset=utf-8');
    $reqIpdId = (int)($_GET['ipd_id'] ?? 0);
    try {
        $roomCatId = 0; $roomId = 0; $catId = 0; $insId = 0;
        if ($reqIpdId > 0) {
            $ctxSt = $tenant_pdo->prepare("
                SELECT a.category_id, a.insurance_id, b.room_id, r.category_id AS room_category_id
                FROM ipd_admissions a
                LEFT JOIN master_beds b ON b.id = a.bed_id
                LEFT JOIN master_rooms r ON r.id = b.room_id
                WHERE a.ipd_id = ? AND a.org_id = ? AND a.center_id = ?
                LIMIT 1
            ");
            $ctxSt->execute([$reqIpdId, $org_id, $center_id]);
            if ($ctx = $ctxSt->fetch(PDO::FETCH_ASSOC)) {
                $roomCatId = (int)($ctx['room_category_id'] ?? 0);
                $roomId    = (int)($ctx['room_id'] ?? 0);
                $catId     = (int)($ctx['category_id'] ?? 0);
                $insId     = (int)($ctx['insurance_id'] ?? 0);
            }
        }
        $catRows = his_fetch_patient_ipd_charges_catalog($tenant_pdo, $org_id, $center_id, $roomCatId, $catId, $insId, $roomId);
        $manualCatalog = array_values(array_filter($catRows, static fn($ci) => strtoupper((string)($ci['charge_head'] ?? '')) !== 'ROOM'));
        $docTariffs = his_fetch_patient_doctor_tariffs_map($tenant_pdo, $org_id, $center_id, $catId, $insId);
        $docsList = $tenant_pdo->query("SELECT id, full_name FROM master_doctors WHERE org_id = $org_id AND status = 1 ORDER BY full_name ASC")->fetchAll(PDO::FETCH_ASSOC) ?: [];
        echo json_encode([
            'success' => true,
            'catalog' => $manualCatalog,
            'doctors' => $docsList,
            'doctor_tariffs' => $docTariffs,
        ], JSON_UNESCAPED_UNICODE);
    } catch (Throwable $e) {
        echo json_encode(['success' => false, 'error' => $e->getMessage()]);
    }
    exit;
}

/* ==========================================================
   SAVE ACTIONS (CHARGE, TEMPLATE, TPA, DISCOUNT, DISCHARGE)
   ========================================================== */
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['billing_action'] ?? '';
    $ipd_id = (int)($_POST['ipd_id'] ?? 0);

    // SHARED: PERSIST DISCOUNT & INSURANCE/TPA METADATA (AUTO-CALLED BY CHARGE, PAYMENT, DISCHARGE)
    $persistBillDiscountAndTpa = function (int $targetIpdId, array $postData) use ($tenant_pdo, $org_id, $center_id, $user_id): void {
        $admCheck = $tenant_pdo->prepare("SELECT patient_id, status FROM ipd_admissions WHERE ipd_id = ? AND org_id = ? AND center_id = ? LIMIT 1 FOR UPDATE");
        $admCheck->execute([$targetIpdId, $org_id, $center_id]);
        $admRow = $admCheck->fetch(PDO::FETCH_ASSOC);
        if (!$admRow) {
            throw new RuntimeException('IPD admission not found.');
        }
        $patId = (int)$admRow['patient_id'];

        $tpa_insurer = trim((string)($postData['tpa_insurer'] ?? ''));
        $policy_no   = trim((string)($postData['policy_no'] ?? ''));
        $tpa_preauth = max(0, round((float)($postData['tpa_preauth_amount'] ?? 0), 2));
        $bill_notes  = trim((string)($postData['bill_notes'] ?? ''));

        $tenant_pdo->prepare("
            INSERT INTO ipd_billing_meta (org_id, center_id, ipd_id, tpa_insurer, policy_no, tpa_preauth_amount, bill_notes, updated_by)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?)
            ON DUPLICATE KEY UPDATE
                tpa_insurer = VALUES(tpa_insurer),
                policy_no = VALUES(policy_no),
                tpa_preauth_amount = VALUES(tpa_preauth_amount),
                bill_notes = VALUES(bill_notes),
                updated_by = VALUES(updated_by)
        ")->execute([$org_id, $center_id, $targetIpdId, $tpa_insurer ?: null, $policy_no ?: null, $tpa_preauth, $bill_notes ?: null, $user_id]);

        if (isset($postData['discount_type']) || isset($postData['discount_value'])) {
            $type  = (($postData['discount_type'] ?? 'fixed') === 'percent') ? 'percent' : 'fixed';
            $value = max(0, (float)($postData['discount_value'] ?? 0));
            $reason = trim((string)($postData['discount_reason'] ?? ''));
            if ($type === 'percent' && $value > 100) {
                throw new RuntimeException('Percentage discount cannot exceed 100%.');
            }
            $sumStmt = $tenant_pdo->prepare("SELECT COALESCE(SUM(amount), 0) FROM ipd_billing_services WHERE ipd_id = ? AND org_id = ? AND center_id = ? AND status = 1");
            $sumStmt->execute([$targetIpdId, $org_id, $center_id]);
            $gross = (float)$sumStmt->fetchColumn();
            $value = min($value, $type === 'percent' ? 100 : $gross);
            $discountAmount = $type === 'percent' ? round($gross * $value / 100, 2) : round(min($value, $gross), 2);

            $oldDiscountStmt = $tenant_pdo->prepare("SELECT discount_type,discount_value,discount_amount,reason FROM ipd_billing_discounts WHERE org_id=? AND center_id=? AND ipd_id=? LIMIT 1 FOR UPDATE");
            $oldDiscountStmt->execute([$org_id, $center_id, $targetIpdId]);
            $oldDiscount = $oldDiscountStmt->fetch(PDO::FETCH_ASSOC) ?: null;

            $tenant_pdo->prepare("
                INSERT INTO ipd_billing_discounts (org_id, center_id, ipd_id, discount_type, discount_value, discount_amount, reason, created_by)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?)
                ON DUPLICATE KEY UPDATE
                    discount_type = VALUES(discount_type),
                    discount_value = VALUES(discount_value),
                    discount_amount = VALUES(discount_amount),
                    reason = VALUES(reason),
                    created_by = VALUES(created_by),
                    updated_at = CURRENT_TIMESTAMP
            ")->execute([$org_id, $center_id, $targetIpdId, $type, $value, $discountAmount, $reason, $user_id]);

            $discountChanges = [];
            foreach (['discount_type' => $type, 'discount_value' => $value, 'discount_amount' => $discountAmount, 'reason' => $reason] as $f => $v) {
                $ov = $oldDiscount[$f] ?? null;
                if ($ov != $v) $discountChanges[] = ['field_name' => $f, 'old_value' => $ov, 'new_value' => $v];
            }
            if ($discountChanges) {
                audit_log_event($tenant_pdo, [
                    'org_id' => $org_id, 'center_id' => $center_id, 'user_id' => $user_id,
                    'action_type' => $oldDiscount ? 'UPDATE' : 'INSERT',
                    'module_name' => 'IPD BILLING', 'table_name' => 'ipd_billing_discounts',
                    'record_id' => $targetIpdId, 'patient_id' => $patId, 'transaction_id' => $targetIpdId,
                    'reason' => $reason !== '' ? $reason : 'IPD bill discount & TPA details saved',
                    'changes' => $discountChanges
                ]);
            }
        }
    };

    // HELPER: RESOLVE AUTHORITATIVE MASTER RATE (DOCTOR TARIFF OR IPD TARIFF)
    $resolveMasterRateForAdmission = function (int $targetIpdId, int $serviceId, int $doctorId = 0) use ($tenant_pdo, $org_id, $center_id): ?array {
        if ($serviceId <= 0) {
            return null;
        }
        $admCtxStmt = $tenant_pdo->prepare("
            SELECT a.category_id, a.insurance_id, b.room_id, r.category_id AS room_category_id
            FROM ipd_admissions a
            LEFT JOIN master_beds b ON b.id = a.bed_id
            LEFT JOIN master_rooms r ON r.id = b.room_id
            WHERE a.ipd_id = ? AND a.org_id = ? AND a.center_id = ?
            LIMIT 1
        ");
        $admCtxStmt->execute([$targetIpdId, $org_id, $center_id]);
        $ctx = $admCtxStmt->fetch(PDO::FETCH_ASSOC) ?: [];
        $catId     = (int)($ctx['category_id'] ?? 0);
        $insId     = (int)($ctx['insurance_id'] ?? 0);
        $roomId    = (int)($ctx['room_id'] ?? 0);
        $roomCatId = (int)($ctx['room_category_id'] ?? 0);

        if ($doctorId > 0) {
            $docRes = his_resolve_doctor_ipd_rate($tenant_pdo, $org_id, $center_id, $doctorId, $serviceId, $catId, $insId);
            if ($docRes && !empty($docRes['has_tariff']) && (float)$docRes['rate'] > 0) {
                $dNameStmt = $tenant_pdo->prepare("SELECT full_name FROM master_doctors WHERE id = ? LIMIT 1");
                $dNameStmt->execute([$doctorId]);
                $dName = trim((string)($dNameStmt->fetchColumn() ?: ''));
                $dNameClean = preg_replace('/^DR\.?\s*/i', '', $dName);
                $docRes['particulars_locked'] = strtoupper($docRes['charge_name'] . ($dNameClean !== '' ? ' (DR. ' . $dNameClean . ')' : ''));
                return $docRes;
            }
        }

        $ipdRes = his_resolve_ipd_service_rate($tenant_pdo, $org_id, $center_id, $serviceId, $roomCatId, $catId, $insId, $roomId);
        if ($ipdRes && !empty($ipdRes['has_tariff']) && (float)$ipdRes['rate'] > 0) {
            $ipdRes['particulars_locked'] = strtoupper((string)$ipdRes['charge_name']);
            return $ipdRes;
        }
        return null;
    };

    // ACTION: ADD MULTIPLE SERVICE / PARTICULARS CHARGES IN ONE SUBMIT (BATCH OR SINGLE)
    if (in_array($action, ['add_charge', 'add_charges_batch'], true) && $ipd_id > 0) {
        $rowsToInsert = [];
        if ($action === 'add_charges_batch' && isset($_POST['row_particulars']) && is_array($_POST['row_particulars'])) {
            $cnt = count($_POST['row_particulars']);
            for ($i = 0; $i < $cnt; $i++) {
                $rSrvId  = !empty($_POST['row_service_id'][$i]) ? (int)$_POST['row_service_id'][$i] : 0;
                $rDocId  = !empty($_POST['row_doctor_id'][$i]) ? (int)$_POST['row_doctor_id'][$i] : 0;
                $rDateIn = trim((string)($_POST['row_service_date'][$i] ?? date('Y-m-d')));
                $rHead   = strtoupper(trim((string)($_POST['row_charge_head'][$i] ?? 'MANUAL')));
                $rPart   = trim((string)($_POST['row_particulars'][$i] ?? ''));
                $rUnit   = trim((string)($_POST['row_unit_label'][$i] ?? '')) ?: 'unit';
                $rQty    = max(1, (int)($_POST['row_quantity'][$i] ?? 1));
                $rRate   = max(0, (float)($_POST['row_rate'][$i] ?? 0));
                if ($rSrvId <= 0 && $rPart === '') {
                    continue;
                }
                $rowsToInsert[] = [
                    'service_date' => ($rDateIn !== '' ? $rDateIn : date('Y-m-d')) . ' ' . date('H:i:s'),
                    'service_id'   => $rSrvId > 0 ? $rSrvId : null,
                    'doctor_id'    => $rDocId,
                    'charge_head'  => $rHead,
                    'particulars'  => $rPart,
                    'unit_label'   => $rUnit,
                    'qty'          => $rQty,
                    'rate'         => $rRate,
                ];
            }
        } else {
            $rSrvId = !empty($_POST['service_id']) ? (int)$_POST['service_id'] : 0;
            $rDocId = !empty($_POST['doctor_id']) ? (int)$_POST['doctor_id'] : 0;
            $rDate  = !empty($_POST['service_date']) ? $_POST['service_date'] . ' ' . date('H:i:s') : date('Y-m-d H:i:s');
            $rHead  = strtoupper(trim((string)($_POST['charge_head'] ?? 'MANUAL')));
            $rPart  = trim((string)($_POST['particulars'] ?? ''));
            $rUnit  = trim((string)($_POST['unit_label'] ?? '')) ?: 'unit';
            $rQty   = max(1, (int)($_POST['quantity'] ?? 1));
            $rRate  = max(0, (float)($_POST['rate'] ?? 0));
            if ($rSrvId > 0 || $rPart !== '') {
                $rowsToInsert[] = [
                    'service_date' => $rDate,
                    'service_id'   => $rSrvId > 0 ? $rSrvId : null,
                    'doctor_id'    => $rDocId,
                    'charge_head'  => $rHead,
                    'particulars'  => $rPart,
                    'unit_label'   => $rUnit,
                    'qty'          => $rQty,
                    'rate'         => $rRate,
                ];
            }
        }

        if (empty($rowsToInsert)) {
            $err = "Please enter at least one service or particulars item.";
        } else {
            try {
                $tenant_pdo->beginTransaction();
                $chargePatientStmt = $tenant_pdo->prepare("SELECT patient_id, status FROM ipd_admissions WHERE ipd_id=? AND org_id=? AND center_id=? LIMIT 1 FOR UPDATE");
                $chargePatientStmt->execute([$ipd_id, $org_id, $center_id]);
                $chargeAdmRow = $chargePatientStmt->fetch(PDO::FETCH_ASSOC);
                $chargePatientId = (int)($chargeAdmRow['patient_id'] ?? 0);
                if ($chargePatientId <= 0 || (int)($chargeAdmRow['status'] ?? 0) !== 1) {
                    throw new RuntimeException('Charges can only be added while patient is admitted.');
                }

                if (isset($_POST['tpa_insurer']) || isset($_POST['discount_value'])) {
                    $persistBillDiscountAndTpa($ipd_id, $_POST);
                }

                $validHeads = array_merge(array_keys(his_ipd_charge_heads()), ['OTHER']);
                $insChargeStmt = $tenant_pdo->prepare("
                    INSERT INTO ipd_billing_services (org_id, center_id, ipd_id, service_id, charge_head, source_module, particulars, service_date, quantity, unit_label, rate, amount, status, created_by)
                    VALUES (?, ?, ?, ?, ?, 'MANUAL', ?, ?, ?, ?, ?, ?, 1, ?)
                ");
                $srvNameStmt = $tenant_pdo->prepare("SELECT service_name FROM master_doctor_services WHERE id = ? LIMIT 1");

                $addedCount = 0;
                foreach ($rowsToInsert as $row) {
                    $srvId = (int)($row['service_id'] ?? 0);
                    $docId = (int)($row['doctor_id'] ?? 0);
                    $cHead = in_array($row['charge_head'], $validHeads, true) ? $row['charge_head'] : 'MANUAL';
                    $part  = $row['particulars'];
                    $unit  = $row['unit_label'];
                    $qty   = $row['qty'];
                    $rate  = $row['rate'];

                    if ($srvId > 0) {
                        $locked = $resolveMasterRateForAdmission($ipd_id, $srvId, $docId);
                        if ($locked) {
                            $rate  = (float)$locked['rate'];
                            $cHead = (string)$locked['charge_head'];
                            $unit  = (string)($locked['unit_label'] ?: $unit);
                            $part  = (string)$locked['particulars_locked'];
                        } elseif ($part === '') {
                            $srvNameStmt->execute([$srvId]);
                            $part = trim((string)($srvNameStmt->fetchColumn() ?: ''));
                        }
                    }

                    $amt = round($qty * $rate, 2);
                    $insChargeStmt->execute([
                        $org_id, $center_id, $ipd_id,
                        $srvId > 0 ? $srvId : null,
                        $cHead,
                        $part !== '' ? $part : null,
                        $row['service_date'],
                        $qty, $unit, $rate, $amt, $user_id
                    ]);
                    $chargeId = (int)$tenant_pdo->lastInsertId();
                    $addedCount++;

                    audit_log_event($tenant_pdo, [
                        'org_id' => $org_id, 'center_id' => $center_id, 'user_id' => $user_id,
                        'action_type' => 'INSERT', 'module_name' => 'IPD BILLING', 'table_name' => 'ipd_billing_services',
                        'record_id' => $chargeId, 'patient_id' => $chargePatientId, 'transaction_id' => $ipd_id,
                        'reason' => 'IPD service charge added (' . $cHead . ')',
                        'changes' => [
                            ['field_name' => 'particulars', 'old_value' => null, 'new_value' => $part],
                            ['field_name' => 'quantity', 'old_value' => null, 'new_value' => $qty . ' ' . $unit],
                            ['field_name' => 'rate', 'old_value' => null, 'new_value' => $rate],
                            ['field_name' => 'amount', 'old_value' => null, 'new_value' => $amt],
                        ]
                    ]);
                }

                his_ensure_ipd_bill_header($tenant_pdo, $org_id, $center_id, $ipd_id, $user_id);
                his_recalc_ipd_discount($tenant_pdo, $org_id, $center_id, $ipd_id);
                $tenant_pdo->commit();
                $_SESSION['swal_success'] = $addedCount > 1 ? "{$addedCount} charges added to patient's bill." : "Charge added to patient's bill.";
                header("Location: ipd_billing.php?ipd_id=" . $ipd_id . "#addChargeSection");
                exit;
            } catch (Exception $e) {
                if ($tenant_pdo->inTransaction()) $tenant_pdo->rollBack();
                $err = $e->getMessage();
            }
        }
    }

    // ACTION: AUTO-GENERATE BILL (BED RENT BY STAY DAYS + DOCTOR VISITS FROM WARD ROUNDS)
    if ($action === 'auto_generate_bill' && $ipd_id > 0) {
        try {
            $tenant_pdo->beginTransaction();
            if (isset($_POST['tpa_insurer']) || isset($_POST['discount_value'])) {
                $persistBillDiscountAndTpa($ipd_id, $_POST);
            }
            $autoRes = his_auto_generate_ipd_charges($tenant_pdo, $org_id, $center_id, $ipd_id, $user_id, false);
            $tenant_pdo->commit();
            if (empty($autoRes['items'])) {
                $_SESSION['swal_success'] = 'No Bed Tariff or Doctor Ward Round visits found to auto-bill yet.';
            } elseif ((int)$autoRes['applied'] > 0) {
                $_SESSION['swal_success'] = 'Auto-generated/synced ' . (int)$autoRes['applied'] . ' charge(s) from Bed Stay & Doctor Rounds.';
            } else {
                $_SESSION['swal_success'] = 'Auto-bill items are already up to date.';
            }
            header("Location: ipd_billing.php?ipd_id=" . $ipd_id . "#itemizedBillCard");
            exit;
        } catch (Throwable $e) {
            if ($tenant_pdo->inTransaction()) $tenant_pdo->rollBack();
            $err = $e->getMessage();
        }
    }

    // ACTION: EDIT A LINE ITEM (ONLY WHILE ADMITTED; MASTER RATE STAY LOCKED)
    if ($action === 'edit_charge' && $ipd_id > 0) {
        $edit_charge_id = (int)($_POST['edit_charge_id'] ?? 0);
        $service_date_in = trim((string)($_POST['service_date'] ?? date('Y-m-d')));
        $charge_head  = strtoupper(trim((string)($_POST['charge_head'] ?? 'MANUAL')));
        $validHeads   = array_merge(array_keys(his_ipd_charge_heads()), ['OTHER']);
        if (!in_array($charge_head, $validHeads, true)) {
            $charge_head = 'MANUAL';
        }
        $particulars  = trim((string)($_POST['particulars'] ?? ''));
        $unit_label   = trim((string)($_POST['unit_label'] ?? '')) ?: 'unit';
        $qty          = max(1, (int)($_POST['quantity'] ?? 1));
        $rate         = max(0, (float)($_POST['rate'] ?? 0));

        if ($edit_charge_id <= 0) {
            $err = "Invalid charge item selected.";
        } else {
            try {
                $tenant_pdo->beginTransaction();
                $admStmt = $tenant_pdo->prepare("SELECT patient_id, status FROM ipd_admissions WHERE ipd_id = ? AND org_id = ? AND center_id = ? LIMIT 1 FOR UPDATE");
                $admStmt->execute([$ipd_id, $org_id, $center_id]);
                $adm = $admStmt->fetch(PDO::FETCH_ASSOC);
                if (!$adm || (int)$adm['status'] !== 1) {
                    throw new RuntimeException('Charges can only be edited while patient is admitted.');
                }

                $rowStmt = $tenant_pdo->prepare("SELECT * FROM ipd_billing_services WHERE id = ? AND ipd_id = ? AND org_id = ? AND center_id = ? AND status = 1 LIMIT 1 FOR UPDATE");
                $rowStmt->execute([$edit_charge_id, $ipd_id, $org_id, $center_id]);
                $oldRow = $rowStmt->fetch(PDO::FETCH_ASSOC);
                if (!$oldRow) {
                    throw new RuntimeException('Billing item not found.');
                }

                $isMasterLockedRow = !empty($oldRow['service_id']) || in_array(strtoupper((string)($oldRow['source_module'] ?? '')), ['AUTO_BED_RENT', 'AUTO_DOC_VISIT'], true);
                if ($isMasterLockedRow && (float)$oldRow['rate'] > 0) {
                    // Lock master-fetched particulars, charge head, and rate
                    $particulars = (string)$oldRow['particulars'];
                    $charge_head = (string)$oldRow['charge_head'];
                    $rate        = (float)$oldRow['rate'];
                }
                if ($particulars === '') {
                    throw new RuntimeException('Please enter valid particulars.');
                }
                $amount = round($qty * $rate, 2);

                if (isset($_POST['tpa_insurer']) || isset($_POST['discount_value'])) {
                    $persistBillDiscountAndTpa($ipd_id, $_POST);
                }

                $origTime = !empty($oldRow['service_date']) ? date('H:i:s', strtotime((string)$oldRow['service_date'])) : date('H:i:s');
                $service_date = $service_date_in . ' ' . $origTime;

                $tenant_pdo->prepare("
                    UPDATE ipd_billing_services
                    SET service_date = ?, charge_head = ?, particulars = ?, quantity = ?, unit_label = ?, rate = ?, amount = ?
                    WHERE id = ? AND ipd_id = ? AND org_id = ? AND center_id = ?
                ")->execute([$service_date, $charge_head, $particulars, $qty, $unit_label, $rate, $amount, $edit_charge_id, $ipd_id, $org_id, $center_id]);

                his_recalc_ipd_discount($tenant_pdo, $org_id, $center_id, $ipd_id);

                $editChanges = [];
                foreach ([
                    'particulars' => $particulars,
                    'charge_head' => $charge_head,
                    'quantity'    => $qty,
                    'rate'        => $rate,
                    'amount'      => $amount,
                ] as $f => $newVal) {
                    $oldVal = $oldRow[$f] ?? null;
                    if ($oldVal != $newVal) {
                        $editChanges[] = ['field_name' => $f, 'old_value' => $oldVal, 'new_value' => $newVal];
                    }
                }
                if ($editChanges) {
                    audit_log_event($tenant_pdo, [
                        'org_id' => $org_id, 'center_id' => $center_id, 'user_id' => $user_id,
                        'action_type' => 'UPDATE', 'module_name' => 'IPD BILLING', 'table_name' => 'ipd_billing_services',
                        'record_id' => $edit_charge_id, 'patient_id' => (int)$adm['patient_id'], 'transaction_id' => $ipd_id,
                        'reason' => 'IPD billing line item updated (' . $particulars . ')',
                        'changes' => $editChanges
                    ]);
                }

                $tenant_pdo->commit();
                $_SESSION['swal_success'] = 'Charge updated on bill.';
                header('Location: ipd_billing.php?ipd_id=' . $ipd_id . '#itemizedBillCard');
                exit;
            } catch (Throwable $e) {
                if ($tenant_pdo->inTransaction()) $tenant_pdo->rollBack();
                $err = $e->getMessage();
            }
        }
    }

    // ACTION: DELETE A LINE ITEM (ONLY WHILE ADMITTED)
    if ($action === 'delete_charge' && $ipd_id > 0) {
        $charge_id = (int)($_POST['charge_id'] ?? 0);
        try {
            $tenant_pdo->beginTransaction();
            $admStmt = $tenant_pdo->prepare("SELECT patient_id, status FROM ipd_admissions WHERE ipd_id = ? AND org_id = ? AND center_id = ? LIMIT 1 FOR UPDATE");
            $admStmt->execute([$ipd_id, $org_id, $center_id]);
            $adm = $admStmt->fetch(PDO::FETCH_ASSOC);
            if (!$adm || (int)$adm['status'] !== 1) {
                throw new RuntimeException('Charges can only be removed while patient is admitted.');
            }
            if (isset($_POST['tpa_insurer']) || isset($_POST['discount_value'])) {
                $persistBillDiscountAndTpa($ipd_id, $_POST);
            }
            $rowStmt = $tenant_pdo->prepare("SELECT * FROM ipd_billing_services WHERE id = ? AND ipd_id = ? AND org_id = ? AND center_id = ? LIMIT 1");
            $rowStmt->execute([$charge_id, $ipd_id, $org_id, $center_id]);
            $oldRow = $rowStmt->fetch(PDO::FETCH_ASSOC);
            if (!$oldRow) {
                throw new RuntimeException('Billing item not found.');
            }
            $tenant_pdo->prepare("DELETE FROM ipd_billing_services WHERE id = ? AND ipd_id = ? AND org_id = ? AND center_id = ?")
                ->execute([$charge_id, $ipd_id, $org_id, $center_id]);
            his_recalc_ipd_discount($tenant_pdo, $org_id, $center_id, $ipd_id);
            audit_log_event($tenant_pdo, [
                'org_id' => $org_id, 'center_id' => $center_id, 'user_id' => $user_id,
                'action_type' => 'DELETE', 'module_name' => 'IPD BILLING', 'table_name' => 'ipd_billing_services',
                'record_id' => $charge_id, 'patient_id' => (int)$adm['patient_id'], 'transaction_id' => $ipd_id,
                'reason' => 'IPD billing line item removed',
                'changes' => [['field_name' => 'amount', 'old_value' => $oldRow['amount'], 'new_value' => null]]
            ]);
            $tenant_pdo->commit();
            $_SESSION['swal_success'] = 'Charge removed from bill.';
            header('Location: ipd_billing.php?ipd_id=' . $ipd_id);
            exit;
        } catch (Throwable $e) {
            if ($tenant_pdo->inTransaction()) $tenant_pdo->rollBack();
            $err = $e->getMessage();
        }
    }

    // ACTION: RECORD INTERIM PAYMENT, FINAL SETTLEMENT OR REFUND
    if ($action === 'record_payment' && $ipd_id > 0) {
        try {
            if (isset($_POST['tpa_insurer']) || isset($_POST['discount_value'])) {
                $tenant_pdo->beginTransaction();
                $persistBillDiscountAndTpa($ipd_id, $_POST);
                $tenant_pdo->commit();
            }

            $txType = strtoupper(trim((string)($_POST['transaction_type'] ?? 'INTERIM_DEPOSIT')));
            $payDate = trim((string)($_POST['payment_date'] ?? date('Y-m-d\TH:i')));
            $remarks = trim((string)($_POST['payment_remarks'] ?? ''));

            $modeIds = $_POST['pay_mode_ids'] ?? [];
            $modeAmounts = $_POST['pay_mode_amounts'] ?? [];
            $modeRefs = $_POST['pay_mode_refs'] ?? [];
            $lines = [];
            if (is_array($modeAmounts)) {
                foreach ($modeAmounts as $k => $rawAmt) {
                    $amt = round((float)$rawAmt, 2);
                    $mId = (int)($modeIds[$k] ?? $k);
                    if ($mId > 0 && $amt > 0) {
                        $lines[] = [
                            'payment_mode_id' => $mId,
                            'amount' => $amt,
                            'reference_no' => trim((string)($modeRefs[$k] ?? '')),
                        ];
                    }
                }
            }

            $res = his_record_ipd_payment($tenant_pdo, [
                'org_id' => $org_id,
                'center_id' => $center_id,
                'ipd_id' => $ipd_id,
                'user_id' => $user_id,
                'transaction_type' => $txType,
                'payment_date' => $payDate,
                'remarks' => $remarks,
                'lines' => $lines,
            ]);
            his_ensure_ipd_bill_header($tenant_pdo, $org_id, $center_id, $ipd_id, $user_id);
            $label = $txType === 'REFUND' ? 'Refund voucher saved' : 'Payment receipt saved';
            $_SESSION['swal_success'] = $label . ' (' . $res['receipt_no'] . ' - ₹' . number_format((float)$res['total_amount'], 2) . ').';
            header('Location: ipd_billing.php?ipd_id=' . $ipd_id . '#paymentsLedgerCard');
            exit;
        } catch (Throwable $e) {
            if ($tenant_pdo->inTransaction()) $tenant_pdo->rollBack();
            $err = $e->getMessage();
        }
    }

    // ACTION: CANCEL / VOID PAYMENT RECEIPT
    if ($action === 'cancel_payment' && $ipd_id > 0) {
        try {
            $paymentId = (int)($_POST['payment_id'] ?? 0);
            $cancelReason = trim((string)($_POST['cancel_reason'] ?? 'Receipt cancelled from IPD Billing'));
            his_cancel_ipd_payment($tenant_pdo, $org_id, $center_id, $paymentId, $user_id, $cancelReason);
            $_SESSION['swal_success'] = 'Receipt marked as CANCELLED and balances updated.';
            header('Location: ipd_billing.php?ipd_id=' . $ipd_id . '#paymentsLedgerCard');
            exit;
        } catch (Throwable $e) {
            $err = $e->getMessage();
        }
    }

    // ACTION: SAVE PROVISIONAL BILL DETAILS (DISCOUNT + INSURANCE/TPA WITHOUT FINALIZING)
    if (in_array($action, ['save_bill', 'save_final_bill_details', 'save_tpa_meta', 'save_discount'], true) && $ipd_id > 0) {
        try {
            $tenant_pdo->beginTransaction();
            his_ensure_ipd_bill_header($tenant_pdo, $org_id, $center_id, $ipd_id, $user_id);
            $persistBillDiscountAndTpa($ipd_id, $_POST);
            $tenant_pdo->prepare("UPDATE ipd_billing_meta SET bill_status = 'OPEN', updated_by = ? WHERE org_id = ? AND center_id = ? AND ipd_id = ?")
                       ->execute([$user_id, $org_id, $center_id, $ipd_id]);
            $tenant_pdo->commit();
            $_SESSION['swal_success'] = 'Bill saved successfully (Provisional).';
            header('Location: ipd_billing.php?ipd_id=' . $ipd_id . '#billActionsBar');
            exit;
        } catch (Throwable $e) {
            if ($tenant_pdo->inTransaction()) $tenant_pdo->rollBack();
            $err = $e->getMessage();
        }
    }

    // ACTION: FINALIZE BILL (SETTLE + DISCHARGE PATIENT & LOCK BILL)
    if ($action === 'discharge_patient' && $ipd_id > 0) {
        $discharge_date = date('Y-m-d H:i:s');
        $discharge_note = trim((string)($_POST['discharge_due_note'] ?? ''));
        try {
            $tenant_pdo->beginTransaction();
            $oldStatusStmt=$tenant_pdo->prepare("SELECT status,discharge_date,patient_id,ipd_no FROM ipd_admissions WHERE ipd_id=? AND org_id=? AND center_id=? FOR UPDATE");
            $oldStatusStmt->execute([$ipd_id,$org_id,$center_id]); $oldStatus=$oldStatusStmt->fetch(PDO::FETCH_ASSOC);
            if(!$oldStatus) throw new RuntimeException('IPD admission not found for finalization.');

            if (isset($_POST['tpa_insurer']) || isset($_POST['policy_no']) || isset($_POST['tpa_preauth_amount']) || isset($_POST['discount_value'])) {
                $persistBillDiscountAndTpa($ipd_id, $_POST);
            }

            $finCheck = his_get_ipd_financial_summary($tenant_pdo, $org_id, $center_id, $ipd_id);
            $newBillStatus = ((float)($finCheck['balance_payable'] ?? 0) <= 0) ? 'SETTLED' : 'FINALIZED';

            $tenant_pdo->prepare("UPDATE ipd_admissions SET status = 0, discharge_date = ? WHERE ipd_id = ? AND org_id = ? AND center_id = ?")
                       ->execute([$discharge_date, $ipd_id, $org_id, $center_id]);
            his_ensure_ipd_bill_header($tenant_pdo, $org_id, $center_id, $ipd_id, $user_id);
            $tenant_pdo->prepare("UPDATE ipd_billing_meta SET bill_status = ?, finalized_at = COALESCE(finalized_at, ?), updated_by = ? WHERE org_id = ? AND center_id = ? AND ipd_id = ?")
                       ->execute([$newBillStatus, $discharge_date, $user_id, $org_id, $center_id, $ipd_id]);
            audit_log_event($tenant_pdo, ['org_id'=>$org_id,'center_id'=>$center_id,'user_id'=>$user_id,'action_type'=>'UPDATE','module_name'=>'IPD BILLING','table_name'=>'ipd_admissions','record_id'=>$ipd_id,'patient_id'=>$oldStatus['patient_id'],'transaction_id'=>$oldStatus['ipd_no'],'reason'=>$discharge_note !== '' ? ('Bill finalized & patient discharged: ' . $discharge_note) : 'Bill finalized & patient discharged','changes'=>[['field_name'=>'status','old_value'=>$oldStatus['status'],'new_value'=>0],['field_name'=>'discharge_date','old_value'=>$oldStatus['discharge_date'],'new_value'=>$discharge_date]]]);
            $tenant_pdo->commit();
            
            $_SESSION['swal_success'] = "Bill finalized and patient discharged successfully!";
            header("Location: ipd_billing.php?ipd_id=" . $ipd_id . "#billActionsBar");
            exit;
        } catch (Exception $e) { if($tenant_pdo->inTransaction())$tenant_pdo->rollBack(); $err = $e->getMessage(); }
    }
}

/* ==========================================================
   FETCH MASTERS & PATIENTS
   ========================================================== */
$patients_list = [];
try {
    $q = $tenant_pdo->prepare("
        SELECT a.*, p.uhid, p.fullname, p.gender, p.age, bd.bed_no, r.id AS room_id, r.room_no, r.category_id AS room_category_id,
               rc.category_name AS room_category_name, d.full_name AS doctor_name, dept.dept_name,
               pc.category_name AS patient_category_name, pi.insurance_name AS admission_insurance_name
        FROM ipd_admissions a
        JOIN patient_master p ON p.patient_id = a.patient_id
        JOIN master_beds bd ON a.bed_id = bd.id
        JOIN master_rooms r ON bd.room_id = r.id
        LEFT JOIN master_room_categories rc ON rc.id = r.category_id
        LEFT JOIN master_doctors d ON d.id = a.doctor_id
        LEFT JOIN master_departments dept ON dept.id = a.department_id
        LEFT JOIN master_categories pc ON pc.id = a.category_id
        LEFT JOIN insurance pi ON pi.id = a.insurance_id
        WHERE a.org_id = ? AND a.center_id = ? 
        ORDER BY a.status DESC, a.admission_date DESC 
        LIMIT 50
    ");
    $q->execute([$org_id, $center_id]);
    $patients_list = $q->fetchAll(PDO::FETCH_ASSOC) ?: [];
} catch (Exception $e) {}

$master_services = [];
try {
    $master_services = $tenant_pdo->query("SELECT id, service_name FROM master_doctor_services WHERE org_id = $org_id AND status = 1 ORDER BY service_name ASC")->fetchAll(PDO::FETCH_ASSOC);
} catch (Exception $e) {}

$ipd_doctors = [];
try {
    $ipd_doctors = $tenant_pdo->query("SELECT id, full_name FROM master_doctors WHERE org_id = $org_id AND status = 1 ORDER BY full_name ASC")->fetchAll(PDO::FETCH_ASSOC) ?: [];
} catch (Exception $e) {}

$payment_modes = [];
try {
    $payment_modes = $tenant_pdo->query("SELECT id, mode_name FROM master_payment_modes WHERE status = 1 ORDER BY id ASC")->fetchAll(PDO::FETCH_ASSOC) ?: [];
} catch (Exception $e) {}

$billing_templates = [];

/* ==========================================================
   SELECTED PATIENT DETAILS & BILLING DATA
   ========================================================== */
$selected = null;
$bill_items = [];
$total_charges = 0;
$advance_paid = 0;
$interim_paid = 0;
$final_paid = 0;
$total_paid = 0;
$total_refunded = 0;
$net_paid = 0;
$balance_due = 0;
$refundable_amount = 0;
$raw_balance = 0;
$discount_data = null;
$discount_amount = 0;
$net_charges = 0;
$bill_meta = null;
$tpa_preauth = 0;
$stay_days = 1;
$ipd_payments = [];

if ($selected_ipd_id > 0) {
    foreach ($patients_list as $pt) {
        if ((int)$pt['ipd_id'] === $selected_ipd_id) { $selected = $pt; break; }
    }

    if ($selected) {
        $endTs = !empty($selected['discharge_date']) ? strtotime((string)$selected['discharge_date']) : time();
        $startTs = strtotime((string)$selected['admission_date']) ?: time();
        $stay_days = max(1, (int)ceil(max(1, $endTs - $startTs) / 86400));

        $bStmt = $tenant_pdo->prepare("
            SELECT bs.*, mds.service_name 
            FROM ipd_billing_services bs
            LEFT JOIN master_doctor_services mds ON bs.service_id = mds.id
            WHERE bs.ipd_id = ? AND bs.org_id = ? AND bs.status = 1
            ORDER BY bs.id ASC
        ");
        $bStmt->execute([$selected_ipd_id, $org_id]);
        $bill_items = $bStmt->fetchAll(PDO::FETCH_ASSOC);

        his_ensure_ipd_bill_header($tenant_pdo, $org_id, $center_id, $selected_ipd_id, $user_id);
        $fin = his_get_ipd_financial_summary($tenant_pdo, $org_id, $center_id, $selected_ipd_id);
        $total_charges     = $fin['gross_charges'];
        $discount_data     = $fin['discount_data'];
        $discount_amount   = $fin['discount_amount'];
        $net_charges       = $fin['net_charges'];
        $bill_meta         = $fin['bill_meta'];
        $tpa_preauth       = $fin['tpa_preauth'];
        $ipd_payments      = $fin['payments'];
        $advance_paid      = $fin['advance_paid'];
        $interim_paid      = $fin['interim_paid'];
        $final_paid        = $fin['final_paid'];
        $total_paid        = $fin['total_paid'];
        $total_refunded    = $fin['total_refunded'];
        $net_paid          = $fin['net_paid'];
        $raw_balance       = $fin['raw_balance'];
        $balance_due       = $fin['balance_payable'];
        $refundable_amount = $fin['refundable_amount'];

        $ipd_charge_catalog = his_fetch_patient_ipd_charges_catalog(
            $tenant_pdo,
            $org_id,
            $center_id,
            (int)($selected['room_category_id'] ?? 0),
            (int)($selected['category_id'] ?? 0),
            (int)($selected['insurance_id'] ?? 0),
            (int)($selected['room_id'] ?? 0)
        );
        $daily_ledger = his_get_ipd_daily_ledger($tenant_pdo, $org_id, $center_id, $selected_ipd_id);
        $head_totals  = his_get_ipd_charge_head_totals($tenant_pdo, $org_id, $center_id, $selected_ipd_id);
        $doctor_tariffs_map = his_fetch_patient_doctor_tariffs_map(
            $tenant_pdo,
            $org_id,
            $center_id,
            (int)($selected['category_id'] ?? 0),
            (int)($selected['insurance_id'] ?? 0)
        );
        $auto_bill_preview = ['items' => []];
        try {
            $auto_bill_preview = his_auto_generate_ipd_charges($tenant_pdo, $org_id, $center_id, $selected_ipd_id, $user_id, true);
        } catch (Throwable $ignored) {}
        $bed_tariff_item = null;
        foreach ($ipd_charge_catalog as $ci) {
            if ($ci['charge_head'] === 'ROOM') {
                $bed_tariff_item = $ci;
                break;
            }
        }

        // Strict category-only insurances for this patient's selected admission category
        $patient_category_id = (int)($selected['category_id'] ?? 0);
        $patient_insurances = [];
        if ($patient_category_id > 0) {
            try {
                $piStmt = $tenant_pdo->prepare("
                    SELECT id, insurance_name
                    FROM insurance
                    WHERE org_id = ? AND category_id = ? AND status = 1
                      AND insurance_name IS NOT NULL AND insurance_name != ''
                    ORDER BY insurance_name ASC
                ");
                $piStmt->execute([$org_id, $patient_category_id]);
                $patient_insurances = $piStmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
            } catch (Throwable $e) {}
        }
    }
}

$patient_insurances = $patient_insurances ?? [];

$charge_heads_map   = his_ipd_charge_heads();
$ipd_charge_catalog = $ipd_charge_catalog ?? [];
$manual_charge_catalog = array_values(array_filter(
    $ipd_charge_catalog,
    static fn($ci) => strtoupper((string)($ci['charge_head'] ?? '')) !== 'ROOM'
));
$doctor_tariffs_map = $doctor_tariffs_map ?? [];
$auto_bill_preview  = $auto_bill_preview ?? ['items' => []];
$daily_ledger       = $daily_ledger ?? [];
$head_totals        = $head_totals ?? [];
$bed_tariff_item    = $bed_tariff_item ?? null;
$focus_advance      = (isset($_GET['focus']) && $_GET['focus'] === 'advance');

$billOpts   = his_billing_default_options();
$is_bill_finalized = ($selected && (((int)$selected['status'] !== 1) || in_array(strtoupper((string)($bill_meta['bill_status'] ?? 'OPEN')), ['FINALIZED', 'SETTLED'], true)));
$billTitle  = $is_bill_finalized ? 'FINAL IPD BILL & RECEIPT' : 'PROVISIONAL BILL';
$billSub    = '';
$billSigs   = ['PATIENT / RELATIVE SIGNATURE', 'AUTHORIZED SIGNATORY'];
$billFooter = '';

require_once __DIR__ . '/layout_header.php';
?>

<style>
body, .card, .form-control, .form-select, .btn, .badge, th, td, label { text-transform: uppercase; }
input[type="number"], input[type="date"], .keep-case { text-transform: none !important; }
.patient-list-item { cursor: pointer; transition: 0.2s; border-left: 4px solid transparent; }
.patient-list-item:hover { background-color: #f8fbff; border-left-color: #cbd5e1; }
.patient-list-item.active { background-color: #eff6ff; border-left-color: #0d6efd; }
.compact-input { min-height: 28px; height: 28px; font-size: 11px; padding: 2px 8px; }
.dd-patient-banner { background:linear-gradient(135deg,#eff6ff,#ffffff); border:1px solid #dbeafe; border-radius:9px; padding:12px 15px; margin-bottom: 1rem; }
.bill-summary-box { background: #f8fafc; border: 1px solid #e2e8f0; border-radius: 8px; padding: 12px; height: 100%; }
.bill-val { font-size: 18px; font-weight: 900; margin-top: 4px; }
.print-only { display: none; }

/* ==========================================================
   CLEAN & PROFESSIONAL PRINT CSS
   ========================================================== */
@media print {
    @page { margin: 0; size: A4 portrait; }
    body { background: #fff !important; font-size: 10pt; color: #000; font-family: Arial, Helvetica, sans-serif; padding: 12mm 14mm !important; }
    .print-hide, .sidebar, .topbar, header, nav, footer, .col-md-3, .btn, .add-charge-section, .card-header, #patientSearch, .bill-summary-container {
        display: none !important;
    }
    .col-md-9 { width: 100% !important; max-width: 100% !important; flex: 0 0 100% !important; padding: 0 !important; }
    .card { border: none !important; box-shadow: none !important; margin: 0 !important; }
    .card-body { padding: 0 !important; }
    .print-only { display: block !important; }
    .invoice-header { text-align: left; border-bottom: 2px solid #222; padding-bottom: 10px; margin-bottom: 14px; }
    .invoice-header h2 { margin: 0 0 3px 0; font-size: 19pt; font-weight: 800; color: #111; }
    .invoice-header h6 { margin: 0; font-size: 10.5pt; font-weight: 700; color: #333; letter-spacing: .8px; }
    .dd-patient-banner {
        background: transparent !important; border: none !important; border-radius: 0 !important;
        padding: 0 0 10px 0 !important; margin-bottom: 14px !important; border-bottom: 1px dashed #999 !important;
        display: flex !important; justify-content: space-between !important;
    }
    .dd-patient-banner .text-primary { color: #000 !important; }
    .table { width: 100% !important; border-collapse: collapse !important; margin-bottom: 14px !important; }
    .table th { border: none !important; border-top: 2px solid #222 !important; border-bottom: 2px solid #222 !important; padding: 7px 6px !important; font-weight: bold; font-size: 9.5pt; color: #000 !important; }
    .table td { border: none !important; border-bottom: 1px solid #e5e7eb !important; padding: 6px 6px !important; font-size: 9.5pt; color: #111 !important; }
    .totals-row td { border-bottom: none !important; padding: 5px 6px !important; }
    .totals-row-top td { border-top: 2px solid #222 !important; padding-top: 10px !important; }
    .totals-row-final td { padding-bottom: 10px !important; border-top: 1px solid #aaa !important; border-bottom: 2px solid #222 !important; font-size: 10.5pt !important; }
    .text-success, .text-danger, .text-warning { color: #000 !important; }
    .print-signatures { display: flex !important; justify-content: space-between !important; gap: 24px !important; margin-top: 55px !important; page-break-inside: avoid; }
    .print-signatures > div { flex: 1 1 0 !important; text-align: center !important; }
    .print-signatures hr { border-top: 1px solid #000; margin: 0 0 8px 0; }
    .print-signatures span { font-size: 8.5pt; font-weight: 600; color: #333; }
}
</style>

<div class="row g-3">
    <!-- LEFT: PATIENTS LIST -->
    <div class="col-md-3 print-hide">
        <div class="card border-0 shadow-sm h-100">
            <div class="card-header bg-white py-2 px-3 border-bottom d-flex justify-content-between align-items-center">
                <h6 class="mb-0 fw-bold text-dark small"><i class="bi bi-receipt text-primary me-2"></i>IPD BILLING</h6>
            </div>
            <div class="card-body p-0" style="max-height: 85vh; overflow-y: auto;">
                <div class="p-2 border-bottom">
                    <input type="text" id="patientSearch" class="form-control form-control-sm compact-input" placeholder="SEARCH PATIENT...">
                </div>
                <div class="list-group list-group-flush" id="patientListContainer">
                    <?php foreach($patients_list as $pt): ?>
                        <a href="?ipd_id=<?= $pt['ipd_id'] ?>" class="list-group-item list-group-item-action patient-list-item p-3 <?= $selected_ipd_id == $pt['ipd_id'] ? 'active' : '' ?>">
                            <div class="d-flex justify-content-between align-items-center mb-1">
                                <span class="fw-bold text-dark" style="font-size: 12px;"><?= htmlspecialchars($pt['fullname']) ?></span>
                                <?php if((int)$pt['status'] === 1): ?>
                                    <span class="badge bg-warning-subtle text-warning border border-warning" style="font-size: 8px;">ADMITTED</span>
                                <?php else: ?>
                                    <span class="badge bg-success-subtle text-success border border-success" style="font-size: 8px;">DISCHARGED</span>
                                <?php endif; ?>
                            </div>
                            <div class="text-secondary" style="font-size: 10px;">
                                <?= htmlspecialchars($pt['ipd_no']) ?> | <?= htmlspecialchars($pt['room_no'] . '-' . $pt['bed_no']) ?>
                            </div>
                        </a>
                    <?php endforeach; ?>
                </div>
            </div>
        </div>
    </div>

    <!-- RIGHT: BILLING DASHBOARD -->
    <div class="col-md-9">
        <?php if(!$selected): ?>
            <div class="card border-0 shadow-sm h-100 d-flex justify-content-center align-items-center bg-light print-hide p-5">
                <div class="text-center text-muted">
                    <i class="bi bi-calculator display-4 text-primary"></i>
                    <h6 class="mt-3 fw-bold text-secondary">SELECT A PATIENT</h6>
                    <p class="small mb-0">Choose a patient from the left list to manage charges, payments, receipts, or print their bill.</p>
                </div>
            </div>
        <?php else: ?>
            <?php $is_admitted = ((int)$selected['status'] === 1); ?>
            <div class="card border-0 shadow-sm h-100">
                <!-- TOP BILL ACTION BAR -->
                <div class="card-header bg-white py-2 px-3 border-bottom d-flex flex-wrap justify-content-between align-items-center gap-2 print-hide">
                    <div class="fw-bold text-dark small"><i class="bi bi-receipt-cutoff text-primary me-1"></i> IN-PATIENT BILLING &amp; SETTLEMENT</div>
                    <div class="d-flex align-items-center gap-2">
                        <span class="badge <?= $is_bill_finalized ? 'bg-success-subtle text-success border border-success' : 'bg-warning-subtle text-warning-emphasis border border-warning' ?>" style="font-size:10px;">
                            <?= $is_bill_finalized ? 'FINALIZED BILL' : 'PROVISIONAL / OPEN' ?>
                        </span>
                    </div>
                </div>

                <div class="card-body" style="padding:.85rem;">
                    
                    <!-- HOSPITAL PRINT HEADER -->
                    <div class="print-only invoice-header">
                        <div style="display:flex; justify-content:space-between; align-items:flex-start; gap:12px;">
                            <div>
                                <h2><?= htmlspecialchars($_SESSION['org_name'] ?? 'HOSPITAL INVOICE') ?></h2>
                                <h6 class="print-bill-heading"><?= htmlspecialchars($billTitle) ?></h6>
                                <?php if ($billSub !== ''): ?>
                                    <div style="font-size:8.5pt; color:#555; margin-top:3px;"><?= htmlspecialchars($billSub) ?></div>
                                <?php endif; ?>
                            </div>
                            <div style="text-align:right; font-size:8pt; color:#475569; font-weight:700; white-space:nowrap;">
                                <div>PRINTED ON:</div>
                                <div class="print-datetime-now" style="color:#111;"><?= date('d M Y h:i A') ?></div>
                            </div>
                        </div>
                    </div>

                    <?php
                        $cleanBillDoc = preg_replace('/^DR\.?\s*/i', '', trim((string)($selected['doctor_name'] ?? '')));
                        $pdfBillTitle = preg_replace('/\s+/', '_', preg_replace('/[\/\\\\:*?"<>|]+/', '-', trim((string)$selected['fullname']) . '_' . trim((string)$selected['ipd_no']) . '_' . trim((string)$selected['uhid'])));
                    ?>
                    <!-- PATIENT BANNER -->
                    <div class="dd-patient-banner d-flex justify-content-between flex-wrap gap-2">
                        <div>
                            <div class="fw-bold fs-5 text-dark" style="margin-bottom: 3px;">
                                NAME:- <?= htmlspecialchars($selected['fullname']) ?>
                                <span class="text-muted fw-normal" style="font-size:12px;">(<?= htmlspecialchars(($selected['age'] ?? '') . '/' . substr((string)($selected['gender'] ?? ''), 0, 1)) ?>)</span>
                            </div>
                            <div class="text-primary font-monospace fw-bold" style="font-size: 12px; margin-bottom: 4px;">
                                IPD NO.: <?= htmlspecialchars($selected['ipd_no']) ?> | UHID: <?= htmlspecialchars($selected['uhid']) ?>
                                <?php if (!empty($bill_meta['bill_no'])): ?>
                                    | BILL NO.: <?= htmlspecialchars($bill_meta['bill_no']) ?>
                                <?php endif; ?>
                            </div>
                            <div class="small text-muted keep-case" style="font-size:11px; line-height: 1.45;">
                                <strong>Admission – Discharge:</strong> <?= date('d M Y', strtotime($selected['admission_date'])) ?>
                                – <?= !$is_admitted && !empty($selected['discharge_date']) ? date('d M Y', strtotime($selected['discharge_date'])) : 'Admitted' ?>
                                (<?= $stay_days ?> day<?= $stay_days === 1 ? '' : 's' ?>)<br>
                                <strong>Treating Consultant:</strong> Dr. <?= htmlspecialchars($cleanBillDoc ?: 'N/A') ?><br>
                                <?php if (!empty($billOpts['show_tpa_section'])): ?>
                                    <strong>TPA / Insurer &amp; Policy:</strong>
                                    <?= !empty($bill_meta['tpa_insurer'])
                                        ? htmlspecialchars($bill_meta['tpa_insurer'] . (!empty($bill_meta['policy_no']) ? ' / ' . $bill_meta['policy_no'] : ''))
                                        : 'Self-Pay' ?>
                                <?php endif; ?>
                            </div>
                        </div>
                        <div class="text-end d-flex flex-column align-items-end justify-content-start">
                            <div class="fw-bold text-danger fs-6" style="margin-bottom: 4px;">BED: <?= htmlspecialchars($selected['room_no'] . ' - ' . $selected['bed_no']) ?></div>
                            <?php if (!empty($selected['room_category_name'])): ?>
                                <span class="badge bg-info-subtle text-dark border mb-1"><?= htmlspecialchars($selected['room_category_name']) ?></span>
                            <?php endif; ?>
                            <?php if($is_admitted): ?>
                                <form id="saveBillForm" method="POST" class="d-none">
                                    <input type="hidden" name="billing_action" value="save_bill">
                                    <input type="hidden" name="ipd_id" value="<?= $selected_ipd_id ?>">
                                </form>
                                <form id="dischargeForm" method="POST" class="d-none">
                                    <input type="hidden" name="billing_action" value="discharge_patient">
                                    <input type="hidden" name="ipd_id" value="<?= $selected_ipd_id ?>">
                                    <input type="hidden" name="discharge_due_note" id="discharge_due_note" value="">
                                    <input type="hidden" name="discount_type" id="dc_discount_type" value="">
                                    <input type="hidden" name="discount_value" id="dc_discount_value" value="">
                                    <input type="hidden" name="discount_reason" id="dc_discount_reason" value="">
                                    <input type="hidden" name="tpa_insurer" id="dc_tpa_insurer" value="">
                                    <input type="hidden" name="policy_no" id="dc_policy_no" value="">
                                    <input type="hidden" name="tpa_preauth_amount" id="dc_tpa_preauth_amount" value="">
                                </form>
                            <?php endif; ?>
                        </div>
                    </div>

                    <!-- FINANCIAL SUMMARY BOXES (HIDDEN IN PRINT) -->
                    <div class="row g-2 mb-3 bill-summary-container">
                        <div class="col-md col-6"><div class="bill-summary-box text-center"><div class="text-muted small fw-bold mb-1">SUBTOTAL</div><div class="bill-val text-dark" id="sumBoxSubtotal">₹<?= number_format($total_charges, 2) ?></div></div></div>
                        <div class="col-md col-6"><div class="bill-summary-box text-center"><div class="text-muted small fw-bold mb-1">DISCOUNT</div><div class="bill-val text-warning" id="sumBoxDiscount">₹<?= number_format($discount_amount, 2) ?></div></div></div>
                        <div class="col-md col-6">
                            <div class="bill-summary-box text-center">
                                <div class="text-muted small fw-bold mb-1">NET PAID</div>
                                <div class="bill-val text-success" id="sumBoxNetPaid">₹<?= number_format($net_paid, 2) ?></div>
                                <div class="text-muted keep-case" style="font-size:10px;">
                                    Paid: ₹<?= number_format($total_paid, 2) ?><?= $total_refunded > 0 ? ' | Ref: ₹' . number_format($total_refunded, 2) : '' ?>
                                </div>
                            </div>
                        </div>
                        <div class="col-md col-6"><div class="bill-summary-box text-center"><div class="text-muted small fw-bold mb-1">TPA APPROVED</div><div class="bill-val text-info" id="sumBoxTpa">₹<?= number_format($tpa_preauth, 2) ?></div></div></div>
                        <div class="col-md col-12">
                            <div class="bill-summary-box text-center <?= $refundable_amount > 0 ? 'border-success bg-success-subtle' : 'border-primary bg-primary-subtle' ?>" id="sumBoxBalanceCard">
                                <div class="<?= $refundable_amount > 0 ? 'text-success' : 'text-primary' ?> small fw-bold mb-1" id="sumBoxBalanceLabel"><?= $refundable_amount > 0 ? 'REFUNDABLE TO PATIENT' : 'BALANCE PAYABLE' ?></div>
                                <div class="bill-val <?= $refundable_amount > 0 ? 'text-success' : ($balance_due > 0 ? 'text-danger' : 'text-success') ?>" id="sumBoxBalanceVal">₹<?= number_format($refundable_amount > 0 ? $refundable_amount : $balance_due, 2) ?></div>
                            </div>
                        </div>
                    </div>

                    <!-- PAYMENTS, ADVANCE & RECEIPTS LEDGER CARD (COMPACT; PAYMENT ENTRY IN MODAL POPUP) -->
                    <div class="card border shadow-none mb-3 print-hide" id="paymentsLedgerCard">
                        <div class="card-header bg-light py-2 px-3 border-bottom d-flex justify-content-between align-items-center flex-wrap gap-2">
                            <div class="d-flex align-items-center gap-2">
                                <h6 class="mb-0 fw-bold text-dark small"><i class="bi bi-wallet2 text-success me-2"></i>PAYMENTS, ADVANCE &amp; RECEIPTS LEDGER</h6>
                                <span class="badge bg-white text-dark border"><?= count($ipd_payments) ?> Receipt<?= count($ipd_payments) === 1 ? '' : 's' ?></span>
                            </div>
                            <button type="button" class="btn btn-sm btn-success fw-bold py-1 px-3" style="font-size:11px;" onclick="openPaymentModal()">
                                <i class="bi bi-plus-circle me-1"></i> ADD ADVANCE / PAYMENT
                            </button>
                        </div>
                        <div class="card-body p-0">
                            <div class="table-responsive" style="max-height:220px; overflow-y:auto;">
                                <table class="table table-sm table-hover align-middle mb-0" style="font-size:11px;">
                                    <thead class="table-light">
                                        <tr>
                                            <th class="ps-3">Receipt No.</th>
                                            <th>Date</th>
                                            <th>Type</th>
                                            <th>Mode Breakup</th>
                                            <th class="text-end">Amount</th>
                                            <th class="text-center pe-3">Actions</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        <?php if (empty($ipd_payments)): ?>
                                            <tr><td colspan="6" class="text-center text-muted py-3">NO PAYMENTS OR ADVANCES RECORDED YET.</td></tr>
                                        <?php else: ?>
                                            <?php foreach ($ipd_payments as $p): ?>
                                                <?php $isVoid = ($p['status'] !== 'ACTIVE'); ?>
                                                <tr class="<?= $isVoid ? 'table-secondary text-decoration-line-through text-muted' : '' ?>">
                                                    <td class="ps-3 fw-bold font-monospace"><?= htmlspecialchars($p['receipt_no']) ?></td>
                                                    <td class="keep-case"><?= date('d M Y h:i A', strtotime($p['payment_date'])) ?></td>
                                                    <td>
                                                        <?php
                                                            $tBadge = 'bg-info-subtle text-info';
                                                            if ($p['transaction_type'] === 'FINAL_SETTLEMENT') $tBadge = 'bg-success-subtle text-success';
                                                            elseif ($p['transaction_type'] === 'REFUND') $tBadge = 'bg-danger-subtle text-danger';
                                                        ?>
                                                        <span class="badge <?= $tBadge ?>"><?= htmlspecialchars(his_ipd_tx_type_label((string)$p['transaction_type'])) ?></span>
                                                        <?php if ($isVoid): ?><span class="badge bg-secondary ms-1">VOID</span><?php endif; ?>
                                                    </td>
                                                    <td class="keep-case"><?= htmlspecialchars($p['mode_summary']) ?></td>
                                                    <td class="text-end fw-bold <?= $p['transaction_type'] === 'REFUND' ? 'text-danger' : 'text-success' ?>">
                                                        <?= $p['transaction_type'] === 'REFUND' ? '-' : '' ?>₹<?= number_format((float)$p['total_amount'], 2) ?>
                                                    </td>
                                                    <td class="text-center text-nowrap pe-3">
                                                        <a href="?action=print_receipt&ipd_id=<?= $selected_ipd_id ?>&payment_id=<?= (int)$p['payment_id'] ?>" target="_blank" class="btn btn-sm btn-outline-dark py-0 px-1" title="Print Receipt"><i class="bi bi-printer"></i></a>
                                                        <?php if ($is_admitted && !$isVoid): ?>
                                                            <form method="POST" class="d-inline" onsubmit="return confirm('Cancel/Void this receipt?');">
                                                                <input type="hidden" name="billing_action" value="cancel_payment">
                                                                <input type="hidden" name="ipd_id" value="<?= $selected_ipd_id ?>">
                                                                <input type="hidden" name="payment_id" value="<?= (int)$p['payment_id'] ?>">
                                                                <button type="submit" class="btn btn-sm btn-outline-danger py-0 px-1" title="Void Receipt"><i class="bi bi-x-circle"></i></button>
                                                            </form>
                                                        <?php endif; ?>
                                                    </td>
                                                </tr>
                                            <?php endforeach; ?>
                                        <?php endif; ?>
                                    </tbody>
                                </table>
                            </div>
                        </div>
                    </div>

                    <?php if($is_admitted): ?>
                    <!-- UNIFIED FINAL BILL ADJUSTMENTS (DISCOUNT + ADMISSION INSURANCE AUTO-FETCHED) -->
                    <?php
                        $savedTpaMeta = trim((string)($bill_meta['tpa_insurer'] ?? ''));
                        $admInsName   = trim((string)($selected['admission_insurance_name'] ?? ''));
                        $currentInsurerVal = $savedTpaMeta !== '' ? $savedTpaMeta : $admInsName;
                        $patientCatBadge   = trim((string)($selected['patient_category_name'] ?? 'Self-Pay / Cash'));
                        $insurerDisplayText = $currentInsurerVal !== ''
                            ? ($patientCatBadge . ' — ' . $currentInsurerVal)
                            : ($patientCatBadge . ' (Self-Pay / Base)');
                    ?>
                    <div id="billAdjustmentsPanel" class="mb-3 add-charge-section print-hide">
                        <div class="row g-2">
                            <div class="col-lg-6">
                                <div class="card border shadow-none h-100">
                                    <div class="card-header bg-light py-2 px-3 border-bottom d-flex justify-content-between align-items-center">
                                        <h6 class="mb-0 fw-bold text-dark small"><i class="bi bi-percent text-warning me-2"></i>BILL DISCOUNT</h6>
                                        <span class="text-muted fw-bold" style="font-size:9px;">AUTO-SAVES WITH CHARGE / PAYMENT / DISCHARGE</span>
                                    </div>
                                    <div class="card-body p-2">
                                        <div class="row g-2 align-items-end">
                                            <div class="col-4">
                                                <label class="form-label small fw-bold mb-1">TYPE</label>
                                                <select name="discount_type" id="discount_type" class="form-select compact-input" onchange="recalcLiveBillPreview()">
                                                    <option value="percent" <?= ($discount_data['discount_type'] ?? '') === 'percent' ? 'selected' : '' ?>>%</option>
                                                    <option value="fixed" <?= ($discount_data['discount_type'] ?? 'fixed') === 'fixed' ? 'selected' : '' ?>>₹</option>
                                                </select>
                                            </div>
                                            <div class="col-3">
                                                <label class="form-label small fw-bold mb-1">VALUE</label>
                                                <input type="number" name="discount_value" id="discount_value" class="form-control compact-input" min="0" step="0.01" value="<?= htmlspecialchars((string)($discount_data['discount_value'] ?? '0')) ?>" oninput="recalcLiveBillPreview()" required>
                                            </div>
                                            <div class="col-5">
                                                <label class="form-label small fw-bold mb-1">REASON</label>
                                                <input type="text" name="discount_reason" id="discount_reason" class="form-control compact-input" maxlength="255" placeholder="REASON" value="<?= htmlspecialchars($discount_data['reason'] ?? '', ENT_QUOTES) ?>">
                                            </div>
                                        </div>
                                    </div>
                                </div>
                            </div>
                            <div class="col-lg-6">
                                <div class="card border shadow-none h-100">
                                    <div class="card-header bg-light py-2 px-3 border-bottom d-flex justify-content-between align-items-center">
                                        <h6 class="mb-0 fw-bold text-dark small"><i class="bi bi-shield-check text-info me-2"></i>TPA / INSURER &amp; PRE-AUTH</h6>
                                        <span class="badge bg-primary-subtle text-primary border" style="font-size:9px;">ADMISSION CATEGORY: <?= htmlspecialchars($patientCatBadge) ?></span>
                                    </div>
                                    <div class="card-body p-2">
                                        <div class="row g-2 align-items-end">
                                            <div class="col-5">
                                                <label class="form-label small fw-bold mb-1">INSURANCE / CATEGORY</label>
                                                <input type="hidden" name="tpa_insurer" id="tpa_insurer" value="<?= htmlspecialchars($currentInsurerVal, ENT_QUOTES) ?>">
                                                <div class="form-control compact-input bg-light fw-bold text-primary d-flex align-items-center text-truncate keep-case" title="<?= htmlspecialchars($insurerDisplayText) ?>">
                                                    <i class="bi bi-lock-fill me-1 text-secondary" style="font-size:9px;"></i>
                                                    <span class="text-truncate"><?= htmlspecialchars($insurerDisplayText) ?></span>
                                                </div>
                                            </div>
                                            <div class="col-4">
                                                <label class="form-label small fw-bold mb-1">POLICY NO.</label>
                                                <input type="text" name="policy_no" id="policy_no" class="form-control compact-input keep-case" placeholder="Enter Policy No." value="<?= htmlspecialchars((string)($bill_meta['policy_no'] ?? '')) ?>">
                                            </div>
                                            <div class="col-3">
                                                <label class="form-label small fw-bold mb-1">PRE-AUTH (₹)</label>
                                                <input type="number" name="tpa_preauth_amount" id="tpa_preauth_amount" class="form-control compact-input" min="0" step="0.01" value="<?= htmlspecialchars((string)($bill_meta['tpa_preauth_amount'] ?? '0')) ?>" oninput="recalcLiveBillPreview()">
                                            </div>
                                        </div>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>

                    <!-- ADD SERVICE / PARTICULARS CHARGES (MULTI-ROW + MASTER RATE LOCK + AUTO BILLING) -->
                    <div class="card border shadow-none mb-3 add-charge-section print-hide" id="addChargeSection">
                        <div class="card-header bg-light py-2 px-3 border-bottom d-flex justify-content-between align-items-center flex-wrap gap-2">
                            <h6 class="mb-0 fw-bold text-dark small"><i class="bi bi-plus-circle text-primary me-2"></i>ADD SERVICE / PARTICULARS CHARGES</h6>
                            <div class="d-flex align-items-center flex-wrap gap-2">
                                <form method="POST" id="autoGenerateBillForm" class="m-0">
                                    <input type="hidden" name="billing_action" value="auto_generate_bill">
                                    <input type="hidden" name="ipd_id" value="<?= $selected_ipd_id ?>">
                                    <button type="submit" class="btn btn-sm btn-outline-success py-0 px-2 fw-bold" style="font-size:10px;" title="Auto-calculate Bed Rent by room category + Doctor Visit Charges from Ward Rounds">
                                        <i class="bi bi-magic me-1"></i> AUTO-GENERATE BILL (BED + DOCTOR VISITS)
                                        <?php if (!empty($auto_bill_preview['items'])): ?>
                                            <span class="badge bg-success ms-1"><?= count($auto_bill_preview['items']) ?></span>
                                        <?php endif; ?>
                                    </button>
                                </form>
                                <button type="button" class="btn btn-sm btn-outline-secondary py-0 px-2 fw-bold" id="btnRefreshServices" style="font-size:10px;" onclick="refreshBillingServices(this)" title="Reload newly added services & tariffs from Master">
                                    <i class="bi bi-arrow-clockwise me-1"></i> REFRESH SERVICES
                                </button>
                                <button type="button" class="btn btn-sm btn-outline-dark py-0 px-2 fw-bold" style="font-size:10px;" onclick="addChargeRow()">
                                    <i class="bi bi-plus-lg me-1"></i> ADD ROW
                                </button>
                                <a href="master_ipd_tariff.php" class="btn btn-sm btn-outline-secondary py-0 px-2 fw-bold" style="font-size:10px;">
                                    <i class="bi bi-sliders me-1"></i> IPD TARIFFS
                                </a>
                            </div>
                        </div>
                        <div class="card-body p-3">
                            <form method="POST" id="addChargeForm">
                                <input type="hidden" name="billing_action" value="add_charges_batch">
                                <input type="hidden" name="ipd_id" value="<?= $selected_ipd_id ?>">
                                <div id="chargeRowsContainer">
                                    <div class="charge-entry-row border rounded p-2 mb-2 bg-light-subtle">
                                        <div class="row g-2 align-items-end mb-2">
                                            <div class="col-md-2">
                                                <label class="form-label" style="font-size:9px; font-weight:800;">DATE</label>
                                                <input type="date" name="row_service_date[]" class="form-control compact-input fw-bold row-date" value="<?= date('Y-m-d') ?>" required>
                                            </div>
                                            <div class="col-md-4">
                                                <label class="form-label" style="font-size:9px; font-weight:800;">SERVICE / TARIFF ITEM (AUTO-RATE)</label>
                                                <div class="input-group input-group-sm">
                                                    <select name="row_service_id[]" class="form-select compact-input border-primary fw-semibold row-service" onchange="onChargeRowChange(this)">
                                                        <option value="">-- CUSTOM / MANUAL ENTRY --</option>
                                                        <?php foreach ($manual_charge_catalog as $ci): ?>
                                                            <option value="<?= (int)$ci['service_id'] ?>"
                                                                    data-head="<?= htmlspecialchars($ci['charge_head'], ENT_QUOTES) ?>"
                                                                    data-name="<?= htmlspecialchars($ci['charge_name'], ENT_QUOTES) ?>"
                                                                    data-unit="<?= htmlspecialchars($ci['unit_label'], ENT_QUOTES) ?>"
                                                                    data-rate="<?= htmlspecialchars((string)$ci['rate'], ENT_QUOTES) ?>"
                                                                    data-source="<?= htmlspecialchars($ci['source'], ENT_QUOTES) ?>">
                                                                <?= htmlspecialchars($ci['charge_name'] . ($ci['rate'] > 0 ? (' — ₹' . number_format((float)$ci['rate'], 2) . ' / ' . $ci['unit_label']) : '')) ?>
                                                            </option>
                                                        <?php endforeach; ?>
                                                    </select>
                                                    <button type="button" class="btn btn-outline-secondary compact-input px-2" onclick="refreshBillingServices(this)" title="Refresh Services List">
                                                        <i class="bi bi-arrow-clockwise"></i>
                                                    </button>
                                                </div>
                                            </div>
                                            <div class="col-md-3">
                                                <label class="form-label" style="font-size:9px; font-weight:800;">DOCTOR (FOR VISIT RATE)</label>
                                                <select name="row_doctor_id[]" class="form-select compact-input row-doctor" onchange="onChargeRowChange(this)">
                                                    <option value="">-- Select Doctor (if Visit) --</option>
                                                    <?php foreach ($ipd_doctors as $doc): ?>
                                                        <option value="<?= (int)$doc['id'] ?>" <?= ((int)($selected['doctor_id'] ?? 0) === (int)$doc['id']) ? 'selected' : '' ?>>
                                                            <?= htmlspecialchars($doc['full_name']) ?>
                                                        </option>
                                                    <?php endforeach; ?>
                                                </select>
                                            </div>
                                            <div class="col-md-3 row-head-wrap">
                                                <label class="form-label" style="font-size:9px; font-weight:800;">CHARGE HEAD</label>
                                                <select name="row_charge_head[]" class="form-select compact-input row-head">
                                                    <?php foreach ($charge_heads_map as $hk => $hl): ?>
                                                        <option value="<?= htmlspecialchars($hk) ?>" <?= $hk === 'MANUAL' ? 'selected' : '' ?>><?= htmlspecialchars($hl) ?></option>
                                                    <?php endforeach; ?>
                                                </select>
                                            </div>
                                        </div>
                                        <div class="row g-2 align-items-end">
                                            <!-- Non-editable display for locked Master service & rate (shown when Master item selected) -->
                                            <div class="col-md-9 d-none row-master-display">
                                                <label class="form-label" style="font-size:9px; font-weight:800;">
                                                    SELECTED MASTER SERVICE &amp; RATE <span class="badge bg-secondary-subtle text-dark border ms-1" style="font-size:8px;"><i class="bi bi-lock-fill"></i> NON-EDITABLE</span>
                                                </label>
                                                <div class="form-control compact-input bg-light d-flex justify-content-between align-items-center fw-bold text-dark keep-case row-master-summary"></div>
                                            </div>
                                            <!-- Editable fields ONLY for Custom / Manual / Unpriced entries -->
                                            <div class="col-md-5 row-manual-part-wrap">
                                                <label class="form-label" style="font-size:9px; font-weight:800;">PARTICULARS *</label>
                                                <input type="text" name="row_particulars[]" class="form-control compact-input keep-case row-particulars" placeholder="e.g. Special dressing / Custom consumables" required>
                                            </div>
                                            <div class="col-md-2">
                                                <label class="form-label" style="font-size:9px; font-weight:800;">QTY / VISITS *</label>
                                                <input type="number" name="row_quantity[]" class="form-control compact-input row-qty" value="1" min="1" required>
                                            </div>
                                            <div class="col-md-2 row-manual-unit-wrap">
                                                <label class="form-label" style="font-size:9px; font-weight:800;">UNIT</label>
                                                <input type="text" name="row_unit_label[]" class="form-control compact-input keep-case row-unit" value="unit" placeholder="days / visit">
                                            </div>
                                            <div class="col-md-2 row-manual-rate-wrap">
                                                <label class="form-label" style="font-size:9px; font-weight:800;">RATE (₹) *</label>
                                                <input type="number" name="row_rate[]" class="form-control compact-input fw-bold row-rate" value="0" min="0" step="0.01" required>
                                            </div>
                                            <div class="col-md-1 text-end">
                                                <button type="button" class="btn btn-outline-danger compact-input w-100 fw-bold row-remove-btn d-none" onclick="removeChargeRow(this)" title="Remove Row">
                                                    <i class="bi bi-x-lg"></i>
                                                </button>
                                            </div>
                                        </div>
                                        <small class="text-primary fw-bold d-none row-rate-hint mt-1 d-block" style="font-size:10px;"></small>
                                    </div>
                                </div>
                                <div class="d-flex justify-content-between align-items-center pt-2 border-top mt-2">
                                    <button type="button" class="btn btn-outline-secondary btn-sm fw-bold" style="font-size:11px;" onclick="addChargeRow()">
                                        <i class="bi bi-plus-circle me-1"></i> ADD MORE ROW
                                    </button>
                                    <button type="submit" class="btn btn-primary btn-sm fw-bold px-4" style="font-size:11px;">
                                        <i class="bi bi-check2-all me-1"></i> SAVE ALL CHARGES
                                    </button>
                                </div>
                            </form>
                        </div>
                    </div>
                    <?php endif; ?>

                    <?php if (!empty($daily_ledger)): ?>
                    <!-- DAY-BY-DAY LEDGER (CHARGES VS ADVANCE) -->
                    <div class="card border shadow-none mb-3 print-hide" id="dailyLedgerCard">
                        <div class="card-header bg-light py-2 px-3 border-bottom d-flex justify-content-between align-items-center">
                            <h6 class="mb-0 fw-bold text-dark small"><i class="bi bi-calendar3 text-info me-2"></i>DAY-BY-DAY STATEMENT (DAILY CHARGES VS ADVANCE)</h6>
                            <span class="badge bg-white text-dark border"><?= count($daily_ledger) ?> Day<?= count($daily_ledger) === 1 ? '' : 's' ?> Recorded</span>
                        </div>
                        <div class="card-body p-0">
                            <div class="table-responsive" style="max-height:240px; overflow-y:auto;">
                                <table class="table table-sm table-hover align-middle mb-0" style="font-size:11px;">
                                    <thead class="table-light">
                                        <tr>
                                            <th class="ps-3">Day</th>
                                            <th>Date</th>
                                            <th>Charges Added That Day</th>
                                            <th class="text-end">Day Charges</th>
                                            <th class="text-end">Day Paid (Advance / Settled)</th>
                                            <th class="text-end pe-3">Running Net Balance</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        <?php foreach ($daily_ledger as $dl): ?>
                                            <tr>
                                                <td class="ps-3 fw-bold text-primary">Day <?= (int)$dl['day_no'] ?></td>
                                                <td class="fw-semibold"><?= date('d M Y', strtotime($dl['date'])) ?></td>
                                                <td class="keep-case" style="max-width:260px;">
                                                    <?= !empty($dl['charge_items']) ? htmlspecialchars(implode(', ', $dl['charge_items'])) : '<span class="text-muted">-</span>' ?>
                                                    <?php if (!empty($dl['receipts'])): ?>
                                                        <div class="text-success" style="font-size:10px;"><?= htmlspecialchars(implode(' | ', $dl['receipts'])) ?></div>
                                                    <?php endif; ?>
                                                </td>
                                                <td class="text-end fw-semibold">₹<?= number_format((float)$dl['charges_total'], 2) ?></td>
                                                <td class="text-end fw-bold text-success">
                                                    <?= $dl['net_paid_day'] >= 0 ? '' : '-' ?>₹<?= number_format(abs((float)$dl['net_paid_day']), 2) ?>
                                                </td>
                                                <td class="text-end pe-3 fw-bold <?= $dl['running_balance'] > 0 ? 'text-danger' : 'text-success' ?>">
                                                    <?php if ($dl['running_balance'] > 0): ?>
                                                        Due ₹<?= number_format((float)$dl['running_balance'], 2) ?>
                                                    <?php elseif ($dl['running_balance'] < 0): ?>
                                                        Extra Adv ₹<?= number_format(abs((float)$dl['running_balance']), 2) ?>
                                                    <?php else: ?>
                                                        Settled ₹0.00
                                                    <?php endif; ?>
                                                </td>
                                            </tr>
                                        <?php endforeach; ?>
                                    </tbody>
                                </table>
                            </div>
                        </div>
                    </div>
                    <?php endif; ?>

                    <?php if (!empty($head_totals)): ?>
                    <!-- HEAD-WISE EXPENSE SUMMARY STRIP -->
                    <div class="d-flex flex-wrap gap-2 mb-3 print-hide">
                        <?php foreach ($head_totals as $ht): ?>
                            <div class="border rounded px-2 py-1 bg-light small">
                                <span class="text-muted fw-bold" style="font-size:10px;"><?= htmlspecialchars($ht['label']) ?>:</span>
                                <span class="fw-bold text-dark ms-1">₹<?= number_format((float)$ht['total_amount'], 2) ?></span>
                            </div>
                        <?php endforeach; ?>
                    </div>
                    <?php endif; ?>

                    <!-- ITEMIZED BILL TABLE -->
                    <div class="card border-0 shadow-none" id="itemizedBillCard">
                        <div class="card-header bg-white py-2 px-0 border-bottom mb-2 print-hide">
                            <h6 class="mb-0 fw-bold text-dark small"><i class="bi bi-list-columns-reverse text-secondary me-2"></i>ITEMIZED BILL DETAILS</h6>
                        </div>
                        <div class="card-body p-0">
                            <?php
                                $showSerial = !empty($billOpts['show_serial_col']);
                                $showDate   = !empty($billOpts['show_date_col']);
                                $showUnit   = !empty($billOpts['show_unit_label']);
                                $labelCols  = 3 + ($showSerial ? 1 : 0) + ($showDate ? 1 : 0);
                            ?>
                            <table class="table table-hover mb-0">
                                <thead>
                                    <tr>
                                        <?php if ($showSerial): ?><th class="ps-2" style="width:40px;">#</th><?php endif; ?>
                                        <?php if ($showDate): ?><th>DATE</th><?php endif; ?>
                                        <th>PARTICULARS</th>
                                        <th class="text-end"><?= $showUnit ? 'QTY / UNIT' : 'QTY' ?></th>
                                        <th class="text-end">RATE (₹)</th>
                                        <th class="text-end pe-2">AMOUNT (₹)</th>
                                        <?php if ($is_admitted): ?><th class="text-center print-hide" style="width:90px;">ACTIONS</th><?php endif; ?>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php if(empty($bill_items)): ?>
                                        <tr><td colspan="<?= $labelCols + ($is_admitted ? 2 : 1) ?>" class="text-center text-muted py-5 fw-bold">NO SERVICES BILLED YET. ADD CHARGES ABOVE.</td></tr>
                                    <?php else: ?>
                                        <?php foreach($bill_items as $idx => $item): ?>
                                            <?php
                                                $partLabel = trim((string)($item['particulars'] ?? '')) ?: trim((string)($item['service_name'] ?? 'N/A'));
                                                $uLabel = trim((string)($item['unit_label'] ?? '')) ?: 'unit';
                                                $isMasterLockedItem = (!empty($item['service_id']) || in_array(strtoupper((string)($item['source_module'] ?? '')), ['AUTO_BED_RENT', 'AUTO_DOC_VISIT'], true)) && ((float)$item['rate'] > 0);
                                                $editPayload = [
                                                    'id' => (int)$item['id'],
                                                    'service_date' => date('Y-m-d', strtotime((string)$item['service_date'])),
                                                    'charge_head' => strtoupper(trim((string)($item['charge_head'] ?? 'MANUAL'))) ?: 'MANUAL',
                                                    'particulars' => $partLabel,
                                                    'quantity' => (int)$item['quantity'],
                                                    'unit_label' => $uLabel,
                                                    'rate' => (float)$item['rate'],
                                                    'locked' => $isMasterLockedItem,
                                                ];
                                            ?>
                                            <tr>
                                                <?php if ($showSerial): ?><td class="ps-2 text-secondary align-middle"><?= $idx + 1 ?></td><?php endif; ?>
                                                <?php if ($showDate): ?><td class="fw-semibold text-secondary align-middle"><?= date('d M Y', strtotime($item['service_date'])) ?></td><?php endif; ?>
                                                <td class="fw-semibold text-dark align-middle keep-case">
                                                    <?= htmlspecialchars($partLabel) ?>
                                                    <?php if (!empty($item['charge_head']) && $item['charge_head'] !== 'MANUAL'): ?>
                                                        <span class="badge bg-light text-secondary border ms-1 print-hide" style="font-size:9px;"><?= htmlspecialchars($item['charge_head']) ?></span>
                                                    <?php endif; ?>
                                                </td>
                                                <td class="text-end align-middle keep-case"><?= (int)$item['quantity'] ?><?= $showUnit ? ' ' . htmlspecialchars($uLabel) : '' ?></td>
                                                <td class="text-end align-middle"><?= number_format((float)$item['rate'], 2) ?></td>
                                                <td class="text-end pe-2 fw-bold text-dark align-middle"><?= number_format((float)$item['amount'], 2) ?></td>
                                                <?php if ($is_admitted): ?>
                                                <td class="text-center align-middle print-hide text-nowrap">
                                                    <button type="button" class="btn btn-sm btn-outline-primary py-0 px-1 me-1" title="Edit Charge"
                                                        onclick='openEditChargeModal(<?= htmlspecialchars(json_encode($editPayload), ENT_QUOTES, "UTF-8") ?>)'>
                                                        <i class="bi bi-pencil"></i>
                                                    </button>
                                                    <form method="POST" class="d-inline m-0" onsubmit="return confirm('Remove this charge item?');">
                                                        <input type="hidden" name="billing_action" value="delete_charge">
                                                        <input type="hidden" name="ipd_id" value="<?= $selected_ipd_id ?>">
                                                        <input type="hidden" name="charge_id" value="<?= (int)$item['id'] ?>">
                                                        <button type="submit" class="btn btn-sm btn-outline-danger py-0 px-1" title="Delete"><i class="bi bi-trash"></i></button>
                                                    </form>
                                                </td>
                                                <?php endif; ?>
                                            </tr>
                                        <?php endforeach; ?>
                                        
                                        <!-- CLEAN TOTALS ROWS -->
                                        <tr class="totals-row totals-row-top">
                                            <td colspan="<?= $labelCols ?>" class="text-end fw-bold">Subtotal</td>
                                            <td class="text-end pe-2 fw-bold">₹<?= number_format($total_charges, 2) ?></td>
                                            <?php if ($is_admitted): ?><td class="print-hide"></td><?php endif; ?>
                                        </tr>
                                        <?php if (!empty($billOpts['show_discount']) && $discount_amount > 0): ?>
                                        <tr class="totals-row">
                                            <td colspan="<?= $labelCols ?>" class="text-end fw-bold text-warning">Less: Discount</td>
                                            <td class="text-end pe-2 fw-bold text-warning">-₹<?= number_format($discount_amount, 2) ?></td>
                                            <?php if ($is_admitted): ?><td class="print-hide"></td><?php endif; ?>
                                        </tr>
                                        <?php endif; ?>
                                        <?php if (!empty($billOpts['show_advance'])): ?>
                                            <?php
                                                $activeReceipts = array_values(array_filter($ipd_payments, static fn($p) => $p['status'] === 'ACTIVE' && $p['transaction_type'] !== 'REFUND'));
                                                $receiptRefs = implode(', ', array_map(static fn($p) => (string)$p['receipt_no'], $activeReceipts));
                                            ?>
                                            <tr class="totals-row">
                                                <td colspan="<?= $labelCols ?>" class="text-end fw-bold text-success">
                                                    Less: Advance &amp; Payments Received<?= $receiptRefs !== '' ? ' (' . htmlspecialchars($receiptRefs) . ')' : '' ?>
                                                </td>
                                                <td class="text-end pe-2 fw-bold text-success"><?= $total_paid > 0 ? '-' : '' ?>₹<?= number_format($total_paid, 2) ?></td>
                                                <?php if ($is_admitted): ?><td class="print-hide"></td><?php endif; ?>
                                            </tr>
                                            <?php if ($total_refunded > 0): ?>
                                            <tr class="totals-row">
                                                <td colspan="<?= $labelCols ?>" class="text-end fw-bold text-danger">Add: Refunds Issued to Patient</td>
                                                <td class="text-end pe-2 fw-bold text-danger">+₹<?= number_format($total_refunded, 2) ?></td>
                                                <?php if ($is_admitted): ?><td class="print-hide"></td><?php endif; ?>
                                            </tr>
                                            <?php endif; ?>
                                        <?php endif; ?>
                                        <?php if (!empty($billOpts['show_tpa_section'])): ?>
                                        <tr class="totals-row">
                                            <td colspan="<?= $labelCols ?>" class="text-end fw-bold text-info">Less: TPA Pre-Auth / Approved Amount</td>
                                            <td class="text-end pe-2 fw-bold text-info"><?= $tpa_preauth > 0 ? '-' : '' ?>₹<?= number_format($tpa_preauth, 2) ?></td>
                                            <?php if ($is_admitted): ?><td class="print-hide"></td><?php endif; ?>
                                        </tr>
                                        <?php endif; ?>
                                        <tr class="totals-row totals-row-final">
                                            <?php if ($refundable_amount > 0): ?>
                                                <td colspan="<?= $labelCols ?>" class="text-end fw-bold text-success">Refundable to Patient</td>
                                                <td class="text-end pe-2 fw-bold text-success">₹<?= number_format($refundable_amount, 2) ?></td>
                                            <?php else: ?>
                                                <td colspan="<?= $labelCols ?>" class="text-end fw-bold <?= $balance_due > 0 ? 'text-danger' : 'text-success' ?>">Balance Payable</td>
                                                <td class="text-end pe-2 fw-bold <?= $balance_due > 0 ? 'text-danger' : 'text-success' ?>">₹<?= number_format($balance_due, 2) ?></td>
                                            <?php endif; ?>
                                            <?php if ($is_admitted): ?><td class="print-hide"></td><?php endif; ?>
                                        </tr>
                                    <?php endif; ?>
                                </tbody>
                            </table>

                            <?php if ($billFooter !== ''): ?>
                                <div class="small text-muted mt-2 keep-case"><?= htmlspecialchars($billFooter) ?></div>
                            <?php endif; ?>

                            <?php if (!empty($billOpts['show_signatures'])): ?>
                            <div class="print-only print-signatures">
                                <?php foreach ($billSigs as $sLbl): ?>
                                    <div>
                                        <hr>
                                        <span><?= htmlspecialchars($sLbl) ?></span>
                                    </div>
                                <?php endforeach; ?>
                            </div>
                            <?php endif; ?>
                        </div>
                    </div>

                    <!-- BOTTOM 4 BILL ACTIONS BAR -->
                    <div class="border-top pt-3 mt-3 d-flex flex-wrap justify-content-end gap-2 print-hide" id="billActionsBar">
                        <?php if ($is_admitted): ?>
                            <button type="button" class="btn btn-outline-primary btn-sm fw-bold px-3" onclick="submitSaveBill()">
                                <i class="bi bi-save me-1"></i> SAVE BILL
                            </button>
                        <?php endif; ?>
                        <button type="button" class="btn btn-outline-dark btn-sm fw-bold px-3" onclick="triggerPrintBill('provisional')">
                            <i class="bi bi-printer me-1"></i> PRINT PROVISIONAL BILL
                        </button>
                        <?php if ($is_admitted): ?>
                            <button type="button" class="btn btn-danger btn-sm fw-bold px-3" onclick="confirmDischarge()">
                                <i class="bi bi-check2-circle me-1"></i> FINALIZE BILL
                            </button>
                        <?php endif; ?>
                        <button type="button" class="btn btn-success btn-sm fw-bold px-3" onclick="triggerPrintBill('final')" <?= !$is_bill_finalized ? 'disabled title="Finalize bill first to print finalized bill"' : '' ?>>
                            <i class="bi bi-printer-fill me-1"></i> PRINT FINALIZED BILL
                        </button>
                    </div>
                    
                </div>
            </div>
        <?php endif; ?>
    </div>
</div>

<?php if ($selected): ?>
<!-- RECORD PAYMENT / ADVANCE / SETTLEMENT / REFUND MODAL POPUP -->
<div class="modal fade print-hide" id="ipdPaymentModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered modal-lg">
        <form method="POST" id="ipdPaymentForm" class="modal-content border-0 shadow">
            <input type="hidden" name="billing_action" value="record_payment">
            <input type="hidden" name="ipd_id" value="<?= (int)$selected_ipd_id ?>">
            <div class="modal-header bg-success text-white py-2 px-3">
                <h6 class="modal-title fw-bold mb-0"><i class="bi bi-wallet2 me-1"></i> RECORD ADVANCE / PAYMENT RECEIPT</h6>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body p-3">
                <div class="row g-2 mb-2">
                    <div class="col-md-6">
                        <label class="form-label small fw-bold mb-1">TRANSACTION TYPE</label>
                        <select name="transaction_type" id="pay_tx_type" class="form-select compact-input" onchange="onPayTxTypeChange()">
                            <option value="ADVANCE" selected>ADVANCE</option>
                            <option value="FINAL_SETTLEMENT">FINAL SETTLEMENT</option>
                            <option value="REFUND">REFUND</option>
                        </select>
                    </div>
                    <div class="col-md-6">
                        <label class="form-label small fw-bold mb-1">PAYMENT DATE</label>
                        <input type="text" name="payment_date" id="pay_payment_date" class="form-control compact-input keep-case js-datetime-picker" value="<?= date('Y-m-d H:i:s') ?>" placeholder="DD MMM YYYY HH:MM AM/PM" autocomplete="off" required>
                    </div>
                </div>

                <div class="d-flex justify-content-between align-items-center mb-1">
                    <label class="form-label small fw-bold mb-0">PAYMENT MODES &amp; BREAKUP</label>
                    <?php if ($balance_due > 0): ?>
                        <button type="button" class="btn btn-link p-0 small fw-bold text-decoration-none" onclick="fillSuggestedPayAmount(<?= json_encode(round($balance_due, 2)) ?>, 'FINAL_SETTLEMENT')">Fill Due ₹<?= number_format($balance_due, 2) ?></button>
                    <?php elseif ($refundable_amount > 0): ?>
                        <button type="button" class="btn btn-link p-0 small fw-bold text-success text-decoration-none" onclick="fillSuggestedPayAmount(<?= json_encode(round($refundable_amount, 2)) ?>, 'REFUND')">Fill Refund ₹<?= number_format($refundable_amount, 2) ?></button>
                    <?php endif; ?>
                </div>

                <div class="border rounded p-2 bg-light mb-2" style="max-height:220px; overflow-y:auto;">
                    <?php foreach ($payment_modes as $idx => $pm): ?>
                        <?php
                            $pmId = (int)$pm['id'];
                            $pmName = strtoupper((string)$pm['mode_name']);
                            $isCash = (strtolower((string)$pm['mode_name']) === 'cash');
                            $defaultFillAmt = ($idx === 0) ? ($balance_due > 0 ? round($balance_due, 2) : ($refundable_amount > 0 ? round($refundable_amount, 2) : 0)) : 0;
                        ?>
                        <div class="row g-2 align-items-center mb-1">
                            <div class="col-4">
                                <span class="small fw-bold text-dark"><?= htmlspecialchars($pmName) ?></span>
                                <input type="hidden" name="pay_mode_ids[<?= $pmId ?>]" value="<?= $pmId ?>">
                            </div>
                            <div class="col-4">
                                <input type="number" name="pay_mode_amounts[<?= $pmId ?>]" class="form-control compact-input pay-split-amt <?= $idx === 0 ? 'pay-primary-amt' : '' ?>" min="0" step="0.01" placeholder="0.00" value="<?= $defaultFillAmt > 0 ? htmlspecialchars((string)$defaultFillAmt) : '' ?>" oninput="recalcPaySplitTotal()">
                            </div>
                            <div class="col-4">
                                <?php if (!$isCash): ?>
                                    <input type="text" name="pay_mode_refs[<?= $pmId ?>]" class="form-control compact-input keep-case" placeholder="Ref / UTR">
                                <?php else: ?>
                                    <input type="hidden" name="pay_mode_refs[<?= $pmId ?>]" value="">
                                    <span class="text-muted" style="font-size:10px;">Cash Counter</span>
                                <?php endif; ?>
                            </div>
                        </div>
                    <?php endforeach; ?>
                    <div class="d-flex justify-content-between border-top pt-1 mt-1 small fw-bold">
                        <span>TOTAL ENTRY:</span>
                        <span id="paySplitTotalDisplay" class="text-primary">₹<?= number_format($balance_due > 0 ? $balance_due : ($refundable_amount > 0 ? $refundable_amount : 0), 2) ?></span>
                    </div>
                </div>

                <div>
                    <label class="form-label small fw-bold mb-1">REMARKS / NOTE</label>
                    <input type="text" name="payment_remarks" class="form-control compact-input keep-case" maxlength="255" placeholder="Remarks / Note (optional)">
                </div>
            </div>
            <div class="modal-footer bg-light py-2">
                <button type="button" class="btn btn-light btn-sm border fw-bold" data-bs-dismiss="modal">CANCEL</button>
                <button type="submit" class="btn btn-success btn-sm fw-bold px-4">SAVE RECEIPT</button>
            </div>
        </form>
    </div>
</div>
<?php endif; ?>

<?php if ($selected && $is_admitted): ?>
<!-- EDIT SERVICE CHARGE MODAL -->
<div class="modal fade print-hide" id="editChargeModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <form method="POST" id="editChargeForm" class="modal-content border-0 shadow">
            <input type="hidden" name="billing_action" value="edit_charge">
            <input type="hidden" name="ipd_id" value="<?= (int)$selected_ipd_id ?>">
            <input type="hidden" name="edit_charge_id" id="edit_charge_id" value="0">
            <div class="modal-header bg-primary text-white py-2 px-3">
                <h6 class="modal-title fw-bold mb-0"><i class="bi bi-pencil-square me-1"></i> EDIT SERVICE CHARGE</h6>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body p-3">
                <div id="editMasterLockBanner" class="alert alert-info py-1 px-2 small fw-bold mb-2 d-none">
                    <i class="bi bi-lock-fill me-1"></i> MASTER TARIFF ITEM: RATE &amp; PARTICULARS ARE LOCKED (EDIT DATE / QTY ONLY).
                </div>
                <div id="editLockedSummaryCard" class="border rounded bg-light p-2 mb-2 d-none">
                    <div class="small text-muted fw-bold" style="font-size:10px;">PARTICULARS &amp; MASTER RATE</div>
                    <div class="d-flex justify-content-between align-items-center fw-bold text-dark small mt-1">
                        <span id="editLockedPartText"></span>
                        <span class="text-primary" id="editLockedRateText"></span>
                    </div>
                </div>
                <div class="row g-2">
                    <div class="col-md-5">
                        <label class="form-label small fw-bold text-secondary mb-1">DATE *</label>
                        <input type="date" name="service_date" id="edit_service_date" class="form-control compact-input fw-bold" required>
                    </div>
                    <div class="col-md-7" id="edit_charge_head_wrap">
                        <label class="form-label small fw-bold text-secondary mb-1">CHARGE HEAD *</label>
                        <select name="charge_head" id="edit_charge_head" class="form-select compact-input">
                            <?php foreach ($charge_heads_map as $hk => $hl): ?>
                                <option value="<?= htmlspecialchars($hk) ?>"><?= htmlspecialchars($hl) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="col-12" id="edit_particulars_wrap">
                        <label class="form-label small fw-bold text-secondary mb-1">PARTICULARS *</label>
                        <input type="text" name="particulars" id="edit_particulars" class="form-control compact-input keep-case fw-semibold" required>
                    </div>
                    <div class="col-md-4">
                        <label class="form-label small fw-bold text-secondary mb-1">QTY *</label>
                        <input type="number" name="quantity" id="edit_qty" min="1" class="form-control compact-input fw-bold" required oninput="updateEditAmountPreview()">
                    </div>
                    <div class="col-md-4" id="edit_unit_wrap">
                        <label class="form-label small fw-bold text-secondary mb-1">UNIT</label>
                        <input type="text" name="unit_label" id="edit_unit" class="form-control compact-input keep-case">
                    </div>
                    <div class="col-md-4" id="edit_rate_wrap">
                        <label class="form-label small fw-bold text-secondary mb-1">RATE (₹) *</label>
                        <input type="number" name="rate" id="edit_rate" step="0.01" min="0" class="form-control compact-input fw-bold" required oninput="updateEditAmountPreview()">
                    </div>
                    <div class="col-12 pt-1">
                        <div class="d-flex justify-content-between align-items-center bg-light border rounded px-3 py-2 small fw-bold">
                            <span class="text-secondary">UPDATED LINE AMOUNT:</span>
                            <span class="text-primary fs-6" id="edit_amount_preview">₹0.00</span>
                        </div>
                    </div>
                </div>
            </div>
            <div class="modal-footer bg-light py-2">
                <button type="button" class="btn btn-light btn-sm border fw-bold" data-bs-dismiss="modal">CANCEL</button>
                <button type="submit" class="btn btn-primary btn-sm fw-bold px-3">UPDATE CHARGE</button>
            </div>
        </form>
    </div>
</div>
<?php endif; ?>

<script src="https://cdn.jsdelivr.net/npm/sweetalert2@11"></script>
<script>
let IPD_DOCTOR_TARIFFS = <?= json_encode($doctor_tariffs_map, JSON_UNESCAPED_UNICODE) ?>;
const IPD_STAY_DAYS_NUM = <?= (int)$stay_days ?>;
const IPD_FOCUS_ADVANCE = <?= $focus_advance ? 'true' : 'false' ?>;
const IPD_SELECTED_ID = <?= (int)$selected_ipd_id ?>;
const IPD_CHARGE_HEADS_MAP = <?= json_encode($charge_heads_map, JSON_UNESCAPED_UNICODE) ?>;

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

<?php if (!empty($err)): ?>
    Swal.fire({
        icon: 'error', 
        title: 'Error', 
        text: <?= json_encode($err) ?>
    });
<?php endif; ?>

function openPaymentModal() {
    const txSel = document.getElementById('pay_tx_type');
    if (txSel) txSel.value = 'ADVANCE';
    if (typeof bootstrap !== 'undefined') {
        bootstrap.Modal.getOrCreateInstance(document.getElementById('ipdPaymentModal')).show();
    }
}

function escapeBillHtml(val) {
    const d = document.createElement('div');
    d.textContent = val ?? '';
    return d.innerHTML;
}

function setRowMasterLock(rowEl, isLocked, summaryLabel = '', summaryRateText = '') {
    if (!rowEl) return;
    const headWrap  = rowEl.querySelector('.row-head-wrap');
    const masterBox = rowEl.querySelector('.row-master-display');
    const summaryEl = rowEl.querySelector('.row-master-summary');
    const manPart   = rowEl.querySelector('.row-manual-part-wrap');
    const manUnit   = rowEl.querySelector('.row-manual-unit-wrap');
    const manRate   = rowEl.querySelector('.row-manual-rate-wrap');

    if (headWrap)  headWrap.classList.toggle('d-none', !!isLocked);
    if (masterBox) masterBox.classList.toggle('d-none', !isLocked);
    if (manPart)   manPart.classList.toggle('d-none', !!isLocked);
    if (manUnit)   manUnit.classList.toggle('d-none', !!isLocked);
    if (manRate)   manRate.classList.toggle('d-none', !!isLocked);

    if (isLocked && summaryEl) {
        summaryEl.innerHTML = '<span>' + escapeBillHtml(summaryLabel) + '</span><span class="text-primary ms-2">' + escapeBillHtml(summaryRateText) + '</span>';
    }
}

function onChargeRowChange(el) {
    const rowEl = el?.closest('.charge-entry-row');
    if (!rowEl) return;
    const srvSel  = rowEl.querySelector('.row-service');
    const docSel  = rowEl.querySelector('.row-doctor');
    const headSel = rowEl.querySelector('.row-head');
    const partEl  = rowEl.querySelector('.row-particulars');
    const qtyEl   = rowEl.querySelector('.row-qty');
    const unitEl  = rowEl.querySelector('.row-unit');
    const rateEl  = rowEl.querySelector('.row-rate');
    const hint    = rowEl.querySelector('.row-rate-hint');

    const srvOpt = srvSel && srvSel.selectedIndex >= 0 ? srvSel.options[srvSel.selectedIndex] : null;
    if (!srvSel || !srvSel.value || !srvOpt) {
        setRowMasterLock(rowEl, false);
        if (hint) hint.classList.add('d-none');
        return;
    }

    const srvId = String(srvSel.value);
    const docId = docSel ? String(docSel.value || '') : '';
    const docOptText = (docSel && docSel.selectedIndex >= 0 && docId) ? docSel.options[docSel.selectedIndex].text.trim() : '';

    // 1. Check Doctor Tariff Master first when a doctor + service pair exists (e.g. VISIT CHARGES)
    const docKey = docId ? (docId + '_' + srvId) : '';
    const docMatch = (docKey && IPD_DOCTOR_TARIFFS[docKey]) ? IPD_DOCTOR_TARIFFS[docKey] : null;

    if (docMatch && Number(docMatch.rate || 0) > 0) {
        if (headSel) headSel.value = 'DOCTOR';
        const cleanDoc = docOptText.replace(/^dr\.?\s*/i, '').trim();
        const label = String(docMatch.charge_name || srvOpt.getAttribute('data-name') || 'VISIT CHARGES').toUpperCase() + (cleanDoc ? (' (DR. ' + cleanDoc.toUpperCase() + ')') : '');
        const unit = docMatch.unit_label || 'visit';
        const rate = Number(docMatch.rate);
        if (partEl) partEl.value = label;
        if (unitEl) unitEl.value = unit;
        if (rateEl) rateEl.value = rate.toFixed(2);
        setRowMasterLock(rowEl, true, label, '₹' + rate.toFixed(2) + ' / ' + unit);
        if (hint) {
            hint.className = 'text-primary fw-bold row-rate-hint mt-1 d-block';
            hint.textContent = 'Fetched from Doctor Tariff Master (₹' + rate.toFixed(2) + ' / ' + unit + ')';
            hint.classList.remove('d-none');
        }
        return;
    }

    // 2. Fallback to IPD Tariff Master / Service Catalog
    const head = srvOpt.getAttribute('data-head') || 'MANUAL';
    const name = srvOpt.getAttribute('data-name') || '';
    const unit = srvOpt.getAttribute('data-unit') || 'unit';
    const rate = Number(srvOpt.getAttribute('data-rate') || '0');
    const src  = srvOpt.getAttribute('data-source') || 'Service Catalog';

    if (headSel) headSel.value = head;
    if (partEl) partEl.value = name;
    if (unitEl) unitEl.value = unit;
    if (rateEl) rateEl.value = rate.toFixed(2);

    if (rate > 0) {
        setRowMasterLock(rowEl, true, name.toUpperCase(), '₹' + rate.toFixed(2) + ' / ' + unit);
        if (hint) {
            hint.className = 'text-primary fw-bold row-rate-hint mt-1 d-block';
            hint.textContent = 'Fetched from ' + src + ' (₹' + rate.toFixed(2) + ' / ' + unit + ')';
            hint.classList.remove('d-none');
        }
    } else {
        setRowMasterLock(rowEl, false);
        if (hint) {
            hint.className = 'text-muted fw-bold row-rate-hint mt-1 d-block';
            hint.textContent = 'No tariff rate configured — enter rate manually or configure in IPD / Doctor Tariffs.';
            hint.classList.remove('d-none');
        }
    }
}

function refreshBillingServices(triggerBtn = null) {
    if (!IPD_SELECTED_ID) return;
    const icon = triggerBtn ? triggerBtn.querySelector('i') : null;
    if (icon) icon.classList.add('spin-anim');

    fetch('ipd_billing.php?ajax_refresh_services=1&ipd_id=' + encodeURIComponent(IPD_SELECTED_ID), { cache: 'no-store' })
        .then(r => r.json())
        .then(data => {
            if (!data || !data.success) {
                throw new Error(data?.error || 'Could not refresh services');
            }
            IPD_DOCTOR_TARIFFS = data.doctor_tariffs || {};
            const catalog = data.catalog || [];
            const docs = data.doctors || [];

            document.querySelectorAll('#chargeRowsContainer .charge-entry-row').forEach(rowEl => {
                const srvSel = rowEl.querySelector('.row-service');
                const docSel = rowEl.querySelector('.row-doctor');
                if (srvSel) {
                    const prevSrv = srvSel.value;
                    let html = '<option value="">-- CUSTOM / MANUAL ENTRY --</option>';
                    catalog.forEach(ci => {
                        const rateNum = Number(ci.rate || 0);
                        const label = ci.charge_name + (rateNum > 0 ? (' — ₹' + rateNum.toLocaleString('en-IN', { minimumFractionDigits: 2, maximumFractionDigits: 2 }) + ' / ' + ci.unit_label) : '');
                        html += `<option value="${parseInt(ci.service_id, 10)}" data-head="${escapeBillHtml(ci.charge_head)}" data-name="${escapeBillHtml(ci.charge_name)}" data-unit="${escapeBillHtml(ci.unit_label)}" data-rate="${rateNum}" data-source="${escapeBillHtml(ci.source)}">${escapeBillHtml(label)}</option>`;
                    });
                    srvSel.innerHTML = html;
                    if (prevSrv) srvSel.value = prevSrv;
                }
                if (docSel) {
                    const prevDoc = docSel.value;
                    let dHtml = '<option value="">-- Select Doctor (if Visit) --</option>';
                    docs.forEach(d => {
                        dHtml += `<option value="${parseInt(d.id, 10)}">${escapeBillHtml(d.full_name)}</option>`;
                    });
                    docSel.innerHTML = dHtml;
                    if (prevDoc) docSel.value = prevDoc;
                }
                if (srvSel && srvSel.value) {
                    onChargeRowChange(srvSel);
                }
            });

            if (typeof Swal !== 'undefined') {
                Swal.fire({
                    icon: 'success',
                    title: 'Services Refreshed',
                    text: catalog.length + ' service(s) loaded from Master.',
                    timer: 1800,
                    showConfirmButton: false,
                    toast: true,
                    position: 'top-end'
                });
            }
        })
        .catch(err => {
            if (typeof Swal !== 'undefined') {
                Swal.fire({ icon: 'error', title: 'Refresh Failed', text: err.message || 'Network error' });
            }
        })
        .finally(() => {
            if (icon) icon.classList.remove('spin-anim');
        });
}

function updateRowRemoveButtons() {
    const rows = document.querySelectorAll('#chargeRowsContainer .charge-entry-row');
    rows.forEach((r) => {
        const btn = r.querySelector('.row-remove-btn');
        if (btn) btn.classList.toggle('d-none', rows.length <= 1);
    });
}

function addChargeRow() {
    const container = document.getElementById('chargeRowsContainer');
    if (!container) return;
    const firstRow = container.querySelector('.charge-entry-row');
    if (!firstRow) return;
    const clone = firstRow.cloneNode(true);
    // Clean up any cloned Flatpickr altInput elements so cloned row initializes cleanly
    clone.querySelectorAll('input.flatpickr-input[readonly], input.form-control.input').forEach(altEl => {
        if (!altEl.classList.contains('row-date')) altEl.remove();
    });
    const dateEl = clone.querySelector('.row-date');
    if (dateEl) {
        dateEl.classList.remove('flatpickr-input');
        dateEl.type = 'date';
        dateEl.style.display = '';
        dateEl.value = '<?= date('Y-m-d') ?>';
        delete dateEl._flatpickr;
    }
    const srvSel = clone.querySelector('.row-service');
    const headSel = clone.querySelector('.row-head');
    const partEl = clone.querySelector('.row-particulars');
    const qtyEl  = clone.querySelector('.row-qty');
    const unitEl = clone.querySelector('.row-unit');
    const rateEl = clone.querySelector('.row-rate');
    const hint   = clone.querySelector('.row-rate-hint');
    if (srvSel) srvSel.value = '';
    if (headSel) headSel.value = 'MANUAL';
    if (partEl) partEl.value = '';
    if (qtyEl) qtyEl.value = '1';
    if (unitEl) unitEl.value = 'unit';
    if (rateEl) rateEl.value = '0';
    if (hint) hint.classList.add('d-none');
    setRowMasterLock(clone, false);
    container.appendChild(clone);
    if (dateEl && typeof flatpickr !== 'undefined') {
        flatpickr(dateEl, {
            altInput: true,
            altFormat: 'd M Y',
            dateFormat: 'Y-m-d',
            disableMobile: true,
            allowInput: true
        });
    }
    updateRowRemoveButtons();
    srvSel?.focus();
}

function removeChargeRow(btn) {
    const rows = document.querySelectorAll('#chargeRowsContainer .charge-entry-row');
    if (rows.length <= 1) return;
    btn?.closest('.charge-entry-row')?.remove();
    updateRowRemoveButtons();
}

function openEditChargeModal(data) {
    if (!data) return;
    document.getElementById('edit_charge_id').value = data.id || 0;
    document.getElementById('edit_service_date').value = data.service_date || '<?= date('Y-m-d') ?>';
    document.getElementById('edit_charge_head').value = data.charge_head || 'MANUAL';
    const partEl = document.getElementById('edit_particulars');
    const rateEl = document.getElementById('edit_rate');
    const unitEl = document.getElementById('edit_unit');
    const lockBanner = document.getElementById('editMasterLockBanner');
    const lockCard   = document.getElementById('editLockedSummaryCard');
    const headWrap   = document.getElementById('edit_charge_head_wrap');
    const partWrap   = document.getElementById('edit_particulars_wrap');
    const unitWrap   = document.getElementById('edit_unit_wrap');
    const rateWrap   = document.getElementById('edit_rate_wrap');

    partEl.value = data.particulars || '';
    document.getElementById('edit_qty').value = Math.max(1, parseInt(data.quantity || 1, 10) || 1);
    unitEl.value = data.unit_label || 'unit';
    rateEl.value = Number(data.rate || 0).toFixed(2);

    const isLocked = !!data.locked;
    if (headWrap) headWrap.classList.toggle('d-none', isLocked);
    if (partWrap) partWrap.classList.toggle('d-none', isLocked);
    if (unitWrap) unitWrap.classList.toggle('d-none', isLocked);
    if (rateWrap) rateWrap.classList.toggle('d-none', isLocked);
    if (lockBanner) lockBanner.classList.toggle('d-none', !isLocked);
    if (lockCard) {
        lockCard.classList.toggle('d-none', !isLocked);
        if (isLocked) {
            document.getElementById('editLockedPartText').textContent = data.particulars || '';
            document.getElementById('editLockedRateText').textContent = '₹' + Number(data.rate || 0).toFixed(2) + ' / ' + (data.unit_label || 'unit');
        }
    }

    updateEditAmountPreview();
    if (typeof bootstrap !== 'undefined') {
        bootstrap.Modal.getOrCreateInstance(document.getElementById('editChargeModal')).show();
    }
}

function updateEditAmountPreview() {
    const q = Math.max(0, parseFloat(document.getElementById('edit_qty')?.value || '0') || 0);
    const r = Math.max(0, parseFloat(document.getElementById('edit_rate')?.value || '0') || 0);
    const out = document.getElementById('edit_amount_preview');
    if (out) out.textContent = '₹' + (q * r).toFixed(2);
}

function syncBillMetaToForm(formEl) {
    if (!formEl) return;
    const fields = [
        ['discount_type', 'discount_type'],
        ['discount_value', 'discount_value'],
        ['discount_reason', 'discount_reason'],
        ['tpa_insurer', 'tpa_insurer'],
        ['policy_no', 'policy_no'],
        ['tpa_preauth_amount', 'tpa_preauth_amount'],
    ];
    fields.forEach(([srcId, postName]) => {
        const src = document.getElementById(srcId);
        if (!src) return;
        let dst = formEl.querySelector('input[name="' + postName + '"]');
        if (!dst) {
            dst = document.createElement('input');
            dst.type = 'hidden';
            dst.name = postName;
            formEl.appendChild(dst);
        }
        dst.value = src.value;
    });
}

function submitSaveBill() {
    const f = document.getElementById('saveBillForm');
    if (!f) return;
    syncBillMetaToForm(f);
    f.submit();
}

document.addEventListener('DOMContentLoaded', () => {
    ['addChargeForm', 'autoGenerateBillForm', 'editChargeForm', 'ipdPaymentForm', 'dischargeForm', 'saveBillForm'].forEach(formId => {
        const f = document.getElementById(formId);
        if (f) {
            f.addEventListener('submit', () => syncBillMetaToForm(f));
        }
    });
    updateRowRemoveButtons();
    if (IPD_FOCUS_ADVANCE) {
        openPaymentModal();
    }
});

function recalcPaySplitTotal() {
    let total = 0;
    document.querySelectorAll('.pay-split-amt').forEach(el => {
        total += parseFloat(el.value || '0') || 0;
    });
    const out = document.getElementById('paySplitTotalDisplay');
    if (out) out.textContent = '₹' + total.toFixed(2);
}

function fillSuggestedPayAmount(amt, txType) {
    const sel = document.getElementById('pay_tx_type');
    if (sel && txType) sel.value = txType;
    document.querySelectorAll('.pay-split-amt').forEach((el, idx) => {
        el.value = idx === 0 ? Number(amt).toFixed(2) : '';
    });
    recalcPaySplitTotal();
}

function getLiveFinancialNumbers() {
    const gross = <?= json_encode(round($total_charges, 2)) ?>;
    const netPaid = <?= json_encode(round($net_paid, 2)) ?>;
    const discTypeEl = document.getElementById('discount_type');
    const discValEl  = document.getElementById('discount_value');
    const tpaPreEl   = document.getElementById('tpa_preauth_amount');

    let discAmt = <?= json_encode(round($discount_amount, 2)) ?>;
    if (discTypeEl && discValEl) {
        const dt = discTypeEl.value === 'percent' ? 'percent' : 'fixed';
        let dv = Math.max(0, parseFloat(discValEl.value || '0') || 0);
        if (dt === 'percent') {
            dv = Math.min(100, dv);
            discAmt = Number((gross * dv / 100).toFixed(2));
        } else {
            discAmt = Number(Math.min(gross, dv).toFixed(2));
        }
    }
    const tpaPre = tpaPreEl ? Math.max(0, parseFloat(tpaPreEl.value || '0') || 0) : <?= json_encode(round($tpa_preauth, 2)) ?>;
    const rawBal = Number((Math.max(0, gross - discAmt) - netPaid - tpaPre).toFixed(2));
    return {
        gross,
        discAmt,
        tpaPre,
        netPaid,
        balanceDue: Math.max(0, rawBal),
        refundable: rawBal < 0 ? Math.abs(rawBal) : 0
    };
}

function syncBillMetaToDischargeForm() {
    const pairs = [
        ['discount_type', 'dc_discount_type'],
        ['discount_value', 'dc_discount_value'],
        ['discount_reason', 'dc_discount_reason'],
        ['tpa_insurer', 'dc_tpa_insurer'],
        ['policy_no', 'dc_policy_no'],
        ['tpa_preauth_amount', 'dc_tpa_preauth_amount'],
    ];
    pairs.forEach(([srcId, dstId]) => {
        const src = document.getElementById(srcId);
        const dst = document.getElementById(dstId);
        if (src && dst) dst.value = src.value;
    });
}

function recalcLiveBillPreview() {
    const nums = getLiveFinancialNumbers();
    const fmt = n => '₹' + Number(n || 0).toLocaleString('en-IN', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
    const dEl = document.getElementById('sumBoxDiscount');
    const tEl = document.getElementById('sumBoxTpa');
    const bCard = document.getElementById('sumBoxBalanceCard');
    const bLbl  = document.getElementById('sumBoxBalanceLabel');
    const bVal  = document.getElementById('sumBoxBalanceVal');
    if (dEl) dEl.textContent = fmt(nums.discAmt);
    if (tEl) tEl.textContent = fmt(nums.tpaPre);
    if (bVal && bLbl && bCard) {
        if (nums.refundable > 0) {
            bLbl.textContent = 'REFUNDABLE TO PATIENT';
            bLbl.className = 'text-success small fw-bold mb-1';
            bVal.textContent = fmt(nums.refundable);
            bVal.className = 'bill-val text-success';
            bCard.className = 'bill-summary-box text-center border-success bg-success-subtle';
        } else {
            bLbl.textContent = 'BALANCE PAYABLE';
            bLbl.className = 'text-primary small fw-bold mb-1';
            bVal.textContent = fmt(nums.balanceDue);
            bVal.className = 'bill-val ' + (nums.balanceDue > 0 ? 'text-danger' : 'text-success');
            bCard.className = 'bill-summary-box text-center border-primary bg-primary-subtle';
        }
    }
    syncBillMetaToDischargeForm();
}

function onPayTxTypeChange() {
    const txType = document.getElementById('pay_tx_type')?.value || '';
    const nums = getLiveFinancialNumbers();
    if (txType === 'FINAL_SETTLEMENT' && nums.balanceDue > 0) {
        fillSuggestedPayAmount(nums.balanceDue, 'FINAL_SETTLEMENT');
    } else if (txType === 'REFUND' && nums.refundable > 0) {
        fillSuggestedPayAmount(nums.refundable, 'REFUND');
    }
}

window.confirmDischarge = function() {
    syncBillMetaToDischargeForm();
    const nums = getLiveFinancialNumbers();
    const balanceDue = nums.balanceDue;
    const refundable = nums.refundable;

    if (balanceDue > 0) {
        Swal.fire({
            title: 'Pending Balance Payable: ₹' + balanceDue.toFixed(2),
            text: 'Record a Final Settlement payment first, or enter an approval note to discharge with due balance.',
            icon: 'warning',
            input: 'text',
            inputPlaceholder: 'Credit / Due approval note (required if discharging with due)',
            showCancelButton: true,
            showDenyButton: true,
            confirmButtonColor: '#dc3545',
            denyButtonColor: '#198754',
            confirmButtonText: 'Discharge With Due',
            denyButtonText: 'Go To Payment',
            cancelButtonText: 'Cancel',
            preConfirm: (note) => {
                if (!note || !note.trim()) {
                    Swal.showValidationMessage('Please enter a credit/due approval reason or click Go To Payment.');
                    return false;
                }
                return note.trim();
            }
        }).then((result) => {
            if (result.isConfirmed) {
                document.getElementById('discharge_due_note').value = result.value || '';
                document.getElementById('dischargeForm').submit();
            } else if (result.isDenied) {
                openPaymentModal();
                fillSuggestedPayAmount(balanceDue, 'FINAL_SETTLEMENT');
            }
        });
        return;
    }

    if (refundable > 0) {
        Swal.fire({
            title: 'Refundable Balance: ₹' + refundable.toFixed(2),
            text: 'Patient has overpaid advance. Issue a Refund receipt first or confirm finalization.',
            icon: 'info',
            showCancelButton: true,
            showDenyButton: true,
            confirmButtonColor: '#dc3545',
            denyButtonColor: '#0d6efd',
            confirmButtonText: 'Finalize Anyway',
            denyButtonText: 'Issue Refund First',
            cancelButtonText: 'Cancel'
        }).then((result) => {
            if (result.isConfirmed) {
                document.getElementById('dischargeForm').submit();
            } else if (result.isDenied) {
                openPaymentModal();
                fillSuggestedPayAmount(refundable, 'REFUND');
            }
        });
        return;
    }

    Swal.fire({
        title: 'Finalize Bill & Discharge?',
        text: "All dues are settled. This will finalize the bill, lock charges, and free up the bed.",
        icon: 'question',
        showCancelButton: true,
        confirmButtonColor: '#dc3545',
        cancelButtonColor: '#6c757d',
        confirmButtonText: 'Yes, Finalize Bill!'
    }).then((result) => {
        if (result.isConfirmed) {
            document.getElementById('dischargeForm').submit();
        }
    });
};

const PDF_BILL_TITLE = <?= json_encode($selected ? $pdfBillTitle : '') ?>;
if (PDF_BILL_TITLE) {
    document.title = PDF_BILL_TITLE;
}

function updateBillPrintTimestamp() {
    const now = new Date();
    const months = ['Jan','Feb','Mar','Apr','May','Jun','Jul','Aug','Sep','Oct','Nov','Dec'];
    let h = now.getHours();
    const ampm = h >= 12 ? 'PM' : 'AM';
    h = h % 12 || 12;
    const formatted = String(now.getDate()).padStart(2, '0') + ' ' + months[now.getMonth()] + ' ' + now.getFullYear()
        + ' ' + String(h).padStart(2, '0') + ':' + String(now.getMinutes()).padStart(2, '0') + ' ' + ampm;
    document.querySelectorAll('.print-datetime-now').forEach(el => { el.textContent = formatted; });
    if (PDF_BILL_TITLE) document.title = PDF_BILL_TITLE;
}

function triggerPrintBill(mode = 'auto') {
    const hEl = document.querySelector('.print-bill-heading');
    if (hEl) {
        if (mode === 'provisional') {
            hEl.textContent = 'PROVISIONAL BILL';
        } else if (mode === 'final') {
            hEl.textContent = 'FINAL IPD BILL & RECEIPT';
        }
    }
    updateBillPrintTimestamp();
    window.print();
}

window.addEventListener('beforeprint', updateBillPrintTimestamp);

document.getElementById('patientSearch')?.addEventListener('keyup', function() {
    let filter = this.value.toUpperCase();
    let items = document.querySelectorAll('.patient-list-item');
    items.forEach(item => {
        let text = item.innerText.toUpperCase();
        item.style.display = text.indexOf(filter) > -1 ? '' : 'none';
    });
});
</script>

<?php require_once __DIR__ . '/layout_footer.php'; ?>
