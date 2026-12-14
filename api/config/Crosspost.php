<?php
/**
 * Automat: every new reel on Instagram goes on to YouTube (Shorts) and TikTok.
 *
 * How it works (api/cron/crosspost.php, every 15 minutes):
 *  1. Instagram API (Instagram Login) lists the latest media of the connected account.
 *  2. Videos published after the Automat was switched on land in crosspost_items.
 *  3. Each waiting reel is downloaded to api/cache/crosspost and sent on:
 *       - YouTube: Data API v3, resumable upload (scope youtube.upload)
 *       - TikTok:  Content Posting API, file upload in chunks
 *                  post_mode 'draft'  -> the TikTok app inbox (she taps "Opublikuj" there)
 *                  post_mode 'direct' -> published straight away
 *  4. A failed send is tried again on the next runs (MAX_ATTEMPTS), then marked as failed;
 *     "Wyślij ponownie" in the app puts it back in the queue.
 *
 * Keys live in api/config/social_credentials.php (instagram / youtube / tiktok).
 */

require_once __DIR__ . '/Schema.php';

class Crosspost
{
    const TARGETS = ['youtube', 'tiktok'];
    const MAX_ATTEMPTS = 4;
    const PER_RUN = 2;                        // reels sent in one run (shared hosting time limits)
    const MAX_FILE_BYTES = 1024 * 1024 * 1024;
    const IG_GRAPH = 'https://graph.instagram.com';
    const TIKTOK_API = 'https://open.tiktokapis.com';
    const TIKTOK_CHUNK = 10 * 1024 * 1024;

    private $conn;
    private $creds;

    public function __construct(PDO $conn, array $creds = null)
    {
        $this->conn = $conn;
        if ($creds === null) {
            $path = __DIR__ . '/social_credentials.php';
            $creds = file_exists($path) ? require $path : [];
        }
        $this->creds = is_array($creds) ? $creds : [];
        Schema::ensure($conn, 'crosspost_settings');
        Schema::ensure($conn, 'crosspost_items');
        Schema::ensureColumn($conn, 'social_connections', 'scopes');
    }

    // ------------------------------------------------------------------
    // Settings and state for the app
    // ------------------------------------------------------------------

