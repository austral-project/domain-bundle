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

use Austral\DomainBundle\Bridge\Admin\DashboardListener;
use Austral\DomainBundle\Bridge\Admin\UnattachedAdmin;
use Austral\DomainBundle\Event\DomainReassignEvent;
use Austral\DomainBundle\Services\DomainReassignment;
use Austral\DomainBundle\Services\DomainsManagement;
use Austral\DomainBundle\Tests\Fixtures\Admin\Entity\Article;
use Austral\DomainBundle\Tests\Fixtures\Admin\Entity\Group;
use Austral\DomainBundle\Tests\Fixtures\Admin\Entity\MultiDomainArticle;
use Austral\DomainBundle\Tests\Fixtures\Admin\Entity\Role;
use Austral\DomainBundle\Tests\Fixtures\Admin\Entity\User;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\HttpFoundation\Session\FlashBagAwareSessionInterface;

/**
 * The page module domain/unattached (child of the module of the domains): the list of the elements to attach (GET),
 * their reassignment (POST + CSRF token of the admin), its roles (ROLE_DOMAIN_UNATTACHED, _REASSIGN), and the alert of
 * the dashboard.
 */
#[CoversClass(UnattachedAdmin::class)]
#[CoversClass(DashboardListener::class)]
final class UnattachedAdminTest extends AdminWebTestCase
{
  private const string URL = '/austral-admin/domain/unattached';

  private const string URL_REASSIGN = '/austral-admin/domain/unattached/reassign';

  private const string DELETED = 'deleted-domain';

  public function testTheElementsToAttachAreListedByType(): void
  {
    $main = $this->domain('Main site', 'main');
    $other = $this->domain('Other site', 'other', true, false, 1);
    $deleted = $this->article('Article of a deleted domain', self::DELETED);
    $withoutDomain = $this->articleWithoutDomain('Article of 3.1');
    $this->article('Article of the main site', $main->getId());
    $shared = $this->multiDomainArticle('Shared article', [$main->getId(), 'deleted-too']);
    $this->login('root');

    $crawler = $this->client->request('GET', self::URL);

    self::assertResponseIsSuccessful();
    $articles = $crawler->filter('[data-domain-unattached="'.$this->key(Article::class).'"]');
    self::assertCount(1, $articles);
    self::assertCount(2, $articles->filter('[data-domain-unattached-item]'));
    self::assertCount(1, $articles->filter("[data-domain-unattached-item=\"{$deleted->getId()}\"]"));
    self::assertStringNotContainsString('Article of the main site', $crawler->filter('main')->text());
    self::assertStringContainsString('Article of 3.1', $articles->text());
    // An element without domain is edited in the variant of the master domain, an unknown domain is listed by none
    self::assertCount(1, $articles->filter("[data-domain-unattached-item=\"{$withoutDomain}\"] a[href=\"/austral-admin/articles/main/{$withoutDomain}/edit\"]"));
    self::assertCount(0, $articles->filter("[data-domain-unattached-item=\"{$deleted->getId()}\"] a"));

    $form = $articles->filter('form.austral-domain-unattached-form');
    self::assertCount(1, $form);
    self::assertSame(self::URL_REASSIGN, $form->attr('action'));
    self::assertSame('post', strtolower((string) $form->attr('method')));
    self::assertNotNull($form->attr('data-confirm'), 'Confirmed by the modal of the layout.');
    self::assertCount(1, $form->filter('input[type="hidden"][name="_token"]'));
    self::assertCount(2, $form->filter('input[type="checkbox"][name="items[]"]'));
    self::assertCount(0, $form->filter('select[name="mode"]'), 'One domain: no action to choose.');
    $targets = array_values(array_filter($form->filter('select[name="domain"] option')->each(static fn ($option): string => (string) $option->attr('value'))));
    self::assertSame([$main->getId(), $other->getId(), DomainsManagement::DOMAIN_ID_FOR_ALL_DOMAINS], $targets);

    $several = $crawler->filter('[data-domain-unattached="'.$this->key(MultiDomainArticle::class).'"]');
    self::assertCount(1, $several->filter("[data-domain-unattached-item=\"{$shared->getId()}\"]"));
    self::assertCount(1, $several->filter('select[name="mode"]'), 'Several domains: replace or remove.');
    self::assertStringContainsString('deleted-too', $several->text());
  }

