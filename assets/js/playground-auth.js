document.addEventListener('DOMContentLoaded', () => {
  const prefix = 'smoothcc';
  const config = window[`${prefix}Admin`];
  if (!config || !/^\/scope(?::|%3a|%253a)[^/]+(?:\/|$)/i.test(window.location.pathname)) {
    return;
  }

  // Keep Playground in its scoped WordPress session. External PHP redirects can
  // inherit that scope; the CLI flow approves the account in a separate tab.
  const action = `${prefix}_start_account_connection`;
  let running = false;

  async function request(payload) {
    const response = await fetch(config.ajaxUrl, {
      method: 'POST',
      credentials: 'same-origin',
      headers: { 'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8' },
      body: new URLSearchParams({ nonce: config.nonce, mode: 'account', ...payload }).toString(),
    });
    const result = await response.json();
    if (!response.ok || !result.success) {
      throw new Error(result.data?.message || 'Could not connect to Smooth Bundle. Try again.');
    }
    return result.data || {};
  }

  async function connect(control, wizard) {
    if (running) return;
    running = true;
    control.disabled = true;
    const status = document.createElement('p');
    status.setAttribute('role', 'status');
    status.textContent = 'Starting authentication...';
    control.insertAdjacentElement('afterend', status);

    try {
      const session = await request({ action: `${prefix}_auth_start`, wizard });
      const url = new URL(session.verification_url);
      url.pathname = url.pathname.replace(/^\/+/, '/');
      if (url.protocol !== 'https:' || /^\/scope(?::|%3a|%253a)/i.test(url.pathname)) {
        throw new Error('Invalid Smooth Bundle authentication URL. Try again.');
      }
      // Open the final URL directly. Navigating a pre-opened blank WindowProxy
      // can be forbidden by Playground's sandbox permissions.
      let popup = null;
      try {
        popup = window.open(url.href, '_blank');
      } catch (error) {
        // Browser policy may reject the popup; keep authentication polling alive.
      }
      if (popup && popup !== window) {
        // Keep the handle to detect popup blocking, then sever the opener before
        // the new document loads. Passing noopener to open() returns null even on success.
        try { popup.opener = null; } catch (error) { /* The browser may already isolate the tab. */ }
        status.textContent = 'Waiting for Smooth Bundle authentication...';
      } else {
        status.textContent = 'Your browser blocked the login tab. ';
        const link = document.createElement('a');
        link.href = url.href;
        link.target = '_blank';
        link.rel = 'noopener noreferrer';
        link.className = 'button button-primary';
        link.textContent = 'Open Smooth Bundle';
        status.appendChild(link);
      }

      const deadline = Date.now() + 15 * 60 * 1000;
      while (Date.now() < deadline) {
        await new Promise((resolve) => window.setTimeout(resolve, config.pollInterval || 1500));
        const result = await request({
          action: `${prefix}_auth_poll`,
          session_key: session.sessionKey || '',
          key_id: session.key_id || '',
          wizard,
        });
        if (result.complete || result.status === 'active') {
          window.location.href = result.redirectUrl || window.location.href;
          return;
        }
        if (result.status !== 'pending') {
          throw new Error('Authentication session ended. Start authentication again.');
        }
      }
      throw new Error('Authentication session expired. Start authentication again.');
    } catch (error) {
      status.textContent = error.message || 'Could not connect to Smooth Bundle. Try again.';
    } finally {
      running = false;
      control.disabled = false;
    }
  }

  document.querySelectorAll(`form input[name="action"][value="${action}"]`).forEach((input) => {
    const form = input.form;
    form.addEventListener('submit', (event) => {
      event.preventDefault();
      const button = form.querySelector('[type="submit"]');
      void connect(button || form, form.querySelector('[name="wizard"]')?.value === '1' ? '1' : '0');
    });
  });
  document.querySelectorAll('a[href]').forEach((link) => {
    const url = new URL(link.href, window.location.href);
    if (url.searchParams.get('action') !== action) return;
    link.addEventListener('click', (event) => {
      event.preventDefault();
      void connect(link, url.searchParams.get('wizard') === '1' ? '1' : '0');
    });
  });
});
