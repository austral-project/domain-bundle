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

namespace Austral\DomainBundle\Tests\Bridge\Seo;

use Austral\DomainBundle\Bridge\Seo\DomainUrlContextProvider;
use Austral\DomainBundle\Bridge\Seo\UrlContextProviderPass;
use Austral\SeoBundle\Context\SingleSiteUrlContextProvider;
use Austral\SeoBundle\Context\UrlContextProviderInterface;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;

/**
 * The alias of UrlContextProviderInterface points to DomainUrlContextProvider again when seo-bundle replaced it.
 */
final class UrlContextProviderPassTest extends TestCase
{
  public function testTheAliasOfSeoBundleIsReplaced(): void
  {
    $container = $this->container(withDomainProvider: true);
    $container->setAlias(UrlContextProviderInterface::class, SingleSiteUrlContextProvider::class);

    new UrlContextProviderPass()->process($container);

    self::assertSame(DomainUrlContextProvider::class, (string) $container->getAlias(UrlContextProviderInterface::class));
  }

  public function testTheAliasOfDomainBundleIsKept(): void
  {
    $container = $this->container(withDomainProvider: true);
    $container->setAlias(UrlContextProviderInterface::class, DomainUrlContextProvider::class);

    new UrlContextProviderPass()->process($container);

    self::assertSame(DomainUrlContextProvider::class, (string) $container->getAlias(UrlContextProviderInterface::class));
  }

  public function testTheProviderOfTheApplicationIsKept(): void
  {
    $container = $this->container(withDomainProvider: true);
    $container->setDefinition('app.url_context_provider', new Definition(\stdClass::class));
    $container->setAlias(UrlContextProviderInterface::class, 'app.url_context_provider');

    new UrlContextProviderPass()->process($container);

    self::assertSame('app.url_context_provider', (string) $container->getAlias(UrlContextProviderInterface::class));
  }

  public function testNothingChangesWithoutTheProviderOfDomainBundle(): void
  {
    $container = $this->container(withDomainProvider: false);
    $container->setAlias(UrlContextProviderInterface::class, SingleSiteUrlContextProvider::class);

    new UrlContextProviderPass()->process($container);

    self::assertSame(SingleSiteUrlContextProvider::class, (string) $container->getAlias(UrlContextProviderInterface::class));
  }

  public function testNothingIsAddedWithoutSeoBundle(): void
  {
    $container = new ContainerBuilder();

    new UrlContextProviderPass()->process($container);

    self::assertFalse($container->hasAlias(UrlContextProviderInterface::class));
    self::assertFalse($container->hasDefinition(DomainUrlContextProvider::class));
  }

  private function container(bool $withDomainProvider): ContainerBuilder
  {
    $container = new ContainerBuilder();
    $container->setDefinition(SingleSiteUrlContextProvider::class, new Definition(SingleSiteUrlContextProvider::class));
    if ($withDomainProvider)
    {
      $container->setDefinition(DomainUrlContextProvider::class, new Definition(DomainUrlContextProvider::class));
    }

    return $container;
  }
}
