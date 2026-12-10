/**
 * @file
 * Live preview and save notices from the editing sidebar to its host page.
 */

/**
 * @param {object} $
 *   jQuery.
 * @param {object} Drupal
 *   The Drupal global.
 * @param {Function} once
 *   The once() helper.
 */
(($, Drupal, once) => {
  const DELAY = 250;
  // While the previous live preview request still runs, core drops a new
  // trigger, so the last change would never reach the preview.
  const RETRY = 100;

  /**
   * Posts a protocol message to the host page, which is same-origin.
   *
   * @param {object} message
   *   The message, without its version.
   */
  const notify = (message) => {
    window.parent.postMessage({ v: 1, ...message }, window.location.origin);
  };

  Drupal.behaviors.headlessFrontendEditingSidebar = {
    attach(context) {
      once('hfe-live', 'form.hfe-form', context).forEach((form) => {
        const button = form.querySelector('.hfe-live');
        let timer;
        // The target of the last input or change event.
        let typed;
        const live = () => {
          const ajax = Drupal.ajax.instances.find(
            (instance) => instance?.element === button,
          );
          if (ajax?.ajaxing) {
            timer = setTimeout(live, RETRY);
            return;
          }
          $(button).trigger('hfe:live');
        };
        const schedule = (event) => {
          if (event.target === button) {
            return;
          }
          if (event.type !== 'formUpdated') {
            typed = event.target;
          } else if (event.target === typed) {
            // Core repeats the last input or change 300 ms later: that copy
            // would delay the preview, or send it a second time.
            return;
          }
          clearTimeout(timer);
          timer = setTimeout(live, DELAY);
        };
        // jQuery also catches changes that scripts trigger through jQuery.
        // CKEditor 5 only reports changes through formUpdated.
        $(form).on('input change formUpdated', schedule);
      });
      once('hfe-saved', '.hfe-saved', context).forEach((saved) => {
        notify({
          type: 'hfe:saved',
          message: saved.getAttribute('data-hfe-message') || '',
        });
      });
    },
  };

  /**
   * Ajax command: shows the live preview path in the frontend preview.
   *
   * @param {Drupal.Ajax} ajax
   *   The Drupal Ajax object.
   * @param {object} response
   *   The response, with the preview path.
   */
  Drupal.AjaxCommands.prototype.hfeLivePreview = (ajax, response) => {
    notify({ type: 'hfe:live', path: response.path });
  };
})(jQuery, Drupal, once);
