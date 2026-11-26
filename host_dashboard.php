<?php
require __DIR__ . '/db.php';
require __DIR__ . '/compat.php';

$user = require_login();
$pdo  = db();
$me   = (int)$user['user_id'];

/** Ensure a room belongs to the current host. */
function owns_room(PDO $pdo, int $roomId, int $hostId): bool
{
    $s = $pdo->prepare('SELECT 1 FROM Rooms r JOIN Properties p ON p.property_id = r.property_id WHERE r.room_id = ? AND p.host_id = ?');
    $s->execute([$roomId, $hostId]);
    return (bool)$s->fetchColumn();
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $action = $_POST['action'] ?? '';

    try {
        switch ($action) {

        // ---------- List a property ----------
        case 'add_property':
            $title    = trim($_POST['title'] ?? '');
            $address  = trim($_POST['address_line'] ?? '');
            $locality = trim($_POST['locality'] ?? '');
            $city     = trim($_POST['city'] ?? '');
            $type     = $_POST['property_type'] ?? 'Apartment';
            if ($title === '' || $address === '' || $locality === '' || $city === ''
                || !in_array($type, ['Apartment', 'House', 'PG'], true)) {
                flash('error', 'All property fields are required.');
                break;
            }
            $pdo->beginTransaction();
            $pdo->prepare('INSERT INTO Properties (host_id, title, address_line, locality, city, property_type) VALUES (?,?,?,?,?,?)')
                ->execute([$me, $title, $address, $locality, $city, $type]);
            $pid = (int)$pdo->lastInsertId();
            $ins = $pdo->prepare('INSERT INTO Property_Amenities (property_id, amenity_id) VALUES (?, ?)');
            foreach (array_unique(array_map('intval', $_POST['amenities'] ?? [])) as $aid) {
                $ins->execute([$pid, $aid]);
            }
            if ($user['role'] === 'seeker') {
                $pdo->prepare("UPDATE Users SET role = 'both' WHERE user_id = ?")->execute([$me]);
            }
            $pdo->commit();
            flash('success', 'Property listed. Now add a room to it.');
            break;

        // ---------- List a room ----------
        case 'add_room':
            $pid   = (int)($_POST['property_id'] ?? 0);
            $own   = $pdo->prepare('SELECT 1 FROM Properties WHERE property_id = ? AND host_id = ?');
            $own->execute([$pid, $me]);
            $rent  = (float)($_POST['monthly_rent'] ?? 0);
            $slots = (int)($_POST['total_slots'] ?? 1);
            if (!$own->fetchColumn() || trim($_POST['room_label'] ?? '') === '' || $rent <= 0 || $slots < 1 || empty($_POST['available_from'])) {
                flash('error', 'Check the room fields (label, rent > 0, slots ≥ 1, date).');
                break;
            }
            $pdo->prepare('INSERT INTO Rooms
                (property_id, room_label, room_type, monthly_rent, deposit, total_slots, available_slots, available_from,
                 gender_pref, smoking_allowed, pets_allowed, food_pref, description)
                VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?)')
                ->execute([
                    $pid, trim($_POST['room_label']), $_POST['room_type'] ?? 'Private', $rent,
                    (float)($_POST['deposit'] ?? 0), $slots, $slots, $_POST['available_from'],
                    $_POST['gender_pref'] ?? 'Any', isset($_POST['smoking_allowed']) ? 1 : 0,
                    isset($_POST['pets_allowed']) ? 1 : 0, $_POST['food_pref'] ?? 'Any',
                    trim($_POST['description'] ?? '') ?: null,
                ]);
            flash('success', 'Room listed.');
            break;

        // ---------- Edit rent / status (fires audit trigger) ----------
        case 'update_room':
            $rid    = (int)($_POST['room_id'] ?? 0);
            $rent   = (float)($_POST['monthly_rent'] ?? 0);
            $status = $_POST['status'] ?? '';
            if (!owns_room($pdo, $rid, $me) || $rent <= 0 || !in_array($status, ['Open', 'Full', 'Inactive'], true)) {
                flash('error', 'Invalid room update.');
                break;
            }
            $pdo->prepare('UPDATE Rooms SET monthly_rent = ?, status = ? WHERE room_id = ?')->execute([$rent, $status, $rid]);
            flash('success', 'Room updated.');
            break;

        // ---------- Accept request: transaction ----------
        case 'accept_request':
            $reqId = (int)($_POST['request_id'] ?? 0);

            $pdo->beginTransaction();   // = START TRANSACTION
            $s = $pdo->prepare(
                'SELECT rq.request_id, rq.seeker_id, rq.status, rq.move_in_date,
                        r.room_id, r.monthly_rent, r.available_from, p.host_id
                   FROM Roommate_Requests rq
                   JOIN Rooms r      ON r.room_id     = rq.room_id
                   JOIN Properties p ON p.property_id = r.property_id
                  WHERE rq.request_id = ?
                    FOR UPDATE'
            );
            $s->execute([$reqId]);
            $req = $s->fetch();

            if (!$req || (int)$req['host_id'] !== $me) {
                throw new RuntimeException('Request not found.');
            }
            if ($req['status'] !== 'Pending') {
                throw new RuntimeException('Only Pending requests can be accepted.');
            }

            // Lock the target room row explicitly before creating the lease
            $rLock = $pdo->prepare('SELECT available_slots, status, monthly_rent FROM Rooms WHERE room_id = ? FOR UPDATE');
            $rLock->execute([(int)$req['room_id']]);
            $lockedRoom = $rLock->fetch();
            if (!$lockedRoom || (int)$lockedRoom['available_slots'] <= 0 || $lockedRoom['status'] !== 'Open') {
                throw new RuntimeException('This room has no available slots left.');
            }

            // Prevent duplicate active lease for the same seeker on this room
            $dupChk = $pdo->prepare("SELECT 1 FROM Leases WHERE room_id = ? AND tenant_id = ? AND lease_status = 'Active' LIMIT 1");
            $dupChk->execute([(int)$req['room_id'], (int)$req['seeker_id']]);
            if ($dupChk->fetchColumn()) {
                throw new RuntimeException('This seeker already has an Active lease on this room.');
            }

            $pdo->prepare("UPDATE Roommate_Requests SET status = 'Accepted', responded_at = NOW() WHERE request_id = ?")
                ->execute([$reqId]);

            $start = max($req['move_in_date'] ?? $req['available_from'], $req['available_from'], date('Y-m-d'));
            $end   = date('Y-m-d', strtotime($start . ' +11 months'));

            // Slot decrement & Full status transition enforced atomically by trg_leases_after_insert
            $pdo->prepare("INSERT INTO Leases (room_id, tenant_id, request_id, start_date, end_date, monthly_rent, lease_status)
                           VALUES (?,?,?,?,?,?, 'Active')")
                ->execute([$req['room_id'], $req['seeker_id'], $reqId, $start, $end, (float)$lockedRoom['monthly_rent']]);

            $pdo->commit();
            flash('success', 'Request accepted and lease created.');
            break;

        case 'reject_request':
            $reqId = (int)($_POST['request_id'] ?? 0);
            $s = $pdo->prepare(
                "UPDATE Roommate_Requests rq
                   JOIN Rooms r      ON r.room_id     = rq.room_id
                   JOIN Properties p ON p.property_id = r.property_id
                    SET rq.status = 'Rejected', rq.responded_at = NOW()
                  WHERE rq.request_id = ? AND p.host_id = ? AND rq.status = 'Pending'"
            );
            $s->execute([$reqId, $me]);
            flash($s->rowCount() ? 'success' : 'error', $s->rowCount() ? 'Request rejected.' : 'Nothing to reject.');
            break;

        // ---------- Stored procedure ----------
        case 'run_cycles':
            $s = $pdo->query('CALL sp_process_room_cycles()');
            $n = (int)$s->fetchColumn();
            $s->closeCursor();
            flash('success', "Batch cycle cleanup complete: {$n} stale request(s) auto-rejected.");
            break;
        }
    } catch (Throwable $ex) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();   // ROLLBACK
        }
        $msg = $ex instanceof PDOException ? db_error_message($ex) : $ex->getMessage();
        flash('error', 'Action failed: ' . $msg);
    }
    redirect('host_dashboard.php');
}

