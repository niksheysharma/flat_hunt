<?php
require __DIR__ . '/db.php';

$user = require_login();
$pdo  = db();
$me   = (int)$user['user_id'];

// Properties where current user is Host OR has an Active lease
$stmt = $pdo->prepare(
    "SELECT DISTINCT p.property_id, p.title, p.locality, p.city,
            IF(p.host_id = ?, 'Host', 'Tenant') AS my_role
       FROM Properties p
       LEFT JOIN Rooms r  ON r.property_id = p.property_id
       LEFT JOIN Leases l ON l.room_id = r.room_id AND l.tenant_id = ? AND l.lease_status = 'Active'
      WHERE p.host_id = ? OR l.lease_id IS NOT NULL
      ORDER BY p.property_id ASC"
);
$stmt->execute([$me, $me, $me]);
$myProperties = $stmt->fetchAll();

$selectedPid = (int)($_GET['property_id'] ?? $_POST['property_id'] ?? ($myProperties[0]['property_id'] ?? 0));
$validPids   = array_column($myProperties, 'property_id');
if ($selectedPid && !in_array($selectedPid, array_map('intval', $validPids), true)) {
    $selectedPid = (int)($myProperties[0]['property_id'] ?? 0);
}

$categories = ['Rent', 'Electricity', 'Wi-Fi', 'Groceries', 'Maid/Cook', 'Maintenance', 'Other'];
$catFilter  = $_GET['category'] ?? 'All';
if ($catFilter !== 'All' && !in_array($catFilter, $categories, true)) {
    $catFilter = 'All';
}

// Fetch members (Host + Active Tenants) for the selected property
$members = [];
if ($selectedPid > 0) {
    $mStmt = $pdo->prepare(
        "SELECT user_id, full_name, email, total_paid, total_owed, net_balance
           FROM v_flatmate_net_balances
          WHERE property_id = ?
          ORDER BY full_name ASC"
    );
    $mStmt->execute([$selectedPid]);
    $members = $mStmt->fetchAll();
}
$memberIds = array_map(fn($m) => (int)$m['user_id'], $members);

// ================= POST Handlers =================
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $selectedPid > 0) {
    verify_csrf();
    $action = $_POST['action'] ?? '';

    try {
        if ($action === 'add_expense') {
            $title    = trim($_POST['title'] ?? '');
            $category = $_POST['category'] ?? 'Other';
            $total    = round((float)($_POST['total_amount'] ?? 0), 2);
            $expDate  = $_POST['expense_date'] ?? date('Y-m-d');
            $paidBy   = (int)($_POST['paid_by_user_id'] ?? $me);
            $splitTyp = ($_POST['split_type'] ?? 'EQUAL') === 'EXACT' ? 'EXACT' : 'EQUAL';

            if ($title === '' || $total <= 0 || !in_array($category, $categories, true) || !in_array($paidBy, $memberIds, true)) {
                throw new RuntimeException('Please fill in a valid title, category, payer, and positive amount.');
            }
            if (!$members) {
                throw new RuntimeException('No active flatmates found on this property.');
            }

            $splits = [];
            if ($splitTyp === 'EQUAL') {
                $n         = count($members);
                $baseShare = floor(($total * 100) / $n) / 100;
                $assigned  = 0.0;
                foreach ($members as $idx => $m) {
                    $uid = (int)$m['user_id'];
                    if ($idx === $n - 1) {
                        $splits[$uid] = round($total - $assigned, 2);
                    } else {
                        $splits[$uid] = $baseShare;
                        $assigned    += $baseShare;
                    }
                }
            } else {
                $rawSplits = $_POST['splits'] ?? [];
                $sum       = 0.0;
                foreach ($memberIds as $uid) {
                    $val = round((float)($rawSplits[$uid] ?? 0), 2);
                    if ($val < 0) {
                        throw new RuntimeException('Split amounts cannot be negative.');
                    }
                    $splits[$uid] = $val;
                    $sum         += $val;
                }
                if (abs($sum - $total) > 0.01) {
                    throw new RuntimeException('Exact split amounts (₹' . number_format($sum, 2) . ') must equal total (₹' . number_format($total, 2) . ').');
                }
            }

            // ACID Transaction: insert shared_expenses + all expense_splits atomically
            $pdo->beginTransaction();
            $insExp = $pdo->prepare(
                'INSERT INTO shared_expenses (property_id, paid_by_user_id, title, category, total_amount, split_type, expense_date)
                 VALUES (?, ?, ?, ?, ?, ?, ?)'
            );
            $insExp->execute([$selectedPid, $paidBy, $title, $category, $total, $splitTyp, $expDate]);
            $expId = (int)$pdo->lastInsertId();

            $insSplit = $pdo->prepare(
                'INSERT INTO expense_splits (expense_id, user_id, owed_amount, is_settled, settled_at)
                 VALUES (?, ?, ?, ?, ?)'
            );
            foreach ($splits as $uid => $owed) {
                $isPayer = ($uid === $paidBy || $owed == 0.0) ? 1 : 0;
                $insSplit->execute([$expId, $uid, $owed, $isPayer, $isPayer ? date('Y-m-d H:i:s') : null]);
            }
            $pdo->commit();
            flash('success', "Added expense \"{$title}\" (" . money($total) . ").");
        } elseif ($action === 'settle_up') {
            $payerId = (int)($_POST['payer_id'] ?? 0);
            $payeeId = (int)($_POST['payee_id'] ?? 0);
            $amount  = round((float)($_POST['amount'] ?? 0), 2);
            $method  = $_POST['payment_method'] ?? 'UPI';

            if (!in_array($payerId, $memberIds, true) || !in_array($payeeId, $memberIds, true)) {
                throw new RuntimeException('Invalid flatmate selected for settlement.');
            }
            if ($me !== $payerId && $me !== $payeeId) {
                throw new RuntimeException('You can only record settlements where you are the payer or payee.');
            }

            $call = $pdo->prepare('CALL sp_settle_between_flatmates(?, ?, ?, ?, ?)');
            $call->execute([$selectedPid, $payerId, $payeeId, $amount, $method]);
            $call->closeCursor();
            flash('success', 'Settlement of ₹' . number_format($amount, 2) . ' recorded via ' . $method . '.');
        }
    } catch (Throwable $ex) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        $msg = $ex instanceof PDOException ? db_error_message($ex) : $ex->getMessage();
        flash('error', $msg);
    }

    redirect('expenses.php?property_id=' . $selectedPid . '&category=' . urlencode($catFilter));
}

