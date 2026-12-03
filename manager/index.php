<?php
require_once '../includes/bootstrap.php';
/** @var resource $conn  database connection created in includes/db.php */
requireRole('manager');

$venueId = currentUser()['VenueID'];

// ---------- change venue photo or logo ----------
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    checkCsrf();
    $isLogo = ($_POST['which'] ?? '') === 'logo';
    $field = $isLogo ? 'venue_logo' : 'venue_photo';

    $uploadError = null;
    $imagePath = saveImage($field, $venueId, 'venue', $uploadError);

    if ($uploadError) {
        setFlash('error', $uploadError);
    } elseif ($imagePath === null) {
        setFlash('error', 'Please choose an image to upload.');
    } else {
        // the column name comes from our own code, never from the user
        $sql = $isLogo
            ? "UPDATE PickleballData.Venues SET LogoPath = ? WHERE VenueID = ?"
            : "UPDATE PickleballData.Venues SET PhotoPath = ? WHERE VenueID = ?";
        $stmt = sqlsrv_query($conn, $sql, [$imagePath, $venueId]);
        if ($stmt === false) {
            die(print_r(sqlsrv_errors(), true));
        }
        sqlsrv_free_stmt($stmt);
        setFlash('success', $isLogo ? 'Venue logo updated.' : 'Venue photo updated.');
    }
    redirect('manager/index.php');
}

$sql = "SELECT VenueName, City, PhotoPath, LogoPath, OpenTime, CloseTime FROM PickleballData.Venues WHERE VenueID = ?";
$stmt = sqlsrv_query($conn, $sql, [$venueId]);
if ($stmt === false) {
    die(print_r(sqlsrv_errors(), true));
}
$venue = sqlsrv_fetch_array($stmt, SQLSRV_FETCH_ASSOC);
sqlsrv_free_stmt($stmt);

// dashboard numbers in one query
$sql = "SELECT
          (SELECT COUNT(*) FROM PickleballData.CourtBookings b JOIN PickleballData.Courts c ON c.CourtID = b.CourtID
           WHERE c.VenueID = ? AND b.Status = 'Confirmed' AND b.BookingDate = CAST(GETDATE() AS DATE)) AS TodayBookings,
          (SELECT COUNT(*) FROM PickleballData.CourtBookings b JOIN PickleballData.Courts c ON c.CourtID = b.CourtID
           WHERE c.VenueID = ? AND b.Status = 'Confirmed' AND b.BookingDate >= CAST(GETDATE() AS DATE)) AS UpcomingBookings,
          (SELECT COUNT(*) FROM PickleballData.OpenPlays
           WHERE VenueID = ? AND Status = 'Open' AND PlayDate >= CAST(GETDATE() AS DATE)) AS UpcomingPlays,
          (SELECT ISNULL(SUM(b.TotalAmount), 0) FROM PickleballData.CourtBookings b JOIN PickleballData.Courts c ON c.CourtID = b.CourtID
           WHERE c.VenueID = ? AND b.Status = 'Confirmed'
             AND YEAR(b.BookingDate) = YEAR(GETDATE()) AND MONTH(b.BookingDate) = MONTH(GETDATE()))
          + (SELECT ISNULL(SUM(r.TotalAmount), 0) FROM PickleballData.OpenPlayRegistrations r
             JOIN PickleballData.OpenPlays op ON op.OpenPlayID = r.OpenPlayID
             WHERE op.VenueID = ? AND r.Status = 'Joined' AND op.Status = 'Open'
               AND YEAR(op.PlayDate) = YEAR(GETDATE()) AND MONTH(op.PlayDate) = MONTH(GETDATE())) AS MonthSales";
$stmt = sqlsrv_query($conn, $sql, [$venueId, $venueId, $venueId, $venueId, $venueId]);
if ($stmt === false) {
    die(print_r(sqlsrv_errors(), true));
}
$stats = sqlsrv_fetch_array($stmt, SQLSRV_FETCH_ASSOC);
sqlsrv_free_stmt($stmt);

