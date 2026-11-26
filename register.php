<?php
require __DIR__ . '/db.php';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();

    $name   = trim($_POST['full_name'] ?? '');
    $email  = trim($_POST['email'] ?? '');
    $pass   = $_POST['password'] ?? '';
    $gender = $_POST['gender'] ?? '';
    $role   = $_POST['role'] ?? 'seeker';
    $bMin   = (float)($_POST['budget_min'] ?? 0);
    $bMax   = (float)($_POST['budget_max'] ?? 0);

    $errors = [];
    if ($name === '')                                      $errors[] = 'Name is required.';
    if (!filter_var($email, FILTER_VALIDATE_EMAIL))        $errors[] = 'Valid email is required.';
    if (strlen($pass) < 6)                                 $errors[] = 'Password must be at least 6 characters.';
    if (!in_array($gender, ['Male', 'Female', 'Other'], true)) $errors[] = 'Select a gender.';
    if (!in_array($role, ['seeker', 'host', 'both'], true))    $errors[] = 'Invalid role.';
    if ($bMax <= 0 || $bMax < $bMin)                       $errors[] = 'Budget max must be positive and ≥ min.';

    if (!$errors) {
        $pdo = db();
        try {
            $pdo->beginTransaction();
            $pdo->prepare('INSERT INTO Users (full_name, email, password_hash, phone, gender, role) VALUES (?,?,?,?,?,?)')
                ->execute([$name, $email, password_hash($pass, PASSWORD_DEFAULT), trim($_POST['phone'] ?? '') ?: null, $gender, $role]);
            $uid = (int)$pdo->lastInsertId();

            $pdo->prepare('INSERT INTO User_Preferences
                (user_id, preferred_city, budget_min, budget_max, move_in_date, gender_pref, smoker, has_pets, food_pref, sleep_schedule, cleanliness)
                VALUES (?,?,?,?,?,?,?,?,?,?,?)')
                ->execute([
                    $uid,
                    trim($_POST['preferred_city'] ?? '') ?: null,
                    $bMin, $bMax,
                    ($_POST['move_in_date'] ?? '') ?: null,
                    $_POST['gender_pref'] ?? 'Any',
                    isset($_POST['smoker']) ? 1 : 0,
                    isset($_POST['has_pets']) ? 1 : 0,
                    $_POST['food_pref'] ?? 'Any',
                    $_POST['sleep_schedule'] ?? 'Flexible',
                    max(1, min(5, (int)($_POST['cleanliness'] ?? 3))),
                ]);
            $pdo->commit();

            login_user($uid);
            flash('success', 'Welcome, ' . $name . '!');
            redirect('index.php');
        } catch (PDOException $ex) {
            $pdo->rollBack();
            $errors[] = $ex->getCode() === '23000' ? 'That email is already registered.' : 'Could not register: ' . db_error_message($ex);
        }
    }
    foreach ($errors as $err) flash('error', $err);
}

$pageTitle = 'Register';
require __DIR__ . '/header.php';
?>
<section class="card narrow">
    <h1>Create account</h1>
    <form method="post" data-validate novalidate class="grid-2">
        <?= csrf_field() ?>
        <label>Full name <input name="full_name" required maxlength="100" value="<?= e($_POST['full_name'] ?? '') ?>"></label>
        <label>Email <input type="email" name="email" required value="<?= e($_POST['email'] ?? '') ?>"></label>
        <label>Password <input type="password" name="password" required minlength="6"></label>
        <label>Phone <input name="phone" pattern="[0-9]{10}" title="10 digits"></label>
        <label>Gender
            <select name="gender" required>
                <option value="">Select…</option><option>Male</option><option>Female</option><option>Other</option>
            </select>
        </label>
        <label>I am a
            <select name="role"><option value="seeker">Seeker</option><option value="host">Host</option><option value="both">Both</option></select>
        </label>

        <h3 class="span-2">Preferences</h3>
        <label>Preferred city <input name="preferred_city" maxlength="60" list="citySuggestions" placeholder="e.g. Pune, Noida"></label>
        <datalist id="citySuggestions">
            <option value="Bengaluru"><option value="Chennai"><option value="Delhi"><option value="Hyderabad">
            <option value="Jaipur"><option value="Mumbai"><option value="Noida"><option value="Pune">
        </datalist>
        <label>Move-in date <input type="date" name="move_in_date" data-future></label>
        <label>Budget min (₹) <input type="number" name="budget_min" min="0" step="500" value="0" data-budget-min></label>
        <label>Budget max (₹) <input type="number" name="budget_max" min="1000" step="500" required data-budget-max></label>
        <label>Flatmate gender
            <select name="gender_pref"><option>Any</option><option>Male</option><option>Female</option></select>
        </label>
        <label>Food
            <select name="food_pref"><option>Any</option><option>Veg</option><option>Non-Veg</option></select>
        </label>
        <label>Sleep schedule
            <select name="sleep_schedule"><option>Flexible</option><option>Early</option><option>Late</option></select>
        </label>
        <label>Cleanliness (1–5) <input type="number" name="cleanliness" min="1" max="5" value="3"></label>
        <label class="check"><input type="checkbox" name="smoker"> I smoke</label>
        <label class="check"><input type="checkbox" name="has_pets"> I have pets</label>

        <button class="btn btn-block span-2">Register</button>
    </form>
</section>
<?php require __DIR__ . '/footer.php'; ?>
