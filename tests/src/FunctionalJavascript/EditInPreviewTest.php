<?php

declare(strict_types=1);

namespace Drupal\Tests\headless_frontend_editing\FunctionalJavascript;

use Drupal\FunctionalJavascriptTests\WebDriverTestBase;
use Drupal\node\NodeInterface;
use Drupal\user\Entity\Role;
use Drupal\user\RoleInterface;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the overlay client and the editing protocol in a browser.
 */
#[Group('headless_frontend_editing')]
#[RunTestsInSeparateProcesses]
final class EditInPreviewTest extends WebDriverTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['node', 'headless_frontend_editing', 'headless_frontend_editing_test'];

  /**
   * {@inheritdoc}
   */
  protected $defaultTheme = 'stark';

  /**
   * The article shown in the preview.
   */
  private NodeInterface $node;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->drupalCreateContentType(['type' => 'article']);
    $this->node = $this->drupalCreateNode(['type' => 'article', 'title' => 'Original']);
    // The test module serves the frontend from Drupal itself.
    $this->config('headless_frontend_editing.settings')
      ->set('frontend_url', $this->baseUrl)
      ->set('preview_path', '/hfe-test/frontend')
      ->save();
    $this->drupalLogin($this->drupalCreateUser([
      'access content',
      'edit any article content',
      'use headless frontend editing',
    ]));
  }

  /**
   * Opens the node page and hovers the title in the preview.
   *
   * Leaves the session inside the preview iframe.
   */
  private function hoverTitle(): void {
    $this->drupalGet($this->node->toUrl());
    $this->enterFrame('hfe-preview');
    $this->assertSession()->waitForElement('css', 'h1')->mouseOver();
    $this->assertTrue($this->getSession()->wait(10000, "(() => { const toolbar = document.querySelector('[data-hfe-overlay]')?.shadowRoot.querySelector('.toolbar'); return !!toolbar && !toolbar.hidden && !!toolbar.querySelector('button'); })()"));
  }

  /**
   * Switches the session into the iframe with the given class.
   */
  private function enterFrame(string $class): void {
    $this->getSession()->switchToIFrame();
    $this->assertSession()->waitForElement('css', "iframe.$class");
    $this->getSession()->executeScript("document.querySelector('iframe.$class').name = '$class';");
    $this->getSession()->switchToIFrame($class);
  }

  /**
   * Returns a query parameter of the preview iframe's current URL.
   */
  private function previewParam(string $name): ?string {
    return $this->getSession()->evaluateScript("new URL(document.querySelector('.hfe-preview').contentWindow.location.href).searchParams.get('$name')");
  }

  /**
   * Tests that hovering a target shows its toolbar with labels from Drupal.
   */
  public function testHoverShowsToolbar(): void {
    $this->hoverTitle();
    $toolbar = $this->getSession()->evaluateScript("[...document.querySelector('[data-hfe-overlay]').shadowRoot.querySelector('.toolbar').children].map((el) => el.textContent)");
    $this->assertSame(['Title', 'Edit Title'], $toolbar);

    // Alt+Enter on focused content in a target moves focus to its toolbar.
    $this->getSession()->executeScript("const h1 = document.querySelector('h1'); h1.tabIndex = 0; h1.focus(); h1.dispatchEvent(new KeyboardEvent('keydown', {key: 'Enter', altKey: true, bubbles: true}));");
    $this->assertSame('Edit Title', $this->getSession()->evaluateScript("document.querySelector('[data-hfe-overlay]').shadowRoot.activeElement?.textContent"));
    $this->assertFalse($this->getSession()->evaluateScript("document.querySelector('[data-hfe-overlay]').shadowRoot.querySelector('.toolbar').hidden"));
  }

  /**
   * Tests that a pointer click leaves no focus that keeps the toolbar open.
   *
   * Chrome focuses a clicked button. Focus in the toolbar keeps it open, so
   * the toolbar of the target just edited stayed while the pointer moved on.
   */
  public function testToolbarFollowsPointerAfterClick(): void {
    $toolbar = "document.querySelector('[data-hfe-overlay]').shadowRoot";
    $this->hoverTitle();
    // The sidebar is open already, as when editing one section after another.
    $this->getSession()->executeScript("$toolbar.querySelector('button').click()");
    $this->getSession()->switchToIFrame();
    $this->assertNotNull($this->assertSession()->waitForElementVisible('css', '.hfe-editor'));
    $this->enterFrame('hfe-preview');

    // A mouse click: the button got focus as the pointer pressed it.
    $this->getSession()->executeScript("const button = $toolbar.querySelector('button'); button.focus(); button.dispatchEvent(new MouseEvent('click', {bubbles: true, detail: 1}));");
    $this->assertNull($this->getSession()->evaluateScript("$toolbar.activeElement"));
    // The page's own target, around the title, takes the toolbar over.
    $this->getSession()->executeScript("document.querySelector('main').dispatchEvent(new MouseEvent('mouseover', {bubbles: true}));");
    $this->assertNotSame('Title', $this->getSession()->evaluateScript("$toolbar.querySelector('.toolbar:not([hidden]) .label')?.textContent"));
  }

  /**
   * Tests that the toolbar waits a moment when the pointer leaves all targets.
   *
   * On its way to the toolbar the pointer may cross something that is no
   * target, such as a sticky header over the top of the section.
   */
  public function testToolbarWaitsWhenPointerLeavesTargets(): void {
    $overlay = "document.querySelector('[data-hfe-overlay]')";
    $hidden = "$overlay.shadowRoot.querySelector('.toolbar').hidden";
    $this->hoverTitle();
    $this->getSession()->executeScript("document.body.dispatchEvent(new MouseEvent('mouseover', {bubbles: true}));");
    $this->assertFalse($this->getSession()->evaluateScript($hidden));
    // Reaching the toolbar keeps it open.
    $this->getSession()->executeScript("$overlay.dispatchEvent(new MouseEvent('mouseover', {bubbles: true}));");
    usleep(600000);
    $this->assertFalse($this->getSession()->evaluateScript($hidden));
    // Staying off the targets hides it.
    $this->getSession()->executeScript("document.body.dispatchEvent(new MouseEvent('mouseover', {bubbles: true}));");
    $this->assertTrue($this->getSession()->wait(2000, $hidden));
  }

  /**
   * Tests that the target being edited stays in view as the sidebar opens.
   *
   * The open sidebar narrows the preview, which reflows: a section above that
   * scales with the width shrinks, and the browser keeps the scroll offset.
   */
  public function testSidebarKeepsTargetInView(): void {
    $this->hoverTitle();
    // A frontend that defeats scroll anchoring, with a square above the title
    // and room to scroll.
    $this->getSession()->executeScript("document.documentElement.style.overflowAnchor = 'none'; const square = document.createElement('div'); square.style.aspectRatio = '1'; document.querySelector('main').prepend(square); const room = document.createElement('div'); room.style.height = '3000px'; document.body.append(room); const h1 = document.querySelector('h1'); window.scrollTo(0, window.scrollY + h1.getBoundingClientRect().top - 200);");
    $this->assertSame(200, $this->getSession()->evaluateScript("Math.round(document.querySelector('h1').getBoundingClientRect().top)"));
    $width = $this->getSession()->evaluateScript('window.innerWidth');

    $this->getSession()->executeScript("document.querySelector('[data-hfe-overlay]').shadowRoot.querySelector('button').click()");
    // The open sidebar narrows the preview by :has(), which the test browser
    // may lack: narrowed here the same way.
    $this->getSession()->executeScript("window.parent.document.querySelector('.hfe-preview').style.inlineSize = '600px';");
    $this->assertTrue($this->getSession()->wait(10000, "window.innerWidth < $width"));
    // The resize event follows the reflow within a frame.
    usleep(300000);
    $this->assertSame(200, $this->getSession()->evaluateScript("Math.round(document.querySelector('h1').getBoundingClientRect().top)"));
  }

  /**
   * Tests Escape inside the sidebar, and the unsaved changes confirmation.
   */
  public function testEscapeInSidebarCloses(): void {
    $escape = "document.querySelector('input[name=\"title[0][value]\"]').dispatchEvent(new KeyboardEvent('keydown', {key: 'Escape', bubbles: true}))";
    $this->hoverTitle();
    $this->getSession()->executeScript("document.querySelector('[data-hfe-overlay]').shadowRoot.querySelector('button').click()");
    $this->enterFrame('hfe-editor__frame');
    $this->assertSession()->waitForField('title[0][value]');
    $this->getSession()->executeScript($escape);
    $this->getSession()->switchToIFrame();
    $this->assertTrue($this->assertSession()->elementExists('css', '.hfe-editor')->hasAttribute('hidden'));

    // With a change, Escape asks first; declining keeps the sidebar open.
    $this->getSession()->executeScript("window.hfeConfirms = 0; window.confirm = () => { window.hfeConfirms++; return window.hfeAnswer; }; window.hfeAnswer = false; Drupal.headlessFrontendEditing.actions.edit('node:{$this->node->uuid()}:title', 'en');");
    $this->enterFrame('hfe-editor__frame');
    $this->assertSession()->waitForField('title[0][value]')->setValue('Changed');
    $this->getSession()->executeScript($escape);
    $this->getSession()->switchToIFrame();
    $this->assertSame(1, $this->getSession()->evaluateScript('window.hfeConfirms'));
    $this->assertFalse($this->assertSession()->elementExists('css', '.hfe-editor')->hasAttribute('hidden'));
    // Another action asks too; declining keeps the changed form.
    $this->getSession()->executeScript("Drupal.headlessFrontendEditing.actions.edit('node:{$this->node->uuid()}', 'en');");
    $this->assertSame(2, $this->getSession()->evaluateScript('window.hfeConfirms'));
    $this->assertStringEndsWith(':title', urldecode($this->getSession()->evaluateScript("document.querySelector('.hfe-editor__frame').src")));
    $this->getSession()->executeScript('window.hfeAnswer = true;');
    $this->getSession()->getPage()->pressButton('Close');
    $this->assertSame(3, $this->getSession()->evaluateScript('window.hfeConfirms'));
    $this->assertTrue($this->assertSession()->elementExists('css', '.hfe-editor')->hasAttribute('hidden'));
  }

  /**
   * Tests editing in the sidebar, the live preview and saving.
   */
  public function testEditLivePreviewSave(): void {
    $this->hoverTitle();
    $this->getSession()->executeScript("document.querySelector('[data-hfe-overlay]').shadowRoot.querySelector('button').click()");
    $this->getSession()->switchToIFrame();
    $this->assertNotNull($this->assertSession()->waitForElementVisible('css', '.hfe-editor'));
    $initial_token = $this->previewParam('token');
    $this->assertNotEmpty($initial_token);

    // Tokens carry their expiry in seconds; let the next one differ.
    sleep(1);
    $this->enterFrame('hfe-editor__frame');
    $this->assertSession()->waitForField('title[0][value]')->setValue('Live title');
    $this->getSession()->switchToIFrame();
    $this->assertTrue($this->getSession()->wait(10000, "/^\\/node\\/preview\\//.test(new URL(document.querySelector('.hfe-preview').contentWindow.location.href).searchParams.get('path') || '')"));
    $live_token = $this->previewParam('token');
    $this->assertNotEmpty($live_token);
    $this->assertNotSame($initial_token, $live_token);
    $this->assertTrue($this->getSession()->wait(10000, "document.querySelector('.hfe-preview').contentDocument.querySelector('h1')?.textContent === 'Live title'"));

    // The next change reuses that token, without a request.
    $this->getSession()->executeScript("window.hfeTokens = 0; const fetch = window.fetch; window.fetch = (url, ...rest) => { if (url === drupalSettings.headlessFrontendEditing.tokenUrl) window.hfeTokens++; return fetch(url, ...rest); };");
    $this->liveTitle('Live title 2');
    $this->assertSame($live_token, $this->previewParam('token'));
    $this->assertSame(0, $this->getSession()->evaluateScript('window.hfeTokens'));
    // Six minutes on, less than half of its 10 minutes is left: the next
    // change fetches a new one. Only the browser's clock moves on, and tokens
    // carry their expiry in seconds: let Drupal's differ too.
    sleep(1);
    $this->getSession()->executeScript('const now = Date.now; Date.now = () => now() + 360000;');
    $this->liveTitle('Live title');
    $this->assertSame(1, $this->getSession()->evaluateScript('window.hfeTokens'));
    $this->assertNotSame($live_token, $this->previewParam('token'));

    // A save shows the saved page in the preview, and fetches the dock anew,
    // without loading the host page again.
    $this->getSession()->executeScript('window.hfeBeforeSave = true;');
    $this->enterFrame('hfe-editor__frame');
    $this->getSession()->getPage()->pressButton('Save');
    $this->getSession()->switchToIFrame();
    $this->assertTrue($this->getSession()->wait(10000, "document.querySelector('.hfe-panel__body strong')?.textContent === 'Live title' && new URL(document.querySelector('.hfe-preview').contentWindow.location.href).searchParams.get('path') === '/node/{$this->node->id()}' && document.querySelector('.hfe-preview').contentDocument.querySelector('h1')?.textContent === 'Live title'"));
    $this->assertTrue($this->getSession()->evaluateScript('window.hfeBeforeSave === true'));
    $this->assertStringStartsWith('Live title', $this->getSession()->evaluateScript('document.title'));
    $this->assertTrue($this->assertSession()->elementExists('css', '.hfe-editor')->hasAttribute('hidden'));
    $this->assertTrue($this->getSession()->wait(5000, "document.querySelector('.hfe-toast')?.textContent.includes('Live title has been updated.')"));
    // The new dock works.
    $this->getSession()->executeScript('window.confirm = () => true;');
    $this->getSession()->getPage()->pressButton('Edit page');
    $this->assertFalse($this->assertSession()->elementExists('css', '.hfe-editor')->hasAttribute('hidden'));
  }

  /**
   * Tests that one change sends one live preview.
   *
   * Core repeats the last input as formUpdated 300 ms later, after the live
   * preview's wait: that copy must not send a second one.
   */
  public function testOneLivePreviewPerChange(): void {
    $this->hoverTitle();
    $this->getSession()->executeScript("document.querySelector('[data-hfe-overlay]').shadowRoot.querySelector('button').click()");
    $this->getSession()->switchToIFrame();
    $this->getSession()->executeScript("window.hfeLive = 0; window.addEventListener('message', (event) => { if (event.data?.type === 'hfe:live') window.hfeLive++; });");
    $this->enterFrame('hfe-editor__frame');
    $this->assertSession()->waitForField('title[0][value]')->setValue('Live title');
    $this->getSession()->switchToIFrame();
    $this->assertTrue($this->getSession()->wait(10000, "document.querySelector('.hfe-preview').contentDocument.querySelector('h1')?.textContent === 'Live title'"));
    $this->assertFalse($this->getSession()->wait(1500, 'window.hfeLive > 1'));
    $this->assertSame(1, $this->getSession()->evaluateScript('window.hfeLive'));
  }

  /**
   * Tests that a save loads the host page again when its dock cannot load.
   */
  public function testSaveReloadsWithoutDock(): void {
    $this->hoverTitle();
    $this->getSession()->executeScript("document.querySelector('[data-hfe-overlay]').shadowRoot.querySelector('button').click()");
    $this->getSession()->switchToIFrame();
    $this->getSession()->executeScript("window.hfeBeforeSave = true; const fetch = window.fetch; window.fetch = (url, ...rest) => url === window.location.href ? Promise.reject(new Error('Offline')) : fetch(url, ...rest);");
    $this->enterFrame('hfe-editor__frame');
    $this->assertSession()->waitForField('title[0][value]')->setValue('Saved title');
    $this->getSession()->getPage()->pressButton('Save');
    $this->getSession()->switchToIFrame();
    $this->assertTrue($this->getSession()->wait(10000, "!window.hfeBeforeSave && document.querySelector('.hfe-panel__body strong')?.textContent === 'Saved title'"));
    $this->assertTrue($this->getSession()->wait(5000, "document.querySelector('.hfe-toast')?.textContent.includes('Saved title has been updated.')"));
    $this->assertTrue($this->assertSession()->elementExists('css', '.hfe-editor')->hasAttribute('hidden'));
  }

  /**
   * Types a title in the open sidebar and waits until the preview shows it.
   *
   * Leaves the session in the host page.
   */
  private function liveTitle(string $title): void {
    $this->enterFrame('hfe-editor__frame');
    $this->getSession()->getPage()->fillField('title[0][value]', $title);
    $this->getSession()->switchToIFrame();
    $this->assertTrue($this->getSession()->wait(10000, "document.querySelector('.hfe-preview').contentDocument.querySelector('h1')?.textContent === '$title'"));
  }

  /**
   * Tests that a save that fails validation keeps the unsaved changes guard.
   */
  public function testFailedSaveStaysDirty(): void {
    $this->hoverTitle();
    $this->getSession()->executeScript("document.querySelector('[data-hfe-overlay]').shadowRoot.querySelector('button').click()");
    $this->enterFrame('hfe-editor__frame');
    $this->assertSession()->waitForField('title[0][value]');
    $this->getSession()->getPage()->fillField('title[0][value]', '');
    $this->getSession()->executeScript("document.querySelector('input[name^=title]').removeAttribute('required'); window.hfeBeforeSave = true;");
    $this->getSession()->getPage()->pressButton('Save');
    $this->assertTrue($this->getSession()->wait(10000, '!window.hfeBeforeSave && !!document.querySelector(".messages--error, [aria-invalid=true]")'));
    $this->getSession()->switchToIFrame();
    $this->getSession()->executeScript('window.hfeConfirms = 0; window.confirm = () => { window.hfeConfirms++; return false; };');
    $this->getSession()->getPage()->pressButton('Close');
    $this->assertSame(1, $this->getSession()->evaluateScript('window.hfeConfirms'));
    $this->assertFalse($this->assertSession()->elementExists('css', '.hfe-editor')->hasAttribute('hidden'));
  }

  /**
   * Tests that closing the sidebar after a live preview restores the page.
   */
  public function testCloseRestoresSavedPath(): void {
    $this->hoverTitle();
    $this->getSession()->executeScript("document.querySelector('[data-hfe-overlay]').shadowRoot.querySelector('button').click()");
    $this->enterFrame('hfe-editor__frame');
    $this->assertSession()->waitForField('title[0][value]')->setValue('Unsaved title');
    $this->getSession()->switchToIFrame();
    $this->assertTrue($this->getSession()->wait(10000, "document.querySelector('.hfe-preview').contentDocument.querySelector('h1')?.textContent === 'Unsaved title'"));

    $this->getSession()->executeScript('window.confirm = () => true;');
    $this->getSession()->getPage()->pressButton('Close');
    $this->assertTrue($this->assertSession()->elementExists('css', '.hfe-editor')->hasAttribute('hidden'));
    $this->assertTrue($this->getSession()->wait(10000, "document.querySelector('.hfe-preview').contentDocument.querySelector('h1')?.textContent === 'Original'"));
    $this->assertSame('/node/' . $this->node->id(), $this->previewParam('path'));
  }

  /**
   * Tests that opening another sidebar page after a live preview restores it.
   *
   * A live preview the replaced page sends before the new one loads is stale.
   */
  public function testOpenAnotherPageRestoresSavedPath(): void {
    $this->hoverTitle();
    $this->getSession()->executeScript("document.querySelector('[data-hfe-overlay]').shadowRoot.querySelector('button').click()");
    $this->enterFrame('hfe-editor__frame');
    $this->assertSession()->waitForField('title[0][value]')->setValue('Unsaved title');
    $this->getSession()->switchToIFrame();
    $this->assertTrue($this->getSession()->wait(10000, "document.querySelector('.hfe-preview').contentDocument.querySelector('h1')?.textContent === 'Unsaved title'"));
    $live = $this->previewParam('path');
    // The heading shows before the deferred client.js runs. A page that does
    // not listen yet misses hfe:show, and is rightly sent its path again.
    $this->assertTrue($this->getSession()->wait(10000, "!!document.querySelector('.hfe-preview').contentDocument.querySelector('[data-hfe-overlay]')"));

    // Each look at the clock is an hour later, so every path shown fetches a
    // token of its own.
    $this->getSession()->executeScript('let now = Date.now(); Date.now = () => (now += 3600000);');
    // Counts the token requests: each one shows a path in the preview.
    $this->getSession()->executeScript("window.hfeTokens = 0; const fetch = window.fetch; window.fetch = (url, ...rest) => { if (url === drupalSettings.headlessFrontendEditing.tokenUrl) window.hfeTokens++; return fetch(url, ...rest); };");
    // The preview page changes as hfe:show starts its reload, so client.js
    // reports it again before the next page arrives, like a retry would.
    $this->getSession()->executeScript("const w = document.querySelector('.hfe-preview').contentWindow; w.addEventListener('hfe:show', () => { const span = w.document.createElement('span'); span.setAttribute('data-hfe', 'node:0b1f6a3e-0000-4000-8000-000000000001'); w.document.body.append(span); });");
    // It also changes just before hfe:show reaches it, so its report is still
    // on the way to Drupal when the page starts its reload.
    $this->getSession()->executeScript("const w = document.querySelector('.hfe-preview').contentWindow; const post = w.postMessage; w.postMessage = function (message, ...rest) { if (message?.type === 'hfe:show') { const span = w.document.createElement('span'); span.setAttribute('data-hfe', 'node:0b1f6a3e-0000-4000-8000-000000000002'); w.document.body.append(span); } return post.call(this, message, ...rest); };");
    // The message is built in the old page's realm, so its source is the
    // sidebar, like a live preview response that arrives late.
    $this->getSession()->executeScript("window.hfeConfirms = 0; window.confirm = () => { window.hfeConfirms++; return true; }; const old = document.querySelector('.hfe-editor__frame').contentWindow; document.querySelector('.hfe-tool--primary').click(); old.Function(\"parent.postMessage({v: 1, type: 'hfe:live', path: '$live'}, location.origin)\")();");
    $this->assertSame(1, $this->getSession()->evaluateScript('window.hfeConfirms'));
    $this->assertTrue($this->getSession()->wait(10000, "document.querySelector('.hfe-preview').contentDocument.querySelector('h1')?.textContent === 'Original'"));
    // Only the saved page was shown, not the stale live preview.
    $this->assertSame(1, $this->getSession()->evaluateScript('window.hfeTokens'));
    $this->assertSame('/node/' . $this->node->id(), $this->previewParam('path'));
  }

  /**
   * Tests that a path is shown again when the frontend page missed hfe:show.
   *
   * A page that loads before client.js listens misses the message; client.js
   * then reports the page's own path in hfe:ready.
   */
  public function testMissedShowSentAgain(): void {
    $this->hoverTitle();
    $this->getSession()->executeScript("document.querySelector('[data-hfe-overlay]').shadowRoot.querySelector('button').click()");
    $this->enterFrame('hfe-editor__frame');
    $this->assertSession()->waitForField('title[0][value]')->setValue('Unsaved title');
    $this->getSession()->switchToIFrame();
    $this->assertTrue($this->getSession()->wait(10000, "document.querySelector('.hfe-preview').contentDocument.querySelector('h1')?.textContent === 'Unsaved title'"));
    $live = $this->previewParam('path');
    // The heading shows before the deferred client.js runs. Until it listens,
    // the path sent again for the report faked below is missed too, and the
    // page's own report finds it sent already.
    $this->assertTrue($this->getSession()->wait(10000, "!!document.querySelector('.hfe-preview').contentDocument.querySelector('[data-hfe-overlay]')"));

    // The preview misses the next hfe:show, like a page before client.js runs.
    $this->getSession()->executeScript("const w = document.querySelector('.hfe-preview').contentWindow; const post = w.postMessage; w.postMessage = function (message, ...rest) { if (message?.type === 'hfe:show' && !window.hfeMissed) { window.hfeMissed = true; return; } return post.call(this, message, ...rest); };");
    $this->getSession()->executeScript('window.confirm = () => true;');
    $this->getSession()->getPage()->pressButton('Close');
    $this->assertTrue($this->getSession()->wait(10000, 'window.hfeMissed === true'));
    // client.js starts late, on a page Drupal has not heard from, and reports
    // the path its page was loaded with.
    $this->getSession()->executeScript("document.querySelector('.hfe-preview').contentWindow.Function(\"parent.postMessage({v: 1, type: 'hfe:ready', targets: [], path: '$live', page: 'late'}, '*')\")();");
    $this->assertTrue($this->getSession()->wait(10000, "document.querySelector('.hfe-preview').contentDocument.querySelector('h1')?.textContent === 'Original'"));
    $this->assertSame('/node/' . $this->node->id(), $this->previewParam('path'));
  }

  /**
   * Tests that the last path shown wins when token requests overlap.
   *
   * A live preview's token that arrives after the saved page's is stale.
   */
  public function testLastShownPathWins(): void {
    $this->hoverTitle();
    $this->getSession()->executeScript("document.querySelector('[data-hfe-overlay]').shadowRoot.querySelector('button').click()");
    $this->enterFrame('hfe-editor__frame');
    $this->assertSession()->waitForField('title[0][value]')->setValue('Unsaved title');
    $this->getSession()->switchToIFrame();
    $this->assertTrue($this->getSession()->wait(10000, "document.querySelector('.hfe-preview').contentDocument.querySelector('h1')?.textContent === 'Unsaved title'"));
    $live = $this->previewParam('path');

    // Each look at the clock is an hour later, so every path shown fetches a
    // token of its own.
    $this->getSession()->executeScript('let now = Date.now(); Date.now = () => (now += 3600000);');
    // Holds back the next token response, a live preview's, for 2 seconds.
    $this->getSession()->executeScript("const fetch = window.fetch; window.fetch = (url, ...rest) => { const response = fetch(url, ...rest); if (url !== drupalSettings.headlessFrontendEditing.tokenUrl || window.hfeHeld) return response; window.hfeHeld = true; return response.then((r) => new Promise((resolve) => setTimeout(() => { window.hfeReleased = true; resolve(r); }, 2000))); };");
    $this->getSession()->executeScript("document.querySelector('.hfe-editor__frame').contentWindow.Function(\"parent.postMessage({v: 1, type: 'hfe:live', path: '$live'}, location.origin)\")();");
    $this->assertTrue($this->getSession()->wait(5000, 'window.hfeHeld === true'));
    // Close shows the saved page while the live preview's token is held.
    $this->getSession()->executeScript('window.confirm = () => true;');
    $this->getSession()->getPage()->pressButton('Close');
    $this->assertTrue($this->getSession()->wait(10000, 'window.hfeReleased === true'));
    $this->assertFalse($this->getSession()->wait(3000, "document.querySelector('.hfe-preview').contentDocument.querySelector('h1')?.textContent === 'Unsaved title'"));
    $this->assertSame('Original', $this->getSession()->evaluateScript("document.querySelector('.hfe-preview').contentDocument.querySelector('h1')?.textContent"));
    $this->assertSame('/node/' . $this->node->id(), $this->previewParam('path'));
  }

  /**
   * Tests that a live preview is not shown once the sidebar form is sent.
   *
   * A save removes the live preview: shown after it, the preview is a 404.
   */
  public function testSubmitDropsLivePreview(): void {
    $this->hoverTitle();
    $this->getSession()->executeScript("document.querySelector('[data-hfe-overlay]').shadowRoot.querySelector('button').click()");
    $this->enterFrame('hfe-editor__frame');
    $this->assertSession()->waitForField('title[0][value]')->setValue('Unsaved title');
    $this->getSession()->switchToIFrame();
    $this->assertTrue($this->getSession()->wait(10000, "document.querySelector('.hfe-preview').contentDocument.querySelector('h1')?.textContent === 'Unsaved title'"));
    $live = $this->previewParam('path');

    // Each look at the clock is an hour later, so every path shown fetches a
    // token of its own.
    $this->getSession()->executeScript('let now = Date.now(); Date.now = () => (now += 3600000);');
    // Counts the token requests and holds back the first until released.
    $this->getSession()->executeScript("window.hfeTokens = 0; const fetch = window.fetch; window.fetch = (url, ...rest) => { const response = fetch(url, ...rest); if (url !== drupalSettings.headlessFrontendEditing.tokenUrl || ++window.hfeTokens > 1) return response; return response.then((r) => new Promise((resolve) => { window.hfeRelease = () => resolve(r); })); };");
    $this->getSession()->executeScript("window.hfeShows = 0; const w = document.querySelector('.hfe-preview').contentWindow; const post = w.postMessage; w.postMessage = function (message, ...rest) { if (message?.type === 'hfe:show') window.hfeShows++; return post.call(this, message, ...rest); };");
    $sidebar = "document.querySelector('.hfe-editor__frame').contentWindow";
    $this->getSession()->executeScript("$sidebar.Function(\"parent.postMessage({v: 1, type: 'hfe:live', path: '$live'}, location.origin)\")();");
    $this->assertTrue($this->getSession()->wait(5000, "typeof window.hfeRelease === 'function'"));
    // The form is sent while the live preview's token loads. Only the event:
    // a real save would reload the page before the test could look.
    $this->getSession()->executeScript("const w = $sidebar; w.document.querySelector('form.hfe-form').dispatchEvent(new w.Event('submit', {bubbles: true, cancelable: true})); window.hfeRelease();");
    // A live preview response that arrives after the submit.
    $this->getSession()->executeScript("$sidebar.Function(\"parent.postMessage({v: 1, type: 'hfe:live', path: '$live'}, location.origin)\")();");
    $this->assertFalse($this->getSession()->wait(2000, 'window.hfeShows > 0 || window.hfeTokens > 1'));
    $this->assertSame(0, $this->getSession()->evaluateScript('window.hfeShows'));
    $this->assertSame(1, $this->getSession()->evaluateScript('window.hfeTokens'));
  }

  /**
   * Tests that a click on an internal link in the preview moves the host.
   */
  public function testLinkClickNavigatesHost(): void {
    $other = $this->drupalCreateNode(['type' => 'article', 'title' => 'Other']);
    $this->drupalGet($this->node->toUrl());
    $this->enterFrame('hfe-preview');
    $this->assertSession()->waitForElement('css', 'h1');
    $href = $other->toUrl()->toString();
    // A frontend path, without Drupal's base path (/web/ on drupal.org CI).
    $path = '/' . $other->toUrl()->getInternalPath();
    $this->getSession()->executeScript("const a = document.createElement('a'); a.href = '$path'; a.textContent = 'Other page'; document.body.append(a);");
    $this->getSession()->getPage()->clickLink('Other page');
    $this->getSession()->switchToIFrame();
    $this->assertTrue($this->getSession()->wait(10000, "window.location.pathname === '$href'"));
  }

  /**
   * Tests route sync with an SVG link, and that a backslash path is refused.
   */
  public function testSvgLinkAndBackslashPath(): void {
    $other = $this->drupalCreateNode(['type' => 'article', 'title' => 'Other']);
    $this->drupalGet($this->node->toUrl());
    $url = $this->getSession()->getCurrentUrl();
    $this->enterFrame('hfe-preview');
    $this->assertSession()->waitForElement('css', 'h1');
    // Browsers read /\host as //host.
    $this->getSession()->executeScript("parent.postMessage({v: 1, type: 'hfe:navigate', path: '/\\\\evil.example'}, '*');");
    $this->getSession()->switchToIFrame();
    $this->getSession()->wait(1000);
    $this->assertSame($url, $this->getSession()->getCurrentUrl());

    $this->enterFrame('hfe-preview');
    $href = $other->toUrl()->toString();
    $path = '/' . $other->toUrl()->getInternalPath();
    $this->getSession()->executeScript("const svg = document.createElementNS('http://www.w3.org/2000/svg', 'svg'); const a = document.createElementNS('http://www.w3.org/2000/svg', 'a'); a.setAttribute('href', '$path'); const t = document.createElementNS('http://www.w3.org/2000/svg', 'text'); a.append(t); svg.append(a); document.body.append(svg); t.dispatchEvent(new MouseEvent('click', {bubbles: true, cancelable: true, button: 0}));");
    $this->getSession()->switchToIFrame();
    $this->assertTrue($this->getSession()->wait(10000, "window.location.pathname === '$href'"));
  }

  /**
   * Tests that messages from other windows are ignored.
   */
  public function testHostileMessagesIgnored(): void {
    $this->drupalGet($this->node->toUrl());
    $this->assertSession()->waitForElement('css', 'iframe.hfe-preview');
    $url = $this->getSession()->getCurrentUrl();
    $target = 'node:' . $this->node->uuid() . ':title';
    $messages = json_encode([
      ['v' => 1, 'type' => 'hfe:navigate', 'path' => '//evil.example'],
      ['v' => 1, 'type' => 'hfe:navigate', 'path' => '/user'],
      ['v' => 1, 'type' => 'hfe:action', 'target' => 'node:x', 'lang' => 'en', 'action' => 'edit'],
      ['v' => 1, 'type' => 'hfe:action', 'target' => $target, 'lang' => 'en', 'action' => 'edit'],
      ['v' => 1, 'type' => 'hfe:saved'],
    ]);
    // A frame from another origin, and the host page itself (right origin,
    // wrong source).
    $this->getSession()->executeScript(<<<JS
      const frame = document.createElement('iframe');
      frame.src = 'data:text/html,' + encodeURIComponent('<script>' + $messages.map((m) => 'parent.postMessage(' + JSON.stringify(m) + ', "*");').join('') + '</' + 'script>');
      document.body.append(frame);
      window.hfeMarker = true;
      $messages.forEach((m) => window.postMessage(m, window.location.origin));
      JS);
    $this->getSession()->wait(1500);
    $this->assertSame($url, $this->getSession()->getCurrentUrl());
    $this->assertTrue($this->getSession()->evaluateScript('window.hfeMarker === true'));
    $this->assertTrue($this->assertSession()->elementExists('css', '.hfe-editor')->hasAttribute('hidden'));
  }

  /**
   * Tests that the client repeats hfe:ready while nobody answers.
   */
  public function testReadyRepeatedUntilDescribed(): void {
    $path = '/node/' . $this->node->id();
    $this->drupalGet('hfe-test/frontend', ['query' => ['path' => $path]]);
    $src = $this->buildUrl('hfe-test/frontend', ['query' => ['path' => $path, 'edit' => 1]]);
    // A parent that never answers, like a host page that is still loading.
    $this->getSession()->executeScript("window.hfeReady = 0; window.addEventListener('message', (e) => { if (e.data?.type === 'hfe:ready') window.hfeReady++; }); const f = document.createElement('iframe'); f.src = '$src'; document.body.append(f);");
    $this->assertTrue($this->getSession()->wait(10000, 'window.hfeReady >= 3'));
  }

  /**
   * Tests that no overlay is drawn without edit mode or outside a frame.
   */
  public function testNoOverlaysWithoutEdit(): void {
    $this->drupalLogout();
    $this->grantPermissions(Role::load(RoleInterface::ANONYMOUS_ID), ['access content']);
    $path = '/node/' . $this->node->id();
    foreach ([['path' => $path], ['path' => $path, 'edit' => 1]] as $query) {
      $this->drupalGet('hfe-test/frontend', ['query' => $query]);
      $this->assertSession()->elementTextEquals('css', 'h1', 'Original');
      $this->getSession()->wait(500);
      $this->assertSession()->elementNotExists('css', '[data-hfe-overlay]');
    }
    $this->assertSession()->elementExists('css', 'script[src*="headless-frontend-editing/client.js"]');
  }

}
