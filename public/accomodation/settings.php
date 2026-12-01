<?php
/**
 * Tavulani Accommodation Settings
 * Place at public/accomodation/settings.php
 */
if (session_status() !== PHP_SESSION_ACTIVE) session_start();
require_once dirname(__DIR__, 2) . '/app/bootstrap.php';
require_once __DIR__ . '/includes/permissions.php';

if (!isset($pdo) || !($pdo instanceof PDO)) {
    http_response_code(500);
    exit('Database connection is not available. Check app/bootstrap.php.');
}

$userId = (int)($_SESSION['user_id'] ?? 0);
$userRole = (string)($_SESSION['user_role'] ?? '');
if ($userId < 1) { header('Location: ../customer/login.php'); exit; }
if (!in_array($userRole, ['accommodation_owner', 'accommodation_staff'], true)) {
    http_response_code(403); exit('You do not have permission to access accommodation settings.');
}

if (empty($_SESSION['settings_csrf'])) $_SESSION['settings_csrf'] = bin2hex(random_bytes(32));
$csrf = $_SESSION['settings_csrf'];
$flash = '';
$flashType = 'success';

// Load properties the current user owns or is actively assigned to.
$propertyStmt = $pdo->prepare("SELECT DISTINCT a.* FROM accommodations a
    LEFT JOIN accommodation_staff s ON s.accommodation_id = a.id AND s.user_id = ? AND s.status = 'active'
    WHERE a.owner_user_id = ? OR s.user_id = ? ORDER BY a.name ASC");
$propertyStmt->execute([$userId, $userId, $userId]);
$properties = $propertyStmt->fetchAll(PDO::FETCH_ASSOC);
if (!$properties) { http_response_code(403); exit('No accommodation properties are assigned to your account.'); }

$propertyId = (int)($_GET['property_id'] ?? $_POST['property_id'] ?? $properties[0]['id']);
$property = null;
foreach ($properties as $candidate) if ((int)$candidate['id'] === $propertyId) { $property = $candidate; break; }
if (!$property) { http_response_code(403); exit('You cannot manage settings for this accommodation.'); }

// Use the project's permission helper for every settings request.
accommodation_require_permission($pdo, $userId, $userRole, $propertyId, 'settings.manage');

$columnInfo = [];
try {
    $desc = $pdo->query('DESCRIBE `accommodations`')->fetchAll(PDO::FETCH_ASSOC);
    foreach ($desc as $column) $columnInfo[$column['Field']] = $column;
} catch (Throwable $e) {
    http_response_code(500); exit('Unable to load accommodation settings fields.');
}

// Only edit known, ordinary property details when those columns exist in this installation.
$fieldGroups = [
    'Property information' => [
        'name' => ['label' => 'Property name', 'type' => 'text', 'maxlength' => 180],
        'description' => ['label' => 'Description', 'type' => 'textarea', 'maxlength' => 5000],
        'property_type' => ['label' => 'Property type', 'type' => 'text', 'maxlength' => 100],
    ],
    'Contact details' => [
        'email' => ['label' => 'Contact email', 'type' => 'email', 'maxlength' => 190],
        'phone' => ['label' => 'Contact phone', 'type' => 'text', 'maxlength' => 40],
        'website' => ['label' => 'Website', 'type' => 'url', 'maxlength' => 255],
    ],
    'Location' => [
        'address' => ['label' => 'Street address', 'type' => 'text', 'maxlength' => 255],
        'address_line_2' => ['label' => 'Address line 2', 'type' => 'text', 'maxlength' => 255],
        'city' => ['label' => 'City / town', 'type' => 'text', 'maxlength' => 120],
        'province' => ['label' => 'Province', 'type' => 'text', 'maxlength' => 120],
        'postal_code' => ['label' => 'Postal code', 'type' => 'text', 'maxlength' => 30],
        'country' => ['label' => 'Country', 'type' => 'text', 'maxlength' => 120],
    ],
];
$editable = [];
foreach ($fieldGroups as $group => $fields) foreach ($fields as $key => $meta) if (isset($columnInfo[$key])) $editable[$key] = $meta + ['group' => $group];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $submittedToken = (string)($_POST['csrf_token'] ?? '');
    if (!hash_equals($csrf, $submittedToken)) {
        $flash = 'Your session token expired. Refresh the page and try again.'; $flashType = 'danger';
    } else {
        $updates = [];
        foreach ($editable as $field => $meta) {
            if (!array_key_exists($field, $_POST)) continue;
            $value = trim((string)$_POST[$field]);
            if (mb_strlen($value) > (int)$meta['maxlength']) {
                $flash = $meta['label'] . ' is too long.'; $flashType = 'danger'; break;
            }
            if ($value !== '' && $meta['type'] === 'email' && !filter_var($value, FILTER_VALIDATE_EMAIL)) {
                $flash = 'Enter a valid contact email address.'; $flashType = 'danger'; break;
            }
            if ($value !== '' && $meta['type'] === 'url' && !filter_var($value, FILTER_VALIDATE_URL)) {
                $flash = 'Enter a valid website URL, including https://.'; $flashType = 'danger'; break;
            }
            if ($field === 'name' && $value === '') {
                $flash = 'Property name cannot be empty.'; $flashType = 'danger'; break;
            }
            $updates[$field] = $value === '' ? null : $value;
        }
        if ($flash === '' && !$updates) {
            $flash = 'There are no editable property details available in this database schema.'; $flashType = 'warning';
        } elseif ($flash === '') {
            try {
                $setParts = [];
                $values = [];
                foreach ($updates as $field => $value) {
                    $setParts[] = '`' . str_replace('`', '``', $field) . '` = ?';
                    $values[] = $value;
                }
                $values[] = $propertyId;
                // Ownership/assignment was verified above; constrain owner updates to their own property.
                if ($userRole === 'accommodation_owner') {
                    $values[] = $userId;
                    $sql = 'UPDATE `accommodations` SET ' . implode(', ', $setParts) . ' WHERE `id` = ? AND `owner_user_id` = ?';
                } else {
                    $sql = 'UPDATE `accommodations` SET ' . implode(', ', $setParts) . ' WHERE `id` = ?';
                }
                $stmt = $pdo->prepare($sql);
                $stmt->execute($values);
                if ($stmt->rowCount() === 0) {
                    // MySQL reports zero when values did not change; confirm the property still exists.
                    $check = $pdo->prepare('SELECT `id` FROM `accommodations` WHERE `id` = ?');
                    $check->execute([$propertyId]);
                    if (!$check->fetchColumn()) throw new RuntimeException('Property could not be found.');
                }
                $flash = 'Accommodation settings saved successfully.';
                $flashType = 'success';
                $propertyStmt->execute([$userId, $userId, $userId]);
                $properties = $propertyStmt->fetchAll(PDO::FETCH_ASSOC);
                foreach ($properties as $candidate) if ((int)$candidate['id'] === $propertyId) { $property = $candidate; break; }
            } catch (Throwable $e) {
                $flash = 'Could not save settings. Please check the entered values and try again.';
                $flashType = 'danger';
            }
        }
    }
}

