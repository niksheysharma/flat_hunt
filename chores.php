<?php
require __DIR__ . '/db.php';

$user = require_login();
$pdo  = db();
$me   = (int)$user['user_id'];

// Properties where current user is Host OR has an Active lease
$pStmt = $pdo->prepare(
    "SELECT DISTINCT p.property_id, p.title, p.city,
            IF(p.host_id = ?, 'Host', 'Tenant') AS my_role
       FROM Properties p
       LEFT JOIN Rooms r  ON r.property_id = p.property_id
       LEFT JOIN Leases l ON l.room_id = r.room_id AND l.tenant_id = ? AND l.lease_status = 'Active'
      WHERE p.host_id = ? OR l.lease_id IS NOT NULL
      ORDER BY p.property_id ASC"
);
$pStmt->execute([$me, $me, $me]);
$myProperties = $pStmt->fetchAll();

$selectedPid = (int)($_GET['property_id'] ?? $_POST['property_id'] ?? ($myProperties[0]['property_id'] ?? 0));
$validPids   = array_map('intval', array_column($myProperties, 'property_id'));
if ($selectedPid && !in_array($selectedPid, $validPids, true)) {
    $selectedPid = $validPids[0] ?? 0;
}

$members = [];
if ($selectedPid > 0) {
    $mStmt = $pdo->prepare(
        'SELECT user_id, full_name FROM v_flatmate_net_balances WHERE property_id = ? ORDER BY user_id ASC'
    );
    $mStmt->execute([$selectedPid]);
    $members = $mStmt->fetchAll();
}
$memberIds = array_map(fn($m) => (int)$m['user_id'], $members);

$frequencies = ['Daily', 'Every 3 Days', 'Weekly'];

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $selectedPid > 0) {
    verify_csrf();
    $action = $_POST['action'] ?? '';

    try {
        if ($action === 'create_chore') {
            $title   = trim($_POST['title'] ?? '');
            $freq    = $_POST['frequency'] ?? 'Weekly';
            $assign  = (int)($_POST['assigned_user_id'] ?? $me);
            $dueDate = $_POST['due_date'] ?? date('Y-m-d');

            if ($title === '' || !in_array($freq, $frequencies, true) || !in_array($assign, $memberIds, true)) {
                throw new RuntimeException('Please provide a valid chore title, frequency, and flatmate.');
            }

            $pdo->prepare(
                "INSERT INTO chores (property_id, title, frequency, assigned_user_id, due_date, status)
                 VALUES (?, ?, ?, ?, ?, 'Pending')"
            )->execute([$selectedPid, $title, $freq, $assign, $dueDate]);
            flash('success', "Chore \"{$title}\" added.");
        } elseif ($action === 'complete_and_rotate') {
            $choreId = (int)($_POST['chore_id'] ?? 0);

            $pdo->beginTransaction();
            $cStmt = $pdo->prepare(
                'SELECT * FROM chores WHERE chore_id = ? AND property_id = ? FOR UPDATE'
            );
            $cStmt->execute([$choreId, $selectedPid]);
            $chore = $cStmt->fetch();

            if (!$chore) {
                throw new RuntimeException('Chore not found.');
            }

            // 1. Mark Completed -> fires trg_chores_after_update (inserts chore_logs + Listing_Audit_Log)
            $pdo->prepare(
                "UPDATE chores SET status = 'Completed', last_completed_at = NOW() WHERE chore_id = ?"
            )->execute([$choreId]);

            // 2. Rotate to next active flatmate & advance due_date
            $curUid  = (int)$chore['assigned_user_id'];
            $curIdx  = array_search($curUid, $memberIds, true);
            $nextIdx = ($curIdx === false || !$memberIds) ? 0 : (($curIdx + 1) % count($memberIds));
            $nextUid = $memberIds[$nextIdx] ?? $curUid;

            $days = match ($chore['frequency']) {
                'Daily'        => 1,
                'Every 3 Days' => 3,
                default        => 7,
            };
            $baseDate = max($chore['due_date'], date('Y-m-d'));
            $nextDue  = date('Y-m-d', strtotime($baseDate . " +{$days} days"));

            $pdo->prepare(
                "UPDATE chores
                    SET assigned_user_id = ?, due_date = ?, status = 'Pending'
                  WHERE chore_id = ?"
            )->execute([$nextUid, $nextDue, $choreId]);

            $pdo->commit();

            $nextName = 'next flatmate';
            foreach ($members as $m) {
                if ((int)$m['user_id'] === $nextUid) {
                    $nextName = $m['full_name'];
                    break;
                }
            }
            flash('success', "Marked \"{$chore['title']}\" done! Rotated to {$nextName} (due {$nextDue}).");
        }
    } catch (Throwable $ex) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        $msg = $ex instanceof PDOException ? db_error_message($ex) : $ex->getMessage();
        flash('error', $msg);
    }

    redirect('chores.php?property_id=' . $selectedPid);
}

