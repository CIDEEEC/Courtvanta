<?php
require_once '../includes/bootstrap.php';
/** @var resource $conn  database connection created in includes/db.php */
requireRole('manager');

$venueId = currentUser()['VenueID'];
$openPlayId = (int)($_GET['id'] ?? $_POST['id'] ?? 0);
$pageUrl = 'manager/open_play_players.php?id=' . $openPlayId;

// the open play must belong to this manager's venue
$sql = "SELECT OpenPlayID, Title, PlayDate, StartTime, EndTime, MaxPlayers, Fee, Status, RequiresApproval, PaymentMode, PaymentDetails
        FROM PickleballData.OpenPlays WHERE OpenPlayID = ? AND VenueID = ?";
$stmt = sqlsrv_query($conn, $sql, [$openPlayId, $venueId]);
if ($stmt === false) {
    die(print_r(sqlsrv_errors(), true));
}
$play = sqlsrv_fetch_array($stmt, SQLSRV_FETCH_ASSOC);
sqlsrv_free_stmt($stmt);

if (!$play) {
    setFlash('error', 'Open play not found.');
    redirect('manager/open_plays.php');
}

// ---------- approve / decline / payment ----------
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    checkCsrf();
    $action = $_POST['action'] ?? '';
    $registrationId = (int)($_POST['registration_id'] ?? 0);

    if ($action === 'approve') {
        // approving a "pay first" request also means the payment was checked
        $sql = "UPDATE PickleballData.OpenPlayRegistrations
                SET Status = 'Joined', ReviewedAt = SYSDATETIME(),
                    PaymentStatus = CASE WHEN ? = 'First' THEN 'Paid' ELSE PaymentStatus END
                WHERE RegistrationID = ? AND OpenPlayID = ? AND Status = 'Pending'";
        $params = [$play['PaymentMode'], $registrationId, $openPlayId];
        $message = 'Player approved. They are now on the roster.';
    } elseif ($action === 'decline') {
        // declining frees the held slot for someone else
        $sql = "UPDATE PickleballData.OpenPlayRegistrations
                SET Status = 'Declined', ReviewedAt = SYSDATETIME()
                WHERE RegistrationID = ? AND OpenPlayID = ? AND Status = 'Pending'";
        $params = [$registrationId, $openPlayId];
        $message = 'Request declined. The slot is free again.';
    } elseif ($action === 'paid' || $action === 'unpaid') {
        $sql = "UPDATE PickleballData.OpenPlayRegistrations
                SET PaymentStatus = ?
                WHERE RegistrationID = ? AND OpenPlayID = ? AND Status = 'Joined'";
        $params = [$action === 'paid' ? 'Paid' : 'Unpaid', $registrationId, $openPlayId];
        $message = $action === 'paid' ? 'Marked as paid.' : 'Marked as not paid.';
    } else {
        redirect($pageUrl);
    }

    $stmt = sqlsrv_query($conn, $sql, $params);
    if ($stmt === false) {
        die(print_r(sqlsrv_errors(), true));
    }
    $changed = sqlsrv_rows_affected($stmt);
    sqlsrv_free_stmt($stmt);
    setFlash($changed > 0 ? 'success' : 'error', $changed > 0 ? $message : 'That player was already updated.');
    redirect($pageUrl);
}

// every registration of this session
$sql = "SELECT r.RegistrationID, r.ReferenceCode, r.Status, r.PaymentStatus, r.PaymentReference, r.TotalAmount, r.CreatedAt,
               u.FirstName, u.LastName, u.Email, u.MobileNumber, u.AvatarPath, u.SkillLevel
        FROM PickleballData.OpenPlayRegistrations r
        JOIN PickleballData.Users u ON u.UserID = r.UserID
        WHERE r.OpenPlayID = ?
        ORDER BY r.CreatedAt";
