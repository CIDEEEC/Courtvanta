<?php
require_once 'includes/bootstrap.php';
/** @var resource $conn  database connection created in includes/db.php */

$user = currentUser();
$openPlayId = (int)($_GET['id'] ?? $_POST['id'] ?? 0);

$sql = "SELECT op.*, v.VenueName, v.Address, v.City, v.ManagerID
        FROM PickleballData.OpenPlays op
        JOIN PickleballData.Venues v ON v.VenueID = op.VenueID
        WHERE op.OpenPlayID = ?";
$stmt = sqlsrv_query($conn, $sql, [$openPlayId]);
if ($stmt === false) {
    die(print_r(sqlsrv_errors(), true));
}
$play = sqlsrv_fetch_array($stmt, SQLSRV_FETCH_ASSOC);
sqlsrv_free_stmt($stmt);

if (!$play) {
    setFlash('error', 'Open play not found.');
    redirect('open_plays.php');
}

$hasStarted = $play['PlayDate'] . ' ' . $play['StartTime'] <= date('Y-m-d H:i:s');
$pageUrl = 'open_play.php?id=' . $openPlayId;

// ---------- join / leave ----------
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    checkCsrf();
    requireRole('player');
    $action = $_POST['action'] ?? '';

    if ($play['Status'] !== 'Open' || $hasStarted) {
        setFlash('error', 'This session is no longer accepting changes.');
        redirect($pageUrl);
    }

    if ($action === 'join') {
        // registration is per player: every player reserves exactly one slot for themselves
        $slots = 1;

        // pay first: the player types only the LAST 4 DIGITS of their payment reference number
        // (enough for the manager to match it with the GCash / bank transaction)
        $paymentReference = trim($_POST['payment_reference'] ?? '');
        if ($play['PaymentMode'] === 'First' && !preg_match('/^\d{4}$/', $paymentReference)) {
            setFlash('error', 'Please enter the last 4 digits of your payment reference number.');
            redirect($pageUrl);
        }

        // the venue checks the player first when approval is on, or when the payment must be verified
        $needsReview = $play['RequiresApproval'] || $play['PaymentMode'] === 'First';
        $newStatus = $needsReview ? 'Pending' : 'Joined';

        sqlsrv_begin_transaction($conn);

        // lock the session row so the slot count stays correct when many players join at once
        $sql = "SELECT MaxPlayers, Fee FROM PickleballData.OpenPlays WITH (UPDLOCK, HOLDLOCK) WHERE OpenPlayID = ?";
        $stmt = sqlsrv_query($conn, $sql, [$openPlayId]);
        if ($stmt === false) {
            sqlsrv_rollback($conn);
            die(print_r(sqlsrv_errors(), true));
        }
        $locked = sqlsrv_fetch_array($stmt, SQLSRV_FETCH_ASSOC);
        sqlsrv_free_stmt($stmt);

        $sql = "SELECT ISNULL(SUM(SlotsReserved), 0) AS Taken,
                       SUM(CASE WHEN UserID = ? THEN 1 ELSE 0 END) AS Mine
                FROM PickleballData.OpenPlayRegistrations
                WHERE OpenPlayID = ? AND Status IN ('Joined', 'Pending')";   // pending requests hold their slot
        $stmt = sqlsrv_query($conn, $sql, [$user['UserID'], $openPlayId]);
        if ($stmt === false) {
            sqlsrv_rollback($conn);
            die(print_r(sqlsrv_errors(), true));
        }
        $count = sqlsrv_fetch_array($stmt, SQLSRV_FETCH_ASSOC);
        sqlsrv_free_stmt($stmt);

        if ((int)$count['Mine'] > 0) {
            sqlsrv_rollback($conn);
            setFlash('error', 'You already joined this open play.');
            redirect($pageUrl);
        }
        if ($count['Taken'] + $slots > $locked['MaxPlayers']) {
            sqlsrv_rollback($conn);
            setFlash('error', 'Sorry, this session is full.');
            redirect($pageUrl);
        }

        $sql = "INSERT INTO PickleballData.OpenPlayRegistrations
                    (ReferenceCode, OpenPlayID, UserID, SlotsReserved, FeePerSlot, Status, PaymentReference)
                OUTPUT INSERTED.RegistrationID
                VALUES (?, ?, ?, ?, ?, ?, ?)";
        $params = [referenceCode('OP'), $openPlayId, $user['UserID'], $slots, $locked['Fee'], $newStatus,
                   $play['PaymentMode'] === 'First' ? $paymentReference : null];
        $stmt = sqlsrv_query($conn, $sql, $params);
        if ($stmt === false) {
            sqlsrv_rollback($conn);
            die(print_r(sqlsrv_errors(), true));
        }
        sqlsrv_fetch($stmt);
        $registrationId = sqlsrv_get_field($stmt, 0);
        sqlsrv_free_stmt($stmt);

        sqlsrv_commit($conn);

        setFlash('success', $needsReview
            ? 'Request sent! Your slot is held while the venue ' . ($play['PaymentMode'] === 'First' ? 'checks your payment.' : 'reviews your request.')
            : "You're in! See you on the court.");
        redirect('receipt.php?type=play&id=' . $registrationId);
    }

    if ($action === 'leave') {
        $sql = "UPDATE PickleballData.OpenPlayRegistrations
                SET Status = 'Left', LeftAt = SYSDATETIME()
                WHERE OpenPlayID = ? AND UserID = ? AND Status IN ('Joined', 'Pending')";
        $stmt = sqlsrv_query($conn, $sql, [$openPlayId, $user['UserID']]);
        if ($stmt === false) {
            die(print_r(sqlsrv_errors(), true));
        }
        sqlsrv_free_stmt($stmt);
        setFlash('success', 'You left the open play. Your slot is now free for others.');
        redirect($pageUrl);
    }

    redirect($pageUrl);
}