// ================= Page Data =================
$mySummary = ['total_paid' => 0.0, 'total_owed' => 0.0, 'net_balance' => 0.0];
foreach ($members as $m) {
    if ((int)$m['user_id'] === $me) {
        $mySummary = $m;
        break;
    }
}

// Greedy Minimum-Transaction Debt Simplification
$debtors   = [];
$creditors = [];
foreach ($members as $m) {
    $bal = round((float)$m['net_balance'], 2);
    if ($bal < -0.01) {
        $debtors[] = ['user_id' => (int)$m['user_id'], 'name' => $m['full_name'], 'amt' => abs($bal)];
    } elseif ($bal > 0.01) {
        $creditors[] = ['user_id' => (int)$m['user_id'], 'name' => $m['full_name'], 'amt' => $bal];
    }
}
usort($debtors, fn($a, $b) => $b['amt'] <=> $a['amt']);
usort($creditors, fn($a, $b) => $b['amt'] <=> $a['amt']);

$transfers = [];
$i = 0;
$j = 0;
while ($i < count($debtors) && $j < count($creditors)) {
    $payAmt = round(min($debtors[$i]['amt'], $creditors[$j]['amt']), 2);
    if ($payAmt >= 0.01) {
        $transfers[] = [
            'from_id'   => $debtors[$i]['user_id'],
            'from_name' => $debtors[$i]['name'],
            'to_id'     => $creditors[$j]['user_id'],
            'to_name'   => $creditors[$j]['name'],
            'amount'    => $payAmt,
        ];
    }
    $debtors[$i]['amt']   = round($debtors[$i]['amt'] - $payAmt, 2);
    $creditors[$j]['amt'] = round($creditors[$j]['amt'] - $payAmt, 2);
    if ($debtors[$i]['amt'] < 0.01) $i++;
    if ($creditors[$j]['amt'] < 0.01) $j++;
}

// Expenses & Splits for selected property
$expenses = [];
$splitsByExp = [];
$settlements = [];

