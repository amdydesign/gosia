<?php
/**
 * Automat: send a reel again ("Wyślij ponownie").
 * POST /api/crosspost/retry.php   body: { id, target: "youtube" | "tiktok" }
 * The reel goes back to the queue; the next run (cron, or "Sprawdź teraz") sends it.
 */

require_once __DIR__ . '/../config/cors.php';
require_once __DIR__ . '/../config/Database.php';
require_once __DIR__ . '/../config/Response.php';
require_once __DIR__ . '/../config/Crosspost.php';
require_once __DIR__ . '/../middleware/auth.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    Response::error('Method not allowed', 405);
}

try {
    $userId = getCurrentUserId();
    $input = json_decode(file_get_contents('php://input'), true) ?: [];
    $db = new Database();
    $crosspost = new Crosspost($db->getConnection());

    if (!$crosspost->retry($userId, (int) ($input['id'] ?? 0), (string) ($input['target'] ?? ''))) {
        Response::error('Nie ma czego wysyłać ponownie', 400);
    }
    Response::success(['items' => $crosspost->items($userId)]);
} catch (Exception $e) {
    error_log('crosspost retry: ' . $e->getMessage());
    Response::error('Nie udało się dodać do kolejki', 500);
}