// ================= Data for the page =================
$stmt = $pdo->prepare('SELECT * FROM Properties WHERE host_id = ? ORDER BY created_at DESC');
$stmt->execute([$me]);
$properties = $stmt->fetchAll();

$stmt = $pdo->prepare(
    'SELECT r.*, p.title AS property_title FROM Rooms r
       JOIN Properties p ON p.property_id = r.property_id
      WHERE p.host_id = ? ORDER BY p.property_id, r.room_id'
);
$stmt->execute([$me]);
$rooms = $stmt->fetchAll();

$stmt = $pdo->prepare(
    "SELECT rq.*, r.room_label, r.monthly_rent, r.available_from, r.gender_pref AS room_gender,
            r.smoking_allowed, r.pets_allowed, r.food_pref AS room_food, r.available_slots,
            u.full_name AS seeker_name, u.gender AS seeker_gender, u.email AS seeker_email,
            up.budget_min, up.budget_max, up.move_in_date AS pref_move_in, up.smoker, up.has_pets, up.food_pref
       FROM Roommate_Requests rq
       JOIN Rooms r      ON r.room_id     = rq.room_id
       JOIN Properties p ON p.property_id = r.property_id
       JOIN Users u      ON u.user_id     = rq.seeker_id
       LEFT JOIN User_Preferences up ON up.user_id = rq.seeker_id
      WHERE p.host_id = ?
      ORDER BY FIELD(rq.status, 'Pending', 'Accepted', 'Rejected', 'Withdrawn'), rq.created_at DESC"
);
$stmt->execute([$me]);
$requests = $stmt->fetchAll();

