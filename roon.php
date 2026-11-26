<?php
require __DIR__ . '/db.php';
require __DIR__ . '/compat.php';

$pdo    = db();
$roomId = (int)($_GET['id'] ?? $_POST['room_id'] ?? 0);

$stmt = $pdo->prepare(
    'SELECT r.*, p.title AS property_title, p.property_type, p.address_line, p.locality, p.city,
            p.host_id, u.full_name AS host_name, u.verification_status AS host_verified
       FROM Rooms r
       JOIN Properties p ON p.property_id = r.property_id
       JOIN Users u      ON u.user_id     = p.host_id
      WHERE r.room_id = ?'
);
$stmt->execute([$roomId]);
$room = $stmt->fetch();

if (!$room) {
    http_response_code(404);
    $pageTitle = 'Not found';
    require __DIR__ . '/header.php';
    echo '<p class="empty">Room not found. <a href="index.php">Back to listings</a></p>';
    require __DIR__ . '/footer.php';
    exit;
}

$user   = current_user();
$isHost = $user && (int)$user['user_id'] === (int)$room['host_id'];
$isOpen = $room['status'] === 'Open' && $room['available_slots'] > 0;

// ---- Submit a roommate request ----
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $user = require_login();

    $message = trim($_POST['message'] ?? '');
    $moveIn  = $_POST['move_in_date'] ?? '';

    if ($isHost) {
        flash('error', 'You cannot request your own room.');
    } elseif (!$isOpen) {
        flash('error', 'This room is no longer accepting requests.');
    } elseif ($moveIn === '' || $moveIn < date('Y-m-d')) {
        flash('error', 'Pick a move-in date from today onwards.');
    } elseif (mb_strlen($message) > 500) {
        flash('error', 'Message must be 500 characters or fewer.');
    } else {
        try {
            $pdo->prepare('INSERT INTO Roommate_Requests (room_id, seeker_id, message, move_in_date) VALUES (?,?,?,?)')
                ->execute([$roomId, $user['user_id'], $message ?: null, $moveIn]);
            flash('success', 'Request sent to ' . $room['host_name'] . '.');
        } catch (PDOException $ex) {
            flash('error', $ex->getCode() === '23000'
                ? 'You have already requested this room.'
                : 'Could not send request: ' . db_error_message($ex));
        }
    }
    redirect('room.php?id=' . $roomId);
}

// ---- Amenities ----
$stmt = $pdo->prepare(
    'SELECT a.name FROM Property_Amenities pa JOIN Amenities a ON a.amenity_id = pa.amenity_id
      WHERE pa.property_id = ? ORDER BY a.name'
);
$stmt->execute([$room['property_id']]);
$amenities = $stmt->fetchAll(PDO::FETCH_COLUMN);

// ---- Compatibility + existing request for logged-in seeker ----
$compat = ['score' => null, 'checks' => []];
$existing = null;
if ($user && !$isHost) {
    $stmt = $pdo->prepare('SELECT * FROM User_Preferences WHERE user_id = ?');
    $stmt->execute([$user['user_id']]);
    $compat = compatibility($stmt->fetch() ?: null, $user['gender'], $room);

    $stmt = $pdo->prepare('SELECT status, created_at FROM Roommate_Requests WHERE room_id = ? AND seeker_id = ?');
    $stmt->execute([$roomId, $user['user_id']]);
    $existing = $stmt->fetch() ?: null;
}

$scoreClass = $compat['score'] === null ? '' : ($compat['score'] >= 75 ? 'good' : ($compat['score'] >= 50 ? 'ok' : 'bad'));
$pageTitle  = $room['room_label'];
require __DIR__ . '/header.php';
?>
<a href="index.php" class="muted back-link">← Back to listings</a>