if ($selectedPid > 0) {
    $sqlExp = 'SELECT se.*, u.full_name AS payer_name
                 FROM shared_expenses se
                 JOIN Users u ON u.user_id = se.paid_by_user_id
                WHERE se.property_id = ?';
    $paramsExp = [$selectedPid];
    if ($catFilter !== 'All') {
        $sqlExp     .= ' AND se.category = ?';
        $paramsExp[] = $catFilter;
    }
    $sqlExp .= ' ORDER BY se.expense_date DESC, se.expense_id DESC';
    $eStmt   = $pdo->prepare($sqlExp);
    $eStmt->execute($paramsExp);
    $expenses = $eStmt->fetchAll();

    if ($expenses) {
        $expIds = array_map(fn($e) => (int)$e['expense_id'], $expenses);
        $in     = implode(',', array_fill(0, count($expIds), '?'));
        $sStmt  = $pdo->prepare(
            "SELECT es.*, u.full_name
               FROM expense_splits es
               JOIN Users u ON u.user_id = es.user_id
              WHERE es.expense_id IN ({$in})
              ORDER BY u.full_name ASC"
        );
        $sStmt->execute($expIds);
        foreach ($sStmt->fetchAll() as $sp) {
            $splitsByExp[(int)$sp['expense_id']][] = $sp;
        }
    }

    $stStmt = $pdo->prepare(
        'SELECT st.*, up.full_name AS payer_name, ur.full_name AS payee_name
           FROM settlements st
           JOIN Users up ON up.user_id = st.payer_id
           JOIN Users ur ON ur.user_id = st.payee_id
          WHERE st.property_id = ?
          ORDER BY st.settled_at DESC, st.settlement_id DESC
          LIMIT 15'
    );
    $stStmt->execute([$selectedPid]);
    $settlements = $stStmt->fetchAll();

    // ---- Analytics & Insights (CTEs + MySQL 8.0 Window Functions) ----
    $anStmt = $pdo->prepare(
        "WITH monthly_cat_totals AS (
            SELECT
                DATE_FORMAT(expense_date, '%Y-%m') AS bill_month,
                category,
                SUM(total_amount) AS cat_spend
            FROM shared_expenses
            WHERE property_id = ?
            GROUP BY DATE_FORMAT(expense_date, '%Y-%m'), category
        ),
        cat_analytics AS (
            SELECT
                bill_month,
                category,
                cat_spend,
                SUM(cat_spend) OVER (PARTITION BY bill_month) AS month_total,
                ROUND(cat_spend * 100.0 / NULLIF(SUM(cat_spend) OVER (PARTITION BY bill_month), 0), 1) AS pct_share
            FROM monthly_cat_totals
        ),
        month_trend AS (
            SELECT DISTINCT
                bill_month,
                month_total,
                LAG(month_total) OVER (ORDER BY bill_month) AS prev_month_total
            FROM cat_analytics
        )
        SELECT
            ca.bill_month,
            ca.category,
            ca.cat_spend,
            ca.month_total,
            ca.pct_share,
            mt.prev_month_total
        FROM cat_analytics ca
        JOIN month_trend mt ON mt.bill_month = ca.bill_month
        ORDER BY ca.bill_month DESC, ca.cat_spend DESC"
    );
    $anStmt->execute([$selectedPid]);
    $analyticsRows = $anStmt->fetchAll();

    $latestMonth      = $analyticsRows[0]['bill_month'] ?? null;
    $latestCats       = $latestMonth ? array_values(array_filter($analyticsRows, fn($r) => $r['bill_month'] === $latestMonth)) : [];
    $latestMonthTotal = $latestCats ? (float)$latestCats[0]['month_total'] : 0.0;
    $prevMonthTotal   = ($latestCats && $latestCats[0]['prev_month_total'] !== null) ? (float)$latestCats[0]['prev_month_total'] : null;

    $rankStmt = $pdo->prepare(
        "SELECT
            u.user_id,
            u.full_name,
            SUM(se.total_amount) AS paid_sum,
            RANK() OVER (ORDER BY SUM(se.total_amount) DESC) AS spend_rank
         FROM shared_expenses se
         JOIN Users u ON u.user_id = se.paid_by_user_id
         WHERE se.property_id = ?
         GROUP BY u.user_id, u.full_name
         ORDER BY spend_rank ASC"
    );
    $rankStmt->execute([$selectedPid]);
    $spenderRanks = $rankStmt->fetchAll();
    $topSpender   = $spenderRanks[0] ?? null;
}

