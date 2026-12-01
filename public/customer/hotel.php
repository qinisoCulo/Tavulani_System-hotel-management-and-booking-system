<?php
require_once __DIR__ . '/../../app/bootstrap.php';

function detailEscape($value): string
{
    return htmlspecialchars((string) ($value ?? ''), ENT_QUOTES, 'UTF-8');
}

$id = filter_input(INPUT_GET, 'id', FILTER_VALIDATE_INT);
$accommodation = null;
$images = [];
$rooms = [];
$dbError = false;

if ($id && $id > 0) {
    try {
        $stmt = $pdo->prepare("SELECT id, name, accommodation_type, description, email, phone, address_line, city, province, country, postal_code, latitude, longitude, check_in_time, check_out_time, cancellation_policy FROM accommodations WHERE id = :id AND approval_status = 'approved' LIMIT 1");
        $stmt->execute(['id' => $id]);
        $accommodation = $stmt->fetch();

        if ($accommodation) {
            $stmt = $pdo->prepare('SELECT image_path, alt_text, is_cover FROM accommodation_images WHERE accommodation_id = :id ORDER BY is_cover DESC, sort_order ASC, id ASC');
            $stmt->execute(['id' => $id]);
            $images = $stmt->fetchAll();

            $stmt = $pdo->prepare("SELECT id, name, description, max_guests, bed_details, base_price, currency, total_rooms, amenities FROM room_types WHERE accommodation_id = :id AND status = 'active' ORDER BY base_price ASC, name ASC");
            $stmt->execute(['id' => $id]);
            $rooms = $stmt->fetchAll();
        }
    } catch (PDOException $e) {
        error_log('Accommodation details database error: ' . $e->getMessage());
        $dbError = true;
    }
}

$types = [
    'hotel' => 'Hotel', 'bed_and_breakfast' => 'Bed & Breakfast',
    'guesthouse' => 'Guest House', 'lodge' => 'Lodge',
    'self_catering' => 'Self-Catering', 'hostel' => 'Hostel',
    'resort' => 'Resort', 'other' => 'Other Accommodation'
];
$location = $accommodation ? implode(', ', array_filter([
    $accommodation['address_line'], $accommodation['city'],
    $accommodation['province'], $accommodation['country'], $accommodation['postal_code']
])) : '';
$fallback = 'https://images.unsplash.com/photo-1566073771259-6a8506099945?auto=format&fit=crop&w=1400&q=85';
$cover = $fallback;
foreach ($images as $img) {
    if (!empty($img['image_path'])) { $cover = $img['image_path']; break; }
}

