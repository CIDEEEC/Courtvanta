<?php
require_once 'includes/bootstrap.php';
/** @var resource $conn  database connection created in includes/db.php */

$venueId = (int)($_GET['venue'] ?? 0);
$date = $_GET['date'] ?? '';
if ($date !== '' && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
    $date = '';
}
$groupBy = ($_GET['group'] ?? 'date') === 'venue' ? 'venue' : 'date';

$stmt = sqlsrv_query($conn, "SELECT VenueID, VenueName FROM PickleballData.Venues ORDER BY VenueName");
if ($stmt === false) {
    die(print_r(sqlsrv_errors(), true));
}
$venues = [];
while ($row = sqlsrv_fetch_array($stmt, SQLSRV_FETCH_ASSOC)) {
    $venues[] = $row;
}
sqlsrv_free_stmt($stmt);

// upcoming open plays + how many slots are already taken
$sql = "SELECT op.OpenPlayID, op.Title, op.PlayDate, op.StartTime, op.EndTime, op.SkillLevel,
               op.CourtsUsed, op.MaxPlayers, op.Fee, op.PhotoPath, v.VenueName, v.City, v.LogoPath,
               ISNULL(SUM(r.SlotsReserved), 0) AS SlotsTaken
        FROM PickleballData.OpenPlays op
        JOIN PickleballData.Venues v ON v.VenueID = op.VenueID
        LEFT JOIN PickleballData.OpenPlayRegistrations r ON r.OpenPlayID = op.OpenPlayID AND r.Status IN ('Joined', 'Pending')
        WHERE op.Status = 'Open'
          AND (op.PlayDate > CAST(GETDATE() AS DATE)
               OR (op.PlayDate = CAST(GETDATE() AS DATE) AND op.EndTime > CAST(GETDATE() AS TIME)))";
$params = [];
if ($venueId > 0) {
    $sql .= " AND op.VenueID = ?";
    $params[] = $venueId;
}
if ($date !== '') {
    $sql .= " AND op.PlayDate = ?";
    $params[] = $date;
}
$sql .= " GROUP BY op.OpenPlayID, op.Title, op.PlayDate, op.StartTime, op.EndTime, op.SkillLevel,
                   op.CourtsUsed, op.MaxPlayers, op.Fee, op.PhotoPath, v.VenueName, v.City, v.LogoPath
          ORDER BY " . ($groupBy === 'venue' ? "v.VenueName, op.PlayDate, op.StartTime" : "op.PlayDate, op.StartTime");

$stmt = sqlsrv_query($conn, $sql, $params);
if ($stmt === false) {
    die(print_r(sqlsrv_errors(), true));
}

// put each session under its group heading (a date or a venue name)
$groups = [];
while ($row = sqlsrv_fetch_array($stmt, SQLSRV_FETCH_ASSOC)) {
    $key = $groupBy === 'venue' ? $row['VenueName'] : formatDate($row['PlayDate']);
    $groups[$key][] = $row;
}
sqlsrv_free_stmt($stmt);

$pageTitle = 'Open Plays';
$activeNav = 'openplay';
include 'includes/header.php';


$sessionCount = 0;
foreach ($groups as $plays) {
    $sessionCount += count($plays);
}
?>

<!-- ================= HEADER: full-width photo card ================= -->
<section class="op-hero-wrap">
    <div class="op-hero">
        <img class="hero-bg" src="<?= BASE_URL ?>uploads/venue/picklezone_court.jpg" alt="">
        <div class="op-hero-inner">
            <span class="eyebrow"><span class="dot"></span> <?= $sessionCount ?> upcoming session<?= $sessionCount === 1 ? '' : 's' ?></span>
            <h1>Open <span class="hl">Plays</span></h1>
            <p class="lead">Drop in, rotate partners and meet the community. Reserve your slot and play with new partners every game.</p>

            <form class="search-pill hero-pill" method="get" role="search">
                <label class="search-seg">
                    <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M12 21s-7-6.2-7-11.5A7 7 0 0 1 19 9.5C19 14.8 12 21 12 21z"/><circle cx="12" cy="9.5" r="2.5"/></svg>
                    <span class="search-text">
                        <small>Venue</small>
                        <select name="venue" aria-label="Venue">
                            <option value="0">All venues</option>
                            <?php foreach ($venues as $venue): ?>
                                <option value="<?= $venue['VenueID'] ?>" <?= $venueId === $venue['VenueID'] ? 'selected' : '' ?>><?= e($venue['VenueName']) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </span>
                </label>
                <label class="search-seg">
                    <svg viewBox="0 0 24 24" aria-hidden="true"><rect x="3.5" y="5" width="17" height="15" rx="3"/><path d="M3.5 10h17M8 3v4M16 3v4"/></svg>
                    <span class="search-text">
                        <small>Date</small>
                        <input type="date" name="date" value="<?= e($date) ?>" min="<?= date('Y-m-d') ?>" aria-label="Date">
                    </span>
                </label>
                <input type="hidden" name="group" value="<?= $groupBy ?>">
                <button class="btn btn-lime search-btn" type="submit">
                    <svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="11" cy="11" r="7"/><path d="m20 20-3.5-3.5"/></svg>
                    Find games
                </button>
            </form>

            <!-- group toggle: keeps the current venue / date filter -->
            <nav class="op-group" aria-label="Group sessions">
                <span>Group by</span>
                <a class="<?= $groupBy === 'date' ? 'active' : '' ?>" href="?<?= http_build_query(['venue' => $venueId, 'date' => $date, 'group' => 'date']) ?>">By date</a>
                <a class="<?= $groupBy === 'venue' ? 'active' : '' ?>" href="?<?= http_build_query(['venue' => $venueId, 'date' => $date, 'group' => 'venue']) ?>">By venue</a>
            </nav>
        </div>
    </div>
