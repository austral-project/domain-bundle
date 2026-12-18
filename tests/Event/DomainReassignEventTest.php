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

use Austral\DomainBundle\Event\DomainReassignEvent;
use Austral\DomainBundle\Tests\Fixtures\TestFilteredEntity;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The contract of the event of a reassignment (austral.domain.reassign) for the bundles that know a tree.
 */
#[CoversClass(DomainReassignEvent::class)]
final class DomainReassignEventTest extends TestCase
{
  public function testTheNameAndTheModes(): void
  {
    self::assertSame('austral.domain.reassign', DomainReassignEvent::NAME);
    self::assertSame('austral.domain.reassign.apply', DomainReassignEvent::NAME_APPLY);
    self::assertSame('replace', DomainReassignEvent::MODE_REPLACE);
    self::assertSame('remove', DomainReassignEvent::MODE_REMOVE);
  }

  public function testTheElementsChosenAreTheElementsToChange(): void
  {
    $first = new TestFilteredEntity();
    $second = new TestFilteredEntity();

    $event = $this->event(DomainReassignEvent::MODE_REPLACE, 'site', [$first, $second]);

    self::assertSame(DomainReassignEvent::MODE_REPLACE, $event->getMode());
    self::assertSame('site', $event->getDomainId());
    self::assertSame([$first, $second], $event->getSelected());
    self::assertSame([$first, $second], $event->getObjects());
    self::assertTrue($event->has($first));
    self::assertFalse($event->isRefused());
    self::assertSame([], $event->getRefusals());
    self::assertSame([], $event->getNotices());
  }

  public function testAnElementIsAddedOnce(): void
  {
    $chosen = new TestFilteredEntity();
    $child = new TestFilteredEntity();
    $event = $this->event(DomainReassignEvent::MODE_REPLACE, 'site', [$chosen]);
    self::assertFalse($event->has($child));

    self::assertSame($event, $event->add($child));
    $event->add($child)->add($chosen);

    self::assertTrue($event->has($child));
    self::assertSame([$chosen, $child], $event->getObjects());
    self::assertSame([$chosen], $event->getSelected(), 'The elements chosen are not changed.');
  }

  public function testARefusal(): void
  {
    $chosen = new TestFilteredEntity();
    $event = $this->event(DomainReassignEvent::MODE_REPLACE, 'site', [$chosen]);

    self::assertSame($event, $event->refuse($chosen, 'errors.page_domain_parent', ['%name%' => 'About']));
    $event->refuse($chosen, 'errors.other');

    self::assertTrue($event->isRefused());
    self::assertSame([
      ['object' => $chosen, 'reason' => 'errors.page_domain_parent', 'parameters' => ['%name%' => 'About']],
      ['object' => $chosen, 'reason' => 'errors.other', 'parameters' => []],
    ], $event->getRefusals());
  }

  public function testTheNotices(): void
  {
    $event = $this->event(DomainReassignEvent::MODE_REPLACE, 'site', []);

    self::assertSame($event, $event->notify('notices.renamed', ['%keyname%' => 'contact']));
    $event->notify('notices.other');

    self::assertSame([
      ['message' => 'notices.renamed', 'parameters' => ['%keyname%' => 'contact']],
      ['message' => 'notices.other', 'parameters' => []],
    ], $event->getNotices());
    self::assertFalse($event->isRefused(), 'A notice is not a refusal.');
  }

  public function testRemoveHasNoDomain(): void
  {
    $event = $this->event(DomainReassignEvent::MODE_REMOVE, null, []);

    self::assertSame(DomainReassignEvent::MODE_REMOVE, $event->getMode());
    self::assertNull($event->getDomainId());
  }

  /**
   * isUnattached() asks the closure of domain-bundle (unknown domain, or NULL with several sites).
   */
  public function testIsUnattachedAsksDomainBundle(): void
  {
    /** @var list<string|null> $asked */
    $asked = [];
    $event = new DomainReassignEvent(DomainReassignEvent::MODE_REPLACE, 'site', [], static function (?string $domainId) use (&$asked): bool {
      $asked[] = $domainId;

      return 'deleted' === $domainId;
    });

    self::assertTrue($event->isUnattached('deleted'));
    self::assertFalse($event->isUnattached(null));
    self::assertSame(['deleted', null], $asked);
  }

  /**
   * NAME_APPLY: the elements are known, add() and refuse() are refused; notify() stays allowed.
   */
  public function testDuringTheApplicationTheElementsCannotChange(): void
  {
    $chosen = new TestFilteredEntity();
    $event = $this->event(DomainReassignEvent::MODE_REPLACE, 'site', [$chosen]);
    self::assertFalse($event->isApplying());

    self::assertSame($event, $event->markApplying());

    self::assertTrue($event->isApplying());
    try
    {
      $event->add(new TestFilteredEntity());
      self::fail('add() is refused.');
    }
    catch (\LogicException)
    {
    }
    try
    {
      $event->refuse($chosen, 'errors.late');
      self::fail('refuse() is refused.');
    }
    catch (\LogicException)
    {
    }
    $event->notify('notices.renamed');
    self::assertSame([$chosen], $event->getObjects());
    self::assertFalse($event->isRefused());
    self::assertCount(1, $event->getNotices());
  }

  public function testARefusedReassignmentCannotBeApplied(): void
  {
    $chosen = new TestFilteredEntity();
    $event = $this->event(DomainReassignEvent::MODE_REPLACE, 'site', [$chosen]);
    $event->refuse($chosen, 'errors.refused');

    $this->expectException(\LogicException::class);
    $event->markApplying();
  }

  /**
   * @return iterable<string, array{string, string|null}>
   */
  public static function invalidArguments(): iterable
  {
    yield 'unknown mode' => ['move', 'site'];
    yield 'empty mode' => ['', 'site'];
    yield 'replace without domain' => [DomainReassignEvent::MODE_REPLACE, null];
  }

  #[DataProvider('invalidArguments')]
  public function testTheConstructorRefusesAnInvalidMode(string $mode, ?string $domainId): void
  {
    $this->expectException(\InvalidArgumentException::class);

    $this->event($mode, $domainId, [new TestFilteredEntity()]);
  }

  /**
   * @param list<TestFilteredEntity> $selected
   *
   * @return DomainReassignEvent<object>
   */
  private function event(string $mode, ?string $domainId, array $selected): DomainReassignEvent
  {
    return new DomainReassignEvent($mode, $domainId, $selected, static fn (?string $domainId): bool => 'deleted' === $domainId);
  }
}
