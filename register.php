<?php
require_once 'includes/bootstrap.php';
/** @var resource $conn  database connection created in includes/db.php */

if (currentUser() !== null) {
    redirect('dashboard.php');
}

$skillLevels = ['Beginner', 'Intermediate', 'Advanced'];
$errors = [];

$firstName = trim($_POST['first_name'] ?? '');
$lastName = trim($_POST['last_name'] ?? '');
$email = trim($_POST['email'] ?? '');
$mobileNumber = nullIfEmpty(trim($_POST['mobile_number'] ?? ''));
$skillLevel = nullIfEmpty($_POST['skill_level'] ?? '');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    checkCsrf();

    $password = $_POST['password'] ?? '';
    $isQuickForm = isset($_POST['quick']);   // the short form on the home page has no confirm box

    if ($firstName === '' || $lastName === '' || $email === '' || $password === '') {
        $errors[] = "Please fill in all required fields.";
    }
    if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $errors[] = "Please enter a valid email address.";
    }
    if ($password !== '' && strlen($password) < 8) {
        $errors[] = "Password must be at least 8 characters.";
    }
    if (!$isQuickForm && $password !== ($_POST['confirm_password'] ?? '')) {
        $errors[] = "Passwords do not match.";
    }
    if ($skillLevel !== null && !in_array($skillLevel, $skillLevels, true)) {
        $errors[] = "Invalid skill level.";
    }

    if (count($errors) === 0) {
        $passwordHash = password_hash($password, PASSWORD_DEFAULT);

        sqlsrv_begin_transaction($conn);

        // 1) user account
        $sql = "INSERT INTO PickleballData.Users (Email, PasswordHash, FirstName, LastName, MobileNumber, Role, SkillLevel)
                OUTPUT INSERTED.UserID
                VALUES (?, ?, ?, ?, ?, 'player', ?)";
        $params = [$email, $passwordHash, $firstName, $lastName, $mobileNumber, $skillLevel];
        $stmt = sqlsrv_query($conn, $sql, $params);

        if ($stmt === false) {
            sqlsrv_rollback($conn);
            $sqlErrors = sqlsrv_errors();
            foreach ($sqlErrors as $sqlError) {
                if ($sqlError['SQLSTATE'] === '23000') {
                    $errors[] = "That email is already registered. Please log in instead.";
                    break;
                }
            }
            if (count($errors) === 0) {
                die(print_r($sqlErrors, true));
            }
        } else {
            sqlsrv_fetch($stmt);
            $userId = sqlsrv_get_field($stmt, 0);
            sqlsrv_free_stmt($stmt);

            // 2) optional avatar
            $uploadError = null;
            $avatarPath = saveImage('avatar', $userId, 'avatar', $uploadError);
            if ($uploadError) {
                sqlsrv_rollback($conn);
                $errors[] = $uploadError;
            } else {
                if ($avatarPath) {
                    $sql = "UPDATE PickleballData.Users SET AvatarPath = ? WHERE UserID = ?";
                    $stmt = sqlsrv_query($conn, $sql, [$avatarPath, $userId]);
                    if ($stmt === false) {
                        sqlsrv_rollback($conn);
                        die(print_r(sqlsrv_errors(), true));
                    }
                    sqlsrv_free_stmt($stmt);
                }

                sqlsrv_commit($conn);
                loginUser($conn, $userId);
                setFlash('success', 'Account created! Welcome to Courtvanta,' . $firstName . '.');
                redirect('dashboard.php');
            }
        }
    }
}

$pageTitle = 'Register as Player';
$activeNav = 'register';
include 'includes/header.php';
?>

