for # Changelog

All notable changes to this project will be documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.0.0/).

## [2026-12-16]
### Added
- **Archive Error Logs**: Added `Storage::archiveLogsByIds()`, `archive_logs` API action, `logArchiveSelect` filter (`Active Only` / `Archived Only` / `All Logs`), and `Archive Selected` / `Unarchive Selected` button in Server Error & System Logs.
- **Downtime & Recovery Alerts (`notify_on_downtime`)**: Added per-monitor, bulk add, and bulk edit option (`Notify on 1st Error & Back Live`) in `engine.php`, `storage.php`, `api.php`, `index.php`, and `app.js` to send a single alert on the 1st error, suppress repeated error alerts while down, and notify when the target comes back live (with downtime duration) while still notifying on content changes as usual.

## [2026-12-10]
### Added
- **Dummy Response Data & Show-Only Notification Mode**: Added `🧪 Dummy Data` tab (`index.php`, `app.js`, `api.php`, `storage.php`, `dummy.php`) to create/edit/delete mock responses and launch test monitors, plus `Save as Dummy Set` and `Notification Delivery Mode` (`Show & Send` vs `Show Only (Test / Dry Run)`) in `engine.php`.
- **Collapsible Per-Item JSON List Tracking UI**: Added enable/disable toggle (default disabled), `🎯 Pick from Live JSON` auto-detector, and a side-by-side live notification preview in `index.php`, `app.js`, `api.php`, and `engine.php`.
- **System Logs Pagination**: Added client-side pagination (`20` / `50` / `100` / `All` per page, `← Prev`, `Page X of Y`, `Next →`) to Server Error & System Logs in `index.php` and `app.js`.
- **System Logs Detail Modal**: Made log rows in Server Error & System Logs clickable to open a detail modal showing the full message, formatted context payload, and resolved monitor details (name, URL, group, mode, status, last error).
- **Configurable Per-Item JSON List Tracking**: Added `json_list_path`, `json_item_key`, `json_track_field`, and `json_notify_fields` per-monitor settings in `index.php`, `app.js`, `api.php`, and `engine.php` so each monitor can customize which JSON array, item key, tracked field, and notification fields are used.
- **Per-Scheme `categoryCodesWithCount` Notifications**: Added `Engine::detectSchemeCategoryChanges()` in `engine.php` to dispatch individual notifications with `schemeCode`, `schemeName`, and `categoryCodesWithCount` for each changed scheme in `schemeList` JSON responses.
- **Monitored Targets Search & `Cmd+K` Command Palette**: Added live search input for Monitored Targets and a `Cmd+K` / `Ctrl+K` command palette in `index.php` and `app.js` for quick target search, tab navigation, and actions.
- **Monitored Targets Pagination**: Added client-side pagination (`10` / `25` / `50` / `All` per page, `← Prev`, `Page X of Y`, `Next →`) to Monitored Targets in `index.php` and `app.js`.
- **Request Pagination**: Added `offset`/`total` support to `RequestQueue::listRequests()` and `page`/`total_pages` pagination controls (`← Prev`, `Page X of Y`, `Next →`) to `requests.php`.
- **Configurable Auto Response Window**: Added `min`/`max` seconds setting in `RequestQueue` and `requests.php` UI/API (`api=set_window`), defaulting to `5s–30s` if not set.
- **Request Counters & Analytics**: Added persistent all-time, daily, and hourly counters in `RequestQueue` (`analytics.json`) with live summary cards and 24-hour / 7-day charts on `requests.php`.
- **OCR Endpoint API Docs**: Added a collapsible usage guide for `sendwhatsapp.php` on `requests.php`.
- **Realtime Request Timers**: Added live-ticking elapsed time and auto-response countdown counters on pending request cards in `requests.php`.

