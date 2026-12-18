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

namespace Austral\DomainBundle\Event;

use Austral\Contracts\Entity\EntityInterface;
use Symfony\Contracts\EventDispatcher\Event;

/**
 * Austral Domain Unattached Event.
 *
 * "Which of these elements are listed?": dispatched (NAME) by DomainReassignment::unattached() with the elements not
 * attached to a domain, by entity class:
 * - an entity of one domain (#[DomainFilter(autoDomainId: true)], domainId): its domain does not exist anymore, or no
 *   domain on a site with several master domains;
 * - an entity of several domains (getDomainIds()): one of its domains does not exist anymore.
 * Reattaching an element reattaches its whole branch (DomainReassignEvent), so a bundle that knows a tree removes the
 * elements whose parent is listed too (website-bundle: a page under a page to reattach): only the roots of the
 * branches are listed. Nothing is written.
 *
 * @template T of object
 *
 * @author Matthieu Beurel <matthieu@austral.dev>
 */
final class DomainUnattachedEvent extends Event
{
  /**
   * Name of the event.
   */
  public const string NAME = 'austral.domain.unattached';

  /**
   * @var array<string, array<int, EntityInterface<T>>> elements by key of their class, then by object id
   */
  private array $elements = [];

  /**
   * DomainUnattachedEvent constructor
   *
   * @param array<string, list<EntityInterface<T>>> $elements     Elements by key of their class (slugger of the mapping)
   * @param \Closure(string|null): bool             $isUnattached Whether a value of domainId is not attached to a domain
   */
  public function __construct(
    array $elements,
    private readonly \Closure $isUnattached,
  ) {
    foreach ($elements as $key => $objects)
    {
      $this->elements[$key] = [];
      foreach ($objects as $object)
      {
        $this->elements[$key][spl_object_id($object)] = $object;
      }
    }
  }

  /**
   * getElements
   * The elements listed, by key of their class.
   *
   * @return array<string, list<EntityInterface<T>>>
   */
  public function getElements(): array
  {
    return array_map(static fn (array $objects): array => array_values($objects), $this->elements);
  }

  /**
   * getAllElements
   * The elements listed, every class together.
   *
   * @return list<EntityInterface<T>>
   */
  public function getAllElements(): array
  {
    $all = [];
    foreach ($this->elements as $objects)
    {
      foreach ($objects as $object)
      {
        $all[] = $object;
      }
    }

    return $all;
  }

  /**
   * remove
   * Removes an element from the list (it is reattached with the branch of another element of the list).
   *
   * @param EntityInterface<T> $element
   *
   * @return $this
   */
  public function remove(EntityInterface $element): self
  {
    $id = spl_object_id($element);
    foreach (array_keys($this->elements) as $key)
    {
      unset($this->elements[$key][$id]);
    }

    return $this;
  }

  /**
   * isUnattached
   * Whether a value of domainId (entity of one domain) is not attached to a domain: unknown domain, or no domain with
   * several master domains.
   *
   * @param string|null $domainId
   *
   * @return bool
   */
  public function isUnattached(?string $domainId): bool
  {
    return ($this->isUnattached)($domainId);
  }
}
