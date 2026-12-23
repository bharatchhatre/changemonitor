<?php
/**
 * Monitor Execution Engine & Runner
 * Website Change Monitor
 */

declare(strict_types=1);

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/storage.php';
require_once __DIR__ . '/fetcher.php';
require_once __DIR__ . '/extractor.php';
require_once __DIR__ . '/notifier.php';

class Engine {
    /**
     * Calculate active interval for a monitor based on peak/active hours
     */
    public static function getActiveIntervalMins(array $monitor): int {
        $baseInterval = (int)($monitor['interval_mins'] ?? 15);
        
        // If peak schedule is enabled for this monitor
        if (!empty($monitor['peak_schedule_enabled'])) {
            $currentHour = (int)date('G'); // 0-23 in configured app timezone
            $peakStart = (int)($monitor['peak_start_hour'] ?? 9);
            $peakEnd = (int)($monitor['peak_end_hour'] ?? 18);
            $peakInterval = max(1, (int)($monitor['peak_interval_mins'] ?? 5));
            $offPeakInterval = max(1, (int)($monitor['offpeak_interval_mins'] ?? 60));

            $isPeak = false;
            if ($peakStart <= $peakEnd) {
                // e.g. 9:00 to 18:00
                $isPeak = ($currentHour >= $peakStart && $currentHour < $peakEnd);
            } else {
                // Overnight e.g. 22:00 to 6:00
                $isPeak = ($currentHour >= $peakStart || $currentHour < $peakEnd);
            }

            return $isPeak ? $peakInterval : $offPeakInterval;
        }

        return max(1, $baseInterval);
    }

