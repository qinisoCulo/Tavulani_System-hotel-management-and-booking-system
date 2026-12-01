<?php
declare(strict_types=1);
if (session_status() !== PHP_SESSION_ACTIVE) session_start();
require_once __DIR__ . '/../../app/bootstrap.php';
require_once __DIR__ . '/includes/permissions.php';

if (empty($_SESSION['user_id']) || !in_array($_SESSION['user_role'] ?? '', ['accommodation_owner', 'accommodation_staff'], true)) {
    header('Location: ../customer/login.php');
    exit;
}

$userId = (int) $_SESSION['user_id'];
$userRole = (string) $_SESSION['user_role'];
$propertyId = filter_input(INPUT_GET, 'property_id', FILTER_VALIDATE_INT);
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $propertyId = filter_input(INPUT_POST, 'property_id', FILTER_VALIDATE_INT);
}
if (!$propertyId || $propertyId < 1) {
    http_response_code(400);
    exit('Select a valid accommodation first. Open this page from your accommodation dashboard.');
}

// Property owners and accommodation managers may maintain the public property gallery.
$access = accommodation_require_permission($pdo, $userId, $userRole, (int) $propertyId, 'property.edit');
$canManagePhotos = accommodation_can($access, 'property.edit');

if (empty($_SESSION['accommodation_csrf'])) {
    $_SESSION['accommodation_csrf'] = bin2hex(random_bytes(32));
}
$csrf = (string) $_SESSION['accommodation_csrf'];
$errors = [];
$notice = '';

function photo_h(mixed $value): string {
    return htmlspecialchars((string) ($value ?? ''), ENT_QUOTES, 'UTF-8');
}

/*
 * Dedicated gallery table. This keeps property photos separate from room types and bookings.
 * No existing tables are renamed or modified.
 */
