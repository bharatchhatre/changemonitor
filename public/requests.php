<?php
/**
 * WhatsApp Connector - Request & Response Admin Dashboard
 * Displays incoming requests with image preview and allows manual response submission.
 * Website Change Monitor
 */

declare(strict_types=1);

require_once __DIR__ . '/../includes/config.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/request_queue.php';

// Protect behind admin authentication
if (!Auth::check()) {
    if (isset($_GET['api']) || (isset($_GET['action']) && $_GET['action'] === 'view_image')) {
        http_response_code(401);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['success' => false, 'error' => 'Unauthorized']);
        exit;
    }
    header('Location: index.php');
    exit;
}
session_write_close();

// Serve raw request images
if (isset($_GET['action']) && $_GET['action'] === 'view_image') {
    $id = preg_replace('/[^a-zA-Z0-9_]/', '', $_GET['id'] ?? '');
    $imgPath = RequestQueue::getImagePath($id);
    if ($imgPath && file_exists($imgPath)) {
        header('Content-Type: image/png');
        header('Content-Length: ' . filesize($imgPath));
        header('Cache-Control: private, max-age=3600');
        readfile($imgPath);
        exit;
    }
    http_response_code(404);
    echo "Image not found";
    exit;
}

// Handle AJAX API calls from the request/response page
if (isset($_GET['api'])) {
    header('Content-Type: application/json; charset=utf-8');

    // 1. Submit manual response
    if ($_GET['api'] === 'submit_response' && $_SERVER['REQUEST_METHOD'] === 'POST') {
        $input = json_decode(file_get_contents('php://input'), true) ?: $_POST;
        $id = trim($input['id'] ?? '');
        $text = trim($input['response_text'] ?? '');

        if (empty($id) || empty($text)) {
            echo json_encode(['success' => false, 'error' => 'ID and response text are required']);
            exit;
        }

        $ok = RequestQueue::submitResponse($id, $text);
        echo json_encode(['success' => $ok]);
        exit;
    }

    // 2. Poll pending / active requests and settings
    if ($_GET['api'] === 'list') {
        $limit = isset($_GET['limit']) ? max(1, min(50, (int)$_GET['limit'])) : 3;
        $page = isset($_GET['page']) ? max(1, (int)$_GET['page']) : 1;
        $total = 0;
        $offset = ($page - 1) * $limit;
        $items = RequestQueue::listRequests($limit, $offset, $total);
        $totalPages = max(1, (int)ceil($total / $limit));
        $autoEnabled = RequestQueue::isAutoResponseEnabled();
        $autoWindow = RequestQueue::getAutoResponseWindow();
        $analytics = RequestQueue::getAnalytics();
        echo json_encode([
            'success' => true,
            'requests' => $items,
            'total' => $total,
            'page' => $page,
            'limit' => $limit,
            'total_pages' => $totalPages,
            'auto_response_enabled' => $autoEnabled,
            'auto_response_window' => $autoWindow,
            'analytics' => $analytics
        ]);
        exit;
    }

    // 3. Toggle auto response on/off
    if ($_GET['api'] === 'toggle_auto' && $_SERVER['REQUEST_METHOD'] === 'POST') {
        $input = json_decode(file_get_contents('php://input'), true) ?: $_POST;
        $enabled = !empty($input['enabled']);
        RequestQueue::setAutoResponseEnabled($enabled);
        echo json_encode(['success' => true, 'auto_response_enabled' => $enabled]);
        exit;
    }

    // 4. Set auto response window (min/max seconds)
    if ($_GET['api'] === 'set_window' && $_SERVER['REQUEST_METHOD'] === 'POST') {
        $input = json_decode(file_get_contents('php://input'), true) ?: $_POST;
        $min = isset($input['min']) && is_numeric($input['min']) ? (float)$input['min'] : 5.0;
        $max = isset($input['max']) && is_numeric($input['max']) ? (float)$input['max'] : 30.0;
        if ($min < 0 || $max < $min) {
            echo json_encode(['success' => false, 'error' => 'Invalid window range']);
            exit;
        }
        RequestQueue::setAutoResponseWindow($min, $max);
        echo json_encode(['success' => true, 'auto_response_window' => RequestQueue::getAutoResponseWindow()]);
        exit;
    }

    echo json_encode(['success' => false, 'error' => 'Unknown API action']);
    exit;
}

