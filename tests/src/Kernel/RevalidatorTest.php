<?php

declare(strict_types=1);

namespace Drupal\Tests\headless_frontend_editing\Kernel;

use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Entity\EntityMalformedException;
use Drupal\Core\Language\Language;
use Drupal\Core\Site\Settings;
use Drupal\headless_frontend_editing\Revalidator;
use Drupal\KernelTests\KernelTestBase;
use Drupal\language\ConfigurableLanguageManagerInterface;
use Drupal\language\Entity\ConfigurableLanguage;
use Drupal\menu_link_content\Entity\MenuLinkContent;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use Drupal\user\Entity\User;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\Request as HttpRequest;

/**
 * Tests the on-demand frontend revalidation.
 */
#[Group('headless_frontend_editing')]
#[RunTestsInSeparateProcesses]
final class RevalidatorTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'field',
    'filter',
    'text',
    'node',
    'language',
    'link',
    'menu_link_content',
    'path',
    'path_alias',
    'headless_frontend_editing',
  ];

  /**
   * Requests sent by the HTTP client.
   *
   * @var \ArrayObject<int, array<string, mixed>>
   */
  private \ArrayObject $history;

  /**
   * {@inheritdoc}
   */
  public function register(ContainerBuilder $container): void {
    parent::register($container);
    $this->history = new \ArrayObject();
    $stack = HandlerStack::create(new MockHandler([
      new Response(200),
      new Response(200),
      new Response(200),
    ]));
    $stack->push(Middleware::history($this->history));
    $container->register('http_client', Client::class)
      ->addArgument(['handler' => $stack]);
  }

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installEntitySchema('node');
    $this->installEntitySchema('path_alias');
    $this->installEntitySchema('menu_link_content');
    $this->installSchema('node', ['node_access']);
    $this->installConfig(['node', 'headless_frontend_editing']);
    NodeType::create(['type' => 'page', 'name' => 'Page'])->save();
    $this->config('headless_frontend_editing.settings')
      ->set('frontend_internal_url', 'http://frontend:3000')
      ->save();
    $this->setSecret('test-secret');
    // Setup saves must not count.
    $this->history->exchangeArray([]);
    $this->container->get(Revalidator::class)->destruct();
    $this->history->exchangeArray([]);
  }

  /**
   * Sets or clears the shared secret.
   */
  private function setSecret(?string $secret): void {
    $settings = Settings::getAll();
    $settings['headless_frontend_editing_revalidate_secret'] = $secret;
    new Settings($settings);
  }

  /**
   * Makes a request the current one, with the session tear down expects.
   */
  private function pushRequest(HttpRequest $request): void {
    $stack = $this->container->get('request_stack');
    $request->setSession($stack->getSession());
    $stack->push($request);
  }

  /**
   * Creates and saves a page.
   */
  private function page(string $title): Node {
    $node = Node::create(['type' => 'page', 'title' => $title]);
    $node->save();
    return $node;
  }

  /**
   * Two saves in one request give one POST with both entities.
   */
  public function testOnePostPerRequest(): void {
    $one = $this->page('One');
    $two = $this->page('Two');
    // Saving the same node twice must not duplicate it.
    $one->save();
    $this->assertCount(0, $this->history);

    $this->container->get(Revalidator::class)->destruct();

    $this->assertCount(1, $this->history);
    $request = $this->history[0]['request'];
    $this->assertSame('POST', $request->getMethod());
    $this->assertSame('http://frontend:3000/api/revalidate', (string) $request->getUri());
    $this->assertSame('test-secret', $request->getHeaderLine('X-HFE-Revalidate-Secret'));
    $body = json_decode((string) $request->getBody(), TRUE);
    $this->assertEqualsCanonicalizing([
      ['type' => 'node', 'uuid' => $one->uuid(), 'langcode' => 'en', 'path' => '/node/' . $one->id()],
      ['type' => 'node', 'uuid' => $two->uuid(), 'langcode' => 'en', 'path' => '/node/' . $two->id()],
    ], $body['entities']);

    // The queue is flushed: a second destruct sends nothing.
    $this->container->get(Revalidator::class)->destruct();
    $this->assertCount(1, $this->history);
  }

  /**
   * Updating or deleting a translated page queues every translation.
   */
  public function testAllTranslations(): void {
    $this->installConfig(['language']);
    ConfigurableLanguage::createFromLangcode('nl')->save();
    $node = $this->page('One');
    $node->addTranslation('nl', ['title' => 'Een', 'path' => ['alias' => '/een']])->save();
    // Each translation's own URL (the /nl prefix needs a multilingual site).
    $expected = [
      ['type' => 'node', 'uuid' => $node->uuid(), 'langcode' => 'en', 'path' => '/node/' . $node->id()],
      ['type' => 'node', 'uuid' => $node->uuid(), 'langcode' => 'nl', 'path' => '/een'],
    ];
    $revalidator = $this->container->get(Revalidator::class);
    $revalidator->destruct();
    $this->history->exchangeArray([]);

    $node->save();
    $revalidator->destruct();
    $node->delete();
    $revalidator->destruct();
    $this->assertCount(2, $this->history);
    foreach ($this->history as $entry) {
      $entities = json_decode((string) $entry['request']->getBody(), TRUE)['entities'];
      $this->assertEqualsCanonicalizing($expected, array_values(array_filter($entities, fn($e) => $e['type'] === 'node')));
    }
  }

  /**
   * The path is the alias, also when the node is deleted, which removes it.
   */
  public function testPathIsAliasOnDelete(): void {
    $node = Node::create(['type' => 'page', 'title' => 'One', 'path' => ['alias' => '/one']]);
    $node->save();
    $revalidator = $this->container->get(Revalidator::class);
    $revalidator->destruct();
    $node->delete();
    $revalidator->destruct();

    $this->assertCount(2, $this->history);
    foreach ($this->history as $entry) {
      $entities = json_decode((string) $entry['request']->getBody(), TRUE)['entities'];
      $this->assertSame(['/one'], array_column(array_filter($entities, fn($e) => $e['type'] === 'node'), 'path'));
    }
  }

  /**
   * With a language domain the URL is absolute; the path is still a path.
   */
  public function testDomainLanguagePath(): void {
    $this->installConfig(['language']);
    ConfigurableLanguage::createFromLangcode('nl')->save();
    $this->config('language.negotiation')
      ->set('url.source', 'domain')
      ->set('url.domains', ['en' => 'example.com', 'nl' => 'nl.example.com'])
      ->save();
    // Only a multilingual container processes outbound language URLs.
    $this->container->get('kernel')->rebuildContainer();
    $node = $this->page('One');
    $node->addTranslation('nl', ['title' => 'Een', 'path' => ['alias' => '/een']])->save();
    $this->container->get(Revalidator::class)->destruct();

    $entities = json_decode((string) $this->history[0]['request']->getBody(), TRUE)['entities'];
    $this->assertEqualsCanonicalizing(['/node/' . $node->id(), '/een'], array_column(array_filter($entities, fn($e) => $e['type'] === 'node'), 'path'));
  }

  /**
   * Without a secret nothing is sent.
   */
  public function testNoSecretNoRequest(): void {
    $this->setSecret(NULL);
    $this->page('One');
    $this->container->get(Revalidator::class)->destruct();
    $this->assertCount(0, $this->history);
  }

  /**
   * Entity types outside the configured list are ignored.
   */
  public function testEntityTypeFilter(): void {
    User::create(['name' => 'someone', 'mail' => 'someone@example.com'])->save();
    $this->container->get(Revalidator::class)->destruct();
    $this->assertCount(0, $this->history);
  }

  /**
   * An unreachable frontend is logged as a warning, never thrown.
   */
  public function testFailureLogged(): void {
    $stack = HandlerStack::create(new MockHandler([
      new ConnectException('down', new Request('POST', 'http://frontend:3000')),
    ]));
    $logger = $this->createMock(LoggerInterface::class);
    $logger->expects($this->once())->method('warning');
    $revalidator = new Revalidator(
      $this->container->get('config.factory'),
      new Client(['handler' => $stack]),
      $logger,
      $this->container->get('request_stack'),
      $this->container->get('language_manager'),
    );
    $revalidator->queue($this->page('One'));
    $revalidator->destruct();
  }

  /**
   * Entities without a page of their own get no path.
   */
  public function testNoPathWithoutOwnPage(): void {
    // A menu link's canonical URL is its edit form; a path alias has none.
    MenuLinkContent::create(['title' => 'Home', 'link' => ['uri' => 'internal:/'], 'menu_name' => 'main'])->save();
    Node::create(['type' => 'page', 'title' => 'One', 'path' => ['alias' => '/one']])->save();
    $this->container->get(Revalidator::class)->destruct();

    $entities = json_decode((string) $this->history[0]['request']->getBody(), TRUE)['entities'];
    $paths = array_column($entities, 'path', 'type');
    $this->assertEqualsCanonicalizing(['menu_link_content', 'node', 'path_alias'], array_column($entities, 'type'));
    $this->assertSame(['node' => '/one'], $paths);
  }

  /**
   * A path that cannot be built is logged and left out, the entity is sent.
   */
  public function testPathFailureLogged(): void {
    $entity = $this->createMock(EntityInterface::class);
    $entity->method('getEntityTypeId')->willReturn('node');
    $entity->method('getEntityType')->willReturn($this->container->get('entity_type.manager')->getDefinition('node'));
    $entity->method('uuid')->willReturn('0b1f6a3e-0000-4000-8000-000000000000');
    $entity->method('id')->willReturn(7);
    $entity->method('language')->willReturn(new Language(['id' => 'en']));
    $entity->method('toUrl')->willThrowException(new EntityMalformedException('No route.'));
    $logger = $this->createMock(LoggerInterface::class);
    $logger->expects($this->once())->method('warning')->with('No frontend path for @type @id: @message', $this->callback(fn($context) => $context['@id'] === 7));
    $revalidator = new Revalidator(
      $this->container->get('config.factory'),
      $this->container->get('http_client'),
      $logger,
      $this->container->get('request_stack'),
      $this->container->get('language_manager'),
    );
    $revalidator->queue($entity);
    $revalidator->destruct();

    $entities = json_decode((string) $this->history[0]['request']->getBody(), TRUE)['entities'];
    $this->assertSame([['type' => 'node', 'uuid' => '0b1f6a3e-0000-4000-8000-000000000000', 'langcode' => 'en']], $entities);
  }

  /**
   * A delete that fails after hook_entity_predelete sends nothing.
   */
  public function testFailedDeleteNotSent(): void {
    $node = $this->page('One');
    $revalidator = $this->container->get(Revalidator::class);
    $revalidator->destruct();
    $this->assertCount(1, $this->history);

    // Predelete ran, but the delete threw before hook_entity_delete.
    $revalidator->prepareDelete($node);
    $revalidator->destruct();
    $this->assertCount(1, $this->history);
  }

  /**
   * Language-neutral content gets the default language's path.
   */
  public function testLanguageNeutralPath(): void {
    $this->installConfig(['language']);
    ConfigurableLanguage::createFromLangcode('nl')->save();
    // Only a multilingual container processes outbound language URLs.
    $this->container->get('kernel')->rebuildContainer();
    // The editor works under /nl, so the URL language is Dutch.
    $this->pushRequest(HttpRequest::create('/nl/node'));
    $language_manager = $this->container->get('language_manager');
    $this->assertInstanceOf(ConfigurableLanguageManagerInterface::class, $language_manager);
    $language_manager->setNegotiator($this->container->get('language_negotiator'));
    $language_manager->reset();
    $this->assertSame('nl', $language_manager->getCurrentLanguage(Language::TYPE_URL)->getId());

    $node = Node::create(['type' => 'page', 'title' => 'One', 'langcode' => 'und']);
    $node->save();
    $this->container->get(Revalidator::class)->destruct();

    $entities = json_decode((string) $this->history[0]['request']->getBody(), TRUE)['entities'];
    $this->assertSame('/node/' . $node->id(), $entities[0]['path']);
  }

  /**
   * A request through index.php has it in its base URL: both are stripped.
   */
  public function testBaseUrlStripped(): void {
    $request = HttpRequest::create('http://localhost/sub/index.php/node', 'GET', [], [], [], [
      'SCRIPT_NAME' => '/sub/index.php',
      'SCRIPT_FILENAME' => '/var/www/html/sub/index.php',
    ]);
    $this->pushRequest($request);
    $this->container->get('router.request_context')->fromRequest($request);
    $node = $this->page('One');
    $this->assertSame('/sub/index.php/node/' . $node->id(), $node->toUrl()->toString());
    $this->container->get(Revalidator::class)->destruct();

    $entities = json_decode((string) $this->history[0]['request']->getBody(), TRUE)['entities'];
    $this->assertSame('/node/' . $node->id(), $entities[0]['path']);
  }

  /**
   * An empty revalidate path disables revalidation.
   */
  public function testEmptyRevalidatePathDisables(): void {
    $this->config('headless_frontend_editing.settings')->set('revalidate_path', '')->save();
    $this->page('One');
    $this->container->get(Revalidator::class)->destruct();
    $this->assertCount(0, $this->history);
  }

}