$pdo->exec("CREATE TABLE IF NOT EXISTS accommodation_photos (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    accommodation_id BIGINT UNSIGNED NOT NULL,
    file_path VARCHAR(500) NOT NULL,
    caption VARCHAR(180) NOT NULL DEFAULT '',
    is_cover TINYINT(1) NOT NULL DEFAULT 0,
    sort_order INT NOT NULL DEFAULT 0,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_accommodation_photos_property (accommodation_id),
    KEY idx_accommodation_photos_cover (accommodation_id, is_cover)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

$propertyStmt = $pdo->prepare('SELECT id, name FROM accommodations WHERE id = :id LIMIT 1');
$propertyStmt->execute(['id' => (int) $propertyId]);
$property = $propertyStmt->fetch(PDO::FETCH_ASSOC);
if (!$property) {
    http_response_code(404);
    exit('Accommodation not found.');
}

$uploadRoot = __DIR__ . '/uploads/property_photos';
$propertyUploadDir = $uploadRoot . '/property_' . (int) $propertyId;
$relativeUploadDir = 'uploads/property_photos/property_' . (int) $propertyId;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $token = (string) ($_POST['csrf_token'] ?? '');
    $action = (string) ($_POST['action'] ?? '');
    if (!hash_equals($csrf, $token)) {
        $errors[] = 'Your session token is invalid. Refresh the page and try again.';
    } elseif (!$canManagePhotos) {
        $errors[] = 'You do not have permission to manage property photos.';
    } else {
        try {
            if ($action === 'upload') {
                $caption = trim((string) ($_POST['caption'] ?? ''));
                if (mb_strlen($caption) > 180) $errors[] = 'Captions must be 180 characters or fewer.';
                if (!isset($_FILES['photos']) || !is_array($_FILES['photos']['name'] ?? null)) {
                    $errors[] = 'Choose at least one photo to upload.';
                }
                if (!$errors) {
                    if (!is_dir($propertyUploadDir) && !mkdir($propertyUploadDir, 0755, true) && !is_dir($propertyUploadDir)) {
                        throw new RuntimeException('The photo upload folder could not be created. Check folder permissions.');
                    }
                    $allowedMime = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'];
                    $finfo = new finfo(FILEINFO_MIME_TYPE);
                    $uploadedCount = 0;
                    $names = $_FILES['photos']['name'];
                    $tmpNames = $_FILES['photos']['tmp_name'];
                    $sizes = $_FILES['photos']['size'];
                    $uploadErrors = $_FILES['photos']['error'];
                    $count = count($names);
                    if ($count > 12) $errors[] = 'Upload a maximum of 12 photos at a time.';
                    for ($i = 0; !$errors && $i < min($count, 12); $i++) {
                        if (($uploadErrors[$i] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) continue;
                        if (($uploadErrors[$i] ?? UPLOAD_ERR_OK) !== UPLOAD_ERR_OK) {
                            $errors[] = 'One of the files could not be uploaded. Try again.'; break;
                        }
                        if ((int) $sizes[$i] > 5 * 1024 * 1024) {
                            $errors[] = 'Each photo must be 5 MB or smaller.'; break;
                        }
                        if (!is_uploaded_file($tmpNames[$i])) {
                            $errors[] = 'An uploaded file could not be verified.'; break;
                        }
                        $mime = $finfo->file($tmpNames[$i]);
                        if (!isset($allowedMime[$mime]) || @getimagesize($tmpNames[$i]) === false) {
                            $errors[] = 'Only valid JPG, PNG, and WEBP image files are allowed.'; break;
                        }
                    }
                    if (!$errors) {
                        $pdo->beginTransaction();
                        $existingStmt = $pdo->prepare('SELECT COUNT(*) FROM accommodation_photos WHERE accommodation_id = :id');
                        $existingStmt->execute(['id' => (int) $propertyId]);
                        $existingCount = (int) $existingStmt->fetchColumn();
                        for ($i = 0; $i < min($count, 12); $i++) {
                            if (($uploadErrors[$i] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) continue;
                            $mime = $finfo->file($tmpNames[$i]);
                            $extension = $allowedMime[$mime];
                            $filename = bin2hex(random_bytes(16)) . '.' . $extension;
                            $destination = $propertyUploadDir . '/' . $filename;
                            if (!move_uploaded_file($tmpNames[$i], $destination)) {
                                throw new RuntimeException('A photo could not be saved. Check folder permissions and try again.');
                            }
                            $relativePath = $relativeUploadDir . '/' . $filename;
                            $isCover = ($existingCount === 0 && $uploadedCount === 0) ? 1 : 0;
                            $insert = $pdo->prepare('INSERT INTO accommodation_photos (accommodation_id, file_path, caption, is_cover, sort_order) VALUES (:accommodation_id, :file_path, :caption, :is_cover, :sort_order)');
                            $insert->execute([
                                'accommodation_id' => (int) $propertyId,
                                'file_path' => $relativePath,
                                'caption' => $caption,
                                'is_cover' => $isCover,
                                'sort_order' => $existingCount + $uploadedCount,
                            ]);
                            $uploadedCount++;
                        }
                        $pdo->commit();
                        header('Location: gallery.php?property_id=' . (int) $propertyId . '&message=' . rawurlencode($uploadedCount . ' photo(s) uploaded successfully.'));
                        exit;
                    }
                }
            } elseif ($action === 'cover' || $action === 'delete' || $action === 'caption') {
                $photoId = (int) ($_POST['photo_id'] ?? 0);
                $photoStmt = $pdo->prepare('SELECT id, file_path FROM accommodation_photos WHERE id = :id AND accommodation_id = :accommodation_id LIMIT 1');
                $photoStmt->execute(['id' => $photoId, 'accommodation_id' => (int) $propertyId]);
                $photo = $photoStmt->fetch(PDO::FETCH_ASSOC);
                if (!$photo) {
                    $errors[] = 'That photo was not found for this property.';
                } elseif ($action === 'cover') {
                    $pdo->beginTransaction();
                    $clear = $pdo->prepare('UPDATE accommodation_photos SET is_cover = 0 WHERE accommodation_id = :id');
                    $clear->execute(['id' => (int) $propertyId]);
                    $set = $pdo->prepare('UPDATE accommodation_photos SET is_cover = 1 WHERE id = :photo_id AND accommodation_id = :accommodation_id');
                    $set->execute(['photo_id' => $photoId, 'accommodation_id' => (int) $propertyId]);
                    $pdo->commit();
                    header('Location: gallery.php?property_id=' . (int) $propertyId . '&message=' . rawurlencode('Cover photo updated.'));
                    exit;
                } elseif ($action === 'caption') {
                    $caption = trim((string) ($_POST['caption'] ?? ''));
                    if (mb_strlen($caption) > 180) {
                        $errors[] = 'Captions must be 180 characters or fewer.';
                    } else {
                        $update = $pdo->prepare('UPDATE accommodation_photos SET caption = :caption WHERE id = :id AND accommodation_id = :accommodation_id');
                        $update->execute(['caption' => $caption, 'id' => $photoId, 'accommodation_id' => (int) $propertyId]);
                        header('Location: gallery.php?property_id=' . (int) $propertyId . '&message=' . rawurlencode('Photo caption saved.'));
                        exit;
                    }
                } else {
                    $delete = $pdo->prepare('DELETE FROM accommodation_photos WHERE id = :id AND accommodation_id = :accommodation_id');
                    $delete->execute(['id' => $photoId, 'accommodation_id' => (int) $propertyId]);
                    $fullPath = __DIR__ . '/' . (string) $photo['file_path'];
                    if (is_file($fullPath) && str_starts_with(realpath($fullPath) ?: '', realpath($propertyUploadDir) ?: $propertyUploadDir)) {
                        @unlink($fullPath);
                    }
                    $coverStmt = $pdo->prepare('SELECT id FROM accommodation_photos WHERE accommodation_id = :id ORDER BY sort_order, id LIMIT 1');
                    $coverStmt->execute(['id' => (int) $propertyId]);
                    $firstPhoto = $coverStmt->fetchColumn();
                    if ($firstPhoto) {
                        $set = $pdo->prepare('UPDATE accommodation_photos SET is_cover = CASE WHEN id = :photo_id THEN 1 ELSE 0 END WHERE accommodation_id = :accommodation_id');
                        $set->execute(['photo_id' => (int) $firstPhoto, 'accommodation_id' => (int) $propertyId]);
                    }
                    header('Location: gallery.php?property_id=' . (int) $propertyId . '&message=' . rawurlencode('Photo deleted.'));
                    exit;
                }
            } else {
                $errors[] = 'Unknown photo action.';
            }
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            if (isset($destination) && is_file($destination)) @unlink($destination);
            error_log('Accommodation photo manager: ' . $e->getMessage());
            $errors[] = 'The photo action could not be completed. Check the upload folder permissions and database connection, then try again.';
        }
    }
}

$notice = trim((string) ($_GET['message'] ?? ''));
$list = $pdo->prepare('SELECT id, file_path, caption, is_cover, sort_order, created_at FROM accommodation_photos WHERE accommodation_id = :id ORDER BY is_cover DESC, sort_order ASC, id DESC');
$list->execute(['id' => (int) $propertyId]);
$photos = $list->fetchAll(PDO::FETCH_ASSOC);
$totalPhotos = count($photos);
$coverPhoto = null;
foreach ($photos as $p) if ((int) $p['is_cover'] === 1) { $coverPhoto = $p; break; }
?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<title>Property Photos | Tavulani</title>
<link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
<link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.css" rel="stylesheet">
<style>
:root{--sidebar-width:255px;--page-bg:#f5f7f9;--green:#198754;--green-dark:#146c43}
body{margin:0;background:var(--page-bg);color:#253238;font-family:"Segoe UI",sans-serif}
.sidebar{position:fixed;inset:0 auto 0 0;z-index:1000;width:var(--sidebar-width);padding:25px 16px;color:#fff;background:#153d35;overflow-y:auto}
.brand{display:flex;align-items:center;gap:10px;font-size:21px;font-weight:700;padding:0 12px 25px;color:#fff}
.sidebar-section{padding:12px 12px 7px;color:#a9c6bb;font-size:11px;font-weight:700;letter-spacing:1px;text-transform:uppercase}
.sidebar a{display:flex;gap:12px;align-items:center;padding:11px 14px;margin-bottom:4px;border-radius:8px;border-left:3px solid transparent;color:#e5f2eb;text-decoration:none;font-size:14px;transition:background .15s ease,color .15s ease}
.sidebar a i{font-size:17px}.sidebar a:hover{color:white;background:rgba(255,255,255,.09)}.sidebar a.active{color:white;background:rgba(255,255,255,.13);border-left-color:#63d6a1;font-weight:600}
.main{margin-left:var(--sidebar-width);padding:30px;min-width:0}.panel{background:#fff;border:1px solid #e7ebee;border-radius:13px;box-shadow:0 5px 22px #18253b0a}.muted{color:#738087}.metric{font-size:1.7rem;font-weight:700}.photo-card{height:100%;overflow:hidden}.photo-preview{width:100%;height:210px;object-fit:cover;background:#e9eef0}.cover-ribbon{position:absolute;top:10px;left:10px}.photo-actions{display:flex;flex-wrap:wrap;gap:7px}.upload-drop{border:2px dashed #cbd8d2;border-radius:12px;padding:28px 18px;background:#f9fbfa;text-align:center}
@media(max-width:991px){.sidebar{position:relative;width:100%;max-height:none;padding:18px;display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:3px 8px}.brand,.sidebar-section,.sidebar hr{grid-column:1/-1}.brand{padding-bottom:10px}.sidebar-section{padding-top:8px}.sidebar a{margin-bottom:2px}.main{margin-left:0;padding:18px}}
@media(max-width:575px){.sidebar{grid-template-columns:1fr}.brand,.sidebar-section,.sidebar hr{grid-column:1}.photo-preview{height:190px}}
</style>
</head>
<body>
<aside class="sidebar">
<div class="brand"><i class="bi bi-buildings"></i><span>Tavulani</span></div>
<div class="sidebar-section">Workspace</div>
<a href="dashboard.php?property_id=<?= (int)$propertyId ?>"><i class="bi bi-grid"></i> Dashboard</a>
<a href="accommodations.php?property_id=<?= (int)$propertyId ?>"><i class="bi bi-building"></i> Property Details</a>
<a href="rooms.php?property_id=<?= (int)$propertyId ?>"><i class="bi bi-door-open"></i> Rooms</a>
<a href="availability.php?property_id=<?= (int)$propertyId ?>"><i class="bi bi-calendar-check"></i> Availability</a>
<div class="sidebar-section">Reservations</div>
<a href="bookings.php?property_id=<?= (int)$propertyId ?>"><i class="bi bi-journal-check"></i> Bookings</a>
<a href="payments.php?property_id=<?= (int)$propertyId ?>"><i class="bi bi-credit-card"></i> Payments</a>
<div class="sidebar-section">Business</div>
<a class="active" href="gallery.php?property_id=<?= (int)$propertyId ?>"><i class="bi bi-images"></i> Photos</a>
<a href="staff.php?property_id=<?= (int)$propertyId ?>"><i class="bi bi-people"></i> Staff</a>
<a href="reports.php?property_id=<?= (int)$propertyId ?>"><i class="bi bi-bar-chart"></i> Reports</a>
<div class="sidebar-section">Account</div>
<a href="settings.php?property_id=<?= (int)$propertyId ?>"><i class="bi bi-gear"></i> Settings</a>
<hr class="border-light opacity-25"><a href="../customer/logout.php"><i class="bi bi-box-arrow-right"></i> Sign Out</a>
</aside>
<main class="main">
<div class="d-flex flex-wrap justify-content-between align-items-center gap-3 mb-4"><div><div class="text-secondary small">ACCOMMODATION MANAGEMENT</div><h1 class="h3 fw-bold mb-1">Property photos</h1><div class="muted"><?= photo_h($property['name']) ?> · Upload and organise the images guests see for your property.</div></div><div class="d-flex gap-2 align-items-center"><span class="badge text-bg-light border"><i class="bi bi-images me-1"></i><?= $totalPhotos ?> photos</span><a class="btn btn-outline-success" href="accommodations.php?property_id=<?= (int)$propertyId ?>"><i class="bi bi-building me-1"></i>Property details</a></div></div>
<?php if ($notice !== ''): ?><div class="alert alert-success alert-dismissible fade show" role="alert"><i class="bi bi-check-circle me-2"></i><?= photo_h($notice) ?><button type="button" class="btn-close" data-bs-dismiss="alert"></button></div><?php endif; ?>
<?php foreach ($errors as $error): ?><div class="alert alert-danger"><i class="bi bi-exclamation-triangle me-2"></i><?= photo_h($error) ?></div><?php endforeach; ?>
<div class="row g-3 mb-4"><div class="col-md-4"><div class="panel p-3 h-100"><div class="muted small">Total photos</div><div class="metric"><?= $totalPhotos ?></div><div class="small muted">JPG, PNG and WEBP</div></div></div><div class="col-md-4"><div class="panel p-3 h-100"><div class="muted small">Cover photo</div><div class="fw-bold mt-2"><?= $coverPhoto ? 'Set' : 'Not set' ?></div><div class="small muted"><?= $coverPhoto ? 'This image is marked as the main property image.' : 'The first uploaded photo becomes the cover automatically.' ?></div></div></div><div class="col-md-4"><div class="panel p-3 h-100"><div class="muted small">Upload limit</div><div class="metric">5 MB</div><div class="small muted">Per photo · up to 12 at once</div></div></div></div>
<div class="row g-4 mb-4"><div class="col-xl-8"><div class="panel p-4 h-100"><h2 class="h5 fw-bold mb-1"><i class="bi bi-cloud-arrow-up me-2 text-success"></i>Upload property photos</h2><p class="muted small mb-3">Use clear, high-quality images of the outside, rooms, bathrooms, amenities and shared spaces.</p><form method="post" enctype="multipart/form-data"><input type="hidden" name="csrf_token" value="<?= photo_h($csrf) ?>"><input type="hidden" name="property_id" value="<?= (int)$propertyId ?>"><input type="hidden" name="action" value="upload"><div class="upload-drop mb-3"><i class="bi bi-images fs-1 text-success"></i><div class="fw-semibold mt-2">Choose images from your device</div><div class="small muted mb-3">JPG, PNG or WEBP · Maximum 5 MB each</div><input class="form-control" type="file" name="photos[]" accept="image/jpeg,image/png,image/webp" multiple required><div class="form-text">Select up to 12 photos in one upload.</div></div><label class="form-label" for="caption">Caption (optional)</label><input class="form-control mb-3" id="caption" name="caption" maxlength="180" placeholder="e.g. Pool and garden area"><button class="btn btn-success" type="submit" <?= !$canManagePhotos ? 'disabled' : '' ?>><i class="bi bi-upload me-1"></i>Upload photos</button></form></div></div><div class="col-xl-4"><div class="panel p-4 h-100"><h2 class="h6 fw-bold"><i class="bi bi-lightbulb me-2 text-warning"></i>Photo tips</h2><ul class="small muted ps-3 mb-0"><li class="mb-2">Use landscape photos with good lighting.</li><li class="mb-2">Show the real property and avoid misleading images.</li><li class="mb-2">Choose your strongest overall property image as the cover.</li><li>Only upload photos you have permission to use.</li></ul><hr><div class="small muted"><i class="bi bi-shield-check me-1"></i>Images are stored under this property’s own folder.</div></div></div></div>
<div class="panel"><div class="p-4 border-bottom d-flex flex-wrap justify-content-between align-items-center gap-2"><div><h2 class="h5 fw-bold mb-1">Your photo gallery</h2><div class="small muted">Set a cover photo, update captions or remove old images.</div></div><span class="badge text-bg-light border"><?= $totalPhotos ?> saved</span></div>
<?php if (!$photos): ?><div class="text-center py-5 px-3"><i class="bi bi-image fs-1 text-secondary"></i><h3 class="h5 fw-bold mt-3">No photos uploaded yet</h3><p class="muted mb-0">Upload your first property photo using the form above.</p></div><?php else: ?><div class="p-3 p-md-4"><div class="row g-3"><?php foreach ($photos as $photo): ?><div class="col-sm-6 col-xl-4"><div class="card panel photo-card"><div class="position-relative"><img class="photo-preview" src="<?= photo_h($photo['file_path']) ?>" alt="<?= photo_h($photo['caption'] ?: $property['name'] . ' property photo') ?>" loading="lazy"><?php if ((int)$photo['is_cover'] === 1): ?><span class="badge text-bg-success cover-ribbon"><i class="bi bi-star-fill me-1"></i>Cover photo</span><?php endif; ?></div><div class="card-body"><form method="post" class="mb-3"><input type="hidden" name="csrf_token" value="<?= photo_h($csrf) ?>"><input type="hidden" name="property_id" value="<?= (int)$propertyId ?>"><input type="hidden" name="photo_id" value="<?= (int)$photo['id'] ?>"><input type="hidden" name="action" value="caption"><label class="form-label small" for="caption_<?= (int)$photo['id'] ?>">Caption</label><input class="form-control form-control-sm mb-2" id="caption_<?= (int)$photo['id'] ?>" name="caption" maxlength="180" value="<?= photo_h($photo['caption']) ?>" placeholder="Add a caption"><button class="btn btn-sm btn-outline-secondary" type="submit" <?= !$canManagePhotos ? 'disabled' : '' ?>><i class="bi bi-check2 me-1"></i>Save caption</button></form><div class="photo-actions"><form method="post"><input type="hidden" name="csrf_token" value="<?= photo_h($csrf) ?>"><input type="hidden" name="property_id" value="<?= (int)$propertyId ?>"><input type="hidden" name="photo_id" value="<?= (int)$photo['id'] ?>"><input type="hidden" name="action" value="cover"><button class="btn btn-sm btn-outline-success" type="submit" <?= ((int)$photo['is_cover'] === 1 || !$canManagePhotos) ? 'disabled' : '' ?>><i class="bi bi-star me-1"></i>Make cover</button></form><form method="post" onsubmit="return confirm('Delete this property photo permanently?')"><input type="hidden" name="csrf_token" value="<?= photo_h($csrf) ?>"><input type="hidden" name="property_id" value="<?= (int)$propertyId ?>"><input type="hidden" name="photo_id" value="<?= (int)$photo['id'] ?>"><input type="hidden" name="action" value="delete"><button class="btn btn-sm btn-outline-danger" type="submit" <?= !$canManagePhotos ? 'disabled' : '' ?>><i class="bi bi-trash me-1"></i>Delete</button></form></div></div></div></div><?php endforeach; ?></div></div><?php endif; ?></div>
<div class="small muted mt-4"><i class="bi bi-shield-lock me-1"></i>All uploads and changes are restricted to this accommodation and require server-side permission checks.</div>
</main><script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script><?php if (defined('APP_URL')): ?><script src="<?= htmlspecialchars(rtrim(APP_URL, '/'), ENT_QUOTES, 'UTF-8') ?>/ai/assistant-widget.js" data-endpoint="<?= htmlspecialchars(rtrim(APP_URL, '/'), ENT_QUOTES, 'UTF-8') ?>/ai/assistant.php" defer></script><?php endif; ?>
</body></html>
