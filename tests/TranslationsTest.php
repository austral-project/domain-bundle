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

namespace Austral\DomainBundle\Tests;

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Yaml\Yaml;

/**
 * The translations of the bundle: the same keys in English and in French, the keys of the page of the elements to
 * attach in their catalog (ICU for the plurals only).
 */
#[CoversNothing]
final class TranslationsTest extends TestCase
{
  private const string TRANSLATIONS = __DIR__.'/../translations';

  /**
   * @return iterable<string, array{string}>
   */
  public static function domains(): iterable
  {
    yield 'austral' => ['austral'];
    yield 'austral+intl-icu' => ['austral+intl-icu'];
  }

  #[DataProvider('domains')]
  public function testTheSameKeysInEveryLanguage(string $domain): void
  {
    self::assertSame(array_keys($this->values($domain, 'en')), array_keys($this->values($domain, 'fr')));
  }

  /**
   * @return iterable<string, array{string, string}>
   */
  public static function usedKeys(): iterable
  {
    foreach (['confirm', 'confirm_several', 'dashboard.entitled', 'dashboard.link', 'flash.empty', 'flash.invalid', 'flash.none', 'flash.refused', 'flash.no_domain', 'flash.too_many', 'refusals.empty_domains'] as $key)
    {
      yield "austral: {$key}" => ['austral', "domain_unattached.{$key}"];
    }
    foreach (['more', 'flash.reassigned', 'flash.removed'] as $key)
    {
      yield "austral+intl-icu: {$key}" => ['austral+intl-icu', "domain_unattached.{$key}"];
    }
  }

  #[DataProvider('usedKeys')]
  public function testTheKeysUsedByThePage(string $domain, string $key): void
  {
    foreach (['en', 'fr'] as $language)
    {
      self::assertArrayHasKey($key, $this->values($domain, $language), "{$domain}.{$language}");
    }
  }

  /**
   * The alert of the dashboard has no number (DomainReassignment::exists()): a plain text, not in the ICU catalog.
   */
  public function testTheAlertOfTheDashboardHasNoParameter(): void
  {
    foreach (['en', 'fr'] as $language)
    {
      self::assertArrayNotHasKey('domain_unattached.dashboard.entitled', $this->values('austral+intl-icu', $language));
      $text = $this->values('austral', $language)['domain_unattached.dashboard.entitled'] ?? null;
      self::assertIsString($text);
      self::assertStringNotContainsString('%', $text, $language);
      self::assertStringNotContainsString('{', $text, $language);
    }
  }

  /**
   * The message of too many elements gives the most (UnattachedAdmin: %max%); the list gives the number of the others
   * (ICU: count).
   */
  public function testTheParametersOfTheMessages(): void
  {
    foreach (['en', 'fr'] as $language)
    {
      self::assertStringContainsString('%max%', (string) ($this->values('austral', $language)['domain_unattached.flash.too_many'] ?? ''), $language);
      self::assertStringContainsString('{count, plural', (string) ($this->values('austral+intl-icu', $language)['domain_unattached.more'] ?? ''), $language);
    }
  }

  /**
   * The values of a file by key (keys in a tree, never flat keys), sorted by key.
   *
   * @return array<string, mixed>
   */
  private function values(string $domain, string $language): array
  {
    $file = self::TRANSLATIONS."/{$domain}.{$language}.yaml";
    self::assertFileExists($file);
    $values = Yaml::parseFile($file);
    self::assertIsArray($values);
    $flat = $this->flatten($values);
    ksort($flat);

    return $flat;
  }

  /**
   * @param array<mixed> $values
   *
   * @return array<string, mixed>
   */
  private function flatten(array $values, string $prefix = ''): array
  {
    $flat = [];
    foreach ($values as $key => $value)
    {
      self::assertStringNotContainsString('.', (string) $key, "A flat key: {$prefix}{$key}.");
      if (\is_array($value))
      {
        $flat = [...$flat, ...$this->flatten($value, "{$prefix}{$key}.")];
      }
      else
      {
        $flat["{$prefix}{$key}"] = $value;
      }
    }

    return $flat;
  }
}