// today's court schedule
$sql = "SELECT b.BookingID, b.ReferenceCode, b.StartTime, b.EndTime, b.TotalAmount, c.CourtName, u.FirstName, u.LastName, u.AvatarPath
        FROM PickleballData.CourtBookings b
        JOIN PickleballData.Courts c ON c.CourtID = b.CourtID
        JOIN PickleballData.Users u ON u.UserID = b.UserID
        WHERE c.VenueID = ? AND b.Status = 'Confirmed' AND b.BookingDate = CAST(GETDATE() AS DATE)
        ORDER BY b.StartTime, c.CourtName";
$stmt = sqlsrv_query($conn, $sql, [$venueId]);
if ($stmt === false) {
    die(print_r(sqlsrv_errors(), true));
}
$today = [];
while ($row = sqlsrv_fetch_array($stmt, SQLSRV_FETCH_ASSOC)) {
    $today[] = $row;
}
sqlsrv_free_stmt($stmt);

// next open plays at this venue (for the side panel)
$sql = "SELECT TOP 3 op.OpenPlayID, op.Title, op.PlayDate, op.StartTime, op.EndTime, op.MaxPlayers,
               ISNULL((SELECT SUM(r.SlotsReserved) FROM PickleballData.OpenPlayRegistrations r
                       WHERE r.OpenPlayID = op.OpenPlayID AND r.Status IN ('Joined', 'Pending')), 0) AS SlotsTaken,
               (SELECT COUNT(*) FROM PickleballData.OpenPlayRegistrations r
                WHERE r.OpenPlayID = op.OpenPlayID AND r.Status = 'Pending') AS PendingCount
        FROM PickleballData.OpenPlays op
        WHERE op.VenueID = ? AND op.Status = 'Open' AND op.PlayDate >= CAST(GETDATE() AS DATE)
        ORDER BY op.PlayDate, op.StartTime";
$stmt = sqlsrv_query($conn, $sql, [$venueId]);
if ($stmt === false) {
    die(print_r(sqlsrv_errors(), true));
}
$nextPlays = [];
while ($row = sqlsrv_fetch_array($stmt, SQLSRV_FETCH_ASSOC)) {
    $nextPlays[] = $row;
}
sqlsrv_free_stmt($stmt);

// court usage today: booked hours out of all bookable hours (active courts x opening hours)
$sql = "SELECT (SELECT COUNT(*) FROM PickleballData.Courts WHERE VenueID = ? AND IsActive = 1) AS ActiveCourts,
               (SELECT ISNULL(SUM(DATEDIFF(MINUTE, b.StartTime, b.EndTime) + CASE WHEN b.EndTime = '23:59' THEN 1 ELSE 0 END), 0) / 60.0
                FROM PickleballData.CourtBookings b JOIN PickleballData.Courts c ON c.CourtID = b.CourtID
                WHERE c.VenueID = ? AND b.Status = 'Confirmed' AND b.BookingDate = CAST(GETDATE() AS DATE)) AS HoursToday";
$stmt = sqlsrv_query($conn, $sql, [$venueId, $venueId]);
if ($stmt === false) {
    die(print_r(sqlsrv_errors(), true));
}
$usage = sqlsrv_fetch_array($stmt, SQLSRV_FETCH_ASSOC);
sqlsrv_free_stmt($stmt);
$openHours = closeHour($venue['CloseTime']) - (int)substr($venue['OpenTime'], 0, 2);
$bookableHours = $usage['ActiveCourts'] * $openHours;
$usagePercent = $bookableHours > 0 ? round($usage['HoursToday'] / $bookableHours * 100) : 0;

$pageTitle = 'Admin - ' . $venue['VenueName'];
$activeNav = 'manager';
include '../includes/header.php';
?>

