<?php
// admin/radiology.php — Common OPD/IPD Radiology Worklist
$page_title = "Radiology";
require_once __DIR__ . '/../config/tenant_db.php';
require_once __DIR__ . '/../config/alerts.php';

if (session_status() === PHP_SESSION_NONE) { session_start(); }
$org_id = (int)($_SESSION['org_id'] ?? 1);
$center_id = (int)($_SESSION['center_id'] ?? 1);
$user_id = (int)($_SESSION['user_id'] ?? 0);
if ($user_id <= 0) { http_response_code(403); exit('Login session not found.'); }

if (empty($_SESSION['radiology_csrf'])) {
    $_SESSION['radiology_csrf'] = bin2hex(random_bytes(32));
}
$csrf = $_SESSION['radiology_csrf'];
$err = '';
$success = '';

function rad_h($v): string { return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8'); }
function rad_status_log(PDO $pdo, int $org, int $center, int $request, ?string $old, string $new, int $user, string $remarks=''): void {
    $s = $pdo->prepare("INSERT INTO radiology_request_status_log
        (org_id,center_id,request_id,old_status,new_status,remarks,changed_by,changed_at)
        VALUES (?,?,?,?,?,?,?,NOW())");
    $s->execute([$org,$center,$request,$old,$new,$remarks,$user]);
}

try {
    // Verify required tables exist; migration is intentionally run separately.
    $tenant_pdo->query("SELECT 1 FROM radiology_test_master LIMIT 1");
    $tenant_pdo->query("SELECT 1 FROM radiology_requests LIMIT 1");
    $tenant_pdo->query("SELECT 1 FROM radiology_reports LIMIT 1");
} catch (Throwable $e) {
    $err = 'Radiology tables are not installed. Import sql/radiology_module_migration.sql into this tenant database first.';
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $err === '') {
    try {
        if (!hash_equals($csrf, (string)($_POST['csrf'] ?? ''))) {
            throw new RuntimeException('Security token expired. Refresh and try again.');
        }
        $action = (string)($_POST['action'] ?? '');

        if ($action === 'map_test') {
            $investigation_id = (int)($_POST['investigation_id'] ?? 0);
            $modality = strtoupper(trim((string)($_POST['modality'] ?? 'OTHER')));
            $allowed = ['XRAY','USG','CT','MRI','MAMMOGRAPHY','DENTAL','FLUOROSCOPY','OTHER'];
            if (!in_array($modality, $allowed, true)) { $modality = 'OTHER'; }
            $opd_rate = max(0, (float)($_POST['opd_rate'] ?? 0));
            $ipd_rate = max(0, (float)($_POST['ipd_rate'] ?? 0));
            if ($investigation_id <= 0) throw new RuntimeException('Select an investigation from the existing master.');
            $chk = $tenant_pdo->prepare("SELECT id FROM master_investigations WHERE id=? AND org_id=? AND center_id=? AND status=1 LIMIT 1");
            $chk->execute([$investigation_id,$org_id,$center_id]);
            if (!$chk->fetchColumn()) throw new RuntimeException('Selected investigation is not active in this center.');
            $s = $tenant_pdo->prepare("INSERT INTO radiology_test_master
                (org_id,center_id,investigation_id,modality,body_part,opd_rate,ipd_rate,preparation_instructions,status,created_by)
                VALUES (?,?,?,?,?,?,?,?,1,?)
                ON DUPLICATE KEY UPDATE modality=VALUES(modality),body_part=VALUES(body_part),
                opd_rate=VALUES(opd_rate),ipd_rate=VALUES(ipd_rate),
                preparation_instructions=VALUES(preparation_instructions),status=1");
            $s->execute([$org_id,$center_id,$investigation_id,$modality,trim((string)($_POST['body_part'] ?? '')) ?: null,
                $opd_rate,$ipd_rate,trim((string)($_POST['preparation_instructions'] ?? '')) ?: null,$user_id]);
            $success = 'Radiology test mapping saved.';
        }

        if ($action === 'create_request') {
            $source = strtoupper((string)($_POST['source_type'] ?? ''));
            $test_id = (int)($_POST['test_id'] ?? 0);
            $priority = strtoupper((string)($_POST['priority'] ?? 'ROUTINE'));
            if (!in_array($source,['OPD','IPD'],true)) throw new RuntimeException('Choose OPD or IPD.');
            if (!in_array($priority,['ROUTINE','URGENT','STAT'],true)) $priority='ROUTINE';
            $testStmt = $tenant_pdo->prepare("SELECT t.test_id,t.opd_rate,t.ipd_rate
                FROM radiology_test_master t
                JOIN master_investigations mi ON mi.id=t.investigation_id
                WHERE t.test_id=? AND t.org_id=? AND t.center_id=? AND t.status=1
                AND mi.org_id=? AND mi.center_id=? AND mi.status=1 LIMIT 1");
            $testStmt->execute([$test_id,$org_id,$center_id,$org_id,$center_id]);
            $test = $testStmt->fetch(PDO::FETCH_ASSOC);
            if (!$test) throw new RuntimeException('Choose an active mapped radiology test.');

            $patient_id = 0; $visit_id = null; $ipd_id = null; $doctor_id = null;
            if ($source === 'OPD') {
                $visit_id = (int)($_POST['opd_visit_id'] ?? 0);
                $q = $tenant_pdo->prepare("SELECT visit_id,patient_id,doctor_id FROM opd_visits WHERE visit_id=? AND org_id=? AND center_id=? LIMIT 1");
                $q->execute([$visit_id,$org_id,$center_id]);
                $v = $q->fetch(PDO::FETCH_ASSOC);
                if (!$v) throw new RuntimeException('OPD visit not found for this organization/center.');
                $patient_id=(int)$v['patient_id']; $doctor_id=(int)($v['doctor_id'] ?? 0) ?: null;
            } else {
                $ipd_id = (int)($_POST['ipd_id'] ?? 0);
                $q = $tenant_pdo->prepare("SELECT ipd_id,patient_id,doctor_id FROM ipd_admissions WHERE ipd_id=? AND org_id=? AND center_id=? LIMIT 1");
                $q->execute([$ipd_id,$org_id,$center_id]);
                $v = $q->fetch(PDO::FETCH_ASSOC);
                if (!$v) throw new RuntimeException('IPD admission not found for this organization/center.');
                $patient_id=(int)$v['patient_id']; $doctor_id=(int)($v['doctor_id'] ?? 0) ?: null;
            }
            $rate = $source === 'OPD' ? (float)$test['opd_rate'] : (float)$test['ipd_rate'];
            $tenant_pdo->beginTransaction();
            $ins = $tenant_pdo->prepare("INSERT INTO radiology_requests
                (org_id,center_id,request_no,source_type,opd_visit_id,ipd_id,patient_id,test_id,
                 requested_by_doctor_id,requested_by_user_id,priority,clinical_notes,requested_at,rate,billing_status)
                VALUES (?,?,?, ?,?,?,?,?,?,?,?,?,NOW(),?,'PENDING')");
            $tempNo = 'RAD-TMP-' . bin2hex(random_bytes(5));
            $ins->execute([$org_id,$center_id,$tempNo,$source,$visit_id,$ipd_id,$patient_id,$test_id,
                $doctor_id,$user_id,$priority,trim((string)($_POST['clinical_notes'] ?? '')) ?: null,$rate]);
            $request_id=(int)$tenant_pdo->lastInsertId();
            $requestNo='RAD-' . date('ymd') . '-' . str_pad((string)$request_id,6,'0',STR_PAD_LEFT);
            $tenant_pdo->prepare("UPDATE radiology_requests SET request_no=? WHERE request_id=? AND org_id=? AND center_id=?")
                ->execute([$requestNo,$request_id,$org_id,$center_id]);
            rad_status_log($tenant_pdo,$org_id,$center_id,$request_id,null,'REQUESTED',$user_id,'Request created');
            $tenant_pdo->commit();
            $success = 'Radiology request created: ' . $requestNo;
        }

        if ($action === 'change_status') {
            $request_id=(int)($_POST['request_id'] ?? 0);
            $new=(string)($_POST['new_status'] ?? '');
            if (!in_array($new,['IN_PROGRESS','COMPLETED','CANCELLED'],true)) throw new RuntimeException('Invalid status.');
            $tenant_pdo->beginTransaction();
            $q=$tenant_pdo->prepare("SELECT status FROM radiology_requests WHERE request_id=? AND org_id=? AND center_id=? FOR UPDATE");
            $q->execute([$request_id,$org_id,$center_id]); $old=$q->fetchColumn();
            if (!$old) throw new RuntimeException('Request not found.');
            if ($old==='CANCELLED' || $old==='COMPLETED') throw new RuntimeException('Completed/cancelled requests cannot be changed here.');
            $u=$tenant_pdo->prepare("UPDATE radiology_requests SET status=?,performed_at=IF(?='COMPLETED',NOW(),performed_at),technician_id=IF(?='IN_PROGRESS',?,technician_id) WHERE request_id=? AND org_id=? AND center_id=?");
            $u->execute([$new,$new,$new,$user_id,$request_id,$org_id,$center_id]);
            rad_status_log($tenant_pdo,$org_id,$center_id,$request_id,(string)$old,$new,$user_id,trim((string)($_POST['remarks'] ?? '')));
            $tenant_pdo->commit(); $success='Request status updated.';
        }

        if ($action === 'save_report') {
            $request_id=(int)($_POST['request_id'] ?? 0);
            $find=$tenant_pdo->prepare("SELECT status FROM radiology_requests WHERE request_id=? AND org_id=? AND center_id=? LIMIT 1");
            $find->execute([$request_id,$org_id,$center_id]); $requestStatus=$find->fetchColumn();
            if (!$requestStatus || $requestStatus==='CANCELLED') throw new RuntimeException('Valid active request not found.');
            $findings=trim((string)($_POST['findings'] ?? ''));
            $impression=trim((string)($_POST['impression'] ?? ''));
            if ($findings==='' || $impression==='') throw new RuntimeException('Findings and Impression are required.');
            $final = isset($_POST['final_report']) && $_POST['final_report']==='1';
            $st=$final?'FINAL':'DRAFT';
            $s=$tenant_pdo->prepare("INSERT INTO radiology_reports
                (org_id,center_id,request_id,clinical_history,technique,findings,impression,recommendation,report_status,reported_by,reported_at)
                VALUES (?,?,?,?,?,?,?,?,?,?,IF(?='FINAL',NOW(),NULL))
                ON DUPLICATE KEY UPDATE clinical_history=VALUES(clinical_history),technique=VALUES(technique),
                findings=VALUES(findings),impression=VALUES(impression),recommendation=VALUES(recommendation),
                report_status=VALUES(report_status),reported_by=VALUES(reported_by),reported_at=VALUES(reported_at)");
            $s->execute([$org_id,$center_id,$request_id,trim((string)($_POST['clinical_history'] ?? '')) ?: null,
                trim((string)($_POST['technique'] ?? '')) ?: null,$findings,$impression,
                trim((string)($_POST['recommendation'] ?? '')) ?: null,$st,$user_id,$st]);
            if ($final && $requestStatus!=='COMPLETED') {
                $tenant_pdo->prepare("UPDATE radiology_requests SET status='COMPLETED',performed_at=COALESCE(performed_at,NOW()),radiologist_id=? WHERE request_id=? AND org_id=? AND center_id=?")
                    ->execute([$user_id,$request_id,$org_id,$center_id]);
                rad_status_log($tenant_pdo,$org_id,$center_id,$request_id,(string)$requestStatus,'COMPLETED',$user_id,'Report finalized');
            }
            $success = $final ? 'Final report saved.' : 'Report draft saved.';
        }
    } catch (Throwable $e) {
        if ($tenant_pdo->inTransaction()) $tenant_pdo->rollBack();
        $err = $e->getMessage();
    }
}

$mapped=[]; $masters=[]; $requests=[]; $printReport=null;
if ($err === '') {
    $q=$tenant_pdo->prepare("SELECT t.*,mi.investigation_name FROM radiology_test_master t
        JOIN master_investigations mi ON mi.id=t.investigation_id
        WHERE t.org_id=? AND t.center_id=? AND t.status=1 AND mi.status=1
        ORDER BY mi.investigation_name");
    $q->execute([$org_id,$center_id]); $mapped=$q->fetchAll(PDO::FETCH_ASSOC) ?: [];

    $q=$tenant_pdo->prepare("SELECT id,investigation_name,investigation_type FROM master_investigations
        WHERE org_id=? AND center_id=? AND status=1 ORDER BY investigation_name");
    $q->execute([$org_id,$center_id]); $masters=$q->fetchAll(PDO::FETCH_ASSOC) ?: [];

    $q=$tenant_pdo->prepare("SELECT r.*,mi.investigation_name,t.modality,p.uhid,p.fullname,
        d.full_name AS doctor_name,rep.report_id,rep.report_status
        FROM radiology_requests r
        JOIN radiology_test_master t ON t.test_id=r.test_id
        JOIN master_investigations mi ON mi.id=t.investigation_id
        JOIN patient_master p ON p.patient_id=r.patient_id
        LEFT JOIN master_doctors d ON d.id=r.requested_by_doctor_id
        LEFT JOIN radiology_reports rep ON rep.request_id=r.request_id
        WHERE r.org_id=? AND r.center_id=?
        ORDER BY FIELD(r.priority,'STAT','URGENT','ROUTINE'),r.requested_at DESC LIMIT 250");
    $q->execute([$org_id,$center_id]); $requests=$q->fetchAll(PDO::FETCH_ASSOC) ?: [];

    $print_id=(int)($_GET['print'] ?? 0);
    if ($print_id>0) {
        $q=$tenant_pdo->prepare("SELECT r.*,mi.investigation_name,t.modality,p.uhid,p.fullname,p.gender,p.age,
            rep.* FROM radiology_requests r JOIN radiology_test_master t ON t.test_id=r.test_id
            JOIN master_investigations mi ON mi.id=t.investigation_id
            JOIN patient_master p ON p.patient_id=r.patient_id
            JOIN radiology_reports rep ON rep.request_id=r.request_id
            WHERE r.request_id=? AND r.org_id=? AND r.center_id=? LIMIT 1");
        $q->execute([$print_id,$org_id,$center_id]); $printReport=$q->fetch(PDO::FETCH_ASSOC) ?: null;
    }
}

require_once __DIR__ . '/layout_header.php';
?>
<style>
.rad-wrap{max-width:1600px;margin:18px auto;padding:0 14px;color:#172033}.rad-grid{display:grid;grid-template-columns:minmax(340px,0.88fr) minmax(0,1.55fr);gap:20px;align-items:start}.rad-column{min-width:0}.rad-card{background:#fff;border:1px solid #e3eaf3;border-radius:14px;padding:18px;margin-bottom:18px;box-shadow:0 5px 18px rgba(15,23,42,.045)}.rad-card h3{font-size:16px;margin:0 0 13px;font-weight:750;color:#172554;display:flex;align-items:center;gap:8px}.rad-card-head{display:flex;align-items:center;justify-content:space-between;gap:10px;margin-bottom:12px}.rad-card-head h3{margin:0}.rad-subtitle{font-size:12px;color:#64748b;margin:-4px 0 14px;line-height:1.55}.rad-section-icon{width:30px;height:30px;border-radius:9px;display:inline-flex;align-items:center;justify-content:center;background:#eff6ff;color:#2563eb;flex:0 0 30px}.rad-form label{display:block;font-size:12px;font-weight:600;margin:9px 0 4px;color:#475569}.rad-form input,.rad-form select,.rad-form textarea{width:100%;border:1px solid #d5deea;border-radius:8px;padding:9px 10px;font-size:13px;background:#fff;transition:border-color .15s,box-shadow .15s}.rad-form input:focus,.rad-form select:focus,.rad-form textarea:focus{outline:0;border-color:#60a5fa;box-shadow:0 0 0 3px rgba(37,99,235,.10)}.rad-form textarea{min-height:65px}.rad-btn{border:0;border-radius:8px;padding:9px 14px;background:#2563eb;color:#fff;font-weight:650;cursor:pointer;transition:background .15s,transform .15s}.rad-btn:hover{background:#1d4ed8;transform:translateY(-1px)}.rad-btn:disabled{opacity:.45;cursor:not-allowed;transform:none}.rad-btn.secondary{background:#475569}.rad-table{width:100%;border-collapse:collapse;font-size:12px}.rad-table th,.rad-table td{padding:10px 9px;border-bottom:1px solid #edf0f5;text-align:left;vertical-align:top}.rad-table tbody tr:hover{background:#f8fbff}.rad-table th{background:#f8fafc;color:#475569}.rad-pill{display:inline-block;padding:4px 7px;border-radius:20px;background:#eef2ff;font-size:10px;font-weight:700}.rad-msg{padding:10px 12px;border-radius:8px;margin-bottom:12px}.rad-error{background:#fff1f2;color:#9f1239}.rad-success{background:#ecfdf5;color:#065f46}.rad-inline{display:flex;gap:8px;align-items:end}.rad-inline>*{flex:1}.rad-small{font-size:11px;color:#64748b}.rad-actions form{display:inline-block;margin:2px}@media(max-width:1000px){.rad-grid{grid-template-columns:1fr}.rad-table{display:block;overflow-x:auto}}
@media print{body *{visibility:hidden}.rad-print,.rad-print *{visibility:visible}.rad-print{position:absolute;left:0;top:0;width:100%;padding:20px;font-family:Arial,sans-serif;color:#111}.no-print{display:none!important}}
</style>
<div class="rad-wrap">
<?php if($err): ?><div class="rad-msg rad-error"><?=rad_h($err)?></div><?php endif; ?>
<?php if($success): ?><div class="rad-msg rad-success"><?=rad_h($success)?></div><?php endif; ?>

<?php if($printReport): ?>
<div class="rad-card rad-print">
  <div style="text-align:center;border-bottom:2px solid #222;padding-bottom:12px;margin-bottom:15px">
    <h2 style="margin:0">RADIOLOGY REPORT</h2><div><?=rad_h($printReport['request_no'])?></div>
  </div>
  <table class="rad-table">
    <tr><th>Patient</th><td><?=rad_h($printReport['fullname'])?></td><th>UHID</th><td><?=rad_h($printReport['uhid'])?></td></tr>
    <tr><th>Age / Gender</th><td><?=rad_h($printReport['age'])?> / <?=rad_h($printReport['gender'])?></td><th>Study</th><td><?=rad_h($printReport['investigation_name'])?> (<?=rad_h($printReport['modality'])?>)</td></tr>
    <tr><th>Source</th><td><?=rad_h($printReport['source_type'])?></td><th>Date</th><td><?=!empty($printReport['reported_at']) ? rad_h(date('d M Y h:i A', strtotime((string)$printReport['reported_at']))) : '-'?></td></tr>
  </table>
  <h3>Clinical History</h3><p><?=nl2br(rad_h($printReport['clinical_history']))?></p>
  <h3>Technique</h3><p><?=nl2br(rad_h($printReport['technique']))?></p>
  <h3>Findings</h3><p><?=nl2br(rad_h($printReport['findings']))?></p>
  <h3>Impression</h3><p><strong><?=nl2br(rad_h($printReport['impression']))?></strong></p>
  <h3>Recommendation</h3><p><?=nl2br(rad_h($printReport['recommendation']))?></p>
  <p style="margin-top:50px;text-align:right">Authorized Radiologist</p>
</div>
<div class="no-print" style="margin:15px"><button class="rad-btn" onclick="window.print()">Print Report</button> <a href="radiology.php">Back to Worklist</a></div>
<?php else: ?>

<div class="rad-grid">
 <div class="rad-column">
  <div class="rad-card">
   <div class="rad-card-head">
    <h3><span class="rad-section-icon"><i class="bi bi-link-45deg"></i></span>Map Investigation</h3>
   </div>
   <p class="rad-subtitle">Map only imaging/radiology tests from the existing Investigation Master. Lab investigations are not automatically included in Radiology.</p>
   <form method="post" class="rad-form">
    <input type="hidden" name="csrf" value="<?=rad_h($csrf)?>"><input type="hidden" name="action" value="map_test">
    <label>Existing Investigation</label>
    <select name="investigation_id" required><option value="">Select investigation</option>
     <?php foreach($masters as $m): ?><option value="<?=$m['id']?>"><?=rad_h($m['investigation_name'])?><?=!empty($m['investigation_type'])?' — '.rad_h($m['investigation_type']):''?></option><?php endforeach; ?>
    </select>
    <div class="rad-inline">
     <div><label>Modality</label><select name="modality"><?php foreach(['XRAY'=>'X-Ray','USG'=>'USG / Ultrasound','CT'=>'CT Scan','MRI'=>'MRI','MAMMOGRAPHY'=>'Mammography','DENTAL'=>'Dental','FLUOROSCOPY'=>'Fluoroscopy','OTHER'=>'Other'] as $k=>$v): ?><option value="<?=$k?>"><?=$v?></option><?php endforeach; ?></select></div>
     <div><label>Body Part</label><input name="body_part" placeholder="e.g. Chest, Abdomen"></div>
    </div>
    <div class="rad-inline"><div><label>OPD Rate (₹)</label><input type="number" min="0" step="0.01" name="opd_rate" value="0"></div><div><label>IPD Rate (₹)</label><input type="number" min="0" step="0.01" name="ipd_rate" value="0"></div></div>
    <label>Preparation Instructions</label><textarea name="preparation_instructions" placeholder="Patient preparation instructions..."></textarea>
    <button class="rad-btn" style="margin-top:13px"><i class="bi bi-plus-circle me-1"></i> Save Mapping</button>
   </form>
  </div>

  <div class="rad-card">
   <div class="rad-card-head">
    <h3><span class="rad-section-icon"><i class="bi bi-card-list"></i></span>Mapped Radiology Tests</h3>
    <span class="rad-pill"><?=count($mapped)?> Tests</span>
   </div>
   <div style="overflow-x:auto"><table class="rad-table">
    <thead><tr><th>Investigation</th><th>Modality</th><th>OPD</th><th>IPD</th></tr></thead><tbody>
    <?php foreach($mapped as $t): ?>
     <tr><td><b><?=rad_h($t['investigation_name'])?></b><?php if(!empty($t['body_part'])): ?><div class="rad-small"><?=rad_h($t['body_part'])?></div><?php endif; ?></td><td><?=rad_h($t['modality'])?></td><td>₹<?=number_format((float)$t['opd_rate'],2)?></td><td>₹<?=number_format((float)$t['ipd_rate'],2)?></td></tr>
    <?php endforeach; ?>
    <?php if(!$mapped): ?><tr><td colspan="4" class="text-center text-muted py-4">No tests mapped yet.</td></tr><?php endif; ?>
    </tbody>
   </table></div>
  </div>
 </div>

 <div class="rad-column">
  <div class="rad-card">
   <div class="rad-card-head">
    <h3><span class="rad-section-icon"><i class="bi bi-clipboard2-plus"></i></span>Create Radiology Request</h3>
   </div>
   <form method="post" class="rad-form" id="radRequestForm">
    <input type="hidden" name="csrf" value="<?=rad_h($csrf)?>"><input type="hidden" name="action" value="create_request">
    <div class="rad-inline">
     <div><label>Patient Source</label><select name="source_type" id="radSource"><option value="OPD">OPD Visit</option><option value="IPD">IPD Admission</option></select></div>
     <div><label id="radIdLabel">OPD Visit ID</label><input type="number" min="1" name="opd_visit_id" id="radOpdId" placeholder="Enter OPD visit ID" required><input type="number" min="1" name="ipd_id" id="radIpdId" placeholder="Enter IPD admission ID" style="display:none"></div>
    </div>
    <div class="rad-inline">
     <div><label>Radiology Test</label><select name="test_id" required><option value="">Select mapped test</option><?php foreach($mapped as $t): ?><option value="<?=$t['test_id']?>"><?=rad_h($t['investigation_name'])?> (<?=rad_h($t['modality'])?>)</option><?php endforeach; ?></select></div>
     <div><label>Priority</label><select name="priority"><option value="ROUTINE">Routine</option><option value="URGENT">Urgent</option><option value="STAT">STAT</option></select></div>
    </div>
    <label>Clinical Notes</label><textarea name="clinical_notes" placeholder="Reason for investigation / clinical history..."></textarea>
    <button class="rad-btn" style="margin-top:13px" <?=count($mapped)===0?'disabled':''?>><i class="bi bi-send me-1"></i> Create Request</button>
   </form>
  </div>

  <div class="rad-card">
   <div class="rad-card-head">
    <h3><span class="rad-section-icon"><i class="bi bi-list-check"></i></span>Radiology Worklist</h3>
    <span class="rad-pill"><?=count($requests)?> Requests</span>
   </div>
   <div style="overflow-x:auto"><table class="rad-table"><thead><tr><th>Request</th><th>Patient</th><th>Test</th><th>Source</th><th>Priority</th><th>Status</th><th>Billing</th><th>Actions</th></tr></thead><tbody>
   <?php foreach($requests as $r): ?>
    <tr>
     <td><b><?=rad_h($r['request_no'])?></b><div class="rad-small"><?=!empty($r['requested_at']) ? rad_h(date('d M Y h:i A', strtotime((string)$r['requested_at']))) : '-'?></div></td>
     <td><?=rad_h($r['fullname'])?><div class="rad-small"><?=rad_h($r['uhid'])?></div></td>
     <td><?=rad_h($r['investigation_name'])?><div class="rad-small"><?=rad_h($r['modality'])?></div></td>
     <td><?=rad_h($r['source_type'])?><div class="rad-small">ID: <?=rad_h($r['opd_visit_id'] ?: $r['ipd_id'])?></div></td>
     <td><?=rad_h($r['priority'])?></td><td><span class="rad-pill"><?=rad_h($r['status'])?></span></td>
     <td><?=rad_h($r['billing_status'])?><div class="rad-small">₹<?=number_format((float)$r['rate'],2)?></div></td>
     <td class="rad-actions">
      <?php if($r['status']==='REQUESTED'): ?><form method="post"><input type="hidden" name="csrf" value="<?=rad_h($csrf)?>"><input type="hidden" name="action" value="change_status"><input type="hidden" name="request_id" value="<?=$r['request_id']?>"><input type="hidden" name="new_status" value="IN_PROGRESS"><button class="rad-btn secondary">Start</button></form><?php endif; ?>
      <?php if($r['status']==='IN_PROGRESS' || $r['status']==='COMPLETED'): ?>
       <details><summary style="cursor:pointer;color:#2563eb">Report</summary>
        <form method="post" class="rad-form" style="min-width:260px;margin-top:8px">
         <input type="hidden" name="csrf" value="<?=rad_h($csrf)?>"><input type="hidden" name="action" value="save_report"><input type="hidden" name="request_id" value="<?=$r['request_id']?>">
         <label>Clinical History</label><textarea name="clinical_history"></textarea><label>Technique</label><textarea name="technique"></textarea>
         <label>Findings *</label><textarea name="findings" required></textarea><label>Impression *</label><textarea name="impression" required></textarea><label>Recommendation</label><textarea name="recommendation"></textarea>
         <label><input type="checkbox" name="final_report" value="1" style="width:auto"> Finalize report</label><button class="rad-btn">Save Report</button>
        </form>
       </details>
      <?php endif; ?>
      <?php if($r['report_id']): ?><a href="radiology.php?print=<?=$r['request_id']?>" target="_blank">Print</a><?php endif; ?>
     </td>
    </tr>
   <?php endforeach; ?>
   <?php if(!$requests): ?><tr><td colspan="8" class="text-center text-muted py-4">No radiology requests found.</td></tr><?php endif; ?>
   </tbody></table></div>
  </div>
 </div>
</div>
<script>
(function(){
 const source=document.getElementById('radSource'), opd=document.getElementById('radOpdId'), ipd=document.getElementById('radIpdId'), label=document.getElementById('radIdLabel');
 function toggle(){const isIpd=source.value==='IPD';opd.style.display=isIpd?'none':'block';ipd.style.display=isIpd?'block':'none';opd.required=!isIpd;ipd.required=isIpd;label.textContent=isIpd?'IPD Admission ID':'OPD Visit ID';}
 source.addEventListener('change',toggle);toggle();
})();
</script>
<?php endif; ?>
</div>
<?php require_once __DIR__ . '/layout_footer.php'; ?>
