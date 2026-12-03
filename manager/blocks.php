<?php
require_once '../includes/bootstrap.php';
/** @var resource $conn  database connection created in includes/db.php */
requireRole('manager');

$venueId = currentUser()['VenueID'];
$errors = [];

$stmt = sqlsrv_query($conn, "SELECT OpenTime, CloseTime FROM PickleballData.Venues WHERE VenueID = ?", [$venueId]);
if ($stmt === false) {
    die(print_r(sqlsrv_errors(), true));
}
$venue = sqlsrv_fetch_array($stmt, SQLSRV_FETCH_ASSOC);
sqlsrv_free_stmt($stmt);

$stmt = sqlsrv_query($conn, "SELECT CourtID, CourtName FROM PickleballData.Courts WHERE VenueID = ? AND IsActive = 1 ORDER BY CourtName", [$venueId]);
if ($stmt === false) {
    die(print_r(sqlsrv_errors(), true));
}
$courts = [];
while ($row = sqlsrv_fetch_array($stmt, SQLSRV_FETCH_ASSOC)) {
    $courts[] = $row;
}
sqlsrv_free_stmt($stmt);

$courtId   = (int)($_POST['court_id'] ?? 0);   // 0 = whole venue
$blockDate = $_POST['block_date'] ?? date('Y-m-d', strtotime('+1 day'));
$startTime = $_POST['start_time'] ?? substr($venue['OpenTime'], 0, 5);
$endTime   = $_POST['end_time'] ?? substr($venue['CloseTime'], 0, 5);
$reason    = trim($_POST['reason'] ?? '');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    checkCsrf();
    $action = $_POST['action'] ?? '';

    if ($action === 'delete') {
        $sql = "DELETE FROM PickleballData.BlockedTimes WHERE BlockID = ? AND VenueID = ?";
        $stmt = sqlsrv_query($conn, $sql, [(int)$_POST['block_id'], $venueId]);
        if ($stmt === false) {
            die(print_r(sqlsrv_errors(), true));
        }
        sqlsrv_free_stmt($stmt);
        setFlash('success', 'Block removed. Those hours are bookable again.');
        redirect('manager/blocks.php');
    }

    if ($reason === '') {
        $errors[] = "Please give a reason (e.g. maintenance, holiday).";
    }
    if ($blockDate < date('Y-m-d')) {
        $errors[] = "The date cannot be in the past.";
    }
    if ($endTime <= $startTime) {
        $errors[] = "End time must be later than start time.";
    }
    if ($courtId !== 0 && !in_array($courtId, array_column($courts, 'CourtID'))) {
        $errors[] = "Invalid court.";
    }

    if (count($errors) === 0) {
        // do not block hours that players already paid for
        $sql = "SELECT COUNT(*) FROM PickleballData.CourtBookings b
                JOIN PickleballData.Courts c ON c.CourtID = b.CourtID
                WHERE c.VenueID = ? AND (? = 0 OR b.CourtID = ?) AND b.BookingDate = ? AND b.Status = 'Confirmed'
                  AND b.StartTime < ? AND b.EndTime > ?";
        $stmt = sqlsrv_query($conn, $sql, [$venueId, $courtId, $courtId, $blockDate, $endTime, $startTime]);
        if ($stmt === false) {
            die(print_r(sqlsrv_errors(), true));
        }
        sqlsrv_fetch($stmt);
        $conflicts = sqlsrv_get_field($stmt, 0);
        sqlsrv_free_stmt($stmt);

        if ($conflicts > 0) {
            $errors[] = "There " . ($conflicts == 1 ? "is 1 booking" : "are $conflicts bookings") . " in that time. Cancel them first from the Bookings page.";
        } else {
            $sql = "INSERT INTO PickleballData.BlockedTimes (VenueID, CourtID, BlockDate, StartTime, EndTime, Reason)
                    VALUES (?, ?, ?, ?, ?, ?)";
            $params = [$venueId, $courtId === 0 ? null : $courtId, $blockDate, $startTime, $endTime, $reason];
            $stmt = sqlsrv_query($conn, $sql, $params);
            if ($stmt === false) {
                die(print_r(sqlsrv_errors(), true));
            }
            sqlsrv_free_stmt($stmt);
            setFlash('success', 'Hours blocked.');
            redirect('manager/blocks.php');
        }
    }
}

