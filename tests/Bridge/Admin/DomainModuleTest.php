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

namespace Austral\DomainBundle\Tests\Bridge\Admin;

use Austral\DomainBundle\Tests\Fixtures\Admin\Entity\Domain;
use Austral\DomainBundle\Tests\Fixtures\Admin\Entity\Group;
use Austral\DomainBundle\Tests\Fixtures\Admin\Entity\Role;
use Austral\DomainBundle\Tests\Fixtures\Admin\Entity\User;
use Symfony\Component\DomCrawler\Field\ChoiceFormField;
use Symfony\Component\DomCrawler\Form;

/**
 * The module "domain" of the bridge (DomainAdmin) and the block of the dashboard.
 */
final class DomainModuleTest extends AdminWebTestCase
{
  public function testRootSeesAllTheDomains(): void
  {
    $this->domain('Main site', 'main');
    $this->domain('English site', 'english', false);
    $this->login('root');

    $crawler = $this->client->request('GET', '/austral-admin/domain');

    self::assertResponseIsSuccessful();
    $list = $crawler->filter('tbody')->text();
    self::assertStringContainsString('Main site', $list);
    self::assertStringContainsString('English site', $list);
  }

  public function testAUserWhoIsNotRootSeesTheMasterDomainsOnly(): void
  {
    $this->domain('Main site', 'main');
    $english = $this->domain('English site', 'english', false);
    $this->grant('admin', ['ROLE_DOMAIN', 'ROLE_DOMAIN_EDIT', 'ROLE_DOMAIN_CREATE']);
    $this->login('admin');

    $crawler = $this->client->request('GET', '/austral-admin/domain');
    self::assertResponseIsSuccessful();
    $list = $crawler->filter('tbody')->text();
    self::assertStringContainsString('Main site', $list);
    self::assertStringNotContainsString('English site', $list);

    $this->client->request('GET', "/austral-admin/domain/{$english->getId()}/edit");
    self::assertResponseStatusCodeSame(404);

    $crawler = $this->client->request('GET', '/austral-admin/domain/new');
    self::assertResponseIsSuccessful();
    self::assertCount(0, $crawler->filter('[name="form[keyname]"]'), 'The key is for root only.');
  }

  public function testCreateADomain(): void
  {
    $this->login('root');

    $crawler = $this->client->request('GET', '/austral-admin/domain/new');
    self::assertResponseIsSuccessful();
    self::assertSame(['prod', 'preprod'], $crawler->filter('select[name="form[domainEnv]"] option')->each(static fn ($option): string => (string) $option->attr('value')));

    $this->client->submit($crawler->filter('form[name="form"]')->form([
      'form[name]' => 'Main site',
      'form[domain]' => 'www.example.com',
      'form[scheme]' => 'https',
      'form[domainEnv]' => 'preprod',
    ]));

    self::assertResponseRedirects();
    $domain = $this->doctrine()->getRepository(Domain::class)->findOneBy(['domain' => 'www.example.com']);
    self::assertInstanceOf(Domain::class, $domain);
    self::assertSame('Main site', $domain->getName());
    self::assertSame('main-site', $domain->getKeyname(), 'A domain without key gets its name (as a key).');
    self::assertSame('preprod', $domain->getDomainEnv());
  }

  public function testTheConfigurationKeysAreSaved(): void
  {
    $domain = $this->domain('Main site', 'main');
    $this->login('root');

    $crawler = $this->client->request('GET', "/austral-admin/domain/{$domain->getId()}/edit");
    self::assertResponseIsSuccessful();
    $form = $crawler->filter('form[name="form"]')->form();
    $form['form[seoTitleSuffix]'] = '- Main';
    $this->client->submit($form);

    self::assertResponseRedirects();
    $this->doctrine()->clear();
    $domain = $this->doctrine()->getRepository(Domain::class)->find($domain->getId());
    self::assertInstanceOf(Domain::class, $domain);
    self::assertSame('- Main', $domain->getConfigKey('seoTitleSuffix'));
    self::assertSame('main', $domain->getKeyname(), 'The key is kept.');
  }

  /**
   * A domain without SEO settings is indexed and followed (as the provider of the URL contexts of seo-bundle reads it):
   * the switches are on.
   */
  public function testTheSwitchesIndexAndFollowAreOnWhenTheDomainHasNoSetting(): void
  {
    $domain = $this->domain('Main site', 'main');
    $domain->setConfigKey('isFollow', null);
    $this->doctrine()->flush();
    $this->login('root');

    $crawler = $this->client->request('GET', "/austral-admin/domain/{$domain->getId()}/edit");
    self::assertResponseIsSuccessful();
    self::assertSame('checked', $crawler->filter('input[name="form[isIndex]"]')->attr('checked'), 'No key: on.');
    self::assertSame('checked', $crawler->filter('input[name="form[isFollow]"]')->attr('checked'), 'Key saved null: on.');

    $form = $crawler->filter('form[name="form"]')->form();
    $this->choice($form, 'form[isIndex]')->untick();
    // The choice of the domain of a language does not write the key of a site
    $this->choice($form, 'form[isFollowLanguage]')->select('2');
    $this->client->submit($form);

    self::assertResponseRedirects();
    $domain = $this->reload($domain);
    self::assertFalse($domain->getConfigKey('isIndex'));
    self::assertTrue($domain->getConfigKey('isFollow'));
  }