$stmt = sqlsrv_query($conn, $sql, [$openPlayId]);
if ($stmt === false) {
    die(print_r(sqlsrv_errors(), true));
}
$groups = ['Pending' => [], 'Joined' => [], 'Other' => []];
while ($row = sqlsrv_fetch_array($stmt, SQLSRV_FETCH_ASSOC)) {
    $key = in_array($row['Status'], ['Pending', 'Joined'], true) ? $row['Status'] : 'Other';
    $groups[$key][] = $row;
}
sqlsrv_free_stmt($stmt);

$slotsTaken = count($groups['Pending']) + count($groups['Joined']);
$paidCount = count(array_filter($groups['Joined'], function ($r) { return $r['PaymentStatus'] === 'Paid'; }));
$isPast = $play['PlayDate'] < date('Y-m-d');

$pageTitle = 'Players - ' . $play['Title'];
$activeNav = 'manager';
include '../includes/header.php';
?>

<section class="page-head container">
    <a href="<?= BASE_URL ?>manager/open_plays.php">&larr; Open plays</a>
    <h1 style="margin-top:12px"><?= e($play['Title']) ?></h1>
    <p class="muted" style="margin:0">
        <?= formatDate($play['PlayDate']) ?> &middot; <?= formatTime($play['StartTime']) ?>&ndash;<?= formatTime($play['EndTime']) ?> &middot; <?= peso($play['Fee']) ?> / player
    </p>
    <p class="small muted" style="margin:6px 0 0">
        <?= $play['RequiresApproval'] ? 'Manager approval on' : 'Instant join' ?> &middot;
        <?= $play['PaymentMode'] === 'First' ? 'Pay first (' . e($play['PaymentDetails']) . ')' : 'Pay at the venue' ?> &middot;
        <a href="<?= BASE_URL ?>manager/open_plays.php?edit=<?= $openPlayId ?>#playForm">Change</a>
    </p>
</section>

