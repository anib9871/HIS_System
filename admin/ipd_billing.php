<?php
// admin/ipd_billing.php
$page_title = "IPD Billing & Discharge";
require_once __DIR__ . '/../config/tenant_db.php';
require_once __DIR__ . '/../config/alerts.php';
require_once __DIR__ . '/../config/audit_helper.php';
require_once __DIR__ . '/../config/billing_template_helper.php';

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

/* Bill-level discount & billing template/TPA schema (safe, repeatable migration). */
try {
    $tenant_pdo->exec("CREATE TABLE IF NOT EXISTS ipd_billing_discounts (
        id INT AUTO_INCREMENT PRIMARY KEY,
        org_id INT NOT NULL,
        center_id INT NOT NULL,
        ipd_id INT NOT NULL,
        discount_type VARCHAR(20) NOT NULL DEFAULT 'fixed',
        discount_value DECIMAL(10,2) NOT NULL DEFAULT 0.00,
        discount_amount DECIMAL(10,2) NOT NULL DEFAULT 0.00,
        reason VARCHAR(255) NULL,
        created_by INT NULL,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        UNIQUE KEY uq_ipd_bill_discount (org_id, center_id, ipd_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    his_ensure_billing_template_schema($tenant_pdo);
} catch (Throwable $e) {
    $err = 'Billing schema setup failed: ' . $e->getMessage();
}

/* ==========================================================
   SAVE ACTIONS (CHARGE, TEMPLATE, TPA, DISCOUNT, DISCHARGE)
   ========================================================== */
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['billing_action'] ?? '';
    $ipd_id = (int)($_POST['ipd_id'] ?? 0);

    // ACTION: ADD NEW SERVICE / PARTICULARS CHARGE
    if ($action === 'add_charge' && $ipd_id > 0) {
        $service_date = !empty($_POST['service_date']) ? $_POST['service_date'] . ' ' . date('H:i:s') : date('Y-m-d H:i:s');
        $service_id   = !empty($_POST['service_id']) ? (int)$_POST['service_id'] : null;
        $particulars  = trim((string)($_POST['particulars'] ?? ''));
        $unit_label   = trim((string)($_POST['unit_label'] ?? '')) ?: 'unit';
        $qty          = max(1, (int)($_POST['quantity'] ?? 1));
        $rate         = max(0, (float)($_POST['rate'] ?? 0));
        $amount       = round($qty * $rate, 2);

        if ($particulars === '' && $service_id) {
            try {
                $sNameStmt = $tenant_pdo->prepare("SELECT service_name FROM master_doctor_services WHERE id = ? LIMIT 1");
                $sNameStmt->execute([$service_id]);
                $particulars = trim((string)($sNameStmt->fetchColumn() ?: ''));
            } catch (Throwable $ignored) {}
        }

        if (($service_id || $particulars !== '') && $amount >= 0) {
            try {
                $tenant_pdo->beginTransaction();
                $chargePatientStmt = $tenant_pdo->prepare("SELECT patient_id FROM ipd_admissions WHERE ipd_id=? AND org_id=? AND center_id=? LIMIT 1");
                $chargePatientStmt->execute([$ipd_id, $org_id, $center_id]);
                $chargePatientId = (int)$chargePatientStmt->fetchColumn();
                if ($chargePatientId <= 0) {
                    throw new RuntimeException('IPD admission not found for billing.');
                }

                $tenant_pdo->prepare("
                    INSERT INTO ipd_billing_services (org_id, center_id, ipd_id, service_id, particulars, service_date, quantity, unit_label, rate, amount, created_by)
                    VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
                ")->execute([$org_id, $center_id, $ipd_id, $service_id, $particulars !== '' ? $particulars : null, $service_date, $qty, $unit_label, $rate, $amount, $user_id]);

                $chargeId = (int)$tenant_pdo->lastInsertId();
                audit_log_event($tenant_pdo, [
                    'org_id' => $org_id, 'center_id' => $center_id, 'user_id' => $user_id,
                    'action_type' => 'INSERT', 'module_name' => 'IPD BILLING', 'table_name' => 'ipd_billing_services',
                    'record_id' => $chargeId, 'patient_id' => $chargePatientId, 'transaction_id' => $ipd_id,
                    'reason' => 'IPD service charge added',
                    'changes' => [
                        ['field_name' => 'particulars', 'old_value' => null, 'new_value' => $particulars],
                        ['field_name' => 'quantity', 'old_value' => null, 'new_value' => $qty . ' ' . $unit_label],
                        ['field_name' => 'rate', 'old_value' => null, 'new_value' => $rate],
                        ['field_name' => 'amount', 'old_value' => null, 'new_value' => $amount],
                    ]
                ]);
                $tenant_pdo->commit();
                $_SESSION['swal_success'] = "Charge added to patient's bill.";
                header("Location: ipd_billing.php?ipd_id=" . $ipd_id);
                exit;
            } catch (Exception $e) {
                if ($tenant_pdo->inTransaction()) $tenant_pdo->rollBack();
                $err = $e->getMessage();
            }
        } else {
            $err = "Please enter particulars or select a service, and provide a valid rate.";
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
            $rowStmt = $tenant_pdo->prepare("SELECT * FROM ipd_billing_services WHERE id = ? AND ipd_id = ? AND org_id = ? AND center_id = ? LIMIT 1");
            $rowStmt->execute([$charge_id, $ipd_id, $org_id, $center_id]);
            $oldRow = $rowStmt->fetch(PDO::FETCH_ASSOC);
            if (!$oldRow) {
                throw new RuntimeException('Billing item not found.');
            }
            $tenant_pdo->prepare("DELETE FROM ipd_billing_services WHERE id = ? AND ipd_id = ? AND org_id = ? AND center_id = ?")
                ->execute([$charge_id, $ipd_id, $org_id, $center_id]);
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

    // ACTION: SAVE TPA / INSURER & PRE-AUTH METADATA
    if ($action === 'save_tpa_meta' && $ipd_id > 0) {
        try {
            $tpa_insurer = trim((string)($_POST['tpa_insurer'] ?? ''));
            $policy_no   = trim((string)($_POST['policy_no'] ?? ''));
            $tpa_preauth = max(0, round((float)($_POST['tpa_preauth_amount'] ?? 0), 2));
            $bill_notes  = trim((string)($_POST['bill_notes'] ?? ''));

            $admStmt = $tenant_pdo->prepare("SELECT patient_id FROM ipd_admissions WHERE ipd_id = ? AND org_id = ? AND center_id = ? LIMIT 1");
            $admStmt->execute([$ipd_id, $org_id, $center_id]);
            if (!$admStmt->fetchColumn()) {
                throw new RuntimeException('Invalid IPD admission.');
            }

            $tenant_pdo->prepare("
                INSERT INTO ipd_billing_meta (org_id, center_id, ipd_id, tpa_insurer, policy_no, tpa_preauth_amount, bill_notes, updated_by)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?)
                ON DUPLICATE KEY UPDATE
                    tpa_insurer = VALUES(tpa_insurer),
                    policy_no = VALUES(policy_no),
                    tpa_preauth_amount = VALUES(tpa_preauth_amount),
                    bill_notes = VALUES(bill_notes),
                    updated_by = VALUES(updated_by)
            ")->execute([$org_id, $center_id, $ipd_id, $tpa_insurer ?: null, $policy_no ?: null, $tpa_preauth, $bill_notes ?: null, $user_id]);

            $_SESSION['swal_success'] = 'TPA / Insurer & billing details updated.';
            header('Location: ipd_billing.php?ipd_id=' . $ipd_id);
            exit;
        } catch (Throwable $e) {
            $err = $e->getMessage();
        }
    }

    // ACTION: APPLY BILLING TEMPLATE (LAYOUT ONLY, APPEND ITEMS, OR REPLACE ITEMS)
    if ($action === 'apply_bill_template' && $ipd_id > 0) {
        $template_id = !empty($_POST['template_id']) ? (int)$_POST['template_id'] : null;
        $apply_mode  = (string)($_POST['apply_mode'] ?? 'append'); // layout | append | replace

        try {
            $tenant_pdo->beginTransaction();
            $admStmt = $tenant_pdo->prepare("SELECT patient_id, admission_date, discharge_date, status FROM ipd_admissions WHERE ipd_id = ? AND org_id = ? AND center_id = ? LIMIT 1 FOR UPDATE");
            $admStmt->execute([$ipd_id, $org_id, $center_id]);
            $adm = $admStmt->fetch(PDO::FETCH_ASSOC);
            if (!$adm) {
                throw new RuntimeException('IPD admission not found.');
            }

            $tenant_pdo->prepare("
                INSERT INTO ipd_billing_meta (org_id, center_id, ipd_id, template_id, updated_by)
                VALUES (?, ?, ?, ?, ?)
                ON DUPLICATE KEY UPDATE template_id = VALUES(template_id), updated_by = VALUES(updated_by)
            ")->execute([$org_id, $center_id, $ipd_id, $template_id, $user_id]);

            if ($template_id && $apply_mode !== 'layout') {
                if ((int)$adm['status'] !== 1) {
                    throw new RuntimeException('Line items can only be modified while patient is admitted. Layout updated.');
                }

                $tplStmt = $tenant_pdo->prepare("SELECT * FROM billing_template_master WHERE template_id = ? AND org_id = ? AND (center_id = ? OR center_id = 0 OR center_id IS NULL) AND status = 1 LIMIT 1");
                $tplStmt->execute([$template_id, $org_id, $center_id]);
                $tplRow = $tplStmt->fetch(PDO::FETCH_ASSOC);
                if (!$tplRow) {
                    throw new RuntimeException('Selected billing template not found.');
                }
                $tpl = his_decode_billing_template($tplRow);

                if ($apply_mode === 'replace') {
                    $tenant_pdo->prepare("DELETE FROM ipd_billing_services WHERE ipd_id = ? AND org_id = ? AND center_id = ?")
                        ->execute([$ipd_id, $org_id, $center_id]);
                }

                $endTs = !empty($adm['discharge_date']) ? strtotime((string)$adm['discharge_date']) : time();
                $startTs = strtotime((string)$adm['admission_date']) ?: time();
                $stayDays = max(1, (int)ceil(max(1, $endTs - $startTs) / 86400));

                $insStmt = $tenant_pdo->prepare("
                    INSERT INTO ipd_billing_services (org_id, center_id, ipd_id, service_id, particulars, service_date, quantity, unit_label, rate, amount, created_by)
                    VALUES (?, ?, ?, ?, ?, NOW(), ?, ?, ?, ?, ?)
                ");
                foreach ($tpl['default_items'] as $it) {
                    $part = trim((string)($it['particulars'] ?? ''));
                    if ($part === '') continue;
                    $qty = !empty($it['use_stay_days']) ? $stayDays : max(1, (int)($it['default_qty'] ?? 1));
                    $unit = trim((string)($it['unit_label'] ?? '')) ?: 'unit';
                    $rate = max(0, round((float)($it['default_rate'] ?? 0), 2));
                    $amt = round($qty * $rate, 2);
                    $svcId = !empty($it['service_id']) ? (int)$it['service_id'] : null;
                    $insStmt->execute([$org_id, $center_id, $ipd_id, $svcId, $part, $qty, $unit, $rate, $amt, $user_id]);
                }
            }

            $tenant_pdo->commit();
            $_SESSION['swal_success'] = ($apply_mode === 'layout' || !$template_id)
                ? 'Bill template layout updated.'
                : 'Billing template applied cleanly.';
            header('Location: ipd_billing.php?ipd_id=' . $ipd_id);
            exit;
        } catch (Throwable $e) {
            if ($tenant_pdo->inTransaction()) $tenant_pdo->rollBack();
            $err = $e->getMessage();
        }
    }

    // ACTION: SAVE BILL-LEVEL DISCOUNT
    if ($action === 'save_discount' && $ipd_id > 0) {
        try {
            $type = ($_POST['discount_type'] ?? 'fixed') === 'percent' ? 'percent' : 'fixed';
            $value = max(0, (float)($_POST['discount_value'] ?? 0));
            $reason = trim($_POST['discount_reason'] ?? '');

            $patientCheck = $tenant_pdo->prepare("SELECT ipd_id, status FROM ipd_admissions WHERE ipd_id = ? AND org_id = ? AND center_id = ? LIMIT 1");
            $patientCheck->execute([$ipd_id, $org_id, $center_id]);
            $admission = $patientCheck->fetch(PDO::FETCH_ASSOC);
            if (!$admission) {
                throw new Exception('Invalid IPD patient.');
            }
            if ((int)$admission['status'] !== 1) {
                throw new Exception('Discount can only be changed for an admitted patient.');
            }

            $sumStmt = $tenant_pdo->prepare("SELECT COALESCE(SUM(amount), 0) FROM ipd_billing_services WHERE ipd_id = ? AND org_id = ? AND center_id = ?");
            $sumStmt->execute([$ipd_id, $org_id, $center_id]);
            $gross = (float)$sumStmt->fetchColumn();
            $discountAmount = $type === 'percent' ? ($gross * min($value, 100) / 100) : min($value, $gross);
            if ($type === 'percent' && $value > 100) {
                throw new Exception('Percentage discount cannot exceed 100%.');
            }
            $value = min($value, $type === 'percent' ? 100 : $gross);

            $tenant_pdo->beginTransaction();
            $discountPatientStmt=$tenant_pdo->prepare("SELECT patient_id FROM ipd_admissions WHERE ipd_id=? AND org_id=? AND center_id=? LIMIT 1");
            $discountPatientStmt->execute([$ipd_id,$org_id,$center_id]);
            $discountPatientId=(int)$discountPatientStmt->fetchColumn();
            if($discountPatientId<=0) throw new RuntimeException('IPD admission not found for discount.');
            $oldDiscountStmt=$tenant_pdo->prepare("SELECT discount_type,discount_value,discount_amount,reason FROM ipd_billing_discounts WHERE org_id=? AND center_id=? AND ipd_id=? LIMIT 1 FOR UPDATE");
            $oldDiscountStmt->execute([$org_id,$center_id,$ipd_id]);
            $oldDiscount=$oldDiscountStmt->fetch(PDO::FETCH_ASSOC) ?: null;
            $save = $tenant_pdo->prepare("INSERT INTO ipd_billing_discounts (org_id, center_id, ipd_id, discount_type, discount_value, discount_amount, reason, created_by) VALUES (?, ?, ?, ?, ?, ?, ?, ?) ON DUPLICATE KEY UPDATE discount_type = VALUES(discount_type), discount_value = VALUES(discount_value), discount_amount = VALUES(discount_amount), reason = VALUES(reason), created_by = VALUES(created_by), updated_at = CURRENT_TIMESTAMP");
            $save->execute([$org_id, $center_id, $ipd_id, $type, $value, $discountAmount, $reason, $user_id]);
            $discountChanges=[]; $newDiscount=['discount_type'=>$type,'discount_value'=>$value,'discount_amount'=>$discountAmount,'reason'=>$reason];
            foreach($newDiscount as $f=>$v){$ov=$oldDiscount[$f]??null;if($ov!=$v)$discountChanges[]=['field_name'=>$f,'old_value'=>$ov,'new_value'=>$v];}
            audit_log_event($tenant_pdo, ['org_id'=>$org_id,'center_id'=>$center_id,'user_id'=>$user_id,'action_type'=>$oldDiscount?'UPDATE':'INSERT','module_name'=>'IPD BILLING','table_name'=>'ipd_billing_discounts','record_id'=>$ipd_id,'patient_id'=>$discountPatientId,'transaction_id'=>$ipd_id,'reason'=>$reason!==''?$reason:'IPD bill discount saved','changes'=>$discountChanges]);
            $tenant_pdo->commit();
            $_SESSION['swal_success'] = 'Bill discount saved successfully.';
            header('Location: ipd_billing.php?ipd_id=' . $ipd_id);
            exit;
        } catch (Throwable $e) { if($tenant_pdo->inTransaction())$tenant_pdo->rollBack(); $err = $e->getMessage(); }
    }

    // ACTION: DISCHARGE PATIENT
    if ($action === 'discharge_patient' && $ipd_id > 0) {
        $discharge_date = date('Y-m-d H:i:s');
        try {
            $tenant_pdo->beginTransaction();
            $oldStatusStmt=$tenant_pdo->prepare("SELECT status,discharge_date,patient_id,ipd_no FROM ipd_admissions WHERE ipd_id=? AND org_id=? AND center_id=? FOR UPDATE");
            $oldStatusStmt->execute([$ipd_id,$org_id,$center_id]); $oldStatus=$oldStatusStmt->fetch(PDO::FETCH_ASSOC);
            if(!$oldStatus) throw new RuntimeException('IPD admission not found for discharge.');
            $tenant_pdo->prepare("UPDATE ipd_admissions SET status = 0, discharge_date = ? WHERE ipd_id = ? AND org_id = ? AND center_id = ?")
                       ->execute([$discharge_date, $ipd_id, $org_id, $center_id]);
            audit_log_event($tenant_pdo, ['org_id'=>$org_id,'center_id'=>$center_id,'user_id'=>$user_id,'action_type'=>'UPDATE','module_name'=>'IPD BILLING','table_name'=>'ipd_admissions','record_id'=>$ipd_id,'patient_id'=>$oldStatus['patient_id'],'transaction_id'=>$oldStatus['ipd_no'],'reason'=>'Patient discharged','changes'=>[['field_name'=>'status','old_value'=>$oldStatus['status'],'new_value'=>0],['field_name'=>'discharge_date','old_value'=>$oldStatus['discharge_date'],'new_value'=>$discharge_date]]]);
            $tenant_pdo->commit();
            
            $_SESSION['swal_success'] = "Patient Discharged Successfully! Bed is now available.";
            header("Location: ipd_billing.php?ipd_id=" . $ipd_id);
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
        SELECT a.*, p.uhid, p.fullname, p.gender, p.age, bd.bed_no, r.room_no, r.category_id AS room_category_id,
               rc.category_name AS room_category_name, d.full_name AS doctor_name, dept.dept_name
        FROM ipd_admissions a
        JOIN patient_master p ON p.patient_id = a.patient_id
        JOIN master_beds bd ON a.bed_id = bd.id
        JOIN master_rooms r ON bd.room_id = r.id
        LEFT JOIN master_room_categories rc ON rc.id = r.category_id
        LEFT JOIN master_doctors d ON d.id = a.doctor_id
        LEFT JOIN master_departments dept ON dept.id = a.department_id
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

$billing_templates = [];

/* ==========================================================
   SELECTED PATIENT DETAILS & BILLING DATA
   ========================================================== */
$selected = null;
$bill_items = [];
$total_charges = 0;
$advance_paid = 0;
$balance_due = 0;
$discount_data = null;
$discount_amount = 0;
$net_charges = 0;
$bill_meta = null;
$active_template = null;
$active_template_id = 0;
$tpa_preauth = 0;
$stay_days = 1;

if ($selected_ipd_id > 0) {
    foreach ($patients_list as $pt) {
        if ((int)$pt['ipd_id'] === $selected_ipd_id) { $selected = $pt; break; }
    }

    if ($selected) {
        $advance_paid = (float)$selected['advance_paid'];
        $endTs = !empty($selected['discharge_date']) ? strtotime((string)$selected['discharge_date']) : time();
        $startTs = strtotime((string)$selected['admission_date']) ?: time();
        $stay_days = max(1, (int)ceil(max(1, $endTs - $startTs) / 86400));

        $bStmt = $tenant_pdo->prepare("
            SELECT bs.*, mds.service_name 
            FROM ipd_billing_services bs
            LEFT JOIN master_doctor_services mds ON bs.service_id = mds.id
            WHERE bs.ipd_id = ? AND bs.org_id = ? 
            ORDER BY bs.id ASC
        ");
        $bStmt->execute([$selected_ipd_id, $org_id]);
        $bill_items = $bStmt->fetchAll(PDO::FETCH_ASSOC);

        foreach ($bill_items as $item) {
            $total_charges += (float)$item['amount'];
        }

        $dStmt = $tenant_pdo->prepare("SELECT * FROM ipd_billing_discounts WHERE ipd_id = ? AND org_id = ? AND center_id = ? LIMIT 1");
        $dStmt->execute([$selected_ipd_id, $org_id, $center_id]);
        $discount_data = $dStmt->fetch(PDO::FETCH_ASSOC) ?: null;
        $discount_amount = $discount_data ? min($total_charges, (float)$discount_data['discount_amount']) : 0;
        $net_charges = max(0, $total_charges - $discount_amount);

        try {
            $mStmt = $tenant_pdo->prepare("SELECT * FROM ipd_billing_meta WHERE ipd_id = ? AND org_id = ? AND center_id = ? LIMIT 1");
            $mStmt->execute([$selected_ipd_id, $org_id, $center_id]);
            $bill_meta = $mStmt->fetch(PDO::FETCH_ASSOC) ?: null;
        } catch (Throwable $e) {}

        $tpa_preauth = $bill_meta ? max(0, (float)$bill_meta['tpa_preauth_amount']) : 0;
        $balance_due = $net_charges - $advance_paid - $tpa_preauth;

        $ptDeptId = (int)($selected['department_id'] ?? 0);
        $ptRoomCatId = (int)($selected['room_category_id'] ?? 0);

        // Department-strict & ward-matching template filtering: never show another department's template
        try {
            if ($ptDeptId > 0) {
                $btStmt = $tenant_pdo->prepare("
                    SELECT btm.*, rc.category_name, d.dept_name
                    FROM billing_template_master btm
                    LEFT JOIN master_room_categories rc ON rc.id = btm.room_category_id
                    LEFT JOIN master_departments d ON d.id = btm.department_id
                    WHERE btm.org_id = ?
                      AND (btm.center_id = ? OR btm.center_id = 0 OR btm.center_id IS NULL)
                      AND btm.status = 1
                      AND btm.department_id = ?
                      AND (btm.room_category_id IS NULL OR btm.room_category_id = 0 OR ? <= 0 OR btm.room_category_id = ?)
                    ORDER BY btm.template_name ASC
                ");
                $btStmt->execute([$org_id, $center_id, $ptDeptId, $ptRoomCatId, $ptRoomCatId]);
                $billing_templates = $btStmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
            }
            if (empty($billing_templates)) {
                $btStmt = $tenant_pdo->prepare("
                    SELECT btm.*, rc.category_name, d.dept_name
                    FROM billing_template_master btm
                    LEFT JOIN master_room_categories rc ON rc.id = btm.room_category_id
                    LEFT JOIN master_departments d ON d.id = btm.department_id
                    WHERE btm.org_id = ?
                      AND (btm.center_id = ? OR btm.center_id = 0 OR btm.center_id IS NULL)
                      AND btm.status = 1
                      AND (btm.department_id IS NULL OR btm.department_id = 0)
                      AND (btm.room_category_id IS NULL OR btm.room_category_id = 0 OR ? <= 0 OR btm.room_category_id = ?)
                    ORDER BY btm.template_name ASC
                ");
                $btStmt->execute([$org_id, $center_id, $ptRoomCatId, $ptRoomCatId]);
                $billing_templates = $btStmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
            }
        } catch (Throwable $e) {}

        if ($bill_meta && !empty($bill_meta['template_id'])) {
            $active_template_id = (int)$bill_meta['template_id'];
        } else {
            $active_template_id = his_match_billing_template_id(
                $tenant_pdo,
                $org_id,
                $center_id,
                (int)($selected['room_category_id'] ?? 0),
                (int)($selected['department_id'] ?? 0)
            );
        }

        if ($active_template_id > 0) {
            $tStmt = $tenant_pdo->prepare("SELECT * FROM billing_template_master WHERE template_id = ? AND org_id = ? LIMIT 1");
            $tStmt->execute([$active_template_id, $org_id]);
            $tRow = $tStmt->fetch(PDO::FETCH_ASSOC);
            if ($tRow) {
                $active_template = his_decode_billing_template($tRow);
            }
        }
    }
}

$billOpts = $active_template['options'] ?? his_billing_default_options();
$billTitle = $active_template['bill_title'] ?? 'FINAL IPD BILL & RECEIPT';
$billSub   = $active_template['header_subtitle'] ?? '';
$billSigs  = $active_template['signature_labels'] ?? ['PATIENT / RELATIVE SIGNATURE', 'AUTHORIZED SIGNATORY'];
$billFooter = $active_template['footer_note'] ?? '';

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
                <a href="billing_template_master.php" class="btn btn-sm btn-outline-primary py-0 px-2" style="font-size:10px;" title="Configure Bill Templates">
                    <i class="bi bi-sliders"></i> TEMPLATES
                </a>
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
                    <p class="small mb-3">Choose a patient to manage charges, apply a billing template, or print their bill.</p>
                    <a href="billing_template_master.php" class="btn btn-sm btn-outline-primary fw-bold">
                        <i class="bi bi-receipt-cutoff me-1"></i> CONFIGURE BILLING TEMPLATES
                    </a>
                </div>
            </div>
        <?php else: ?>
            <?php $is_admitted = ((int)$selected['status'] === 1); ?>
            <div class="card border-0 shadow-sm h-100">
                <!-- TOP TEMPLATE TOOLBAR -->
                <div class="card-header bg-white py-2 px-3 border-bottom d-flex flex-wrap justify-content-between align-items-center gap-2 print-hide">
                    <div class="d-flex flex-wrap align-items-center gap-2">
                        <span class="fw-bold text-dark small"><i class="bi bi-sliders text-primary me-1"></i> BILL TEMPLATE:</span>
                        <select id="bill_template_select" class="form-select form-select-sm fw-semibold" style="width:240px; font-size:11px;">
                            <option value="">-- STANDARD BILL FORMAT --</option>
                            <?php foreach ($billing_templates as $bt): ?>
                                <?php $scope = !empty($bt['category_name']) ? $bt['category_name'] : (!empty($bt['dept_name']) ? $bt['dept_name'] : 'General'); ?>
                                <option value="<?= (int)$bt['template_id'] ?>" <?= ($active_template_id === (int)$bt['template_id']) ? 'selected' : '' ?>>
                                    <?= htmlspecialchars($bt['template_name'] . ' (' . $scope . ')') ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                        <button type="button" class="btn btn-sm btn-outline-primary fw-bold" style="font-size:10px;" onclick="confirmApplyBillTemplate()">
                            APPLY TEMPLATE
                        </button>
                    </div>
                    <div class="d-flex gap-2">
                        <a href="billing_template_master.php" class="btn btn-sm btn-outline-secondary fw-bold" style="font-size:10px;">
                            <i class="bi bi-gear me-1"></i> MANAGE TEMPLATES
                        </a>
                        <button type="button" class="btn btn-sm btn-dark fw-bold" style="font-size:10px;" onclick="triggerPrintBill()">
                            <i class="bi bi-printer me-1"></i> <?= $is_admitted ? 'PRINT BILL' : 'PRINT FINAL BILL' ?>
                        </button>
                    </div>
                </div>

                <form id="applyTemplateForm" method="POST" class="d-none">
                    <input type="hidden" name="billing_action" value="apply_bill_template">
                    <input type="hidden" name="ipd_id" value="<?= $selected_ipd_id ?>">
                    <input type="hidden" name="template_id" id="apply_template_id" value="">
                    <input type="hidden" name="apply_mode" id="apply_template_mode" value="append">
                </form>

                <div class="card-body" style="padding:.85rem;">
                    
                    <!-- HOSPITAL PRINT HEADER -->
                    <div class="print-only invoice-header">
                        <div style="display:flex; justify-content:space-between; align-items:flex-start; gap:12px;">
                            <div>
                                <h2><?= htmlspecialchars($_SESSION['org_name'] ?? 'HOSPITAL INVOICE') ?></h2>
                                <h6><?= htmlspecialchars($billTitle) ?></h6>
                                <?php if ($billSub !== ''): ?>
                                    <div style="font-size:8.5pt; color:#555; margin-top:3px;"><?= htmlspecialchars($billSub) ?></div>
                                <?php endif; ?>
                            </div>
                            <div style="text-align:right; font-size:8pt; color:#475569; font-weight:700; white-space:nowrap;">
                                <div>PRINTED ON:</div>
                                <div class="print-datetime-now" style="color:#111;"><?= date('d-M-Y h:i A') ?></div>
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
                                <button type="button" class="btn btn-sm btn-danger fw-bold mt-2 print-hide" onclick="confirmDischarge()" style="font-size:10px; padding:6px 12px;">
                                    <i class="bi bi-box-arrow-right me-1"></i> INITIATE DISCHARGE
                                </button>
                                <form id="dischargeForm" method="POST" class="d-none">
                                    <input type="hidden" name="billing_action" value="discharge_patient">
                                    <input type="hidden" name="ipd_id" value="<?= $selected_ipd_id ?>">
                                </form>
                            <?php endif; ?>
                        </div>
                    </div>

                    <!-- FINANCIAL SUMMARY BOXES (HIDDEN IN PRINT) -->
                    <div class="row g-2 mb-3 bill-summary-container">
                        <div class="col-md col-6"><div class="bill-summary-box text-center"><div class="text-muted small fw-bold mb-1">SUBTOTAL</div><div class="bill-val text-dark">₹<?= number_format($total_charges, 2) ?></div></div></div>
                        <div class="col-md col-6"><div class="bill-summary-box text-center"><div class="text-muted small fw-bold mb-1">DISCOUNT</div><div class="bill-val text-warning">₹<?= number_format($discount_amount, 2) ?></div></div></div>
                        <div class="col-md col-6"><div class="bill-summary-box text-center"><div class="text-muted small fw-bold mb-1">ADVANCE</div><div class="bill-val text-success">₹<?= number_format($advance_paid, 2) ?></div></div></div>
                        <div class="col-md col-6"><div class="bill-summary-box text-center"><div class="text-muted small fw-bold mb-1">TPA APPROVED</div><div class="bill-val text-info">₹<?= number_format($tpa_preauth, 2) ?></div></div></div>
                        <div class="col-md col-12"><div class="bill-summary-box text-center border-primary bg-primary-subtle"><div class="text-primary small fw-bold mb-1">BALANCE PAYABLE</div><div class="bill-val <?= $balance_due > 0 ? 'text-danger' : 'text-success' ?>">₹<?= number_format(max(0, $balance_due), 2) ?></div></div></div>
                    </div>

                    <?php if($is_admitted): ?>
                    <!-- DISCOUNT & TPA DETAILS -->
                    <div class="row g-2 mb-3 add-charge-section print-hide">
                        <div class="col-lg-6">
                            <div class="card border shadow-none h-100">
                                <div class="card-header bg-light py-2 px-3 border-bottom"><h6 class="mb-0 fw-bold text-dark small"><i class="bi bi-percent text-warning me-2"></i>BILL DISCOUNT</h6></div>
                                <div class="card-body p-2">
                                    <form method="POST">
                                        <input type="hidden" name="billing_action" value="save_discount">
                                        <input type="hidden" name="ipd_id" value="<?= $selected_ipd_id ?>">
                                        <div class="row g-2 align-items-end">
                                            <div class="col-4"><label class="form-label small fw-bold mb-1">TYPE</label><select name="discount_type" id="discount_type" class="form-select compact-input"><option value="percent" <?= ($discount_data['discount_type'] ?? '') === 'percent' ? 'selected' : '' ?>>%</option><option value="fixed" <?= ($discount_data['discount_type'] ?? 'fixed') === 'fixed' ? 'selected' : '' ?>>₹</option></select></div>
                                            <div class="col-3"><label class="form-label small fw-bold mb-1">VALUE</label><input type="number" name="discount_value" class="form-control compact-input" min="0" step="0.01" value="<?= htmlspecialchars((string)($discount_data['discount_value'] ?? '0')) ?>" required></div>
                                            <div class="col-5"><label class="form-label small fw-bold mb-1">REASON</label><input type="text" name="discount_reason" class="form-control compact-input" maxlength="255" placeholder="REASON" value="<?= htmlspecialchars($discount_data['reason'] ?? '', ENT_QUOTES) ?>"></div>
                                            <div class="col-12"><button type="submit" class="btn btn-warning compact-input w-100 fw-bold">SAVE DISCOUNT</button></div>
                                        </div>
                                    </form>
                                </div>
                            </div>
                        </div>
                        <div class="col-lg-6">
                            <div class="card border shadow-none h-100">
                                <div class="card-header bg-light py-2 px-3 border-bottom"><h6 class="mb-0 fw-bold text-dark small"><i class="bi bi-shield-check text-info me-2"></i>TPA / INSURER &amp; PRE-AUTH</h6></div>
                                <div class="card-body p-2">
                                    <form method="POST">
                                        <input type="hidden" name="billing_action" value="save_tpa_meta">
                                        <input type="hidden" name="ipd_id" value="<?= $selected_ipd_id ?>">
                                        <div class="row g-2 align-items-end">
                                            <div class="col-5"><label class="form-label small fw-bold mb-1">TPA / INSURER</label><input type="text" name="tpa_insurer" class="form-control compact-input keep-case" placeholder="e.g. Star Health / Self-Pay" value="<?= htmlspecialchars((string)($bill_meta['tpa_insurer'] ?? '')) ?>"></div>
                                            <div class="col-4"><label class="form-label small fw-bold mb-1">POLICY NO.</label><input type="text" name="policy_no" class="form-control compact-input keep-case" placeholder="POL-994812" value="<?= htmlspecialchars((string)($bill_meta['policy_no'] ?? '')) ?>"></div>
                                            <div class="col-3"><label class="form-label small fw-bold mb-1">PRE-AUTH (₹)</label><input type="number" name="tpa_preauth_amount" class="form-control compact-input" min="0" step="0.01" value="<?= htmlspecialchars((string)($bill_meta['tpa_preauth_amount'] ?? '0')) ?>"></div>
                                            <div class="col-12"><button type="submit" class="btn btn-info text-white compact-input w-100 fw-bold">SAVE TPA / PRE-AUTH</button></div>
                                        </div>
                                    </form>
                                </div>
                            </div>
                        </div>
                    </div>

                    <!-- ADD NEW SERVICE / PARTICULARS CHARGE -->
                    <div class="card border shadow-none mb-4 add-charge-section print-hide">
                        <div class="card-header bg-light py-2 px-3 border-bottom">
                            <h6 class="mb-0 fw-bold text-dark small"><i class="bi bi-plus-circle text-primary me-2"></i>ADD SERVICE / PARTICULARS CHARGE</h6>
                        </div>
                        <div class="card-body p-3">
                            <form method="POST">
                                <input type="hidden" name="billing_action" value="add_charge">
                                <input type="hidden" name="ipd_id" value="<?= $selected_ipd_id ?>">
                                <div class="row g-2 align-items-end">
                                    <div class="col-md-2">
                                        <label class="form-label" style="font-size:9px; font-weight:800;">DATE</label>
                                        <input type="date" name="service_date" class="form-control compact-input fw-bold" value="<?= date('Y-m-d') ?>" required>
                                    </div>
                                    <div class="col-md-3">
                                        <label class="form-label" style="font-size:9px; font-weight:800;">MASTER SERVICE (OPTIONAL)</label>
                                        <select name="service_id" id="add_service_id" class="form-select compact-input" onchange="onMasterServicePick(this)">
                                            <option value="">-- CUSTOM / SELECT --</option>
                                            <?php foreach($master_services as $ms): ?>
                                                <option value="<?= $ms['id'] ?>"><?= htmlspecialchars($ms['service_name']) ?></option>
                                            <?php endforeach; ?>
                                        </select>
                                    </div>
                                    <div class="col-md-3">
                                        <label class="form-label" style="font-size:9px; font-weight:800;">PARTICULARS *</label>
                                        <input type="text" name="particulars" id="add_particulars" class="form-control compact-input keep-case" placeholder="e.g. Private ward room rent (AC single room)" required>
                                    </div>
                                    <div class="col-md-1">
                                        <label class="form-label" style="font-size:9px; font-weight:800;">QTY *</label>
                                        <input type="number" name="quantity" id="calc_qty" class="form-control compact-input" value="1" min="1" required>
                                    </div>
                                    <div class="col-md-1">
                                        <label class="form-label" style="font-size:9px; font-weight:800;">UNIT</label>
                                        <input type="text" name="unit_label" class="form-control compact-input keep-case" value="days" placeholder="days">
                                    </div>
                                    <div class="col-md-1">
                                        <label class="form-label" style="font-size:9px; font-weight:800;">RATE (₹) *</label>
                                        <input type="number" name="rate" id="calc_rate" class="form-control compact-input" value="0" min="0" step="0.01" required>
                                    </div>
                                    <div class="col-md-1">
                                        <button type="submit" class="btn btn-primary compact-input w-100 fw-bold">ADD</button>
                                    </div>
                                </div>
                            </form>
                        </div>
                    </div>
                    <?php endif; ?>

                    <!-- ITEMIZED BILL TABLE -->
                    <div class="card border-0 shadow-none">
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
                                        <?php if ($is_admitted): ?><th class="text-center print-hide" style="width:55px;">DEL</th><?php endif; ?>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php if(empty($bill_items)): ?>
                                        <tr><td colspan="<?= $labelCols + ($is_admitted ? 2 : 1) ?>" class="text-center text-muted py-5 fw-bold">NO SERVICES BILLED YET. USE "APPLY TEMPLATE" OR "ADD CHARGE".</td></tr>
                                    <?php else: ?>
                                        <?php foreach($bill_items as $idx => $item): ?>
                                            <?php
                                                $partLabel = trim((string)($item['particulars'] ?? '')) ?: trim((string)($item['service_name'] ?? 'N/A'));
                                                $uLabel = trim((string)($item['unit_label'] ?? '')) ?: 'unit';
                                            ?>
                                            <tr>
                                                <?php if ($showSerial): ?><td class="ps-2 text-secondary align-middle"><?= $idx + 1 ?></td><?php endif; ?>
                                                <?php if ($showDate): ?><td class="fw-semibold text-secondary align-middle"><?= date('d-M-Y', strtotime($item['service_date'])) ?></td><?php endif; ?>
                                                <td class="fw-semibold text-dark align-middle keep-case"><?= htmlspecialchars($partLabel) ?></td>
                                                <td class="text-end align-middle keep-case"><?= (int)$item['quantity'] ?><?= $showUnit ? ' ' . htmlspecialchars($uLabel) : '' ?></td>
                                                <td class="text-end align-middle"><?= number_format((float)$item['rate'], 2) ?></td>
                                                <td class="text-end pe-2 fw-bold text-dark align-middle"><?= number_format((float)$item['amount'], 2) ?></td>
                                                <?php if ($is_admitted): ?>
                                                <td class="text-center align-middle print-hide">
                                                    <form method="POST" class="m-0" onsubmit="return confirm('Remove this charge item?');">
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
                                        <tr class="totals-row">
                                            <td colspan="<?= $labelCols ?>" class="text-end fw-bold text-success">
                                                Less: Advance Deposit<?= !empty($selected['receipt_no']) ? ' (Receipt #' . htmlspecialchars((string)$selected['receipt_no']) . ')' : '' ?>
                                            </td>
                                            <td class="text-end pe-2 fw-bold text-success"><?= $advance_paid > 0 ? '-' : '' ?>₹<?= number_format($advance_paid, 2) ?></td>
                                            <?php if ($is_admitted): ?><td class="print-hide"></td><?php endif; ?>
                                        </tr>
                                        <?php endif; ?>
                                        <?php if (!empty($billOpts['show_tpa_section'])): ?>
                                        <tr class="totals-row">
                                            <td colspan="<?= $labelCols ?>" class="text-end fw-bold text-info">Less: TPA Pre-Auth / Approved Amount</td>
                                            <td class="text-end pe-2 fw-bold text-info"><?= $tpa_preauth > 0 ? '-' : '' ?>₹<?= number_format($tpa_preauth, 2) ?></td>
                                            <?php if ($is_admitted): ?><td class="print-hide"></td><?php endif; ?>
                                        </tr>
                                        <?php endif; ?>
                                        <tr class="totals-row totals-row-final">
                                            <td colspan="<?= $labelCols ?>" class="text-end fw-bold <?= $balance_due > 0 ? 'text-danger' : 'text-success' ?>">Balance Payable</td>
                                            <td class="text-end pe-2 fw-bold <?= $balance_due > 0 ? 'text-danger' : 'text-success' ?>">₹<?= number_format(max(0, $balance_due), 2) ?></td>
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
                    
                </div>
            </div>
        <?php endif; ?>
    </div>
</div>

<script src="https://cdn.jsdelivr.net/npm/sweetalert2@11"></script>
<script>
<?php if (isset($_SESSION['swal_success'])): ?>
    Swal.fire({
        icon: 'success', 
        title: 'Success', 
        text: <?= json_encode($_SESSION['swal_success']) ?>, 
        timer: 2000, 
        showConfirmButton: false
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

function onMasterServicePick(sel) {
    const opt = sel.options[sel.selectedIndex];
    const partInput = document.getElementById('add_particulars');
    if (partInput && opt && sel.value) {
        partInput.value = opt.text.trim();
    }
}

function confirmApplyBillTemplate() {
    const tid = document.getElementById('bill_template_select')?.value || '';
    document.getElementById('apply_template_id').value = tid;
    if (!tid) {
        document.getElementById('apply_template_mode').value = 'layout';
        document.getElementById('applyTemplateForm').submit();
        return;
    }

    const hasItems = <?= count($bill_items) > 0 ? 'true' : 'false' ?>;
    if (!hasItems) {
        document.getElementById('apply_template_mode').value = 'append';
        document.getElementById('applyTemplateForm').submit();
        return;
    }

    Swal.fire({
        title: 'Apply Billing Template?',
        text: 'Choose how to apply this template to the patient bill:',
        icon: 'question',
        showCancelButton: true,
        showDenyButton: true,
        showCloseButton: true,
        confirmButtonText: 'Add Template Items',
        denyButtonText: 'Replace Existing Items',
        cancelButtonText: 'Layout Only'
    }).then(res => {
        if (res.isConfirmed) {
            document.getElementById('apply_template_mode').value = 'append';
            document.getElementById('applyTemplateForm').submit();
        } else if (res.isDenied) {
            document.getElementById('apply_template_mode').value = 'replace';
            document.getElementById('applyTemplateForm').submit();
        } else if (res.dismiss === Swal.DismissReason.cancel) {
            document.getElementById('apply_template_mode').value = 'layout';
            document.getElementById('applyTemplateForm').submit();
        }
    });
}

window.confirmDischarge = function() {
    Swal.fire({
        title: 'Discharge Patient?',
        text: "This will finalize the bill and free up the bed. Are you sure?",
        icon: 'warning',
        showCancelButton: true,
        confirmButtonColor: '#dc3545',
        cancelButtonColor: '#6c757d',
        confirmButtonText: 'Yes, Discharge Now!'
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
    const formatted = String(now.getDate()).padStart(2, '0') + '-' + months[now.getMonth()] + '-' + now.getFullYear()
        + ' ' + String(h).padStart(2, '0') + ':' + String(now.getMinutes()).padStart(2, '0') + ' ' + ampm;
    document.querySelectorAll('.print-datetime-now').forEach(el => { el.textContent = formatted; });
    if (PDF_BILL_TITLE) document.title = PDF_BILL_TITLE;
}

function triggerPrintBill() {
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