  public function testTheSwitchOffIsKept(): void
  {
    $domain = $this->domain('Main site', 'main');
    $domain->setConfigKey('isIndex', false);
    $this->doctrine()->flush();
    $this->login('root');

    $crawler = $this->client->request('GET', "/austral-admin/domain/{$domain->getId()}/edit");
    self::assertResponseIsSuccessful();
    self::assertNull($crawler->filter('input[name="form[isIndex]"]')->attr('checked'));
  }

  /**
   * The domain of a language chooses its index / follow: the one of the master domain (by default), yes or no.
   */
  public function testTheDomainOfALanguageChoosesIndexAndFollowOrTheOnesOfTheMaster(): void
  {
    $master = $this->domain('Main site', 'main');
    $english = $this->languageDomain($master);
    $this->login('root');

    $crawler = $this->client->request('GET', "/austral-admin/domain/{$english->getId()}/edit");
    self::assertResponseIsSuccessful();
    foreach (['isIndexLanguage', 'isFollowLanguage'] as $field)
    {
      $radios = $crawler->filter("input[name=\"form[{$field}]\"]");
      self::assertSame(['0', '1', '2'], $radios->each(static fn ($radio): string => (string) $radio->attr('value')));
      self::assertSame('checked', $radios->eq(0)->attr('checked'), 'Same as the master domain by default.');
    }
    self::assertStringContainsString('Same as the master domain', $crawler->filter('form[name="form"]')->text());

    $form = $crawler->filter('form[name="form"]')->form();
    $this->choice($form, 'form[isIndexLanguage]')->select('1');
    $this->choice($form, 'form[isFollowLanguage]')->select('2');
    // The switch of a site does not write the key of the domain of a language
    $this->choice($form, 'form[isIndex]')->untick();
    $this->client->submit($form);

    self::assertResponseRedirects();
    $english = $this->reload($english);
    self::assertTrue($english->getConfigKey('isIndex'));
    self::assertFalse($english->getConfigKey('isFollow'));

    $crawler = $this->client->request('GET', "/austral-admin/domain/{$english->getId()}/edit");
    self::assertSame('checked', $crawler->filter('input[name="form[isIndexLanguage]"][value="1"]')->attr('checked'));
    self::assertSame('checked', $crawler->filter('input[name="form[isFollowLanguage]"][value="2"]')->attr('checked'));

    $form = $crawler->filter('form[name="form"]')->form();
    $this->choice($form, 'form[isIndexLanguage]')->select('0');
    $this->client->submit($form);

    self::assertResponseRedirects();
    $english = $this->reload($english);
    self::assertArrayHasKey('isIndex', $english->getConfigKeys());
    self::assertNull($english->getConfigKey('isIndex'), 'Same as the master domain: the key is saved null.');
    self::assertFalse($english->getConfigKey('isFollow'));
  }

  public function testTheDashboardCountsTheDomainsOfAMultiDomainSite(): void
  {
    $this->login('root');
    $this->domain('Main site', 'main');

    $crawler = $this->client->request('GET', '/austral-admin/');
    self::assertResponseIsSuccessful();
    self::assertCount(0, $crawler->filter('.austral-admin-dashboard-block--domains'), 'One master domain: no block.');

    $this->domain('Other site', 'other');
    $crawler = $this->client->request('GET', '/austral-admin/');
    self::assertCount(1, $crawler->filter('.austral-admin-dashboard-block--domains'));
    self::assertStringContainsString('2', $crawler->filter('.austral-admin-dashboard-block--domains')->text());
  }

  /**
   * A domain of the English language of a master domain.
   */
  private function languageDomain(Domain $master): Domain
  {
    $domain = $this->domain('English site', 'english', false);
    $domain->setIsTranslate(true);
    $domain->setMaster($master);
    $domain->setLanguage('en');
    $this->doctrine()->flush();
    $this->domainsManagement()->reset();

    return $domain;
  }

  /**
   * The checkbox or the radio buttons of a field of the form.
   */
  private function choice(Form $form, string $name): ChoiceFormField
  {
    $field = $form[$name];
    self::assertInstanceOf(ChoiceFormField::class, $field);

    return $field;
  }

  private function reload(Domain $domain): Domain
  {
    $this->doctrine()->clear();
    $domain = $this->doctrine()->getRepository(Domain::class)->find($domain->getId());
    self::assertInstanceOf(Domain::class, $domain);

    return $domain;
  }

  /**
   * @param list<string> $roles
   */
  private function grant(string $username, array $roles): void
  {
    $user = $this->doctrine()->getRepository(User::class)->findOneBy(['username' => $username]);
    self::assertInstanceOf(User::class, $user);
    $group = new Group();
    $group->setName('Domains')->setKeyname('domains');
    foreach ($roles as $name)
    {
      $role = new Role();
      $role->setRole($name)->setName($name);
      $this->doctrine()->persist($role);
      $group->addRole($role);
    }
    $this->doctrine()->persist($group);
    $user->addGroup($group);
    $this->doctrine()->flush();
  }
}
