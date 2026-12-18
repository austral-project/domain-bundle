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
 * Austral Domain Reassign Event.
 *
 * Dispatched twice by DomainReassignment::reassign(), with the mode, the domain chosen and the elements chosen (not
 * attached to a domain):
 * 1. NAME ("austral.domain.reassign"): "these elements change of domain: what else, and is it allowed?". Before
 *    anything is changed: a listener adds the elements of the branch (add()) or refuses (refuse()), and MUST NOT change
 *    any element (a refusal of another listener would leave its change unsaved but in memory).
 * 2. NAME_APPLY ("austral.domain.reassign.apply"): only when nothing was refused, after domain-bundle changed the
 *    domains of every element of getObjects() and before they are saved in one flush: a listener changes what follows
 *    from the new domain (website-bundle: a key already used in the domain is renamed) and tells the user
 *    (notify()). add() and refuse() are not allowed any more (\LogicException): the elements are known.
 * The modes:
 * - MODE_REPLACE: the domain chosen replaces the domain that does not exist anymore: the domainId of an entity of one
 *   domain (or NULL on a site with several master domains); the unknown domains of the list of an entity of several
 *   domains (getDomainIds(), the domain chosen once);
 * - MODE_REMOVE (entities of several domains only, no domain chosen): the unknown domains are removed from the list;
 *   refused by domain-bundle when the list would be empty.
 * domain-bundle does not know the trees: a bundle that knows one adds the elements of the branch with add()
 * (website-bundle: the sub-pages not attached to a domain) and refuses with refuse() what cannot be done
 * (website-bundle: a page whose parent is in another site), during NAME; it changes the elements and tells the user
 * with notify() during NAME_APPLY. When something is refused, nothing is changed nor saved.
 *
 * @template T of object
 *
 * @author Matthieu Beurel <matthieu@austral.dev>
 */
final class DomainReassignEvent extends Event
{
  /**
   * Name of the event of the check: the branch is added or the reassignment refused, nothing is changed.
   */
  public const string NAME = 'austral.domain.reassign';

  /**
   * Name of the event of the change: the domains of the elements are changed, nothing can be refused any more.
   */
  public const string NAME_APPLY = 'austral.domain.reassign.apply';

  /**
   * Mode: the domain chosen replaces the domain that does not exist anymore (or NULL on a site with several master
   * domains); for an entity of several domains, it replaces its unknown domains (once, without duplicate).
   */
  public const string MODE_REPLACE = 'replace';

  /**
   * Mode (entities of several domains only, no domain chosen): the unknown domains are removed from the list; refused
   * when the list would be empty.
   */
  public const string MODE_REMOVE = 'remove';

  /**
   * @var bool whether the event is dispatched as NAME_APPLY (the elements are known, nothing can be refused)
   */
  private bool $applying = false;

  /**
   * @var array<int, EntityInterface<T>> elements to change, by object id
   */
  private array $objects = [];

  /**
   * @var list<array{object: EntityInterface<T>, reason: string, parameters: array<string, string>}>
   */
  private array $refusals = [];

  /**
   * @var list<array{message: string, parameters: array<string, string>}>
   */
  private array $notices = [];

  /**
   * DomainReassignEvent constructor
   *
   * @param string                      $mode         MODE_REPLACE or MODE_REMOVE
   * @param string|null                 $domainId     Id of the domain chosen (a site, "master" or "for-all-domains"), null for MODE_REMOVE
   * @param list<EntityInterface<T>>    $selected     Elements chosen
   * @param \Closure(string|null): bool $isUnattached Whether a value of domainId is not attached to a domain
   *
   * @throws \InvalidArgumentException when the mode is unknown, or MODE_REPLACE has no domain
   */
  public function __construct(
    private readonly string $mode,
    private readonly ?string $domainId,
    private readonly array $selected,
    private readonly \Closure $isUnattached,
  ) {
    if (!\in_array($mode, [self::MODE_REPLACE, self::MODE_REMOVE], true) || (self::MODE_REPLACE === $mode && null === $domainId))
    {
      throw new \InvalidArgumentException(\sprintf('The mode "%s" of the reassignment is not valid, or has no domain.', $mode));
    }
    foreach ($selected as $object)
    {
      $this->add($object);
    }
  }

