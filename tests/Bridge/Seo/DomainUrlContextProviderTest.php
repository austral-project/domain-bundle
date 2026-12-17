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
use Austral\DomainBundle\EntityManager\DomainEntityManager;
use Austral\DomainBundle\Mapping\DomainFilterMapping;
use Austral\DomainBundle\Services\DomainsManagement;
use Austral\DomainBundle\Tests\Fixtures\TestDomain;
use Austral\DomainBundle\Tests\Fixtures\TestFilteredEntity;
use Austral\DomainBundle\Tests\Fixtures\TestMultiDomainEntity;
use Austral\EntityBundle\Entity\Entity;
use Austral\EntityBundle\Mapping\Mapping;
use Austral\HttpBundle\Configuration\HttpConfiguration;
use Austral\HttpBundle\Services\HttpRequest;
use Austral\SeoBundle\Configuration\SeoConfiguration;
use Austral\SeoBundle\Context\SingleSiteUrlContextProvider;
use Austral\SeoBundle\Context\UrlContext;
use Austral\SeoBundle\Context\UrlContextSettings;
use Austral\ToolsBundle\Services\Debug;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * The URL contexts of the domains (bridge of seo-bundle): a context by site (enabled master domain) and language, the
 * host and the settings of the domain of a language, the environment of the site.
 */
final class DomainUrlContextProviderTest extends TestCase
{
  /**
   * Enabled domains of the database, indexed by host like DomainRepository::selectAllEnabledDomains().
   *
   * @var array<string, TestDomain>
   */
  private array $database = [];

  /**
   * Mapping #[DomainFilter] by class of entity.
   *
   * @var array<class-string, DomainFilterMapping<object>>
   */
  private array $mappings = [];

  private RequestStack $requestStack;

  /**
   * @var DomainsManagement<object>
   */
  private DomainsManagement $domainsManagement;

  protected function setUp(): void
  {
    $this->requestStack = new RequestStack();
    $this->mappings = [
      TestFilteredEntity::class => self::domainFilter(autoDomainId: true),
      TestMultiDomainEntity::class => self::domainFilter(),
    ];
  }

  /**
   * La Revue des Microbiotes: a French site, and a domain by other language attached to it.
   */
  public function testTheDomainsOfALanguageAddTheirContextToTheSite(): void
  {
    [$fr, $en, $es] = $this->microbiotes();
    $provider = $this->provider();

    self::assertSame(['domain-fr-id_fr', 'domain-fr-id_en', 'domain-fr-id_es'], self::keys($provider->getContexts()));
    foreach ($provider->getContexts() as $context)
    {
      self::assertSame('fr-id', $context->domainId, 'Every URL belongs to the site.');
    }
    self::assertSame('www.microbiotes.test', $provider->getHost(new UrlContext('fr-id', 'fr')));
    self::assertSame('en.microbiotes.test', $provider->getHost(new UrlContext('fr-id', 'en')));
    self::assertSame('es.microbiotes.test', $provider->getHost(new UrlContext('fr-id', 'es')));
    self::assertSame('https', $provider->getScheme(new UrlContext('fr-id', 'fr')));
    self::assertSame('http', $provider->getScheme(new UrlContext('fr-id', 'es')), 'The scheme of the domain of the language.');
    self::assertSame(['FR', 'EN', 'ES'], array_map($provider->getLabel(...), $provider->getContexts()), 'A single site: the language only.');

    // An object of the site has a URL in every language; an object of the domain of a language in its language only
    self::assertSame(['domain-fr-id_fr', 'domain-fr-id_en', 'domain-fr-id_es'], self::keys($provider->getObjectContexts($this->filtered(null))));
    self::assertSame(['domain-fr-id_fr', 'domain-fr-id_en', 'domain-fr-id_es'], self::keys($provider->getObjectContexts($this->filtered($fr->getId()))));
    self::assertSame(['domain-fr-id_en'], self::keys($provider->getObjectContexts($this->filtered($en->getId()))));
    self::assertSame(['domain-fr-id_es'], self::keys($provider->getObjectContexts($this->filtered($es->getKeyname()))), 'By keyname too.');
  }

