<?php
/**
 * Automat: "Sprawdź teraz" - the same run as the cron, for the logged-in user.
 * POST /api/crosspost/run.php  -> { found, sent, error, items, settings }
 */

require_once __DIR__ . '/../config/cors.php';
require_once __DIR__ . '/../config/Database.php';
require_once __DIR__ . '/../config/Response.php';
require_once __DIR__ . '/../config/Crosspost.php';
require_once __DIR__ . '/../utils/CronLock.php';
require_once __DIR__ . '/../middleware/auth.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    Response::error('Method not allowed', 405);
}

try {
    $userId = getCurrentUserId();
    $db = new Database();
    $conn = $db->getConnection();
    $crosspost = new Crosspost($conn);

    // sending a video takes a while - keep going even if the phone gives up waiting
    @set_time_limit(600);
    ignore_user_abort(true);

    // the cron may be sending right now - never send the same reel twice
    if (!CronLock::acquire($conn, 'crosspost')) {
        Response::success([
            'busy' => true,
            'settings' => $crosspost->settings($userId),
            'items' => $crosspost->items($userId),
        ]);
    }
    $result = $crosspost->run($userId);
    CronLock::release($conn, 'crosspost');

    Response::success($result + [
        'settings' => $crosspost->settings($userId),
        'items' => $crosspost->items($userId),
    ]);
} catch (Exception $e) {
    error_log('crosspost run: ' . $e->getMessage());
    Response::error('Nie udało się sprawdzić', 500);
}
