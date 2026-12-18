# Upgrade from 3.1 to 4.0

## Requirements

- PHP 8.4 minimum
- Symfony 7.4
- Doctrine ORM 3
- austral/cache-bundle 4.0

## Update the dependencies

```diff
+ "austral/domain-bundle": "^4.0"
```

All `austral/*` packages must be upgraded to `^4.0` at the same time. In 3.x, the domains were managed by http-bundle.

domain-bundle does not require `doctrine/doctrine-migrations-bundle`: a project that runs migrations requires it itself, in the version it chooses (`symfony/orm-pack` installs the 4.x).

Register the bundle, and cache-bundle on which it depends, in `config/bundles.php`:

```php
return [
    // ...
    Austral\CacheBundle\AustralCacheBundle::class => ['all' => true],
    Austral\DomainBundle\AustralDomainBundle::class => ['all' => true],
];
```

## Breaking changes

### New bundle, extracted from http-bundle

domain-bundle does not exist in 3.x: the domain management was part of http-bundle. Start with the section "Domain management moved to `austral/domain-bundle`" of the `UPGRADE-4.0.md` of http-bundle: namespaces, entity of the application, migration command. The sections below describe the changes of the API.

### Services

The services are defined explicitly and their ids are the class names, private. Inject them through the constructor of your services; only the public aliases can be fetched from the container.

| 3.1 (http-bundle) | 4.0 |
|-------------------|-----|
| `austral.http.domains.management` | `austral.domain.management` (public alias of `Austral\DomainBundle\Services\DomainsManagement`) |
| `austral.entity_manager.domain` | unchanged (public alias of `Austral\DomainBundle\EntityManager\DomainEntityManager`) |
| `austral.http.doctrine.listener`, `austral.http.entity_mapping.listener`, `austral.http.entity_manager.listener` | removed: the listeners are only called by the dispatchers |
| `austral.http.domain_attachement_migrater.command` | removed: the command keeps its name, `austral:domain:migrate` |

```diff
- $container->get('austral.http.domains.management')
+ $container->get('austral.domain.management')
```

### `DomainsManagement`

The domains are loaded on first use. The current domain is detected from the host of the main request by `Listener\RequestListener`, on `kernel.request` with priority 40 (before the router), or on first use in a command. Nothing has to be initialised any more.

| 3.1 | 4.0 |
|-----|-----|
| `initialize(bool $detectAutoHost = true)` | removed: nothing to call. `resolveCurrentDomain(?Request $request = null)` detects the current domain again; `refresh()` reloads the domains after a change |
| `getHost()` | removed: `$requestStack->getMainRequest()?->getHost()` |
| `getHttpRequest()` | removed: inject `austral.http.request` |
| `getEnabledDomainWithoutVirtual()` | `isMultiDomain()` |
| `getReelDomainId(?string $domainId, bool $withoutVirtual)` | `resolveDomainId(?string $domainId, bool $withoutVirtual)` |
| `objectDomainAttachement(EntityInterface $object, bool $withChild = true)` | `DomainAttachment::attach(EntityInterface $object, bool $withChildren = true)` |
| `getObjectsDomainAttachement()` | `DomainAttachment::pullAttachedObjects()`, which also forgets the returned entities |
| `objectAttachementByDomainId($object, ?string $domainId)` | removed: `$object->getDomainId() === $domainsManagement->resolveDomainId($domainId)` |

The constructor changes: `(DomainEntityManager, RequestStack, HttpRequest, Debug, ?ResultCache)` instead of `(Mapping, DomainEntityManager, HttpRequest, Debug)`. It only matters if you extend the class.

`resolveDomainId('current')` returns the master domain when there is no current domain (3.1 failed). `getRequestContextByDomainId()` builds the context from the current request when it is called, not when the domains are loaded.

New: `getDomainByIdOrMaster()` returns the master domain when the domain does not exist; `getDomainById()` still returns `null`.

### Attachment of the entities to a domain

`Services\DomainAttachment` attaches an entity filtered by domain (`#[DomainFilter(autoDomainId: true)]`, `autoAttachement` enabled) that has no domain yet to the filter domain (`DomainsManagement::getFilterDomainId()`, the master domain by default), with its children (`getChildren()`, `getChildrenEntities()`). A translation is attached through its master.

```diff
- $domainsManagement->objectDomainAttachement($page);
+ $domainAttachment->attach($page);
```

Inject `Austral\DomainBundle\Services\DomainAttachment` (no public alias).

