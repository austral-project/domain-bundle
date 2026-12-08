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

namespace Austral\DomainBundle\Tests\Fixtures\Admin;

use Austral\AdminBundle\AustralAdminBundle;
use Austral\DesignBundle\AustralDesignBundle;
use Austral\DomainBundle\AustralDomainBundle;
use Austral\DomainBundle\Tests\Fixtures\Admin\Entity\Article;
use Austral\DomainBundle\Tests\Fixtures\Admin\Entity\Domain;
use Austral\DomainBundle\Tests\Fixtures\Admin\Entity\Group;
use Austral\DomainBundle\Tests\Fixtures\Admin\Entity\Role;
use Austral\DomainBundle\Tests\Fixtures\Admin\Entity\User;
use Austral\EntityBundle\AustralEntityBundle;
use Austral\EntityBundle\EntityManager\EntityManager;
use Austral\EntityFileBundle\AustralEntityFileBundle;
use Austral\FilterBundle\AustralFilterBundle;
use Austral\FormBundle\AustralFormBundle;
use Austral\HttpBundle\AustralHttpBundle;
use Austral\ListBundle\AustralListBundle;
use Austral\SecurityBundle\AustralSecurityBundle;
use Austral\SecurityBundle\Entity\Interfaces\GroupInterface;
use Austral\SecurityBundle\Entity\Interfaces\RoleInterface;
use Austral\SecurityBundle\Entity\Interfaces\UserInterface;
use Austral\ToolsBundle\AustralToolsBundle;
use Composer\InstalledVersions;
use Doctrine\Bundle\DoctrineBundle\DoctrineBundle;
use Psr\Log\LogLevel;
use Symfony\Bundle\FrameworkBundle\FrameworkBundle;
use Symfony\Bundle\FrameworkBundle\Kernel\MicroKernelTrait;
use Symfony\Bundle\SecurityBundle\SecurityBundle;
use Symfony\Bundle\TwigBundle\TwigBundle;
use Symfony\Component\Config\Loader\LoaderInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\HttpKernel\Kernel;
use Symfony\Component\HttpKernel\Log\Logger;
use Symfony\Component\Routing\Loader\Configurator\RoutingConfigurator;
use Symfony\UX\TwigComponent\TwigComponentBundle;

/**
 * Application of the functional tests of the bridge with admin-bundle: the admin on SQLite, with the module of the
 * domains and the test module "articles" (entity filtered by domain).
 */
final class AdminKernel extends Kernel
{
  use MicroKernelTrait;

  public function registerBundles(): iterable
  {
    yield new FrameworkBundle();
    yield new SecurityBundle();
    yield new TwigBundle();
    yield new TwigComponentBundle();
    yield new DoctrineBundle();
    yield new AustralToolsBundle();
    yield new AustralEntityBundle();
    yield new AustralEntityFileBundle();
    yield new AustralHttpBundle();
    yield new AustralDomainBundle();
    yield new AustralFormBundle();
    yield new AustralListBundle();
    yield new AustralFilterBundle();
    yield new AustralSecurityBundle();
    // The templates of the admin are drawn with the components and the themes of design-bundle
    yield new AustralDesignBundle();
    yield new AustralAdminBundle();
  }

  public function getProjectDir(): string
  {
    return \dirname(__DIR__, 3);
  }

  public function getCacheDir(): string
  {
    return sys_get_temp_dir().'/austral-domain-admin-tests/cache';
  }

  public function getLogDir(): string
  {
    return sys_get_temp_dir().'/austral-domain-admin-tests/logs';
  }

  public function getDatabasePath(): string
  {
    return \dirname($this->getCacheDir()).'/test.sqlite';
  }

