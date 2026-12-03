<?php
// Shared helper functions

define('BASE_URL', '/pickleball/');

function nullIfEmpty($value) {
    return ($value === '' || $value === null) ? null : $value;
}

// escape text before printing it in HTML
function e($value) {
    return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
}

function redirect($path) {
    header('Location: ' . BASE_URL . $path);
    exit;
}

// ---------- flash messages (shown once on the next page) ----------
function setFlash($type, $message) {
    $_SESSION['flash'] = ['type' => $type, 'message' => $message];
}

function getFlash() {
    if (!isset($_SESSION['flash'])) {
        return null;
    }
    $flash = $_SESSION['flash'];
    unset($_SESSION['flash']);
    return $flash;
}

// ---------- CSRF protection for every POST form ----------
function csrfToken() {
    if (empty($_SESSION['csrf'])) {
        $_SESSION['csrf'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf'];
}

function csrfField() {
    return '<input type="hidden" name="csrf" value="' . csrfToken() . '">';
}

function checkCsrf() {
    if (!hash_equals(csrfToken(), $_POST['csrf'] ?? '')) {
        die("Invalid form token. Please go back and try again.");
    }
}

// ---------- formatting ----------
function formatTime($time) {
    // 23:59 is how "until midnight" is saved, so show it as 12:00 AM
    if (substr($time, 0, 5) === '23:59') {
        return '12:00 AM';
    }
    return date('g:i A', strtotime($time));
}

function formatDate($date) {
    return date('D, M j, Y', strtotime($date));
}

function peso($amount) {
    return '&#8369;' . number_format((float)$amount, 2);
}

function referenceCode($prefix) {
    return $prefix . '-' . strtoupper(bin2hex(random_bytes(3)));
}

// ---------- opening hours ----------
// A 24-hour venue is saved as 00:00 - 23:59, because a TIME column cannot hold "24:00".

function is24Hours($openTime, $closeTime) {
    return substr($openTime, 0, 5) === '00:00' && substr($closeTime, 0, 5) === '23:59';
}

// closing time as an hour number; 23:59 counts as 24 (midnight)
function closeHour($closeTime) {
    $hour = (int)substr($closeTime, 0, 2);
    return (int)substr($closeTime, 3, 2) > 0 ? $hour + 1 : $hour;
}

// "Open 24 hours" or "Open 6:00 AM – 10:00 PM"
function hoursLabel($openTime, $closeTime) {
    if (is24Hours($openTime, $closeTime)) {
        return 'Open 24 hours';
    }
    return 'Open ' . formatTime($openTime) . ' &ndash; ' . formatTime($closeTime);
}

// end time of a booking that ends at a given hour; hour 24 is saved as 23:59
function slotEndTime($hour) {
    return $hour >= 24 ? '23:59' : sprintf('%02d:00', $hour);
}

// number of hours of a booking; an end of 23:59 counts as midnight
function bookingHours($startTime, $endTime) {
    return closeHour($endTime) - (int)substr($startTime, 0, 2);
}

// ---------- court prices ----------
// weekday rate (Mon-Fri) is HourlyRate, weekend rate (Sat-Sun) is WeekendRate
function isWeekend($date) {
    return (int)date('N', strtotime($date)) >= 6;
}

function courtRate($court, $date) {
    return isWeekend($date) ? $court['WeekendRate'] : $court['HourlyRate'];
}

// list of hourly start times between opening and closing, e.g. ['06:00', '07:00', ...]
function hourlySlots($openTime, $closeTime) {
    $slots = [];
    $start = (int)substr($openTime, 0, 2);
    $end = closeHour($closeTime);
    for ($hour = $start; $hour < $end; $hour++) {
        $slots[] = sprintf('%02d:00', $hour);
    }
    return $slots;
}

// true when two time ranges overlap (times as 'HH:MM' or 'HH:MM:SS' strings)
function timesOverlap($startA, $endA, $startB, $endB) {
    return substr($startA, 0, 5) < substr($endB, 0, 5) && substr($endA, 0, 5) > substr($startB, 0, 5);
}

// all confirmed bookings and blocked hours of one venue on one date
function getDaySchedule($conn, $venueId, $date) {
    $schedule = ['bookings' => [], 'blocks' => []];

    $sql = "SELECT b.CourtID, b.StartTime, b.EndTime
            FROM PickleballData.CourtBookings b
            JOIN PickleballData.Courts c ON c.CourtID = b.CourtID
            WHERE c.VenueID = ? AND b.BookingDate = ? AND b.Status = 'Confirmed'";
    $stmt = sqlsrv_query($conn, $sql, [$venueId, $date]);
    if ($stmt === false) {
        die(print_r(sqlsrv_errors(), true));
    }
    while ($row = sqlsrv_fetch_array($stmt, SQLSRV_FETCH_ASSOC)) {
        $schedule['bookings'][] = $row;
    }
    sqlsrv_free_stmt($stmt);

    $sql = "SELECT CourtID, StartTime, EndTime, Reason
            FROM PickleballData.BlockedTimes
            WHERE VenueID = ? AND BlockDate = ?";
    $stmt = sqlsrv_query($conn, $sql, [$venueId, $date]);
    if ($stmt === false) {
        die(print_r(sqlsrv_errors(), true));
    }
    while ($row = sqlsrv_fetch_array($stmt, SQLSRV_FETCH_ASSOC)) {
        $schedule['blocks'][] = $row;
    }
    sqlsrv_free_stmt($stmt);

    return $schedule;
}

// 'open', 'booked', 'blocked' or 'past' for a one-hour slot of a court
function slotStatus($slot, $courtId, $date, $schedule) {
    $startHour = (int)substr($slot, 0, 2);
    $slotEnd = slotEndTime($startHour + 1);

    if ($date < date('Y-m-d') || ($date === date('Y-m-d') && $startHour <= (int)date('G'))) {
        return 'past';
    }
    foreach ($schedule['blocks'] as $block) {
        $sameCourt = $block['CourtID'] === null || (int)$block['CourtID'] === (int)$courtId;
        if ($sameCourt && timesOverlap($slot, $slotEnd, $block['StartTime'], $block['EndTime'])) {
            return 'blocked';
        }
    }
    foreach ($schedule['bookings'] as $booking) {
        if ((int)$booking['CourtID'] === (int)$courtId && timesOverlap($slot, $slotEnd, $booking['StartTime'], $booking['EndTime'])) {
            return 'booked';
        }
    }
    return 'open';
}

// image or initials for a user avatar
function avatarHtml($avatarPath, $firstName, $lastName, $class = 'avatar') {
    if ($avatarPath) {
        return '<img class="' . $class . '" src="' . BASE_URL . e($avatarPath) . '" alt="' . e($firstName) . '">';
    }
    $initials = strtoupper(substr($firstName, 0, 1) . substr($lastName, 0, 1));
    return '<span class="' . $class . ' avatar-initials">' . e($initials) . '</span>';
}

function photoUrl($path, $fallback) {
    return BASE_URL . ($path ? e($path) : 'assets/img/' . $fallback);
}

// ---------- image upload (same idea as saveIdImage) ----------
// returns the saved relative path, or null. $error is filled when something is wrong.
// when no file was chosen it simply returns null with no error.
function saveImage($fileField, $ownerId, $folder, &$error) {
    if (!isset($_FILES[$fileField]) || $_FILES[$fileField]['error'] === UPLOAD_ERR_NO_FILE) {
        return null;
    }
    if ($_FILES[$fileField]['error'] !== UPLOAD_ERR_OK) {
        $error = "Upload failed (error code " . $_FILES[$fileField]['error'] . ").";
        return null;
    }
    if ($_FILES[$fileField]['size'] > 5 * 1024 * 1024) {
        $error = "Image is too large (max 5MB).";
        return null;
    }

    $allowed = [
        'jpg'  => 'image/jpeg',
        'jpeg' => 'image/jpeg',
        'png'  => 'image/png',
    ];

    $ext = strtolower(pathinfo($_FILES[$fileField]['name'], PATHINFO_EXTENSION));
    if (!array_key_exists($ext, $allowed) || mime_content_type($_FILES[$fileField]['tmp_name']) !== $allowed[$ext]) {
        $error = "Only JPG, JPEG and PNG images are allowed.";
        return null;
    }

    $uploadDir = __DIR__ . '/../uploads/' . $folder . '/';
    if (!is_dir($uploadDir)) {
        mkdir($uploadDir, 0755, true);
    }

    $fileName = $folder . $ownerId . '_' . time() . '.' . $ext;

    if (!move_uploaded_file($_FILES[$fileField]['tmp_name'], $uploadDir . $fileName)) {
        $error = "Could not save the uploaded file.";
        return null;
    }

    return 'uploads/' . $folder . '/' . $fileName;
}
