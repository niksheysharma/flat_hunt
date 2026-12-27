<?php
require __DIR__ . '/db.php';
require __DIR__ . '/compat.php';

$pdo    = db();
$roomId = (int)($_GET['id'] ?? $_POST['room_id'] ?? 0);

$stmt = $pdo->prepare(
    'SELECT r.*, p.title AS property_title, p.property_type, p.address_line, p.locality, p.city,
            p.host_id, u.full_name AS host_name, u.verification_status AS host_verified, u.phone AS host_phone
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
    echo '<div class="empty"><p>Room not found.</p><a href="index.php" class="btn btn-sm">Back to listings</a></div>';
    require __DIR__ . '/footer.php';
    exit;
}

$user   = current_user();
$isHost = $user && (int)$user['user_id'] === (int)$room['host_id'];
$isOpen = $room['status'] === 'Open' && $room['available_slots'] > 0;

function mask_phone(?string $phone): string
{
    $digits = preg_replace('/\D+/', '', (string)$phone);
    if ($digits === '') {
        return 'Not provided';
    }
    $last3 = substr($digits, -3);
    return '+91 ••••• ••' . $last3;
}

// Check if logged-in user has an Active or Ended (Completed) lease on this property
$canReview = false;
if ($user && !$isHost) {
    $lChk = $pdo->prepare(
        "SELECT 1
           FROM Leases l
           JOIN Rooms r ON r.room_id = l.room_id
          WHERE r.property_id = ?
            AND l.tenant_id = ?
            AND l.lease_status IN ('Active', 'Ended')
          LIMIT 1"
    );
    $lChk->execute([(int)$room['property_id'], (int)$user['user_id']]);
    $canReview = (bool)$lChk->fetchColumn();
}

// ---- POST Handlers ----
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $user   = require_login();
    $me     = (int)$user['user_id'];
    $action = $_POST['action'] ?? 'request_room';

    if ($action === 'toggle_phone_consent' || $action === 'send_chat_message') {
        $reqId = (int)($_POST['request_id'] ?? 0);
        $rChk  = $pdo->prepare(
            "SELECT rq.request_id, rq.seeker_id, rq.status, rq.seeker_phone_shared, rq.host_phone_shared, p.host_id
               FROM Roommate_Requests rq
               JOIN Rooms r      ON r.room_id     = rq.room_id
               JOIN Properties p ON p.property_id = r.property_id
              WHERE rq.request_id = ? AND rq.room_id = ? AND rq.status IN ('Pending', 'Accepted')"
        );
        $rChk->execute([$reqId, $roomId]);
        $chatReq = $rChk->fetch();

        if (!$chatReq || ($me !== (int)$chatReq['seeker_id'] && $me !== (int)$chatReq['host_id'])) {
            flash('error', 'You do not have access to this chat.');
            redirect('room.php?id=' . $roomId);
        }

        if ($action === 'toggle_phone_consent') {
            $col = ($me === (int)$chatReq['seeker_id']) ? 'seeker_phone_shared' : 'host_phone_shared';
            $pdo->prepare("UPDATE Roommate_Requests SET {$col} = 1 - {$col} WHERE request_id = ?")
                ->execute([$reqId]);
            flash('success', 'Phone sharing preference updated.');
        } else {
            $msgText = trim($_POST['message_text'] ?? '');
            if ($msgText === '') {
                flash('error', 'Message cannot be empty.');
            } else {
                $receiverId = ($me === (int)$chatReq['seeker_id']) ? (int)$chatReq['host_id'] : (int)$chatReq['seeker_id'];
                $myConsent  = ($me === (int)$chatReq['seeker_id']) ? (int)$chatReq['seeker_phone_shared'] : (int)$chatReq['host_phone_shared'];
                $pdo->prepare(
                    'INSERT INTO messages (request_id, room_id, sender_id, receiver_id, message_text, share_phone_consent)
                     VALUES (?, ?, ?, ?, ?, ?)'
                )->execute([$reqId, $roomId, $me, $receiverId, $msgText, $myConsent]);
            }
        }
        redirect('room.php?id=' . $roomId . '&chat_req=' . $reqId . '#chatPanel');
    }

    if ($action === 'submit_review') {
        $rating  = (int)($_POST['rating'] ?? 0);
        $comment = trim($_POST['comment'] ?? '');

        $dupRev = $pdo->prepare('SELECT 1 FROM Reviews WHERE reviewer_id = ? AND property_id = ? LIMIT 1');
        $dupRev->execute([(int)$user['user_id'], (int)$room['property_id']]);

        if (!$canReview) {
            flash('error', 'Only tenants with an Active or Completed lease on this property can submit a review.');
        } elseif ($dupRev->fetchColumn()) {
            flash('error', 'You have already reviewed this property.');
        } elseif ($rating < 1 || $rating > 5) {
            flash('error', 'Please select a rating between 1 and 5 stars.');
        } else {
            try {
                $pdo->prepare(
                    'INSERT INTO Reviews (reviewer_id, target_user_id, property_id, rating, comment)
                     VALUES (?, ?, ?, ?, ?)'
                )->execute([
                    (int)$user['user_id'],
                    (int)$room['host_id'],
                    (int)$room['property_id'],
                    $rating,
                    $comment ?: null,
                ]);
                flash('success', 'Thank you! Your review has been posted.');
            } catch (PDOException $ex) {
                flash('error', $ex->getCode() === '23000'
                    ? 'You have already reviewed this property.'
                    : 'Could not submit review: ' . db_error_message($ex));
            }
        }
        redirect('room.php?id=' . $roomId);
    }

    // Submit a roommate request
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
        $dupLease = $pdo->prepare("SELECT 1 FROM Leases WHERE room_id = ? AND tenant_id = ? AND lease_status = 'Active' LIMIT 1");
        $dupLease->execute([$roomId, (int)$user['user_id']]);
        if ($dupLease->fetchColumn()) {
            flash('error', 'You already have an Active lease on this room.');
            redirect('room.php?id=' . $roomId);
        }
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