  public function testWithoutElementTheListSaysSo(): void
  {
    $this->domain('Main site', 'main');
    $this->login('root');

    $crawler = $this->client->request('GET', self::URL);

    self::assertResponseIsSuccessful();
    self::assertCount(0, $crawler->filter('[data-domain-unattached]'));
    self::assertCount(0, $crawler->filter('form.austral-domain-unattached-form'));
  }

  public function testTheElementsChosenAreReattached(): void
  {
    $this->domain('Main site', 'main');
    $other = $this->domain('Other site', 'other', true, false, 1);
    $deleted = $this->article('Article of a deleted domain', self::DELETED);
    $withoutDomain = $this->articleWithoutDomain('Article of 3.1');
    $kept = $this->article('Article not chosen', self::DELETED);
    $this->login('root');

    $this->reassign([
      UnattachedAdmin::FIELD_GROUP => $this->key(Article::class),
      UnattachedAdmin::FIELD_DOMAIN => $other->getId(),
      UnattachedAdmin::FIELD_ITEMS => [$deleted->getId(), $withoutDomain],
    ]);

    self::assertResponseRedirects(self::URL);
    $flashes = $this->flashes();
    self::assertCount(1, $flashes['success'] ?? []);
    self::assertStringContainsString('Other site', $flashes['success'][0]);
    self::assertSame($other->getId(), $this->domainIdOf($deleted->getId()));
    self::assertSame($other->getId(), $this->domainIdOf($withoutDomain));
    self::assertSame(self::DELETED, $this->domainIdOf($kept->getId()));
  }

  public function testTheNoticesOfTheListenersAreShown(): void
  {
    $main = $this->domain('Main site', 'main');
    $deleted = $this->article('Article of a deleted domain', self::DELETED);
    $this->dispatcher()->addListener(DomainReassignEvent::NAME, static function (DomainReassignEvent $event): void {
      $event->notify('Key renamed');
    });
    $this->login('root');

    $this->reassign([
      UnattachedAdmin::FIELD_GROUP => $this->key(Article::class),
      UnattachedAdmin::FIELD_DOMAIN => $main->getId(),
      UnattachedAdmin::FIELD_ITEMS => [$deleted->getId()],
    ]);

    self::assertResponseRedirects(self::URL);
    self::assertSame(['Key renamed'], $this->flashes()['info'] ?? []);
    self::assertSame($main->getId(), $this->domainIdOf($deleted->getId()));
  }

  public function testTheUnknownDomainsOfAnEntityOfSeveralDomainsAreRemoved(): void
  {
    $main = $this->domain('Main site', 'main');
    $this->domain('Other site', 'other', true, false, 1);
    $shared = $this->multiDomainArticle('Shared article', [$main->getId(), self::DELETED]);
    $this->login('root');

    $this->reassign([
      UnattachedAdmin::FIELD_GROUP => $this->key(MultiDomainArticle::class),
      UnattachedAdmin::FIELD_MODE => DomainReassignEvent::MODE_REMOVE,
      UnattachedAdmin::FIELD_ITEMS => [$shared->getId()],
    ]);

    self::assertResponseRedirects(self::URL);
    self::assertCount(1, $this->flashes()['success'] ?? []);
    self::assertSame([$main->getId()], $this->domainIdsOf($shared->getId()));
  }

  public function testARefusalSavesNothingAndIsShown(): void
  {
    $this->domain('Main site', 'main');
    $this->domain('Other site', 'other', true, false, 1);
    $shared = $this->multiDomainArticle('Shared article', [self::DELETED]);
    $this->login('root');

    $this->reassign([
      UnattachedAdmin::FIELD_GROUP => $this->key(MultiDomainArticle::class),
      UnattachedAdmin::FIELD_MODE => DomainReassignEvent::MODE_REMOVE,
      UnattachedAdmin::FIELD_ITEMS => [$shared->getId()],
    ]);

    self::assertResponseRedirects(self::URL);
    $errors = $this->flashes()['error'] ?? [];
    self::assertSame('domain_unattached.flash.refused', $errors[0] ?? null);
    self::assertCount(2, $errors, 'The message, then the reason.');
    self::assertStringContainsString('Shared article', $errors[1]);
    self::assertArrayNotHasKey('success', $this->flashes());
    self::assertSame([self::DELETED], $this->domainIdsOf($shared->getId()));
  }