$stmt = $pdo->prepare(
    'SELECT l.*, r.room_label, u.full_name AS tenant_name FROM Leases l
       JOIN Rooms r      ON r.room_id     = l.room_id
       JOIN Properties p ON p.property_id = r.property_id
       JOIN Users u      ON u.user_id     = l.tenant_id
      WHERE p.host_id = ? ORDER BY l.created_at DESC'
);
$stmt->execute([$me]);
$leases = $stmt->fetchAll();

$stmt = $pdo->prepare(
    'SELECT a.*, r.room_label FROM Listing_Audit_Log a
       JOIN Rooms r      ON r.room_id     = a.room_id
       JOIN Properties p ON p.property_id = r.property_id
      WHERE p.host_id = ? ORDER BY a.changed_at DESC, a.log_id DESC LIMIT 10'
);
$stmt->execute([$me]);
$audit = $stmt->fetchAll();

$amenities = $pdo->query('SELECT amenity_id, name FROM Amenities ORDER BY name')->fetchAll();
$pending   = count(array_filter($requests, fn($r) => $r['status'] === 'Pending'));

$pageTitle = 'Host Dashboard';
require __DIR__ . '/header.php';
?>
<section class="hero hero-row">
    <div>
        <h1>Host Dashboard</h1>
        <p class="muted"><?= count($properties) ?> properties · <?= count($rooms) ?> rooms · <?= $pending ?> pending requests</p>
    </div>
    <form method="post" data-confirm="Run sp_process_room_cycles() to auto-reject all stale Pending requests (full rooms / past move-in)?">
        <?= csrf_field() ?>
        <button name="action" value="run_cycles" class="btn btn-ghost">Run Batch Cycle Cleanup</button>
    </form>
</section>

