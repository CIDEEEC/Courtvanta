<?php
require_once 'includes/bootstrap.php';
/** @var resource $conn  database connection created in includes/db.php */

if (currentUser() !== null) {
    redirect(isRole('manager') ? 'manager/index.php' : 'dashboard.php');
}

$error = null;
$email = '';
$next = $_GET['next'] ?? $_POST['next'] ?? '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    checkCsrf();

    $email = trim($_POST['email'] ?? '');
    $password = $_POST['password'] ?? '';

    if ($email === '' || $password === '') {
        $error = "Please enter your email and password.";
    } else {
        $sql = "SELECT UserID, PasswordHash, Role FROM PickleballData.Users WHERE Email = ?";
        $stmt = sqlsrv_query($conn, $sql, [$email]);
        if ($stmt === false) {
            die(print_r(sqlsrv_errors(), true));
        }
        $account = sqlsrv_fetch_array($stmt, SQLSRV_FETCH_ASSOC);
        sqlsrv_free_stmt($stmt);

        if (!$account || !password_verify($password, $account['PasswordHash'])) {
            $error = "Incorrect email or password.";
        } else {
            loginUser($conn, $account['UserID']);
            setFlash('success', 'Welcome back, ' . currentUser()['FirstName'] . '!');

            // only allow redirects inside this website
            if ($next !== '' && strpos($next, BASE_URL) === 0) {
                header('Location: ' . $next);
                exit;
            }
            redirect($account['Role'] === 'manager' ? 'manager/index.php' : 'dashboard.php');
        }
    }
}

// partner venue logos for the left panel
$stmt = sqlsrv_query($conn, "SELECT VenueName, LogoPath FROM PickleballData.Venues ORDER BY VenueID");
if ($stmt === false) {
    die(print_r(sqlsrv_errors(), true));
}
$partnerVenues = [];
while ($row = sqlsrv_fetch_array($stmt, SQLSRV_FETCH_ASSOC)) {
    $partnerVenues[] = $row;
}
sqlsrv_free_stmt($stmt);

$pageTitle = 'Login';
$activeNav = 'login';
include 'includes/header.php';
?>

<section class="auth-v2-wrap">
    <div class="auth-v2">
        <!-- left: photo with welcome message -->
        <div class="auth-v2-photo">
            <img src="<?= BASE_URL ?>uploads/venue/alab_court.jpg" alt="">
            <div class="auth-v2-pitch">
                <span class="eyebrow"><span class="dot"></span> Players &amp; venue managers</span>
                <h1>Welcome<br><span class="hl">back!</span></h1>
                <p>Log in to book a court, join an open play, or manage your venue.</p>
                <div class="auth-v2-partners">
                    <div class="partner-logos" style="margin:0">
                        <?php foreach ($partnerVenues as $venue): ?>
                            <img src="<?= photoUrl($venue['LogoPath'], 'ball.svg') ?>" alt="<?= e($venue['VenueName']) ?>" title="<?= e($venue['VenueName']) ?>">
                        <?php endforeach; ?>
                    </div>
                    <span><?= count($partnerVenues) ?> partner venues nationwide</span>
                </div>
            </div>
        </div>

        <!-- right: login form -->
        <div class="auth-v2-form">
            <div class="auth-v2-inner">
                <h2>Log in</h2>
                <p class="muted" style="margin-top:0">Good to see you again. Enter your details below.</p>

                <?php if ($error): ?>
                    <div class="alert alert-error" style="margin:0 0 18px"><?= e($error) ?></div>
                <?php endif; ?>

                <form method="post">
                    <?= csrfField() ?>
                    <input type="hidden" name="next" value="<?= e($next) ?>">
                    <div class="field">
                        <label for="email">Email</label>
                        <div class="icon-input">
                            <svg viewBox="0 0 24 24" aria-hidden="true"><rect x="3" y="5" width="18" height="14" rx="3"/><path d="m4 7 8 6 8-6"/></svg>
                            <input id="email" type="email" name="email" value="<?= e($email) ?>" placeholder="you@email.com" required autofocus>
                        </div>
                    </div>
                    <div class="field">
                        <label for="password">Password</label>
                        <div class="icon-input">
                            <svg viewBox="0 0 24 24" aria-hidden="true"><rect x="4" y="10" width="16" height="11" rx="3"/><path d="M8 10V7a4 4 0 0 1 8 0v3"/></svg>
                            <input id="password" type="password" name="password" placeholder="Your password" required>
                            <button class="show-pass" type="button" data-toggle-password="#password" aria-label="Show password">Show</button>
                        </div>
                    </div>
                    <button class="btn btn-lime btn-block join-btn" type="submit">Log in <span class="arrow">&rarr;</span></button>
                </form>

                <div class="auth-v2-divider"><span>New to Courtvanta?</span></div>
                <div class="auth-v2-links">
                    <a class="btn btn-outline" href="<?= BASE_URL ?>register.php">Register as player</a>
                    <a class="btn btn-outline" href="<?= BASE_URL ?>register_venue.php">List your venue</a>
                </div>
            </div>
        </div>
    </div>
</section>

<?php include 'includes/footer.php'; ?>
