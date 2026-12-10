<?php
/**
 * Request/Response Queue Manager for WhatsApp Connector
 * Supports human-in-the-loop manual review with automatic OCR fallback.
 */

declare(strict_types=1);

if (file_exists(__DIR__ . '/../includes/config.php')) {
    require_once __DIR__ . '/../includes/config.php';
}

class RequestQueue {
    private static function getStorageDir(): string {
        $dir = defined('CM_DATA_DIR') ? CM_DATA_DIR . '/whatsapp_queue' : __DIR__ . '/../data/whatsapp_queue';
        if (!is_dir($dir)) {
            @mkdir($dir, 0755, true);
        }
        return $dir;
    }

    /**
     * Create a pending request item
     */
    public static function createRequest(string $imageBytes, string $format = 'json'): array {
        $id = 'req_' . bin2hex(random_bytes(8));
        $now = microtime(true);
        $dir = self::getStorageDir();

        // Save image to disk for display in the admin UI
        $imageFilename = $id . '.png';
        $imagePath = $dir . '/' . $imageFilename;
        file_put_contents($imagePath, $imageBytes);

        $record = [
            'id' => $id,
            'created_at' => date('Y-m-d H:i:s'),
            'timestamp' => $now,
            'status' => 'pending', // pending, answered, fallback, expired
            'format' => $format,
            'image_file' => $imageFilename,
            'response_text' => null,
            'answered_at' => null,
            'source' => null // 'manual' or 'auto'
        ];

        file_put_contents($dir . '/' . $id . '.json', json_encode($record, JSON_PRETTY_PRINT));
        self::recordCounter('total');
        self::pruneExcess(50);
        return $record;
    }

    /**
     * Get a specific request record
     */
    public static function getRequest(string $id): ?array {
        $file = self::getStorageDir() . '/' . $id . '.json';
        if (!file_exists($file)) {
            return null;
        }
        $data = json_decode((string)file_get_contents($file), true);
        return is_array($data) ? $data : null;
    }

    /**
     * Provide a manual response to a pending request
     */
    public static function submitResponse(string $id, string $text): bool {
        $file = self::getStorageDir() . '/' . $id . '.json';
        if (!file_exists($file)) {
            return false;
        }

        $data = json_decode((string)file_get_contents($file), true);
        if (!$data) {
            return false;
        }

        $data['status'] = 'answered';
        $data['response_text'] = trim($text);
        $data['answered_at'] = date('Y-m-d H:i:s');
        $data['source'] = 'manual';

        $ok = (bool)file_put_contents($file, json_encode($data, JSON_PRETTY_PRINT));
        if ($ok) {
            self::recordCounter('manual');
        }
        return $ok;
    }

    /**
     * Mark request as resolved by automatic fallback
     */
    public static function markFallback(string $id, string $text): bool {
        $file = self::getStorageDir() . '/' . $id . '.json';
        if (!file_exists($file)) {
            return false;
        }

        $data = json_decode((string)file_get_contents($file), true);
        if (!$data) {
            return false;
        }

        $data['status'] = 'fallback';
        $data['response_text'] = trim($text);
        $data['answered_at'] = date('Y-m-d H:i:s');
        $data['source'] = 'auto';

        $ok = (bool)file_put_contents($file, json_encode($data, JSON_PRETTY_PRINT));
        if ($ok) {
            self::recordCounter('auto');
        }
        return $ok;
    }

    /**
     * List recent requests (sorted newest first)
     */
    public static function listRequests(int $limit = 30, int $offset = 0, ?int &$total = null): array {
        $dir = self::getStorageDir();
        self::pruneExcess(max(50, $offset + $limit));
        $files = glob($dir . '/req_*.json') ?: [];
        $items = [];

        foreach ($files as $file) {
            $data = json_decode((string)file_get_contents($file), true);
            if ($data && isset($data['id'])) {
                $items[] = $data;
            }
        }

        usort($items, function($a, $b) {
            return ($b['timestamp'] ?? 0) <=> ($a['timestamp'] ?? 0);
        });

        $total = count($items);
        return array_slice($items, max(0, $offset), $limit);
    }