// ---------- roster ----------
// joined players are listed; pending requests are not shown but still hold their slot
$sql = "SELECT r.UserID, r.SlotsReserved, r.Status, r.PaymentStatus, r.PaymentReference,
               u.FirstName, u.LastName, u.AvatarPath, u.SkillLevel
        FROM PickleballData.OpenPlayRegistrations r
        JOIN PickleballData.Users u ON u.UserID = r.UserID
        WHERE r.OpenPlayID = ? AND r.Status IN ('Joined', 'Pending')
        ORDER BY r.CreatedAt";
$stmt = sqlsrv_query($conn, $sql, [$openPlayId]);
if ($stmt === false) {
    die(print_r(sqlsrv_errors(), true));
}
$roster = [];
$slotsTaken = 0;
$pendingCount = 0;
$myRegistration = null;
while ($row = sqlsrv_fetch_array($stmt, SQLSRV_FETCH_ASSOC)) {
    if ($row['Status'] === 'Joined') {
        $roster[] = $row;
    } else {
        $pendingCount++;
    }
    $slotsTaken += $row['SlotsReserved'];
    if ($user && (int)$row['UserID'] === (int)$user['UserID']) {
        $myRegistration = $row;
    }
}
sqlsrv_free_stmt($stmt);

$slotsLeft = max(0, $play['MaxPlayers'] - $slotsTaken);
$percent = min(100, round($slotsTaken / $play['MaxPlayers'] * 100));

$pageTitle = $play['Title'];
$activeNav = 'openplay';
include 'includes/header.php';
?>

<section class="page-head container">
    <a href="<?= BASE_URL ?>open_plays.php">&larr; All open plays</a>
    <h1 style="margin-top:12px"><?= e($play['Title']) ?></h1>
    <p class="muted" style="margin:0"><?= e($play['VenueName']) ?> &middot; <?= e($play['Address']) ?>, <?= e($play['City']) ?></p>    <?php if ($play['Status'] === 'Cancelled'): ?>
        <div class="alert alert-error">This open play was cancelled by the venue.</div>
    <?php endif; ?>
</section>

