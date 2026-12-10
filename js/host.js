/**
 * @file
 * Panel, route sync and editing protocol for the decoupled frontend view tab.
 */

/**
 * @param {object} Drupal
 *   The Drupal global.
 * @param {object} drupalSettings
 *   The Drupal settings.
 * @param {Function} once
 *   The once() helper.
 */
((Drupal, drupalSettings, once) => {
  const TARGET =
    /^([a-z_]+):([0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12})(?::([a-z0-9_]+))?$/;
  const LANG = /^[a-z]{2,3}(?:-[a-z0-9]+)?$/;
  const LIVE =
    /^\/(?:[a-z]{2,3}(?:-[a-z0-9]+)?\/)?node\/preview\/[\w-]+\/full$/;

  const hfe = Drupal.headlessFrontendEditing || {};
  Drupal.headlessFrontendEditing = hfe;

  /**
   * Toolbar actions by id, called with a validated target and langcode.
   *
   * Other modules add their own: actions[id] = (target, lang) => {...}.
   */
  hfe.actions = hfe.actions || {};
  hfe.actions.edit = (target, lang) => {
    if (!hfe.confirmDiscard()) {
      return;
    }
    hfe.open(
      Drupal.url(
        `headless-frontend-editing/edit/${encodeURIComponent(lang)}/${encodeURIComponent(target)}`,
      ),
    );
  };

  const FLASH_KEY = 'headlessFrontendEditing.flash';
  const FLASH_TIME = 4000;
  // A preview token lasts 10 minutes (PreviewToken::TTL). It is reused for 5,
  // so a page shown with it still has 5 minutes to load what it needs.
  const TOKEN_REUSE = 300000;

  /**
   * Keeps a confirmation to show after the page reloads.
   *
   * @param {string} message
   *   Plain text, such as "Page saved.".
   */
  hfe.flash = (message) => {
    try {
      window.sessionStorage.setItem(FLASH_KEY, message);
    } catch (e) {
      // Not shown: the reload itself is the confirmation.
    }
  };

  /**
   * Shows a confirmation above the dock for a few seconds.
   *
   * @param {string} message
   *   Plain text.
   */
  const toast = (message) => {
    const element = document.createElement('div');
    element.className = 'hfe-toast';
    element.setAttribute('role', 'status');
    document.body.append(element);
    // Filled after insertion, so screen readers announce it.
    setTimeout(() => {
      element.textContent = message;
    }, 100);
    setTimeout(() => {
      element.classList.add('hfe-toast--out');
      element.addEventListener('animationend', () => element.remove());
      // Without animations (reduced motion), animationend never comes.
      setTimeout(() => element.remove(), 400);
    }, FLASH_TIME);
  };

  // Elements and settings are looked up on use: the message listener below is
  // registered before behaviors attach, so no early message is lost.
  const preview = () => document.querySelector('.hfe-preview');
  const editor = () => document.querySelector('.hfe-editor');
  const editorFrame = () => document.querySelector('.hfe-editor__frame');
  const settings = () => drupalSettings.headlessFrontendEditing || {};
  const frontendOrigin = () => new URL(settings().frontendOrigin).origin;

  // Whether the preview shows unsaved content from the sidebar.
  let live = false;
  // Whether the sidebar form changed since it loaded.
  let dirty = false;
  // Whether the sidebar is loading another page: until it loads, a live
  // preview from the page it replaces is stale.
  let replacing = false;
  // Counts show() calls: tokens can arrive out of order, the last call wins.
  let shows = 0;
  // The path last sent with hfe:show, until a frontend page reports it.
  let shown = null;
  // Whether that path was sent again already.
  let resent = false;
  // The page that reported last, by the id client.js sends in hfe:ready.
  let reporter = null;
  let csrfToken = null;
  // The last preview token request, and when it was sent.
  let previewToken = null;

  /**
   * Fails a fetch response that is not 2xx.
   *
   * @param {Response} response
   *   The response.
   *
   * @return {Response}
   *   The same response.
   */
  const ok = (response) => {
    if (!response.ok) {
      throw new Error(`${response.url}: HTTP ${response.status}`);
    }
    return response;
  };

  const warn = (error) => {
    // eslint-disable-next-line no-console
    console.warn('Headless frontend editing:', error);
  };

  /**
   * Returns the CSRF token for the describe request, fetched once.
   *
   * @return {Promise<string>}
   *   The token.
   */
  const csrf = () => {
    csrfToken =
      csrfToken ||
      fetch(Drupal.url('session/token'))
        .then(ok)
        .then((response) => response.text())
        .catch((error) => {
          csrfToken = null;
          throw error;
        });
    return csrfToken;
  };

  /**
   * Returns a preview token, fetched again once it is 5 minutes old.
   *
   * @return {Promise<string>}
   *   The token.
   */
  const token = () => {
    if (!previewToken || Date.now() - previewToken.time >= TOKEN_REUSE) {
      const request = {
        time: Date.now(),
        token: csrf()
          .then((csrfToken) =>
            fetch(settings().tokenUrl, {
              method: 'POST',
              cache: 'no-store',
              headers: { 'X-CSRF-Token': csrfToken },
            }),
          )
          .then(ok)
          .then((response) => response.json())
          .then((result) => result.token),
      };
      // A failed request is not reused.
      request.token.catch(() => {
        if (previewToken === request) {
          previewToken = null;
        }
      });
      previewToken = request;
    }
    return previewToken.token;
  };

  const toFrontend = (message) => {
    preview().contentWindow.postMessage({ v: 1, ...message }, frontendOrigin());
  };

  /**
   * Shows a path in the preview, with a preview token.
   *
   * A later call replaces one still waiting for its token.
   *
   * @param {string} path
   *   The frontend path.
   */
  const show = (path) => {
    shows += 1;
    // Until its token arrives there is nothing to send again: a page that
    // reports itself meanwhile gets this call's hfe:show.
    shown = null;
    resent = false;
    const call = shows;
    token()
      .then((value) => {
        // A form sent meanwhile left the page this live preview shows, and a
        // save removes it.
        if (call === shows && !(replacing && LIVE.test(path))) {
          shown = path;
          toFrontend({ type: 'hfe:show', path, token: value });
        }
      })
      .catch(warn);
  };

  /**
   * Shows the path sent last again when a frontend page reports another one.
   *
   * A page that loads before client.js listens misses hfe:show. Sent again
   * once, so a frontend that rewrites paths cannot loop. A page that reported
   * before listens already: its report crossed hfe:show, which it gets next.
   *
   * @param {*} path
   *   The path the frontend page reports in hfe:ready.
   * @param {*} page
   *   The id of the page that reports, if the client sends one.
   */
  const reshow = (path, page) => {
    const known = typeof page === 'string' && page === reporter;
    reporter = typeof page === 'string' ? page : null;
    if (path === shown) {
      shown = null;
    } else if (
      shown !== null &&
      typeof path === 'string' &&
      !resent &&
      !known
    ) {
      show(shown);
      resent = true;
    }
  };

  /**
   * Answers hfe:ready with the descriptions of the editable targets.
   *
   * @param {Array} targets
   *   The targets the frontend sent.
   */
  const describe = (targets) => {
    const valid = targets
      .filter(
        (target) =>
          target &&
          typeof target.id === 'string' &&
          typeof target.lang === 'string' &&
          TARGET.test(target.id) &&
          LANG.test(target.lang.toLowerCase()),
      )
      .map(({ id, lang }) => ({ id, lang: lang.toLowerCase() }));
    csrf()
      .then((token) =>
        fetch(settings().describeUrl, {
          method: 'POST',
          headers: {
            'X-CSRF-Token': token,
            'Content-Type': 'application/json',
          },
          body: JSON.stringify({ targets: valid }),
        }),
      )
      .then(ok)
      .then((response) => response.json())
      .then((result) =>
        toFrontend({ type: 'hfe:describe', targets: result.targets }),
      )
      .catch(warn);
  };

  /**
   * Asks whether unsaved changes in the sidebar may be discarded.
   *
   * @return {boolean}
   *   True when there are none, or the editor agrees to discard them.
   */
  hfe.confirmDiscard = () =>
    // eslint-disable-next-line no-alert
    !dirty || window.confirm(Drupal.t('Discard unsaved changes?'));

  const editorTitle = () => document.querySelector('.hfe-editor__title');

  /**
   * Shows the saved page again when the preview shows discarded changes.
   */
  const restore = () => {
    if (live) {
      live = false;
      show(settings().path);
    }
  };

  /**
   * Opens a page in the sidebar.
   *
   * The page it replaces is discarded, so the preview shows the saved page.
   *
   * @param {string} url
   *   The URL of a sidebar page.
   * @param {string} title
   *   The title to show until the page reports its own.
   */
  hfe.open = (url, title = '') => {
    const frame = editorFrame();
    if (!frame) {
      return;
    }
    if (editorTitle()) {
      editorTitle().textContent = title;
    }
    replacing = true;
    frame.src = url;
    editor().hidden = false;
    frame.focus();
    restore();
  };

  const hide = () => {
    editor().hidden = true;
    replacing = true;
    editorFrame().src = 'about:blank';
    dirty = false;
    preview().focus();
  };

  /**
   * Closes the sidebar, after confirming that unsaved changes may go.
   */
  const close = () => {
    if (!editor() || editor().hidden || !hfe.confirmDiscard()) {
      return;
    }
    hide();
    restore();
  };

  /**
   * Shows the page as saved: closes the sidebar and loads only the preview.
   *
   * The dock and settings are fetched again meanwhile, as a save can change
   * the title, status, tabs and tools in the dock, and the path. If that
   * fails, or the page is no longer editable, the host page loads again.
   *
   * @param {string} message
   *   The confirmation to show, in plain text.
   */
  hfe.saved = (message) => {
    hide();
    live = false;
    show(settings().path);
    toast(message);
    fetch(window.location.href, { cache: 'no-store' })
      .then(ok)
      .then((response) => response.text())
      .then((html) => {
        const page = new DOMParser().parseFromString(html, 'text/html');
        const panel = page.querySelector('.hfe-panel');
        const next = JSON.parse(
          page.querySelector('[data-drupal-selector="drupal-settings-json"]')
            ?.textContent || '{}',
        ).headlessFrontendEditing;
        if (!panel || !next?.editable) {
          throw new Error('The page is no longer editable here.');
        }
        document.querySelector('.hfe-panel').replaceWith(panel);
        document.title = page.title;
        const moved = next.path !== settings().path;
        drupalSettings.headlessFrontendEditing = next;
        // The saved page has another path, such as a new alias.
        if (moved) {
          show(next.path);
        }
        Drupal.attachBehaviors(panel, drupalSettings);
      })
      .catch((error) => {
        warn(error);
        hfe.flash(message);
        window.location.reload();
      });
  };

  const onEscape = (event) => {
    if (event.key === 'Escape' && !event.defaultPrevented) {
      close();
    }
  };

  window.addEventListener('message', (event) => {
    const data = event.data;
    const frame = preview();
    const sidebar = editorFrame();
    if (!data || data.v !== 1 || !settings().editable || !frame || !sidebar) {
      return;
    }
    if (
      event.origin === frontendOrigin() &&
      event.source === frame.contentWindow
    ) {
      const { actions } = hfe;
      if (data.type === 'hfe:ready' && Array.isArray(data.targets)) {
        describe(data.targets);
        reshow(data.path, data.page);
      } else if (
        data.type === 'hfe:action' &&
        typeof data.target === 'string' &&
        typeof data.lang === 'string' &&
        TARGET.test(data.target) &&
        LANG.test(data.lang.toLowerCase()) &&
        Object.hasOwn(actions, data.action) &&
        typeof actions[data.action] === 'function'
      ) {
        actions[data.action](data.target, data.lang.toLowerCase());
      }
    } else if (
      event.origin === window.location.origin &&
      event.source === sidebar.contentWindow
    ) {
      if (
        data.type === 'hfe:live' &&
        !replacing &&
        typeof data.path === 'string' &&
        LIVE.test(data.path)
      ) {
        live = true;
        show(data.path);
      } else if (data.type === 'hfe:saved') {
        hfe.saved(
          (typeof data.message === 'string' && data.message.trim()) ||
            Drupal.t('Saved.'),
        );
      }
    }
  });

  // The confirmation kept by hfe.flash() before the reload, above the dock.
  Drupal.behaviors.headlessFrontendEditingFlash = {
    attach(context) {
      once('hfe-flash', '.hfe-preview', context).forEach(() => {
        let message = null;
        try {
          message = window.sessionStorage.getItem(FLASH_KEY);
          window.sessionStorage.removeItem(FLASH_KEY);
        } catch (e) {
          return;
        }
        if (message) {
          toast(message);
        }
      });
    },
  };

  // The dock's menu: page status, tabs and link. Closes like a menu.
  Drupal.behaviors.headlessFrontendEditingPanel = {
    attach(context) {
      once('hfe-panel', '.hfe-panel__toggle', context).forEach((toggle) => {
        const body = document.getElementById(
          toggle.getAttribute('aria-controls'),
        );
        const set = (expanded) => {
          toggle.setAttribute('aria-expanded', expanded ? 'true' : 'false');
          body.hidden = !expanded;
        };
        toggle.addEventListener('click', () => set(body.hidden));
        document.addEventListener('click', (event) => {
          if (!toggle.contains(event.target) && !body.contains(event.target)) {
            set(false);
          }
        });
        // A click in the preview or sidebar iframe only blurs this window.
        window.addEventListener('blur', () => set(false));
        // Capture: runs before the editor's Escape, which closes the sidebar.
        document.addEventListener(
          'keydown',
          (event) => {
            if (event.key === 'Escape' && !body.hidden) {
              event.preventDefault();
              set(false);
              toggle.focus();
            }
          },
          true,
        );
      });
    },
  };

  // Panel tools, such as editing the whole page, open in the sidebar.
  Drupal.behaviors.headlessFrontendEditingTools = {
    attach(context) {
      once('hfe-tool', '[data-hfe-open]', context).forEach((button) => {
        button.addEventListener('click', () => {
          if (hfe.confirmDiscard()) {
            hfe.open(
              button.getAttribute('data-hfe-open'),
              button.getAttribute('data-hfe-title') ||
                button.textContent.trim(),
            );
          }
        });
      });
    },
  };

  Drupal.behaviors.headlessFrontendEditingRouteSync = {
    attach(context) {
      const settings = drupalSettings.headlessFrontendEditing;
      once('hfe-route-sync', '.hfe-preview', context).forEach((frame) => {
        const origin = new URL(settings.frontendOrigin).origin;
        window.addEventListener('message', (event) => {
          const data = event.data;
          if (
            event.origin !== origin ||
            event.source !== frame.contentWindow ||
            !data ||
            data.v !== 1 ||
            data.type !== 'hfe:navigate' ||
            typeof data.path !== 'string' ||
            !data.path.startsWith('/') ||
            /[\\\s]/.test(data.path)
          ) {
            return;
          }
          // Parsed, not matched: the URL parser drops tabs and newlines, so
          // "/\t/evil.com" would become "//evil.com", another site.
          let url;
          try {
            url = new URL(
              drupalSettings.path.baseUrl.replace(/\/$/, '') + data.path,
              window.location.origin,
            );
          } catch (e) {
            return;
          }
          if (
            url.origin !== window.location.origin ||
            url.pathname === window.location.pathname
          ) {
            return;
          }
          window.location.assign(url.pathname);
        });
      });
    },
  };

  Drupal.behaviors.headlessFrontendEditingProtocol = {
    attach(context) {
      once('hfe-protocol', '.hfe-editor', context).forEach((element) => {
        const frame = element.querySelector('.hfe-editor__frame');
        const changed = () => {
          dirty = true;
        };
        element
          .querySelector('.hfe-editor__close')
          .addEventListener('click', close);
        document.addEventListener('keydown', onEscape);
        frame.addEventListener('load', () => {
          replacing = false;
          const doc = frame.contentDocument;
          // A form shown again with errors (a failed save) still holds the
          // unsaved changes.
          dirty = !!doc?.querySelector(
            'form.hfe-form [aria-invalid="true"], .messages--error',
          );
          if (!doc) {
            return;
          }
          // The sidebar page's own heading names what is open.
          const heading = doc.querySelector('.hfe-sidebar-page__title');
          if (heading && editorTitle()) {
            editorTitle().textContent = heading.textContent.trim();
          }
          doc.addEventListener('keydown', onEscape);
          doc.addEventListener('input', changed);
          doc.addEventListener('change', changed);
          // A sent form loads another page too. Listened to on the document,
          // after core's handler that stops a second identical submit.
          doc.addEventListener('submit', (event) => {
            if (!event.defaultPrevented) {
              replacing = true;
            }
          });
          // CKEditor 5 only reports changes through this jQuery event.
          frame.contentWindow.jQuery?.(doc).on('formUpdated', changed);
        });
      });
    },
  };
})(Drupal, drupalSettings, once);
