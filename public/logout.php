<?php
declare(strict_types=1);

require __DIR__ . '/../app/bootstrap.php';

logout();
session_start();
flash('info', 'Signed out.');
redirect('login.php');
