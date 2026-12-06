<?php
declare(strict_types=1);

require dirname(__DIR__) . '/app/bootstrap.php';

use Procura\Core\Translator;
use Procura\Core\ErrorPresenter;
use Procura\Core\CodedInvalidArgumentException;
use Procura\Core\CodedRuntimeException;
use Procura\Core\Decimal;

$translator = Translator::instance();
$checks = [];
$indexSource = file_get_contents(PROCURA_ROOT . '/public/index.php');
$checks['csp_pages_use_external_actions_without_inline_event_handlers'] = is_string($indexSource)
    && preg_match('/\\son(?:click|submit|change|input|keydown|keyup|blur|focus)\\s*=/i', $indexSource) === 0
    && str_contains($indexSource, 'data-confirm="')
    && str_contains($indexSource, 'data-action="print"')
    && str_contains($indexSource, '/assets/app-actions.js')
    && is_file(PROCURA_ROOT . '/public/assets/app-actions.js');
$checks['catalogue_import_screen_has_complete_translations'] = (function () use ($translator, $indexSource): bool {
    if (!is_string($indexSource)) { return false; }
    $cases = [
        ["Fajl je sačuvan u privremenu evidenciju. Aktivni šifarnik nije menjan.", "import.notice.catalog_staged"],
        ["Mapiranje reda je sačuvano; prethodno odobrenje je poništeno.", "import.notice.row_resolved"],
        ["Tačna verzija uvozne serije je odobrena.", "import.notice.batch_approved"],
        ["U katalog je upisano", "import.notice.products_applied"],
        ["Učitaj Excel katalog", "import.catalog.upload_title"],
        ["Prihvata se XLSX do 10 MB sa radnim listom ARTIKLI i očekivanim kolonama iz Be Well prototipa.", "import.catalog.upload_help"],
        ["Excel fajl (.xlsx)", "import.file.label"],
        ["Učitaj i proveri", "import.catalog.upload_button"],
        ["Uvozne serije", "import.batches.title"],
        ["Fajl", "import.table.file"],
        ["Vreme", "import.table.time"],
        ["Status", "import.table.status"],
        ["Ukupno", "import.table.total"],
        ["Ispravni", "import.table.valid"],
        ["Upozorenja", "import.table.warnings"],
        ["Blokirani", "import.table.blocked"],
        ["Još nema učitanih fajlova.", "import.empty.catalog_batches"],
        ["Izaberi jedinicu mere", "import.option.unit"],
        ["Izaberi kategoriju ili bez kategorije", "import.option.category"],
        ["Bez kategorije", "import.option.no_category"],
        ["Izaberi dobavljača", "import.option.supplier"],
        ["Mapiranje potvrđeno", "import.mapping.confirmed"],
        ["Izaberite status", "import.status.choose"],
        ["Aktivan", "import.status.active"],
        ["Neaktivan", "import.status.inactive"],
        ["Kategorija", "import.mapping.category"],
        ["Jedinica mere", "import.mapping.unit"],
        ["Dobavljač", "import.mapping.supplier"],
        ["Izaberite odluku", "import.mapping.supplier_decision"],
        ["Nema dobavljača / ne povezuj", "import.mapping.no_supplier"],
        ["Poveži sa postojećim dobavljačem", "import.mapping.link_supplier"],
        ["Status artikla", "import.mapping.item_status"],
        ["Potvrdi mapiranje", "import.mapping.confirm"],
        ["Pregled i mapiranje uvozne serije", "import.preview.title"],
        ["Radni list:", "import.preview.sheet"],
        ["Verzija:", "import.preview.version"],
        ["Ukupno:", "import.preview.total"],
        ["Ispravni:", "import.preview.valid"],
        ["Upozorenja:", "import.preview.warnings"],
        ["Blokirani:", "import.preview.blocked"],
        ["Mapiranje ne kreira dobavljačka pakovanja niti pretpostavlja konverzije. Dobavljačke veze i pakovanja uređuju se zasebno nakon uvoza.", "import.preview.mapping_note"],
        ["Excel red", "import.preview.excel_row"],
        ["Izvorni ID", "import.preview.source_id"],
        ["Naziv", "import.preview.name"],
        ["Kategorija iz izvora", "import.preview.source_category"],
        ["Dobavljač iz izvora", "import.preview.source_supplier"],
        ["JM iz izvora", "import.preview.source_unit"],
        ["Aktivan iz izvora", "import.preview.source_active"],
        ["Provera", "import.preview.check"],
        ["Mapiranje", "import.preview.mapping"],
        ["Nema redova za prikaz.", "import.preview.no_rows"],
        ["Odobravanje", "import.approval.title"],
        ["Odobrava se tačno verzija", "import.approval.exact_version"],
        ["Svaka naknadna izmena mapiranja poništava odobrenje.", "import.approval.invalidate"],
        ["Odobri ovu verziju", "import.approval.button"],
        ["Primena", "import.apply.title"],
        ["Primena kreira nove proizvode u jednoj transakciji. Ako jedan red ne prođe, cela transakcija se vraća.", "import.apply.atomic"],
        ["Primeni u aktivni katalog", "import.apply.button"],
        ["Proizvodi", "dashboard.menu.products"],
        ["Kategorije", "dashboard.menu.categories"],
        ["Dobavljači", "suppliers.title"],
        ["Kontrolna tabla", "common.dashboard"],
        ["Uvoz kataloga", "dashboard.menu.import"],
    ];
    foreach (['sr', 'en'] as $locale) {
        $translator->useLocale($locale);
        foreach ($cases as [$sourceText, $key]) {
            $mapping = '"' . $sourceText . '" => Html::escape($translator->translate("' . $key . '"))';
            if (!str_contains($indexSource, $mapping) || $translator->translate($key) === 'Tekst nije dostupan.') {
                return false;
            }
        }
    }
    return true;
})();
$checks['supported_locales'] = Translator::supportedLocales() === ['sr', 'en'];
$checks['modular_language_directories_exist'] = is_dir(PROCURA_ROOT . '/lang/sr') && is_dir(PROCURA_ROOT . '/lang/en');
$checks['legacy_flat_catalogues_removed'] = !is_file(PROCURA_ROOT . '/lang/sr.php') && !is_file(PROCURA_ROOT . '/lang/en.php');
$checks['translation_file_is_discovered_recursively'] = $translator->translate('common.save') === 'Sačuvaj';
$loadKeys = static function (string $directory): array {
    $keys = [];
    $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS));
    foreach ($iterator as $file) {
        if (!$file->isFile() || strtolower($file->getExtension()) !== 'php') { continue; }
        $part = require $file->getPathname();
        if (!is_array($part)) { throw new RuntimeException('Invalid translation file: ' . $file->getPathname()); }
        foreach ($part as $key => $_value) {
            if (isset($keys[$key])) { throw new RuntimeException('Duplicate translation key: ' . $key); }
            $keys[$key] = true;
        }
    }
    return $keys;
};
$srKeys = $loadKeys(PROCURA_ROOT . '/lang/sr');
$enKeys = $loadKeys(PROCURA_ROOT . '/lang/en');
$checks['language_catalogues_have_matching_keys'] = array_keys($srKeys) === array_keys($enKeys) || (array_diff_key($srKeys, $enKeys) === [] && array_diff_key($enKeys, $srKeys) === []);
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

