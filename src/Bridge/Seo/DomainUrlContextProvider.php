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

namespace Austral\DomainBundle\Bridge\Seo;

use Austral\Contracts\Domain\FilterByDomainInterface;
use Austral\Contracts\Entity\EntityInterface;
use Austral\DomainBundle\Entity\Interfaces\DomainInterface;
use Austral\DomainBundle\Mapping\DomainFilterMapping;
use Austral\DomainBundle\Services\DomainsManagement;
use Austral\EntityBundle\Mapping\Mapping;
use Austral\HttpBundle\Services\HttpRequest;
use Austral\SeoBundle\Context\SingleSiteUrlContextProvider;
use Austral\SeoBundle\Context\UrlContext;
use Austral\SeoBundle\Context\UrlContextProviderInterface;
use Austral\SeoBundle\Context\UrlContextSettings;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Austral Domain Url Context Provider (bridge of seo-bundle).
 *
 * The URL contexts of the domains: a site by enabled master domain, one context by language of the site (its
 * language, or the languages of seo-bundle when it has none) and by domain of a language attached to it. Every URL of
 * a site belongs to the site: the domain of a language only gives the host and the SEO settings of its context. The
 * virtual domains (environments), the redirections and the other domains are not contexts.
 *
 * Without domain in the database (virtual master domain), the contexts are the ones of SingleSiteUrlContextProvider:
 * the URLs have no domain (domainId null) and must be generated again (austral:seo:generate) when the first domain is
 * created. The domains are read at the first call, never when the service is created, and forgotten by reset() (tag
 * kernel.reset).
 *
 * @author Matthieu Beurel <matthieu@austral.dev>
 */
final class DomainUrlContextProvider implements UrlContextProviderInterface, ResetInterface
{
  /**
   * Configuration keys of the domain with its SEO settings (fieldset "domainConfig" of DomainAdmin).
   */
  public const string CONFIG_KEY_IS_INDEX = 'isIndex';
  public const string CONFIG_KEY_IS_FOLLOW = 'isFollow';
  public const string CONFIG_KEY_TITLE_SUFFIX = 'seoTitleSuffix';
  public const string CONFIG_KEY_TITLE_SUFFIX_HOMEPAGE = 'seoTitleSuffixHomepage';

  /**
   * @var array<string, UrlContext>|null contexts by key, the ones of the master domain first, built at the first call
   */
  private ?array $contexts = null;

  /**
   * @var array<string, DomainInterface<object>> sites (domains with contexts) by id
   */
  private array $sites = [];

  /**
   * @var array<string, DomainInterface<object>> domain that gives the host and the settings of a context, by key of the context
   */
  private array $contextDomains = [];

  /**
   * @var array<string, array<string, UrlContext>> contexts of the objects attached to a domain, by id of the domain
   */
  private array $domainContexts = [];

  /**
   * DomainUrlContextProvider constructor
   *
   * @param DomainsManagement<object>    $domainsManagement
   * @param Mapping<object>              $mapping           Mapping #[DomainFilter] of the entities
   * @param HttpRequest<object>          $httpRequest       Environment of the site (austral_http.env.current)
   * @param SingleSiteUrlContextProvider $defaultProvider   Languages and settings by default, contexts without domain
   */
  public function __construct(
    private readonly DomainsManagement $domainsManagement,
    private readonly Mapping $mapping,
    private readonly HttpRequest $httpRequest,
    private readonly SingleSiteUrlContextProvider $defaultProvider,
  ) {
  }