    /**
     * Get image raw bytes or path for a request
     */
    public static function getImagePath(string $id): ?string {
        $path = self::getStorageDir() . '/' . $id . '.png';
        return file_exists($path) ? $path : null;
    }

    /**
     * Get auto response setting (defaults to true)
     */
    public static function isAutoResponseEnabled(): bool {
        $file = self::getStorageDir() . '/auto_response_setting.json';
        if (!file_exists($file)) {
            return true;
        }
        $data = json_decode((string)file_get_contents($file), true);
        return isset($data['enabled']) ? (bool)$data['enabled'] : true;
    }

    /**
     * Set auto response setting on/off (preserving window settings)
     */
    public static function setAutoResponseEnabled(bool $enabled): bool {
        $file = self::getStorageDir() . '/auto_response_setting.json';
        $data = file_exists($file) ? (json_decode((string)file_get_contents($file), true) ?: []) : [];
        $data['enabled'] = $enabled;
        $data['updated_at'] = date('Y-m-d H:i:s');
        return (bool)file_put_contents($file, json_encode($data, JSON_PRETTY_PRINT));
    }

    /**
     * Get auto response window in seconds (defaults to 5s - 30s)
     *
     * @return array{min: float, max: float}
     */
    public static function getAutoResponseWindow(): array {
        $file = self::getStorageDir() . '/auto_response_setting.json';
        $default = ['min' => 5.0, 'max' => 30.0];
        if (!file_exists($file)) {
            return $default;
        }
        $data = json_decode((string)file_get_contents($file), true);
        if (!is_array($data)) {
            return $default;
        }
        $min = isset($data['min_seconds']) && is_numeric($data['min_seconds']) ? (float)$data['min_seconds'] : $default['min'];
        $max = isset($data['max_seconds']) && is_numeric($data['max_seconds']) ? (float)$data['max_seconds'] : $default['max'];
        if ($min < 0) {
            $min = $default['min'];
        }
        if ($max < $min) {
            $max = $min;
        }
        return ['min' => $min, 'max' => $max];
    }

    /**
     * Set auto response window in seconds (preserving enabled state)
     */
    public static function setAutoResponseWindow(float $minSeconds, float $maxSeconds): bool {
        $minSeconds = max(0.0, $minSeconds);
        $maxSeconds = max($minSeconds, $maxSeconds);
        $file = self::getStorageDir() . '/auto_response_setting.json';
        $data = file_exists($file) ? (json_decode((string)file_get_contents($file), true) ?: []) : [];
        if (!isset($data['enabled'])) {
            $data['enabled'] = true;
        }
        $data['min_seconds'] = $minSeconds;
        $data['max_seconds'] = $maxSeconds;
        $data['updated_at'] = date('Y-m-d H:i:s');
        return (bool)file_put_contents($file, json_encode($data, JSON_PRETTY_PRINT));
    }

    /**
     * Clean up old requests older than 24 hours
     */
    public static function cleanupOld(int $maxAgeSeconds = 86400): void {
        $dir = self::getStorageDir();
        $now = time();
        foreach (glob($dir . '/req_*.*') ?: [] as $file) {
            if ($now - filemtime($file) > $maxAgeSeconds) {
                @unlink($file);
            }
        }
    }

    /**
     * Keep only the newest $keepLimit requests (both .json and .png) on disk
     */
    public static function pruneExcess(int $keepLimit = 50): void {
        if ($keepLimit < 1) {
            return;
        }
        $dir = self::getStorageDir();
        $files = glob($dir . '/req_*.json') ?: [];
        if (count($files) <= $keepLimit) {
            return;
        }
        usort($files, static function (string $a, string $b): int {
            return (@filemtime($b) ?: 0) <=> (@filemtime($a) ?: 0);
        });
        foreach (array_slice($files, $keepLimit) as $oldJson) {
            @unlink($oldJson);
            $png = substr($oldJson, 0, -5) . '.png';
            if (file_exists($png)) {
                @unlink($png);
            }
        }
    }

