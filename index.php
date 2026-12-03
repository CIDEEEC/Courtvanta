<?php
require_once 'includes/bootstrap.php';
/** @var resource $conn  database connection created in includes/db.php */

// numbers for the hero
$sql = "SELECT (SELECT COUNT(*) FROM PickleballData.Venues) AS VenueCount,
               (SELECT COUNT(*) FROM PickleballData.Courts WHERE IsActive = 1) AS CourtCount,
               (SELECT COUNT(*) FROM PickleballData.OpenPlays
                WHERE Status = 'Open' AND PlayDate >= CAST(GETDATE() AS DATE)) AS PlayCount";
$stmt = sqlsrv_query($conn, $sql);
if ($stmt === false) {
    die(print_r(sqlsrv_errors(), true));
}
$stats = sqlsrv_fetch_array($stmt, SQLSRV_FETCH_ASSOC);
sqlsrv_free_stmt($stmt);

// cities for the hero search
$stmt = sqlsrv_query($conn, "SELECT DISTINCT City FROM PickleballData.Venues ORDER BY City");
if ($stmt === false) {
    die(print_r(sqlsrv_errors(), true));
}
$cities = [];
while ($row = sqlsrv_fetch_array($stmt, SQLSRV_FETCH_ASSOC)) {
    $cities[] = $row['City'];
}
sqlsrv_free_stmt($stmt);

// featured venues (with their lowest hourly rate): all venues with courts, shuffled below
$sql = "SELECT v.VenueID, v.VenueName, v.City, v.Description, v.PhotoPath, v.LogoPath, v.OpenTime, v.CloseTime,
               MIN(CASE WHEN c.WeekendRate < c.HourlyRate THEN c.WeekendRate ELSE c.HourlyRate END) AS RateFrom,
               COUNT(c.CourtID) AS CourtCount
        FROM PickleballData.Venues v
        JOIN PickleballData.Courts c ON c.VenueID = v.VenueID AND c.IsActive = 1
        GROUP BY v.VenueID, v.VenueName, v.City, v.Description, v.PhotoPath, v.LogoPath, v.OpenTime, v.CloseTime
        ORDER BY v.VenueID";
$stmt = sqlsrv_query($conn, $sql);
if ($stmt === false) {
    die(print_r(sqlsrv_errors(), true));
}
$featuredVenues = [];
while ($row = sqlsrv_fetch_array($stmt, SQLSRV_FETCH_ASSOC)) {
    $featuredVenues[] = $row;
}
sqlsrv_free_stmt($stmt);

// shuffle every 5 minutes: the seed is the number of the current 5-minute window,
// so everyone gets the same 4 venues until the window changes, then a new random 4
$shuffleWindow = intdiv(time(), 300);
mt_srand($shuffleWindow);
shuffle($featuredVenues);
mt_srand();                                    // back to normal random numbers for the rest of the page
$lowestRate = count($featuredVenues) > 0 ? min(array_column($featuredVenues, 'RateFrom')) : 0;   // across ALL venues
$featuredVenues = array_slice($featuredVenues, 0, 4);
$nextShuffleIn = 300 - (time() % 300);         // seconds until the next shuffle

// every venue with at least one bookable court, for the "Partner venues" logos
// (no TOP limit, so newly registered venues appear right away)
$sql = "SELECT v.VenueID, v.VenueName, v.LogoPath
        FROM PickleballData.Venues v
        WHERE EXISTS (SELECT 1 FROM PickleballData.Courts c WHERE c.VenueID = v.VenueID AND c.IsActive = 1)
        ORDER BY v.VenueID";
$stmt = sqlsrv_query($conn, $sql);
if ($stmt === false) {
    die(print_r(sqlsrv_errors(), true));
}
$partnerVenues = [];
while ($row = sqlsrv_fetch_array($stmt, SQLSRV_FETCH_ASSOC)) {
    $partnerVenues[] = $row;
}
sqlsrv_free_stmt($stmt);

