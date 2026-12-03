<?php
require_once 'includes/bootstrap.php';
/** @var resource $conn  database connection created in includes/db.php */
requireRole('player');

$user = currentUser();
$skillLevels = ['Beginner', 'Intermediate', 'Advanced'];
$errors = [];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    checkCsrf();

    $firstName = trim($_POST['first_name'] ?? '');
    $lastName = trim($_POST['last_name'] ?? '');
    $mobileNumber = nullIfEmpty(trim($_POST['mobile_number'] ?? ''));
    $skillLevel = nullIfEmpty($_POST['skill_level'] ?? '');
    $newPassword = $_POST['new_password'] ?? '';

    if ($firstName === '' || $lastName === '') {
        $errors[] = "First and last name are required.";
    }
    if ($skillLevel !== null && !in_array($skillLevel, $skillLevels, true)) {
        $errors[] = "Invalid skill level.";
    }
    if ($newPassword !== '' && strlen($newPassword) < 8) {
        $errors[] = "New password must be at least 8 characters.";
    }
    if ($newPassword !== '' && $newPassword !== ($_POST['confirm_password'] ?? '')) {
        $errors[] = "New passwords do not match.";
    }

    $uploadError = null;
    $avatarPath = null;
    if (count($errors) === 0) {
        $avatarPath = saveImage('avatar', $user['UserID'], 'avatar', $uploadError);
        if ($uploadError) {
            $errors[] = $uploadError;
        }
    }

    if (count($errors) === 0) {
        sqlsrv_begin_transaction($conn);

        // 1) basic details (keep the old photo when no new one was uploaded)
        $sql = "UPDATE PickleballData.Users
                SET FirstName = ?, LastName = ?, MobileNumber = ?, SkillLevel = ?,
                    AvatarPath = COALESCE(?, AvatarPath)
                WHERE UserID = ?";
        $params = [$firstName, $lastName, $mobileNumber, $skillLevel, $avatarPath, $user['UserID']];
        $stmt = sqlsrv_query($conn, $sql, $params);
        if ($stmt === false) {
            sqlsrv_rollback($conn);
            die(print_r(sqlsrv_errors(), true));
        }
        sqlsrv_free_stmt($stmt);

        // 2) password (only when a new one was typed)
        if ($newPassword !== '') {
            $sql = "UPDATE PickleballData.Users SET PasswordHash = ? WHERE UserID = ?";
            $stmt = sqlsrv_query($conn, $sql, [password_hash($newPassword, PASSWORD_DEFAULT), $user['UserID']]);
            if ($stmt === false) {
                sqlsrv_rollback($conn);
                die(print_r(sqlsrv_errors(), true));
            }
            sqlsrv_free_stmt($stmt);
        }

        sqlsrv_commit($conn);

        loginUser($conn, $user['UserID']);   // refresh the name stored in the session
        setFlash('success', 'Profile updated.');
        redirect('dashboard.php');
    }
}

// current values
$sql = "SELECT FirstName, LastName, Email, MobileNumber, SkillLevel, AvatarPath, CreatedAt FROM PickleballData.Users WHERE UserID = ?";
$stmt = sqlsrv_query($conn, $sql, [$user['UserID']]);
if ($stmt === false) {
    die(print_r(sqlsrv_errors(), true));
}
$profile = sqlsrv_fetch_array($stmt, SQLSRV_FETCH_ASSOC);
sqlsrv_free_stmt($stmt);

$pageTitle = 'Edit Profile';
$activeNav = 'profile';
include 'includes/header.php';
?>

