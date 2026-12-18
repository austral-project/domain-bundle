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

namespace Austral\DomainBundle\Tests\Services;

use Austral\Contracts\Entity\EntityInterface;
use Austral\DomainBundle\Event\DomainReassignEvent;
use Austral\DomainBundle\Event\DomainUnattachedEvent;
use Austral\DomainBundle\Services\DomainReassignment;
use Austral\DomainBundle\Services\DomainsManagement;
use Austral\DomainBundle\Tests\Bridge\Admin\AdminWebTestCase;
use Austral\DomainBundle\Tests\Fixtures\Admin\Entity\Article;
use Austral\DomainBundle\Tests\Fixtures\Admin\Entity\Domain;
use Austral\DomainBundle\Tests\Fixtures\Admin\Entity\MultiDomainArticle;
use Austral\DomainBundle\Tests\Fixtures\Admin\Entity\User;
use Austral\EntityBundle\Event\EntityManagerEvent;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;

/**
 * The elements not attached to a domain (found by the mapping of entity-bundle) and their reassignment, on the test
 * application (SQLite): the articles (one domain, autoDomainId, forAllDomainEnabled) and the articles of several
 * domains (getDomainIds(), as maker-bundle makes them).
 */
#[CoversClass(DomainReassignment::class)]
final class DomainReassignmentTest extends AdminWebTestCase
{
  /**
   * A domain that does not exist (deleted).
   */
  private const string DELETED = 'deleted-domain';

  public function testTheClassesFilteredByDomainAreFoundByTheMapping(): void
  {
    $reassignment = $this->reassignment();
    $classes = $reassignment->classes();

    self::assertContains(Article::class, $classes);
    self::assertContains(MultiDomainArticle::class, $classes);
    self::assertNotContains(Domain::class, $classes);
    self::assertNotContains(User::class, $classes);
    self::assertFalse($reassignment->isMultiDomainClass(Article::class), 'autoDomainId: one domain.');
    self::assertTrue($reassignment->isMultiDomainClass(MultiDomainArticle::class), 'getDomainIds(): several domains.');
    self::assertSame($classes, $reassignment->classes(), 'Read once.');
  }

  /**
   * @return iterable<string, array{bool}>
   */
  public static function oneSite(): iterable
  {
    yield 'without domain (virtual master domain)' => [false];
    yield 'one domain' => [true];
  }

  /**
   * Without domain in the database (virtual master domain) or with one site: the elements of a domain that does not
   * exist are listed, the elements without domain (NULL) belong to the master domain.
   */
  #[DataProvider('oneSite')]
  public function testWithOneSiteOnlyTheElementsOfAnUnknownDomainAreListed(bool $withDomain): void
  {
    $main = $withDomain ? $this->domain('Main site', 'main') : null;
    $deleted = $this->article('Of a deleted domain', self::DELETED);
    $this->articleWithoutDomain('Of 3.1');
    $this->article('Saved without domain', DomainsManagement::DOMAIN_ID_MASTER);
    $this->article('Of all the domains', DomainsManagement::DOMAIN_ID_FOR_ALL_DOMAINS);
    if (null !== $main)
    {
      $this->article('Of the main site', $main->getId());
    }

    $reassignment = $this->reassignment();
    self::assertFalse($reassignment->isUnattached(null), 'One master domain: NULL is the master domain.');
    self::assertTrue($reassignment->isUnattached(self::DELETED));
    self::assertFalse($reassignment->isUnattached(DomainsManagement::DOMAIN_ID_MASTER));
    self::assertFalse($reassignment->isUnattached(DomainsManagement::DOMAIN_ID_FOR_ALL_DOMAINS));
    self::assertSame([$this->key(Article::class) => [$deleted->getId()]], $this->listedIds($reassignment));
    self::assertTrue($reassignment->exists());
  }

  /**
   * A disabled domain still exists: its elements are attached.
   */
  public function testTheElementsOfADisabledDomainAreAttached(): void
  {
    $this->domain('Main site', 'main');
    $disabled = $this->domain('Disabled site', 'disabled', true, false, 1);
    $disabled->setIsEnabled(false);
    $this->doctrine()->flush();
    $this->domainsManagement()->reset();
    $this->article('Of the disabled site', $disabled->getId());

    self::assertSame([], $this->reassignment()->unattached());
    self::assertFalse($this->reassignment()->exists());
  }

