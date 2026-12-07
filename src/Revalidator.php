<?php

declare(strict_types=1);

namespace Drupal\headless_frontend_editing;

use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\DestructableInterface;
use Drupal\Core\Language\LanguageManagerInterface;
use Drupal\Core\Site\Settings;
use Drupal\Core\TypedData\TranslatableInterface;
use Drupal\headless_frontend_editing\Controller\PreviewController;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\GuzzleException;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * Tells the frontend which content changed, once per request.
 */
final class Revalidator implements DestructableInterface {

  /**
   * Queued entities keyed by type, UUID and language.
   *
   * @var array<string, array{type: string, uuid: string, langcode: string, path?: string}>
   */
  private array $queue = [];

  /**
   * Entities about to be deleted, queued once the delete succeeded.
   *
   * @var array<string, array{type: string, uuid: string, langcode: string, path?: string}>
   */
  private array $deleting = [];

  public function __construct(
    private readonly ConfigFactoryInterface $configFactory,
    private readonly ClientInterface $httpClient,
    #[Autowire(service: 'logger.channel.headless_frontend_editing')]
    private readonly LoggerInterface $logger,
    private readonly RequestStack $requestStack,
    private readonly LanguageManagerInterface $languageManager,
  ) {}

  /**
   * Queues an entity when its type is configured to trigger revalidation.
   */
  public function queue(EntityInterface $entity): void {
    $this->queue = array_merge($this->queue, $this->items($entity));
  }

  /**
   * Reads the paths of an entity about to be deleted, while its alias exists.
   */
  public function prepareDelete(EntityInterface $entity): void {
    $this->deleting = array_merge($this->deleting, $this->items($entity));
  }

  /**
   * Queues a deleted entity, with the paths read before the delete.
   */
  public function queueDeleted(EntityInterface $entity): void {
    $prefix = $entity->getEntityTypeId() . ':' . $entity->uuid() . ':';
    foreach ($this->deleting as $key => $item) {
      if (str_starts_with($key, $prefix)) {
        $this->queue[$key] = $item;
        unset($this->deleting[$key]);
      }
    }
  }

  /**
   * Returns the queue items of an entity, keyed by type, UUID and language.
   *
   * Every translation is included: untranslatable fields change all of them,
   * and a deleted entity is gone in every language.
   *
   * @return array<string, array{type: string, uuid: string, langcode: string, path?: string}>
   *   No items when the entity type does not trigger revalidation.
   */
  private function items(EntityInterface $entity): array {
    $type = $entity->getEntityTypeId();
    $uuid = $entity->uuid();
    $types = $this->configFactory->get('headless_frontend_editing.settings')->get('revalidate_entity_types') ?? [];
    if ($uuid === NULL || !in_array($type, $types, TRUE)) {
      return [];
    }
    $items = [];
    $langcodes = $entity instanceof TranslatableInterface ? array_keys($entity->getTranslationLanguages()) : [$entity->language()->getId()];
    foreach ($langcodes as $langcode) {
      $item = ['type' => $type, 'uuid' => $uuid, 'langcode' => $langcode];
      $path = $this->path($entity instanceof TranslatableInterface ? $entity->getTranslation($langcode) : $entity);
      if ($path !== NULL) {
        $item['path'] = $path;
      }
      $items["$type:$uuid:$langcode"] = $item;
    }
    return $items;
  }

  /**
   * Returns the entity's frontend path, without host or Drupal's base URL.
   *
   * NULL for entities without a page of their own: no canonical URL, or one
   * that is the edit form (menu links, media without standalone URLs).
   */
  private function path(EntityInterface $entity): ?string {
    // shortcut: after an alias change only the new path is sent, add the old
    // one when a frontend needs it.
    $templates = $entity->getEntityType()->getLinkTemplates();
    if (!isset($templates['canonical']) || $templates['canonical'] === ($templates['edit-form'] ?? NULL)) {
      return NULL;
    }
    try {
      $url = $entity->toUrl();
      // Without a language of its own the URL would take the request's.
      if ($entity->language()->isLocked()) {
        $url->setOption('language', $this->languageManager->getDefaultLanguage());
      }
      // TRUE keeps cache metadata out of the render context of the save.
      $generated = $url->toString(TRUE)->getGeneratedUrl();
    }
    catch (\Exception $e) {
      // The path is optional: never fail a save over it.
      $this->logger->warning('No frontend path for @type @id: @message', [
        '@type' => $entity->getEntityTypeId(),
        '@id' => $entity->id(),
        '@message' => $e->getMessage(),
      ]);
      return NULL;
    }
    // Language domains make the URL absolute; langcode names the language.
    $path = parse_url($generated, PHP_URL_PATH) ?: '/';
    return PreviewController::withoutBasePath($path, $this->requestStack->getCurrentRequest()?->getBaseUrl() ?? '');
  }

  /**
   * {@inheritdoc}
   */
  public function destruct(): void {
    $entities = array_values($this->queue);
    $this->queue = [];
    $config = $this->configFactory->get('headless_frontend_editing.settings');
    $secret = Settings::get('headless_frontend_editing_revalidate_secret');
    $base = (string) $config->get('frontend_internal_url');
    $path = (string) $config->get('revalidate_path');
    if (!$entities || !$secret || $base === '' || $path === '') {
      return;
    }
    try {
      $this->httpClient->request('POST', rtrim($base, '/') . '/' . ltrim($path, '/'), [
        'json' => ['entities' => $entities],
        'headers' => ['X-HFE-Revalidate-Secret' => $secret],
        'timeout' => 5,
        // A redirect would send the secret header on to another host.
        'allow_redirects' => FALSE,
      ]);
    }
    catch (GuzzleException $e) {
      $this->logger->warning('Frontend revalidation failed: @message', ['@message' => $e->getMessage()]);
    }
  }

}