    /**
     * Execute a single monitor check
     *
     * @param string $monitorId
     * @param bool $forceCheck
     * @return array [ 'success' => bool, 'changed' => bool, 'error' => ?string, 'diff' => ?string, 'duration_ms' => float ]
     */
    public static function run(string $monitorId, bool $forceCheck = false): array {
        $monitor = Storage::getMonitor($monitorId);
        if (!$monitor) {
            return ['success' => false, 'changed' => false, 'error' => 'Monitor not found'];
        }

        // If not force check, verify dynamic interval
        if (!$forceCheck) {
            $effectiveInterval = self::getActiveIntervalMins($monitor);
            $lastCheck = !empty($monitor['last_check_at']) ? strtotime($monitor['last_check_at']) : 0;
            if (time() - $lastCheck < ($effectiveInterval * 60)) {
                return ['success' => true, 'changed' => false, 'skipped' => true, 'message' => "Interval not elapsed yet ({$effectiveInterval}m dynamic schedule)"];
            }
        }

        // Mark this monitor as actively running
        Storage::setRunningMonitor($monitorId);

        try {
            $url = $monitor['url'];
        $isTestMonitor = (($monitor['notify_mode'] ?? 'show_and_send') === 'show_only')
            || (strpos((string)$url, 'dummy.php?id=') !== false)
            || (stripos(trim((string)($monitor['name'] ?? '')), '[TEST]') === 0);
        $type = $monitor['type'] ?? 'html_full';
        $selector = $monitor['selector'] ?? '';
        $template = $monitor['browser_template'] ?? 'chrome_mac';
        $customHeaders = $monitor['custom_headers'] ?? '';
        $cookies = $monitor['cookies'] ?? '';
        $postData = $monitor['post_data'] ?? '';
        $method = $monitor['method'] ?? 'GET';
        $proxy = $monitor['proxy'] ?? '';

        // Perform HTTP Request (or read local dummy directly to avoid single-threaded localhost deadlock)
        if (preg_match('/dummy\.php\?id=([a-zA-Z0-9_-]+)/', (string)$url, $dummyMatch)) {
            $dummyData = Storage::getDummy($dummyMatch[1]);
            if ($dummyData) {
                $fetchResult = [
                    'success' => true,
                    'http_code' => 200,
                    'body' => (string)($dummyData['body'] ?? ''),
                    'headers' => ['content-type' => $dummyData['content_type'] ?? 'application/json'],
                    'duration_ms' => 1,
                    'error' => null,
                ];
            } else {
                $fetchResult = [
                    'success' => false,
                    'http_code' => 404,
                    'body' => '',
                    'headers' => [],
                    'duration_ms' => 1,
                    'error' => 'Dummy not found: ' . $dummyMatch[1],
                ];
            }
        } else {
            $fetchResult = Fetcher::request([
                'url' => $url,
                'method' => $method,
                'template' => $template,
                'custom_headers' => $customHeaders,
                'cookies' => $cookies,
                'post_data' => $postData,
                'proxy' => $proxy,
                'timeout' => (int)($monitor['timeout'] ?? 25),
                'follow_redirects' => !empty($monitor['follow_redirects'] ?? true),
                'simulate_delay' => !empty($monitor['simulate_delay'] ?? false),
            ]);
        }

        $httpCode = $fetchResult['http_code'];
        $durationMs = $fetchResult['duration_ms'];
        $now = date('c');

        $settings = Storage::getSettings();

        // Handle HTTP Fetch Error
        if (!$fetchResult['success']) {
            $wasDown = !empty($monitor['is_down']);
            $errorMsg = $fetchResult['error'] ?? "HTTP Request failed ($httpCode)";
            $monitor['last_check_at'] = $now;
            $monitor['last_status_code'] = $httpCode;
            $monitor['last_error'] = $errorMsg;
            $monitor['is_down'] = true;
            if (!$wasDown) {
                $monitor['down_since'] = $now;
            }
            $monitor['check_count'] = ($monitor['check_count'] ?? 0) + 1;
            Storage::saveMonitor($monitor);

            Storage::logHistory($monitorId, 'ERROR', "HTTP $httpCode - $errorMsg");
            if (!$isTestMonitor) {
                Storage::recordCheckStats($monitorId, false, false, $durationMs, $httpCode);
            }

            // Send error notification if enabled
            if (!empty($monitor['notify_on_downtime'])) {
                if (!$wasDown) {
                    $errBody = "Target went down [{$monitor['name']}]\nURL: {$url}\nStatus Code: {$httpCode}\nError: {$errorMsg}";
                    if (!empty($monitor['notes'])) {
                        $errBody .= "\n\nNotes: " . trim($monitor['notes']);
                    }
                    Notifier::dispatch(
                        "🔴 Monitor Down: {$monitor['name']}",
                        $errBody,
                        ['url' => $url, 'monitor' => $monitor]
                    );
                }
            } elseif (!empty($settings['notify_on_error']) && !empty($monitor['notify_on_error'])) {
                $errBody = "Failed to check target [{$monitor['name']}]\nURL: {$url}\nStatus Code: {$httpCode}\nError: {$errorMsg}";
                if (!empty($monitor['notes'])) {
                    $errBody .= "\n\nNotes: " . trim($monitor['notes']);
                }
                Notifier::dispatch(
                    "⚠️ Monitor Error: {$monitor['name']}",
                    $errBody,
                    [
                        'url' => $url,
                        'monitor_id' => $monitorId,
                        'monitor' => $monitor,
                    ]
                );
            }

            return [
                'success' => false,
                'changed' => false,
                'http_code' => $httpCode,
                'error' => $errorMsg,
                'duration_ms' => $durationMs,
            ];
        }

        // Perform Content Extraction
        $extractOptions = [
            'strip_tags' => !empty($monitor['strip_tags']),
            'trim_whitespace' => true,
            'ignore_selector' => (string)($monitor['ignore_selector'] ?? ''),
        ];
        $extractResult = Extractor::extract($fetchResult['body'], $type, $selector, $fetchResult['headers'], $extractOptions);

        if (!$extractResult['success']) {
            $wasDown = !empty($monitor['is_down']);
            $errorMsg = "Extraction Error: " . $extractResult['error'];
            $monitor['last_check_at'] = $now;
            $monitor['last_status_code'] = $httpCode;
            $monitor['last_error'] = $errorMsg;
            $monitor['is_down'] = true;
            if (!$wasDown) {
                $monitor['down_since'] = $now;
            }
            $monitor['check_count'] = ($monitor['check_count'] ?? 0) + 1;
            Storage::saveMonitor($monitor);

            Storage::logHistory($monitorId, 'EXTRACTION_ERROR', $errorMsg);
            if (!$isTestMonitor) {
                Storage::recordCheckStats($monitorId, false, false, $durationMs, $httpCode);
            }

            if (!empty($monitor['notify_on_downtime'])) {
                if (!$wasDown) {
                    $errBody = "Target extraction failed [{$monitor['name']}]\nURL: {$url}\nError: {$errorMsg}";
                    if (!empty($monitor['notes'])) {
                        $errBody .= "\n\nNotes: " . trim($monitor['notes']);
                    }
                    Notifier::dispatch(
                        "🔴 Monitor Down (Selector): {$monitor['name']}",
                        $errBody,
                        ['url' => $url, 'monitor' => $monitor]
                    );
                }
            } elseif (!empty($settings['notify_on_error']) && !empty($monitor['notify_on_error'])) {
                Notifier::dispatch(
                    "⚠️ Selector Error: {$monitor['name']}",
                    "Target extraction failed for [{$monitor['name']}]\nURL: {$url}\nError: {$errorMsg}",
                    ['url' => $url]
                );
            }

            return [
                'success' => false,
                'changed' => false,
                'http_code' => $httpCode,
                'error' => $errorMsg,
                'duration_ms' => $durationMs,
            ];
        }

        $newSnapshot = $extractResult['extracted'];
        $newHash = hash('sha256', $newSnapshot);
        $oldSnapshot = $monitor['last_snapshot'] ?? '';
        $oldHash = $monitor['last_hash'] ?? '';

        $isInitial = empty($oldHash);
        $hasChanged = !$isInitial && ($newHash !== $oldHash);

        $diff = null;
        if ($hasChanged) {
            $diffResult = Extractor::computeDiff($oldSnapshot, $newSnapshot);
            $diff = $diffResult['raw'];
        }

        $wasDown = !empty($monitor['is_down']);
        $downSince = $monitor['down_since'] ?? null;

        // Update Monitor State
        $monitor['last_check_at'] = $now;
        $monitor['last_status_code'] = $httpCode;
        $monitor['last_error'] = null;
        $monitor['is_down'] = false;
        $monitor['down_since'] = null;
        $monitor['check_count'] = ($monitor['check_count'] ?? 0) + 1;
        $monitor['last_snapshot'] = $newSnapshot;
        $monitor['last_hash'] = $newHash;

        if ($hasChanged) {
            $monitor['change_count'] = ($monitor['change_count'] ?? 0) + 1;
            $monitor['last_change_at'] = $now;
        }

        $isTestMonitor = (($monitor['notify_mode'] ?? 'show_and_send') === 'show_only')
            || (strpos((string)$url, 'dummy.php?id=') !== false);

        Storage::saveMonitor($monitor);
        $newSnapFile = Storage::saveSnapshot($monitorId, $newSnapshot, ($hasChanged || $isInitial));
        if (!$isTestMonitor) {
            Storage::recordCheckStats($monitorId, true, $hasChanged, $durationMs, $httpCode);
        }

        // Notify if monitor recovered from downtime
        if ($wasDown && !empty($monitor['notify_on_downtime'])) {
            Storage::logHistory($monitorId, 'RECOVERED', "Monitor is back live (HTTP $httpCode)");
            $downtimeStr = '';
            if (!empty($downSince)) {
                $secs = max(0, strtotime($now) - strtotime($downSince));
                $hrs = intdiv($secs, 3600);
                $mins = intdiv($secs % 3600, 60);
                $remSecs = $secs % 60;
                $parts = [];
                if ($hrs > 0) $parts[] = "{$hrs}h";
                if ($mins > 0) $parts[] = "{$mins}m";
                $parts[] = "{$remSecs}s";
                $downtimeStr = "\nDowntime: " . implode(' ', $parts);
            }
            $upBody = "Target is back live [{$monitor['name']}]\nURL: {$url}\nStatus Code: {$httpCode}{$downtimeStr}\nChecked At: " . date('Y-m-d H:i:s');
            if (!empty($monitor['notes'])) {
                $upBody .= "\n\nNotes: " . trim($monitor['notes']);
            }
            Notifier::dispatch(
                "🟢 Monitor Back Live: {$monitor['name']}",
                $upBody,
                ['url' => $url, 'monitor' => $monitor]
            );
        }

        // History Logging & Notifications
        if ($isInitial) {
            Storage::logHistory($monitorId, 'INITIALIZED', "Initial baseline snapshot captured (size: " . strlen($newSnapshot) . " chars)");
        } elseif ($hasChanged) {
            // Compute rich contextual diff
            require_once __DIR__ . '/diff_formatter.php';
            $threshold = (int)($settings['diff_big_change_threshold_lines'] ?? 30);
            $diffData = DiffFormatter::computeContextualDiff($oldSnapshot, $newSnapshot, $type, $threshold);

            // Save structured change event
            $changeEvent = !$isTestMonitor ? Storage::saveChangeEvent($monitorId, $oldSnapshot, $newSnapshot, $diffData, '', $newSnapFile) : ['id' => ''];

            Storage::logHistory($monitorId, 'CHANGE_DETECTED', "Change detected. New hash: " . substr($newHash, 0, 10), $diff);

            if (!empty($settings['notify_on_change']) && !empty($monitor['notify_on_change'] ?? true)) {
                $showOnly = (($monitor['notify_mode'] ?? 'show_and_send') === 'show_only');
                $schemeChanges = self::detectSchemeCategoryChanges($oldSnapshot, $newSnapshot, $monitor);
                if ($schemeChanges !== null && count($schemeChanges) > 0) {
                    foreach ($schemeChanges as $sc) {
                        $isNew = !empty($sc['is_new']);
                        $lines = [
                            $isNew
                                ? "🆕 Newly Added item on target: *{$monitor['name']}*"
                                : "Change detected on target: *{$monitor['name']}*"
                        ];
                        foreach ($sc['fields'] as $fieldName => $fieldVal) {
                            $formatted = is_array($fieldVal) ? implode(', ', $fieldVal) : (string)$fieldVal;
                            $lines[] = "{$fieldName}: {$formatted}";
                        }
                        if ($isNew) {
                            $lines[] = "Status: 🆕 Newly Added";
                        } else {
                            $oldVal = is_array($sc['old_value']) ? implode(', ', $sc['old_value']) : (string)($sc['old_value'] ?? 'N/A');
                            $lines[] = "Previous ({$sc['track_field']}): {$oldVal}";
                        }
                        $lines[] = "Checked At: " . date('Y-m-d H:i:s');
                        if (!empty($monitor['notes'])) {
                            $lines[] = "Notes: " . trim($monitor['notes']);
                        }
                        $msg = implode("\n", $lines);
                        $label = $sc['item_key_value'] ?? '';
                        $subject = ($isNew ? "🆕 Newly Added: " : "🚨 ") . "{$monitor['name']}" . ($label !== '' ? " - {$label}" : '');
                        if ($showOnly) {
                            Storage::logHistory($monitorId, 'NOTIFY_PREVIEW', "[Show Only] {$subject}\n{$msg}");
                        } else {
                            Notifier::dispatch(
                                $subject,
                                $msg,
                                [
                                    'url' => $url,
                                    'diff' => $diff,
                                    'old_snapshot' => $oldSnapshot,
                                    'new_snapshot' => $newSnapshot,
                                    'diff_data' => $diffData,
                                    'type' => $type,
                                    'monitor' => $monitor,
                                    'change_id' => $changeEvent['id'] ?? '',
                                    'monitor_id' => $monitorId,
                                ]
                            );
                        }
                    }
                } else {
                    $msg = "Change detected on target: *{$monitor['name']}*\nChecked At: " . date('Y-m-d H:i:s') . "\nExtraction Mode: {$type}";
                    if (!empty($monitor['notes'])) {
                        $msg .= "\nNotes: " . trim($monitor['notes']);
                    }
                    $subject = "🚨 Change Detected: {$monitor['name']}";
                    if ($showOnly) {
                        Storage::logHistory($monitorId, 'NOTIFY_PREVIEW', "[Show Only] {$subject}\n{$msg}");
                    } else {
                        Notifier::dispatch(
                            $subject,
                            $msg,
                            [
                                'url' => $url,
                                'diff' => $diff,
                                'old_snapshot' => $oldSnapshot,
                                'new_snapshot' => $newSnapshot,
                                'diff_data' => $diffData,
                                'type' => $type,
                                'monitor' => $monitor,
                                'change_id' => $changeEvent['id'] ?? '',
                                'monitor_id' => $monitorId,
                            ]
                        );
                    }
                }
            }
        } else {
            Storage::logHistory($monitorId, 'NO_CHANGE', "Check passed. Content identical (hash: " . substr($newHash, 0, 10) . ")");
        }

        Storage::clearRunningMonitor($monitorId);

        return [
            'success' => true,
            'changed' => $hasChanged,
            'is_initial' => $isInitial,
            'http_code' => $httpCode,
            'duration_ms' => $durationMs,
            'diff' => $diff,
            'snapshot_length' => strlen($newSnapshot),
            'extracted_preview' => substr($newSnapshot, 0, 500),
        ];
    } finally {
        Storage::clearRunningMonitor($monitorId);
    }
}

