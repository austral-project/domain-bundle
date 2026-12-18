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

namespace Austral\DomainBundle\Tests\DependencyInjection;

use Austral\AdminBundle\DependencyInjection\AustralAdminExtension;
use Austral\AdminBundle\Module\ModuleFactory;
use Austral\AdminBundle\Module\ModuleRegistry;
use Austral\AdminBundle\Routing\AdminUrlGenerator;
use Austral\AdminBundle\Security\CsrfGuard;
use Austral\AdminBundle\Security\ModuleAccess;
use Austral\CacheBundle\AustralCacheBundle;
use Austral\CacheBundle\Cache\ResultCache;
use Austral\CacheBundle\DependencyInjection\AustralCacheExtension;
use Austral\CacheBundle\Event\CacheInvalidatedEvent;
use Austral\CacheBundle\Event\CacheRebuildEvent;
use Austral\CacheBundle\Listener\EntityCacheListener;
use Austral\DomainBundle\AustralDomainBundle;
use Austral\DomainBundle\Bridge\Admin\AdminDomainListener;
use Austral\DomainBundle\Bridge\Admin\DashboardListener;
use Austral\DomainBundle\Bridge\Admin\DomainAdmin;
use Austral\DomainBundle\Bridge\Admin\DomainVariantProvider;
use Austral\DomainBundle\Bridge\Admin\UnattachedAccess;
use Austral\DomainBundle\Bridge\Admin\UnattachedAdmin;
use Austral\DomainBundle\Bridge\Seo\DomainUrlContextProvider;
use Austral\DomainBundle\Cache\DomainCacheContext;
use Austral\DomainBundle\Command\DomainAttachementMigrateCommand;
use Austral\DomainBundle\DependencyInjection\AustralDomainExtension;
use Austral\DomainBundle\Entity\Interfaces\DomainInterface;
use Austral\DomainBundle\EntityManager\DomainEntityManager;
use Austral\DomainBundle\Listener\CacheListener;
use Austral\DomainBundle\Listener\DoctrineListener;
use Austral\DomainBundle\Listener\EntityManagerListener;
use Austral\DomainBundle\Listener\EntityMappingListener;
use Austral\DomainBundle\Listener\RequestListener;
use Austral\DomainBundle\Services\DomainAttachment;
use Austral\DomainBundle\Services\DomainReassignment;
use Austral\DomainBundle\Services\DomainRedirectResolver;
use Austral\DomainBundle\Services\DomainsManagement;
use Austral\DomainBundle\Tests\Fixtures\TestDomain;
use Austral\EntityBundle\EntityManager\EntityManager;
use Austral\EntityBundle\Event\EntityManagerEvent;
use Austral\EntityBundle\Event\EntityMappingEvent;
use Austral\EntityBundle\Mapping\Mapping;
use Austral\EntityFileBundle\File\Link\Generator;
use Austral\HttpBundle\Configuration\HttpConfiguration;
use Austral\HttpBundle\Services\HttpRequest;
use Austral\SeoBundle\AustralSeoBundle;
use Austral\SeoBundle\Configuration\SeoConfiguration;
use Austral\SeoBundle\Context\SingleSiteUrlContextProvider;
use Austral\SeoBundle\Context\UrlContextProviderInterface;
use Austral\SeoBundle\DependencyInjection\AustralSeoExtension;
use Austral\ToolsBundle\Services\Debug;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Events;
use Doctrine\ORM\Tools\ResolveTargetEntityListener;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The services are defined explicitly: a missing or misnamed argument only shows up when the container
 * is compiled or the service is created. This test loads the extension (with cache-bundle, a dependency
 * of the bundle), compiles the container and creates every service of the bundle, with and without the
 * bridges of admin-bundle and seo-bundle.
 */
final class ContainerTest extends TestCase
{
  private const string ADMIN_BUNDLE = 'Austral\\AdminBundle\\AustralAdminBundle';

  private const string SEO_BUNDLE = 'Austral\\SeoBundle\\AustralSeoBundle';

  /**
   * Public alias of the test to the provider of the URL contexts, kept after the compilation.
   */
  private const string URL_CONTEXT_PROVIDER = 'test.url_context_provider';

