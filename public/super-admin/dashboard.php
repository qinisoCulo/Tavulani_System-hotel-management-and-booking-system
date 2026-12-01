<?php
require_once __DIR__ . '/_admin.php';

$stats = [
 ['label'=>'Registered users','value'=>sa_count($pdo,'users'),'icon'=>'bi-people','hint'=>'All user accounts'],
 ['label'=>'Accommodation businesses','value'=>sa_count($pdo,'accommodations'),'icon'=>'bi-buildings','hint'=>'Properties on the platform'],
 ['label'=>'Bookings','value'=>sa_count($pdo,'bookings'),'icon'=>'bi-calendar-check','hint'=>'All booking records'],
 ['label'=>'Payment records','value'=>sa_count($pdo,'payments'),'icon'=>'bi-wallet2','hint'=>'Recorded payments'],
];
$userStatus = sa_pick_column($pdo,'users',['status','account_status']);
$accomStatus = sa_pick_column($pdo,'accommodations',['status','approval_status']);
$bookingStatus = sa_pick_column($pdo,'bookings',['status','booking_status']);
$paymentStatus = sa_pick_column($pdo,'payments',['status','payment_status']);
$revenue = sa_money_total($pdo,'payments');
sa_render_header('Dashboard','dashboard');
?>
<div class="d-flex flex-wrap justify-content-between align-items-end gap-3 mb-4"><div><div class="sa-title">Platform overview</div><div class="sa-subtitle">A live snapshot based on your existing database records.</div></div><span class="badge text-bg-primary px-3 py-2"><i class="bi bi-shield-lock me-1"></i> Super Admin</span></div>
<div class="row g-3 mb-4">
<?php foreach($stats as $stat): ?><div class="col-12 col-sm-6 col-xl-3"><div class="sa-card sa-stat h-100"><div class="d-flex justify-content-between align-items-start"><div><div class="sa-stat-label"><?= sa_h($stat['label']) ?></div><div class="sa-stat-value"><?= number_format((int)$stat['value']) ?></div></div><div class="sa-stat-icon"><i class="bi <?= sa_h($stat['icon']) ?>"></i></div></div><div class="small text-secondary mt-3"><?= sa_h($stat['hint']) ?></div></div></div><?php endforeach; ?>
</div>
<div class="row g-3 mb-4">
<div class="col-12 col-lg-4"><div class="sa-card p-4 h-100"><div class="sa-section-title mb-3">Payment totals</div><div class="sa-stat-value fs-3"><?= $revenue === null ? 'Not available' : 'R ' . number_format($revenue,2) ?></div><div class="small text-secondary mt-2">Sum of the available payment amount field. This is not necessarily verified revenue or net earnings.</div></div></div>
<div class="col-12 col-lg-8"><div class="sa-card p-4 h-100"><div class="sa-section-title mb-3">Quick links</div><div class="row g-2">
<?php foreach([['accommodations.php','Manage properties','bi-buildings'],['users.php','Manage users','bi-people'],['payments.php','Review payments','bi-wallet2'],['reports.php','View reports','bi-bar-chart'],['audit-logs.php','Audit logs','bi-shield-check'],['settings.php','System settings','bi-gear']] as $link): ?><div class="col-6 col-md-4"><a href="<?= sa_h($link[0]) ?>" class="btn btn-light border w-100 py-3 text-start"><i class="bi <?= sa_h($link[2]) ?> me-2 text-primary"></i><span class="small fw-semibold"><?= sa_h($link[1]) ?></span></a></div><?php endforeach; ?>
</div></div></div>
</div>
<div class="row g-3">
<div class="col-12 col-xl-6"><div class="sa-card p-3"><div class="sa-section-title p-2">Recent bookings</div><?php sa_render_table($pdo,'bookings',8); ?></div></div>
<div class="col-12 col-xl-6"><div class="sa-card p-3"><div class="sa-section-title p-2">Recent platform users</div><?php sa_render_table($pdo,'users',8); ?></div></div>
</div>
<?php sa_render_footer(); ?>
