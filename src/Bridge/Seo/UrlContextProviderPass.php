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

namespace Austral\DomainBundle\Bridge\Seo;

use Austral\SeoBundle\Context\SingleSiteUrlContextProvider;
use Austral\SeoBundle\Context\UrlContextProviderInterface;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * Austral Url Context Provider Pass (bridge of seo-bundle).
 *
 * The alias UrlContextProviderInterface of config/bridge/seo.yaml is replaced by the one of seo-bundle when
 * AustralSeoBundle is registered after AustralDomainBundle (the last extension loaded wins). This pass points it to
 * DomainUrlContextProvider again, unless the application gave its own provider.
 *
 * An alias of the application to SingleSiteUrlContextProvider itself cannot be told apart from the one of seo-bundle:
 * it is replaced too. To keep the provider of a single domain with domain-bundle, the application defines its alias
 * to a service of its own that decorates or extends SingleSiteUrlContextProvider.
 *
 * @author Matthieu Beurel <matthieu@austral.dev>
 */
final class UrlContextProviderPass implements CompilerPassInterface
{
  /**
   * {@inheritDoc}
   */
  public function process(ContainerBuilder $container): void
  {
    if (!$container->hasDefinition(DomainUrlContextProvider::class) || !$container->hasAlias(UrlContextProviderInterface::class))
    {
      return;
    }
    if (SingleSiteUrlContextProvider::class === (string) $container->getAlias(UrlContextProviderInterface::class))
    {
      $container->setAlias(UrlContextProviderInterface::class, DomainUrlContextProvider::class);
    }
  }
}
