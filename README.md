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
- the number of domains on the dashboard, on a site with several master domains.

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