  /**
   * {@inheritDoc}
   */
  public function getCurrentContext(): UrlContext
  {
    $contexts = $this->contexts();
    if ([] === $contexts)
    {
      return $this->defaultProvider->getCurrentContext();
    }

    $domain = $this->domainsManagement->getCurrentDomain();
    if (null !== $domain)
    {
      $isTranslation = $this->isTranslation($domain);
      $site = $isTranslation ? $domain->getMaster() : $domain;
      $language = ($isTranslation ? $domain->getLanguage() : $domain->getCurrentLanguage()) ?? $this->httpRequest->getLanguage();
      $siteContexts = null !== $site ? ($this->domainContexts[$site->getId()] ?? []) : [];
      foreach ($siteContexts as $context)
      {
        if ($context->language === $language)
        {
          return $context;
        }
      }
      if ([] !== $siteContexts)
      {
        return $siteContexts[array_key_first($siteContexts)];
      }
    }

    return $contexts[array_key_first($contexts)];
  }

  /**
   * {@inheritDoc}
   */
  public function getContexts(): array
  {
    $contexts = $this->contexts();

    return [] !== $contexts ? array_values($contexts) : $this->defaultProvider->getContexts();
  }

  /**
   * {@inheritDoc}
   */
  public function getObjectContexts(EntityInterface $object): array
  {
    if ([] === $this->contexts())
    {
      return $this->defaultProvider->getObjectContexts($object);
    }

    return array_values($this->objectContexts($object));
  }

  /**
   * {@inheritDoc}
   */
  public function isAllowedParent(EntityInterface $object, EntityInterface $parent): bool
  {
    if ([] === $this->contexts())
    {
      return $this->defaultProvider->isAllowedParent($object, $parent);
    }

    // The parent has a URL in every context of the object: an object of every domain only belongs to an object of
    // every domain, a page of a site never belongs to a page of another site
    return [] === array_diff_key($this->objectContexts($object), $this->objectContexts($parent));
  }

  /**
   * {@inheritDoc}
   */
  public function getHost(UrlContext $context): ?string
  {
    if ([] === $this->contexts())
    {
      return $this->defaultProvider->getHost($context);
    }
    $domain = $this->environmentDomain($context);

    return null !== $domain && '' !== $domain->getDomain() ? $domain->getDomain() : null;
  }

  /**
   * {@inheritDoc}
   */
  public function getScheme(UrlContext $context): string
  {
    $domain = [] !== $this->contexts() ? $this->environmentDomain($context) : null;

    return null !== $domain ? $domain->getScheme() : $this->defaultProvider->getScheme($context);
  }

  /**
   * {@inheritDoc}
   */
  public function getSettings(UrlContext $context): UrlContextSettings
  {
    $settings = $this->defaultProvider->getSettings($context);
    if ([] === $this->contexts() || !\array_key_exists($context->getKey(), $this->contextDomains))
    {
      return $settings;
    }

    return new UrlContextSettings(
      // A switch saved null (the choice "same as the master domain" of a former domain of a language) is not saved
      (bool) ($this->configValue($context, self::CONFIG_KEY_IS_INDEX, $settings->isIndex) ?? $settings->isIndex),
      (bool) ($this->configValue($context, self::CONFIG_KEY_IS_FOLLOW, $settings->isFollow) ?? $settings->isFollow),
      $this->stringOrNull($this->configValue($context, self::CONFIG_KEY_TITLE_SUFFIX, $settings->titleSuffix)),
      $this->stringOrNull($this->configValue($context, self::CONFIG_KEY_TITLE_SUFFIX_HOMEPAGE, $settings->titleSuffixHomepage)),
    );
  }

  /**
   * {@inheritDoc}
   */
  public function getLabel(UrlContext $context): string
  {
    $site = [] !== $this->contexts() && null !== $context->domainId ? ($this->sites[$context->domainId] ?? null) : null;
    if (null === $site)
    {
      return $this->defaultProvider->getLabel($context);
    }
    $language = strtoupper($context->language);
    if (\count($this->sites) < 2)
    {
      return $language;
    }
    $name = $site->getName() ?: $site->getDomain();

    return \count($this->domainContexts[$site->getId()] ?? []) > 1 ? "{$name} ({$language})" : $name;
  }

