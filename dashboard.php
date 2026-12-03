<?php
require_once 'includes/bootstrap.php';
/** @var resource $conn  database connection created in includes/db.php */
requireRole('player');

$user = currentUser();

// ---------- cancel a court booking ----------
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'cancel_booking') {
    checkCsrf();
    $sql = "UPDATE PickleballData.CourtBookings
            SET Status = 'Cancelled', CancelledAt = SYSDATETIME()
            WHERE BookingID = ? AND UserID = ? AND Status = 'Confirmed'
              AND CAST(BookingDate AS DATETIME) + CAST(StartTime AS DATETIME) > GETDATE()";
    $stmt = sqlsrv_query($conn, $sql, [(int)$_POST['booking_id'], $user['UserID']]);
    if ($stmt === false) {
        die(print_r(sqlsrv_errors(), true));
    }
    $changed = sqlsrv_rows_affected($stmt);
    sqlsrv_free_stmt($stmt);

    setFlash($changed > 0 ? 'success' : 'error', $changed > 0 ? 'Booking cancelled.' : 'That booking can no longer be cancelled.');
    redirect('dashboard.php');
}

// profile info
$sql = "SELECT FirstName, LastName, Email, MobileNumber, SkillLevel, AvatarPath, CreatedAt
        FROM PickleballData.Users WHERE UserID = ?";
$stmt = sqlsrv_query($conn, $sql, [$user['UserID']]);
if ($stmt === false) {
    die(print_r(sqlsrv_errors(), true));
}
$profile = sqlsrv_fetch_array($stmt, SQLSRV_FETCH_ASSOC);
sqlsrv_free_stmt($stmt);

// all court bookings of this player
$sql = "SELECT b.BookingID, b.ReferenceCode, b.BookingDate, b.StartTime, b.EndTime, b.TotalAmount, b.Status,
               c.CourtName, v.VenueName, v.VenueID, v.PhotoPath, v.LogoPath,
               CASE WHEN CAST(b.BookingDate AS DATETIME) + CAST(b.EndTime AS DATETIME) > GETDATE() THEN 1 ELSE 0 END AS IsUpcoming
        FROM PickleballData.CourtBookings b
        JOIN PickleballData.Courts c ON c.CourtID = b.CourtID
        JOIN PickleballData.Venues v ON v.VenueID = c.VenueID
        WHERE b.UserID = ?
        ORDER BY b.BookingDate, b.StartTime";
$stmt = sqlsrv_query($conn, $sql, [$user['UserID']]);
if ($stmt === false) {
    die(print_r(sqlsrv_errors(), true));
}
$upcomingBookings = [];
$pastActivity = [];
while ($row = sqlsrv_fetch_array($stmt, SQLSRV_FETCH_ASSOC)) {
    if ($row['IsUpcoming'] && $row['Status'] === 'Confirmed') {
        $upcomingBookings[] = $row;
    } else {
        $row['Kind'] = 'court';
        $pastActivity[] = $row;
    }
}
sqlsrv_free_stmt($stmt);

// all open play registrations of this player
$sql = "SELECT r.RegistrationID, r.ReferenceCode, r.SlotsReserved, r.TotalAmount, r.Status,
               op.OpenPlayID, op.Title, op.PlayDate, op.StartTime, op.EndTime, op.Status AS PlayStatus, v.VenueName,
               ISNULL(op.PhotoPath, v.PhotoPath) AS PhotoPath, v.LogoPath,
               CASE WHEN CAST(op.PlayDate AS DATETIME) + CAST(op.EndTime AS DATETIME) > GETDATE() THEN 1 ELSE 0 END AS IsUpcoming
        FROM PickleballData.OpenPlayRegistrations r
        JOIN PickleballData.OpenPlays op ON op.OpenPlayID = r.OpenPlayID
        JOIN PickleballData.Venues v ON v.VenueID = op.VenueID
        WHERE r.UserID = ?
        ORDER BY op.PlayDate, op.StartTime";
$stmt = sqlsrv_query($conn, $sql, [$user['UserID']]);
if ($stmt === false) {
    die(print_r(sqlsrv_errors(), true));
}
$upcomingPlays = [];
while ($row = sqlsrv_fetch_array($stmt, SQLSRV_FETCH_ASSOC)) {
    // upcoming = joined, or still waiting for the venue to approve
    if ($row['IsUpcoming'] && in_array($row['Status'], ['Joined', 'Pending'], true) && $row['PlayStatus'] === 'Open') {
        $upcomingPlays[] = $row;
    } else {
        $row['Kind'] = 'play';
        $row['BookingDate'] = $row['PlayDate'];
        $pastActivity[] = $row;
    }
}
sqlsrv_free_stmt($stmt);