  /**
   * Several master domains (several sites): the elements without domain (NULL) are listed too.
   */
  public function testWithSeveralSitesTheElementsWithoutDomainAreListed(): void
  {
    $main = $this->domain('Main site', 'main');
    $other = $this->domain('Other site', 'other', true, false, 1);
    $deleted = $this->article('Of a deleted domain', self::DELETED);
    $withoutDomain = $this->articleWithoutDomain('Of 3.1');
    $this->article('Saved without domain', DomainsManagement::DOMAIN_ID_MASTER);
    $this->article('Of all the domains', DomainsManagement::DOMAIN_ID_FOR_ALL_DOMAINS);
    $this->article('Of the main site', $main->getId());
    $this->article('Of the other site', $other->getId());

    $reassignment = $this->reassignment();
    self::assertTrue($reassignment->isUnattached(null));
    $listed = $this->listedIds($reassignment)[$this->key(Article::class)] ?? [];
    sort($listed);
    $expected = [$deleted->getId(), $withoutDomain];
    sort($expected);
    self::assertSame($expected, $listed);
    self::assertTrue($reassignment->exists());
  }

  /**
   * The entities of several domains: listed when one of their domains does not exist any more.
   */
  public function testAnEntityOfSeveralDomainsIsListedWhenOneOfItsDomainsIsUnknown(): void
  {
    $main = $this->domain('Main site', 'main');
    $other = $this->domain('Other site', 'other', true, false, 1);
    $unknown = $this->multiDomainArticle('With deleted domains', [$main->getId(), self::DELETED, 'deleted-too', self::DELETED]);
    $this->multiDomainArticle('Attached', [$main->getId(), $other->getId()]);
    $this->multiDomainArticle('Without domain', []);

    $reassignment = $this->reassignment();
    self::assertSame([$this->key(MultiDomainArticle::class) => [$unknown->getId()]], $this->listedIds($reassignment));
    self::assertSame([self::DELETED, 'deleted-too'], $reassignment->unknownDomainIds($unknown), 'Once each.');
    self::assertSame([], $reassignment->unknownDomainIds(new Article('Of one domain', self::DELETED)), 'Not an entity of several domains.');
    self::assertTrue($reassignment->exists());
  }

  /**
   * The destinations: the sites (the master domain first, not the domains of a language), "every domain" when the
   * entity allows it and there are several domains.
   */
  public function testTheTargetsAreTheSites(): void
  {
    $main = $this->domain('Main site', 'main');
    $other = $this->domain('Other site', 'other', true, false, 1);
    $english = $this->domain('English site', 'english', false, false, 2);
    $english->setIsTranslate(true);
    $english->setMaster($main);
    $english->setLanguage('en');
    $this->doctrine()->flush();
    $this->domainsManagement()->reset();

    $reassignment = $this->reassignment();
    self::assertSame([$main->getId(), $other->getId(), DomainsManagement::DOMAIN_ID_FOR_ALL_DOMAINS], array_keys($reassignment->targets(Article::class)));
    self::assertNull($reassignment->targets(Article::class)[DomainsManagement::DOMAIN_ID_FOR_ALL_DOMAINS]);
    self::assertSame([$main->getId(), $other->getId()], array_keys($reassignment->targets(MultiDomainArticle::class)), 'Not forAllDomainEnabled.');
  }

  public function testWithOneDomainTheTargetIsThisDomain(): void
  {
    $main = $this->domain('Main site', 'main');

    self::assertSame([$main->getId()], array_keys($this->reassignment()->targets(Article::class)), 'One domain: not "every domain".');
  }

  public function testWithoutDomainTheTargetIsTheVirtualMasterDomain(): void
  {
    $targets = $this->reassignment()->targets(Article::class);

    self::assertSame([DomainsManagement::DOMAIN_ID_MASTER], array_keys($targets));
  }

  public function testAnElementIsReattachedToTheSiteChosen(): void
  {
    $this->domain('Main site', 'main');
    $other = $this->domain('Other site', 'other', true, false, 1);
    $deleted = $this->article('Of a deleted domain', self::DELETED);
    $withoutDomain = $this->articleWithoutDomain('Of 3.1');
    $kept = $this->article('Of a deleted domain, not chosen', self::DELETED);

    $event = $this->reassignment()->reassign($this->key(Article::class), [$deleted->getId(), $withoutDomain, $withoutDomain], DomainReassignEvent::MODE_REPLACE, $other->getId());

    self::assertFalse($event->isRefused());
    self::assertCount(2, $event->getObjects(), 'An id given twice is one element.');
    self::assertSame($other->getId(), $this->domainIdOf($deleted->getId()));
    self::assertSame($other->getId(), $this->domainIdOf($withoutDomain));
    self::assertSame(self::DELETED, $this->domainIdOf($kept->getId()));
    self::assertTrue($this->reassignment()->exists(), 'The element not chosen is still to attach.');
  }