    /**
     * Run all active monitors sequentially
     */
    public static function runAll(bool $forceCheck = false): array {
        $monitors = Storage::getMonitors();
        $results = [];

        // Build list of active monitors due for check
        $queueIds = [];
        foreach ($monitors as $id => $mon) {
            if (($mon['status'] ?? 'active') !== 'active') {
                continue;
            }
            if (!$forceCheck) {
                $effectiveInterval = self::getActiveIntervalMins($mon);
                $lastCheck = !empty($mon['last_check_at']) ? strtotime($mon['last_check_at']) : 0;
                if (time() - $lastCheck < ($effectiveInterval * 60)) {
                    continue;
                }
            }
            $queueIds[] = (string)$id;
        }

        Storage::updateRuntimeQueue($queueIds);

        foreach ($queueIds as $id) {
            // Update remaining queue
            Storage::updateRuntimeQueue(array_values(array_diff($queueIds, array_keys($results))));
            $results[$id] = self::run($id, $forceCheck);
            // Small pause between targets to prevent shared host spikes
            usleep(200000);
        }

        Storage::updateRuntimeQueue([]);

        return $results;
    }

    /**
     * Resolve a dot-separated path (e.g. "data.schemeList") from a decoded JSON array.
     */
    private static function resolveJsonPath(array $data, string $path) {
        if ($path === '') return $data;
        $cur = $data;
        foreach (explode('.', $path) as $seg) {
            if (!is_array($cur) || !array_key_exists($seg, $cur)) {
                return null;
            }
            $cur = $cur[$seg];
        }
        return $cur;
    }

