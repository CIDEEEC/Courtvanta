<?php
require_once '../includes/bootstrap.php';
/** @var resource $conn  database connection created in includes/db.php */
requireRole('manager');

$venueId = currentUser()['VenueID'];
$errors = [];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    checkCsrf();

    $venueName     = trim($_POST['venue_name'] ?? '');
    $address       = trim($_POST['address'] ?? '');
    $city          = trim($_POST['city'] ?? '');
    $contactNumber = nullIfEmpty(trim($_POST['contact_number'] ?? ''));
    $description   = nullIfEmpty(trim($_POST['description'] ?? ''));
    $isOpen24      = isset($_POST['open_24']);
    $openTime      = $_POST['open_time'] ?? '';
    $closeTime     = $_POST['close_time'] ?? '';

    if ($venueName === '' || $address === '' || $city === '') {
        $errors[] = "Venue name, address and city are required.";
    }
    if ($isOpen24) {
        // 24 hours is saved as 00:00 - 23:59 (a TIME column cannot hold 24:00)
        $openTime = '00:00';
        $closeTime = '23:59';
    } elseif (!preg_match('/^\d{2}:00$/', $openTime) || !preg_match('/^\d{2}:00$/', $closeTime) || $closeTime <= $openTime) {
        $errors[] = "Closing time must be later than opening time (whole hours only).";
    }

    if (count($errors) === 0) {
        $sql = "UPDATE PickleballData.Venues
                SET VenueName = ?, Address = ?, City = ?, ContactNumber = ?, Description = ?, OpenTime = ?, CloseTime = ?
                WHERE VenueID = ?";
        $params = [$venueName, $address, $city, $contactNumber, $description, $openTime, $closeTime, $venueId];
        $stmt = sqlsrv_query($conn, $sql, $params);
        if ($stmt === false) {
            die(print_r(sqlsrv_errors(), true));
        }
        sqlsrv_free_stmt($stmt);
        setFlash('success', 'Venue details saved.');
        redirect('manager/index.php');
    }
}

$sql = "SELECT VenueName, Address, City, ContactNumber, Description, OpenTime, CloseTime
        FROM PickleballData.Venues WHERE VenueID = ?";
$stmt = sqlsrv_query($conn, $sql, [$venueId]);
if ($stmt === false) {
    die(print_r(sqlsrv_errors(), true));
}
$venue = sqlsrv_fetch_array($stmt, SQLSRV_FETCH_ASSOC);
sqlsrv_free_stmt($stmt);
$isOpen24 = $isOpen24 ?? is24Hours($venue['OpenTime'], $venue['CloseTime']);

// show what the manager typed if there was an error
if ($errors) {
    $venue = [
        'VenueName' => $venueName, 'Address' => $address, 'City' => $city, 'ContactNumber' => $contactNumber,
        'Description' => $description, 'OpenTime' => $openTime, 'CloseTime' => $closeTime,
    ];
}

$pageTitle = 'Venue Details';
$activeNav = 'manager';
include '../includes/header.php';
?>

<section class="page-head container">
    <a href="<?= BASE_URL ?>manager/index.php">&larr; Admin page</a>
    <h1 style="margin-top:12px">Venue details</h1>
</section>

<section class="container" style="padding-bottom:72px">
    <form method="post" class="form-card form-medium">
        <?php if ($errors): ?>
            <ul class="error-list"><?php foreach ($errors as $error): ?><li><?= e($error) ?></li><?php endforeach; ?></ul>
        <?php endif; ?>
        <?= csrfField() ?>
        <div class="field">
            <label for="venue_name">Venue name</label>
            <input id="venue_name" name="venue_name" value="<?= e($venue['VenueName']) ?>" required maxlength="100">
        </div>
        <div class="form-row">
            <div class="field">
                <label for="address">Street / barangay</label>
                <input id="address" name="address" value="<?= e($venue['Address']) ?>" required maxlength="200">
            </div>
            <div class="field">
                <label for="city">City / province</label>
                <input id="city" name="city" value="<?= e($venue['City']) ?>" required maxlength="60">
            </div>
        </div>
        <div class="field">
            <label for="contact_number">Contact number</label>
            <input id="contact_number" name="contact_number" value="<?= e($venue['ContactNumber']) ?>" maxlength="20">
        </div>
        <div class="field">
            <label for="description">Description</label>
            <textarea id="description" name="description" maxlength="500"><?= e($venue['Description']) ?></textarea>
        </div>
        <!-- operating hours: fixed times, or open 24 hours -->
        <span class="label">Time of operation</span>
        <label class="switch-row" for="open_24">
            <input id="open_24" type="checkbox" name="open_24" value="1" <?= $isOpen24 ? 'checked' : '' ?> data-toggle-hours="#hoursRow">
            <span class="switch" aria-hidden="true"></span>
            <span><strong>Open 24 hours</strong><small>Players can book any hour, day and night</small></span>
        </label>
        <div class="form-row" id="hoursRow" <?= $isOpen24 ? 'hidden' : '' ?>>
            <div class="field">
                <label for="open_time">Opens at</label>
                <input id="open_time" type="time" step="3600" name="open_time" value="<?= e($isOpen24 ? '06:00' : substr($venue['OpenTime'], 0, 5)) ?>" <?= $isOpen24 ? '' : 'required' ?>>
            </div>
            <div class="field">
                <label for="close_time">Closes at</label>
                <input id="close_time" type="time" step="3600" name="close_time" value="<?= e($isOpen24 ? '22:00' : substr($venue['CloseTime'], 0, 5)) ?>" <?= $isOpen24 ? '' : 'required' ?>>
            </div>
        </div>
        <button class="btn" type="submit">Save details</button>
    </form>
</section>

<?php include '../includes/footer.php'; ?>