  /**
   * {@inheritDoc}
   */
  public function reset(): void
  {
    $this->contexts = null;
    $this->sites = [];
    $this->contextDomains = [];
    $this->domainContexts = [];
  }

  /**
   * contexts
   * The contexts by key, built at the first call; empty without domain in the database (virtual master domain).
   *
   * @return array<string, UrlContext>
   */
  private function contexts(): array
  {
    if (null !== $this->contexts)
    {
      return $this->contexts;
    }
    $this->contexts = [];
    $master = $this->domainsManagement->getDomainMaster();
    if (null === $master || $master->getIsVirtual())
    {
      return $this->contexts;
    }

    $domains = $this->domainsManagement->getDomainsWithoutVirtual();
    $sites = [$master->getId() => $master];
    foreach ($domains as $domain)
    {
      if ($domain->getIsMaster() && !$this->isTranslation($domain))
      {
        $sites[$domain->getId()] = $domain;
      }
    }
    foreach ($sites as $site)
    {
      $this->sites[$site->getId()] = $site;
      $language = $site->getLanguage();
      foreach (null !== $language && '' !== $language ? [$language] : $this->defaultLanguages() as $siteLanguage)
      {
        $this->addContext($site, $siteLanguage, $site);
      }
      // The domains of a language of the site: their URLs are the ones of the site, in their language
      foreach ($domains as $domain)
      {
        $language = $domain->getLanguage();
        if ($this->isTranslation($domain) && $domain->getMaster()?->getId() === $site->getId() && null !== $language && '' !== $language)
        {
          $context = $this->addContext($site, $language, $domain);
          $this->domainContexts[$domain->getId()] = [$context->getKey() => $context];
        }
      }
    }
    // A virtual domain (environment) has the contexts of its master
    foreach ($this->domainsManagement->getDomains() as $domain)
    {
      $master = $domain->getMaster();
      if ($domain->getIsVirtual() && null !== $master && \array_key_exists($master->getId(), $this->domainContexts))
      {
        $this->domainContexts[$domain->getId()] = $this->domainContexts[$master->getId()];
      }
    }

    return $this->contexts;
  }

  /**
   * addContext
   * Adds the context of a site in a language, whose host and settings are the ones of a domain.
   *
   * @param DomainInterface<object> $site
   * @param string                  $language
   * @param DomainInterface<object> $domain   The site or the domain of the language
   *
   * @return UrlContext
   */
  private function addContext(DomainInterface $site, string $language, DomainInterface $domain): UrlContext
  {
    $context = new UrlContext($site->getId(), $language);
    $key = $context->getKey();
    $this->contexts[$key] ??= $context;
    $this->contextDomains[$key] = $domain;
    $this->domainContexts[$site->getId()][$key] = $this->contexts[$key];

    return $this->contexts[$key];
  }

  /**
   * configValue
   * A SEO setting of a context: the configuration key of its domain, then the one of its site for the domain of a
   * language, then the setting of seo-bundle (austral_seo.defaults).
   *
   * @param UrlContext $context
   * @param string     $key
   * @param mixed      $default
   *
   * @return mixed
   */
  private function configValue(UrlContext $context, string $key, mixed $default): mixed
  {
    $site = null !== $context->domainId ? ($this->sites[$context->domainId] ?? null) : null;
    $value = null !== $site ? $site->getConfigKey($key, $default) : $default;
    $domain = $this->contextDomains[$context->getKey()] ?? null;
    if (null !== $domain && $domain !== $site)
    {
      // A setting of the domain of the language that is not saved, or saved empty, is the one of the site
      $domainValue = $domain->getConfigKey($key);
      if (null !== $domainValue && '' !== $domainValue)
      {
        $value = $domainValue;
      }
    }

    return $value;
  }

  /**
   * defaultLanguages
   * Languages of a site without language: the ones of seo-bundle (austral_seo.languages, the locale by default).
   *
   * @return list<string>
   */
  private function defaultLanguages(): array
  {
    $languages = [];
    foreach ($this->defaultProvider->getContexts() as $context)
    {
      $languages[] = $context->language;
    }

    return $languages;
  }

