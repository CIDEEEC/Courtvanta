<?php
require_once '../includes/bootstrap.php';
/** @var resource $conn  database connection created in includes/db.php */
requireRole('manager');

$venueId = currentUser()['VenueID'];
$errors = [];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    checkCsrf();
    $action = $_POST['action'] ?? '';
    $courtId = (int)($_POST['court_id'] ?? 0);

    // ---------- activate / deactivate (courts with bookings are never deleted) ----------
    if ($action === 'toggle') {
        $sql = "UPDATE PickleballData.Courts SET IsActive = 1 - IsActive WHERE CourtID = ? AND VenueID = ?";
        $stmt = sqlsrv_query($conn, $sql, [$courtId, $venueId]);
        if ($stmt === false) {
            die(print_r(sqlsrv_errors(), true));
        }
        sqlsrv_free_stmt($stmt);
        setFlash('success', 'Court status updated.');
        redirect('manager/courts.php');
    }

    // ---------- add / edit ----------
    $courtName = trim($_POST['court_name'] ?? '');
    $hourlyRate = $_POST['hourly_rate'] ?? '';      // weekday rate (Mon-Fri)
    $weekendRate = $_POST['weekend_rate'] ?? '';    // weekend rate (Sat-Sun)

    if ($courtName === '') {
        $errors[] = "Court name is required.";
    }
    if (!is_numeric($hourlyRate) || $hourlyRate < 0) {
        $errors[] = "Weekday rate must be a positive number.";
    }
    if (!is_numeric($weekendRate) || $weekendRate < 0) {
        $errors[] = "Weekend rate must be a positive number.";
    }

    if (count($errors) === 0) {
        if ($action === 'edit') {
            $sql = "UPDATE PickleballData.Courts SET CourtName = ?, HourlyRate = ?, WeekendRate = ? WHERE CourtID = ? AND VenueID = ?";
            $params = [$courtName, $hourlyRate, $weekendRate, $courtId, $venueId];
        } else {
            // every court is a pickleball court
            $sql = "INSERT INTO PickleballData.Courts (VenueID, CourtName, HourlyRate, WeekendRate)
                    VALUES (?, ?, ?, ?)";
            $params = [$venueId, $courtName, $hourlyRate, $weekendRate];
        }
        $stmt = sqlsrv_query($conn, $sql, $params);
        if ($stmt === false) {
            $sqlErrors = sqlsrv_errors();
            if ($sqlErrors[0]['SQLSTATE'] === '23000') {
                $errors[] = "You already have a court named \"$courtName\".";
            } else {
                die(print_r($sqlErrors, true));
            }
        } else {
            sqlsrv_free_stmt($stmt);
            setFlash('success', $action === 'edit' ? 'Court updated.' : 'Court added.');
            redirect('manager/courts.php');
        }
    }
}

$sql = "SELECT c.CourtID, c.CourtName, c.HourlyRate, c.WeekendRate, c.IsActive,
               (SELECT COUNT(*) FROM PickleballData.CourtBookings b
                WHERE b.CourtID = c.CourtID AND b.Status = 'Confirmed' AND b.BookingDate >= CAST(GETDATE() AS DATE)) AS UpcomingBookings
        FROM PickleballData.Courts c
        WHERE c.VenueID = ?
        ORDER BY c.IsActive DESC, c.CourtName";
$stmt = sqlsrv_query($conn, $sql, [$venueId]);
if ($stmt === false) {
    die(print_r(sqlsrv_errors(), true));
}
$courts = [];
while ($row = sqlsrv_fetch_array($stmt, SQLSRV_FETCH_ASSOC)) {
    $courts[] = $row;
}
sqlsrv_free_stmt($stmt);

$editId = (int)($_GET['edit'] ?? 0);

$pageTitle = 'Manage Courts';
$activeNav = 'manager';
include '../includes/header.php';
?>

<section class="page-head container">
    <a href="<?= BASE_URL ?>manager/index.php">&larr; Admin page</a>
    <h1 style="margin-top:12px">Manage courts</h1>
    <p class="muted">Set up the courts players can rent and their weekday (Mon&ndash;Fri) and weekend (Sat&ndash;Sun) rates per hour. Deactivated courts are hidden from booking but keep their history.</p>
</section>