  public function testTheCurrentContextIsTheLanguageOfTheDomainOfTheRequest(): void
  {
    $this->microbiotes();

    $this->request('en.microbiotes.test');
    self::assertSame('domain-fr-id_en', $this->provider()->getCurrentContext()->getKey());

    $this->request('www.microbiotes.test');
    self::assertSame('domain-fr-id_fr', $this->provider()->getCurrentContext()->getKey());
  }

  /**
   * PiLeJe: three sites (master domains), an object of every domain has a URL on every site.
   */
  public function testAnObjectOfEveryDomainHasAUrlOnEverySite(): void
  {
    $this->pileje();
    $provider = $this->provider();

    self::assertSame(['domain-a-id_fr', 'domain-b-id_fr', 'domain-c-id_fr'], self::keys($provider->getContexts()));
    self::assertSame(['PiLeJe', 'Larena', 'Phytoprevent'], array_map($provider->getLabel(...), $provider->getContexts()), 'Several sites: the name of the site.');
    self::assertSame('www.larena.test', $provider->getHost(new UrlContext('b-id', 'fr')));

    $forAll = $this->filtered(DomainsManagement::DOMAIN_ID_FOR_ALL_DOMAINS);
    self::assertSame(['domain-a-id_fr', 'domain-b-id_fr', 'domain-c-id_fr'], self::keys($provider->getObjectContexts($forAll)), 'A line by site.');
    self::assertSame(['domain-b-id_fr'], self::keys($provider->getObjectContexts($this->filtered('b-id'))));
    self::assertSame(['domain-a-id_fr'], self::keys($provider->getObjectContexts($this->filtered(null))), 'Without domain: the master domain.');
  }

  public function testTheDomainsOfAnObjectOfSeveralDomains(): void
  {
    $this->pileje();
    $provider = $this->provider();

    $object = new TestMultiDomainEntity()->setDomainIds(['c-id', 'a-id']);
    self::assertSame(['domain-a-id_fr', 'domain-c-id_fr'], self::keys($provider->getObjectContexts($object)), 'In the order of the contexts.');

    $object->setDomainIds(['b-id', DomainsManagement::DOMAIN_ID_FOR_ALL_DOMAINS]);
    self::assertCount(3, $provider->getObjectContexts($object));

    $object->setDomainIds([]);
    self::assertSame([], $provider->getObjectContexts($object));
  }

  public function testAnObjectWithoutDomainFilterOrForAllTheDomainsHasAUrlOnEverySite(): void
  {
    $this->pileje();
    $provider = $this->provider();

    self::assertCount(3, $provider->getObjectContexts($this->unfiltered()), 'Without #[DomainFilter].');

    $this->mappings[TestMultiDomainEntity::class] = self::domainFilter(forAllDomainEnabled: true);
    self::assertCount(3, $provider->getObjectContexts(new TestMultiDomainEntity()->setDomainIds(['b-id'])), 'forAllDomainEnabled without domain id.');
  }

  public function testASiteWithoutLanguageHasTheLanguagesOfSeoBundle(): void
  {
    $this->pileje();
    $this->database['www.phytoprevent.test']->setLanguage(null);
    $provider = $this->provider(languages: ['fr', 'en']);

    self::assertSame(['domain-a-id_fr', 'domain-b-id_fr', 'domain-c-id_fr', 'domain-c-id_en'], self::keys($provider->getContexts()));
    self::assertSame('Phytoprevent (EN)', $provider->getLabel(new UrlContext('c-id', 'en')), 'A site with several languages: name and language.');
    self::assertSame('PiLeJe', $provider->getLabel(new UrlContext('a-id', 'fr')));
  }

  public function testTheCurrentContextIsTheOneOfTheSiteOfTheRequest(): void
  {
    $this->pileje();

    $this->request('www.larena.test');
    self::assertSame('domain-b-id_fr', $this->provider()->getCurrentContext()->getKey());

    $this->request('unknown.test');
    self::assertSame('domain-a-id_fr', $this->provider()->getCurrentContext()->getKey(), 'Unknown host: the first context.');
  }