// same 5-minute shuffle as the featured venues (different seed, so the two lists differ)
mt_srand(intdiv(time(), 300) + 7919);
shuffle($partnerVenues);
mt_srand();
$partnerVenues = array_slice($partnerVenues, 0, 5);   // show 5 logos (one row); a new random 5 every 5 minutes

// next four open plays
$sql = "SELECT TOP 4 op.OpenPlayID, op.Title, op.PlayDate, op.StartTime, op.EndTime, op.SkillLevel,
               op.CourtsUsed, op.MaxPlayers, op.Fee, op.PhotoPath, v.VenueName, v.City, v.LogoPath,
               ISNULL((SELECT SUM(r.SlotsReserved) FROM PickleballData.OpenPlayRegistrations r
                       WHERE r.OpenPlayID = op.OpenPlayID AND r.Status IN ('Joined', 'Pending')), 0) AS SlotsTaken
        FROM PickleballData.OpenPlays op
        JOIN PickleballData.Venues v ON v.VenueID = op.VenueID
        WHERE op.Status = 'Open'
          AND (op.PlayDate > CAST(GETDATE() AS DATE)
               OR (op.PlayDate = CAST(GETDATE() AS DATE) AND op.StartTime > CAST(GETDATE() AS TIME)))
        ORDER BY op.PlayDate, op.StartTime";
$stmt = sqlsrv_query($conn, $sql);
if ($stmt === false) {
    die(print_r(sqlsrv_errors(), true));
}
$openPlays = [];
while ($row = sqlsrv_fetch_array($stmt, SQLSRV_FETCH_ASSOC)) {
    $openPlays[] = $row;
}
sqlsrv_free_stmt($stmt);

// live court availability: the first active court of each venue.
// Every 5 minutes a random 8 venues are picked for the tabs.
$sql = "SELECT v.VenueID, v.VenueName, v.Address, v.City, v.PhotoPath, v.LogoPath, v.OpenTime, v.CloseTime,
               c.CourtID, c.CourtName, c.HourlyRate, c.WeekendRate
        FROM PickleballData.Venues v
        JOIN PickleballData.Courts c
          ON c.CourtID = (SELECT MIN(c2.CourtID) FROM PickleballData.Courts c2
                          WHERE c2.VenueID = v.VenueID AND c2.IsActive = 1)
        ORDER BY v.VenueID";
$stmt = sqlsrv_query($conn, $sql);
if ($stmt === false) {
    die(print_r(sqlsrv_errors(), true));
}
$liveVenues = [];
while ($row = sqlsrv_fetch_array($stmt, SQLSRV_FETCH_ASSOC)) {
    $liveVenues[] = $row;
}
sqlsrv_free_stmt($stmt);

mt_srand(intdiv(time(), 300) + 104729);      // own seed, so the order differs from the other shuffled sections
shuffle($liveVenues);
mt_srand();
$liveVenues = array_slice($liveVenues, 0, 8);  // at most 8 tabs

// open slots only for the venues that are shown
foreach ($liveVenues as $index => $row) {
    // show tomorrow once the venue is already closed for today
    $row['Date'] = (int)date('G') + 1 >= closeHour($row['CloseTime'])
        ? date('Y-m-d', strtotime('+1 day'))
        : date('Y-m-d');

    // up to 8 upcoming one-hour slots with their status, and how many are open
    $schedule = getDaySchedule($conn, $row['VenueID'], $row['Date']);
    $row['Slots'] = [];
    $row['OpenCount'] = 0;
    $daySlots = hourlySlots($row['OpenTime'], $row['CloseTime']);
    $row['TotalSlots'] = count($daySlots);
    foreach ($daySlots as $slot) {
        $status = slotStatus($slot, $row['CourtID'], $row['Date'], $schedule);
        if ($status === 'open') {
            $row['OpenCount']++;
        }
        if ($status !== 'past' && count($row['Slots']) < 8) {
            $row['Slots'][] = ['time' => $slot, 'status' => $status];
        }
    }
    $liveVenues[$index] = $row;
}

