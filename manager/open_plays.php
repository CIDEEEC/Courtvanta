<?php
require_once '../includes/bootstrap.php';
/** @var resource $conn  database connection created in includes/db.php */
requireRole('manager');

$venueId = currentUser()['VenueID'];
$skillLevels = ['All Levels', 'Beginner', 'Intermediate', 'Advanced'];
$errors = [];


$stmt = sqlsrv_query($conn, "SELECT OpenTime, CloseTime FROM PickleballData.Venues WHERE VenueID = ?", [$venueId]);
if ($stmt === false) {
    die(print_r(sqlsrv_errors(), true));
}
$venue = sqlsrv_fetch_array($stmt, SQLSRV_FETCH_ASSOC);
sqlsrv_free_stmt($stmt);

// loads one open play that belongs to this venue (or null)
function findOpenPlay($conn, $openPlayId, $venueId) {
    $sql = "SELECT op.*,
                   ISNULL((SELECT SUM(SlotsReserved) FROM PickleballData.OpenPlayRegistrations r
                           WHERE r.OpenPlayID = op.OpenPlayID AND r.Status IN ('Joined', 'Pending')), 0) AS SlotsTaken,
                   (SELECT COUNT(*) FROM PickleballData.OpenPlayRegistrations r
                    WHERE r.OpenPlayID = op.OpenPlayID) AS RegistrationCount
            FROM PickleballData.OpenPlays op
            WHERE op.OpenPlayID = ? AND op.VenueID = ?";
    $stmt = sqlsrv_query($conn, $sql, [$openPlayId, $venueId]);
    if ($stmt === false) {
        die(print_r(sqlsrv_errors(), true));
    }
    $row = sqlsrv_fetch_array($stmt, SQLSRV_FETCH_ASSOC);
    sqlsrv_free_stmt($stmt);
    return $row ?: null;
}