$checks['invalid_argument_is_presented_as_localized_validation'] = (function () use ($translator): bool {
    $translator->useLocale('en');
    return \Procura\Core\ErrorPresenter::message(new InvalidArgumentException('internal validation detail')) === 'Please check the entered information.';
})();
$checks['technical_exception_is_not_exposed'] = (function () use ($translator): bool {
    $translator->useLocale('en');
    $message = \Procura\Core\ErrorPresenter::message(new RuntimeException('SQLSTATE[HY000] private database detail'));
    return $message === 'An error occurred. Please try again or contact an administrator.'
        && !str_contains($message, 'SQLSTATE')
        && !str_contains($message, 'private database detail');
})();
$checks['known_business_error_is_translated'] = (function () use ($translator): bool {
    $translator->useLocale('en');
    return \Procura\Core\ErrorPresenter::message(new CodedInvalidArgumentException('requisition.error.base_unit_mismatch', 'Diagnostic text is not used for translation.'))
        === 'The requisition unit must match the product base unit.';
})();
$indexSource = file_get_contents(PROCURA_ROOT . '/public/index.php');
$checks['public_routes_do_not_expose_raw_exception_messages'] = is_string($indexSource)
    && !str_contains($indexSource, '$exception->getMessage()')
    && str_contains($indexSource, 'ErrorPresenter::message($exception)');
$checks['unknown_error_code_uses_safe_generic_message'] = (function () use ($translator): bool {
    $translator->useLocale('en');
    return \Procura\Core\ErrorPresenter::messageForCode('SQLSTATE[HY000] injected text')
        === 'An error occurred. Please try again or contact an administrator.';
})();
$checks['authorization_services_use_typed_error_codes'] = (function (): bool {
    $paths = [
        '/app/Purchasing/PurchaseOrderService.php',
        '/app/Suppliers/SupplierService.php',
        '/app/Suppliers/SupplierImportService.php',
        '/app/Requisitions/RequisitionService.php',
        '/app/Receiving/DeliveryService.php',
        '/app/Catalog/CatalogService.php',
        '/app/Catalog/CatalogImportService.php',
        '/app/Admin/AdminService.php',
    ];
    foreach ($paths as $path) {
        $source = file_get_contents(PROCURA_ROOT . $path);
        if (!is_string($source) || !str_contains($source, 'new CodedRuntimeException(')) { return false; }
    }
    return true;
})();
$checks['purchase_order_authorization_uses_typed_error_codes'] = (function (): bool {
    $source = file_get_contents(PROCURA_ROOT . '/app/Purchasing/PurchaseOrderService.php');
    return is_string($source)
        && str_contains($source, "new CodedRuntimeException('common.error.forbidden'")
        && str_contains($source, "new CodedRuntimeException('purchase_order.error.cancel_forbidden'");
})();
$checks['decimal_validation_uses_stable_error_codes'] = (function (): bool {
    try {
        Decimal::normalize([]);
        return false;
    } catch (Throwable $exception) {
        if (ErrorPresenter::code($exception) !== 'common.error.quantity_numeric') { return false; }
    }
    try {
        Decimal::normalize('1234567890123456');
        return false;
    } catch (Throwable $exception) {
        return ErrorPresenter::code($exception) === 'common.error.quantity_precision';
    }
})();
$checks['password_policy_uses_stable_allowlisted_codes'] = (function (): bool {
    $base = ['minimum_length' => 8, 'require_uppercase' => 1, 'require_lowercase' => 1, 'require_number' => 1, 'require_symbol' => 1];
    $cases = [
        ['short', 'admin.error.password_policy_min_length'],
        ['lowercase1!', 'admin.error.password_policy_uppercase'],
        ['UPPERCASE1!', 'admin.error.password_policy_lowercase'],
        ['NoNumber!!', 'admin.error.password_policy_number'],
        ['NoSymbol123', 'admin.error.password_policy_symbol'],
    ];
    foreach ($cases as [$password, $expectedCode]) {
        try {
            \Procura\Auth\PasswordPolicy::assertValid($password, $base);
            return false;
        } catch (CodedInvalidArgumentException $exception) {
            if (ErrorPresenter::code($exception) !== $expectedCode) { return false; }
        }
    }
    return true;
})();
$checks['typed_validation_exceptions_use_stable_allowlisted_codes'] = ErrorPresenter::code(
    new CodedInvalidArgumentException('requisition.error.line_count', 'A diagnostic string that must not control the code.')
) === 'requisition.error.line_count'
    && ErrorPresenter::code(
        new CodedInvalidArgumentException('unregistered.error.code', 'Unknown code.')
    ) === 'common.error.generic';