$nextPlay = $openPlays[0] ?? null;

$pageTitle = 'Sports Hub and Community';
include 'includes/header.php';
?>

<!-- ================= HERO ================= -->
<section class="hero-v3">
    <!-- full-width photo card: 20px gap on both sides -->
    <div class="hero-wide">
        <img class="hero-bg" src="<?= BASE_URL ?>uploads/venue/alab_court.jpg" alt="">
        <div class="hero-inner">
            <div class="hero-copy">
                <span class="eyebrow"><span class="dot"></span> Courts open today across the Philippines</span>
                <h1>Find a court.<br>Find your <span class="hl">people.</span></h1>
                <p class="lead">Book courts by the hour or drop into an open play. Everything you need to get on court, in one place.</p>

                <form class="search-pill hero-pill" action="<?= BASE_URL ?>venues.php" method="get" role="search">
                    <label class="search-seg">
                        <svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="11" cy="11" r="7"/><path d="m20 20-3.5-3.5"/></svg>
                        <span class="search-text">
                            <small>Venue or court</small>
                            <input name="q" placeholder="Try “ALAB”" aria-label="Search a venue or court">
                        </span>
                    </label>
                    <label class="search-seg">
                        <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M12 21s-7-6.2-7-11.5A7 7 0 0 1 19 9.5C19 14.8 12 21 12 21z"/><circle cx="12" cy="9.5" r="2.5"/></svg>
                        <span class="search-text">
                            <small>Location</small>
                            <select name="city" aria-label="Location">
                                <option value="">Anywhere</option>
                                <?php foreach ($cities as $city): ?>
                                    <option><?= e($city) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </span>
                    </label>
                    <button class="btn btn-lime search-btn" type="submit">
                        <svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="11" cy="11" r="7"/><path d="m20 20-3.5-3.5"/></svg>
                        Search
                    </button>
                </form>

                <div class="hero-stats">
                    <div><strong><?= (int)$stats['VenueCount'] ?></strong><span>Partner venues</span></div>
                    <div><strong><?= (int)$stats['CourtCount'] ?></strong><span>Courts to book</span></div>
                    <div><strong><?= (int)$stats['PlayCount'] ?></strong><span>Upcoming open plays</span></div>
                </div>
            </div>

            <!-- right side: glass cards with live data -->
            <div class="hero-side">
                <?php if ($nextPlay): ?>
                    <?php $nextLeft = max(0, $nextPlay['MaxPlayers'] - $nextPlay['SlotsTaken']); ?>
                    <a class="glass-card next-play" href="<?= BASE_URL ?>open_play.php?id=<?= $nextPlay['OpenPlayID'] ?>">
                        <img src="<?= photoUrl($nextPlay['PhotoPath'], 'openplay-default.svg') ?>" alt="">
                        <div class="next-play-body">
                            <span class="live-dot">Next open play</span>
                            <strong><?= e($nextPlay['Title']) ?></strong>
                            <span class="small"><?= date('D, M j', strtotime($nextPlay['PlayDate'])) ?> &middot; <?= formatTime($nextPlay['StartTime']) ?> &middot; <?= e($nextPlay['VenueName']) ?></span>
                            <div class="meter"><span style="width:<?= min(100, round($nextPlay['SlotsTaken'] / $nextPlay['MaxPlayers'] * 100)) ?>%"></span></div>
                            <div class="next-play-foot">
                                <span><b><?= $nextLeft ?></b> slots left &middot; <?= peso($nextPlay['Fee']) ?></span>
                                <span class="join-pill">Join &rarr;</span>
                            </div>
                        </div>
                    </a>
                <?php endif; ?>

                <div class="glass-card partner-card">
                    <span class="small" style="font-weight:700;opacity:.8">Partner venues</span>
                    <!-- reshuffles every 5 minutes together with "Venues players love" -->
                    <div class="partner-logos" id="partnerLogos" data-refresh-in="<?= $nextShuffleIn ?>">
                        <?php foreach ($partnerVenues as $venue): ?>
                            <a href="<?= BASE_URL ?>venue.php?id=<?= $venue['VenueID'] ?>" title="<?= e($venue['VenueName']) ?>">
                                <img src="<?= photoUrl($venue['LogoPath'], 'ball.svg') ?>" alt="<?= e($venue['VenueName']) ?>">
                            </a>
                        <?php endforeach; ?>
                    </div>
                    <a class="small partner-link" href="<?= BASE_URL ?>venues.php">Browse all courts &rarr;</a>
                </div>
            </div>
        </div>
    </div>

    <div class="ticker" aria-hidden="true">
        <!-- two identical groups: when the first one has scrolled out, the second is exactly in its place -->
        <div class="ticker-track">
            <?php for ($group = 0; $group < 2; $group++): ?>
                <div class="ticker-group">
                    <?php for ($i = 0; $i < 2; $i++): ?>
                        <span>Nice dink!</span><span>Open play</span><span>Court rental</span><span>All levels welcome</span><span>Book in seconds</span><span>Meet new players</span>
                    <?php endfor; ?>
                </div>
            <?php endfor; ?>
        </div>
    </div>