$chores = [];
$choreLogs = [];
if ($selectedPid > 0) {
    $chStmt = $pdo->prepare(
        'SELECT c.*, u.full_name AS assigned_name
           FROM chores c
           JOIN Users u ON u.user_id = c.assigned_user_id
          WHERE c.property_id = ?
          ORDER BY c.due_date ASC, c.chore_id ASC'
    );
    $chStmt->execute([$selectedPid]);
    $chores = $chStmt->fetchAll();

    $lgStmt = $pdo->prepare(
        'SELECT cl.*, c.title AS chore_title, c.frequency, u.full_name AS completed_by_name
           FROM chore_logs cl
           JOIN chores c ON c.chore_id = cl.chore_id
           JOIN Users u  ON u.user_id  = cl.completed_by_user_id
          WHERE c.property_id = ?
          ORDER BY cl.completed_at DESC, cl.log_id DESC
          LIMIT 15'
    );
    $lgStmt->execute([$selectedPid]);
    $choreLogs = $lgStmt->fetchAll();

    $fairStmt = $pdo->prepare(
        'SELECT u.full_name, COUNT(cl.log_id) AS done_count
           FROM chore_logs cl
           JOIN chores c ON c.chore_id = cl.chore_id
           JOIN Users u  ON u.user_id  = cl.completed_by_user_id
          WHERE c.property_id = ?
          GROUP BY u.user_id, u.full_name
          ORDER BY done_count DESC, u.full_name ASC'
    );
    $fairStmt->execute([$selectedPid]);
    $fairness = $fairStmt->fetchAll();
}

$pageTitle = 'Chores & Roster';
require __DIR__ . '/header.php';
?>
<section class="hero">
    <div>
        <h1>Chores &amp; Grocery Rotation</h1>
        <p class="muted">Fair round-robin duties with automatic completion logging via SQL trigger</p>
    </div>
    <?php if ($myProperties): ?>
    <form method="get" class="inline-form">
        <select name="property_id" onchange="this.form.submit()" aria-label="Select property">
            <?php foreach ($myProperties as $p): ?>
                <option value="<?= (int)$p['property_id'] ?>" <?= (int)$p['property_id'] === $selectedPid ? 'selected' : '' ?>>
                    <?= e($p['title']) ?> (<?= e($p['city']) ?> · <?= e($p['my_role']) ?>)
                </option>
            <?php endforeach; ?>
        </select>
    </form>
    <?php endif; ?>
</section>

<?php if (!$myProperties): ?>
    <div class="empty">
        <p>You are not a host or active tenant on any property yet.</p>
        <a href="index.php" class="btn btn-sm">Browse rooms</a>
    </div>
<?php else: ?>

