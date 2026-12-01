<?php
declare(strict_types=1);
if(session_status()!==PHP_SESSION_ACTIVE)session_start();
require_once __DIR__.'/../../app/bootstrap.php';
require_once __DIR__.'/includes/permissions.php';
function paymentActionRedirect(string $type,string $message,int $propertyId): void{$_SESSION['payment_flash']=['type'=>$type,'message'=>$message];header('Location: payments.php?property_id='.max(0,$propertyId));exit;}
function paymentEncrypt(string $plain):string{$key=defined('PAYMENT_ENCRYPTION_KEY')?(string)PAYMENT_ENCRYPTION_KEY:(string)(getenv('PAYMENT_ENCRYPTION_KEY')?:'');if(strlen($key)<32)throw new RuntimeException('Set PAYMENT_ENCRYPTION_KEY to a secret value of at least 32 characters in your server environment or private configuration.');$iv=random_bytes(12);$tag='';$cipher=openssl_encrypt($plain,'aes-256-gcm',hash('sha256',$key,true),OPENSSL_RAW_DATA,$iv,$tag);if($cipher===false)throw new RuntimeException('Could not encrypt sensitive payment configuration.');return base64_encode($iv.$tag.$cipher);}
if(empty($_SESSION['user_id'])||!in_array($_SESSION['user_role']??'', ['accommodation_owner','accommodation_staff'],true)){header('Location: ../customer/login.php');exit;}
if($_SERVER['REQUEST_METHOD']!=='POST') {header('Location: payments.php');exit;}
$userId=(int)$_SESSION['user_id'];$userRole=(string)$_SESSION['user_role'];$propertyId=(int)($_POST['property_id']??0);$token=(string)($_POST['csrf_token']??'');$sessionToken=(string)($_SESSION['accommodation_csrf']??'');
if($token===''||$sessionToken===''||!hash_equals($sessionToken,$token))paymentActionRedirect('danger','Your session expired. Refresh the page and try again.',$propertyId);
if($propertyId<1)paymentActionRedirect('danger','Invalid accommodation selected.',$propertyId);
try{
 $access=accommodation_require_permission($pdo,$userId,$userRole,$propertyId,'payments.manage');
 $action=(string)($_POST['action']??'');
 if($action==='save_bank'){
  $holder=trim((string)($_POST['account_holder']??''));$bank=trim((string)($_POST['bank_name']??''));$type=(string)($_POST['account_type']??'');$branch=trim((string)($_POST['branch_code']??''));$account=trim((string)($_POST['account_number']??''));
  if($holder===''||$bank===''||!in_array($type,['Cheque','Savings','Transmission','Business'],true))paymentActionRedirect('warning','Complete the account holder, bank name and account type.',$propertyId);
  if(strlen($holder)>160||strlen($bank)>120||strlen($branch)>20||strlen($account)>40)paymentActionRedirect('warning','One or more bank fields are too long.',$propertyId);
  $old=$pdo->prepare('SELECT account_number_enc,branch_code_enc FROM accommodation_payment_settings WHERE accommodation_id=?');$old->execute([$propertyId]);$existing=$old->fetch(PDO::FETCH_ASSOC)?:[];
  if($account==='')$accountEnc=$existing['account_number_enc']??null;else $accountEnc=paymentEncrypt($account);
  if($branch==='')$branchEnc=$existing['branch_code_enc']??null;else $branchEnc=paymentEncrypt($branch);
  if(!$accountEnc)paymentActionRedirect('warning','Enter an account number.',$propertyId);
  $s=$pdo->prepare("INSERT INTO accommodation_payment_settings (accommodation_id,account_holder,bank_name,account_type,account_number_enc,branch_code_enc,updated_by) VALUES (:aid,:holder,:bank,:type,:account,:branch,:uid) ON DUPLICATE KEY UPDATE account_holder=VALUES(account_holder),bank_name=VALUES(bank_name),account_type=VALUES(account_type),account_number_enc=VALUES(account_number_enc),branch_code_enc=VALUES(branch_code_enc),updated_by=VALUES(updated_by),updated_at=CURRENT_TIMESTAMP");$s->execute(['aid'=>$propertyId,'holder'=>$holder,'bank'=>$bank,'type'=>$type,'account'=>$accountEnc,'branch'=>$branchEnc,'uid'=>$userId]);
  paymentActionRedirect('success','Payout bank details saved securely. This does not automatically connect the bank or initiate payouts.',$propertyId);
 }
 if($action==='save_gateway'){
  $provider=(string)($_POST['provider']??'');$allowed=['payfast'=>'PayFast','yoco'=>'Yoco','peach_payments'=>'Peach Payments'];if(!isset($allowed[$provider]))paymentActionRedirect('warning','Unsupported payment provider.',$propertyId);
  $merchant=trim((string)($_POST['merchant_id']??''));$public=trim((string)($_POST['public_key']??''));$secret=trim((string)($_POST['secret_key']??''));$mode=(string)($_POST['mode']??'sandbox');$enabled=isset($_POST['enabled'])?1:0;
  if(!in_array($mode,['sandbox','live'],true)||strlen($merchant)>190||strlen($public)>500||strlen($secret)>4000)paymentActionRedirect('warning','Check the gateway fields and try again.',$propertyId);
  $old=$pdo->prepare('SELECT secret_enc FROM accommodation_payment_gateways WHERE accommodation_id=? AND provider=?');$old->execute([$propertyId,$provider]);$existing=$old->fetch(PDO::FETCH_ASSOC)?:[];
  if($secret==='')$secretEnc=$existing['secret_enc']??null;else $secretEnc=paymentEncrypt($secret);
  if($enabled===1&&($merchant===''||!$secretEnc))paymentActionRedirect('warning','To enable this provider, supply its merchant/account ID and secret key.',$propertyId);
  $s=$pdo->prepare("INSERT INTO accommodation_payment_gateways (accommodation_id,provider,merchant_id,public_key,secret_enc,mode,enabled,updated_by) VALUES (:aid,:provider,:merchant,:public,:secret,:mode,:enabled,:uid) ON DUPLICATE KEY UPDATE merchant_id=VALUES(merchant_id),public_key=VALUES(public_key),secret_enc=VALUES(secret_enc),mode=VALUES(mode),enabled=VALUES(enabled),updated_by=VALUES(updated_by),updated_at=CURRENT_TIMESTAMP");$s->execute(['aid'=>$propertyId,'provider'=>$provider,'merchant'=>$merchant?:null,'public'=>$public?:null,'secret'=>$secretEnc,'mode'=>$mode,'enabled'=>$enabled,'uid'=>$userId]);
  paymentActionRedirect('success',$allowed[$provider].' configuration saved. Checkout is not live until provider API checkout and webhook verification are implemented and tested.',$propertyId);
 }
 paymentActionRedirect('warning','Unknown payment action.',$propertyId);
}catch(Throwable $e){error_log('Accommodation payment settings failed: '.$e->getMessage());paymentActionRedirect('danger',str_contains($e->getMessage(),'PAYMENT_ENCRYPTION_KEY')?$e->getMessage():'Could not save payment settings. Check the PHP error log and database setup.',$propertyId);}