  public function testAPageOfASiteNeverHasAParentOfAnotherSite(): void
  {
    $this->pileje();
    $provider = $this->provider();
    $forAll = $this->filtered(DomainsManagement::DOMAIN_ID_FOR_ALL_DOMAINS);

    self::assertTrue($provider->isAllowedParent($this->filtered('a-id'), $this->filtered('a-id')));
    self::assertFalse($provider->isAllowedParent($this->filtered('a-id'), $this->filtered('b-id')));
    self::assertTrue($provider->isAllowedParent($this->filtered('b-id'), $forAll), 'An object of a site under an object of every domain.');
    self::assertFalse($provider->isAllowedParent($forAll, $this->filtered('a-id')), 'An object of every domain under an object of one site.');
    self::assertTrue($provider->isAllowedParent($forAll, $forAll));
    self::assertTrue($provider->isAllowedParent($this->filtered('a-id'), $this->unfiltered()), 'A parent without #[DomainFilter] is everywhere.');
    self::assertTrue($provider->isAllowedParent(new TestMultiDomainEntity()->setDomainIds(['a-id', 'b-id']), $forAll));
    self::assertFalse($provider->isAllowedParent(new TestMultiDomainEntity()->setDomainIds(['a-id', 'b-id']), $this->filtered('a-id')));
  }

  public function testTheContextsOfALanguageAreIncludedInTheOnesOfTheSite(): void
  {
    [$fr, $en] = $this->microbiotes();
    $provider = $this->provider();

    self::assertTrue($provider->isAllowedParent($this->filtered($en->getId()), $this->filtered($fr->getId())));
    self::assertFalse($provider->isAllowedParent($this->filtered($fr->getId()), $this->filtered($en->getId())));
  }

  /**
   * Without domain in the database (virtual master domain): the contexts of SingleSiteUrlContextProvider.
   */
  public function testWithoutDomainTheContextsAreTheOnesOfASingleSite(): void
  {
    $this->request('www.site.test');
    $provider = $this->provider(languages: ['fr', 'en'], defaults: ['title_suffix' => '- Site']);
    $context = new UrlContext(null, 'fr');

    self::assertSame(['default_fr', 'default_en'], self::keys($provider->getContexts()));
    self::assertNull($provider->getContexts()[0]->domainId);
    self::assertSame('default_fr', $provider->getCurrentContext()->getKey());
    self::assertSame(['default_fr', 'default_en'], self::keys($provider->getObjectContexts($this->filtered('any-id'))));
    self::assertTrue($provider->isAllowedParent($this->filtered('a-id'), $this->filtered('b-id')));
    self::assertSame('www.site.test', $provider->getHost($context));
    self::assertSame('https', $provider->getScheme($context));
    self::assertEquals(new UrlContextSettings(true, true, '- Site'), $provider->getSettings($context));
    self::assertSame('FR', $provider->getLabel($context));
  }

  /**
   * Preprod: the host of a context is the one of the virtual domain of the environment, never a domain of a language,
   * a redirection or the virtual domain of another domain.
   */
  public function testTheHostIsTheOneOfTheVirtualDomainOfTheEnvironment(): void
  {
    $fr = self::domain('fr-id', 'www.microbiotes.test', isMaster: true, language: 'fr');
    $en = self::domain('en-id', 'en.microbiotes.test', language: 'en', master: $fr, isTranslate: true);
    // Decoys first: a domain of a language, a redirection and the virtual domain of the domain of the language
    $preprodLanguage = self::domain('pl-id', 'preprod-de.microbiotes.test', language: 'de', master: $fr, isTranslate: true, isVirtual: true, env: 'preprod');
    $redirect = self::domain('r-id', 'preprod-old.microbiotes.test', master: $fr, isVirtual: true, env: 'preprod');
    $redirect->setRedirectUrl('https://preprod.microbiotes.test');
    $preprodEn = self::domain('pe-id', 'preprod.en.microbiotes.test', master: $en, isVirtual: true, env: 'preprod');
    $preprodEn->setScheme('http');
    $preprodFr = self::domain('pf-id', 'preprod.microbiotes.test', master: $fr, isVirtual: true, env: 'preprod');
    $this->database($fr, $en, $preprodLanguage, $redirect, $preprodEn, $preprodFr);

    $provider = $this->provider('preprod');
    self::assertSame(['domain-fr-id_fr', 'domain-fr-id_en'], self::keys($provider->getContexts()), 'The virtual domains are not contexts.');
    self::assertSame('preprod.microbiotes.test', $provider->getHost(new UrlContext('fr-id', 'fr')));
    self::assertSame('preprod.en.microbiotes.test', $provider->getHost(new UrlContext('fr-id', 'en')));
    self::assertSame('http', $provider->getScheme(new UrlContext('fr-id', 'en')));
    self::assertNull($provider->getHost(new UrlContext('unknown-id', 'fr')), 'Unknown context.');

    $provider = $this->provider('prod');
    self::assertSame('www.microbiotes.test', $provider->getHost(new UrlContext('fr-id', 'fr')));
    self::assertSame('en.microbiotes.test', $provider->getHost(new UrlContext('fr-id', 'en')));
  }

