# Changelog

All notable changes to this bundle are documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/), and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html). All Austral bundles share the same major and minor version.

## [Unreleased]

First version of `austral/domain-bundle`: the domain management of http-bundle 3.1, extracted into its own bundle and rewritten. http-bundle no longer depends on it. The changes below are given against the domain management of http-bundle 3.1; see [UPGRADE-4.0](UPGRADE-4.0.md).

### Added

- The bundle, with the classes of http-bundle 3.1 in the `Austral\DomainBundle\` namespace:
  - `Domain` entity, `DomainInterface`, `FilterByDomainTrait` and the `App\Entity\Austral\DomainBundle\Domain` skeleton (table `austral_http_domain`, unchanged);
  - `DomainFilter` PHP attribute (an annotation in 3.1) and `DomainFilterMapping`;
  - `DomainsManagement`, `DomainEntityManager` and `DomainRepository`;
  - entity mapping and entity manager listeners;
  - `austral:domain:migrate` command;
  - bridge with admin-bundle 4 in `src/Bridge/Admin/`, loaded only when admin-bundle is installed: module `domain` (`DomainAdmin`), dashboard block, `DomainVariantProvider`, a list by domain for the entities filtered by domain, and `AdminDomainListener`, which makes the domain of the list the filter domain of the request.
- Cache of the enabled domains in the Doctrine result cache of cache-bundle (key `austral_domain.enabled_domains`), deleted when a domain is saved. Option `austral_domain.cache` (`true` by default; also needs `austral_cache.enabled`).
- `Listener\CacheListener`: reloads the domains, and so rebuilds their cache, after a flush that changed a domain (`austral.cache.invalidated`) and on `austral.cache.rebuild` (`austral:cache:rebuild --result`).
- `Cache\DomainCacheContext`: the current domain is part of the key of the HTML renders of cache-bundle.
- `Listener\RequestListener`: detects the current domain on `kernel.request` (priority 40, before the router), then sets the language of the request on the domains (priority 20).
- `Services\DomainAttachment`: attaches the entities filtered by domain, and their children, to the filter domain.
- `DomainsManagement`:
  - `resolveCurrentDomain(?Request)`, `applyRequestLanguage(?string)`;
  - `getDomainByIdOrMaster()`: the domain by id or keyname, or the master domain when it does not exist;
  - `refresh()`: reloads the domains after a change, keeps the filter domain and detects the current domain again;
  - `reset()` (`kernel.reset`): forgets the domains and the current domain between two requests of a long-running worker.
- Tests of the container, of `DomainsManagement`, `DomainAttachment` and of the listeners.
- Bridge with seo-bundle 4 in `src/Bridge/Seo/`, loaded only when seo-bundle is installed (`config/bridge/seo.yaml`):
  - `DomainUrlContextProvider`, alias of `Austral\SeoBundle\Context\UrlContextProviderInterface`: a site by enabled
    master domain, a URL context by site and language, the domains of a language as contexts "site + language" with
    their host, the virtual domain of `austral_http.env.current` as host, one URL by site for an object of every domain,
    and a parent allowed only when it has a URL in every context of the object;
  - SEO settings of a context (`isIndex`, `isFollow`, `seoTitleSuffix`, `seoTitleSuffixHomepage`): the key of the domain
    of the language, then the key of the master domain, then `austral_seo.defaults`;
  - labels of the contexts: the language with one site, the name of the site (and the language) with several sites;
  - without domain in the database, the contexts of `SingleSiteUrlContextProvider` (run `austral:seo:generate` after
    the creation of the first domain);
  - `UrlContextProviderPass`: points the alias of the interface to `DomainUrlContextProvider` again when seo-bundle is
    registered after domain-bundle.
- `austral/seo-bundle` is suggested.
- `Services\DomainRedirectResolver` (`austral.domain.redirect_resolver`): `resolve(Request): ?DomainRedirect` tells whether
  a request must be redirected because of its host (the redirection of the domains of website-bundle 3.1, which now
  calls it). An unknown host gets a 301 to the master domain with the path of the request (only the slug in 3.1), or a
  404 when the database has several domains and no master; a domain with a redirect url gets a 301 to this url, followed
  by the path when `redirectWithUri` is set. The redirect url of the domain of the host is used, also for a virtual
  domain, and a redirect url that is not an absolute http(s) url is ignored. No listener: the bundle that serves the
  pages calls it. `Services\DomainRedirect`: the answer (`url`, `statusCode`, `isNotFound()`).
- Admin page "Unattached elements" (`Bridge\Admin\UnattachedAdmin`, page module `domain/unattached`, child of the
  module `domain`): the elements filtered by domain whose domain does not exist anymore, and the elements without
  domain (`domainId` NULL) on a site with several master domains, one card by type of element, the roots of the
  branches only. They are reattached, one by one or by selection and with their branch, to a site, or to every domain
  when the entity has `forAllDomainEnabled` and there are several domains: POST with the CSRF token of the admin,
  confirmation, flash message. Roles `ROLE_DOMAIN_UNATTACHED` (the page, the alert of the dashboard) and
  `ROLE_DOMAIN_UNATTACHED_REASSIGN` (reattach). See the README.
- Entities of several domains (`getDomainIds()` / `setDomainIds()`) in this page: listed when their list has a domain
  that does not exist anymore; the deleted domains are replaced by the domain chosen (once, without duplicate) or
  removed, a removal that would leave the list empty is refused.
- `Bridge\Admin\UnattachedAccess`: the rights by type of element, on top of the roles of the page. A type is listed
  when the user can list one of the admin modules of the entity, and reattached when he can edit one of them (checked
  again on the server); a type without admin module: `ROLE_ROOT` only. Same filter for the alert of the dashboard.
- `Services\DomainReassignment`: `classes()`, `exists()` (stops at the first element), `unattached()` (`LIST_LIMIT`,
  200 elements read by type at most, and the number of the others), `targets()`, `reassign()` (`MAX_IDS`, 500 ids at
  most, `\InvalidArgumentException` beyond), `unknownDomainIds()`, `isMultiDomainClass()`; the values of the entities
  of several domains are read by batches of `BATCH_SIZE` (500) rows. Reset between two requests (`kernel.reset`).
- Events `Event\DomainUnattachedEvent` (`austral.domain.unattached`: the list, `remove()`) and
  `Event\DomainReassignEvent`, dispatched in two phases: `austral.domain.reassign` (`NAME`: the branch is added with
  `add()` or the reassignment refused with `refuse()`, nothing is changed), then, only without refusal,
  `austral.domain.reassign.apply` (`NAME_APPLY`: the domains are changed, the listeners change what follows and tell
  the user with `notify()`; `add()` and `refuse()` throw a `\LogicException`), then one flush.
- Dashboard block `domains_unattached`: an alert, without number, when elements are not attached to a domain, for the
  users who can open the page and for the types they can list; an error while looking for the elements is logged and
  gives no block.
- `DomainsManagement::withFilterDomainId(string $filterDomainId, \Closure $callback)`: runs the callback with another
  filter domain, then puts back the filter domain as it was (its value, and whether it was set), also when the callback
  throws.

### Changed

- Admin: the variant of the master domain (the first domain `isMaster` by position, or the virtual master domain) also lists the entities without domain (`domainId` NULL, saved by 3.1 before the domains), which the website already counts in the master domain; they could not be changed in the admin before.
- Admin: `isEnabled` and `redirectWithUri` are `SwitcherField`s of form-bundle instead of `ChoiceField`s with `direction` `vertical` (removed from form-bundle): same choices, colors and rendering
- **BREAKING** Every PHP file is in strict mode (`declare(strict_types=1)`): a scalar of the wrong type given to a method of the bundle (an `int` for a `string`, a numeric string for an `int`…) throws a `TypeError` instead of being converted
- The files generated by the skeletons (`Skeleton/*`) start with `declare(strict_types=1)`
- **BREAKING** Requires PHP 8.4, Symfony 7.4, Doctrine ORM 3 and austral/cache-bundle.
- **BREAKING** Services are defined explicitly (no autowiring, no autoconfiguration). The service ids are the class names and are private; `austral.domain.management` (`austral.http.domains.management` in 3.1) and `austral.entity_manager.domain` are public aliases.
- **BREAKING** `DomainsManagement`:
  - the domains are loaded on first use, and the current domain is detected by `RequestListener` (or on first use, in a command): `initialize()` is removed;
  - constructor `(DomainEntityManager, RequestStack, HttpRequest, Debug, ?ResultCache)`;
  - `getEnabledDomainWithoutVirtual()` is renamed `isMultiDomain()`;
  - `getReelDomainId()` is renamed `resolveDomainId()`;
  - `getRequestContextByDomainId()` builds the context from the current request when it is called.
- **BREAKING** The attachment of the entities to a domain moved to `DomainAttachment`: `objectDomainAttachement()` is replaced by `attach()`, `getObjectsDomainAttachement()` by `pullAttachedObjects()`.
- **BREAKING** `Listener\DoctrineListener` is a Doctrine event listener on `onFlush` (a subscriber in 3.1, on every flush event, and on the `default` connection only). The new and updated entities are attached in the same flush: their changeset is recomputed, there is no second flush.
- `Domain::getName()` returns a string, empty when the domain has no name; `__toString()` and `getUrlParameterStatusName()` then return the host.
- The XML namespace of the bundle configuration is `https://austral.dev/schema/dic/austral_domain`.
- The admin bridge is loaded from the registered bundles, not from `config/bundles.php` of the application.
- `DomainAdmin`, index and follow of a domain (seo-bundle):
  - a domain that is not the domain of a language: the switches are on when the key is not saved (they were off, and
    saving the form wrote `false`);
  - a domain of a language: a choice in 3 states, "Same as the master domain" (default, saves `null`), "Yes" or "No"
    (fields `isIndexLanguage` and `isFollowLanguage`, translation `choices.robots.master`).
- **BREAKING** With seo-bundle, as soon as a domain exists in the database, the `domainId` of the URLs is the id of the
  site (master domain), also for the URLs of a domain of a language. Run `austral:seo:generate`.
- **BREAKING** With seo-bundle, an enabled domain that is neither master, nor virtual, nor the domain of a language has
  no URL context: the objects attached to it have no URL.
- **BREAKING** The admin bridge is written for admin-bundle 4:
  - the module is added by `prepend()` (`AdminModulesPrepender`); the parameters `austral_admin.modules.http_bundle`, `austral.admin.class.domain.class` and `austral.admin.modules.http_bundle.domain.enabled` of http-bundle 3.1 are not kept;
  - `DomainAdmin` and `DashboardListener` are in the `Austral\DomainBundle\Bridge\Admin` namespace (`Austral\HttpBundle\Admin\` and `Austral\HttpBundle\Listener\` in 3.1);
  - the modules cloned by domain of admin-bundle 3.1 are replaced by the variants of `DomainVariantProvider`: the URLs end with the key of the domain (`/pages/main/...`) instead of the domain;
  - the list of the domains shows the master domains only to a user who is not root, also for edit, toggle and export (the list only in 3.1).

- `doctrine/doctrine-migrations-bundle` is not required: the bundle does not use it, and `^3.0` prevented the installation in a project with DoctrineMigrationsBundle 4 (installed by `symfony/orm-pack`).
- `psr/log` (`^3.0`) and `symfony/event-dispatcher-contracts` (`^3.5`) are required.

### Fixed

- `DomainAdmin`: the scheme (`http`, `https`) and the environments are shown as they are, they were given to the translator (`choice_translation_domain` false).
- `DomainAdmin`: the toggle "is virtual" showed and hid nothing (selector `.view-element-by-choice` of its fields, they have the class `view-element-by-choices`).
- `resolveDomainId('current')` (`getReelDomainId()` in 3.1) no longer fails without current domain: it returns the master domain.
- An entity whose children reference it again (a cycle) is attached once, instead of an infinite recursion.
- `EntityManagerListener` no longer fails when the route of a duplicate gives an unknown domain, and stores the id of the master domain when the route gives its keyname (`master`).
- `FilterByDomainTrait` maps `domainId` to the column `domain_id` again, as the trait of http-bundle 3.1: the 4.x trait used the column `domainId`, which renamed the column of the existing tables.

### Removed

- **BREAKING** `DomainsManagement::initialize()`, `getHost()`, `getHttpRequest()` and `objectAttachementByDomainId()`.
- **BREAKING** The `austral.http.domains.management`, `austral.http.doctrine.listener`, `austral.http.entity_mapping.listener`, `austral.http.entity_manager.listener` and `austral.http.domain_attachement_migrater.command` service ids.

[Unreleased]: https://github.com/austral-project/domain-bundle/commits/4.x