<!-- ================= VENUE BANNER ================= -->
<section class="op-hero-wrap">
    <div class="op-hero mg-hero">
        <img id="venuePreview" class="hero-bg" src="<?= photoUrl($venue['PhotoPath'], 'venue-default.svg') ?>" alt="">
        <div class="op-hero-inner mg-inner">
            <div class="mg-id">
                <form method="post" enctype="multipart/form-data" class="mg-logo-form">
                    <?= csrfField() ?>
                    <input type="hidden" name="which" value="logo">
                    <label class="pf-avatar mg-logo" for="venue_logo" title="Change logo"><span class="visually-hidden">Change venue logo</span>
                        <img id="logoPreview" src="<?= photoUrl($venue['LogoPath'], 'ball.svg') ?>" alt="<?= e($venue['VenueName']) ?> logo">
                        <span class="pf-avatar-edit"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M4 8h3l2-3h6l2 3h3v11H4z"/><circle cx="12" cy="13" r="3.5"/></svg></span>
                        <input id="venue_logo" type="file" name="venue_logo" accept=".jpg,.jpeg,.png,image/jpeg,image/png" data-preview="#logoPreview" data-autosubmit required>
                    </label>
                </form>
                <div>
                    <span class="eyebrow"><span class="dot"></span> Venue admin</span>
                    <h1><?= e($venue['VenueName']) ?></h1>
                    <p class="lead" style="margin:0"><?= e($venue['City']) ?> &middot; <?= hoursLabel($venue['OpenTime'], $venue['CloseTime']) ?></p>
                </div>
            </div>
            <div class="mg-buttons">
                <a class="btn btn-lime btn-small" href="<?= BASE_URL ?>manager/venue.php">Edit venue details</a>
                <form method="post" enctype="multipart/form-data" class="inline-form">
                    <?= csrfField() ?>
                    <input type="hidden" name="which" value="photo">
                    <label class="btn btn-light btn-small" for="venue_photo" style="margin:0">Change cover photo</label>
                    <input id="venue_photo" type="file" name="venue_photo" accept=".jpg,.jpeg,.png,image/jpeg,image/png" data-preview="#venuePreview" data-autosubmit required class="visually-hidden">
                </form>
                <a class="db-link" href="<?= BASE_URL ?>venue.php?id=<?= $venueId ?>">View public page &rarr;</a>
            </div>
        </div>
    </div>
</section>