  public function testWithoutVirtualDomainOfTheEnvironmentTheHostIsTheDomainItself(): void
  {
    $this->microbiotes();

    self::assertSame('en.microbiotes.test', $this->provider('preprod')->getHost(new UrlContext('fr-id', 'en')));
  }

  public function testTheRequestOnAVirtualDomainIsInTheContextOfItsMaster(): void
  {
    $fr = self::domain('fr-id', 'www.microbiotes.test', isMaster: true, language: 'fr');
    $en = self::domain('en-id', 'en.microbiotes.test', language: 'en', master: $fr, isTranslate: true);
    $preprodEn = self::domain('pe-id', 'preprod.en.microbiotes.test', master: $en, isVirtual: true, env: 'preprod');
    $this->database($fr, $en, $preprodEn);
    $this->request('preprod.en.microbiotes.test');
    $provider = $this->provider('preprod');

    self::assertSame('domain-fr-id_en', $provider->getCurrentContext()->getKey());
    self::assertSame(['domain-fr-id_en'], self::keys($provider->getObjectContexts($this->filtered('pe-id'))), 'An object of a virtual domain: the contexts of its master.');
  }

  /**
   * Only the enabled master domains are sites: a domain that is neither a master, a virtual domain nor the domain of
   * a language has no context, and its objects have no URL.
   */
  public function testADomainThatIsNotAMasterIsNotASite(): void
  {
    $this->database(
      self::domain('a-id', 'www.a.test', isMaster: true, language: 'fr', name: 'A'),
      self::domain('o-id', 'www.other.test', language: 'fr', name: 'Other'),
      self::domain('t-id', 'en.orphan.test', language: 'en', isTranslate: true),
    );
    $provider = $this->provider();

    self::assertSame(['domain-a-id_fr'], self::keys($provider->getContexts()));
    self::assertSame([], $provider->getObjectContexts($this->filtered('o-id')));
    self::assertSame([], $provider->getObjectContexts($this->filtered('t-id')), 'A domain of a language without master.');
    self::assertNull($provider->getHost(new UrlContext('o-id', 'fr')));
  }

  /**
   * A setting of a context: the key of the domain of its language, then the one of the site, then
   * austral_seo.defaults. A key saved null or empty is not saved.
   */
  public function testTheSettingsOfADomainOfALanguageFallBackOnTheSiteThenOnTheDefaults(): void
  {
    [$fr, $en, $es] = $this->microbiotes();
    $fr->setConfigKey(DomainUrlContextProvider::CONFIG_KEY_IS_INDEX, false);
    $fr->setConfigKey(DomainUrlContextProvider::CONFIG_KEY_TITLE_SUFFIX, '- Microbiotes');
    $en->setConfigKey(DomainUrlContextProvider::CONFIG_KEY_IS_INDEX, true);
    $en->setConfigKey(DomainUrlContextProvider::CONFIG_KEY_IS_FOLLOW, false);
    $en->setConfigKey(DomainUrlContextProvider::CONFIG_KEY_TITLE_SUFFIX, '- Microbiota');
    $en->setConfigKey(DomainUrlContextProvider::CONFIG_KEY_TITLE_SUFFIX_HOMEPAGE, '');
    $es->setConfigKey(DomainUrlContextProvider::CONFIG_KEY_IS_INDEX, null);
    $es->setConfigKey(DomainUrlContextProvider::CONFIG_KEY_TITLE_SUFFIX, null);
    $provider = $this->provider(defaults: ['title_suffix_homepage' => '| Home']);

    self::assertEquals(new UrlContextSettings(false, true, '- Microbiotes', '| Home'), $provider->getSettings(new UrlContext('fr-id', 'fr')));
    self::assertEquals(new UrlContextSettings(true, false, '- Microbiota', '| Home'), $provider->getSettings(new UrlContext('fr-id', 'en')));
    self::assertEquals(new UrlContextSettings(false, true, '- Microbiotes', '| Home'), $provider->getSettings(new UrlContext('fr-id', 'es')), 'Keys saved null: the site.');
  }

