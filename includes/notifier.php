<?php
/**
 * Notification Dispatcher (Gmail SMTP, Telegram, OpenWA)
 * Website Change Monitor
 */

declare(strict_types=1);

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/storage.php';
require_once __DIR__ . '/diff_formatter.php';

class Notifier {
    /**
     * Get base application URL for direct links
     */
    public static function getAppUrl(): string {
        $envUrl = cm_env('APP_URL', '');
        if (!empty($envUrl)) {
            return rtrim($envUrl, '/');
        }
        $settings = Storage::getSettings();
        if (!empty($settings['app_url'])) {
            return rtrim($settings['app_url'], '/');
        }
        if (php_sapi_name() === 'cli' || empty($_SERVER['HTTP_HOST'])) {
            return 'https://bharatchhatre.com/changedetector';
        }
        $scheme = ((!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || (!empty($_SERVER['HTTP_X_FORWARDED_PROTO']) && strtolower($_SERVER['HTTP_X_FORWARDED_PROTO']) === 'https')) ? 'https' : 'http';
        $host = $_SERVER['HTTP_HOST'];
        $script = $_SERVER['SCRIPT_NAME'] ?? '';
        $dir = rtrim(dirname($script), '/\\');
        if ($dir === '/public') {
            $dir = '';
        }
        return $scheme . '://' . $host . ($dir ? $dir : '');
    }

    /**
     * Build direct link URL to Detected Changes Explorer -> Change Comparison modal
     */
    public static function getChangeComparisonUrl(array $context): string {
        $baseUrl = self::getAppUrl();
        $changeId = $context['change_id'] ?? '';
        $monitorId = $context['monitor_id'] ?? ($context['monitor']['id'] ?? '');

        $query = ['route' => 'changes'];
        if (!empty($changeId)) {
            $query['change_id'] = $changeId;
        }
        if (!empty($monitorId)) {
            $query['monitor_id'] = $monitorId;
        }

        return $baseUrl . '/index.php?' . http_build_query($query);
    }

    /**
     * Dispatch notification across all configured channels
     *
     * @param string $subject Notification title/subject
     * @param string $message Plaintext/Markdown message body
     * @param array $context Additional details (monitor info, old_snapshot, new_snapshot, diff, error)
     * @return array [ 'channel_name' => [ 'success' => bool, 'error' => ?string ] ]
     */
    public static function dispatch(string $subject, string $message, array $context = []): array {
        $settings = Storage::getSettings();
        $results = [];

        $hasConfiguredChannel = false;

        // Compute contextual diff if old and new snapshots are present
        $diffData = $context['diff_data'] ?? null;
        if (!$diffData && isset($context['old_snapshot']) && isset($context['new_snapshot'])) {
            $type = $context['type'] ?? ($context['monitor']['type'] ?? 'html_full');
            $lineThreshold = (int)($settings['diff_big_change_threshold_lines'] ?? 30);
            $charThreshold = 2500;
            $diffData = DiffFormatter::computeContextualDiff(
                (string)$context['old_snapshot'],
                (string)$context['new_snapshot'],
                (string)$type,
                $lineThreshold,
                $charThreshold
            );
            $context['diff_data'] = $diffData;
        }

        $isBigChange = !empty($diffData['is_big_change']);
        $url = $context['url'] ?? '';

        // Generate snapshot HTML attachments whenever diffData exists
        $attachments = [];
        if (!empty($diffData)) {
            $monitorName = preg_replace('/[^a-zA-Z0-9_\-]/', '_', $context['monitor']['name'] ?? 'target');
            $ts = date('Ymd_His');
            $meta = [
                'name' => $context['monitor']['name'] ?? 'Target',
                'url' => $url,
                'timestamp' => date('Y-m-d H:i:s'),
            ];

            $oldHtml = DiffFormatter::generateStandaloneSnapshotHtml(
                (string)($context['old_snapshot'] ?? $diffData['old_text'] ?? ''),
                $diffData['items'] ?? [],
                'old',
                $meta
            );

            $newHtml = DiffFormatter::generateStandaloneSnapshotHtml(
                (string)($context['new_snapshot'] ?? $diffData['new_text'] ?? ''),
                $diffData['items'] ?? [],
                'new',
                $meta
            );

            $attachments = [
                [
                    'filename' => "previous_snapshot_{$monitorName}_{$ts}.html",
                    'content' => $oldHtml,
                    'mime_type' => 'text/html',
                    'caption' => '🔴 Previous Snapshot (Removed in Red)',
                ],
                [
                    'filename' => "new_snapshot_{$monitorName}_{$ts}.html",
                    'content' => $newHtml,
                    'mime_type' => 'text/html',
                    'caption' => '🟢 New Snapshot (Added in Green)',
                ],
            ];
            $context['attachments'] = $attachments;
        }

        // 1. Telegram
        if (!empty($settings['telegram_bot_token']) && !empty($settings['telegram_chat_id'])) {
            $hasConfiguredChannel = true;
            $results['telegram'] = self::sendTelegram($settings['telegram_bot_token'], $settings['telegram_chat_id'], $subject, $message, $context);
            if (!$results['telegram']['success']) {
                Storage::logAppEvent('ERROR', 'NOTIFIER', 'Telegram alert failed: ' . ($results['telegram']['error'] ?? 'Unknown error'), ['subject' => $subject]);
            } else {
                Storage::logAppEvent('INFO', 'NOTIFIER', 'Telegram alert delivered', ['subject' => $subject]);
            }
        }

        // 2. WhatsApp (goWA or OpenWA)
        // Requires both global setting notify_whatsapp_on_change AND monitor-level notify_whatsapp
        $globalWhatsappEnabled = !empty($settings['notify_whatsapp_on_change']);
        $monitorWhatsappEnabled = !empty($context['monitor']['notify_whatsapp']);
        $waUrl = !empty($settings['whatsapp_api_url']) ? $settings['whatsapp_api_url'] : ($settings['openwa_api_url'] ?? '');
        $waChatId = !empty($settings['whatsapp_chat_id']) ? $settings['whatsapp_chat_id'] : ($settings['openwa_chat_id'] ?? '');

        if ($globalWhatsappEnabled && $monitorWhatsappEnabled && !empty($waUrl) && !empty($waChatId)) {
            $hasConfiguredChannel = true;
            $results['whatsapp'] = self::sendWhatsApp($settings, $subject, $message, $context);
            if (!$results['whatsapp']['success']) {
                Storage::logAppEvent('ERROR', 'NOTIFIER', 'WhatsApp alert failed: ' . ($results['whatsapp']['error'] ?? 'Unknown error'), ['subject' => $subject]);
            } else {
                Storage::logAppEvent('INFO', 'NOTIFIER', 'WhatsApp alert delivered', ['subject' => $subject]);
            }
        }

        // 3. Gmail SMTP
        if (!empty($settings['gmail_smtp_user']) && !empty($settings['gmail_smtp_pass']) && !empty($settings['alert_email_to'])) {
            $hasConfiguredChannel = true;
            $results['email'] = self::sendGmailSmtp($settings, $subject, $message, $context);
            if (!$results['email']['success']) {
                Storage::logAppEvent('ERROR', 'NOTIFIER', 'Email alert failed: ' . ($results['email']['error'] ?? 'Unknown error'), ['subject' => $subject]);
            } else {
                Storage::logAppEvent('INFO', 'NOTIFIER', 'Email alert delivered', ['subject' => $subject]);
            }
        }

        if (!$hasConfiguredChannel) {
            Storage::logAppEvent('WARNING', 'NOTIFIER', 'Change detected but no notification channel is configured (Telegram, OpenWA, or Gmail SMTP are empty in Settings).', ['subject' => $subject]);
        }

        return $results;
    }

    /**
     * Send message via Telegram Bot API
     */
    public static function sendTelegram(string $botToken, string $chatId, string $subject, string $message, array $context = []): array {
        $url = "https://api.telegram.org/bot{$botToken}/sendMessage";
        $diffData = $context['diff_data'] ?? null;
        $isBigChange = !empty($diffData['is_big_change']);
        $targetUrl = $context['url'] ?? '';
        $comparisonUrl = self::getChangeComparisonUrl($context);

        if (!empty($diffData)) {
            // Inline contextual diff with red/green emoji highlights
            $text = DiffFormatter::formatTelegramText($subject, $message, $diffData, $targetUrl);
            if ($isBigChange) {
                $text .= "\n\n📦 *Large Change Volume:* Complete previous (red) and new (green) snapshot files are attached below.";
            }
        } else {
            $text = "🔔 *{$subject}*\n\n" . $message;
            if (!empty($context['diff'])) {
                $text .= "\n\n```diff\n" . substr($context['diff'], 0, 1000) . "\n```";
            }
            if (!empty($targetUrl)) {
                $text .= "\n🔗 Target: " . $targetUrl;
            }
        }

        if (!empty($comparisonUrl)) {
            $text .= "\n\n🔍 *View Comparison:* " . $comparisonUrl;
        }

        // Telegram Bot API hard limit is 4096 characters
        if (mb_strlen($text) > 4000) {
            $text = mb_substr($text, 0, 3950) . "\n\n... (truncated; see full diff/snapshots)";
        }

        $payload = [
            'chat_id' => $chatId,
            'text' => $text,
            'parse_mode' => 'Markdown',
            'disable_web_page_preview' => true,
        ];

        $ch = curl_init($url);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($payload));
        curl_setopt($ch, CURLOPT_HTTPHEADER, ['Content-Type: application/json']);
        curl_setopt($ch, CURLOPT_TIMEOUT, 15);
        $resp = curl_exec($ch);
        $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err = curl_error($ch);
        curl_close($ch);

        $data = json_decode((string)$resp, true);
        $success = ($code === 200 && !empty($data['ok']));

        // Fallback if markdown parsing fails: send the same formatted text without parse_mode
        if (!$success && $code === 400) {
            $plainText = str_replace(['*', '`', '_'], '', $text);
            if (mb_strlen($plainText) > 4000) {
                $plainText = mb_substr($plainText, 0, 3950) . "\n\n... (truncated; see full diff/snapshots)";
            }

            $ch2 = curl_init($url);
            curl_setopt($ch2, CURLOPT_RETURNTRANSFER, true);
            curl_setopt($ch2, CURLOPT_POST, true);
            curl_setopt($ch2, CURLOPT_POSTFIELDS, json_encode([
                'chat_id' => $chatId,
                'text' => $plainText,
                'disable_web_page_preview' => true,
            ]));
            curl_setopt($ch2, CURLOPT_HTTPHEADER, ['Content-Type: application/json']);
            curl_setopt($ch2, CURLOPT_TIMEOUT, 15);
            $resp2 = curl_exec($ch2);
            $code2 = curl_getinfo($ch2, CURLINFO_HTTP_CODE);
            curl_close($ch2);

            $data2 = json_decode((string)$resp2, true);
            if ($code2 === 200 && !empty($data2['ok'])) {
                $success = true;
            }
        }

        // Send document attachments if available
        if ($success && !empty($context['attachments'])) {
            foreach ($context['attachments'] as $att) {
                self::sendTelegramDocument($botToken, $chatId, $att['filename'], $att['content'], $att['caption'] ?? '');
            }
        }

        return [
            'success' => $success,
            'error' => $success ? null : ($data['description'] ?? $err ?? "HTTP $code Error"),
        ];
    }