### Fixed
- **Admin Auth on `requests.php`**: Enforced `Auth::check()` on `requests.php` (redirecting unauthenticated page visits to `index.php` and returning `401` for unauthenticated API/image requests).
- **Session Lock on `requests.php`**: Added `session_write_close()` after `Auth::check()` so concurrent image loads (`view_image`) and polling (`api=list`) do not serialize on the PHP session lock.
- **Captcha Storage Pruning**: Added `RequestQueue::pruneExcess(50)` in `createRequest()` and `listRequests()` so old `.json`/`.png` captcha files beyond the 50 shown on `requests.php` are automatically deleted.
- **`requests.php` Performance Optimization**: Limited default captcha display and `api=list` polling to 3 items (with a **Show More (up to 50)** toggle), added `loading="lazy"` and `Cache-Control: private, max-age=3600` on `view_image`, skipped redundant DOM re-renders when items are unchanged, paused polling when the tab is hidden (`5s` interval), and capped `Auto Response = OFF` max execution time to `120s` in `image-notification-service/index.php`.

## [2026-12-23]
### Fixed
- Fixed Telegram Markdown stripping underscores in `View Comparison` URLs by formatting as a Markdown link `[View Comparison](url)`.
- Filtered Changes Explorer by `monitor_id` in `app.js` when opening `?route=changes&monitor_id=...` without `change_id`.
- Passed `monitor_id` and `monitor` in `Engine::runCheck()` error notifications so `View Comparison` links open the specific monitor's changes page (`?route=changes&monitor_id=...`).

## [2026-12-14]
### Fixed
- Fixed `Notifier::getAppUrl()` returning `http://localhost/home2...` when executed via CLI cron; now falls back to `https://bharatchhatre.com/changedetector` so `View Comparison` links in notifications always use the live domain.

## [2026-12-11]
### Fixed
- Enforced Telegram's 4096-character message limit in `Notifier::sendTelegram()` (truncating at 3950 chars) so large diffs don't fail with `Bad Request: message is too long`.
- Preserved full formatted diff in `Notifier::sendTelegram()` HTTP 400 Markdown fallback instead of truncating to 800 chars.
### Changed
- Bumped minor version to `1.25.0`.
- Increased inline notification diff limits in `DiffFormatter::formatTelegramText()` and `formatWhatsAppText()` from 15 lines / 120 chars to 40 lines / 200 chars so multiple concurrent changes are displayed clearly.

## [2026-12-07]
### Fixed
- Supported case-insensitive tag names (e.g. `soap:body`, `GetProposalStagesResult`) in `Extractor::extractXml()` with decoded XML node output.
- Fixed `parseCurlCommand()` in `app.js` to return `data` (POST body) and handle bash ANSI-C `$'...'` escaped single quotes (`\'`).
- Decoded embedded SOAP XML entities (`&lt;Grid&gt;` → `<Grid>`) in `Extractor::extractXml()` for readable XML previews and diffs.
- Normalized custom header casing and case-insensitive header replacement in `Fetcher::request()` so lowercase DevTools headers (e.g. `content-type: text/xml`) work properly.
- Auto-set `HTTP Method` to `POST` in `parseCurlCommand()` when `--data-raw` / `-d` is present.
- Added `HTTP Method` (`GET`/`POST`/`HEAD`) and `POST Body / SOAP / JSON Payload` fields to Add/Edit Target modal, cURL importer, `test_preview`, and `save_monitor` so SOAP/POST requests send their body properly.
- Fixed `type is not defined` JS error in `test_preview` auto-detection handler (`payload.type`).

### Added
- **XML / SOAP Extraction Mode & Auto-Detection**:
  - Added `xml` extraction mode in `Extractor` supporting formatted XML/SOAP and XPath queries.
  - Added `Extractor::detectFormat()` to automatically switch Extraction Mode (`json` / `xml`) during **Test & Live Preview**.
- **Monitor Notes in Notifications**:
  - Added `notes` field to Add/Edit Target modal and included it in change & error notification bodies.

### Changed
- Bumped minor version to `1.18.0`.

## [2026-12-03]
### Added
- **Chrome Extension (`chrome-extension/`)**:
  - Manifest V3 extension supporting Local Browser and Cloud App execution modes.
  - Added Auto Refresh, Refresh + Change Monitor (Full Page, CSS Element Picker, JSON Path), and Auto-Click Button on timer (with async DOM/AJAX polling and separate monitor target).
  - Added Focus-only vs Background execution options.
  - Added Browser, Telegram, and WhatsApp (goWA/OpenWA) notifications with custom or ChangeMonitor server settings (`api.php?action=get_settings`).