$editId = (int)($_GET['edit'] ?? $_POST['open_play_id'] ?? 0);
$editing = $editId > 0 ? findOpenPlay($conn, $editId, $venueId) : null;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    checkCsrf();
    $action = $_POST['action'] ?? '';

    // ---------- delete / cancel ----------
    if ($action === 'delete') {
        $play = findOpenPlay($conn, (int)$_POST['open_play_id'], $venueId);
        if ($play) {
            if ($play['RegistrationCount'] == 0) {
                // nobody ever joined: remove it completely
                $stmt = sqlsrv_query($conn, "DELETE FROM PickleballData.OpenPlays WHERE OpenPlayID = ?", [$play['OpenPlayID']]);
                $message = 'Open play deleted.';
            } else {
                // keep it for the players' history, but mark as cancelled
                $stmt = sqlsrv_query($conn, "UPDATE PickleballData.OpenPlays SET Status = 'Cancelled' WHERE OpenPlayID = ?", [$play['OpenPlayID']]);
                $message = 'Open play cancelled. Registered players will see it as cancelled in their history.';
            }
            if ($stmt === false) {
                die(print_r(sqlsrv_errors(), true));
            }
            sqlsrv_free_stmt($stmt);
            setFlash('success', $message);
        }
        redirect('manager/open_plays.php');
    }

    // ---------- create / update ----------
    $title       = trim($_POST['title'] ?? '');
    $playDate    = $_POST['play_date'] ?? '';
    $startTime   = $_POST['start_time'] ?? '';
    $endTime     = $_POST['end_time'] ?? '';
    $skillLevel  = $_POST['skill_level'] ?? 'All Levels';
    $courtsUsed  = (int)($_POST['courts_used'] ?? 1);
    $maxPlayers  = (int)($_POST['max_players'] ?? 0);
    $fee         = $_POST['fee'] ?? '';
    $description = nullIfEmpty(trim($_POST['description'] ?? ''));
    // joining rules
    $requiresApproval = isset($_POST['requires_approval']) ? 1 : 0;      // manager confirms every player
    $paymentMode      = ($_POST['payment_mode'] ?? 'Venue') === 'First' ? 'First' : 'Venue';
    $paymentDetails   = nullIfEmpty(trim($_POST['payment_details'] ?? ''));
    if ($paymentMode === 'Venue') {
        $paymentDetails = null;
    }

    if ($title === '' || $playDate === '' || $startTime === '' || $endTime === '' || $fee === '') {
        $errors[] = "Please fill in all required fields.";
    }
    if ($description !== null && mb_strlen($description) > 1000) {
        $errors[] = "Description can be at most 1000 characters.";
    }
    if (!in_array($skillLevel, $skillLevels, true)) {
        $errors[] = "Invalid skill level.";
    }
    if ($playDate !== '' && $playDate < date('Y-m-d') && !$editing) {
        $errors[] = "The date cannot be in the past.";
    }
    if ($startTime !== '' && $endTime !== '' && $endTime <= $startTime) {
        $errors[] = "End time must be later than start time.";
    }
    if ($startTime !== '' && ($startTime < substr($venue['OpenTime'], 0, 5) || $endTime > substr($venue['CloseTime'], 0, 5))) {
        $errors[] = "Time must be within venue hours (" . formatTime($venue['OpenTime']) . " - " . formatTime($venue['CloseTime']) . ").";
    }
    if ($courtsUsed < 1 || $courtsUsed > 50) {
        $errors[] = "Courts used must be between 1 and 50.";
    }
    if ($maxPlayers < 1) {
        $errors[] = "Max players must be at least 1.";
    }
    if ($editing && $maxPlayers < $editing['SlotsTaken']) {
        $errors[] = "Max players cannot be lower than the " . $editing['SlotsTaken'] . " slots already reserved.";
    }
    if ($fee !== '' && (!is_numeric($fee) || $fee < 0)) {
        $errors[] = "Fee must be a positive number.";
    }
    if ($paymentMode === 'First' && ($paymentDetails === null || mb_strlen($paymentDetails) > 200)) {
        $errors[] = "For \"Pay first\", tell players where to send the payment (max 200 characters).";
    }

    $uploadError = null;
    $photoPath = null;
    if (count($errors) === 0) {
        $photoPath = saveImage('photo', $venueId, 'openplay', $uploadError);
        if ($uploadError) {
            $errors[] = $uploadError;
        }
    }

    if (count($errors) === 0) {
        if ($editing) {
            $sql = "UPDATE PickleballData.OpenPlays
                    SET Title = ?, PlayDate = ?, StartTime = ?, EndTime = ?, SkillLevel = ?,
                        CourtsUsed = ?, MaxPlayers = ?, Fee = ?, Description = ?, PhotoPath = COALESCE(?, PhotoPath),
                        RequiresApproval = ?, PaymentMode = ?, PaymentDetails = ?,
                        Status = 'Open'
                    WHERE OpenPlayID = ? AND VenueID = ?";
            $params = [$title, $playDate, $startTime, $endTime, $skillLevel,
                       $courtsUsed, $maxPlayers, $fee, $description, $photoPath,
                       $requiresApproval, $paymentMode, $paymentDetails, $editing['OpenPlayID'], $venueId];
            $message = 'Open play updated.';
        } else {
            $sql = "INSERT INTO PickleballData.OpenPlays
                        (VenueID, Title, PlayDate, StartTime, EndTime, SkillLevel, CourtsUsed, MaxPlayers, Fee, Description, PhotoPath,
                         RequiresApproval, PaymentMode, PaymentDetails)
                    VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)";
            $params = [$venueId, $title, $playDate, $startTime, $endTime, $skillLevel,
                       $courtsUsed, $maxPlayers, $fee, $description, $photoPath,
                       $requiresApproval, $paymentMode, $paymentDetails];
            $message = 'Open play created.';
        }
        $stmt = sqlsrv_query($conn, $sql, $params);
        if ($stmt === false) {
            die(print_r(sqlsrv_errors(), true));
        }
        sqlsrv_free_stmt($stmt);
        setFlash('success', $message);
        redirect('manager/open_plays.php');
    }
}