    /**
     * Detect per-item field changes in JSON list responses (configurable per monitor).
     *
     * @return array<int, array<string, mixed>>|null
     */
    private static function detectSchemeCategoryChanges(string $oldSnapshot, string $newSnapshot, array $monitor = []): ?array {
        if (array_key_exists('json_list_enabled', $monitor) && empty($monitor['json_list_enabled'])) {
            return null;
        }
        $oldData = json_decode($oldSnapshot, true);
        $newData = json_decode($newSnapshot, true);
        if (!is_array($oldData) || !is_array($newData)) {
            return null;
        }

        $listPath = trim((string)($monitor['json_list_path'] ?? ''));
        $itemKey = trim((string)($monitor['json_item_key'] ?? '')) ?: 'schemeCode';
        $trackField = trim((string)($monitor['json_track_field'] ?? '')) ?: 'categoryCodesWithCount';
        $notifyFieldsRaw = trim((string)($monitor['json_notify_fields'] ?? ''));
        $notifyFields = $notifyFieldsRaw !== ''
            ? array_values(array_filter(array_map('trim', explode(',', $notifyFieldsRaw))))
            : ['schemeCode', 'schemeName', $trackField];

        if ($listPath !== '') {
            $oldList = self::resolveJsonPath($oldData, $listPath);
            $newList = self::resolveJsonPath($newData, $listPath);
        } else {
            $oldList = $oldData['schemeList'] ?? (isset($oldData[0][$itemKey]) ? $oldData : null);
            $newList = $newData['schemeList'] ?? (isset($newData[0][$itemKey]) ? $newData : null);
        }

        if (!is_array($oldList) || !is_array($newList)) {
            return null;
        }

        $oldByCode = [];
        foreach ($oldList as $idx => $item) {
            if (!is_array($item)) continue;
            $code = (string)($item[$itemKey] ?? $item['key'] ?? $idx);
            $oldByCode[$code] = $item;
        }

        $changes = [];
        foreach ($newList as $idx => $item) {
            if (!is_array($item) || !array_key_exists($trackField, $item)) continue;
            $code = (string)($item[$itemKey] ?? $item['key'] ?? $idx);
            $oldVal = $oldByCode[$code][$trackField] ?? null;
            $newVal = $item[$trackField];

            if (json_encode($oldVal) !== json_encode($newVal)) {
                $fields = [];
                foreach ($notifyFields as $nf) {
                    if (array_key_exists($nf, $item)) {
                        $val = $item[$nf];
                        $fields[$nf] = is_string($val) ? trim($val) : $val;
                    }
                }
                $changes[] = [
                    'item_key_value' => $code,
                    'is_new' => !array_key_exists($code, $oldByCode),
                    'track_field' => $trackField,
                    'old_value' => $oldVal,
                    'new_value' => $newVal,
                    'fields' => $fields,
                ];
            }
        }

        return $changes;
    }
}