<section class="container detail" style="padding-bottom:72px">
    <div>
        <img class="detail-photo" src="<?= photoUrl($play['PhotoPath'], 'openplay-default.svg') ?>" alt="">
        <div class="fact-list">
            <div class="fact"><small>Date</small><strong><?= formatDate($play['PlayDate']) ?></strong></div>
            <div class="fact"><small>Time</small><strong><?= formatTime($play['StartTime']) ?> &ndash; <?= formatTime($play['EndTime']) ?></strong></div>
            <div class="fact"><small>Level</small><strong><?= e($play['SkillLevel']) ?></strong></div>
            <div class="fact"><small>Courts</small><strong><?= (int)$play['CourtsUsed'] ?> pickleball court<?= (int)$play['CourtsUsed'] === 1 ? '' : 's' ?></strong></div>
        </div>
        <?php if ($play['Description']): ?><p><?= e($play['Description']) ?></p><?php endif; ?>

        <div class="card card-body" style="margin-top:24px">
            <div class="section-head" style="margin-bottom:8px">
                <h3 style="margin:0">Players registered</h3>
                <span class="badge badge-pink"><?= $slotsTaken ?> / <?= (int)$play['MaxPlayers'] ?></span>
            </div>
            <?php if ($pendingCount > 0): ?>
                <p class="small muted" style="margin:0 0 10px"><?= $pendingCount ?> more player<?= $pendingCount === 1 ? ' is' : 's are' ?> waiting for the venue to confirm.</p>
            <?php endif; ?>
            <?php if (count($roster) === 0): ?>
                <p class="muted">No one has joined yet &mdash; be the first!</p>
            <?php else: ?>
                <ul class="roster">
                    <?php foreach ($roster as $player): ?>
                        <li>
                            <?= avatarHtml($player['AvatarPath'], $player['FirstName'], $player['LastName']) ?>
                            <div>
                                <strong><?= e($player['FirstName'] . ' ' . substr($player['LastName'], 0, 1) . '.') ?></strong>
                                <?php if ($player['SkillLevel']): ?><div class="small muted"><?= e($player['SkillLevel']) ?></div><?php endif; ?>
                            </div>
                        </li>
                    <?php endforeach; ?>
                </ul>
            <?php endif; ?>
        </div>
    </div>

    <aside class="form-card sticky-box">
        <p class="play-fee" style="font-size:1.8rem;margin:0;font-family:var(--font-display)"><?= peso($play['Fee']) ?> <span class="small muted" style="font-family:var(--font-body)">/ player</span></p>
        <div class="meter <?= $slotsLeft === 0 ? 'full' : '' ?>"><span style="width:<?= $percent ?>%"></span></div>
        <p class="small" style="margin-top:0"><strong><?= $slotsLeft ?></strong> of <?= (int)$play['MaxPlayers'] ?> player slots available</p>

        <!-- how joining works for this session -->
        <ul class="join-rules">
            <li>
                <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M12 3l7 3v5c0 4.5-3 8.3-7 10-4-1.7-7-5.5-7-10V6z"/><path d="m9 12 2 2 4-4"/></svg>
                <span><?= $play['RequiresApproval'] ? '<strong>Manager approval</strong> &ndash; the venue confirms each player' : '<strong>Instant join</strong> &ndash; no approval needed' ?></span>
            </li>
            <li>
                <svg viewBox="0 0 24 24" aria-hidden="true"><rect x="3" y="6" width="18" height="13" rx="2"/><path d="M3 10h18M7 15h3"/></svg>
                <span><?= $play['PaymentMode'] === 'First' ? '<strong>Pay first</strong> &ndash; pay before your slot is confirmed' : '<strong>Pay at the venue</strong> &ndash; settle on the day' ?></span>
            </li>
        </ul>

        <?php if ($play['Status'] !== 'Open'): ?>
            <p class="alert alert-error">Cancelled.</p>
        <?php elseif ($hasStarted): ?>
            <p class="alert alert-info">This session has already started.</p>
        <?php elseif ($user === null): ?>
            <a class="btn btn-block" href="<?= BASE_URL ?>login.php?next=<?= urlencode(BASE_URL . $pageUrl) ?>">Login to join</a>
        <?php elseif ($user['Role'] !== 'player'): ?>
            <p class="small muted">Manager accounts cannot join open plays.</p>
        <?php elseif ($myRegistration): ?>
            <?php $isPending = $myRegistration['Status'] === 'Pending'; ?>
            <?php if ($isPending): ?>
                <p class="alert alert-info">
                    Request sent &ndash; your slot is held while the venue <?= $play['PaymentMode'] === 'First' ? 'checks your payment' : 'reviews your request' ?>.
                    <?php if ($myRegistration['PaymentReference']): ?><br><span class="small">Payment reference ending in <strong><?= e($myRegistration['PaymentReference']) ?></strong></span><?php endif; ?>
                </p>
            <?php else: ?>
                <p class="alert alert-success">You're registered for this game.<?= $myRegistration['PaymentStatus'] === 'Paid' ? ' Payment received.' : '' ?></p>
            <?php endif; ?>
            <form method="post" data-confirm="<?= $isPending ? 'Cancel your request? Your held slot will be released.' : 'Leave this open play? Your slot will be released.' ?>">
                <?= csrfField() ?>
                <input type="hidden" name="id" value="<?= $openPlayId ?>">
                <input type="hidden" name="action" value="leave">
                <button class="btn btn-outline btn-block" type="submit"><?= $isPending ? 'Cancel request' : 'Leave game' ?></button>
            </form>
        <?php elseif ($slotsLeft === 0): ?>
            <button class="btn btn-block" disabled>Fully booked</button>
        <?php else: ?>
            <form method="post">
                <?= csrfField() ?>
                <input type="hidden" name="id" value="<?= $openPlayId ?>">
                <input type="hidden" name="action" value="join">
                <p class="small muted" style="margin:0">Registration is per player &mdash; this reserves one slot for you.</p>
                <?php if ($play['PaymentMode'] === 'First'): ?>
                    <div class="pay-box">
                        <span class="label">Send <?= peso($play['Fee']) ?> to</span>
                        <p><?= nl2br(e($play['PaymentDetails'])) ?></p>
                    </div>
                    <div class="field">
                        <label for="payment_reference">Last 4 digits of your reference no. *</label>
                        <input id="payment_reference" class="ref-digits" name="payment_reference" required
                               inputmode="numeric" pattern="[0-9]{4}" minlength="4" maxlength="4" autocomplete="off"
                               placeholder="0000" title="Enter exactly 4 digits">
                        <small class="hint">Only the last 4 digits, e.g. ref no. 1012 345 <b>6789</b> &rarr; 6789</small>
                    </div>
                <?php endif; ?>
                <div class="total-line"><span>Total</span><span><?= peso($play['Fee']) ?></span></div>
                <button class="btn btn-block btn-lime" type="submit"><?= ($play['RequiresApproval'] || $play['PaymentMode'] === 'First') ? 'Request to join' : 'Join game' ?></button>
            </form>
        <?php endif; ?>
    </aside>
</section>

<?php include 'includes/footer.php'; ?>
