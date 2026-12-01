<?php
declare(strict_types=1);
if (session_status() !== PHP_SESSION_ACTIVE) session_start();
require_once __DIR__ . '/../../app/bootstrap.php';
if (empty($_SESSION['user_id']) || ($_SESSION['user_role'] ?? '') !== 'customer') { header('Location: login.php'); exit; }
if ($_SERVER['REQUEST_METHOD'] !== 'POST') { http_response_code(405); header('Allow: POST'); exit('Method not allowed.'); }
$token=(string)($_POST['csrf_token']??'');if(!hash_equals((string)($_SESSION['customer_csrf']??''),$token)){http_response_code(419);exit('Form expired. Refresh and try again.');}
$accommodationId=filter_var($_POST['accommodation_id']??null,FILTER_VALIDATE_INT);$returnTo=(string)($_POST['return_to']??'hotels.php');if(!in_array($returnTo,['hotels.php','saved-stays.php'],true)&&!preg_match('/^hotel\.php\?id=\d+$/',$returnTo))$returnTo='hotels.php';
if(!$accommodationId||$accommodationId<1){http_response_code(400);exit('Invalid accommodation.');}
$exists=$pdo->prepare("SELECT id FROM accommodations WHERE id=? AND approval_status='approved' LIMIT 1");$exists->execute([$accommodationId]);if(!$exists->fetchColumn()){http_response_code(404);exit('Accommodation not found.');}
$table=$pdo->prepare("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name='saved_accommodations'");$table->execute();if(!(int)$table->fetchColumn()){http_response_code(503);exit('Saved stays are not enabled yet. Import database/migrations/002_platform_features.sql after backing up your database.');}
$userId=(int)$_SESSION['user_id'];$check=$pdo->prepare('SELECT id FROM saved_accommodations WHERE user_id=? AND accommodation_id=? LIMIT 1');$check->execute([$userId,$accommodationId]);$saved=$check->fetchColumn();if($saved){$stmt=$pdo->prepare('DELETE FROM saved_accommodations WHERE user_id=? AND accommodation_id=?');$stmt->execute([$userId,$accommodationId]);$_SESSION['customer_flash']=['type'=>'success','message'=>'Accommodation removed from saved stays.'];}else{$stmt=$pdo->prepare('INSERT IGNORE INTO saved_accommodations (user_id,accommodation_id) VALUES (?,?)');$stmt->execute([$userId,$accommodationId]);$_SESSION['customer_flash']=['type'=>'success','message'=>'Accommodation saved to your list.'];}
header('Location: '.$returnTo);exit;