    /**
     * Increment persistent all-time, daily, and hourly counters
     */
    private static function recordCounter(string $type): void {
        if (!in_array($type, ['total', 'manual', 'auto'], true)) {
            return;
        }
        $file = self::getStorageDir() . '/analytics.json';
        $fp = @fopen($file, 'c+');
        if (!$fp) {
            return;
        }
        if (flock($fp, LOCK_EX)) {
            $raw = stream_get_contents($fp);
            $data = $raw ? json_decode($raw, true) : null;
            if (!is_array($data)) {
                $data = ['total' => 0, 'manual' => 0, 'auto' => 0, 'daily' => [], 'hourly' => []];
            }

            $dayKey = date('Y-m-d');
            $hourKey = date('Y-m-d H');

            $data[$type] = ($data[$type] ?? 0) + 1;

            if (!isset($data['daily'][$dayKey])) {
                $data['daily'][$dayKey] = ['total' => 0, 'manual' => 0, 'auto' => 0];
            }
            $data['daily'][$dayKey][$type] = ($data['daily'][$dayKey][$type] ?? 0) + 1;

            if (!isset($data['hourly'][$hourKey])) {
                $data['hourly'][$hourKey] = ['total' => 0, 'manual' => 0, 'auto' => 0];
            }
            $data['hourly'][$hourKey][$type] = ($data['hourly'][$hourKey][$type] ?? 0) + 1;

            // Prune old buckets (keep 30 days daily, 7 days hourly)
            if (count($data['daily']) > 30) {
                ksort($data['daily']);
                $data['daily'] = array_slice($data['daily'], -30, null, true);
            }
            if (count($data['hourly']) > 168) {
                ksort($data['hourly']);
                $data['hourly'] = array_slice($data['hourly'], -168, null, true);
            }

            ftruncate($fp, 0);
            rewind($fp);
            fwrite($fp, json_encode($data, JSON_PRETTY_PRINT));
            fflush($fp);
            flock($fp, LOCK_UN);
        }
        fclose($fp);
    }

    /**
     * Get aggregated analytics: all-time, today, this hour, last 24h, last 7d
     */
    public static function getAnalytics(): array {
        $file = self::getStorageDir() . '/analytics.json';
        $data = file_exists($file) ? (json_decode((string)file_get_contents($file), true) ?: []) : [];

        $empty = ['total' => 0, 'manual' => 0, 'auto' => 0];
        $dayKey = date('Y-m-d');
        $hourKey = date('Y-m-d H');

        $hourly24h = [];
        for ($i = 23; $i >= 0; $i--) {
            $ts = strtotime("-{$i} hours");
            $k = date('Y-m-d H', $ts);
            $b = $data['hourly'][$k] ?? $empty;
            $hourly24h[] = [
                'label' => date('H:00', $ts),
                'total' => (int)($b['total'] ?? 0),
                'manual' => (int)($b['manual'] ?? 0),
                'auto' => (int)($b['auto'] ?? 0),
            ];
        }

        $daily7d = [];
        for ($i = 6; $i >= 0; $i--) {
            $ts = strtotime("-{$i} days");
            $k = date('Y-m-d', $ts);
            $b = $data['daily'][$k] ?? $empty;
            $daily7d[] = [
                'label' => date('M j', $ts),
                'total' => (int)($b['total'] ?? 0),
                'manual' => (int)($b['manual'] ?? 0),
                'auto' => (int)($b['auto'] ?? 0),
            ];
        }

        return [
            'total' => (int)($data['total'] ?? 0),
            'manual' => (int)($data['manual'] ?? 0),
            'auto' => (int)($data['auto'] ?? 0),
            'today' => [
                'total' => (int)($data['daily'][$dayKey]['total'] ?? 0),
                'manual' => (int)($data['daily'][$dayKey]['manual'] ?? 0),
                'auto' => (int)($data['daily'][$dayKey]['auto'] ?? 0),
            ],
            'this_hour' => [
                'total' => (int)($data['hourly'][$hourKey]['total'] ?? 0),
                'manual' => (int)($data['hourly'][$hourKey]['manual'] ?? 0),
                'auto' => (int)($data['hourly'][$hourKey]['auto'] ?? 0),
            ],
            'hourly_24h' => $hourly24h,
            'daily_7d' => $daily7d,
        ];
    }
}