  private const string RESOLVE_TARGET_ENTITY = 'doctrine.orm.listeners.resolve_target_entity';

  /**
   * Services of the other bundles used by the bridge of admin-bundle, set after the compilation.
   */
  private const array ADMIN_SERVICES = [
    'security.authorization_checker' => AuthorizationCheckerInterface::class,
    'translator' => TranslatorInterface::class,
    'austral.entity_file.link.generator' => Generator::class,
    ModuleRegistry::class => ModuleRegistry::class,
    ModuleFactory::class => ModuleFactory::class,
    AdminUrlGenerator::class => AdminUrlGenerator::class,
    CsrfGuard::class => CsrfGuard::class,
    ModuleAccess::class => ModuleAccess::class,
  ];

  /**
   * Public aliases: the supported way to get a service from the container.
   */
  private const array PUBLIC_ALIASES = [
    'austral.domain.management' => DomainsManagement::class,
    'austral.domain.redirect_resolver' => DomainRedirectResolver::class,
    'austral.entity_manager.domain' => DomainEntityManager::class,
  ];

  /**
   * @return iterable<string, array{class-string, bool}>
   */
  public static function serviceIds(): iterable
  {
    foreach ([false, true] as $withAdmin)
    {
      foreach (self::bundleServices($withAdmin) as $class)
      {
        yield ($withAdmin ? 'with admin: ' : '').$class => [$class, $withAdmin];
      }
    }
  }

  /**
   * @param class-string $class
   */
  #[DataProvider('serviceIds')]
  public function testEveryServiceCanBeCreated(string $class, bool $withAdmin): void
  {
    self::assertInstanceOf($class, $this->compiledContainer(withAdmin: $withAdmin)->get($class));
  }

  public function testTheBundleDefinesNoOtherService(): void
  {
    foreach ([false, true] as $withAdmin)
    {
      $ids = [];
      foreach (self::loadExtension(withAdmin: $withAdmin)->getDefinitions() as $id => $definition)
      {
        if (str_starts_with($id, 'Austral\\DomainBundle\\'))
        {
          $ids[] = $id;
        }
      }
      sort($ids);

      $expected = self::bundleServices($withAdmin);
      sort($expected);

      self::assertSame($expected, $ids);
    }
  }

  public function testTheAdminBridgeIsLoadedOnlyWithAdminBundle(): void
  {
    $withoutAdmin = self::loadExtension();
    $withAdmin = self::loadExtension(withAdmin: true);

    self::assertFalse($withoutAdmin->hasDefinition(DashboardListener::class));
    self::assertTrue($withAdmin->getDefinition(DomainAdmin::class)->hasTag('austral.admin'));
    self::assertSame([['priority' => 100]], $withAdmin->getDefinition(DomainVariantProvider::class)->getTag('austral.admin.module_variants'));
    self::assertSame(
      [['event' => 'austral.admin.dashboard', 'method' => 'dashboard']],
      $withAdmin->getDefinition(DashboardListener::class)->getTag('kernel.event_listener')
    );
    self::assertSame(
      [['event' => 'austral.event.http.request', 'method' => 'onRequest', 'priority' => AdminDomainListener::PRIORITY]],
      $withAdmin->getDefinition(AdminDomainListener::class)->getTag('kernel.event_listener')
    );
  }

  public function testTheModuleOfTheDomainsIsAddedToTheAdmin(): void
  {
    $container = new ContainerBuilder();
    new AustralDomainExtension()->prepend($container);
    self::assertSame([], $container->getExtensionConfig('austral_admin'), 'Without admin-bundle: nothing.');

    $container->registerExtension(new AustralAdminExtension());
    new AustralDomainExtension()->prepend($container);
    $module = $container->getExtensionConfig('austral_admin')[0]['modules']['domain'] ?? null;

    self::assertIsArray($module);
    self::assertSame(DomainAdmin::class, $module['class']);
    self::assertSame('austral.entity_manager.domain', $module['entity_manager']);
    self::assertSame('domain', $module['route']);

    // Page module domain/unattached, child of the domains: its roles follow its path (ROLE_DOMAIN_UNATTACHED...)
    $child = $module['children']['unattached'] ?? null;
    self::assertIsArray($child);
    self::assertSame(UnattachedAdmin::class, $child['class']);
    self::assertSame('unattached', $child['route']);
    self::assertArrayNotHasKey('entity_manager', $child, 'A page module.');
    self::assertSame(['index' => 'index', UnattachedAdmin::ACTION_REASSIGN => 'reassign'], $child['actions']);
  }