</section>

<!-- ================= SESSIONS ================= -->
<section class="band band-cream" style="padding-top:48px">
    <div class="wide-wrap">
        <div class="results-head" style="padding:0 clamp(4px, 2vw, 24px)">
            <p class="muted" style="margin:0">
                <strong style="color:var(--ink)"><?= $sessionCount ?></strong> upcoming session<?= $sessionCount === 1 ? '' : 's' ?><?= $date !== '' ? ' on ' . formatDate($date) : '' ?>
            </p>
            <?php if ($venueId > 0 || $date !== ''): ?>
                <a class="small" href="<?= BASE_URL ?>open_plays.php?group=<?= $groupBy ?>">Clear filters &times;</a>
            <?php endif; ?>
        </div>

        <?php if (count($groups) === 0): ?>
            <p class="empty">No open plays match your filters. <a href="<?= BASE_URL ?>open_plays.php">Show all</a></p>
        <?php endif; ?>

        <?php foreach ($groups as $heading => $plays): ?>
            <div class="op-group-head">
                <h2><?= e($heading) ?></h2>
                <span><?= count($plays) ?> session<?= count($plays) === 1 ? '' : 's' ?></span>
            </div>
            <div class="op-grid">
                <?php foreach ($plays as $play): ?>
                    <?php
                    $left = $play['MaxPlayers'] - $play['SlotsTaken'];
                    $percent = min(100, round($play['SlotsTaken'] / $play['MaxPlayers'] * 100));
                    ?>
                    <a class="op-card" href="<?= BASE_URL ?>open_play.php?id=<?= $play['OpenPlayID'] ?>">
                        <div class="op-photo">
                            <img src="<?= photoUrl($play['PhotoPath'], 'openplay-default.svg') ?>" alt="">
                            <span class="op-date">
                                <strong><?= date('j', strtotime($play['PlayDate'])) ?></strong>
                                <small><?= date('M', strtotime($play['PlayDate'])) ?></small>
                            </span>
                            <span class="op-price"><?= peso($play['Fee']) ?><small>/slot</small></span>
                            <?php if ($left <= 0): ?>
                                <span class="op-full">Fully booked</span>
                            <?php elseif ($left <= 5): ?>
                                <span class="op-hot">Only <?= $left ?> left!</span>
                            <?php endif; ?>
                        </div>
                        <div class="op-body">
                            <div class="op-venue">
                                <img src="<?= photoUrl($play['LogoPath'], 'ball.svg') ?>" alt="">
                                <span><?= e($play['VenueName']) ?><small><?= e($play['City']) ?></small></span>
                            </div>
                            <h3><?= e($play['Title']) ?></h3>
                            <p class="op-time">
                                <svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="12" cy="12" r="9"/><path d="M12 7v5l3 2"/></svg>
                                <?= date('D', strtotime($play['PlayDate'])) ?> &middot; <?= formatTime($play['StartTime']) ?> &ndash; <?= formatTime($play['EndTime']) ?>
                            </p>
                            <div class="chip-row">
                                <span class="badge"><?= e($play['SkillLevel']) ?></span>
                                <span class="badge badge-sky"><?= (int)$play['CourtsUsed'] ?> court<?= $play['CourtsUsed'] > 1 ? 's' : '' ?></span>
                                <span class="badge badge-pink"><?= (int)$play['SlotsTaken'] ?> joined</span>
                            </div>
                            <div class="op-foot">
                                <div class="op-slots">
                                    <div class="meter <?= $left <= 0 ? 'full' : '' ?>" aria-hidden="true"><span style="width:<?= $percent ?>%"></span></div>
                                    <small><?= $left > 0 ? '<b>' . $left . '</b> of ' . $play['MaxPlayers'] . ' slots left' : 'No slots left' ?></small>
                                </div>
                                <span class="op-join"><?= $left > 0 ? 'Join' : 'View' ?> <i>&rarr;</i></span>
                            </div>
                        </div>
                    </a>
                <?php endforeach; ?>
            </div>
        <?php endforeach; ?>
    </div>
</section>

<?php include 'includes/footer.php'; ?>