<!-- ============ Incoming requests ============ -->
<section class="card">
    <h2>Incoming requests</h2>
    <?php if (!$requests): ?>
        <p class="muted">No requests yet.</p>
    <?php else: ?>
    <div class="table-wrap">
    <table>
        <thead><tr><th>Seeker</th><th>Room</th><th>Move-in</th><th>Match</th><th>Message</th><th>Status</th><th></th></tr></thead>
        <tbody>
        <?php foreach ($requests as $rq):
            $pref = $rq['budget_max'] === null ? null : [
                'budget_min' => $rq['budget_min'], 'budget_max' => $rq['budget_max'],
                'move_in_date' => $rq['move_in_date'] ?? $rq['pref_move_in'],
                'smoker' => $rq['smoker'], 'has_pets' => $rq['has_pets'], 'food_pref' => $rq['food_pref'],
            ];
            $c = compatibility($pref, $rq['seeker_gender'], [
                'monthly_rent' => $rq['monthly_rent'], 'gender_pref' => $rq['room_gender'],
                'smoking_allowed' => $rq['smoking_allowed'], 'pets_allowed' => $rq['pets_allowed'],
                'food_pref' => $rq['room_food'], 'available_from' => $rq['available_from'],
            ]);
        ?>
            <tr>
                <td><?= e($rq['seeker_name']) ?><br><small class="muted"><?= e($rq['seeker_email']) ?></small></td>
                <td><a href="room.php?id=<?= (int)$rq['room_id'] ?>"><?= e($rq['room_label']) ?></a><br><small class="muted"><?= (int)$rq['available_slots'] ?> slot(s) left</small></td>
                <td><?= e($rq['move_in_date'] ?? '—') ?></td>
                <td><?= $c['score'] === null ? '—' : $c['score'] . '%' ?></td>
                <td class="msg"><?= e($rq['message'] ?? '') ?></td>
                <td><span class="tag tag-<?= strtolower(e($rq['status'])) ?>"><?= e($rq['status']) ?></span></td>
                <td class="actions">
                    <?php if ($rq['status'] === 'Pending'): ?>
                    <form method="post" data-confirm="Accept <?= e($rq['seeker_name']) ?> and create an Active lease?">
                        <?= csrf_field() ?><input type="hidden" name="request_id" value="<?= (int)$rq['request_id'] ?>">
                        <button name="action" value="accept_request" class="btn btn-sm">Accept</button>
                    </form>
                    <form method="post">
                        <?= csrf_field() ?><input type="hidden" name="request_id" value="<?= (int)$rq['request_id'] ?>">
                        <button name="action" value="reject_request" class="btn btn-sm btn-danger">Reject</button>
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

<!-- ============ My rooms ============ -->
<section class="card">
    <h2>My rooms</h2>
    <?php if (!$rooms): ?>
        <p class="muted">No rooms yet. Add a property, then a room below.</p>
    <?php else: ?>
    <div class="table-wrap">
    <table>
        <thead><tr><th>Room</th><th>Property</th><th>Slots</th><th>Rent / Status</th></tr></thead>
        <tbody>
        <?php foreach ($rooms as $r): ?>
            <tr>
                <td><a href="room.php?id=<?= (int)$r['room_id'] ?>"><?= e($r['room_label']) ?></a></td>
                <td><?= e($r['property_title']) ?></td>
                <td><?= (int)$r['available_slots'] ?>/<?= (int)$r['total_slots'] ?></td>
                <td>
                    <form method="post" class="inline-form" data-validate novalidate>
                        <?= csrf_field() ?><input type="hidden" name="room_id" value="<?= (int)$r['room_id'] ?>">
                        <input type="number" name="monthly_rent" value="<?= (float)$r['monthly_rent'] ?>" min="500" step="500" required aria-label="Rent">
                        <select name="status" aria-label="Status">
                            <?php foreach (['Open', 'Full', 'Inactive'] as $st): ?>
                                <option <?= $r['status'] === $st ? 'selected' : '' ?>><?= $st ?></option>
                            <?php endforeach; ?>
                        </select>
                        <button name="action" value="update_room" class="btn btn-sm btn-ghost">Save</button>
                    </form>
                </td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
    </div>
    <?php endif; ?>
</section>