<section class="container" style="padding-bottom:72px">
    <div class="pp-stats">
        <div><strong><?= $slotsTaken ?> / <?= (int)$play['MaxPlayers'] ?></strong><span>slots taken</span></div>
        <div><strong><?= count($groups['Pending']) ?></strong><span>waiting for you</span></div>
        <div><strong><?= count($groups['Joined']) ?></strong><span>confirmed players</span></div>
        <div><strong><?= $paidCount ?></strong><span>paid</span></div>
    </div>

    <!-- requests waiting for the manager -->
    <h2 style="font-size:1.4rem">Requests to review</h2>
    <?php if (count($groups['Pending']) === 0): ?>
        <p class="empty">No requests waiting.</p>
    <?php else: ?>
        <div class="table-wrap">
            <table>
                <thead><tr><th>Player</th><th>Contact</th><?php if ($play['PaymentMode'] === 'First'): ?><th>Ref. last 4 digits</th><?php endif; ?><th>Requested</th><th></th></tr></thead>
                <tbody>
                <?php foreach ($groups['Pending'] as $reg): ?>
                    <tr>
                        <td>
                            <div class="pp-player">
                                <?= avatarHtml($reg['AvatarPath'], $reg['FirstName'], $reg['LastName']) ?>
                                <span><strong><?= e($reg['FirstName'] . ' ' . $reg['LastName']) ?></strong><?php if ($reg['SkillLevel']): ?><small><?= e($reg['SkillLevel']) ?></small><?php endif; ?></span>
                            </div>
                        </td>
                        <td class="small"><?= e($reg['Email']) ?><?= $reg['MobileNumber'] ? '<br>' . e($reg['MobileNumber']) : '' ?></td>
                        <?php if ($play['PaymentMode'] === 'First'): ?>
                            <td><strong class="ref-last4"><?= $reg['PaymentReference'] ? '&bull;&bull;&bull;&bull; ' . e($reg['PaymentReference']) : '-' ?></strong><br><span class="small muted"><?= peso($reg['TotalAmount']) ?></span></td>
                        <?php endif; ?>
                        <td class="small muted"><?= date('M j, g:i A', strtotime($reg['CreatedAt'])) ?></td>
                        <td class="actions">
                            <form method="post" class="inline-form">
                                <?= csrfField() ?>
                                <input type="hidden" name="id" value="<?= $openPlayId ?>">
                                <input type="hidden" name="registration_id" value="<?= $reg['RegistrationID'] ?>">
                                <input type="hidden" name="action" value="approve">
                                <button class="btn btn-small btn-lime" type="submit"><?= $play['PaymentMode'] === 'First' ? 'Payment OK &middot; Approve' : 'Approve' ?></button>
                            </form>
                            <form method="post" class="inline-form" data-confirm="Decline this request? The player's slot will be released.">
                                <?= csrfField() ?>
                                <input type="hidden" name="id" value="<?= $openPlayId ?>">
                                <input type="hidden" name="registration_id" value="<?= $reg['RegistrationID'] ?>">
                                <input type="hidden" name="action" value="decline">
                                <button class="link-button" type="submit" style="color:var(--brown)">Decline</button>
                            </form>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>

    <!-- confirmed roster -->
    <h2 style="font-size:1.4rem;margin-top:36px">Confirmed players</h2>
    <?php if (count($groups['Joined']) === 0): ?>
        <p class="empty">No confirmed players yet.</p>
    <?php else: ?>
        <div class="table-wrap">
            <table>
                <thead><tr><th>Player</th><th>Contact</th><th>Reference</th><th>Payment</th><th></th></tr></thead>
                <tbody>
                <?php foreach ($groups['Joined'] as $reg): ?>
                    <?php $paid = $reg['PaymentStatus'] === 'Paid'; ?>
                    <tr>
                        <td>
                            <div class="pp-player">
                                <?= avatarHtml($reg['AvatarPath'], $reg['FirstName'], $reg['LastName']) ?>
                                <span><strong><?= e($reg['FirstName'] . ' ' . $reg['LastName']) ?></strong><?php if ($reg['SkillLevel']): ?><small><?= e($reg['SkillLevel']) ?></small><?php endif; ?></span>
                            </div>
                        </td>
                        <td class="small"><?= e($reg['Email']) ?><?= $reg['MobileNumber'] ? '<br>' . e($reg['MobileNumber']) : '' ?></td>
                        <td class="small"><?= e($reg['ReferenceCode']) ?><?= $reg['PaymentReference'] ? '<br><span class="muted">Pay ref ending ' . e($reg['PaymentReference']) . '</span>' : '' ?></td>
                        <td><span class="badge <?= $paid ? 'badge-success' : 'badge-muted' ?>"><?= $paid ? 'Paid' : 'Not paid' ?></span></td>
                        <td class="actions">
                            <form method="post" class="inline-form">
                                <?= csrfField() ?>
                                <input type="hidden" name="id" value="<?= $openPlayId ?>">
                                <input type="hidden" name="registration_id" value="<?= $reg['RegistrationID'] ?>">
                                <input type="hidden" name="action" value="<?= $paid ? 'unpaid' : 'paid' ?>">
                                <button class="link-button" type="submit"><?= $paid ? 'Mark not paid' : 'Mark as paid' ?></button>
                            </form>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>

    <?php if ($groups['Other']): ?>
        <h2 style="font-size:1.4rem;margin-top:36px">Left or declined</h2>
        <ul class="pp-other">
            <?php foreach ($groups['Other'] as $reg): ?>
                <li><?= e($reg['FirstName'] . ' ' . $reg['LastName']) ?> <span class="badge badge-muted"><?= e($reg['Status']) ?></span></li>
            <?php endforeach; ?>
        </ul>
    <?php endif; ?>

    <?php if ($isPast): ?>
        <p class="small muted" style="margin-top:24px">This session is over.</p>
    <?php endif; ?>
</section>

<?php include '../includes/footer.php'; ?>
