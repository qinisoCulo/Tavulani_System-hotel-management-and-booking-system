<?php
declare(strict_types=1);

if (session_status() !== PHP_SESSION_ACTIVE) {
    session_start();
}

header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');
header('Expires: 0');

require_once __DIR__.'/../../app/bootstrap.php';

if (
    empty($_SESSION['user_id']) ||
    ($_SESSION['user_role'] ?? '') !== 'customer'
) {
    header('Location: /hotel-booking/public/customer/login.php');
    exit;
}

$customerId = (int) $_SESSION['user_id'];
$customerId=(int)$_SESSION['user_id'];
function ch($v):string{return htmlspecialchars((string)($v??''),ENT_QUOTES,'UTF-8');}
function cmoney($v,$c='ZAR'):string{return ch($c?:'ZAR').' '.number_format((float)$v,2);}
function csrf():string{if(empty($_SESSION['customer_csrf']))$_SESSION['customer_csrf']=bin2hex(random_bytes(32));return $_SESSION['customer_csrf'];}
function verify_csrf():void{if(!hash_equals((string)($_SESSION['customer_csrf']??''),(string)($_POST['csrf_token']??''))){http_response_code(419);exit('Form expired. Refresh and try again.');}}
function flash(string $type,string $msg):void{$_SESSION['customer_flash']=['type'=>$type,'message'=>$msg];}
function start_page(string $title,string $active=''):void{
$first=explode(' ',trim((string)($_SESSION['user_name']??'Customer')))[0]?:'Customer';
$nav=[['Dashboard','dashboard.php','speedometer2'],['Find Accommodation','hotels.php','search'],['My Bookings','bookings.php','calendar2-week'],['Saved Stays','saved-stays.php','heart'],['Payments','payments.php','credit-card'],['My Reviews','reviews.php','star'],['My Profile','profile.php','person'],['Notifications','notifications.php','bell'],['Help & Support','support.php','question-circle'],['Settings','settings.php','gear']];

?>
<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title><?=ch($title)?> | Tavulani</title>
<link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet"><link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.css" rel="stylesheet">
<style>:root{--p:#2563eb;--line:#e7ebf2}*{box-sizing:border-box}body{margin:0;background:#f5f7fb;font-family:Segoe UI,Arial,sans-serif;color:#172033}.sidebar{position:fixed;inset:0 auto 0 0;width:250px;background:#fff;border-right:1px solid var(--line);padding:24px 16px;overflow:auto;z-index:5}.brand{font-size:23px;font-weight:800;color:var(--p);padding:0 12px 24px}.brand span{color:#172033}.sidebar a{display:flex;gap:12px;padding:11px 12px;margin:3px 0;border-radius:10px;color:#5d687b;text-decoration:none;font-weight:600;font-size:14px}.sidebar a:hover,.sidebar a.active{background:#edf3ff;color:var(--p)}.main{margin-left:250px;min-height:100vh}.topbar{height:76px;background:#fff;border-bottom:1px solid var(--line);display:flex;align-items:center;justify-content:space-between;padding:0 30px}.content{padding:28px;max-width:1500px;margin:auto}.page-title{font-size:25px;font-weight:800;margin:0}.subtext{color:#697386;font-size:14px;margin-top:6px}.panel{background:#fff;border:1px solid var(--line);border-radius:16px;padding:22px;box-shadow:0 5px 20px #1f2d4b09}.table{vertical-align:middle}.table thead th{font-size:12px;text-transform:uppercase;color:#7d8798;white-space:nowrap}.status{display:inline-block;border-radius:30px;padding:6px 10px;font-size:12px;font-weight:700;background:#eef2f7;color:#5b6575;text-transform:capitalize}.status-confirmed,.status-paid,.status-published{background:#dcfce7;color:#166534}.status-pending,.status-awaiting_payment{background:#fef3c7;color:#92400e}.status-cancelled,.status-failed,.status-rejected,.status-hidden{background:#fee2e2;color:#991b1b}.form-control,.form-select{padding:10px 12px}.form-label{font-size:13px;font-weight:700}.empty{text-align:center;padding:42px 15px;color:#697386}.empty i{font-size:35px;color:#a8b4c8}.empty h5{color:#172033;margin-top:12px}@media(max-width:900px){.sidebar{transform:translateX(-100%)}.sidebar.show{transform:translateX(0)}.main{margin-left:0}.topbar{padding:0 16px}.content{padding:18px}}</style></head><body>
<aside class="sidebar" id="side"><div class="brand"><i class="bi bi-buildings-fill me-2"></i>Tavulani</div><div class="small text-secondary px-3 mb-2">CUSTOMER MENU</div>
<?php foreach($nav as $n):?><a class="<?= $active===$n[1]?'active':''?>" href="<?=ch($n[1])?>"><i class="bi bi-<?=ch($n[2])?>"></i><?=ch($n[0])?></a><?php endforeach?><hr><a href="../customer/logout.php"><i class="bi bi-box-arrow-right"></i>Sign Out</a></aside>
<div class="main"><header class="topbar"><div class="d-flex align-items-center gap-3"><button class="btn btn-light d-lg-none" onclick="document.getElementById('side').classList.toggle('show')"><i class="bi bi-list"></i></button><div><strong><?=ch($title)?></strong><div class="small text-secondary"><?=date('l, d F Y')?></div></div></div><span class="rounded-circle bg-primary text-white d-inline-flex align-items-center justify-content-center" style="width:38px;height:38px;font-weight:700"><?=ch(strtoupper(substr($first,0,1)))?></span></header><main class="content">
<?php if(!empty($_SESSION['customer_flash'])){$f=$_SESSION['customer_flash'];unset($_SESSION['customer_flash']);?><div class="alert alert-<?=ch($f['type'])?> alert-dismissible fade show"><?=ch($f['message'])?><button class="btn-close" data-bs-dismiss="alert"></button></div><?php }?>
<?php }
function end_page():void{?></main></div><script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script><script src="<?=ch(rtrim(APP_URL,'/'))?>/ai/assistant-widget.js" data-endpoint="<?=ch(rtrim(APP_URL,'/'))?>/ai/assistant.php" defer></script></body></html><?php } ?>
