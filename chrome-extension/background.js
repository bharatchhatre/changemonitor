// ChangeMonitor Background Service Worker

chrome.runtime.onMessage.addListener((msg, sender, sendResponse) => {
  if (msg.type === 'START_JOB') {
    startJob(msg.job).then(() => sendResponse({ success: true }));
    return true;
  }
  if (msg.type === 'STOP_JOB') {
    stopJob(msg.tabId).then(() => sendResponse({ success: true }));
    return true;
  }
  if (msg.type === 'SEND_TO_CLOUD') {
    sendToCloud(msg.job).then(sendResponse);
    return true;
  }
});

async function startJob(job) {
  const key = `tab_job_${job.tabId}`;
  await chrome.storage.local.set({ [key]: job });

  const alarmName = `cm_job_${job.tabId}`;
  await chrome.alarms.clear(alarmName);
  chrome.alarms.create(alarmName, {
    periodInMinutes: Math.max(0.0833, job.intervalSeconds / 60)
  });

  // Run first check/click immediately if monitor or click_button
  if (job.actionMode === 'monitor' || (job.actionMode === 'click_button' && job.selectorType !== 'none')) {
    await runMonitorCheck(job, false);
  }
}

async function stopJob(tabId) {
  const alarmName = `cm_job_${tabId}`;
  await chrome.alarms.clear(alarmName);
  const key = `tab_job_${tabId}`;
  const stored = await chrome.storage.local.get(key);
  if (stored[key]) {
    stored[key].active = false;
    await chrome.storage.local.set({ [key]: stored[key] });
  }
}

chrome.tabs.onRemoved.addListener((tabId) => {
  stopJob(tabId);
});

chrome.alarms.onAlarm.addListener(async (alarm) => {
  if (!alarm.name.startsWith('cm_job_')) return;
  const tabId = parseInt(alarm.name.replace('cm_job_', ''), 10);
  const stored = await chrome.storage.local.get(`tab_job_${tabId}`);
  const job = stored[`tab_job_${tabId}`];
  if (!job || !job.active) {
    await chrome.alarms.clear(alarm.name);
    return;
  }

  let tab;
  try {
    tab = await chrome.tabs.get(tabId);
  } catch (e) {
    await stopJob(tabId);
    return;
  }

  if (job.focusMode === 'focus_only') {
    if (!tab.active) return;
    try {
      const win = await chrome.windows.get(tab.windowId);
      if (!win.focused) return;
    } catch (e) {
      return;
    }
  }

  if (job.actionMode === 'refresh_only') {
    chrome.tabs.reload(tabId);
  } else if (job.actionMode === 'click_button') {
    await clickElementInTab(tabId, job.clickSelector || job.selectorValue);
    if (job.selectorType && job.selectorType !== 'none') {
      // Poll for async DOM/AJAX updates up to 10 seconds (every 500ms)
      await pollForAsyncChange(job, 10000, 500);
    }
  } else if (job.actionMode === 'monitor') {
    await runMonitorCheck(job, true);
  }
});

async function clickElementInTab(tabId, selector) {
  if (!selector) return;
  try {
    await chrome.scripting.executeScript({
      target: { tabId },
      func: (sel) => {
        const el = document.querySelector(sel);
        if (el) {
          el.click();
          return true;
        }
        return false;
      },
      args: [selector]
    });
  } catch (e) {
    console.error('Click failed:', e);
  }
}

async function pollForAsyncChange(job, maxWaitMs = 10000, intervalMs = 500) {
  const start = Date.now();
  while (Date.now() - start < maxWaitMs) {
    await new Promise(r => setTimeout(r, intervalMs));
    const changed = await runMonitorCheck(job, false);
    if (changed) return;
  }
}

async function runMonitorCheck(job, reloadFirst = true) {
  const tabId = job.tabId;

  if (reloadFirst) {
    await new Promise((resolve) => {
      const listener = (updatedTabId, info) => {
        if (updatedTabId === tabId && info.status === 'complete') {
          chrome.tabs.onUpdated.removeListener(listener);
          resolve();
        }
      };
      chrome.tabs.onUpdated.addListener(listener);
      chrome.tabs.reload(tabId);
      setTimeout(() => {
        chrome.tabs.onUpdated.removeListener(listener);
        resolve();
      }, 15000);
    });
  }

  try {
    const results = await chrome.scripting.executeScript({
      target: { tabId },
      func: (sType, sVal) => {
        if (sType === 'css' && sVal) {
          const els = document.querySelectorAll(sVal);
          return Array.from(els).map(e => e.innerText.trim()).join('\n');
        }
        if (sType === 'json' && sVal) {
          try {
            const raw = document.body.innerText.trim();
            const obj = JSON.parse(raw);
            const parts = sVal.replace(/\[(\d+)\]/g, '.$1').split('.').filter(Boolean);
            let cur = obj;
            for (const p of parts) {
              if (cur == null) break;
              cur = cur[p];
            }
            return typeof cur === 'object' ? JSON.stringify(cur) : String(cur ?? '');
          } catch (e) {
            return '';
          }
        }
        return document.body ? document.body.innerText.trim() : '';
      },
      args: [job.selectorType, job.selectorValue]
    });

    const currentText = results?.[0]?.result ?? '';
    const snapKey = `snap_${tabId}`;
    const prevData = await chrome.storage.local.get(snapKey);
    const prevText = prevData[snapKey];

    if (prevText === undefined) {
      await chrome.storage.local.set({ [snapKey]: currentText });
      return false;
    }

    if (currentText !== prevText) {
      await chrome.storage.local.set({ [snapKey]: currentText });
      await dispatchNotifications(job, prevText, currentText);
      return true;
    }
    return false;
  } catch (e) {
    console.error('Monitor check failed:', e);
    return false;
  }
}

