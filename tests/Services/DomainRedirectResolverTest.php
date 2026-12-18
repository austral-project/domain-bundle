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

namespace Austral\DomainBundle\Tests\Services;

use Austral\DomainBundle\EntityManager\DomainEntityManager;
use Austral\DomainBundle\Services\DomainRedirect;
use Austral\DomainBundle\Services\DomainRedirectResolver;
use Austral\DomainBundle\Services\DomainsManagement;
use Austral\DomainBundle\Tests\Fixtures\TestDomain;
use Austral\HttpBundle\Configuration\HttpConfiguration;
use Austral\HttpBundle\Services\HttpRequest;
use Austral\ToolsBundle\Services\Debug;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;

final class DomainRedirectResolverTest extends TestCase
{
  /**
   * Enabled domains of the database, indexed by host like DomainRepository::selectAllEnabledDomains().
   *
   * @var array<string, TestDomain>
   */
  private array $database = [];

  private RequestStack $requestStack;

  protected function setUp(): void
  {
    $this->requestStack = new RequestStack();
  }

  public function testAKnownDomainIsServed(): void
  {
    $this->database(TestDomain::create('m-id', 'www.a.test', true), TestDomain::create('b-id', 'www.b.test'));

    self::assertNull($this->resolve('https://www.a.test/page'));
    self::assertNull($this->resolve('https://www.b.test/page'));
  }

  public function testAnUnknownHostIsRedirectedToTheMasterWithThePath(): void
  {
    $master = TestDomain::create('m-id', 'www.a.test', true);
    $master->setScheme('http');
    $this->database($master, TestDomain::create('b-id', 'www.b.test'));

    $redirect = $this->resolve('https://unknown.test/fr/page?utm=1');

    self::assertNotNull($redirect);
    self::assertFalse($redirect->isNotFound());
    self::assertSame('http://www.a.test/fr/page', $redirect->url);
    self::assertSame(301, $redirect->statusCode);
    // Without path, the root of the master, with its scheme (http here)
    self::assertSame('http://www.a.test/', $this->resolve('https://unknown.test/')?->url);
  }

  public function testADisabledDomainIsAnUnknownHost(): void
  {
    // Only the enabled domains are loaded: a disabled domain is not in the database of the test
    $this->database(TestDomain::create('m-id', 'www.a.test', true));

    self::assertSame('https://www.a.test/page', $this->resolve('https://disabled.a.test/page')?->url);
  }

  public function testSeveralMastersRedirectAnUnknownHostToTheFirstMaster(): void
  {
    $this->database(TestDomain::create('m-id', 'www.a.test', true), TestDomain::create('n-id', 'www.n.test', true));

    self::assertSame('https://www.a.test/page', $this->resolve('https://unknown.test/page')?->url);
  }

  public function testAnUnknownHostIsNotFoundWithSeveralDomainsAndNoMaster(): void
  {
    $this->database(TestDomain::create('a-id', 'www.a.test'), TestDomain::create('b-id', 'www.b.test'));

    $redirect = $this->resolve('https://unknown.test/page');

    self::assertNotNull($redirect);
    self::assertTrue($redirect->isNotFound());
    self::assertNull($redirect->url);
    self::assertSame(404, $redirect->statusCode);
    // The known domains are still served
    self::assertNull($this->resolve('https://www.b.test/page'));
  }

  public function testASingleDomainWithoutMasterIsServedOnEveryHost(): void
  {
    $this->database(TestDomain::create('a-id', 'www.a.test'));

    self::assertNull($this->resolve('https://unknown.test/page'));
  }

  public function testNothingIsDoneWithoutDomain(): void
  {
    self::assertNull($this->resolve('https://unknown.test/page'));
  }

  public function testTheVirtualDomainOfAnEnvironmentIsAKnownDomain(): void
  {
    $master = TestDomain::create('m-id', 'www.a.test', true);
    $preprod = TestDomain::create('p-id', 'preprod.a.test');
    $preprod->setIsVirtual(true);
    $preprod->setDomainEnv('preprod');
    $preprod->setMaster($master);
    $this->database($master, $preprod);

    self::assertNull($this->resolve('https://preprod.a.test/page'));
  }

  public function testALanguageDomainIsAKnownDomain(): void
  {
    $master = TestDomain::create('m-id', 'www.a.test', true);
    $english = TestDomain::create('en-id', 'en.a.test');
    $english->setIsTranslate(true);
    $english->setLanguage('en');
    $english->setMaster($master);
    $this->database($master, $english);

    self::assertNull($this->resolve('https://en.a.test/page'));
  }