  /**
   * @return iterable<string, array{array<string, mixed>, string}>
   */
  public static function wrongChoices(): iterable
  {
    yield 'no element' => [[UnattachedAdmin::FIELD_DOMAIN => 'main', UnattachedAdmin::FIELD_ITEMS => []], 'domain_unattached.flash.empty'];
    yield 'a domain that is not a target' => [[UnattachedAdmin::FIELD_DOMAIN => self::DELETED], 'domain_unattached.flash.invalid'];
    yield 'no domain' => [[UnattachedAdmin::FIELD_DOMAIN => null], 'domain_unattached.flash.no_domain'];
    yield 'an empty domain' => [[UnattachedAdmin::FIELD_DOMAIN => ''], 'domain_unattached.flash.no_domain'];
    yield 'an unknown type' => [[UnattachedAdmin::FIELD_GROUP => 'unknown'], 'domain_unattached.flash.invalid'];
    yield 'an unknown mode' => [[UnattachedAdmin::FIELD_MODE => 'move'], 'domain_unattached.flash.invalid'];
    yield 'remove for an entity of one domain' => [[UnattachedAdmin::FIELD_MODE => DomainReassignEvent::MODE_REMOVE], 'domain_unattached.flash.invalid'];
    yield 'an element attached to a domain' => [[UnattachedAdmin::FIELD_ITEMS => ['attached']], 'domain_unattached.flash.none'];
  }

  /**
   * A wrong choice: nothing is changed, an error message, back to the list.
   *
   * @param array<string, mixed> $fields
   */
  #[DataProvider('wrongChoices')]
  public function testAWrongChoiceChangesNothing(array $fields, string $message): void
  {
    $main = $this->domain('Main site', 'main');
    $deleted = $this->article('Article of a deleted domain', self::DELETED);
    $attached = $this->article('Article of the main site', $main->getId());
    $this->login('root');
    $values = [
      UnattachedAdmin::FIELD_GROUP => $this->key(Article::class),
      UnattachedAdmin::FIELD_DOMAIN => $main->getId(),
      UnattachedAdmin::FIELD_ITEMS => [$deleted->getId()],
    ];
    foreach ($fields as $name => $value)
    {
      $values[$name] = match (true)
      {
        'main' === $value => $main->getId(),
        ['attached'] === $value => [$attached->getId()],
        default => $value,
      };
    }

    $this->reassign(array_filter($values, static fn (mixed $value): bool => null !== $value));

    self::assertResponseRedirects(self::URL);
    self::assertSame([$message], $this->flashes()['error'] ?? []);
    self::assertSame(self::DELETED, $this->domainIdOf($deleted->getId()));
  }

  public function testTheReassignmentIsAPost(): void
  {
    $this->login('root');

    $this->client->request('GET', self::URL_REASSIGN);

    self::assertResponseStatusCodeSame(405);
    self::assertResponseHeaderSame('Allow', 'POST');
  }

  public function testAnInvalidCsrfTokenIsRefused(): void
  {
    $main = $this->domain('Main site', 'main');
    $deleted = $this->article('Article of a deleted domain', self::DELETED);
    $this->login('root');

    $this->client->request('POST', self::URL_REASSIGN, [
      '_token' => 'invalid',
      UnattachedAdmin::FIELD_GROUP => $this->key(Article::class),
      UnattachedAdmin::FIELD_DOMAIN => $main->getId(),
      UnattachedAdmin::FIELD_ITEMS => [$deleted->getId()],
    ]);
    self::assertResponseStatusCodeSame(403);

    $this->client->request('POST', self::URL_REASSIGN, [
      UnattachedAdmin::FIELD_GROUP => $this->key(Article::class),
      UnattachedAdmin::FIELD_DOMAIN => $main->getId(),
      UnattachedAdmin::FIELD_ITEMS => [$deleted->getId()],
    ]);
    self::assertResponseStatusCodeSame(403, 'Without token.');
    self::assertSame(self::DELETED, $this->domainIdOf($deleted->getId()));
  }