async function dispatchNotifications(job, oldText, newText) {
  const title = `Change Detected: ${job.title || job.url}`;
  const preview = newText.slice(0, 180) + (newText.length > 180 ? '...' : '');

  if (job.notifyBrowser) {
    chrome.notifications.create(`chg_${job.tabId}_${Date.now()}`, {
      type: 'basic',
      iconUrl: 'icons/icon128.png',
      title: '🚨 ' + title,
      message: preview || 'Page content changed!'
    });
  }

  const stored = await chrome.storage.local.get('cm_settings');
  let settings = stored.cm_settings || {};

  // If using ChangeMonitor Server settings, fetch them from the server
  if (settings.settingsSource === 'server' && (job.notifyTelegram || job.notifyWhatsapp)) {
    const baseUrl = (settings.cloudServerUrl || 'https://bharatchhatre.com/changedetector/').replace(/\/+$/, '');
    try {
      const res = await fetch(`${baseUrl}/api.php?action=get_settings`, { credentials: 'include' });
      const data = await res.json();
      if (data && data.success && data.settings) {
        const s = data.settings;
        settings = {
          ...settings,
          tgBotToken: s.telegram_bot_token || settings.tgBotToken,
          tgChatId: s.telegram_chat_id || settings.tgChatId,
          waProvider: s.whatsapp_provider || settings.waProvider || 'gowa',
          waApiUrl: s.whatsapp_api_url || settings.waApiUrl,
          waApiKey: s.whatsapp_api_key || settings.waApiKey,
          waChatId: s.whatsapp_chat_id || settings.waChatId,
          waDeviceId: s.whatsapp_device_id || settings.waDeviceId
        };
      }
    } catch (e) {
      console.error('Failed to fetch server settings:', e);
    }
  }

  if (job.notifyTelegram && settings.tgBotToken && settings.tgChatId) {
    const msg = `🚨 *Change Detected*\n*Page:* ${job.url}\n*New:*\n\`\`\`\n${preview}\n\`\`\``;
    fetch(`https://api.telegram.org/bot${settings.tgBotToken}/sendMessage`, {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({
        chat_id: settings.tgChatId,
        text: msg,
        parse_mode: 'Markdown'
      })
    }).catch(() => {});
  }

  if (job.notifyWhatsapp && settings.waApiUrl && settings.waChatId) {
    const text = `🚨 Change Detected on ${job.url}\n\n${preview}`;
    const baseUrl = settings.waApiUrl.replace(/\/+$/, '');
    if (settings.waProvider === 'openwa') {
      const headers = { 'Content-Type': 'application/json' };
      if (settings.waApiKey) headers['Authorization'] = `Bearer ${settings.waApiKey}`;
      fetch(`${baseUrl}/sendText`, {
        method: 'POST',
        headers,
        body: JSON.stringify({ args: { to: settings.waChatId, content: text } })
      }).catch(() => {});
    } else {
      const headers = { 'Content-Type': 'application/json' };
      if (settings.waApiKey) {
        headers['Authorization'] = settings.waApiKey.includes(':')
          ? 'Basic ' + btoa(settings.waApiKey)
          : `Bearer ${settings.waApiKey}`;
      }
      if (settings.waDeviceId) headers['X-Device-Id'] = settings.waDeviceId;
      fetch(`${baseUrl}/send/message`, {
        method: 'POST',
        headers,
        body: JSON.stringify({ phone: settings.waChatId, message: text })
      }).catch(() => {});
    }
  }
}

async function sendToCloud(job) {
  const stored = await chrome.storage.local.get('cm_settings');
  let settings = stored.cm_settings || {};

  // If using ChangeMonitor Server settings, fetch them from the server
  if (settings.settingsSource === 'server' && (job.notifyTelegram || job.notifyWhatsapp)) {
    const baseUrl = (settings.cloudServerUrl || 'https://bharatchhatre.com/changedetector/').replace(/\/+$/, '');
    try {
      const res = await fetch(`${baseUrl}/api.php?action=get_settings`, { credentials: 'include' });
      const data = await res.json();
      if (data && data.success && data.settings) {
        const s = data.settings;
        settings = {
          ...settings,
          tgBotToken: s.telegram_bot_token || settings.tgBotToken,
          tgChatId: s.telegram_chat_id || settings.tgChatId,
          waProvider: s.whatsapp_provider || settings.waProvider || 'gowa',
          waApiUrl: s.whatsapp_api_url || settings.waApiUrl,
          waApiKey: s.whatsapp_api_key || settings.waApiKey,
          waChatId: s.whatsapp_chat_id || settings.waChatId,
          waDeviceId: s.whatsapp_device_id || settings.waDeviceId
        };
      }
    } catch (e) {
      console.error('Failed to fetch server settings:', e);
    }
  }
  const baseUrl = (settings.cloudServerUrl || 'https://bharatchhatre.com/changedetector/').replace(/\/+$/, '');

  const payload = {
    name: job.title || new URL(job.url).hostname,
    url: job.url,
    type: job.selectorType === 'full' ? 'html_full' : job.selectorType,
    selector: job.selectorValue || '',
    interval_mins: Math.max(1, Math.round(job.intervalSeconds / 60)),
    notify_on_change: true,
    notify_whatsapp: !!job.notifyWhatsapp
  };

  try {
    const res = await fetch(`${baseUrl}/api.php?action=save_monitor`, {
      method: 'POST',
      credentials: 'include',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify(payload)
    });
    const data = await res.json();
    return data;
  } catch (e) {
    return { success: false, error: e.message };
  }
}