  protected function configureContainer(ContainerBuilder $container, LoaderInterface $loader): void
  {
    $loader->load(function (ContainerBuilder $container): void {
      $container->setParameter('austral.entity.domain.class', Domain::class);
      $container->loadFromExtension('framework', [
        'secret' => 'test',
        'test' => true,
        'http_method_override' => false,
        'handle_all_throwables' => true,
        'php_errors' => ['log' => true],
        'session' => ['storage_factory_id' => 'session.storage.factory.mock_file'],
        'csrf_protection' => true,
        'form' => true,
        'validation' => ['email_validation_mode' => 'html5'],
        'translator' => ['default_path' => '%kernel.project_dir%/translations', 'fallbacks' => ['en']],
        'default_locale' => 'en',
        'property_access' => true,
        'router' => ['utf8' => true],
        // asset() of the layout of the admin and of the tiles: symfony/asset comes with admin-bundle
        'assets' => true,
      ]);
      $container->loadFromExtension('twig', ['strict_variables' => true]);
      $container->loadFromExtension('twig_component', ['anonymous_template_directory' => 'components/']);
      $container->loadFromExtension('doctrine', [
        'dbal' => ['driver' => 'pdo_sqlite', 'path' => $this->getDatabasePath()],
        'orm' => self::nativeLazyObjects() + [
          'mappings' => ['Test' => ['type' => 'attribute', 'dir' => __DIR__.'/Entity', 'prefix' => 'Austral\DomainBundle\Tests\Fixtures\Admin\Entity', 'is_bundle' => false]],
          'resolve_target_entities' => [UserInterface::class => User::class, RoleInterface::class => Role::class, GroupInterface::class => Group::class],
        ],
      ]);
      $container->loadFromExtension('austral_http', ['env' => ['list' => ['prod', 'preprod']]]);
      $container->loadFromExtension('austral_domain', ['cache' => false]);
      $container->loadFromExtension('austral_security', [
        'entities' => ['user' => User::class, 'role' => Role::class, 'group' => Group::class],
      ]);
      $container->loadFromExtension('security', [
        'role_hierarchy' => ['ROLE_ROOT' => ['ROLE_ADMIN_ACCESS', 'ROLE_USER_ACCESS']],
        'password_hashers' => [UserInterface::class => 'plaintext'],
        'providers' => ['austral_security_user' => ['id' => 'austral.security.user_provider']],
        'firewalls' => [
          'austral_admin' => [
            'pattern' => '^%austral_admin.path%',
            'lazy' => true,
            'provider' => 'austral_security_user',
            'user_checker' => 'austral.security.user_checker',
            'form_login' => [
              'login_path' => 'austral_admin_security_login',
              'check_path' => 'austral_admin_security_login',
              'default_target_path' => 'austral_admin_index',
              'enable_csrf' => true,
            ],
            'logout' => ['path' => 'austral_admin_security_logout', 'target' => 'austral_admin_security_login'],
          ],
        ],
        'access_control' => [
          ['path' => '^%austral_admin.path%/(login|logout|password)', 'roles' => 'PUBLIC_ACCESS'],
          ['path' => '^%austral_admin.path%', 'roles' => 'ROLE_ADMIN_ACCESS'],
        ],
      ]);
      $container->loadFromExtension('austral_admin', [
        // Build of the project (austral_admin_styles() / austral_admin_scripts()): a fixture
        'build' => __DIR__.'/build/entrypoints.json',
        'modules' => [
          'articles' => [
            'name' => 'Articles',
            'class' => ArticleAdmin::class,
            'entity_manager' => 'test.entity_manager.article',
          ],
        ],
      ]);

      // The critical errors only (a 500, not the expected 403 / 404) on the output of the tests: the exception
      // behind a 500 is shown with the failure (as in the tests of log-bundle)
      $container->register('logger', Logger::class)->setArguments([LogLevel::CRITICAL, 'php://stderr']);
      $container->register('test.entity_manager.article', EntityManager::class)
        ->setArguments([new Reference('doctrine.orm.entity_manager'), new Reference('event_dispatcher'), Article::class])
        ->setPublic(true);
      $container->register(ArticleAdmin::class, ArticleAdmin::class)->addTag('austral.admin');
    });
  }

  /**
   * Native lazy objects: an option of DoctrineBundle 2.x, always on (option deprecated) from 3.1.
   *
   * @return array<string, bool>
   */
  private static function nativeLazyObjects(): array
  {
    $version = InstalledVersions::getVersion('doctrine/doctrine-bundle') ?? '0';

    return version_compare($version, '3.1', '>=') ? [] : ['enable_native_lazy_objects' => true];
  }

  protected function configureRoutes(RoutingConfigurator $routes): void
  {
    $routes->import('.', 'austral_admin');
  }
}
