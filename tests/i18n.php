<?php
declare(strict_types=1);

require dirname(__DIR__) . '/app/bootstrap.php';

use Procura\\Core\\Translator;

$translator = Translator::instance();
$checks = [];
$checks['supported_locales'] = Translator::supportedLocales() === ['sr', 'en'];
$checks['user_locale_has_highest_priority'] = Translator::resolveLocale('en', 'sr', 'sr') === 'en';
$checks['organization_locale_is_second_priority'] = Translator::resolveLocale(null, 'en', 'sr') === 'en';
$checks['system_locale_is_fallback'] = Translator::resolveLocale(null, null, 'en') === 'en';
$checks['unsupported_locale_falls_back_to_system'] = Translator::resolveLocale('de', null, 'sr') === 'sr';

$translator->useLocale('en');
$checks['english_catalogue_translation'] = $translator->translate('common.save') === 'Save';
$checks['missing_translation_falls_back_without_exposing_key'] = $translator->translate('missing.translation.key') === 'Tekst nije dostupan.';
$checks['interpolation_replaces_parameters'] = $translator->translate('missing.parameterized', ['count' => 2], 'Count: {count}') === 'Count: 2';
$checks['english_plural_one'] = $translator->plural('common.items', 1) === '1 item';
$checks['english_plural_other'] = $translator->plural('common.items', 4) === '4 items';

$translator->useLocale('sr');
$checks['serbian_plural_one'] = $translator->plural('common.items', 1) === 'Ukupno: 1 stavka';
$checks['serbian_plural_few'] = $translator->plural('common.items', 3) === 'Ukupno: 3 stavke';
$checks['serbian_plural_many'] = $translator->plural('common.items', 5) === 'Ukupno: 5 stavki';
$checks['locale_is_normalized'] = (function () use ($translator): bool {
    $translator->useLocale('en-US');
    return $translator->locale() === 'en';
})();
$checks['invalid_locale_uses_system_default'] = (function () use ($translator): bool {
    $translator->useLocale('de');
    return $translator->locale() === 'sr';
})();
$checks['number_formatting_uses_locale'] = str_contains($translator->formatNumber(1234.5, 1), ',');
$checks['date_formatting_is_available'] = $translator->formatDate(new DateTimeImmutable('2026-12-06')) !== '';

$failed = array_filter($checks, static fn (bool $passed): bool => !$passed);
foreach ($checks as $name => $passed) {
    echo ($passed ? 'PASS ' : 'FAIL ') . $name . PHP_EOL;
}
exit($failed === [] ? 0 : 1);