  /**
   * The page of the elements to attach (UnattachedAdmin), its service (DomainReassignment) and the alert of the
   * dashboard (DashboardListener and its new arguments).
   */
  public function testTheElementsToAttach(): void
  {
    $withoutAdmin = self::loadExtension();
    self::assertTrue($withoutAdmin->hasDefinition(DomainReassignment::class), 'The service does not need admin-bundle.');
    self::assertFalse($withoutAdmin->hasDefinition(UnattachedAdmin::class));

    $container = self::loadExtension(withAdmin: true);
    $reassignment = $container->getDefinition(DomainReassignment::class);
    self::assertFalse($reassignment->isPublic());
    self::assertSame([['method' => 'reset']], $reassignment->getTag('kernel.reset'));
    self::assertEquals(new Reference('austral.entity.mapping'), $reassignment->getArgument('$mapping'));
    self::assertEquals(new Reference(DomainsManagement::class), $reassignment->getArgument('$domainsManagement'));
    self::assertEquals(new Reference(DomainEntityManager::class), $reassignment->getArgument('$domainEntityManager'));
    self::assertEquals(new Reference('austral.entity_manager'), $reassignment->getArgument('$entityManager'), 'The entity manager of entity-bundle: its events are dispatched.');
    self::assertEquals(new Reference('event_dispatcher'), $reassignment->getArgument('$eventDispatcher'));

    // The rights by type (LIST / EDIT of the admin modules of the type, ROLE_ROOT without module)
    self::assertFalse($withoutAdmin->hasDefinition(UnattachedAccess::class));
    $access = $container->getDefinition(UnattachedAccess::class);
    self::assertFalse($access->isPublic());
    self::assertEquals(new Reference(ModuleRegistry::class), $access->getArgument('$modules'));
    self::assertEquals(new Reference(ModuleAccess::class), $access->getArgument('$moduleAccess'));
    self::assertEquals(new Reference('security.authorization_checker'), $access->getArgument('$authorizationChecker'));

    $admin = $container->getDefinition(UnattachedAdmin::class);
    self::assertTrue($admin->hasTag('austral.admin'));
    self::assertEquals(new Reference(DomainReassignment::class), $admin->getArgument('$reassignment'));
    self::assertEquals(new Reference(UnattachedAccess::class), $admin->getArgument('$access'));
    self::assertEquals(new Reference(CsrfGuard::class), $admin->getArgument('$csrf'));

    $dashboard = $container->getDefinition(DashboardListener::class);
    self::assertEquals(new Reference(DomainsManagement::class), $dashboard->getArgument('$domainsManagement'));
    self::assertEquals(new Reference(DomainReassignment::class), $dashboard->getArgument('$reassignment'));
    self::assertEquals(new Reference(UnattachedAccess::class), $dashboard->getArgument('$access'));
    self::assertEquals(new Reference('logger', ContainerInterface::IGNORE_ON_INVALID_REFERENCE), $dashboard->getArgument('$logger'), 'Optional logger.');
    self::assertEquals(new Reference(ModuleRegistry::class), $dashboard->getArgument('$modules'));
    self::assertEquals(new Reference(ModuleAccess::class), $dashboard->getArgument('$moduleAccess'));
    self::assertEquals(new Reference(AdminUrlGenerator::class), $dashboard->getArgument('$urls'));

    $compiled = $this->compiledContainer(withAdmin: true);
    $listener = $compiled->get(DashboardListener::class);
    self::assertInstanceOf(DashboardListener::class, $listener);
    self::assertSame($compiled->get(DomainReassignment::class), self::property($listener, 'reassignment'));
    self::assertSame($compiled->get(DomainReassignment::class), self::property($compiled->get(UnattachedAdmin::class), 'reassignment'), 'One service.');
    self::assertInstanceOf(UnattachedAccess::class, self::property($listener, 'access'));
    self::assertSame(self::property($listener, 'access'), self::property($compiled->get(UnattachedAdmin::class), 'access'), 'One service.');
  }

