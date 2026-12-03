<?php
require_once 'includes/bootstrap.php';
/** @var resource $conn  database connection created in includes/db.php */

$_SESSION = [];
session_destroy();

session_start();
setFlash('success', 'You have been logged out.');
redirect('index.php');