// list of this venue's sessions
$sql = "SELECT op.OpenPlayID, op.Title, op.PlayDate, op.StartTime, op.EndTime, op.SkillLevel, op.MaxPlayers, op.Fee, op.Status,
               op.RequiresApproval, op.PaymentMode,
               ISNULL(SUM(CASE WHEN r.Status IN ('Joined', 'Pending') THEN r.SlotsReserved END), 0) AS SlotsTaken,
               COUNT(CASE WHEN r.Status = 'Pending' THEN 1 END) AS PendingCount
        FROM PickleballData.OpenPlays op
        LEFT JOIN PickleballData.OpenPlayRegistrations r ON r.OpenPlayID = op.OpenPlayID
        WHERE op.VenueID = ?
        GROUP BY op.OpenPlayID, op.Title, op.PlayDate, op.StartTime, op.EndTime, op.SkillLevel, op.MaxPlayers, op.Fee, op.Status,
                 op.RequiresApproval, op.PaymentMode
        ORDER BY CASE WHEN op.PlayDate >= CAST(GETDATE() AS DATE) THEN 0 ELSE 1 END, op.PlayDate, op.StartTime";
$stmt = sqlsrv_query($conn, $sql, [$venueId]);
if ($stmt === false) {
    die(print_r(sqlsrv_errors(), true));
}
$plays = [];
while ($row = sqlsrv_fetch_array($stmt, SQLSRV_FETCH_ASSOC)) {
    $plays[] = $row;
}
sqlsrv_free_stmt($stmt);

// form values: what was typed (after an error), the row being edited, or defaults
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    // read again from $_POST so every value is defined here too
    $form = [
        'Title' => trim($_POST['title'] ?? ''), 'PlayDate' => $_POST['play_date'] ?? '', 'StartTime' => $_POST['start_time'] ?? '',
        'EndTime' => $_POST['end_time'] ?? '', 'SkillLevel' => $_POST['skill_level'] ?? 'All Levels', 'CourtsUsed' => (int)($_POST['courts_used'] ?? 1),
        'MaxPlayers' => (int)($_POST['max_players'] ?? 0), 'Fee' => $_POST['fee'] ?? '', 'Description' => trim($_POST['description'] ?? ''),
        'RequiresApproval' => isset($_POST['requires_approval']) ? 1 : 0, 'PaymentMode' => ($_POST['payment_mode'] ?? '') === 'First' ? 'First' : 'Venue',
        'PaymentDetails' => trim($_POST['payment_details'] ?? ''),
    ];
} elseif ($editing) {
    $form = $editing;
} else {
    $form = [
        'Title' => '', 'PlayDate' => date('Y-m-d', strtotime('+1 day')), 'StartTime' => '07:00',
        'EndTime' => '10:00', 'SkillLevel' => 'All Levels', 'CourtsUsed' => 2, 'MaxPlayers' => 16, 'Fee' => '200', 'Description' => '',
        'RequiresApproval' => 0, 'PaymentMode' => 'Venue', 'PaymentDetails' => '',
    ];
}

$pageTitle = 'Manage Open Plays';
$activeNav = 'manager';
include '../includes/header.php';
?>

<section class="page-head container">
    <a href="<?= BASE_URL ?>manager/index.php">&larr; Admin page</a>
    <h1 style="margin-top:12px">Manage open plays</h1>
</section>