  /**
   * objectContexts
   * The contexts of an object by key, in the order of the contexts.
   *
   * @param EntityInterface<object> $object
   *
   * @return array<string, UrlContext>
   */
  private function objectContexts(EntityInterface $object): array
  {
    $contexts = $this->contexts();
    $domainIds = $this->domainIdsOf($object);
    if (null === $domainIds)
    {
      return $contexts;
    }

    $objectContexts = [];
    foreach ($domainIds as $domainId)
    {
      $objectContexts += $this->domainContexts[$this->domainsManagement->resolveDomainId($domainId)] ?? [];
    }

    return array_intersect_key($contexts, $objectContexts);
  }

  /**
   * domainIdsOf
   * Ids of the domains of an object, null when it belongs to every domain: without #[DomainFilter], "for all the
   * domains", or a mapping forAllDomainEnabled without domain id. An object without domain yet belongs to the master
   * domain, as DomainAttachment attaches it.
   *
   * @param EntityInterface<object> $object
   *
   * @return list<string>|null
   */
  private function domainIdsOf(EntityInterface $object): ?array
  {
    $domainFilterMapping = $this->mapping->getEntityClassMapping($object->getClassnameForMapping(), DomainFilterMapping::class);
    if (!$domainFilterMapping instanceof DomainFilterMapping)
    {
      return null;
    }
    if ($domainFilterMapping->getAutoDomainId())
    {
      $domainId = $object instanceof FilterByDomainInterface ? $object->getDomainId() : null;

      return DomainsManagement::DOMAIN_ID_FOR_ALL_DOMAINS !== $domainId ? [$domainId ?? DomainsManagement::DOMAIN_ID_MASTER] : null;
    }
    if ($domainFilterMapping->getForAllDomainEnabled())
    {
      return null;
    }

    $domainIds = [];
    $values = method_exists($object, 'getDomainIds') ? $object->getDomainIds() : [];
    foreach (is_iterable($values) ? $values : [] as $domainId)
    {
      if (DomainsManagement::DOMAIN_ID_FOR_ALL_DOMAINS === $domainId)
      {
        return null;
      }
      if (\is_string($domainId) && '' !== $domainId)
      {
        $domainIds[] = $domainId;
      }
    }

    return $domainIds;
  }

  /**
   * environmentDomain
   * The domain of a context in the environment of the site (austral_http.env.current): its enabled virtual domain of
   * the environment (never a domain of a language or a redirection), or itself.
   *
   * @param UrlContext $context
   *
   * @return DomainInterface<object>|null
   */
  private function environmentDomain(UrlContext $context): ?DomainInterface
  {
    $domain = $this->contextDomains[$context->getKey()] ?? null;
    $environment = $this->httpRequest->getDomainEnv();
    if (null === $domain || null === $environment || '' === $environment || $domain->getDomainEnv() === $environment)
    {
      return $domain;
    }
    foreach ($this->domainsManagement->getDomains() as $virtual)
    {
      if ($virtual->getIsVirtual() && !$virtual->getIsTranslate() && !$virtual->getIsRedirect() && $virtual->getDomainEnv() === $environment && $virtual->getMaster()?->getId() === $domain->getId())
      {
        return $virtual;
      }
    }

    return $domain;
  }

  /**
   * isTranslation
   * Whether a domain is the domain of a language of a site.
   *
   * @param DomainInterface<object> $domain
   *
   * @return bool
   */
  private function isTranslation(DomainInterface $domain): bool
  {
    return $domain->getIsTranslate() && null !== $domain->getMaster();
  }

  /**
   * stringOrNull
   *
   * @param mixed $value
   *
   * @return string|null
   */
  private function stringOrNull(mixed $value): ?string
  {
    return \is_string($value) && '' !== $value ? $value : null;
  }
}
