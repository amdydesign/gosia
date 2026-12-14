<?php
/**
 * Instagram (API with Instagram Login) - Get Auth URL
 * GET /api/auth/instagram/get_auth_url.php
 *
 * Used by the Automat: reading the account's reels so they can be sent on.
 */

require_once __DIR__ . '/../../config/cors.php';
require_once __DIR__ . '/../../config/Response.php';
require_once __DIR__ . '/../../middleware/auth.php';
require_once __DIR__ . '/../../config/OAuthState.php';

$userId = getCurrentUserId();

$credsPath = __DIR__ . '/../../config/social_credentials.php';
$creds = file_exists($credsPath) ? require $credsPath : [];
$ig = $creds['instagram'] ?? null;

if (!$ig || empty($ig['app_id']) || empty($ig['redirect_uri'])) {
    Response::error('Skonfiguruj Instagram w api/config/social_credentials.php', 500);
}

$url = 'https://www.instagram.com/oauth/authorize?' . http_build_query([
    'client_id' => $ig['app_id'],
    'redirect_uri' => $ig['redirect_uri'],
    'response_type' => 'code',
    'scope' => 'instagram_business_basic',
    // signed and bound to this user - checked in exchange.php
    'state' => OAuthState::make($userId),
]);

Response::success(['url' => $url]);
