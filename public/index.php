<?php

use App\Kernel;
use Symfony\Component\Dotenv\Dotenv;
use Symfony\Component\ErrorHandler\Debug;
use Symfony\Component\HttpFoundation\Request;

require dirname(__DIR__).'/vendor/autoload.php';

(new Dotenv())->bootEnv(dirname(__DIR__).'/.env');


// SECURITY FIX (M4): the previous wildcard `Access-Control-Allow-Origin: *`
// let ANY website read API responses cross-origin. CORS is now limited to
// the application's own origin, plus any origin explicitly allow-listed in
// the CORS_ALLOWED_ORIGINS env var (comma-separated, scheme://host[:port]).
$corsAllowedOrigins = array_filter(array_map(
    'trim',
    explode(',', (string) ($_ENV['CORS_ALLOWED_ORIGINS'] ?? ''))
));
$corsRequestScheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
$corsRequestHost = $_SERVER['HTTP_HOST'] ?? '';
$corsSameOrigin = $corsRequestScheme . '://' . $corsRequestHost;
$corsOrigin = $_SERVER['HTTP_ORIGIN'] ?? '';

$corsAllowed = in_array($corsOrigin, $corsAllowedOrigins, true)
    || ($corsOrigin !== '' && $corsOrigin === $corsSameOrigin);

header("Access-Control-Allow-Headers: X-API-KEY, Origin, X-Requested-With, Content-Type, Accept, Access-Control-Request-Method, Authorization");
header("Access-Control-Allow-Methods: GET, POST, OPTIONS, PUT, DELETE");
header("Allow: GET, POST, OPTIONS, PUT, DELETE");
if ($corsAllowed) {
    header('Access-Control-Allow-Origin: ' . $corsOrigin);
    header('Vary: Origin');
}
$method = $_SERVER['REQUEST_METHOD'];
if ($method == "OPTIONS") {
    http_response_code($corsAllowed ? 200 : 403);
    die();
}

if ($_SERVER['APP_DEBUG']) {
    umask(0000);

    Debug::enable();
}



$kernel = new Kernel($_SERVER['APP_ENV'], (bool) $_SERVER['APP_DEBUG']);
$request = Request::createFromGlobals();
$response = $kernel->handle($request);
$response->send();
$kernel->terminate($request, $response);