// Do not repeat the hero/cover image in the thumbnail gallery.
$galleryImages = array_values(array_filter($images, static function ($img) use ($cover) {
    return !empty($img['image_path']) && $img['image_path'] !== $cover;
}));
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= $accommodation ? detailEscape($accommodation['name']) . ' | StayEase' : 'Property Details | StayEase' ?></title>
<link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
<link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css" rel="stylesheet">
<style>
:root{--primary:#2563eb;--dark:#172033;--muted:#758096;--border:#e8edf5;--bg:#f5f7fb}body{background:var(--bg);color:var(--dark);font-family:"Segoe UI",Arial,sans-serif}.navbar,footer{background:#fff;border-color:var(--border)!important}.navbar{border-bottom:1px solid;padding:15px 0}.brand{display:flex;align-items:center;gap:10px;color:var(--dark);font-size:21px;font-weight:800;text-decoration:none}.brand-icon{width:40px;height:40px;display:grid;place-items:center;color:white;background:var(--primary);border-radius:12px}.nav-link{font-size:13px;font-weight:600;color:#647087}.btn-main{background:var(--primary);border:0;color:#fff;padding:10px 16px;border-radius:8px;font-size:13px;font-weight:700}.btn-main:hover{background:#1d4ed8;color:#fff}.breadcrumb{font-size:12px;margin:24px 0 16px}.property-title{font-size:clamp(26px,4vw,36px);font-weight:800}.muted{color:var(--muted)}.hero{width:100%;height:390px;object-fit:cover;border-radius:16px;background:#e7ebf2}.panel{background:#fff;border:1px solid var(--border);border-radius:14px;padding:24px;margin-top:22px}.section-title{font-size:20px;font-weight:800;margin-bottom:16px}.room-card{height:100%;border:1px solid var(--border);border-radius:12px;padding:20px}.price{font-size:23px;font-weight:800;color:var(--primary)}.room-meta{font-size:12px;color:#647087}.info{display:flex;gap:12px;margin-bottom:17px;font-size:13px}.info i{font-size:18px;color:var(--primary)}.pill{display:inline-block;padding:6px 10px;border-radius:20px;background:#eaf1ff;color:#1d4ed8;font-size:11px;font-weight:800}.thumb{height:95px;width:100%;object-fit:cover;border-radius:9px}.gallery-panel{padding:clamp(18px,3vw,30px);overflow:hidden}.gallery-heading{display:flex;justify-content:space-between;align-items:end;gap:16px;margin-bottom:20px}.gallery-grid{display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:14px}.gallery-item{display:block;position:relative;padding:0;border:0;border-radius:12px;overflow:hidden;background:#e9edf4;aspect-ratio:4/3;cursor:pointer}.gallery-item img{width:100%;height:100%;object-fit:cover;display:block;transition:transform .25s ease}.gallery-item:hover img,.gallery-item:focus-visible img{transform:scale(1.045)}.gallery-item:focus-visible{outline:3px solid var(--primary);outline-offset:3px}.gallery-empty{border:1px dashed #d5dce8;background:#f9fbfe;border-radius:12px;padding:30px 18px;text-align:center;color:var(--muted)}.gallery-empty i{font-size:28px;display:block;margin-bottom:8px;color:#9aa6ba}.gallery-modal-image{max-height:78vh;width:100%;object-fit:contain;background:#101828;border-radius:8px}@media(max-width:767px){.gallery-grid{grid-template-columns:repeat(2,minmax(0,1fr));gap:10px}.gallery-heading{align-items:start;flex-direction:column}}footer{margin-top:45px;padding:24px 0;border-top:1px solid;font-size:12px;color:var(--muted)}@media(max-width:767px){.hero{height:250px}.panel{padding:18px}}
</style></head>
<body>
<nav class="navbar navbar-expand-lg"><div class="container">
<a href="../index.php" class="brand"><span class="brand-icon"><i class="bi bi-buildings"></i></span>StayEase</a>
<button class="navbar-toggler" type="button" data-bs-toggle="collapse" data-bs-target="#nav" aria-label="Toggle navigation"><span class="navbar-toggler-icon"></span></button>
<div class="collapse navbar-collapse" id="nav"><div class="navbar-nav ms-auto align-items-lg-center gap-lg-3">
<a href="../index.php" class="nav-link">Home</a><a href="hotels.php" class="nav-link">Find Accommodation</a>
<?php if (isset($_SESSION['user_id'])): ?><a href="dashboard.php" class="nav-link">My Dashboard</a><a href="../logout.php" class="btn btn-main">Sign Out</a><?php else: ?><a href="../login.php" class="nav-link">Sign In</a><a href="../register.php" class="btn btn-main">Create Account</a><?php endif; ?>
</div></div></div></nav>
<main class="container pb-4"><ol class="breadcrumb"><li class="breadcrumb-item"><a href="../index.php">Home</a></li><li class="breadcrumb-item"><a href="hotels.php">Find Accommodation</a></li><li class="breadcrumb-item active">Property Details</li></ol>
<?php if ($dbError): ?>
<div class="alert alert-danger">We couldn't load this property's details. Please try again later.</div>
<?php elseif (!$accommodation): ?>
<div class="panel text-center py-5"><i class="bi bi-house-exclamation display-4 text-secondary"></i><h1 class="h4 fw-bold mt-3">Accommodation not found</h1><p class="muted">This property may not exist or may not have been approved for public listing.</p><a href="hotels.php" class="btn btn-main">Browse Accommodation</a></div>
<?php else: ?>
<div class="d-flex flex-wrap justify-content-between align-items-start gap-3 mb-3"><div><span class="pill mb-2"><?= detailEscape($types[$accommodation['accommodation_type']] ?? 'Accommodation') ?></span><h1 class="property-title mb-2"><?= detailEscape($accommodation['name']) ?></h1><div class="muted small"><i class="bi bi-geo-alt me-1"></i><?= detailEscape($location ?: 'Location not provided') ?></div></div><a href="hotels.php" class="btn btn-outline-secondary btn-sm"><i class="bi bi-arrow-left me-1"></i>Back to listings</a></div>
<img class="hero" src="<?= detailEscape($cover) ?>" alt="<?= detailEscape($accommodation['name']) ?>" onerror="this.onerror=null;this.src='<?= detailEscape($fallback) ?>'">
<div class="row g-4"><div class="col-lg-8">
<?php if (is_numeric($accommodation['latitude'] ?? null) && is_numeric($accommodation['longitude'] ?? null) && (float)$accommodation['latitude'] >= -90 && (float)$accommodation['latitude'] <= 90 && (float)$accommodation['longitude'] >= -180 && (float)$accommodation['longitude'] <= 180): $mapLat = (float)$accommodation['latitude']; $mapLng = (float)$accommodation['longitude']; $mapDestination = rawurlencode($mapLat . ',' . $mapLng); ?>
<section class="panel"><h2 class="section-title"><i class="bi bi-geo-alt me-2"></i>Location & directions</h2><p class="muted small"><?= detailEscape(implode(', ', array_filter([$accommodation['address_line'] ?? '', $accommodation['city'] ?? '', $accommodation['province'] ?? '', $accommodation['country'] ?? '']))) ?></p><div class="ratio ratio-16x9 rounded overflow-hidden mb-3"><iframe title="Map showing <?= detailEscape($accommodation['name']) ?>" loading="lazy" referrerpolicy="no-referrer-when-downgrade" src="https://maps.google.com/maps?q=<?= $mapDestination ?>&z=15&output=embed" allowfullscreen></iframe></div><a class="btn btn-main" href="https://www.google.com/maps/dir/?api=1&amp;destination=<?= $mapDestination ?>" target="_blank" rel="noopener noreferrer"><i class="bi bi-sign-turn-right me-2"></i>Get directions</a></section>
<?php else: ?><section class="panel"><h2 class="section-title"><i class="bi bi-geo-alt me-2"></i>Location</h2><p class="muted mb-0"><?= detailEscape(implode(', ', array_filter([$accommodation['address_line'] ?? '', $accommodation['city'] ?? '', $accommodation['province'] ?? '', $accommodation['country'] ?? '']))) ?: 'The accommodation has not added its map location yet.' ?></p></section><?php endif; ?>
<section class="panel"><h2 class="section-title">About this property</h2><p class="mb-0" style="line-height:1.8;font-size:14px"><?= nl2br(detailEscape($accommodation['description'] ?: 'More information about this property will be provided by the accommodation owner.')) ?></p></section>
<section class="panel"><div class="d-flex flex-wrap justify-content-between gap-2 mb-3"><h2 class="section-title mb-0">Available room types</h2><span class="muted small"><?= count($rooms) ?> room type<?= count($rooms) === 1 ? '' : 's' ?></span></div>
<?php if (!$rooms): ?><div class="alert alert-light border mb-0">No active room types have been added to this property yet.</div><?php else: ?><div class="row g-3"><?php foreach ($rooms as $room): ?>
<div class="col-md-6"><article class="room-card"><h3 class="h6 fw-bold"><?= detailEscape($room['name']) ?></h3><?php if ($room['description']): ?><p class="muted small"><?= detailEscape($room['description']) ?></p><?php endif; ?>
<div class="room-meta mb-2"><span class="me-3"><i class="bi bi-people me-1"></i>Up to <?= (int)$room['max_guests'] ?> guests</span><?php if ($room['bed_details']): ?><span><i class="bi bi-moon me-1"></i><?= detailEscape($room['bed_details']) ?></span><?php endif; ?></div>
<?php $amenities = json_decode((string)($room['amenities'] ?? ''), true); if (is_array($amenities) && $amenities): ?><div class="d-flex flex-wrap gap-1 mb-3"><?php foreach (array_slice($amenities,0,5) as $amenity): if (is_scalar($amenity)): ?><span class="badge text-bg-light border"><?= detailEscape($amenity) ?></span><?php endif; endforeach; ?></div><?php endif; ?>
<div class="border-top pt-3 mt-3 d-flex justify-content-between align-items-end gap-2"><div><div class="price"><?= detailEscape($room['currency']) ?> <?= number_format((float)$room['base_price'],2) ?></div><div class="muted small">per room, per night</div></div><span class="badge text-bg-light border"><?= (int)$room['total_rooms'] ?> room<?= (int)$room['total_rooms'] === 1 ? '' : 's' ?> listed</span></div></article></div>
<?php endforeach; ?></div><?php endif; ?></section>
</div><aside class="col-lg-4"><section class="panel" id="booking-form"><h2 class="section-title"><i class="bi bi-calendar-check me-2"></i>Book your stay</h2>
<?php if (empty($rooms)): ?><p class="muted small mb-0">This property has no active room types available to book yet.</p><?php else: ?>
<form method="post" action="booking.php">
<input type="hidden" name="accommodation_id" value="<?= (int)$accommodation['id'] ?>">
<div class="mb-3"><label class="form-label small fw-bold" for="room_type_id">Room type</label><select class="form-select" id="room_type_id" name="room_type_id" required><option value="">Choose a room</option><?php foreach ($rooms as $room): ?><option value="<?= (int)$room['id'] ?>"><?= detailEscape($room['name']) ?> — <?= detailEscape($room['currency']) ?> <?= number_format((float)$room['base_price'], 2) ?>/night (max <?= (int)$room['max_guests'] ?>)</option><?php endforeach; ?></select></div>
<div class="row g-3"><div class="col-6"><label class="form-label small fw-bold" for="check_in">Check-in</label><input class="form-control" type="date" id="check_in" name="check_in" min="<?= date('Y-m-d') ?>" required></div><div class="col-6"><label class="form-label small fw-bold" for="check_out">Check-out</label><input class="form-control" type="date" id="check_out" name="check_out" min="<?= date('Y-m-d', strtotime('+1 day')) ?>" required></div>
<div class="col-6"><label class="form-label small fw-bold" for="adults">Adults</label><input class="form-control" type="number" id="adults" name="adults" min="1" max="10" value="2" required></div><div class="col-6"><label class="form-label small fw-bold" for="children">Children</label><input class="form-control" type="number" id="children" name="children" min="0" max="10" value="0" required></div>
<div class="col-6"><label class="form-label small fw-bold" for="room_quantity">Rooms</label><input class="form-control" type="number" id="room_quantity" name="room_quantity" min="1" max="10" value="1" required></div><div class="col-6"><label class="form-label small fw-bold" for="payment_method">Payment</label><select class="form-select" id="payment_method" name="payment_method" required><option value="pay_at_property">Pay at property</option><option value="online">Online payment</option></select></div>
<div class="col-12"><label class="form-label small fw-bold" for="special_requests">Special requests (optional)</label><textarea class="form-control" id="special_requests" name="special_requests" rows="2" maxlength="2000" placeholder="Any requests for your stay"></textarea></div>
<div class="col-12"><button type="submit" class="btn btn-main w-100"><i class="bi bi-calendar-check me-2"></i>Continue with booking</button><p class="muted small mt-2 mb-0">Availability and final price are checked when you submit.</p></div></div></form><?php endif; ?></section>
<section class="panel"><h2 class="section-title">Property information</h2>
<?php if ($accommodation['check_in_time']): ?><div class="info"><i class="bi bi-box-arrow-in-right"></i><div><strong>Check-in</strong><br><span class="muted"><?= detailEscape(substr($accommodation['check_in_time'],0,5)) ?></span></div></div><?php endif; ?>
<?php if ($accommodation['check_out_time']): ?><div class="info"><i class="bi bi-box-arrow-left"></i><div><strong>Check-out</strong><br><span class="muted"><?= detailEscape(substr($accommodation['check_out_time'],0,5)) ?></span></div></div><?php endif; ?>
<?php if ($accommodation['phone']): ?><div class="info"><i class="bi bi-telephone"></i><div><strong>Contact number</strong><br><span class="muted"><?= detailEscape($accommodation['phone']) ?></span></div></div><?php endif; ?>
<?php if ($accommodation['email']): ?><div class="info"><i class="bi bi-envelope"></i><div><strong>Email</strong><br><a href="mailto:<?= detailEscape($accommodation['email']) ?>"><?= detailEscape($accommodation['email']) ?></a></div></div><?php endif; ?>
<?php if ($accommodation['cancellation_policy']): ?><hr><h3 class="h6 fw-bold">Cancellation policy</h3><p class="muted small mb-0"><?= nl2br(detailEscape($accommodation['cancellation_policy'])) ?></p><?php endif; ?></section>
</aside></div>
<section class="panel gallery-panel" aria-labelledby="gallery-title">
  <div class="gallery-heading">
    <div><span class="pill mb-2">Take a closer look</span><h2 class="section-title mb-1" id="gallery-title">Photo gallery</h2><p class="muted small mb-0">Explore more photos of <?= detailEscape($accommodation['name']) ?>.</p></div>
    <span class="badge rounded-pill text-bg-light border"><?= count($galleryImages) ?> additional photo<?= count($galleryImages) === 1 ? '' : 's' ?></span>
  </div>
  <?php if ($galleryImages): ?>
    <div class="gallery-grid">
      <?php foreach ($galleryImages as $index => $img): ?>
        <button type="button" class="gallery-item" data-bs-toggle="modal" data-bs-target="#galleryModal" data-gallery-src="<?= detailEscape($img['image_path']) ?>" data-gallery-alt="<?= detailEscape($img['alt_text'] ?: ($accommodation['name'] . ' photo ' . ($index + 1))) ?>" aria-label="View photo <?= (int)($index + 1) ?>">
          <img src="<?= detailEscape($img['image_path']) ?>" alt="<?= detailEscape($img['alt_text'] ?: ($accommodation['name'] . ' photo ' . ($index + 1))) ?>" loading="lazy" onerror="this.closest('.gallery-item').style.display='none'">
          <span class="visually-hidden">Open photo</span>
        </button>
      <?php endforeach; ?>
    </div>
  <?php else: ?>
    <div class="gallery-empty"><i class="bi bi-images"></i><strong class="d-block text-dark mb-1">More photos coming soon</strong><span class="small">The property cover photo is shown above. Additional gallery photos haven't been added yet.</span></div>
  <?php endif; ?>
</section>
<?php if ($galleryImages): ?>
<div class="modal fade" id="galleryModal" tabindex="-1" aria-labelledby="galleryModalLabel" aria-hidden="true">
  <div class="modal-dialog modal-dialog-centered modal-xl"><div class="modal-content border-0 bg-dark text-white">
    <div class="modal-header border-secondary"><h2 class="modal-title fs-6" id="galleryModalLabel">Property photo</h2><button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button></div>
    <div class="modal-body p-2 p-md-3"><img id="galleryModalImage" class="gallery-modal-image" src="" alt=""></div>
  </div></div>
</div>
<?php endif; ?>
<?php endif; ?></main>
<footer><div class="container d-flex flex-wrap justify-content-between gap-2"><span>&copy; <?= date('Y') ?> StayEase. All rights reserved.</span><span>Find your next stay with confidence.</span></div></footer>
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script><script>
const galleryModal = document.getElementById('galleryModal');
if (galleryModal) {
  galleryModal.addEventListener('show.bs.modal', event => {
    const trigger = event.relatedTarget;
    const image = document.getElementById('galleryModalImage');
    if (!trigger || !image) return;
    image.src = trigger.getAttribute('data-gallery-src') || '';
    image.alt = trigger.getAttribute('data-gallery-alt') || 'Property photo';
  });
  galleryModal.addEventListener('hidden.bs.modal', () => {
    const image = document.getElementById('galleryModalImage');
    if (image) image.src = '';
  });
}
const checkInField = document.getElementById('check_in');
const checkOutField = document.getElementById('check_out');
if (checkInField && checkOutField) {
  checkInField.addEventListener('change', () => {
    if (!checkInField.value) return;
    const d = new Date(checkInField.value + 'T00:00:00'); d.setDate(d.getDate() + 1);
    const min = `${d.getFullYear()}-${String(d.getMonth()+1).padStart(2,'0')}-${String(d.getDate()).padStart(2,'0')}`;
    checkOutField.min = min; if (checkOutField.value && checkOutField.value < min) checkOutField.value = '';
  });
}
</script></body></html>
