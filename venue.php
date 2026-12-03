<?php
require_once 'includes/bootstrap.php';
/** @var resource $conn  database connection created in includes/db.php */

$venueId = (int)($_GET['id'] ?? 0);

// selected date: today up to 60 days ahead
$date = $_GET['date'] ?? date('Y-m-d');
$minDate = date('Y-m-d');
$maxDate = date('Y-m-d', strtotime('+60 days'));
if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) || $date < $minDate || $date > $maxDate) {
    $date = $minDate;
}

$sql = "SELECT VenueID, VenueName, Address, City, ContactNumber, Description, PhotoPath, LogoPath, OpenTime, CloseTime
        FROM PickleballData.Venues WHERE VenueID = ?";
$stmt = sqlsrv_query($conn, $sql, [$venueId]);
if ($stmt === false) {
    die(print_r(sqlsrv_errors(), true));
}
$venue = sqlsrv_fetch_array($stmt, SQLSRV_FETCH_ASSOC);
sqlsrv_free_stmt($stmt);

if (!$venue) {
    setFlash('error', 'Venue not found.');
    redirect('venues.php');
}

$sql = "SELECT c.CourtID, c.CourtName, c.HourlyRate, c.WeekendRate
        FROM PickleballData.Courts c
        WHERE c.VenueID = ? AND c.IsActive = 1
        ORDER BY c.CourtName";
$stmt = sqlsrv_query($conn, $sql, [$venueId]);
if ($stmt === false) {
    die(print_r(sqlsrv_errors(), true));
}
$courts = [];
while ($row = sqlsrv_fetch_array($stmt, SQLSRV_FETCH_ASSOC)) {
    $courts[] = $row;
}
sqlsrv_free_stmt($stmt);

// upcoming open plays at this venue
$sql = "SELECT TOP 3 OpenPlayID, Title, PlayDate, StartTime, EndTime, Fee
        FROM PickleballData.OpenPlays
        WHERE VenueID = ? AND Status = 'Open' AND PlayDate >= CAST(GETDATE() AS DATE)
        ORDER BY PlayDate, StartTime";
$stmt = sqlsrv_query($conn, $sql, [$venueId]);
if ($stmt === false) {
    die(print_r(sqlsrv_errors(), true));
}
$venuePlays = [];
while ($row = sqlsrv_fetch_array($stmt, SQLSRV_FETCH_ASSOC)) {
    $venuePlays[] = $row;
}
sqlsrv_free_stmt($stmt);

$schedule = getDaySchedule($conn, $venueId, $date);
$slots = hourlySlots($venue['OpenTime'], $venue['CloseTime']);

// reason text if the whole venue is closed that day
$venueClosedReason = null;
foreach ($schedule['blocks'] as $block) {
    if ($block['CourtID'] === null) {
        $venueClosedReason = $block['Reason'] . ' (' . formatTime($block['StartTime']) . ' - ' . formatTime($block['EndTime']) . ')';
    }
}

$pageTitle = $venue['VenueName'];
$activeNav = 'courts';
include 'includes/header.php';
?>

