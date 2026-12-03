<?php
require_once 'includes/bootstrap.php';
/** @var resource $conn  database connection created in includes/db.php */

$search = trim($_GET['q'] ?? '');
$city = trim($_GET['city'] ?? '');

// location options (dropdown + quick chips)
$stmt = sqlsrv_query($conn, "SELECT DISTINCT City FROM PickleballData.Venues ORDER BY City");
if ($stmt === false) {
    die(print_r(sqlsrv_errors(), true));
}
$cities = [];
while ($row = sqlsrv_fetch_array($stmt, SQLSRV_FETCH_ASSOC)) {
    $cities[] = $row['City'];
}
sqlsrv_free_stmt($stmt);

// search by venue name OR court name, filter by city
$sql = "SELECT v.VenueID, v.VenueName, v.Address, v.City, v.PhotoPath, v.LogoPath, v.OpenTime, v.CloseTime,
               COUNT(c.CourtID) AS CourtCount,
               MIN(CASE WHEN c.WeekendRate < c.HourlyRate THEN c.WeekendRate ELSE c.HourlyRate END) AS RateFrom
        FROM PickleballData.Venues v
        JOIN PickleballData.Courts c ON c.VenueID = v.VenueID AND c.IsActive = 1
        WHERE 1 = 1";
$params = [];

if ($search !== '') {
    $sql .= " AND (v.VenueName LIKE ? OR EXISTS (SELECT 1 FROM PickleballData.Courts c2
                                                 WHERE c2.VenueID = v.VenueID AND c2.CourtName LIKE ?))";
    $params[] = '%' . $search . '%';
    $params[] = '%' . $search . '%';
}
if ($city !== '') {
    $sql .= " AND v.City = ?";
    $params[] = $city;
}
$sql .= " GROUP BY v.VenueID, v.VenueName, v.Address, v.City, v.PhotoPath, v.LogoPath, v.OpenTime, v.CloseTime
          ORDER BY v.VenueName";

$stmt = sqlsrv_query($conn, $sql, $params);
if ($stmt === false) {
    die(print_r(sqlsrv_errors(), true));
}
$venues = [];
while ($row = sqlsrv_fetch_array($stmt, SQLSRV_FETCH_ASSOC)) {
    $venues[] = $row;
}
sqlsrv_free_stmt($stmt);

// every active court, grouped by venue (for the open-slot count)
$sql = "SELECT VenueID, CourtID FROM PickleballData.Courts WHERE IsActive = 1";
$stmt = sqlsrv_query($conn, $sql);
if ($stmt === false) {
    die(print_r(sqlsrv_errors(), true));
}
$courtsByVenue = [];
while ($row = sqlsrv_fetch_array($stmt, SQLSRV_FETCH_ASSOC)) {
    $courtsByVenue[$row['VenueID']][] = $row;
}
sqlsrv_free_stmt($stmt);

// open one-hour slots left today (or tomorrow if the venue is already closed), across all its courts
foreach ($venues as $index => $venue) {
    $day = (int)date('G') + 1 >= closeHour($venue['CloseTime'])
        ? date('Y-m-d', strtotime('+1 day'))
        : date('Y-m-d');
    $schedule = getDaySchedule($conn, $venue['VenueID'], $day);
    $openCount = 0;
    foreach ($courtsByVenue[$venue['VenueID']] ?? [] as $court) {
        foreach (hourlySlots($venue['OpenTime'], $venue['CloseTime']) as $slot) {
            if (slotStatus($slot, $court['CourtID'], $day, $schedule) === 'open') {
                $openCount++;
            }
        }
    }
    $venues[$index]['OpenCount'] = $openCount;
    $venues[$index]['OpenDay'] = $day === date('Y-m-d') ? 'today' : 'tomorrow';
}

$pageTitle = 'Court Rental';
$activeNav = 'courts';
include 'includes/header.php';
?>

