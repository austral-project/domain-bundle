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

namespace Austral\DomainBundle\Tests\Fixtures\Admin\Entity;

use Austral\Contracts\Domain\FilterByDomainInterface;
use Austral\DomainBundle\Attribute\DomainFilter;
use Austral\DomainBundle\Entity\Traits\FilterByDomainTrait;
use Austral\EntityBundle\Entity\Entity;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Ramsey\Uuid\Uuid;

/**
 * Entity of several domains, as maker-bundle makes it (DomainCapability): #[DomainFilter] without autoDomainId nor
 * forAllDomainEnabled, the interface and the trait of one domain, and the list of its domains (getDomainIds() /
 * setDomainIds(), json column "domain_ids").
 *
 * @extends Entity<object>
 *
 * @implements FilterByDomainInterface<object>
 */
#[ORM\Table(name: 'test_multi_domain_article')]
#[ORM\Entity]
#[DomainFilter(autoDomainId: false, forAllDomainEnabled: false, autoAttachement: true)]
class MultiDomainArticle extends Entity implements FilterByDomainInterface, \Stringable
{
  /** @use FilterByDomainTrait<object> */
  use FilterByDomainTrait;

  #[ORM\Id]
  #[ORM\Column(type: Types::STRING, length: 40)]
  protected string $id;

  #[ORM\Column(type: Types::STRING, length: 255)]
  protected string $title = '';

  /**
   * @var list<string> Ids of the domains of the entity
   */
  #[ORM\Column(name: 'domain_ids', type: 'json')]
  protected array $domainIds = [];

  /**
   * @param list<string> $domainIds
   */
  public function __construct(string $title = '', array $domainIds = [])
  {
    parent::__construct();
    $this->id = Uuid::uuid4()->toString();
    $this->title = $title;
    $this->domainIds = $domainIds;
  }

  public function __toString(): string
  {
    return $this->title;
  }

  public function getId(): string
  {
    return $this->id;
  }

  public function setId(string $id): static
  {
    $this->id = $id;

    return $this;
  }

  public function getTitle(): string
  {
    return $this->title;
  }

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
  public function setDomainIds(array $domainIds): static
  {
    $this->domainIds = $domainIds;

    return $this;
  }
}
