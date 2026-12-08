<?php

error_reporting(E_ALL);
ini_set('log_errors', 1);

/*
|--------------------------------------------------------------------------
| DATABASE CONFIGURATION
|--------------------------------------------------------------------------
*/

define('DB_HOST', '127.0.0.1');
define('DB_PORT', 3306);
define('DB_NAME', 'cultural_voting');
define('DB_USER', 'root');
define('DB_PASS', '');

try {
    $pdo = new PDO(
        'mysql:host=' . DB_HOST . ';port=' . DB_PORT . ';dbname=' . DB_NAME . ';charset=utf8mb4',
        DB_USER,
        DB_PASS,
        [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES   => false
        ]
    );
} catch (PDOException $e) {
    error_log('DATABASE CONNECTION ERROR: ' . $e->getMessage());
    // Throw instead of die(): die() can't be caught by any try/catch in the
    // files that include this config, so a DB outage would otherwise ALWAYS
    // print plain text and break any JSON/API response that follows.
    throw new Exception('Unable to connect to the database.');
}

define("BASE_URL", "http://localhost/My_project/culture-vote/");
define("ADMIN_URL", BASE_URL. "admin/");

/*
|--------------------------------------------------------------------------
| EMAIL CONFIGURATION (MAILTRAP - For Testing)
|--------------------------------------------------------------------------
| Sign up at: https://mailtrap.io
| Get your SMTP credentials from the demo inbox
*/

define('SMTP_HOST', 'sandbox.smtp.mailtrap.io');
define('SMTP_PORT', 587);
define('SMTP_USER', '6024dfc404183e');  // Get from Mailtrap
define('SMTP_PASS', 'eb1aedf9749db5');  // Get from Mailtrap

define('FROM_EMAIL', 'noreply@culturevote.com');
define('FROM_NAME', 'CultureVote');

/*
|--------------------------------------------------------------------------
| APPLICATION SETTINGS
|--------------------------------------------------------------------------
*/

define('APP_NAME', 'CultureVote');
define('APP_URL', 'http://localhost');
define('APP_ENV', 'development');

/*
|--------------------------------------------------------------------------
| OTP & PASSWORD SETTINGS
|--------------------------------------------------------------------------
*/

define('OTP_EXPIRY_MINUTES', 10);
define('OTP_LENGTH', 6);
define('PASSWORD_MIN_LENGTH', 8);