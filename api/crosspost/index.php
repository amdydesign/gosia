<?php
/**
 * Automat: reels from Instagram -> YouTube and TikTok.
 *
 * GET  /api/crosspost/index.php
 *      -> { settings: {enabled, youtube, tiktok, last_check_at, last_error},
 *           accounts: {instagram|youtube|tiktok: {configured, connected, ready}},
 *           items: [{id, caption, permalink, thumbnail_url, posted_at, youtube: {status, note, url}, tiktok: {...}}] }
 * POST /api/crosspost/index.php   body: { enabled?, youtube?, tiktok? }  -> the same, after saving
 */

require_once __DIR__ . '/../config/cors.php';
require_once __DIR__ . '/../config/Database.php';
require_once __DIR__ . '/../config/Response.php';
require_once __DIR__ . '/../config/Crosspost.php';
require_once __DIR__ . '/../middleware/auth.php';

try {
    $userId = getCurrentUserId();
    $db = new Database();
    $crosspost = new Crosspost($db->getConnection());

    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        $input = json_decode(file_get_contents('php://input'), true) ?: [];
        $crosspost->saveSettings($userId, $input);
    } elseif ($_SERVER['REQUEST_METHOD'] !== 'GET') {
        Response::error('Method not allowed', 405);
    }

    Response::success([
        'settings' => $crosspost->settings($userId),
        'accounts' => $crosspost->accounts($userId),
        'items' => $crosspost->items($userId),
    ]);
} catch (Exception $e) {
    error_log('crosspost index: ' . $e->getMessage());
    Response::error('Nie udało się wczytać automatu', 500);
}