  public function testAnElementCanGoToEveryDomainWhenTheEntityAllowsIt(): void
  {
    $this->domain('Main site', 'main');
    $this->domain('Other site', 'other', true, false, 1);
    $deleted = $this->article('Of a deleted domain', self::DELETED);

    $this->reassignment()->reassign($this->key(Article::class), [$deleted->getId()], DomainReassignEvent::MODE_REPLACE, DomainsManagement::DOMAIN_ID_FOR_ALL_DOMAINS);

    self::assertSame(DomainsManagement::DOMAIN_ID_FOR_ALL_DOMAINS, $this->domainIdOf($deleted->getId()));
  }

  public function testWithoutDomainAnElementGoesToTheVirtualMasterDomain(): void
  {
    $deleted = $this->article('Of a deleted domain', self::DELETED);

    $this->reassignment()->reassign($this->key(Article::class), [$deleted->getId()], DomainReassignEvent::MODE_REPLACE, DomainsManagement::DOMAIN_ID_MASTER);

    self::assertSame(DomainsManagement::DOMAIN_ID_MASTER, $this->domainIdOf($deleted->getId()));
  }

  /**
   * The ids of elements that do not exist or are attached to a domain are ignored: nothing is changed.
   */
  public function testTheElementsAttachedToADomainAreIgnored(): void
  {
    $main = $this->domain('Main site', 'main');
    $other = $this->domain('Other site', 'other', true, false, 1);
    $attached = $this->article('Of the main site', $main->getId());

    $event = $this->reassignment()->reassign($this->key(Article::class), [$attached->getId(), 'unknown-id'], DomainReassignEvent::MODE_REPLACE, $other->getId());

    self::assertSame([], $event->getObjects());
    self::assertFalse($event->isRefused());
    self::assertSame($main->getId(), $this->domainIdOf($attached->getId()));
  }

  /**
   * During the flush, the filter domain is the domain chosen (DomainAttachment attaches the children without domain to
   * it); it is given back after.
   */
  public function testTheFilterDomainOfTheFlushIsTheDomainChosen(): void
  {
    $main = $this->domain('Main site', 'main');
    $other = $this->domain('Other site', 'other', true, false, 1);
    $deleted = $this->article('Of a deleted domain', self::DELETED);
    $reassignment = $this->reassignment();
    self::assertSame($main->getId(), $this->domainsManagement()->getFilterDomainId());
    /** @var list<string|null> $filters */
    $filters = [];
    $this->dispatcher()->addListener(EntityManagerEvent::EVENT_UPDATE, function () use (&$filters): void {
      $filters[] = $this->domainsManagement()->getFilterDomainId();
    });

    $reassignment->reassign($this->key(Article::class), [$deleted->getId()], DomainReassignEvent::MODE_REPLACE, $other->getId());

    self::assertSame([$other->getId()], $filters);
    self::assertSame($main->getId(), $this->domainsManagement()->getFilterDomainId());
  }

  /**
   * @return iterable<string, array{string, string, bool}>
   */
  public static function invalidChoices(): iterable
  {
    yield 'a key that is not filtered by domain' => ['unknown', DomainReassignEvent::MODE_REPLACE, true];
    yield 'a domain that is not a target' => ['article', DomainReassignEvent::MODE_REPLACE, false];
    yield 'an unknown mode' => ['article', 'move', true];
    yield 'remove for an entity of one domain' => ['article', DomainReassignEvent::MODE_REMOVE, true];
  }

  #[DataProvider('invalidChoices')]
  public function testAChoiceThatIsNotOfferedIsRefused(string $key, string $mode, bool $validDomain): void
  {
    $main = $this->domain('Main site', 'main');
    $english = $this->domain('English site', 'english', false, false, 1);
    $deleted = $this->article('Of a deleted domain', self::DELETED);
    $key = 'article' === $key ? $this->key(Article::class) : $key;

    try
    {
      $this->reassignment()->reassign($key, [$deleted->getId()], $mode, $validDomain ? $main->getId() : $english->getId());
      self::fail('An exception is expected.');
    }
    catch (\InvalidArgumentException)
    {
      self::assertSame(self::DELETED, $this->domainIdOf($deleted->getId()), 'Nothing is changed.');
    }
  }

  public function testReplaceWithoutDomainIsRefused(): void
  {
    $deleted = $this->article('Of a deleted domain', self::DELETED);

    $this->expectException(\InvalidArgumentException::class);
    $this->reassignment()->reassign($this->key(Article::class), [$deleted->getId()], DomainReassignEvent::MODE_REPLACE, null);
  }

