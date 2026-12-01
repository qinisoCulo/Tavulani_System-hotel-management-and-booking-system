<?php
declare(strict_types=1);
require_once __DIR__ . '/customer_common.php';

function support_table_exists(PDO $pdo, string $table): bool {
    $stmt = $pdo->prepare('SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = ?');
    $stmt->execute([$table]);
    return (int)$stmt->fetchColumn() > 0;
}
$ready = support_table_exists($pdo, 'support_tickets') && support_table_exists($pdo, 'support_ticket_messages');
$ticketError = '';
if ($ready && $_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $action = (string)($_POST['action'] ?? 'create');
    if ($action === 'create') {
        $subject = trim((string)($_POST['subject'] ?? ''));
        $category = (string)($_POST['category'] ?? 'general');
        $body = trim((string)($_POST['message'] ?? ''));
        $allowed = ['booking','payment','account','property','general'];
        if (mb_strlen($subject) < 5 || mb_strlen($subject) > 160 || mb_strlen($body) < 10 || mb_strlen($body) > 8000 || !in_array($category, $allowed, true)) {
            $ticketError = 'Please provide a subject (5–160 characters) and a message (10–8,000 characters).';
        } else {
            $pdo->beginTransaction();
            try {
                $stmt = $pdo->prepare('INSERT INTO support_tickets (requester_user_id, requester_role, subject, category, priority, status) VALUES (?, ?, ?, ?, ?, ?)');
                $stmt->execute([$customerId, 'customer', $subject, $category, 'normal', 'open']);
                $ticketId = (int)$pdo->lastInsertId();
                $msg = $pdo->prepare('INSERT INTO support_ticket_messages (ticket_id, sender_user_id, sender_role, body, is_internal) VALUES (?, ?, ?, ?, 0)');
                $msg->execute([$ticketId, $customerId, 'customer', $body]);
                $pdo->commit();
                flash('success', 'Support ticket created. Your reference is #' . $ticketId . '.');
                header('Location: support.php'); exit;
            } catch (Throwable $e) {
                if ($pdo->inTransaction()) $pdo->rollBack();
                error_log('Support ticket create failed: ' . $e->getMessage());
                $ticketError = 'We could not create your ticket. Please try again later.';
            }
        }
    } elseif ($action === 'reply') {
        $ticketId = filter_var($_POST['ticket_id'] ?? null, FILTER_VALIDATE_INT);
        $body = trim((string)($_POST['message'] ?? ''));
        if (!$ticketId || mb_strlen($body) < 2 || mb_strlen($body) > 8000) {
            $ticketError = 'Please enter a valid reply.';
        } else {
            $own = $pdo->prepare('SELECT id, status FROM support_tickets WHERE id = ? AND requester_user_id = ? LIMIT 1');
            $own->execute([$ticketId, $customerId]);
            $ticket = $own->fetch(PDO::FETCH_ASSOC);
            if (!$ticket || $ticket['status'] === 'closed') {
                $ticketError = 'This ticket cannot be replied to.';
            } else {
                $stmt = $pdo->prepare('INSERT INTO support_ticket_messages (ticket_id, sender_user_id, sender_role, body, is_internal) VALUES (?, ?, ?, ?, 0)');
                $stmt->execute([$ticketId, $customerId, 'customer', $body]);
                $pdo->prepare("UPDATE support_tickets SET updated_at = CURRENT_TIMESTAMP WHERE id = ?")->execute([$ticketId]);
                flash('success', 'Reply sent.');
                header('Location: support.php?ticket=' . (int)$ticketId); exit;
            }
        }
    }
}
$selectedTicket = null; $messages = []; $tickets = [];
if ($ready) {
    $stmt = $pdo->prepare('SELECT id, subject, category, priority, status, created_at, updated_at FROM support_tickets WHERE requester_user_id = ? ORDER BY updated_at DESC LIMIT 100');
    $stmt->execute([$customerId]); $tickets = $stmt->fetchAll(PDO::FETCH_ASSOC);
    $selectedId = filter_var($_GET['ticket'] ?? null, FILTER_VALIDATE_INT);
    if ($selectedId) {
        $stmt = $pdo->prepare('SELECT * FROM support_tickets WHERE id = ? AND requester_user_id = ? LIMIT 1');
        $stmt->execute([$selectedId, $customerId]); $selectedTicket = $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
        if ($selectedTicket) {
            $stmt = $pdo->prepare('SELECT sender_role, body, created_at FROM support_ticket_messages WHERE ticket_id = ? AND is_internal = 0 ORDER BY created_at ASC, id ASC');
            $stmt->execute([$selectedId]); $messages = $stmt->fetchAll(PDO::FETCH_ASSOC);
        }
    }
}
start_page('Help & Support', 'support.php');
?>
<div class="mb-4"><h1 class="page-title">Help & Support</h1><p class="subtext">Get help with bookings, payments, properties or your account. Keep all replies in one place.</p></div>
<?php if ($ticketError !== ''): ?><div class="alert alert-danger"><?= ch($ticketError) ?></div><?php endif; ?>
<?php if (!$ready): ?><div class="alert alert-warning">Support tickets are prepared but not enabled yet. Import <code>database/migrations/002_platform_features.sql</code> into your Tavulani database, then refresh this page.</div><?php else: ?>
<div class="row g-4"><div class="col-lg-5"><section class="panel mb-4"><h5 class="fw-bold mb-3">Create a support ticket</h5><form method="post"><input type="hidden" name="csrf_token" value="<?= ch(csrf()) ?>"><input type="hidden" name="action" value="create"><label class="form-label">Subject</label><input class="form-control mb-3" name="subject" maxlength="160" required minlength="5"><label class="form-label">Category</label><select class="form-select mb-3" name="category"><option value="general">General</option><option value="booking">Booking</option><option value="payment">Payment</option><option value="account">Account</option><option value="property">Accommodation</option></select><label class="form-label">How can we help?</label><textarea class="form-control mb-3" name="message" rows="5" minlength="10" maxlength="8000" required></textarea><button class="btn btn-primary w-100">Submit ticket</button></form></section><section class="panel"><h5 class="fw-bold mb-3">Your tickets</h5><?php if (!$tickets): ?><p class="text-secondary mb-0">You have not opened a ticket yet.</p><?php else: ?><div class="list-group list-group-flush"><?php foreach ($tickets as $t): ?><a class="list-group-item list-group-item-action px-0 <?= $selectedTicket && (int)$selectedTicket['id']===(int)$t['id']?'active':'' ?>" href="support.php?ticket=<?= (int)$t['id'] ?>"><div class="d-flex justify-content-between gap-2"><strong>#<?= (int)$t['id'] ?> · <?= ch($t['subject']) ?></strong><span class="badge text-bg-secondary"><?= ch($t['status']) ?></span></div><small><?= ch($t['category']) ?> · Updated <?= ch($t['updated_at']) ?></small></a><?php endforeach; ?></div><?php endif; ?></section></div>
<div class="col-lg-7"><section class="panel"><h5 class="fw-bold mb-3"><?= $selectedTicket ? 'Ticket #' . (int)$selectedTicket['id'] . ': ' . ch($selectedTicket['subject']) : 'Support conversation' ?></h5><?php if (!$selectedTicket): ?><div class="empty"><i class="bi bi-chat-square-text"></i><h5>Select a ticket</h5><p>Choose a ticket from the list to view the conversation.</p></div><?php else: ?><div class="mb-3"><span class="badge text-bg-light border">Status: <?= ch($selectedTicket['status']) ?></span> <span class="badge text-bg-light border">Priority: <?= ch($selectedTicket['priority']) ?></span></div><div class="d-grid gap-3 mb-4"><?php foreach ($messages as $m): ?><div class="border rounded-3 p-3"><div class="d-flex justify-content-between"><strong><?= ch(ucwords(str_replace('_',' ',$m['sender_role']))) ?></strong><small class="text-secondary"><?= ch($m['created_at']) ?></small></div><div class="mt-2" style="white-space:pre-wrap"><?= ch($m['body']) ?></div></div><?php endforeach; ?></div><?php if ($selectedTicket['status'] !== 'closed'): ?><form method="post"><input type="hidden" name="csrf_token" value="<?= ch(csrf()) ?>"><input type="hidden" name="action" value="reply"><input type="hidden" name="ticket_id" value="<?= (int)$selectedTicket['id'] ?>"><label class="form-label">Reply</label><textarea class="form-control mb-3" name="message" rows="4" required minlength="2" maxlength="8000"></textarea><button class="btn btn-primary">Send reply</button></form><?php else: ?><div class="alert alert-secondary mb-0">This ticket is closed.</div><?php endif; ?><?php endif; ?></section></div></div><?php endif; ?>
<?php end_page(); ?>