  public function testWithoutTheRoleOfTheModuleThePageIsForbidden(): void
  {
    $this->domain('Main site', 'main');
    $this->grant('admin', ['ROLE_DOMAIN']);
    $this->login('admin');

    $this->client->request('GET', self::URL);
    self::assertResponseStatusCodeSame(403);
  }

  /**
   * ROLE_DOMAIN_UNATTACHED: the list without form; the reassignment needs ROLE_DOMAIN_UNATTACHED_REASSIGN.
   */
  public function testTheReassignmentHasItsOwnRole(): void
  {
    $main = $this->domain('Main site', 'main');
    $deleted = $this->article('Article of a deleted domain', self::DELETED);
    // ROLE_ARTICLES: LIST on the module of the articles, the type is shown (UnattachedAccess)
    $this->grant('admin', ['ROLE_DOMAIN_UNATTACHED', 'ROLE_ARTICLES', 'ROLE_ARTICLES_EDIT']);
    $this->login('admin');

    $crawler = $this->client->request('GET', self::URL);
    self::assertResponseIsSuccessful();
    self::assertCount(1, $crawler->filter("[data-domain-unattached-item=\"{$deleted->getId()}\"]"));
    self::assertCount(0, $crawler->filter('form.austral-domain-unattached-form'));
    self::assertCount(0, $crawler->filter('input[name="items[]"]'));

    $this->reassign([
      UnattachedAdmin::FIELD_GROUP => $this->key(Article::class),
      UnattachedAdmin::FIELD_DOMAIN => $main->getId(),
      UnattachedAdmin::FIELD_ITEMS => [$deleted->getId()],
    ]);
    self::assertResponseStatusCodeSame(403);
    self::assertSame(self::DELETED, $this->domainIdOf($deleted->getId()));
  }

  public function testWithTheRoleOfTheReassignmentTheElementsAreReattached(): void
  {
    $main = $this->domain('Main site', 'main');
    $deleted = $this->article('Article of a deleted domain', self::DELETED);
    // LIST and EDIT on the module of the articles (UnattachedAccess), besides the roles of the page
    $this->grant('admin', ['ROLE_DOMAIN_UNATTACHED', 'ROLE_DOMAIN_UNATTACHED_REASSIGN', 'ROLE_ARTICLES', 'ROLE_ARTICLES_EDIT']);
    $this->login('admin');

    $crawler = $this->client->request('GET', self::URL);
    self::assertCount(1, $crawler->filter('form.austral-domain-unattached-form'));
    // No link to edit: an unknown domain is listed by no variant
    self::assertCount(0, $crawler->filter('[data-domain-unattached-item] a'));

    $this->reassign([
      UnattachedAdmin::FIELD_GROUP => $this->key(Article::class),
      UnattachedAdmin::FIELD_DOMAIN => $main->getId(),
      UnattachedAdmin::FIELD_ITEMS => [$deleted->getId()],
    ]);
    self::assertResponseRedirects(self::URL);
    self::assertSame($main->getId(), $this->domainIdOf($deleted->getId()));
  }

  /**
   * The alert of the dashboard: a text without number and the link, for the users who can open the module only, when
   * there is an element to attach.
   */
  public function testTheDashboardAlertsWhenElementsAreNotAttached(): void
  {
    $this->domain('Main site', 'main');
    $this->login('root');

    $crawler = $this->client->request('GET', '/austral-admin/');
    self::assertResponseIsSuccessful();
    self::assertCount(0, $crawler->filter('.austral-admin-dashboard-block--'.DashboardListener::BLOCK_UNATTACHED), 'Nothing to attach: no block.');

    $this->article('Article of a deleted domain', self::DELETED);
    $this->article('Other article of a deleted domain', 'deleted-too');
    $crawler = $this->client->request('GET', '/austral-admin/');
    $block = $crawler->filter('.austral-admin-dashboard-block--'.DashboardListener::BLOCK_UNATTACHED);
    self::assertCount(1, $block);
    self::assertStringContainsString('Elements are not attached to a domain.', $block->text());
    self::assertStringNotContainsString('2', $block->text(), 'No number: exists() stops at the first element.');
    self::assertCount(1, $block->filter('a[href="'.self::URL.'"]'));
  }

