<?php

declare(strict_types=1);

$documentRoot = $_SERVER['DOCUMENT_ROOT'];
$path         = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH) ?: '/';
if ('/' !== $path && !str_ends_with($path, '.php') && is_file($documentRoot.$path)) {
    return false;
}

$_SERVER['SCRIPT_NAME']     = '/index.php';
$_SERVER['SCRIPT_FILENAME'] = $documentRoot.'/index.php';
chdir($documentRoot);
require $documentRoot.'/index.php';