// ---- Estimated Monthly Cost Split (Base Rent + Avg Shared Bills per Flatmate) ----
$billStmt = $pdo->prepare(
    "SELECT COALESCE(SUM(total_amount), 0) AS total_bills,
            COUNT(DISTINCT DATE_FORMAT(expense_date, '%Y-%m')) AS bill_months
       FROM shared_expenses
      WHERE property_id = ?"
);
$billStmt->execute([$room['property_id']]);
$billInfo = $billStmt->fetch();

$partStmt = $pdo->prepare('SELECT COUNT(*) FROM v_flatmate_net_balances WHERE property_id = ?');
$partStmt->execute([$room['property_id']]);
$flatmateCount = max(1, (int)$partStmt->fetchColumn());

$billMonths = (int)($billInfo['bill_months'] ?? 0);
$avgSharedPerSlot = $billMonths > 0
    ? round(((float)$billInfo['total_bills'] / $billMonths) / $flatmateCount, 0)
    : 1500;
$baseRent = (float)$room['monthly_rent'];

// ---- Reviews ----
$revStmt = $pdo->prepare(
    'SELECT rv.*, u.full_name AS reviewer_name
       FROM Reviews rv
       JOIN Users u ON u.user_id = rv.reviewer_id
      WHERE rv.property_id = ?
      ORDER BY rv.created_at DESC'
);
$revStmt->execute([$room['property_id']]);
$reviews = $revStmt->fetchAll();

$avgRating = $reviews
    ? round(array_sum(array_column($reviews, 'rating')) / count($reviews), 1)
    : null;

// ---- Compatibility + existing request for logged-in seeker ----
$compat   = ['score' => null, 'checks' => []];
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

// ---- Mutual-Consent In-App Chat ----
$hostChatRequests = [];
$chatRequest      = null;
$chatMessages     = [];

