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

/**
 * Austral Domain Redirect.
 *
 * Answer of DomainRedirectResolver for a request that must not be served on its host: a permanent redirection
 * (url + status code 301) or "not found" (status code 404, no url). The caller builds the response, for example
 * a RedirectResponse, or throws a NotFoundHttpException when isNotFound() is true.
 *
 * @author Matthieu Beurel <matthieu@austral.dev>
 */
final readonly class DomainRedirect
{
  /**
   * @param string|null $url        absolute http(s) url of the redirection, null when not found
   * @param int         $statusCode 301 or 404
   */
  private function __construct(
    public ?string $url,
    public int $statusCode
  ) {
  }

  /**
   * redirect
   * Permanent redirection to an absolute url.
   *
   * @param string $url
   *
   * @return self
   */
  public static function redirect(string $url): self
  {
    return new self($url, 301);
  }

  /**
   * notFound
   * The host of the request is not a domain of the site.
   *
   * @return self
   */
  public static function notFound(): self
  {
    return new self(null, 404);
  }

  /**
   * isNotFound
   * True when the request must end with a 404 instead of a redirection.
   *
   * @return bool
   *
   * @phpstan-assert-if-false !null $this->url
   */
  public function isNotFound(): bool
  {
    return null === $this->url;
  }
}