<div class="grid-2-cols">
    <!-- ============ Active Duties ============ -->
    <section class="card">
        <h2>Active Duties</h2>
        <?php if (!$chores): ?>
            <p class="muted">No chores scheduled yet. Create one on the right.</p>
        <?php else: ?>
            <div class="chore-grid">
                <?php foreach ($chores as $ch):
                    $isOverdue = $ch['due_date'] < date('Y-m-d');
                ?>
                <div class="chore-card">
                    <div class="chore-head">
                        <strong><?= e($ch['title']) ?></strong>
                        <span class="freq-pill"><?= e($ch['frequency']) ?></span>
                    </div>
                    <div class="small muted">
                        Assigned to: <strong style="color:var(--text);"><?= e($ch['assigned_name']) ?></strong>
                    </div>
                    <div class="small">
                        Due: <span class="<?= $isOverdue ? 'tag tag-pending' : 'muted' ?>"><?= e(date('d M Y', strtotime($ch['due_date']))) ?></span>
                    </div>
                    <form method="post" style="margin-top:auto;">
                        <?= csrf_field() ?>
                        <input type="hidden" name="property_id" value="<?= $selectedPid ?>">
                        <input type="hidden" name="chore_id" value="<?= (int)$ch['chore_id'] ?>">
                        <button name="action" value="complete_and_rotate" class="btn btn-sm btn-block">Mark Done &amp; Rotate</button>
                    </form>
                </div>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>
    </section>

    <!-- ============ Create Chore Form ============ -->
    <section class="card">
        <h2>Create Chore</h2>
        <form method="post" data-validate novalidate>
            <?= csrf_field() ?>
            <input type="hidden" name="property_id" value="<?= $selectedPid ?>">
            <label>Duty / Grocery Title
                <input name="title" required maxlength="100" placeholder="e.g. 20L Water Can Refill">
            </label>
            <div class="grid-2">
                <label>Frequency
                    <select name="frequency">
                        <?php foreach ($frequencies as $f): ?>
                            <option value="<?= e($f) ?>"><?= e($f) ?></option>
                        <?php endforeach; ?>
                    </select>
                </label>
                <label>First Due Date
                    <input type="date" name="due_date" required value="<?= date('Y-m-d') ?>">
                </label>
            </div>
            <label>Assign First To
                <select name="assigned_user_id">
                    <?php foreach ($members as $m): ?>
                        <option value="<?= (int)$m['user_id'] ?>" <?= (int)$m['user_id'] === $me ? 'selected' : '' ?>>
                            <?= e($m['full_name']) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </label>
            <button name="action" value="create_chore" class="btn btn-block">Add Chore</button>
        </form>
    </section>
</div>

<!-- ============ Recent Chore Completion Log ============ -->
<section class="card">
    <div class="room-head" style="margin-bottom:14px;">
        <div>
            <h2 style="margin-bottom:2px;">Recent Chore Completion Log</h2>
            <p class="muted small" style="margin-bottom:0;">Accountability history across flatmates</p>
        </div>
        <?php if (!empty($fairness)): ?>
            <div class="fairness-pills">
                <?php foreach ($fairness as $fn): ?>
                    <span class="tag tag-open"><?= e(explode(' ', $fn['full_name'])[0]) ?>: <?= (int)$fn['done_count'] ?> done</span>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>
    </div>
    <?php if (!$choreLogs): ?>
        <p class="muted">No chores completed yet. Click "Mark Done &amp; Rotate" on any duty above.</p>
    <?php else: ?>
    <div class="table-wrap">
        <table>
            <thead>
                <tr>
                    <th>Chore</th>
                    <th>Frequency</th>
                    <th>Completed By</th>
                    <th style="text-align:right;">Completed At</th>
                </tr>
            </thead>
            <tbody>
            <?php foreach ($choreLogs as $lg):
                $parts    = preg_split('/\s+/', trim($lg['completed_by_name']));
                $initials = strtoupper(substr($parts[0] ?? '', 0, 1) . substr($parts[1] ?? '', 0, 1));
            ?>
                <tr>
                    <td>
                        <span class="done-dot" aria-hidden="true">✓</span>
                        <strong><?= e($lg['chore_title']) ?></strong>
                    </td>
                    <td><span class="freq-pill"><?= e($lg['frequency']) ?></span></td>
                    <td>
                        <span class="avatar-mini"><?= e($initials) ?></span>
                        <?= e($lg['completed_by_name']) ?>
                    </td>
                    <td class="muted" style="text-align:right;white-space:nowrap;">
                        <?= e(date('d M, g:i A', strtotime($lg['completed_at']))) ?>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
    <?php endif; ?>
</section>

<?php endif; ?>
<?php require __DIR__ . '/footer.php'; ?>