</section>

<!-- ================= TWO WAYS TO PLAY ================= -->
<section class="band band-cream" id="ways" data-reveal>
    <div class="ways-wide">
        <div class="section-head">
            <div>
                <span class="section-kicker">Two ways to play</span>
                <h2>Jump in or book your own.</h2>
            </div>
        </div>
        <?php
        // lowest court rate and lowest open play fee, for the price tags
        $rateFrom = $lowestRate;
        $feeFrom = count($openPlays) > 0 ? min(array_column($openPlays, 'Fee')) : 0;
        ?>
        <div class="ways-v2">
            <a class="way-photo way-open" href="<?= BASE_URL ?>open_plays.php">
                <img src="<?= BASE_URL ?>uploads/venue/picklezone_court.jpg" alt="">
                <span class="way-tag">From <?= peso($feeFrom) ?> / slot</span>
                <div class="way-content">
                    <span class="way-num">01 &middot; Open Play</span>
                    <h3>Just show up<br>and play.</h3>
                    <ul class="way-points">
                        <li>Rotate partners, meet the community</li>
                        <li>One slot per player, pay at the venue</li>
                        <li>See who's playing before you join</li>
                    </ul>
                    <div class="way-foot">
                        <span><b><?= (int)$stats['PlayCount'] ?></b> sessions coming up</span>
                        <span class="way-btn">Browse sessions <i>&rarr;</i></span>
                    </div>
                </div>
            </a>
            <a class="way-photo way-rent" href="<?= BASE_URL ?>venues.php">
                <img src="<?= BASE_URL ?>uploads/venue/dinknsmash_court.jpg" alt="">
                <span class="way-tag">From <?= peso($rateFrom) ?> / hour</span>
                <div class="way-content">
                    <span class="way-num">02 &middot; Court Rental</span>
                    <h3>Your court,<br>your rules.</h3>
                    <ul class="way-points">
                        <li>Pick a venue and see open hours live</li>
                        <li>Book an hour or the whole day</li>
                        <li>Cancel any time before your slot</li>
                    </ul>
                    <div class="way-foot">
                        <span><b><?= (int)$stats['CourtCount'] ?></b> courts at <?= (int)$stats['VenueCount'] ?> venues</span>
                        <span class="way-btn">Find a court <i>&rarr;</i></span>
                    </div>
                </div>
            </a>
        </div>
    </div>
</section>