  /**
   * MODE_REPLACE for an entity of several domains: its unknown domains are replaced by the domain chosen, once, where
   * the first unknown domain was; a domain already in the list is not added twice.
   */
  public function testTheUnknownDomainsOfAnEntityOfSeveralDomainsAreReplaced(): void
  {
    $main = $this->domain('Main site', 'main');
    $other = $this->domain('Other site', 'other', true, false, 1);
    $third = $this->domain('Third site', 'third', true, false, 2);
    $first = $this->multiDomainArticle('First', [$main->getId(), self::DELETED, $third->getId(), 'deleted-too']);
    $second = $this->multiDomainArticle('Second', [self::DELETED, $other->getId()]);

    $event = $this->reassignment()->reassign($this->key(MultiDomainArticle::class), [$first->getId(), $second->getId()], DomainReassignEvent::MODE_REPLACE, $other->getId());

    self::assertFalse($event->isRefused());
    self::assertSame([$main->getId(), $other->getId(), $third->getId()], $this->domainIdsOf($first->getId()));
    self::assertSame([$other->getId()], $this->domainIdsOf($second->getId()), 'No duplicate.');
    self::assertFalse($this->reassignment()->exists());
  }

  public function testTheUnknownDomainsOfAnEntityOfSeveralDomainsAreRemoved(): void
  {
    $main = $this->domain('Main site', 'main');
    $this->domain('Other site', 'other', true, false, 1);
    $article = $this->multiDomainArticle('Article', [self::DELETED, $main->getId(), 'deleted-too']);

    $event = $this->reassignment()->reassign($this->key(MultiDomainArticle::class), [$article->getId()], DomainReassignEvent::MODE_REMOVE, 'ignored');

    self::assertFalse($event->isRefused());
    self::assertNull($event->getDomainId(), 'No domain in MODE_REMOVE.');
    self::assertSame([$main->getId()], $this->domainIdsOf($article->getId()));
  }

  /**
   * MODE_REMOVE that would empty a list of domains is refused by domain-bundle, before the listeners: nothing is saved,
   * the other elements chosen included.
   */
  public function testRemovingEveryDomainIsRefused(): void
  {
    $main = $this->domain('Main site', 'main');
    $this->domain('Other site', 'other', true, false, 1);
    $empty = $this->multiDomainArticle('Only deleted domains', [self::DELETED, 'deleted-too']);
    $other = $this->multiDomainArticle('Mixed', [self::DELETED, $main->getId()]);
    $dispatched = false;
    $this->dispatcher()->addListener(DomainReassignEvent::NAME, static function () use (&$dispatched): void {
      $dispatched = true;
    });

    $event = $this->reassignment()->reassign($this->key(MultiDomainArticle::class), [$empty->getId(), $other->getId()], DomainReassignEvent::MODE_REMOVE, null);

    self::assertTrue($event->isRefused());
    self::assertCount(1, $event->getRefusals());
    self::assertSame(DomainReassignment::REFUSAL_EMPTY_DOMAINS, $event->getRefusals()[0]['reason']);
    self::assertSame(['%name%' => 'Only deleted domains'], $event->getRefusals()[0]['parameters']);
    self::assertFalse($dispatched, 'The listeners are not asked.');
    self::assertSame([self::DELETED, 'deleted-too'], $this->domainIdsOf($empty->getId()));
    self::assertSame([self::DELETED, $main->getId()], $this->domainIdsOf($other->getId()));
  }

  /**
   * A listener (a bundle that knows a tree) adds the elements of the branch: they are changed and saved too.
   */
  public function testTheElementsAddedByAListenerAreReattached(): void
  {
    $main = $this->domain('Main site', 'main');
    $deleted = $this->article('Parent', self::DELETED);
    $child = $this->article('Child', self::DELETED);
    $this->dispatcher()->addListener(DomainReassignEvent::NAME, function (DomainReassignEvent $event) use ($child): void {
      self::assertSame(DomainReassignEvent::MODE_REPLACE, $event->getMode());
      self::assertCount(1, $event->getSelected());
      self::assertTrue($event->isUnattached(self::DELETED));
      $loaded = $this->doctrine()->find(Article::class, $child->getId());
      self::assertInstanceOf(Article::class, $loaded);
      $event->add($loaded);
    });

    $event = $this->reassignment()->reassign($this->key(Article::class), [$deleted->getId()], DomainReassignEvent::MODE_REPLACE, $main->getId());

    self::assertCount(2, $event->getObjects());
    self::assertSame($main->getId(), $this->domainIdOf($deleted->getId()));
    self::assertSame($main->getId(), $this->domainIdOf($child->getId()));
  }

