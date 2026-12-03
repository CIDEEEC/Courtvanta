</main>

<footer class="site-footer">
    <div class="container footer-inner">
        <div>
            <a class="brand brand-light" href="<?= BASE_URL ?><?= isRole('manager') ? 'manager/index.php' : 'index.php' ?>">
                <img class="brand-mark" src="<?= BASE_URL ?>assets/img/ball.svg" alt="">
                <span class="brand-name">Court<span>vanta</span></span>
            </a>
            <p class="muted-light" style="max-width:320px">Sports hub and community. Book courts, join open plays and meet your next doubles partner.</p>
        </div>
        <div class="footer-links">
            <p class="footer-title">Play</p>
            <a href="<?= BASE_URL ?>open_plays.php">Open plays</a>
            <a href="<?= BASE_URL ?>venues.php">Court rental</a>
            <a href="<?= BASE_URL ?>register.php">Create account</a>
        </div>
        <div class="footer-links">
            <p class="footer-title">Venues</p>
            <a href="<?= BASE_URL ?>register_venue.php">List your venue</a>
            <a href="<?= BASE_URL ?>login.php">Manager login</a>
        </div>
        <p class="footer-quote">&ldquo;Pickleball: the only time it's acceptable to yell <em>'Nice dink!'</em> in public.&rdquo;</p>
    </div>
    <div class="container footer-bottom">
        <span>&copy; <?= date('Y') ?> Courtvanta</span>
    </div>
</footer>

<script src="<?= BASE_URL ?>assets/js/main.js"></script>
</body>
</html>
