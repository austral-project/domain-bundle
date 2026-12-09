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

namespace Austral\DomainBundle\Repository;

use Austral\CacheBundle\Cache\ResultCache;
use Austral\DomainBundle\Entity\Interfaces\DomainInterface;
use Austral\DomainBundle\Services\DomainsManagement;
use Austral\EntityBundle\Repository\EntityRepository;
use Doctrine\ORM\NonUniqueResultException;
use Doctrine\ORM\NoResultException;
use Doctrine\ORM\Query\QueryException;

/**
 * Austral Domain Repository.
 *
 * @template T of object
 *
 * @extends EntityRepository<T>
 *
 * @author Matthieu Beurel <matthieu@austral.dev>
 *
 * @final
 */
class DomainRepository extends EntityRepository
{
  /**
   * @param string $host
   *
   * @return DomainInterface<T>|null
   *
   * @throws NonUniqueResultException
   */
  public function retrieveByDomain(string $host): ?DomainInterface
  {
    $queryBuilder = $this->createQueryBuilder('root')
      ->where('root.domain = :domain')
      ->andWhere('root.isEnabled = :isEnabled')
      ->setParameter('domain', $host)
      ->setParameter('isEnabled', true);

    $query = $queryBuilder->getQuery();
    try
    {
      $object = $query->getSingleResult();
    }
    catch (NoResultException $e)
    {
      $object = null;
    }

    return $object;
  }

  /**
   * @return DomainInterface<T>|null
   *
   * @throws NonUniqueResultException
   */
  public function retrieveByMaster(): ?DomainInterface
  {
    $queryBuilder = $this->createQueryBuilder('root')
      ->where('root.isMaster = :isMaster')
      ->andWhere('root.isEnabled = :isEnabled')
      ->setParameter('isMaster', true)
      ->setParameter('isEnabled', true)
      ->setMaxResults(1);

    $query = $queryBuilder->getQuery();
    try
    {
      $object = $query->getSingleResult();
    }
    catch (NoResultException $e)
    {
      $object = null;
    }

    return $object;
  }

  /**
   * selectAllEnabledDomains
   *
   * @param ResultCache|null $resultCache
   *
   * @return array<string, DomainInterface<T>>
   *
   * @throws QueryException
   */
  public function selectAllEnabledDomains(?ResultCache $resultCache = null): array
  {
    $queryBuilder = $this->createQueryBuilder('root')
      ->andWhere('root.isEnabled = :isEnabled')
      ->setParameter('isEnabled', true)
      ->indexBy('root', 'root.domain')
      ->orderBy('root.position', 'ASC');

    $query = $queryBuilder->getQuery();
    $resultCache?->apply($query, DomainsManagement::CACHE_KEY_ENABLED_DOMAINS);
    try
    {
      /** @var array<string, DomainInterface<T>> $objects */
      $objects = $query->execute();
    }
    catch (NoResultException $e)
    {
      $objects = [];
    }

    return $objects;
  }
}
