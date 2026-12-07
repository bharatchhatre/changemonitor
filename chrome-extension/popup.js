document.addEventListener('DOMContentLoaded', async () => {
  const [tab] = await chrome.tabs.query({ active: true, currentWindow: true });
  const tabId = tab?.id;
  const tabUrl = tab?.url || '';

  const currentUrlLabel = document.getElementById('currentUrlLabel');
  if (currentUrlLabel) {
    currentUrlLabel.textContent = tabUrl ? new URL(tabUrl).hostname : 'No active tab';
    currentUrlLabel.title = tabUrl;
  }

  // Views
  const mainView = document.getElementById('mainView');
  const settingsView = document.getElementById('settingsView');
  const settingsToggleBtn = document.getElementById('settingsToggleBtn');
  const backToMainBtn = document.getElementById('backToMainBtn');

  settingsToggleBtn.addEventListener('click', () => {
    mainView.style.display = 'none';
    settingsView.style.display = 'block';
  });

  backToMainBtn.addEventListener('click', () => {
    settingsView.style.display = 'none';
    mainView.style.display = 'block';
  });

  // State
  let execMode = 'local'; // 'local' | 'cloud'
  let actionMode = 'monitor'; // 'refresh_only' | 'monitor'
  let settingsSource = 'custom'; // 'custom' | 'server'
  let isRunning = false;

  // Segmented controls
  function setupSegmented(selector, onChange) {
    const btns = document.querySelectorAll(selector);
    btns.forEach(btn => {
      btn.addEventListener('click', () => {
        btns.forEach(b => b.classList.remove('active'));
        btn.classList.add('active');
        onChange(btn);
      });
    });
  }

  setupSegmented('[data-exec]', (btn) => {
    execMode = btn.dataset.exec;
    updateUI();
  });

  setupSegmented('[data-action]', (btn) => {
    actionMode = btn.dataset.action;
    updateUI();
  });

  setupSegmented('[data-source]', (btn) => {
    settingsSource = btn.dataset.source;
    document.getElementById('customCredentialsBox').style.display = settingsSource === 'custom' ? 'block' : 'none';
    document.getElementById('serverSyncBox').style.display = settingsSource === 'server' ? 'block' : 'none';
  });

  const selectorTypeEl = document.getElementById('selectorType');
  const selectorInputWrap = document.getElementById('selectorInputWrap');
  const selectorValueEl = document.getElementById('selectorValue');
  const selectorLabel = document.getElementById('selectorLabel');

  selectorTypeEl.addEventListener('change', updateUI);

  function updateUI() {
    const clickOptions = document.getElementById('clickOptions');
    const monitorOptions = document.getElementById('monitorOptions');
    const noneOption = document.getElementById('noneOption');

    clickOptions.style.display = actionMode === 'click_button' ? 'block' : 'none';
    monitorOptions.style.display = (actionMode === 'monitor' || actionMode === 'click_button') ? 'block' : 'none';
    if (noneOption) {
      noneOption.style.display = actionMode === 'click_button' ? 'block' : 'none';
      if (actionMode !== 'click_button' && selectorTypeEl.value === 'none') {
        selectorTypeEl.value = 'full';
      }
    }

    const sType = selectorTypeEl.value;
    if (sType === 'full' || sType === 'none') {
      selectorInputWrap.style.display = 'none';
    } else {
      selectorInputWrap.style.display = 'block';
      selectorLabel.textContent = sType === 'css' ? 'CSS Selector' : 'JSON Path';
      selectorValueEl.placeholder = sType === 'css' ? '.price, #stock' : 'data.items[0].price';
    }

    const startStopBtn = document.getElementById('startStopBtn');
    const statusBanner = document.getElementById('statusBanner');
    if (isRunning) {
      startStopBtn.textContent = '⏹ Stop Monitoring';
      startStopBtn.classList.add('stop');
      statusBanner.style.display = 'flex';
    } else {
      startStopBtn.textContent = execMode === 'cloud' ? '☁️ Send to Cloud Monitor' : '▶ Start Monitoring';
      startStopBtn.classList.remove('stop');
      statusBanner.style.display = 'none';
    }
  }

  // Check browser notification permission
  const testNotifyPermBtn = document.getElementById('testNotifyPermBtn');
  if (chrome.notifications && chrome.notifications.getPermissionLevel) {
    chrome.notifications.getPermissionLevel((level) => {
      if (level !== 'granted') {
        testNotifyPermBtn.style.display = 'inline-block';
      }
    });
  }
  testNotifyPermBtn.addEventListener('click', () => {
    chrome.notifications.create('perm_test_' + Date.now(), {
      type: 'basic',
      iconUrl: 'icons/icon128.png',
      title: 'ChangeMonitor',
      message: 'Browser notifications are enabled!'
    });
    testNotifyPermBtn.style.display = 'none';
  });

  // Load global settings
  const stored = await chrome.storage.local.get(['cm_settings', `tab_job_${tabId}`, `draft_job_${tabId}`, `picked_${tabId}`, `picked_click_${tabId}`]);
  const settings = stored.cm_settings || {};

  if (settings.settingsSource) {
    settingsSource = settings.settingsSource;
    document.querySelectorAll('[data-source]').forEach(b => {
      b.classList.toggle('active', b.dataset.source === settingsSource);
    });
    document.getElementById('customCredentialsBox').style.display = settingsSource === 'custom' ? 'block' : 'none';
    document.getElementById('serverSyncBox').style.display = settingsSource === 'server' ? 'block' : 'none';
  }
  if (settings.cloudServerUrl) {
    document.getElementById('cloudServerUrl').value = settings.cloudServerUrl;
    document.getElementById('openServerLink').href = settings.cloudServerUrl;
  }
  if (settings.tgBotToken) document.getElementById('tgBotToken').value = settings.tgBotToken;
  if (settings.tgChatId) document.getElementById('tgChatId').value = settings.tgChatId;
  if (settings.waProvider) document.getElementById('waProvider').value = settings.waProvider;
  if (settings.waApiUrl) document.getElementById('waApiUrl').value = settings.waApiUrl;
  if (settings.waApiKey) document.getElementById('waApiKey').value = settings.waApiKey;
  if (settings.waDeviceId) document.getElementById('waDeviceId').value = settings.waDeviceId;
  if (settings.waChatId) document.getElementById('waChatId').value = settings.waChatId;

  // Save settings
  document.getElementById('saveSettingsBtn').addEventListener('click', async () => {
    const newSettings = {
      settingsSource,
      cloudServerUrl: document.getElementById('cloudServerUrl').value.trim() || 'https://bharatchhatre.com/changedetector/',
      tgBotToken: document.getElementById('tgBotToken').value.trim(),
      tgChatId: document.getElementById('tgChatId').value.trim(),
      waProvider: document.getElementById('waProvider').value,
      waApiUrl: document.getElementById('waApiUrl').value.trim(),
      waApiKey: document.getElementById('waApiKey').value.trim(),
      waDeviceId: document.getElementById('waDeviceId').value.trim(),
      waChatId: document.getElementById('waChatId').value.trim(),
    };
    await chrome.storage.local.set({ cm_settings: newSettings });
    document.getElementById('openServerLink').href = newSettings.cloudServerUrl;
    const msg = document.getElementById('settingsSavedMsg');
    msg.style.display = 'block';
    setTimeout(() => { msg.style.display = 'none'; }, 2000);
  });

  // Load existing job or draft for this tab
  const job = stored[`tab_job_${tabId}`] || stored[`draft_job_${tabId}`];
  if (job) {
    isRunning = !!job.active;
    execMode = job.execMode || 'local';
    actionMode = job.actionMode || 'monitor';
    document.getElementById('intervalSeconds').value = job.intervalSeconds || 60;
    document.getElementById('focusMode').value = job.focusMode || 'background';
    document.getElementById('clickSelectorValue').value = job.clickSelector || '';
    selectorTypeEl.value = job.selectorType || 'full';
    selectorValueEl.value = job.selectorValue || '';
    document.getElementById('notifyBrowser').checked = job.notifyBrowser !== false;
    document.getElementById('notifyTelegram').checked = !!job.notifyTelegram;
    document.getElementById('notifyWhatsapp').checked = !!job.notifyWhatsapp;

    document.querySelectorAll('[data-exec]').forEach(b => b.classList.toggle('active', b.dataset.exec === execMode));
    document.querySelectorAll('[data-action]').forEach(b => b.classList.toggle('active', b.dataset.action === actionMode));
  }

  // Check if user just picked a target element on this tab
  const picked = stored[`picked_${tabId}`];
  if (picked) {
    if (actionMode === 'refresh_only') actionMode = 'monitor';
    document.querySelectorAll('[data-action]').forEach(b => b.classList.toggle('active', b.dataset.action === actionMode));
    selectorTypeEl.value = 'css';
    selectorValueEl.value = picked;
    await chrome.storage.local.remove(`picked_${tabId}`);
  }

  // Check if user just picked a click button on this tab
  const pickedClick = stored[`picked_click_${tabId}`];
  if (pickedClick) {
    actionMode = 'click_button';
    document.querySelectorAll('[data-action]').forEach(b => b.classList.toggle('active', b.dataset.action === 'click_button'));
    document.getElementById('clickSelectorValue').value = pickedClick;
    await chrome.storage.local.remove(`picked_click_${tabId}`);
  }

  updateUI();

  async function saveDraft() {
    if (!tabId) return;
    await chrome.storage.local.set({
      [`draft_job_${tabId}`]: {
        execMode,
        actionMode,
        intervalSeconds: parseInt(document.getElementById('intervalSeconds').value, 10) || 60,
        focusMode: document.getElementById('focusMode').value,
        clickSelector: document.getElementById('clickSelectorValue').value.trim(),
        selectorType: selectorTypeEl.value,
        selectorValue: selectorValueEl.value.trim(),
        notifyBrowser: document.getElementById('notifyBrowser').checked,
        notifyTelegram: document.getElementById('notifyTelegram').checked,
        notifyWhatsapp: document.getElementById('notifyWhatsapp').checked,
        active: isRunning
      }
    });
  }

  // Pick Button to Click
  document.getElementById('pickClickBtn').addEventListener('click', async () => {
    if (!tabId) return;
    await saveDraft();
    await chrome.scripting.executeScript({
      target: { tabId },
      files: ['content.js']
    });
    chrome.tabs.sendMessage(tabId, { type: 'START_PICKER', tabId, pickKey: 'picked_click' });
    window.close();
  });

  // Pick Target Element to Monitor
  document.getElementById('pickElementBtn').addEventListener('click', async () => {
    if (!tabId) return;
    await saveDraft();
    await chrome.scripting.executeScript({
      target: { tabId },
      files: ['content.js']
    });
    chrome.tabs.sendMessage(tabId, { type: 'START_PICKER', tabId, pickKey: 'picked' });
    window.close();
  });

  // Start / Stop button
  document.getElementById('startStopBtn').addEventListener('click', async () => {
    if (!tabId) return;

    if (isRunning) {
      await chrome.runtime.sendMessage({ type: 'STOP_JOB', tabId });
      isRunning = false;
      updateUI();
      return;
    }

    const intervalSeconds = Math.max(5, parseInt(document.getElementById('intervalSeconds').value, 10) || 60);
    const jobConfig = {
      tabId,
      url: tabUrl,
      title: tab?.title || tabUrl,
      execMode,
      actionMode,
      intervalSeconds,
      focusMode: document.getElementById('focusMode').value,
      clickSelector: document.getElementById('clickSelectorValue').value.trim(),
      selectorType: selectorTypeEl.value,
      selectorValue: selectorValueEl.value.trim(),
      notifyBrowser: document.getElementById('notifyBrowser').checked,
      notifyTelegram: document.getElementById('notifyTelegram').checked,
      notifyWhatsapp: document.getElementById('notifyWhatsapp').checked,
      active: true
    };

    if (execMode === 'cloud') {
      const btn = document.getElementById('startStopBtn');
      btn.disabled = true;
      btn.textContent = 'Sending to Cloud...';
      const resp = await chrome.runtime.sendMessage({ type: 'SEND_TO_CLOUD', job: jobConfig });
      btn.disabled = false;
      if (resp && resp.success) {
        alert('✅ Monitor added to ChangeMonitor Cloud!');
        updateUI();
      } else {
        alert('❌ Cloud Error: ' + (resp?.error || 'Make sure you are logged into ChangeMonitor in this browser.'));
        updateUI();
      }
      return;
    }

    // Local Browser Mode
    await chrome.runtime.sendMessage({ type: 'START_JOB', job: jobConfig });
    isRunning = true;
    updateUI();
  });
});