if ($user) {
    $me = (int)$user['user_id'];
    if ($isHost) {
        $hcStmt = $pdo->prepare(
            "SELECT rq.request_id, rq.seeker_id, rq.status, rq.seeker_phone_shared, rq.host_phone_shared,
                    u.full_name AS seeker_name, u.phone AS seeker_phone
               FROM Roommate_Requests rq
               JOIN Users u ON u.user_id = rq.seeker_id
              WHERE rq.room_id = ? AND rq.status IN ('Pending', 'Accepted')
              ORDER BY rq.created_at DESC"
        );
        $hcStmt->execute([$roomId]);
        $hostChatRequests = $hcStmt->fetchAll();

        $reqPick = (int)($_GET['chat_req'] ?? ($hostChatRequests[0]['request_id'] ?? 0));
        foreach ($hostChatRequests as $hcr) {
            if ((int)$hcr['request_id'] === $reqPick) {
                $chatRequest = $hcr;
                break;
            }
        }
        if (!$chatRequest && $hostChatRequests) {
            $chatRequest = $hostChatRequests[0];
        }
    } else {
        $scStmt = $pdo->prepare(
            "SELECT rq.request_id, rq.seeker_id, rq.status, rq.seeker_phone_shared, rq.host_phone_shared,
                    u.full_name AS seeker_name, u.phone AS seeker_phone
               FROM Roommate_Requests rq
               JOIN Users u ON u.user_id = rq.seeker_id
              WHERE rq.room_id = ? AND rq.seeker_id = ? AND rq.status IN ('Pending', 'Accepted')
              LIMIT 1"
        );
        $scStmt->execute([$roomId, $me]);
        $chatRequest = $scStmt->fetch() ?: null;
    }

    if ($chatRequest) {
        $msgStmt = $pdo->prepare(
            'SELECT m.*, u.full_name AS sender_name
               FROM messages m
               JOIN Users u ON u.user_id = m.sender_id
              WHERE m.request_id = ?
              ORDER BY m.sent_at ASC, m.message_id ASC'
        );
        $msgStmt->execute([(int)$chatRequest['request_id']]);
        $chatMessages = $msgStmt->fetchAll();
    }
}

$pageTitle  = $room['room_label'];
require __DIR__ . '/header.php';
?>
<a href="index.php" class="muted back-link">← Back to listings</a>

