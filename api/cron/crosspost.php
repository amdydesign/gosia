<?php
/**
 * Automat (cron, every 15 minutes): new reels on Instagram -> YouTube and TikTok.
 *
 *   CLI cron:  php /path/to/public_html/api/cron/crosspost.php
 *   URL cron:  https://domena.pl/api/cron/crosspost.php?secret=CRON_SECRET
 * (the URL variant requires CRON_SECRET to be set in api/.env)
 *
 * Does nothing for users who have not switched the Automat on (Menu -> Automat).
 */

require_once __DIR__ . '/../config/Database.php';
require_once __DIR__ . '/../config/Crosspost.php';
require_once __DIR__ . '/../config/Users.php';
require_once __DIR__ . '/../utils/CronLock.php';

$dotenv = Dotenv\Dotenv::createImmutable(__DIR__ . '/../');
$dotenv->safeLoad();

$isCli = php_sapi_name() === 'cli';

if (!$isCli) {
    header('Content-Type: application/json; charset=utf-8');
    $secret = $_ENV['CRON_SECRET'] ?? '';
    if ($secret === '' || !hash_equals($secret, $_GET['secret'] ?? '')) {
        http_response_code(403);
        echo json_encode(['success' => false, 'message' => 'Forbidden']);
        exit;
    }
}

@set_time_limit(840);

try {
    $db = new Database();
    $conn = $db->getConnection();
    // one run at a time - a big upload may still be going when the next run starts
    if (!CronLock::acquire($conn, 'crosspost')) {
        echo $isCli ? "Already running.\n" : json_encode(['success' => true, 'message' => 'Already running']);
        exit;
    }
    $crosspost = new Crosspost($conn);

    Users::ensure($conn);
    $users = $conn->query("
        SELECT u.id FROM users u
        JOIN crosspost_settings s ON s.user_id = u.id
        WHERE u.is_active = 1 AND s.enabled = 1
    ")->fetchAll(PDO::FETCH_COLUMN);

    $summary = [];
    foreach ($users as $userId) {
        $summary[] = ['user_id' => (int) $userId] + $crosspost->run($userId);
    }
    CronLock::release($conn, 'crosspost');

    if ($isCli) {
        foreach ($summary as $row) {
            echo sprintf("[user %d] new: %d, sent: %s%s\n", $row['user_id'], $row['found'], json_encode($row['sent'], JSON_UNESCAPED_UNICODE), $row['error'] ? ' ERROR: ' . $row['error'] : '');
        }
        echo 'Done. ' . count($summary) . " user(s).\n";
    } else {
        echo json_encode(['success' => true, 'processed' => $summary], JSON_UNESCAPED_UNICODE);
    }
} catch (Exception $e) {
    error_log('cron crosspost: ' . $e->getMessage());
    if ($isCli) {
        fwrite(STDERR, 'Error: ' . $e->getMessage() . "\n");
        exit(1);
    }
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => 'Cron failed']);
}