// newest history first
usort($pastActivity, function ($a, $b) {
    return strcmp($b['BookingDate'] . $b['StartTime'], $a['BookingDate'] . $a['StartTime']);
});

$pageTitle = 'My Plays';
$activeNav = 'dashboard';
include 'includes/header.php';
?>

<?php
// everything coming up (open plays + court bookings), soonest first
$nextUp = [];
foreach ($upcomingPlays as $item) {
    $nextUp[] = ['kind' => 'Open play', 'title' => $item['Title'], 'place' => $item['VenueName'],
                 'date' => $item['PlayDate'], 'start' => $item['StartTime'], 'end' => $item['EndTime'],
                 'photo' => $item['PhotoPath'], 'logo' => $item['LogoPath'],
                 'link' => 'open_play.php?id=' . $item['OpenPlayID']];
}
foreach ($upcomingBookings as $item) {
    $nextUp[] = ['kind' => 'Court rental', 'title' => $item['CourtName'], 'place' => $item['VenueName'],
                 'date' => $item['BookingDate'], 'start' => $item['StartTime'], 'end' => $item['EndTime'],
                 'photo' => $item['PhotoPath'], 'logo' => $item['LogoPath'],
                 'link' => 'receipt.php?type=court&id=' . $item['BookingID']];
}
usort($nextUp, function ($a, $b) {
    return strcmp($a['date'] . $a['start'], $b['date'] . $b['start']);
});
$first = $nextUp[0] ?? null;

// small numbers for the stat cards
$gamesPlayed = 0;
foreach ($pastActivity as $item) {
    if (($item['Kind'] === 'court' && $item['Status'] === 'Confirmed')
        || ($item['Kind'] === 'play' && $item['Status'] === 'Joined' && $item['PlayStatus'] === 'Open')) {
        $gamesPlayed++;
    }
}
?>

<!-- ================= WELCOME BANNER ================= -->
<section class="op-hero-wrap">
    <div class="pf-banner db-banner">
        <a class="pf-avatar" href="<?= BASE_URL ?>profile.php" title="Edit profile">
            <?php if ($profile['AvatarPath']): ?>
                <img src="<?= BASE_URL . e($profile['AvatarPath']) ?>" alt="Your photo">
            <?php else: ?>
                <img src="<?= BASE_URL ?>assets/img/ball.svg" alt="">
            <?php endif; ?>
            <span class="pf-avatar-edit"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M4 20h4L19 9l-4-4L4 16z"/></svg></span>
        </a>
        <div class="pf-who">
            <span class="eyebrow"><span class="dot"></span> My Plays</span>
            <h1>Hello, <span class="hl"><?= e($profile['FirstName']) ?>!</span></h1>
            <div class="pf-tags">
                <span><?= e($profile['SkillLevel'] ?? 'Skill level not set') ?></span>
                <span>Member since <?= date('M Y', strtotime($profile['CreatedAt'])) ?></span>
            </div>
            <div class="db-actions">
                <a class="btn btn-lime btn-small" href="<?= BASE_URL ?>open_plays.php">Find an open play</a>
                <a class="btn btn-light btn-small" href="<?= BASE_URL ?>venues.php">Book a court</a>
                <a class="db-link" href="<?= BASE_URL ?>profile.php">Edit profile</a>
                <a class="db-link" href="#history">Play history</a>
            </div>
        </div>
        <div class="db-stats">
            <div><strong><?= count($upcomingPlays) ?></strong><span>Open plays joined</span></div>
            <div><strong><?= count($upcomingBookings) ?></strong><span>Courts reserved</span></div>
            <div><strong><?= $gamesPlayed ?></strong><span>Games played</span></div>
        </div>
    </div>
</section>