  public function testOnlyTheDocumentedAliasesArePublic(): void
  {
    $container = self::loadExtension(withAdmin: true);

    foreach ($container->getDefinitions() as $id => $definition)
    {
      if (str_starts_with($id, 'Austral\\DomainBundle\\'))
      {
        self::assertFalse($definition->isPublic(), sprintf('The service "%s" must be private.', $id));
      }
    }

    $aliases = [];
    foreach ($container->getAliases() as $id => $alias)
    {
      if (str_starts_with((string) $alias, 'Austral\\DomainBundle\\'))
      {
        self::assertTrue($alias->isPublic(), sprintf('The alias "%s" must be public.', $id));
        $aliases[$id] = (string) $alias;
      }
    }
    ksort($aliases);

    self::assertSame(self::PUBLIC_ALIASES, $aliases);
  }

  public function testThePublicAliasesCanBeFetched(): void
  {
    $container = $this->compiledContainer(publicServices: false);

    foreach (self::PUBLIC_ALIASES as $alias => $class)
    {
      self::assertInstanceOf($class, $container->get($alias));
    }
  }

  public function testTheConfigurationHasItsDefaults(): void
  {
    self::assertSame(['cache' => true], self::loadExtension()->getParameter('austral_domain'));
  }

  public function testTheEnabledDomainsAreKeptInTheResultCacheByDefault(): void
  {
    $definition = self::loadExtension()->getDefinition(DomainsManagement::class);

    self::assertEquals(new Reference(ResultCache::class), $definition->getArgument('$resultCache'));
    self::assertSame(
      [['key' => DomainsManagement::CACHE_KEY_ENABLED_DOMAINS, 'class' => DomainInterface::class]],
      $definition->getTag('austral.cache.result_key')
    );

    $container = $this->compiledContainer();
    self::assertInstanceOf(ResultCache::class, self::property($container->get(DomainsManagement::class), 'resultCache'));
    // cache-bundle deletes the key when a domain is saved
    self::assertSame(
      [DomainInterface::class => [DomainsManagement::CACHE_KEY_ENABLED_DOMAINS]],
      self::property($container->get(EntityCacheListener::class), 'resultKeys')
    );
  }

  public function testTheCacheOfTheDomainsCanBeDisabled(): void
  {
    $definition = self::loadExtension([['cache' => false]])->getDefinition(DomainsManagement::class);

    self::assertNull($definition->getArgument('$resultCache'));
    self::assertFalse($definition->hasTag('austral.cache.result_key'));

    $container = $this->compiledContainer([['cache' => false]]);
    self::assertNull(self::property($container->get(DomainsManagement::class), 'resultCache'));
    self::assertSame([], self::property($container->get(EntityCacheListener::class), 'resultKeys'));
  }

  public function testTheCurrentDomainIsPartOfTheKeyOfTheRenders(): void
  {
    self::assertTrue(self::loadExtension()->getDefinition(DomainCacheContext::class)->hasTag('austral.cache.context_provider'));
  }

  public function testTheListenersListenToTheirEvents(): void
  {
    $container = self::loadExtension();

    self::assertSame([
      ['event' => 'kernel.request', 'method' => 'onRequest', 'priority' => 40],
      ['event' => 'kernel.request', 'method' => 'onRequestLanguage', 'priority' => 20],
    ], $container->getDefinition(RequestListener::class)->getTag('kernel.event_listener'));
    self::assertSame([
      ['event' => CacheInvalidatedEvent::EVENT_INVALIDATED, 'method' => 'onInvalidated'],
      ['event' => CacheRebuildEvent::EVENT_REBUILD, 'method' => 'onRebuild'],
    ], $container->getDefinition(CacheListener::class)->getTag('kernel.event_listener'));
    self::assertSame(
      [['event' => EntityMappingEvent::EVENT_AUSTRAL_ENTITY_INITIALISE_MAPPING, 'method' => 'mapping']],
      $container->getDefinition(EntityMappingListener::class)->getTag('kernel.event_listener')
    );
    self::assertSame(
      [['event' => EntityManagerEvent::EVENT_DUPLICATE, 'method' => 'duplicate']],
      $container->getDefinition(EntityManagerListener::class)->getTag('kernel.event_listener')
    );
  }