  /**
   * A refusal of a listener: nothing is saved, the refusals are given back.
   */
  public function testARefusalOfAListenerSavesNothing(): void
  {
    $main = $this->domain('Main site', 'main');
    $deleted = $this->article('Of a deleted domain', self::DELETED);
    $this->dispatcher()->addListener(DomainReassignEvent::NAME, static function (DomainReassignEvent $event): void {
      $event->refuse($event->getSelected()[0], 'errors.refused', ['%name%' => 'Refused']);
    });
    $updates = 0;
    $this->dispatcher()->addListener(EntityManagerEvent::EVENT_UPDATE, static function () use (&$updates): void {
      ++$updates;
    });

    $event = $this->reassignment()->reassign($this->key(Article::class), [$deleted->getId()], DomainReassignEvent::MODE_REPLACE, $main->getId());

    self::assertTrue($event->isRefused());
    self::assertSame('errors.refused', $event->getRefusals()[0]['reason']);
    self::assertSame(0, $updates);
    self::assertSame(self::DELETED, $this->domainIdOf($deleted->getId()));
    self::assertSame($main->getId(), $this->domainsManagement()->getFilterDomainId(), 'The filter domain is not changed.');
  }

  /**
   * DomainUnattachedEvent: a listener removes an element whose parent is listed too (only the roots are listed); a
   * class without element left is not given.
   */
  public function testAListenerRemovesAnElementFromTheList(): void
  {
    $parent = $this->article('Parent', self::DELETED);
    $child = $this->article('Child', self::DELETED);
    $this->dispatcher()->addListener(DomainUnattachedEvent::NAME, static function (DomainUnattachedEvent $event) use ($child): void {
      self::assertFalse($event->isUnattached(null));
      foreach ($event->getAllElements() as $element)
      {
        if ($element->getId() === $child->getId())
        {
          $event->remove($element);
        }
      }
    });

    $reassignment = $this->reassignment();
    self::assertSame([$this->key(Article::class) => [$parent->getId()]], $this->listedIds($reassignment));
    self::assertSame(0, $reassignment->unattached()[$this->key(Article::class)]['more'], 'Both were read: none is "more".');
    self::assertTrue($reassignment->exists());
  }

  public function testTheEventIsNotDispatchedWithoutElement(): void
  {
    $dispatched = false;
    $this->dispatcher()->addListener(DomainUnattachedEvent::NAME, static function () use (&$dispatched): void {
      $dispatched = true;
    });

    self::assertSame([], $this->reassignment()->unattached());
    self::assertFalse($dispatched);
  }

  /**
   * The domains are read at the first call, again after reset() (kernel.reset).
   */
  public function testResetForgetsTheDomainsRead(): void
  {
    $reassignment = $this->reassignment();
    self::assertTrue($reassignment->isUnattached('later'));
    $domain = new Domain();
    $domain->setId('later');
    $domain->setName('Later')->setKeyname('later')->setDomain('later.test')->setIsMaster(true)->setIsEnabled(true);
    $this->doctrine()->persist($domain);
    $this->doctrine()->flush();

    self::assertTrue($reassignment->isUnattached('later'), 'Kept until reset().');
    $reassignment->reset();
    self::assertFalse($reassignment->isUnattached('later'));
  }

  /**
   * The callback of the rights: the classes it refuses are neither read by exists() nor listed by unattached().
   */
  public function testTheClassesNotAllowedAreNotRead(): void
  {
    $main = $this->domain('Main site', 'main');
    $this->article('Of a deleted domain', self::DELETED);
    $shared = $this->multiDomainArticle('With a deleted domain', [$main->getId(), self::DELETED]);
    $reassignment = $this->reassignment();

    self::assertFalse($reassignment->exists(static fn (string $class): bool => false));
    self::assertSame([], $reassignment->unattached(static fn (string $class): bool => false));
    self::assertTrue($reassignment->exists(static fn (string $class): bool => MultiDomainArticle::class === $class));
    $listed = $reassignment->unattached(static fn (string $class): bool => MultiDomainArticle::class === $class);
    self::assertSame([$this->key(MultiDomainArticle::class)], array_keys($listed));
    self::assertSame([$shared->getId()], array_map(static fn (EntityInterface $object): string => (string) $object->getId(), $listed[$this->key(MultiDomainArticle::class)]['objects']));
  }

  /**
   * exists() stops at the first class with an element: the callback is not asked for the next classes.
   */
  public function testExistsStopsAtTheFirstElement(): void
  {
    $main = $this->domain('Main site', 'main');
    $this->article('Of a deleted domain', self::DELETED);
    $this->multiDomainArticle('With a deleted domain', [$main->getId(), self::DELETED]);
    /** @var list<string> $asked */
    $asked = [];

    self::assertTrue($this->reassignment()->exists(static function (string $class) use (&$asked): bool {
      $asked[] = $class;

      return true;
    }));
    self::assertCount(1, $asked, 'Both classes have an element: the first one is enough.');
  }

  public function testExistsWithoutElement(): void
  {
    $main = $this->domain('Main site', 'main');
    $this->article('Of the main site', $main->getId());
    $this->multiDomainArticle('Attached', [$main->getId()]);

    self::assertFalse($this->reassignment()->exists());
  }

