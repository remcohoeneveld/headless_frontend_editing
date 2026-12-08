/**
 * @file
 * Section actions (move, add, duplicate, delete) for paragraph targets.
 */

/**
 * @param {object} Drupal
 *   The Drupal global.
 * @param {object} drupalSettings
 *   The Drupal settings.
 */
((Drupal, drupalSettings) => {
  const PARAGRAPH = /^paragraph:([0-9a-f-]{36})$/;

  const hfe = Drupal.headlessFrontendEditing || {};
  Drupal.headlessFrontendEditing = hfe;
  hfe.actions = hfe.actions || {};

  /**
   * Returns the URL of a section route, or null for other targets.
   *
   * @param {string} target
   *   The target id.
   * @param {string} path
   *   The route path after the section's uuid.
   *
   * @return {string|null}
   *   The URL.
   */
  const url = (target, path) => {
    const match = PARAGRAPH.exec(target);
    return match
      ? Drupal.url(`headless-frontend-editing/paragraph/${match[1]}/${path}`)
      : null;
  };

  const ok = (response) => {
    if (!response.ok) {
      throw new Error(`${response.url}: HTTP ${response.status}`);
    }
    return response;
  };

  /**
   * Saves a section action at once, then reloads the preview.
   *
   * @param {string} target
   *   The target id.
   * @param {string} path
   *   The route path after the section's uuid.
   * @param {string} message
   *   The confirmation to show after the reload.
   */
  const save = (target, path, message) => {
    const { root } = drupalSettings.headlessFrontendEditing || {};
    const action = url(target, path);
    // Saved without a form to confirm: only right after a real click or key
    // press, which a script in the preview cannot fake.
    if (
      !action ||
      !root ||
      navigator.userActivation?.isActive === false ||
      !hfe.confirmDiscard()
    ) {
      return;
    }
    fetch(Drupal.url('session/token'))
      .then(ok)
      .then((response) => response.text())
      .then((token) =>
        fetch(`${action}?root=${encodeURIComponent(root)}`, {
          method: 'POST',
          headers: { 'X-CSRF-Token': token },
        }),
      )
      .then(ok)
      .then(() => {
        hfe.flash(message);
        window.location.reload();
      })
      .catch((error) => {
        // eslint-disable-next-line no-console
        console.warn('Headless frontend editing:', error);
      });
  };

  hfe.actions.up = (target) =>
    save(target, 'move/up', Drupal.t('Section moved.'));
  hfe.actions.down = (target) =>
    save(target, 'move/down', Drupal.t('Section moved.'));
  hfe.actions.duplicate = (target) =>
    save(target, 'duplicate', Drupal.t('Section duplicated.'));

  Object.entries({
    delete: 'delete',
    'add-before': 'add/before',
    'add-after': 'add/after',
  }).forEach(([id, path]) => {
    hfe.actions[id] = (target) => {
      const open = url(target, path);
      if (open && hfe.confirmDiscard()) {
        hfe.open(open);
      }
    };
  });
})(Drupal, drupalSettings);