<!-- ================= COMING UP ================= -->
<section class="band band-cream" style="padding:48px 0 0">
    <div class="wide-wrap">
        <div class="section-head">
            <div>
                <span class="section-kicker">Coming up</span>
                <h2>My upcoming plays</h2>
            </div>
            <?php if (count($nextUp) > 0): ?>
                <span class="muted"><?= count($nextUp) ?> upcoming</span>
            <?php endif; ?>
        </div>

        <?php if ($first === null): ?>
            <p class="empty">Nothing booked yet. <a href="<?= BASE_URL ?>open_plays.php">Join an open play</a> or <a href="<?= BASE_URL ?>venues.php">book a court</a>.</p>
        <?php else: ?>
            <div class="db-next">
                <!-- the very next game, big -->
                <a class="db-hero-card" href="<?= BASE_URL . $first['link'] ?>">
                    <img src="<?= photoUrl($first['photo'], 'venue-default.svg') ?>" alt="">
                    <span class="op-date"><strong><?= date('j', strtotime($first['date'])) ?></strong><small><?= date('M', strtotime($first['date'])) ?></small></span>
                    <div class="db-hero-info">
                        <span class="live-dot">Next up &middot; <?= e($first['kind']) ?></span>
                        <h3><?= e($first['title']) ?></h3>
                        <p><?= date('l, F j', strtotime($first['date'])) ?> &middot; <?= formatTime($first['start']) ?> &ndash; <?= formatTime($first['end']) ?></p>
                        <div class="db-hero-venue">
                            <img src="<?= photoUrl($first['logo'], 'ball.svg') ?>" alt="">
                            <span><?= e($first['place']) ?></span>
                            <span class="op-join">View <i>&rarr;</i></span>
                        </div>
                    </div>
                </a>

                <!-- the rest, as a list -->
                <div class="db-list">
                    <?php if (count($nextUp) === 1): ?>
                        <p class="empty" style="margin:0">That's your only game so far. <a href="<?= BASE_URL ?>open_plays.php">Find another</a></p>
                    <?php endif; ?>
                    <?php foreach (array_slice($nextUp, 1, 4) as $item): ?>
                        <a class="db-row" href="<?= BASE_URL . $item['link'] ?>">
                            <span class="db-row-date"><strong><?= date('j', strtotime($item['date'])) ?></strong><small><?= date('M', strtotime($item['date'])) ?></small></span>
                            <span class="db-row-text">
                                <small class="<?= $item['kind'] === 'Open play' ? 'k-play' : 'k-court' ?>"><?= e($item['kind']) ?></small>
                                <strong><?= e($item['title']) ?></strong>
                                <span><?= e($item['place']) ?> &middot; <?= formatTime($item['start']) ?> &ndash; <?= formatTime($item['end']) ?></span>
                            </span>
                            <i class="db-row-go">&rarr;</i>
                        </a>
                    <?php endforeach; ?>
                    <?php if (count($nextUp) > 5): ?>
                        <p class="small muted" style="margin:4px 0 0">+<?= count($nextUp) - 5 ?> more in the tables below</p>
                    <?php endif; ?>
                </div>
            </div>
        <?php endif; ?>
    </div>
