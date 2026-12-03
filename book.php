<?php
require_once 'includes/bootstrap.php';
/** @var resource $conn  database connection created in includes/db.php */
requireRole('player');

$user = currentUser();
$courtId = (int)($_GET['court'] ?? $_POST['court'] ?? 0);
$date = $_GET['date'] ?? $_POST['date'] ?? '';
$start = $_GET['start'] ?? $_POST['start'] ?? '';

if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) || !preg_match('/^\d{2}:00$/', $start)) {
    setFlash('error', 'Please choose a time slot first.');
    redirect('venues.php');
}

$sql = "SELECT c.CourtID, c.CourtName, c.HourlyRate, c.WeekendRate,
               v.VenueID, v.VenueName, v.Address, v.City, v.OpenTime, v.CloseTime, v.PhotoPath
        FROM PickleballData.Courts c
        JOIN PickleballData.Venues v ON v.VenueID = c.VenueID
        WHERE c.CourtID = ? AND c.IsActive = 1";
$stmt = sqlsrv_query($conn, $sql, [$courtId]);
if ($stmt === false) {
    die(print_r(sqlsrv_errors(), true));
}
$court = sqlsrv_fetch_array($stmt, SQLSRV_FETCH_ASSOC);
sqlsrv_free_stmt($stmt);

if (!$court) {
    setFlash('error', 'Court not found.');
    redirect('venues.php');
}

$backUrl = 'venue.php?id=' . $court['VenueID'] . '&date=' . $date . '#slots';
$schedule = getDaySchedule($conn, $court['VenueID'], $date);
$startHour = (int)substr($start, 0, 2);
$closeHour = closeHour($court['CloseTime']);

// weekday (Mon-Fri) or weekend (Sat-Sun) price, based on the booking date
$rate = courtRate($court, $date);
$rateLabel = isWeekend($date) ? 'Weekend rate' : 'Weekday rate';

// how many hours in a row are free from the chosen start
// (no fixed limit: up to the next booking, blocked hour or closing time)
$maxHours = 0;
for ($hour = $startHour; $hour < $closeHour; $hour++) {
    if (slotStatus(sprintf('%02d:00', $hour), $courtId, $date, $schedule) !== 'open') {
        break;
    }
    $maxHours++;
}

if ($maxHours === 0 || $startHour < (int)substr($court['OpenTime'], 0, 2)) {
    setFlash('error', 'Sorry, that slot is no longer available.');
    redirect($backUrl);
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    checkCsrf();
    $hours = (int)($_POST['hours'] ?? 1);
    if ($hours < 1 || $hours > $maxHours) {
        setFlash('error', 'Please choose a valid number of hours.');
        redirect('book.php?court=' . $courtId . '&date=' . $date . '&start=' . $start);
    }
    $end = slotEndTime($startHour + $hours);

    sqlsrv_begin_transaction($conn);

    // lock matching rows so two players cannot book the same time at once
    $sql = "SELECT COUNT(*) FROM PickleballData.CourtBookings WITH (UPDLOCK, HOLDLOCK)
            WHERE CourtID = ? AND BookingDate = ? AND Status = 'Confirmed'
              AND StartTime < ? AND EndTime > ?";
    $stmt = sqlsrv_query($conn, $sql, [$courtId, $date, $end, $start]);
    if ($stmt === false) {
        sqlsrv_rollback($conn);
        die(print_r(sqlsrv_errors(), true));
    }
    sqlsrv_fetch($stmt);
    $clashes = sqlsrv_get_field($stmt, 0);
    sqlsrv_free_stmt($stmt);

    $sql = "SELECT COUNT(*) FROM PickleballData.BlockedTimes
            WHERE VenueID = ? AND (CourtID IS NULL OR CourtID = ?) AND BlockDate = ?
              AND StartTime < ? AND EndTime > ?";
    $stmt = sqlsrv_query($conn, $sql, [$court['VenueID'], $courtId, $date, $end, $start]);
    if ($stmt === false) {
        sqlsrv_rollback($conn);
        die(print_r(sqlsrv_errors(), true));
    }
    sqlsrv_fetch($stmt);
    $blocked = sqlsrv_get_field($stmt, 0);
    sqlsrv_free_stmt($stmt);

    if ($clashes > 0 || $blocked > 0) {
        sqlsrv_rollback($conn);
        setFlash('error', 'Sorry, someone just booked that time. Please pick another slot.');
        redirect($backUrl);
    }

    $sql = "INSERT INTO PickleballData.CourtBookings (ReferenceCode, CourtID, UserID, BookingDate, StartTime, EndTime, HourlyRate)
            OUTPUT INSERTED.BookingID
            VALUES (?, ?, ?, ?, ?, ?, ?)";
    $params = [referenceCode('CB'), $courtId, $user['UserID'], $date, $start, $end, $rate];
    $stmt = sqlsrv_query($conn, $sql, $params);
    if ($stmt === false) {
        sqlsrv_rollback($conn);
        die(print_r(sqlsrv_errors(), true));
    }
    sqlsrv_fetch($stmt);
    $bookingId = sqlsrv_get_field($stmt, 0);
    sqlsrv_free_stmt($stmt);

    sqlsrv_commit($conn);

    setFlash('success', 'Court booked! Here is your receipt.');
    redirect('receipt.php?type=court&id=' . $bookingId);
}