<!-- ================= OPEN PLAYS ================= -->
<section class="band band-pink" data-reveal>
    <div class="wide-wrap">
        <div class="section-head">
            <div>
                <span class="section-kicker">This week</span>
                <h2>Upcoming open plays</h2>
                <p>Grab a slot before they fill up. You can always leave if plans change.</p>
            </div>
            <a class="btn btn-outline" href="<?= BASE_URL ?>open_plays.php">See all <span class="arrow">&rarr;</span></a>
        </div>

        <?php if (count($openPlays) === 0): ?>
            <p class="empty">No open plays scheduled yet. Check back soon!</p>
        <?php else: ?>
            <!-- same card design as the Open Plays page, in a bigger size -->
            <div class="op-grid op-grid-big">
                <?php foreach ($openPlays as $play): ?>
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
                                <?= date('D, M j', strtotime($play['PlayDate'])) ?> &middot; <?= formatTime($play['StartTime']) ?> &ndash; <?= formatTime($play['EndTime']) ?>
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
        <?php endif; ?>
    </div>
</section>

<!-- ================= LIVE COURT AVAILABILITY ================= -->
<?php if (count($liveVenues) > 0): ?>
<section class="band band-cream" id="live" data-reveal>
    <div class="wide-wrap">
        <div class="section-head">
            <div>
                <span class="section-kicker">Court rental</span>
                <h2>Open slots, right now.</h2>
                <p>Pick a venue to see its next open hours. Tap a time to book it.</p>
            </div>
            <a class="btn btn-outline" href="<?= BASE_URL ?>venues.php">Browse all venues <span class="arrow">&rarr;</span></a>
        </div>

        <!-- venue picker cards + panels; reshuffles every 5 minutes (main.js swaps in the new set) -->
        <div id="liveShuffle" data-refresh-in="<?= $nextShuffleIn ?>">
        <div class="tabs live-tabs" role="tablist">
            <?php foreach ($liveVenues as $i => $lv): ?>
                <?php $openPercent = $lv['TotalSlots'] > 0 ? round($lv['OpenCount'] / $lv['TotalSlots'] * 100) : 0; ?>
                <button class="tab live-tab <?= $i === 0 ? 'active' : '' ?>" type="button" role="tab"
                        aria-selected="<?= $i === 0 ? 'true' : 'false' ?>" data-tab="live<?= $lv['VenueID'] ?>">
                    <img src="<?= photoUrl($lv['LogoPath'], 'ball.svg') ?>" alt="">
                    <span class="live-tab-text">
                        <strong><?= e($lv['VenueName']) ?></strong>
                        <small><?= e(explode(',', $lv['City'])[0]) ?> &middot; <?= $lv['OpenCount'] ?>/<?= $lv['TotalSlots'] ?> open</small>
                        <span class="live-tab-meter"><span style="width:<?= $openPercent ?>%"></span></span>
                    </span>
                </button>
            <?php endforeach; ?>
        </div>

        <div class="live-v2">

            <?php foreach ($liveVenues as $i => $lv): ?>
                <div class="tab-panel live-panel" id="live<?= $lv['VenueID'] ?>" role="tabpanel" <?= $i === 0 ? '' : 'hidden' ?>>
                    <div class="live-panel-photo">
                        <img src="<?= photoUrl($lv['PhotoPath'], 'venue-default.svg') ?>" alt="<?= e($lv['VenueName']) ?>">
                        <div class="live-panel-label">
                            <h3><?= e($lv['VenueName']) ?></h3>
                            <span><?= e($lv['Address'] . ', ' . $lv['City']) ?></span>
                        </div>
                    </div>
                    <div class="live-panel-slots">
                        <div class="live-panel-top">
                            <span class="live-dot">Live availability</span>
                            <span class="badge" style="background:#fff"><?= e($lv['CourtName']) ?> &middot; <?= peso(courtRate($lv, $lv['Date'])) ?>/hr</span>
                        </div>
                        <h3><?= date('l, F j', strtotime($lv['Date'])) ?></h3>
                        <p class="small" style="margin:0"><?= hoursLabel($lv['OpenTime'], $lv['CloseTime']) ?></p>
                        <?php if (count($lv['Slots']) === 0): ?>
                            <p class="empty" style="margin:20px 0">No more slots today.</p>
                        <?php else: ?>
                            <div class="slot-grid live-grid">
                                <?php foreach ($lv['Slots'] as $s): ?>
                                    <?php if ($s['status'] === 'open'): ?>
                                        <a class="slot slot-open" href="<?= BASE_URL ?>book.php?court=<?= $lv['CourtID'] ?>&date=<?= $lv['Date'] ?>&start=<?= $s['time'] ?>"><?= formatTime($s['time']) ?></a>
                                    <?php else: ?>
                                        <span class="slot slot-<?= $s['status'] ?>"><?= formatTime($s['time']) ?></span>
                                    <?php endif; ?>
                                <?php endforeach; ?>
                            </div>
                        <?php endif; ?>
                        <a class="btn btn-block" href="<?= BASE_URL ?>venue.php?id=<?= $lv['VenueID'] ?>&date=<?= $lv['Date'] ?>#slots">All courts &amp; other dates <span class="arrow">&rarr;</span></a>
                    </div>
                </div>
            <?php endforeach; ?>
        </div>
        </div><!-- /#liveShuffle -->
    </div>
