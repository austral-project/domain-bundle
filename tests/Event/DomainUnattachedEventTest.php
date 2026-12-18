<?php

/*
 * This file is part of the Austral Domain Bundle package.
 *
 * (c) Austral <support@austral.dev>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

declare(strict_types=1);

namespace Austral\DomainBundle\Tests\Event;

use Austral\DomainBundle\Event\DomainUnattachedEvent;
use Austral\DomainBundle\Tests\Fixtures\TestFilteredEntity;
use Austral\DomainBundle\Tests\Fixtures\TestMultiDomainEntity;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * The contract of the event of the list of the elements to attach (austral.domain.unattached).
 */
#[CoversClass(DomainUnattachedEvent::class)]
final class DomainUnattachedEventTest extends TestCase
{
  public function testTheElementsByClass(): void
  {
    $parent = new TestFilteredEntity();
    $child = new TestFilteredEntity();
    $shared = new TestMultiDomainEntity();

    $event = $this->event(['pages' => [$parent, $child], 'shared' => [$shared]]);

    self::assertSame('austral.domain.unattached', DomainUnattachedEvent::NAME);
    self::assertSame(['pages' => [$parent, $child], 'shared' => [$shared]], $event->getElements());
    self::assertSame([$parent, $child, $shared], $event->getAllElements());
  }

  public function testAnElementIsRemovedFromItsClass(): void
  {
    $parent = new TestFilteredEntity();
    $child = new TestFilteredEntity();
    $other = new TestFilteredEntity();
    $shared = new TestMultiDomainEntity();
    $event = $this->event(['pages' => [$parent, $child, $other], 'shared' => [$shared]]);

    self::assertSame($event, $event->remove($child));
    $event->remove($shared)->remove(new TestFilteredEntity());

    self::assertSame(['pages' => [$parent, $other], 'shared' => []], $event->getElements(), 'The same object only, the keys are kept.');
    self::assertSame([$parent, $other], $event->getAllElements());
  }

  /**
   * The elements are kept by object: the same object given twice in a class is one element.
   */
  public function testTheSameObjectIsListedOnce(): void
  {
    $page = new TestFilteredEntity();
    $other = new TestFilteredEntity();

    $event = $this->event(['pages' => [$page, $other, $page]]);

    self::assertSame(['pages' => [$page, $other]], $event->getElements());
    $event->remove($page);
    self::assertSame(['pages' => [$other]], $event->getElements());
  }

  public function testWithoutElement(): void
  {
    self::assertSame([], $this->event([])->getAllElements());
  }

  public function testIsUnattachedAsksDomainBundle(): void
  {
    $event = $this->event([]);

    self::assertTrue($event->isUnattached('deleted'));
    self::assertTrue($event->isUnattached(null));
    self::assertFalse($event->isUnattached('site'));
  }

  /**
   * @param array<string, list<TestFilteredEntity|TestMultiDomainEntity>> $elements
   *
   * @return DomainUnattachedEvent<object>
   */
  private function event(array $elements): DomainUnattachedEvent
  {
    return new DomainUnattachedEvent($elements, static fn (?string $domainId): bool => null === $domainId || 'deleted' === $domainId);
  }
}
