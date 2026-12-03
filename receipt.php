<?php
require_once 'includes/bootstrap.php';
/** @var resource $conn  database connection created in includes/db.php */
requireLogin();

$user = currentUser();
$type = $_GET['type'] ?? '';
$id = (int)($_GET['id'] ?? 0);

// ---------- player cancels their own court booking (only before the slot starts) ----------
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $type === 'court' && ($_POST['action'] ?? '') === 'cancel_booking') {
    checkCsrf();
    $sql = "UPDATE PickleballData.CourtBookings
            SET Status = 'Cancelled', CancelledAt = SYSDATETIME()
            WHERE BookingID = ? AND UserID = ? AND Status = 'Confirmed'
              AND CAST(BookingDate AS DATETIME) + CAST(StartTime AS DATETIME) > GETDATE()";
    $stmt = sqlsrv_query($conn, $sql, [$id, $user['UserID']]);
    if ($stmt === false) {
        die(print_r(sqlsrv_errors(), true));
    }
    $changed = sqlsrv_rows_affected($stmt);
    sqlsrv_free_stmt($stmt);

    setFlash($changed > 0 ? 'success' : 'error', $changed > 0 ? 'Booking cancelled. The court is open for others again.' : 'That booking can no longer be cancelled.');
    redirect('receipt.php?type=court&id=' . $id);
}

if ($type === 'court') {
    $sql = "SELECT b.ReferenceCode, b.BookingDate AS EventDate, b.StartTime, b.EndTime, b.HourlyRate,
                   b.TotalAmount, b.Status, b.CreatedAt, b.CancelledAt AS ChangedAt, b.UserID,
                   c.CourtName, v.VenueName, v.Address, v.City, v.ManagerID,
                   u.FirstName, u.LastName, u.Email
            FROM PickleballData.CourtBookings b
            JOIN PickleballData.Courts c ON c.CourtID = b.CourtID
            JOIN PickleballData.Venues v ON v.VenueID = c.VenueID
            JOIN PickleballData.Users u ON u.UserID = b.UserID
            WHERE b.BookingID = ?";
} elseif ($type === 'play') {
    $sql = "SELECT r.ReferenceCode, op.PlayDate AS EventDate, op.StartTime, op.EndTime, r.FeePerSlot, r.SlotsReserved,
                   r.TotalAmount, r.Status, r.CreatedAt, ISNULL(r.LeftAt, r.ReviewedAt) AS ChangedAt, r.UserID,
                   r.PaymentStatus, r.PaymentReference, op.PaymentMode,
                   op.Title, op.Status AS PlayStatus, v.VenueName, v.Address, v.City, v.ManagerID,
                   u.FirstName, u.LastName, u.Email
            FROM PickleballData.OpenPlayRegistrations r
            JOIN PickleballData.OpenPlays op ON op.OpenPlayID = r.OpenPlayID
            JOIN PickleballData.Venues v ON v.VenueID = op.VenueID
            JOIN PickleballData.Users u ON u.UserID = r.UserID
            WHERE r.RegistrationID = ?";
} else {
    redirect('dashboard.php');
}

$stmt = sqlsrv_query($conn, $sql, [$id]);
if ($stmt === false) {
    die(print_r(sqlsrv_errors(), true));
}
$receipt = sqlsrv_fetch_array($stmt, SQLSRV_FETCH_ASSOC);
sqlsrv_free_stmt($stmt);

// only the player who booked, or the manager of that venue, may see the receipt
if (!$receipt || ((int)$receipt['UserID'] !== (int)$user['UserID'] && (int)$receipt['ManagerID'] !== (int)$user['UserID'])) {
    setFlash('error', 'Receipt not found.');
    redirect(isRole('manager') ? 'manager/index.php' : 'dashboard.php');
}

if ($type === 'court') {
    $statusText = $receipt['Status'];
} else {
    $statusText = $receipt['PlayStatus'] === 'Cancelled' ? 'Cancelled by venue'
        : (['Pending' => 'Waiting for venue', 'Declined' => 'Declined by venue'][$receipt['Status']] ?? $receipt['Status']);
}
$isActive = in_array($statusText, ['Confirmed', 'Joined']);
$isWaiting = $statusText === 'Waiting for venue';

// the player who booked can cancel a confirmed court booking until it starts
$canCancel = $type === 'court'
    && (int)$receipt['UserID'] === (int)$user['UserID']
    && $receipt['Status'] === 'Confirmed'
    && strtotime($receipt['EventDate'] . ' ' . substr($receipt['StartTime'], 0, 5)) > time();

$pageTitle = 'Receipt ' . $receipt['ReferenceCode'];
include 'includes/header.php';
?>