  public function testTheLimitsOfTheService(): void
  {
    self::assertSame(200, DomainReassignment::LIST_LIMIT);
    self::assertSame(500, DomainReassignment::MAX_IDS);
    self::assertSame(500, DomainReassignment::BATCH_SIZE);
  }

  /**
   * An entity of one domain: $limit elements at most (by domain then id), "more" is the number of the others (COUNT).
   */
  public function testTheListOfAClassOfOneDomainIsLimited(): void
  {
    $ids = [];
    foreach (['a', 'b', 'c'] as $letter)
    {
      $ids[] = $this->article("Article {$letter}", self::DELETED)->getId();
    }
    sort($ids);
    $key = $this->key(Article::class);
    $reassignment = $this->reassignment();

    $listed = $reassignment->unattached(null, 2);
    self::assertSame(\array_slice($ids, 0, 2), array_map(static fn (EntityInterface $object): string => (string) $object->getId(), $listed[$key]['objects']), 'By id.');
    self::assertSame(1, $listed[$key]['more']);

    $listed = $reassignment->unattached(null, 0);
    self::assertCount(1, $listed[$key]['objects'], 'One element at least.');
    self::assertSame(2, $listed[$key]['more']);

    $listed = $reassignment->unattached();
    self::assertCount(3, $listed[$key]['objects']);
    self::assertSame(0, $listed[$key]['more']);
  }

  /**
   * An entity of several domains: $limit elements at most, "more" counts the other entities with an unknown domain
   * only.
   */
  public function testTheListOfAClassOfSeveralDomainsIsLimited(): void
  {
    $main = $this->domain('Main site', 'main');
    foreach (['a', 'b', 'c'] as $letter)
    {
      $this->multiDomainArticle("Shared {$letter}", [$main->getId(), self::DELETED]);
    }
    $this->multiDomainArticle('Attached', [$main->getId()]);
    $key = $this->key(MultiDomainArticle::class);

    $listed = $this->reassignment()->unattached(null, 2);

    self::assertCount(2, $listed[$key]['objects']);
    self::assertSame(1, $listed[$key]['more'], 'The attached entity is not counted.');
  }

  /**
   * The entities of several domains are read by batches of BATCH_SIZE rows: an element after the first batch is found.
   */
  public function testTheEntitiesOfSeveralDomainsAreReadByBatches(): void
  {
    $main = $this->domain('Main site', 'main');
    for ($index = 0; $index < DomainReassignment::BATCH_SIZE; ++$index)
    {
      $this->doctrine()->persist(new MultiDomainArticle("Attached {$index}", [$main->getId()]));
    }
    // The ids are uuids (hexadecimal): "z" is read last (by id)
    $last = new MultiDomainArticle('Last', [self::DELETED]);
    $last->setId('zzzzzzzz-last');
    $this->doctrine()->persist($last);
    $this->doctrine()->flush();
    $reassignment = $this->reassignment();

    self::assertTrue($reassignment->exists());
    $listed = $reassignment->unattached();
    self::assertSame(['zzzzzzzz-last'], array_map(static fn (EntityInterface $object): string => (string) $object->getId(), $listed[$this->key(MultiDomainArticle::class)]['objects']));
    self::assertSame(0, $listed[$this->key(MultiDomainArticle::class)]['more']);
  }

  /**
   * More than MAX_IDS ids: refused before any query, nothing is changed.
   */
  public function testTooManyIdsAreRefused(): void
  {
    $main = $this->domain('Main site', 'main');
    $deleted = $this->article('Of a deleted domain', self::DELETED);
    $ids = [$deleted->getId()];
    for ($index = 0; $index < DomainReassignment::MAX_IDS; ++$index)
    {
      $ids[] = "unknown-{$index}";
    }

    try
    {
      $this->reassignment()->reassign($this->key(Article::class), $ids, DomainReassignEvent::MODE_REPLACE, $main->getId());
      self::fail('An exception is expected.');
    }
    catch (\InvalidArgumentException)
    {
      self::assertSame(self::DELETED, $this->domainIdOf($deleted->getId()));
    }
  }

  public function testMaxIdsGivenTwiceAreOneSetOfIds(): void
  {
    $main = $this->domain('Main site', 'main');
    $deleted = $this->article('Of a deleted domain', self::DELETED);
    $ids = array_fill(0, DomainReassignment::MAX_IDS + 1, $deleted->getId());

    $event = $this->reassignment()->reassign($this->key(Article::class), $ids, DomainReassignEvent::MODE_REPLACE, $main->getId());

    self::assertCount(1, $event->getObjects(), 'The same id many times is one element.');
    self::assertSame($main->getId(), $this->domainIdOf($deleted->getId()));
  }