<!-- ================= HEADER: full-width photo card ================= -->
<section class="op-hero-wrap">
    <div class="op-hero cr-hero">
        <img class="hero-bg" src="<?= BASE_URL ?>uploads/venue/dinknsmash_court.jpg" alt="">
        <div class="op-hero-inner">
            <span class="eyebrow"><span class="dot"></span> <?= count($venues) ?> venue<?= count($venues) === 1 ? '' : 's' ?> &middot; book by the hour</span>
            <h1>Court <span class="hl">Rental</span></h1>
            <p class="lead">Find a venue near you, pick a date and book a private court by the hour. Pay at the venue.</p>

            <form class="search-pill hero-pill" method="get" role="search">
                <label class="search-seg">
                    <svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="11" cy="11" r="7"/><path d="m20 20-3.5-3.5"/></svg>
                    <span class="search-text">
                        <small>Venue or court</small>
                        <input name="q" value="<?= e($search) ?>" placeholder="Try “ALAB” or “Court 1”" aria-label="Search venue or court">
                    </span>
                </label>
                <label class="search-seg">
                    <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M12 21s-7-6.2-7-11.5A7 7 0 0 1 19 9.5C19 14.8 12 21 12 21z"/><circle cx="12" cy="9.5" r="2.5"/></svg>
                    <span class="search-text">
                        <small>Location</small>
                        <select name="city" aria-label="Location">
                            <option value="">Anywhere in the Philippines</option>
                            <?php foreach ($cities as $option): ?>
                                <option <?= $city === $option ? 'selected' : '' ?>><?= e($option) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </span>
                </label>
                <button class="btn btn-lime search-btn" type="submit">
                    <svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="11" cy="11" r="7"/><path d="m20 20-3.5-3.5"/></svg>
                    Search
                </button>
            </form>

            <!-- quick location chips: one click filters by city (keeps the typed search) -->
            <nav class="op-group" aria-label="Filter by location">
                <span>Location</span>
                <a class="<?= $city === '' ? 'active' : '' ?>" href="?<?= http_build_query(['q' => $search]) ?>">All</a>
                <?php foreach ($cities as $option): ?>
                    <a class="<?= $city === $option ? 'active' : '' ?>" href="?<?= http_build_query(['q' => $search, 'city' => $option]) ?>"><?= e(explode(',', $option)[0]) ?></a>
                <?php endforeach; ?>
            </nav>
        </div>
    </div>
</section>

<!-- ================= VENUES ================= -->
<section class="band band-cream" style="padding-top:48px">
    <div class="wide-wrap">
        <div class="results-head" style="padding:0 clamp(4px, 2vw, 24px)">
            <p class="muted" style="margin:0">
                <strong style="color:var(--ink)"><?= count($venues) ?></strong> venue<?= count($venues) === 1 ? '' : 's' ?> found<?= $search !== '' ? ' for “' . e($search) . '”' : '' ?><?= $city !== '' ? ' in ' . e($city) : '' ?>
            </p>
            <?php if ($search !== '' || $city !== ''): ?>
                <a class="small" href="<?= BASE_URL ?>venues.php">Clear filters &times;</a>
            <?php endif; ?>
        </div>

        <?php if (count($venues) === 0): ?>
            <p class="empty">No venues match your search. <a href="<?= BASE_URL ?>venues.php">Show all venues</a></p>
        <?php else: ?>
            <div class="cr-grid">
                <?php foreach ($venues as $venue): ?>
                    <a class="cr-card" href="<?= BASE_URL ?>venue.php?id=<?= $venue['VenueID'] ?>">
                        <div class="cr-photo">
                            <img src="<?= photoUrl($venue['PhotoPath'], 'venue-default.svg') ?>" alt="<?= e($venue['VenueName']) ?>">
                            <span class="op-price"><?= peso($venue['RateFrom']) ?><small>/hr</small></span>
                            <span class="cr-open <?= $venue['OpenCount'] === 0 ? 'none' : '' ?>">
                                <i></i><?= $venue['OpenCount'] ?> open slot<?= $venue['OpenCount'] === 1 ? '' : 's' ?> <?= $venue['OpenDay'] ?>
                            </span>
                            <img class="cr-logo" src="<?= photoUrl($venue['LogoPath'], 'ball.svg') ?>" alt="">
                        </div>
                        <div class="cr-body">
                            <h3><?= e($venue['VenueName']) ?></h3>
                            <ul class="cr-facts">
                                <li>
                                    <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M12 21s-7-6.2-7-11.5A7 7 0 0 1 19 9.5C19 14.8 12 21 12 21z"/><circle cx="12" cy="9.5" r="2.5"/></svg>
                                    <?= e($venue['Address']) ?>, <?= e($venue['City']) ?>
                                </li>
                                <li>
                                    <svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="12" cy="12" r="9"/><path d="M12 7v5l3 2"/></svg>
                                    <?= hoursLabel($venue['OpenTime'], $venue['CloseTime']) ?>
                                </li>
                                <li>
                                    <svg viewBox="0 0 24 24" aria-hidden="true"><rect x="4" y="3" width="16" height="18" rx="2"/><path d="M4 12h16M12 3v18"/></svg>
                                    <?= (int)$venue['CourtCount'] ?> court<?= $venue['CourtCount'] == 1 ? '' : 's' ?> to book
                                </li>
                            </ul>
                            <div class="op-foot">
                                <span class="cr-from">from <b><?= peso($venue['RateFrom']) ?></b> / hour</span>
                                <span class="op-join">View slots <i>&rarr;</i></span>
                            </div>
                        </div>
                    </a>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>
    </div>
</section>

<?php include 'includes/footer.php'; ?>