<section class="auth-v2-wrap">
    <div class="auth-v2 reg-v2">
        <!-- left: photo with the benefits -->
        <div class="auth-v2-photo">
            <img src="<?= BASE_URL ?>uploads/venue/picklezone_court.jpg" alt="">
            <div class="auth-v2-pitch">
                <span class="eyebrow"><span class="dot"></span> Free for players</span>
                <h1>Register<br><span class="hl">now!</span></h1>
                <p>One account to book courts by the hour, join open plays, and keep every receipt.</p>
                <ul class="way-points reg-points">
                    <li>Book courts at partner venues across the Philippines</li>
                    <li>Join open plays and meet new players</li>
                    <li>All your receipts and history in one place</li>
                </ul>
            </div>
        </div>

        <!-- right: sign-up form -->
        <div class="auth-v2-form">
            <div class="auth-v2-inner reg-inner">
                <h2>Player sign up</h2>
                <p class="muted" style="margin-top:0">Already have an account? <a href="<?= BASE_URL ?>login.php" style="font-weight:700">Log in</a></p>

                <?php if ($errors): ?>
                    <ul class="error-list">
                        <?php foreach ($errors as $error): ?><li><?= e($error) ?></li><?php endforeach; ?>
                    </ul>
                <?php endif; ?>

                <form method="post" enctype="multipart/form-data">
                    <?= csrfField() ?>

                    <div class="reg-step"><span>1</span> Your account</div>
                    <div class="form-row">
                        <div class="field">
                            <label for="first_name">First name *</label>
                            <input id="first_name" name="first_name" value="<?= e($firstName) ?>" required maxlength="50" placeholder="Juan">
                        </div>
                        <div class="field">
                            <label for="last_name">Last name *</label>
                            <input id="last_name" name="last_name" value="<?= e($lastName) ?>" required maxlength="50" placeholder="Dela Cruz">
                        </div>
                    </div>
                    <div class="form-row">
                        <div class="field">
                            <label for="email">Email *</label>
                            <div class="icon-input">
                                <svg viewBox="0 0 24 24" aria-hidden="true"><rect x="3" y="5" width="18" height="14" rx="3"/><path d="m4 7 8 6 8-6"/></svg>
                                <input id="email" type="email" name="email" value="<?= e($email) ?>" required maxlength="120" placeholder="you@email.com">
                            </div>
                        </div>
                        <div class="field">
                            <label for="mobile_number">Mobile number</label>
                            <div class="icon-input">
                                <svg viewBox="0 0 24 24" aria-hidden="true"><rect x="6" y="2.5" width="12" height="19" rx="3"/><path d="M11 18h2"/></svg>
                                <input id="mobile_number" name="mobile_number" value="<?= e($mobileNumber) ?>" maxlength="20" placeholder="09XXXXXXXXX">
                            </div>
                        </div>
                    </div>
                    <div class="form-row">
                        <div class="field">
                            <label for="password">Password *</label>
                            <div class="icon-input">
                                <svg viewBox="0 0 24 24" aria-hidden="true"><rect x="4" y="10" width="16" height="11" rx="3"/><path d="M8 10V7a4 4 0 0 1 8 0v3"/></svg>
                                <input id="password" type="password" name="password" required minlength="8" placeholder="8+ characters">
                                <button class="show-pass" type="button" data-toggle-password="#password" aria-label="Show password">Show</button>
                            </div>
                        </div>
                        <div class="field">
                            <label for="confirm_password">Confirm password *</label>
                            <div class="icon-input">
                                <svg viewBox="0 0 24 24" aria-hidden="true"><rect x="4" y="10" width="16" height="11" rx="3"/><path d="M8 10V7a4 4 0 0 1 8 0v3"/></svg>
                                <input id="confirm_password" type="password" name="confirm_password" required minlength="8" placeholder="Type it again">
                            </div>
                        </div>
                    </div>

                    <div class="reg-step"><span>2</span> Player profile <small>(optional)</small></div>
                    <div class="field">
                        <span class="label">Skill level</span>
                        <div class="check-group">
                            <label class="check-pill">
                                <input type="radio" name="skill_level" value="" <?= $skillLevel === null ? 'checked' : '' ?>>
                                <span>Not sure yet</span>
                            </label>
                            <?php foreach ($skillLevels as $level): ?>
                                <label class="check-pill">
                                    <input type="radio" name="skill_level" value="<?= $level ?>" <?= $skillLevel === $level ? 'checked' : '' ?>>
                                    <span><?= $level ?></span>
                                </label>
                            <?php endforeach; ?>
                        </div>
                    </div>
                    <div class="field">
                        <span class="label">Profile photo</span>
                        <label class="upload-box" for="avatar">
                            <img id="avatarPreview" src="<?= BASE_URL ?>assets/img/ball.svg" alt="">
                            <span><strong>Choose a photo</strong><small>JPG, JPEG or PNG, max 5MB</small></span>
                            <input id="avatar" type="file" name="avatar" accept=".jpg,.jpeg,.png,image/jpeg,image/png" data-preview="#avatarPreview">
                        </label>
                    </div>

                    <button class="btn btn-lime btn-block join-btn" type="submit">Create my account <span class="arrow">&rarr;</span></button>
                    <p class="small muted center" style="margin:14px 0 0">Own a venue instead? <a href="<?= BASE_URL ?>register_venue.php" style="font-weight:700">List it here</a></p>
                </form>
            </div>
        </div>
    </div>
</section>

<?php include 'includes/footer.php'; ?>