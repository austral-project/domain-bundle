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

namespace Austral\DomainBundle\Entity\Traits;

use Austral\Contracts\Domain\FilterByDomainInterface;
use Austral\DomainBundle\Services\DomainsManagement;
use Austral\EntityBundle\Entity\Entity;
use Doctrine\ORM\Mapping as ORM;

/**
 * Austral Filter By Domain Trait.
 *
 * The domain of an entity filtered by domain (FilterByDomainInterface): the column domain_id, as in 3.1 (http-bundle).
 *
 * @template T of object
 *
 * @phpstan-require-implements FilterByDomainInterface
 *
 * @phpstan-require-extends Entity
 *
 * @author Matthieu Beurel <matthieu@austral.dev>
 */
trait FilterByDomainTrait
{
  /**
   * @var string|null
   */
  #[ORM\Column(name: 'domain_id', type: 'string', length: 255, nullable: true)]
  protected ?string $domainId = null;

  /**
   * @return string|null
   */
  public function getDomainId(): ?string
  {
    return $this->domainId;
  }

  /**
   * @param string|null $domainId
   *
   * @return $this
   */
  public function setDomainId(?string $domainId = DomainsManagement::DOMAIN_ID_MASTER): self
  {
    $this->domainId = $domainId;

    return $this;
  }
}
