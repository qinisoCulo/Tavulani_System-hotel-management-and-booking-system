<?php
declare(strict_types=1);
if (session_status() !== PHP_SESSION_ACTIVE) session_start();
require_once __DIR__ . '/../../app/bootstrap.php';
require_once __DIR__ . '/includes/permissions.php';
if (empty($_SESSION['user_id']) || !in_array($_SESSION['user_role'] ?? '', ['accommodation_owner','accommodation_staff'], true)) { header('Location: ../customer/login.php'); exit; }
$userId=(int)$_SESSION['user_id']; $userRole=(string)$_SESSION['user_role'];
if (empty($_SESSION['accommodation_csrf'])) $_SESSION['accommodation_csrf']=bin2hex(random_bytes(32));
$csrf=(string)$_SESSION['accommodation_csrf'];
function pe(mixed $v): string { return htmlspecialchars((string)($v ?? ''), ENT_QUOTES, 'UTF-8'); }
function paymentDecrypt(?string $value): string {
    if (!$value) return '';
    $key = defined('PAYMENT_ENCRYPTION_KEY') ? (string) PAYMENT_ENCRYPTION_KEY : (string) (getenv('PAYMENT_ENCRYPTION_KEY') ?: '');
    if (strlen($key) < 32) return '';
    $raw=base64_decode($value,true); if ($raw===false || strlen($raw)<29) return '';
    $iv=substr($raw,0,12); $tag=substr($raw,12,16); $cipher=substr($raw,28);
    $out=openssl_decrypt($cipher,'aes-256-gcm',hash('sha256',$key,true),OPENSSL_RAW_DATA,$iv,$tag);
    return $out===false ? '' : $out;
}
$props=$pdo->prepare("SELECT a.id,a.name FROM accommodations a WHERE a.owner_user_id=:owner OR EXISTS(SELECT 1 FROM accommodation_staff s WHERE s.accommodation_id=a.id AND s.user_id=:staff AND s.status='active') ORDER BY a.name");
$props->execute(['owner'=>$userId,'staff'=>$userId]); $properties=$props->fetchAll(PDO::FETCH_ASSOC);
if (!$properties) { http_response_code(403); exit('No accommodation is linked to your account.'); }
$requested=(int)($_GET['property_id']??0); $propertyId=(int)$properties[0]['id']; foreach($properties as $p) if((int)$p['id']===$requested){$propertyId=$requested;break;}
$access=accommodation_require_permission($pdo,$userId,$userRole,$propertyId,'payments.view');
$canManage=accommodation_can($access,'payments.manage');
$flash=$_SESSION['payment_flash']??null; unset($_SESSION['payment_flash']);
$settingsStmt=$pdo->prepare('SELECT * FROM accommodation_payment_settings WHERE accommodation_id=? LIMIT 1'); $settingsStmt->execute([$propertyId]); $settings=$settingsStmt->fetch(PDO::FETCH_ASSOC) ?: [];
$gatewayStmt=$pdo->prepare('SELECT * FROM accommodation_payment_gateways WHERE accommodation_id=? ORDER BY provider'); $gatewayStmt->execute([$propertyId]); $gatewayRows=$gatewayStmt->fetchAll(PDO::FETCH_ASSOC); $gateways=[]; foreach($gatewayRows as $g)$gateways[$g['provider']]=$g;
$filter=trim((string)($_GET['status']??'')); $valid=['pending','requires_action','paid','failed','cancelled','partially_refunded','refunded']; if(!in_array($filter,$valid,true))$filter='';
$q=trim((string)($_GET['q']??'')); $where=['b.accommodation_id=:aid']; $params=['aid'=>$propertyId]; if($filter!==''){$where[]='p.status=:status';$params['status']=$filter;} if($q!==''){$where[]='(b.booking_reference LIKE :q1 OR p.provider_reference LIKE :q2 OR u.full_name LIKE :q3)';$params['q1']=$params['q2']=$params['q3']='%'.$q.'%';}
$sql="SELECT p.id,p.booking_id,p.provider,p.provider_reference,p.payment_method,p.status,p.amount,p.currency,p.paid_at,p.refunded_amount,p.created_at,b.booking_reference,b.customer_user_id,u.full_name AS guest_name,u.email AS guest_email FROM payments p INNER JOIN bookings b ON b.id=p.booking_id INNER JOIN users u ON u.id=b.customer_user_id WHERE ".implode(' AND ',$where).' ORDER BY p.created_at DESC LIMIT 250';
$st=$pdo->prepare($sql);$st->execute($params);$transactions=$st->fetchAll(PDO::FETCH_ASSOC);
$sum=$pdo->prepare("SELECT COALESCE(SUM(CASE WHEN p.status='paid' THEN p.amount ELSE 0 END),0) AS paid_total, COALESCE(SUM(CASE WHEN p.status IN ('pending','requires_action') THEN p.amount ELSE 0 END),0) AS pending_total, COUNT(*) AS txn_count FROM payments p INNER JOIN bookings b ON b.id=p.booking_id WHERE b.accommodation_id=?");$sum->execute([$propertyId]);$stats=$sum->fetch(PDO::FETCH_ASSOC)?:[];
$providers=['payfast'=>'PayFast','yoco'=>'Yoco','peach_payments'=>'Peach Payments'];
?>
<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Payments | StayManager</title><link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet"><link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.css" rel="stylesheet"><style>:root{--green:#198754;--dark:#146c43;--side:260px}body{margin:0;background:#f5f7f9;color:#253238;font-family:'Segoe UI',sans-serif}.sidebar{position:fixed;inset:0 auto 0 0;width:var(--side);padding:25px 16px;color:#fff;background:linear-gradient(180deg,#146c43,#103c32);overflow:auto}.brand{font-size:21px;font-weight:700;padding:0 12px 25px}.sidebar a{display:flex;gap:12px;align-items:center;padding:12px 14px;margin-bottom:5px;border-radius:8px;color:#e5f2eb;text-decoration:none}.sidebar a:hover,.sidebar a.active{background:#ffffff24;color:white}.main{margin-left:var(--side);padding:28px}.panel,.stat{background:#fff;border:1px solid #e5e9ec;border-radius:14px;padding:22px}.stat strong{font-size:25px}.muted{color:#738087}.section-title{font-size:18px;font-weight:700}.nav-tabs .nav-link{color:#146c43}@media(max-width:850px){.sidebar{position:static;width:100%}.main{margin-left:0;padding:15px}}
        /* Shared Tavulani sidebar styling, aligned with reports.php */
        .sidebar {
            position: fixed !important;
            inset: 0 auto 0 0 !important;
            width: 255px !important;
            overflow-y: auto !important;
            padding: 25px 16px !important;
            background: #153d35 !important;
            color: #fff !important;
            z-index: 1030 !important;
            border-radius: 0 !important;
            max-height: none !important;
        }
        .sidebar .brand {
            display: flex !important;
            gap: 11px !important;
            align-items: center !important;
            padding: 0 9px 27px !important;
            color: #fff !important;
            text-decoration: none !important;
            font-size: 21px !important;
            font-weight: 750 !important;
            margin: 0 !important;
        }
        .sidebar .brand-icon {
            display: grid !important;
            place-items: center !important;
            flex: 0 0 42px !important;
            width: 42px !important;
            height: 42px !important;
            border-radius: 12px !important;
            background: #ffffff1c !important;
            font-size: 22px !important;
        }
        .sidebar .sidebar-nav {
            display: block !important;
        }
        .sidebar .nav-heading {
            margin: 17px 10px 9px !important;
            color: #a8c1b8 !important;
            font-size: 10px !important;
            font-weight: 700 !important;
            letter-spacing: 1.3px !important;
            text-transform: uppercase !important;
        }
        .sidebar .side-link {
            display: flex !important;
            align-items: center !important;
            gap: 12px !important;
            margin: 3px 0 !important;
            padding: 11px 12px !important;
            border-radius: 9px !important;
            color: #d4e2dc !important;
            text-decoration: none !important;
            transition: .15s ease !important;
            font-size: 14px !important;
            font-weight: 400 !important;
            box-shadow: none;
        }
        .sidebar .side-link i {
            width: 19px !important;
            flex: 0 0 19px !important;
            font-size: 17px !important;
        }
        .sidebar .side-link:hover,
        .sidebar .side-link.active {
            background: #ffffff19 !important;
            color: #fff !important;
        }
        .sidebar .side-link.active {
            box-shadow: inset 3px 0 #75d3aa !important;
        }
        .sidebar-backdrop { display: none; }
        @media (max-width: 991px) {
            .sidebar {
                position: static !important;
                width: 100% !important;
                max-height: none !important;
                transform: none !important;
            }
            .sidebar .sidebar-nav {
                display: grid !important;
                grid-template-columns: repeat(2, minmax(0, 1fr)) !important;
                gap: 2px 8px !important;
            }
            .sidebar .nav-heading { grid-column: 1 / -1 !important; }
        }
        @media (max-width: 575px) {
            .sidebar .sidebar-nav { grid-template-columns: 1fr !important; }
        }

    </style></head><body>
<div class="sidebar-backdrop" id="sidebarBackdrop"></div>
<aside class="sidebar" id="sidebar">
    <a class="brand" href="dashboard.php?property_id=<?= (int) $propertyId ?>">
        <span class="brand-icon"><i class="bi bi-buildings"></i></span>
        <span>Tavulani<small class="d-block fw-normal" style="font-size:11px;color:#b8d0c6">Property Management</small></span>
    </a>
    <nav class="sidebar-nav">
        <div class="nav-heading">Workspace</div>
        <a class="side-link" href="dashboard.php?property_id=<?= (int) $propertyId ?>"><i class="bi bi-grid-1x2"></i> Dashboard</a>
        <a class="side-link" href="accommodations.php?property_id=<?= (int) $propertyId ?>"><i class="bi bi-building"></i> Property Details</a>
        <a class="side-link" href="rooms.php?property_id=<?= (int) $propertyId ?>"><i class="bi bi-door-closed"></i> Rooms &amp; Room Types</a>
        <a class="side-link" href="availability.php?property_id=<?= (int) $propertyId ?>"><i class="bi bi-calendar3"></i> Availability Calendar</a>
        <div class="nav-heading">Reservations</div>
        <a class="side-link" href="bookings.php?property_id=<?= (int) $propertyId ?>"><i class="bi bi-calendar-check"></i> Manage Bookings</a>
        <a class="side-link active" aria-current="page" href="payments.php?property_id=<?= (int) $propertyId ?>"><i class="bi bi-credit-card"></i> Payments &amp; Revenue</a>
        <div class="nav-heading">Business</div>
        <a class="side-link" href="gallery.php?property_id=<?= (int) $propertyId ?>"><i class="bi bi-images"></i> Property Photos</a>
        <a class="side-link" href="staff.php?property_id=<?= (int) $propertyId ?>"><i class="bi bi-people"></i> Staff Management</a>
        <a class="side-link" href="reports.php?property_id=<?= (int) $propertyId ?>"><i class="bi bi-bar-chart"></i> Reports</a>
        <a class="side-link" href="settings.php?property_id=<?= (int) $propertyId ?>"><i class="bi bi-gear"></i> Settings</a>
        <div class="nav-heading">Account</div>
        <a class="side-link" href="../customer/logout.php"><i class="bi bi-box-arrow-left"></i> Sign Out</a>
    </nav>
</aside>
<main class="main"><div class="d-flex flex-wrap justify-content-between align-items-center gap-3 mb-4"><div><h2 class="fw-bold mb-1">Payments & Transactions</h2><div class="muted">Bank payout details, gateway connections and booking payments.</div></div><form method="get"><select class="form-select" name="property_id" onchange="this.form.submit()"><?php foreach($properties as $p): ?><option value="<?= (int)$p['id'] ?>" <?= (int)$p['id']===$propertyId?'selected':'' ?>><?= pe($p['name']) ?></option><?php endforeach ?></select></form></div>
<?php if($flash): ?><div class="alert alert-<?= pe($flash['type']??'info') ?>"><?= pe($flash['message']??'') ?></div><?php endif ?>
<div class="row g-3 mb-4"><div class="col-md-4"><div class="stat"><div class="muted">Successful payments</div><strong>R <?= number_format((float)($stats['paid_total']??0),2) ?></strong></div></div><div class="col-md-4"><div class="stat"><div class="muted">Pending payment value</div><strong>R <?= number_format((float)($stats['pending_total']??0),2) ?></strong></div></div><div class="col-md-4"><div class="stat"><div class="muted">Transactions recorded</div><strong><?= (int)($stats['txn_count']??0) ?></strong></div></div></div>
<ul class="nav nav-tabs mb-3"><li class="nav-item"><button class="nav-link active" data-bs-toggle="tab" data-bs-target="#transactions" type="button">Transactions</button></li><li class="nav-item"><button class="nav-link" data-bs-toggle="tab" data-bs-target="#bank" type="button">Bank account</button></li><li class="nav-item"><button class="nav-link" data-bs-toggle="tab" data-bs-target="#gateways" type="button">Payment gateways</button></li></ul><div class="tab-content">
<section class="tab-pane fade show active" id="transactions"><div class="panel"><div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3"><div class="section-title">Recent transactions</div><form class="d-flex flex-wrap gap-2"><input type="hidden" name="property_id" value="<?= $propertyId ?>"><input class="form-control" name="q" value="<?= pe($q) ?>" placeholder="Booking, guest or reference"><select class="form-select" name="status"><option value="">All statuses</option><?php foreach($valid as $s): ?><option value="<?= pe($s) ?>" <?= $filter===$s?'selected':'' ?>><?= pe(ucwords(str_replace('_',' ',$s))) ?></option><?php endforeach ?></select><button class="btn btn-outline-success">Filter</button></form></div><div class="table-responsive"><table class="table align-middle"><thead><tr><th>Booking</th><th>Guest</th><th>Provider / Method</th><th>Amount</th><th>Status</th><th>Date</th><th>Reference</th></tr></thead><tbody><?php if(!$transactions): ?><tr><td colspan="7" class="text-center text-muted py-4">No transactions found for these filters.</td></tr><?php endif ?><?php foreach($transactions as $t): ?><tr><td><a href="bookings.php?property_id=<?= $propertyId ?>"><?= pe($t['booking_reference']) ?></a></td><td><?= pe($t['guest_name']) ?><div class="small muted"><?= pe($t['guest_email']) ?></div></td><td><?= pe($t['provider']?:$t['payment_method']) ?><div class="small muted"><?= pe($t['payment_method']) ?></div></td><td><?= pe($t['currency']) ?> <?= number_format((float)$t['amount'],2) ?><?php if((float)$t['refunded_amount']>0): ?><div class="small text-danger">Refunded: <?= number_format((float)$t['refunded_amount'],2) ?></div><?php endif ?></td><td><span class="badge text-bg-<?= $t['status']==='paid'?'success':(in_array($t['status'],['failed','refunded'],true)?'danger':($t['status']==='pending'?'warning':'secondary')) ?>"><?= pe(ucwords(str_replace('_',' ',$t['status']))) ?></span></td><td><?= pe($t['paid_at']?:$t['created_at']) ?></td><td><?= pe($t['provider_reference']?:'—') ?></td></tr><?php endforeach ?></tbody></table></div><div class="small muted">Showing up to 250 latest transactions. Statuses are read from the existing payments table; this page does not mark payments as paid manually.</div></div></section>
<section class="tab-pane fade" id="bank"><div class="panel"><div class="section-title mb-1">Payout bank account</div><p class="muted">These details identify where payouts should go. Saving bank details does not connect to a bank or trigger payouts automatically.</p><?php if(!$canManage): ?><div class="alert alert-info">Your role can view payment details but cannot edit payout settings.</div><?php else: ?><form method="post" action="payment_action.php" class="row g-3"><input type="hidden" name="csrf_token" value="<?= pe($csrf) ?>"><input type="hidden" name="property_id" value="<?= $propertyId ?>"><input type="hidden" name="action" value="save_bank"><div class="col-md-6"><label class="form-label">Account holder</label><input class="form-control" name="account_holder" maxlength="160" value="<?= pe($settings['account_holder']??'') ?>" required></div><div class="col-md-6"><label class="form-label">Bank name</label><input class="form-control" name="bank_name" maxlength="120" value="<?= pe($settings['bank_name']??'') ?>" required></div><div class="col-md-6"><label class="form-label">Account type</label><select class="form-select" name="account_type" required><?php foreach(['Cheque','Savings','Transmission','Business'] as $type): ?><option <?= ($settings['account_type']??'')===$type?'selected':'' ?>><?= pe($type) ?></option><?php endforeach ?></select></div><div class="col-md-6"><label class="form-label">Branch code</label><input class="form-control" name="branch_code" maxlength="20" value="<?= pe(paymentDecrypt($settings['branch_code_enc']??null)) ?>" autocomplete="off"></div><div class="col-md-6"><label class="form-label">Account number <?= !empty($settings['account_number_enc'])?'(saved; enter new value to replace)':'' ?></label><input class="form-control" name="account_number" inputmode="numeric" maxlength="40" autocomplete="off" <?= empty($settings['account_number_enc'])?'required':'' ?> placeholder="Account number"></div><div class="col-12"><button class="btn btn-success"><i class="bi bi-shield-lock me-1"></i>Save bank details</button></div></form><?php endif ?></div></section>
<section class="tab-pane fade" id="gateways"><div class="row g-3"><?php foreach($providers as $key=>$label): $g=$gateways[$key]??[]; ?><div class="col-lg-4"><div class="panel h-100"><div class="d-flex justify-content-between align-items-center mb-2"><div class="section-title"><?= pe($label) ?></div><span class="badge text-bg-<?= !empty($g['enabled'])?'success':'secondary' ?>"><?= !empty($g['enabled'])?'Enabled':'Not connected' ?></span></div><p class="small muted">Configure merchant credentials from your provider dashboard. This saves settings only; checkout/webhook integration must be completed and verified before accepting live payments.</p><?php if($canManage): ?><form method="post" action="payment_action.php"><input type="hidden" name="csrf_token" value="<?= pe($csrf) ?>"><input type="hidden" name="property_id" value="<?= $propertyId ?>"><input type="hidden" name="action" value="save_gateway"><input type="hidden" name="provider" value="<?= pe($key) ?>"><label class="form-label">Merchant / account ID</label><input class="form-control mb-2" name="merchant_id" maxlength="190" value="<?= pe($g['merchant_id']??'') ?>"><label class="form-label">Public key (if required)</label><input class="form-control mb-2" name="public_key" maxlength="500" value="<?= pe($g['public_key']??'') ?>"><label class="form-label">Secret/API key <?= !empty($g['secret_enc'])?'(saved; enter new value to replace)':'' ?></label><input class="form-control mb-2" name="secret_key" type="password" autocomplete="new-password" placeholder="Secret key" <?= empty($g['secret_enc'])?'required':'' ?>><label class="form-label">Mode</label><select class="form-select mb-3" name="mode"><option value="sandbox" <?= ($g['mode']??'sandbox')==='sandbox'?'selected':'' ?>>Sandbox / test</option><option value="live" <?= ($g['mode']??'sandbox')==='live'?'selected':'' ?>>Live</option></select><div class="form-check mb-3"><input class="form-check-input" type="checkbox" name="enabled" value="1" id="en_<?= pe($key) ?>" <?= !empty($g['enabled'])?'checked':'' ?>><label class="form-check-label" for="en_<?= pe($key) ?>">Enable this provider configuration</label></div><button class="btn btn-outline-success w-100">Save <?= pe($label) ?> settings</button></form><?php else: ?><div class="small">Merchant ID: <?= pe($g['merchant_id']??'Not configured') ?><br>Mode: <?= pe($g['mode']??'—') ?></div><?php endif ?></div></div><?php endforeach ?></div><div class="alert alert-warning mt-3"><strong>Before going live:</strong> configure provider checkout and verified server-to-server webhooks. Never trust a browser redirect alone to mark a payment as paid. Keep the encryption key outside the public web directory.</div></section></div></main><script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script><?php if (defined('APP_URL')): ?><script src="<?= htmlspecialchars(rtrim(APP_URL, '/'), ENT_QUOTES, 'UTF-8') ?>/ai/assistant-widget.js" data-endpoint="<?= htmlspecialchars(rtrim(APP_URL, '/'), ENT_QUOTES, 'UTF-8') ?>/ai/assistant.php" defer></script><?php endif; ?>
</body></html>