</section>
<?php endif; ?>

<!-- ================= FEATURED VENUES ================= -->
<section class="band band-cream" style="padding-top:0" data-reveal>
    <div class="wide-wrap">
        <div class="section-head">
            <div>
                <span class="section-kicker">Featured courts</span>
                <h2>Venues players love</h2>
            </div>
        </div>
        <!-- bento grid: the first venue gets the big tile -->
        <!-- reshuffles every 5 minutes; main.js swaps in the new set when the timer runs out -->
        <div class="bento" id="featuredVenues" data-refresh-in="<?= $nextShuffleIn ?>" aria-live="polite">
            <?php foreach ($featuredVenues as $index => $venue): ?>
                <a class="bento-tile <?= $index === 0 ? 'bento-big' : '' ?>" href="<?= BASE_URL ?>venue.php?id=<?= $venue['VenueID'] ?>">
                    <img class="bento-photo" src="<?= photoUrl($venue['PhotoPath'], 'venue-default.svg') ?>" alt="">
                    <span class="bento-price">from <?= peso($venue['RateFrom']) ?>/hr</span>
                    <div class="bento-info">
                        <img class="bento-logo" src="<?= photoUrl($venue['LogoPath'], 'ball.svg') ?>" alt="">
                        <div class="bento-text">
                            <h3><?= e($venue['VenueName']) ?></h3>
                            <span><?= e($venue['City']) ?> &middot; <?= (int)$venue['CourtCount'] ?> court<?= $venue['CourtCount'] == 1 ? '' : 's' ?> &middot; <?= is24Hours($venue['OpenTime'], $venue['CloseTime']) ? 'Open 24 hours' : formatTime($venue['OpenTime']) . '&ndash;' . formatTime($venue['CloseTime']) ?></span>
                            <?php if ($index === 0 && $venue['Description']): ?>
                                <p><?= e($venue['Description']) ?></p>
                            <?php endif; ?>
                        </div>
                        <span class="bento-go">&rarr;</span>
                    </div>
                </a>
            <?php endforeach; ?>
        </div>
    </div>
</section>

