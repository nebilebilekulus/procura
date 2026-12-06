<?php
declare(strict_types=1);

namespace Procura\Core;

use DateTimeInterface;
use RuntimeException;

final class Translator
{
    private const SYSTEM_DEFAULT = 'sr';
    private const SUPPORTED = ['sr', 'en'];
    private static ?self $instance = null;
    private array $catalogues = [];
    private string $locale = self::SYSTEM_DEFAULT;

    private function __construct()
    {
        foreach (self::SUPPORTED as $locale) {
            $directory = PROCURA_ROOT . '/lang/' . $locale;
            if (!is_dir($directory)) {
                throw new CodedRuntimeException('common.error.generic', 'Translation directory is missing: ' . $locale);
            }
            $catalogue = [];
            $iterator = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS)
            );
            foreach ($iterator as $file) {
                if (!$file->isFile() || strtolower($file->getExtension()) !== 'php') {
                    continue;
                }
                $part = require $file->getPathname();
                if (!is_array($part)) {
                    throw new CodedRuntimeException('common.error.generic', 'Translation file must return an array: ' . $file->getPathname());
                }
                foreach ($part as $key => $value) {
                    if (!is_string($key) || $key === '' || array_key_exists($key, $catalogue)) {
                        throw new CodedRuntimeException('common.error.generic', 'Invalid or duplicate translation key in ' . $file->getPathname());
                    }
                    if (!is_string($value) && !is_array($value)) {
                        throw new CodedRuntimeException('common.error.generic', 'Invalid translation value for key: ' . $key);
                    }
                    $catalogue[$key] = $value;
                }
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
        $normalized = self::normalizeLocale($locale);
        $this->locale = $normalized !== null && in_array($normalized, self::SUPPORTED, true)
            ? $normalized : self::SYSTEM_DEFAULT;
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
        return $this->interpolate($message, $parameters);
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
        return $this->interpolate($message, ['count' => $count] + $parameters);
    }

    public function formatNumber(int|float $number, int $decimals = 2): string
    {
        if (class_exists(\NumberFormatter::class)) {
            $formatter = new \NumberFormatter($this->locale === 'sr' ? 'sr_RS' : 'en_US', \NumberFormatter::DECIMAL);
            $formatter->setAttribute(\NumberFormatter::FRACTION_DIGITS, max(0, $decimals));
            $formatted = $formatter->format($number);
            if ($formatted !== false) {
                return $formatted;
            }
        }
        return number_format($number, max(0, $decimals), $this->locale === 'sr' ? ',' : '.', $this->locale === 'sr' ? '.' : ',');
    }

    public function formatDate(DateTimeInterface $date, int $dateType = 2, int $timeType = 0): string
    {
        if (class_exists(\IntlDateFormatter::class)) {
            $formatter = new \IntlDateFormatter($this->locale === 'sr' ? 'sr_RS' : 'en_US', $dateType, $timeType);
            $formatted = $formatter->format($date);
            if ($formatted !== false) {
                return $formatted;
            }
        }
        return $date->format('Y-m-d');
    }

    private function interpolate(string $message, array $parameters): string
    {
        foreach ($parameters as $name => $value) {
            if (is_scalar($value) || $value instanceof \Stringable) {
                $message = str_replace('{' . $name . '}', (string) $value, $message);
            }
        }
        return $message;
    }

    private static function normalizeLocale(?string $locale): ?string
    {
        if ($locale === null || trim($locale) === '') {
            return null;
        }
        return substr(strtolower(str_replace('-', '_', trim($locale))), 0, 2);
    }
}