  public function testTheDashboardAlertIsForTheUsersWhoCanOpenTheModule(): void
  {
    $this->domain('Main site', 'main');
    $this->article('Article of a deleted domain', self::DELETED);
    $this->grant('admin', ['ROLE_DOMAIN']);
    $this->login('admin');

    $crawler = $this->client->request('GET', '/austral-admin/');
    self::assertResponseIsSuccessful();
    self::assertCount(0, $crawler->filter('.austral-admin-dashboard-block--'.DashboardListener::BLOCK_UNATTACHED));

    // The roles of the user changed: logged in again (a token whose roles changed is logged out)
    $this->grant('admin', ['ROLE_DOMAIN_UNATTACHED']);
    $this->login('admin');
    $crawler = $this->client->request('GET', '/austral-admin/');
    self::assertCount(0, $crawler->filter('.austral-admin-dashboard-block--'.DashboardListener::BLOCK_UNATTACHED), 'No right on the articles: nothing to show.');

    $this->grant('admin', ['ROLE_ARTICLES']);
    $this->login('admin');
    $crawler = $this->client->request('GET', '/austral-admin/');
    self::assertCount(1, $crawler->filter('.austral-admin-dashboard-block--'.DashboardListener::BLOCK_UNATTACHED));
  }

  /**
   * An entity without admin module (the articles of several domains): for ROLE_ROOT only, on the dashboard too.
   */
  public function testATypeWithoutModuleIsForRootOnly(): void
  {
    $main = $this->domain('Main site', 'main');
    $shared = $this->multiDomainArticle('Shared article', [$main->getId(), self::DELETED]);
    $this->grant('admin', ['ROLE_DOMAIN_UNATTACHED', 'ROLE_DOMAIN_UNATTACHED_REASSIGN', 'ROLE_ARTICLES', 'ROLE_ARTICLES_EDIT']);
    $this->login('admin');

    $crawler = $this->client->request('GET', self::URL);
    self::assertResponseIsSuccessful();
    self::assertCount(0, $crawler->filter('[data-domain-unattached="'.$this->key(MultiDomainArticle::class).'"]'));
    $crawler = $this->client->request('GET', '/austral-admin/');
    self::assertCount(0, $crawler->filter('.austral-admin-dashboard-block--'.DashboardListener::BLOCK_UNATTACHED));

    // Checked on the server: a POST is refused, nothing is changed
    $this->reassign([
      UnattachedAdmin::FIELD_GROUP => $this->key(MultiDomainArticle::class),
      UnattachedAdmin::FIELD_MODE => DomainReassignEvent::MODE_REMOVE,
      UnattachedAdmin::FIELD_ITEMS => [$shared->getId()],
    ]);
    self::assertResponseRedirects(self::URL);
    self::assertSame(['domain_unattached.flash.invalid'], $this->flashes()['error'] ?? []);
    self::assertSame([$main->getId(), self::DELETED], $this->domainIdsOf($shared->getId()));

    $this->login('root');
    $crawler = $this->client->request('GET', self::URL);
    self::assertCount(1, $crawler->filter('[data-domain-unattached="'.$this->key(MultiDomainArticle::class).'"]'));
    $crawler = $this->client->request('GET', '/austral-admin/');
    self::assertCount(1, $crawler->filter('.austral-admin-dashboard-block--'.DashboardListener::BLOCK_UNATTACHED));
  }

  /**
   * Without LIST on a module of the type, its elements are not shown, even with the roles of the page.
   */
  public function testATypeIsShownWithTheRightToListIt(): void
  {
    $this->domain('Main site', 'main');
    $deleted = $this->article('Article of a deleted domain', self::DELETED);
    $this->grant('admin', ['ROLE_DOMAIN_UNATTACHED', 'ROLE_DOMAIN_UNATTACHED_REASSIGN']);
    $this->login('admin');

    $crawler = $this->client->request('GET', self::URL);

    self::assertResponseIsSuccessful();
    self::assertCount(0, $crawler->filter('[data-domain-unattached]'));
    self::assertCount(0, $crawler->filter("[data-domain-unattached-item=\"{$deleted->getId()}\"]"));
  }