$pageTitle = 'Splitwise / Bills';
require __DIR__ . '/header.php';
?>
<section class="hero">
    <div>
        <h1>Splitwise / Shared Bills</h1>
        <p class="muted">Track shared flatmate expenses, net balances, and settle debts atomically</p>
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

<!-- ============ 3 KPI Summary Cards (from v_flatmate_net_balances) ============ -->
<?php
$net = (float)$mySummary['net_balance'];
$netClass = $net > 0.01 ? 'good' : ($net < -0.01 ? 'bad' : '');
?>
<div class="kpi-grid">
    <div class="kpi-card">
        <span class="label">You Paid</span>
        <div class="kpi-value">₹<?= number_format((float)$mySummary['total_paid'], 2) ?></div>
        <div class="kpi-sub muted">Expenses + settlements paid</div>
    </div>
    <div class="kpi-card">
        <span class="label">Your Total Share</span>
        <div class="kpi-value">₹<?= number_format((float)$mySummary['total_owed'], 2) ?></div>
        <div class="kpi-sub muted">Your splits + settlements received</div>
    </div>
    <div class="kpi-card">
        <span class="label">Net Balance</span>
        <div class="kpi-value score <?= $netClass ?>" style="font-size:1.5rem;margin-bottom:0;">
            <?= $net >= 0 ? '+' : '-' ?>₹<?= number_format(abs($net), 2) ?>
        </div>
        <div class="kpi-sub">
            <?php if ($net > 0.01): ?>
                <span class="tag tag-open">You are owed</span>
            <?php elseif ($net < -0.01): ?>
                <span class="tag tag-pending">You owe</span>
            <?php else: ?>
                <span class="tag">All settled up</span>
            <?php endif; ?>
        </div>
    </div>
</div>

<div class="grid-2-cols">
    <!-- ============ Simplified Debt Matrix ============ -->
    <section class="card">
        <h2>Who Owes Whom (Simplified)</h2>
        <?php if (!$transfers): ?>
            <p class="muted">All flatmates are settled up! No pending transfers.</p>
        <?php else: ?>
            <div class="debt-list">
                <?php foreach ($transfers as $t): ?>
                <div class="debt-item">
                    <div>
                        <strong><?= e($t['from_name']) ?></strong>
                        <span class="muted">pays</span>
                        <strong><?= e($t['to_name']) ?></strong>
                        <div class="price" style="font-size:1rem;">₹<?= number_format($t['amount'], 2) ?></div>
                    </div>
                    <form method="post" class="debt-form" data-confirm="Settle ₹<?= number_format($t['amount'], 2) ?> from <?= e($t['from_name']) ?> to <?= e($t['to_name']) ?>?">
                        <?= csrf_field() ?>
                        <input type="hidden" name="property_id" value="<?= $selectedPid ?>">
                        <input type="hidden" name="payer_id" value="<?= $t['from_id'] ?>">
                        <input type="hidden" name="payee_id" value="<?= $t['to_id'] ?>">
                        <input type="hidden" name="amount" value="<?= number_format($t['amount'], 2, '.', '') ?>">
                        <select name="payment_method" aria-label="Payment method">
                            <option value="UPI">UPI</option>
                            <option value="Cash">Cash</option>
                            <option value="Bank Transfer">Bank Transfer</option>
                        </select>
                        <button name="action" value="settle_up" class="btn btn-sm">Settle Up</button>
                    </form>
                </div>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>

        <h3 style="margin-top:18px;">Flatmate Balances (<code>v_flatmate_net_balances</code>)</h3>
        <div class="table-wrap">
            <table>
                <thead><tr><th>Flatmate</th><th>Paid</th><th>Share</th><th>Net</th></tr></thead>
                <tbody>
                <?php foreach ($members as $m): $mb = (float)$m['net_balance']; ?>
                    <tr>
                        <td><?= e($m['full_name']) ?></td>
                        <td>₹<?= number_format((float)$m['total_paid'], 0) ?></td>
                        <td>₹<?= number_format((float)$m['total_owed'], 0) ?></td>
                        <td>
                            <span class="tag <?= $mb > 0.01 ? 'tag-open' : ($mb < -0.01 ? 'tag-pending' : '') ?>">
                                <?= $mb >= 0 ? '+' : '-' ?>₹<?= number_format(abs($mb), 0) ?>
                            </span>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </section>

    <!-- ============ Add Expense Form (PDO ACID Transaction) ============ -->
    <section class="card">
        <h2>Add Shared Expense</h2>
        <form method="post" id="expenseForm" data-validate novalidate>
            <?= csrf_field() ?>
            <input type="hidden" name="property_id" value="<?= $selectedPid ?>">
            <label>Title <input name="title" required maxlength="120" placeholder="e.g. Monthly Wi-Fi Bill"></label>
            <div class="grid-2">
                <label>Category
                    <select name="category">
                        <?php foreach ($categories as $c): ?>
                            <option value="<?= e($c) ?>"><?= e($c) ?></option>
                        <?php endforeach; ?>
                    </select>
                </label>
                <label>Total Amount (₹)
                    <input type="number" name="total_amount" id="expTotalAmount" min="1" step="0.01" required placeholder="1200">
                </label>
                <label>Date
                    <input type="date" name="expense_date" required value="<?= date('Y-m-d') ?>">
                </label>
                <label>Paid By
                    <select name="paid_by_user_id">
                        <?php foreach ($members as $m): ?>
                            <option value="<?= (int)$m['user_id'] ?>" <?= (int)$m['user_id'] === $me ? 'selected' : '' ?>>
                                <?= e($m['full_name']) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </label>
            </div>

            <label>Split Mode
                <select name="split_type" id="splitTypeSelect">
                    <option value="EQUAL">Equal Split (All <?= count($members) ?> flatmates)</option>
                    <option value="EXACT">Exact Amounts</option>
                </select>
            </label>

            <div class="exact-splits hidden" id="exactSplitsBox">
                <?php foreach ($members as $m): ?>
                <div class="exact-row">
                    <span><?= e($m['full_name']) ?></span>
                    <input type="number" class="exact-input" name="splits[<?= (int)$m['user_id'] ?>]" min="0" step="0.01" value="0">
                </div>
                <?php endforeach; ?>
                <div class="small muted" id="exactSplitStatus">Sum: ₹0.00 / ₹0.00</div>
            </div>

            <button name="action" value="add_expense" class="btn btn-block">Add Expense</button>
        </form>
    </section>