<div class="room-layout">
    <section class="card">
        <div class="room-head">
            <span class="tag"><?= e($room['room_type']) ?></span>
            <span class="tag tag-<?= strtolower(e($room['status'])) ?>"><?= e($room['status']) ?></span>
        </div>
        <h1><?= e($room['room_label']) ?></h1>
        <p class="muted"><?= e($room['property_title']) ?> · <?= e($room['property_type']) ?></p>
        <p class="loc"><?= e($room['address_line']) ?>, <?= e($room['locality']) ?>, <?= e($room['city']) ?></p>

        <div class="host-box">
            <div>
                <span class="muted small">Hosted by</span><br>
                <strong><?= e($room['host_name']) ?></strong>
            </div>
            <?php if (!empty($room['host_verified'])): ?>
                <span class="tag <?= $room['host_verified'] === 'Verified' ? 'tag-open' : '' ?>"><?= e($room['host_verified']) ?></span>
            <?php endif; ?>
        </div>

        <div class="stats">
            <div><span class="label">Rent</span><strong><?= money($room['monthly_rent']) ?></strong></div>
            <div><span class="label">Deposit</span><strong><?= money($room['deposit']) ?></strong></div>
            <div><span class="label">Slots free</span><strong><?= (int)$room['available_slots'] ?>/<?= (int)$room['total_slots'] ?></strong></div>
            <div><span class="label">Available</span><strong><?= e(date('d M Y', strtotime($room['available_from']))) ?></strong></div>
        </div>

        <?php if ($room['description']): ?>
            <p><?= nl2br(e($room['description'])) ?></p>
        <?php endif; ?>

        <h3>House rules</h3>
        <ul class="meta">
            <li>Gender: <?= e($room['gender_pref']) ?></li>
            <li>Food: <?= e($room['food_pref']) ?></li>
            <li>Smoking: <?= $room['smoking_allowed'] ? 'Yes' : 'No' ?></li>
            <li>Pets: <?= $room['pets_allowed'] ? 'Yes' : 'No' ?></li>
        </ul>

        <h3>Amenities</h3>
        <?php if ($amenities): ?>
            <ul class="chips"><?php foreach ($amenities as $a): ?><li><?= e($a) ?></li><?php endforeach; ?></ul>
        <?php else: ?>
            <p class="muted">None listed.</p>
        <?php endif; ?>
    </section>

    <aside>
        <?php if ($user && !$isHost): ?>
            <section class="card">
                <h2>Compatibility</h2>
                <?php if ($compat['score'] === null): ?>
                    <p class="muted">Set your preferences to see a score.</p>
                <?php else: ?>
                    <div class="score <?= $scoreClass ?>"><?= $compat['score'] ?><small>/100</small></div>
                    <ul class="checks">
                        <?php foreach ($compat['checks'] as $c): ?>
                            <li class="<?= $c['ok'] ? 'ok' : 'fail' ?>">
                                <span><?= $c['ok'] ? '✓' : '✗' ?> <?= e($c['label']) ?> <small class="muted">(<?= $c['weight'] ?>)</small></span>
                                <small class="muted"><?= e($c['detail']) ?></small>
                            </li>
                        <?php endforeach; ?>
                    </ul>
                <?php endif; ?>
            </section>
        <?php endif; ?>

        <section class="card">
            <h2>Request this room</h2>
            <?php if (!$user): ?>
                <p class="muted"><a href="login.php?next=<?= urlencode('room.php?id=' . $roomId) ?>">Log in</a> to send a request.</p>
            <?php elseif ($isHost): ?>
                <p class="muted">This is your listing. Manage it from the <a href="host_dashboard.php">Host Dashboard</a>.</p>
            <?php elseif ($existing): ?>
                <p>Your request is <span class="tag tag-<?= strtolower(e($existing['status'])) ?>"><?= e($existing['status']) ?></span></p>
                <p class="muted small">Sent <?= e(date('d M Y', strtotime($existing['created_at']))) ?></p>
            <?php elseif (!$isOpen): ?>
                <p class="muted">This room is not accepting requests.</p>
            <?php else: ?>
                <form method="post" data-validate novalidate>
                    <?= csrf_field() ?>
                    <input type="hidden" name="room_id" value="<?= $roomId ?>">
                    <label>Move-in date
                        <input type="date" name="move_in_date" required data-future
                               min="<?= date('Y-m-d') ?>" value="<?= e(max($room['available_from'], date('Y-m-d'))) ?>">
                    </label>
                    <label>Message to host
                        <textarea name="message" id="requestMessage" rows="4" maxlength="500" data-counter placeholder="Introduce yourself (college, course/year, habits)…"></textarea>
                    </label>
                    <div class="msg-tools">
                        <button type="button" class="preset-btn" id="useStudentIntro">Use student intro</button>
                    </div>
                    <button class="btn btn-block">Send request</button>
                </form>
            <?php endif; ?>
        </section>
    </aside>
</div>
<?php require __DIR__ . '/footer.php'; ?>