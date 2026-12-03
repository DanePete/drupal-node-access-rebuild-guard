<?php

declare(strict_types=1);

namespace Drupal\node_access_rebuild_guard\EventSubscriber;

use Drupal\Core\Database\DatabaseException;
use Drupal\node_access_rebuild_guard\RebuildGuard;
use Drupal\node_access_rebuild_guard\ResponseProtector;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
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
    #[Autowire(service: 'logger.channel.node_access_rebuild_guard')]
    protected readonly LoggerInterface $logger,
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
    // Each step is a few database writes after the response has gone out.
    // A deadlock or a lost connection in one must not skip the other, which
    // may be what closes a dead rebuild's window, nor escape into the
    // termination of a request that has already been answered. Anything
    // other than a database error is a bug and is left to surface.
    try {
      $protector = ($this->protector)();
      assert($protector instanceof ResponseProtector);
      $protector->flush();
    }
    catch (DatabaseException $e) {
      $this->logger->error('Could not count a response kept out of the caches: @message', ['@message' => $e->getMessage()]);
    }
    try {
      $guard = ($this->guard)();
      assert($guard instanceof RebuildGuard);
      $guard->maintain();
    }
    catch (DatabaseException $e) {
      $this->logger->error('Rebuild window maintenance failed; the next request or cron run retries it: @message', ['@message' => $e->getMessage()]);
    }
  }

  /**
   * {@inheritdoc}
   */
  public static function getSubscribedEvents(): array {
    return [KernelEvents::TERMINATE => ['onTerminate', -100]];
  }

}
