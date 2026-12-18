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

namespace Austral\DomainBundle\Services;

use Austral\DomainBundle\Entity\Interfaces\DomainInterface;
use Symfony\Component\HttpFoundation\Request;

/**
 * Austral Domain Redirect Resolver.
 *
 * Tells whether a request must be redirected because of its host. It does nothing by itself (no listener):
 * the bundle that serves the pages (website-bundle) calls it on its own requests.
 *  - Host that is not an enabled domain: 301 to the master domain (scheme and host of the master, then the path
 *    of the request). Without a master domain in the database: 404 when the database has several domains,
 *    nothing otherwise (no domain at all, or a single domain served on every host).
 *  - Host of a domain with a redirect url: 301 to this url (without its trailing "/"), followed by the path of
 *    the request when the domain redirects with the uri.
 * A virtual domain (domain of an environment) or a language domain is a known domain: it is never redirected,
 * unless it has its own redirect url.
 *
 * The target is always built from the domains of the database, never from the host of the request; only the
 * path (Request::getPathInfo(), without the query string, like 3.1) of the request is added. A redirect url
 * that is not an absolute http(s) url is ignored.
 * The domains are read from DomainsManagement (loaded on first use, reset between two requests); this service
 * keeps no state.
 *
 * @template T of object
 *
 * @author Matthieu Beurel <matthieu@austral.dev>
 */
class DomainRedirectResolver
{
  /**
   * @param DomainsManagement<T> $domainsManagement
   */
  public function __construct(
    protected DomainsManagement $domainsManagement
  ) {
  }

  /**
   * resolve
   * Redirection or "not found" for the host of the request, null when the request is served normally.
   *
   * @param Request $request
   *
   * @return DomainRedirect|null
   */
  public function resolve(Request $request): ?DomainRedirect
  {
    $domain = $this->domainsManagement->getDomains()[$request->getHost()] ?? null;
    if (null === $domain)
    {
      return $this->resolveUnknownHost($request);
    }

    $redirectUrl = $domain->getRedirectUrl();
    if (null === $redirectUrl || !$this->isHttpUrl($redirectUrl))
    {
      return null;
    }
    $redirectUrl = rtrim($redirectUrl, '/');
    if ($domain->getRedirectWithUri())
    {
      $redirectUrl .= $request->getPathInfo();
    }

    return DomainRedirect::redirect($redirectUrl);
  }

  /**
   * resolveUnknownHost
   * The host of the request is not an enabled domain of the database.
   *
   * @param Request $request
   *
   * @return DomainRedirect|null
   */
  protected function resolveUnknownHost(Request $request): ?DomainRedirect
  {
    $master = $this->domainsManagement->getDomainMaster();
    if (null !== $master && !$this->isVirtualMaster($master))
    {
      $url = sprintf('%s://%s', $master->getScheme(), $master->getDomain());
      if ($this->isHttpUrl($url))
      {
        return DomainRedirect::redirect($url.$request->getPathInfo());
      }

      return null;
    }

    $realDomains = 0;
    foreach ($this->domainsManagement->getDomainsWithoutVirtual() as $domain)
    {
      if (!$domain->getIsVirtual())
      {
        ++$realDomains;
      }
    }

    return $realDomains > 1 ? DomainRedirect::notFound() : null;
  }

  /**
   * isVirtualMaster
   * True for the master created by DomainsManagement when no domain of the database is the master
   * (its host is the host of the request).
   *
   * @param DomainInterface<T> $master
   *
   * @return bool
   */
  protected function isVirtualMaster(DomainInterface $master): bool
  {
    return $master->getIsVirtual() && DomainsManagement::DOMAIN_ID_MASTER === $master->getId();
  }

  /**
   * isHttpUrl
   * True for an absolute http or https url with a host, without whitespace or control character.
   *
   * @param string $url
   *
   * @return bool
   */
  protected function isHttpUrl(string $url): bool
  {
    if (1 === preg_match('/[\x00-\x20\x7f]/', $url))
    {
      return false;
    }
    $scheme = parse_url($url, PHP_URL_SCHEME);
    $host = parse_url($url, PHP_URL_HOST);

    return is_string($scheme) && in_array(strtolower($scheme), ['http', 'https'], true) && is_string($host) && '' !== $host;
  }
}
