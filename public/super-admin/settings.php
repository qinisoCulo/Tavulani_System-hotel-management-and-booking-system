<?php
require_once __DIR__ . '/_admin.php';
$tables=sa_tables($pdo);
sa_render_header('System Settings','settings');
?>
<div class="mb-4"><div class="sa-title">System settings</div><div class="sa-subtitle">Platform diagnostics and configuration overview.</div></div>
<div class="sa-card p-4 mb-3"><div class="sa-section-title mb-3">Application</div><div class="row g-3"><div class="col-12 col-md-4"><div class="small text-secondary">Application</div><div class="fw-semibold">Tavulani</div></div><div class="col-12 col-md-4"><div class="small text-secondary">PHP version</div><div class="fw-semibold"><?=sa_h(PHP_VERSION)?></div></div><div class="col-12 col-md-4"><div class="small text-secondary">Database</div><div class="fw-semibold"><?=sa_h(sa_db_name($pdo))?></div></div></div></div>
<div class="sa-card p-4"><div class="sa-section-title mb-3">Database tables detected</div><div class="d-flex flex-wrap gap-2"><?php foreach($tables as $table):?><span class="badge text-bg-light border p-2"><?=sa_h($table)?></span><?php endforeach;?></div></div>
<div class="alert alert-warning mt-3 mb-0">Sensitive settings such as payment keys, SMTP credentials and global configuration are not editable here yet. We should connect those controls to your existing configuration approach instead of storing secrets in a new table without review.</div>
<?php sa_render_footer(); ?>