  public function testASettingSavedNullOnTheSiteIsTheDefault(): void
  {
    [$fr, $en] = $this->microbiotes();
    $fr->setConfigKey(DomainUrlContextProvider::CONFIG_KEY_IS_INDEX, null);
    $fr->setConfigKey(DomainUrlContextProvider::CONFIG_KEY_IS_FOLLOW, null);
    $en->setConfigKey(DomainUrlContextProvider::CONFIG_KEY_IS_INDEX, null);
    $provider = $this->provider();

    self::assertEquals(new UrlContextSettings(true, true), $provider->getSettings(new UrlContext('fr-id', 'fr')));
    self::assertEquals(new UrlContextSettings(true, true), $provider->getSettings(new UrlContext('fr-id', 'en')));

    $provider = $this->provider(defaults: ['index' => false, 'follow' => false, 'title_suffix' => '- Default']);
    self::assertEquals(new UrlContextSettings(false, false, '- Default'), $provider->getSettings(new UrlContext('fr-id', 'en')), 'Nothing saved: austral_seo.defaults.');
  }

  public function testTheSettingsOfAnUnknownContextAreTheDefaults(): void
  {
    $this->pileje();
    $this->database['www.pileje.test']->setConfigKey(DomainUrlContextProvider::CONFIG_KEY_IS_INDEX, false);

    self::assertEquals(new UrlContextSettings(true, true, '- Default'), $this->provider(defaults: ['title_suffix' => '- Default'])->getSettings(new UrlContext('unknown-id', 'fr')));
  }

  public function testTheSettingsOfASiteAreItsOwn(): void
  {
    $this->pileje();
    $this->database['www.larena.test']->setConfigKey(DomainUrlContextProvider::CONFIG_KEY_IS_FOLLOW, false);
    $this->database['www.larena.test']->setConfigKey(DomainUrlContextProvider::CONFIG_KEY_TITLE_SUFFIX, '- Larena');
    $provider = $this->provider();

    self::assertEquals(new UrlContextSettings(true, false, '- Larena'), $provider->getSettings(new UrlContext('b-id', 'fr')));
    self::assertEquals(new UrlContextSettings(), $provider->getSettings(new UrlContext('a-id', 'fr')));
  }

  public function testResetBuildsTheContextsAgain(): void
  {
    $this->database(self::domain('a-id', 'www.a.test', isMaster: true, language: 'fr'));
    $provider = $this->provider();
    self::assertSame(['domain-a-id_fr'], self::keys($provider->getContexts()));

    $this->database(self::domain('a-id', 'www.a.test', isMaster: true, language: 'fr'), self::domain('b-id', 'www.b.test', isMaster: true, language: 'en'));
    $this->domainsManagement->reset();
    self::assertSame(['domain-a-id_fr'], self::keys($provider->getContexts()), 'Built once.');

    $provider->reset();
    self::assertSame(['domain-a-id_fr', 'domain-b-id_en'], self::keys($provider->getContexts()));
  }

  /**
   * @return array{TestDomain, TestDomain, TestDomain}
   */
  private function microbiotes(): array
  {
    $fr = self::domain('fr-id', 'www.microbiotes.test', isMaster: true, language: 'fr', name: 'La Revue des Microbiotes');
    $en = self::domain('en-id', 'en.microbiotes.test', language: 'en', master: $fr, isTranslate: true);
    $es = self::domain('es-id', 'es.microbiotes.test', language: 'es', master: $fr, isTranslate: true, keyname: 'spanish');
    $es->setScheme('http');
    $this->database($fr, $en, $es);

    return [$fr, $en, $es];
  }

