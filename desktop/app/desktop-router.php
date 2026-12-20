<?php

/**
 * Router for the PHP built-in server used by the desktop app.
 * Prepares the per-user data directory, then boots Laravel.
 */
$desktopRoot = __DIR__;
$dataDir = getenv('DESKTOP_DATA_DIR');

if (! is_string($dataDir) || $dataDir === '') {
    if (PHP_OS_FAMILY === 'Windows') {
        $dataDir = rtrim((string) getenv('APPDATA'), '\\/').DIRECTORY_SEPARATOR.'gis-torgi'.DIRECTORY_SEPARATOR.'data';
    } else {
        $xdg = getenv('XDG_DATA_HOME');
        $base = is_string($xdg) && $xdg !== '' ? $xdg : rtrim((string) getenv('HOME'), '/').'/.local/share';
        $dataDir = rtrim($base, '/').'/gis-torgi/data';
    }
}

$storagePath = $dataDir.'/storage';
$dbPath = $dataDir.'/database.sqlite';

$directories = [
    $storagePath.'/app/documents',
    $storagePath.'/app/private',
    $storagePath.'/app/public',
    $storagePath.'/framework/cache/data',
    $storagePath.'/framework/sessions',
    $storagePath.'/framework/views',
    $storagePath.'/framework/testing',
    $storagePath.'/logs',
];

foreach ($directories as $directory) {
    if (! is_dir($directory)) {
        @mkdir($directory, 0777, true);
    }
}

if (! is_file($dbPath)) {
    $template = $desktopRoot.'/database/database.sqlite';
    if (is_file($template)) {
        @copy($template, $dbPath);
    } else {
        @touch($dbPath);
    }
}

putenv('DB_DATABASE='.$dbPath);
putenv('DESKTOP_STORAGE_PATH='.$storagePath);
$_ENV['DB_DATABASE'] = $_SERVER['DB_DATABASE'] = $dbPath;
$_ENV['DESKTOP_STORAGE_PATH'] = $_SERVER['DESKTOP_STORAGE_PATH'] = $storagePath;

$publicPath = $desktopRoot.'/public';
$uri = urldecode((string) parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH));
if ($uri !== '/' && is_file($publicPath.$uri)) {
    return false;
}

require $publicPath.'/index.php';