<section class="band band-cream" style="padding-top:28px">
    <div class="wide-wrap mg-layout">

        <!-- ================= SIDEBAR: venue tools ================= -->
        <nav class="mg-side" aria-label="Venue tools">
            <p class="mg-side-title">Venue tools</p>
            <ul>
                <li><a class="mg-nav active" href="<?= BASE_URL ?>manager/index.php" aria-current="page">
                    <span class="mg-icon ic-lime" aria-hidden="true"><svg viewBox="0 0 24 24"><rect x="3" y="3" width="7" height="7" rx="2"/><rect x="14" y="3" width="7" height="7" rx="2"/><rect x="3" y="14" width="7" height="7" rx="2"/><rect x="14" y="14" width="7" height="7" rx="2"/></svg></span>
                    <span><strong>Overview</strong><small>Today at a glance</small></span></a></li>
                <li><a class="mg-nav" href="<?= BASE_URL ?>manager/open_plays.php">
                    <span class="mg-icon ic-pink" aria-hidden="true"><svg viewBox="0 0 24 24"><circle cx="9" cy="8" r="3.5"/><circle cx="17" cy="9.5" r="2.5"/><path d="M3 20c0-3.3 2.7-6 6-6s6 2.7 6 6M15 20c0-2.5 1.5-4.5 4-4.5"/></svg></span>
                    <span><strong>Open plays</strong><small>Create, edit, cancel</small></span></a></li>
                <li><a class="mg-nav" href="<?= BASE_URL ?>manager/courts.php">
                    <span class="mg-icon ic-sky" aria-hidden="true"><svg viewBox="0 0 24 24"><rect x="4" y="3" width="16" height="18" rx="2"/><path d="M4 12h16M12 3v18"/></svg></span>
                    <span><strong>Courts &amp; rates</strong><small><?= (int)$usage['ActiveCourts'] ?> active court<?= $usage['ActiveCourts'] == 1 ? '' : 's' ?></small></span></a></li>
                <li><a class="mg-nav" href="<?= BASE_URL ?>manager/blocks.php">
                    <span class="mg-icon ic-coral" aria-hidden="true"><svg viewBox="0 0 24 24"><circle cx="12" cy="12" r="9"/><path d="M5.6 5.6l12.8 12.8"/></svg></span>
                    <span><strong>Block hours</strong><small>Maintenance, holidays</small></span></a></li>
                <li><a class="mg-nav" href="<?= BASE_URL ?>manager/bookings.php">
                    <span class="mg-icon ic-lime" aria-hidden="true"><svg viewBox="0 0 24 24"><path d="M6 3h12v18l-3-2-3 2-3-2-3 2z"/><path d="M9 8h6M9 12h6"/></svg></span>
                    <span><strong>Bookings</strong><small>See and cancel</small></span></a></li>
                <li><a class="mg-nav" href="<?= BASE_URL ?>manager/venue.php">
                    <span class="mg-icon ic-sky" aria-hidden="true"><svg viewBox="0 0 24 24"><path d="M4 20h4L19 9l-4-4L4 16z"/></svg></span>
                    <span><strong>Venue details</strong><small>Name, address, hours</small></span></a></li>
            </ul>
        </nav>

        <!-- ================= MAIN ================= -->
        <div class="mg-main">
            <h2 class="visually-hidden">Overview</h2>

            <!-- stats as a description list: label + value are read together -->
            <dl class="mg-kpis">
                <div class="mg-kpi">
                    <dt><span class="mg-icon ic-lime" aria-hidden="true"><svg viewBox="0 0 24 24"><rect x="3.5" y="5" width="17" height="15" rx="3"/><path d="M3.5 10h17M8 3v4M16 3v4"/></svg></span>Bookings today</dt>
                    <dd><?= (int)$stats['TodayBookings'] ?></dd>
                </div>
                <div class="mg-kpi">
                    <dt><span class="mg-icon ic-sky" aria-hidden="true"><svg viewBox="0 0 24 24"><rect x="4" y="3" width="16" height="18" rx="2"/><path d="M4 12h16M12 3v18"/></svg></span>Upcoming rentals</dt>
                    <dd><?= (int)$stats['UpcomingBookings'] ?></dd>
                </div>
                <div class="mg-kpi">
                    <dt><span class="mg-icon ic-pink" aria-hidden="true"><svg viewBox="0 0 24 24"><circle cx="9" cy="8" r="3.5"/><circle cx="17" cy="9.5" r="2.5"/><path d="M3 20c0-3.3 2.7-6 6-6s6 2.7 6 6M15 20c0-2.5 1.5-4.5 4-4.5"/></svg></span>Upcoming open plays</dt>
                    <dd><?= (int)$stats['UpcomingPlays'] ?></dd>
                </div>
                <div class="mg-kpi mg-kpi-dark">
                    <dt><span class="mg-icon ic-lime" aria-hidden="true"><svg viewBox="0 0 24 24"><path d="M5 20V9M10 20V4M15 20v-8M20 20v-5"/></svg></span>Sales this month</dt>
                    <dd><?= peso($stats['MonthSales']) ?></dd>
                </div>
            </dl>

            <!-- court usage meter (text + bar, so it does not rely on colour) -->
            <div class="mg-usage">
                <div>
                    <h2 id="usage-title">Court usage today</h2>
                    <p><strong><?= rtrim(rtrim(number_format($usage['HoursToday'], 1), '0'), '.') ?> of <?= $bookableHours ?> hours</strong> booked across <?= (int)$usage['ActiveCourts'] ?> court<?= $usage['ActiveCourts'] == 1 ? '' : 's' ?></p>
                </div>
                <div class="mg-usage-bar" role="progressbar" aria-labelledby="usage-title" aria-valuemin="0" aria-valuemax="100" aria-valuenow="<?= $usagePercent ?>" aria-valuetext="<?= $usagePercent ?> percent booked">
                    <span style="width:<?= max(2, $usagePercent) ?>%"></span>
                </div>
                <strong class="mg-usage-pct" aria-hidden="true"><?= $usagePercent ?>%</strong>
            </div>

            <div class="mg-columns">
                <!-- today's schedule -->
                <section class="mg-panel" aria-labelledby="today-title">
                    <header class="mg-panel-head">
                        <div>
                            <p class="section-kicker"><?= date('l, F j') ?></p>
                            <h2 id="today-title">Today on court</h2>
                        </div>
                        <span class="mg-count"><?= count($today) ?> booking<?= count($today) === 1 ? '' : 's' ?></span>
                    </header>
                    <?php if (count($today) === 0): ?>
                        <p class="empty">No court rentals today.</p>
                    <?php else: ?>
                        <ol class="mg-timeline">
                            <?php foreach ($today as $row): ?>
                                <li>
                                    <time class="mg-time" datetime="<?= substr($row['StartTime'], 0, 5) ?>">
                                        <strong><?= formatTime($row['StartTime']) ?></strong>
                                        <small>to <?= formatTime($row['EndTime']) ?></small>
                                    </time>
                                    <a class="mg-booking" href="<?= BASE_URL ?>receipt.php?type=court&id=<?= $row['BookingID'] ?>"
                                       aria-label="Receipt <?= e($row['ReferenceCode']) ?>: <?= e($row['FirstName'] . ' ' . $row['LastName']) ?>, <?= e($row['CourtName']) ?>, <?= formatTime($row['StartTime']) ?> to <?= formatTime($row['EndTime']) ?>, <?= strip_tags(html_entity_decode(peso($row['TotalAmount']))) ?>">
                                        <?= avatarHtml($row['AvatarPath'], $row['FirstName'], $row['LastName']) ?>
                                        <span class="mg-booking-text">
                                            <strong><?= e($row['FirstName'] . ' ' . $row['LastName']) ?></strong>
                                            <small><?= e($row['CourtName']) ?> &middot; Ref <?= e($row['ReferenceCode']) ?></small>
                                        </span>
                                        <span class="mg-booking-amt"><?= peso($row['TotalAmount']) ?></span>
                                        <span class="mg-chev" aria-hidden="true">&rarr;</span>
                                    </a>
                                </li>
                            <?php endforeach; ?>
                        </ol>
                    <?php endif; ?>
                </section>

                <!-- next open plays -->
                <section class="mg-panel" aria-labelledby="plays-title">
                    <header class="mg-panel-head">
                        <div>
                            <p class="section-kicker">Coming up</p>
                            <h2 id="plays-title">Open plays</h2>
                        </div>
                        <a class="mg-count mg-count-link" href="<?= BASE_URL ?>manager/open_plays.php">Manage all</a>
                    </header>
                    <?php if (count($nextPlays) === 0): ?>
                        <p class="empty">No upcoming open plays. <a href="<?= BASE_URL ?>manager/open_plays.php">Create one</a></p>
                    <?php else: ?>
                        <ul class="mg-plays">
                            <?php foreach ($nextPlays as $play): ?>
                                <?php $pct = min(100, round($play['SlotsTaken'] / $play['MaxPlayers'] * 100)); ?>
                                <li>
                                    <a class="mg-play" href="<?= BASE_URL ?>manager/open_play_players.php?id=<?= $play['OpenPlayID'] ?>">
                                        <time class="db-row-date" datetime="<?= e($play['PlayDate']) ?>">
                                            <strong><?= date('j', strtotime($play['PlayDate'])) ?></strong><small><?= date('M', strtotime($play['PlayDate'])) ?></small>
                                        </time>
                                        <span class="mg-play-text">
                                            <strong><?= e($play['Title']) ?></strong>
                                            <small><?= formatTime($play['StartTime']) ?> &ndash; <?= formatTime($play['EndTime']) ?></small>
                                            <span class="mg-play-fill">
                                                <span class="meter" aria-hidden="true"><span style="width:<?= $pct ?>%"></span></span>
                                                <small><?= (int)$play['SlotsTaken'] ?> of <?= (int)$play['MaxPlayers'] ?> players<?= $play['PendingCount'] > 0 ? ' &middot; <b style="color:#b23d72">' . (int)$play['PendingCount'] . ' to review</b>' : '' ?></small>
                                            </span>
                                        </span>
                                    </a>
                                </li>
                            <?php endforeach; ?>
                        </ul>
                    <?php endif; ?>
                </section>
            </div>
        </div>
    </div>
</section>
<?php include '../includes/footer.php'; ?>