// Render Request/Response Dashboard View (default 3 most recent to keep initial load fast)
$displayLimit = 3;
$totalRequests = 0;
$requests = RequestQueue::listRequests($displayLimit, 0, $totalRequests);
$totalPages = max(1, (int)ceil($totalRequests / $displayLimit));
$autoResponseEnabled = RequestQueue::isAutoResponseEnabled();
$autoResponseWindow = RequestQueue::getAutoResponseWindow();
$analytics = RequestQueue::getAnalytics();
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Requests & Responses &bull; WhatsApp Connector</title>
    <link rel="stylesheet" href="assets/css/style.css?v=<?= CM_VERSION ?>">
    <style>
        :root {
            --bg-page: #0b1329;
            --bg-card: #152238;
            --bg-card-hover: #1c2d4a;
            --accent: #25d366;
            --accent-hover: #1ebd5a;
            --text-main: #f8fafc;
            --text-muted: #94a3b8;
            --border: #243553;
        }
        body {
            background: var(--bg-page);
            color: var(--text-main);
            font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, sans-serif;
            margin: 0;
            padding: 1.5rem;
        }
        .container {
            max-width: 1100px;
            margin: 0 auto;
        }
        .header {
            display: flex;
            align-items: center;
            justify-content: space-between;
            margin-bottom: 1.5rem;
            padding-bottom: 1rem;
            border-bottom: 1px solid var(--border);
        }
        .header h1 {
            font-size: 1.5rem;
            margin: 0;
            display: flex;
            align-items: center;
            gap: 0.6rem;
            color: #38bdf8;
        }
        .live-badge {
            display: inline-flex;
            align-items: center;
            gap: 0.4rem;
            background: rgba(37, 211, 102, 0.15);
            color: var(--accent);
            padding: 0.35rem 0.75rem;
            border-radius: 9999px;
            font-size: 0.8rem;
            font-weight: 600;
        }
        .pulse {
            width: 8px;
            height: 8px;
            background: var(--accent);
            border-radius: 50%;
            animation: pulse 1.5s infinite;
        }
        @keyframes pulse {
            0% { transform: scale(0.95); box-shadow: 0 0 0 0 rgba(37, 211, 102, 0.7); }
            70% { transform: scale(1); box-shadow: 0 0 0 6px rgba(37, 211, 102, 0); }
            100% { transform: scale(0.95); box-shadow: 0 0 0 0 rgba(37, 211, 102, 0); }
        }
        .req-grid {
            display: grid;
            grid-template-columns: repeat(auto-fill, minmax(340px, 1fr));
            gap: 1.25rem;
        }
        .req-card {
            background: var(--bg-card);
            border: 1px solid var(--border);
            border-radius: 10px;
            padding: 1.25rem;
            display: flex;
            flex-direction: column;
            gap: 1rem;
            transition: border-color 0.2s, background 0.2s;
        }
        .req-card.is-pending {
            border: 2px solid #eab308;
            background: #1a2215;
            box-shadow: 0 0 15px rgba(234, 179, 8, 0.15);
        }
        .req-card.is-answered {
            border-color: #10b981;
        }
        .req-card.is-fallback {
            border-color: #64748b;
            opacity: 0.85;
        }
        .img-container {
            background: #060b17;
            border: 1px solid var(--border);
            border-radius: 8px;
            padding: 0.75rem;
            text-align: center;
            min-height: 90px;
            display: flex;
            align-items: center;
            justify-content: center;
        }
        .img-container img {
            max-width: 100%;
            max-height: 140px;
            border-radius: 4px;
            object-fit: contain;
        }
        .status-pill {
            font-size: 0.75rem;
            font-weight: 600;
            text-transform: uppercase;
            padding: 0.2rem 0.5rem;
            border-radius: 4px;
        }
        .pill-pending { background: #ca8a04; color: white; }
        .pill-answered { background: #059669; color: white; }
        .pill-fallback { background: #475569; color: #cbd5e1; }
        .input-group {
            display: flex;
            gap: 0.5rem;
        }
        .input-text {
            flex: 1;
            background: #070d19;
            border: 1px solid var(--border);
            border-radius: 6px;
            color: white;
            padding: 0.6rem 0.75rem;
            font-size: 1rem;
            outline: none;
        }
        .input-text:focus {
            border-color: #38bdf8;
        }
        .btn-send {
            background: var(--accent);
            color: #000;
            font-weight: 700;
            border: none;
            padding: 0.6rem 1.1rem;
            border-radius: 6px;
            cursor: pointer;
            transition: background 0.15s;
        }
        .btn-send:hover {
            background: var(--accent-hover);
        }
        .timer-bar {
            height: 4px;
            background: #334155;
            border-radius: 2px;
            overflow: hidden;
            margin-top: 0.25rem;
        }
        .timer-fill {
            height: 100%;
            background: #eab308;
            transition: width 1s linear;
        }
        /* Toggle Switch */
        .switch-wrap {
            display: inline-flex;
            align-items: center;
            gap: 0.6rem;
            background: #101c30;
            padding: 0.4rem 0.85rem;
            border-radius: 8px;
            border: 1px solid var(--border);
            font-size: 0.85rem;
            user-select: none;
        }
        .toggle-switch {
            position: relative;
            display: inline-block;
            width: 44px;
            height: 24px;
            min-height: 24px;
        }
        .toggle-switch input {
            opacity: 0;
            width: 0;
            height: 0;
        }
        .toggle-slider {
            position: absolute;
            cursor: pointer;
            top: 0; left: 0; right: 0; bottom: 0;
            background-color: #334155;
            transition: .25s;
            border-radius: 24px;
        }
        .toggle-slider:before {
            position: absolute;
            content: "";
            height: 18px;
            width: 18px;
            left: 3px;
            bottom: 3px;
            background-color: white;
            transition: .25s;
            border-radius: 50%;
        }
        input:checked + .toggle-slider {
            background-color: var(--accent);
        }
        input:checked + .toggle-slider:before {
            transform: translateX(20px);
        }
    </style>
</head>
<body>
    <div class="container">
        <div class="header">
            <div>
                <h1>💬 WhatsApp Connector &bull; Requests</h1>
                <p style="color: var(--text-muted); font-size: 0.85rem; margin: 0.25rem 0 0 0;">
                    Incoming image requests appear here live. Type and send your response; if untouched within the window (<span id="windowSummary"><?= rtrim(rtrim(number_format($autoResponseWindow['min'], 1, '.', ''), '0'), '.') ?>s–<?= rtrim(rtrim(number_format($autoResponseWindow['max'], 1, '.', ''), '0'), '.') ?>s</span>), the automatic solver provides the answer.
                </p>
            </div>
            <div style="display: flex; align-items: center; gap: 0.75rem; flex-wrap: wrap;">
                <div class="switch-wrap" title="Auto response wait window in seconds (default 5s–30s)" style="gap: 0.4rem;">
                    <span style="font-weight: 600; color: #cbd5e1; font-size: 0.85rem;">Window:</span>
                    <input type="number" id="windowMinInput" min="0" step="0.5" value="<?= htmlspecialchars((string)$autoResponseWindow['min']) ?>" aria-label="Minimum auto response seconds" style="width: 60px; min-height: 44px; padding: 0.25rem 0.4rem; border-radius: 6px; border: 1px solid #334155; background: #0f172a; color: #f8fafc; font-size: 0.85rem; text-align: center;">
                    <span style="color: #94a3b8;">–</span>
                    <input type="number" id="windowMaxInput" min="0" step="0.5" value="<?= htmlspecialchars((string)$autoResponseWindow['max']) ?>" aria-label="Maximum auto response seconds" style="width: 60px; min-height: 44px; padding: 0.25rem 0.4rem; border-radius: 6px; border: 1px solid #334155; background: #0f172a; color: #f8fafc; font-size: 0.85rem; text-align: center;">
                    <span style="color: #94a3b8; font-size: 0.8rem;">s</span>
                    <button type="button" id="saveWindowBtn" onclick="saveAutoWindow()" style="min-height: 44px; padding: 0 0.75rem; border-radius: 6px; border: 1px solid #334155; background: #1e293b; color: #e2e8f0; font-size: 0.8rem; font-weight: 600; cursor: pointer;">Set</button>
                </div>
                <label class="switch-wrap" title="When ON, system automatically provides an answer if no human responds. When OFF, unanswered requests fail.">
                    <span style="font-weight: 600; color: #cbd5e1;">Auto Response:</span>
                    <label class="toggle-switch">
                        <input type="checkbox" id="autoResponseToggle" <?= $autoResponseEnabled ? 'checked' : '' ?> onchange="toggleAutoResponse(this.checked)">
                        <span class="toggle-slider"></span>
                    </label>
                    <span id="autoResponseLabel" style="font-weight: 700; color: <?= $autoResponseEnabled ? '#25d366' : '#94a3b8' ?>;">
                        <?= $autoResponseEnabled ? 'ON' : 'OFF' ?>
                    </span>
                </label>
                <div class="live-badge">
                    <span class="pulse"></span> Live Listening
                </div>
            </div>
        </div>

        <!-- Analytics & Counters -->
        <section id="analyticsSection" style="margin-bottom: 1.5rem;">
            <div style="display: grid; grid-template-columns: repeat(auto-fit, minmax(180px, 1fr)); gap: 0.75rem; margin-bottom: 0.75rem;">
                <div style="background: rgba(30, 41, 59, 0.7); border: 1px solid #334155; border-radius: 10px; padding: 0.85rem 1rem;">
                    <div style="font-size: 0.75rem; color: #94a3b8; text-transform: uppercase; letter-spacing: 0.04em;">This Hour</div>
                    <div id="statHourTotal" style="font-size: 1.6rem; font-weight: 700; color: #f8fafc; margin: 0.15rem 0;"><?= (int)$analytics['this_hour']['total'] ?></div>
                    <div id="statHourSub" style="font-size: 0.75rem; color: #94a3b8;">Manual: <span style="color:#25d366;"><?= (int)$analytics['this_hour']['manual'] ?></span> &bull; Auto: <span style="color:#f59e0b;"><?= (int)$analytics['this_hour']['auto'] ?></span></div>
                </div>
                <div style="background: rgba(30, 41, 59, 0.7); border: 1px solid #334155; border-radius: 10px; padding: 0.85rem 1rem;">
                    <div style="font-size: 0.75rem; color: #94a3b8; text-transform: uppercase; letter-spacing: 0.04em;">Today</div>
                    <div id="statDayTotal" style="font-size: 1.6rem; font-weight: 700; color: #f8fafc; margin: 0.15rem 0;"><?= (int)$analytics['today']['total'] ?></div>
                    <div id="statDaySub" style="font-size: 0.75rem; color: #94a3b8;">Manual: <span style="color:#25d366;"><?= (int)$analytics['today']['manual'] ?></span> &bull; Auto: <span style="color:#f59e0b;"><?= (int)$analytics['today']['auto'] ?></span></div>
                </div>
                <div style="background: rgba(30, 41, 59, 0.7); border: 1px solid #334155; border-radius: 10px; padding: 0.85rem 1rem;">
                    <div style="font-size: 0.75rem; color: #94a3b8; text-transform: uppercase; letter-spacing: 0.04em;">All-Time</div>
                    <div id="statAllTotal" style="font-size: 1.6rem; font-weight: 700; color: #f8fafc; margin: 0.15rem 0;"><?= (int)$analytics['total'] ?></div>
                    <div id="statAllSub" style="font-size: 0.75rem; color: #94a3b8;">Manual: <span style="color:#25d366;"><?= (int)$analytics['manual'] ?></span> &bull; Auto: <span style="color:#f59e0b;"><?= (int)$analytics['auto'] ?></span></div>
                </div>
            </div>
            <div style="display: grid; grid-template-columns: repeat(auto-fit, minmax(280px, 1fr)); gap: 0.75rem;">
                <div style="background: rgba(30, 41, 59, 0.7); border: 1px solid #334155; border-radius: 10px; padding: 0.85rem 1rem;">
                    <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 0.5rem;">
                        <span style="font-size: 0.8rem; font-weight: 600; color: #cbd5e1;">Last 24 Hours (Hourly)</span>
                        <span style="font-size: 0.7rem; color: #94a3b8;"><span style="color:#25d366;">&#9632;</span> Manual &nbsp; <span style="color:#f59e0b;">&#9632;</span> Auto</span>
                    </div>
                    <div id="hourlyChart" style="display: flex; align-items: flex-end; gap: 3px; height: 72px; padding-top: 4px;"></div>
                </div>
                <div style="background: rgba(30, 41, 59, 0.7); border: 1px solid #334155; border-radius: 10px; padding: 0.85rem 1rem;">
                    <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 0.5rem;">
                        <span style="font-size: 0.8rem; font-weight: 600; color: #cbd5e1;">Last 7 Days (Daily)</span>
                        <span style="font-size: 0.7rem; color: #94a3b8;"><span style="color:#25d366;">&#9632;</span> Manual &nbsp; <span style="color:#f59e0b;">&#9632;</span> Auto</span>
                    </div>
                    <div id="dailyChart" style="display: flex; align-items: flex-end; gap: 6px; height: 72px; padding-top: 4px;"></div>
                </div>
            </div>
        </section>

        <!-- OCR Endpoint API Docs -->
        <details style="margin-bottom: 1.5rem; background: rgba(30, 41, 59, 0.55); border: 1px solid #334155; border-radius: 10px; padding: 0.75rem 1rem;">
            <summary style="cursor: pointer; font-weight: 600; color: #cbd5e1; font-size: 0.9rem; min-height: 44px; display: flex; align-items: center;">
                📖 OCR Endpoint &amp; API Usage (sendwhatsapp.php)
            </summary>
            <div style="margin-top: 0.75rem; font-size: 0.85rem; color: #cbd5e1; line-height: 1.55;">
                <p style="margin: 0 0 0.5rem 0;">
                    <strong>How it works:</strong> Incoming images sent to <code>sendwhatsapp.php</code> are queued here for live manual response.
                    When <strong>Auto Response</strong> is <strong>ON</strong>, the endpoint waits a random duration within the configured window (default <code>5s–30s</code>) and falls back to the automatic OCR solver if unanswered.
                    When <strong>OFF</strong>, it waits until an operator submits a response here.
                </p>
                <p style="margin: 0 0 0.4rem 0;"><strong>Endpoint:</strong> <code>POST sendwhatsapp.php</code> (add <code>?format=text</code> for plain-text output instead of JSON)</p>
                <p style="margin: 0 0 0.4rem 0;"><strong>Accepted inputs:</strong> <code>multipart/form-data</code> (<code>image</code> or <code>file</code>), JSON <code>{"image": "&lt;base64&gt;"}</code>, or raw binary image body.</p>
                <pre style="margin: 0.5rem 0 0 0; padding: 0.75rem; background: #0f172a; border: 1px solid #1e293b; border-radius: 8px; overflow-x: auto; font-size: 0.78rem; color: #e2e8f0;">curl -X POST "https://bharatchhatre.com/changedetector/sendwhatsapp.php?format=text" \
  -F "image=@/path/to/image.png"</pre>
            </div>
        </details>

        <div class="req-grid" id="requestsGrid">
            <!-- Dynamically populated or rendered items -->
            <?php if (empty($requests)): ?>
                <div style="grid-column: 1 / -1; text-align: center; padding: 4rem 1rem; color: var(--text-muted);">
                    <div style="font-size: 2.5rem; margin-bottom: 0.5rem;">📥</div>
                    <div style="font-size: 1.1rem; font-weight: 600;">No requests received yet</div>
                    <p style="font-size: 0.85rem; margin-top: 0.25rem;">
                        Send an image to <code>sendwhatsapp.php</code> to see incoming requests pop up here in real time.
                    </p>
                </div>
            <?php else: ?>
                <?php foreach ($requests as $r): ?>
                    <div class="req-card is-<?= htmlspecialchars($r['status']) ?>" id="card-<?= htmlspecialchars($r['id']) ?>">
                        <div style="display: flex; justify-content: space-between; align-items: center;">
                            <span style="font-size: 0.75rem; color: var(--text-muted); font-family: monospace;">
                                <?= htmlspecialchars($r['id']) ?>
                            </span>
                            <span class="status-pill pill-<?= htmlspecialchars($r['status']) ?>">
                                <?= htmlspecialchars($r['status']) ?>
                            </span>
                        </div>

                        <div class="img-container">
                            <img src="requests.php?action=view_image&id=<?= urlencode($r['id']) ?>" alt="Request Image">
                        </div>

                        <div style="font-size: 0.8rem; color: var(--text-muted);">
                            Received: <?= htmlspecialchars($r['created_at']) ?>
                        </div>

                        <?php if ($r['status'] === 'pending'): ?>
                            <?php if ($autoResponseEnabled): ?>
                                <div class="timer-bar">
                                    <div class="timer-fill" id="timer-<?= htmlspecialchars($r['id']) ?>" style="width: 100%;"></div>
                                </div>
                            <?php else: ?>
                                <div style="font-size: 0.75rem; color: #38bdf8; display: flex; align-items: center; gap: 0.35rem; margin-top: 0.25rem;">
                                    <span>⏳ Waiting for manual response (No time limit)</span>
                                </div>
                            <?php endif; ?>
                            <div class="input-group">
                                <input type="text" class="input-text" id="input-<?= htmlspecialchars($r['id']) ?>" placeholder="Type response text..." autofocus>
                                <button class="btn-send" onclick="sendResponse('<?= htmlspecialchars($r['id']) ?>')">Send</button>
                            </div>
                        <?php else: ?>
                            <div style="background: rgba(0,0,0,0.3); border-radius: 6px; padding: 0.5rem 0.75rem; font-size: 0.95rem;">
                                <span style="font-size: 0.75rem; color: var(--text-muted); display: block;">Response (<?= htmlspecialchars($r['source'] ?? 'unknown') ?>):</span>
                                <strong style="color: <?= $r['source'] === 'manual' ? '#34d399' : '#94a3b8' ?>;">
                                    <?= htmlspecialchars($r['response_text'] ?? '') ?>
                                </strong>
                            </div>
                        <?php endif; ?>
                    </div>
                <?php endforeach; ?>
            <?php endif; ?>
        </div>
        <div id="paginationBar" style="display: flex; flex-wrap: wrap; align-items: center; justify-content: center; gap: 0.75rem; margin-top: 1.25rem;">
            <button type="button" id="prevPageBtn" onclick="goToPage(currentPage - 1)" <?= $totalPages <= 1 ? 'disabled' : '' ?> style="min-height: 44px; min-width: 44px; padding: 0.5rem 1rem; border-radius: 8px; border: 1px solid #334155; background: #1e293b; color: #e2e8f0; font-size: 0.85rem; font-weight: 600; cursor: pointer;">
                ← Prev
            </button>
            <span id="pageInfo" style="font-size: 0.85rem; color: #94a3b8; font-weight: 500;">
                Page 1 of <?= (int)$totalPages ?> (<?= (int)$totalRequests ?> total)
            </span>
            <button type="button" id="nextPageBtn" onclick="goToPage(currentPage + 1)" <?= $totalPages <= 1 ? 'disabled' : '' ?> style="min-height: 44px; min-width: 44px; padding: 0.5rem 1rem; border-radius: 8px; border: 1px solid #334155; background: #1e293b; color: #e2e8f0; font-size: 0.85rem; font-weight: 600; cursor: pointer;">
                Next →
            </button>
            <button type="button" id="toggleLimitBtn" onclick="toggleShowAll()" style="min-height: 44px; padding: 0.5rem 1.25rem; border-radius: 8px; border: 1px solid #334155; background: #1e293b; color: #e2e8f0; font-size: 0.85rem; font-weight: 600; cursor: pointer;">
                Show More (up to 50)
            </button>
        </div>
    </div>

    <script>
        let currentLimit = 3;
        let currentPage = 1;
        let totalPages = <?= (int)$totalPages ?>;
        let lastRenderSig = '';
        let currentWindow = <?= json_encode($autoResponseWindow) ?>;

        function updatePaginationUI(page, pages, total) {
            const prevBtn = document.getElementById('prevPageBtn');
            const nextBtn = document.getElementById('nextPageBtn');
            const info = document.getElementById('pageInfo');
            if (prevBtn) {
                prevBtn.disabled = page <= 1;
                prevBtn.style.opacity = page <= 1 ? '0.45' : '1';
                prevBtn.style.cursor = page <= 1 ? 'not-allowed' : 'pointer';
            }
            if (nextBtn) {
                nextBtn.disabled = page >= pages;
                nextBtn.style.opacity = page >= pages ? '0.45' : '1';
                nextBtn.style.cursor = page >= pages ? 'not-allowed' : 'pointer';
            }
            if (info) {
                info.textContent = `Page ${page} of ${pages} (${total} total)`;
            }
        }

        function goToPage(page) {
            const target = Math.max(1, Math.min(totalPages, page));
            if (target === currentPage) return;
            currentPage = target;
            lastRenderSig = '';
            refreshList();
        }

        function toggleShowAll() {
            currentLimit = currentLimit === 3 ? 50 : 3;
            currentPage = 1;
            const btn = document.getElementById('toggleLimitBtn');
            if (btn) {
                btn.textContent = currentLimit === 3 ? 'Show More (up to 50)' : 'Show Less (3)';
            }
            lastRenderSig = '';
            refreshList();
        }
        // Submit response manually
        async function sendResponse(id) {
            const input = document.getElementById('input-' + id);
            if (!input || !input.value.trim()) return;

            const text = input.value.trim();
            input.disabled = true;

            try {
                const res = await fetch('requests.php?api=submit_response', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify({ id: id, response_text: text })
                });
                const data = await res.json();
                if (data.success) {
                    refreshList();
                } else {
                    alert('Error: ' + (data.error || 'Failed to submit'));
                    input.disabled = false;
                }
            } catch (err) {
                alert('Network error: ' + err.message);
                input.disabled = false;
            }
        }

        // Toggle Auto Response
        async function toggleAutoResponse(enabled) {
            const label = document.getElementById('autoResponseLabel');
            if (label) {
                label.textContent = enabled ? 'ON' : 'OFF';
                label.style.color = enabled ? '#25d366' : '#94a3b8';
            }

            try {
                await fetch('requests.php?api=toggle_auto', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify({ enabled: enabled })
                });
            } catch (err) {
                console.error('Failed to toggle auto response:', err);
            }
        }

        // Save Auto Response Window
        async function saveAutoWindow() {
            const minInput = document.getElementById('windowMinInput');
            const maxInput = document.getElementById('windowMaxInput');
            const btn = document.getElementById('saveWindowBtn');
            const summary = document.getElementById('windowSummary');
            if (!minInput || !maxInput) return;

            const min = parseFloat(minInput.value);
            const max = parseFloat(maxInput.value);
            if (isNaN(min) || isNaN(max) || min < 0 || max < min) {
                alert('Please enter a valid window (0 <= min <= max).');
                return;
            }

            if (btn) btn.disabled = true;
            try {
                const res = await fetch('requests.php?api=set_window', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify({ min, max })
                });
                const data = await res.json();
                if (data.success && data.auto_response_window) {
                    currentWindow = data.auto_response_window;
                    minInput.value = data.auto_response_window.min;
                    maxInput.value = data.auto_response_window.max;
                    if (summary) {
                        summary.textContent = `${data.auto_response_window.min}s–${data.auto_response_window.max}s`;
                    }
                    if (btn) {
                        btn.textContent = 'Saved';
                        setTimeout(() => { btn.textContent = 'Set'; }, 1200);
                    }
                }
            } catch (err) {
                console.error('Failed to save auto response window:', err);
            } finally {
                if (btn) btn.disabled = false;
            }
        }

        // Poll list every 2.5 seconds (paused when tab is hidden)
        async function refreshList() {
            if (document.hidden) return;
            try {
                const res = await fetch(`requests.php?api=list&limit=${currentLimit}&page=${currentPage}`);
                if (res.status === 401) {
                    if (window._pollTimer) clearInterval(window._pollTimer);
                    window.location.href = 'index.php';
                    return;
                }
                const data = await res.json();
                if (data.success && data.requests) {
                    if (typeof data.total_pages === 'number') {
                        totalPages = Math.max(1, data.total_pages);
                        if (currentPage > totalPages) {
                            currentPage = totalPages;
                        }
                        updatePaginationUI(currentPage, totalPages, data.total ?? data.requests.length);
                    }
                    renderRequests(data.requests);
                    // Sync toggle if changed remotely
                    const toggle = document.getElementById('autoResponseToggle');
                    const label = document.getElementById('autoResponseLabel');
                    if (toggle && data.auto_response_enabled !== undefined) {
                        if (document.activeElement !== toggle) {
                            toggle.checked = data.auto_response_enabled;
                            if (label) {
                                label.textContent = data.auto_response_enabled ? 'ON' : 'OFF';
                                label.style.color = data.auto_response_enabled ? '#25d366' : '#94a3b8';
                            }
                        }
                    }
                    // Sync window if changed remotely
                    if (data.auto_response_window) {
                        currentWindow = data.auto_response_window;
                        const minInput = document.getElementById('windowMinInput');
                        const maxInput = document.getElementById('windowMaxInput');
                        const summary = document.getElementById('windowSummary');
                        if (minInput && document.activeElement !== minInput) {
                            minInput.value = data.auto_response_window.min;
                        }
                        if (maxInput && document.activeElement !== maxInput) {
                            maxInput.value = data.auto_response_window.max;
                        }
                        if (summary) {
                            summary.textContent = `${data.auto_response_window.min}s–${data.auto_response_window.max}s`;
                        }
                    }
                    if (data.analytics) {
                        renderAnalytics(data.analytics);
                    }
                }
            } catch (e) {}
        }

        function renderAnalytics(a) {
            if (!a) return;
            const setStat = (id, subId, obj) => {
                const el = document.getElementById(id);
                const sub = document.getElementById(subId);
                if (el) el.textContent = obj.total ?? 0;
                if (sub) sub.innerHTML = `Manual: <span style="color:#25d366;">${obj.manual ?? 0}</span> &bull; Auto: <span style="color:#f59e0b;">${obj.auto ?? 0}</span>`;
            };
            setStat('statHourTotal', 'statHourSub', a.this_hour || {});
            setStat('statDayTotal', 'statDaySub', a.today || {});
            setStat('statAllTotal', 'statAllSub', a);

            renderBarChart('hourlyChart', a.hourly_24h || [], true);
            renderBarChart('dailyChart', a.daily_7d || [], false);
        }

        function renderBarChart(containerId, buckets, compact) {
            const el = document.getElementById(containerId);
            if (!el || !buckets.length) return;
            const maxVal = Math.max(1, ...buckets.map(b => b.total || 0));
            el.innerHTML = buckets.map((b, idx) => {
                const total = b.total || 0;
                const manual = b.manual || 0;
                const auto = b.auto || 0;
                const other = Math.max(0, total - manual - auto);
                const hPct = Math.round((total / maxVal) * 100);
                const mPct = total > 0 ? Math.round((manual / total) * 100) : 0;
                const aPct = total > 0 ? Math.round((auto / total) * 100) : 0;
                const showLabel = !compact || idx % 6 === 0 || idx === buckets.length - 1;
                const title = `${b.label}: ${total} total (${manual} manual, ${auto} auto)`;
                return `<div title="${title}" style="flex: 1; min-width: 0; display: flex; flex-direction: column; align-items: center; height: 100%; justify-content: flex-end;">
                    <div style="width: 100%; height: ${Math.max(total > 0 ? 6 : 2, Math.round(hPct * 0.78))}%; background: #334155; border-radius: 3px 3px 0 0; overflow: hidden; display: flex; flex-direction: column-reverse;">
                        ${manual > 0 ? `<div style="height: ${mPct}%; background: #25d366;"></div>` : ''}
                        ${auto > 0 ? `<div style="height: ${aPct}%; background: #f59e0b;"></div>` : ''}
                        ${other > 0 ? `<div style="flex: 1; background: #64748b;"></div>` : ''}
                    </div>
                    <div style="font-size: 0.6rem; color: #64748b; margin-top: 2px; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; max-width: 100%;">${showLabel ? b.label : '&nbsp;'}</div>
                </div>`;
            }).join('');
        }

        // Initial chart render
        renderAnalytics(<?= json_encode($analytics) ?>);

        function renderRequests(items) {
            const grid = document.getElementById('requestsGrid');
            if (!grid) return;

            if (items.length === 0) {
                if (lastRenderSig === 'empty') return;
                lastRenderSig = 'empty';
                grid.innerHTML = `
                    <div style="grid-column: 1 / -1; text-align: center; padding: 4rem 1rem; color: var(--text-muted);">
                        <div style="font-size: 2.5rem; margin-bottom: 0.5rem;">📥</div>
                        <div style="font-size: 1.1rem; font-weight: 600;">No requests received yet</div>
                        <p style="font-size: 0.85rem; margin-top: 0.25rem;">
                            Send an image to <code>sendwhatsapp.php</code> to see incoming requests pop up here in real time.
                        </p>
                    </div>`;
                return;
            }

            const sig = items.map(r => `${r.id}:${r.status}:${r.source || ''}:${r.response_text || ''}`).join('|');
            if (sig === lastRenderSig) return;
            lastRenderSig = sig;

            // Keep focus if an input is being typed in
            const activeElementId = document.activeElement ? document.activeElement.id : null;
            const activeValue = document.activeElement && document.activeElement.tagName === 'INPUT' ? document.activeElement.value : '';

            // Sync toggle if changed remotely
            const toggle = document.getElementById('autoResponseToggle');
            const isAutoOn = toggle ? toggle.checked : true;

            let html = '';
            for (const r of items) {
                const isPending = r.status === 'pending';
                const pillClass = r.status === 'pending' ? 'pill-pending' : (r.status === 'answered' ? 'pill-answered' : 'pill-fallback');
                
                let actionHtml = '';
                if (isPending) {
                    const waitInfoHtml = isAutoOn
                        ? `<div class="timer-bar"><div class="timer-fill" style="width: 100%;"></div></div>
                           <div class="live-timer-row" data-ts="${r.timestamp || ''}" style="font-size: 0.75rem; color: #cbd5e1; display: flex; justify-content: space-between; margin-top: 0.25rem;">
                               <span class="live-elapsed">Elapsed: 0.0s</span>
                               <span class="live-eta" style="color: #f59e0b;">Auto-response: ...</span>
                           </div>`
                        : `<div class="live-timer-row" data-ts="${r.timestamp || ''}" style="font-size: 0.75rem; color: #38bdf8; display: flex; justify-content: space-between; margin-top: 0.25rem;">
                               <span class="live-elapsed">Elapsed: 0.0s</span>
                               <span>Manual only (no timeout)</span>
                           </div>`;

                    actionHtml = `
                        ${waitInfoHtml}
                        <div class="input-group">
                            <input type="text" class="input-text" id="input-${r.id}" placeholder="Type response text..." value="${activeElementId === 'input-' + r.id ? activeValue : ''}">
                            <button class="btn-send" onclick="sendResponse('${r.id}')">Send</button>
                        </div>`;
                } else {
                    const color = r.source === 'manual' ? '#34d399' : '#94a3b8';
                    actionHtml = `
                        <div style="background: rgba(0,0,0,0.3); border-radius: 6px; padding: 0.5rem 0.75rem; font-size: 0.95rem;">
                            <span style="font-size: 0.75rem; color: var(--text-muted); display: block;">Response (${r.source || 'auto'}):</span>
                            <strong style="color: ${color};">${escapeHtml(r.response_text || '')}</strong>
                        </div>`;
                }

                html += `
                    <div class="req-card is-${r.status}" id="card-${r.id}">
                        <div style="display: flex; justify-content: space-between; align-items: center;">
                            <span style="font-size: 0.75rem; color: var(--text-muted); font-family: monospace;">${r.id}</span>
                            <span class="status-pill ${pillClass}">${r.status}</span>
                        </div>
                        <div class="img-container">
                            <img src="requests.php?action=view_image&id=${encodeURIComponent(r.id)}" alt="Request Image" loading="lazy">
                        </div>
                        <div style="font-size: 0.8rem; color: var(--text-muted);">Received: ${r.created_at}</div>
                        ${actionHtml}
                    </div>`;
            }

            grid.innerHTML = html;

            // Restore focus
            if (activeElementId && document.getElementById(activeElementId)) {
                const el = document.getElementById(activeElementId);
                el.focus();
                el.selectionStart = el.selectionEnd = el.value.length;
            }
        }

        function escapeHtml(str) {
            return String(str).replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;');
        }

        window._pollTimer = setInterval(refreshList, 5000);

        function updateLiveTimers() {
            const nowSec = Date.now() / 1000;
            const rows = document.querySelectorAll('.live-timer-row[data-ts]');
            const minW = currentWindow && typeof currentWindow.min === 'number' ? currentWindow.min : 5;
            const maxW = currentWindow && typeof currentWindow.max === 'number' ? currentWindow.max : 30;
            for (const row of rows) {
                const ts = parseFloat(row.getAttribute('data-ts'));
                if (isNaN(ts) || ts <= 0) continue;
                const elapsed = Math.max(0, nowSec - ts);
                const elapsedEl = row.querySelector('.live-elapsed');
                if (elapsedEl) {
                    elapsedEl.textContent = `Elapsed: ${elapsed.toFixed(1)}s`;
                }
                const etaEl = row.querySelector('.live-eta');
                if (etaEl) {
                    const remMin = Math.max(0, minW - elapsed);
                    const remMax = Math.max(0, maxW - elapsed);
                    if (remMax <= 0) {
                        etaEl.textContent = 'Auto-response: resolving...';
                    } else if (remMin <= 0) {
                        etaEl.textContent = `Auto-response: ≤ ${remMax.toFixed(1)}s`;
                    } else {
                        etaEl.textContent = `Auto-response: ${remMin.toFixed(1)}s–${remMax.toFixed(1)}s`;
                    }
                }
            }
        }
        setInterval(updateLiveTimers, 200);
        updateLiveTimers();
    </script>
</body>
</html>