### Doctrine listener

`Listener\DoctrineListener` is a Doctrine event listener on `onFlush`, on every connection. In 3.1, it was a subscriber on `postLoad`, `prePersist`, `preUpdate`, `postRemove` and `postFlush`, on the `default` connection only, and the attached entities were saved by a second flush. The new and updated entities are now attached in the same flush. You have nothing to change, unless you relied on the second flush.

### Cache of the domains

The enabled domains are kept in the Doctrine result cache of cache-bundle, and reloaded when a domain is saved. A change made outside Doctrine (SQL, DQL bulk update) is not seen: run `php bin/console austral:cache:rebuild --result` after it. To disable the cache of the domains only:

```yaml
# config/packages/austral_domain.yaml
austral_domain:
  cache: false
```

When the cache of HTML renders of cache-bundle is used, the current domain is part of the key of the renders: each domain has its own render.

### Entity

`Domain::getName()` returns a string, empty when the domain has no name (`?string` in 3.1).

### Configuration

The XML namespace of the bundle configuration is `https://austral.dev/schema/dic/austral_domain`.

### Administration (admin-bundle 4)

The bridge is written for admin-bundle 4:

| 3.1 | 4.0 |
|-----|-----|
| parameter `austral.admin.modules.http_bundle.domain.enabled: false` | `austral_admin: { modules: { domain: { enabled: false } } }` |
| parameter `austral.admin.class.domain.class` (Admin of the application) | `austral_admin: { modules: { domain: { class: App\Admin\DomainAdmin } } }` |
| `Austral\HttpBundle\Admin\DomainAdmin` | `Austral\DomainBundle\Bridge\Admin\DomainAdmin` |
| `Austral\HttpBundle\Listener\DashboardListener` (service `austral.http.dashboard.listener`) | `Austral\DomainBundle\Bridge\Admin\DashboardListener` |
| a module cloned by domain, `/pages/www.example.com` | a variant of the module, `/pages/{key of the domain}` (its id when the key cannot be a segment of a URL) |

The route of the module (`/austral-admin/domain`) and its roles (`ROLE_DOMAIN`, `ROLE_DOMAIN_EDIT`...) do not change. The bookmarks of the lists by domain must be updated: the segment is the key of the domain, no longer its host. A user who is not root can no longer open a domain that is not a master domain.

### Elements without domain or of a deleted domain

The entities saved by 3.1 before the domains have no domain (`domain_id` `NULL`). They belong to the main master
domain, the first domain `isMaster` by position: on the website, and in the admin, where the variant of the master
domain lists them too.

On a site with several master domains (several sites), or after a domain was deleted, open the new admin page
"Unattached elements" (module `domain/unattached`, child of the module `domain`): it lists these elements and attaches
them, with their branch, to their site (see the [README](README.md#unattached-elements)). Give its roles to the groups
that use it: `ROLE_DOMAIN_UNATTACHED` (the page and the alert of the dashboard) and `ROLE_DOMAIN_UNATTACHED_REASSIGN`
(reattach). A user also needs the right to list, and to edit, one of the admin modules of the entity; the elements of
an entity without admin module are shown to `ROLE_ROOT` only.

### Index and follow of the domains

In the form of a domain (`DomainAdmin`), index and follow are now on by default, and a domain of a language can follow
its master domain.

Before:

- a domain without setting showed the switches "index" and "follow" off, and saving the form wrote `false`;
- a domain of a language had its own switches, saved `true` or `false`.

After:

- a domain that is not the domain of a language: the switches are on when the key is not saved;
- a domain of a language: a choice "Same as the master domain" (default, saves `null`), "Yes" or "No".

The domains of a language already saved keep their `true` or `false`: they do not follow the master domain. To make them
follow it, open each domain of a language and choose "Same as the master domain".

### URL contexts with seo-bundle

With seo-bundle 4, the bridge `src/Bridge/Seo/` gives the URL contexts from the domains (see the
[README](README.md#url-contexts-seo-bundle)). Two changes for the URLs:

- as soon as a domain exists in the database, the `domainId` of the URLs is the id of the site (master domain), also
  for the URLs of a domain of a language;
- an enabled domain that is neither master, nor virtual, nor the domain of a language has no URL context: the objects
  attached to it have no URL. Attach them to a master domain or to a domain of a language.

Generate the URLs again after the upgrade, and after the creation of the first domain on a site that had none:

```bash
php bin/console austral:seo:generate
```
