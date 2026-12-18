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

namespace Austral\DomainBundle\Services;

use Austral\Contracts\Domain\FilterByDomainInterface;
use Austral\Contracts\Entity\EntityInterface;
use Austral\DomainBundle\Entity\Interfaces\DomainInterface;
use Austral\DomainBundle\EntityManager\DomainEntityManager;
use Austral\DomainBundle\Event\DomainReassignEvent;
use Austral\DomainBundle\Event\DomainUnattachedEvent;
use Austral\DomainBundle\Mapping\DomainFilterMapping;
use Austral\EntityBundle\EntityManager\EntityManager;
use Austral\EntityBundle\Mapping\Mapping;
use Doctrine\DBAL\Types\Type;
use Doctrine\ORM\QueryBuilder;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Austral Domain Reassignment.
 *
 * The elements not attached to a domain, and their reassignment. The entities filtered by domain are found by the
 * mapping of entity-bundle (#[DomainFilter]): domain-bundle does not know the bundles of the entities.
 * - An entity of one domain (autoDomainId: its column domain_id) is not attached when its domainId is a domain that
 *   does not exist anymore (neither the id of a domain of the database, enabled or not, nor "master", nor
 *   "for-all-domains"), or NULL (saved by 3.1 before the domains) on a site with several master domains only.
 * - An entity of several domains (neither autoDomainId nor forAllDomainEnabled: getDomainIds() / setDomainIds(), the
 *   convention checked by EntityMappingListener and read by DomainUrlContextProvider) is not attached when its list has
 *   a domain that does not exist anymore. Its storage is the one of the application (the mapped field domainIds, json
 *   column "domain_ids" of maker-bundle): it cannot be queried in a generic way, its values are read by batches of
 *   BATCH_SIZE rows (scalar values, no entity loaded) and checked in PHP.
 *   The entities forAllDomainEnabled without autoDomainId belong to every domain: never listed. A class without the
 *   mapped field (domainId, or domainIds) is ignored.
 *
 * Reading: exists() stops at the first element (dashboard); unattached() reads LIST_LIMIT elements at most by class and
 * gives the number of the others. A callback can keep the classes the user can see (admin rights).
 *
 * Reassignment (MAX_IDS elements at most), in two phases (DomainReassignEvent): the domain chosen (a site, or every
 * domain when the entity allows it and there are several domains) replaces the unknown domain (MODE_REPLACE), or the
 * unknown domains are removed from the list of an entity of several domains (MODE_REMOVE, refused when the list would
 * be empty). 1. NAME: the bundles that know a tree add the branch and can refuse, nothing is changed. 2. Only without
 * refusal: the domains are changed, NAME_APPLY lets the bundles change what follows (keys renamed by website-bundle),
 * then the elements are saved by the entity manager of entity-bundle (event austral.entity_manager.update) in one
 * flush: seo-bundle makes their URLs, cache-bundle invalidates their caches (listeners of the flush). When the domain
 * chosen is a site, it is the filter domain during the changes and the flush (DomainsManagement::withFilterDomainId(),
 * put back as it was after), so that DomainAttachment attaches the children without domain (getChildren()) to it, not
 * to the master. For "for-all-domains" the filter domain is not changed (it is not a domain of the filter): a child
 * without domain that no listener added to the event goes to the current filter domain (the master domain).
 *
 * The known domains are read at the first call (one query), never when the service is created, and forgotten by
 * reset() (tag kernel.reset).
 *
 * @template T of object
 *
 * @author Matthieu Beurel <matthieu@austral.dev>
 */
final class DomainReassignment implements ResetInterface
{
  /**
   * Alias of the root entity of the queries.
   */
  private const string ALIAS = 'root';

  /**
   * Translation key of the refusal of MODE_REMOVE when the list of domains would be empty.
   */
  public const string REFUSAL_EMPTY_DOMAINS = 'domain_unattached.refusals.empty_domains';

  /**
   * Most elements read by class for the list (unattached()).
   */
  public const int LIST_LIMIT = 200;

  /**
   * Most elements chosen in one reassignment (reassign()).
   */
  public const int MAX_IDS = 500;

  /**
   * Rows read at once for the entities of several domains.
   */
  public const int BATCH_SIZE = 500;

  /**
   * @var array<string, true>|null values of domainId attached to a domain, read at the first call
   */
  private ?array $knownDomainIds = null;

  /**
   * @var array<string, class-string<EntityInterface<T>>>|null classes of the elements by key (slugger of the mapping)
   */
  private ?array $classes = null;

  /**
   * @var array<string, true> classes of the entities of several domains (getDomainIds())
   */
  private array $multiDomainClasses = [];

  /**
   * DomainReassignment constructor
   *
   * @param Mapping<T>               $mapping             Mapping #[DomainFilter] of the entities
   * @param DomainsManagement<T>     $domainsManagement
   * @param DomainEntityManager<T>   $domainEntityManager Every domain of the database, enabled or not
   * @param EntityManager<T>         $entityManager       Entity manager of entity-bundle (austral.entity_manager)
   * @param EventDispatcherInterface $eventDispatcher
   */
  public function __construct(
    private readonly Mapping $mapping,
    private readonly DomainsManagement $domainsManagement,
    private readonly DomainEntityManager $domainEntityManager,
    private readonly EntityManager $entityManager,
    private readonly EventDispatcherInterface $eventDispatcher,
  ) {
  }

  /**
   * classes
   * The classes of the entities filtered by domain (one domain: autoDomainId; several domains: getDomainIds()), by key
   * (slugger of the mapping). With an inheritance of Doctrine, only the root class is given (its queries return its
   * children). A class without the mapped field domainId (one domain) or domainIds (several domains) is ignored.
   *
   * @return array<string, class-string<EntityInterface<T>>>
   *
   * @throws \Throwable when the mapping cannot be built
   */
  public function classes(): array
  {
    if (null !== $this->classes)
    {
      return $this->classes;
    }
    $this->classes = [];
    $this->multiDomainClasses = [];
    $entitiesMapping = $this->mapping->getEntitiesMapping();
    $doctrine = $this->entityManager->getDoctrineEntityManager();
    foreach ($entitiesMapping as $class => $entityMapping)
    {
      $domainFilterMapping = $entityMapping->getEntityClassMapping(DomainFilterMapping::class);
      if (!$domainFilterMapping instanceof DomainFilterMapping || !is_a($class, EntityInterface::class, true))
      {
        continue;
      }
      $oneDomain = $domainFilterMapping->getAutoDomainId() && is_a($class, FilterByDomainInterface::class, true);
      $severalDomains = !$domainFilterMapping->getAutoDomainId() && !$domainFilterMapping->getForAllDomainEnabled()
        && method_exists($class, 'getDomainIds') && method_exists($class, 'setDomainIds');
      if (!$oneDomain && !$severalDomains)
      {
        continue;
      }
      $metadata = $doctrine->getClassMetadata($class);
      if ($metadata->rootEntityName !== $metadata->getName() && \array_key_exists($metadata->rootEntityName, $entitiesMapping))
      {
        continue;
      }
      // The queries read the mapped field: a class without it is ignored
      if (!$metadata->hasField($severalDomains ? 'domainIds' : 'domainId'))
      {
        continue;
      }
      /** @var class-string<EntityInterface<T>> $entityClass */
      $entityClass = $metadata->getName();
      $this->classes[$entityMapping->slugger] = $entityClass;
      if ($severalDomains)
      {
        $this->multiDomainClasses[$entityClass] = true;
      }
    }

    return $this->classes;
  }

  /**
   * isMultiDomainClass
   * Whether a class of classes() is an entity of several domains (getDomainIds()).
   *
   * @param string $class
   *
   * @return bool
   *
   * @throws \Throwable when the mapping cannot be built
   */
  public function isMultiDomainClass(string $class): bool
  {
    $this->classes();

    return \array_key_exists($class, $this->multiDomainClasses);
  }

  /**
   * isUnattached
   * Whether a value of domainId (entity of one domain) is not attached to a domain.
   *
   * @param string|null $domainId
   *
   * @return bool
   */
  public function isUnattached(?string $domainId): bool
  {
    if (null === $domainId)
    {
      return $this->domainsManagement->isMultiDomain();
    }

    return !\array_key_exists($domainId, $this->knownDomainIds());
  }

  /**
   * unknownDomainIds
   * The domains of an entity of several domains that do not exist anymore (empty for another entity).
   *
   * @param object $object
   *
   * @return list<string>
   */
  public function unknownDomainIds(object $object): array
  {
    return $this->unknownIn(method_exists($object, 'getDomainIds') ? $object->getDomainIds() : []);
  }

  /**
   * exists
   * Whether an element is not attached to a domain, in the classes allowed: one query of one row by class of one
   * domain, rows of the classes of several domains read by batches; stops at the first element found.
   *
   * @param (\Closure(class-string): bool)|null $allowed Whether a class is read (the rights of the user), null: every class
   *
   * @return bool
   *
   * @throws \Throwable when the mapping cannot be built or a query fails
   */
  public function exists(?\Closure $allowed = null): bool
  {
    foreach ($this->classes() as $class)
    {
      if (null !== $allowed && !$allowed($class))
      {
        continue;
      }
      if ($this->isMultiDomainClass($class))
      {
        foreach ($this->multiDomainRows($class) as $row)
        {
          if ([] !== $this->unknownIn($row['domainIds']))
          {
            return true;
          }
        }
        continue;
      }
      $rows = $this->unattachedQuery($class, self::ALIAS.'.id')->setMaxResults(1)->getQuery()->getScalarResult();
      if ([] !== $rows)
      {
        return true;
      }
    }

    return false;
  }

  /**
   * unattached
   * The elements not attached to a domain to list, by key of their class: $limit elements at most are read by class
   * (by domain then id, or by id), the roots of the branches only after DomainUnattachedEvent, with the number of the
   * elements not read ("more", COUNT for the classes of one domain; rows read by batches for the classes of several
   * domains). An element not read whose parent is read is counted in "more": the number is a bound, not the number
   * of roots. A class without element is not given.
   *
   * @param (\Closure(class-string): bool)|null $allowed Whether a class is read (the rights of the user), null: every class
   * @param int                                 $limit   Most elements read by class
   *
   * @return array<string, array{objects: list<EntityInterface<T>>, more: int}>
   *
   * @throws \Throwable when the mapping cannot be built or a query fails
   */
  public function unattached(?\Closure $allowed = null, int $limit = self::LIST_LIMIT): array
  {
    $limit = max(1, $limit);
    $elements = [];
    $more = [];
    foreach ($this->classes() as $key => $class)
    {
      if (null !== $allowed && !$allowed($class))
      {
        continue;
      }
      if ($this->isMultiDomainClass($class))
      {
        $ids = [];
        $total = 0;
        foreach ($this->multiDomainRows($class) as $row)
        {
          if ([] !== $this->unknownIn($row['domainIds']))
          {
            ++$total;
            if (\count($ids) < $limit)
            {
              $ids[] = $row['id'];
            }
          }
        }
        $objects = [] === $ids ? [] : $this->filterObjects($this->entityManager->getDoctrineEntityManager()->createQueryBuilder()
          ->select(self::ALIAS)
          ->from($class, self::ALIAS)
          ->where(self::ALIAS.'.id IN (:austral_domain_unattached_ids)')
          ->setParameter('austral_domain_unattached_ids', $ids)
          ->orderBy(self::ALIAS.'.id', 'ASC')
          ->getQuery()->getResult());
      }
      else
      {
        $total = (int) $this->unattachedQuery($class, 'COUNT('.self::ALIAS.')')->getQuery()->getSingleScalarResult();
        $objects = 0 === $total ? [] : $this->filterObjects($this->unattachedQuery($class, self::ALIAS)
          ->orderBy(self::ALIAS.'.domainId', 'ASC')
          ->addOrderBy(self::ALIAS.'.id', 'ASC')
          ->setMaxResults($limit)
          ->getQuery()->getResult());
      }
      if ([] !== $objects)
      {
        $elements[$key] = $objects;
        $more[$key] = max(0, $total - \count($objects));
      }
    }
    if ([] === $elements)
    {
      return [];
    }
    /** @var DomainUnattachedEvent<T> $event */
    $event = $this->eventDispatcher->dispatch(new DomainUnattachedEvent($elements, $this->isUnattached(...)), DomainUnattachedEvent::NAME);
    $result = [];
    foreach ($event->getElements() as $key => $objects)
    {
      if ([] !== $objects || ($more[$key] ?? 0) > 0)
      {
        $result[$key] = ['objects' => $objects, 'more' => $more[$key] ?? 0];
      }
    }

    return $result;
  }

  /**
   * targets
   * The domains an element of a class can go to: the sites (the master domain first, then the other master domains
   * that are not the domain of a language), and every domain when the entity allows it (forAllDomainEnabled) and there
   * are several domains. Without domain in the database, the virtual master domain ("master").
   *
   * @param class-string $class
   *
   * @return array<string, DomainInterface<T>|null> domain by id, null for every domain ("for-all-domains")
   *
   * @throws \Throwable when the mapping cannot be built
   */
  public function targets(string $class): array
  {
    $targets = [];
    $master = $this->domainsManagement->getDomainMaster();
    if (null !== $master)
    {
      $targets[$master->getId()] = $master;
    }
    $domains = $this->domainsManagement->getDomainsWithoutVirtual();
    foreach ($domains as $domain)
    {
      if ($domain->getIsMaster() && !($domain->getIsTranslate() && null !== $domain->getMaster()))
      {
        $targets[$domain->getId()] ??= $domain;
      }
    }
    $domainFilterMapping = $this->mapping->getEntityClassMapping($class, DomainFilterMapping::class);
    if (\count($domains) > 1 && $domainFilterMapping instanceof DomainFilterMapping && $domainFilterMapping->getForAllDomainEnabled())
    {
      $targets[DomainsManagement::DOMAIN_ID_FOR_ALL_DOMAINS] = null;
    }

    return $targets;
  }

  /**
   * reassign
   * Changes the domains of elements not attached to a domain, and of their branch, in two phases
   * (DomainReassignEvent): NAME (the branch, or a refusal; nothing changed), then, only without refusal, the domains
   * changed, NAME_APPLY (the changes of the bundles) and one flush. The ids of elements that do not exist or are
   * attached to a domain are ignored. Nothing is changed nor saved when it is refused (by a listener, or by
   * domain-bundle: MODE_REMOVE emptying a list of domains). The rights of the user are checked by the caller.
   *
   * @param string       $key      Key of the class of the elements (classes())
   * @param list<string> $ids      Ids of the elements (MAX_IDS at most)
   * @param string       $mode     DomainReassignEvent::MODE_REPLACE or MODE_REMOVE (entities of several domains only)
   * @param string|null  $domainId One of targets() for MODE_REPLACE, null for MODE_REMOVE
   *
   * @return DomainReassignEvent<T> the event: its elements changed (getObjects()), or its refusals
   *
   * @throws \InvalidArgumentException when the class, the mode or the domain is not one of the choices, or there are
   *                                   more than MAX_IDS ids
   * @throws \Throwable                when a query, a listener of NAME_APPLY or the flush fails
   */
  public function reassign(string $key, array $ids, string $mode, ?string $domainId): DomainReassignEvent
  {
    $ids = array_values(array_unique($ids));
    if (\count($ids) > self::MAX_IDS)
    {
      throw new \InvalidArgumentException(\sprintf('%d elements cannot be reattached at once (%d at most).', \count($ids), self::MAX_IDS));
    }
    $class = $this->classes()[$key] ?? throw new \InvalidArgumentException(\sprintf('The elements "%s" are not filtered by domain.', $key));
    $multiDomain = $this->isMultiDomainClass($class);
    if (DomainReassignEvent::MODE_REMOVE === $mode)
    {
      if (!$multiDomain)
      {
        throw new \InvalidArgumentException(\sprintf('The unknown domains of the elements "%s" cannot be removed: they have one domain.', $key));
      }
      $domainId = null;
    }
    elseif (DomainReassignEvent::MODE_REPLACE !== $mode || null === $domainId || !\array_key_exists($domainId, $this->targets($class)))
    {
      throw new \InvalidArgumentException(\sprintf('The domain "%s" cannot be given to the elements "%s" (mode "%s").', $domainId ?? '', $key, $mode));
    }

    $objects = [];
    if ([] !== $ids)
    {
      if ($multiDomain)
      {
        $result = $this->entityManager->getDoctrineEntityManager()->createQueryBuilder()
          ->select(self::ALIAS)
          ->from($class, self::ALIAS)
          ->where(self::ALIAS.'.id IN (:austral_domain_reassign_ids)')
          ->setParameter('austral_domain_reassign_ids', $ids)
          ->getQuery()->getResult();
        $objects = array_values(array_filter($this->filterObjects($result), fn (EntityInterface $object): bool => [] !== $this->unknownDomainIds($object)));
      }
      else
      {
        $queryBuilder = $this->unattachedQuery($class, self::ALIAS)
          ->andWhere(self::ALIAS.'.id IN (:austral_domain_reassign_ids)')
          ->setParameter('austral_domain_reassign_ids', $ids);
        $objects = $this->filterObjects($queryBuilder->getQuery()->getResult());
      }
    }
    /** @var DomainReassignEvent<T> $event */
    $event = new DomainReassignEvent($mode, $domainId, $objects, $this->isUnattached(...));
    if ([] === $objects)
    {
      return $event;
    }
    // domain-bundle refuses first what it knows: a list of domains that would be empty
    if (DomainReassignEvent::MODE_REMOVE === $mode)
    {
      foreach ($objects as $object)
      {
        if ([] === $this->newDomainIds($object, $mode, null))
        {
          $event->refuse($object, self::REFUSAL_EMPTY_DOMAINS, ['%name%' => (string) $object]);
        }
      }
    }
    if (!$event->isRefused())
    {
      $this->eventDispatcher->dispatch($event, DomainReassignEvent::NAME);
    }
    if ($event->isRefused())
    {
      return $event;
    }

    $save = function () use ($event, $mode, $domainId): void {
      $event->markApplying();
      foreach ($event->getObjects() as $object)
      {
        $this->apply($object, $mode, $domainId);
      }
      $this->eventDispatcher->dispatch($event, DomainReassignEvent::NAME_APPLY);
      foreach ($event->getObjects() as $object)
      {
        $this->entityManager->update($object, false);
      }
      $this->entityManager->flush();
    };
    // The filter domain is changed for a site only ("for-all-domains" is not a domain of the filter)
    if (null !== $domainId && DomainsManagement::DOMAIN_ID_FOR_ALL_DOMAINS !== $domainId)
    {
      $this->domainsManagement->withFilterDomainId($domainId, $save);
    }
    else
    {
      $save();
    }

    return $event;
  }

  /**
   * {@inheritDoc}
   */
  public function reset(): void
  {
    $this->knownDomainIds = null;
    $this->classes = null;
    $this->multiDomainClasses = [];
  }

  /**
   * apply
   * Changes the domains of an element: its list of domains for an entity of several domains, else its domainId
   * (MODE_REPLACE only: an entity of one domain added by a listener in MODE_REMOVE is not changed).
   *
   * @param EntityInterface<T> $object
   * @param string             $mode
   * @param string|null        $domainId
   *
   * @return void
   */
  private function apply(EntityInterface $object, string $mode, ?string $domainId): void
  {
    if ($this->isMultiDomainObject($object))
    {
      if (method_exists($object, 'setDomainIds'))
      {
        $object->setDomainIds($this->newDomainIds($object, $mode, $domainId));
      }

      return;
    }
    if (DomainReassignEvent::MODE_REPLACE === $mode && null !== $domainId && $object instanceof FilterByDomainInterface)
    {
      $object->setDomainId($domainId);
    }
  }

  /**
   * isMultiDomainObject
   * Whether an element is an entity of several domains (an instance of a class of several domains, a proxy included).
   *
   * @param object $object
   *
   * @return bool
   */
  private function isMultiDomainObject(object $object): bool
  {
    foreach (array_keys($this->multiDomainClasses) as $class)
    {
      if ($object instanceof $class)
      {
        return true;
      }
    }

    return false;
  }

  /**
   * newDomainIds
   * The list of domains of an entity of several domains without its unknown domains, with the domain chosen once in
   * MODE_REPLACE (where the first unknown domain was, or kept where it already is).
   *
   * @param object      $object
   * @param string      $mode
   * @param string|null $domainId
   *
   * @return list<string>
   */
  private function newDomainIds(object $object, string $mode, ?string $domainId): array
  {
    $unknown = array_flip($this->unknownDomainIds($object));
    $values = method_exists($object, 'getDomainIds') ? $object->getDomainIds() : [];
    $domainIds = [];
    foreach (is_iterable($values) ? $values : [] as $value)
    {
      if (!\is_string($value) || '' === $value)
      {
        continue;
      }
      if (\array_key_exists($value, $unknown))
      {
        $value = DomainReassignEvent::MODE_REPLACE === $mode ? $domainId : null;
      }
      if (null !== $value && !\in_array($value, $domainIds, true))
      {
        $domainIds[] = $value;
      }
    }

    return $domainIds;
  }

  /**
   * multiDomainRows
   * The ids and the lists of domains of the entities of a class of several domains, by batches of BATCH_SIZE rows
   * (scalar values: no entity is loaded, the memory of the entity manager does not grow), by id.
   *
   * @param class-string $class
   *
   * @return \Generator<int, array{id: string, domainIds: mixed}>
   */
  private function multiDomainRows(string $class): \Generator
  {
    $doctrine = $this->entityManager->getDoctrineEntityManager();
    // A scalar result is the value of the database (a json text): converted by the type of the mapped field
    $type = $doctrine->getClassMetadata($class)->getTypeOfField('domainIds');
    $platform = $doctrine->getConnection()->getDatabasePlatform();
    for ($offset = 0;; $offset += self::BATCH_SIZE)
    {
      $rows = $doctrine->createQueryBuilder()
        ->select(self::ALIAS.'.id AS austral_id', self::ALIAS.'.domainIds AS austral_domain_ids')
        ->from($class, self::ALIAS)
        ->orderBy(self::ALIAS.'.id', 'ASC')
        ->setFirstResult($offset)
        ->setMaxResults(self::BATCH_SIZE)
        ->getQuery()->getScalarResult();
      foreach ($rows as $row)
      {
        if (!\is_array($row))
        {
          continue;
        }
        $id = $row['austral_id'] ?? null;
        if (\is_scalar($id) && '' !== (string) $id)
        {
          $domainIds = $row['austral_domain_ids'] ?? null;
          if (null !== $type && null !== $domainIds)
          {
            $domainIds = Type::getType($type)->convertToPHPValue($domainIds, $platform);
          }
          yield ['id' => (string) $id, 'domainIds' => $domainIds];
        }
      }
      if (\count($rows) < self::BATCH_SIZE)
      {
        return;
      }
    }
  }

  /**
   * unknownIn
   * The values of a list of domains that are not domains anymore.
   *
   * @param mixed $values
   *
   * @return list<string>
   */
  private function unknownIn(mixed $values): array
  {
    $unknown = [];
    foreach (is_iterable($values) ? $values : [] as $domainId)
    {
      if (\is_string($domainId) && '' !== $domainId && !\array_key_exists($domainId, $this->knownDomainIds()))
      {
        $unknown[] = $domainId;
      }
    }

    return array_values(array_unique($unknown));
  }

  /**
   * knownDomainIds
   * The values of domainId attached to a domain: the ids of the domains of the database (enabled or not), "master"
   * and "for-all-domains".
   *
   * @return array<string, true>
   */
  private function knownDomainIds(): array
  {
    if (null === $this->knownDomainIds)
    {
      $this->knownDomainIds = [
        DomainsManagement::DOMAIN_ID_MASTER => true,
        DomainsManagement::DOMAIN_ID_FOR_ALL_DOMAINS => true,
      ];
      $queryBuilder = $this->domainEntityManager->createQueryBuilder(self::ALIAS);
      foreach (null !== $queryBuilder ? $queryBuilder->select(self::ALIAS.'.id')->getQuery()->getSingleColumnResult() : [] as $id)
      {
        if (\is_string($id) && '' !== $id)
        {
          $this->knownDomainIds[$id] = true;
        }
      }
    }

    return $this->knownDomainIds;
  }

  /**
   * unattachedQuery
   * The query of the elements of a class of one domain not attached to a domain.
   *
   * @param class-string $class
   * @param string       $select
   *
   * @return QueryBuilder
   */
  private function unattachedQuery(string $class, string $select): QueryBuilder
  {
    // NOT IN never matches NULL: the elements without domain are added only on a site with several master domains
    $condition = self::ALIAS.'.domainId NOT IN (:austral_domain_known_ids)';
    if ($this->domainsManagement->isMultiDomain())
    {
      $condition = "({$condition} OR ".self::ALIAS.'.domainId IS NULL)';
    }

    return $this->entityManager->getDoctrineEntityManager()->createQueryBuilder()
      ->select($select)
      ->from($class, self::ALIAS)
      ->where($condition)
      ->setParameter('austral_domain_known_ids', array_keys($this->knownDomainIds()));
  }

  /**
   * filterObjects
   * The entities of a result of a query.
   *
   * @param mixed $result
   *
   * @return list<EntityInterface<T>>
   */
  private function filterObjects(mixed $result): array
  {
    $objects = [];
    foreach (\is_iterable($result) ? $result : [] as $object)
    {
      if ($object instanceof EntityInterface)
      {
        $objects[] = $object;
      }
    }

    return $objects;
  }
}
