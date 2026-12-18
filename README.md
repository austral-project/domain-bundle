# Austral Domain Bundle

[![Version](https://img.shields.io/packagist/v/austral/domain-bundle?label=version)](https://packagist.org/packages/austral/domain-bundle)
[![CI](https://github.com/austral-project/domain-bundle/actions/workflows/ci.yml/badge.svg?branch=4.x)](https://github.com/austral-project/domain-bundle/actions/workflows/ci.yml)
[![PHP](https://img.shields.io/packagist/dependency-v/austral/domain-bundle/php?version=4.x-dev)](https://packagist.org/packages/austral/domain-bundle)
[![Symfony](https://img.shields.io/badge/symfony-7.4-black)](https://symfony.com/releases/7.4)
[![License](https://img.shields.io/github/license/austral-project/domain-bundle)](LICENSE)

Multi-domain management for Austral: the domains of the site, the domain of the current request, and the entities filtered by domain.

> This bundle is part of [Austral](https://github.com/austral-project), a modular back office and CMS for Symfony.

## Requirements

- PHP 8.4 or higher
- Symfony 7.4
- Doctrine ORM 3
- [austral/cache-bundle](https://github.com/austral-project/cache-bundle) 4.x, which keeps the domains in cache

Optional: [austral/admin-bundle](https://github.com/austral-project/admin-bundle) 4 (module of the domains, lists by
domain) and [austral/seo-bundle](https://github.com/austral-project/seo-bundle) 4 (a URL by site and language, see
[URL contexts](#url-contexts-seo-bundle)).

## Installation

```bash
composer require austral/domain-bundle
```

With the [Austral recipes](https://github.com/austral-project/recipes), Flex registers the bundle, copies
`config/packages/austral_domain.yaml` and the entity `src/Entity/Austral/DomainBundle/Domain.php`, then displays the
next steps (database schema, `austral:domain:migrate`).

If you do not use Symfony Flex, register the bundle and cache-bundle in `config/bundles.php`:

```php
return [
    // ...
    Austral\CacheBundle\AustralCacheBundle::class => ['all' => true],
    Austral\DomainBundle\AustralDomainBundle::class => ['all' => true],
];
```

Without Flex, create the domain entity of the application from the skeleton `src/Skeleton/Entity/Domain.php` (`App\Entity\Austral\DomainBundle\Domain`, table `austral_http_domain`), then update the database schema.

## Configuration

```yaml
# config/packages/austral_domain.yaml
austral_domain:
  cache: true   # keep the enabled domains in the Doctrine result cache of cache-bundle
```

The cache of the domains also needs `austral_cache.enabled` (see cache-bundle).

## Usage

### Domains and current domain

`DomainsManagement` (`austral.domain.management`) loads the enabled domains on first use. On each main request, the current domain is detected from the host, before the router. A virtual domain (an alias of a domain) resolves to its master domain. When no domain of the database is the master, a virtual master domain is created.

```php
use Austral\DomainBundle\Services\DomainsManagement;

final class Menu
{
  public function __construct(private DomainsManagement $domainsManagement)
  {
  }

  public function build(string $domainId): void
  {
    $current = $this->domainsManagement->getCurrentDomain();            // null on an unknown host, unless the master is virtual
    $master = $this->domainsManagement->getDomainMaster();
    $shop = $this->domainsManagement->getDomainById('shop');            // by id or keyname, null if unknown
    $domain = $this->domainsManagement->getDomainByIdOrMaster($domainId); // the master domain if unknown
    $id = $this->domainsManagement->resolveDomainId('current');         // id of an id, keyname, "master" or "current"
    $isMultiDomain = $this->domainsManagement->isMultiDomain();         // more than one master domain
  }
}
```

In a command, there is no request: set the domain to process with `setCurrentDomain()`.

**Several master domains.** A site is a master domain: with several master domains, there are several sites. The first
enabled domain `isMaster` by position is the main master domain: the one of `getDomainMaster()` and of the id `master`,
and the one of the entities without domain (`domainId` `NULL`, saved by 3.1 before the domains). On a site with several
master domains, attach these entities to their site in the admin, see [Unattached elements](#unattached-elements).

**Filter domain.** `withFilterDomainId()` runs a callback with another filter domain, then puts the filter domain back
as it was (its value, and whether it was set by `setFilterDomainId()`), also when the callback throws:

```php
$domainsManagement->withFilterDomainId($domainId, function () use ($entityManager): void {
  $entityManager->flush(); // DomainAttachment attaches the new entities without domain to $domainId
});
```

### Redirections of the domains

`DomainRedirectResolver` (`austral.domain.redirect_resolver`) tells whether a request must be redirected because of its
host. It does nothing by itself: the bundle that serves the pages (website-bundle) calls it on its own requests.

| Host of the request | Answer |
|---------------------|--------|
| Enabled domain (also a virtual domain or a language domain) without redirect url | `null`: the request is served |
| Domain with a redirect url | 301 to the redirect url (without its trailing `/`), followed by the path of the request when `redirectWithUri` is set |
| Unknown host, with a master domain | 301 to `scheme://host` of the master domain, followed by the path of the request |
| Unknown host, several domains and no master domain | 404 |
| Unknown host, one domain or none, and no master domain | `null` |

The target comes from the domains of the database, never from the host of the request. The path is
`Request::getPathInfo()` (the query string is not kept). A redirect url that is not an absolute `http` or `https` URL
is ignored.

```php
use Austral\DomainBundle\Services\DomainRedirectResolver;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

if ($redirect = $this->domainRedirectResolver->resolve($request))
{
  if ($redirect->isNotFound())
  {
    throw new NotFoundHttpException(sprintf('Domain "%s" not found.', $request->getHost()));
  }
  $event->setResponse(new RedirectResponse($redirect->url, $redirect->statusCode));
}
```

### Entities filtered by domain

```php
use Austral\Contracts\Domain\FilterByDomainInterface;
use Austral\DomainBundle\Attribute\DomainFilter;
use Austral\DomainBundle\Entity\Traits\FilterByDomainTrait;

#[DomainFilter(autoDomainId: true)]
class Page extends Entity implements FilterByDomainInterface
{
  use FilterByDomainTrait;
}
```

| Option | Default | Effect |
|--------|---------|--------|
| `autoDomainId` | `false` | The entity belongs to one domain, stored in `domainId`. |
| `autoAttachement` | `true` | With `autoDomainId`, a new entity without domain is attached to the filter domain (the master domain by default) when it is flushed, with its children (`getChildren()`, `getChildrenEntities()`). A translation is attached through its master. |
| `forAllDomainEnabled` | `false` | The entity can belong to all the domains (`for-all-domains`). |

Without `autoDomainId` and `forAllDomainEnabled`, the entity belongs to several domains: it must provide `getDomainIds()` and `setDomainIds()`.

### Cache

The enabled domains are kept in the Doctrine result cache of cache-bundle. When a domain is saved, the cache is deleted and the domains are reloaded right away. A change made outside Doctrine is not seen: run `php bin/console austral:cache:rebuild --result` after it.

When the cache of HTML renders of cache-bundle is used, the current domain is part of the key of the renders: each domain has its own render.

### Migration of existing entities

```bash
php bin/console austral:domain:migrate           # entities without domain
php bin/console austral:domain:migrate --force   # all the entities: replaces their domain
```

Attaches the existing entities filtered by domain (`autoDomainId`) to the master domain.

## Administration

When [austral/admin-bundle](https://github.com/austral-project/admin-bundle) 4 is installed, the bridge `src/Bridge/Admin/` adds:

- the module `domain` (`/austral-admin/domain`, roles `ROLE_DOMAIN`, `ROLE_DOMAIN_EDIT`...): the domains, their logos and their configuration. A user who is not root sees and edits the master domains only, and does not see the key of a domain;
- a list by domain for the entity modules whose entity has `#[DomainFilter(autoDomainId: true)]`: `/austral-admin/pages` shows a tile by domain, `/austral-admin/pages/{domain}` its entities, and an entity created there belongs to it. The domains are those without the virtual ones and the redirections; "All the domains" is added when there are several domains and the entity has `forAllDomainEnabled`. The segment of the URL is the key of the domain, or its id when the key cannot be a segment. With one domain, the choice is skipped. In the list of a domain, this domain is the filter domain of the request (`DomainsManagement::getFilterDomainId()`), as in the 3.1;
- the number of domains on the dashboard, on a site with several master domains;
- the page "Unattached elements" (module `domain/unattached`) and its alert on the dashboard, see
  [Unattached elements](#unattached-elements).

In the form of a domain, the group "Search engines" sets index and follow (configuration keys `isIndex` and
`isFollow`, read by the [seo-bundle bridge](#seo-settings)):

- a domain that is not the domain of a language: a switch, on when the key is not saved yet;
- a domain of a language: a choice "Same as the master domain" (default, saves `null`), "Yes" or "No".

The application changes or disables the module in `config/packages/austral_admin.yaml`:

```yaml
austral_admin:
  modules:
    domain: { enabled: false }
```

### Unattached elements

The page "Unattached elements" (page module `domain/unattached`, child of the module `domain`) lists the elements of
the entities filtered by domain (`#[DomainFilter]`, found by the mapping of entity-bundle) that are not attached to a
domain, one card by type of element:

| Entity | Listed when |
|--------|-------------|
| One domain (`autoDomainId`, field `domainId`) | its domain does not exist anymore: neither the id of a domain of the database (enabled or not), nor `master`, nor `for-all-domains` |
| One domain, `domainId` `NULL` (saved by 3.1 before the domains) | only on a site with several master domains; with one site, the element already belongs to the master domain |
| Several domains (`getDomainIds()` / `setDomainIds()`, field `domainIds`) | its list has a domain that does not exist anymore |
| `forAllDomainEnabled` without `autoDomainId` | never: it belongs to every domain |

A class without the mapped field (`domainId`, or `domainIds`) is ignored.

**Reattaching.**

- An element, or a selection, goes to a site (the main master domain first, then the other master domains that are not
  the domain of a language), or to every domain (`for-all-domains`) when the entity has `forAllDomainEnabled` and there
  are several domains. Without domain in the database, the choice is the virtual master domain.
- Its whole branch goes with it: a bundle that knows a tree adds the branch (see the events below), and the page lists
  the roots of the branches only.
- An entity of several domains gets an action: replace the deleted domains by the domain chosen (once, without
  duplicate), or remove them from its list. A removal that would leave the list empty is refused.
- The form is sent by POST with the CSRF token of the admin and confirmed by the modal of the design system; a flash
  message gives the result (and the messages of the bundles, such as a key renamed), then the list is shown again.
  When something is refused, nothing is changed nor saved, and the reasons are shown.
- The elements are saved by the entity manager of entity-bundle (`austral.entity_manager.update`) in one flush:
  seo-bundle updates their URLs (the URLs of the contexts the object no longer has are deleted, see its README) and
  cache-bundle invalidates their caches. When the domain chosen is a site, it is the filter domain during the changes
  and the flush (`DomainsManagement::withFilterDomainId()`): `DomainAttachment` attaches the children without domain
  to it. For `for-all-domains`, the filter domain is not changed.
- An element has a link to its form when the user can edit it and a module lists it: an element without domain in the
  variant of the master domain, an entity of several domains in its module. An element of a deleted domain has no
  link: no variant lists it.

**Rights.**

- The roles of the page follow its path (`austral:admin:roles`): `ROLE_DOMAIN_UNATTACHED` for the page and the alert
  of the dashboard, `ROLE_DOMAIN_UNATTACHED_REASSIGN` to reattach.
- On top of them, by type of element (`Bridge\Admin\UnattachedAccess`): a type is shown when the user can list one of
  the admin modules of the entity, and reattached when he can edit one of them, checked again on the server (otherwise
  nothing is changed). A type without admin module is shown and reattached by `ROLE_ROOT` only.

**Limits.**

- 200 elements are read by type at most (`DomainReassignment::LIST_LIMIT`), then "And N other elements".
- 500 ids at most by submission (`DomainReassignment::MAX_IDS`).
- The storage of the entities of several domains is the one of the application: their values are read by batches of
  500 rows (`DomainReassignment::BATCH_SIZE`, scalar values, no entity loaded) and checked in PHP.
- The dashboard shows an alert without number (block `domains_unattached`), only for the users who can open the page
  and for the types they can list. It stops at the first element found; an error while looking for the elements is
  logged and gives no block.

**Events.** domain-bundle does not know the trees: the bundle of a tree answers two events (website-bundle does it for
the pages).

- `Event\DomainUnattachedEvent::NAME` (`austral.domain.unattached`): the elements listed, by type (`getElements()`,
  `getAllElements()`). A listener removes an element whose parent is listed too (`remove()`): it goes with the branch of
  its parent. `isUnattached($domainId)` tells whether a value of `domainId` is not attached to a domain. Nothing is
  written.
- `Event\DomainReassignEvent`, dispatched in two phases with the mode (`getMode()`: `MODE_REPLACE`, or `MODE_REMOVE`
  for the entities of several domains), the domain chosen (`getDomainId()`, `null` for `MODE_REMOVE`) and the elements
  chosen (`getSelected()`):
  1. `DomainReassignEvent::NAME` (`austral.domain.reassign`): a listener adds the elements of the branch (`add()`) or
     refuses (`refuse($object, $translationKey, $parameters)`, translation domain `austral`). It must not change any
     element: a refusal of another listener would leave its change in memory, not saved.
  2. `DomainReassignEvent::NAME_APPLY` (`austral.domain.reassign.apply`), only when nothing was refused: domain-bundle
     has changed the domains of every element of `getObjects()` (the elements chosen, then the elements added), and
     saves them in one flush after the event. A listener changes what follows from the new domain and tells the user
     with `notify($translationKey, $parameters)`. `add()` and `refuse()` throw a `\LogicException`. An exception of a
     listener is not caught: nothing is saved, but the elements stay changed in memory until the end of the request.

A listener of the application for a tree of categories (`Category` implements `EntityInterface` and
`FilterByDomainInterface`, has `getParent()`, `getChildren()` and a key):

```php
use Austral\DomainBundle\Event\DomainReassignEvent;
use Austral\DomainBundle\Event\DomainUnattachedEvent;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;

final class CategoryDomainReassignListener
{
  public function __construct(private CategoryKeynames $keynames) // a service of the application
  {
  }

  // The list: only the roots of the branches
  #[AsEventListener(event: DomainUnattachedEvent::NAME)]
  public function onUnattached(DomainUnattachedEvent $event): void
  {
    $elements = $event->getAllElements();
    foreach ($elements as $element)
    {
      if ($element instanceof Category && \in_array($element->getParent(), $elements, true))
      {
        $event->remove($element);
      }
    }
  }

  // 1. The check: the branch, or a refusal. Nothing is changed here.
  #[AsEventListener(event: DomainReassignEvent::NAME)]
  public function onReassign(DomainReassignEvent $event): void
  {
    foreach ($event->getSelected() as $category)
    {
      if (!$category instanceof Category)
      {
        continue;
      }
      $parent = $category->getParent();
      if (null !== $parent && $event->isUnattached($parent->getDomainId()) && !$event->has($parent))
      {
        $event->refuse($category, 'errors.category_parent_unattached', ['%name%' => (string) $category]);
        continue;
      }
      $this->addBranch($event, $category);
    }
  }

  // 2. The change: the domains are changed, nothing can be refused any more.
  #[AsEventListener(event: DomainReassignEvent::NAME_APPLY)]
  public function onReassignApply(DomainReassignEvent $event): void
  {
    foreach ($event->getObjects() as $category)
    {
      if (!$category instanceof Category)
      {
        continue;
      }
      $keyname = $this->keynames->unique($category->getKeyname(), $event->getDomainId());
      if ($keyname !== $category->getKeyname())
      {
        $event->notify('notices.category_keyname_renamed', ['%name%' => (string) $category, '%new%' => $keyname]);
        $category->setKeyname($keyname);
      }
    }
  }

  private function addBranch(DomainReassignEvent $event, Category $category): void
  {
    foreach ($category->getChildren() as $child)
    {
      if ($event->isUnattached($child->getDomainId()) && !$event->has($child))
      {
        $event->add($child);
        $this->addBranch($event, $child);
      }
    }
  }
}
```

The bundles define their services explicitly (no autoconfiguration): a bundle tags its listener with
`kernel.event_listener`, as website-bundle does for `PageDomainReassignListener`.

## URL contexts (seo-bundle)

When [austral/seo-bundle](https://github.com/austral-project/seo-bundle) 4 is installed, the bridge `src/Bridge/Seo/`
gives the URL contexts of seo-bundle from the domains. `DomainUrlContextProvider` replaces
`SingleSiteUrlContextProvider` as `Austral\SeoBundle\Context\UrlContextProviderInterface`. The other bundles keep using
the interface: nothing changes in their code.

### Sites and contexts

A URL context is a site and a language (key `domain-<id of the site>_<language>`).

- **Site.** An enabled master domain (`isMaster`) that is not the domain of a language. The master domain comes first.
  The URLs of a site have its id as `domainId`.
- **Languages of a site.** The language of the domain, or the languages of seo-bundle when it has none
  (`austral_seo.languages`, the default locale of the application otherwise).
- **Domain of a language.** An enabled domain with `isTranslate`, a language and a site as master (for example
  `www.example.com` in English, master `www.example.fr`). It adds the context "site + its language". Its URLs belong to
  the site (`domainId` is the id of the site); the domain of the language gives the host and the SEO settings of this
  context.
- **Virtual domain.** An enabled virtual domain (an environment, `preprod.example.fr`) has the contexts of its master.
- **Other domains.** A redirection, or a domain that is neither master, nor virtual, nor the domain of a language, gives
  no context: an object attached to it has no URL.

The current context comes from the domain of the request (a virtual domain is replaced by its master): for the domain
of a language, its site in its language; otherwise the site in the language of the request. When the site has no
context in this language, its first context is used.

The contexts are built at the first call, never when the service is created, and forgotten between two requests
(`kernel.reset`).

### Contexts of an object

| Entity | Contexts |
|--------|----------|
| Without `#[DomainFilter]` | Every context |
| `autoDomainId`, `domainId` `for-all-domains` | Every context: one URL by site and language |
| `autoDomainId`, no domain yet | The contexts of the master domain |
| `autoDomainId`, a site | Every context of the site |
| `autoDomainId`, a domain of a language | The context of its site in this language |
| `autoDomainId`, a virtual domain | The contexts of its master |
| `autoDomainId`, another domain | None: no URL |
| `forAllDomainEnabled` without `autoDomainId` | Every context |
| Several domains (`getDomainIds()`) | The contexts of each domain; `for-all-domains` in the list gives every context |

**Parent of an object.** The parent must have a URL in every context of the object:

- a page of the site A cannot have a page of the site B as parent;
- an object of every domain only accepts a parent of every domain;
- an object of one site accepts a parent of every domain.

seo-bundle shows a parent that is not allowed as an error of the form.

### Host and scheme

The host of a context is the domain of the context (the site, or the domain of the language) in the environment of the
site (`austral_http.env.current`):

1. the domain itself, when its environment is this one;
2. otherwise its enabled virtual domain of this environment (never a domain of a language or a redirection); for a
   context of a language, the virtual domains of the domain of the language are searched, not the ones of the site;
3. otherwise the domain itself.

The scheme is the one of the same domain.

### SEO settings

The settings of a context are read from the configuration keys of the domains (fieldset "Search engines" and SEO of
`DomainAdmin`):

| Setting | Key of the domain | Default of seo-bundle |
|---------|-------------------|-----------------------|
| index | `isIndex` | `austral_seo.defaults.index` |
| follow | `isFollow` | `austral_seo.defaults.follow` |
| suffix of the title | `seoTitleSuffix` | `austral_seo.defaults.title_suffix` |
| suffix of the title of the homepage | `seoTitleSuffixHomepage` | `austral_seo.defaults.title_suffix_homepage` |

Each setting is searched in this order:

1. the key of the domain of the language, when it is neither `null` nor empty;
2. the key of the site (master domain); for index and follow, a `null` key counts as not saved;
3. `austral_seo.defaults`.

A domain of a language cannot remove a suffix set on its site: an empty value uses the one of the site. A `false` saved
on a domain of a language is kept.

The keys are the constants `DomainUrlContextProvider::CONFIG_KEY_IS_INDEX`, `CONFIG_KEY_IS_FOLLOW`,
`CONFIG_KEY_TITLE_SUFFIX` and `CONFIG_KEY_TITLE_SUFFIX_HOMEPAGE`.

### Labels of the contexts

The label of a context is shown in the admin of seo-bundle (columns of the lists, fieldsets of the forms):

| Sites | Label |
|-------|-------|
| One site | The language in uppercase: `FR` |
| Several sites, a site with one language | The name of the site (its host when it has no name) |
| Several sites, a site with several languages | The name of the site and the language: `Example (FR)` |

### Without domain in the database

When no domain is saved yet (virtual master domain), the provider gives the contexts of `SingleSiteUrlContextProvider`:
the URLs have no domain (`domainId` `null`) and use `austral_seo.languages` and `austral_seo.defaults`. After the
creation of the first domain, generate the URLs again:

```bash
php bin/console austral:seo:generate
```

### Service and compiler pass

`config/bridge/seo.yaml` is loaded only when `AustralSeoBundle` is registered. It defines
`Austral\DomainBundle\Bridge\Seo\DomainUrlContextProvider` (private) and points the alias of
`UrlContextProviderInterface` to it.

The last bundle loaded sets the alias. When `AustralSeoBundle` is registered after `AustralDomainBundle`, its alias to
`SingleSiteUrlContextProvider` wins: `UrlContextProviderPass` points it to `DomainUrlContextProvider` again. The pass
only changes an alias to `SingleSiteUrlContextProvider`; an alias of the application to another service is kept.

An alias of the application to `SingleSiteUrlContextProvider` itself is replaced too. To keep the provider of a single
domain with domain-bundle installed, point the alias to a service of the application that extends (or decorates)
`SingleSiteUrlContextProvider`:

```php
namespace App\Seo;

use Austral\SeoBundle\Context\SingleSiteUrlContextProvider;

final class SingleDomainUrlContextProvider extends SingleSiteUrlContextProvider
{
}
```

```yaml
# config/services.yaml
services:
    App\Seo\SingleDomainUrlContextProvider:
        arguments:
            $requestStack: '@request_stack'
            $httpRequest: '@austral.http.request'
            $seoConfiguration: '@Austral\SeoBundle\Configuration\SeoConfiguration'

    Austral\SeoBundle\Context\UrlContextProviderInterface:
        alias: App\Seo\SingleDomainUrlContextProvider
```

## Documentation

The full documentation is available at https://austral.dev.

## Versions

| Bundle | Symfony | PHP | Branch |
|--------|---------|-----|---------|
| 4.x    | 7.4     | ≥ 8.4 | `4.x` |

In 3.x, the domains were managed by http-bundle. See the [CHANGELOG](CHANGELOG.md) and, to upgrade from 3.1, [UPGRADE-4.0](UPGRADE-4.0.md).

## Contributing

Contributions are welcome: see the [contributing guide](https://github.com/austral-project/.github/blob/master/CONTRIBUTING.md). To report a security issue, follow the [security policy](https://github.com/austral-project/.github/blob/master/SECURITY.md).

## License

MIT, see [LICENSE](LICENSE).

## Credits

Created by [Matthieu Beurel](https://www.mbeurel.com). Sponsored by [Yipikai Studio](https://yipikai.studio).