    /**
     * Send document / file via Telegram Bot API
     */
    public static function sendTelegramDocument(string $botToken, string $chatId, string $filename, string $fileContent, string $caption = ''): array {
        $url = "https://api.telegram.org/bot{$botToken}/sendDocument";

        $tmpFile = tempnam(sys_get_temp_dir(), 'tg_doc_');
        file_put_contents($tmpFile, $fileContent);

        $postFields = [
            'chat_id' => $chatId,
            'caption' => $caption,
            'document' => new \CURLFile($tmpFile, 'text/html', $filename)
        ];

        $ch = curl_init($url);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, $postFields);
        curl_setopt($ch, CURLOPT_TIMEOUT, 25);
        $resp = curl_exec($ch);
        $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err = curl_error($ch);
        curl_close($ch);
        @unlink($tmpFile);

        $data = json_decode((string)$resp, true);
        $success = ($code === 200 && !empty($data['ok']));
        return [
            'success' => $success,
            'error' => $success ? null : ($data['description'] ?? $err ?? "HTTP $code Error"),
        ];
    }

    /**
     * Dispatch WhatsApp message to selected provider (goWA or OpenWA)
     */
    public static function sendWhatsApp(array $settings, string $subject, string $message, array $context = []): array {
        $provider = strtolower(trim((string)($settings['whatsapp_provider'] ?? 'gowa')));
        $apiUrl = trim((string)($settings['whatsapp_api_url'] ?? $settings['openwa_api_url'] ?? ''));
        $apiKey = trim((string)($settings['whatsapp_api_key'] ?? $settings['openwa_api_key'] ?? ''));
        $chatId = trim((string)($settings['whatsapp_chat_id'] ?? $settings['openwa_chat_id'] ?? ''));
        $deviceId = trim((string)($settings['whatsapp_device_id'] ?? ''));

        if ($provider === 'openwa') {
            return self::sendOpenWA($apiUrl, $apiKey, $chatId, $subject, $message, $context);
        }

        return self::sendGoWA($apiUrl, $apiKey, $chatId, $deviceId, $subject, $message, $context);
    }

    /**
     * Send message via goWA (aldinokemal/go-whatsapp-web-multidevice REST API)
     */
    public static function sendGoWA(string $apiUrl, string $apiKey, string $chatId, string $deviceId, string $subject, string $message, array $context = []): array {
        $endpoint = rtrim($apiUrl, '/') . '/send/message';
        if (str_contains($apiUrl, '/send/message') || str_contains($apiUrl, '/send-message')) {
            $endpoint = $apiUrl;
        }

        // Clean phone or group ID
        $cleanPhone = trim($chatId);
        // If it has @c.us strip it, if @g.us keep it
        if (str_ends_with($cleanPhone, '@c.us')) {
            $cleanPhone = substr($cleanPhone, 0, -5);
        }

        $diffData = $context['diff_data'] ?? null;
        $isBigChange = !empty($diffData['is_big_change']);
        $targetUrl = $context['url'] ?? '';
        $comparisonUrl = self::getChangeComparisonUrl($context);

        if (!empty($diffData)) {
            $fullMsg = DiffFormatter::formatWhatsAppText($subject, $message, $diffData, $targetUrl);
            if ($isBigChange) {
                $fullMsg .= "\n\n📦 *Large Change Volume:* Separate snapshot files sent below.";
            }
        } else {
            $fullMsg = "*[{$subject}]*\n\n" . $message;
            if (!empty($context['diff'])) {
                $fullMsg .= "\n\n*Diff Snippet:*\n" . substr($context['diff'], 0, 800);
            }
            if (!empty($targetUrl)) {
                $fullMsg .= "\n\nURL: " . $targetUrl;
            }
        }

        if (!empty($comparisonUrl)) {
            $fullMsg .= "\n\n🔍 *View Comparison:* " . $comparisonUrl;
        }

        $payload = [
            'phone' => $cleanPhone,
            'message' => $fullMsg,
        ];

        $headers = ['Content-Type: application/json'];
        if (!empty($deviceId)) {
            $headers[] = 'X-Device-Id: ' . $deviceId;
        }
        if (!empty($apiKey)) {
            if (str_contains($apiKey, ':')) {
                $headers[] = 'Authorization: Basic ' . base64_encode($apiKey);
            } else {
                $headers[] = 'Authorization: Bearer ' . $apiKey;
                $headers[] = 'api_key: ' . $apiKey;
            }
        }

        $ch = curl_init($endpoint);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($payload));
        curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
        curl_setopt($ch, CURLOPT_TIMEOUT, 15);
        $resp = curl_exec($ch);
        $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err = curl_error($ch);
        curl_close($ch);

        $success = ($code >= 200 && $code < 300);

        // Dispatch files if available and supported
        if ($success && !empty($context['attachments'])) {
            foreach ($context['attachments'] as $att) {
                self::sendGoWAFile($apiUrl, $apiKey, $cleanPhone, $deviceId, $att['filename'], $att['content'], $att['caption'] ?? '');
            }
        }

        return [
            'success' => $success,
            'error' => $success ? null : ($err ?: "HTTP $code from goWA: " . substr((string)$resp, 0, 100)),
        ];
    }

    /**
     * Send file/document via goWA (/send/file)
     */
    public static function sendGoWAFile(string $apiUrl, string $apiKey, string $phone, string $deviceId, string $filename, string $fileContent, string $caption = ''): array {
        $baseUrl = preg_replace('/(\/send\/message|\/send-message|\/send\/file)$/', '', rtrim($apiUrl, '/'));
        $endpoint = $baseUrl . '/send/file';

        $tmpFile = tempnam(sys_get_temp_dir(), 'cm_wa_');
        file_put_contents($tmpFile, $fileContent);

        $postFields = [
            'phone' => $phone,
            'caption' => $caption,
            'file' => new \CURLFile($tmpFile, 'text/html', $filename),
        ];

        $headers = [];
        if (!empty($deviceId)) {
            $headers[] = 'X-Device-Id: ' . $deviceId;
        }
        if (!empty($apiKey)) {
            if (str_contains($apiKey, ':')) {
                $headers[] = 'Authorization: Basic ' . base64_encode($apiKey);
            } else {
                $headers[] = 'Authorization: Bearer ' . $apiKey;
                $headers[] = 'api_key: ' . $apiKey;
            }
        }

        $ch = curl_init($endpoint);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, $postFields);
        if (!empty($headers)) {
            curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
        }
        curl_setopt($ch, CURLOPT_TIMEOUT, 25);
        $resp = curl_exec($ch);
        $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err = curl_error($ch);
        curl_close($ch);

        @unlink($tmpFile);

        $success = ($code >= 200 && $code < 300);
        return [
            'success' => $success,
            'error' => $success ? null : ($err ?: "HTTP $code from goWA file dispatch"),
        ];
    }

    /**
     * Send message via OpenWA (WhatsApp HTTP REST API)
     */
    public static function sendOpenWA(string $apiUrl, string $apiKey, string $chatId, string $subject, string $message, array $context = []): array {
        $endpoint = rtrim($apiUrl, '/') . '/sendText';
        if (str_contains($apiUrl, '/sendText') || str_contains($apiUrl, '/sendMessage')) {
            $endpoint = $apiUrl;
        }

        if (!str_contains($chatId, '@')) {
            $chatId .= '@c.us';
        }

        $diffData = $context['diff_data'] ?? null;
        $isBigChange = !empty($diffData['is_big_change']);
        $targetUrl = $context['url'] ?? '';
        $comparisonUrl = self::getChangeComparisonUrl($context);

        if (!empty($diffData)) {
            $fullMsg = DiffFormatter::formatWhatsAppText($subject, $message, $diffData, $targetUrl);
            if ($isBigChange) {
                $fullMsg .= "\n\n📦 *Large Change Volume:* Separate old & new snapshot files sent below.";
            }
        } else {
            $fullMsg = "*[{$subject}]*\n\n" . $message;
            if (!empty($context['diff'])) {
                $fullMsg .= "\n\n*Diff Snippet:*\n" . substr($context['diff'], 0, 800);
            }
            if (!empty($targetUrl)) {
                $fullMsg .= "\n\nURL: " . $targetUrl;
            }
        }

        if (!empty($comparisonUrl)) {
            $fullMsg .= "\n\n🔍 *View Comparison:* " . $comparisonUrl;
        }

        $payload = [
            'chatId' => $chatId,
            'to' => $chatId,
            'content' => $fullMsg,
            'message' => $fullMsg,
        ];

        $headers = ['Content-Type: application/json'];
        if (!empty($apiKey)) {
            $headers[] = 'api_key: ' . $apiKey;
            $headers[] = 'Authorization: Bearer ' . $apiKey;
        }

        $ch = curl_init($endpoint);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($payload));
        curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
        curl_setopt($ch, CURLOPT_TIMEOUT, 15);
        $resp = curl_exec($ch);
        $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err = curl_error($ch);
        curl_close($ch);

        $success = ($code >= 200 && $code < 300);

        // Dispatch files if available
        if ($success && !empty($context['attachments'])) {
            foreach ($context['attachments'] as $att) {
                self::sendOpenWAFile($apiUrl, $apiKey, $chatId, $att['filename'], $att['content'], $att['caption'] ?? '');
            }
        }

        return [
            'success' => $success,
            'error' => $success ? null : ($err ?: "HTTP $code from OpenWA: " . substr((string)$resp, 0, 100)),
        ];
    }

    /**
     * Send file via OpenWA
     */
    public static function sendOpenWAFile(string $apiUrl, string $apiKey, string $chatId, string $filename, string $fileContent, string $caption = ''): array {
        $baseUrl = preg_replace('/(\/sendText|\/sendMessage|\/sendFile)$/', '', rtrim($apiUrl, '/'));
        $endpoint = $baseUrl . '/sendFile';

        if (!str_contains($chatId, '@')) {
            $chatId .= '@c.us';
        }

        $base64 = base64_encode($fileContent);
        $dataUri = 'data:text/html;base64,' . $base64;

        $payload = [
            'chatId' => $chatId,
            'to' => $chatId,
            'file' => $dataUri,
            'filename' => $filename,
            'caption' => $caption,
        ];

        $headers = ['Content-Type: application/json'];
        if (!empty($apiKey)) {
            $headers[] = 'api_key: ' . $apiKey;
            $headers[] = 'Authorization: Bearer ' . $apiKey;
        }

        $ch = curl_init($endpoint);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($payload));
        curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
        curl_setopt($ch, CURLOPT_TIMEOUT, 25);
        $resp = curl_exec($ch);
        $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err = curl_error($ch);
        curl_close($ch);

        $success = ($code >= 200 && $code < 300);
        return [
            'success' => $success,
            'error' => $success ? null : ($err ?: "HTTP $code from OpenWA file dispatch"),
        ];
    }

    /**
     * Send email via Gmail SMTP using socket TLS handshake with multipart MIME attachments
     */
    public static function sendGmailSmtp(array $settings, string $subject, string $message, array $context = []): array {
        $host = $settings['gmail_smtp_host'] ?? 'smtp.gmail.com';
        $port = (int)($settings['gmail_smtp_port'] ?? 587);
        $user = $settings['gmail_smtp_user'] ?? '';
        $pass = str_replace(' ', '', $settings['gmail_smtp_pass'] ?? ''); // Remove spaces from Google App Password
        $to = $settings['alert_email_to'] ?? '';

        if (empty($user) || empty($pass) || empty($to)) {
            return ['success' => false, 'error' => 'Missing SMTP configuration or destination email.'];
        }

        $comparisonUrl = self::getChangeComparisonUrl($context);
        $diffData = $context['diff_data'] ?? null;
        $isBigChange = !empty($diffData['is_big_change']);
        $attachments = $context['attachments'] ?? [];

        $htmlBody = "<div style='font-family:-apple-system,BlinkMacSystemFont,\"Segoe UI\",Roboto,sans-serif; color:#1e293b; max-width:720px; margin:0 auto;'>";
        $htmlBody .= "<h2 style='color:#0f172a; border-bottom:2px solid #e2e8f0; padding-bottom:8px;'>" . htmlspecialchars($subject) . "</h2>";
        $htmlBody .= "<p style='font-size:14px; line-height:1.5; color:#334155;'>" . nl2br(htmlspecialchars($message)) . "</p>";

        if (!empty($context['url'])) {
            $htmlBody .= "<p style='font-size:13px;'><strong>Target URL:</strong> <a href='" . htmlspecialchars($context['url']) . "' style='color:#0284c7;'>" . htmlspecialchars($context['url']) . "</a></p>";
        }

        if (!empty($comparisonUrl)) {
            $htmlBody .= "<div style='margin:16px 0;'>";
            $htmlBody .= "<a href='" . htmlspecialchars($comparisonUrl) . "' target='_blank' style='display:inline-block; background:#0284c7; color:#ffffff; padding:10px 18px; border-radius:6px; text-decoration:none; font-weight:600; font-size:13px;'>🔍 Open Change Comparison in Website Explorer &rarr;</a>";
            $htmlBody .= "</div>";
        }

        if (!empty($diffData)) {
            $htmlBody .= "<h3>Detected Changes (Inline Diff)</h3>";
            $htmlBody .= DiffFormatter::formatHtmlInline($diffData);
            if ($isBigChange) {
                $htmlBody .= "<p style='font-size:12px; color:#64748b; font-style:italic;'>Note: Large volume of changes detected. Standalone HTML snapshots with complete additions/removals are attached.</p>";
            }
        } elseif (!empty($context['diff'])) {
            $htmlBody .= "<h3>Detected Change Diff</h3>";
            $htmlBody .= "<pre style='background:#f4f6f8; padding:12px; border-radius:6px; font-family:monospace; font-size:12px; border-left:4px solid #0284c7; overflow-x:auto;'>" . htmlspecialchars($context['diff']) . "</pre>";
        }

        $htmlBody .= "<hr style='border:none; border-top:1px solid #e2e8f0; margin-top:24px;'>";
        $htmlBody .= "<p style='font-size:11px; color:#94a3b8;'>Sent by Website Change Monitor</p>";
        $htmlBody .= "</div>";

        try {
            $socket = @fsockopen($host, $port, $errno, $errstr, 15);
            if (!$socket) {
                // Fallback to native PHP mail() if direct socket fails
                $headers = "MIME-Version: 1.0\r\nContent-type:text/html;charset=UTF-8\r\nFrom: <$user>\r\n";
                $mailSent = @mail($to, $subject, $htmlBody, $headers);
                return [
                    'success' => $mailSent,
                    'error' => $mailSent ? null : "Socket connection failed: $errstr ($errno) and mail() fallback failed",
                ];
            }

            stream_set_timeout($socket, 15);
            $response = fgets($socket, 515);

            $sendCmd = function($cmd) use ($socket) {
                fputs($socket, $cmd . "\r\n");
                $reply = '';
                while ($str = fgets($socket, 515)) {
                    $reply .= $str;
                    if (substr($str, 3, 1) === ' ') break;
                }
                return $reply;
            };

            $sendCmd("EHLO " . ($_SERVER['SERVER_NAME'] ?? 'localhost'));

            if ($port === 587) {
                $sendCmd("STARTTLS");
                $crypto = stream_socket_enable_crypto($socket, true, STREAM_CRYPTO_METHOD_TLS_CLIENT);
                if (!$crypto) {
                    fclose($socket);
                    return ['success' => false, 'error' => 'TLS encryption handshake failed'];
                }
                $sendCmd("EHLO " . ($_SERVER['SERVER_NAME'] ?? 'localhost'));
            }

            $authResp = $sendCmd("AUTH LOGIN");
            $userResp = $sendCmd(base64_encode($user));
            $passResp = $sendCmd(base64_encode($pass));

            if (!str_starts_with($passResp, '235')) {
                fclose($socket);
                return ['success' => false, 'error' => 'SMTP Authentication failed. Check your Gmail App Password. Response: ' . trim($passResp)];
            }

            $sendCmd("MAIL FROM: <$user>");
            $sendCmd("RCPT TO: <$to>");
            $sendCmd("DATA");

            $boundary = "==Multipart_Boundary_x" . md5((string)time() . uniqid()) . "x";
            $headers = "From: Change Monitor <$user>\r\n";
            $headers .= "To: <$to>\r\n";
            $headers .= "Subject: =?UTF-8?B?" . base64_encode($subject) . "?=\r\n";
            $headers .= "MIME-Version: 1.0\r\n";

            if (!empty($attachments)) {
                $headers .= "Content-Type: multipart/mixed; boundary=\"{$boundary}\"\r\n\r\n";

                $emailContent = $headers;
                // HTML body part
                $emailContent .= "--{$boundary}\r\n";
                $emailContent .= "Content-Type: text/html; charset=UTF-8\r\n";
                $emailContent .= "Content-Transfer-Encoding: 8bit\r\n\r\n";
                $emailContent .= $htmlBody . "\r\n\r\n";

                // Attachment parts
                foreach ($attachments as $att) {
                    $filename = $att['filename'];
                    $content = $att['content'];
                    $mime = $att['mime_type'] ?? 'text/html';
                    $base64 = chunk_split(base64_encode($content));

                    $emailContent .= "--{$boundary}\r\n";
                    $emailContent .= "Content-Type: {$mime}; name=\"{$filename}\"\r\n";
                    $emailContent .= "Content-Transfer-Encoding: base64\r\n";
                    $emailContent .= "Content-Disposition: attachment; filename=\"{$filename}\"\r\n\r\n";
                    $emailContent .= $base64 . "\r\n\r\n";
                }

                $emailContent .= "--{$boundary}--\r\n";
            } else {
                $headers .= "Content-Type: text/html; charset=UTF-8\r\n\r\n";
                $emailContent = $headers . $htmlBody . "\r\n";
            }

            $emailContent .= ".\r\n";
            fputs($socket, $emailContent);
            $dataResp = fgets($socket, 515);
            $sendCmd("QUIT");
            fclose($socket);

            $success = str_starts_with((string)$dataResp, '250');
            return [
                'success' => $success,
                'error' => $success ? null : 'SMTP Error: ' . trim((string)$dataResp),
            ];
        } catch (\Throwable $e) {
            return [
                'success' => false,
                'error' => $e->getMessage(),
            ];
        }
    }
}