  /**
   * getMode
   * MODE_REPLACE or MODE_REMOVE.
   *
   * @return string
   */
  public function getMode(): string
  {
    return $this->mode;
  }

  /**
   * getDomainId
   * Id of the domain chosen, null for MODE_REMOVE.
   *
   * @return string|null
   */
  public function getDomainId(): ?string
  {
    return $this->domainId;
  }

  /**
   * getSelected
   * The elements chosen.
   *
   * @return list<EntityInterface<T>>
   */
  public function getSelected(): array
  {
    return $this->selected;
  }

  /**
   * getObjects
   * Every element to change: the elements chosen and the ones added by the listeners.
   *
   * @return list<EntityInterface<T>>
   */
  public function getObjects(): array
  {
    return array_values($this->objects);
  }

  /**
   * has
   * Whether an element is already to change.
   *
   * @param EntityInterface<T> $object
   *
   * @return bool
   */
  public function has(EntityInterface $object): bool
  {
    return \array_key_exists(spl_object_id($object), $this->objects);
  }

  /**
   * add
   * Adds an element of the branch of an element chosen (once). During NAME only.
   *
   * @param EntityInterface<T> $object
   *
   * @return $this
   *
   * @throws \LogicException when the event is applied (NAME_APPLY)
   */
  public function add(EntityInterface $object): self
  {
    $this->assertNotApplying('add');
    $this->objects[spl_object_id($object)] = $object;

    return $this;
  }

  /**
   * refuse
   * Refuses the reassignment: nothing is changed nor saved, the reason is shown to the user. During NAME only.
   *
   * @param EntityInterface<T>    $object     The element that cannot be changed
   * @param string                $reason     Translation key (domain austral)
   * @param array<string, string> $parameters Parameters of the translation
   *
   * @return $this
   *
   * @throws \LogicException when the event is applied (NAME_APPLY)
   */
  public function refuse(EntityInterface $object, string $reason, array $parameters = []): self
  {
    $this->assertNotApplying('refuse');
    $this->refusals[] = ['object' => $object, 'reason' => $reason, 'parameters' => $parameters];

    return $this;
  }

  /**
   * markApplying
   * Called by DomainReassignment before the event is dispatched as NAME_APPLY: add() and refuse() are not allowed
   * any more.
   *
   * @internal
   *
   * @return $this
   *
   * @throws \LogicException when the reassignment was refused
   */
  public function markApplying(): self
  {
    if ($this->isRefused())
    {
      throw new \LogicException('A reassignment refused cannot be applied.');
    }
    $this->applying = true;

    return $this;
  }

  /**
   * isApplying
   * Whether the event is dispatched as NAME_APPLY.
   *
   * @return bool
   */
  public function isApplying(): bool
  {
    return $this->applying;
  }

  /**
   * isRefused
   *
   * @return bool
   */
  public function isRefused(): bool
  {
    return [] !== $this->refusals;
  }

  /**
   * getRefusals
   *
   * @return list<array{object: EntityInterface<T>, reason: string, parameters: array<string, string>}>
   */
  public function getRefusals(): array
  {
    return $this->refusals;
  }

  /**
   * notify
   * A message for the user about a change made by a listener (shown when the reassignment is saved).
   *
   * @param string                $message    Translation key (domain austral)
   * @param array<string, string> $parameters Parameters of the translation
   *
   * @return $this
   */
  public function notify(string $message, array $parameters = []): self
  {
    $this->notices[] = ['message' => $message, 'parameters' => $parameters];

    return $this;
  }

  /**
   * getNotices
   *
   * @return list<array{message: string, parameters: array<string, string>}>
   */
  public function getNotices(): array
  {
    return $this->notices;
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

  /**
   * assertNotApplying
   *
   * @param string $method
   *
   * @return void
   *
   * @throws \LogicException when the event is applied (NAME_APPLY)
   */
  private function assertNotApplying(string $method): void
  {
    if ($this->applying)
    {
      throw new \LogicException(\sprintf('DomainReassignEvent::%s() is not allowed during "%s": the elements are known.', $method, self::NAME_APPLY));
    }
  }
}
