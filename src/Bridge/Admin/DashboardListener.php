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

use Austral\AdminBundle\Event\DashboardEvent;
use Austral\AdminBundle\Module\ModuleAction;
use Austral\AdminBundle\Module\ModuleDefinition;
use Austral\AdminBundle\Module\ModuleRegistry;
use Austral\AdminBundle\Routing\AdminUrlGenerator;
use Austral\AdminBundle\Security\ModuleAccess;
use Austral\DomainBundle\Services\DomainReassignment;
use Austral\DomainBundle\Services\DomainsManagement;
use Psr\Log\LoggerInterface;

/**
 * Austral Dashboard Listener.
 *
 * Blocks of the dashboard:
 * - "domains": the number of domains, on a site with several master domains;
 * - "domains_unattached": an alert when elements are not attached to a domain (DomainReassignment::exists(): one row
 *   at most by class, stops at the first element; no number), with the link to the module domain/unattached, for the
 *   users who can open it only, and for the types they can list only (UnattachedAccess). An error while looking for
 *   the elements is logged and gives no block: the dashboard stays available.
 *
 * @author Matthieu Beurel <matthieu@austral.dev>
 */
final class DashboardListener
{
  public const string BLOCK = 'domains';
  public const string TEMPLATE = '@AustralDomain/admin/dashboard.html.twig';
  public const string BLOCK_UNATTACHED = 'domains_unattached';
  public const string TEMPLATE_UNATTACHED = '@AustralDomain/admin/unattached-dashboard/unattached-dashboard.html.twig';

  /**
   * DashboardListener constructor
   *
   * @param DomainsManagement<object>  $domainsManagement
   * @param DomainReassignment<object> $reassignment
   * @param UnattachedAccess           $access
   * @param ModuleRegistry             $modules
   * @param ModuleAccess               $moduleAccess
   * @param AdminUrlGenerator          $urls
   * @param LoggerInterface|null       $logger
   */
  public function __construct(
    private readonly DomainsManagement $domainsManagement,
    private readonly DomainReassignment $reassignment,
    private readonly UnattachedAccess $access,
    private readonly ModuleRegistry $modules,
    private readonly ModuleAccess $moduleAccess,
    private readonly AdminUrlGenerator $urls,
    private readonly ?LoggerInterface $logger = null,
  ) {
  }

  /**
   * dashboard
   * Listener of austral.admin.dashboard.
   *
   * @param DashboardEvent $event
   *
   * @return void
   */
  public function dashboard(DashboardEvent $event): void
  {
    if ($this->domainsManagement->isMultiDomain())
    {
      $event->addBlock(self::BLOCK, self::TEMPLATE, ['count' => \count($this->domainsManagement->getDomainsWithoutVirtual())], 10);
    }

    $definition = $this->unattachedModule();
    if (null === $definition || !$this->moduleAccess->isGranted($definition, ModuleAction::LIST))
    {
      return;
    }
    try
    {
      $exists = $this->reassignment->exists($this->access->canList(...));
    }
    catch (\Throwable $exception)
    {
      $this->logger?->error('The elements not attached to a domain could not be read for the dashboard: {message}', [
        'message' => $exception->getMessage(),
        'exception' => $exception,
      ]);

      return;
    }
    if ($exists)
    {
      $event->addBlock(self::BLOCK_UNATTACHED, self::TEMPLATE_UNATTACHED, [
        'url' => $this->urls->definition($definition),
        'picto' => $definition->getPicto(),
      ], 5);
    }
  }

  /**
   * unattachedModule
   * The module of the elements to attach, found by its Admin (its route can be changed by the application); null when
   * it is disabled.
   *
   * @return ModuleDefinition|null
   */
  private function unattachedModule(): ?ModuleDefinition
  {
    foreach ($this->modules->all() as $definition)
    {
      if (UnattachedAdmin::class === $definition->getAdminId())
      {
        return $definition;
      }
    }

    return null;
  }
}