$pageTitle = 'Confirm Booking';
$activeNav = 'courts';
include 'includes/header.php';
?>

<section class="page-head container">
    <a href="<?= BASE_URL . $backUrl ?>">&larr; Back to time slots</a>
    <h1 style="margin-top:12px">Confirm booking</h1>
</section>

<section class="container detail" style="padding-bottom:72px">
    <div>
        <img class="detail-photo" src="<?= photoUrl($court['PhotoPath'], 'venue-default.svg') ?>" alt="<?= e($court['VenueName']) ?>">
        <div class="fact-list">
            <div class="fact"><small>Venue</small><strong><?= e($court['VenueName']) ?></strong></div>
            <div class="fact"><small>Court</small><strong><?= e($court['CourtName']) ?> &middot; Pickleball</strong></div>
            <div class="fact"><small>Date</small><strong><?= formatDate($date) ?></strong></div>
            <div class="fact"><small>Location</small><strong><?= e($court['City']) ?></strong></div>
        </div>
    </div>

    <form method="post" class="form-card sticky-box">
        <?= csrfField() ?>
        <input type="hidden" name="court" value="<?= $courtId ?>">
        <input type="hidden" name="date" value="<?= e($date) ?>">
        <input type="hidden" name="start" value="<?= e($start) ?>">

        <h3>Your booking</h3>
        <div class="receipt-row"><span>Start</span><span><?= formatTime($start) ?></span></div>
        <div class="field" style="margin-top:14px">
            <label for="hours">Duration</label>
            <select id="hours" name="hours" data-start="<?= $startHour ?>" data-price="<?= (float)$rate ?>" data-total="#bookingTotal">
                <?php for ($h = 1; $h <= $maxHours; $h++): ?>
                    <option value="<?= $h ?>"><?= $h ?> hour<?= $h > 1 ? 's' : '' ?> (until <?= formatTime(sprintf('%02d:00', $startHour + $h)) ?>)</option>
                <?php endfor; ?>
            </select>
            <?php $freeUntil = formatTime(sprintf('%02d:00', $startHour + $maxHours)); ?>
            <?php if ($startHour + $maxHours >= $closeHour): ?>
                <p class="hint">The court is free until closing at <?= $freeUntil ?> &mdash; book as many hours as you need.</p>
            <?php else: ?>
                <p class="hint">The court is free until <?= $freeUntil ?> (next booking or closed hours after that).</p>
            <?php endif; ?>
        </div>
        <div class="receipt-row"><span>Ends</span><span id="endTime"><?= formatTime(sprintf('%02d:00', $startHour + 1)) ?></span></div>
        <div class="receipt-row"><span><?= $rateLabel ?></span><span><?= peso($rate) ?> / hour</span></div>
        <div class="total-line"><span>Total</span><span id="bookingTotal"><?= peso($rate) ?></span></div>
        <p class="small muted">Payment is settled at the venue. You can cancel from <em>My Plays</em> any time before your slot starts.</p>
        <button class="btn btn-block btn-lime" type="submit">Confirm booking</button>
    </form>
</section>

<?php include 'includes/footer.php'; ?>
