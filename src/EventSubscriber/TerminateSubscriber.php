<?php

declare(strict_types=1);

namespace Drupal\node_access_rebuild_guard\EventSubscriber;

use Drupal\node_access_rebuild_guard\RebuildGuard;
use Drupal\node_access_rebuild_guard\ResponseProtector;
use Symfony\Component\DependencyInjection\Attribute\AutowireServiceClosure;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpKernel\Event\TerminateEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Does the bookkeeping after the response has been sent.
 *
 * Counting a protected response, closing a stale window and running a due
 * second invalidation all write to the database, so they wait until the
 * visitor already has the page. The services are closures so that a page
 * cache hit, which needs none of this, does not build them.
 */
class TerminateSubscriber implements EventSubscriberInterface {

  public function __construct(
    #[AutowireServiceClosure(ResponseProtector::class)]
    protected readonly \Closure $protector,
    #[AutowireServiceClosure(RebuildGuard::class)]
    protected readonly \Closure $guard,
  ) {}

  /**
   * Reacts to kernel.terminate.
   */
  public function onTerminate(TerminateEvent $event): void {
    // A page cache hit was not rendered, so it was not protected, and the
    // next miss does the maintenance just as well.
    if ($event->getResponse()->headers->get('X-Drupal-Cache') === 'HIT') {
      return;
    }
    $protector = ($this->protector)();
    assert($protector instanceof ResponseProtector);
    $protector->flush();
    $guard = ($this->guard)();
    assert($guard instanceof RebuildGuard);
    $guard->maintain();
  }

  /**
   * {@inheritdoc}
   */
  public static function getSubscribedEvents(): array {
    return [KernelEvents::TERMINATE => ['onTerminate', -100]];
  }

}