$sql = "SELECT bt.BlockID, bt.BlockDate, bt.StartTime, bt.EndTime, bt.Reason, c.CourtName
        FROM PickleballData.BlockedTimes bt
        LEFT JOIN PickleballData.Courts c ON c.CourtID = bt.CourtID
        WHERE bt.VenueID = ? AND bt.BlockDate >= CAST(GETDATE() AS DATE)
        ORDER BY bt.BlockDate, bt.StartTime";
$stmt = sqlsrv_query($conn, $sql, [$venueId]);
if ($stmt === false) {
    die(print_r(sqlsrv_errors(), true));
}
$blocks = [];
while ($row = sqlsrv_fetch_array($stmt, SQLSRV_FETCH_ASSOC)) {
    $blocks[] = $row;
}
sqlsrv_free_stmt($stmt);

$pageTitle = 'Block Hours';
$activeNav = 'manager';
include '../includes/header.php';
?>

<section class="page-head container">
    <a href="<?= BASE_URL ?>manager/index.php">&larr; Admin page</a>
    <h1 style="margin-top:12px">Block out hours</h1>
    <p class="muted">Close a court or the whole venue for maintenance, holidays or private events. Blocked hours show as "Closed" to players.</p>
</section>

<section class="container" style="padding-bottom:72px">
    <div class="detail" style="grid-template-columns:1fr 1.3fr">
        <form method="post" class="form-card">
            <h3>New block</h3>
            <?php if ($errors): ?>
                <ul class="error-list"><?php foreach ($errors as $error): ?><li><?= e($error) ?></li><?php endforeach; ?></ul>
            <?php endif; ?>
            <?= csrfField() ?>
            <input type="hidden" name="action" value="add">
            <div class="field">
                <label for="court_id">Court</label>
                <select id="court_id" name="court_id">
                    <option value="0">Whole venue (all courts)</option>
                    <?php foreach ($courts as $court): ?>
                        <option value="<?= $court['CourtID'] ?>" <?= $courtId === $court['CourtID'] ? 'selected' : '' ?>><?= e($court['CourtName']) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="field">
                <label for="block_date">Date</label>
                <input id="block_date" type="date" name="block_date" value="<?= e($blockDate) ?>" min="<?= date('Y-m-d') ?>" required>
            </div>
            <div class="form-row">
                <div class="field">
                    <label for="start_time">From</label>
                    <input id="start_time" type="time" step="3600" name="start_time" value="<?= e($startTime) ?>" required>
                </div>
                <div class="field">
                    <label for="end_time">Until</label>
                    <input id="end_time" type="time" step="3600" name="end_time" value="<?= e($endTime) ?>" required>
                </div>
            </div>
            <div class="field">
                <label for="reason">Reason</label>
                <input id="reason" name="reason" value="<?= e($reason) ?>" maxlength="150" required placeholder="Court resurfacing">
            </div>
            <button class="btn" type="submit">Block hours</button>
        </form>

        <div>
            <h3>Upcoming blocks</h3>
            <?php if (count($blocks) === 0): ?>
                <p class="empty">No blocked hours.</p>
            <?php else: ?>
                <div class="table-wrap">
                    <table>
                        <thead><tr><th>Date</th><th>Time</th><th>Court</th><th>Reason</th><th></th></tr></thead>
                        <tbody>
                        <?php foreach ($blocks as $block): ?>
                            <tr>
                                <td><?= formatDate($block['BlockDate']) ?></td>
                                <td><?= formatTime($block['StartTime']) ?> &ndash; <?= formatTime($block['EndTime']) ?></td>
                                <td><?= $block['CourtName'] ? e($block['CourtName']) : '<span class="badge badge-danger">Whole venue</span>' ?></td>
                                <td><?= e($block['Reason']) ?></td>
                                <td>
                                    <form method="post" class="inline-form" data-confirm="Remove this block?">
                                        <?= csrfField() ?>
                                        <input type="hidden" name="action" value="delete">
                                        <input type="hidden" name="block_id" value="<?= $block['BlockID'] ?>">
                                        <button class="link-button" type="submit">Remove</button>
                                    </form>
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