</div>

<!-- ============ Analytics & Insights (CTEs + Window Functions) ============ -->
<?php if (!empty($latestCats)): ?>
<section class="card">
    <div class="room-head" style="margin-bottom:14px;">
        <div>
            <h2 style="margin-bottom:2px;">Analytics &amp; Insights</h2>
            <p class="muted small" style="margin-bottom:0;">
                Month: <strong><?= e(date('M Y', strtotime($latestMonth . '-01'))) ?></strong> · Powered by SQL CTEs &amp; Window Functions (<code>SUM() OVER</code>, <code>LAG()</code>, <code>RANK()</code>)
            </p>
        </div>
        <?php if ($topSpender): ?>
            <span class="tag tag-open">Top Contributor: <?= e($topSpender['full_name']) ?> (₹<?= number_format((float)$topSpender['paid_sum'], 0) ?>)</span>
        <?php endif; ?>
    </div>

    <div class="analytics-grid">
        <div class="progress-list">
            <?php foreach ($latestCats as $cat): ?>
            <div>
                <div class="progress-head">
                    <span><strong><?= e($cat['category']) ?></strong></span>
                    <span class="muted">₹<?= number_format((float)$cat['cat_spend'], 0) ?> (<?= e($cat['pct_share']) ?>%)</span>
                </div>
                <div class="progress-track">
                    <div class="progress-fill" style="width: <?= min(100, (float)$cat['pct_share']) ?>%;"></div>
                </div>
            </div>
            <?php endforeach; ?>
        </div>

        <div>
            <div class="insight-stat-box">
                <span class="muted small">Monthly Total Spend</span>
                <div class="kpi-value" style="margin:4px 0;">₹<?= number_format($latestMonthTotal, 2) ?></div>
                <?php if ($prevMonthTotal !== null && $prevMonthTotal > 0):
                    $momPct = round((($latestMonthTotal - $prevMonthTotal) / $prevMonthTotal) * 100, 1);
                ?>
                    <span class="tag <?= $momPct <= 0 ? 'tag-open' : 'tag-pending' ?>">
                        <?= $momPct >= 0 ? '+' : '' ?><?= $momPct ?>% vs previous month (₹<?= number_format($prevMonthTotal, 0) ?>)
                    </span>
                <?php else: ?>
                    <span class="muted small">No prior month data for MoM comparison</span>
                <?php endif; ?>
            </div>

            <?php if ($spenderRanks): ?>
            <div class="insight-stat-box">
                <span class="muted small">Contributor Ranking (<code>RANK() OVER</code>)</span>
                <ul class="list" style="margin-top:8px;">
                    <?php foreach ($spenderRanks as $sr): ?>
                        <li style="display:flex;justify-content:space-between;padding:6px 0;">
                            <span>#<?= (int)$sr['spend_rank'] ?> <?= e($sr['full_name']) ?></span>
                            <strong>₹<?= number_format((float)$sr['paid_sum'], 0) ?></strong>
                        </li>
                    <?php endforeach; ?>
                </ul>
            </div>
            <?php endif; ?>
        </div>
    </div>
