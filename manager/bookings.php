<?php
require_once '../includes/bootstrap.php';
/** @var resource $conn  database connection created in includes/db.php */
requireRole('manager');

$venueId = currentUser()['VenueID'];

// ---------- cancel a booking ----------
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    checkCsrf();
    // cancel the booking (only if it belongs to this venue)
    $sql = "UPDATE b SET b.Status = 'Cancelled', b.CancelledAt = SYSDATETIME()
            FROM PickleballData.CourtBookings b
            JOIN PickleballData.Courts c ON c.CourtID = b.CourtID
            WHERE b.BookingID = ? AND c.VenueID = ? AND b.Status = 'Confirmed'";
    $stmt = sqlsrv_query($conn, $sql, [(int)$_POST['booking_id'], $venueId]);
    if ($stmt === false) {
        die(print_r(sqlsrv_errors(), true));
    }
    sqlsrv_free_stmt($stmt);
    setFlash('success', 'Booking cancelled.');
    redirect('manager/bookings.php?' . http_build_query(['from' => $_POST['from'] ?? '', 'to' => $_POST['to'] ?? '']));
}

$from = $_GET['from'] ?? '';
$to = $_GET['to'] ?? '';
if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $from)) {
    $from = date('Y-m-d');
}
if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $to)) {
    $to = date('Y-m-d', strtotime('+30 days'));
}

$sql = "SELECT b.BookingID, b.ReferenceCode, b.BookingDate, b.StartTime, b.EndTime, b.TotalAmount, b.Status,
               c.CourtName, u.FirstName, u.LastName, u.MobileNumber
        FROM PickleballData.CourtBookings b
        JOIN PickleballData.Courts c ON c.CourtID = b.CourtID
        JOIN PickleballData.Users u ON u.UserID = b.UserID
        WHERE c.VenueID = ? AND b.BookingDate BETWEEN ? AND ?
        ORDER BY b.BookingDate, b.StartTime, c.CourtName";
$stmt = sqlsrv_query($conn, $sql, [$venueId, $from, $to]);
if ($stmt === false) {
    die(print_r(sqlsrv_errors(), true));
}
$bookings = [];
$total = 0;
while ($row = sqlsrv_fetch_array($stmt, SQLSRV_FETCH_ASSOC)) {
    $bookings[] = $row;
    if ($row['Status'] === 'Confirmed') {
        $total += $row['TotalAmount'];
    }
}
sqlsrv_free_stmt($stmt);

$pageTitle = 'Bookings';
$activeNav = 'manager';
include '../includes/header.php';
?>

<section class="page-head container">
    <a href="<?= BASE_URL ?>manager/index.php">&larr; Admin page</a>
    <h1 style="margin-top:12px">Court bookings</h1>
</section>

<section class="container" style="padding-bottom:72px">
    <form class="filter-bar" method="get" style="grid-template-columns:1fr 1fr auto">
        <div class="field">
            <label for="from">From</label>
            <input id="from" type="date" name="from" value="<?= e($from) ?>">
        </div>
        <div class="field">
            <label for="to">To</label>
            <input id="to" type="date" name="to" value="<?= e($to) ?>">
        </div>
        <button class="btn" type="submit">Show</button>
    </form>

    <p><strong><?= count($bookings) ?></strong> booking(s) &middot; confirmed total <strong><?= peso($total) ?></strong></p>

    <?php if (count($bookings) === 0): ?>
        <p class="empty">No bookings in this range.</p>
    <?php else: ?>
        <div class="table-wrap">
            <table>
                <thead><tr><th>Date</th><th>Time</th><th>Court</th><th>Player</th><th>Total</th><th>Status</th><th></th></tr></thead>
                <tbody>
                <?php foreach ($bookings as $booking): ?>
                    <tr>
                        <td><?= formatDate($booking['BookingDate']) ?></td>
                        <td><?= formatTime($booking['StartTime']) ?> &ndash; <?= formatTime($booking['EndTime']) ?></td>
                        <td><?= e($booking['CourtName']) ?></td>
                        <td><?= e($booking['FirstName'] . ' ' . $booking['LastName']) ?><br><span class="small muted"><?= e($booking['MobileNumber']) ?></span></td>
                        <td><?= peso($booking['TotalAmount']) ?></td>
                        <td><span class="badge <?= $booking['Status'] === 'Confirmed' ? 'badge-success' : 'badge-danger' ?>"><?= e($booking['Status']) ?></span></td>
                        <td class="actions">
                            <a href="<?= BASE_URL ?>receipt.php?type=court&id=<?= $booking['BookingID'] ?>"><?= e($booking['ReferenceCode']) ?></a>
                            <?php if ($booking['Status'] === 'Confirmed'): ?>
                                <form method="post" class="inline-form" data-confirm="Cancel this booking? The player will see it as cancelled.">
                                    <?= csrfField() ?>
                                    <input type="hidden" name="booking_id" value="<?= $booking['BookingID'] ?>">
                                    <input type="hidden" name="from" value="<?= e($from) ?>">
                                    <input type="hidden" name="to" value="<?= e($to) ?>">
                                    <button class="link-button" type="submit">Cancel</button>
                                </form>
                            <?php endif; ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
</section>

<?php include '../includes/footer.php'; ?>