</section>
<section class="band band-cream">
    <div class="wide-wrap">
        <!-- ================= UPCOMING BOOKINGS ================= -->
        <div class="section-head">
            <div>
                <span class="section-kicker">Manage</span>
                <h2>Upcoming bookings</h2>
                <p>Receipts, rosters and cancellations for everything you've booked.</p>
            </div>
            <div class="tabs" role="tablist" style="margin:0">
                <button class="tab active" type="button" role="tab" aria-selected="true" data-tab="tabCourts">Reserved courts <b class="tab-count"><?= count($upcomingBookings) ?></b></button>
                <button class="tab" type="button" role="tab" aria-selected="false" data-tab="tabPlays">Open play games <b class="tab-count"><?= count($upcomingPlays) ?></b></button>
            </div>
        </div>

        <div class="tab-panel" id="tabCourts" role="tabpanel">
            <?php if (count($upcomingBookings) === 0): ?>
                <p class="empty">No court reservations. <a href="<?= BASE_URL ?>venues.php">Book a court</a></p>
            <?php else: ?>
                <div class="ticket-grid">
                    <?php foreach ($upcomingBookings as $booking): ?>
                        <article class="ticket">
                            <div class="ticket-main">
                                <div class="ticket-top">
                                    <img src="<?= photoUrl($booking['LogoPath'], 'ball.svg') ?>" alt="">
                                    <span><?= e($booking['VenueName']) ?><small>Court rental</small></span>
                                    <span class="badge badge-sky"><?= e($booking['CourtName']) ?></span>
                                </div>
                                <h3><?= date('D, M j', strtotime($booking['BookingDate'])) ?></h3>
                                <p class="ticket-time">
                                    <svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="12" cy="12" r="9"/><path d="M12 7v5l3 2"/></svg>
                                    <?= formatTime($booking['StartTime']) ?> &ndash; <?= formatTime($booking['EndTime']) ?>
                                </p>
                            </div>
                            <div class="ticket-stub">
                                <small>Ref</small>
                                <strong><?= e($booking['ReferenceCode']) ?></strong>
                                <span class="ticket-price"><?= peso($booking['TotalAmount']) ?></span>
                                <div class="ticket-actions">
                                    <a class="btn btn-small" href="<?= BASE_URL ?>receipt.php?type=court&id=<?= $booking['BookingID'] ?>">Receipt</a>
                                    <form method="post" class="inline-form" data-confirm="Cancel this court booking?">
                                        <?= csrfField() ?>
                                        <input type="hidden" name="action" value="cancel_booking">
                                        <input type="hidden" name="booking_id" value="<?= $booking['BookingID'] ?>">
                                        <button class="link-button" type="submit">Cancel</button>
                                    </form>
                                </div>
                            </div>
                        </article>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        </div>

        <div class="tab-panel" id="tabPlays" role="tabpanel" hidden>
            <?php if (count($upcomingPlays) === 0): ?>
                <p class="empty">You haven't joined any open play. <a href="<?= BASE_URL ?>open_plays.php">Browse open plays</a></p>
            <?php else: ?>
                <div class="ticket-grid">
                    <?php foreach ($upcomingPlays as $reg): ?>
                        <article class="ticket ticket-play">
                            <div class="ticket-main">
                                <div class="ticket-top">
                                    <img src="<?= photoUrl($reg['LogoPath'], 'ball.svg') ?>" alt="">
                                    <span><?= e($reg['VenueName']) ?><small>Open play</small></span>
                                    <?php if ($reg['Status'] === 'Pending'): ?>
                                        <span class="badge badge-muted">Waiting for venue</span>
                                    <?php else: ?>
                                        <span class="badge badge-pink">Registered</span>
                                    <?php endif; ?>
                                </div>
                                <h3><?= e($reg['Title']) ?></h3>
                                <p class="ticket-time">
                                    <svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="12" cy="12" r="9"/><path d="M12 7v5l3 2"/></svg>
                                    <?= date('D, M j', strtotime($reg['PlayDate'])) ?> &middot; <?= formatTime($reg['StartTime']) ?> &ndash; <?= formatTime($reg['EndTime']) ?>
                                </p>
                            </div>
                            <div class="ticket-stub">
                                <small>Ref</small>
                                <strong><?= e($reg['ReferenceCode']) ?></strong>
                                <span class="ticket-price"><?= peso($reg['TotalAmount']) ?></span>
                                <div class="ticket-actions">
                                    <a class="btn btn-small" href="<?= BASE_URL ?>receipt.php?type=play&id=<?= $reg['RegistrationID'] ?>">Receipt</a>
                                    <a class="link-button" style="color:var(--ink)" href="<?= BASE_URL ?>open_play.php?id=<?= $reg['OpenPlayID'] ?>">Roster</a>
                                </div>
                            </div>
                        </article>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        </div>

        <!-- ================= PAST ACTIVITY ================= -->
        <div class="section-head" id="history" style="margin-top:72px">
            <div>
                <span class="section-kicker">History</span>
                <h2>Past activity</h2>
            </div>
            <span class="muted"><?= count($pastActivity) ?> item<?= count($pastActivity) === 1 ? '' : 's' ?></span>
        </div>

        <?php if (count($pastActivity) === 0): ?>
            <p class="empty">No history yet.</p>
        <?php else: ?>
            <div class="history">
                <?php foreach ($pastActivity as $item): ?>
                    <?php
                    if ($item['Kind'] === 'court') {
                        $label = $item['Status'] === 'Cancelled' ? 'Cancelled' : 'Completed';
                        $title = $item['VenueName'] . ' · ' . $item['CourtName'];
                        $link = 'receipt.php?type=court&id=' . $item['BookingID'];
                    } else {
                        $label = $item['PlayStatus'] === 'Cancelled' ? 'Cancelled by venue'
                            : ['Left' => 'Left', 'Declined' => 'Declined by venue', 'Pending' => 'Not confirmed'][$item['Status']] ?? 'Played';
                        $title = $item['Title'] . ' · ' . $item['VenueName'];
                        $link = 'receipt.php?type=play&id=' . $item['RegistrationID'];
                    }
                    $done = in_array($label, ['Completed', 'Played']);
                    ?>
                    <a class="history-row" href="<?= BASE_URL . $link ?>">
                        <span class="history-icon <?= $done ? 'ok' : 'no' ?>"><?= $done ? '&#10003;' : '&times;' ?></span>
                        <span class="history-date"><strong><?= date('M j', strtotime($item['BookingDate'])) ?></strong><small><?= date('Y', strtotime($item['BookingDate'])) ?></small></span>
                        <span class="history-text">
                            <span class="badge <?= $item['Kind'] === 'court' ? 'badge-sky' : 'badge-pink' ?>"><?= $item['Kind'] === 'court' ? 'Court' : 'Open play' ?></span>
                            <strong><?= e($title) ?></strong>
                            <small><?= formatTime($item['StartTime']) ?> &ndash; <?= formatTime($item['EndTime']) ?> &middot; <?= e($label) ?></small>
                        </span>
                        <span class="history-amount"><?= peso($item['TotalAmount']) ?><small><?= e($item['ReferenceCode']) ?></small></span>
                        <i class="db-row-go">&rarr;</i>
                    </a>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>
    </div>
</section>
<?php include 'includes/footer.php'; ?>
