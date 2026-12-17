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

namespace Austral\DomainBundle\Tests\Fixtures;

use Austral\EntityBundle\Entity\Entity;

/**
 * Entity filtered by several domains (#[DomainFilter(autoDomainId: false)]): its domains are getDomainIds().
 *
 * @extends Entity<object>
 */
final class TestMultiDomainEntity extends Entity
{
  /**
   * @var list<string>
   */
  private array $domainIds = [];

  /**
   * @return list<string>
   */
  public function getDomainIds(): array
  {
    return $this->domainIds;
  }

  /**
   * @param list<string> $domainIds
   *
   * @return $this
   */
  public function setDomainIds(array $domainIds): self
  {
    $this->domainIds = $domainIds;

    return $this;
  }
}