<section class="container" style="padding-bottom:72px">
    <?php if ($errors): ?>
        <ul class="error-list"><?php foreach ($errors as $error): ?><li><?= e($error) ?></li><?php endforeach; ?></ul>
    <?php endif; ?>

    <form method="post" class="filter-bar" style="grid-template-columns:2fr 1fr 1fr auto">
        <?= csrfField() ?>
        <input type="hidden" name="action" value="add">
        <div class="field">
            <label for="court_name">New court name</label>
            <input id="court_name" name="court_name" required maxlength="50" placeholder="Court 4">
        </div>
        <div class="field">
            <label for="hourly_rate">Weekday rate / hr (&#8369;)</label>
            <input id="hourly_rate" type="number" name="hourly_rate" min="0" step="0.01" required placeholder="Mon&ndash;Fri">
        </div>
        <div class="field">
            <label for="weekend_rate">Weekend rate / hr (&#8369;)</label>
            <input id="weekend_rate" type="number" name="weekend_rate" min="0" step="0.01" required placeholder="Sat&ndash;Sun">
        </div>
        <button class="btn btn-lime" type="submit">Add court</button>
    </form>

    <?php if (count($courts) === 0): ?>
        <p class="empty">No courts yet.</p>
    <?php else: ?>
        <div class="table-wrap">
            <table>
                <thead><tr><th>Court</th><th>Weekday / hr</th><th>Weekend / hr</th><th>Upcoming bookings</th><th>Status</th><th></th></tr></thead>
                <tbody>
                <?php foreach ($courts as $court): ?>
                    <?php if ($editId === $court['CourtID']): ?>
                        <tr>
                            <td colspan="6">
                                <form method="post" class="form-row-3" style="align-items:end;grid-template-columns:2fr 1fr 1fr auto">
                                    <?= csrfField() ?>
                                    <input type="hidden" name="action" value="edit">
                                    <input type="hidden" name="court_id" value="<?= $court['CourtID'] ?>">
                                    <div class="field" style="margin:0"><label for="edit_name">Name</label><input id="edit_name" name="court_name" value="<?= e($court['CourtName']) ?>" required maxlength="50"></div>
                                    <div class="field" style="margin:0"><label for="edit_rate">Weekday rate</label><input id="edit_rate" type="number" name="hourly_rate" min="0" step="0.01" value="<?= e($court['HourlyRate']) ?>" required></div>
                                    <div class="field" style="margin:0"><label for="edit_weekend">Weekend rate</label><input id="edit_weekend" type="number" name="weekend_rate" min="0" step="0.01" value="<?= e($court['WeekendRate']) ?>" required></div>
                                    <div class="actions"><button class="btn btn-small" type="submit">Save</button><a href="<?= BASE_URL ?>manager/courts.php">Cancel</a></div>
                                </form>
                                <p class="hint small muted" style="margin:6px 0 0">A new rate only applies to new bookings; existing receipts keep the rate that was paid.</p>
                            </td>
                        </tr>
                    <?php else: ?>
                        <tr>
                            <td><strong><?= e($court['CourtName']) ?></strong></td>
                            <td><?= peso($court['HourlyRate']) ?></td>
                            <td><?= peso($court['WeekendRate']) ?></td>
                            <td><?= (int)$court['UpcomingBookings'] ?></td>
                            <td><span class="badge <?= $court['IsActive'] ? 'badge-success' : 'badge-muted' ?>"><?= $court['IsActive'] ? 'Active' : 'Inactive' ?></span></td>
                            <td class="actions">
                                <a href="?edit=<?= $court['CourtID'] ?>">Edit</a>
                                <form method="post" class="inline-form" <?= $court['IsActive'] && $court['UpcomingBookings'] > 0 ? 'data-confirm="This court still has upcoming bookings. Deactivate anyway? (Existing bookings stay valid.)"' : '' ?>>
                                    <?= csrfField() ?>
                                    <input type="hidden" name="action" value="toggle">
                                    <input type="hidden" name="court_id" value="<?= $court['CourtID'] ?>">
                                    <button class="link-button" type="submit" style="color:var(--brown)"><?= $court['IsActive'] ? 'Deactivate' : 'Activate' ?></button>
                                </form>
                            </td>
                        </tr>
                    <?php endif; ?>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
</section>

<?php include '../includes/footer.php'; ?>
