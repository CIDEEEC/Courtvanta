<?php
// Login session and role checks (RBAC)

session_set_cookie_params(['httponly' => true, 'samesite' => 'Lax']);
session_start();

// logged in user array or null
// keys: UserID, FirstName, LastName, Role, VenueID (managers only)
function currentUser() {
    return $_SESSION['user'] ?? null;
}

function isRole($role) {
    $user = currentUser();
    return $user !== null && $user['Role'] === $role;
}

function requireLogin() {
    if (currentUser() === null) {
        setFlash('error', 'Please log in first.');
        redirect('login.php?next=' . urlencode($_SERVER['REQUEST_URI']));
    }
}

function requireRole($role) {
    requireLogin();
    if (!isRole($role)) {
        setFlash('error', 'That page is only for ' . ($role === 'manager' ? 'venue managers' : 'players') . '.');
        redirect(isRole('manager') ? 'manager/index.php' : 'dashboard.php');
    }
}

// saves the user into the session after login / registration
function loginUser($conn, $userId) {
    $sql = "SELECT u.UserID, u.FirstName, u.LastName, u.Role, v.VenueID
            FROM PickleballData.Users u
            LEFT JOIN PickleballData.Venues v ON v.ManagerID = u.UserID
            WHERE u.UserID = ?";
    $stmt = sqlsrv_query($conn, $sql, [$userId]);
    if ($stmt === false) {
        die(print_r(sqlsrv_errors(), true));
    }
    $user = sqlsrv_fetch_array($stmt, SQLSRV_FETCH_ASSOC);
    sqlsrv_free_stmt($stmt);

    session_regenerate_id(true);
    $_SESSION['user'] = $user;
}
