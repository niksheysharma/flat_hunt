<?php
require __DIR__ . '/db.php';

$pdo = db();

// ---- Filters (server-side) ----
$city     = trim($_GET['city'] ?? '');
$locality = trim($_GET['locality'] ?? '');
$maxRent  = (int)($_GET['max_rent'] ?? 0);
$amenity  = (int)($_GET['amenity'] ?? 0);

$where  = [];
$params = [];
if ($city !== '')     { $where[] = 'v.city = ?';          $params[] = $city; }
if ($locality !== '') { $where[] = 'v.locality LIKE ?';   $params[] = '%' . $locality . '%'; }
if ($maxRent > 0)     { $where[] = 'v.monthly_rent <= ?'; $params[] = $maxRent; }
if ($amenity > 0) {
    $where[]  = 'EXISTS (SELECT 1 FROM Property_Amenities pa WHERE pa.property_id = v.property_id AND pa.amenity_id = ?)';
    $params[] = $amenity;
}

$sql = 'SELECT v.* FROM v_active_room_listings v'
     . ($where ? ' WHERE ' . implode(' AND ', $where) : '')
     . ' ORDER BY v.created_at DESC';
$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$rooms = $stmt->fetchAll();

$dbCities  = $pdo->query('SELECT DISTINCT city FROM v_active_room_listings ORDER BY city')->fetchAll(PDO::FETCH_COLUMN);
$studentCities = ['Bengaluru', 'Chennai', 'Delhi', 'Hyderabad', 'Jaipur', 'Mumbai', 'Noida', 'Pune'];
$cities    = array_values(array_unique(array_merge($dbCities, $studentCities)));
sort($cities, SORT_NATURAL | SORT_FLAG_CASE);
$amenities = $pdo->query('SELECT amenity_id, name FROM Amenities ORDER BY name')->fetchAll();

$activeFilters = [];
if ($city !== '')     $activeFilters[] = 'City: ' . $city;
if ($locality !== '') $activeFilters[] = 'Locality: ' . $locality;
if ($maxRent > 0)     $activeFilters[] = 'Max rent: ' . money($maxRent);
if ($amenity > 0) {
    foreach ($amenities as $a) {
        if ((int)$a['amenity_id'] === $amenity) {
            $activeFilters[] = 'Amenity: ' . $a['name'];
            break;
        }
    }
}

$pageTitle = 'Browse rooms';
require __DIR__ . '/header.php';
?>
<section class="hero">
    <h1>Find your next flatmate</h1>
    <p class="muted" id="roomCount" data-total="<?= count($rooms) ?>"><?= count($rooms) ?> open room<?= count($rooms) === 1 ? '' : 's' ?> available</p>
</section>

<form class="filters card" method="get" id="filterForm">
    <label>City
        <select name="city">
            <option value="">All cities</option>
            <?php foreach ($cities as $c): ?>
                <option <?= $c === $city ? 'selected' : '' ?>><?= e($c) ?></option>
            <?php endforeach; ?>
        </select>
    </label>
    <label>Locality <input name="locality" value="<?= e($locality) ?>" placeholder="e.g. Sector 74, Viman Nagar"></label>
    <label>Max rent (₹) <input type="number" name="max_rent" id="maxRentInput" min="0" step="500" value="<?= $maxRent ?: '' ?>" placeholder="Any"></label>
    <label>Amenity
        <select name="amenity">
            <option value="0">Any</option>
            <?php foreach ($amenities as $a): ?>
                <option value="<?= (int)$a['amenity_id'] ?>" <?= $amenity === (int)$a['amenity_id'] ? 'selected' : '' ?>><?= e($a['name']) ?></option>
            <?php endforeach; ?>
        </select>
    </label>
    <div class="filter-actions">
        <button class="btn" id="applyFiltersBtn">Apply</button>
        <a href="index.php" class="btn btn-ghost">Reset</a>
    </div>
</form>

<div class="quick-row">
    <div class="budget-presets">
        <span class="muted small">Student budgets:</span>
        <?php foreach ([8000, 12000, 15000] as $preset): ?>
            <button type="button" class="preset-btn <?= $maxRent === $preset ? 'is-active' : '' ?>" data-budget="<?= $preset ?>">≤ ₹<?= number_format($preset) ?></button>
        <?php endforeach; ?>
    </div>
    <?php if ($activeFilters): ?>
    <div class="active-filters">
        <span class="muted small">Active:</span>
        <?php foreach ($activeFilters as $af): ?>
            <span class="filter-chip"><?= e($af) ?></span>
        <?php endforeach; ?>
        <a href="index.php" class="clear-link">Clear all</a>
    </div>
    <?php endif; ?>
</div>

<div class="toolbar">
    <div class="search-box">
        <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
            <circle cx="11" cy="11" r="8"></circle>
            <path d="m21 21-4.3-4.3"></path>
        </svg>
        <input type="search" id="quickSearch" placeholder="Search by property name or locality…" aria-label="Quick search">
    </div>
    <select id="sortBy" aria-label="Sort">
        <option value="newest">Newest</option>
        <option value="rent-asc">Rent: low → high</option>
        <option value="rent-desc">Rent: high → low</option>
        <option value="slots-desc">Most slots free</option>
    </select>
    <label class="check"><input type="checkbox" id="privateOnly"> Private only</label>
</div>

<?php if (!$rooms): ?>
    <div class="empty">
        <p>No rooms match these filters.</p>
        <a href="index.php" class="btn btn-ghost btn-sm">Reset filters</a>
    </div>
<?php else: ?>
<div class="grid" id="roomGrid">
    <?php foreach ($rooms as $r): ?>
    <article class="card room-card"
             data-rent="<?= (float)$r['monthly_rent'] ?>"
             data-slots="<?= (int)$r['available_slots'] ?>"
             data-created="<?= strtotime($r['created_at']) ?>"
             data-type="<?= e($r['room_type']) ?>"
             data-text="<?= e(strtolower($r['property_title'] . ' ' . $r['room_label'] . ' ' . $r['locality'] . ' ' . $r['city'] . ' ' . $r['amenities'])) ?>">
        <div class="room-body">
            <div class="room-top-meta">
                <span class="room-kind"><?= e($r['room_type']) ?><?php if (!empty($r['property_type'])): ?> · <?= e($r['property_type']) ?><?php endif; ?></span>
                <span class="price"><?= money($r['monthly_rent']) ?><small>/mo</small></span>
            </div>
            <h3><a href="room.php?id=<?= (int)$r['room_id'] ?>"><?= e($r['room_label']) ?></a></h3>
            <p class="room-apt"><?= e($r['property_title']) ?></p>
            <p class="loc"><?= e($r['locality']) ?>, <?= e($r['city']) ?></p>
            <p class="room-facts">
                <?= (int)$r['available_slots'] ?>/<?= (int)$r['total_slots'] ?> slots · From <?= e(date('d M', strtotime($r['available_from']))) ?> · <?= e($r['gender_pref']) ?>
            </p>
            <?php if ($r['amenities']): ?>
                <p class="amenities small"><?= e($r['amenities']) ?></p>
            <?php endif; ?>
            <div class="room-foot">
                <a class="btn btn-block" href="room.php?id=<?= (int)$r['room_id'] ?>">View room</a>
            </div>
        </div>
    </article>
    <?php endforeach; ?>
</div>
<div class="empty hidden" id="noClientMatch">
    <p>No rooms match your quick search.</p>
    <button type="button" class="btn btn-ghost btn-sm" id="clearQuickSearch">Clear search</button>
</div>
<?php endif; ?>

<?php require __DIR__ . '/footer.php'; ?>
