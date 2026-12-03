<?php
require_once 'includes/bootstrap.php';
/** @var resource $conn  database connection created in includes/db.php */

if (currentUser() !== null) {
    redirect(isRole('manager') ? 'manager/index.php' : 'dashboard.php');
}

$errors = [];

$firstName    = trim($_POST['first_name'] ?? '');
$lastName     = trim($_POST['last_name'] ?? '');
$email        = trim($_POST['email'] ?? '');
$mobileNumber = nullIfEmpty(trim($_POST['mobile_number'] ?? ''));
$venueName    = trim($_POST['venue_name'] ?? '');
$address      = trim($_POST['address'] ?? '');
$city         = trim($_POST['city'] ?? '');
$description  = nullIfEmpty(trim($_POST['description'] ?? ''));
$isOpen24     = isset($_POST['open_24']);
$openTime     = $_POST['open_time'] ?? '06:00';
$closeTime    = $_POST['close_time'] ?? '22:00';
$courtCount   = (int)($_POST['court_count'] ?? 2);
$hourlyRate   = $_POST['hourly_rate'] ?? '';       // weekday rate (Mon-Fri)
$weekendRate  = $_POST['weekend_rate'] ?? '';      // weekend rate (Sat-Sun)

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    checkCsrf();
    $password = $_POST['password'] ?? '';

    if ($firstName === '' || $lastName === '' || $email === '' || $password === ''
        || $venueName === '' || $address === '' || $city === '' || $hourlyRate === '' || $weekendRate === '') {
        $errors[] = "Please fill in all required fields.";
    }
    // 24 hours = saved as 00:00 to 23:59
    if ($isOpen24) {
        $openTime = '00:00';
        $closeTime = '23:59';
    }
    if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $errors[] = "Please enter a valid email address.";
    }
    if ($password !== '' && strlen($password) < 8) {
        $errors[] = "Password must be at least 8 characters.";
    }
    if ($password !== ($_POST['confirm_password'] ?? '')) {
        $errors[] = "Passwords do not match.";
    }
    if (!$isOpen24 && (!preg_match('/^\d{2}:00$/', $openTime) || !preg_match('/^\d{2}:00$/', $closeTime) || $closeTime <= $openTime)) {
        $errors[] = "Closing time must be later than opening time (whole hours only), or tick Open 24 hours.";
    }
    if ($courtCount < 1 || $courtCount > 20) {
        $errors[] = "Number of courts must be between 1 and 20.";
    }
    if ($hourlyRate !== '' && (!is_numeric($hourlyRate) || $hourlyRate < 0)) {
        $errors[] = "Weekday rate must be a positive number.";
    }
    if ($weekendRate !== '' && (!is_numeric($weekendRate) || $weekendRate < 0)) {
        $errors[] = "Weekend rate must be a positive number.";
    }

    if (count($errors) === 0) {
        $passwordHash = password_hash($password, PASSWORD_DEFAULT);

        sqlsrv_begin_transaction($conn);

        // 1) manager account
        $sql = "INSERT INTO PickleballData.Users (Email, PasswordHash, FirstName, LastName, MobileNumber, Role)
                OUTPUT INSERTED.UserID
                VALUES (?, ?, ?, ?, ?, 'manager')";
        $params = [$email, $passwordHash, $firstName, $lastName, $mobileNumber];
        $stmt = sqlsrv_query($conn, $sql, $params);

        if ($stmt === false) {
            sqlsrv_rollback($conn);
            $sqlErrors = sqlsrv_errors();
            foreach ($sqlErrors as $sqlError) {
                if ($sqlError['SQLSTATE'] === '23000') {
                    $errors[] = "That email is already registered. Please use a different one.";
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

            // 2) venue
            $sql = "INSERT INTO PickleballData.Venues (ManagerID, VenueName, Address, City, ContactNumber, Description, OpenTime, CloseTime)
                    OUTPUT INSERTED.VenueID
                    VALUES (?, ?, ?, ?, ?, ?, ?, ?)";
            $params = [$userId, $venueName, $address, $city, $mobileNumber, $description, $openTime, $closeTime];
            $stmt = sqlsrv_query($conn, $sql, $params);
            if ($stmt === false) {
                sqlsrv_rollback($conn);
                die(print_r(sqlsrv_errors(), true));
            }
            sqlsrv_fetch($stmt);
            $venueId = sqlsrv_get_field($stmt, 0);
            sqlsrv_free_stmt($stmt);

            // 3) pickleball courts: Court 1, Court 2, ...
            for ($number = 1; $number <= $courtCount; $number++) {
                $sql = "INSERT INTO PickleballData.Courts (VenueID, CourtName, HourlyRate, WeekendRate)
                        VALUES (?, ?, ?, ?)";
                $stmt = sqlsrv_query($conn, $sql, [$venueId, 'Court ' . $number, $hourlyRate, $weekendRate]);
                if ($stmt === false) {
                    sqlsrv_rollback($conn);
                    die(print_r(sqlsrv_errors(), true));
                }
                sqlsrv_free_stmt($stmt);
            }

            // 4) venue photo (optional)
            $uploadError = null;
            $photoPath = saveImage('venue_photo', $venueId, 'venue', $uploadError);
            if ($uploadError) {
                sqlsrv_rollback($conn);
                $errors[] = $uploadError;
            } else {
                if ($photoPath) {
                    $sql = "UPDATE PickleballData.Venues SET PhotoPath = ? WHERE VenueID = ?";
                    $stmt = sqlsrv_query($conn, $sql, [$photoPath, $venueId]);
                    if ($stmt === false) {
                        sqlsrv_rollback($conn);
                        die(print_r(sqlsrv_errors(), true));
                    }
                    sqlsrv_free_stmt($stmt);
                }

                sqlsrv_commit($conn);
                loginUser($conn, $userId);
                setFlash('success', $venueName . ' is now listed on Courtvanta!');
                redirect('manager/index.php');
            }
        }
    }
}

$pageTitle = 'Venue Registration';
include 'includes/header.php';
?>

<section class="auth-v2-wrap">
    <div class="auth-v2 reg-v2">
        <!-- left: photo with what managers get -->
        <div class="auth-v2-photo">
            <img src="<?= BASE_URL ?>uploads/venue/alab_court.jpg" alt="">
            <div class="auth-v2-pitch">
                <span class="eyebrow"><span class="dot"></span> For venue owners</span>
                <h1>List your<br><span class="hl">venue.</span></h1>
                <p>Put your pickleball courts in front of players all over the Philippines. Free to list, managed from one admin page.</p>
                <ul class="way-points reg-points">
                    <li>Players book your courts by the hour</li>
                    <li>Post open plays and see who joined</li>
                    <li>Set rates and block hours for maintenance</li>
                    <li>Track bookings and sales in one place</li>
                </ul>
            </div>
        </div>

        <!-- right: registration form -->
        <div class="auth-v2-form">
            <div class="auth-v2-inner reg-inner">
                <h2>Venue registration</h2>
                <p class="muted" style="margin-top:0">Already listed? <a href="<?= BASE_URL ?>login.php" style="font-weight:700">Log in</a></p>

                <?php if ($errors): ?>
                    <ul class="error-list">
                        <?php foreach ($errors as $error): ?><li><?= e($error) ?></li><?php endforeach; ?>
                    </ul>
                <?php endif; ?>

                <form method="post" enctype="multipart/form-data">
                    <?= csrfField() ?>

                    <!-- step 1 -->
                    <div class="reg-step"><span>1</span> Manager account</div>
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
                                <input id="email" type="email" name="email" value="<?= e($email) ?>" required maxlength="120" placeholder="venue@email.com">
                            </div>
                        </div>
                        <div class="field">
                            <label for="mobile_number">Contact number</label>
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

                    <!-- step 2 -->
                    <div class="reg-step"><span>2</span> Venue details</div>
                    <div class="field">
                        <label for="venue_name">Venue name *</label>
                        <div class="icon-input">
                            <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M3 21h18M5 21V9l7-5 7 5v12M9 21v-6h6v6"/></svg>
                            <input id="venue_name" name="venue_name" value="<?= e($venueName) ?>" required maxlength="100" placeholder="e.g. Sunrise Pickleball Club">
                        </div>
                    </div>
                    <div class="form-row">
                        <div class="field">
                            <label for="address">Street / barangay *</label>
                            <div class="icon-input">
                                <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M12 21s-7-6.2-7-11.5A7 7 0 0 1 19 9.5C19 14.8 12 21 12 21z"/><circle cx="12" cy="9.5" r="2.5"/></svg>
                                <input id="address" name="address" value="<?= e($address) ?>" required maxlength="200" placeholder="Brgy. Anabu">
                            </div>
                        </div>
                        <div class="field">
                            <label for="city">City / province *</label>
                            <input id="city" name="city" value="<?= e($city) ?>" required maxlength="60" placeholder="e.g. Quezon City, Metro Manila">
                        </div>
                    </div>
                    <div class="field">
                        <label for="description">Short description</label>
                        <textarea id="description" name="description" maxlength="500" placeholder="Indoor courts, LED lighting, paddle rentals..."><?= e($description) ?></textarea>
                    </div>
                    <!-- operating hours: fixed times, or open 24 hours -->
                    <span class="label">Time of operation *</span>
                    <label class="switch-row" for="open_24">
                        <input id="open_24" type="checkbox" name="open_24" value="1" <?= $isOpen24 ? 'checked' : '' ?> data-toggle-hours="#hoursRow">
                        <span class="switch" aria-hidden="true"></span>
                        <span><strong>Open 24 hours</strong><small>Players can book any hour, day and night</small></span>
                    </label>
                    <div class="form-row" id="hoursRow" <?= $isOpen24 ? 'hidden' : '' ?>>
                        <div class="field">
                            <label for="open_time">Opens at</label>
                            <input id="open_time" type="time" step="3600" name="open_time" value="<?= e($isOpen24 ? '06:00' : $openTime) ?>" <?= $isOpen24 ? '' : 'required' ?>>
                        </div>
                        <div class="field">
                            <label for="close_time">Closes at</label>
                            <input id="close_time" type="time" step="3600" name="close_time" value="<?= e($isOpen24 ? '22:00' : $closeTime) ?>" <?= $isOpen24 ? '' : 'required' ?>>
                        </div>
                    </div>

                    <!-- step 3 -->
                    <div class="reg-step"><span>3</span> Pickleball courts</div>
                    <div class="field">
                        <label for="court_count">Number of courts *</label>
                        <input id="court_count" type="number" name="court_count" min="1" max="20" value="<?= $courtCount ?>" required>
                        <p class="hint">Named Court 1, Court 2... You can rename them and set different prices per court later.</p>
                    </div>
                    <div class="form-row">
                        <div class="field">
                            <label for="hourly_rate">Weekday rate / hour *</label>
                            <div class="icon-input">
                                <span class="peso-sign">&#8369;</span>
                                <input id="hourly_rate" type="number" name="hourly_rate" min="0" step="0.01" value="<?= e($hourlyRate) ?>" required placeholder="400">
                            </div>
                            <p class="hint">Monday to Friday</p>
                        </div>
                        <div class="field">
                            <label for="weekend_rate">Weekend rate / hour *</label>
                            <div class="icon-input">
                                <span class="peso-sign">&#8369;</span>
                                <input id="weekend_rate" type="number" name="weekend_rate" min="0" step="0.01" value="<?= e($weekendRate) ?>" required placeholder="500">
                            </div>
                            <p class="hint">Saturday and Sunday</p>
                        </div>
                    </div>
                    <div class="field">
                        <span class="label">Venue photo</span>
                        <label class="upload-box" for="venue_photo">
                            <img id="venuePreview" src="<?= BASE_URL ?>assets/img/venue-default.svg" alt="" style="border-radius:14px">
                            <span><strong>Choose a photo of your courts</strong><small>JPG, JPEG or PNG, max 5MB</small></span>
                            <input id="venue_photo" type="file" name="venue_photo" accept=".jpg,.jpeg,.png,image/jpeg,image/png" data-preview="#venuePreview">
                        </label>
                    </div>

                    <button class="btn btn-lime btn-block join-btn" type="submit">Register my venue <span class="arrow">&rarr;</span></button>
                    <p class="small muted center" style="margin:14px 0 0">Just want to play? <a href="<?= BASE_URL ?>register.php" style="font-weight:700">Register as player</a></p>
                </form>
            </div>
        </div>
    </div>
</section>

<?php include 'includes/footer.php'; ?>