  public function testADomainWithARedirectUrlIsRedirectedWithoutThePath(): void
  {
    $old = TestDomain::create('o-id', 'old.a.test');
    $old->setRedirectUrl('https://www.a.test/news/');
    $this->database(TestDomain::create('m-id', 'www.a.test', true), $old);

    $redirect = $this->resolve('https://old.a.test/page?utm=1');

    self::assertNotNull($redirect);
    self::assertSame('https://www.a.test/news', $redirect->url);
    self::assertSame(301, $redirect->statusCode);
  }

  public function testADomainWithARedirectUrlIsRedirectedWithThePath(): void
  {
    $old = TestDomain::create('o-id', 'old.a.test');
    $old->setRedirectUrl('https://www.a.test/');
    $old->setRedirectWithUri(true);
    $this->database(TestDomain::create('m-id', 'www.a.test', true), $old);

    self::assertSame('https://www.a.test/fr/page', $this->resolve('https://old.a.test/fr/page?utm=1')?->url);
    self::assertSame('https://www.a.test/', $this->resolve('https://old.a.test/')?->url);
  }

  public function testTheRedirectUrlOfAVirtualDomainIsFollowed(): void
  {
    $master = TestDomain::create('m-id', 'www.a.test', true);
    $alias = TestDomain::create('v-id', 'a.test');
    $alias->setIsVirtual(true);
    $alias->setMaster($master);
    $alias->setRedirectUrl('https://www.a.test');
    $alias->setRedirectWithUri(true);
    $this->database($master, $alias);

    self::assertSame('https://www.a.test/page', $this->resolve('https://a.test/page')?->url);
  }

  /**
   * @return iterable<string, array{string}>
   */
  public static function invalidRedirectUrls(): iterable
  {
    yield 'javascript' => ['javascript:alert(1)'];
    yield 'protocol relative' => ['//evil.test/'];
    yield 'relative' => ['/page'];
    yield 'ftp' => ['ftp://www.a.test/'];
    yield 'data' => ['data:text/html,test'];
    yield 'without host' => ['https:///page'];
    yield 'with a new line' => ["https://www.a.test/\r\nSet-Cookie: a=b"];
  }

  #[DataProvider('invalidRedirectUrls')]
  public function testARedirectUrlThatIsNotAnHttpUrlIsIgnored(string $redirectUrl): void
  {
    $old = TestDomain::create('o-id', 'old.a.test');
    $old->setRedirectUrl($redirectUrl);
    $old->setRedirectWithUri(true);
    $this->database(TestDomain::create('m-id', 'www.a.test', true), $old);

    self::assertNull($this->resolve('https://old.a.test/page'));
  }

  public function testTheSchemeOfTheRedirectUrlIsCaseInsensitive(): void
  {
    $old = TestDomain::create('o-id', 'old.a.test');
    $old->setRedirectUrl('HTTPS://www.a.test');
    $this->database(TestDomain::create('m-id', 'www.a.test', true), $old);

    self::assertSame('HTTPS://www.a.test', $this->resolve('https://old.a.test/page')?->url);
  }

  public function testTheHostOfTheRequestIsNeverUsedForTheTarget(): void
  {
    $this->database(TestDomain::create('m-id', 'www.a.test', true));
    $request = Request::create('https://unknown.test/page');
    $request->headers->set('X-Forwarded-Host', 'evil.test');

    self::assertSame('https://www.a.test/page', $this->resolver()->resolve($request)?->url);
  }

  public function testTheRequestGivenIsUsedNotTheMainRequest(): void
  {
    $this->database(TestDomain::create('m-id', 'www.a.test', true));
    $this->requestStack->push(Request::create('https://www.a.test/'));

    self::assertSame('https://www.a.test/page', $this->resolve('https://unknown.test/page')?->url);
  }

  private function resolve(string $uri): ?DomainRedirect
  {
    return $this->resolver()->resolve(Request::create($uri));
  }

  private function database(TestDomain ...$domains): void
  {
    $this->database = [];
    foreach ($domains as $domain)
    {
      $this->database[$domain->getDomain()] = $domain;
    }
  }

  /**
   * @return DomainRedirectResolver<object>
   */
  private function resolver(): DomainRedirectResolver
  {
    $entityManager = $this->createStub(DomainEntityManager::class);
    $entityManager->method('getClass')->willReturn(TestDomain::class);
    $entityManager->method('selectAllEnabledDomains')->willReturnCallback(fn (): array => $this->database);

    $httpRequest = new HttpRequest(new HttpConfiguration());
    $httpRequest->setLanguage('fr');
    $management = new DomainsManagement($entityManager, $this->requestStack, $httpRequest, new Debug());

    return new DomainRedirectResolver($management);
  }
}
