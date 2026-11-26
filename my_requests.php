<?php
require __DIR__ . '/db.php';

$user = require_login();
$pdo  = db();
$me   = (int)$user['user_id'];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    if (($_POST['action'] ?? '') === 'withdraw') {
        $reqId = (int)($_POST['request_id'] ?? 0);
        $stmt  = $pdo->prepare(
            "UPDATE Roommate_Requests
                SET status = 'Withdrawn', responded_at = NOW()
              WHERE request_id = ? AND seeker_id = ? AND status = 'Pending'"
        );
        $stmt->execute([$reqId, $me]);
        flash($stmt->rowCount() ? 'success' : 'error', $stmt->rowCount() ? 'Request withdrawn.' : 'Could not withdraw request.');
    }
    redirect('my_requests.php');
}

// Active & past leases for this seeker
$lStmt = $pdo->prepare(
    'SELECT l.*, r.room_id, r.room_label, r.room_type, p.property_id, p.title AS property_title,
            p.locality, p.city, u.full_name AS host_name
       FROM Leases l
       JOIN Rooms r      ON r.room_id     = l.room_id
       JOIN Properties p ON p.property_id = r.property_id
       JOIN Users u      ON u.user_id     = p.host_id
      WHERE l.tenant_id = ?
      ORDER BY FIELD(l.lease_status, "Active", "Ended", "Cancelled"), l.created_at DESC'
);
$lStmt->execute([$me]);
$leases = $lStmt->fetchAll();

// All roommate requests sent by this seeker
$rStmt = $pdo->prepare(
    'SELECT rq.*, r.room_label, r.monthly_rent, p.title AS property_title, p.locality, p.city, u.full_name AS host_name
       FROM Roommate_Requests rq
       JOIN Rooms r      ON r.room_id     = rq.room_id
       JOIN Properties p ON p.property_id = r.property_id
       JOIN Users u      ON u.user_id     = p.host_id
      WHERE rq.seeker_id = ?
      ORDER BY rq.created_at DESC'
);
$rStmt->execute([$me]);
$requests = $rStmt->fetchAll();

$pageTitle = 'My Requests';
require __DIR__ . '/header.php';
?>
<section class="hero">
    <div>
        <h1>My Requests &amp; Leases</h1>
        <p class="muted"><?= count($requests) ?> request(s) · <?= count(array_filter($leases, fn($l) => $l['lease_status'] === 'Active')) ?> active lease(s)</p>
    </div>
    <a href="index.php" class="btn btn-ghost btn-sm">Browse rooms</a>
</section>

<section class="card">
    <h2>My Leases</h2>
    <?php if (!$leases): ?>
        <p class="muted">You do not have any leases yet. Once a host accepts your request, your active lease appears here.</p>
    <?php else: ?>
        <div class="grid">
            <?php foreach ($leases as $l): ?>
            <article class="card" style="margin-bottom:0;background:var(--surface-2);">
                <div class="room-head">
                    <span class="tag <?= $l['lease_status'] === 'Active' ? 'tag-open' : 'tag-inactive' ?>"><?= e($l['lease_status']) ?></span>
                    <span class="price"><?= money($l['monthly_rent']) ?><small>/mo</small></span>
                </div>
                <h3><a href="room.php?id=<?= (int)$l['room_id'] ?>"><?= e($l['room_label']) ?></a></h3>
                <p class="muted small"><?= e($l['property_title']) ?> · <?= e($l['locality']) ?>, <?= e($l['city']) ?></p>
                <p class="small">Host: <strong><?= e($l['host_name']) ?></strong></p>
                <p class="muted small"><?= e($l['start_date']) ?> → <?= e($l['end_date'] ?? 'open') ?></p>
                <?php if ($l['lease_status'] === 'Active'): ?>
                    <a href="expenses.php?property_id=<?= (int)$l['property_id'] ?>" class="btn btn-sm btn-block" style="margin-top:8px;">Open Splitwise / Bills</a>
                <?php endif; ?>
            </article>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>
</section>

<section class="card">
    <h2>Roommate Requests</h2>
    <?php if (!$requests): ?>
        <div class="empty">
            <p>You haven't requested any rooms yet.</p>
            <a href="index.php" class="btn btn-sm">Browse open rooms</a>
        </div>
    <?php else: ?>
    <div class="table-wrap">
        <table>
            <thead>
                <tr><th>Room</th><th>Host</th><th>Rent</th><th>Move-in</th><th>Message</th><th>Status</th><th></th></tr>
            </thead>
            <tbody>
            <?php foreach ($requests as $rq): ?>
                <tr>
                    <td>
                        <a href="room.php?id=<?= (int)$rq['room_id'] ?>"><strong><?= e($rq['room_label']) ?></strong></a><br>
                        <small class="muted"><?= e($rq['property_title']) ?> · <?= e($rq['locality']) ?>, <?= e($rq['city']) ?></small>
                    </td>
                    <td><?= e($rq['host_name']) ?></td>
                    <td><?= money($rq['monthly_rent']) ?>/mo</td>
                    <td><?= e($rq['move_in_date'] ?? '—') ?></td>
                    <td class="msg">
                        <?= e($rq['message'] ?: '—') ?>
                        <?php if (!empty($rq['reject_reason'])): ?>
                            <br><small class="muted">Reason: <?= e($rq['reject_reason']) ?></small>
                        <?php endif; ?>
                    </td>
                    <td><span class="tag tag-<?= strtolower(e($rq['status'])) ?>"><?= e($rq['status']) ?></span></td>
                    <td class="actions">
                        <?php if ($rq['status'] === 'Pending'): ?>
                        <form method="post" data-confirm="Withdraw your request for <?= e($rq['room_label']) ?>?">
                            <?= csrf_field() ?>
                            <input type="hidden" name="request_id" value="<?= (int)$rq['request_id'] ?>">
                            <button name="action" value="withdraw" class="btn btn-sm btn-danger">Withdraw</button>
                        </form>
                        <?php endif; ?>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
    <?php endif; ?>
</section>
<?php require __DIR__ . '/footer.php'; ?>
