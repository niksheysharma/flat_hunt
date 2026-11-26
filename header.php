<?php
/** @var string $pageTitle */
$user = current_user();
$here = basename($_SERVER['PHP_SELF']);
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?= e($pageTitle ?? 'FlatMate Finder') ?> · FlatMate Finder</title>
    <link rel="stylesheet" href="style.css">
</head>
<body>
<header class="topbar">
    <a class="brand" href="index.php">
        <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
            <path d="M3 10.5L12 3l9 7.5"></path>
            <path d="M5 9.5V20a1 1 0 0 0 1 1h12a1 1 0 0 0 1-1V9.5"></path>
        </svg>
        Flat<span>Mate</span>
    </a>
    <nav>
        <a href="index.php" class="<?= $here === 'index.php' ? 'active' : '' ?>">Browse</a>
        <a href="expenses.php" class="<?= $here === 'expenses.php' ? 'active' : '' ?>">Splitwise / Bills</a>
        <?php if ($user): ?>
            <a href="chores.php" class="<?= $here === 'chores.php' ? 'active' : '' ?>">Chores &amp; Roster</a>
            <a href="my_requests.php" class="<?= $here === 'my_requests.php' ? 'active' : '' ?>">My Requests</a>
        <?php endif; ?>
        <a href="host_dashboard.php" class="<?= $here === 'host_dashboard.php' ? 'active' : '' ?>">Host Dashboard</a>
        <?php if ($user): ?>
            <span class="who"><?= e($user['full_name']) ?></span>
            <a href="logout.php" class="btn btn-ghost btn-sm">Log out</a>
        <?php else: ?>
            <a href="login.php" class="btn btn-sm">Log in</a>
        <?php endif; ?>
    </nav>
</header>
<main class="container">
<?php foreach (take_flashes() as $f): ?>
    <div class="flash flash-<?= e($f['type']) ?>"><?= e($f['msg']) ?></div>
<?php endforeach; ?>