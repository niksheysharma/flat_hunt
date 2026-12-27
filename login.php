<?php
require __DIR__ . '/db.php';

$next = $_GET['next'] ?? $_POST['next'] ?? 'index.php';
if (!preg_match('#^[A-Za-z0-9_./?=&%-]*$#', $next) || str_contains($next, '//')) {
    $next = 'index.php'; // keep redirects local
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();

    // Demo switcher: one-click login as a seeded @demo.com user when DEMO_MODE is enabled
    if (isset($_POST['demo_user'])) {
        if (!DEMO_MODE) {
            flash('error', 'Demo mode is disabled.');
            redirect('login.php?next=' . urlencode($next));
        }
        $stmt = db()->prepare("SELECT user_id, full_name FROM Users WHERE user_id = ? AND email LIKE '%@demo.com'");
        $stmt->execute([(int)$_POST['demo_user']]);
        if ($u = $stmt->fetch()) {
            login_user((int)$u['user_id']);
            flash('success', 'Switched to ' . $u['full_name'] . '.');
            redirect($next);
        }
        flash('error', 'Invalid demo account.');
        redirect('login.php?next=' . urlencode($next));
    }

    $email = trim($_POST['email'] ?? '');
    $stmt  = db()->prepare('SELECT user_id, password_hash FROM Users WHERE email = ?');
    $stmt->execute([$email]);
    $u = $stmt->fetch();

    if ($u && password_verify($_POST['password'] ?? '', $u['password_hash'])) {
        login_user((int)$u['user_id']);
        redirect($next);
    }
    flash('error', 'Invalid email or password.');
    redirect('login.php?next=' . urlencode($next));
}

$demoUsers = DEMO_MODE
    ? db()->query("SELECT user_id, full_name, role FROM Users WHERE email LIKE '%@demo.com' ORDER BY user_id LIMIT 6")->fetchAll()
    : [];
$pageTitle = 'Log in';
require __DIR__ . '/header.php';
?>
<section class="auth-wrap">
    <div class="card">
        <h1>Log in</h1>
        <form method="post" data-validate novalidate>
            <?= csrf_field() ?>
            <input type="hidden" name="next" value="<?= e($next) ?>">
            <label>Email <input type="email" name="email" required></label>
            <label>Password <input type="password" name="password" required minlength="6"></label>
            <button class="btn btn-block">Log in</button>
        </form>
        <p class="muted small">No account? <a href="register.php">Register</a></p>
    </div>

    <?php if (DEMO_MODE): ?>
    <div class="card">
        <h2>Quick demo switch</h2>
        <p class="muted small">Seeded users (password: <code>password123</code>)</p>
        <form method="post" class="demo-list">
            <?= csrf_field() ?>
            <input type="hidden" name="next" value="<?= e($next) ?>">
            <?php foreach ($demoUsers as $d): ?>
                <button name="demo_user" value="<?= (int)$d['user_id'] ?>" class="btn btn-ghost btn-block">
                    <?= e($d['full_name']) ?> <span class="tag"><?= e($d['role']) ?></span>
                </button>
            <?php endforeach; ?>
        </form>
    </div>
    <?php endif; ?>
</section>
<?php require __DIR__ . '/footer.php'; ?>
