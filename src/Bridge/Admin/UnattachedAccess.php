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

namespace Austral\DomainBundle\Bridge\Admin;

use Austral\AdminBundle\Module\ModuleAction;
use Austral\AdminBundle\Module\ModuleRegistry;
use Austral\AdminBundle\Security\ModuleAccess;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;

/**
 * Austral Unattached Access.
 *
 * The rights of the user on the elements of a class in the page "Elements to attach" (UnattachedAdmin) and in the
 * alert of the dashboard (DashboardListener), on top of the rights of the module domain/unattached:
 * - the elements of a class are shown when the user can list (ModuleAction::LIST) one of the admin modules of the
 *   class (ModuleRegistry::findByEntity(), ModuleAccess);
 * - they are reattached when the user can edit (ModuleAction::EDIT) one of them;
 * - a class without admin module: shown and reattached by ROLE_ROOT only.
 * No state: the rights are read when they are asked.
 *
 * @author Matthieu Beurel <matthieu@austral.dev>
 */
final class UnattachedAccess
{
  /**
   * Role of the users who see and reattach the elements of a class without admin module.
   */
  public const string ROLE_ROOT = 'ROLE_ROOT';

  /**
   * UnattachedAccess constructor
   *
   * @param ModuleRegistry                $modules
   * @param ModuleAccess                  $moduleAccess
   * @param AuthorizationCheckerInterface $authorizationChecker
   */
  public function __construct(
    private readonly ModuleRegistry $modules,
    private readonly ModuleAccess $moduleAccess,
    private readonly AuthorizationCheckerInterface $authorizationChecker,
  ) {
  }

  /**
   * canList
   * Whether the user sees the elements of a class.
   *
   * @param class-string $class
   *
   * @return bool
   */
  public function canList(string $class): bool
  {
    return $this->isGranted($class, ModuleAction::LIST);
  }

  /**
   * canReassign
   * Whether the user reattaches the elements of a class.
   *
   * @param class-string $class
   *
   * @return bool
   */
  public function canReassign(string $class): bool
  {
    return $this->isGranted($class, ModuleAction::EDIT);
  }

  /**
   * isGranted
   * Whether the user has an action on one of the admin modules of a class, ROLE_ROOT for a class without module.
   *
   * @param class-string $class
   * @param string       $action
   *
   * @return bool
   */
  private function isGranted(string $class, string $action): bool
  {
    $definitions = $this->modules->findByEntity($class);
    if ([] === $definitions)
    {
      return $this->authorizationChecker->isGranted(self::ROLE_ROOT);
    }
    foreach ($definitions as $definition)
    {
      if ($this->moduleAccess->isGranted($definition, $action))
      {
        return true;
      }
    }

    return false;
  }
}
