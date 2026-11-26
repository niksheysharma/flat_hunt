<?php
require __DIR__ . '/db.php';

$_SESSION = [];
session_destroy();
session_start();
flash('success', 'Logged out.');
redirect('index.php');
