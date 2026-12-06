<?php
declare(strict_types=1);

namespace Procura\\Core;

use DateTimeInterface;
use IntlDateFormatter;
use NumberFormatter;
use RuntimeException;

/**
 * Central translation and locale-formatting service.
 *
 * Resolution priority: user preference, organization default, system default.
 * Missing translations fall back to the system catalogue and never expose keys.
 */
final class Translator
{
    private const SUPPORTED = ['sr', 'en'];
    private const SYSTEM_DEFAULT = 'sr';
    private static ?self $instance = null;
    private array $catalogues = [];
    private string $locale = self::SYSTEM_DEFAULT;

    private function __construct()
    {
        foreach (self::SUPPORTED as $locale) {
            $file = PROCURA_ROOT . '/lang/' . $locale . '.php';
            if (!is_file($file)) {
                throw new RuntimeException('Translation catalogue is missing: ' . $locale);
            }
            $catalogue = require $file;
            if (!is_array($catalogue)) {
                throw new RuntimeException('Translation catalogue must return an array: ' . $locale);
            }
            $this->catalogues[$locale] = $catalogue;
        }
    }

    public static function instance(): self
    {
        return self::$instance ??= new self();
    }

    public static function supportedLocales(): array
    {
        return self::SUPPORTED;
    }

    public static function resolveLocale(?string $userLocale, ?string $organizationLocale, ?string $systemLocale = null): string
    {
        foreach ([$userLocale, $organizationLocale, $systemLocale, self::SYSTEM_DEFAULT] as $candidate) {
            $normalized = self::normalizeLocale($candidate);
            if ($normalized !== null && in_array($normalized, self::SUPPORTED, true)) {
                return $normalized;
            }
        }
        return self::SYSTEM_DEFAULT;
    }

    public function useLocale(?string $locale): void
    {
        $this->locale = self::normalizeLocale($locale) ?? self::SYSTEM_DEFAULT;
        if (!in_array($this->locale, self::SUPPORTED, true)) {
            $this->locale = self::SYSTEM_DEFAULT;
        }
    }

    public function locale(): string
    {
        return $this->locale;
    }

    public function translate(string $key, array $parameters = [], ?string $fallback = null): string
    {
        $message = $this->catalogues[$this->locale][$key]
            ?? $this->catalogues[self::SYSTEM_DEFAULT][$key]
            ?? $fallback;

        if (!is_string($message) || $message === '') {
            $message = 'Tekst nije dostupan.';
        }

        foreach ($parameters as $name => $value) {
            if (is_scalar($value) || $value instanceof \Stringable) {
                $message = str_replace('{' . $name . '}', (string) $value, $message);
            }
        }
        return $message;
    }

    public function plural(string $key, int|float $count, array $parameters = []): string
    {
        $forms = $this->catalogues[$this->locale][$key]
            ?? $this->catalogues[self::SYSTEM_DEFAULT][$key]
            ?? null;
        if (!is_array($forms)) {
            return $this->translate($key, ['count' => $count] + $parameters);
        }

        $form = $this->locale === 'sr'
            ? ($count === 1 ? 'one' : (($count % 10 >= 2 && $count % 10 <= 4 && ($count % 100 < 12 || $count % 100 > 14)) ? 'few' : 'many'))
            : ($count === 1 ? 'one' : 'other');
        $message = $forms[$form] ?? $forms['other'] ?? $forms['many'] ?? $forms['one'] ?? null;
        if (!is_string($message)) {
            return 'Tekst nije dostupan.';
        }
        return str_replace('{count}', (string) $count, $message);
    }

    public function formatNumber(int|float $number, int $decimals = 2): string
    {
        if (class_exists(NumberFormatter::class)) {
            $formatter = new NumberFormatter($this->locale === 'sr' ? 'sr_RS' : 'en_US', NumberFormatter::DECIMAL);
            $formatter->setAttribute(NumberFormatter::FRACTION_DIGITS, max(0, $decimals));
            return $formatter->format($number) ?: (string) $number;
        }
        return number_format($number, max(0, $decimals), $this->locale === 'sr' ? ',' : '.', $this->locale === 'sr' ? '.' : ',');
    }

    public function formatDate(DateTimeInterface $date, int $dateType = IntlDateFormatter::MEDIUM, int $timeType = IntlDateFormatter::NONE): string
    {
        if (class_exists(IntlDateFormatter::class)) {
            $formatter = new IntlDateFormatter($this->locale === 'sr' ? 'sr_RS' : 'en_US', $dateType, $timeType);
            return $formatter->format($date) ?: $date->format('Y-m-d');
        }
        return $date->format('Y-m-d');
    }

    private static function normalizeLocale(?string $locale): ?string
    {
        if ($locale === null || trim($locale) === '') {
            return null;
        }
        $locale = strtolower(str_replace('-', '_', trim($locale)));
        return substr($locale, 0, 2);
    }
}