    public function settings($userId)
    {
        $stmt = $this->conn->prepare("SELECT * FROM crosspost_settings WHERE user_id = :uid");
        $stmt->execute(['uid' => $userId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            return ['enabled' => false, 'youtube' => true, 'tiktok' => true, 'started_at' => null, 'last_check_at' => null, 'last_error' => null];
        }
        return [
            'enabled' => (int) $row['enabled'] === 1,
            'youtube' => (int) $row['youtube'] === 1,
            'tiktok' => (int) $row['tiktok'] === 1,
            'started_at' => $row['started_at'],
            'last_check_at' => $row['last_check_at'],
            'last_error' => $row['last_error'],
        ];
    }

    /** Switching the Automat on starts the clock: only reels published from now on are sent. */
    public function saveSettings($userId, array $input)
    {
        $current = $this->settings($userId);
        $next = $current;
        foreach (['enabled', 'youtube', 'tiktok'] as $key) {
            if (array_key_exists($key, $input)) {
                $next[$key] = !empty($input[$key]);
            }
        }
        if ($next['enabled'] && !$current['enabled']) {
            $next['started_at'] = date('Y-m-d H:i:s');
        }
        $stmt = $this->conn->prepare("
            INSERT INTO crosspost_settings (user_id, enabled, youtube, tiktok, started_at)
            VALUES (:uid, :enabled, :youtube, :tiktok, :started)
            ON DUPLICATE KEY UPDATE enabled = VALUES(enabled), youtube = VALUES(youtube), tiktok = VALUES(tiktok), started_at = VALUES(started_at)
        ");
        $stmt->execute([
            'uid' => $userId,
            'enabled' => $next['enabled'] ? 1 : 0,
            'youtube' => $next['youtube'] ? 1 : 0,
            'tiktok' => $next['tiktok'] ? 1 : 0,
            'started' => $next['started_at'],
        ]);
        return $this->settings($userId);
    }

    /**
     * Per account: configured (keys on the server), connected (logged in), ready (may post).
     */
    public function accounts($userId)
    {
        $ig = $this->creds['instagram'] ?? [];
        $yt = $this->creds['youtube'] ?? [];
        $tt = $this->creds['tiktok'] ?? [];
        $mode = $this->tiktokMode();

        $connections = $this->connections($userId);
        $has = function ($provider, $scope) use ($connections) {
            return isset($connections[$provider]) && strpos((string) $connections[$provider]['scopes'], $scope) !== false;
        };

        return [
            'instagram' => [
                'configured' => !empty($ig['app_id']) && !empty($ig['app_secret']),
                'connected' => isset($connections['instagram']),
                'ready' => isset($connections['instagram']),
            ],
            'youtube' => [
                'configured' => !empty($yt['client_id']) && !empty($yt['client_secret']),
                'connected' => isset($connections['youtube']),
                'ready' => $has('youtube', 'youtube.upload') && !empty($connections['youtube']['refresh_token']),
            ],
            'tiktok' => [
                'configured' => !empty($tt['client_key']) && !empty($tt['client_secret']) && $mode !== '',
                'connected' => isset($connections['tiktok']),
                'ready' => $mode !== '' && $has('tiktok', $mode === 'direct' ? 'video.publish' : 'video.upload'),
                'mode' => $mode,
            ],
        ];
    }

    public function items($userId, $limit = 20)
    {
        $stmt = $this->conn->prepare("SELECT * FROM crosspost_items WHERE user_id = :uid ORDER BY posted_at DESC, id DESC LIMIT " . (int) $limit);
        $stmt->execute(['uid' => $userId]);
        $out = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $item = [
                'id' => (int) $row['id'],
                'caption' => self::firstLine((string) $row['caption']),
                'permalink' => $row['permalink'],
                'thumbnail_url' => $row['thumbnail_url'],
                'posted_at' => $row['posted_at'],
            ];
            foreach (self::TARGETS as $target) {
                $item[$target] = [
                    'status' => $row[$target . '_status'],
                    'note' => $row[$target . '_note'],
                    'url' => $this->publicUrl($target, $row[$target . '_ref']),
                ];
            }
            $out[] = $item;
        }
        return $out;
    }

    /** "Wyślij ponownie" - back to the queue with a clean counter. */
    public function retry($userId, $itemId, $target)
    {
        if (!in_array($target, self::TARGETS, true)) {
            return false;
        }
        $stmt = $this->conn->prepare("
            UPDATE crosspost_items SET {$target}_status = 'pending', {$target}_attempts = 0, {$target}_note = NULL
            WHERE id = :id AND user_id = :uid AND {$target}_status <> 'done'
        ");
        $stmt->execute(['id' => $itemId, 'uid' => $userId]);
        return $stmt->rowCount() > 0;
    }

    // ------------------------------------------------------------------
    // The run
    // ------------------------------------------------------------------

    /**
     * One run for one user: look for new reels, then send the waiting ones.
     * Returns ['found' => n, 'sent' => [...], 'error' => string|null].
     */
    public function run($userId)
    {
        $result = ['found' => 0, 'sent' => [], 'error' => null];
        $settings = $this->settings($userId);
        if (!$settings['enabled']) {
            return $result;
        }
        try {
            $result['found'] = $this->discover($userId, $settings);
        } catch (Exception $e) {
            $result['error'] = $e->getMessage();
        }
        $this->conn->prepare("UPDATE crosspost_settings SET last_check_at = NOW(), last_error = :err WHERE user_id = :uid")
            ->execute(['err' => $result['error'] === null ? null : mb_substr($result['error'], 0, 500), 'uid' => $userId]);

        $stmt = $this->conn->prepare("
            SELECT * FROM crosspost_items
            WHERE user_id = :uid AND (youtube_status = 'pending' OR tiktok_status = 'pending')
            ORDER BY posted_at ASC, id ASC LIMIT " . self::PER_RUN);
        $stmt->execute(['uid' => $userId]);
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $item) {
            $result['sent'][] = $this->send($userId, $item);
        }
        return $result;
    }

    /** New videos from Instagram -> crosspost_items. Returns how many were added. */
    private function discover($userId, array $settings)
    {
        $token = $this->instagramToken($userId);
        [$code, $body] = $this->request('GET', self::IG_GRAPH . '/me/media?' . http_build_query([
            'fields' => 'id,caption,media_type,media_product_type,permalink,thumbnail_url,timestamp',
            'limit' => 15,
            'access_token' => $token,
        ]));
        $data = json_decode($body, true);
        if ($code !== 200 || !isset($data['data'])) {
            throw new Exception('Instagram: ' . ($data['error']['message'] ?? 'nie udało się pobrać listy rolek (HTTP ' . $code . ')'));
        }

        $accounts = $this->accounts($userId);
        $startedAt = $settings['started_at'] ? strtotime($settings['started_at']) : time();
        $added = 0;

        $exists = $this->conn->prepare("SELECT id FROM crosspost_items WHERE user_id = :uid AND ig_media_id = :mid");
        $touch = $this->conn->prepare("UPDATE crosspost_items SET thumbnail_url = :thumb WHERE id = :id");
        $insert = $this->conn->prepare("
            INSERT IGNORE INTO crosspost_items (user_id, ig_media_id, caption, permalink, thumbnail_url, posted_at, youtube_status, tiktok_status)
            VALUES (:uid, :mid, :caption, :permalink, :thumb, :posted, :yt, :tt)
        ");

        foreach ($data['data'] as $media) {
            if (($media['media_type'] ?? '') !== 'VIDEO' || empty($media['id'])) {
                continue;
            }
            $exists->execute(['uid' => $userId, 'mid' => $media['id']]);
            $id = $exists->fetchColumn();
            if ($id) {
                // Instagram's thumbnail links expire - keep the list's pictures fresh
                $touch->execute(['thumb' => $media['thumbnail_url'] ?? null, 'id' => $id]);
                continue;
            }
            $postedTs = strtotime((string) ($media['timestamp'] ?? '')) ?: time();
            if ($postedTs < $startedAt) {
                continue; // published before the Automat was switched on
            }
            $insert->execute([
                'uid' => $userId,
                'mid' => $media['id'],
                'caption' => $media['caption'] ?? '',
                'permalink' => $media['permalink'] ?? null,
                'thumb' => $media['thumbnail_url'] ?? null,
                'posted' => date('Y-m-d H:i:s', $postedTs),
                'yt' => $settings['youtube'] && $accounts['youtube']['ready'] ? 'pending' : 'off',
                'tt' => $settings['tiktok'] && $accounts['tiktok']['ready'] ? 'pending' : 'off',
            ]);
            $added += $insert->rowCount();
        }
        return $added;
    }

    /** Download one reel and send it to every target that waits for it. */
    private function send($userId, array $item)
    {
        $report = ['id' => (int) $item['id']];
        $waiting = [];
        foreach (self::TARGETS as $target) {
            if ($item[$target . '_status'] === 'pending') {
                $waiting[] = $target;
            }
        }

        $file = null;
        try {
            $file = $this->download($userId, $item['ig_media_id']);
        } catch (Exception $e) {
            foreach ($waiting as $target) {
                $this->fail($item, $target, $e->getMessage());
                $report[$target] = 'error: ' . $e->getMessage();
            }
            return $report;
        }

        foreach ($waiting as $target) {
            try {
                $done = $target === 'youtube'
                    ? $this->uploadYoutube($userId, $file, (string) $item['caption'])
                    : $this->uploadTiktok($userId, $file, (string) $item['caption']);
                $this->conn->prepare("UPDATE crosspost_items SET {$target}_status = 'done', {$target}_ref = :ref, {$target}_note = :note WHERE id = :id")
                    ->execute(['ref' => $done['ref'], 'note' => $done['note'], 'id' => $item['id']]);
                $report[$target] = 'ok';
            } catch (Exception $e) {
                $this->fail($item, $target, $e->getMessage());
                $report[$target] = 'error: ' . $e->getMessage();
            }
        }
        @unlink($file);
        return $report;
    }

    private function fail(array $item, $target, $message)
    {
        $attempts = (int) $item[$target . '_attempts'] + 1;
        $this->conn->prepare("UPDATE crosspost_items SET {$target}_status = :status, {$target}_attempts = :attempts, {$target}_note = :note WHERE id = :id")
            ->execute([
                'status' => $attempts >= self::MAX_ATTEMPTS ? 'failed' : 'pending',
                'attempts' => $attempts,
                'note' => mb_substr($message, 0, 500),
                'id' => $item['id'],
            ]);
        error_log("crosspost item {$item['id']} {$target}: {$message}");
    }

    // ------------------------------------------------------------------
    // Instagram
    // ------------------------------------------------------------------

    /** Long-lived token (60 days), renewed when less than 10 days are left. */
    private function instagramToken($userId)
    {
        $connection = $this->connections($userId)['instagram'] ?? null;
        if (!$connection || empty($connection['access_token'])) {
            throw new Exception('Instagram nie jest połączony.');
        }
        $token = $connection['access_token'];
        $expires = $connection['expires_at'] ? strtotime($connection['expires_at']) : 0;
        if ($expires && $expires - time() < 10 * 86400) {
            [$code, $body] = $this->request('GET', self::IG_GRAPH . '/refresh_access_token?' . http_build_query([
                'grant_type' => 'ig_refresh_token',
                'access_token' => $token,
            ]));
            $data = json_decode($body, true);
            if ($code === 200 && !empty($data['access_token'])) {
                $token = $data['access_token'];
                $this->storeToken($userId, 'instagram', $token, null, time() + (int) ($data['expires_in'] ?? 60 * 86400));
            } elseif ($expires < time()) {
                throw new Exception('Połączenie z Instagramem wygasło. Połącz konto ponownie.');
            }
        }
        return $token;
    }

    /** The reel's file -> api/cache/crosspost/<random>.mp4. Returns the path. */
    private function download($userId, $mediaId)
    {
        $token = $this->instagramToken($userId);
        [$code, $body] = $this->request('GET', self::IG_GRAPH . '/' . rawurlencode($mediaId) . '?' . http_build_query([
            'fields' => 'media_url',
            'access_token' => $token,
        ]));
        $data = json_decode($body, true);
        if ($code !== 200) {
            throw new Exception('Instagram: ' . ($data['error']['message'] ?? 'HTTP ' . $code));
        }
        if (empty($data['media_url'])) {
            // happens for reels with music from Instagram's library (licence)
            throw new Exception('Instagram nie wydał pliku tej rolki (zwykle przez muzykę z biblioteki). Wrzuć ją ręcznie.');
        }

        $dir = __DIR__ . '/../cache/crosspost';
        if (!is_dir($dir) && !@mkdir($dir, 0755, true)) {
            throw new Exception('Serwer: nie można utworzyć katalogu api/cache/crosspost.');
        }
        // leftovers of runs that were killed half way
        foreach ((array) @glob($dir . '/*.mp4') as $old) {
            if (time() - (int) @filemtime($old) > 6 * 3600) {
                @unlink($old);
            }
        }

        $path = $dir . '/' . bin2hex(random_bytes(8)) . '.mp4';
        $fh = fopen($path, 'wb');
        $ch = curl_init($data['media_url']);
        curl_setopt_array($ch, [
            CURLOPT_FILE => $fh,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS => 5,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_TIMEOUT => 240,
            CURLOPT_MAXFILESIZE => self::MAX_FILE_BYTES,
        ]);
        $ok = curl_exec($ch);
        $error = curl_error($ch);
        $http = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        fclose($fh);

        if (!$ok || $http !== 200 || filesize($path) < 1024) {
            @unlink($path);
            throw new Exception('Nie udało się pobrać rolki z Instagrama (' . ($error ?: 'HTTP ' . $http) . ').');
        }
        return $path;
    }

    // ------------------------------------------------------------------
    // YouTube
    // ------------------------------------------------------------------

    private function uploadYoutube($userId, $file, $caption)
    {
        $token = $this->youtubeToken($userId);
        $size = filesize($file);

        $description = trim($caption);
        if (stripos($description, '#shorts') === false) {
            $description = trim($description . "\n\n#Shorts");
        }
        $meta = json_encode([
            'snippet' => [
                'title' => self::youtubeTitle($caption),
                // YouTube refuses < and > in descriptions
                'description' => mb_substr(str_replace(['<', '>'], '', $description), 0, 4900),
                'categoryId' => '22',
            ],
            'status' => ['privacyStatus' => 'public', 'selfDeclaredMadeForKids' => false],
        ], JSON_UNESCAPED_UNICODE);

        // 1. open the upload session
        [$code, $body, $headers] = $this->request(
            'POST',
            'https://www.googleapis.com/upload/youtube/v3/videos?uploadType=resumable&part=snippet,status',
            [
                'Authorization: Bearer ' . $token,
                'Content-Type: application/json; charset=UTF-8',
                'X-Upload-Content-Type: video/mp4',
                'X-Upload-Content-Length: ' . $size,
            ],
            $meta,
            30
        );
        if ($code !== 200 || empty($headers['location'])) {
            throw new Exception('YouTube: ' . self::googleError($body, $code));
        }

        // 2. send the file
        $fh = fopen($file, 'rb');
        $ch = curl_init($headers['location']);
        curl_setopt_array($ch, [
            CURLOPT_UPLOAD => true,
            CURLOPT_INFILE => $fh,
            CURLOPT_INFILESIZE => $size,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_TIMEOUT => 600,
            CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . $token, 'Content-Type: video/mp4', 'Expect:'],
        ]);
        $body = curl_exec($ch);
        $error = curl_error($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        fclose($fh);

        $data = json_decode((string) $body, true);
        if ($body === false || ($code !== 200 && $code !== 201) || empty($data['id'])) {
            throw new Exception('YouTube: ' . ($body === false ? $error : self::googleError($body, $code)));
        }

        // Google keeps uploads from an app that has not passed its audit private
        $private = ($data['status']['privacyStatus'] ?? 'public') !== 'public';
        return [
            'ref' => $data['id'],
            'note' => $private ? 'Prywatny — aplikacja czeka na audyt Google.' : null,
        ];
    }

    private function youtubeToken($userId)
    {
        $connection = $this->connections($userId)['youtube'] ?? null;
        if (!$connection) {
            throw new Exception('YouTube nie jest połączony.');
        }
        if (strpos((string) $connection['scopes'], 'youtube.upload') === false || empty($connection['refresh_token'])) {
            throw new Exception('YouTube: połącz konto ponownie, żeby pozwolić na wrzucanie filmów.');
        }
        $expires = $connection['expires_at'] ? strtotime($connection['expires_at']) : 0;
        if ($expires - time() > 120) {
            return $connection['access_token'];
        }
        $yt = $this->creds['youtube'] ?? [];
        [$code, $body] = $this->request('POST', 'https://oauth2.googleapis.com/token', ['Content-Type: application/x-www-form-urlencoded'], http_build_query([
            'client_id' => $yt['client_id'] ?? '',
            'client_secret' => $yt['client_secret'] ?? '',
            'refresh_token' => $connection['refresh_token'],
            'grant_type' => 'refresh_token',
        ]));
        $data = json_decode($body, true);
        if ($code !== 200 || empty($data['access_token'])) {
            throw new Exception('YouTube: połączenie wygasło. Połącz konto ponownie.');
        }
        $this->storeToken($userId, 'youtube', $data['access_token'], null, time() + (int) ($data['expires_in'] ?? 3600));
        return $data['access_token'];
    }

    /** First line of the caption without hashtags, at most 95 characters. */
    public static function youtubeTitle($caption)
    {
        $title = self::firstLine($caption);
        $title = trim(preg_replace('/\s+/u', ' ', preg_replace('/#[^\s#]+/u', '', $title)));
        $title = str_replace(['<', '>'], '', $title);
        if ($title === '') {
            $title = 'Nowa rolka';
        }
        if (mb_strlen($title) > 95) {
            $title = rtrim(mb_substr($title, 0, 94)) . '…';
        }
        return $title;
    }

    private static function googleError($body, $code)
    {
        $data = json_decode((string) $body, true);
        $reason = $data['error']['errors'][0]['reason'] ?? '';
        if ($reason === 'quotaExceeded' || $reason === 'uploadLimitExceeded') {
            return 'dzienny limit wrzucania wyczerpany, spróbuję później.';
        }
        return $data['error']['message'] ?? ('HTTP ' . $code);
    }

    // ------------------------------------------------------------------
    // TikTok
    // ------------------------------------------------------------------

    private function tiktokMode()
    {
        $mode = $this->creds['tiktok']['post_mode'] ?? '';
        return in_array($mode, ['draft', 'direct'], true) ? $mode : '';
    }

    private function uploadTiktok($userId, $file, $caption)
    {
        $mode = $this->tiktokMode();
        if ($mode === '') {
            throw new Exception('TikTok: ustaw post_mode w social_credentials.php.');
        }
        $token = $this->tiktokToken($userId, $mode);
        $auth = ['Authorization: Bearer ' . $token, 'Content-Type: application/json; charset=UTF-8'];
        $size = filesize($file);

        // TikTok's rules: a chunk is 5-64 MB, the last one takes the remainder; a small file goes whole
        if ($size <= 2 * self::TIKTOK_CHUNK) {
            $chunk = $size;
            $count = 1;
        } else {
            $chunk = self::TIKTOK_CHUNK;
            $count = (int) floor($size / $chunk);
        }
        $payload = ['source_info' => ['source' => 'FILE_UPLOAD', 'video_size' => $size, 'chunk_size' => $chunk, 'total_chunk_count' => $count]];
        $note = 'W szkicach TikToka — otwórz aplikację i opublikuj.';
        $endpoint = '/v2/post/publish/inbox/video/init/';

        if ($mode === 'direct') {
            // what this account may do (an app before its audit can post only as private)
            [$code, $body] = $this->request('POST', self::TIKTOK_API . '/v2/post/publish/creator_info/query/', $auth, '{}');
            $info = json_decode($body, true);
            $options = $info['data']['privacy_level_options'] ?? [];
            if ($code !== 200 || !$options) {
                throw new Exception('TikTok: ' . self::tiktokError($info, $code));
            }
            $public = in_array('PUBLIC_TO_EVERYONE', $options, true);
            $payload['post_info'] = [
                'title' => mb_substr(trim($caption), 0, 2200),
                'privacy_level' => $public ? 'PUBLIC_TO_EVERYONE' : (in_array('SELF_ONLY', $options, true) ? 'SELF_ONLY' : $options[0]),
                'disable_duet' => !empty($info['data']['duet_disabled']),
                'disable_stitch' => !empty($info['data']['stitch_disabled']),
                'disable_comment' => !empty($info['data']['comment_disabled']),
            ];
            $note = $public ? null : 'Prywatny — aplikacja czeka na audyt TikToka.';
            $endpoint = '/v2/post/publish/video/init/';
        }

        [$code, $body] = $this->request('POST', self::TIKTOK_API . $endpoint, $auth, json_encode($payload, JSON_UNESCAPED_UNICODE), 30);
        $init = json_decode($body, true);
        if ($code !== 200 || empty($init['data']['upload_url'])) {
            throw new Exception('TikTok: ' . self::tiktokError($init, $code));
        }

        $fh = fopen($file, 'rb');
        try {
            for ($i = 0; $i < $count; $i++) {
                $first = $i * $chunk;
                $last = $i === $count - 1 ? $size - 1 : $first + $chunk - 1;
                $length = $last - $first + 1;
                fseek($fh, $first);
                $bytes = '';
                while (strlen($bytes) < $length && !feof($fh)) {
                    $bytes .= fread($fh, $length - strlen($bytes));
                }
                [$code, $body] = $this->request('PUT', $init['data']['upload_url'], [
                    'Content-Type: video/mp4',
                    'Content-Length: ' . $length,
                    "Content-Range: bytes {$first}-{$last}/{$size}",
                    'Expect:',
                ], $bytes, 300);
                unset($bytes);
                if ($code !== 201 && $code !== 206 && $code !== 200) {
                    throw new Exception('TikTok: wysyłka pliku przerwana (HTTP ' . $code . ').');
                }
            }
        } finally {
            fclose($fh);
        }

        return ['ref' => $init['data']['publish_id'] ?? null, 'note' => $note];
    }

    private function tiktokToken($userId, $mode)
    {
        $connection = $this->connections($userId)['tiktok'] ?? null;
        if (!$connection) {
            throw new Exception('TikTok nie jest połączony.');
        }
        if (strpos((string) $connection['scopes'], $mode === 'direct' ? 'video.publish' : 'video.upload') === false) {
            throw new Exception('TikTok: połącz konto ponownie, żeby pozwolić na wrzucanie filmów.');
        }
        $expires = $connection['expires_at'] ? strtotime($connection['expires_at']) : 0;
        if ($expires - time() > 120) {
            return $connection['access_token'];
        }
        $tt = $this->creds['tiktok'] ?? [];
        [$code, $body] = $this->request('POST', self::TIKTOK_API . '/v2/oauth/token/', ['Content-Type: application/x-www-form-urlencoded'], http_build_query([
            'client_key' => $tt['client_key'] ?? '',
            'client_secret' => $tt['client_secret'] ?? '',
            'grant_type' => 'refresh_token',
            'refresh_token' => (string) $connection['refresh_token'],
        ]));
        $data = json_decode($body, true);
        if ($code !== 200 || empty($data['access_token'])) {
            throw new Exception('TikTok: połączenie wygasło. Połącz konto ponownie.');
        }
        $this->storeToken($userId, 'tiktok', $data['access_token'], $data['refresh_token'] ?? null, time() + (int) ($data['expires_in'] ?? 86400));
        return $data['access_token'];
    }

    private static function tiktokError($data, $code)
    {
        $error = is_array($data) ? ($data['error'] ?? []) : [];
        $codeName = $error['code'] ?? '';
        if ($codeName === 'spam_risk_too_many_pending_share') {
            return 'za dużo nieopublikowanych szkiców — opublikuj lub usuń je w aplikacji.';
        }
        if ($codeName === 'unaudited_client_can_only_post_to_private_accounts') {
            return 'przed audytem TikTok wpuszcza filmy tylko na konto prywatne. Użyj trybu szkiców (post_mode = draft).';
        }
        return trim(($codeName && $codeName !== 'ok' ? $codeName . ': ' : '') . ($error['message'] ?? '')) ?: 'HTTP ' . $code;
    }

    // ------------------------------------------------------------------
    // Shared
    // ------------------------------------------------------------------

    private function connections($userId)
    {
        $stmt = $this->conn->prepare("SELECT provider, provider_user_id, access_token, refresh_token, expires_at, scopes FROM social_connections WHERE user_id = :uid");
        $stmt->execute(['uid' => $userId]);
        $out = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $out[$row['provider']] = $row;
        }
        return $out;
    }

    private function storeToken($userId, $provider, $accessToken, $refreshToken, $expiresAtTs)
    {
        $sql = "UPDATE social_connections SET access_token = :at, expires_at = :exp" . ($refreshToken ? ", refresh_token = :rt" : '') . " WHERE user_id = :uid AND provider = :provider";
        $params = ['at' => $accessToken, 'exp' => date('Y-m-d H:i:s', $expiresAtTs), 'uid' => $userId, 'provider' => $provider];
        if ($refreshToken) {
            $params['rt'] = $refreshToken;
        }
        $this->conn->prepare($sql)->execute($params);
    }

    private function publicUrl($target, $ref)
    {
        if (!$ref) {
            return null;
        }
        // TikTok gives only an internal publish id - nothing to link to
        return $target === 'youtube' ? 'https://youtube.com/shorts/' . rawurlencode($ref) : null;
    }

    public static function firstLine($text)
    {
        foreach (preg_split('/\R/u', (string) $text) as $line) {
            if (trim($line) !== '') {
                return trim($line);
            }
        }
        return '';
    }

    /** Returns [http code, body, headers (lowercase names)]. HTTPS only. */
    private function request($method, $url, array $headers = [], $body = null, $timeout = 20)
    {
        $responseHeaders = [];
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_TIMEOUT => $timeout,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_HEADERFUNCTION => function ($ch, $line) use (&$responseHeaders) {
                $parts = explode(':', $line, 2);
                if (count($parts) === 2) {
                    $responseHeaders[strtolower(trim($parts[0]))] = trim($parts[1]);
                }
                return strlen($line);
            },
        ]);
        if ($body !== null) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
        }
        $response = curl_exec($ch);
        $error = curl_error($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        if ($response === false) {
            throw new Exception('Brak połączenia (' . $error . ').');
        }
        return [$code, $response, $responseHeaders];
    }
}
