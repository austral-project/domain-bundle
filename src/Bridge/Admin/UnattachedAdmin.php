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

namespace Austral\DomainBundle\Bridge\Admin;

use Austral\AdminBundle\Admin\Admin;
use Austral\AdminBundle\Event\PageAdminEvent;
use Austral\AdminBundle\Module\Module;
use Austral\AdminBundle\Module\ModuleAction;
use Austral\AdminBundle\Module\ModuleFactory;
use Austral\AdminBundle\Module\ModuleRegistry;
use Austral\AdminBundle\Page\FormPage;
use Austral\AdminBundle\Page\ListConfigurator;
use Austral\AdminBundle\Routing\AdminUrlGenerator;
use Austral\AdminBundle\Security\CsrfGuard;
use Austral\Contracts\Domain\FilterByDomainInterface;
use Austral\DomainBundle\Event\DomainReassignEvent;
use Austral\DomainBundle\Services\DomainReassignment;
use Austral\DomainBundle\Services\DomainsManagement;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Austral Unattached Admin.
 *
 * Page module domain/unattached ("Elements to attach", child of the module of the domains): the elements whose domain
 * does not exist anymore, the elements without domain on a site with several master domains, and the entities of
 * several domains with a domain that does not exist anymore (DomainReassignment), one card by type of element, the
 * roots of the branches only, DomainReassignment::LIST_LIMIT elements read by type at most ("and N others").
 * Rights by type (UnattachedAccess): a type is shown when the user can list one of its admin modules, reattached when
 * he can edit one of them (checked again on the server by reassign()); a type without admin module: ROLE_ROOT only.
 * - index (GET): the list; with the right of the action "reassign", a form by type: the elements chosen (checkboxes)
 *   and the domain they go to (a site, or every domain when the entity allows it); for the entities of several
 *   domains, the action too: replace the unknown domains by the domain chosen, or remove them. Confirmed by the modal
 *   of the design system. An element has a link to its form when the user can edit it and the module lists it: an
 *   element without domain in the variant of the master domain, an entity of several domains in its module (an
 *   unknown domain is listed by no variant);
 * - reassign (POST + CSRF token of the admin, else 405 / 403): DomainReassignment::reassign() changes the elements
 *   chosen and their branch (DomainReassignment::MAX_IDS at most), or nothing when it is refused or the user cannot
 *   edit the type; the messages (keys renamed by a bundle...), then back to the list.
 *
 * @author Matthieu Beurel <matthieu@austral.dev>
 */
final class UnattachedAdmin extends Admin
{
  /**
   * Template of the page.
   */
  public const string TEMPLATE = '@AustralDomain/admin/unattached/unattached.html.twig';

  /**
   * Action (and role) of the reassignment.
   */
  public const string ACTION_REASSIGN = 'reassign';

  /**
   * Field of the form: key of the type of the elements (DomainReassignment::classes()).
   */
  public const string FIELD_GROUP = 'group';

  /**
   * Field of the form: domain chosen (one of DomainReassignment::targets()), empty in MODE_REMOVE.
   */
  public const string FIELD_DOMAIN = 'domain';

  /**
   * Field of the form: ids of the elements chosen (items[]).
   */
  public const string FIELD_ITEMS = 'items';

  /**
   * Field of the form: action (DomainReassignEvent::MODE_REPLACE by default, MODE_REMOVE for the entities of several
   * domains).
   */
  public const string FIELD_MODE = 'mode';

  /**
   * @var int Most messages of refusal shown after a reassignment refused
   */
  private const int MAX_REFUSALS = 5;

  /**
   * UnattachedAdmin constructor
   *
   * @param DomainReassignment<object> $reassignment
   * @param DomainsManagement<object>  $domainsManagement
   * @param UnattachedAccess           $access
   * @param ModuleRegistry             $modules
   * @param ModuleFactory              $moduleFactory
   * @param AdminUrlGenerator          $urls
   * @param CsrfGuard                  $csrf
   * @param TranslatorInterface        $translator
   */
  public function __construct(
    private readonly DomainReassignment $reassignment,
    private readonly DomainsManagement $domainsManagement,
    private readonly UnattachedAccess $access,
    private readonly ModuleRegistry $modules,
    private readonly ModuleFactory $moduleFactory,
    private readonly AdminUrlGenerator $urls,
    private readonly CsrfGuard $csrf,
    private readonly TranslatorInterface $translator,
  ) {
  }

