<?php
/**
 * Meta WhatsApp Business Platform webhook.
 * URL to enter in Meta: https://your-whmcs/modules/addons/bigbang_whatsapp/webhook.php
 *
 * GET  - subscription handshake (hub.mode / hub.verify_token / hub.challenge)
 * POST - delivery statuses and inbound messages, accepted only with Meta's valid signature
 */

$bbwaRawBody = file_get_contents('php://input');

require __DIR__ . '/../../../init.php';
require_once __DIR__ . '/autoloader.php';

use BigbangWA\WADatabase;
use BigbangWA\WAWebhook;
use WHMCS\Database\Capsule;

header('Content-Type: text/plain; charset=utf-8');

$bbwaActive = array_map('trim', explode(',', (string) Capsule::table('tblconfiguration')->where('setting', 'ActiveAddonModules')->value('value')));
if (!in_array('bigbang_whatsapp', $bbwaActive, true) || !WADatabase::isInstalled()) {
    http_response_code(503);
    exit('module not active');
}

if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    // PHP turns the dots of hub.mode into underscores
    $challenge = WAWebhook::verify($_GET);
    if ($challenge === null) {
        http_response_code(403);
        exit('verification failed');
    }
    exit(htmlspecialchars($challenge, ENT_QUOTES, 'UTF-8'));
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    exit('method not allowed');
}

if (!WAWebhook::signatureValid($bbwaRawBody, $_SERVER['HTTP_X_HUB_SIGNATURE_256'] ?? '')) {
    http_response_code(401);
    exit('bad signature');
}

try {
    $result = WAWebhook::handle($bbwaRawBody);
    echo 'ok ' . $result['statuses'] . '/' . $result['messages'];
} catch (\Throwable $e) {
    // Meta retries on anything but 200; a payload we cannot process would come back forever
    logActivity('BIGBANG WhatsApp webhook error: ' . $e->getMessage());
    echo 'ok';
}