<div class="grid-2-cols">
    <!-- ============ Add property ============ -->
    <section class="card">
        <h2>List a property</h2>
        <form method="post" data-validate novalidate>
            <?= csrf_field() ?>
            <label>Title <input name="title" required maxlength="120"></label>
            <label>Address <input name="address_line" required maxlength="200"></label>
            <div class="grid-2">
                <label>Locality <input name="locality" required maxlength="80"></label>
                <label>City <input name="city" required maxlength="60" list="citySuggestions" placeholder="e.g. Pune, Noida"></label>
            </div>
            <datalist id="citySuggestions">
                <option value="Bengaluru"><option value="Chennai"><option value="Delhi"><option value="Hyderabad">
                <option value="Jaipur"><option value="Mumbai"><option value="Noida"><option value="Pune">
            </datalist>
            <label>Type
                <select name="property_type"><option>Apartment</option><option>House</option><option>PG</option></select>
            </label>
            <fieldset>
                <legend>Amenities</legend>
                <div class="checks-grid">
                <?php foreach ($amenities as $a): ?>
                    <label class="check"><input type="checkbox" name="amenities[]" value="<?= (int)$a['amenity_id'] ?>"> <?= e($a['name']) ?></label>
                <?php endforeach; ?>
                </div>
            </fieldset>
            <button name="action" value="add_property" class="btn btn-block">Add property</button>
        </form>
    </section>

    <!-- ============ Add room ============ -->
    <section class="card">
        <h2>List a room</h2>
        <?php if (!$properties): ?>
            <p class="muted">Add a property first.</p>
        <?php else: ?>
        <form method="post" data-validate novalidate>
            <?= csrf_field() ?>
            <label>Property
                <select name="property_id" required>
                    <?php foreach ($properties as $p): ?>
                        <option value="<?= (int)$p['property_id'] ?>"><?= e($p['title']) ?> (<?= e($p['city']) ?>)</option>
                    <?php endforeach; ?>
                </select>
            </label>
            <div class="grid-2">
                <label>Room label <input name="room_label" required maxlength="60"></label>
                <label>Type <select name="room_type"><option>Private</option><option>Shared</option></select></label>
                <label>Monthly rent (₹) <input type="number" name="monthly_rent" min="500" step="500" required></label>
                <label>Deposit (₹) <input type="number" name="deposit" min="0" step="500" value="0"></label>
                <label>Total slots <input type="number" name="total_slots" min="1" max="10" value="1" required></label>
                <label>Available from <input type="date" name="available_from" required value="<?= date('Y-m-d') ?>"></label>
                <label>Gender <select name="gender_pref"><option>Any</option><option>Male</option><option>Female</option></select></label>
                <label>Food <select name="food_pref"><option>Any</option><option>Veg</option><option>Non-Veg</option></select></label>
            </div>
            <label class="check"><input type="checkbox" name="smoking_allowed"> Smoking allowed</label>
            <label class="check"><input type="checkbox" name="pets_allowed"> Pets allowed</label>
            <label>Description <textarea name="description" rows="3" maxlength="1000"></textarea></label>
            <button name="action" value="add_room" class="btn btn-block">Add room</button>
        </form>
        <?php endif; ?>
    </section>
</div>

<div class="grid-2-cols">
    <section class="card">
        <h2>Leases</h2>
        <?php if (!$leases): ?><p class="muted">No leases yet.</p><?php else: ?>
        <ul class="list">
            <?php foreach ($leases as $l): ?>
                <li><strong><?= e($l['tenant_name']) ?></strong> · <?= e($l['room_label']) ?>
                    <span class="tag tag-<?= strtolower(e($l['lease_status'])) ?>"><?= e($l['lease_status']) ?></span><br>
                    <small class="muted"><?= e($l['start_date']) ?> → <?= e($l['end_date'] ?? 'open') ?> · <?= money($l['monthly_rent']) ?>/mo</small></li>
            <?php endforeach; ?>
        </ul>
        <?php endif; ?>
    </section>

    <section class="card">
        <h2>Listing &amp; Trigger Audit Log</h2>
        <?php if (!$audit): ?><p class="muted">No changes logged yet.</p><?php else: ?>
        <ul class="list">
            <?php foreach ($audit as $a): ?>
                <li><?= e($a['room_label']) ?>: <code><?= e($a['field_changed']) ?></code>
                    <?= e($a['old_value']) ?> → <strong><?= e($a['new_value']) ?></strong><br>
                    <small class="muted"><?= e($a['changed_at']) ?></small></li>
            <?php endforeach; ?>
        </ul>
        <?php endif; ?>
    </section>
</div>
<?php require __DIR__ . '/footer.php'; ?>