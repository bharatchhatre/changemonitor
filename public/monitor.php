<?php
require_once __DIR__ . '/../includes/config.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/storage.php';

Auth::requireAuth();
session_write_close();

$id = preg_replace('/[^a-zA-Z0-9_-]/', '', (string)($_GET['id'] ?? $_GET['slug'] ?? ''));
$monitors = Storage::getMonitors();
$monitor = $id !== '' ? ($monitors[$id] ?? null) : null;

if (!$monitor) {
    http_response_code(404);
    echo '<!DOCTYPE html><html><body style="background:#0b1329;color:#e2e8f0;font-family:sans-serif;padding:2rem;"><h2>Monitor not found</h2><p><a href="index.php" style="color:#3b82f6;">← Back to Dashboard</a></p></body></html>';
    exit;
}

$logFile = CM_HISTORY_DIR . '/' . $id . '/history.log';
$historyLog = file_exists($logFile) ? (string)file_get_contents($logFile) : '';
$entries = preg_split('/(?=^\[?\d{4}-\d{2}-\d{2}[T ]\d{2}:\d{2}:\d{2})/m', $historyLog) ?: [];
$notifEntries = array_reverse(array_values(array_filter($entries, fn($e) => strpos($e, '[NOTIFY_PREVIEW]') !== false || strpos($e, '[CHANGE_DETECTED]') !== false)));

$intervalMins = max(1, (int)($monitor['interval_mins'] ?? 15));
$lastCheckTs = !empty($monitor['last_check_at']) ? strtotime((string)$monitor['last_check_at']) : 0;
$nextCheckTs = $lastCheckTs > 0 ? ($lastCheckTs + ($intervalMins * 60)) : 0;

$stats = Storage::getStats();
$dailyStats = $stats['checks_by_date'] ?? [];
$recentDays = array_slice(array_keys($dailyStats), -14);
$maxDayChecks = 1;
foreach ($recentDays as $d) {
    $maxDayChecks = max($maxDayChecks, (int)($dailyStats[$d]['checks'] ?? 0));
}