  private function pileje(): void
  {
    $this->database(
      self::domain('a-id', 'www.pileje.test', isMaster: true, language: 'fr', name: 'PiLeJe'),
      self::domain('b-id', 'www.larena.test', isMaster: true, language: 'fr', name: 'Larena'),
      self::domain('c-id', 'www.phytoprevent.test', isMaster: true, language: 'fr', name: 'Phytoprevent'),
    );
  }

  /**
   * Enabled domain, as loaded from the database.
   *
   * @param TestDomain|null $master
   */
  private static function domain(
    string $id,
    string $host,
    bool $isMaster = false,
    ?string $language = null,
    ?TestDomain $master = null,
    bool $isTranslate = false,
    bool $isVirtual = false,
    string $env = 'prod',
    string $name = '',
    ?string $keyname = null,
  ): TestDomain {
    $domain = TestDomain::create($id, $host, $isMaster, $keyname);
    $domain->setName($name);
    $domain->setLanguage($language);
    $domain->setIsTranslate($isTranslate);
    $domain->setIsVirtual($isVirtual);
    $domain->setDomainEnv($env);
    if (null !== $master)
    {
      $domain->setMaster($master);
    }

    return $domain;
  }

  /**
   * @return DomainFilterMapping<object>
   */
  private static function domainFilter(bool $autoDomainId = false, bool $forAllDomainEnabled = false): DomainFilterMapping
  {
    $domainFilter = new DomainFilterMapping();
    $domainFilter->setAutoDomainId($autoDomainId);
    $domainFilter->setForAllDomainEnabled($forAllDomainEnabled);

    return $domainFilter;
  }

  private function filtered(?string $domainId): TestFilteredEntity
  {
    $object = new TestFilteredEntity();
    $object->setDomainId($domainId);

    return $object;
  }

  /**
   * An entity without #[DomainFilter].
   *
   * @return Entity<object>
   */
  private function unfiltered(): Entity
  {
    return new class extends Entity {
    };
  }

  /**
   * @param list<UrlContext> $contexts
   *
   * @return list<string>
   */
  private static function keys(array $contexts): array
  {
    return array_map(static fn (UrlContext $context): string => $context->getKey(), $contexts);
  }

  private function database(TestDomain ...$domains): void
  {
    $this->database = [];
    foreach ($domains as $domain)
    {
      $this->database[$domain->getDomain()] = $domain;
    }
  }

  private function request(string $host): void
  {
    $this->requestStack = new RequestStack();
    $this->requestStack->push(Request::create(sprintf('https://%s/', $host)));
  }

  /**
   * @param list<string>         $languages austral_seo.languages
   * @param array<string, mixed> $defaults  austral_seo.defaults
   */
  private function provider(string $env = 'prod', array $languages = ['fr'], array $defaults = []): DomainUrlContextProvider
  {
    $httpRequest = new HttpRequest(new HttpConfiguration(['env' => ['current' => $env]]));
    $httpRequest->setLanguage('fr');

    $entityManager = $this->createStub(DomainEntityManager::class);
    $entityManager->method('getClass')->willReturn(TestDomain::class);
    $entityManager->method('selectAllEnabledDomains')->willReturnCallback(fn (): array => $this->database);
    $this->domainsManagement = new DomainsManagement($entityManager, $this->requestStack, $httpRequest, new Debug());

    $mapping = $this->createStub(Mapping::class);
    $mapping->method('getEntityClassMapping')->willReturnCallback(fn (string $class): ?DomainFilterMapping => $this->mappings[$class] ?? null);

    $seoConfiguration = new SeoConfiguration(['languages' => $languages, 'defaults' => $defaults + ['index' => true, 'follow' => true]]);

    return new DomainUrlContextProvider(
      $this->domainsManagement,
      $mapping,
      $httpRequest,
      new SingleSiteUrlContextProvider($this->requestStack, $httpRequest, $seoConfiguration),
    );
  }
}
