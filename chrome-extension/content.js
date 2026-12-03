(() => {
  if (window.__cmContentLoaded) return;
  window.__cmContentLoaded = true;

  let pickerActive = false;
  let currentTabId = null;
  let currentPickKey = 'picked';
  let overlay = null;
  let lastHovered = null;

  function createOverlay() {
    if (overlay) return;
    overlay = document.createElement('div');
    overlay.style.position = 'fixed';
    overlay.style.pointerEvents = 'none';
    overlay.style.border = '2px solid #38bdf8';
    overlay.style.background = 'rgba(56, 189, 248, 0.15)';
    overlay.style.zIndex = '2147483647';
    overlay.style.transition = 'all 0.05s ease';
    overlay.style.borderRadius = '3px';
    document.body.appendChild(overlay);
  }

  function removeOverlay() {
    if (overlay && overlay.parentNode) {
      overlay.parentNode.removeChild(overlay);
    }
    overlay = null;
  }

  function generateSelector(el) {
    if (!el || el.nodeType !== 1) return '';
    if (el.id) return '#' + CSS.escape(el.id);

    const parts = [];
    let curr = el;
    while (curr && curr.nodeType === 1 && curr.tagName.toLowerCase() !== 'body') {
      let part = curr.tagName.toLowerCase();
      if (curr.classList && curr.classList.length > 0) {
        const classes = Array.from(curr.classList)
          .filter(c => c && !c.startsWith('cm-'))
          .slice(0, 2)
          .map(c => '.' + CSS.escape(c))
          .join('');
        if (classes) part += classes;
      }
      const parent = curr.parentElement;
      if (parent) {
        const siblings = Array.from(parent.children).filter(s => s.tagName === curr.tagName);
        if (siblings.length > 1) {
          const idx = siblings.indexOf(curr) + 1;
          part += `:nth-of-type(${idx})`;
        }
      }
      parts.unshift(part);
      if (parts.length >= 3) break;
      curr = curr.parentElement;
    }
    return parts.join(' > ');
  }

  function onMouseMove(e) {
    if (!pickerActive) return;
    const el = document.elementFromPoint(e.clientX, e.clientY);
    if (!el || el === overlay) return;
    lastHovered = el;
    const rect = el.getBoundingClientRect();
    overlay.style.top = rect.top + 'px';
    overlay.style.left = rect.left + 'px';
    overlay.style.width = rect.width + 'px';
    overlay.style.height = rect.height + 'px';
  }

  function onClick(e) {
    if (!pickerActive) return;
    e.preventDefault();
    e.stopPropagation();

    const selector = generateSelector(lastHovered || e.target);
    stopPicker();

    if (currentTabId && selector) {
      chrome.storage.local.set({ [`${currentPickKey}_${currentTabId}`]: selector }, () => {
        alert(`✅ Selected:\n${selector}\n\nRe-open the ChangeMonitor extension to continue.`);
      });
    }
  }

  function onKeyDown(e) {
    if (pickerActive && e.key === 'Escape') {
      stopPicker();
    }
  }

  function startPicker(tabId, pickKey = 'picked') {
    pickerActive = true;
    currentTabId = tabId;
    currentPickKey = pickKey;
    createOverlay();
    document.addEventListener('mousemove', onMouseMove, true);
    document.addEventListener('click', onClick, true);
    document.addEventListener('keydown', onKeyDown, true);
  }

  function stopPicker() {
    pickerActive = false;
    removeOverlay();
    document.removeEventListener('mousemove', onMouseMove, true);
    document.removeEventListener('click', onClick, true);
    document.removeEventListener('keydown', onKeyDown, true);
  }

  chrome.runtime.onMessage.addListener((msg, sender, sendResponse) => {
    if (msg.type === 'START_PICKER') {
      startPicker(msg.tabId, msg.pickKey || 'picked');
      sendResponse({ ok: true });
    }
  });
})();