<section class="container" style="padding-bottom:72px">
    <div class="detail" style="grid-template-columns:1fr 1.3fr">
        <form method="post" enctype="multipart/form-data" class="form-card" id="playForm">
            <h3><?= $editing ? 'Edit open play' : 'Create open play' ?></h3>
            <?php if ($errors): ?>
                <ul class="error-list"><?php foreach ($errors as $error): ?><li><?= e($error) ?></li><?php endforeach; ?></ul>
            <?php endif; ?>
            <?= csrfField() ?>
            <input type="hidden" name="action" value="save">
            <?php if ($editing): ?><input type="hidden" name="open_play_id" value="<?= $editing['OpenPlayID'] ?>"><?php endif; ?>

            <div class="field">
                <label for="title">Title *</label>
                <input id="title" name="title" value="<?= e($form['Title']) ?>" required maxlength="100" placeholder="Sunrise Open Play">
            </div>
            <div>
                <div class="field">
                    <label for="skill_level">Level</label>
                    <select id="skill_level" name="skill_level">
                        <?php foreach ($skillLevels as $level): ?>
                            <option <?= $form['SkillLevel'] === $level ? 'selected' : '' ?>><?= $level ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
            </div>
            <div class="field">
                <label for="play_date">Date *</label>
                <input id="play_date" type="date" name="play_date" value="<?= e($form['PlayDate']) ?>" min="<?= $editing ? '' : date('Y-m-d') ?>" required>
            </div>
            <div class="form-row">
                <div class="field">
                    <label for="start_time">Start *</label>
                    <input id="start_time" type="time" name="start_time" value="<?= e(substr($form['StartTime'], 0, 5)) ?>" required>
                </div>
                <div class="field">
                    <label for="end_time">End *</label>
                    <input id="end_time" type="time" name="end_time" value="<?= e(substr($form['EndTime'], 0, 5)) ?>" required>
                </div>
            </div>
            <div class="form-row-3">
                <div class="field">
                    <label for="courts_used">Courts</label>
                    <input id="courts_used" type="number" name="courts_used" min="1" max="50" value="<?= (int)$form['CourtsUsed'] ?>" required>
                </div>
                <div class="field">
                    <label for="max_players">Max players</label>
                    <input id="max_players" type="number" name="max_players" min="1" value="<?= (int)$form['MaxPlayers'] ?>" required>
                </div>
                <div class="field">
                    <label for="fee">Fee (&#8369;)</label>
                    <input id="fee" type="number" name="fee" min="0" step="0.01" value="<?= e($form['Fee']) ?>" required>
                </div>
            </div>
            <div class="field">
                <label for="description">Description</label>
                <textarea id="description" name="description" maxlength="1000"><?= e($form['Description']) ?></textarea>
            </div>
            <!-- joining rules -->
            <span class="label">Joining</span>
            <label class="switch-row" for="requires_approval">
                <input id="requires_approval" type="checkbox" name="requires_approval" value="1" <?= $form['RequiresApproval'] ? 'checked' : '' ?>>
                <span class="switch" aria-hidden="true"></span>
                <span><strong>Manager approval</strong><small>You confirm each player before they are in. Their slot is held meanwhile.</small></span>
            </label>

            <span class="label" style="margin-top:14px">Payment</span>
            <div class="choice-row" role="radiogroup" aria-label="Payment">
                <label class="choice">
                    <input type="radio" name="payment_mode" value="Venue" <?= $form['PaymentMode'] !== 'First' ? 'checked' : '' ?> data-show-target="#paymentDetailsRow" data-show-when="First">
                    <span><strong>Pay at the venue</strong><small>Players settle on the day</small></span>
                </label>
                <label class="choice">
                    <input type="radio" name="payment_mode" value="First" <?= $form['PaymentMode'] === 'First' ? 'checked' : '' ?> data-show-target="#paymentDetailsRow" data-show-when="First">
                    <span><strong>Pay first</strong><small>Slot confirmed after you check the payment</small></span>
                </label>
            </div>
            <div class="field" id="paymentDetailsRow" style="margin-top:12px" <?= $form['PaymentMode'] === 'First' ? '' : 'hidden' ?>>
                <label for="payment_details">Where players send the payment *</label>
                <textarea id="payment_details" name="payment_details" maxlength="200" rows="2" placeholder="GCash 0917 123 4567 (Juan D.)"><?= e($form['PaymentDetails'] ?? '') ?></textarea>
            </div>

            <div class="field">
                <span class="label">Photo (optional)</span>
                <label class="upload-box" for="photo">
                    <img id="playPhotoPreview" src="<?= photoUrl($editing['PhotoPath'] ?? null, 'openplay-default.svg') ?>" alt="" style="border-radius:14px">
                    <span>
                        <strong><?= !empty($editing['PhotoPath']) ? 'Change the session photo' : 'Choose a session photo' ?></strong>
                        <small>JPG, JPEG or PNG, max 5MB<?= $editing ? ' &middot; leave empty to keep the current one' : '' ?></small>
                    </span>
                    <input id="photo" type="file" name="photo" accept=".jpg,.jpeg,.png,image/jpeg,image/png" data-preview="#playPhotoPreview">
                </label>
            </div>
            <div class="actions">
                <button class="btn" type="submit"><?= $editing ? 'Save changes' : 'Create open play' ?></button>
                <?php if ($editing): ?><a href="<?= BASE_URL ?>manager/open_plays.php">Cancel edit</a><?php endif; ?>
            </div>
        </form>

        <div>
            <?php if (count($plays) === 0): ?>
                <p class="empty">No open plays yet. Create your first one!</p>
            <?php else: ?>
                <div class="table-wrap">
                    <table>
                        <thead><tr><th>Session</th><th>Slots</th><th>Status</th><th></th></tr></thead>
                        <tbody>
                        <?php foreach ($plays as $play): ?>
                            <?php $isPast = $play['PlayDate'] < date('Y-m-d'); ?>
                            <tr>
                                <td>
                                    <strong><?= e($play['Title']) ?></strong><br>
                                    <span class="small muted"><?= formatDate($play['PlayDate']) ?> &middot; <?= formatTime($play['StartTime']) ?>&ndash;<?= formatTime($play['EndTime']) ?> &middot; <?= peso($play['Fee']) ?></span>
                                    <span class="small muted" style="display:block"><?= $play['RequiresApproval'] ? 'Approval on' : 'Instant join' ?> &middot; <?= $play['PaymentMode'] === 'First' ? 'Pay first' : 'Pay at venue' ?></span>
                                </td>
                                <td>
                                    <?= (int)$play['SlotsTaken'] ?> / <?= (int)$play['MaxPlayers'] ?>
                                    <?php if ($play['PendingCount'] > 0): ?><br><span class="badge badge-pink"><?= (int)$play['PendingCount'] ?> to review</span><?php endif; ?>
                                </td>
                                <td>
                                    <?php if ($play['Status'] === 'Cancelled'): ?>
                                        <span class="badge badge-danger">Cancelled</span>
                                    <?php elseif ($isPast): ?>
                                        <span class="badge badge-muted">Done</span>
                                    <?php else: ?>
                                        <span class="badge badge-success">Open</span>
                                    <?php endif; ?>
                                </td>
                                <td class="actions">
                                    <a href="<?= BASE_URL ?>manager/open_play_players.php?id=<?= $play['OpenPlayID'] ?>">Players</a>
                                    <?php if (!$isPast): ?>
                                        <a href="?edit=<?= $play['OpenPlayID'] ?>#playForm">Edit</a>
                                        <?php if ($play['Status'] === 'Open'): ?>
                                            <form method="post" class="inline-form" data-confirm="Delete this open play? If players already joined it will be cancelled instead.">
                                                <?= csrfField() ?>
                                                <input type="hidden" name="action" value="delete">
                                                <input type="hidden" name="open_play_id" value="<?= $play['OpenPlayID'] ?>">
                                                <button class="link-button" type="submit">Delete</button>
                                            </form>
                                        <?php endif; ?>
                                    <?php endif; ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        </div>
    </div>
</section>

<?php include '../includes/footer.php'; ?>