<form method="post" enctype="multipart/form-data">
    <?= csrfField() ?>

    <!-- ================= PROFILE BANNER ================= -->
    <section class="op-hero-wrap">
        <div class="pf-banner">
            <label class="pf-avatar" for="avatar" title="Change photo">
                <img id="avatarPreview" src="<?= $profile['AvatarPath'] ? BASE_URL . e($profile['AvatarPath']) : BASE_URL . 'assets/img/ball.svg' ?>" alt="Your photo">
                <span class="pf-avatar-edit">
                    <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M4 8h3l2-3h6l2 3h3v11H4z"/><circle cx="12" cy="13" r="3.5"/></svg>
                </span>
                <input id="avatar" type="file" name="avatar" accept=".jpg,.jpeg,.png,image/jpeg,image/png" data-preview="#avatarPreview">
            </label>
            <div class="pf-who">
                <span class="eyebrow"><span class="dot"></span> Edit profile</span>
                <h1><?= e($profile['FirstName'] . ' ' . $profile['LastName']) ?></h1>
                <div class="pf-tags">
                    <span><?= e($profile['SkillLevel'] ?? 'Skill level not set') ?></span>
                    <span>Member since <?= date('M Y', strtotime($profile['CreatedAt'])) ?></span>
                </div>
                <p class="small" style="margin:12px 0 0;opacity:.7">Tap your photo to change it &middot; JPG, JPEG or PNG, max 5MB</p>
            </div>
        </div>
    </section>

    <!-- ================= FORM ================= -->
    <section class="band band-cream" style="padding-top:40px">
        <div class="pf-card">
            <?php if ($errors): ?>
                <ul class="error-list">
                    <?php foreach ($errors as $error): ?><li><?= e($error) ?></li><?php endforeach; ?>
                </ul>
            <?php endif; ?>

            <div class="reg-step"><span>1</span> Personal details</div>
            <div class="form-row">
                <div class="field">
                    <label for="first_name">First name</label>
                    <input id="first_name" name="first_name" value="<?= e($profile['FirstName']) ?>" required maxlength="50">
                </div>
                <div class="field">
                    <label for="last_name">Last name</label>
                    <input id="last_name" name="last_name" value="<?= e($profile['LastName']) ?>" required maxlength="50">
                </div>
            </div>
            <div class="form-row">
                <div class="field">
                    <label for="email">Email <small class="muted">(can't be changed)</small></label>
                    <div class="icon-input">
                        <svg viewBox="0 0 24 24" aria-hidden="true"><rect x="3" y="5" width="18" height="14" rx="3"/><path d="m4 7 8 6 8-6"/></svg>
                        <input id="email" value="<?= e($profile['Email']) ?>" disabled>
                    </div>
                </div>
                <div class="field">
                    <label for="mobile_number">Mobile number</label>
                    <div class="icon-input">
                        <svg viewBox="0 0 24 24" aria-hidden="true"><rect x="6" y="2.5" width="12" height="19" rx="3"/><path d="M11 18h2"/></svg>
                        <input id="mobile_number" name="mobile_number" value="<?= e($profile['MobileNumber']) ?>" maxlength="20" placeholder="09XXXXXXXXX">
                    </div>
                </div>
            </div>

            <div class="reg-step"><span>2</span> Skill level</div>
            <div class="check-group">
                <label class="check-pill">
                    <input type="radio" name="skill_level" value="" <?= $profile['SkillLevel'] === null ? 'checked' : '' ?>>
                    <span>Not sure yet</span>
                </label>
                <?php foreach ($skillLevels as $level): ?>
                    <label class="check-pill">
                        <input type="radio" name="skill_level" value="<?= $level ?>" <?= $profile['SkillLevel'] === $level ? 'checked' : '' ?>>
                        <span><?= $level ?></span>
                    </label>
                <?php endforeach; ?>
            </div>
            <p class="hint small muted" style="margin:10px 0 0">Shown on open play rosters so others know your level.</p>

            <div class="reg-step"><span>3</span> Change password <small>(optional)</small></div>
            <div class="form-row">
                <div class="field">
                    <label for="password">New password</label>
                    <div class="icon-input">
                        <svg viewBox="0 0 24 24" aria-hidden="true"><rect x="4" y="10" width="16" height="11" rx="3"/><path d="M8 10V7a4 4 0 0 1 8 0v3"/></svg>
                        <input id="password" type="password" name="new_password" minlength="8" autocomplete="new-password" placeholder="Leave blank to keep">
                        <button class="show-pass" type="button" data-toggle-password="#password" aria-label="Show password">Show</button>
                    </div>
                </div>
                <div class="field">
                    <label for="confirm_password">Confirm new password</label>
                    <div class="icon-input">
                        <svg viewBox="0 0 24 24" aria-hidden="true"><rect x="4" y="10" width="16" height="11" rx="3"/><path d="M8 10V7a4 4 0 0 1 8 0v3"/></svg>
                        <input id="confirm_password" type="password" name="confirm_password" minlength="8" autocomplete="new-password" placeholder="Type it again">
                    </div>
                </div>
            </div>

            <div class="pf-actions">
                <a class="btn btn-outline" href="<?= BASE_URL ?>dashboard.php">Cancel</a>
                <button class="btn btn-lime" type="submit">Save changes <span class="arrow">&rarr;</span></button>
            </div>
        </div>
    </section>
</form>

<?php include 'includes/footer.php'; ?>