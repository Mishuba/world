<?php
$allowed_origins = [
    "https://tsunamiflow.club",
    "https://www.tsunamiflow.club",
    "https://tsunamiflow.onrender.com",
    "https://world-l87q.onrender.com",
    "https://world.tsunamiflow.club",
    "tsunamiflow.onrender.com",
    "tsunamiflow.club"
];
/*
if (session_status() === PHP_SESSION_NONE) {
    // No 'domain': the cookie then belongs to whichever host served it,
    // so this works in development and on the official domain.
    session_set_cookie_params([
        'lifetime' => 0,
        'path' => '/',
        'secure' => true,
        'httponly' => true,
        'samesite' => 'None'
    ]);
    session_start();
}
*/
header("Access-Control-Allow-Credentials: true");
header("Access-Control-Allow-Methods: GET, POST, PUT, DELETE, OPTIONS");
header("Access-Control-Allow-Headers: Origin, Content-Type, Accept, Authorization, X-Requested-With, x-request-type");
header("Content-Type: application/json");

if (isset($_SERVER['HTTP_ORIGIN']) && in_array($_SERVER['HTTP_ORIGIN'], $allowed_origins, true)) {
    header("Access-Control-Allow-Origin: " . $_SERVER['HTTP_ORIGIN']);
    header("Vary: Origin");
}

// Handle preflight requests
if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(204); // No Content shown but passes.
    exit;
}

// Log errors (visible in Render's logs) instead of printing them into responses
error_reporting(E_ALL);
ini_set('display_errors', '0');
ini_set('log_errors', '1');

require_once __DIR__ . "/Class/Detha.php";

$TycadomeBackend = new Detha();

switch ($TycadomeBackend->isApiRequest()) {
    case "fetchRadioSongs":
        $TycadomeBackend->RadioPlaylist($_SERVER['REQUEST_METHOD'], getenv("CLOUDFLARE_R2_ACCESS_KEY"), getenv("CLOUDFLARE_R2_SECRET_KEY"), getenv("CLOUDFLARE_R2_ENDPOINT"));
        break;

    case "fetch_printful_items":
        $productsResponse = $_SESSION['PrintfulItems'] ?? $TycadomeBackend->fetchPrintItems();

        if (!is_array($productsResponse) || isset($productsResponse['error']) || !isset($productsResponse['result'])) {
            http_response_code(500);

            echo json_encode([
                "error" => "Failed to fetch products",
                "details" => $productsResponse
            ]);

            if (ob_get_level() > 0) {
                ob_end_flush();
            }
            exit;
        }

        $_SESSION['PrintfulItems'] = $productsResponse;
        echo json_encode($productsResponse);
        break;
    case "user.signup":
        $TycadomeBackend->CheckoutNewSignUp();
        break;
    case "user.signin":
        //$TycadomeBackend->members

        // sign in only
        //session_regenerate_id(true);
        break;
    case "application/x-www-form-urlencoded":
        $TycadomeBackend->MoneyOne();
        //$TycadomeBackend->StripeCheckout();
        break;
case "stripe.payment":
    $TycadomeBackend->Donate();
    break;
    case "Stripe->Signature":
        $TycadomeBackend->MoneyTwo();

        break;
    case "websocket":
        // Periodically reap dead FFmpeg processes
        //$TycadomeBackend->loop->addPeriodicTimer(5, function () use ($TycadomeBackend) {foreach ($TycadomeBackend->getActiveFFmpegKeys() as $key) {$TycadomeBackend->reapFFmpeg($key);}});
        //$TycadomeBackend->loop->run();
        break;
    default:
        // A normal page visit: send HTML and go back to index.php
        header("Content-Type: text/html; charset=utf-8");
        return;
}

// API requests stop here, so index.php's HTML isn't added to the response
exit;
?>