<div class="room-layout">
    <div>
        <section class="card">
            <div class="room-head">
                <div style="display:flex;gap:8px;align-items:center;flex-wrap:wrap;">
                    <span class="tag"><?= e($room['room_type']) ?></span>
                    <span class="tag tag-<?= strtolower(e($room['status'])) ?>"><?= e($room['status']) ?></span>
                    <?php if ($avgRating !== null): ?>
                        <span class="tag tag-pending">★ <?= number_format($avgRating, 1) ?> / 5 (<?= count($reviews) ?>)</span>
                    <?php endif; ?>
                </div>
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

            <!-- ============ Estimated Monthly Cost Split ============ -->
            <div class="cost-box" id="costEstimator" data-rent="<?= $baseRent ?>" data-bills="<?= $avgSharedPerSlot ?>">
                <h3>Estimated Monthly Cost Split</h3>
                <div class="cost-row">
                    <span class="muted">Base room rent</span>
                    <span><?= money($baseRent) ?></span>
                </div>
                <div class="cost-row">
                    <span class="muted">Avg. shared bills / flatmate (<?= $flatmateCount ?> flatmates)</span>
                    <span><?= money($avgSharedPerSlot) ?></span>
                </div>
                <div class="cost-row" style="margin-top:6px;">
                    <label for="extraCostInput" style="flex-direction:row;align-items:center;gap:8px;margin:0;">
                        <span>Extra personal/utility (₹)</span>
                    </label>
                    <input type="number" id="extraCostInput" min="0" step="100" value="0" style="width:110px;height:32px;">
                </div>
                <div class="cost-row cost-total">
                    <span>Estimated Total / month</span>
                    <span id="estimatedMonthlyTotal"><?= money($baseRent + $avgSharedPerSlot) ?></span>
                </div>
            </div>
        </section>

        <!-- ============ Post-Lease Reviews ============ -->
        <section class="card">
            <div class="room-head">
                <h2>Property &amp; Host Reviews</h2>
                <?php if ($avgRating !== null): ?>
                    <span class="stars">★ <?= number_format($avgRating, 1) ?> (<?= count($reviews) ?> review<?= count($reviews) === 1 ? '' : 's' ?>)</span>
                <?php endif; ?>
            </div>

            <?php if ($canReview): ?>
                <form method="post" style="margin-bottom:18px;padding-bottom:16px;border-bottom:1px solid var(--border);">
                    <?= csrf_field() ?>
                    <input type="hidden" name="room_id" value="<?= $roomId ?>">
                    <div class="grid-2">
                        <label>Your Rating
                            <select name="rating" required>
                                <option value="5">★★★★★ (5 - Excellent)</option>
                                <option value="4">★★★★☆ (4 - Good)</option>
                                <option value="3">★★★☆☆ (3 - Okay)</option>
                                <option value="2">★★☆☆☆ (2 - Poor)</option>
                                <option value="1">★☆☆☆☆ (1 - Bad)</option>
                            </select>
                        </label>
                    </div>
                    <label>Review Comment
                        <textarea name="comment" rows="2" maxlength="500" placeholder="Share your experience living here…"></textarea>
                    </label>
                    <button name="action" value="submit_review" class="btn btn-sm" style="align-self:flex-start;">Submit Review</button>
                </form>
            <?php endif; ?>

            <?php if (!$reviews): ?>
                <p class="muted">No reviews yet. Tenants with an active or completed lease can post a review.</p>
            <?php else: ?>
                <?php foreach ($reviews as $rv): ?>
                <div class="review-item">
                    <div class="room-head" style="margin-bottom:4px;">
                        <strong><?= e($rv['reviewer_name']) ?></strong>
                        <span class="stars"><?= str_repeat('★', (int)$rv['rating']) . str_repeat('☆', 5 - (int)$rv['rating']) ?></span>
                    </div>
                    <?php if (!empty($rv['comment'])): ?>
                        <p style="margin-bottom:4px;"><?= e($rv['comment']) ?></p>
                    <?php endif; ?>
                    <small class="muted"><?= e(date('d M Y', strtotime($rv['created_at']))) ?></small>
                </div>
                <?php endforeach; ?>
            <?php endif; ?>
        </section>
    </div>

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
                <?php if ($chatRequest): ?>
                    <button type="button" class="btn btn-sm btn-block" data-open-chat style="margin-top:8px;">
                        Open Applicant Chat (<?= count($chatMessages) ?>)
                    </button>
                <?php endif; ?>
            <?php elseif ($existing): ?>
                <p>Your request is <span class="tag tag-<?= strtolower(e($existing['status'])) ?>"><?= e($existing['status']) ?></span></p>
                <p class="muted small">Sent <?= e(date('d M Y', strtotime($existing['created_at']))) ?></p>
                <?php if ($chatRequest): ?>
                    <button type="button" class="btn btn-sm btn-block" data-open-chat style="margin-top:8px;">
                        Chat with <?= e($room['host_name']) ?> (<?= count($chatMessages) ?>)
                    </button>
                <?php endif; ?>
                <a href="my_requests.php" class="btn btn-ghost btn-sm btn-block" style="margin-top:8px;">Manage in My Requests</a>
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

<?php if ($chatRequest):
    $bothShared    = ((int)$chatRequest['seeker_phone_shared'] === 1 && (int)$chatRequest['host_phone_shared'] === 1);
    $iShared       = $isHost ? ((int)$chatRequest['host_phone_shared'] === 1) : ((int)$chatRequest['seeker_phone_shared'] === 1);
    $otherName     = $isHost ? $chatRequest['seeker_name'] : $room['host_name'];
    $otherPhoneRaw = $isHost ? $chatRequest['seeker_phone'] : $room['host_phone'];
    $otherPhoneTxt = $bothShared ? ($otherPhoneRaw ?: 'Not provided') : mask_phone($otherPhoneRaw);
