<?php
// Shared entry for web (public/index.php) and CLI (bin/proofhound.php).
// Runs on PHP 7.2 (XAMPP) through PHP 8.x.

define('PH_ROOT', dirname(__DIR__));
define('PH_DATA', PH_ROOT . '/data');
define('PH_VERSION', '1.5.15');

// strtoupper and friends follow LC_CTYPE before PHP 8. Windows starts PHP in a code-page locale
// (English_United States.1252), where they rewrite bytes above 127 and break UTF-8 symbols such as "大A".
setlocale(LC_CTYPE, 'C');

spl_autoload_register(function ($class) {
    $prefix = 'Proofhound\\';
    if (strpos($class, $prefix) !== 0) {
        return;
    }
    $file = __DIR__ . '/' . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
    if (is_file($file)) {
        require $file;
    }
});

require __DIR__ . '/helpers.php';

date_default_timezone_set('UTC');
error_reporting(E_ALL);
ini_set('display_errors', '0');
ini_set('log_errors', '1');
if (!is_dir(PH_DATA)) {
    @mkdir(PH_DATA, 0775, true);
}
ini_set('error_log', PH_DATA . '/php-error.log');

Proofhound\Env::load(PH_ROOT . '/.env');