<section class="band band-cream">
    <div class="receipt">
        <div class="receipt-head">
            <p class="small" style="margin:0;letter-spacing:2px;text-transform:uppercase">Courtvanta</p>
            <h1><?= $type === 'court' ? 'Court Rental' : 'Open Play' ?> Receipt</h1>
            <p style="margin:6px 0 0;font-size:1.3rem;font-weight:700"><?= e($receipt['ReferenceCode']) ?></p>
        </div>
        <div class="receipt-body">
            <p class="center"><span class="badge <?= $isActive ? 'badge-success' : ($isWaiting ? 'badge-muted' : 'badge-danger') ?>"><?= e($statusText) ?></span></p>

            <div class="receipt-row"><span>Player</span><span><?= e($receipt['FirstName'] . ' ' . $receipt['LastName']) ?></span></div>
            <div class="receipt-row"><span>Email</span><span><?= e($receipt['Email']) ?></span></div>
            <div class="receipt-row"><span>Venue</span><span><?= e($receipt['VenueName']) ?></span></div>
            <div class="receipt-row"><span>Address</span><span><?= e($receipt['Address'] . ', ' . $receipt['City']) ?></span></div>
            <?php if ($type === 'court'): ?>
                <div class="receipt-row"><span>Court</span><span><?= e($receipt['CourtName']) ?></span></div>
            <?php else: ?>
                <div class="receipt-row"><span>Session</span><span><?= e($receipt['Title']) ?></span></div>
            <?php endif; ?>
            <div class="receipt-row"><span>Date</span><span><?= formatDate($receipt['EventDate']) ?></span></div>
            <div class="receipt-row"><span>Time</span><span><?= formatTime($receipt['StartTime']) ?> &ndash; <?= formatTime($receipt['EndTime']) ?></span></div>
            <?php if ($type === 'court'): ?>
                <?php $hours = bookingHours($receipt['StartTime'], $receipt['EndTime']); ?>
                <div class="receipt-row"><span>Rate</span><span><?= peso($receipt['HourlyRate']) ?> &times; <?= $hours ?> hr</span></div>
            <?php else: ?>
                <div class="receipt-row"><span>Fee</span><span><?= peso($receipt['FeePerSlot']) ?> per player</span></div>
                <div class="receipt-row"><span>Payment</span><span>
                    <?= $receipt['PaymentMode'] === 'First' ? 'Paid first' : 'Pay at the venue' ?>
                    &middot; <?= $receipt['PaymentStatus'] === 'Paid' ? 'Received' : ($receipt['PaymentMode'] === 'First' ? 'Being checked' : 'Not yet paid') ?>
                </span></div>
                <?php if ($receipt['PaymentReference']): ?>
                    <div class="receipt-row"><span>Payment ref.</span><span>&bull;&bull;&bull;&bull; <?= e($receipt['PaymentReference']) ?></span></div>
                <?php endif; ?>
            <?php endif; ?>
            <div class="total-line"><span>Total</span><span><?= peso($receipt['TotalAmount']) ?></span></div>
            <p class="small muted" style="margin:0">Booked on <?= date('M j, Y g:i A', strtotime($receipt['CreatedAt'])) ?><?= $receipt['ChangedAt'] ? ' &middot; changed on ' . date('M j, Y g:i A', strtotime($receipt['ChangedAt'])) : '' ?></p>
            <?php if ($type === 'play' && $isWaiting): ?>
                <p class="small muted">Your slot is held. The venue will confirm you<?= $receipt['PaymentMode'] === 'First' ? ' once they have checked your payment' : '' ?>.</p>
            <?php elseif ($type === 'play' && $receipt['PaymentMode'] === 'First'): ?>
                <p class="small muted">Show this reference code at the venue front desk.</p>
            <?php else: ?>
                <p class="small muted">Pay at the venue front desk and show this reference code.</p>
            <?php endif; ?>
            <?php if ($canCancel): ?>
                <p class="small muted no-print">Plans changed? You can cancel this booking any time before <?= formatTime($receipt['StartTime']) ?> on <?= date('M j', strtotime($receipt['EventDate'])) ?>.</p>
            <?php endif; ?>

            <div class="actions no-print" style="justify-content:center;margin-top:20px">
                <?php if ($canCancel): ?>
                    <form method="post" class="inline-form" data-confirm="Cancel this court booking? The slot will be released to other players.">
                        <?= csrfField() ?>
                        <input type="hidden" name="action" value="cancel_booking">
                        <button class="btn btn-small btn-danger" type="submit">Cancel booking</button>
                    </form>
                <?php endif; ?>
                <button class="btn btn-small btn-outline" type="button" onclick="window.print()">Print</button>
                <a class="btn btn-small" href="<?= BASE_URL ?><?= isRole('manager') ? 'manager/bookings.php' : 'dashboard.php' ?>">Back</a>
            </div>
        </div>
    </div>
</section>

<?php include 'includes/footer.php'; ?>