  /**
   * The two phases: NAME (nothing changed yet, add() and refuse() allowed), then NAME_APPLY (the domains are changed,
   * add() and refuse() are refused, notify() allowed), then the flush.
   */
  public function testTheChangesAreMadeAfterTheCheck(): void
  {
    $main = $this->domain('Main site', 'main');
    $deleted = $this->article('Of a deleted domain', self::DELETED);
    /** @var list<string> $steps */
    $steps = [];
    $this->dispatcher()->addListener(DomainReassignEvent::NAME, static function (DomainReassignEvent $event) use (&$steps): void {
      $steps[] = 'check';
      self::assertFalse($event->isApplying());
      $object = $event->getSelected()[0];
      self::assertInstanceOf(Article::class, $object);
      self::assertSame(self::DELETED, $object->getDomainId(), 'Nothing is changed during the check.');
    });
    $this->dispatcher()->addListener(DomainReassignEvent::NAME_APPLY, static function (DomainReassignEvent $event) use (&$steps, $main): void {
      $steps[] = 'apply';
      self::assertTrue($event->isApplying());
      $object = $event->getObjects()[0];
      self::assertInstanceOf(Article::class, $object);
      self::assertSame($main->getId(), $object->getDomainId(), 'The domains are changed before NAME_APPLY.');
      try
      {
        $event->add(new Article('Late', self::DELETED));
        self::fail('add() is refused during NAME_APPLY.');
      }
      catch (\LogicException)
      {
      }
      try
      {
        $event->refuse($object, 'errors.late');
        self::fail('refuse() is refused during NAME_APPLY.');
      }
      catch (\LogicException)
      {
      }
      $event->notify('notices.applied');
    });
    $this->dispatcher()->addListener(EntityManagerEvent::EVENT_UPDATE, static function () use (&$steps): void {
      $steps[] = 'update';
    });

    $event = $this->reassignment()->reassign($this->key(Article::class), [$deleted->getId()], DomainReassignEvent::MODE_REPLACE, $main->getId());

    self::assertSame(['check', 'apply', 'update'], $steps);
    self::assertFalse($event->isRefused());
    self::assertCount(1, $event->getObjects());
    self::assertSame([['message' => 'notices.applied', 'parameters' => []]], $event->getNotices());
    self::assertSame($main->getId(), $this->domainIdOf($deleted->getId()));
  }

  /**
   * A refusal (of a listener of NAME, or of domain-bundle): NAME_APPLY is not dispatched.
   */
  public function testARefusalDoesNotApply(): void
  {
    $main = $this->domain('Main site', 'main');
    $this->domain('Other site', 'other', true, false, 1);
    $deleted = $this->article('Of a deleted domain', self::DELETED);
    $empty = $this->multiDomainArticle('Only deleted domains', [self::DELETED]);
    $this->dispatcher()->addListener(DomainReassignEvent::NAME, static function (DomainReassignEvent $event): void {
      if (DomainReassignEvent::MODE_REPLACE === $event->getMode())
      {
        $event->refuse($event->getSelected()[0], 'errors.refused');
      }
    });
    $applied = 0;
    $this->dispatcher()->addListener(DomainReassignEvent::NAME_APPLY, static function () use (&$applied): void {
      ++$applied;
    });

    self::assertTrue($this->reassignment()->reassign($this->key(Article::class), [$deleted->getId()], DomainReassignEvent::MODE_REPLACE, $main->getId())->isRefused());
    self::assertTrue($this->reassignment()->reassign($this->key(MultiDomainArticle::class), [$empty->getId()], DomainReassignEvent::MODE_REMOVE, null)->isRefused());

    self::assertSame(0, $applied);
    self::assertSame(self::DELETED, $this->domainIdOf($deleted->getId()));
    self::assertSame([self::DELETED], $this->domainIdsOf($empty->getId()));
  }

  public function testWithoutElementNothingIsDispatched(): void
  {
    $main = $this->domain('Main site', 'main');
    $dispatched = 0;
    foreach ([DomainReassignEvent::NAME, DomainReassignEvent::NAME_APPLY] as $name)
    {
      $this->dispatcher()->addListener($name, static function () use (&$dispatched): void {
        ++$dispatched;
      });
    }

    $event = $this->reassignment()->reassign($this->key(Article::class), ['unknown-id'], DomainReassignEvent::MODE_REPLACE, $main->getId());

    self::assertSame([], $event->getObjects());
    self::assertSame(0, $dispatched);
  }