### Changed
- Bumped minor version to `1.17.0`.

## [2026-11-26]
### Changed
- Bumped minor version to `1.16.0`.
- Adjusted automatic response fallback window to between 5.0 seconds and 30.0 seconds at random.

### Added
- **Indefinite Manual Wait Mode**:
  - When Auto Response is OFF, incoming requests wait indefinitely with no timeout until the operator types and submits a response on `requests.php`.
- **Auto Response ON/OFF Toggle Switch**:
  - Added a live toggle switch in [`requests.php`](file:///Users/bharat/Projects/changemonitor/public/requests.php) allowing operators to turn automatic fallback response on or off.
  - When Auto Response is OFF, requests without a manual answer within the window will not automatically trigger the fallback solver.
- **Human-in-the-Loop Request/Response Manager**:
  - Created [`requests.php`](file:///Users/bharat/Projects/changemonitor/public/requests.php) live dashboard displaying incoming image requests in real time.
  - Allows human operators to type and send manual responses to pending requests.
  - If a human responds within the wait window, their custom response is returned immediately.
  - If no human response is submitted within the window (~5-8s), it automatically resolves via the automated solver.
  - Added [`RequestQueue`](file:///Users/bharat/Projects/changemonitor/includes/request_queue.php) state manager.

### Changed
- Bumped minor version to `1.13.0`.
- Replaced all frontend and endpoint references with "WhatsApp Connector".
- Renamed live public endpoint to `sendwhatsapp.php` (`https://bharatchhatre.com/changedetector/sendwhatsapp.php`).
- Added randomized response delay between 4.5 seconds and 8.0 seconds on API response.

### Added
- **Public OCR Endpoint on Live Site**:
  - Added `public/sendwhatsapp.php` for the Image Notification Service.
- **Image Notification Service**:
  - Added standalone OCR microservice converting image input (alphanumeric text, codes, Captchas) to text output.
  - Implemented `server.py` supporting multipart uploads, raw image binaries, Base64 JSON payloads, and remote image URLs.
  - Added interactive browser test UI with drag-and-drop preview and timing metrics.
  - Added CLI script `ocr.py` for direct command-line or piped stdin execution.
  - Added standalone PHP endpoint `index.php` for running under PHP web servers.

### Changed
- Bumped minor version to `1.10.0`.

## [2026-11-24]
### Fixed
- **Session Continuity & Remember Me Race Condition Resolution**:
  - Fixed premature logouts when saving monitors, settings, or performing AJAX changes while background queue polling is active.
  - Extended server-side session lifetime (`session.gc_maxlifetime`) to 30 days and aligned session cookie lifetimes to prevent shared host garbage collectors from dropping sessions prematurely.
  - Implemented token rotation grace periods (120-second reuse window for recently rotated tokens) in `Auth::checkRememberToken()` so concurrent asynchronous requests do not invalidate each other.
  - Added unified proxy/Cloudflare HTTPS detection helper `Auth::isHttps()` for consistent cookie security flags across sessions and remember cookies.
  - Guarded frontend redirection in `app.js` against duplicate expiry triggers.

### Changed
- Bumped minor version to `1.9.0`.

## [2026-11-20]
### Added
- **Live Active Execution & Queue Position Tracking**:
  - Added real-time tracking for active running checks (`🔄 Checking...`) and pending queue positions (`Queue #1`, `Queue #2`, etc.) on the dashboard.
  - Implemented `/api.php?action=get_queue_status` and runtime state management in [`Storage`](file:///Users/bharat/Projects/changemonitor/includes/storage.php) and [`Engine`](file:///Users/bharat/Projects/changemonitor/includes/engine.php).
  - Next Check timers update every second with live countdowns and dynamically switch between `Checking...`, `Due Now (Queue #X)`, and countdown intervals.
- **Bulk Edit Value Pre-population**:
  - Automatically loads and displays current monitor settings when opening the Bulk Edit modal instead of blank fields.
  - When all selected targets share the same value for a setting, that value is pre-populated in the inputs/checkboxes.
  - If selected targets have different values for a field, it remains empty as a neutral placeholder so changes are explicit.
- **goWA (Golang Multi-Device WhatsApp) Server Provider Support**:
  - Added support for `goWA` (`aldinokemal/go-whatsapp-web-multidevice`) alongside `OpenWA`.
  - Added WhatsApp provider dropdown (`goWA` vs `OpenWA`) in Settings with optional `X-Device-Id` multi-device scoping.
  - Implemented `sendGoWA` and `sendGoWAFile` in [`Notifier`](file:///Users/bharat/Projects/changemonitor/includes/notifier.php) targeting `/send/message` and `/send/file` endpoints with support for Bearer tokens and Basic Auth credentials.
- **Global & Individual WhatsApp Notification Controls**:
  - Added global setting `notify_whatsapp_on_change` in Settings modal and storage configuration.
  - Added per-monitor `notify_whatsapp` checkbox, disabled by default across Add Target, Edit Target, and Bulk Add.
  - Added `notify_whatsapp` support to Bulk Edit modal for batch updates.
  - Updated notification dispatcher in [`Notifier`](file:///Users/bharat/Projects/changemonitor/includes/notifier.php) to require both global and individual monitor authorization before sending WhatsApp alerts.
- **Bulk Edit UI Enhancement**:
  - All field sections and dropdown containers in the Bulk Edit modal are now expanded and open by default with their checkboxes pre-selected for quick batch configuration.
- **Bumped Minor Version to 1.8.0**:
  - Synchronized `CM_VERSION` constant and cache-busting assets.
- **Automated Government Portal Authentication & Anti-CSRF Manager**:
  - Added [`PortalAuth`](file:///Users/bharat/Projects/changemonitor/includes/portal_auth.php) helper supporting MHADA and CIDCO portals.
  - Automatically converts plaintext password to hex representation, executes login handshake, and securely caches session cookies on disk.
  - Synchronizes `AUTH_TOKEN`, `XSRF-TOKEN1`, and `XSRF-TOKEN2` cookies with matching `X-XSRF-TOKEN` request headers.
  - Added self-healing session recovery in [`Fetcher`](file:///Users/bharat/Projects/changemonitor/includes/fetcher.php) on 401/403 errors with automatic re-authentication.
  - Added `.env` configuration support for `MHADA_PAN`, `MHADA_PASSWORD`, `CIDCO_PAN`, `CIDCO_PASSWORD`, and `GOV_PROXY`.
- **Version 1.4.0 Improvements**:
  - Fixed active group filter reset on save by persisting selected group across page reloads in `sessionStorage`.
  - Fixed modal layout distortion on large text inputs (e.g. 20+ lines in Bulk Add modal) with proper flex layout and inner scrolling body.
  - Added CSS cache-busting `?v=<?= CM_VERSION ?>` to `style.css`.






## [2026-09-25]
### Added
- **Ignore Part of Monitor (Noise & Dynamic Timestamp Filter)**:
  - Added `ignore_selector` support across all monitor types in [`Extractor`](file:///Users/bharat/Projects/changemonitor/includes/extractor.php), [`Engine`](file:///Users/bharat/Projects/changemonitor/includes/engine.php), [`Storage`](file:///Users/bharat/Projects/changemonitor/includes/storage.php), and [`api.php`](file:///Users/bharat/Projects/changemonitor/public/api.php).
  - Strips dynamic uninteresting paths before hashing and comparison (e.g. JSON `$.timestamp`, `data.meta.*`, HTML `.footer`, `.ad-banner`, XPath `//div[@id='ads']`, or Regex patterns) to eliminate false positive change alerts.
- **Multiple Selector / Path / Pattern Support**:
  - Monitors now support composite multiple selectors (separated by commas or newlines) for JSON (`status, data.items[0].price`), CSS (`.price, .desc`), XPath, and Regex.
- **Interactive Visual Quick Selector UI**:
  - Added **"🎯 Visual Quick Picker"** modal and toolbar buttons in the Add/Edit Monitor modal and Live Preview panel.
  - Interactively displays the response structure as an expandable, searchable JSON key tree or HTML DOM node tree with live click actions: **"🎯 Select"** and **"🚫 Ignore"**.
  - Interactive tags bar with instant removal chips for included and ignored paths.
- **Bulk Add & Bulk Edit Integration**:
  - Added default ignore selector field to **Bulk Add Targets** modal.
  - Added selector & ignore path batch update checkbox and inputs to **Bulk Edit Targets** modal.

### Fixed
- **Visual Quick Selector Target Cache Invalidation**:
  - Invalidate cached response body and URL when switching between different monitors or clicking "+ Add Target", ensuring the visual tree inspector always fetches and renders the live response structure for the currently active monitor.

## [2026-09-24]
### Added
- **Deployment Documentation**:
  - Added short, structured deployment guide to [README.md](file:///Users/bharat/Projects/changemonitor/README.md) covering automated GitHub Actions SFTP/FTP, manual cPanel upload, and local server testing.
- **Raw Content Beautifier & Visual HTML Preview**:
  - Added **✨ Beautify Code** button in the Raw Content toolbar to format/indent JSON, CSS, JavaScript, HTML, and XML.
  - Added **👁️ Preview HTML** button to toggle a sandboxed iframe visual render of the snapshot.
  - Added **📋 Copy** button to quickly copy formatted or raw content to the clipboard.

### Changed
- **Snapshot Storage Deduplication & Informative Version Labels**:
  - Checks without content changes no longer generate redundant timestamped archive snapshot files (`snap_*.txt`); only `latest.txt` and the single latest snapshot are preserved.
  - Added "Last Checked: [timestamp]" metadata in the History modal header.
  - Formatted snapshot dropdown options to dynamically compute sequential diffs and display accurate change tags (e.g., `2026-09-18 02:29:08 (113B) [Small Change] (Recent)`, `2026-09-18 02:06:11 (133B) [Small Change]`, `[No Change]`, `[Baseline]`).

### Fixed
- **Changes Detected Count Excludes Archived Records**:
  - Dashboard stat card "Changes Detected" (`#statValChanges`) and `get_stats` API now dynamically calculate unarchived/active changes via [`Storage::countActiveChanges()`](file:///Users/bharat/Projects/changemonitor/includes/storage.php#L1160-L1170), excluding archived items.
  - Live metric updates on change record archiving and unarchiving.

## [2026-09-22]
### Added
- **Paste cURL and Target Form Autofill**:
  - Added an intuitive **📋 Paste cURL Command** importer box inside the Add/Edit Target Monitor modal.
  - Automatically parses raw or multi-line cURL commands, browser "Copy as cURL" formats, URLs, headers (`-H`, `--header`), cookies (`-b`, `--cookie`), and user agents (`-A`, `--user-agent`).
  - Autofills Target Name, Target URL, Custom Request Headers, Cookies, and matching Browser Request Profiles with instant feedback and live paste detection.

## [2026-09-21]
### Fixed
- **Notification Inline Diff Formatting & Attachment Fix**:
  - Corrected `is_big_change` threshold evaluation so line-based diff criteria dominates document character length, ensuring small line changes (1 or 2 lines) render full inline diffs with line numbers and red/green highlights across Email, Telegram, and WhatsApp alerts.
  - Retained standalone HTML snapshot file attachments (`previous_snapshot_*.html` and `new_snapshot_*.html`) on change notifications.

### Added
- **Direct Website Link to Change Comparison Explorer**:
  - Added direct deep-link (`index.php?route=changes&change_id=chg_xxx&monitor_id=mon_yyy`) to Email HTML, Telegram Markdown, and WhatsApp notification bodies.
  - Automatic URL query parameter handling on initial page load in `app.js` to navigate directly to **Detected Changes Explorer** and automatically open the **Change Comparison** modal for the specific change event.

## [2026-09-19]
### Added
- **Mobile Navigation Drawer & Relocated Primary Controls**:
  - Replaced top tab bar on mobile screens (`<768px`) with an animated slide-out **Mobile App Navigation Drawer** triggered via header menu toggle (`☰ Menu`).
  - Relocated primary monitor actions (**▶ Run All Checks**, **➕ Bulk Add**, **+ Add Target**) directly into the Monitors panel header.
  - Relocated **🎨 UI Theme Switcher** dropdown to a page footer with copyright and engine info.
- **Unread Stat Card Pulse & Highlight System**:
  - Automated tracking of `last_seen` counts for `total_changes` and `total_errors` in `localStorage`.
  - Highlights **Changes Detected 🔍** and **Errors Encountered ⚠️** cards with glowing animated border pulse and a high-visibility `NEW` badge whenever new metrics exceed last seen values.
  - Automatically clears unread highlight badges once the user clicks or views the corresponding explorer/log tab.
- **"Remember Me" Persistent Authentication**:
  - Secure persistent session authentication on trusted browsers via HTTP-only, `SameSite=Lax` `cm_remember` cookie token.
  - Automatic session re-authentication upon session expiration using SHA-256 token verification stored in `data/auth.json`.
  - Automatic token rotation upon each auto-login to prevent replay attacks and token revocation upon explicit logout.
  - Added **"Keep me logged in on this browser"** checkbox to the login form.
- **Mobile UI & App-View Grid Density Optimization**:
  - Responsive 2x2 grid layout for stat cards on mobile screens (`<768px`) allowing twice as much dashboard context to be visible above the fold.
  - Compact padding, font sizes, and layout heights across app container, panels, and modal views.
  - Mobile touch target compliance (>= 44px) for all buttons, tab items, and login controls without horizontal overflow.

## [2026-09-18]
### Added
- **Automatic Version Selection in Raw Content on Diff Line Clicks**:
  - Clicking a 🔴 (removed / previous) diff row in the History & Diffs modal automatically switches to the **📄 Raw Content** tab and selects the previous version snapshot in the dropdown, loading its numbered content and highlighting the corresponding line.
  - Clicking a 🟢 (added / new) or unchanged diff row automatically selects the new / comparison version snapshot, loads its content, and highlights the corresponding line.
- **Dynamic Changes Detected & Errors Count Reset on Deletion**:
  - Automatically decrements and resets global and daily metrics in `stats.json` (`total_changes`, `total_errors`, and `checks_by_date[date]['changes']` / `checks_by_date[date]['errors']`) whenever change records or error logs are deleted individually, in bulk, or fully cleared.
  - Live client-side stat card updates (`#statValChanges`, `#statValErrors`) via `api.php?action=get_stats` upon record deletion without requiring page reload.
- **Day-Wise Breakdown & Date Filtering**:
  - Enhanced **📊 Analytics** tab with a Day-Wise Actions column providing one-click jump buttons (`🔍 Changes (N)` and `⚠️ Logs (N)`) to view specific dates.
  - Added date filtering (`<input type="date">`) and query parameter support (`date=YYYY-MM-DD`) in both **Detected Changes Explorer** and **Server Error & System Logs** tabs and API (`get_changes_list`, `get_logs`).
  - Added global helper functions `openChangesForDate(date)` and `openLogsForDate(date)` for seamless day-wise navigation.
- **Multi-Theme Engine & Instant Theme Switcher**:
  - Added 7 customizable color themes: **Dark Night (Default)**, **☀️ Clean Light**, **🔴 Crimson Red**, **🔵 Cobalt Blue**, **🟢 Emerald Forest**, **🟣 Sunset Purple**, and **🌈 Cyberpunk Neon**.
  - Header theme switcher dropdown with automatic `localStorage` persistence and instant client-side switching.
  - Full variable-driven color system for backgrounds, cards, text contrast, borders, and ambient glow.
- **Interactive Diff-to-Raw Navigation & Numbered Raw Snapshot Viewer**:
  - Clicking any 🔴/🟢 Red & Green diff row or line number automatically switches to the **📄 Raw Content** tab, scrolls smoothly to that specific line, and highlights it with an animated pulse glow.
  - Numbered raw snapshot code table with gutter line numbers, high-contrast typography, and version selection sync.
- **Interactive Red/Green Diff View in Monitor History**:
  - Modal toggle between **🔴/🟢 Red & Green Diff**, **📄 Raw Content**, and **📋 Change Log**.
  - Dynamic snapshot version comparison selector with instant on-demand diff computation.
- **Detected Changes Explorer & Drilldown**:
  - Clickable **Changes Detected** dashboard card and monitor change count badges opening a comprehensive Changes Explorer modal.
  - Searchable and filterable change event log with snapshot sizes and +/- change badges.
  - Single-change detail inspector showing line-by-line red/green previous vs. new diff table.
- **Change & Error Archive/Deletion Management**:
  - Single and bulk **Archive/Unarchive** (`archive_changes`) and **Delete** (`delete_changes`) for detected change events.
  - Single log entry deletion (`delete_logs`), bulk selected error log deletion, and full log purge (`clear_logs_by_filter`).
  - Clickable **Errors Encountered** dashboard card jumping directly to Server Error & System Logs tab.
- **Contextual Line Diff Notification System** (`DiffFormatter`):
  - **Small Changes**: Color-coded inline diffs across Gmail (SMTP HTML table with `#fee2e2` deletions / `#dcfce7` additions), Telegram (`🔴 - [L#]` and `🟢 + [L#]`), and WhatsApp (`~🔴 - [L#]~` and `*🟢 + [L#]*`).
  - **JSON & HTML Context Extraction**: Automatic detection and labeling of JSON property hierarchy/keys (e.g. `[status]`, `[rates.EUR]`) and HTML container tag contexts next to line numbers.
  - **Big Changes Fallback**: Automatically classifies large diffs exceeding configurable line threshold (`diff_big_change_threshold_lines`) or payload size limits.
  - **Standalone Snapshot File Dispatches**: For big changes, attaches self-contained dark-themed HTML snapshot files (`previous_snapshot_*.html` and `new_snapshot_*.html`) with highlighted red/green changes to Email (MIME `multipart/mixed`), Telegram (`sendDocument`), and WhatsApp (`sendOpenWAFile`).
  - Added configurable **Big Change Diff Threshold (lines)** setting in Admin Settings tab and API.
- Integrated **🗑️ Trash / Deleted** sub-tab directly beside Active and Inactive sub-tabs within the Monitors panel.
- Support for batch updating **⚡ Peak / Off-Peak Request Frequency** in the Bulk Edit modal and `Storage::bulkEditMonitors`.
- Tab and sub-tab state persistence using `sessionStorage` and URL hash ensuring active tab/sub-tab is preserved across form submits and reloads.
- Dedicated **Trash / Deleted Monitors** with soft-delete safeguards, single and bulk restore (`♻️ Restore Selected`), and permanent purge (`🔥 Empty Trash`).
- Explicit **Ungrouped** category filter pill and full group visibility ensuring all custom groups and unassigned monitors are displayed without omission.
- Comprehensive **✏️ Bulk Edit** modal and API (`bulk_edit`) to batch update Group, Check Interval, Request Profile, Extraction Mode, Timeout, Peak Schedules, and Notification flags across selected targets.
- Monitor grouping and category tagging system (e.g. E-Commerce, Competitors, Infrastructure) with group badges in monitor tables.
- Interactive category filter bar with target counts allowing instant client-side group filtering on active/inactive tables.
- Group input with datalist auto-suggestions in Add/Edit Monitor and Bulk Add modals.
- Bulk `📁 Set Group` action in floating toolbar to reassign multiple selected monitors to any group in batch.
- Bulk add targets modal allowing multi-line URL or Name/URL parsing with shared default profile, intervals, and immediate baseline checks.
- Checkbox selection in monitors table (row checkboxes and Select All master checkbox for active and inactive sub-tabs).
- Floating bulk actions toolbar with badge counter and one-click Bulk Activate, Bulk Pause, Bulk Run Now, and Bulk Delete actions.
- Backend bulk storage operations (`saveMonitorsBulk`, `bulkUpdateStatus`, `bulkDeleteMonitors`, `bulkAssignGroup`, `bulkEditMonitors`, `restoreMonitor`, `bulkRestoreMonitors`, `purgeDeletedMonitor`, `emptyTrash`) and API endpoints (`bulk_add_monitors`, `bulk_status`, `bulk_delete`, `bulk_run_check`, `bulk_set_group`, `bulk_edit`, `get_trash`, `restore_monitor`, `bulk_restore`, `purge_trash`, `empty_trash`).

### Fixed
- Fixed `TypeError: Argument #4 ($date) must be of type string, int given` in `Storage::getChangeEvents` by adding type union `string|int $date` with backward-compatible limit assignment and explicit named arguments in `get_history` API endpoint.
- Fixed `TypeError: Cannot set properties of null (setting 'checked')` in `window.editMonitor` when editing a target monitor by safely checking DOM elements and removing deprecated field references.
- Fixed DOM warning regarding multiple form actions by cleanly separating `#settingsForm` from standalone Backup & Restore and cPanel Cron information panels.
- Fixed brand-title and table timestamp text visibility in Clean Light theme by replacing hardcoded `#fff` with dynamic `var(--text-primary)`.
- Improved color contrast in light theme for group badges, table headers, secondary buttons, bulk selected badge, and link hover states.
- Fixed `ReferenceError: Cannot access 'bulkSelectedCount' before initialization` by moving core selection and group filtering functions before sub-tab initialization.
- Fixed category/group pill clicks by implementing event delegation on the group filter bar.
- Implemented dynamic sub-tab-aware group counts so group filter pills reflect active monitors on the Active sub-tab and inactive monitors on the Inactive sub-tab.
- Fixed bug where deleting a few filtered or selected monitors resulted in deleting all monitors due to global unconstrained checkbox querying and master checkbox targeting hidden group rows.
- Fixed cross-subtab checkbox bleeding when switching between Active, Inactive, and Trash sub-tabs.
- Fixed page reset to default tab upon saving or editing monitors, settings, and bulk operations.

## [2026-09-16]
### Added
- Core PHP engine and storage with flock locks for Bluehost shared hosting.
- HTTP Fetcher with realistic browser profile headers (Chrome, Firefox, Safari iOS, Googlebot) and anti-blocking measures.
- Multi-mode extractor for Full HTML, XPath, CSS selectors, JSON dot-paths, Regex, and HTTP response headers.
- Unified line-by-line diff computation and text-file history logger.
- Multi-channel notification dispatcher supporting Gmail SMTP (socket/TLS with App Passwords), Telegram Bot API, and OpenWA WhatsApp webhooks.
- Single-page responsive dark admin dashboard with analytics cards, live selector preview modal, history/snapshot viewer, and settings management.
- Standalone CLI / cPanel / Webhook cron runner `cron.php` with secret token authentication.
- Single-file full backup export and one-click restore (monitors, settings, notification tokens, stats, and text snapshot logs).
- Root `.htaccess` to transparently serve `/public/` from root directory `/changedetector/`.
- Extensionless `.php` routing and server `X-Powered-By` header removal.
- Searchable and filterable server error and system logs tab in admin dashboard.
- Configurable global application timezone with `Asia/Kolkata` (IST +5:30) as default.
- Target-specific peak vs off-peak request scheduling (e.g. higher frequency during custom business/market hours).
- Quick Enable / Disable (Pause / Resume) toggle buttons on monitors table.
- Added Government / Azure FrontDoor Portal anti-bot profile with automatic persistent cookie jar session management to prevent 403 blocks.
- Selectable snapshot version history dropdown inside the History & Snapshots modal.
- Replaced inline text history log box with a direct `.txt` download button and expanded snapshot viewer.
- Fixed missing `break` in `get_history` API endpoint preventing corrupted JSON output.
- Adjusted `gov_portal` browser profile headers and disabled `CURLOPT_AUTOREFERER` to eliminate Azure FrontDoor WAF 403 Forbidden / 400 Bad Request responses.
- Added `🎯 Active` and `⏸️ Inactive` sub-tabs inside the main Monitors tab with real-time target counts.
- Added live, second-by-second **Next Check** countdown timer column on active and inactive target tables.
- Added server CA bundle discovery and automatic SSL fallback retry for legacy government endpoints with missing local issuer certs.
- Added self-healing anti-bot retry with automatic cookie-jar reset and clean header fallback for Azure FrontDoor WAF 403/400 blocks.
- Added UTF-8 character sanitization with `JSON_INVALID_UTF8_SUBSTITUTE` for live extraction previews.
- Added automatic origin-derived Referer injection and Indian IP forwarding headers (`X-Forwarded-For`, `X-Real-IP`, `Client-IP`) to bypass Azure FrontDoor WAF 403 blocks on foreign datacenter IPs.
- Implemented multi-tier self-healing fallback with clean HTTP/1.1 API mode for SPA endpoints.