<section class="rental">
    <div class="rental-photo" style="text-align:left">
        <img src="<?= photoUrl($venue['PhotoPath'], 'venue-default.svg') ?>" alt="<?= e($venue['VenueName']) ?>">
        <div class="venue-title">
            <?php if ($venue['LogoPath']): ?>
                <img class="venue-logo" src="<?= BASE_URL . e($venue['LogoPath']) ?>" alt="<?= e($venue['VenueName']) ?> logo">
            <?php endif; ?>
            <h1 style="font-size:clamp(1.8rem,4vw,2.6rem);margin:0"><?= e($venue['VenueName']) ?></h1>
        </div>
        <p style="margin:0;text-transform:uppercase;font-size:.85rem;font-weight:700"><?= e($venue['Address']) ?>, <?= e($venue['City']) ?></p>
        <p class="muted small"><?= hoursLabel($venue['OpenTime'], $venue['CloseTime']) ?><?=$venue['ContactNumber'] ? ' &middot; ' . e($venue['ContactNumber']) : '' ?></p>
        <?php if ($venue['Description']): ?><p><?= e($venue['Description']) ?></p><?php endif; ?>
    </div>
    <div class="rental-slots">
        <h2 style="font-size:1.5rem">Choose a date</h2>
        <div class="date-strip" aria-label="Next 14 days">
            <?php for ($i = 0; $i < 14; $i++): ?>
                <?php $day = date('Y-m-d', strtotime("+$i days")); ?>
                <a class="date-chip <?= $day === $date ? 'active' : '' ?>" href="?id=<?= $venueId ?>&date=<?= $day ?>#slots">
                    <small><?= date('D', strtotime($day)) ?></small>
                    <strong><?= date('j', strtotime($day)) ?></strong>
                    <small><?= date('M', strtotime($day)) ?></small>
                </a>
            <?php endfor; ?>
        </div>
        <form method="get" class="field" style="max-width:240px">
            <input type="hidden" name="id" value="<?= $venueId ?>">
            <label for="datePicker">Or pick any date</label>
            <input id="datePicker" type="date" name="date" value="<?= $date ?>" min="<?= $minDate ?>" max="<?= $maxDate ?>">
            <noscript><button class="btn btn-small" type="submit">Go</button></noscript>
        </form>

        <?php if ($venuePlays): ?>
            <p class="label" style="margin-top:18px">Open plays here</p>
            <?php foreach ($venuePlays as $play): ?>
                <p class="small" style="margin:4px 0">
                    <a href="<?= BASE_URL ?>open_play.php?id=<?= $play['OpenPlayID'] ?>"><strong><?= e($play['Title']) ?></strong></a>
                    &middot; <?= date('M j', strtotime($play['PlayDate'])) ?>, <?= formatTime($play['StartTime']) ?> &middot; <?= peso($play['Fee']) ?>
                </p>
            <?php endforeach; ?>
        <?php endif; ?>
    </div>
</section>

<section class="band band-cream" id="slots">
    <div class="container">
        <div class="section-head">
            <h2>Available courts &middot; <?= date('M j', strtotime($date)) ?></h2>
            <span class="muted"><?= formatDate($date) ?></span>
        </div>

        <?php if ($venueClosedReason): ?>
            <div class="alert alert-info" style="margin:0 0 18px">Venue notice: <?= e($venueClosedReason) ?></div>
        <?php endif; ?>

        <div class="legend">
            <span><i class="slot-open"></i> Open &ndash; click to book</span>
            <span><i class="slot-booked"></i> Booked</span>
            <span><i class="slot-blocked"></i> Closed / maintenance</span>
            <span><i class="slot-past"></i> Past</span>
        </div>

        <?php if (count($courts) === 0): ?>
            <p class="empty">This venue has no courts available right now.</p>
        <?php else: ?>
            <div class="court-grid">
                <?php foreach ($courts as $court): ?>
                    <?php
                    $openCount = 0;
                    foreach ($slots as $slot) {
                        if (slotStatus($slot, $court['CourtID'], $date, $schedule) === 'open') {
                            $openCount++;
                        }
                    }
                    ?>
                    <div class="court-column">
                        <h3><?= e($court['CourtName']) ?></h3>
                        <p class="small muted" style="margin:0 0 4px"><?= peso(courtRate($court, $date)) ?>/hr <?= isWeekend($date) ? 'weekend' : 'weekday' ?> rate</p>
                        <?php if ((float)$court['WeekendRate'] !== (float)$court['HourlyRate']): ?>
                            <p class="small muted" style="margin:0 0 4px">Mon&ndash;Fri <?= peso($court['HourlyRate']) ?> &middot; Sat&ndash;Sun <?= peso($court['WeekendRate']) ?></p>
                        <?php endif; ?>
                        <span class="badge <?= $openCount > 0 ? 'badge-success' : 'badge-muted' ?>"><?= $openCount ?> open slot<?= $openCount === 1 ? '' : 's' ?></span>
                        <div class="slot-list">
                            <?php foreach ($slots as $slot): ?>
                                <?php $status = slotStatus($slot, $court['CourtID'], $date, $schedule); ?>
                                <?php if ($status === 'open'): ?>
                                    <a class="slot slot-open" href="<?= BASE_URL ?>book.php?court=<?= $court['CourtID'] ?>&date=<?= $date ?>&start=<?= $slot ?>"><?= formatTime($slot) ?> Open</a>
                                <?php else: ?>
                                    <span class="slot slot-<?= $status ?>"><?= formatTime($slot) ?> <?= ['booked' => 'Booked', 'blocked' => 'Closed', 'past' => 'Past'][$status] ?></span>
                                <?php endif; ?>
                            <?php endforeach; ?>
                        </div>
                    </div>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>
    </div>
</section>

<?php include 'includes/footer.php'; ?>
