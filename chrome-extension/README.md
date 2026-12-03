# ChangeMonitor Chrome Extension

A lightweight Manifest V3 Chrome extension for auto-refreshing tabs, clicking buttons on a timer, monitoring DOM elements or JSON responses, and sending alerts locally or via ChangeMonitor Cloud.

## Features
- **Execution Mode**: Run locally in **This Browser** or send targets to **Cloud App** (`ChangeMonitor` server).
- **Action Modes**:
  - **🔄 Refresh**: Auto-refresh the tab on a custom timer (default `60s` / 1 min).
  - **🎯 Monitor**: Auto-refresh and detect changes on Full Page, CSS Element (with interactive **🎯 Pick Element**), or JSON Path.
  - **🖱️ Click Btn**: Automatically click a selected button/element on the timer.
- **Focus Control**: Run **Also in Background** or **Only When Focused**.
- **Notifications**: Browser Notifications, Telegram Bot, and WhatsApp (goWA / OpenWA) using either custom credentials or ChangeMonitor server settings.

## Installation (Load Unpacked)
1. Open Chrome and navigate to `chrome://extensions/`.
2. Enable **Developer mode** (top right toggle).
3. Click **Load unpacked** and select the `chrome-extension/` folder.
4. Pin **ChangeMonitor** to your toolbar and click it on any tab to start.