$checks['typed_runtime_exceptions_use_stable_allowlisted_codes'] = ErrorPresenter::code(
    new \Procura\Core\CodedRuntimeException('catalog.error.product_not_found', 'Diagnostic text must not determine the code.')
) === 'catalog.error.product_not_found'
    && ErrorPresenter::code(
        new \Procura\Core\CodedRuntimeException('unregistered.error.code', 'Unknown code.')
    ) === 'common.error.generic';
$checks['error_presenter_returns_stable_code'] = (function () use ($translator): bool {
    $translator->useLocale('en');
    return \Procura\Core\ErrorPresenter::code(new InvalidArgumentException('private validation details'))
        === 'common.error.validation';
})();
$checks['public_error_query_parameters_are_allowlisted'] = is_string($indexSource)
    && str_contains($indexSource, 'ErrorPresenter::messageForCode((string) $_GET[\'error\'])')
    && !str_contains($indexSource, 'Html::escape((string) $_GET[\'error\'])');
$checks['operational_validation_messages_are_translated'] = (function () use ($translator): bool {
    $cases = [
        ['A requisition must contain between 1 and 100 lines.', 'requisition.error.line_count', 'Trebovanje mora da sadrži između 1 i 100 stavki.', 'A requisition must contain between 1 and 100 lines.'],
        ['A purchase order must contain between 1 and 100 lines.', 'purchase_order.error.line_count', 'Porudžbenica mora da sadrži između 1 i 100 stavki.', 'A purchase order must contain between 1 and 100 lines.'],
        ['Received quantity exceeds the outstanding purchase-order quantity.', 'delivery.error.quantity_exceeds_order', 'Primljena količina prelazi preostalu količinu po porudžbenici.', 'The received quantity exceeds the outstanding purchase-order quantity.'],
    ];
    foreach (['sr', 'en'] as $locale) {
        $translator->useLocale($locale);
        foreach ($cases as [$source, $key, $sr, $en]) {
            $expected = $locale === 'sr' ? $sr : $en;
            if (\Procura\Core\ErrorPresenter::message(new CodedInvalidArgumentException($key, $source)) !== $expected) {
                return false;
            }
        }
    }
    return true;
})();
$checks['permission_exceptions_use_forbidden_message'] = (function () use ($translator): bool {
    $translator->useLocale('en');
    return \Procura\Core\ErrorPresenter::code(new CodedRuntimeException('common.error.forbidden', 'Diagnostic authorization detail.'))
        === 'common.error.forbidden';
})();
$allowedErrorCodes = (new ReflectionClass(ErrorPresenter::class))->getConstant('ALLOWED_CODES');
$checks['every_allowed_error_code_has_both_locale_translations'] = count(array_filter(
    $allowedErrorCodes,
    static fn (string $code): bool => !isset($srKeys[$code], $enKeys[$code])
)) === 0;
$checks['service_and_route_exceptions_use_stable_codes'] = (function () use ($allowedErrorCodes): bool {
    $paths = [
        'public/index.php',
        'app/Core/Decimal.php',
        'app/Core/Database.php',
        'app/Core/Session.php',
        'app/Core/Translator.php',
        'app/Core/Config.php',
        'app/Auth/PasswordPolicy.php',
        'app/Auth/LoginThrottle.php',
        'app/Audit/AuditLogger.php',
        'app/Admin/AdminService.php',
        'app/Catalog/CatalogImportService.php',
        'app/Catalog/CatalogService.php',
        'app/Catalog/ProductMediaService.php',
        'app/Catalog/ProductSearchService.php',
        'app/Purchasing/PurchaseOrderService.php',
        'app/Receiving/DeliveryConfirmationService.php',
        'app/Receiving/DeliveryService.php',
        'app/Requisitions/RequisitionService.php',
        'app/Suppliers/SupplierImportService.php',
        'app/Suppliers/SupplierService.php',
    ];
    $untypedExceptionPattern = <<<'REGEX'
/throw\s+new\s+(?:\\)?(?:[A-Za-z_][A-Za-z0-9_]*\\)*(?:InvalidArgumentException|RuntimeException)\s*\(/
REGEX;
    $regexGuardCases = [
        'throw new RuntimeException("x");',
        'throw new \RuntimeException("x");',
        'throw new \InvalidArgumentException("x");',
        'throw new Vendor\RuntimeException("x");',
        'throw new \Vendor\InvalidArgumentException("x");',
    ];
    foreach ($regexGuardCases as $case) {
        if (preg_match($untypedExceptionPattern, $case) !== 1) { return false; }
    }

    $untypedExceptionPattern = <<<'REGEX'
/throw\s+new\s+(?:\\)?(?:[A-Za-z_][A-Za-z0-9_]*\\)*(?:InvalidArgumentException|RuntimeException)\s*\(/
REGEX;
    $regexGuardCases = [
        'throw new RuntimeException("x");',
        'throw new \RuntimeException("x");',
        'throw new \InvalidArgumentException("x");',
        'throw new Vendor\RuntimeException("x");',
        'throw new \Vendor\InvalidArgumentException("x");',
    ];
    foreach ($regexGuardCases as $case) {
        if (preg_match($untypedExceptionPattern, $case) !== 1) { return false; }
    }

    $foundCodes = [];
    foreach ($paths as $relative) {
        $source = file_get_contents(PROCURA_ROOT . '/' . $relative);
        if (!is_string($source) || preg_match($untypedExceptionPattern, $source) === 1) {
            return false;
        }
        preg_match_all('/new Coded(?:InvalidArgument|Runtime)Exception\(\s*[\'"]([^\'"]+)[\'"]/', $source, $matches);
        foreach ($matches[1] as $code) { $foundCodes[$code] = true; }
    }
    if ($foundCodes === []) { return false; }
    foreach (array_keys($foundCodes) as $code) {
        if (!in_array($code, $allowedErrorCodes, true)) { return false; }
    }
    return true;
})();
$checks['authentication_ui_translations_exist'] = (function () use ($translator): bool {
    $translator->useLocale('sr');
    $serbian = [
        'auth.login_title' => 'Prijava',
        'auth.login_description' => 'Pristup sistemu za upravljanje nabavkom.',
        'auth.login_failed' => 'Prijava nije uspela. Proverite podatke ili pokušajte kasnije.',
        'auth.select_organization' => 'Izbor organizacije',
    ];
    foreach ($serbian as $key => $expected) {
        if ($translator->translate($key) !== $expected) { return false; }
    }
    $translator->useLocale('en');
    return $translator->translate('auth.login_title') === 'Sign in'
        && $translator->translate('auth.select_organization') === 'Select organization';
})();
$authSource = file_get_contents(PROCURA_ROOT . '/public/index.php');
$checks['language_validation_messages_exist_in_both_locales'] = (function () use ($translator): bool {
    $translator->useLocale('sr');
    $serbian = $translator->translate('common.error.invalid_language_title') === 'Neispravan jezik'
        && $translator->translate('common.error.invalid_language') === 'Izabrani jezik nije podržan.';
    $translator->useLocale('en');
    return $serbian
        && $translator->translate('common.error.invalid_language_title') === 'Invalid language'
        && $translator->translate('common.error.invalid_language') === 'The selected language is not supported.';
})();
$checks['requisition_javascript_uses_localized_data_attributes'] = (function () use ($translator): bool {
    $script = file_get_contents(PROCURA_ROOT . '/public/assets/requisitions.js');
    $page = file_get_contents(PROCURA_ROOT . '/public/index.php');
    return is_string($script) && is_string($page)
        && !str_contains($script, 'Nema odgovarajućih proizvoda.')
        && !str_contains($script, 'Izaberite proizvod iz ponuđenih rezultata.')
        && !str_contains($script, 'Ukloni stavku')
        && str_contains($page, "data-no-results=")
        && str_contains($page, "translate('requisition.search.no_results')");
})();
$checks['requisition_javascript_messages_exist_in_both_locales'] = (function () use ($translator): bool {
    $translator->useLocale('sr');
    $sr = $translator->translate('requisition.search.no_results') === 'Nema odgovarajućih proizvoda.'
        && $translator->translate('requisition.search.select_product') === 'Izaberite proizvod iz ponuđenih rezultata.'
        && $translator->translate('requisition.form.remove_line') === 'Ukloni stavku';
    $translator->useLocale('en');
    return $sr
        && $translator->translate('requisition.search.no_results') === 'No matching products found.'
        && $translator->translate('requisition.search.select_product') === 'Select a product from the suggestions.'
        && $translator->translate('requisition.form.remove_line') === 'Remove line';
})();
$checks['access_denied_pages_use_translator'] = (function () use ($translator): bool {
    $translator->useLocale('sr');
    $serbian = $translator->translate('common.access_denied_title') === 'Pristup nije dozvoljen';
    $translator->useLocale('en');
    return $serbian && $translator->translate('common.access_denied_title') === 'Access denied';
})();
$checks['common_form_expiry_pages_use_translator'] = is_string($authSource)
    && !str_contains($authSource, "renderPage('Istekla forma'")
    && str_contains($authSource, "translate('common.form_expired_message')");
$checks['authentication_ui_uses_translator'] = is_string($authSource)
    && str_contains($authSource, "translate('auth.login_title')")
    && str_contains($authSource, "translate('auth.select_organization')")
    && !str_contains($authSource, "Pristup sistemu za upravljanje nabavkom.");
$checks['catalog_list_ui_uses_translator'] = (function () use ($translator): bool {
    $source = file_get_contents(PROCURA_ROOT . '/public/index.php');
    if (!is_string($source)) { return false; }
    $start = strpos($source, '// Product catalog administration.');
    $end = strpos($source, '// Purchase order register', $start === false ? 0 : $start);
    if ($start === false || $end === false) { return false; }
    $block = substr($source, $start, $end - $start);
    foreach (['Spoljni link</a>', 'Aktivan</span>', 'Izmeni</a>', 'Deaktiviraj</button>', 'Nema aktivnih proizvoda.', 'Neaktivan</span>', 'Promene su sačuvane.', 'Proizvod je deaktiviran. Istorija je sačuvana.', 'Šifarnik proizvoda</h2>', 'Organizacija: <strong>', 'Kontrolna tabla</a>', 'Odjava</button>', 'Aktivni proizvodi (', 'Pretraga: šifra, naziv, kategorija, barkod', 'Pretraži</button>', 'Poništi</a>', '<th>Šifra</th>', 'Neaktivni proizvodi (', 'Nema neaktivnih proizvoda.'] as $literal) {
        if (str_contains($block, $literal)) { return false; }
    }
    foreach (['catalog.title', 'catalog.external_link', 'catalog.status.active', 'catalog.status.inactive', 'catalog.action.edit', 'catalog.action.deactivate', 'catalog.empty.active', 'catalog.empty.inactive', 'catalog.notice.saved', 'catalog.notice.deactivated', 'catalog.logout', 'catalog.section.active', 'catalog.section.inactive', 'catalog.search.placeholder', 'catalog.search.submit', 'catalog.search.clear', 'catalog.table.sku', 'catalog.table.product', 'catalog.table.category', 'catalog.table.unit', 'common.organization', 'common.dashboard', 'common.status', 'common.actions'] as $key) {
        if (!str_contains($block, "translate('" . $key . "')")) { return false; }
    }
    $translator->useLocale('sr');
    $sr = $translator->translate('catalog.title') === 'Šifarnik proizvoda'
        && $translator->translate('catalog.status.active') === 'Aktivan'
        && $translator->translate('catalog.search.submit') === 'Pretraži';
    $translator->useLocale('en');
    return $sr
        && $translator->translate('catalog.title') === 'Product catalogue'
        && $translator->translate('catalog.status.active') === 'Active'
        && $translator->translate('catalog.search.submit') === 'Search';
})();
$checks['catalog_product_form_ui_uses_translator'] = (function () use ($translator): bool {
    $source = file_get_contents(PROCURA_ROOT . '/public/index.php');
    if (!is_string($source)) { return false; }
    $start = strpos($source, '        $editForm = \'\';');
    $end = strpos($source, '$aliasManager = \'\';', $start === false ? 0 : $start);
    if ($start === false || $end === false) { return false; }
    $block = substr($source, $start, $end - $start);
    foreach (['Izmena proizvoda', 'Novi proizvod', 'Naziv proizvoda', 'Šifra (ne menja se kasnije)', 'Osnovna jedinica mere', 'Fotografija proizvoda (JPEG, PNG ili WebP; do 5 MB)', 'Postoji fotografija.', 'Ukloni postojeću fotografiju', 'Eksterni link proizvoda', 'Sačuvaj izmene', 'Dodaj proizvod', 'Odustani', 'Bez kategorije'] as $literal) {
        if (str_contains($block, $literal)) { return false; }
    }
    foreach (['edit_title', 'new_title', 'name', 'sku_new', 'sku', 'category', 'unit', 'barcode', 'description', 'image', 'image_exists', 'remove_image', 'external_url', 'save', 'add', 'cancel'] as $key) {
        if (!str_contains($block, "translate('catalog.form." . $key . "')")) { return false; }
    }
    if (!str_contains($source, "\$options = '<option value=\"\">' . Html::escape(Translator::instance()->translate('catalog.form.no_category'))")) { return false; }
    $translator->useLocale('sr');
    $sr = $translator->translate('catalog.form.edit_title') === 'Izmena proizvoda'
        && $translator->translate('catalog.form.image') === 'Fotografija proizvoda (JPEG, PNG ili WebP; do 5 MB)'
        && $translator->translate('catalog.form.cancel') === 'Odustani';
    $translator->useLocale('en');
    return $sr
        && $translator->translate('catalog.form.edit_title') === 'Edit product'
        && $translator->translate('catalog.form.image') === 'Product image (JPEG, PNG or WebP; up to 5 MB)'
        && $translator->translate('catalog.form.cancel') === 'Cancel';
})();
$checks['category_ui_uses_translator'] = (function () use ($translator): bool {
    $source = file_get_contents(PROCURA_ROOT . '/public/index.php');
    if (!is_string($source)) { return false; }
    $start = strpos($source, 'if ($path === \'/categories\' && $method === \'GET\') {');
    $end = strpos($source, '// Product catalog administration.', $start === false ? 0 : $start);
    if ($start === false || $end === false) { return false; }
    $block = substr($source, $start, $end - $start);
    foreach (['Bez nadređene kategorije', 'Aktivna</span>', 'Neaktivna</span>', 'Izmeni</a>', 'Deaktiviraj</button>', 'Izmena kategorije', 'Nova kategorija', 'Šifarnik kategorija', 'Nema kategorija.', 'Organizacija:'] as $literal) {
        if (str_contains($block, $literal)) { return false; }
    }
    foreach (['category.parent_none', 'category.status.active', 'category.status.inactive', 'category.action.edit', 'category.action.deactivate', 'category.form.edit_title', 'category.form.new_title', 'category.title', 'category.empty', 'common.organization'] as $key) {
        if (!str_contains($block, "translate('" . $key . "')")) { return false; }
    }
    $translator->useLocale('sr');
    $sr = $translator->translate('category.title') === 'Šifarnik kategorija' && $translator->translate('category.status.active') === 'Aktivna';
    $translator->useLocale('en');
    return $sr && $translator->translate('category.title') === 'Category catalogue' && $translator->translate('category.status.active') === 'Active';
})();
$checks['dashboard_user_fallback_is_localized'] = (function () use ($translator, $srKeys, $enKeys): bool {
    if (!isset($srKeys['dashboard.user_fallback'], $enKeys['dashboard.user_fallback'])) { return false; }
    $translator->useLocale('sr');
    $sr = $translator->translate('dashboard.user_fallback') === 'Korisnik';
    $translator->useLocale('en');
    return $sr && $translator->translate('dashboard.user_fallback') === 'User';
})();
$checks['dashboard_and_admin_translation_keys_exist_in_both_locales'] = (function () use ($translator, $srKeys, $enKeys): bool {
    $required = ['admin.title', 'admin.language.organization_title', 'admin.password.title', 'admin.permissions.title', 'admin.create.title', 'admin.members.title', 'dashboard.welcome', 'dashboard.language.automatic', 'dashboard.menu.procurement', 'dashboard.menu.receiving', 'dashboard.menu.admin'];
    foreach ($required as $key) { if (!isset($srKeys[$key], $enKeys[$key])) { return false; } }
    $translator->useLocale('sr');
    $sr = $translator->translate('admin.title') === 'Administracija korisnika' && $translator->translate('dashboard.welcome') === 'Dobro došli' && $translator->translate('dashboard.menu.procurement') === 'Nabavni pregled';
    $translator->useLocale('en');
    return $sr && $translator->translate('admin.title') === 'User administration' && $translator->translate('dashboard.welcome') === 'Welcome' && $translator->translate('dashboard.menu.procurement') === 'Procurement overview';
})();
$checks['dashboard_and_admin_render_through_localization_helper'] = is_string($indexSource)
    && str_contains($indexSource, 'function translateUiMarkup(string $html): string')
    && str_contains($indexSource, "renderPage(Translator::instance()->translate('admin.title'), translateUiMarkup(\$content), true)")
    && str_contains($indexSource, "renderPage(Translator::instance()->translate('common.dashboard'), translateUiMarkup(\$dashboard), true)")
    && str_contains($indexSource, 'translate("admin.language.organization_title")')
    && str_contains($indexSource, "translate('dashboard.menu.procurement')");
$checks['catalogue_and_supplier_import_screens_use_translated_ui'] = is_string($indexSource)
    && str_contains($indexSource, "renderPage(Translator::instance()->translate('dashboard.menu.import'), \$content, true)")
    && str_contains($indexSource, "renderPage(Translator::instance()->translate('suppliers.title'), \$content, true)")
    && str_contains($indexSource, "renderPage(Translator::instance()->translate('supplier_import.title'), \$content, true)")
    && str_contains($indexSource, 'translate("import.catalog.upload_title")')
    && str_contains($indexSource, 'translate("supplier_import.upload_title")');
$checks['import_and_supplier_translation_keys_exist_in_both_locales'] = (function () use ($translator, $srKeys, $enKeys): bool {
    $required = [
        'import.catalog.upload_title', 'import.catalog.upload_help', 'import.preview.mapping_note',
        'import.approval.button', 'import.apply.button', 'suppliers.title', 'suppliers.new.title',
        'suppliers.mapping.edit_title', 'suppliers.table.active', 'supplier_import.title',
        'supplier_import.upload_help', 'supplier_import.status.matched', 'supplier_import.explanation',
        'supplier_import.apply.button', 'supplier_import.label.pib', 'supplier_import.label.active',
    ];
    foreach ($required as $key) { if (!isset($srKeys[$key], $enKeys[$key])) { return false; } }
    $translator->useLocale('sr');
    $sr = $translator->translate('suppliers.title') === 'Dobavljači i veze proizvoda'
        && $translator->translate('supplier_import.status.manual') === 'Ručna provera'
        && $translator->translate('import.apply.button') === 'Primeni u aktivni katalog';
    $translator->useLocale('en');
    return $sr && $translator->translate('suppliers.title') === 'Suppliers and product links'
        && $translator->translate('supplier_import.status.manual') === 'Manual review'
        && $translator->translate('import.apply.button') === 'Apply to active catalogue';
})();
$checks['remaining_purchase_order_and_import_labels_are_localized'] = (function () use ($translator, $srKeys, $enKeys): bool {
    $required = ['po.created_label', 'po.sent_label', 'po.new.choose_supplier', 'supplier_import.approval.title', 'supplier_import.apply.title', 'delivery.notice.received', 'procurement.supplier.ambiguous', 'procurement.supplier.not_linked', 'catalog.no_sku'];
    foreach ($required as $key) { if (!isset($srKeys[$key], $enKeys[$key])) { return false; } }
    $translator->useLocale('sr');
    $sr = $translator->translate('po.created_label') === 'Kreirano:'
        && $translator->translate('supplier_import.approval.title') === 'Odobravanje'
        && $translator->translate('procurement.supplier.not_linked') === 'Dobavljač nije povezan';
    $translator->useLocale('en');
    return $sr && $translator->translate('po.created_label') === 'Created:'
        && $translator->translate('supplier_import.approval.title') === 'Approval'
        && $translator->translate('procurement.supplier.not_linked') === 'No supplier linked';
})();
$checks['purchase_order_translation_keys_and_screens_are_localized'] = (function () use ($translator, $srKeys, $enKeys, $indexSource): bool {
    $required = ['po.title', 'po.status.draft', 'po.status.ordered', 'po.new.title', 'po.new.description', 'po.new.help', 'po.new.create'];
    foreach ($required as $key) { if (!isset($srKeys[$key], $enKeys[$key])) { return false; } }
    $translator->useLocale('sr');
    $sr = $translator->translate('po.title') === 'Porudžbenice'
        && $translator->translate('po.status.partial') === 'Delimično primljeno'
        && $translator->translate('po.new.title') === 'Nova porudžbenica';
    $translator->useLocale('en');
    return $sr && $translator->translate('po.title') === 'Purchase orders'
        && $translator->translate('po.status.partial') === 'Partially received'
        && $translator->translate('po.new.title') === 'New purchase order'
        && str_contains($indexSource, "renderPage(Translator::instance()->translate('po.title'), \$content, true)")
        && str_contains($indexSource, "renderPage(Translator::instance()->translate('po.new.title'), \$content, true)");
})();
$checks['delivery_procurement_and_requisition_translations_are_complete'] = (function () use ($translator, $srKeys, $enKeys, $indexSource): bool {
    $required = [
        'delivery.title', 'delivery.description', 'delivery.confirm.button', 'delivery.stock.confirmed',
        'procurement.title', 'procurement.search.placeholder', 'procurement.status.ordered',
        'procurement.hold.button', 'requisition.title', 'requisition.new.title',
        'requisition.product.placeholder', 'requisition.submit', 'requisition.status.delivered',
    ];
    foreach ($required as $key) { if (!isset($srKeys[$key], $enKeys[$key])) { return false; } }
    $translator->useLocale('sr');
    $sr = $translator->translate('delivery.title') === 'Prijem robe'
        && $translator->translate('procurement.title') === 'Nabavni pregled'
        && $translator->translate('requisition.title') === 'Trebovanja';
    $translator->useLocale('en');
    return $sr && $translator->translate('delivery.title') === 'Goods receipt'
        && $translator->translate('procurement.title') === 'Procurement overview'
        && $translator->translate('requisition.title') === 'Requisitions'
        && str_contains($indexSource, "renderPage(Translator::instance()->translate('delivery.title'), \$content, true)")
        && str_contains($indexSource, "renderPage(Translator::instance()->translate('procurement.title'), \$content, true)")
        && str_contains($indexSource, "renderPage(Translator::instance()->translate('requisition.title'), \$content, true)");
})();
$checks['catalogue_alias_and_product_api_localization_are_present'] = (function () use ($translator, $srKeys, $enKeys, $indexSource): bool {
    $required = ['catalog.alias.title', 'catalog.alias.help', 'catalog.alias.add', 'catalog.alias.remove', 'catalog.alias.empty', 'catalog.alias.notice.saved'];
    foreach ($required as $key) { if (!isset($srKeys[$key], $enKeys[$key])) { return false; } }
    $translator->useLocale('sr');
    $sr = $translator->translate('catalog.alias.title') === 'Alternativni nazivi za pretragu'
        && $translator->translate('catalog.alias.notice.saved') === 'Alternativni naziv je sačuvan.';
    $translator->useLocale('en');
    return $sr && $translator->translate('catalog.alias.title') === 'Alternative search names'
        && $translator->translate('catalog.alias.notice.saved') === 'Alternative name saved.'
        && str_contains($indexSource, "renderPage(Translator::instance()->translate('catalog.title'), \$content, true)")
        && str_contains($indexSource, "if (\$path === '/api/requisition-products' && \$method === 'GET')")
        && str_contains($indexSource, "Translator::instance()->translate('common.error.unauthenticated')");
})();
$checks['procurement_export_and_not_found_pages_are_localized'] = (function () use ($translator, $srKeys, $enKeys, $indexSource): bool {
    $required = ['procurement.export.title', 'procurement.export.location_note', 'procurement.export.print', 'procurement.export.empty', 'procurement.export.status.partial'];
    foreach ($required as $key) { if (!isset($srKeys[$key], $enKeys[$key])) { return false; } }
    $translator->useLocale('sr');
    $sr = $translator->translate('procurement.export.title') === 'Spisak za nabavku'
        && $translator->translate('procurement.export.status.partial') === 'Poručeno delimično · ostatak za nabavku';
    $translator->useLocale('en');
    return $sr && $translator->translate('procurement.export.title') === 'Procurement list'
        && $translator->translate('procurement.export.status.partial') === 'Partially ordered · remaining to procure'
        && str_contains($indexSource, "renderPage(Translator::instance()->translate('procurement.export.title'), \$exportContent, true)")
        && str_contains($indexSource, "renderPage(Translator::instance()->translate('common.error.not_found')")
        && str_contains($indexSource, "translate('supplier_import.error.batch_not_found')");
})();
$checks['supplier_registry_values_are_marked_as_business_data'] = is_string($indexSource)
    && str_contains($indexSource, 'data-i18n-raw')
    && str_contains($indexSource, "\$data['Naziv']")
    && str_contains($indexSource, "\$data['Adresa']")
    && str_contains($indexSource, "\$row['match_method']");
$checks['ui_translation_changes_text_nodes_only_not_html_attributes'] = is_string($indexSource)
    && str_contains($indexSource, "preg_replace_callback('/>([^<>]+)</s'")
    && str_contains($indexSource, 'strtr($match[1], $replacements)')
    && !str_contains($indexSource, 'return strtr(strtr($html, $replacements), $protected)');
$checks['dynamic_user_and_organization_values_are_protected_from_ui_translation'] = is_string($indexSource)
    && str_contains($indexSource, 'data-i18n-raw')
    && str_contains($indexSource, '$protected[$token] = $match[0]')
    && str_contains($indexSource, 'return strtr($html, $protected);');
$checks['dashboard_menu_uses_translated_labels_and_descriptions'] = is_string($indexSource)
    && !str_contains($indexSource, "['purchase_order.manage', '/procurement', 'Nabavni pregled'")
    && !str_contains($indexSource, "['delivery.receive', '/deliveries', 'Prijem robe'")
    && str_contains($indexSource, "Translator::instance()->translate('dashboard.menu.procurement_desc')");
$checks['system_role_translation_catalogue_is_complete'] = (function () use ($translator, $srKeys, $enKeys): bool {
    $roleKeys = ['admin.role.employee', 'admin.role.location_manager', 'admin.role.procurement', 'admin.role.org_admin'];
    foreach ($roleKeys as $key) { if (!isset($srKeys[$key], $enKeys[$key])) { return false; } }
    $translator->useLocale('sr');
    $sr = $translator->translate('admin.role.employee') === 'Zaposleni'
        && $translator->translate('admin.role.location_manager') === 'Menadžer lokacije';
    $translator->useLocale('en');
    return $sr && $translator->translate('admin.role.procurement') === 'Procurement'
        && $translator->translate('admin.role.org_admin') === 'Organization administrator';
})();
$checks['password_policy_hint_uses_selected_locale'] = (function () use ($translator): bool {
    $translator->useLocale('sr');
    $sr = $translator->translate('admin.password.hint_min') === 'Najmanje'
        && $translator->translate('admin.password.hint_existing') === 'Za postojeći nalog ostavite prazno.';
    $translator->useLocale('en');
    return $sr && $translator->translate('admin.password.hint_min') === 'At least'
        && $translator->translate('admin.password.hint_existing') === 'Leave blank for an existing account.';
})();
$checks['delivery_forbidden_message_has_specific_translation_key'] = isset($srKeys['delivery_confirmation.error.forbidden'], $enKeys['delivery_confirmation.error.forbidden'])
    && \Procura\Core\ErrorPresenter::code(new CodedRuntimeException('delivery_confirmation.error.forbidden', 'Authorization diagnostic.')) === 'delivery_confirmation.error.forbidden';

$checks['all_literal_coded_exception_codes_are_allowlisted_and_translated'] = (function () use ($translator): bool {
    $paths = [PROCURA_ROOT . '/public/index.php'];
    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator(PROCURA_ROOT . '/app', FilesystemIterator::SKIP_DOTS)
    );
    foreach ($iterator as $file) {
        if ($file->isFile() && strtolower($file->getExtension()) === 'php') {
            $paths[] = $file->getPathname();
        }
    }

    $codes = [];
    foreach ($paths as $path) {
        $source = file_get_contents($path);
        if (!is_string($source)) { return false; }
        $pattern = <<<'REGEX'
/new\s+Coded(?:Runtime|InvalidArgument)Exception\s*\(\s*(['"])(.*?)\1/s
REGEX;
        if (preg_match_all($pattern, $source, $matches) === false) {
            return false;
        }
        foreach ($matches[2] ?? [] as $code) { $codes[$code] = true; }
    }

    foreach (array_keys($codes) as $code) {
        if (ErrorPresenter::messageForCode($code) !== $translator->translate($code)) {
            return false;
        }
    }
    return $codes !== [];
})();

$failed = array_filter($checks, static fn (bool $passed): bool => !$passed);
foreach ($checks as $name => $passed) {
    echo ($passed ? 'PASS ' : 'FAIL ') . $name . PHP_EOL;
}
exit($failed === [] ? 0 : 1);