<!-- ================= HOW IT WORKS ================= -->
<section class="band band-cream" style="padding-top:0" id="how" data-reveal>
    <div class="how-card">
        <div class="how-head">
            <div>
                <span class="section-kicker" style="color:var(--lime)">How it works</span>
                <h2>On court in<br>three steps.</h2>
            </div>
            <p>No calls, no group chats, no guessing who's free. Everything happens here, from finding a game to your receipt.</p>
        </div>

        <ol class="timeline">
            <li class="t-step">
                <span class="t-icon"><svg viewBox="0 0 24 24"><circle cx="11" cy="11" r="7"/><path d="m20 20-3.5-3.5"/></svg></span>
                <span class="t-num">01</span>
                <h3>Find your game</h3>
                <p>Search venues by location, or browse open plays by date and venue.</p>
                <a href="<?= BASE_URL ?>venues.php">Browse courts &rarr;</a>
            </li>
            <li class="t-step">
                <span class="t-icon"><svg viewBox="0 0 24 24"><rect x="3.5" y="5" width="17" height="15" rx="3"/><path d="M3.5 10h17M8 3v4M16 3v4M9 15l2 2 4-4"/></svg></span>
                <span class="t-num">02</span>
                <h3>Reserve a slot</h3>
                <p>Book a court by the hour, or grab your slot in an open play.</p>
                <a href="<?= BASE_URL ?>open_plays.php">See open plays &rarr;</a>
            </li>
            <li class="t-step">
                <span class="t-icon"><svg viewBox="0 0 24 24"><path d="M6 3h12v18l-3-2-3 2-3-2-3 2z"/><path d="M9 8h6M9 12h6"/></svg></span>
                <span class="t-num">03</span>
                <h3>Show up &amp; play</h3>
                <p>Your receipt and reference code wait in your dashboard. Just pay at the venue.</p>
                <a href="<?= BASE_URL ?><?= currentUser() ? 'dashboard.php' : 'register.php' ?>"><?= currentUser() ? 'Go to My Plays' : 'Create an account' ?> &rarr;</a>
            </li>
        </ol>
    </div>
</section>

<!-- ================= REGISTER ================= -->
<?php if (currentUser() === null): ?>
<section class="band band-cream" style="padding-top:0" id="register" data-reveal>
    <div class="join-card">
        <!-- left: photo with the pitch -->
        <div class="join-photo">
            <img src="<?= BASE_URL ?>uploads/openplay/alab_paddle.jpg" alt="">
            <div class="join-pitch">
                <span class="way-num" style="background:var(--lime);color:var(--ink)">Free for players</span>
                <h2>Register<br>now!</h2>
                <ul class="way-points">
                    <li>Book courts at <?= (int)$stats['VenueCount'] ?> venues around the Philippines</li>
                    <li>Join open plays and see who's playing</li>
                    <li>Every receipt saved in one place</li>
                </ul>
            </div>
        </div>

        <!-- right: quick sign-up form (posts to register.php) -->
        <div class="join-form">
            <h3>Create your account</h3>
            <p class="muted" style="margin-top:0">Takes less than a minute.</p>
            <form method="post" action="<?= BASE_URL ?>register.php">
                <?= csrfField() ?>
                <div class="form-row">
                    <div class="field">
                        <label for="first_name">First name</label>
                        <input id="first_name" name="first_name" required maxlength="50" placeholder="Juan">
                    </div>
                    <div class="field">
                        <label for="last_name">Last name</label>
                        <input id="last_name" name="last_name" required maxlength="50" placeholder="Dela Cruz">
                    </div>
                </div>
                <div class="field">
                    <label for="email">Email</label>
                    <input id="email" type="email" name="email" required maxlength="120" placeholder="you@email.com">
                </div>
                <div class="field">
                    <label for="password">Password</label>
                    <input id="password" type="password" name="password" required minlength="8" placeholder="At least 8 characters">
                </div>
                <input type="hidden" name="quick" value="1">
                <button class="btn btn-lime btn-block join-btn" type="submit">Create my account <span class="arrow">&rarr;</span></button>
            </form>
            <div class="join-alt">
                <span>Already a member? <a href="<?= BASE_URL ?>login.php">Log in</a></span>
                <a href="<?= BASE_URL ?>register_venue.php">Own a venue? List it &rarr;</a>
            </div>
        </div>
    </div>
</section>
<?php endif; ?>

<?php include 'includes/footer.php'; ?>