  /**
   * index
   * The elements to attach, by type: the types the user can list only.
   *
   * @param PageAdminEvent $event
   *
   * @return void
   *
   * @throws \Throwable when the mapping cannot be built or a query fails
   */
  public function index(PageAdminEvent $event): void
  {
    $module = $event->getModule();
    $classes = $this->reassignment->classes();
    $groups = [];
    foreach ($this->reassignment->unattached($this->access->canList(...)) as $key => $unattached)
    {
      $objects = $unattached['objects'];
      $class = $classes[$key];
      $multiDomain = $this->reassignment->isMultiDomainClass($class);
      $editModule = $this->editModule($class, $multiDomain);
      $items = [];
      foreach ($objects as $object)
      {
        $domainId = !$multiDomain && $object instanceof FilterByDomainInterface ? $object->getDomainId() : null;
        $items[] = [
          'id' => $object->getId(),
          'label' => ListConfigurator::label($object),
          'domainId' => $domainId,
          // Entity of several domains: its domains that do not exist anymore
          'unknownDomainIds' => $multiDomain ? $this->reassignment->unknownDomainIds($object) : [],
          // An element without domain is listed by the variant of the master domain; an unknown domainId by none
          'url' => null !== $editModule && ($multiDomain || null === $domainId) ? $this->urls->object($editModule, ModuleAction::EDIT, $object) : null,
        ];
      }
      $groups[] = [
        'key' => $key,
        'name' => $this->typeName($class),
        'multiDomain' => $multiDomain,
        'targets' => $this->targetChoices($class),
        'canReassign' => $this->access->canReassign($class),
        'items' => $items,
        // Elements not read (DomainReassignment::LIST_LIMIT)
        'more' => $unattached['more'],
      ];
    }

    $event->setTemplate(self::TEMPLATE)->addVars([
      'groups' => $groups,
      'reassign_url' => $module->isGranted(self::ACTION_REASSIGN) ? $this->urls->module($module, self::ACTION_REASSIGN) : null,
      'multi_domain' => $this->domainsManagement->isMultiDomain(),
      'mode_replace' => DomainReassignEvent::MODE_REPLACE,
      'mode_remove' => DomainReassignEvent::MODE_REMOVE,
    ]);
  }

  /**
   * reassign
   * Changes the domains of the elements chosen and of their branch (POST + CSRF token), then back to the list with the
   * messages.
   *
   * @param PageAdminEvent $event
   *
   * @return void
   *
   * @throws \Throwable when a query or the flush fails
   */
  public function reassign(PageAdminEvent $event): void
  {
    $request = $event->getRequest();
    if (!$request->isMethod('POST'))
    {
      $event->setResponse(new Response('', Response::HTTP_METHOD_NOT_ALLOWED, ['Allow' => 'POST']));

      return;
    }
    $this->csrf->check($request);
    $module = $event->getModule();
    $event->setResponse(new RedirectResponse($this->urls->module($module)));

    $key = $request->request->get(self::FIELD_GROUP);
    $domainId = $request->request->get(self::FIELD_DOMAIN);
    $mode = $request->request->get(self::FIELD_MODE, DomainReassignEvent::MODE_REPLACE);
    $ids = [];
    foreach ($request->request->all(self::FIELD_ITEMS) as $id)
    {
      if (\is_string($id) && '' !== $id)
      {
        $ids[] = $id;
      }
    }
    if ([] === $ids)
    {
      FormPage::flash($request, 'error', 'domain_unattached.flash.empty');

      return;
    }
    if (\count(array_unique($ids)) > DomainReassignment::MAX_IDS)
    {
      FormPage::flash($request, 'error', $this->translator->trans('domain_unattached.flash.too_many', ['%max%' => (string) DomainReassignment::MAX_IDS], ListConfigurator::TRANSLATION_DOMAIN));

      return;
    }
    if (DomainReassignEvent::MODE_REMOVE !== $mode && (!\is_string($domainId) || '' === $domainId))
    {
      FormPage::flash($request, 'error', 'domain_unattached.flash.no_domain');

      return;
    }
    // Checked here, not by catching the exception of reassign(): an exception of the flush is not a wrong choice
    $class = \is_string($key) ? ($this->reassignment->classes()[$key] ?? null) : null;
    $remove = DomainReassignEvent::MODE_REMOVE === $mode;
    $valid = null !== $class && (
      $remove
        ? $this->reassignment->isMultiDomainClass($class)
        : DomainReassignEvent::MODE_REPLACE === $mode && \is_string($domainId) && \array_key_exists($domainId, $this->reassignment->targets($class))
    );
    // The rights by type, checked on the server: EDIT on one of the admin modules of the type (ROLE_ROOT without module)
    if (!$valid || !$this->access->canReassign($class))
    {
      FormPage::flash($request, 'error', 'domain_unattached.flash.invalid');

      return;
    }
    $domainId = !$remove && \is_string($domainId) ? $domainId : null;
    $result = $this->reassignment->reassign($key, $ids, $remove ? DomainReassignEvent::MODE_REMOVE : DomainReassignEvent::MODE_REPLACE, $domainId);
    if ($result->isRefused())
    {
      FormPage::flash($request, 'error', 'domain_unattached.flash.refused');
      foreach (\array_slice($result->getRefusals(), 0, self::MAX_REFUSALS) as $refusal)
      {
        // Translated here (parameters): the layout translates the flashes again, a translated text stays as it is
        FormPage::flash($request, 'error', $this->translator->trans($refusal['reason'], $refusal['parameters'], ListConfigurator::TRANSLATION_DOMAIN));
      }

      return;
    }
    $count = \count($result->getObjects());
    if (0 === $count)
    {
      FormPage::flash($request, 'error', 'domain_unattached.flash.none');

      return;
    }
    FormPage::flash($request, 'success', null === $domainId
      ? $this->translator->trans('domain_unattached.flash.removed', ['count' => $count], ListConfigurator::TRANSLATION_DOMAIN)
      : $this->translator->trans('domain_unattached.flash.reassigned', ['count' => $count, 'domain' => $this->domainName($domainId)], ListConfigurator::TRANSLATION_DOMAIN));
    // The changes made by the bundles (keys renamed by website-bundle...)
    foreach ($result->getNotices() as $notice)
    {
      FormPage::flash($request, 'info', $this->translator->trans($notice['message'], $notice['parameters'], ListConfigurator::TRANSLATION_DOMAIN));
    }
  }