  /**
   * An exception of a listener of NAME_APPLY goes up: nothing is saved, the filter domain is given back.
   */
  public function testAnExceptionOfTheApplyEventSavesNothing(): void
  {
    $main = $this->domain('Main site', 'main');
    $other = $this->domain('Other site', 'other', true, false, 1);
    $deleted = $this->article('Of a deleted domain', self::DELETED);
    $reassignment = $this->reassignment();
    $this->dispatcher()->addListener(DomainReassignEvent::NAME_APPLY, static function (): void {
      throw new \RuntimeException('Listener failed.');
    });

    try
    {
      $reassignment->reassign($this->key(Article::class), [$deleted->getId()], DomainReassignEvent::MODE_REPLACE, $other->getId());
      self::fail('The exception of the listener is expected.');
    }
    catch (\RuntimeException $exception)
    {
      self::assertSame('Listener failed.', $exception->getMessage());
    }

    self::assertSame($main->getId(), $this->domainsManagement()->getFilterDomainId(), 'The filter domain is given back.');
    self::assertSame(self::DELETED, $this->domainIdOf($deleted->getId()), 'Nothing is saved.');
  }

  /**
   * "for-all-domains" is not a domain of the filter: the filter domain is not changed during the flush.
   */
  public function testForEveryDomainTheFilterDomainIsNotChanged(): void
  {
    $main = $this->domain('Main site', 'main');
    $this->domain('Other site', 'other', true, false, 1);
    $deleted = $this->article('Of a deleted domain', self::DELETED);
    $reassignment = $this->reassignment();
    /** @var list<string|null> $filters */
    $filters = [];
    $this->dispatcher()->addListener(EntityManagerEvent::EVENT_UPDATE, function () use (&$filters): void {
      $filters[] = $this->domainsManagement()->getFilterDomainId();
    });

    $reassignment->reassign($this->key(Article::class), [$deleted->getId()], DomainReassignEvent::MODE_REPLACE, DomainsManagement::DOMAIN_ID_FOR_ALL_DOMAINS);

    self::assertSame([$main->getId()], $filters);
    self::assertSame(DomainsManagement::DOMAIN_ID_FOR_ALL_DOMAINS, $this->domainIdOf($deleted->getId()));
  }

  /**
   * reassignment
   * The service, without the domains and the classes read before.
   *
   * @return DomainReassignment<object>
   */
  private function reassignment(): DomainReassignment
  {
    $reassignment = static::getContainer()->get(DomainReassignment::class);
    self::assertInstanceOf(DomainReassignment::class, $reassignment);
    $reassignment->reset();
    $this->doctrine()->clear();

    return $reassignment;
  }

  private function dispatcher(): EventDispatcherInterface
  {
    $dispatcher = static::getContainer()->get('event_dispatcher');
    self::assertInstanceOf(EventDispatcherInterface::class, $dispatcher);

    return $dispatcher;
  }

  /**
   * key
   * The key of a class (slugger of the mapping).
   *
   * @param class-string $class
   */
  private function key(string $class): string
  {
    $key = array_search($class, $this->reassignment()->classes(), true);
    self::assertIsString($key, "{$class} is not filtered by domain.");

    return $key;
  }

  /**
   * listedIds
   * The ids of the elements listed, by key of class.
   *
   * @param DomainReassignment<object> $reassignment
   *
   * @return array<string, list<string>>
   */
  private function listedIds(DomainReassignment $reassignment): array
  {
    $ids = [];
    foreach ($reassignment->unattached() as $key => $unattached)
    {
      $ids[$key] = array_map(static fn (EntityInterface $object): string => (string) $object->getId(), $unattached['objects']);
    }

    return $ids;
  }

  /**
   * articleWithoutDomain
   * An article without domain (NULL, saved by 3.1): written by a query, DomainAttachment attaches a new article to the
   * filter domain when it is flushed.
   *
   * @return string Its id
   */
  private function articleWithoutDomain(string $title): string
  {
    $article = $this->article($title, self::DELETED);
    $this->doctrine()->getConnection()->update('test_article', ['domain_id' => null], ['id' => $article->getId()]);
    $this->doctrine()->clear();
    self::assertNull($this->domainIdOf($article->getId()));

    return $article->getId();
  }

  /**
   * @param list<string> $domainIds
   */
  private function multiDomainArticle(string $title, array $domainIds): MultiDomainArticle
  {
    $article = new MultiDomainArticle($title, $domainIds);
    $this->doctrine()->persist($article);
    $this->doctrine()->flush();

    return $article;
  }

  private function domainIdOf(string $id): ?string
  {
    $this->doctrine()->clear();
    $article = $this->doctrine()->find(Article::class, $id);
    self::assertInstanceOf(Article::class, $article);

    return $article->getDomainId();
  }

  /**
   * @return list<string>
   */
  private function domainIdsOf(string $id): array
  {
    $this->doctrine()->clear();
    $article = $this->doctrine()->find(MultiDomainArticle::class, $id);
    self::assertInstanceOf(MultiDomainArticle::class, $article);

    return $article->getDomainIds();
  }
}