  /**
   * A Doctrine event listener (not a subscriber), on every connection.
   */
  public function testTheDoctrineListenerListensToOnFlush(): void
  {
    $container = self::loadExtension();

    self::assertSame([['event' => 'onFlush']], $container->getDefinition(DoctrineListener::class)->getTag('doctrine.event_listener'));
    self::assertSame([], $container->findTaggedServiceIds('doctrine.event_subscriber'));
  }

  /**
   * The resolver does nothing by itself: the bundle that serves the pages calls it.
   */
  public function testTheRedirectResolverListensToNoEvent(): void
  {
    $definition = self::loadExtension()->getDefinition(DomainRedirectResolver::class);

    self::assertSame([], $definition->getTags());
    self::assertEquals(new Reference(DomainsManagement::class), $definition->getArgument('$domainsManagement'));
  }

  public function testTheStateIsResetBetweenTwoRequests(): void
  {
    $container = self::loadExtension();

    self::assertSame([['method' => 'reset']], $container->getDefinition(DomainsManagement::class)->getTag('kernel.reset'));
    self::assertSame([['method' => 'reset']], $container->getDefinition(DomainAttachment::class)->getTag('kernel.reset'));
    self::assertSame([['method' => 'reset']], $container->getDefinition(DomainReassignment::class)->getTag('kernel.reset'));
  }

  public function testTheCommandIsRegisteredWithItsNameAndTheEventDispatcher(): void
  {
    $container = $this->compiledContainer();

    $tags = $container->findTaggedServiceIds('console.command');
    self::assertSame('austral:domain:migrate', $tags[DomainAttachementMigrateCommand::class][0]['command'] ?? null);

    $command = $container->get(DomainAttachementMigrateCommand::class);
    self::assertInstanceOf(DomainAttachementMigrateCommand::class, $command);
    self::assertInstanceOf(EventDispatcherInterface::class, self::property($command, 'eventDispatcher'));
  }

  public function testTheDomainInterfaceIsResolvedToTheDomainEntityOfTheApplication(): void
  {
    $definition = $this->compiledContainer()->getDefinition(self::RESOLVE_TARGET_ENTITY);

    self::assertSame([['addResolveTargetEntity', [DomainInterface::class, TestDomain::class, []]]], $definition->getMethodCalls());
    self::assertSame(
      [Events::loadClassMetadata, Events::onClassMetadataNotFound],
      array_column($definition->getTag('doctrine.event_listener'), 'event')
    );
  }

  /**
   * DoctrineBundle registers the listener itself when "doctrine.orm.resolve_target_entities" is configured.
   */
  public function testTheDoctrineEventsOfTheResolveTargetEntityListenerAreNotDuplicated(): void
  {
    $container = self::loadExtension();
    $container->getDefinition(self::RESOLVE_TARGET_ENTITY)->addTag('doctrine.event_listener', ['event' => Events::loadClassMetadata]);
    $container->compile();

    self::assertSame(
      [Events::loadClassMetadata, Events::onClassMetadataNotFound],
      array_column($container->getDefinition(self::RESOLVE_TARGET_ENTITY)->getTag('doctrine.event_listener'), 'event')
    );
  }

  public function testTheSeoBridgeIsLoadedOnlyWithSeoBundle(): void
  {
    $container = self::loadExtension();

    self::assertFalse($container->hasDefinition(DomainUrlContextProvider::class));
    self::assertFalse($container->hasAlias(UrlContextProviderInterface::class));
    foreach ([...array_keys($container->getDefinitions()), ...array_keys($container->getAliases())] as $id)
    {
      self::assertStringStartsNotWith('Austral\\SeoBundle\\', $id, 'Without seo-bundle: no service of seo-bundle.');
    }

    $container->compile();
    self::assertFalse($container->has(UrlContextProviderInterface::class));
  }

