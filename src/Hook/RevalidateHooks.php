<?php

declare(strict_types=1);

namespace Drupal\headless_frontend_editing\Hook;

use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Hook\Attribute\Hook;
use Drupal\headless_frontend_editing\Revalidator;

/**
 * Queues content changes for frontend revalidation.
 */
final class RevalidateHooks {

  public function __construct(
    private readonly Revalidator $revalidator,
  ) {}

  /**
   * Implements hook_entity_insert() and hook_entity_update().
   */
  #[Hook('entity_insert')]
  #[Hook('entity_update')]
  public function revalidate(EntityInterface $entity): void {
    $this->revalidator->queue($entity);
  }

  /**
   * Implements hook_entity_predelete().
   *
   * By hook_entity_delete the path alias is gone, so paths are read now.
   */
  #[Hook('entity_predelete')]
  public function predelete(EntityInterface $entity): void {
    $this->revalidator->prepareDelete($entity);
  }

  /**
   * Implements hook_entity_delete().
   *
   * Queued only now, so a delete that fails is not sent.
   */
  #[Hook('entity_delete')]
  public function delete(EntityInterface $entity): void {
    $this->revalidator->queueDeleted($entity);
  }

}