  /**
   * targetChoices
   * The domains an element of a class can go to, as choices of the select of the design system.
   *
   * @param class-string $class
   *
   * @return list<array{value: string, entitled: string}>
   *
   * @throws \Throwable when the mapping cannot be built
   */
  private function targetChoices(string $class): array
  {
    $choices = [];
    foreach (array_keys($this->reassignment->targets($class)) as $domainId)
    {
      $choices[] = ['value' => (string) $domainId, 'entitled' => $this->domainName((string) $domainId)];
    }

    return $choices;
  }

  /**
   * domainName
   * The name of a domain shown to the user.
   *
   * @param string $domainId
   *
   * @return string
   */
  private function domainName(string $domainId): string
  {
    if (DomainsManagement::DOMAIN_ID_FOR_ALL_DOMAINS === $domainId)
    {
      return $this->translator->trans('domains.forAll', [], ListConfigurator::TRANSLATION_DOMAIN);
    }
    $domain = $this->domainsManagement->getDomainById($domainId);
    if (null === $domain || $domain->getIsVirtual())
    {
      return $this->translator->trans('domain_unattached.master', [], ListConfigurator::TRANSLATION_DOMAIN);
    }

    return $domain->getName() ?: $domain->getDomain();
  }

  /**
   * typeName
   * The name of a type of element: the name of its admin module, else the short name of its class.
   *
   * @param class-string $class
   *
   * @return string
   */
  private function typeName(string $class): string
  {
    foreach ($this->modules->findByEntity($class) as $definition)
    {
      return $this->translator->trans('pages.names.'.$definition->getTranslationKey().'.plural', [], ListConfigurator::TRANSLATION_DOMAIN);
    }
    $position = strrpos($class, '\\');

    return false === $position ? $class : substr($class, $position + 1);
  }

  /**
   * editModule
   * The module where the user can edit the elements of a class: for an entity of several domains, its module without
   * variant; else its module in the variant of the master domain, when its only level of variants is the one of the
   * domains. Null when there is none, or the user cannot edit.
   *
   * @param class-string $class
   * @param bool         $multiDomain Entity of several domains
   *
   * @return Module|null
   */
  private function editModule(string $class, bool $multiDomain): ?Module
  {
    if ($multiDomain)
    {
      foreach ($this->modules->findByEntity($class) as $definition)
      {
        if ([] === $definition->getVariantProviders())
        {
          $module = $this->moduleFactory->create($definition);

          return $module->isGranted(ModuleAction::EDIT) ? $module : null;
        }
      }

      return null;
    }
    $masterId = $this->domainsManagement->getDomainMaster()?->getId();
    if (null === $masterId)
    {
      return null;
    }
    foreach ($this->modules->findByEntity($class) as $definition)
    {
      if ([DomainVariantProvider::class] !== $definition->getVariantProviders())
      {
        continue;
      }
      $module = $this->moduleFactory->create($definition);
      foreach ($this->moduleFactory->variants($module, 0) as $variant)
      {
        if ($masterId === ($variant->attributes[DomainVariantProvider::ATTRIBUTE_DOMAIN_ID] ?? null))
        {
          $module = $module->withVariants([$variant]);

          return $module->isGranted(ModuleAction::EDIT) ? $module : null;
        }
      }
    }

    return null;
  }
}
