<?php
// expects $pageTitle (string) and optionally $activeNav (string) before include
$user = currentUser();
$activeNav = $activeNav ?? '';
$flash = getFlash();

function navLink($href, $label, $key, $activeNav) {
    $class = $key === $activeNav ? ' class="active"' : '';
    return '<a href="' . BASE_URL . $href . '"' . $class . '>' . $label . '</a>';
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= e($pageTitle) ?> | Courtvanta</title>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Bricolage+Grotesque:opsz,wght@12..96,600;12..96,700;12..96,800&family=Plus+Jakarta+Sans:wght@400;500;600;700&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="<?= BASE_URL ?>assets/css/style.css?v=38">
    <link rel="icon" href="<?= BASE_URL ?>assets/img/ball.svg">
</head>
<body>
<header class="site-header">
    <div class="container header-inner">
        <!-- the logo takes managers back to their admin page, everyone else to the homepage -->
        <a class="brand" href="<?= BASE_URL ?><?= isRole('manager') ? 'manager/index.php' : 'index.php' ?>">
            <img class="brand-mark" src="<?= BASE_URL ?>assets/img/ball.svg" alt="">
            <span class="brand-name">Court<span>vanta</span></span>
        </a>

        <button class="nav-toggle" type="button" aria-label="Open menu" aria-expanded="false">
            <span></span><span></span><span></span>
        </button>

        <nav class="main-nav">
            <?php if ($user === null || $user['Role'] === 'player'): ?>
                <!-- player links: venue managers have their own admin menu instead -->
                <?= navLink('open_plays.php', 'Open Play', 'openplay', $activeNav) ?>
                <?= navLink('venues.php', 'Court Rental', 'courts', $activeNav) ?>
            <?php endif; ?>

            <?php if ($user === null): ?>
                <?= navLink('login.php', 'Login', 'login', $activeNav) ?>
                <?= navLink('register.php', 'Register as player', 'register', $activeNav) ?>
                <a class="btn btn-small btn-lime nav-cta" href="<?= BASE_URL ?>register_venue.php">Venue registration</a>
            <?php elseif ($user['Role'] === 'player'): ?>
                <?= navLink('dashboard.php', 'My Plays', 'dashboard', $activeNav) ?>
                <?= navLink('profile.php', 'Profile', 'profile', $activeNav) ?>
                <a class="btn btn-small btn-dark" href="<?= BASE_URL ?>logout.php">Logout</a>
            <?php else: ?>
                <?= navLink('manager/index.php', 'Admin', 'manager', $activeNav) ?>
                <a class="btn btn-small btn-dark" href="<?= BASE_URL ?>logout.php">Logout</a>
            <?php endif; ?>
        </nav>
    </div>
</header>

<?php if ($flash): ?>
    <div class="container">
        <div class="alert alert-<?= e($flash['type']) ?>" role="status"><?= e($flash['message']) ?></div>
    </div>
<?php endif; ?>

<main>