?>
<button type="button" class="btn chat-fab" id="chatFab" data-open-chat>
    Chat · <?= e($otherName) ?> (<?= count($chatMessages) ?>)
</button>

<section class="card chat-drawer hidden" id="chatPanel" aria-label="In-App Flatmate Chat">
    <div class="room-head" style="margin-bottom:10px;">
        <div>
            <h2 style="margin-bottom:2px;font-size:1.05rem;">Chat with <?= e($otherName) ?></h2>
            <p class="muted small" style="margin-bottom:0;">
                Request <span class="tag tag-<?= strtolower(e($chatRequest['status'])) ?>"><?= e($chatRequest['status']) ?></span>
            </p>
        </div>
        <button type="button" class="chat-close" id="closeChatDrawer" aria-label="Close chat">×</button>
    </div>

    <?php if ($isHost && count($hostChatRequests) > 1): ?>
        <form method="get" class="inline-form" style="margin-bottom:10px;">
            <input type="hidden" name="id" value="<?= $roomId ?>">
            <select name="chat_req" onchange="this.form.submit()" aria-label="Select applicant chat" style="width:100%;">
                <?php foreach ($hostChatRequests as $hcr): ?>
                    <option value="<?= (int)$hcr['request_id'] ?>" <?= (int)$hcr['request_id'] === (int)$chatRequest['request_id'] ? 'selected' : '' ?>>
                        <?= e($hcr['seeker_name']) ?> (<?= e($hcr['status']) ?>)
                    </option>
                <?php endforeach; ?>
            </select>
        </form>
    <?php endif; ?>

    <div class="consent-bar">
        <div>
            <div class="small">
                Phone: <strong style="color:<?= $bothShared ? 'var(--accent-text)' : 'var(--text)' ?>;"><?= e($otherPhoneTxt) ?></strong>
            </div>
            <div class="muted" style="font-size:0.74rem;">
                <?= $bothShared ? 'Mutual consent granted' : 'Masked until both share' ?>
            </div>
        </div>
        <form method="post">
            <?= csrf_field() ?>
            <input type="hidden" name="room_id" value="<?= $roomId ?>">
            <input type="hidden" name="request_id" value="<?= (int)$chatRequest['request_id'] ?>">
            <button name="action" value="toggle_phone_consent" class="btn btn-sm <?= $iShared ? 'btn-ghost' : '' ?>">
                <?= $iShared ? 'Shared ✓' : 'Share Phone' ?>
            </button>
        </form>
    </div>

    <div class="chat-thread">
        <?php if (!$chatMessages): ?>
            <p class="muted small" style="margin:auto;">No messages yet. Say hello to start the conversation.</p>
        <?php else: ?>
            <?php foreach ($chatMessages as $m):
                $isMine = (int)$m['sender_id'] === (int)$user['user_id'];
            ?>
            <div class="chat-bubble <?= $isMine ? 'mine' : 'theirs' ?>">
                <div><?= nl2br(e($m['message_text'])) ?></div>
                <div class="chat-meta">
                    <span><?= $isMine ? 'You' : e($m['sender_name']) ?></span>
                    <span><?= e(date('d M, H:i', strtotime($m['sent_at']))) ?></span>
                </div>
            </div>
            <?php endforeach; ?>
        <?php endif; ?>
    </div>

    <form method="post" class="inline-form" style="gap:8px;">
        <?= csrf_field() ?>
        <input type="hidden" name="room_id" value="<?= $roomId ?>">
        <input type="hidden" name="request_id" value="<?= (int)$chatRequest['request_id'] ?>">
        <input type="text" name="message_text" required maxlength="1000" placeholder="Write a message…" style="flex:1;height:36px;">
        <button name="action" value="send_chat_message" class="btn btn-sm" style="height:36px;">Send</button>
    </form>
</section>
<?php endif; ?>

<?php require __DIR__ . '/footer.php'; ?>