  /**
   * LIST without EDIT on the module of the type: the elements are shown without form, a POST is refused on the
   * server (flash "invalid"), nothing is changed.
   */
  public function testWithoutTheRightToEditTheTypeTheReassignmentIsRefused(): void
  {
    $main = $this->domain('Main site', 'main');
    $deleted = $this->article('Article of a deleted domain', self::DELETED);
    $this->grant('admin', ['ROLE_DOMAIN_UNATTACHED', 'ROLE_DOMAIN_UNATTACHED_REASSIGN', 'ROLE_ARTICLES']);
    $this->login('admin');

    $crawler = $this->client->request('GET', self::URL);
    self::assertCount(1, $crawler->filter("[data-domain-unattached-item=\"{$deleted->getId()}\"]"));
    self::assertCount(0, $crawler->filter('form.austral-domain-unattached-form'));

    $this->reassign([
      UnattachedAdmin::FIELD_GROUP => $this->key(Article::class),
      UnattachedAdmin::FIELD_DOMAIN => $main->getId(),
      UnattachedAdmin::FIELD_ITEMS => [$deleted->getId()],
    ]);

    self::assertResponseRedirects(self::URL);
    self::assertSame(['domain_unattached.flash.invalid'], $this->flashes()['error'] ?? []);
    self::assertSame(self::DELETED, $this->domainIdOf($deleted->getId()));
  }

  /**
   * More than DomainReassignment::MAX_IDS elements: refused before the reassignment (flash "too_many").
   */
  public function testTooManyElementsAreRefused(): void
  {
    $main = $this->domain('Main site', 'main');
    $deleted = $this->article('Article of a deleted domain', self::DELETED);
    $ids = [$deleted->getId()];
    for ($index = 0; $index < DomainReassignment::MAX_IDS; ++$index)
    {
      $ids[] = "unknown-{$index}";
    }
    $this->login('root');

    $this->reassign([
      UnattachedAdmin::FIELD_GROUP => $this->key(Article::class),
      UnattachedAdmin::FIELD_DOMAIN => $main->getId(),
      UnattachedAdmin::FIELD_ITEMS => $ids,
    ]);

    self::assertResponseRedirects(self::URL);
    $errors = $this->flashes()['error'] ?? [];
    self::assertCount(1, $errors);
    self::assertStringContainsString((string) DomainReassignment::MAX_IDS, $errors[0]);
    self::assertSame(self::DELETED, $this->domainIdOf($deleted->getId()));
  }

  /**
   * DomainReassignment::LIST_LIMIT elements at most by type, then "And N other elements".
   */
  public function testTheListOfATypeIsLimited(): void
  {
    $this->domain('Main site', 'main');
    for ($index = 0; $index <= DomainReassignment::LIST_LIMIT; ++$index)
    {
      $this->doctrine()->persist(new Article("Article {$index}", self::DELETED));
    }
    $this->doctrine()->flush();
    $this->login('root');

    $crawler = $this->client->request('GET', self::URL);

    self::assertResponseIsSuccessful();
    $articles = $crawler->filter('[data-domain-unattached="'.$this->key(Article::class).'"]');
    self::assertCount(DomainReassignment::LIST_LIMIT, $articles->filter('[data-domain-unattached-item]'));
    self::assertStringContainsString('And 1 other element', $articles->text());
  }

  /**
   * The confirmation of the modal: its own text for the entities of several domains.
   */
  public function testTheConfirmationOfACardOfSeveralDomains(): void
  {
    $main = $this->domain('Main site', 'main');
    $this->domain('Other site', 'other', true, false, 1);
    $this->article('Article of a deleted domain', self::DELETED);
    $this->multiDomainArticle('Shared article', [$main->getId(), self::DELETED]);
    $this->login('root');

    $crawler = $this->client->request('GET', self::URL);

    $one = $crawler->filter('[data-domain-unattached="'.$this->key(Article::class).'"] form.austral-domain-unattached-form');
    $several = $crawler->filter('[data-domain-unattached="'.$this->key(MultiDomainArticle::class).'"] form.austral-domain-unattached-form');
    self::assertSame('Change the domain of the elements chosen and of their sub-elements?', $one->attr('data-confirm'));
    self::assertSame('Apply the action chosen to the deleted domains of the elements chosen?', $several->attr('data-confirm'));
  }

