<?php

declare(strict_types=1);

namespace Clesson\MCPElemental\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Yaml\Yaml;

/**
 * Ensures every supported language file is complete and matches en.yml.
 *
 * @package Clesson\MCPElemental
 * @subpackage Tests
 */
class TranslationFilesTest extends TestCase
{
    /** Reference locale every other language file is compared against. */
    private const string REFERENCE_LOCALE = 'en';

    /** Locales the module has to ship, see the Silverstripe development standard. */
    private const array SUPPORTED_LOCALES = ['de', 'fr', 'it', 'nl', 'es'];

    /** Matches placeholders such as {title} or {count}. */
    private const string PLACEHOLDER_PATTERN = '/\{\w+\}/';

    /**
     * @return array<string, array{string}>
     */
    public static function locales(): array
    {
        $cases = [];
        foreach (self::SUPPORTED_LOCALES as $locale) {
            $cases[$locale] = [$locale];
        }

        return $cases;
    }

    /**
     * The file has the same namespaces and keys in the same order as en.yml.
     */
    #[DataProvider('locales')]
    public function testHasSameKeysInSameOrder(string $locale): void
    {
        $this->assertSame(
            array_keys($this->flatten(self::REFERENCE_LOCALE)),
            array_keys($this->flatten($locale)),
            sprintf('lang/%s.yml must contain exactly the keys of lang/%s.yml in the same order.', $locale, self::REFERENCE_LOCALE)
        );
    }

    /**
     * Every value is translated and keeps the placeholders of en.yml.
     */
    #[DataProvider('locales')]
    public function testValuesAreFilledAndKeepPlaceholders(string $locale): void
    {
        $reference = $this->flatten(self::REFERENCE_LOCALE);

        foreach ($this->flatten($locale) as $key => $value) {
            $this->assertNotSame('', trim($value), sprintf('%s is empty in lang/%s.yml.', $key, $locale));

            if (!array_key_exists($key, $reference)) {
                continue;
            }

            $this->assertSame(
                $this->placeholders($reference[$key]),
                $this->placeholders($value),
                sprintf('%s in lang/%s.yml must use the same placeholders as lang/%s.yml.', $key, $locale, self::REFERENCE_LOCALE)
            );
        }
    }

    /**
     * Loads a language file and flattens it to "Namespace.KEY" => value.
     *
     * @return array<string, string>
     */
    private function flatten(string $locale): array
    {
        $path = dirname(__DIR__) . '/lang/' . $locale . '.yml';
        $this->assertFileExists($path);

        $data = Yaml::parseFile($path);
        $this->assertIsArray($data);
        $this->assertArrayHasKey($locale, $data, sprintf('lang/%s.yml must start with "%s:".', $locale, $locale));

        $flat = [];
        foreach ($data[$locale] as $namespace => $entries) {
            foreach ($entries as $key => $value) {
                $flat[$namespace . '.' . $key] = (string) $value;
            }
        }

        return $flat;
    }

    /**
     * Returns the sorted, unique placeholders of a string.
     *
     * @return list<string>
     */
    private function placeholders(string $value): array
    {
        preg_match_all(self::PLACEHOLDER_PATTERN, $value, $matches);
        $placeholders = array_values(array_unique($matches[0]));
        sort($placeholders);

        return $placeholders;
    }
}
