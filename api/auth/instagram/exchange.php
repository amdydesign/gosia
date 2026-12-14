<?php
/**
 * Instagram (API with Instagram Login) - Exchange Code for Token
 * POST /api/auth/instagram/exchange.php   body: { code, state }
 *
 * Short-lived token -> long-lived (60 days, renewed by the Automat's cron).
 */

require_once __DIR__ . '/../../config/cors.php';
require_once __DIR__ . '/../../config/Database.php';
require_once __DIR__ . '/../../config/Response.php';
require_once __DIR__ . '/../../middleware/auth.php';
require_once __DIR__ . '/../../config/OAuthState.php';
require_once __DIR__ . '/../../config/Schema.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    Response::error('Method not allowed', 405);
}

$credsPath = __DIR__ . '/../../config/social_credentials.php';
$creds = file_exists($credsPath) ? require $credsPath : [];
$ig = $creds['instagram'] ?? null;
if (!$ig || empty($ig['app_id']) || empty($ig['app_secret'])) {
    Response::error('Brak konfiguracji Instagrama', 500);
}

function igCall($url, $post = null)
{
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_TIMEOUT => 20,
    ]);
    if ($post !== null) {
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($post));
    }
    $body = curl_exec($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    return [$code, json_decode((string) $body, true), (string) $body];
}

try {
    $userId = getCurrentUserId();
    $input = json_decode(file_get_contents('php://input'), true);
    // Instagram appends "#_" to the code
    $code = preg_replace('/#_$/', '', (string) ($input['code'] ?? ''));

    if ($code === '') {
        Response::error('Brak kodu autoryzacji', 400);
    }
    if (isset($input['state']) && !OAuthState::valid($input['state'], $userId)) {
        Response::error('Link do połączenia wygasł. Spróbuj jeszcze raz.', 400);
    }

    // 1. code -> short-lived token
    [$http, $data, $raw] = igCall('https://api.instagram.com/oauth/access_token', [
        'client_id' => $ig['app_id'],
        'client_secret' => $ig['app_secret'],
        'grant_type' => 'authorization_code',
        'redirect_uri' => $ig['redirect_uri'],
        'code' => $code,
    ]);
    // the answer comes either flat or wrapped in "data"
    $short = $data['data'][0] ?? $data;
    if ($http !== 200 || empty($short['access_token'])) {
        error_log('instagram exchange: ' . mb_substr($raw, 0, 500));
        Response::error('Instagram odrzucił połączenie. Spróbuj jeszcze raz.', 400);
    }

    // 2. short-lived -> long-lived (60 days)
    [$http, $long, $raw] = igCall('https://graph.instagram.com/access_token?' . http_build_query([
        'grant_type' => 'ig_exchange_token',
        'client_secret' => $ig['app_secret'],
        'access_token' => $short['access_token'],
    ]));
    if ($http !== 200 || empty($long['access_token'])) {
        error_log('instagram long-lived token: ' . mb_substr($raw, 0, 500));
        Response::error('Instagram odrzucił połączenie. Spróbuj jeszcze raz.', 400);
    }
    $token = $long['access_token'];
    $expiresAt = date('Y-m-d H:i:s', time() + (int) ($long['expires_in'] ?? 60 * 86400));

    // 3. who is it
    [$http, $me] = igCall('https://graph.instagram.com/me?' . http_build_query([
        'fields' => 'user_id,username,account_type',
        'access_token' => $token,
    ]));
    $username = $me['username'] ?? '';

    $db = new Database();
    $conn = $db->getConnection();
    Schema::ensureColumn($conn, 'social_connections', 'scopes');

    $stmt = $conn->prepare("
        INSERT INTO social_connections (user_id, provider, provider_user_id, access_token, refresh_token, expires_at, scopes)
        VALUES (:uid, 'instagram', :puid, :at, NULL, :exp, :scopes)
        ON DUPLICATE KEY UPDATE
        provider_user_id = VALUES(provider_user_id),
        access_token = VALUES(access_token),
        expires_at = VALUES(expires_at),
        scopes = VALUES(scopes)
    ");
    $stmt->execute([
        'uid' => $userId,
        'puid' => (string) ($me['user_id'] ?? $short['user_id'] ?? ''),
        'at' => $token,
        'exp' => $expiresAt,
        'scopes' => 'instagram_business_basic',
    ]);

    Response::success([
        'platform' => 'instagram',
        'channel' => $username !== '' ? '@' . $username : null,
    ]);

} catch (Exception $e) {
    error_log('instagram exchange: ' . $e->getMessage());
    Response::error('Nie udało się połączyć konta. Spróbuj jeszcze raz.', 500);
}
