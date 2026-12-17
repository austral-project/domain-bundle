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

namespace Austral\DomainBundle;

use Austral\DomainBundle\Bridge\Seo\UrlContextProviderPass;
use Austral\DomainBundle\DependencyInjection\Compiler\DoctrineResolveTargetEntityPass;
use Symfony\Component\DependencyInjection\Compiler\PassConfig;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\HttpKernel\Bundle\Bundle;

/**
 * Austral Domain Bundle.
 *
 * @author Matthieu Beurel <matthieu@austral.dev>
 */
class AustralDomainBundle extends Bundle
{
  /**
   * @param ContainerBuilder $container
   */
  public function build(ContainerBuilder $container): void
  {
    parent::build($container);
    $container->addCompilerPass(new DoctrineResolveTargetEntityPass(), PassConfig::TYPE_BEFORE_OPTIMIZATION, 1000);
    // Bridge: the URL contexts of seo-bundle, whatever the order of the bundles
    $container->addCompilerPass(new UrlContextProviderPass());
  }

  /**
   * {@inheritDoc}
   */
  public function getPath(): string
  {
    // Modern structure: config/, templates/, translations/, assets/ and public/ are at the root of the bundle
    return \dirname(__DIR__);
  }
}