  public function testTheProviderOfTheUrlContextsIsDefinedWithSeoBundle(): void
  {
    $container = self::loadExtension(seoBundle: 'first');

    $definition = $container->getDefinition(DomainUrlContextProvider::class);
    self::assertFalse($definition->isPublic());
    self::assertSame([['method' => 'reset']], $definition->getTag('kernel.reset'));
    self::assertEquals(new Reference(SingleSiteUrlContextProvider::class), $definition->getArgument('$defaultProvider'));
    self::assertFalse($container->getAlias(UrlContextProviderInterface::class)->isPublic());

    $ids = [];
    foreach ($container->getDefinitions() as $id => $definition)
    {
      if (str_starts_with($id, 'Austral\\DomainBundle\\'))
      {
        $ids[] = $id;
      }
    }
    sort($ids);
    $expected = [...self::bundleServices(false), DomainUrlContextProvider::class];
    sort($expected);

    self::assertSame($expected, $ids);
  }

  /**
   * The last extension loaded defines the alias: UrlContextProviderPass points it to the provider of domain-bundle
   * again when seo-bundle is registered after domain-bundle.
   */
  #[DataProvider('seoBundleOrders')]
  public function testTheProviderOfTheUrlContextsIsTheOneOfTheDomainsWhateverTheOrderOfTheBundles(string $seoBundle): void
  {
    $provider = $this->compiledContainer(seoBundle: $seoBundle)->get(self::URL_CONTEXT_PROVIDER);

    self::assertInstanceOf(DomainUrlContextProvider::class, $provider);
    self::assertInstanceOf(DomainsManagement::class, self::property($provider, 'domainsManagement'));
    self::assertInstanceOf(SingleSiteUrlContextProvider::class, self::property($provider, 'defaultProvider'));
  }

  /**
   * @return iterable<string, array{'first'|'last'}>
   */
  public static function seoBundleOrders(): iterable
  {
    yield 'seo-bundle before domain-bundle' => ['first'];
    yield 'seo-bundle after domain-bundle' => ['last'];
  }

  public function testTheXmlNamespace(): void
  {
    self::assertSame('https://austral.dev/schema/dic/austral_domain', new AustralDomainExtension()->getNamespace());
  }

  /**
   * @return list<class-string>
   */
  private static function bundleServices(bool $withAdmin): array
  {
    $services = [
      DomainsManagement::class,
      DomainAttachment::class,
      DomainRedirectResolver::class,
      DomainEntityManager::class,
      DomainCacheContext::class,
      RequestListener::class,
      DoctrineListener::class,
      CacheListener::class,
      EntityMappingListener::class,
      EntityManagerListener::class,
      DomainAttachementMigrateCommand::class,
      DomainReassignment::class,
    ];
    if ($withAdmin)
    {
      $services[] = DomainAdmin::class;
      $services[] = UnattachedAdmin::class;
      $services[] = UnattachedAccess::class;
      $services[] = DomainVariantProvider::class;
      $services[] = AdminDomainListener::class;
      $services[] = DashboardListener::class;
    }

    return $services;
  }

  private static function property(?object $object, string $name): mixed
  {
    self::assertNotNull($object);

    return new \ReflectionProperty($object, $name)->getValue($object);
  }