function settings_h($value): string { return htmlspecialchars((string)($value ?? ''), ENT_QUOTES, 'UTF-8'); }
$displayName = trim((string)($property['name'] ?? 'Accommodation')) ?: 'Accommodation';
?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<title>Settings | Tavulani</title>
<link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
<link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.css" rel="stylesheet">
<style>
:root{--green:#198754;--green-dark:#146c43;--ink:#17212b;--muted:#718096;--line:#e8edf0;--page:#f5f7f8}
*{box-sizing:border-box}body{margin:0;background:var(--page);font-family:Segoe UI,Arial,sans-serif;color:var(--ink)}.sidebar{width:260px;position:fixed;inset:0 auto 0 0;background:linear-gradient(160deg,#198754,#146c43 62%,#6f4e37);color:#fff;padding:24px 15px;overflow-y:auto;z-index:1040}.brand{font-size:22px;font-weight:800;padding:0 12px 25px;letter-spacing:.2px}.brand small{display:block;font-size:11px;letter-spacing:2px;opacity:.7;font-weight:500}.nav-caption{padding:14px 12px 7px;font-size:10px;text-transform:uppercase;letter-spacing:1.5px;opacity:.65}.side-link{display:flex;align-items:center;gap:12px;padding:11px 12px;margin:3px 0;border-radius:10px;color:rgba(255,255,255,.86);text-decoration:none;font-size:13.5px}.side-link i{font-size:17px;width:20px}.side-link:hover,.side-link.active{background:rgba(255,255,255,.17);color:#fff}.main{margin-left:260px;padding:30px;max-width:1600px}.topline{display:flex;justify-content:space-between;align-items:center;gap:16px;margin-bottom:25px}.eyebrow{font-size:11px;text-transform:uppercase;letter-spacing:1.5px;color:var(--green);font-weight:700}.page-title{font-size:28px;font-weight:750;margin:4px 0}.muted{color:var(--muted);font-size:13px}.panel{background:#fff;border:1px solid var(--line);border-radius:15px;padding:24px;margin-bottom:20px;box-shadow:0 4px 16px rgba(20,40,50,.025)}.panel-title{font-size:16px;font-weight:750;margin-bottom:4px}.panel-desc{font-size:12.5px;color:var(--muted);margin-bottom:20px}.form-label{font-size:12px;font-weight:700;color:#45515c}.form-control,.form-select{border-color:#dfe6e9;border-radius:9px;padding:10px 12px;font-size:13px}.form-control:focus,.form-select:focus{border-color:#58a982;box-shadow:0 0 0 .2rem rgba(25,135,84,.1)}.btn-success{background:var(--green);border-color:var(--green);border-radius:9px;padding:10px 16px;font-weight:650;font-size:13px}.mobile-toggle{display:none}.property-select{min-width:230px}@media(max-width:900px){.sidebar{transform:translateX(-100%);transition:transform .2s}.sidebar.show{transform:translateX(0)}.main{margin-left:0;padding:20px 14px}.mobile-toggle{display:inline-flex}.topline{align-items:flex-start;flex-wrap:wrap}.property-select{min-width:0;width:100%}}
</style>
</head>
<body>
<aside class="sidebar" id="sidebar">
 <div class="brand"><i class="bi bi-buildings me-2"></i>Tavulani<small>ACCOMMODATION PORTAL</small></div>
 <div class="nav-caption">Workspace</div>
 <a class="side-link" href="dashboard.php"><i class="bi bi-grid-1x2"></i>Dashboard</a>
 <a class="side-link" href="property.php"><i class="bi bi-house-door"></i>Property Details</a>
 <a class="side-link" href="rooms.php"><i class="bi bi-door-open"></i>Rooms &amp; Room Types</a>
 <a class="side-link" href="availability.php"><i class="bi bi-calendar-week"></i>Availability Calendar</a>
 <a class="side-link" href="bookings.php"><i class="bi bi-journal-check"></i>Manage Bookings</a>
 <a class="side-link" href="payments.php"><i class="bi bi-credit-card"></i>Payments &amp; Revenue</a>
 <a class="side-link" href="gallery.php"><i class="bi bi-images"></i>Property Photos</a>
 <a class="side-link" href="staff.php"><i class="bi bi-people"></i>Staff Management</a>
 <a class="side-link" href="reports.php"><i class="bi bi-graph-up-arrow"></i>Reports</a>
 <div class="nav-caption">Configuration</div>
 <a class="side-link active" href="settings.php"><i class="bi bi-gear"></i>Settings</a>
 <a class="side-link" href="../logout.php"><i class="bi bi-box-arrow-left"></i>Sign Out</a>
</aside>
<main class="main">
 <div class="topline">
  <div class="d-flex align-items-start gap-3">
   <button class="btn btn-outline-secondary mobile-toggle" type="button" onclick="document.getElementById('sidebar').classList.toggle('show')"><i class="bi bi-list"></i></button>
   <div><div class="eyebrow">Workspace configuration</div><h1 class="page-title">Settings</h1><div class="muted">Manage your accommodation's profile and contact information.</div></div>
  </div>
  <form method="get" class="property-select"><label for="property_id" class="form-label mb-1">Accommodation</label><select class="form-select" name="property_id" id="property_id" onchange="this.form.submit()">
   <?php foreach ($properties as $p): ?><option value="<?= (int)$p['id'] ?>" <?= (int)$p['id']===$propertyId?'selected':'' ?>><?= settings_h($p['name'] ?? ('Accommodation #'.$p['id'])) ?></option><?php endforeach; ?>
  </select></form>
 </div>
 <?php if ($flash !== ''): ?><div class="alert alert-<?= settings_h($flashType) ?> alert-dismissible fade show" role="alert"><?= settings_h($flash) ?><button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button></div><?php endif; ?>
 <div class="panel">
  <div class="d-flex align-items-start gap-3"><div class="rounded-3 d-flex align-items-center justify-content-center" style="width:45px;height:45px;background:#e8f5ee;color:#198754;font-size:21px"><i class="bi bi-building-gear"></i></div><div><div class="panel-title"><?= settings_h($displayName) ?></div><div class="panel-desc mb-0">Update the information guests and your team use to identify and contact this property. Only fields supported by your current database are shown.</div></div></div>
 </div>
 <form method="post" action="settings.php?property_id=<?= $propertyId ?>">
  <input type="hidden" name="csrf_token" value="<?= settings_h($csrf) ?>"><input type="hidden" name="property_id" value="<?= $propertyId ?>">
  <?php $shown = 0; foreach ($fieldGroups as $groupName => $fields): $available = array_filter($fields, fn($meta,$key)=>isset($editable[$key]), ARRAY_FILTER_USE_BOTH); if (!$available) continue; $shown++; ?>
  <section class="panel">
   <div class="panel-title"><?= settings_h($groupName) ?></div><div class="panel-desc">Keep these details accurate and up to date.</div>
   <div class="row g-3">
    <?php foreach ($available as $field => $meta): $value = $property[$field] ?? ''; ?>
     <div class="col-md-<?= $meta['type']==='textarea'?'12':'6' ?>">
      <label class="form-label" for="field_<?= settings_h($field) ?>"><?= settings_h($meta['label']) ?></label>
      <?php if ($meta['type']==='textarea'): ?><textarea class="form-control" id="field_<?= settings_h($field) ?>" name="<?= settings_h($field) ?>" rows="4" maxlength="<?= (int)$meta['maxlength'] ?>"><?= settings_h($value) ?></textarea>
      <?php else: ?><input class="form-control" id="field_<?= settings_h($field) ?>" name="<?= settings_h($field) ?>" type="<?= settings_h($meta['type']) ?>" maxlength="<?= (int)$meta['maxlength'] ?>" value="<?= settings_h($value) ?>" <?= $field==='name'?'required':'' ?>><?php endif; ?>
     </div>
    <?php endforeach; ?>
   </div>
  </section>
  <?php endforeach; ?>
  <?php if ($shown === 0): ?><div class="panel"><div class="text-muted">No supported editable property fields were found in the accommodations table. No database changes are required; share your table structure so this page can be matched to your schema.</div></div><?php else: ?>
   <div class="d-flex justify-content-end gap-2 mb-5"><a class="btn btn-light border" href="settings.php?property_id=<?= $propertyId ?>">Cancel</a><button class="btn btn-success" type="submit"><i class="bi bi-check2-circle me-2"></i>Save settings</button></div>
  <?php endif; ?>
 </form>
 <div class="muted text-center pb-3">Tavulani Accommodation Management</div>
</main>
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
<?php if (defined('APP_URL')): ?><script src="<?= htmlspecialchars(rtrim(APP_URL, '/'), ENT_QUOTES, 'UTF-8') ?>/ai/assistant-widget.js" data-endpoint="<?= htmlspecialchars(rtrim(APP_URL, '/'), ENT_QUOTES, 'UTF-8') ?>/ai/assistant.php" defer></script><?php endif; ?>
</body></html>
