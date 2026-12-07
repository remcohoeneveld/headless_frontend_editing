<?php

declare(strict_types=1);

namespace Drupal\headless_frontend_editing;

use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\DestructableInterface;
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

  public function __construct(
    private readonly ConfigFactoryInterface $configFactory,
    private readonly ClientInterface $httpClient,
    #[Autowire(service: 'logger.channel.headless_frontend_editing')]
    private readonly LoggerInterface $logger,
    private readonly RequestStack $requestStack,
  ) {}

  /**
   * Queues an entity when its type is configured to trigger revalidation.
   *
   * Every translation is queued: untranslatable fields change all of them,
   * and a deleted entity is gone in every language. Entities with a canonical
   * URL also get their frontend path, read now: on delete, before the alias
   * goes.
   */
  public function queue(EntityInterface $entity): void {
    $type = $entity->getEntityTypeId();
    $uuid = $entity->uuid();
    $types = $this->configFactory->get('headless_frontend_editing.settings')->get('revalidate_entity_types') ?? [];
    if ($uuid === NULL || !in_array($type, $types, TRUE)) {
      return;
    }
    $langcodes = $entity instanceof TranslatableInterface ? array_keys($entity->getTranslationLanguages()) : [$entity->language()->getId()];
    foreach ($langcodes as $langcode) {
      $item = ['type' => $type, 'uuid' => $uuid, 'langcode' => $langcode];
      $path = $this->path($entity instanceof TranslatableInterface ? $entity->getTranslation($langcode) : $entity);
      if ($path !== NULL) {
        $item['path'] = $path;
      }
      $this->queue["$type:$uuid:$langcode"] = $item;
    }
  }

  /**
   * Returns the entity's frontend path, without Drupal's base path.
   */
  private function path(EntityInterface $entity): ?string {
    // shortcut: after an alias change only the new path is sent, add the old
    // one when a frontend needs it.
    if (!$entity->hasLinkTemplate('canonical')) {
      return NULL;
    }
    try {
      // TRUE keeps cache metadata out of the render context of the save.
      $url = $entity->toUrl()->toString(TRUE)->getGeneratedUrl();
    }
    catch (\Exception $e) {
      // The path is optional: never fail a save over it.
      return NULL;
    }
    // Language domains make the URL absolute; langcode names the language.
    $path = parse_url($url, PHP_URL_PATH) ?: '/';
    return PreviewController::withoutBasePath($path, $this->requestStack->getCurrentRequest()?->getBasePath() ?? '');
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