</section>
<?php endif; ?>

<!-- ============ Expense History ============ -->
<section class="card">
    <div class="hero" style="margin-bottom:12px;">
        <h2>Expense History</h2>
        <form method="get" class="inline-form">
            <input type="hidden" name="property_id" value="<?= $selectedPid ?>">
            <select name="category" onchange="this.form.submit()" aria-label="Filter by category">
                <option value="All">All categories</option>
                <?php foreach ($categories as $c): ?>
                    <option value="<?= e($c) ?>" <?= $catFilter === $c ? 'selected' : '' ?>><?= e($c) ?></option>
                <?php endforeach; ?>
            </select>
        </form>
    </div>

    <?php if (!$expenses): ?>
        <p class="muted">No shared expenses recorded for this filter yet.</p>
    <?php else: ?>
    <div class="table-wrap">
        <table>
            <thead>
                <tr><th>Date</th><th>Expense</th><th>Category</th><th>Paid By</th><th>Total</th><th>Splits</th><th>Status</th></tr>
            </thead>
            <tbody>
            <?php foreach ($expenses as $ex):
                $expSplits  = $splitsByExp[(int)$ex['expense_id']] ?? [];
                $allSettled = $expSplits && count(array_filter($expSplits, fn($s) => !(int)$s['is_settled'])) === 0;
            ?>
                <tr>
                    <td><?= e(date('d M', strtotime($ex['expense_date']))) ?></td>
                    <td><strong><?= e($ex['title']) ?></strong><br><small class="muted"><?= e($ex['split_type']) ?></small></td>
                    <td><span class="tag"><?= e($ex['category']) ?></span></td>
                    <td><?= e($ex['payer_name']) ?></td>
                    <td><strong>₹<?= number_format((float)$ex['total_amount'], 2) ?></strong></td>
                    <td>
                        <div class="split-pills">
                            <?php foreach ($expSplits as $sp): ?>
                                <span class="split-pill <?= (int)$sp['is_settled'] ? 'settled' : '' ?>">
                                    <?= e(explode(' ', $sp['full_name'])[0]) ?>: ₹<?= number_format((float)$sp['owed_amount'], 0) ?>
                                </span>
                            <?php endforeach; ?>
                        </div>
                    </td>
                    <td>
                        <span class="tag <?= $allSettled ? 'tag-open' : 'tag-pending' ?>">
                            <?= $allSettled ? 'Settled' : 'Unsettled' ?>
                        </span>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
    <?php endif; ?>
</section>

<!-- ============ Recent Settlements Ledger ============ -->
<section class="card">
    <h2>Recent Settlements</h2>
    <?php if (!$settlements): ?>
        <p class="muted">No settlements recorded yet.</p>
    <?php else: ?>
    <div class="table-wrap">
        <table>
            <thead><tr><th>When</th><th>From</th><th>To</th><th>Amount</th><th>Method</th></tr></thead>
            <tbody>
            <?php foreach ($settlements as $st): ?>
                <tr>
                    <td><?= e(date('d M Y, H:i', strtotime($st['settled_at']))) ?></td>
                    <td><?= e($st['payer_name']) ?></td>
                    <td><?= e($st['payee_name']) ?></td>
                    <td><strong>₹<?= number_format((float)$st['amount'], 2) ?></strong></td>
                    <td><span class="tag"><?= e($st['payment_method']) ?></span></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
    <?php endif; ?>
</section>

<?php endif; ?>
<?php require __DIR__ . '/footer.php'; ?>