  /**
   * The services that the bundle needs from the application are added as minimal definitions: the entity
   * mapping and the entity managers are set after the compilation. cache-bundle is loaded for real, and so is
   * seo-bundle when it is registered.
   *
   * @param list<array<string, mixed>> $configs
   * @param 'first'|'last'|null        $seoBundle Registered before or after domain-bundle, or not registered
   */
  private static function loadExtension(array $configs = [], bool $withAdmin = false, ?string $seoBundle = null): ContainerBuilder
  {
    $container = new ContainerBuilder();
    $bundles = $withAdmin ? ['AustralAdminBundle' => self::ADMIN_BUNDLE] : [];
    if (null !== $seoBundle)
    {
      $bundles['AustralSeoBundle'] = self::SEO_BUNDLE;
      $container->setParameter('kernel.default_locale', 'fr');
    }
    $container->setParameter('kernel.bundles', $bundles);
    $container->setDefinition('event_dispatcher', new Definition(EventDispatcher::class));
    $container->setDefinition('request_stack', new Definition(RequestStack::class));
    $container->setDefinition('austral.tools.debug', new Definition(Debug::class));
    $container->setDefinition('austral.http.request', new Definition(HttpRequest::class, [new Definition(HttpConfiguration::class)]));
    foreach (['austral.entity.mapping' => Mapping::class, 'austral.entity_manager' => EntityManager::class, 'doctrine.orm.entity_manager' => EntityManagerInterface::class] as $id => $class)
    {
      $container->setDefinition($id, new Definition($class)->setSynthetic(true)->setPublic(true));
    }
    if ($withAdmin)
    {
      // Services of the application and of the other bundles used by the bridge
      $container->setDefinition('austral.http.config', new Definition(HttpConfiguration::class));
      foreach (self::ADMIN_SERVICES as $id => $class)
      {
        $container->setDefinition($id, new Definition($class)->setSynthetic(true)->setPublic(true));
      }
    }
    // Public: kept after the compilation, to read what the compiler pass of the bundle added
    $container->setDefinition(self::RESOLVE_TARGET_ENTITY, new Definition(ResolveTargetEntityListener::class)->setPublic(true));

    new AustralCacheBundle()->build($container);
    new AustralCacheExtension()->load([], $container);
    if ('first' === $seoBundle)
    {
      self::loadSeoBundle($container);
    }
    new AustralDomainBundle()->build($container);
    new AustralDomainExtension()->load($configs, $container);
    if ('last' === $seoBundle)
    {
      self::loadSeoBundle($container);
    }
    // Set by the application (parameters.yaml points to App\Entity\Austral\DomainBundle\Domain)
    $container->setParameter('austral.entity.domain.class', TestDomain::class);

    return $container;
  }

  /**
   * seo-bundle is loaded for real (its alias of UrlContextProviderInterface included), then only the services used by
   * the bridge are kept: the other ones need the router, Twig, Doctrine...
   */
  private static function loadSeoBundle(ContainerBuilder $container): void
  {
    $ids = array_keys($container->getDefinitions());
    $aliases = array_keys($container->getAliases());
    new AustralSeoBundle()->build($container);
    new AustralSeoExtension()->load([], $container);

    $kept = [SingleSiteUrlContextProvider::class, SeoConfiguration::class];
    foreach (array_diff(array_keys($container->getDefinitions()), $ids, $kept) as $id)
    {
      $container->removeDefinition($id);
    }
    foreach (array_diff(array_keys($container->getAliases()), $aliases, [UrlContextProviderInterface::class]) as $id)
    {
      $container->removeAlias($id);
    }
  }

  /**
   * @param list<array<string, mixed>> $configs
   * @param 'first'|'last'|null        $seoBundle
   */
  private function compiledContainer(array $configs = [], bool $withAdmin = false, bool $publicServices = true, ?string $seoBundle = null): ContainerBuilder
  {
    $container = self::loadExtension($configs, $withAdmin, $seoBundle);
    if (null !== $seoBundle)
    {
      $container->setAlias(self::URL_CONTEXT_PROVIDER, UrlContextProviderInterface::class)->setPublic(true);
    }
    if ($publicServices)
    {
      foreach ($container->getDefinitions() as $id => $definition)
      {
        if (str_starts_with($id, 'Austral\\'))
        {
          $definition->setPublic(true);
        }
      }
    }
    $container->compile();
    // Only stored by the services of the bundle: no real instance is needed
    $container->set('austral.entity.mapping', new \ReflectionClass(Mapping::class)->newInstanceWithoutConstructor());
    $container->set('austral.entity_manager', $this->createStub(EntityManager::class));
    $container->set('doctrine.orm.entity_manager', $this->createStub(EntityManagerInterface::class));
    if ($withAdmin)
    {
      $container->set('security.authorization_checker', $this->createStub(AuthorizationCheckerInterface::class));
      $container->set('translator', $this->createStub(TranslatorInterface::class));
      $container->set('austral.entity_file.link.generator', new \ReflectionClass(Generator::class)->newInstanceWithoutConstructor());
      // Final classes of admin-bundle: only stored by the services of the bridge
      foreach ([ModuleRegistry::class, ModuleFactory::class, AdminUrlGenerator::class, CsrfGuard::class, ModuleAccess::class] as $class)
      {
        $container->set($class, new \ReflectionClass($class)->newInstanceWithoutConstructor());
      }
    }

    return $container;
  }
}