  /**
   * A failure while reading the elements (here: the table of the articles is dropped) gives no block, the dashboard
   * is shown (the error is logged).
   */
  public function testAFailureOfTheDashboardGivesNoBlock(): void
  {
    $this->domain('Main site', 'main');
    $this->article('Article of a deleted domain', self::DELETED);
    $this->login('root');
    $this->doctrine()->getConnection()->executeStatement('DROP TABLE test_article');

    $crawler = $this->client->request('GET', '/austral-admin/');

    self::assertResponseIsSuccessful();
    self::assertCount(0, $crawler->filter('.austral-admin-dashboard-block--'.DashboardListener::BLOCK_UNATTACHED));
  }

  /**
   * POST of the form with the CSRF token of the admin.
   *
   * @param array<string, mixed> $values
   */
  private function reassign(array $values): void
  {
    $values['_token'] = $this->csrfToken();
    $this->client->request('POST', self::URL_REASSIGN, $values);
  }

  /**
   * The flash messages of the last request, by type.
   *
   * @return array<string, list<string>>
   */
  private function flashes(): array
  {
    $session = $this->client->getRequest()->getSession();
    self::assertInstanceOf(FlashBagAwareSessionInterface::class, $session);
    $flashes = [];
    foreach ($session->getFlashBag()->peekAll() as $type => $messages)
    {
      $flashes[(string) $type] = array_values(array_map(static fn (mixed $message): string => \is_string($message) ? $message : '', \is_array($messages) ? $messages : []));
    }

    return $flashes;
  }

  /**
   * @return DomainReassignment<object>
   */
  private function reassignment(): DomainReassignment
  {
    $reassignment = static::getContainer()->get(DomainReassignment::class);
    self::assertInstanceOf(DomainReassignment::class, $reassignment);

    return $reassignment;
  }

  private function dispatcher(): EventDispatcherInterface
  {
    $dispatcher = static::getContainer()->get('event_dispatcher');
    self::assertInstanceOf(EventDispatcherInterface::class, $dispatcher);

    return $dispatcher;
  }

  /**
   * @param class-string $class
   */
  private function key(string $class): string
  {
    $key = array_search($class, $this->reassignment()->classes(), true);
    self::assertIsString($key);

    return $key;
  }

  /**
   * An article without domain (NULL, saved by 3.1), written by a query (a new article is attached when it is flushed).
   */
  private function articleWithoutDomain(string $title): string
  {
    $article = $this->article($title, self::DELETED);
    $this->doctrine()->getConnection()->update('test_article', ['domain_id' => null], ['id' => $article->getId()]);
    $this->doctrine()->clear();

    return $article->getId();
  }

  /**
   * @param list<string> $domainIds
   */
  private function multiDomainArticle(string $title, array $domainIds): MultiDomainArticle
  {
    $article = new MultiDomainArticle($title, $domainIds);
    $this->doctrine()->persist($article);
    $this->doctrine()->flush();

    return $article;
  }

  private function domainIdOf(string $id): ?string
  {
    $this->doctrine()->clear();
    $article = $this->doctrine()->find(Article::class, $id);
    self::assertInstanceOf(Article::class, $article);

    return $article->getDomainId();
  }

  /**
   * @return list<string>
   */
  private function domainIdsOf(string $id): array
  {
    $this->doctrine()->clear();
    $article = $this->doctrine()->find(MultiDomainArticle::class, $id);
    self::assertInstanceOf(MultiDomainArticle::class, $article);

    return $article->getDomainIds();
  }

  /**
   * Gives roles to a user (a group by call).
   *
   * @param list<string> $roles
   */
  private function grant(string $username, array $roles): void
  {
    $user = $this->doctrine()->getRepository(User::class)->findOneBy(['username' => $username]);
    self::assertInstanceOf(User::class, $user);
    $group = new Group();
    $group->setName(implode(' ', $roles))->setKeyname(strtolower(str_replace('_', '-', implode('-', $roles))));
    foreach ($roles as $name)
    {
      $role = $this->doctrine()->getRepository(Role::class)->findOneBy(['role' => $name]) ?? new Role();
      $role->setRole($name)->setName($name);
      $this->doctrine()->persist($role);
      $group->addRole($role);
    }
    $this->doctrine()->persist($group);
    $user->addGroup($group);
    $this->doctrine()->flush();
  }
}