$groupedNotifs = [];
foreach (array_slice($notifEntries, 0, 100) as $entry) {
    if (preg_match('/^\[?(\d{4}-\d{2}-\d{2}[T ]\d{2}:\d{2}:\d{2})/', $entry, $m)) {
        $ts = str_replace('T', ' ', $m[1]);
    } else {
        $ts = 'Unknown Time';
    }
    $groupedNotifs[$ts][] = trim($entry);
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="csrf-token" content="<?= htmlspecialchars(Auth::getCsrfToken()) ?>">
    <title><?= htmlspecialchars($monitor['name'] ?? $id) ?> — ChangeMonitor</title>
    <link rel="stylesheet" href="assets/css/style.css?v=<?= CM_VERSION ?>">
</head>
<body style="background: var(--bg-page, #0b1329); color: var(--text-primary, #e2e8f0); padding: 1.25rem; max-width: 1140px; margin: 0 auto;">
    <div style="display: flex; justify-content: space-between; align-items: flex-start; flex-wrap: wrap; gap: 0.75rem; margin-bottom: 1.25rem;">
        <div style="min-width: 240px; flex: 1;">
            <a href="index.php" style="color: var(--primary, #3b82f6); text-decoration: none; font-size: 0.85rem;">← Back to Dashboard</a>
            <?php
                $isActive = ($monitor['status'] ?? 'active') === 'active';
                $hasError = !empty($monitor['last_error']);
                $dotColor = !$isActive ? '#94a3b8' : ($hasError ? '#ef4444' : '#22c55e');
                $dotTitle = !$isActive ? 'Paused' : ($hasError ? 'Error' : 'Live & Healthy');
            ?>
            <h1 style="margin: 0.35rem 0 0; font-size: 1.45rem; display: flex; align-items: center; gap: 0.5rem;">
                <span title="<?= $dotTitle ?>" style="display: inline-block; width: 12px; height: 12px; border-radius: 50%; background: <?= $dotColor ?>; box-shadow: 0 0 8px <?= $dotColor ?>; flex-shrink: 0;"></span>
                <span><?= htmlspecialchars($monitor['name'] ?? $id) ?></span>
            </h1>
            <div style="font-size: 0.82rem; color: var(--text-muted); word-break: break-all; margin-top: 0.25rem;">
                Slug/ID: <code><?= htmlspecialchars($id) ?></code> &nbsp;|&nbsp;
                <a href="<?= htmlspecialchars($monitor['url'] ?? '#') ?>" target="_blank" rel="noopener" style="color: var(--primary);"><?= htmlspecialchars($monitor['url'] ?? '') ?></a>
            </div>
        </div>
        <div style="display: flex; gap: 0.5rem; flex-wrap: wrap;">
            <button type="button" class="btn btn-primary btn-sm" id="runSingleCheckBtn" style="min-height: 44px;">⚡ Run Check Now</button>
            <button type="button" class="btn btn-secondary btn-sm" id="toggleStatusBtn" style="min-height: 44px;">
                <?= $isActive ? '⏸️ Pause' : '▶ Resume' ?>
            </button>
            <a href="index.php?edit=<?= urlencode($id) ?>" class="btn btn-secondary btn-sm" style="min-height: 44px; display: inline-flex; align-items: center;">✏️ Edit</a>
            <button type="button" class="btn btn-danger btn-sm" id="deleteSingleBtn" style="min-height: 44px;">🗑️ Delete</button>
        </div>
    </div>

    <!-- Front Key Metrics & Live Timers -->
    <div style="display: grid; grid-template-columns: repeat(auto-fit, minmax(175px, 1fr)); gap: 0.75rem; margin-bottom: 1.25rem;">
        <div class="panel" style="padding: 0.85rem;">
            <div style="font-size: 0.75rem; color: var(--text-muted);">Status / Mode</div>
            <div style="font-weight: 600; margin-top: 0.25rem;"><?= htmlspecialchars(($monitor['status'] ?? 'active') . ' · ' . ($monitor['type'] ?? 'html_full')) ?></div>
            <div style="font-size: 0.75rem; color: var(--text-muted); margin-top: 0.2rem;">Notify: <?= htmlspecialchars($monitor['notify_mode'] ?? 'show_and_send') ?></div>
        </div>
        <div class="panel" style="padding: 0.85rem;">
            <div style="font-size: 0.75rem; color: var(--text-muted);">Checks / Changes</div>
            <div style="font-weight: 600; font-size: 1.1rem; margin-top: 0.25rem;"><?= (int)($monitor['check_count'] ?? 0) ?> / <?= (int)($monitor['change_count'] ?? 0) ?></div>
            <div style="font-size: 0.75rem; color: var(--text-muted); margin-top: 0.2rem;">HTTP <?= (int)($monitor['last_status_code'] ?? 0) ?: '—' ?></div>
        </div>
        <div class="panel" style="padding: 0.85rem;">
            <div style="font-size: 0.75rem; color: var(--text-muted);">Last Run</div>
            <div style="font-weight: 600; margin-top: 0.25rem;"><?= htmlspecialchars($monitor['last_check_at'] ?? 'Never') ?></div>
            <div id="lastRunAgo" style="font-size: 0.75rem; color: var(--text-muted); margin-top: 0.2rem;">—</div>
        </div>
        <div class="panel" style="padding: 0.85rem;">
            <div style="font-size: 0.75rem; color: var(--text-muted);">Next Scheduled Run</div>
            <div id="nextRunCountdown" style="font-weight: 600; margin-top: 0.25rem;">—</div>
            <div style="font-size: 0.75rem; color: var(--text-muted); margin-top: 0.2rem;">Every <?= $intervalMins ?>m</div>
        </div>
    </div>

    <!-- Analytics & Activity Graph -->
    <div class="panel" style="padding: 1rem; margin-bottom: 1.25rem;">
        <div style="font-size: 0.95rem; font-weight: 600; margin-bottom: 0.75rem;">📊 Recent Check & Change Activity (Last 14 Days)</div>
        <?php if (empty($recentDays)): ?>
            <div style="color: var(--text-muted); font-size: 0.85rem;">No analytics data recorded yet.</div>
        <?php else: ?>
            <div style="display: flex; align-items: flex-end; gap: 0.4rem; height: 110px; padding-top: 0.5rem; overflow-x: auto;">
                <?php foreach ($recentDays as $day):
                    $c = (int)($dailyStats[$day]['checks'] ?? 0);
                    $ch = (int)($dailyStats[$day]['changes'] ?? 0);
                    $h = max(8, (int)round(($c / $maxDayChecks) * 85));
                ?>
                    <div style="flex: 1; min-width: 28px; display: flex; flex-direction: column; align-items: center; gap: 0.25rem;" title="<?= htmlspecialchars("$day: $c checks, $ch changes") ?>">
                        <div style="width: 100%; max-width: 26px; height: <?= $h ?>px; background: <?= $ch > 0 ? '#f59e0b' : '#3b82f6' ?>; border-radius: 4px 4px 0 0;"></div>
                        <span style="font-size: 0.65rem; color: var(--text-muted);"><?= htmlspecialchars(substr($day, 5)) ?></span>
                    </div>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>
    </div>

    <!-- Collapsible Configuration Details -->
    <details class="panel" style="padding: 1rem; margin-bottom: 1.25rem;">
        <summary style="cursor: pointer; font-size: 1rem; font-weight: 600;">⚙️ Full Configuration & Extraction Details</summary>
        <div style="display: grid; grid-template-columns: repeat(auto-fit, minmax(240px, 1fr)); gap: 0.6rem; margin-top: 0.85rem; font-size: 0.85rem;">
            <div><strong>Method:</strong> <?= htmlspecialchars($monitor['method'] ?? 'GET') ?></div>
            <div><strong>Group:</strong> <?= htmlspecialchars($monitor['group'] ?? 'General') ?></div>
            <div><strong>Selector:</strong> <code><?= htmlspecialchars($monitor['selector'] ?? '—') ?></code></div>
            <div><strong>Ignore Selector:</strong> <code><?= htmlspecialchars($monitor['ignore_selector'] ?? '—') ?></code></div>
            <div><strong>JSON List Enabled:</strong> <?= !empty($monitor['json_list_enabled']) ? 'Yes' : 'No' ?></div>
            <div><strong>JSON List Path:</strong> <code><?= htmlspecialchars($monitor['json_list_path'] ?? 'schemeList (default)') ?></code></div>
            <div><strong>Item Key Field:</strong> <code><?= htmlspecialchars($monitor['json_item_key'] ?? 'schemeCode (default)') ?></code></div>
            <div><strong>Tracked Field:</strong> <code><?= htmlspecialchars($monitor['json_track_field'] ?? 'categoryCodesWithCount (default)') ?></code></div>
            <div><strong>Notify Fields:</strong> <code><?= htmlspecialchars($monitor['json_notify_fields'] ?? '—') ?></code></div>
            <div><strong>Downtime Alerts (1st Error &amp; Back Live):</strong> <?= !empty($monitor['notify_on_downtime']) ? 'Yes' : 'No' ?></div>
            <div><strong>WhatsApp on Change:</strong> <?= !empty($monitor['notify_whatsapp']) ? 'Yes' : 'No' ?></div>
            <div><strong>Last Error:</strong> <?= htmlspecialchars($monitor['last_error'] ?? 'None') ?></div>
        </div>
        <div style="margin-top: 1rem; padding-top: 0.85rem; border-top: 1px solid var(--border); display: flex; flex-wrap: wrap; gap: 1rem; align-items: center;">
            <label class="checkbox-label" style="min-height: 44px; display: inline-flex; align-items: center; gap: 0.4rem;">
                <input type="checkbox" id="quickNotifyChange" <?= !empty($monitor['notify_on_change'] ?? true) ? 'checked' : '' ?>>
                Notify on Change
            </label>
            <label class="checkbox-label" style="min-height: 44px; display: inline-flex; align-items: center; gap: 0.4rem;">
                <input type="checkbox" id="quickNotifyError" <?= !empty($monitor['notify_on_error'] ?? true) ? 'checked' : '' ?>>
                Notify on Error
            </label>
            <label class="checkbox-label" style="min-height: 44px; display: inline-flex; align-items: center; gap: 0.4rem;">
                <input type="checkbox" id="quickNotifyDowntime" <?= !empty($monitor['notify_on_downtime']) ? 'checked' : '' ?>>
                Notify on 1st Error &amp; Back Live
            </label>
            <label class="checkbox-label" style="min-height: 44px; display: inline-flex; align-items: center; gap: 0.4rem;">
                <input type="checkbox" id="quickNotifyWhatsapp" <?= !empty($monitor['notify_whatsapp']) ? 'checked' : '' ?>>
                💬 WhatsApp on Change
            </label>
            <button type="button" class="btn btn-primary btn-sm" id="saveQuickNotifBtn" style="min-height: 44px;">💾 Save Notification Settings</button>
        </div>
    </details>

    <!-- Collapsible Triggered Notifications -->
    <details class="panel" open style="padding: 1rem; margin-bottom: 1.25rem;">
        <summary style="cursor: pointer; font-size: 1rem; font-weight: 600;">🔔 Triggered Notifications (<?= count($notifEntries) ?>)</summary>
        <div style="display: flex; justify-content: flex-end; margin: 0.65rem 0;">
            <button type="button" class="btn btn-danger btn-sm" id="clearPageNotifsBtn" style="min-height: 36px;">🗑️ Clear Notifications</button>
        </div>
        <?php if (empty($groupedNotifs)): ?>
            <div style="color: var(--text-muted); font-size: 0.9rem;">No notifications recorded yet.</div>
        <?php else: ?>
            <div style="display: grid; gap: 0.65rem;">
                <?php $gIdx = 0; foreach ($groupedNotifs as $ts => $items): ?>
                    <details <?= $gIdx === 0 ? 'open' : '' ?> style="border: 1px solid var(--border-color); border-radius: 8px; padding: 0.65rem; background: rgba(15, 23, 42, 0.35);">
                        <summary style="cursor: pointer; display: flex; justify-content: space-between; align-items: center; font-size: 0.85rem; font-weight: 600;">
                            <span>📅 <?= htmlspecialchars($ts) ?></span>
                            <span class="badge badge-changed">🔔 <?= count($items) ?> notification<?= count($items) > 1 ? 's' : '' ?></span>
                        </summary>
                        <div style="display: grid; gap: 0.45rem; margin-top: 0.5rem;">
                            <?php foreach ($items as $item): ?>
                                <pre style="margin: 0; padding: 0.65rem; border-radius: 6px; border: 1px solid var(--border-color); background: var(--bg-code, #0b1329); font-size: 0.78rem; white-space: pre-wrap; word-break: break-word;"><?= htmlspecialchars($item) ?></pre>
                            <?php endforeach; ?>
                        </div>
                    </details>
                <?php $gIdx++; endforeach; ?>
            </div>
        <?php endif; ?>
    </details>

    <!-- Collapsible Latest Snapshot -->
    <details class="panel" style="padding: 1rem;">
        <summary style="cursor: pointer; font-size: 1rem; font-weight: 600;">📄 Latest Snapshot (<?= strlen((string)($monitor['last_snapshot'] ?? '')) ?> chars)</summary>
        <pre style="margin: 0.75rem 0 0; max-height: 420px; overflow: auto; padding: 0.75rem; border-radius: 8px; border: 1px solid var(--border-color); background: var(--bg-code, #0b1329); font-size: 0.78rem; white-space: pre-wrap; word-break: break-word;"><?= htmlspecialchars((string)($monitor['last_snapshot'] ?? 'No snapshot yet.')) ?></pre>
    </details>

    <script>
        const csrfToken = document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') || '';
        const monitorId = <?= json_encode($id) ?>;
        const lastCheckTs = <?= (int)$lastCheckTs ?>;
        const nextCheckTs = <?= (int)$nextCheckTs ?>;
        const currentStatus = <?= json_encode($monitor['status'] ?? 'active') ?>;

        function fmtDuration(sec) {
            const abs = Math.abs(sec);
            const m = Math.floor(abs / 60);
            const s = abs % 60;
            return m > 0 ? `${m}m ${s}s` : `${s}s`;
        }

        function updateTimers() {
            const now = Math.floor(Date.now() / 1000);
            const lastEl = document.getElementById('lastRunAgo');
            const nextEl = document.getElementById('nextRunCountdown');
            if (lastEl) lastEl.textContent = lastCheckTs > 0 ? `${fmtDuration(now - lastCheckTs)} ago` : 'Never';
            if (nextEl) {
                if (currentStatus !== 'active') {
                    nextEl.textContent = 'Paused';
                } else if (nextCheckTs <= 0) {
                    nextEl.textContent = 'Pending first run';
                } else if (nextCheckTs <= now) {
                    nextEl.textContent = 'Due now';
                } else {
                    nextEl.textContent = `in ${fmtDuration(nextCheckTs - now)}`;
                }
            }
        }
        updateTimers();
        setInterval(updateTimers, 1000);

        document.getElementById('runSingleCheckBtn')?.addEventListener('click', async function () {
            this.disabled = true;
            this.textContent = '⏳ Running...';
            try {
                await fetch('api.php?action=run_check', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json', 'X-CSRF-TOKEN': csrfToken },
                    body: JSON.stringify({ id: monitorId, csrf_token: csrfToken })
                });
                location.reload();
            } finally {
                this.disabled = false;
                this.textContent = '⚡ Run Check Now';
            }
        });

        document.getElementById('toggleStatusBtn')?.addEventListener('click', async function () {
            await fetch('api.php?action=toggle_monitor', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json', 'X-CSRF-TOKEN': csrfToken },
                body: JSON.stringify({ id: monitorId, csrf_token: csrfToken })
            });
            location.reload();
        });

        document.getElementById('clearPageNotifsBtn')?.addEventListener('click', async function () {
            if (!confirm('Clear all notifications for this monitor?')) return;
            await fetch('api.php?action=clear_history_notifications', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json', 'X-CSRF-TOKEN': csrfToken },
                body: JSON.stringify({ id: monitorId })
            });
            location.reload();
        });

        document.getElementById('saveQuickNotifBtn')?.addEventListener('click', async function () {
            const btn = this;
            btn.disabled = true;
            btn.textContent = 'Saving...';
            try {
                const res = await fetch('api.php?action=bulk_edit_monitors', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json', 'X-CSRF-TOKEN': csrfToken },
                    body: JSON.stringify({
                        ids: [monitorId],
                        csrf_token: csrfToken,
                        fields: {
                            notify_on_change: !!document.getElementById('quickNotifyChange')?.checked,
                            notify_on_error: !!document.getElementById('quickNotifyError')?.checked,
                            notify_on_downtime: !!document.getElementById('quickNotifyDowntime')?.checked,
                            notify_whatsapp: !!document.getElementById('quickNotifyWhatsapp')?.checked
                        }
                    })
                });
                const data = await res.json();
                if (!data.success) {
                    alert(data.error || 'Failed to save notification settings');
                } else {
                    location.reload();
                }
            } finally {
                btn.disabled = false;
                btn.textContent = '💾 Save Notification Settings';
            }
        });

        document.getElementById('deleteSingleBtn')?.addEventListener('click', async function () {
            if (!confirm('Move this monitor to Trash?')) return;
            await fetch('api.php?action=delete_monitor', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json', 'X-CSRF-TOKEN': csrfToken },
                body: JSON.stringify({ id: monitorId, csrf_token: csrfToken })
            });
            window.location.href = 'index.php';
        });
    </script>
</body>
</html>
