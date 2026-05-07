document.addEventListener('DOMContentLoaded', () => {
  if (typeof window.smoothccAdmin === 'undefined') {
    return;
  }

  const ajaxUrl = String(window.smoothccAdmin.ajaxUrl || '');
  const nonce = String(window.smoothccAdmin.nonce || '');
  const pollInterval = Number(window.smoothccAdmin.pollInterval || 1500);
  const accessTokensMenuSlug = String(window.smoothccAdmin.accessTokensMenuSlug || '').trim();
  const projectAccessTokensUrl = String(window.smoothccAdmin.projectAccessTokensUrl || '').trim();
  const hasProtectedAssets = Boolean(window.smoothccAdmin.hasProtectedAssets);

  if (accessTokensMenuSlug && projectAccessTokensUrl && hasProtectedAssets) {
    const selector = `#toplevel_page_smooth-cdn-connector a[href*="page=${accessTokensMenuSlug}"]`;
    const link = document.querySelector(selector);
    if (link) {
      link.setAttribute('href', projectAccessTokensUrl);
      link.setAttribute('target', '_blank');
      link.setAttribute('rel', 'noopener noreferrer');
    }
  }

  if (!ajaxUrl || !nonce) {
    return;
  }

  const authButton = document.getElementById('smoothcc-start-auth');
  const authStatus = document.getElementById('smoothcc-auth-status');
  const guestPrivacyRow = document.getElementById('smoothcc-guest-privacy-row');
  const modeInputs = Array.from(document.querySelectorAll('input[name="connection_mode"]'));
  const privacyInput = document.querySelector('input[name="privacy_accepted"]');

  function currentMode() {
    const checked = document.querySelector('input[name="connection_mode"]:checked');
    return checked ? String(checked.value || 'account') : 'account';
  }

  function privacyAccepted() {
    return currentMode() === 'guest' && Boolean(privacyInput && privacyInput.checked);
  }

  function toggleGuestPrivacyRow() {
    if (!guestPrivacyRow) {
      return;
    }

    const isGuest = currentMode() === 'guest';
    guestPrivacyRow.hidden = !isGuest;

    if (privacyInput) {
      privacyInput.disabled = !isGuest;
    }

    if (authButton) {
      authButton.disabled = isGuest && !privacyAccepted();
    }
  }

  modeInputs.forEach((input) => {
    input.addEventListener('change', toggleGuestPrivacyRow);
  });

  if (privacyInput) {
    privacyInput.addEventListener('change', toggleGuestPrivacyRow);
  }

  toggleGuestPrivacyRow();

  function setAuthStatus(message, isError = false) {
    if (!authStatus) {
      return;
    }

    authStatus.textContent = message;
    authStatus.style.color = isError ? '#d63638' : '';
  }

  function formatApiError(data, fallback) {
    if (!data || typeof data !== 'object') {
      return fallback;
    }

    const parts = [];
    const message = String(data.message || '').trim();
    const details = String(data.details || '').trim();
    const code = Number(data.code || 0);

    if (message) {
      parts.push(message);
    } else if (fallback) {
      parts.push(fallback);
    }

    if (Number.isFinite(code) && code > 0) {
      parts.push(`HTTP ${code}`);
    }

    if (details) {
      parts.push(details);
    }

    return parts.join(' | ') || fallback;
  }

  async function postAction(payload) {
    const response = await fetch(ajaxUrl, {
      method: 'POST',
      credentials: 'same-origin',
      headers: {
        Accept: 'application/json',
        'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8',
      },
      body: new URLSearchParams(payload).toString(),
    });

    const data = await response.json();
    return data;
  }

  async function pollAuth(sessionKey) {
    const payload = await postAction({
      action: 'smoothcc_auth_poll',
      nonce,
      session_key: sessionKey,
      mode: currentMode(),
    });

    if (!payload || !payload.success) {
      const message = payload && payload.data && payload.data.message ? String(payload.data.message) : 'Authentication failed.';
      setAuthStatus(message, true);
      return;
    }

    const data = payload.data || {};
    const status = String(data.status || '').trim();

    if (data.complete) {
      window.location.href = String(data.redirectUrl || window.location.href);
      return;
    }

    if (status === 'pending' || status === '') {
      setAuthStatus('Waiting for Smooth CDN authentication...');
      window.setTimeout(() => {
        void pollAuth(sessionKey);
      }, pollInterval);
      return;
    }

    if (status === 'expired') {
      setAuthStatus('Login session expired. Start authentication again.', true);
      authButton.disabled = false;
      toggleGuestPrivacyRow();
      return;
    }

    if (status === 'already_active') {
      setAuthStatus('This login session was already used. Start authentication again.', true);
      authButton.disabled = false;
      toggleGuestPrivacyRow();
      return;
    }

    if (status === 'unknown_state') {
      const rawStatus = String(data.raw_status || '').trim();
      setAuthStatus(rawStatus ? `Unexpected login status: ${rawStatus}` : 'Unexpected login status.', true);
      authButton.disabled = false;
      toggleGuestPrivacyRow();
      return;
    }

    window.setTimeout(() => {
      void pollAuth(sessionKey);
    }, pollInterval);
  }

  if (authButton) {
    authButton.addEventListener('click', async () => {
      authButton.disabled = true;
      setAuthStatus('Starting authentication...');

      const payload = await postAction({
        action: 'smoothcc_auth_start',
        nonce,
        mode: currentMode(),
        privacy_accepted: privacyAccepted() ? '1' : '0',
      });

      if (!payload || !payload.success) {
        const message = payload && payload.data && payload.data.message ? String(payload.data.message) : 'Could not start authentication.';
        setAuthStatus(message, true);
        authButton.disabled = false;
        toggleGuestPrivacyRow();
        return;
      }

      const data = payload.data || {};
      const verificationUrl = String(data.verification_url || data.verificationUrl || '');
      const shouldOpenBrowser = Boolean(data.should_open_browser || data.shouldOpenBrowser);
      if (verificationUrl && shouldOpenBrowser) {
        window.open(verificationUrl, '_blank', 'noopener,noreferrer');
      }

      setAuthStatus(String(data.status || 'Waiting for authentication...'));
      void pollAuth(String(data.sessionKey || ''));
    });
  }

  const showAccessTokenButton = document.getElementById('smoothcc-show-access-token');
  const projectAccessTokenEl = document.getElementById('smoothcc-project-access-token');
  const projectAccessTokenStatusEl = document.getElementById('smoothcc-project-access-token-status');

  function setProjectAccessTokenStatus(text, isError = false) {
    if (!projectAccessTokenStatusEl) {
      return;
    }

    projectAccessTokenStatusEl.textContent = text;
    projectAccessTokenStatusEl.style.color = isError ? '#d63638' : '';
  }

  if (showAccessTokenButton && projectAccessTokenEl) {
    const originalLabel = String(showAccessTokenButton.textContent || '').trim() || 'Show access token';

    showAccessTokenButton.addEventListener('click', async () => {
      const projectId = String(showAccessTokenButton.getAttribute('data-project-id') || '').trim();
      if (!projectId) {
        setProjectAccessTokenStatus('Project ID is missing.', true);
        return;
      }

      showAccessTokenButton.disabled = true;
      showAccessTokenButton.textContent = 'Loading...';
      setProjectAccessTokenStatus('Fetching project token...');

      let payload;
      try {
        payload = await postAction({
          action: 'smoothcc_fetch_project_access_token',
          nonce,
          project_id: projectId,
        });
      } catch (error) {
        setProjectAccessTokenStatus('Could not fetch project token (network).', true);
        showAccessTokenButton.disabled = false;
        showAccessTokenButton.textContent = originalLabel;
        return;
      }

      if (!payload || !payload.success || !payload.data) {
        const data = payload && payload.data ? payload.data : null;
        setProjectAccessTokenStatus(formatApiError(data, 'Could not fetch project token.'), true);
        showAccessTokenButton.disabled = false;
        showAccessTokenButton.textContent = originalLabel;
        return;
      }

      const projectAccessToken = String(payload.data.access_token || '').trim();
      if (!projectAccessToken) {
        setProjectAccessTokenStatus('Project token is empty in API response.', true);
        showAccessTokenButton.disabled = false;
        showAccessTokenButton.textContent = originalLabel;
        return;
      }

      projectAccessTokenEl.textContent = projectAccessToken;
      setProjectAccessTokenStatus('');
      showAccessTokenButton.remove();
    });
  }

  document.addEventListener('click', (event) => {
    const button = event.target instanceof Element ? event.target.closest('.smoothcc-open-protected-asset') : null;
    if (!button) {
      return;
    }

    event.preventDefault();

    const projectId = String(button.getAttribute('data-project-id') || '').trim();
    const publicUrl = String(button.getAttribute('data-public-url') || '').trim();
    const loadingLabel = String(button.getAttribute('data-loading-label') || 'Opening...');
    const errorLabel = String(button.getAttribute('data-error-label') || 'Could not open protected asset.');
    const originalLabel = String(button.textContent || '').trim() || 'Show protected assets';

    if (!projectId || !publicUrl) {
      window.alert(errorLabel);
      return;
    }

    button.disabled = true;
    button.textContent = loadingLabel;

    void postAction({
      action: 'smoothcc_fetch_project_access_token',
      nonce,
      project_id: projectId,
    }).then((payload) => {
      if (!payload || !payload.success || !payload.data) {
        const data = payload && payload.data ? payload.data : null;
        window.alert(formatApiError(data, errorLabel));
        button.disabled = false;
        button.textContent = originalLabel;
        return;
      }

      const accessToken = String(payload.data.access_token || '').trim();
      if (!accessToken) {
        window.alert('Project token is empty in API response.');
        button.disabled = false;
        button.textContent = originalLabel;
        return;
      }

      const url = new URL(publicUrl, window.location.origin);
      url.searchParams.set('t', accessToken);
      window.open(String(url), '_blank', 'noopener,noreferrer');
      button.disabled = false;
      button.textContent = originalLabel;
    }).catch(() => {
      window.alert(`${errorLabel} (network)`);
      button.disabled = false;
      button.textContent = originalLabel;
    });
  });

  window.smoothccRevokeAccess = (button) => {
    const accessId = String(button.getAttribute('data-access-id') || '').trim();
    const confirmMessage = String(button.getAttribute('data-confirm-message') || 'Are you sure you want to revoke this access?');
    const loadingLabel = String(button.getAttribute('data-loading-label') || 'Revoking...');
    const originalLabel = String(button.textContent || '').trim() || 'Revoke';

    if (!accessId) {
      return false;
    }

    if (!window.confirm(confirmMessage)) {
      return false;
    }

    button.disabled = true;
    button.textContent = loadingLabel;

    void postAction({
      action: 'smoothcc_revoke_access',
      nonce,
      access_id: accessId,
    }).then((payload) => {
      if (!payload || !payload.success) {
        const data = payload && payload.data ? payload.data : null;
        window.alert(formatApiError(data, 'Could not revoke access.'));
        button.disabled = false;
        button.textContent = originalLabel;
        return;
      }

      window.location.reload();
    }).catch(() => {
      window.alert('Could not revoke access (network).');
      button.disabled = false;
      button.textContent = originalLabel;
    });

    return false;
  };

  async function copyText(text) {
    if (navigator.clipboard && typeof navigator.clipboard.writeText === 'function') {
      await navigator.clipboard.writeText(text);
      return true;
    }

    const textarea = document.createElement('textarea');
    textarea.value = text;
    textarea.setAttribute('readonly', '');
    textarea.style.position = 'fixed';
    textarea.style.left = '-9999px';
    document.body.appendChild(textarea);
    textarea.focus();
    textarea.select();
    const copied = document.execCommand('copy');
    document.body.removeChild(textarea);
    return copied;
  }

  document.addEventListener('click', (event) => {
    const target = event.target instanceof Element ? event.target.closest('.smoothcc-copy-url') : null;
    if (!target) {
      return;
    }

    event.preventDefault();
    const url = String(target.getAttribute('data-copy-url') || '');
    const copyLabel = String(target.getAttribute('data-copy-label') || 'Copy URL');
    const copiedLabel = String(target.getAttribute('data-copied-label') || 'Copied');

    void copyText(url).then((copied) => {
      target.textContent = copied ? copiedLabel : 'Copy failed';
      window.setTimeout(() => {
        target.textContent = copyLabel;
      }, 1200);
    });
  });

  const selectionForms = Array.from(document.querySelectorAll('form[data-smoothcc-selection-key], form > [data-smoothcc-selection-key]')).map((node) => {
    if (node instanceof HTMLFormElement) {
      return { form: node, holder: node };
    }

    const form = node.closest('form');
    return form ? { form, holder: node } : null;
  }).filter(Boolean);

  function loadSelection(key) {
    if (!key) {
      return new Set();
    }

    try {
      const stored = window.sessionStorage.getItem(key);
      const parsed = stored ? JSON.parse(stored) : [];
      if (!Array.isArray(parsed)) {
        return new Set();
      }

      return new Set(parsed.map((value) => String(value)).filter(Boolean));
    } catch (error) {
      return new Set();
    }
  }

  function saveSelection(key, values) {
    if (!key) {
      return;
    }

    try {
      window.sessionStorage.setItem(key, JSON.stringify(Array.from(values)));
    } catch (error) {
      // Ignore storage issues.
    }
  }

  selectionForms.forEach((entry) => {
    const form = entry.form instanceof HTMLFormElement ? entry.form : null;
    const holder = entry.holder instanceof Element ? entry.holder : null;

    if (!form || !holder) {
      return;
    }

    const selectionKey = String(holder.getAttribute('data-smoothcc-selection-key') || '').trim();
    if (!selectionKey) {
      return;
    }

    const hiddenInput = form.querySelector('input[name="smoothcc_selected_attachment_ids"]');
    const rowCheckboxes = Array.from(form.querySelectorAll('input[name="attachment_ids[]"]'));
    const toggleAllCheckboxes = Array.from(form.querySelectorAll('th.check-column input[type="checkbox"]'));
    const selected = loadSelection(selectionKey);

    function syncHiddenInput() {
      if (hiddenInput instanceof HTMLInputElement) {
        hiddenInput.value = Array.from(selected).join(',');
      }
    }

    function syncToggleAll() {
      if (rowCheckboxes.length === 0) {
        toggleAllCheckboxes.forEach((checkbox) => {
          checkbox.checked = false;
          checkbox.indeterminate = false;
        });
        return;
      }

      const checkedCount = rowCheckboxes.filter((checkbox) => checkbox.checked).length;
      toggleAllCheckboxes.forEach((checkbox) => {
        checkbox.checked = checkedCount > 0 && checkedCount === rowCheckboxes.length;
        checkbox.indeterminate = checkedCount > 0 && checkedCount < rowCheckboxes.length;
      });
    }

    function syncRowCheckboxes() {
      rowCheckboxes.forEach((checkbox) => {
        const value = String(checkbox.value || '').trim();
        checkbox.checked = value !== '' && selected.has(value);
      });

      syncToggleAll();
      syncHiddenInput();
    }

    rowCheckboxes.forEach((checkbox) => {
      checkbox.addEventListener('change', () => {
        const value = String(checkbox.value || '').trim();
        if (!value) {
          return;
        }

        if (checkbox.checked) {
          selected.add(value);
        } else {
          selected.delete(value);
        }

        saveSelection(selectionKey, selected);
        syncToggleAll();
        syncHiddenInput();
      });
    });

    toggleAllCheckboxes.forEach((checkbox) => {
      checkbox.addEventListener('change', () => {
        rowCheckboxes.forEach((rowCheckbox) => {
          rowCheckbox.checked = checkbox.checked;
          const value = String(rowCheckbox.value || '').trim();
          if (!value) {
            return;
          }

          if (checkbox.checked) {
            selected.add(value);
          } else {
            selected.delete(value);
          }
        });

        saveSelection(selectionKey, selected);
        syncToggleAll();
        syncHiddenInput();
      });
    });

    form.addEventListener('submit', () => {
      syncHiddenInput();
      window.setTimeout(() => {
        try {
          window.sessionStorage.removeItem(selectionKey);
        } catch (error) {
          // Ignore storage issues.
        }
      }, 0);
    });

    syncRowCheckboxes();
  });

  function renderMessages(listElement, messages) {
    if (!listElement) {
      return;
    }

    listElement.innerHTML = '';
    messages.forEach((message) => {
      const item = document.createElement('li');
      item.textContent = String(message);
      listElement.appendChild(item);
    });
  }

  const syncRoot = document.getElementById('smoothcc-sync-progress-root');
  if (syncRoot) {
    const syncToken = String(syncRoot.getAttribute('data-sync-token') || '');
    const syncStatus = document.getElementById('smoothcc-sync-status');
    const progressBar = document.getElementById('smoothcc-sync-progress-bar');
    const progressText = document.getElementById('smoothcc-sync-progress-text');
    const remainingEl = document.getElementById('smoothcc-sync-remaining');
    const processedEl = document.getElementById('smoothcc-sync-processed');
    const syncedEl = document.getElementById('smoothcc-sync-synced');
    const failedEl = document.getElementById('smoothcc-sync-failed');
    const skippedEl = document.getElementById('smoothcc-sync-skipped');
    const errorsWrap = document.getElementById('smoothcc-sync-errors');
    const errorsList = document.getElementById('smoothcc-sync-error-list');
    let syncCompleted = false;

    function handleSyncBeforeUnload(event) {
      if (syncCompleted) {
        return undefined;
      }

      const message = 'Sync is still running. Are you sure you want to leave this page?';
      event.preventDefault();
      event.returnValue = message;
      return message;
    }

    window.addEventListener('beforeunload', handleSyncBeforeUnload);

    const runSyncChunk = async () => {
      const payload = await postAction({
        action: 'smoothcc_sync_process_chunk',
        nonce,
        sync_token: syncToken,
      });

      if (!payload || !payload.success) {
        const message = payload && payload.data && payload.data.message ? String(payload.data.message) : 'Could not process sync chunk.';
        if (syncStatus) {
          syncStatus.textContent = message;
          syncStatus.style.color = '#d63638';
        }
        return;
      }

      const data = payload.data || {};
      const progress = Number(data.progress || 0);
      const processed = Number(data.processed || 0);
      const total = Number(data.total || 0);

      if (syncStatus) {
        syncStatus.textContent = data.complete ? 'Sync completed.' : 'Sync in progress...';
      }
      if (progressBar) {
        progressBar.style.width = `${Math.max(0, Math.min(100, progress))}%`;
      }
      if (progressText) {
        progressText.textContent = `${Math.max(0, Math.min(100, progress))}% (${processed}/${total})`;
      }
      if (remainingEl) remainingEl.textContent = String(data.remaining || 0);
      if (processedEl) processedEl.textContent = String(processed);
      if (syncedEl) syncedEl.textContent = String(data.synced || 0);
      if (failedEl) failedEl.textContent = String(data.failed || 0);
      if (skippedEl) skippedEl.textContent = String(data.skipped || 0);

      const errors = Array.isArray(data.errors) ? data.errors : [];
      if (errorsWrap) {
        errorsWrap.hidden = errors.length === 0;
      }
      renderMessages(errorsList, errors);

      if (data.complete) {
        syncCompleted = true;
        window.removeEventListener('beforeunload', handleSyncBeforeUnload);
        window.setTimeout(() => {
          window.location.href = String(data.redirectUrl || window.location.href);
        }, 800);
        return;
      }

      window.setTimeout(() => {
        void runSyncChunk();
      }, pollInterval);
    };

    void runSyncChunk();
  }

  const purgeRoot = document.getElementById('smoothcc-purge-progress-root');
  if (purgeRoot) {
    const purgeToken = String(purgeRoot.getAttribute('data-purge-token') || '');
    const purgeStatus = document.getElementById('smoothcc-purge-status');
    const progressBar = document.getElementById('smoothcc-purge-progress-bar');
    const progressText = document.getElementById('smoothcc-purge-progress-text');
    const remainingEl = document.getElementById('smoothcc-purge-remaining');
    const deletedEl = document.getElementById('smoothcc-purge-deleted');
    const disabledEl = document.getElementById('smoothcc-purge-disabled');
    const failedEl = document.getElementById('smoothcc-purge-failed');
    const errorsWrap = document.getElementById('smoothcc-purge-errors');
    const errorsList = document.getElementById('smoothcc-purge-error-list');
    let purgeCompleted = false;

    function handlePurgeBeforeUnload(event) {
      if (purgeCompleted) {
        return undefined;
      }

      const message = 'Purge is still running. Are you sure you want to leave this page?';
      event.preventDefault();
      event.returnValue = message;
      return message;
    }

    window.addEventListener('beforeunload', handlePurgeBeforeUnload);

    const runPurgeChunk = async () => {
      const payload = await postAction({
        action: 'smoothcc_purge_process_chunk',
        nonce,
        purge_token: purgeToken,
      });

      if (!payload || !payload.success) {
        const message = payload && payload.data && payload.data.message ? String(payload.data.message) : 'Could not process purge chunk.';
        if (purgeStatus) {
          purgeStatus.textContent = message;
          purgeStatus.style.color = '#d63638';
        }
        return;
      }

      const data = payload.data || {};
      const progress = Number(data.progress || 0);
      const processed = Number(data.processed || 0);
      const total = Number(data.total || 0);

      if (purgeStatus) {
        purgeStatus.textContent = data.complete ? 'Purge completed.' : 'Purge in progress...';
      }
      if (progressBar) {
        progressBar.style.width = `${Math.max(0, Math.min(100, progress))}%`;
      }
      if (progressText) {
        progressText.textContent = `${Math.max(0, Math.min(100, progress))}% (${processed}/${total})`;
      }
      if (remainingEl) remainingEl.textContent = String(data.remaining || 0);
      if (deletedEl) deletedEl.textContent = String(data.deleted || 0);
      if (disabledEl) disabledEl.textContent = String(data.disabled || 0);
      if (failedEl) failedEl.textContent = String(data.failed || 0);

      const errors = Array.isArray(data.errors) ? data.errors : [];
      if (errorsWrap) {
        errorsWrap.hidden = errors.length === 0;
      }
      renderMessages(errorsList, errors);

      if (data.complete) {
        purgeCompleted = true;
        window.removeEventListener('beforeunload', handlePurgeBeforeUnload);
        window.setTimeout(() => {
          window.location.href = String(data.redirectUrl || window.location.href);
        }, 800);
        return;
      }

      window.setTimeout(() => {
        void runPurgeChunk();
      }, pollInterval);
    };

    void runPurgeChunk();
  }

  const unsyncRoot = document.getElementById('smoothcc-unsync-progress-root');
  if (unsyncRoot) {
    const unsyncToken = String(unsyncRoot.getAttribute('data-unsync-token') || '');
    const unsyncStatus = document.getElementById('smoothcc-unsync-status');
    const progressBar = document.getElementById('smoothcc-unsync-progress-bar');
    const progressText = document.getElementById('smoothcc-unsync-progress-text');
    const remainingEl = document.getElementById('smoothcc-unsync-remaining');
    const deletedEl = document.getElementById('smoothcc-unsync-deleted');
    const failedEl = document.getElementById('smoothcc-unsync-failed');
    const errorsWrap = document.getElementById('smoothcc-unsync-errors');
    const errorsList = document.getElementById('smoothcc-unsync-error-list');
    let unsyncCompleted = false;

    function handleUnsyncBeforeUnload(event) {
      if (unsyncCompleted) {
        return undefined;
      }

      const message = 'Unsync is still running. Are you sure you want to leave this page?';
      event.preventDefault();
      event.returnValue = message;
      return message;
    }

    window.addEventListener('beforeunload', handleUnsyncBeforeUnload);

    const runUnsyncChunk = async () => {
      const payload = await postAction({
        action: 'smoothcc_unsync_process_chunk',
        nonce,
        unsync_token: unsyncToken,
      });

      if (!payload || !payload.success) {
        const message = payload && payload.data && payload.data.message ? String(payload.data.message) : 'Could not process unsync chunk.';
        if (unsyncStatus) {
          unsyncStatus.textContent = message;
          unsyncStatus.style.color = '#d63638';
        }
        return;
      }

      const data = payload.data || {};
      const progress = Number(data.progress || 0);
      const processed = Number(data.processed || 0);
      const total = Number(data.total || 0);

      if (unsyncStatus) {
        unsyncStatus.textContent = data.complete ? 'Unsync completed.' : 'Unsync in progress...';
      }
      if (progressBar) {
        progressBar.style.width = `${Math.max(0, Math.min(100, progress))}%`;
      }
      if (progressText) {
        progressText.textContent = `${Math.max(0, Math.min(100, progress))}% (${processed}/${total})`;
      }
      if (remainingEl) remainingEl.textContent = String(data.remaining || 0);
      if (deletedEl) deletedEl.textContent = String(data.deleted || 0);
      if (failedEl) failedEl.textContent = String(data.failed || 0);

      const errors = Array.isArray(data.errors) ? data.errors : [];
      if (errorsWrap) {
        errorsWrap.hidden = errors.length === 0;
      }
      renderMessages(errorsList, errors);

      if (data.complete) {
        unsyncCompleted = true;
        window.removeEventListener('beforeunload', handleUnsyncBeforeUnload);
        window.setTimeout(() => {
          window.location.href = String(data.redirectUrl || window.location.href);
        }, 800);
        return;
      }

      window.setTimeout(() => {
        void runUnsyncChunk();
      }, pollInterval);
    };

    void runUnsyncChunk();
  }

  const restoreRoot = document.getElementById('smoothcc-restore-progress-root');
  if (restoreRoot) {
    const restoreToken = String(restoreRoot.getAttribute('data-restore-token') || '');
    const settingsUrl = String(restoreRoot.getAttribute('data-settings-url') || '');
    const restoreStatus = document.getElementById('smoothcc-restore-status');
    const progressBar = document.getElementById('smoothcc-restore-progress-bar');
    const progressText = document.getElementById('smoothcc-restore-progress-text');
    const remainingEl = document.getElementById('smoothcc-restore-remaining');
    const processedEl = document.getElementById('smoothcc-restore-processed');
    const restoredEl = document.getElementById('smoothcc-restore-restored');
    const failedEl = document.getElementById('smoothcc-restore-failed');
    const errorsWrap = document.getElementById('smoothcc-restore-errors');
    const errorsList = document.getElementById('smoothcc-restore-error-list');
    let restoreCompleted = false;

    function handleRestoreBeforeUnload(event) {
      if (restoreCompleted) {
        return undefined;
      }

      const message = 'Restore is still running. Are you sure you want to leave this page?';
      event.preventDefault();
      event.returnValue = message;
      return message;
    }

    window.addEventListener('beforeunload', handleRestoreBeforeUnload);

    const runRestoreChunk = async () => {
      const payload = await postAction({
        action: 'smoothcc_restore_process_chunk',
        nonce,
        restore_token: restoreToken,
      });

      if (!payload || !payload.success) {
        const message = payload && payload.data && payload.data.message ? String(payload.data.message) : 'Could not process restore chunk.';
        if (restoreStatus) {
          restoreStatus.textContent = message;
          restoreStatus.style.color = '#d63638';
        }
        return;
      }

      const data = payload.data || {};
      const progress = Number(data.progress || 0);
      const processed = Number(data.processed || 0);
      const total = Number(data.total || 0);

      if (restoreStatus) {
        restoreStatus.textContent = data.complete ? 'Restore completed.' : 'Restore in progress...';
      }
      if (progressBar) {
        progressBar.style.width = `${Math.max(0, Math.min(100, progress))}%`;
      }
      if (progressText) {
        progressText.textContent = `${Math.max(0, Math.min(100, progress))}% (${processed}/${total})`;
      }
      if (remainingEl) remainingEl.textContent = String(data.remaining || 0);
      if (processedEl) processedEl.textContent = String(processed);
      if (restoredEl) restoredEl.textContent = String(data.restored || 0);
      if (failedEl) failedEl.textContent = String(data.failed || 0);

      const errors = Array.isArray(data.errors) ? data.errors : [];
      if (errorsWrap) {
        errorsWrap.hidden = errors.length === 0;
      }
      renderMessages(errorsList, errors);

      if (data.complete) {
        restoreCompleted = true;
        window.removeEventListener('beforeunload', handleRestoreBeforeUnload);
        if (data.redirectUrl) {
          window.setTimeout(() => {
            window.location.href = String(data.redirectUrl || settingsUrl || window.location.href);
          }, 1200);
        }
        return;
      }

      window.setTimeout(() => {
        void runRestoreChunk();
      }, 250);
    };

    void runRestoreChunk();
  }
});
