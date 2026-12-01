<?php
require_once __DIR__ . '/_admin.php';
sa_render_header('Audit Logs','audit');
?>
<div class="mb-4"><div class="sa-title">Audit logs</div><div class="sa-subtitle">Review existing recorded administrative/system events.</div></div>
<div class="sa-card p-3"><div class="sa-section-title p-2">Audit log records</div><?php sa_render_table($pdo,'audit_logs',250);?></div>
<div class="small text-secondary mt-3">This page displays existing logs only. New admin actions are not automatically written to audit_logs until the table's exact schema is wired in.</div>
<?php sa_render_footer(); ?>
