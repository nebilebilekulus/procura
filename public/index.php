<?php
declare(strict_types=1);

use Procura\Admin\AdminService;
use Procura\Auth\AuthService;
use Procura\Auth\Authorization;
use Procura\Auth\LoginThrottle;
use Procura\Core\Config;
use Procura\Core\Csrf;
use Procura\Core\Html;
use Procura\Core\Session;
use Procura\Catalog\CatalogService;
use Procura\Catalog\CatalogImportService;
use Procura\Catalog\ProductMediaService;
use Procura\Catalog\ProductSearchService;
use Procura\Suppliers\SupplierService;
use Procura\Suppliers\SupplierImportService;
use Procura\Requisitions\RequisitionService;
use Procura\Purchasing\PurchaseOrderService;
use Procura\Receiving\DeliveryService;
use Procura\Core\Database;
use Procura\Core\Decimal;
use Procura\Core\Translator;
use Procura\Core\ErrorPresenter;
use Procura\Core\CodedRuntimeException;

require dirname(__DIR__) . '/app/bootstrap.php';

header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');
header('Referrer-Policy: strict-origin-when-cross-origin');
header('Cache-Control: no-store');
header('Content-Security-Policy: default-src \'self\'; style-src \'self\' \'unsafe-inline\'; form-action \'self\'; frame-ancestors \'none\'; base-uri \'self\'');

$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
$method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');

function redirectTo(string $location): never
{
    header('Location: ' . $location, true, 303);
    exit;
}


function translateRoleName(string $code, string $fallback): string
{
    $key = match ($code) {
        'employee' => 'admin.role.employee',
        'location_manager' => 'admin.role.location_manager',
        'procurement' => 'admin.role.procurement',
        'org_admin' => 'admin.role.org_admin',
        default => null,
    };
    return $key === null ? $fallback : Translator::instance()->translate($key);
}

function translateUiMarkup(string $html): string
{
    $translator = Translator::instance();
    $protected = [];
    $html = preg_replace_callback('/<([a-z][a-z0-9]*)\\b([^>]*\\bdata-i18n-raw(?:="[^"]*")?[^>]*)>(.*?)<\\/\\1>/si', static function (array $match) use (&$protected): string {
        $token = '__PROCURA_I18N_RAW_' . count($protected) . '__';
        $protected[$token] = $match[0];
        return $token;
    }, $html) ?? $html;
    $replacements = [
        "Fajl je sačuvan u privremenu evidenciju. Aktivni šifarnik nije menjan." => Html::escape($translator->translate("import.notice.catalog_staged")),
        "Mapiranje reda je sačuvano; prethodno odobrenje je poništeno." => Html::escape($translator->translate("import.notice.row_resolved")),
        "Tačna verzija uvozne serije je odobrena." => Html::escape($translator->translate("import.notice.batch_approved")),
        "U katalog je upisano" => Html::escape($translator->translate("import.notice.products_applied")),
        " proizvoda." => Html::escape($translator->translate("import.notice.products_applied_suffix")),
        "Učitaj Excel katalog" => Html::escape($translator->translate("import.catalog.upload_title")),
        "Prihvata se XLSX do 10 MB sa radnim listom ARTIKLI i očekivanim kolonama iz Be Well prototipa." => Html::escape($translator->translate("import.catalog.upload_help")),
        "Excel fajl (.xlsx)" => Html::escape($translator->translate("import.file.label")),
        "Učitaj i proveri" => Html::escape($translator->translate("import.catalog.upload_button")),
        "Uvozne serije" => Html::escape($translator->translate("import.batches.title")),
        "Fajl" => Html::escape($translator->translate("import.table.file")),
        "Vreme" => Html::escape($translator->translate("import.table.time")),
        "Status" => Html::escape($translator->translate("import.table.status")),
        "Ukupno" => Html::escape($translator->translate("import.table.total")),
        "Ispravni" => Html::escape($translator->translate("import.table.valid")),
        "Upozorenja" => Html::escape($translator->translate("import.table.warnings")),
        "Blokirani" => Html::escape($translator->translate("import.table.blocked")),
        "Još nema učitanih fajlova." => Html::escape($translator->translate("import.empty.catalog_batches")),
        "Izaberi jedinicu mere" => Html::escape($translator->translate("import.option.unit")),
        "Izaberi kategoriju ili bez kategorije" => Html::escape($translator->translate("import.option.category")),
        "Bez kategorije" => Html::escape($translator->translate("import.option.no_category")),
        "Izaberi dobavljača" => Html::escape($translator->translate("import.option.supplier")),
        "Mapiranje potvrđeno" => Html::escape($translator->translate("import.mapping.confirmed")),
        "Izaberite status" => Html::escape($translator->translate("import.status.choose")),
        "Aktivan" => Html::escape($translator->translate("import.status.active")),
        "Neaktivan" => Html::escape($translator->translate("import.status.inactive")),
        "Kategorija" => Html::escape($translator->translate("import.mapping.category")),
        "Jedinica mere" => Html::escape($translator->translate("import.mapping.unit")),
        "Dobavljač" => Html::escape($translator->translate("import.mapping.supplier")),
        "Izaberite odluku" => Html::escape($translator->translate("import.mapping.supplier_decision")),
        "Nema dobavljača / ne povezuj" => Html::escape($translator->translate("import.mapping.no_supplier")),
        "Poveži sa postojećim dobavljačem" => Html::escape($translator->translate("import.mapping.link_supplier")),
        "Status artikla" => Html::escape($translator->translate("import.mapping.item_status")),
        "Potvrdi mapiranje" => Html::escape($translator->translate("import.mapping.confirm")),
        "Pregled i mapiranje uvozne serije" => Html::escape($translator->translate("import.preview.title")),
        "Radni list:" => Html::escape($translator->translate("import.preview.sheet")),
        "Verzija:" => Html::escape($translator->translate("import.preview.version")),
        "Ukupno:" => Html::escape($translator->translate("import.preview.total")),
        "Ispravni:" => Html::escape($translator->translate("import.preview.valid")),
        "Upozorenja:" => Html::escape($translator->translate("import.preview.warnings")),
        "Blokirani:" => Html::escape($translator->translate("import.preview.blocked")),
        "Mapiranje ne kreira dobavljačka pakovanja niti pretpostavlja konverzije. Dobavljačke veze i pakovanja uređuju se zasebno nakon uvoza." => Html::escape($translator->translate("import.preview.mapping_note")),
        "Excel red" => Html::escape($translator->translate("import.preview.excel_row")),
        "Izvorni ID" => Html::escape($translator->translate("import.preview.source_id")),
        "Naziv" => Html::escape($translator->translate("import.preview.name")),
        "Kategorija iz izvora" => Html::escape($translator->translate("import.preview.source_category")),
        "Dobavljač iz izvora" => Html::escape($translator->translate("import.preview.source_supplier")),
        "JM iz izvora" => Html::escape($translator->translate("import.preview.source_unit")),
        "Aktivan iz izvora" => Html::escape($translator->translate("import.preview.source_active")),
        "Provera" => Html::escape($translator->translate("import.preview.check")),
        "Mapiranje" => Html::escape($translator->translate("import.preview.mapping")),
        "Nema redova za prikaz." => Html::escape($translator->translate("import.preview.no_rows")),
        "Odobravanje" => Html::escape($translator->translate("import.approval.title")),
        "Odobrava se tačno verzija" => Html::escape($translator->translate("import.approval.exact_version")),
        "Svaka naknadna izmena mapiranja poništava odobrenje." => Html::escape($translator->translate("import.approval.invalidate")),
        "Odobri ovu verziju" => Html::escape($translator->translate("import.approval.button")),
        "Primena" => Html::escape($translator->translate("import.apply.title")),
        "Primena kreira nove proizvode u jednoj transakciji. Ako jedan red ne prođe, cela transakcija se vraća." => Html::escape($translator->translate("import.apply.atomic")),
        "Primeni u aktivni katalog" => Html::escape($translator->translate("import.apply.button")),
        "Proizvodi" => Html::escape($translator->translate("dashboard.menu.products")),
        "Kategorije" => Html::escape($translator->translate("dashboard.menu.categories")),
        "Dobavljači" => Html::escape($translator->translate("dashboard.menu.suppliers")),
        "Kontrolna tabla" => Html::escape($translator->translate("common.dashboard")),
        "Uvoz kataloga" => Html::escape($translator->translate("dashboard.menu.import")),
        "Kontrolna tabla" => Html::escape($translator->translate("common.dashboard")),
        "Kreirano:" => Html::escape($translator->translate("po.created_label")),
        "Poslato:" => Html::escape($translator->translate("po.sent_label")),
        "Izaberite dobavljača" => Html::escape($translator->translate("po.new.choose_supplier")),
        "Odobravanje" => Html::escape($translator->translate("supplier_import.approval.title")),
        "Primena" => Html::escape($translator->translate("supplier_import.apply.title")),
        "Prijem" => Html::escape($translator->translate("delivery.notice.received")),
        "Više povezanih dobavljača — potreban izbor" => Html::escape($translator->translate("procurement.supplier.ambiguous")),
        "Dobavljač nije povezan" => Html::escape($translator->translate("procurement.supplier.not_linked")),
        "bez šifre" => Html::escape($translator->translate("catalog.no_sku")),
        "Spisak za nabavku" => Html::escape($translator->translate("procurement.export.title")),
        "Generisano" => Html::escape($translator->translate("procurement.export.generated")),
        "Lokacije su prikazane odvojeno. Količine nisu objedinjene između objekata." => Html::escape($translator->translate("procurement.export.location_note")),
        "Štampaj / Sačuvaj kao PDF" => Html::escape($translator->translate("procurement.export.print")),
        "Nema stavki za izvoz." => Html::escape($translator->translate("procurement.export.empty")),
        "Nazad na nabavni pregled" => Html::escape($translator->translate("procurement.export.back")),
        "Artikal" => Html::escape($translator->translate("procurement.export.table.item")),
        "Količina" => Html::escape($translator->translate("procurement.export.table.quantity")),
        "Dobavljač" => Html::escape($translator->translate("procurement.export.table.supplier")),
        "Trebovanje" => Html::escape($translator->translate("procurement.export.table.requisition")),
        "Status" => Html::escape($translator->translate("procurement.export.table.status")),
        "Poručeno delimično · ostatak za nabavku" => Html::escape($translator->translate("procurement.export.status.partial")),
        "Za poručivanje" => Html::escape($translator->translate("procurement.export.status.requested")),
        "Nabavni pregled" => Html::escape($translator->translate("procurement.title")),
        "Objedinjene potrebe svih lokacija kojima imate pristup." => Html::escape($translator->translate("procurement.description")),
        "Porudžbenice" => Html::escape($translator->translate("procurement.link.orders")),
        "Nova porudžbenica" => Html::escape($translator->translate("procurement.link.new_order")),
        "Izvezi spisak za nabavku" => Html::escape($translator->translate("procurement.link.export")),
        "Trebovanja" => Html::escape($translator->translate("procurement.link.requisitions")),
        "Aktivne stavke" => Html::escape($translator->translate("procurement.active")),
        "Za poručivanje" => Html::escape($translator->translate("procurement.requested")),
        "U nacrtu" => Html::escape($translator->translate("procurement.draft")),
        "Čeka isporuku" => Html::escape($translator->translate("procurement.awaiting")),
        "Delimično primljeno" => Html::escape($translator->translate("procurement.partial")),
        "Primljeno" => Html::escape($translator->translate("procurement.received")),
        "Na čekanju" => Html::escape($translator->translate("procurement.hold")),
        "Pretraga" => Html::escape($translator->translate("procurement.search.label")),
        "Proizvod, šifra, objekat, trebovanje, dobavljač" => Html::escape($translator->translate("procurement.search.placeholder")),
        "Status" => Html::escape($translator->translate("procurement.filter.status")),
        "Filtriraj" => Html::escape($translator->translate("procurement.filter.button")),
        "Poništi" => Html::escape($translator->translate("procurement.filter.reset")),
        "Nema aktivnih potreba koje odgovaraju filterima." => Html::escape($translator->translate("procurement.empty")),
        "Nema otvorenih stavki sa preostalom količinom." => Html::escape($translator->translate("procurement.empty_products")),
        "Za poručivanje" => Html::escape($translator->translate("procurement.status.requested")),
        "U nacrtu porudžbenice" => Html::escape($translator->translate("procurement.status.draft")),
        "Poručeno – čeka isporuku" => Html::escape($translator->translate("procurement.status.ordered")),
        "Delimično primljeno" => Html::escape($translator->translate("procurement.status.partial")),
        "Primljeno" => Html::escape($translator->translate("procurement.status.received")),
        "Na čekanju" => Html::escape($translator->translate("procurement.status.hold")),
        "Sve aktivne potrebe" => Html::escape($translator->translate("procurement.status.all")),
        "Razlog čekanja" => Html::escape($translator->translate("procurement.hold.reason")),
        "Razlog čekanja" => Html::escape($translator->translate("procurement.hold.placeholder")),
        "Stavi na čekanje" => Html::escape($translator->translate("procurement.hold.button")),
        "Vrati u nabavku" => Html::escape($translator->translate("procurement.release.button")),
        "Razlog:" => Html::escape($translator->translate("procurement.reason.label")),
        "Ukupno traženo" => Html::escape($translator->translate("procurement.total_requested")),
        "Objekat" => Html::escape($translator->translate("procurement.table.location")),
        "Količina" => Html::escape($translator->translate("procurement.table.quantity")),
        "Trebovanje" => Html::escape($translator->translate("procurement.table.requisition")),
        "Status" => Html::escape($translator->translate("procurement.table.status")),
        "Dobavljač" => Html::escape($translator->translate("procurement.table.supplier")),
        "Nacrt / poručeno / primljeno" => Html::escape($translator->translate("procurement.table.quantities")),
        "Akcija" => Html::escape($translator->translate("procurement.table.action")),
        "Status stavke je ažuriran." => Html::escape($translator->translate("procurement.updated")),
        "Trebovanja" => Html::escape($translator->translate("requisition.title")),
        "Novo trebovanje" => Html::escape($translator->translate("requisition.new.title")),
        "Pregled trebovanja" => Html::escape($translator->translate("requisition.overview")),
        "Organizacija:" => Html::escape($translator->translate("requisition.organization")),
        "Lokacija" => Html::escape($translator->translate("requisition.location")),
        "Proizvod" => Html::escape($translator->translate("requisition.product")),
        "Počnite da kucate naziv ili šifru…" => Html::escape($translator->translate("requisition.product.placeholder")),
        "Unesite bar 2 slova i izaberite proizvod sa liste." => Html::escape($translator->translate("requisition.product.help")),
        "Količina" => Html::escape($translator->translate("requisition.quantity")),
        "Jedinica" => Html::escape($translator->translate("requisition.unit")),
        "Napomena za stavku" => Html::escape($translator->translate("requisition.line_note")),
        "Dodaj još jednu stavku" => Html::escape($translator->translate("requisition.add_line")),
        "Napomena za celo trebovanje" => Html::escape($translator->translate("requisition.note")),
        "Pošalji trebovanje" => Html::escape($translator->translate("requisition.submit")),
        "Nema dostupne lokacije ili aktivnih proizvoda za unos trebovanja." => Html::escape($translator->translate("requisition.no_setup")),
        "Proizvod" => Html::escape($translator->translate("requisition.table.product")),
        "Količina" => Html::escape($translator->translate("requisition.table.quantity")),
        "Status" => Html::escape($translator->translate("requisition.table.status")),
        "Trebovano" => Html::escape($translator->translate("requisition.status.requested")),
        "Poručeno – čeka isporuku" => Html::escape($translator->translate("requisition.status.ordered")),
        "Na čekanju" => Html::escape($translator->translate("requisition.status.hold")),
        "Isporučeno" => Html::escape($translator->translate("requisition.status.delivered")),
        "Trebovanje" => Html::escape($translator->translate("requisition.created")),
        "je evidentirano." => Html::escape($translator->translate("requisition.created_suffix")),
        "Trenutno nema trebovanja za prikaz." => Html::escape($translator->translate("requisition.empty")),
        "Prijem robe" => Html::escape($translator->translate("delivery.title")),
        "Evidentiranje otpremnica i raspodele primljene robe po objektima." => Html::escape($translator->translate("delivery.description")),
        "Izaberite mesto prijema" => Html::escape($translator->translate("delivery.location.choose")),
        "Mesto prijema" => Html::escape($translator->translate("delivery.field.location")),
        "Broj otpremnice" => Html::escape($translator->translate("delivery.field.number")),
        "Datum i vreme prijema" => Html::escape($translator->translate("delivery.field.received_at")),
        "Napomena prijema" => Html::escape($translator->translate("delivery.field.note")),
        "preostalo" => Html::escape($translator->translate("delivery.allocation.remaining")),
        "Manjak, oštećenje..." => Html::escape($translator->translate("delivery.discrepancy.placeholder")),
        "Količina prijema mora biti jednaka zbiru raspodele po originalnim trebovanjima. Smanjite obe vrednosti za delimičan prijem." => Html::escape($translator->translate("delivery.allocation.help")),
        "Izbor" => Html::escape($translator->translate("delivery.table.choose")),
        "Proizvod" => Html::escape($translator->translate("delivery.table.product")),
        "Poručeno" => Html::escape($translator->translate("delivery.table.ordered")),
        "Već primljeno" => Html::escape($translator->translate("delivery.table.already_received")),
        "Sada primljeno" => Html::escape($translator->translate("delivery.table.now_received")),
        "Raspodela po objektima" => Html::escape($translator->translate("delivery.table.allocation")),
        "Odstupanje" => Html::escape($translator->translate("delivery.table.discrepancy")),
        "Evidentiraj prijem" => Html::escape($translator->translate("delivery.receive_button")),
        "Potvrda otpremnica / robni unos" => Html::escape($translator->translate("delivery.confirm.title")),
        "Obaveštenje poslato na navedeni kanal" => Html::escape($translator->translate("delivery.communication.sent")),
        "Status robnog unosa" => Html::escape($translator->translate("delivery.stock_status")),
        "Izaberite" => Html::escape($translator->translate("delivery.stock.choose")),
        "Otpremnica uneta" => Html::escape($translator->translate("delivery.stock.entered")),
        "Delegirano" => Html::escape($translator->translate("delivery.stock.delegated")),
        "Referenca robnog unosa (opciono)" => Html::escape($translator->translate("delivery.stock.reference")),
        "Potvrdi otpremnicu" => Html::escape($translator->translate("delivery.confirm.button")),
        "Robni unos čeka nabavku, menadžment, finansije ili drugo ovlašćeno lice. Još nije završen." => Html::escape($translator->translate("delivery.delegated.notice")),
        "Potvrdi da je roba uneta" => Html::escape($translator->translate("delivery.stock.confirmed")),
        "Potvrda otpremnice je evidentirana." => Html::escape($translator->translate("delivery.notice.confirmed")),
        "Robni unos je potvrđen." => Html::escape($translator->translate("delivery.notice.stock_entered")),
        "Nema otpremnica koje čekaju potvrdu ili završetak robnog unosa." => Html::escape($translator->translate("delivery.empty.confirm")),
        "Nema porudžbenica sa količinom koja čeka prijem." => Html::escape($translator->translate("delivery.empty.receive")),
        "Porudžbenice" => Html::escape($translator->translate("delivery.link.orders")),
        "Nabavni pregled" => Html::escape($translator->translate("delivery.link.procurement")),
        "Prijem" => Html::escape($translator->translate("delivery.notice.received")),
        "Status porudžbenice:" => Html::escape($translator->translate("delivery.notice.status")),
        "je evidentiran." => Html::escape($translator->translate("delivery.notice.recorded")),
        "Nacrt" => Html::escape($translator->translate("po.status.draft")),
        "Poručeno · čeka isporuku" => Html::escape($translator->translate("po.status.ordered")),
        "Delimično primljeno" => Html::escape($translator->translate("po.status.partial")),
        "Primljeno" => Html::escape($translator->translate("po.status.received")),
        "Otkazano" => Html::escape($translator->translate("po.status.cancelled")),
        "Porudžbenice" => Html::escape($translator->translate("po.title")),
        "Pregled nacrta, poslatih i primljenih porudžbenica." => Html::escape($translator->translate("po.description")),
        "Prijem robe" => Html::escape($translator->translate("po.receive_link")),
        "Nova porudžbenica" => Html::escape($translator->translate("po.new_link")),
        "Nabavni pregled" => Html::escape($translator->translate("po.procurement_link")),
        "Potvrdi slanje dobavljaču" => Html::escape($translator->translate("po.send_button")),
        "Otkaži porudžbenicu" => Html::escape($translator->translate("po.cancel_button")),
        "Proizvod" => Html::escape($translator->translate("po.table.product")),
        "Količina" => Html::escape($translator->translate("po.table.quantity")),
        "Vrednost" => Html::escape($translator->translate("po.table.value")),
        "Raspodela po objektima / trebovanjima" => Html::escape($translator->translate("po.table.allocations")),
        "Slanje porudžbenice je evidentirano. Povezana trebovanja su ažurirana." => Html::escape($translator->translate("po.notice.ordered")),
        "Porudžbenica je otkazana. Raspoložive količine su oslobođene." => Html::escape($translator->translate("po.notice.cancelled")),
        "Nema porudžbenica za lokacije kojima imate pristup." => Html::escape($translator->translate("po.empty")),
        "Nova porudžbenica" => Html::escape($translator->translate("po.new.title")),
        "Izaberite dobavljača i stavke koje želite da objedinite u jednu porudžbenicu." => Html::escape($translator->translate("po.new.description")),
        "Dobavljač" => Html::escape($translator->translate("po.field.supplier")),
        "Napomena za porudžbenicu" => Html::escape($translator->translate("po.field.note")),
        "Količina je preostala neporučena količina. Možete je smanjiti za delimičnu porudžbinu. Ista roba iz više objekata biće objedinjena, uz očuvanu raspodelu." => Html::escape($translator->translate("po.new.help")),
        "Izbor" => Html::escape($translator->translate("po.new.table.choose")),
        "Objekat" => Html::escape($translator->translate("po.new.table.location")),
        "Trebovanje" => Html::escape($translator->translate("po.new.table.requisition")),
        "Traženo" => Html::escape($translator->translate("po.new.table.requested")),
        "Preostalo" => Html::escape($translator->translate("po.new.table.remaining")),
        "Za poručivanje" => Html::escape($translator->translate("po.new.table.to_order")),
        "Status" => Html::escape($translator->translate("po.new.table.status")),
        "Predloženi dobavljač" => Html::escape($translator->translate("po.new.table.suggested_supplier")),
        "Nema otvorenih stavki sa preostalom količinom." => Html::escape($translator->translate("po.new.empty")),
        "Kreiraj nacrt porudžbenice" => Html::escape($translator->translate("po.new.create")),
        "Odustani" => Html::escape($translator->translate("po.new.cancel")),
        "Za poručivanje" => Html::escape($translator->translate("po.new.status.requested")),
        "Delimično raspoređeno / čeka isporuku" => Html::escape($translator->translate("po.new.status.partial")),
        "PIB:" => Html::escape($translator->translate("supplier_import.label.pib")),
        "MB:" => Html::escape($translator->translate("supplier_import.label.registration")),
        "JBKJS:" => Html::escape($translator->translate("supplier_import.label.jbkjs")),
        "Telefon:" => Html::escape($translator->translate("supplier_import.label.phone")),
        "Email:" => Html::escape($translator->translate("supplier_import.label.email")),
        "Kupac:" => Html::escape($translator->translate("supplier_import.label.customer")),
        "PDV:" => Html::escape($translator->translate("supplier_import.label.vat")),
        "Aktivan:" => Html::escape($translator->translate("supplier_import.label.active")),
        "Uvoz registra dobavljača" => Html::escape($translator->translate("supplier_import.title")),
        "Učitaj Octopus registar dobavljača" => Html::escape($translator->translate("supplier_import.upload_title")),
        "Prihvata se XLSX do 10 MB. Potrebna su polja PIB, Matični broj, JBKJS, Naziv, Adresa, Telefon, Email, Kupac, Dobavljač, U sistemu PDV i Aktivan. Prvi radni list se koristi za uvoz." => Html::escape($translator->translate("supplier_import.upload_help")),
        "Učitaj i uporedi" => Html::escape($translator->translate("supplier_import.upload_button")),
        "Poklopljeni" => Html::escape($translator->translate("supplier_import.matched")),
        "Novi" => Html::escape($translator->translate("supplier_import.new")),
        "Provera" => Html::escape($translator->translate("supplier_import.review")),
        "Izuzeti" => Html::escape($translator->translate("supplier_import.excluded")),
        "Nema uvoznih serija." => Html::escape($translator->translate("supplier_import.empty_batches")),
        "Excel je učitan u privremeni pregled. Aktivni registar još nije menjan." => Html::escape($translator->translate("supplier_import.notice.staged")),
        "Odluka za red je sačuvana; prethodno odobrenje je poništeno." => Html::escape($translator->translate("supplier_import.notice.resolved")),
        "Tačna verzija uvozne serije je odobrena." => Html::escape($translator->translate("supplier_import.notice.approved")),
        "Izmenjeno ili dodato dobavljača:" => Html::escape($translator->translate("supplier_import.notice.applied")),
        "Poklapanje po identifikatoru" => Html::escape($translator->translate("supplier_import.status.matched")),
        "Novi dobavljač" => Html::escape($translator->translate("supplier_import.status.new")),
        "Ručna provera" => Html::escape($translator->translate("supplier_import.status.manual")),
        "Nije dobavljač" => Html::escape($translator->translate("supplier_import.status.excluded")),
        "Izaberite postojećeg dobavljača" => Html::escape($translator->translate("supplier_import.option.existing")),
        "Izaberite odluku" => Html::escape($translator->translate("supplier_import.option.decision")),
        "Uvezi kao novog dobavljača" => Html::escape($translator->translate("supplier_import.option.create")),
        "Poveži sa postojećim" => Html::escape($translator->translate("supplier_import.option.update")),
        "Izuzmi iz uvoza" => Html::escape($translator->translate("supplier_import.option.exclude")),
        "Sačuvaj odluku" => Html::escape($translator->translate("supplier_import.save_decision")),
        "Pregled uvoza:" => Html::escape($translator->translate("supplier_import.preview.title")),
        "Ukupno:" => Html::escape($translator->translate("supplier_import.total")),
        "Novi kandidati:" => Html::escape($translator->translate("supplier_import.new_candidates")),
        "Ručna provera:" => Html::escape($translator->translate("supplier_import.manual_review")),
        "Poklapanje po PIB-u ili matičnom broju zadržava postojeći ID. Naziv sam po sebi nikada ne spaja zapise automatski. Redovi sa PIB-om 0 ne mogu se uvesti kao novi dobavljači; mogu se izuzeti ili ručno povezati sa postojećim zapisom. Pregled ne menja aktivni registar." => Html::escape($translator->translate("supplier_import.explanation")),
        "Dobavljač i adresa" => Html::escape($translator->translate("supplier_import.table.supplier_address")),
        "Pravni identifikatori" => Html::escape($translator->translate("supplier_import.table.identifiers")),
        "Kontakt" => Html::escape($translator->translate("supplier_import.table.contact")),
        "Uloge i status" => Html::escape($translator->translate("supplier_import.table.roles_status")),
        "Rezultat" => Html::escape($translator->translate("supplier_import.table.result")),
        "Metod / obrazloženje" => Html::escape($translator->translate("supplier_import.table.method_reason")),
        "Odluka" => Html::escape($translator->translate("supplier_import.table.decision")),
        "Ručno rešavanje" => Html::escape($translator->translate("supplier_import.table.manual")),
        "Nema redova." => Html::escape($translator->translate("supplier_import.empty_rows")),
        "Odobrava se tačno verzija" => Html::escape($translator->translate("supplier_import.approval.help")),
        "Sve ručne provere moraju biti rešene pre odobravanja." => Html::escape($translator->translate("supplier_import.approval.must_resolve")),
        "Primena menja samo dobavljačke zapise. Postojeći ID-jevi i veze sa proizvodima ostaju sačuvani. Sve izmene se izvršavaju u jednoj transakciji." => Html::escape($translator->translate("supplier_import.apply.help")),
        "Primeni odobreni registar" => Html::escape($translator->translate("supplier_import.apply.button")),
        "Dobavljači i veze proizvoda" => Html::escape($translator->translate("suppliers.title")),
        "Uvoz dobavljača" => Html::escape($translator->translate("suppliers.import_link")),
        "Proizvodi" => Html::escape($translator->translate("suppliers.products_link")),
        "Kategorije" => Html::escape($translator->translate("suppliers.categories_link")),
        "Novi dobavljač" => Html::escape($translator->translate("suppliers.new.title")),
        "Naziv" => Html::escape($translator->translate("suppliers.field.name")),
        "Kontakt osoba" => Html::escape($translator->translate("suppliers.field.contact")),
        "Email" => Html::escape($translator->translate("suppliers.field.email")),
        "Telefon" => Html::escape($translator->translate("suppliers.field.phone")),
        "Adresa" => Html::escape($translator->translate("suppliers.field.address")),
        "Valuta" => Html::escape($translator->translate("suppliers.field.currency")),
        "Dodaj dobavljača" => Html::escape($translator->translate("suppliers.add")),
        "Izmena veze proizvoda i dobavljača" => Html::escape($translator->translate("suppliers.mapping.edit_title")),
        "Poveži proizvod sa dobavljačem" => Html::escape($translator->translate("suppliers.mapping.add_title")),
        "Izaberite proizvod" => Html::escape($translator->translate("suppliers.option.product")),
        "Izaberite dobavljača" => Html::escape($translator->translate("suppliers.option.supplier")),
        "Proizvod" => Html::escape($translator->translate("suppliers.field.product")),
        "Dobavljač" => Html::escape($translator->translate("suppliers.field.supplier")),
        "Dobavljačka šifra" => Html::escape($translator->translate("suppliers.field.supplier_sku")),
        "Naziv kod dobavljača" => Html::escape($translator->translate("suppliers.field.supplier_name")),
        "Jedinica poručivanja" => Html::escape($translator->translate("suppliers.field.order_unit")),
        "Osnovnih jedinica u pakovanju" => Html::escape($translator->translate("suppliers.field.pack_size")),
        "Preferirani dobavljač za ovaj proizvod" => Html::escape($translator->translate("suppliers.preferred")),
        "Sačuvaj vezu" => Html::escape($translator->translate("suppliers.save_link")),
        "Poveži dobavljača" => Html::escape($translator->translate("suppliers.link")),
        "Izmeni" => Html::escape($translator->translate("suppliers.edit")),
        "Reaktiviraj / izmeni" => Html::escape($translator->translate("suppliers.reactivate_edit")),
        "Deaktiviraj" => Html::escape($translator->translate("suppliers.deactivate")),
        "Dobavljač je dodat." => Html::escape($translator->translate("suppliers.notice.added")),
        "Veza proizvoda i dobavljača je sačuvana." => Html::escape($translator->translate("suppliers.notice.mapped")),
        "Veza je deaktivirana." => Html::escape($translator->translate("suppliers.notice.deactivated")),
        "Aktivni dobavljači" => Html::escape($translator->translate("suppliers.table.active")),
        "Veze proizvoda i dobavljača" => Html::escape($translator->translate("suppliers.table.links")),
        "Naziv" => Html::escape($translator->translate("suppliers.table.name")),
        "PIB" => Html::escape($translator->translate("suppliers.table.pib")),
        "Matični broj" => Html::escape($translator->translate("suppliers.table.registration")),
        "JBKJS" => Html::escape($translator->translate("suppliers.table.jbkjs")),
        "Kontakt" => Html::escape($translator->translate("suppliers.table.contact")),
        "Telefon" => Html::escape($translator->translate("suppliers.table.phone")),
        "Email" => Html::escape($translator->translate("suppliers.table.email")),
        "Kupac" => Html::escape($translator->translate("suppliers.table.customer")),
        "PDV" => Html::escape($translator->translate("suppliers.table.vat")),
        "Valuta" => Html::escape($translator->translate("suppliers.table.currency")),
        "Šifra dobavljača" => Html::escape($translator->translate("suppliers.table.supplier_sku")),
        "Pakovanje" => Html::escape($translator->translate("suppliers.table.pack")),
        "Preferirani" => Html::escape($translator->translate("suppliers.table.preferred")),
        "Status" => Html::escape($translator->translate("suppliers.table.status")),
        "Akcije" => Html::escape($translator->translate("suppliers.table.actions")),
        "Da" => Html::escape($translator->translate("suppliers.yes")),
        "Ne" => Html::escape($translator->translate("suppliers.no")),
        "Aktivna" => Html::escape($translator->translate("suppliers.active")),
        "Neaktivna" => Html::escape($translator->translate("suppliers.inactive")),
        "Nema dobavljača." => Html::escape($translator->translate("suppliers.empty")),
        "Nema veza." => Html::escape($translator->translate("suppliers.empty_links")),
        "Uvoz nije pronađen" => Html::escape($translator->translate("import.error.not_found")),
        "Tražena uvozna serija nije pronađena." => Html::escape($translator->translate("import.error.batch_missing")),
        "Fajl je sačuvan u privremenu evidenciju. Aktivni šifarnik nije menjan." => Html::escape($translator->translate("import.notice.catalog_staged")),
        "Mapiranje reda je sačuvano; prethodno odobrenje je poništeno." => Html::escape($translator->translate("import.notice.row_resolved")),
        "Tačna verzija uvozne serije je odobrena." => Html::escape($translator->translate("import.notice.batch_approved")),
        "U katalog je upisano" => Html::escape($translator->translate("import.notice.products_applied")),
        "Učitaj Excel katalog" => Html::escape($translator->translate("import.catalog.upload_title")),
        "Prihvata se XLSX do 10 MB sa radnim listom ARTIKLI i očekivanim kolonama iz Be Well prototipa." => Html::escape($translator->translate("import.catalog.upload_help")),
        "Excel fajl (.xlsx)" => Html::escape($translator->translate("import.file.label")),
        "Učitaj i proveri" => Html::escape($translator->translate("import.catalog.upload_button")),
        "Uvozne serije" => Html::escape($translator->translate("import.batches.title")),
        "Fajl" => Html::escape($translator->translate("import.table.file")),
        "Vreme" => Html::escape($translator->translate("import.table.time")),
        "Status" => Html::escape($translator->translate("import.table.status")),
        "Ukupno" => Html::escape($translator->translate("import.table.total")),
        "Ispravni" => Html::escape($translator->translate("import.table.valid")),
        "Upozorenja" => Html::escape($translator->translate("import.table.warnings")),
        "Blokirani" => Html::escape($translator->translate("import.table.blocked")),
        "Još nema učitanih fajlova." => Html::escape($translator->translate("import.empty.catalog_batches")),
        "Izaberi jedinicu mere" => Html::escape($translator->translate("import.option.unit")),
        "Izaberi kategoriju ili bez kategorije" => Html::escape($translator->translate("import.option.category")),
        "Bez kategorije" => Html::escape($translator->translate("import.option.no_category")),
        "Izaberi dobavljača" => Html::escape($translator->translate("import.option.supplier")),
        "Mapiranje potvrđeno" => Html::escape($translator->translate("import.mapping.confirmed")),
        "Izaberite status" => Html::escape($translator->translate("import.status.choose")),
        "Aktivan" => Html::escape($translator->translate("import.status.active")),
        "Neaktivan" => Html::escape($translator->translate("import.status.inactive")),
        "Kategorija" => Html::escape($translator->translate("import.mapping.category")),
        "Jedinica mere" => Html::escape($translator->translate("import.mapping.unit")),
        "Dobavljač" => Html::escape($translator->translate("import.mapping.supplier")),
        "Izaberite odluku" => Html::escape($translator->translate("import.mapping.supplier_decision")),
        "Nema dobavljača / ne povezuj" => Html::escape($translator->translate("import.mapping.no_supplier")),
        "Poveži sa postojećim dobavljačem" => Html::escape($translator->translate("import.mapping.link_supplier")),
        "Status artikla" => Html::escape($translator->translate("import.mapping.item_status")),
        "Potvrdi mapiranje" => Html::escape($translator->translate("import.mapping.confirm")),
        "Pregled i mapiranje uvozne serije" => Html::escape($translator->translate("import.preview.title")),
        "Radni list:" => Html::escape($translator->translate("import.preview.sheet")),
        "Verzija:" => Html::escape($translator->translate("import.preview.version")),
        "Ukupno:" => Html::escape($translator->translate("import.preview.total")),
        "Ispravni:" => Html::escape($translator->translate("import.preview.valid")),
        "Upozorenja:" => Html::escape($translator->translate("import.preview.warnings")),
        "Blokirani:" => Html::escape($translator->translate("import.preview.blocked")),
        "Mapiranje ne kreira dobavljačka pakovanja niti pretpostavlja konverzije. Dobavljačke veze i pakovanja uređuju se zasebno nakon uvoza." => Html::escape($translator->translate("import.preview.mapping_note")),
        "Excel red" => Html::escape($translator->translate("import.preview.excel_row")),
        "Izvorni ID" => Html::escape($translator->translate("import.preview.source_id")),
        "Naziv" => Html::escape($translator->translate("import.preview.name")),
        "Kategorija iz izvora" => Html::escape($translator->translate("import.preview.source_category")),
        "Dobavljač iz izvora" => Html::escape($translator->translate("import.preview.source_supplier")),
        "JM iz izvora" => Html::escape($translator->translate("import.preview.source_unit")),
        "Aktivan iz izvora" => Html::escape($translator->translate("import.preview.source_active")),
        "Provera" => Html::escape($translator->translate("import.preview.check")),
        "Mapiranje" => Html::escape($translator->translate("import.preview.mapping")),
        "Nema redova za prikaz." => Html::escape($translator->translate("import.preview.no_rows")),
        "Odobravanje" => Html::escape($translator->translate("import.approval.title")),
        "Odobrava se tačno verzija" => Html::escape($translator->translate("import.approval.exact_version")),
        "Svaka naknadna izmena mapiranja poništava odobrenje." => Html::escape($translator->translate("import.approval.invalidate")),
        "Odobri ovu verziju" => Html::escape($translator->translate("import.approval.button")),
        "Primena" => Html::escape($translator->translate("import.apply.title")),
        "Primena kreira nove proizvode u jednoj transakciji. Ako jedan red ne prođe, cela transakcija se vraća." => Html::escape($translator->translate("import.apply.atomic")),
        "Primeni u aktivni katalog" => Html::escape($translator->translate("import.apply.button")),
        "Sačuvaj" => Html::escape($translator->translate("common.save")),
        "Sistemski podrazumevani jezik" => Html::escape($translator->translate("admin.language.system")),
        "Podrazumevani jezik organizacije" => Html::escape($translator->translate("admin.language.organization_title")),
        "Jezik" => Html::escape($translator->translate("admin.language.label")),
        "Sačuvaj jezik organizacije" => Html::escape($translator->translate("admin.language.save")),
        "Pravila lozinki" => Html::escape($translator->translate("admin.password.title")),
        "Podrazumevano je najmanje 4 znaka. Pravila se primenjuju pri postavljanju novih lozinki." => Html::escape($translator->translate("admin.password.description")),
        "Minimalan broj znakova" => Html::escape($translator->translate("admin.password.minimum")),
        "Veliko slovo" => Html::escape($translator->translate("admin.password.uppercase")),
        "Malo slovo" => Html::escape($translator->translate("admin.password.lowercase")),
        "Cifra" => Html::escape($translator->translate("admin.password.number")),
        "Poseban znak" => Html::escape($translator->translate("admin.password.symbol")),
        "Sačuvaj pravila" => Html::escape($translator->translate("admin.password.save")),
        "Aktivan" => Html::escape($translator->translate("admin.status.active")),
        "Neaktivan" => Html::escape($translator->translate("admin.status.inactive")),
        "Bez uloge" => Html::escape($translator->translate("admin.role.none")),
        "Samo administrator organizacije može menjati ovu ulogu." => Html::escape($translator->translate("admin.role.restricted")),
        "Upravljanje ovom ulogom je ograničeno." => Html::escape($translator->translate("admin.role.limited")),
        "Pristup svim lokacijama" => Html::escape($translator->translate("admin.location.all")),
        "Članstvo aktivno" => Html::escape($translator->translate("admin.membership.active")),
        "Pregled robno-finansijskih podataka" => Html::escape($translator->translate("admin.permissions.financial_view")),
        "Unos i izmena faktura" => Html::escape($translator->translate("admin.permissions.invoice")),
        "Knjiženja" => Html::escape($translator->translate("admin.permissions.posting")),
        "Evidencija plaćanja" => Html::escape($translator->translate("admin.permissions.payment")),
        "Posebne finansijske privilegije" => Html::escape($translator->translate("admin.permissions.title")),
        "Sačuvaj privilegije" => Html::escape($translator->translate("admin.permissions.save")),
        "Postavi novu lozinku" => Html::escape($translator->translate("admin.password.set_new")),
        "Nova lozinka" => Html::escape($translator->translate("admin.password.new")),
        "Razumem da se menja prijava ovog naloga u svim organizacijama." => Html::escape($translator->translate("admin.password.global_ack")),
        "Sačuvaj novu lozinku" => Html::escape($translator->translate("admin.password.save_new")),
        "Sve lokacije" => Html::escape($translator->translate("admin.location.all_names")),
        "Članstvo je kreirano." => Html::escape($translator->translate("admin.notice.created")),
        "Izmene su sačuvane." => Html::escape($translator->translate("admin.notice.updated")),
        "Finansijske privilegije su ažurirane." => Html::escape($translator->translate("admin.notice.permissions")),
        "Pravila lozinki su sačuvana." => Html::escape($translator->translate("admin.notice.password_policy")),
        "Lozinka je promenjena. Korisnik koristi novu lozinku pri prijavi u sve organizacije." => Html::escape($translator->translate("admin.notice.password")),
        "Podrazumevani jezik organizacije je sačuvan." => Html::escape($translator->translate("admin.notice.language")),
        "Dodaj korisnika" => Html::escape($translator->translate("admin.create.title")),
        "Ako email već postoji u PROCURA sistemu, dodaće se članstvo u ovu organizaciju. Postojeći globalni nalog i pristup drugim organizacijama se ne menjaju." => Html::escape($translator->translate("admin.create.description")),
        "Ime i prezime" => Html::escape($translator->translate("admin.create.name")),
        "Email" => Html::escape($translator->translate("admin.create.email")),
        "Početna lozinka (samo za novi nalog)" => Html::escape($translator->translate("admin.create.initial_password")),
        "Uloga" => Html::escape($translator->translate("admin.create.role")),
        "Pristup svim lokacijama (podrazumevano za Nabavku)" => Html::escape($translator->translate("admin.create.all_locations")),
        "Lokacije (ako nije uključen pristup svim lokacijama):" => Html::escape($translator->translate("admin.create.locations_hint")),
        "Kreiraj članstvo" => Html::escape($translator->translate("admin.create.submit")),
        "Administracija korisnika" => Html::escape($translator->translate("admin.title")),
        "Članovi organizacije" => Html::escape($translator->translate("admin.members.title")),
        "Korisnik" => Html::escape($translator->translate("admin.table.user")),
        "Status" => Html::escape($translator->translate("admin.table.status")),
        "Uloga i dodela lokacija" => Html::escape($translator->translate("admin.table.role_locations")),
        "Trenutne lokacije" => Html::escape($translator->translate("admin.table.current_locations")),
        "Nema članova organizacije." => Html::escape($translator->translate("admin.members.empty")),
        "Dobro došli" => Html::escape($translator->translate("dashboard.welcome")),
        "Automatski (organizacija / sistem)" => Html::escape($translator->translate("dashboard.language.automatic")),
        "Jezik" => Html::escape($translator->translate("dashboard.language.label")),
        "Sačuvaj jezik" => Html::escape($translator->translate("dashboard.language.save")),
        "Podešavanje jezika je sačuvano." => Html::escape($translator->translate("dashboard.language.saved")),
        "Odjavi se" => Html::escape($translator->translate("dashboard.logout")),
        "Vašem nalogu trenutno nisu dodeljene dostupne funkcije." => Html::escape($translator->translate("dashboard.no_permissions")),
        "Organizacija" => Html::escape($translator->translate("dashboard.organization")),
        "Nabavni pregled" => Html::escape($translator->translate("dashboard.menu.procurement")),
        "Otvorene potrebe i priprema nabavke." => Html::escape($translator->translate("dashboard.menu.procurement_desc")),
        "Porudžbenice" => Html::escape($translator->translate("dashboard.menu.orders")),
        "Pregled nacrta i poslatih porudžbenica." => Html::escape($translator->translate("dashboard.menu.orders_desc")),
        "Prijem robe" => Html::escape($translator->translate("dashboard.menu.receiving")),
        "Evidencija pristiglih isporuka." => Html::escape($translator->translate("dashboard.menu.receiving_desc")),
        "Trebovanja" => Html::escape($translator->translate("dashboard.menu.requisitions")),
        "Unos i pregled zahteva za robu." => Html::escape($translator->translate("dashboard.menu.requisitions_desc")),
        "Pregled sopstvenih zahteva za robu." => Html::escape($translator->translate("dashboard.menu.requisitions_own_desc")),
        "Pregled zahteva za dostupne lokacije." => Html::escape($translator->translate("dashboard.menu.requisitions_location_desc")),
        "Proizvodi" => Html::escape($translator->translate("dashboard.menu.products")),
        "Pregled šifarnika proizvoda." => Html::escape($translator->translate("dashboard.menu.products_desc")),
        "Kategorije" => Html::escape($translator->translate("dashboard.menu.categories")),
        "Pregled kategorija proizvoda." => Html::escape($translator->translate("dashboard.menu.categories_desc")),
        "Dobavljači" => Html::escape($translator->translate("dashboard.menu.suppliers")),
        "Pregled dobavljača i veza sa proizvodima." => Html::escape($translator->translate("dashboard.menu.suppliers_desc")),
        "Uvoz kataloga" => Html::escape($translator->translate("dashboard.menu.import")),
        "Učitavanje i kontrola Excel kataloga." => Html::escape($translator->translate("dashboard.menu.import_desc")),
        "Administracija korisnika" => Html::escape($translator->translate("dashboard.menu.admin")),
        "Članovi, uloge i pristup." => Html::escape($translator->translate("dashboard.menu.admin_desc")),
    ];
    $html = preg_replace_callback('/>([^<>]+)</s', static function (array $match) use ($replacements): string {
        return '>' . strtr($match[1], $replacements) . '<';
    }, $html) ?? $html;
    return strtr($html, $protected);
}

function renderPage(string $title, string $content, bool $wide = false): never
{
    header('Content-Type: text/html; charset=utf-8');
    echo '<!doctype html><html lang="' . Html::escape(Translator::instance()->locale()) . '"><head><meta charset="utf-8">';
    echo '<meta name="viewport" content="width=device-width, initial-scale=1">';

    echo '<title>' . Html::escape($title) . ' · PROCURA</title>';
    echo '<style>
        :root{font-family:system-ui,sans-serif;color:#17202a;background:#f3f5f7}
        *{box-sizing:border-box}body{margin:0;min-height:100vh;display:grid;place-items:center;padding:24px}
        main{width:min(460px,100%);background:#fff;border:1px solid #e1e5e9;border-radius:14px;padding:30px}
        h1{font-size:22px;letter-spacing:.06em;margin:0 0 6px}h2{font-size:19px;margin:24px 0 8px}
        p{color:#5b6672;line-height:1.5}.field{margin:16px 0}label{display:block;font-size:14px;font-weight:600;margin-bottom:6px}
        input,select{width:100%;padding:12px;border:1px solid #cbd2d9;border-radius:8px;font:inherit}
        button{width:100%;padding:12px;border:0;border-radius:8px;background:#17202a;color:white;font:inherit;font-weight:600;cursor:pointer}
        .error{padding:10px 12px;border-radius:8px;background:#fff1f0;color:#9f2525;font-size:14px}
        .muted{font-size:12px;color:#78838e;margin-top:20px}
    </style>';
    if ($wide) {
        echo '<style>
            body{display:block;padding:24px}
            main{width:min(1180px,100%);margin:0 auto;background:transparent;border:0;border-radius:0;padding:0}
            .toolbar{display:flex;gap:12px;flex-wrap:wrap;align-items:center;justify-content:space-between}
            .toolbar .field{flex:1 1 240px;min-width:220px}
            .panel{background:#fff;border:1px solid #e1e5e9;border-radius:12px;padding:18px;margin:16px 0;min-width:0}
            .grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(210px,1fr));gap:12px}
            .grid > .panel{margin:0}
            .field{margin:10px 0}
            table{width:100%;border-collapse:collapse;table-layout:auto;font-size:14px}
            th,td{text-align:left;padding:10px;border-bottom:1px solid #e8ebee;vertical-align:top}
            th{color:#5b6672;font-weight:600;white-space:nowrap}
            td{overflow-wrap:anywhere}
            .actions{display:flex;gap:8px;flex-wrap:wrap}
            .actions a,.link{color:#1459a6;text-decoration:none}
            .secondary{background:#e9eef3;color:#17202a}
            .danger{background:#9f2525}
            .status{font-size:12px;padding:3px 7px;border-radius:20px;background:#e8f4eb;white-space:nowrap}
            .inactive{background:#f2e9e9}
            button.inline{width:auto;padding:8px 12px}
            .notice{padding:10px;background:#eef5ff;border-radius:8px;margin:12px 0}
            .muted{color:#78838e;font-size:12px;margin-top:6px}
            .product-autocomplete{position:relative}
            .product-suggestions{position:absolute;z-index:20;top:100%;left:0;right:0;background:#fff;border:1px solid #cbd2d9;border-radius:8px;box-shadow:0 8px 24px #17202a20;max-height:280px;overflow:auto}
            .product-suggestions[hidden]{display:none}
            .product-suggestion{display:block;width:100%;text-align:left;background:#fff;color:#17202a;border-radius:0;border-bottom:1px solid #e8ebee;font-weight:400}
            .product-suggestion:hover,.product-suggestion:focus{background:#eef5ff}
            .module-grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(220px,1fr));gap:14px;margin:20px 0}
            .module-card{display:block;padding:18px;background:#fff;border:1px solid #e1e5e9;border-radius:12px;color:#17202a;text-decoration:none;min-height:90px}
            .module-card:hover{border-color:#8294a8;box-shadow:0 4px 14px #17202a12}
            .module-card strong{display:block;margin-bottom:5px}
            .admin-members td{vertical-align:top}
            .membership-edit{display:grid;gap:10px;min-width:260px}
            .membership-edit .role-field{margin:0}
            .membership-edit .check-row,.admin-create .check-row,.admin-permissions .check-row{display:flex;align-items:center;gap:8px;font-weight:500;margin:0}
            .membership-edit .check-row input,.admin-create .check-row input{width:auto;margin:0}
            .location-checks{display:grid;grid-template-columns:repeat(auto-fit,minmax(140px,1fr));gap:6px}
            .location-checks label{display:flex;align-items:flex-start;gap:7px;font-weight:400;margin:0}
            .location-checks input{width:auto;margin:2px 0 0}
            .admin-create .location-checks{margin-top:8px}
            .admin-policy .policy-checks{display:grid;grid-template-columns:repeat(auto-fit,minmax(190px,1fr));gap:8px}
            .admin-policy .policy-checks label{display:flex;align-items:center;gap:8px;font-weight:500;margin:0}
            .admin-policy .policy-checks input{width:auto;margin:0}
            .admin-permissions{margin-top:8px}
            .admin-permissions summary{cursor:pointer;color:#1459a6}
            .admin-permissions form{display:grid;gap:8px;margin-top:10px}
            @media(max-width:760px){
                body{padding:14px}
                .grid{grid-template-columns:repeat(auto-fit,minmax(145px,1fr))}
                table{display:block;max-width:100%;overflow-x:auto;white-space:nowrap}
                .module-grid{grid-template-columns:1fr}
                .admin-members table{white-space:normal}
            }
        </style>';
    }
    echo '</head><body><main><h1>PROCURA</h1>' . $content . '</main><script src="/assets/app-actions.js" defer></script></body></html>';
    exit;
}

if ($path === '/health') {
    header('Content-Type: application/json; charset=utf-8');
    http_response_code(200);
    echo json_encode(['status' => 'ok', 'application' => 'PROCURA'], JSON_UNESCAPED_SLASHES);
    exit;
}

Session::start();

// Locale selection is presentation-only. Access is still revalidated by each
// protected route before any business operation is allowed.
if (isset($_SESSION['user_id'], $_SESSION['membership_id'], $_SESSION['organization_id'])) {
    $localeMemberships = (new AuthService())->activeMembershipsForUser((string) $_SESSION['user_id']);
    foreach ($localeMemberships as $localeMembership) {
        if (
            hash_equals((string) $localeMembership['membership_id'], (string) $_SESSION['membership_id'])
            && hash_equals((string) $localeMembership['organization_id'], (string) $_SESSION['organization_id'])
        ) {
            Translator::instance()->useLocale(Translator::resolveLocale(
                $localeMembership['user_language'] ?? null,
                $localeMembership['organization_default_language'] ?? null,
                Config::get('APP_LOCALE', 'sr')
            ));
            break;
        }
    }
}

if ($path === '/settings/language' && $method === 'POST') {
    if (!isset($_SESSION['user_id'])) {
        redirectTo('/login');
    }
    if (!Csrf::verify($_POST['_csrf'] ?? null)) {
        http_response_code(419);
        renderPage(Translator::instance()->translate('common.form_expired'), '<p class="error">' . Html::escape(Translator::instance()->translate('common.form_expired_message')) . '</p>');
    }
    $language = trim((string) ($_POST['language_preference'] ?? ''));
    if ($language !== '' && !in_array($language, Translator::supportedLocales(), true)) {
        http_response_code(422);
        renderPage(Translator::instance()->translate('common.error.invalid_language_title'), '<p class="error">' . Html::escape(Translator::instance()->translate('common.error.invalid_language')) . '</p>');
    }
    $statement = Database::connection()->prepare(
        'UPDATE users SET language_preference = :language, updated_at = NOW() WHERE id = :user_id'
    );
    $statement->execute([
        'language' => $language === '' ? null : $language,
        'user_id' => (string) $_SESSION['user_id'],
    ]);
    redirectTo('/app?language_updated=1');
}

if ($path === '/api/requisition-products' && $method === 'GET') {
    header('Content-Type: application/json; charset=utf-8');
    if (!isset($_SESSION['user_id'], $_SESSION['membership_id'], $_SESSION['organization_id'])) {
        http_response_code(401);
        echo json_encode(['code' => 'common.error.unauthenticated', 'error' => Translator::instance()->translate('common.error.unauthenticated')], JSON_UNESCAPED_UNICODE);
        exit;
    }
    $activeMemberships = (new AuthService())->activeMembershipsForUser((string) $_SESSION['user_id']);
    $active = false;
    foreach ($activeMemberships as $membership) {
        if (hash_equals((string) $membership['membership_id'], (string) $_SESSION['membership_id'])
            && hash_equals((string) $membership['organization_id'], (string) $_SESSION['organization_id'])) {
            $active = true;
            break;
        }
    }
    if (!$active || !Authorization::allows((string) $_SESSION['membership_id'], (string) $_SESSION['organization_id'], 'requisition.create')) {
        http_response_code(403);
        echo json_encode(['code' => 'common.error.forbidden', 'error' => Translator::instance()->translate('common.error.forbidden')], JSON_UNESCAPED_UNICODE);
        exit;
    }
    $suggestions = (new ProductSearchService())->suggestForRequisition(
        (string) $_SESSION['membership_id'], (string) $_SESSION['organization_id'],
        (string) ($_GET['q'] ?? '')
    );
    echo json_encode(['items' => $suggestions], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

if ($path === '/login' && $method === 'GET') {
    if (isset($_SESSION['user_id'])) {
        $destination = isset($_SESSION['membership_id'], $_SESSION['organization_id'])
            ? '/app'
            : '/select-organization';
        redirectTo($destination);
    }
    $error = isset($_GET['error']) ? '<p class="error">' . Html::escape(Translator::instance()->translate('auth.login_failed')) . '</p>' : '';
    renderPage(Translator::instance()->translate('auth.login_title'), $error . '
        <h2>' . Html::escape(Translator::instance()->translate('auth.login_title')) . '</h2>
        <p>' . Html::escape(Translator::instance()->translate('auth.login_description')) . '</p>
        <form method="post" action="/login">
            <input type="hidden" name="_csrf" value="' . Html::escape(Csrf::token()) . '">
            <div class="field"><label for="email">' . Html::escape(Translator::instance()->translate('common.email')) . '</label><input id="email" name="email" type="email" maxlength="190" autocomplete="username" required></div>
            <div class="field"><label for="password">' . Html::escape(Translator::instance()->translate('common.password')) . '</label><input id="password" name="password" type="password" maxlength="4096" autocomplete="current-password" required></div>
            <button type="submit">' . Html::escape(Translator::instance()->translate('auth.sign_in')) . '</button>
        </form><div class="muted">PROCURA · Be Well pilot</div>');
}

if ($path === '/login' && $method === 'POST') {
    if (!Csrf::verify($_POST['_csrf'] ?? null)) {
        http_response_code(419);
        renderPage(Translator::instance()->translate('common.form_expired'), '<p class="error">' . Html::escape(Translator::instance()->translate('common.form_expired_message')) . '</p><p><a href="/login">' . Html::escape(Translator::instance()->translate('auth.back_to_sign_in')) . '</a></p>');
    }

    $email = trim((string) ($_POST['email'] ?? ''));
    $password = (string) ($_POST['password'] ?? '');
    $ip = (string) ($_SERVER['REMOTE_ADDR'] ?? 'unknown');
    $throttle = new LoginThrottle();

    if ($throttle->isBlocked($email, $ip)) {
        redirectTo('/login?error=1');
    }

    $result = (new AuthService())->authenticate($email, $password);
    $throttle->record($email, $ip, $result !== null);

    if ($result === null) {
        redirectTo('/login?error=1');
    }

    Session::regenerate();
    $_SESSION['user_id'] = $result['user']['id'];
    $_SESSION['user_name'] = $result['user']['full_name'];
    $_SESSION['memberships'] = $result['memberships'];
    Csrf::rotate();

    if (count($result['memberships']) === 1) {
        $_SESSION['membership_id'] = $result['memberships'][0]['membership_id'];
        $_SESSION['organization_id'] = $result['memberships'][0]['organization_id'];
        $_SESSION['organization_name'] = $result['memberships'][0]['organization_name'];
        redirectTo('/app');
    }

    redirectTo('/select-organization');
}

if ($path === '/select-organization' && $method === 'GET') {
    if (!isset($_SESSION['user_id'])) {
        redirectTo('/login');
    }

    // Refresh membership state so revoked access cannot remain selectable.
    $memberships = (new AuthService())->activeMembershipsForUser((string) $_SESSION['user_id']);
    if (!$memberships) {
        Session::destroy();
        redirectTo('/login');
    }
    $_SESSION['memberships'] = $memberships;

    $options = '';
    foreach ($memberships as $membership) {
        $id = Html::escape((string) $membership['membership_id']);
        $name = Html::escape((string) $membership['organization_name']);
        $options .= '<option value="' . $id . '">' . $name . '</option>';
    }

    renderPage(Translator::instance()->translate('auth.select_organization'), '
        <h2>' . Html::escape(Translator::instance()->translate('auth.select_organization')) . '</h2>
        <p>' . Html::escape(Translator::instance()->translate('auth.multiple_organizations')) . '</p>
        <form method="post" action="/select-organization">
            <input type="hidden" name="_csrf" value="' . Html::escape(Csrf::token()) . '">
            <div class="field"><label for="membership">' . Html::escape(Translator::instance()->translate('common.organization')) . '</label><select id="membership" name="membership_id" required>' . $options . '</select></div>
            <button type="submit">' . Html::escape(Translator::instance()->translate('common.continue')) . '</button>
        </form>');
}

if ($path === '/select-organization' && $method === 'POST') {
    if (!isset($_SESSION['user_id'])) {
        redirectTo('/login');
    }
    if (!Csrf::verify($_POST['_csrf'] ?? null)) {
        http_response_code(419);
        renderPage(Translator::instance()->translate('common.form_expired'), '<p class="error">' . Html::escape(Translator::instance()->translate('common.form_expired_message')) . '</p>');
    }

    // Never trust the membership list stored in the session for authorization.
    $memberships = (new AuthService())->activeMembershipsForUser((string) $_SESSION['user_id']);
    if (!$memberships) {
        Session::destroy();
        redirectTo('/login');
    }
    $_SESSION['memberships'] = $memberships;

    $selectedId = (string) ($_POST['membership_id'] ?? '');
    $selected = null;
    foreach ($memberships as $membership) {
        if (hash_equals((string) $membership['membership_id'], $selectedId)) {
            $selected = $membership;
            break;
        }
    }
    if ($selected === null) {
        http_response_code(403);
        renderPage(Translator::instance()->translate('common.access_denied_title'), '<p class="error">' . Html::escape(Translator::instance()->translate('common.error.forbidden')) . '</p>');
    }

    Session::regenerate();
    $_SESSION['membership_id'] = $selected['membership_id'];
    $_SESSION['organization_id'] = $selected['organization_id'];
    $_SESSION['organization_name'] = $selected['organization_name'];
    Csrf::rotate();
    redirectTo('/app');
}

if ($path === '/logout' && $method === 'POST') {
    if (!Csrf::verify($_POST['_csrf'] ?? null)) {
        http_response_code(419);
        renderPage(Translator::instance()->translate('common.form_expired'), '<p class="error">' . Html::escape(Translator::instance()->translate('common.form_expired_message')) . '</p>');
    }
    Session::destroy();
    redirectTo('/login');
}

// Safe catalog XLSX staging and validation preview.
if (in_array($path, ['/catalog-import', '/catalog-import/upload', '/catalog-import/resolve', '/catalog-import/approve', '/catalog-import/apply'], true)) {
    if (!isset($_SESSION['user_id'], $_SESSION['membership_id'], $_SESSION['organization_id'])) {
        redirectTo('/login');
    }
    $memberships = (new AuthService())->activeMembershipsForUser((string) $_SESSION['user_id']);
    $activeMembership = null;
    foreach ($memberships as $membership) {
        if (
            hash_equals((string) $membership['membership_id'], (string) $_SESSION['membership_id'])
            && hash_equals((string) $membership['organization_id'], (string) $_SESSION['organization_id'])
        ) {
            $activeMembership = $membership;
            break;
        }
    }
    if ($activeMembership === null) {
        Session::destroy();
        redirectTo('/login');
    }
    $membershipId = (string) $activeMembership['membership_id'];
    $organizationId = (string) $activeMembership['organization_id'];
    $importer = new CatalogImportService();

    if ($path !== '/catalog-import' && $method === 'POST') {
        if (!Csrf::verify($_POST['_csrf'] ?? null)) {
            http_response_code(419);
            renderPage(Translator::instance()->translate('common.form_expired'), '<p class="error">' . Html::escape(Translator::instance()->translate('common.form_expired_message')) . '</p>');
        }
        $batchId = trim((string) ($_POST['batch_id'] ?? ''));
        try {
            if ($path === '/catalog-import/resolve') {
                $supplierResolution = (string) ($_POST['supplier_resolution'] ?? '');
                $activeValue = (string) ($_POST['resolved_active'] ?? '');
                if (!in_array($activeValue, ['0', '1'], true)) {
                    throw new CodedRuntimeException('import.error.active_choice_required', 'Izričito izaberite da li je artikal aktivan.');
                }
                $categoryValue = (string) ($_POST['category_id'] ?? '');
                $supplierId = trim((string) ($_POST['supplier_id'] ?? '')) ?: null;
                $importer->resolveRow(
                    $membershipId, $organizationId, $batchId,
                    (int) ($_POST['source_row_number'] ?? 0),
                    ($categoryValue === '__none__' ? null : (trim($categoryValue) ?: throw new CodedRuntimeException('import.error.category_choice_required', 'Izričito izaberite kategoriju ili bez kategorije.'))),
                    (string) ($_POST['unit_id'] ?? ''),
                    $supplierResolution, $supplierId,
                    (int) $activeValue, true
                );
                redirectTo('/catalog-import?batch=' . rawurlencode($batchId) . '&resolved=1');
            }
            if ($path === '/catalog-import/approve') {
                $importer->approveBatch($membershipId, $organizationId, $batchId, (int) ($_POST['version'] ?? 0));
                redirectTo('/catalog-import?batch=' . rawurlencode($batchId) . '&approved=1');
            }
            if ($path === '/catalog-import/apply') {
                $count = $importer->applyBatch($membershipId, $organizationId, $batchId);
                redirectTo('/catalog-import?batch=' . rawurlencode($batchId) . '&applied=' . $count);
            }
        } catch (Throwable $exception) {
            redirectTo('/catalog-import?batch=' . rawurlencode($batchId) . '&error=' . rawurlencode(ErrorPresenter::code($exception)));
        }
    }

    if ($path === '/catalog-import/upload' && $method === 'POST') {
        if (!Csrf::verify($_POST['_csrf'] ?? null)) {
            http_response_code(419);
            renderPage(Translator::instance()->translate('common.form_expired'), '<p class="error">' . Html::escape(Translator::instance()->translate('common.form_expired_message')) . '</p>');
        }
        try {
            $file = $_FILES['workbook'] ?? null;
            if (!is_array($file) || ($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
                throw new CodedRuntimeException('import.error.file_required', 'Izaberite XLSX fajl i proverite da li je upload uspešno završen.');
            }
            if ((int) ($file['size'] ?? 0) > 10 * 1024 * 1024) {
                throw new CodedRuntimeException('import.error.file_too_large', 'Maksimalna veličina fajla je 10 MB.');
            }
            $batchId = $importer->stageXlsx(
                $membershipId, $organizationId,
                (string) $file['tmp_name'], (string) $file['name']
            );
            redirectTo('/catalog-import?batch=' . rawurlencode($batchId) . '&staged=1');
        } catch (Throwable $exception) {
            redirectTo('/catalog-import?error=' . rawurlencode(ErrorPresenter::code($exception)));
        }
    }

    if ($path === '/catalog-import' && $method === 'GET') {
        $batches = $importer->listBatches($membershipId, $organizationId);
        $selectedId = trim((string) ($_GET['batch'] ?? ''));
        $preview = null;
        if ($selectedId !== '') {
            try {
                $preview = $importer->getBatch($membershipId, $organizationId, $selectedId);
            } catch (Throwable $exception) {
                http_response_code(404);
            renderPage(Translator::instance()->translate('import.error.not_found'), '<p class="error">' . Html::escape(Translator::instance()->translate('import.error.batch_missing')) . '</p>');
            }
        }
        $notice = isset($_GET['staged']) ? '<p class="notice">Fajl je sačuvan u privremenu evidenciju. Aktivni šifarnik nije menjan.</p>' : '';
        if (isset($_GET['error'])) { $notice = '<p class="error">' . Html::escape(ErrorPresenter::messageForCode((string) $_GET['error'])) . '</p>'; }
        if (isset($_GET['resolved'])) { $notice = '<p class="notice">Mapiranje reda je sačuvano; prethodno odobrenje je poništeno.</p>'; }
        if (isset($_GET['approved'])) { $notice = '<p class="notice">Tačna verzija uvozne serije je odobrena.</p>'; }
        if (isset($_GET['applied'])) { $notice = '<p class="notice">U katalog je upisano ' . (int) $_GET['applied'] . ' proizvoda.</p>'; }

        $uploadForm = '<section class="panel"><h2>Učitaj Excel katalog</h2>
            <p>Prihvata se XLSX do 10 MB sa radnim listom ARTIKLI i očekivanim kolonama iz Be Well prototipa.</p>
            <form method="post" action="/catalog-import/upload" enctype="multipart/form-data">
            <input type="hidden" name="_csrf" value="' . Html::escape(Csrf::token()) . '">
            <div class="field"><label for="workbook">Excel fajl (.xlsx)</label><input id="workbook" name="workbook" type="file" accept=".xlsx,application/vnd.openxmlformats-officedocument.spreadsheetml.sheet" required></div>
            <button type="submit">Učitaj i proveri</button></form></section>';

        $batchRows = '';
        foreach ($batches as $batch) {
            $batchRows .= '<tr><td><a href="/catalog-import?batch=' . rawurlencode((string) $batch['id']) . '"><span data-i18n-raw>' . Html::escape((string) $batch['source_filename']) . '</span></a></td><td><span data-i18n-raw>' . Html::escape((string) $batch['created_at']) . '</span></td><td><span data-i18n-raw>' . Html::escape((string) $batch['status']) . '</span></td><td>' . (int) $batch['total_rows'] . '</td><td>' . (int) $batch['valid_rows'] . '</td><td>' . (int) $batch['warning_rows'] . '</td><td>' . (int) $batch['blocked_rows'] . '</td></tr>';
        }
        $batchTable = '<section class="panel"><h2>Uvozne serije</h2><table><thead><tr><th>Fajl</th><th>Vreme</th><th>Status</th><th>Ukupno</th><th>Ispravni</th><th>Upozorenja</th><th>Blokirani</th></tr></thead><tbody>' . ($batchRows ?: '<tr><td colspan="7">Još nema učitanih fajlova.</td></tr>') . '</tbody></table></section>';

        $previewHtml = '';
        $batchControls = '';
        if ($preview !== null) {
            $catalog = new CatalogService();
            $unitRows = $catalog->listUnits();
            $categoryRows = $catalog->listCategories($membershipId, $organizationId);
            $supplierRows = (new SupplierService())->listSuppliers($membershipId, $organizationId);
            $rowsHtml = '';
            foreach ($preview['rows'] as $row) {
                $normalized = json_decode((string) $row['normalized_data'], true) ?: [];
                $messages = json_decode((string) $row['validation_messages'], true) ?: [];
                $messageHtml = '';
                foreach ($messages as $message) {
                    $messageHtml .= '<div class="' . (($message['severity'] ?? '') === 'error' ? 'error' : 'muted') . '" data-i18n-raw>' . Html::escape((string) ($message['message'] ?? '')) . '</div>';
                }
                $sourceUnit = (string) ($normalized['Jedinica mere'] ?? '');
                $sourceCategory = (string) ($normalized['Kategorija'] ?? '');
                $sourceSupplier = trim((string) ($normalized['Dobavljač iz izvora'] ?? ''));
                $sourceActive = function_exists('mb_strtolower')
                    ? mb_strtolower(trim((string) ($normalized['Aktivan'] ?? '')), 'UTF-8')
                    : strtolower(trim((string) ($normalized['Aktivan'] ?? '')));
                $activeDefault = in_array($sourceActive, ['1', 'da', 'true', 'yes', 'aktivno'], true) ? '1'
                    : (in_array($sourceActive, ['0', 'ne', 'false', 'no', 'neaktivno'], true) ? '0' : '');
                $unitOptions = '<option value="">Izaberi jedinicu mere</option>';
                foreach ($unitRows as $unit) {
                    $exactSourceMatch = $sourceUnit !== '' && ($sourceUnit === $unit['code'] || $sourceUnit === $unit['name'] || $sourceUnit === $unit['symbol']);
                    $selected = (($row['mapped_unit_id'] ?? null) === $unit['id'] || (($row['mapped_unit_id'] ?? null) === null && $exactSourceMatch)) ? ' selected' : '';
                    $unitOptions .= '<option data-i18n-raw value="' . Html::escape((string) $unit['id']) . '"' . $selected . '>' . Html::escape((string) $unit['name']) . ' (' . Html::escape((string) $unit['symbol']) . ')</option>';
                }
                $categoryNoneSelected = ($row['category_resolved'] ?? 0) == 1 && ($row['mapped_category_id'] ?? null) === null;
                $categoryOptions = '<option value="">Izaberi kategoriju ili bez kategorije</option><option value="__none__"' . (($sourceCategory === '' && ($row['category_resolved'] ?? 0) != 1) || $categoryNoneSelected ? ' selected' : '') . '>Bez kategorije</option>';
                foreach ($categoryRows as $category) {
                    if ((int) $category['is_active'] !== 1) { continue; }
                    $selected = (($row['mapped_category_id'] ?? null) === $category['id'] || (($row['mapped_category_id'] ?? null) === null && $sourceCategory !== '' && $sourceCategory === $category['name'])) ? ' selected' : '';
                    $categoryOptions .= '<option data-i18n-raw value="' . Html::escape((string) $category['id']) . '"' . $selected . '>' . Html::escape((string) $category['name']) . '</option>';
                }
                $supplierOptions = '<option value="">Izaberi dobavljača</option>';
                foreach ($supplierRows as $supplier) {
                    $selected = ($row['mapped_supplier_id'] ?? null) === $supplier['id'] ? ' selected' : '';
                    $supplierOptions .= '<option data-i18n-raw value="' . Html::escape((string) $supplier['id']) . '"' . $selected . '>' . Html::escape((string) $supplier['name']) . '</option>';
                }
                $resolved = (int) ($row['mapping_confirmed'] ?? 0) === 1;
                $mapping = $resolved ? '<span class="status">Mapiranje potvrđeno</span>' : '';
                if (!$resolved && !in_array($preview['status'], ['approved', 'applied'], true)) {
                    $supplierDecision = $sourceSupplier === '' ? ' selected' : '';
                    $activeOptions = '<option value="">Izaberite status</option><option value="1"' . ($activeDefault === '1' ? ' selected' : '') . '>Aktivan</option><option value="0"' . ($activeDefault === '0' ? ' selected' : '') . '>Neaktivan</option>';
                    $mapping = '<form method="post" action="/catalog-import/resolve">
                        <input type="hidden" name="_csrf" value="' . Html::escape(Csrf::token()) . '">
                        <input type="hidden" name="batch_id" value="' . Html::escape((string) $preview['id']) . '">
                        <input type="hidden" name="source_row_number" value="' . (int) $row['source_row_number'] . '">
                        <label>Kategorija</label><select name="category_id" required>' . $categoryOptions . '</select>
                        <label>Jedinica mere</label><select name="unit_id" required>' . $unitOptions . '</select>
                        <label>Dobavljač</label><select name="supplier_resolution" required><option value="">Izaberite odluku</option><option value="not_applicable"' . $supplierDecision . '>Nema dobavljača / ne povezuj</option><option value="linked">Poveži sa postojećim dobavljačem</option></select>
                        <select name="supplier_id">' . $supplierOptions . '</select>
                        <label>Status artikla</label><select name="resolved_active" required>' . $activeOptions . '</select>
                        <button type="submit">Potvrdi mapiranje</button></form>';
                }
                $rowsHtml .= '<tr><td>' . (int) $row['source_row_number'] . '</td><td><span data-i18n-raw>' . Html::escape((string) ($normalized['ID artikla'] ?? '')) . '</span></td><td><span data-i18n-raw>' . Html::escape((string) ($normalized['Naziv artikla (latinica)'] ?? '')) . '</span></td><td><span data-i18n-raw>' . Html::escape((string) ($normalized['Kategorija'] ?? '')) . '</span></td><td><span data-i18n-raw>' . Html::escape((string) ($normalized['Dobavljač iz izvora'] ?? '')) . '</span></td><td><span data-i18n-raw>' . Html::escape((string) ($normalized['Jedinica mere'] ?? '')) . '</span></td><td><span data-i18n-raw>' . Html::escape((string) ($normalized['Aktivan'] ?? '')) . '</span></td><td><span data-i18n-raw>' . Html::escape((string) $row['status']) . '</span></td><td>' . ($messageHtml ?: '—') . '</td><td>' . $mapping . '</td></tr>';
            }
            $previewHtml = '<section class="panel"><h2>Pregled i mapiranje uvozne serije</h2>
                <p><strong>' . '<span data-i18n-raw>' . Html::escape((string) $preview['source_filename']) . '</span></strong> · SHA-256: <code data-i18n-raw>' . Html::escape((string) $preview['source_sha256']) . '</code></p>
                <p>Radni list: ' . '<span data-i18n-raw>' . Html::escape((string) $preview['source_sheet']) . '</span> · Verzija: ' . (int) $preview['version'] . ' · Status: ' . '<span data-i18n-raw>' . Html::escape((string) $preview['status']) . '</span></p>
                <p>Ukupno: ' . (int) $preview['total_rows'] . ' · Ispravni: ' . (int) $preview['valid_rows'] . ' · Upozorenja: ' . (int) $preview['warning_rows'] . ' · Blokirani: ' . (int) $preview['blocked_rows'] . '</p>
                <p class="notice">Mapiranje ne kreira dobavljačka pakovanja niti pretpostavlja konverzije. Dobavljačke veze i pakovanja uređuju se zasebno nakon uvoza.</p>
                <table><thead><tr><th>Excel red</th><th>Izvorni ID</th><th>Naziv</th><th>Kategorija iz izvora</th><th>Dobavljač iz izvora</th><th>JM iz izvora</th><th>Aktivan iz izvora</th><th>Status</th><th>Provera</th><th>Mapiranje</th></tr></thead><tbody>' . ($rowsHtml ?: '<tr><td colspan="10">Nema redova za prikaz.</td></tr>') . '</tbody></table></section>';

            if ($preview['status'] === 'validated') {
                $batchControls = '<section class="panel"><h3>Odobravanje</h3><p>Odobrava se tačno verzija ' . (int) $preview['version'] . '. Svaka naknadna izmena mapiranja poništava odobrenje.</p>
                    <form method="post" action="/catalog-import/approve"><input type="hidden" name="_csrf" value="' . Html::escape(Csrf::token()) . '"><input type="hidden" name="batch_id" value="' . Html::escape((string) $preview['id']) . '"><input type="hidden" name="version" value="' . (int) $preview['version'] . '"><button type="submit">Odobri ovu verziju</button></form></section>';
            } elseif ($preview['status'] === 'approved') {
                $batchControls = '<section class="panel"><h3>Primena</h3><p>Primena kreira nove proizvode u jednoj transakciji. Ako jedan red ne prođe, cela transakcija se vraća.</p>
                    <form method="post" action="/catalog-import/apply"><input type="hidden" name="_csrf" value="' . Html::escape(Csrf::token()) . '"><input type="hidden" name="batch_id" value="' . Html::escape((string) $preview['id']) . '"><button type="submit">Primeni u aktivni katalog</button></form></section>';
            }
        }
        $content = '<div class="toolbar"><div><h2>Uvoz kataloga</h2><p>' . Html::escape(Translator::instance()->translate('common.organization')) . ': <strong>' . '<span data-i18n-raw>' . Html::escape((string) $_SESSION['organization_name']) . '</span></strong></p></div><div><a href="/catalog">Proizvodi</a> · <a href="/categories">Kategorije</a> · <a href="/suppliers">Dobavljači</a> · <a href="/app">Kontrolna tabla</a></div></div>' . $notice . $uploadForm . $previewHtml . $batchControls . $batchTable;
        $content = translateUiMarkup($content);
        renderPage(Translator::instance()->translate('dashboard.menu.import'), $content, true);
    }
}

// Supplier directory and product-supplier mapping administration.
if (in_array($path, ['/suppliers', '/suppliers/save', '/suppliers/map', '/suppliers/mapping-deactivate'], true)) {
    if (!isset($_SESSION['user_id'], $_SESSION['membership_id'], $_SESSION['organization_id'])) {
        redirectTo('/login');
    }
    $memberships = (new AuthService())->activeMembershipsForUser((string) $_SESSION['user_id']);
    $activeMembership = null;
    foreach ($memberships as $membership) {
        if (
            hash_equals((string) $membership['membership_id'], (string) $_SESSION['membership_id'])
            && hash_equals((string) $membership['organization_id'], (string) $_SESSION['organization_id'])
        ) {
            $activeMembership = $membership;
            break;
        }
    }
    if ($activeMembership === null) {
        Session::destroy();
        redirectTo('/login');
    }
    $membershipId = (string) $activeMembership['membership_id'];
    $organizationId = (string) $activeMembership['organization_id'];
    $suppliers = new SupplierService();
    $catalog = new CatalogService();

    if ($path !== '/suppliers' && !Csrf::verify($_POST['_csrf'] ?? null)) {
        http_response_code(419);
        renderPage(Translator::instance()->translate('common.form_expired'), '<p class="error">' . Html::escape(Translator::instance()->translate('common.form_expired_message')) . '</p>');
    }
    if ($path === '/suppliers/save' && $method === 'POST') {
        try {
            $suppliers->createSupplier(
                $membershipId, $organizationId,
                (string) ($_POST['name'] ?? ''),
                trim((string) ($_POST['code'] ?? '')) ?: null,
                trim((string) ($_POST['contact_name'] ?? '')) ?: null,
                trim((string) ($_POST['email'] ?? '')) ?: null,
                trim((string) ($_POST['phone'] ?? '')) ?: null,
                trim((string) ($_POST['address'] ?? '')) ?: null,
                strtoupper(trim((string) ($_POST['currency'] ?? 'RSD')))
            );
            redirectTo('/suppliers?saved=1');
        } catch (Throwable $exception) {
            redirectTo('/suppliers?error=' . rawurlencode(ErrorPresenter::code($exception)));
        }
    }
    if ($path === '/suppliers/map' && $method === 'POST') {
        try {
            $mappingId = trim((string) ($_POST['mapping_id'] ?? ''));
            if ($mappingId !== '') {
                $suppliers->updateProductMapping(
                    $membershipId, $organizationId, $mappingId,
                    (string) ($_POST['order_unit_id'] ?? ''),
                    (string) ($_POST['units_per_order_unit'] ?? '1'),
                    trim((string) ($_POST['supplier_sku'] ?? '')) ?: null,
                    trim((string) ($_POST['supplier_product_name'] ?? '')) ?: null,
                    isset($_POST['preferred'])
                );
            } else {
                $suppliers->mapProductToSupplier(
                    $membershipId, $organizationId,
                    (string) ($_POST['product_id'] ?? ''),
                    (string) ($_POST['supplier_id'] ?? ''),
                    (string) ($_POST['order_unit_id'] ?? ''),
                    (string) ($_POST['units_per_order_unit'] ?? '1'),
                    trim((string) ($_POST['supplier_sku'] ?? '')) ?: null,
                    trim((string) ($_POST['supplier_product_name'] ?? '')) ?: null,
                    isset($_POST['preferred'])
                );
            }
            redirectTo('/suppliers?mapped=1');
        } catch (Throwable $exception) {
            redirectTo('/suppliers?error=' . rawurlencode(ErrorPresenter::code($exception)));
        }
    }
    if ($path === '/suppliers/mapping-deactivate' && $method === 'POST') {
        try {
            $suppliers->deactivateProductMapping(
                $membershipId, $organizationId, (string) ($_POST['mapping_id'] ?? '')
            );
            redirectTo('/suppliers?mapping_deactivated=1');
        } catch (Throwable $exception) {
            redirectTo('/suppliers?error=' . rawurlencode(ErrorPresenter::code($exception)));
        }
    }
    if ($path === '/suppliers' && $method === 'GET') {
        if (!Procura\Auth\Authorization::allows($membershipId, $organizationId, 'supplier.view')) {
            http_response_code(403);
            renderPage(Translator::instance()->translate('common.access_denied_title'), '<p class="error">' . Html::escape(Translator::instance()->translate('common.error.forbidden')) . '</p>');
        }
        $canManage = Procura\Auth\Authorization::allows($membershipId, $organizationId, 'supplier.manage');
        $supplierRows = $suppliers->listSuppliers($membershipId, $organizationId);
        $productRows = $catalog->listProducts($membershipId, $organizationId, true);
        $units = $catalog->listUnits();
        $mappings = $suppliers->listProductMappings($membershipId, $organizationId);
        $editMapping = null;
        $editId = trim((string) ($_GET['edit_mapping'] ?? ''));
        foreach ($mappings as $mapping) {
            if ($mapping['id'] === $editId) { $editMapping = $mapping; break; }
        }
        $supplierOptions = '<option value="">Izaberite dobavljača</option>';
        foreach ($supplierRows as $supplier) {
            $supplierOptions .= '<option data-i18n-raw value="' . Html::escape((string) $supplier['id']) . '">' . Html::escape((string) $supplier['name']) . '</option>';
        }
        $productOptions = '<option value="">Izaberite proizvod</option>';
        foreach ($productRows as $product) {
            $productOptions .= '<option data-i18n-raw value="' . Html::escape((string) $product['id']) . '">' . Html::escape((string) $product['name']) . ' · ' . Html::escape((string) ($product['sku'] ?? Translator::instance()->translate('catalog.no_sku'))) . '</option>';
        }
        $unitOptions = '';
        foreach ($units as $unit) {
            $selected = $editMapping && $editMapping['order_unit_id'] === $unit['id'] ? ' selected' : '';
            $unitOptions .= '<option data-i18n-raw value="' . Html::escape((string) $unit['id']) . '"' . $selected . '>' . Html::escape((string) $unit['name']) . ' (' . Html::escape((string) $unit['symbol']) . ')</option>';
        }
        $supplierForm = '';
        $mappingForm = '';
        if ($canManage) {
            $supplierForm = '<section class="panel"><h2>Novi dobavljač</h2><form method="post" action="/suppliers/save"><input type="hidden" name="_csrf" value="' . Html::escape(Csrf::token()) . '"><div class="grid">
                <div class="field"><label>Naziv</label><input name="name" maxlength="190" required></div>
                <div class="field"><label>' . Html::escape(Translator::instance()->translate('catalog.form.sku')) . '</label><input name="code" maxlength="60"></div>
                <div class="field"><label>Kontakt osoba</label><input name="contact_name" maxlength="190"></div>
                <div class="field"><label>Email</label><input name="email" type="email" maxlength="190"></div>
                <div class="field"><label>Telefon</label><input name="phone" maxlength="80"></div>
                <div class="field"><label>Adresa</label><input name="address" maxlength="255"></div>
                <div class="field"><label>Valuta</label><input name="currency" value="RSD" maxlength="3" required></div>
                </div><button type="submit">Dodaj dobavljača</button></form></section>';
            $mappingForm = '<section class="panel"><h2>' . ($editMapping ? 'Izmena veze proizvoda i dobavljača' : 'Poveži proizvod sa dobavljačem') . '</h2><form method="post" action="/suppliers/map">
                <input type="hidden" name="_csrf" value="' . Html::escape(Csrf::token()) . '">
                <input type="hidden" name="mapping_id" value="' . Html::escape((string) ($editMapping['id'] ?? '')) . '">
                <div class="grid">' .
                (!$editMapping ? '<div class="field"><label>Proizvod</label><select name="product_id" required>' . $productOptions . '</select></div><div class="field"><label>Dobavljač</label><select name="supplier_id" required>' . $supplierOptions . '</select></div>' : '<div class="field"><label>Proizvod</label><input value="' . Html::escape((string) $editMapping['product_name']) . '" disabled></div><div class="field"><label>Dobavljač</label><input value="' . Html::escape((string) $editMapping['supplier_name']) . '" disabled></div>') . '
                <div class="field"><label>Dobavljačka šifra</label><input name="supplier_sku" maxlength="100" value="' . Html::escape((string) ($editMapping['supplier_sku'] ?? '')) . '"></div>
                <div class="field"><label>Naziv kod dobavljača</label><input name="supplier_product_name" maxlength="190" value="' . Html::escape((string) ($editMapping['supplier_product_name'] ?? '')) . '"></div>
                <div class="field"><label>Jedinica poručivanja</label><select name="order_unit_id" required>' . $unitOptions . '</select></div>
                <div class="field"><label>Osnovnih jedinica u pakovanju</label><input name="units_per_order_unit" type="number" min="0.000001" step="0.000001" value="' . Html::escape((string) ($editMapping['units_per_order_unit'] ?? '1')) . '" required></div>
                </div><label><input type="checkbox" name="preferred" value="1"' . ($editMapping && (int) $editMapping['is_preferred'] === 1 ? ' checked' : '') . '> Preferirani dobavljač za ovaj proizvod</label>
                <div class="actions"><button type="submit">' . ($editMapping ? 'Sačuvaj vezu' : 'Poveži dobavljača') . '</button>' . ($editMapping ? '<a class="link" href="/suppliers">' . Html::escape(Translator::instance()->translate('catalog.form.cancel')) . '</a>' : '') . '</div></form></section>';
        }
        $supplierTable = '';
        foreach ($supplierRows as $supplier) {
            $supplierTable .= '<tr><td><span data-i18n-raw>' . Html::escape((string) $supplier['name']) . '</span></td><td><span data-i18n-raw>' . Html::escape((string) ($supplier['pib'] ?? '—')) . '</span></td><td><span data-i18n-raw>' . Html::escape((string) ($supplier['registration_number'] ?? '—')) . '</span></td><td><span data-i18n-raw>' . Html::escape((string) ($supplier['jbkjs'] ?? '—')) . '</span></td><td><span data-i18n-raw>' . Html::escape((string) ($supplier['contact_name'] ?? '—')) . '</span></td><td><span data-i18n-raw>' . Html::escape((string) ($supplier['phone'] ?? '—')) . '</span></td><td><span data-i18n-raw>' . Html::escape((string) ($supplier['email'] ?? '—')) . '</span></td><td>' . ((int) ($supplier['is_customer'] ?? 0) === 1 ? 'Da' : 'Ne') . '</td><td>' . (($supplier['vat_registered'] ?? null) === null ? '—' : ((int) $supplier['vat_registered'] === 1 ? 'Da' : 'Ne')) . '</td><td><span data-i18n-raw>' . Html::escape((string) $supplier['currency']) . '</span></td></tr>';
        }
        $mappingTable = '';
        foreach ($mappings as $mapping) {
            $active = (int) $mapping['is_active'] === 1;
            $mappingTable .= '<tr><td><span data-i18n-raw>' . Html::escape((string) $mapping['product_name']) . '</span></td><td><span data-i18n-raw>' . Html::escape((string) $mapping['supplier_name']) . '</span></td><td><span data-i18n-raw>' . Html::escape((string) ($mapping['supplier_sku'] ?? '—')) . '</span></td><td><span data-i18n-raw>' . Html::escape((string) $mapping['order_unit_symbol']) . ' × ' . Html::escape((string) $mapping['units_per_order_unit']) . '</span></td><td>' . ((int) $mapping['is_preferred'] === 1 ? 'Da' : 'Ne') . '</td><td>' . ($active ? 'Aktivna' : 'Neaktivna') . '</td><td>' .
                ($canManage ? '<div class="actions"><a href="/suppliers?edit_mapping=' . rawurlencode((string) $mapping['id']) . '">' . ($active ? 'Izmeni' : 'Reaktiviraj / izmeni') . '</a>' . ($active ? '<form method="post" action="/suppliers/mapping-deactivate"><input type="hidden" name="_csrf" value="' . Html::escape(Csrf::token()) . '"><input type="hidden" name="mapping_id" value="' . Html::escape((string) $mapping['id']) . '"><button class="inline danger" type="submit">Deaktiviraj</button></form>' : '') . '</div>' : '—') . '</td></tr>';
        }
        $notice = isset($_GET['saved']) ? '<p class="notice">Dobavljač je dodat.</p>' : '';
        if (isset($_GET['mapped'])) { $notice = '<p class="notice">Veza proizvoda i dobavljača je sačuvana.</p>'; }
        if (isset($_GET['mapping_deactivated'])) { $notice = '<p class="notice">Veza je deaktivirana.</p>'; }
        if (isset($_GET['error'])) { $notice = '<p class="error">' . Html::escape(ErrorPresenter::messageForCode((string) $_GET['error'])) . '</p>'; }
        $content = '<div class="toolbar"><div><h2>Dobavljači i veze proizvoda</h2><p>' . Html::escape(Translator::instance()->translate('common.organization')) . ': <strong>' . Html::escape((string) $_SESSION['organization_name']) . '</strong></p></div><div><a href="/supplier-import">Uvoz dobavljača</a> · <a href="/catalog">Proizvodi</a> · <a href="/categories">Kategorije</a> · <a href="/app">Kontrolna tabla</a></div></div>' . $notice . $supplierForm . $mappingForm .
            '<section class="panel"><h2>Aktivni dobavljači (' . count($supplierRows) . ')</h2><table><thead><tr><th>Naziv</th><th>PIB</th><th>Matični broj</th><th>JBKJS</th><th>Kontakt</th><th>Telefon</th><th>Email</th><th>Kupac</th><th>PDV</th><th>Valuta</th></tr></thead><tbody>' . ($supplierTable ?: '<tr><td colspan="10">Nema dobavljača.</td></tr>') . '</tbody></table></section>' .
            '<section class="panel"><h2>Veze proizvoda i dobavljača (' . count($mappings) . ')</h2><table><thead><tr><th>Proizvod</th><th>Dobavljač</th><th>Šifra dobavljača</th><th>Pakovanje</th><th>Preferirani</th><th>Status</th><th>Akcije</th></tr></thead><tbody>' . ($mappingTable ?: '<tr><td colspan="7">Nema veza.</td></tr>') . '</tbody></table></section>';
        $content = translateUiMarkup($content);
        renderPage(Translator::instance()->translate('suppliers.title'), $content, true);
    }
}



// Staged Octopus supplier registry import.
if (in_array($path, ['/supplier-import', '/supplier-import/upload', '/supplier-import/resolve', '/supplier-import/approve', '/supplier-import/apply'], true)) {
    if (!isset($_SESSION['user_id'], $_SESSION['membership_id'], $_SESSION['organization_id'])) {
        redirectTo('/login');
    }
    $memberships = (new AuthService())->activeMembershipsForUser((string) $_SESSION['user_id']);
    $activeMembership = null;
    foreach ($memberships as $membership) {
        if (
            hash_equals((string) $membership['membership_id'], (string) $_SESSION['membership_id'])
            && hash_equals((string) $membership['organization_id'], (string) $_SESSION['organization_id'])
        ) {
            $activeMembership = $membership;
            break;
        }
    }
    if ($activeMembership === null) {
        Session::destroy();
        redirectTo('/login');
    }

    $membershipId = (string) $activeMembership['membership_id'];
    $organizationId = (string) $activeMembership['organization_id'];
    if (!Authorization::allows($membershipId, $organizationId, 'supplier.manage')) {
        http_response_code(403);
        renderPage(Translator::instance()->translate('common.access_denied_title'), '<p class="error">' . Html::escape(Translator::instance()->translate('common.error.forbidden')) . '</p>');
    }

    $importer = new SupplierImportService();
    if ($method === 'POST' && !Csrf::verify($_POST['_csrf'] ?? null)) {
        http_response_code(419);
        renderPage(Translator::instance()->translate('common.form_expired'), '<p class="error">' . Html::escape(Translator::instance()->translate('common.form_expired_message')) . '</p>');
    }

    if ($path === '/supplier-import/upload' && $method === 'POST') {
        try {
            $file = $_FILES['workbook'] ?? null;
            if (!is_array($file) || ($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
                throw new CodedRuntimeException('import.error.file_required', 'Izaberite XLSX fajl i proverite da li je upload uspešno završen.');
            }
            if ((int) ($file['size'] ?? 0) > 10 * 1024 * 1024) {
                throw new CodedRuntimeException('import.error.file_too_large', 'Maksimalna veličina fajla je 10 MB.');
            }
            $batchId = $importer->stageXlsx(
                $membershipId, $organizationId,
                (string) $file['tmp_name'], (string) $file['name']
            );
            redirectTo('/supplier-import?batch=' . rawurlencode($batchId) . '&staged=1');
        } catch (Throwable $exception) {
            redirectTo('/supplier-import?error=' . rawurlencode(ErrorPresenter::code($exception)));
        }
    }

    if ($path === '/supplier-import/resolve' && $method === 'POST') {
        try {
            $importer->resolveRow(
                $membershipId, $organizationId,
                (string) ($_POST['batch_id'] ?? ''),
                (int) ($_POST['source_row_number'] ?? 0),
                (string) ($_POST['resolution'] ?? ''),
                trim((string) ($_POST['supplier_id'] ?? '')) ?: null
            );
            redirectTo('/supplier-import?batch=' . rawurlencode((string) ($_POST['batch_id'] ?? '')) . '&resolved=1');
        } catch (Throwable $exception) {
            redirectTo('/supplier-import?batch=' . rawurlencode((string) ($_POST['batch_id'] ?? '')) . '&error=' . rawurlencode(ErrorPresenter::code($exception)));
        }
    }

    if ($path === '/supplier-import/approve' && $method === 'POST') {
        try {
            $importer->approveBatch(
                $membershipId, $organizationId,
                (string) ($_POST['batch_id'] ?? ''),
                (int) ($_POST['version'] ?? 0)
            );
            redirectTo('/supplier-import?batch=' . rawurlencode((string) ($_POST['batch_id'] ?? '')) . '&approved=1');
        } catch (Throwable $exception) {
            redirectTo('/supplier-import?batch=' . rawurlencode((string) ($_POST['batch_id'] ?? '')) . '&error=' . rawurlencode(ErrorPresenter::code($exception)));
        }
    }

    if ($path === '/supplier-import/apply' && $method === 'POST') {
        try {
            $count = $importer->applyBatch(
                $membershipId, $organizationId, (string) ($_POST['batch_id'] ?? '')
            );
            redirectTo('/supplier-import?batch=' . rawurlencode((string) ($_POST['batch_id'] ?? '')) . '&applied=' . $count);
        } catch (Throwable $exception) {
            redirectTo('/supplier-import?batch=' . rawurlencode((string) ($_POST['batch_id'] ?? '')) . '&error=' . rawurlencode(ErrorPresenter::code($exception)));
        }
    }

    if ($path === '/supplier-import' && $method === 'GET') {
        $batches = $importer->listBatches($membershipId, $organizationId);
        $supplierRows = (new SupplierService())->listSuppliers($membershipId, $organizationId, false);
        $selectedId = trim((string) ($_GET['batch'] ?? ''));
        $preview = null;
        if ($selectedId !== '') {
            try {
                $preview = $importer->getBatch($membershipId, $organizationId, $selectedId);
            } catch (Throwable $exception) {
                http_response_code(404);
            renderPage(Translator::instance()->translate('supplier_import.error.batch_not_found'), '<p class="error">' . Html::escape(Translator::instance()->translate('supplier_import.error.batch_not_found')) . '</p>');
            }
        }

        $notice = '';
        if (isset($_GET['staged'])) { $notice = '<p class="notice">Excel je učitan u privremeni pregled. Aktivni registar još nije menjan.</p>'; }
        if (isset($_GET['resolved'])) { $notice = '<p class="notice">Odluka za red je sačuvana; prethodno odobrenje je poništeno.</p>'; }
        if (isset($_GET['approved'])) { $notice = '<p class="notice">Tačna verzija uvozne serije je odobrena.</p>'; }
        if (isset($_GET['applied'])) { $notice = '<p class="notice">Izmenjeno ili dodato dobavljača: ' . (int) $_GET['applied'] . '.</p>'; }
        if (isset($_GET['error'])) { $notice = '<p class="error">' . Html::escape(ErrorPresenter::messageForCode((string) $_GET['error'])) . '</p>'; }

        $uploadForm = '<section class="panel"><h2>Učitaj Octopus registar dobavljača</h2>
            <p>Prihvata se XLSX do 10 MB. Potrebna su polja PIB, Matični broj, JBKJS, Naziv, Adresa, Telefon, Email, Kupac, Dobavljač, U sistemu PDV i Aktivan. Prvi radni list se koristi za uvoz.</p>
            <form method="post" action="/supplier-import/upload" enctype="multipart/form-data">
            <input type="hidden" name="_csrf" value="' . Html::escape(Csrf::token()) . '">
            <div class="field"><label for="workbook">Excel fajl (.xlsx)</label><input id="workbook" name="workbook" type="file" accept=".xlsx,application/vnd.openxmlformats-officedocument.spreadsheetml.sheet" required></div>
            <button type="submit">Učitaj i uporedi</button></form></section>';

        $batchRows = '';
        foreach ($batches as $batch) {
            $batchRows .= '<tr><td><a href="/supplier-import?batch=' . rawurlencode((string) $batch['id']) . '"><span data-i18n-raw>' . Html::escape((string) $batch['source_filename']) . '</span></a></td><td><span data-i18n-raw>' . Html::escape((string) $batch['created_at']) . '</span></td><td><span data-i18n-raw>' . Html::escape((string) $batch['status']) . '</span></td><td>' . (int) $batch['total_rows'] . '</td><td>' . (int) $batch['matched_rows'] . '</td><td>' . (int) $batch['new_rows'] . '</td><td>' . (int) $batch['manual_review_rows'] . '</td><td>' . (int) $batch['excluded_rows'] . '</td></tr>';
        }
        $batchTable = '<section class="panel"><h2>Uvozne serije</h2><table><thead><tr><th>Fajl</th><th>Vreme</th><th>Status</th><th>Ukupno</th><th>Poklopljeni</th><th>Novi</th><th>Provera</th><th>Izuzeti</th></tr></thead><tbody>' . ($batchRows ?: '<tr><td colspan="8">Nema uvoznih serija.</td></tr>') . '</tbody></table></section>';

        $previewHtml = '';
        $batchControls = '';
        if ($preview !== null) {
            $rowsHtml = '';
            foreach ($preview['rows'] as $row) {
                $original = json_decode((string) $row['original_data'], true) ?: [];
                $data = json_decode((string) $row['normalized_data'], true) ?: [];
                $statusLabels = [
                    'matched' => 'Poklapanje po identifikatoru',
                    'new_candidate' => 'Novi dobavljač',
                    'manual_review' => 'Ručna provera',
                    'excluded' => 'Nije dobavljač',
                ];
                $supplierOptions = '<option value="">Izaberite postojećeg dobavljača</option>';
                foreach ($supplierRows as $supplier) {
                    $selected = (string) ($row['matched_supplier_id'] ?? '') === (string) $supplier['id'] ? ' selected' : '';
                    $inactiveLabel = (int) $supplier['is_active'] === 1 ? '' : ' (' . Translator::instance()->translate('admin.status.inactive') . ')';
                    $supplierOptions .= '<option data-i18n-raw value="' . Html::escape((string) $supplier['id']) . '"' . $selected . '>' . Html::escape((string) $supplier['name']) . $inactiveLabel . '</option>';
                }
                $decision = Html::escape((string) $row['resolution']);
                $decisionForm = '';
                if ($row['match_status'] !== 'excluded'
                    && !in_array($preview['status'], ['approved', 'applied'], true)) {
                    $decisionForm = '<form method="post" action="/supplier-import/resolve">
                        <input type="hidden" name="_csrf" value="' . Html::escape(Csrf::token()) . '">
                        <input type="hidden" name="batch_id" value="' . Html::escape((string) $preview['id']) . '">
                        <input type="hidden" name="source_row_number" value="' . (int) $row['source_row_number'] . '">
                        <select name="resolution" required>
                            <option value="">Izaberite odluku</option>
                            <option value="create_new"' . ($row['resolution'] === 'create_new' ? ' selected' : '') . '>Uvezi kao novog dobavljača</option>
                            <option value="update_existing"' . ($row['resolution'] === 'update_existing' ? ' selected' : '') . '>Poveži sa postojećim</option>
                            <option value="exclude"' . ($row['resolution'] === 'exclude' ? ' selected' : '') . '>Izuzmi iz uvoza</option>
                        </select>
                        <select name="supplier_id">' . $supplierOptions . '</select>
                        <button class="inline" type="submit">Sačuvaj odluku</button></form>';
                }
                $rowsHtml .= '<tr><td>' . (int) $row['source_row_number'] . '</td><td><strong><span data-i18n-raw>' . Html::escape((string) ($data['Naziv'] ?? '')) . '</span></strong><br><small><span data-i18n-raw>' . Html::escape((string) ($data['Adresa'] ?? '')) . '</span></small></td><td>PIB: <span data-i18n-raw>' . Html::escape((string) ($data['PIB'] ?? '')) . '</span><br>MB: <span data-i18n-raw>' . Html::escape((string) ($data['Matični broj'] ?? '')) . '</span><br>JBKJS: <span data-i18n-raw>' . Html::escape((string) ($data['JBKJS'] ?? '')) . '</span></td><td>Telefon: <span data-i18n-raw>' . Html::escape((string) ($data['Telefon'] ?? '')) . '</span><br>Email: <span data-i18n-raw>' . Html::escape((string) ($data['Email'] ?? '')) . '</span></td><td>Kupac: <span data-i18n-raw>' . Html::escape((string) ($data['Kupac'] ?? '')) . '</span><br>PDV: <span data-i18n-raw>' . Html::escape((string) ($data['U sistemu PDV'] ?? '')) . '</span><br>Aktivan: <span data-i18n-raw>' . Html::escape((string) ($data['Aktivan'] ?? '')) . '</span></td><td>' . Html::escape($statusLabels[(string) $row['match_status']] ?? (string) $row['match_status']) . '</td><td><span data-i18n-raw>' . Html::escape((string) $row['match_method']) . '</span><br><small data-i18n-raw>' . Html::escape((string) ($row['match_reason'] ?? '')) . '</small></td><td><span data-i18n-raw>' . $decision . '</span></td><td>' . $decisionForm . '</td></tr>';
            }
            $previewHtml = '<section class="panel"><h2>Pregled uvoza: ' . '<span data-i18n-raw>' . Html::escape((string) $preview['source_filename']) . '</span></h2>
                <p>Ukupno: ' . (int) $preview['total_rows'] . ' · Poklopljeni: ' . (int) $preview['matched_rows'] .
                ' · Novi kandidati: ' . (int) $preview['new_rows'] . ' · Ručna provera: ' . (int) $preview['manual_review_rows'] .
                ' · Izuzeti: ' . (int) $preview['excluded_rows'] . '</p>
                <p>Poklapanje po PIB-u ili matičnom broju zadržava postojeći ID. Naziv sam po sebi nikada ne spaja zapise automatski. Redovi sa PIB-om 0 ne mogu se uvesti kao novi dobavljači; mogu se izuzeti ili ručno povezati sa postojećim zapisom. Pregled ne menja aktivni registar.</p>
                <table><thead><tr><th>Excel red</th><th>Dobavljač i adresa</th><th>Pravni identifikatori</th><th>Kontakt</th><th>Uloge i status</th><th>Rezultat</th><th>Metod / obrazloženje</th><th>Odluka</th><th>Ručno rešavanje</th></tr></thead><tbody>' . ($rowsHtml ?: '<tr><td colspan="9">Nema redova.</td></tr>') . '</tbody></table></section>';

            if ($preview['status'] === 'validated') {
                $batchControls = '<section class="panel"><h3>Odobravanje</h3><p>Odobrava se tačno verzija ' . (int) $preview['version'] . '. Sve ručne provere moraju biti rešene pre odobravanja.</p>
                    <form method="post" action="/supplier-import/approve"><input type="hidden" name="_csrf" value="' . Html::escape(Csrf::token()) . '"><input type="hidden" name="batch_id" value="' . Html::escape((string) $preview['id']) . '"><input type="hidden" name="version" value="' . (int) $preview['version'] . '"><button type="submit">Odobri ovu verziju</button></form></section>';
            } elseif ($preview['status'] === 'approved') {
                $batchControls = '<section class="panel"><h3>Primena</h3><p>Primena menja samo dobavljačke zapise. Postojeći ID-jevi i veze sa proizvodima ostaju sačuvani. Sve izmene se izvršavaju u jednoj transakciji.</p>
                    <form method="post" action="/supplier-import/apply"><input type="hidden" name="_csrf" value="' . Html::escape(Csrf::token()) . '"><input type="hidden" name="batch_id" value="' . Html::escape((string) $preview['id']) . '"><button type="submit">Primeni odobreni registar</button></form></section>';
            }
        }

        $content = '<div class="toolbar"><div><h2>Uvoz registra dobavljača</h2><p>' . Html::escape(Translator::instance()->translate('common.organization')) . ': <strong>' . '<span data-i18n-raw>' . Html::escape((string) $_SESSION['organization_name']) . '</span></strong></p></div><div><a href="/suppliers">Nazad na dobavljače</a> · <a href="/app">Kontrolna tabla</a></div></div>' .
            $notice . $uploadForm . $previewHtml . $batchControls . $batchTable;
        $content = translateUiMarkup($content);
        renderPage(Translator::instance()->translate('supplier_import.title'), $content, true);
    }
}

// Category administration.
if (in_array($path, ['/categories', '/categories/save', '/categories/deactivate'], true)) {
    if (!isset($_SESSION['user_id'], $_SESSION['membership_id'], $_SESSION['organization_id'])) {
        redirectTo('/login');
    }
    $memberships = (new AuthService())->activeMembershipsForUser((string) $_SESSION['user_id']);
    $activeMembership = null;
    foreach ($memberships as $membership) {
        if (
            hash_equals((string) $membership['membership_id'], (string) $_SESSION['membership_id'])
            && hash_equals((string) $membership['organization_id'], (string) $_SESSION['organization_id'])
        ) {
            $activeMembership = $membership;
            break;
        }
    }
    if ($activeMembership === null) {
        Session::destroy();
        redirectTo('/login');
    }
    $membershipId = (string) $activeMembership['membership_id'];
    $organizationId = (string) $activeMembership['organization_id'];
    $catalog = new CatalogService();

    if ($path !== '/categories' && !Csrf::verify($_POST['_csrf'] ?? null)) {
        http_response_code(419);
        renderPage(Translator::instance()->translate('common.form_expired'), '<p class="error">' . Html::escape(Translator::instance()->translate('common.form_expired_message')) . '</p>');
    }
    if ($path === '/categories/save' && $method === 'POST') {
        try {
            $id = trim((string) ($_POST['category_id'] ?? ''));
            $name = trim((string) ($_POST['name'] ?? ''));
            $parentId = trim((string) ($_POST['parent_id'] ?? '')) ?: null;
            if ($id !== '') {
                $catalog->updateCategory($membershipId, $organizationId, $id, $name, $parentId);
            } else {
                $catalog->createCategory($membershipId, $organizationId, $name, $parentId);
            }
            redirectTo('/categories?saved=1');
        } catch (Throwable $exception) {
            redirectTo('/categories?error=' . rawurlencode(ErrorPresenter::code($exception)));
        }
    }
    if ($path === '/categories/deactivate' && $method === 'POST') {
        try {
            $catalog->deactivateCategory($membershipId, $organizationId, (string) ($_POST['category_id'] ?? ''));
            redirectTo('/categories?deactivated=1');
        } catch (Throwable $exception) {
            redirectTo('/categories?error=' . rawurlencode(ErrorPresenter::code($exception)));
        }
    }
    if ($path === '/categories' && $method === 'GET') {
        if (!Procura\Auth\Authorization::allows($membershipId, $organizationId, 'catalog.view')) {
            http_response_code(403);
            renderPage(Translator::instance()->translate('common.access_denied_title'), '<p class="error">' . Html::escape(Translator::instance()->translate('common.error.forbidden')) . '</p>');
        }
        $canManage = Procura\Auth\Authorization::allows($membershipId, $organizationId, 'catalog.manage');
        $categories = $catalog->listCategories($membershipId, $organizationId);
        $editId = trim((string) ($_GET['edit'] ?? ''));
        $editing = null;
        foreach ($categories as $category) {
            if ($category['id'] === $editId && (int) $category['is_active'] === 1) {
                $editing = $category;
                break;
            }
        }
        $parentOptions = '<option value="">' . Html::escape(Translator::instance()->translate('category.parent_none')) . '</option>';
        foreach ($categories as $category) {
            if ((int) $category['is_active'] !== 1 || ($editing && $category['id'] === $editing['id'])) { continue; }
            $selected = $editing && $editing['parent_id'] === $category['id'] ? ' selected' : '';
            $parentOptions .= '<option value="' . Html::escape((string) $category['id']) . '"' . $selected . '>' . Html::escape((string) $category['name']) . '</option>';
        }
        $rows = '';
        foreach ($categories as $category) {
            $parentName = '—';
            foreach ($categories as $candidate) {
                if ($candidate['id'] === $category['parent_id']) { $parentName = (string) $candidate['name']; break; }
            }
            $active = (int) $category['is_active'] === 1;
            $rows .= '<tr><td>' . Html::escape((string) $category['name']) . '</td><td>' . Html::escape($parentName) . '</td><td>' . ($active ? '<span class="status">' . Html::escape(Translator::instance()->translate('category.status.active')) . '</span>' : '<span class="status inactive">' . Html::escape(Translator::instance()->translate('category.status.inactive')) . '</span>') . '</td><td>' .
                ($canManage && $active
                    ? '<div class="actions"><a href="/categories?edit=' . rawurlencode((string) $category['id']) . '">' . Html::escape(Translator::instance()->translate('category.action.edit')) . '</a><form method="post" action="/categories/deactivate"><input type="hidden" name="_csrf" value="' . Html::escape(Csrf::token()) . '"><input type="hidden" name="category_id" value="' . Html::escape((string) $category['id']) . '"><button class="inline danger" type="submit">' . Html::escape(Translator::instance()->translate('category.action.deactivate')) . '</button></form></div>'
                    : '—') . '</td></tr>';
        }
        $form = '';
        if ($canManage) {
            $form = '<section class="panel"><h2>' . ($editing ? Translator::instance()->translate('category.form.edit_title') : Translator::instance()->translate('category.form.new_title')) . '</h2><form method="post" action="/categories/save">
                <input type="hidden" name="_csrf" value="' . Html::escape(Csrf::token()) . '">
                <input type="hidden" name="category_id" value="' . Html::escape((string) ($editing['id'] ?? '')) . '">
                <div class="grid"><div class="field"><label for="category-name">' . Html::escape(Translator::instance()->translate('category.form.name')) . '</label><input id="category-name" name="name" maxlength="120" required value="' . Html::escape((string) ($editing['name'] ?? '')) . '"></div>
                <div class="field"><label for="parent_id">' . Html::escape(Translator::instance()->translate('category.form.parent')) . '</label><select id="parent_id" name="parent_id">' . $parentOptions . '</select></div></div>
                <div class="actions"><button class="inline" type="submit">' . ($editing ? Translator::instance()->translate('common.save') : Translator::instance()->translate('category.form.add')) . '</button>' . ($editing ? '<a class="link" href="/categories">' . Html::escape(Translator::instance()->translate('common.cancel')) . '</a>' : '') . '</div></form></section>';
        }
        $notice = isset($_GET['saved']) ? '<p class="notice">' . Html::escape(Translator::instance()->translate('category.notice.saved')) . '</p>' : '';
        if (isset($_GET['deactivated'])) { $notice = '<p class="notice">' . Html::escape(Translator::instance()->translate('category.notice.deactivated')) . '</p>'; }
        if (isset($_GET['error'])) { $notice = '<p class="error">' . Html::escape(ErrorPresenter::messageForCode((string) $_GET['error'])) . '</p>'; }
        $content = '<div class="toolbar"><div><h2>' . Html::escape(Translator::instance()->translate('category.title')) . '</h2><p>' . Html::escape(Translator::instance()->translate('common.organization')) . ': <strong>' . Html::escape((string) $_SESSION['organization_name']) . '</strong></p></div><div><a href="/catalog">' . Html::escape(Translator::instance()->translate('category.link.products')) . '</a> · <a href="/app">' . Html::escape(Translator::instance()->translate('common.dashboard')) . '</a></div></div>' . $notice . $form .
            '<section class="panel"><table><thead><tr><th>' . Html::escape(Translator::instance()->translate('category.table.category')) . '</th><th>' . Html::escape(Translator::instance()->translate('category.table.parent')) . '</th><th>' . Html::escape(Translator::instance()->translate('common.status')) . '</th><th>' . Html::escape(Translator::instance()->translate('common.actions')) . '</th></tr></thead><tbody>' . ($rows ?: '<tr><td colspan="4">' . Html::escape(Translator::instance()->translate('category.empty')) . '</td></tr>') . '</tbody></table></section>';
        renderPage(Translator::instance()->translate('category.title'), $content, true);
    }
}

// Product catalog administration.
if (in_array($path, ['/catalog', '/catalog/save', '/catalog/deactivate', '/catalog/image', '/catalog/alias/add', '/catalog/alias/delete'], true)) {
    if (!isset($_SESSION['user_id'], $_SESSION['membership_id'], $_SESSION['organization_id'])) {
        redirectTo('/login');
    }

    $memberships = (new AuthService())->activeMembershipsForUser((string) $_SESSION['user_id']);
    $activeMembership = null;
    foreach ($memberships as $membership) {
        if (
            hash_equals((string) $membership['membership_id'], (string) $_SESSION['membership_id'])
            && hash_equals((string) $membership['organization_id'], (string) $_SESSION['organization_id'])
        ) {
            $activeMembership = $membership;
            break;
        }
    }
    if ($activeMembership === null) {
        Session::destroy();
        redirectTo('/login');
    }

    $membershipId = (string) $activeMembership['membership_id'];
    $organizationId = (string) $activeMembership['organization_id'];
    $catalog = new CatalogService();

    if ($path === '/catalog/image' && $method === 'GET') {
        try {
            $productId = trim((string) ($_GET['id'] ?? ''));
            if ($productId === '') {
                http_response_code(404);
                exit;
            }
            $imagePath = (new ProductMediaService())->authorizedImagePath(
                $membershipId, $organizationId, $productId
            );
            if ($imagePath === null) {
                http_response_code(404);
                exit;
            }
            $finfo = new finfo(FILEINFO_MIME_TYPE);
            $mime = $finfo->file($imagePath);
            if (!in_array($mime, ['image/jpeg', 'image/png', 'image/webp'], true)) {
                http_response_code(404);
                exit;
            }
            header('Content-Type: ' . $mime);
            header('Content-Length: ' . (string) filesize($imagePath));
            header('Cache-Control: private, max-age=300');
            header('X-Content-Type-Options: nosniff');
            readfile($imagePath);
            exit;
        } catch (Throwable $exception) {
            http_response_code(404);
            exit;
        }
    }

    if ($path !== '/catalog' && !Csrf::verify($_POST['_csrf'] ?? null)) {
        http_response_code(419);
        renderPage(Translator::instance()->translate('common.form_expired'), '<p class="error">' . Html::escape(Translator::instance()->translate('common.form_expired_message')) . '</p><p><a href="/catalog">' . Html::escape(Translator::instance()->translate('common.back')) . '</a></p>');
    }

    if ($path === '/catalog/save' && $method === 'POST') {
        try {
            $productId = trim((string) ($_POST['product_id'] ?? ''));
            $name = trim((string) ($_POST['name'] ?? ''));
            $unitId = trim((string) ($_POST['unit_id'] ?? ''));
            $categoryId = trim((string) ($_POST['category_id'] ?? '')) ?: null;
            $description = trim((string) ($_POST['description'] ?? '')) ?: null;
            $barcode = trim((string) ($_POST['barcode'] ?? '')) ?: null;

            $mediaService = new ProductMediaService();
            $productImage = $_FILES['product_image'] ?? null;
            $externalUrl = trim((string) ($_POST['external_url'] ?? '')) ?: null;

            // Validate explicitly supplied optional media before committing product fields.
            // No selected image is valid and leaves an existing image unchanged.
            $externalUrl = $mediaService->validateInput($productImage, $externalUrl);

            if ($productId !== '') {
                $existing = array_values(array_filter(
                    $catalog->listProducts($membershipId, $organizationId, false),
                    static fn (array $product): bool => $product['id'] === $productId
                ))[0] ?? null;
                if ($existing === null || (int) $existing['is_active'] !== 1) {
                    throw new CodedRuntimeException('catalog.error.product_not_found', 'Aktivan proizvod nije pronađen.');
                }
                // SKU is the stable catalog code and is intentionally not editable here.
                $catalog->updateProduct(
                    $membershipId, $organizationId, $productId, $name, $unitId,
                    $categoryId, $existing['sku'], $description, $barcode
                );
                $savedProductId = $productId;
            } else {
                $sku = trim((string) ($_POST['sku'] ?? '')) ?: null;
                $savedProductId = $catalog->createProduct(
                    $membershipId, $organizationId, $name, $unitId,
                    $categoryId, $sku, $description, $barcode
                );
            }

            $mediaService->update(
                $membershipId,
                $organizationId,
                $savedProductId,
                $productImage,
                isset($_POST['remove_image']) && $_POST['remove_image'] === '1',
                $externalUrl
            );
            redirectTo('/catalog?saved=1');
        } catch (Throwable $exception) {
            redirectTo('/catalog?error=' . rawurlencode(ErrorPresenter::code($exception)));
        }
    }

    if ($path === '/catalog/deactivate' && $method === 'POST') {
        try {
            $catalog->deactivateProduct($membershipId, $organizationId, (string) ($_POST['product_id'] ?? ''));
            redirectTo('/catalog?deactivated=1');
        } catch (Throwable $exception) {
            redirectTo('/catalog?error=' . rawurlencode(ErrorPresenter::code($exception)));
        }
    }

    if ($path === '/catalog/alias/add' && $method === 'POST') {
        $productId = trim((string) ($_POST['product_id'] ?? ''));
        try {
            (new ProductSearchService())->addAlias(
                $membershipId, $organizationId, $productId, (string) ($_POST['alias'] ?? '')
            );
            redirectTo('/catalog?edit=' . rawurlencode($productId) . '&alias_saved=1');
        } catch (Throwable $exception) {
            redirectTo('/catalog?edit=' . rawurlencode($productId) . '&error=' . rawurlencode(ErrorPresenter::code($exception)));
        }
    }

    if ($path === '/catalog/alias/delete' && $method === 'POST') {
        $productId = trim((string) ($_POST['product_id'] ?? ''));
        try {
            (new ProductSearchService())->deleteAlias(
                $membershipId, $organizationId, (string) ($_POST['alias_id'] ?? '')
            );
            redirectTo('/catalog?edit=' . rawurlencode($productId) . '&alias_saved=1');
        } catch (Throwable $exception) {
            redirectTo('/catalog?edit=' . rawurlencode($productId) . '&error=' . rawurlencode(ErrorPresenter::code($exception)));
        }
    }

    if ($path === '/catalog' && $method === 'GET') {
        if (!Procura\Auth\Authorization::allows($membershipId, $organizationId, 'catalog.view')) {
            http_response_code(403);
            renderPage(Translator::instance()->translate('common.access_denied_title'), '<p class="error">' . Html::escape(Translator::instance()->translate('common.error.forbidden')) . '</p>');
        }
        $canManage = Procura\Auth\Authorization::allows($membershipId, $organizationId, 'catalog.manage');
        $allProducts = $catalog->listProducts($membershipId, $organizationId, true);
        $search = trim((string) ($_GET['q'] ?? ''));
        if ($search !== '') {
            $allProducts = (new ProductSearchService())->filterRows($organizationId, $allProducts, $search);
        }
        $inactiveProducts = $catalog->listProducts($membershipId, $organizationId, false);
        $inactiveProducts = array_values(array_filter($inactiveProducts, static fn (array $p): bool => (int) $p['is_active'] === 0));
        $units = $catalog->listUnits();
        $categories = $catalog->listCategories($membershipId, $organizationId);
        $editId = trim((string) ($_GET['edit'] ?? ''));
        $editing = null;
        if ($editId !== '') {
            foreach ($allProducts as $product) {
                if ($product['id'] === $editId) {
                    $editing = $product;
                    break;
                }
            }
        }

        $options = '<option value="">' . Html::escape(Translator::instance()->translate('catalog.form.no_category')) . '</option>';
        foreach ($categories as $category) {
            if ((int) $category['is_active'] !== 1) { continue; }
            $selected = $editing !== null && $editing['category_id'] === $category['id'] ? ' selected' : '';
            $options .= '<option value="' . Html::escape((string) $category['id']) . '"' . $selected . '>' . Html::escape((string) $category['name']) . '</option>';
        }
        $unitOptions = '';
        foreach ($units as $unit) {
            $selected = $editing !== null && $editing['base_unit_id'] === $unit['id'] ? ' selected' : '';
            $unitOptions .= '<option value="' . Html::escape((string) $unit['id']) . '"' . $selected . '>' . Html::escape((string) $unit['name']) . ' (' . Html::escape((string) $unit['symbol']) . ')</option>';
        }

        $rows = '';
        foreach ($allProducts as $product) {
            $media = '';
            if (!empty($product['image_path'])) {
                $media .= '<div><img src="/catalog/image?id=' . rawurlencode((string) $product['id']) . '" alt="" loading="lazy" style="width:56px;height:56px;object-fit:contain"></div>';
            }
            if (!empty($product['external_url'])) {
                $media .= '<div><a href="' . Html::escape((string) $product['external_url']) . '" target="_blank" rel="noopener noreferrer">' . Html::escape(Translator::instance()->translate('catalog.external_link')) . '</a></div>';
            }
            $rows .= '<tr><td>' . Html::escape((string) ($product['sku'] ?? '—')) . '</td><td>' . $media . '<strong>' . Html::escape((string) $product['name']) . '</strong><div class="muted">' . Html::escape((string) ($product['description'] ?? '')) . '</div></td><td>' . Html::escape((string) ($product['category_name'] ?? '—')) . '</td><td>' . Html::escape((string) $product['unit_symbol']) . '</td><td><span class="status">' . Html::escape(Translator::instance()->translate('catalog.status.active')) . '</span></td><td>' .
                ($canManage ? '<div class="actions"><a href="/catalog?edit=' . rawurlencode((string) $product['id']) . '">' . Html::escape(Translator::instance()->translate('catalog.action.edit')) . '</a><form method="post" action="/catalog/deactivate"><input type="hidden" name="_csrf" value="' . Html::escape(Csrf::token()) . '"><input type="hidden" name="product_id" value="' . Html::escape((string) $product['id']) . '"><button class="inline danger" type="submit">' . Html::escape(Translator::instance()->translate('catalog.action.deactivate')) . '</button></form></div>' : '—') .
                '</td></tr>';
        }
        if ($rows === '') { $rows = '<tr><td colspan="6">' . Html::escape(Translator::instance()->translate('catalog.empty.active')) . '</td></tr>'; }

        $inactiveRows = '';
        foreach ($inactiveProducts as $product) {
            $inactiveRows .= '<tr><td>' . Html::escape((string) ($product['sku'] ?? '—')) . '</td><td>' . Html::escape((string) $product['name']) . '</td><td>' . Html::escape((string) $product['unit_symbol']) . '</td><td><span class="status inactive">' . Html::escape(Translator::instance()->translate('catalog.status.inactive')) . '</span></td></tr>';
        }

        $editForm = '';
        if ($canManage) {
            $editForm = '<section class="panel"><h2>' . ($editing ? Html::escape(Translator::instance()->translate('catalog.form.edit_title')) : Html::escape(Translator::instance()->translate('catalog.form.new_title'))) . '</h2>
                <form method="post" action="/catalog/save" enctype="multipart/form-data">
                <input type="hidden" name="_csrf" value="' . Html::escape(Csrf::token()) . '">
                <input type="hidden" name="product_id" value="' . Html::escape((string) ($editing['id'] ?? '')) . '">
                <div class="grid">
                <div class="field"><label for="name">' . Html::escape(Translator::instance()->translate('catalog.form.name')) . '</label><input id="name" name="name" maxlength="190" required value="' . Html::escape((string) ($editing['name'] ?? '')) . '"></div>
                ' . (!$editing ? '<div class="field"><label for="sku">' . Html::escape(Translator::instance()->translate('catalog.form.sku_new')) . '</label><input id="sku" name="sku" maxlength="80"></div>' : '<div class="field"><label>' . Html::escape(Translator::instance()->translate('catalog.form.sku')) . '</label><input value="' . Html::escape((string) ($editing['sku'] ?? '')) . '" disabled></div>') . '
                <div class="field"><label for="category_id">' . Html::escape(Translator::instance()->translate('catalog.form.category')) . '</label><select id="category_id" name="category_id">' . $options . '</select></div>
                <div class="field"><label for="unit_id">' . Html::escape(Translator::instance()->translate('catalog.form.unit')) . '</label><select id="unit_id" name="unit_id" required>' . $unitOptions . '</select></div>
                <div class="field"><label for="barcode">' . Html::escape(Translator::instance()->translate('catalog.form.barcode')) . '</label><input id="barcode" name="barcode" maxlength="80" value="' . Html::escape((string) ($editing['barcode'] ?? '')) . '"></div>
                </div>
                <div class="field"><label for="description">' . Html::escape(Translator::instance()->translate('catalog.form.description')) . '</label><input id="description" name="description" maxlength="500" value="' . Html::escape((string) ($editing['description'] ?? '')) . '"></div>
                <div class="field"><label for="product_image">' . Html::escape(Translator::instance()->translate('catalog.form.image')) . '</label><input id="product_image" name="product_image" type="file" accept="image/jpeg,image/png,image/webp">' . (!empty($editing['image_path']) ? '<p class="muted">' . Html::escape(Translator::instance()->translate('catalog.form.image_exists')) . ' <label><input type="checkbox" name="remove_image" value="1"> ' . Html::escape(Translator::instance()->translate('catalog.form.remove_image')) . '</label></p>' : '') . '</div>
                <div class="field"><label for="external_url">' . Html::escape(Translator::instance()->translate('catalog.form.external_url')) . '</label><input id="external_url" name="external_url" type="url" maxlength="2048" placeholder="https://..." value="' . Html::escape((string) ($editing['external_url'] ?? '')) . '"></div>
                <div class="actions"><button class="inline" type="submit">' . ($editing ? Html::escape(Translator::instance()->translate('catalog.form.save')) : Html::escape(Translator::instance()->translate('catalog.form.add'))) . '</button>' . ($editing ? '<a class="link" href="/catalog">' . Html::escape(Translator::instance()->translate('catalog.form.cancel')) . '</a>' : '') . '</div>
                </form></section>';
        }


        $aliasManager = '';
        if ($editing !== null && $canManage) {
            $searchService = new ProductSearchService();
            $aliases = $searchService->listAliases($membershipId, $organizationId, (string) $editing['id']);
            $aliasRows = '';
            foreach ($aliases as $alias) {
                $aliasRows .= '<tr><td>' . Html::escape((string) $alias['alias']) . '</td><td><form method="post" action="/catalog/alias/delete"><input type="hidden" name="_csrf" value="' . Html::escape(Csrf::token()) . '"><input type="hidden" name="product_id" value="' . Html::escape((string) $editing['id']) . '"><input type="hidden" name="alias_id" value="' . Html::escape((string) $alias['id']) . '"><button class="inline danger" type="submit">' . Html::escape(Translator::instance()->translate('catalog.alias.remove')) . '</button></form></td></tr>';
            }
            $aliasManager = '<section class="panel"><h2>' . Html::escape(Translator::instance()->translate('catalog.alias.title')) . '</h2><p class="muted">' . Html::escape(Translator::instance()->translate('catalog.alias.help')) . '</p><form method="post" action="/catalog/alias/add" class="actions"><input type="hidden" name="_csrf" value="' . Html::escape(Csrf::token()) . '"><input type="hidden" name="product_id" value="' . Html::escape((string) $editing['id']) . '"><input name="alias" maxlength="190" placeholder="' . Html::escape(Translator::instance()->translate('catalog.alias.placeholder')) . '" required><button class="inline" type="submit">' . Html::escape(Translator::instance()->translate('catalog.alias.add')) . '</button></form><table><thead><tr><th>' . Html::escape(Translator::instance()->translate('catalog.alias.table.alias')) . '</th><th>' . Html::escape(Translator::instance()->translate('catalog.alias.table.action')) . '</th></tr></thead><tbody>' . ($aliasRows ?: '<tr><td colspan="2">' . Html::escape(Translator::instance()->translate('catalog.alias.empty')) . '</td></tr>') . '</tbody></table></section>';
        }

        $notice = '';
        if (isset($_GET['saved'])) { $notice = '<p class="notice">' . Html::escape(Translator::instance()->translate('catalog.notice.saved')) . '</p>'; }
        if (isset($_GET['deactivated'])) { $notice = '<p class="notice">' . Html::escape(Translator::instance()->translate('catalog.notice.deactivated')) . '</p>'; }
        if (isset($_GET['alias_saved'])) { $notice = '<p class="notice">' . Html::escape(Translator::instance()->translate('catalog.alias.notice.saved')) . '</p>'; }
        if (isset($_GET['error'])) { $notice = '<p class="error">' . Html::escape(ErrorPresenter::messageForCode((string) $_GET['error'])) . '</p>'; }

        $content = '<div class="toolbar"><div><h2>' . Html::escape(Translator::instance()->translate('catalog.title')) . '</h2><p>' . Html::escape(Translator::instance()->translate('common.organization')) . ': <strong>' . Html::escape((string) $_SESSION['organization_name']) . '</strong></p></div><div><a href="/app">' . Html::escape(Translator::instance()->translate('common.dashboard')) . '</a> · <form method="post" action="/logout" style="display:inline"><input type="hidden" name="_csrf" value="' . Html::escape(Csrf::token()) . '"><button class="inline secondary" type="submit">' . Html::escape(Translator::instance()->translate('catalog.logout')) . '</button></form></div></div>' . $notice . $editForm . $aliasManager .
            '<section class="panel"><div class="toolbar"><h2>' . Html::escape(Translator::instance()->translate('catalog.section.active')) . ' (' . count($allProducts) . ')</h2><form method="get" action="/catalog" class="actions"><input name="q" placeholder="' . Html::escape(Translator::instance()->translate('catalog.search.placeholder')) . '" value="' . Html::escape($search) . '" style="min-width:280px"><button class="inline secondary" type="submit">' . Html::escape(Translator::instance()->translate('catalog.search.submit')) . '</button>' . ($search !== '' ? '<a class="link" href="/catalog">' . Html::escape(Translator::instance()->translate('catalog.search.clear')) . '</a>' : '') . '</form></div><table><thead><tr><th>' . Html::escape(Translator::instance()->translate('catalog.table.sku')) . '</th><th>' . Html::escape(Translator::instance()->translate('catalog.table.product')) . '</th><th>' . Html::escape(Translator::instance()->translate('catalog.table.category')) . '</th><th>' . Html::escape(Translator::instance()->translate('catalog.table.unit')) . '</th><th>' . Html::escape(Translator::instance()->translate('common.status')) . '</th><th>' . Html::escape(Translator::instance()->translate('common.actions')) . '</th></tr></thead><tbody>' . $rows . '</tbody></table></section>' .
            '<section class="panel"><h2>' . Html::escape(Translator::instance()->translate('catalog.section.inactive')) . ' (' . count($inactiveProducts) . ')</h2><table><thead><tr><th>' . Html::escape(Translator::instance()->translate('catalog.table.sku')) . '</th><th>' . Html::escape(Translator::instance()->translate('catalog.table.product')) . '</th><th>' . Html::escape(Translator::instance()->translate('catalog.table.unit')) . '</th><th>' . Html::escape(Translator::instance()->translate('common.status')) . '</th></tr></thead><tbody>' . ($inactiveRows ?: '<tr><td colspan="4">' . Html::escape(Translator::instance()->translate('catalog.empty.inactive')) . '</td></tr>') . '</tbody></table></section>';
        renderPage(Translator::instance()->translate('catalog.title'), $content, true);
    }
}

// Purchase order register and explicit confirmation that a draft was sent to its supplier.
if (in_array($path, ['/purchase-orders', '/purchase-orders/mark-ordered', '/purchase-orders/cancel'], true)) {
    if (!isset($_SESSION['user_id'], $_SESSION['membership_id'], $_SESSION['organization_id'])) {
        redirectTo('/login');
    }
    $memberships = (new AuthService())->activeMembershipsForUser((string) $_SESSION['user_id']);
    $activeMembership = null;
    foreach ($memberships as $membership) {
        if (hash_equals((string) $membership['membership_id'], (string) $_SESSION['membership_id'])
            && hash_equals((string) $membership['organization_id'], (string) $_SESSION['organization_id'])) {
            $activeMembership = $membership;
            break;
        }
    }
    if ($activeMembership === null) {
        Session::destroy();
        redirectTo('/login');
    }
    $membershipId = (string) $activeMembership['membership_id'];
    $organizationId = (string) $activeMembership['organization_id'];
    if (!Authorization::allows($membershipId, $organizationId, 'purchase_order.manage')) {
        http_response_code(403);
        renderPage(Translator::instance()->translate('common.access_denied_title'), '<p class="error">' . Html::escape(Translator::instance()->translate('common.error.forbidden')) . '</p>');
    }

    if ($path === '/purchase-orders/cancel' && $method === 'POST') {
        if (!Csrf::verify($_POST['_csrf'] ?? null)) {
            http_response_code(419);
            renderPage(Translator::instance()->translate('common.form_expired'), '<p class="error">' . Html::escape(Translator::instance()->translate('common.form_expired_message')) . '</p>');
        }
        try {
            $purchaseOrderId = trim((string) ($_POST['purchase_order_id'] ?? ''));
            if ($purchaseOrderId === '') {
                throw new CodedRuntimeException('purchase_order.error.id_required', 'Nedostaje identifikator porudžbenice.');
            }
            (new PurchaseOrderService())->cancel($membershipId, $organizationId, $purchaseOrderId);
            redirectTo('/purchase-orders?cancelled=1');
        } catch (Throwable $exception) {
            redirectTo('/purchase-orders?error=' . rawurlencode(ErrorPresenter::code($exception)));
        }
    }

    if ($path === '/purchase-orders/mark-ordered' && $method === 'POST') {
        if (!Csrf::verify($_POST['_csrf'] ?? null)) {
            http_response_code(419);
            renderPage(Translator::instance()->translate('common.form_expired'), '<p class="error">' . Html::escape(Translator::instance()->translate('common.form_expired_message')) . '</p>');
        }
        try {
            $purchaseOrderId = trim((string) ($_POST['purchase_order_id'] ?? ''));
            if ($purchaseOrderId === '') {
                throw new CodedRuntimeException('purchase_order.error.id_required', 'Nedostaje identifikator porudžbenice.');
            }
            (new PurchaseOrderService())->markOrdered($membershipId, $organizationId, $purchaseOrderId);
            redirectTo('/purchase-orders?ordered=1');
        } catch (Throwable $exception) {
            redirectTo('/purchase-orders?error=' . rawurlencode(ErrorPresenter::code($exception)));
        }
    }

    if ($path === '/purchase-orders' && $method === 'GET') {
        try {
            $orders = (new PurchaseOrderService())->listVisible($membershipId, $organizationId);
        } catch (Throwable $exception) {
            http_response_code(403);
            renderPage(Translator::instance()->translate('common.access_denied_title'), '<p class="error">' . Html::escape(Translator::instance()->translate('common.error.forbidden')) . '</p>');
        }
        $statusLabels = [
            'draft' => Translator::instance()->translate('po.status.draft'),
            'ordered' => Translator::instance()->translate('po.status.ordered'),
            'partially_received' => Translator::instance()->translate('po.status.partial'),
            'received' => Translator::instance()->translate('po.status.received'),
            'cancelled' => Translator::instance()->translate('po.status.cancelled'),
        ];
        $cards = '';
        foreach ($orders as $order) {
            $lines = '';
            foreach ($order['items'] as $item) {
                $allocations = '';
                foreach ($item['allocations'] as $allocation) {
                    $allocations .= '<div class="muted">' . '<span data-i18n-raw>' . Html::escape((string) $allocation['location_name']) . ' · ' . Html::escape((string) $allocation['quantity']) . ' ' . Html::escape((string) $item['unit_symbol']) . ' · ' . Html::escape((string) $allocation['request_number']) . '</span>' . '</div>';
                }
                $lineTotal = $item['unit_price'] === null ? '—' :
                    Html::escape(number_format((float) $item['quantity'] * (float) $item['unit_price'], 2, ',', '.')) .
                    ' ' . Html::escape((string) $order['currency']);
                $lines .= '<tr><td><strong>' . '<span data-i18n-raw>' . Html::escape((string) $item['product_name']) . '</span>' .
                    '</strong><div class="muted" data-i18n-raw>' . Html::escape((string) ($item['sku'] ?? '')) . '</div></td><td>' .
                    Html::escape((string) $item['quantity']) . ' ' . Html::escape((string) $item['unit_symbol']) .
                    '</td><td>' . $lineTotal . '</td><td>' . $allocations . '</td></tr>';
            }
            $status = (string) $order['status'];
            $action = '';
            if ($status === 'draft') {
                $action = '<form method="post" action="/purchase-orders/mark-ordered" data-confirm="' . Html::escape(Translator::instance()->translate('po.confirm.send')) . '">' .
                    '<input type="hidden" name="_csrf" value="' . Html::escape(Csrf::token()) . '">' .
                    '<input type="hidden" name="purchase_order_id" value="' . Html::escape((string) $order['id']) . '">' .
                    '<button class="inline" type="submit">Potvrdi slanje dobavljaču</button></form>';
            }
            if (in_array($status, ['draft', 'ordered'], true)
                && (new PurchaseOrderService())->canCancel($membershipId, $organizationId, (string) $order['id'])) {
                $action .= '<form method="post" action="/purchase-orders/cancel" data-confirm="' . Html::escape(Translator::instance()->translate('po.confirm.cancel')) . '">' .
                    '<input type="hidden" name="_csrf" value="' . Html::escape(Csrf::token()) . '">' .
                    '<input type="hidden" name="purchase_order_id" value="' . Html::escape((string) $order['id']) . '">' .
                    '<button class="inline danger" type="submit">Otkaži porudžbenicu</button></form>';
            }
            $cards .= '<section class="panel"><div class="toolbar"><div><h2>' .
                '<span data-i18n-raw>' . Html::escape((string) $order['order_number']) . ' · ' . Html::escape((string) $order['supplier_name']) . '</span>' .
                '</h2><div class="muted">Kreirano: ' . Html::escape((string) $order['created_at']) .
                ' · Poslato: ' . Html::escape((string) ($order['ordered_at'] ?? '—')) .
                '</div></div><div><span class="status">' .
                Html::escape($statusLabels[$status] ?? $status) . '</span></div></div>' .
                ($order['note'] ? '<p data-i18n-raw>' . Html::escape((string) $order['note']) . '</p>' : '') .
                '<table><thead><tr><th>Proizvod</th><th>Količina</th><th>Vrednost</th><th>Raspodela po objektima / trebovanjima</th></tr></thead><tbody>' .
                $lines . '</tbody></table><div class="actions">' . $action . '</div></section>';
        }
        $notice = isset($_GET['ordered']) ? '<p class="notice">Slanje porudžbenice je evidentirano. Povezana trebovanja su ažurirana.</p>' : '';
        if (isset($_GET['cancelled'])) { $notice = '<p class="notice">Porudžbenica je otkazana. Raspoložive količine su oslobođene.</p>'; }
        if (isset($_GET['error'])) { $notice = '<p class="error">' . Html::escape(ErrorPresenter::messageForCode((string) $_GET['error'])) . '</p>'; }
        $content = '<div class="toolbar"><div><h2>Porudžbenice</h2><p>Pregled nacrta, poslatih i primljenih porudžbenica.</p></div><div><a href="/deliveries">Prijem robe</a> · <a href="/purchase-orders">Porudžbenice</a> · <a href="/purchase-orders/new">Nova porudžbenica</a> · <a href="/procurement">Nabavni pregled</a> · <a href="/app">Kontrolna tabla</a></div></div>' .
            $notice . ($cards !== '' ? $cards : '<section class="panel">Nema porudžbenica za lokacije kojima imate pristup.</section>');
        $content = translateUiMarkup($content);
        renderPage(Translator::instance()->translate('po.title'), $content, true);
    }
}

// Delivery-note confirmation and completion of delegated stock entry.
if (in_array($path, ['/deliveries/confirm', '/deliveries/stock-entered'], true)) {
    if (!isset($_SESSION['user_id'], $_SESSION['membership_id'], $_SESSION['organization_id'])) {
        redirectTo('/login');
    }
    $memberships = (new AuthService())->activeMembershipsForUser((string) $_SESSION['user_id']);
    $activeMembership = null;
    foreach ($memberships as $membership) {
        if (hash_equals((string) $membership['membership_id'], (string) $_SESSION['membership_id'])
            && hash_equals((string) $membership['organization_id'], (string) $_SESSION['organization_id'])) {
            $activeMembership = $membership;
            break;
        }
    }
    if ($activeMembership === null) { Session::destroy(); redirectTo('/login'); }
    $membershipId = (string) $activeMembership['membership_id'];
    $organizationId = (string) $activeMembership['organization_id'];
    if (!Authorization::allows($membershipId, $organizationId, 'delivery.confirm')) {
        http_response_code(403);
        renderPage(Translator::instance()->translate('common.access_denied_title'), '<p class="error">' . Html::escape(Translator::instance()->translate('common.error.forbidden')) . '</p>');
    }
    if (!Csrf::verify($_POST['_csrf'] ?? null)) {
        http_response_code(419);
        renderPage(Translator::instance()->translate('common.form_expired'), '<p class="error">' . Html::escape(Translator::instance()->translate('common.form_expired_message')) . '</p>');
    }
    try {
        $service = new \Procura\Receiving\DeliveryConfirmationService();
        $deliveryId = trim((string) ($_POST['delivery_id'] ?? ''));
        if ($path === '/deliveries/confirm') {
            $status = (string) ($_POST['stock_entry_status'] ?? '');
            $service->confirm(
                $membershipId, $organizationId, $deliveryId,
                isset($_POST['communication_notified']) && $_POST['communication_notified'] === '1',
                $status,
                trim((string) ($_POST['stock_entry_reference'] ?? '')) ?: null
            );
            redirectTo('/deliveries?confirmed=1');
        }
        $service->markStockEntered(
            $membershipId, $organizationId, $deliveryId,
            trim((string) ($_POST['stock_entry_reference'] ?? '')) ?: null
        );
        redirectTo('/deliveries?stock_entered=1');
    } catch (Throwable $exception) {
        redirectTo('/deliveries?error=' . rawurlencode(ErrorPresenter::code($exception)));
    }
}

// Receiving workflow: record supplier delivery notes against an ordered purchase order.
if (in_array($path, ['/deliveries', '/deliveries/receive'], true)) {
    if (!isset($_SESSION['user_id'], $_SESSION['membership_id'], $_SESSION['organization_id'])) {
        redirectTo('/login');
    }
    $memberships = (new AuthService())->activeMembershipsForUser((string) $_SESSION['user_id']);
    $activeMembership = null;
    foreach ($memberships as $membership) {
        if (hash_equals((string) $membership['membership_id'], (string) $_SESSION['membership_id'])
            && hash_equals((string) $membership['organization_id'], (string) $_SESSION['organization_id'])) {
            $activeMembership = $membership;
            break;
        }
    }
    if ($activeMembership === null) {
        Session::destroy();
        redirectTo('/login');
    }
    $membershipId = (string) $activeMembership['membership_id'];
    $organizationId = (string) $activeMembership['organization_id'];
    $canReceive = Authorization::allows($membershipId, $organizationId, 'delivery.receive');
    $canConfirm = Authorization::allows($membershipId, $organizationId, 'delivery.confirm');
    if (!$canReceive && !$canConfirm) {
        http_response_code(403);
        renderPage(Translator::instance()->translate('common.access_denied_title'), '<p class="error">' . Html::escape(Translator::instance()->translate('common.error.forbidden')) . '</p>');
    }

    $db = Database::connection();
    $locationQuery = $db->prepare(
        'SELECT l.id, l.name FROM membership_location_access mla
         INNER JOIN locations l ON l.id = mla.location_id AND l.organization_id = mla.organization_id
         WHERE mla.membership_id = :member AND mla.organization_id = :org AND l.is_active = 1
         ORDER BY l.name'
    );
    $locationQuery->execute(['member' => $membershipId, 'org' => $organizationId]);
    $receivingLocations = $locationQuery->fetchAll(PDO::FETCH_ASSOC);

    if ($path === '/deliveries/receive' && $method === 'POST') {
        if (!$canReceive) { http_response_code(403); renderPage(Translator::instance()->translate('common.access_denied_title'), '<p class="error">' . Html::escape(Translator::instance()->translate('common.error.forbidden')) . '</p>'); }
        if (!Csrf::verify($_POST['_csrf'] ?? null)) {
            http_response_code(419);
            renderPage(Translator::instance()->translate('common.form_expired'), '<p class="error">' . Html::escape(Translator::instance()->translate('common.form_expired_message')) . '</p>');
        }
        try {
            $poId = trim((string) ($_POST['purchase_order_id'] ?? ''));
            $locationId = trim((string) ($_POST['receiving_location_id'] ?? ''));
            $selected = $_POST['item_id'] ?? [];
            $quantities = $_POST['received_quantity'] ?? [];
            $allocationInputs = $_POST['allocation'] ?? [];
            if ($poId === '' || $locationId === '' || !is_array($selected) || !is_array($quantities)
                || !is_array($allocationInputs) || $selected === [] || count($selected) > 100) {
                throw new CodedRuntimeException('delivery.error.form_required', 'Izaberite porudžbenicu, mesto prijema i najmanje jednu stavku.');
            }
            $receivable = (new DeliveryService())->listReceivable($membershipId, $organizationId);
            $order = null;
            foreach ($receivable as $candidate) {
                if (hash_equals((string) $candidate['id'], $poId)) { $order = $candidate; break; }
            }
            if ($order === null) { throw new CodedRuntimeException('delivery.error.order_not_found', 'Porudžbenica nije dostupna za prijem.'); }
            $byItem = [];
            foreach ($order['items'] as $line) { $byItem[(string) $line['id']] = $line; }
            $items = [];
            $seen = [];
            foreach ($selected as $rawItemId) {
                $itemId = trim((string) $rawItemId);
                if ($itemId === '' || isset($seen[$itemId]) || !isset($byItem[$itemId])) {
                    throw new CodedRuntimeException('delivery.error.line_invalid', 'Izabrana stavka nije validna ili je ponovljena.');
                }
                $seen[$itemId] = true;
                $line = $byItem[$itemId];
                $received = trim((string) ($quantities[$itemId] ?? ''));
                $allocations = [];
                foreach ($line['allocations'] as $allocation) {
                    $reqId = (string) $allocation['requisition_item_id'];
                    $qty = trim((string) ($allocationInputs[$itemId][$reqId] ?? ''));
                    if ($qty !== '' && Decimal::isPositive($qty)) {
                        $allocations[] = ['requisition_item_id' => $reqId, 'quantity' => $qty];
                    }
                }
                $items[] = [
                    'purchase_order_item_id' => $itemId,
                    'received_quantity' => $received,
                    'unit_id' => (string) $line['unit_id'],
                    'allocations' => $allocations,
                    'discrepancy_note' => trim((string) ($_POST['discrepancy_note'][$itemId] ?? '')) ?: null,
                ];
            }
            $result = (new DeliveryService())->receive(
                $membershipId, $organizationId, $poId, $locationId, $items,
                trim((string) ($_POST['delivery_number'] ?? '')) ?: null,
                (trim((string) ($_POST['received_at'] ?? '')) !== '' ? str_replace('T', ' ', trim((string) $_POST['received_at'])) . (strlen(trim((string) $_POST['received_at'])) === 16 ? ':00' : '') : null),
                trim((string) ($_POST['note'] ?? '')) ?: null,
                trim((string) ($_POST['idempotency_key'] ?? ''))
            );
            redirectTo('/deliveries?received=' . rawurlencode((string) ($result['delivery_number'] ?? $result['delivery_id'])) .
                '&status=' . rawurlencode((string) $result['purchase_order_status']));
        } catch (Throwable $exception) {
            redirectTo('/deliveries?error=' . rawurlencode(ErrorPresenter::code($exception)));
        }
    }

    if ($path === '/deliveries' && $method === 'GET') {
        $orders = [];
        if ($canReceive) {
            try {
                $orders = (new DeliveryService())->listReceivable($membershipId, $organizationId);
            } catch (Throwable $exception) {
                http_response_code(403);
                renderPage(Translator::instance()->translate('common.access_denied_title'), '<p class="error">' . Html::escape(Translator::instance()->translate('common.error.forbidden')) . '</p>');
            }
        }
        $locationOptions = '<option value="">' . Html::escape(Translator::instance()->translate('delivery.location.choose')) . '</option>';
        foreach ($receivingLocations as $location) {
            $locationOptions .= '<option data-i18n-raw value="' . Html::escape((string) $location['id']) . '">' .
                Html::escape((string) $location['name']) . '</option>';
        }
        $orderCards = '';
        foreach ($orders as $order) {
            $rows = '';
            foreach ($order['items'] as $line) {
                if (!Decimal::isPositive((string) $line['remaining_quantity'])) { continue; }
                $allocationInputs = '';
                foreach ($line['allocations'] as $allocation) {
                    if (!Decimal::isPositive((string) $allocation['remaining_quantity'])) { continue; }
                    $reqId = (string) $allocation['requisition_item_id'];
                    $allocationInputs .= '<div class="field"><label>' . '<span data-i18n-raw>' . Html::escape((string) $allocation['location_name']) . ' · ' . Html::escape((string) $allocation['request_number']) . '</span> · preostalo <span data-i18n-raw>' . Html::escape((string) $allocation['remaining_quantity']) . ' ' . Html::escape((string) $line['unit_symbol']) . '</span>' .
                        '</label><input type="number" min="0" max="' . Html::escape((string) $allocation['remaining_quantity']) .
                        '" step="0.0001" name="allocation[' . Html::escape((string) $line['id']) . '][' . Html::escape($reqId) .
                        ']" value="' . Html::escape((string) $allocation['remaining_quantity']) . '"></div>';
                }
                $rows .= '<tr><td><input type="checkbox" name="item_id[]" value="' . Html::escape((string) $line['id']) .
                    '" checked></td><td><strong>' . '<span data-i18n-raw>' . Html::escape((string) $line['product_name']) . '</span></strong><div class="muted" data-i18n-raw>' .
                    Html::escape((string) ($line['sku'] ?? '')) . '</div></td><td>' .
                    Html::escape((string) $line['quantity']) . ' ' . Html::escape((string) $line['unit_symbol']) .
                    '</td><td>' . Html::escape((string) $line['already_received']) . ' ' . Html::escape((string) $line['unit_symbol']) .
                    '</td><td><input type="number" name="received_quantity[' . Html::escape((string) $line['id']) .
                    ']" min="0.0001" max="' . Html::escape((string) $line['remaining_quantity']) .
                    '" step="0.0001" value="' . Html::escape((string) $line['remaining_quantity']) . '" required></td><td>' .
                    $allocationInputs . '</td><td><input name="discrepancy_note[' . Html::escape((string) $line['id']) .
                    ']" maxlength="500" placeholder="Manjak, oštećenje..."></td></tr>';
            }
            if ($rows === '') { continue; }
            $orderCards .= '<section class="panel"><h2>' . '<span data-i18n-raw>' . Html::escape((string) $order['order_number']) . ' · ' . Html::escape((string) $order['supplier_name']) . '</span></h2><p class="muted">Status: ' .
                Html::escape((string) $order['status']) . '</p><form method="post" action="/deliveries/receive">' .
                '<input type="hidden" name="_csrf" value="' . Html::escape(Csrf::token()) . '">' .
                '<input type="hidden" name="purchase_order_id" value="' . Html::escape((string) $order['id']) . '">' .
                '<input type="hidden" name="idempotency_key" value="' . bin2hex(random_bytes(32)) . '">' .
                '<div class="grid"><div class="field"><label>Mesto prijema</label><select name="receiving_location_id" required>' .
                $locationOptions . '</select></div><div class="field"><label>Broj otpremnice</label><input name="delivery_number" maxlength="100"></div>' .
                '<div class="field"><label>Datum i vreme prijema</label><input type="datetime-local" name="received_at"></div>' .
                '<div class="field"><label>Napomena prijema</label><input name="note" maxlength="2000"></div></div>' .
                '<p class="muted">Količina prijema mora biti jednaka zbiru raspodele po originalnim trebovanjima. Smanjite obe vrednosti za delimičan prijem.</p>' .
                '<table><thead><tr><th>Izbor</th><th>Proizvod</th><th>Poručeno</th><th>Već primljeno</th><th>Sada primljeno</th><th>Raspodela po objektima</th><th>Odstupanje</th></tr></thead><tbody>' .
                $rows . '</tbody></table><button class="inline" type="submit">Evidentiraj prijem</button></form></section>';
        }
        $confirmationCards = '';
        if ($canConfirm) {
            $openQuery = $db->prepare(
                'SELECT d.id, d.delivery_number, d.received_at, d.confirmed_at, d.stock_entry_status,
                        s.name AS supplier_name,
                        po.order_number, l.name AS location_name,
                        o.delivery_communication_channel
                 FROM deliveries d
                 INNER JOIN purchase_orders po ON po.id = d.purchase_order_id AND po.organization_id = d.organization_id
                 INNER JOIN suppliers s ON s.id = po.supplier_id AND s.organization_id = po.organization_id
                 INNER JOIN locations l ON l.id = d.received_at_location_id AND l.organization_id = d.organization_id
                 INNER JOIN organizations o ON o.id = d.organization_id
                 INNER JOIN membership_location_access mla
                   ON mla.location_id = d.received_at_location_id AND mla.organization_id = d.organization_id
                  AND mla.membership_id = :member
                 WHERE d.organization_id = :org
                   AND (d.confirmed_at IS NULL OR d.stock_entry_status = \'delegated\')
                 ORDER BY d.received_at DESC
                 LIMIT 100'
            );
            $openQuery->execute(['member' => $membershipId, 'org' => $organizationId]);
            foreach ($openQuery->fetchAll(PDO::FETCH_ASSOC) as $delivery) {
                $deliveryLabel = Html::escape((string) ($delivery['delivery_number'] ?: $delivery['id']));
                $heading = '<strong>Otpremnica ' . $deliveryLabel . '</strong> · ' .
                    '<span data-i18n-raw>' . Html::escape((string) $delivery['supplier_name']) . ' · ' . Html::escape((string) $delivery['location_name']) . '</span>' .
                    '<div class="muted">Porudžbenica <span data-i18n-raw>' . Html::escape((string) $delivery['order_number']) . '</span>' .
                    ' · Prijem <span data-i18n-raw>' . Html::escape((string) $delivery['received_at']) . '</span>' .
                    ' · Kanal obaveštavanja: <span data-i18n-raw>' . Html::escape((string) $delivery['delivery_communication_channel']) . '</span></div>';
                if ($delivery['confirmed_at'] === null) {
                    $confirmationCards .= '<section class="panel">' . $heading .
                        '<form method="post" action="/deliveries/confirm">' .
                        '<input type="hidden" name="_csrf" value="' . Html::escape(Csrf::token()) . '">' .
                        '<input type="hidden" name="delivery_id" value="' . Html::escape((string) $delivery['id']) . '">' .
                        '<div class="field"><label><input type="checkbox" name="communication_notified" value="1" required> Obaveštenje poslato na navedeni kanal</label></div>' .
                        '<div class="grid"><div class="field"><label>Status robnog unosa</label><select name="stock_entry_status" required><option value="">Izaberite</option><option value="entered">Otpremnica uneta</option><option value="delegated">Delegirano</option></select></div>' .
                        '<div class="field"><label>Referenca robnog unosa (opciono)</label><input name="stock_entry_reference" maxlength="120"></div></div>' .
                        '<button class="inline" type="submit">Potvrdi otpremnicu</button></form></section>';
                } elseif ($delivery['stock_entry_status'] === 'delegated') {
                    $confirmationCards .= '<section class="panel">' . $heading .
                        '<p class="notice">Robni unos čeka nabavku, menadžment, finansije ili drugo ovlašćeno lice. Još nije završen.</p>' .
                        '<form method="post" action="/deliveries/stock-entered">' .
                        '<input type="hidden" name="_csrf" value="' . Html::escape(Csrf::token()) . '">' .
                        '<input type="hidden" name="delivery_id" value="' . Html::escape((string) $delivery['id']) . '">' .
                        '<div class="field"><label>Referenca robnog unosa (opciono)</label><input name="stock_entry_reference" maxlength="120"></div>' .
                        '<button class="inline" type="submit">Potvrdi da je roba uneta</button></form></section>';
                }
            }
        }
        $notice = isset($_GET['received']) ? '<p class="notice">Prijem ' . Html::escape((string) $_GET['received']) .
            ' je evidentiran. Status porudžbenice: ' . Html::escape((string) ($_GET['status'] ?? '')) . '.</p>' : '';
        if (isset($_GET['confirmed'])) { $notice = '<p class="notice">Potvrda otpremnice je evidentirana.</p>'; }
        if (isset($_GET['stock_entered'])) { $notice = '<p class="notice">Robni unos je potvrđen.</p>'; }
        if (isset($_GET['error'])) { $notice = '<p class="error">' . Html::escape(ErrorPresenter::messageForCode((string) $_GET['error'])) . '</p>'; }
        $content = '<div class="toolbar"><div><h2>Prijem robe</h2><p>Evidentiranje otpremnica i raspodele primljene robe po objektima.</p></div><div><a href="/purchase-orders">Porudžbenice</a> · <a href="/procurement">Nabavni pregled</a> · <a href="/app">Kontrolna tabla</a></div></div>' .
            $notice . ($canConfirm ? '<h2>Potvrda otpremnica / robni unos</h2>' . ($confirmationCards !== '' ? $confirmationCards : '<section class="panel">Nema otpremnica koje čekaju potvrdu ili završetak robnog unosa.</section>') : '') .
            ($canReceive ? ($orderCards !== '' ? $orderCards : '<section class="panel">Nema porudžbenica sa količinom koja čeka prijem.</section>') : '');
        $content = translateUiMarkup($content);
        renderPage(Translator::instance()->translate('delivery.title'), $content, true);
    }
}

// Procurement worklist: consolidated active demand with source-line traceability.
// Build a supplier-specific purchase-order draft from selected worklist demand.
if (in_array($path, ['/purchase-orders/new', '/purchase-orders/create'], true)) {
    if (!isset($_SESSION['user_id'], $_SESSION['membership_id'], $_SESSION['organization_id'])) {
        redirectTo('/login');
    }
    $memberships = (new AuthService())->activeMembershipsForUser((string) $_SESSION['user_id']);
    $activeMembership = null;
    foreach ($memberships as $membership) {
        if (hash_equals((string) $membership['membership_id'], (string) $_SESSION['membership_id'])
            && hash_equals((string) $membership['organization_id'], (string) $_SESSION['organization_id'])) {
            $activeMembership = $membership;
            break;
        }
    }
    if ($activeMembership === null) {
        Session::destroy();
        redirectTo('/login');
    }
    $membershipId = (string) $activeMembership['membership_id'];
    $organizationId = (string) $activeMembership['organization_id'];
    if (!Authorization::allows($membershipId, $organizationId, 'purchase_order.manage')) {
        http_response_code(403);
        renderPage(Translator::instance()->translate('common.access_denied_title'), '<p class="error">' . Html::escape(Translator::instance()->translate('common.error.forbidden')) . '</p>');
    }

    if ($path === '/purchase-orders/create' && $method === 'POST') {
        if (!Csrf::verify($_POST['_csrf'] ?? null)) {
            http_response_code(419);
            renderPage(Translator::instance()->translate('common.form_expired'), '<p class="error">' . Html::escape(Translator::instance()->translate('common.form_expired_message')) . '</p>');
        }
        try {
            $supplierId = trim((string) ($_POST['supplier_id'] ?? ''));
            $itemIds = $_POST['item_id'] ?? [];
            $quantities = $_POST['quantity'] ?? [];
            if ($supplierId === '' || !is_array($itemIds) || !is_array($quantities)
                || count($itemIds) > 100 || $itemIds === []) {
                throw new CodedRuntimeException('purchase_order.error.form_required', 'Izaberite dobavljača i najmanje jednu stavku.');
            }
            $worklist = (new RequisitionService())->listProcurementWorklist($membershipId, $organizationId);
            $byId = [];
            foreach ($worklist as $row) { $byId[(string) $row['item_id']] = $row; }

            $normalizeQuantity = static function (string $value): string {
                return Decimal::format(Decimal::normalize($value));
            };
            $groups = [];
            $seen = [];
            foreach ($itemIds as $index => $rawId) {
                $itemId = trim((string) $rawId);
                if ($itemId === '' || isset($seen[$itemId]) || !isset($byId[$itemId])) {
                    throw new CodedRuntimeException('purchase_order.error.item_unavailable', 'Izabrana stavka nije dostupna ili je ponovljena. Osvežite pregled.');
                }
                $seen[$itemId] = true;
                $row = $byId[$itemId];
                if (!in_array($row['status'], ['requested', 'ordered_pending_delivery'], true)) {
                    throw new CodedRuntimeException('purchase_order.error.on_hold', 'Stavka na čekanju ne može biti poručena.');
                }
                $qty = trim((string) ($quantities[$itemId] ?? ''));
                $qty = $normalizeQuantity($qty);
                if (!Decimal::isPositive($qty) || Decimal::compare($qty, (string) $row['remaining_quantity']) > 0) {
                    throw new CodedRuntimeException('purchase_order.error.allocation_exceeded', 'Količina prelazi preostalu količinu za stavku: ' . (string) $row['product_name']);
                }
                $key = (string) $row['product_id'] . ':' . (string) $row['unit_id'];
                if (!isset($groups[$key])) {
                    $groups[$key] = [
                        'product_id' => (string) $row['product_id'],
                        'unit_id' => (string) $row['unit_id'],
                        'total_quantity' => '0.0000',
                        'allocations' => [],
                    ];
                }
                $groups[$key]['total_quantity'] = Decimal::add($groups[$key]['total_quantity'], $qty);
                $groups[$key]['allocations'][] = [
                    'requisition_item_id' => $itemId,
                    'quantity' => $qty,
                ];
            }
            $poItems = [];
            foreach ($groups as $group) {
                $poItems[] = [
                    'product_id' => $group['product_id'],
                    'unit_id' => $group['unit_id'],
                    'quantity' => $group['total_quantity'],
                    'allocations' => $group['allocations'],
                ];
            }
            $created = (new PurchaseOrderService())->createDraft(
                $membershipId, $organizationId, $supplierId, $poItems,
                trim((string) ($_POST['note'] ?? '')) ?: null
            );
            redirectTo('/purchase-orders/new?created=' . rawurlencode($created['order_number']));
        } catch (Throwable $exception) {
            redirectTo('/purchase-orders/new?error=' . rawurlencode(ErrorPresenter::code($exception)));
        }
    }

    if ($path === '/purchase-orders/new' && $method === 'GET') {
        try {
            $suppliers = (new SupplierService())->listSuppliers($membershipId, $organizationId, true);
            $worklist = (new RequisitionService())->listProcurementWorklist($membershipId, $organizationId);
        } catch (Throwable $exception) {
            http_response_code(403);
            renderPage(Translator::instance()->translate('common.access_denied_title'), '<p class="error">' . Html::escape(Translator::instance()->translate('common.error.forbidden')) . '</p>');
        }
        $supplierOptions = '<option value="">Izaberite dobavljača</option>';
        foreach ($suppliers as $supplier) {
            $supplierOptions .= '<option data-i18n-raw value="' . Html::escape((string) $supplier['id']) . '">' .
                Html::escape((string) $supplier['name']) . ' (' . Html::escape((string) $supplier['currency']) . ')</option>';
        }
        $rows = '';
        foreach ($worklist as $row) {
            $remaining = (string) $row['remaining_quantity'];
            if (!in_array($row['status'], ['requested', 'ordered_pending_delivery'], true) || !Decimal::isPositive($remaining)) { continue; }
            $status = $row['status'] === 'requested' ? Translator::instance()->translate('po.new.status.requested') : Translator::instance()->translate('po.new.status.partial');
            $rows .= '<tr><td><input type="checkbox" name="item_id[]" value="' . Html::escape((string) $row['item_id']) . '" aria-label="Izaberi ' . Html::escape((string) $row['product_name']) . '"></td><td><strong>' .
                '<span data-i18n-raw>' . Html::escape((string) $row['product_name']) . '</span></strong><div class="muted" data-i18n-raw>' . Html::escape((string) ($row['sku'] ?? '')) . '</div></td><td>' .
                '<span data-i18n-raw>' . Html::escape((string) $row['location_name']) . '</span></td><td><span data-i18n-raw>' . Html::escape((string) $row['request_number']) . '</span>' . '</td><td>' .
                Html::escape(Decimal::formatLocalized((string) $row['requested_quantity'])) . ' ' . Html::escape((string) $row['unit_symbol']) . '</td><td>' .
                Html::escape($remaining) . ' ' . Html::escape((string) $row['unit_symbol']) . '</td><td><input name="quantity[' . Html::escape((string) $row['item_id']) . ']" type="number" min="0.0001" max="' . Html::escape($remaining) . '" step="0.0001" value="' . Html::escape($remaining) . '" required></td><td>' .
                Html::escape($status) . '</td><td>' . '<span data-i18n-raw>' . Html::escape((string) ($row['selected_supplier_name'] ?? '—')) . '</span></td></tr>';
        }
        $notice = '';
        if (isset($_GET['created'])) { $notice = '<p class="notice">Nacrt porudžbenice ' . Html::escape((string) $_GET['created']) . ' je kreiran. Potrebe još nisu označene kao poručene.</p>'; }
        if (isset($_GET['error'])) { $notice = '<p class="error">' . Html::escape(ErrorPresenter::messageForCode((string) $_GET['error'])) . '</p>'; }
        $content = '<div class="toolbar"><div><h2>Nova porudžbenica</h2><p>Izaberite dobavljača i stavke koje želite da objedinite u jednu porudžbenicu.</p></div><div><a href="/procurement">Nabavni pregled</a> · <a href="/app">Kontrolna tabla</a></div></div>' .
            $notice . '<section class="panel"><form method="post" action="/purchase-orders/create"><input type="hidden" name="_csrf" value="' . Html::escape(Csrf::token()) . '">' .
            '<div class="grid"><div class="field"><label for="supplier_id">Dobavljač</label><select id="supplier_id" name="supplier_id" required>' . $supplierOptions . '</select></div>' .
            '<div class="field"><label for="note">Napomena za porudžbenicu</label><input id="note" name="note" maxlength="2000"></div></div>' .
            '<p class="muted">Količina je preostala neporučena količina. Možete je smanjiti za delimičnu porudžbinu. Ista roba iz više objekata biće objedinjena, uz očuvanu raspodelu.</p>' .
            '<table><thead><tr><th>Izbor</th><th>Proizvod</th><th>Objekat</th><th>Trebovanje</th><th>Traženo</th><th>Preostalo</th><th>Za poručivanje</th><th>Status</th><th>Predloženi dobavljač</th></tr></thead><tbody>' .
            ($rows !== '' ? $rows : '<tr><td colspan="9">Nema otvorenih stavki sa preostalom količinom.</td></tr>') . '</tbody></table>' .
            '<div class="actions"><button class="inline" type="submit"' . ($rows === '' || $suppliers === [] ? ' disabled' : '') . '>Kreiraj nacrt porudžbenice</button><a href="/procurement">Odustani</a></div></form></section>';
        $content = translateUiMarkup($content);
        renderPage(Translator::instance()->translate('po.new.title'), $content, true);
    }
}

if (in_array($path, ['/procurement', '/procurement/status', '/procurement/export'], true)) {
    if (!isset($_SESSION['user_id'], $_SESSION['membership_id'], $_SESSION['organization_id'])) {
        redirectTo('/login');
    }
    $memberships = (new AuthService())->activeMembershipsForUser((string) $_SESSION['user_id']);
    $activeMembership = null;
    foreach ($memberships as $membership) {
        if (hash_equals((string) $membership['membership_id'], (string) $_SESSION['membership_id'])
            && hash_equals((string) $membership['organization_id'], (string) $_SESSION['organization_id'])) {
            $activeMembership = $membership;
            break;
        }
    }
    if ($activeMembership === null) {
        Session::destroy();
        redirectTo('/login');
    }

    $membershipId = (string) $activeMembership['membership_id'];
    $organizationId = (string) $activeMembership['organization_id'];

    if ($path === '/procurement/status' && $method === 'POST') {
        if (!Csrf::verify($_POST['_csrf'] ?? null)) {
            http_response_code(419);
            renderPage(Translator::instance()->translate('common.form_expired'), '<p class="error">' . Html::escape(Translator::instance()->translate('common.form_expired_message')) . '</p>');
        }
        try {
            $itemId = trim((string) ($_POST['item_id'] ?? ''));
            $action = trim((string) ($_POST['action'] ?? ''));
            if ($itemId === '') {
                throw new CodedRuntimeException('requisition.error.item_required', 'Nedostaje stavka trebovanja.');
            }
            $service = new RequisitionService();
            if ($action === 'hold') {
                $note = trim((string) ($_POST['hold_note'] ?? ''));
                $service->placeOnHold($membershipId, $organizationId, $itemId, 'procurement_review', $note);
            } elseif ($action === 'release') {
                $service->releaseHold($membershipId, $organizationId, $itemId);
            } else {
                throw new CodedRuntimeException('requisition.error.status_invalid', 'Nepoznata promena statusa.');
            }
            redirectTo('/procurement?updated=1');
        } catch (Throwable $exception) {
            redirectTo('/procurement?error=' . rawurlencode(ErrorPresenter::code($exception)));
        }
    }

    try {
        $worklist = (new RequisitionService())->listProcurementWorklist($membershipId, $organizationId);
    } catch (Throwable $exception) {
        http_response_code(403);
        renderPage(Translator::instance()->translate('common.access_denied_title'), '<p class="error">' . Html::escape(Translator::instance()->translate('common.error.forbidden')) . '</p><p><a href="/app">' . Html::escape(Translator::instance()->translate('common.back')) . '</a></p>');
    }

    if ($path === '/procurement/export' && $method === 'GET') {
        $exportRows = array_values(array_filter($worklist, static fn(array $row): bool =>
            in_array($row['status'], ['requested', 'ordered_pending_delivery'], true)
        ));
        $byLocation = [];
        foreach ($exportRows as $row) {
            $locationId = (string) $row['location_id'];
            if (!isset($byLocation[$locationId])) {
                $byLocation[$locationId] = ['name' => (string) $row['location_name'], 'rows' => []];
            }
            $key = (string) $row['product_id'] . ':' . (string) $row['unit_id'];
            if (!isset($byLocation[$locationId]['rows'][$key])) {
                $byLocation[$locationId]['rows'][$key] = [
                    'name' => (string) $row['product_name'],
                    'sku' => (string) ($row['sku'] ?? ''),
                    'unit' => (string) $row['unit_symbol'],
                    'quantity' => '0.0000',
                    'supplier' => (string) ($row['selected_supplier_name'] ?? ((string) ($row['supplier_selection_source'] ?? '') === 'ambiguous' ? Translator::instance()->translate('procurement.supplier.ambiguous') : Translator::instance()->translate('procurement.supplier.not_linked'))),
                    'status' => (string) $row['status'],
                    'requests' => [],
                ];
            }
            $byLocation[$locationId]['rows'][$key]['quantity'] = Decimal::add(
                $byLocation[$locationId]['rows'][$key]['quantity'], (string) $row['remaining_quantity']
            );
            $byLocation[$locationId]['rows'][$key]['requests'][] = (string) $row['request_number'];
        }
        uasort($byLocation, static fn(array $a, array $b): int => strcasecmp($a['name'], $b['name']));
        $sections = '';
        foreach ($byLocation as $location) {
            $rows = '';
            foreach ($location['rows'] as $line) {
                $statusText = $line['status'] === 'ordered_pending_delivery'
                    ? Translator::instance()->translate('procurement.export.status.partial')
                    : Translator::instance()->translate('procurement.export.status.requested');
                $rows .= '<tr><td><strong><span data-i18n-raw>' . Html::escape($line['name']) . '</span></strong><div class="muted" data-i18n-raw>' . Html::escape($line['sku']) . '</div></td><td>'
                    . Html::escape(Decimal::formatLocalized($line['quantity'])) . ' <span data-i18n-raw>' . Html::escape($line['unit']) . '</span></td><td><span data-i18n-raw>' . Html::escape($line['supplier']) . '</span></td><td><span data-i18n-raw>' . Html::escape(implode(', ', array_unique($line['requests']))) . '</span></td><td>'
                    . Html::escape($statusText) . '</td></tr>';
            }
            $sections .= '<section class="panel export-location"><h2><span data-i18n-raw>' . Html::escape($location['name']) . '</span></h2><table><thead><tr><th>Artikal</th><th>Količina</th><th>Dobavljač</th><th>Trebovanje</th><th>Status</th></tr></thead><tbody>'
                . $rows . '</tbody></table></section>';
        }
        $exportContent = '<style>
            .export-head{display:flex;justify-content:space-between;align-items:flex-start;gap:20px;margin-bottom:22px}
            .export-location{break-inside:avoid;margin-bottom:16px}
            .export-location h2{font-size:18px;margin:0 0 12px}
            .print-button{background:#17212b;color:#fff;border:0;border-radius:7px;padding:10px 16px;font-weight:700;cursor:pointer}
            @media print{body{background:#fff!important;padding:0!important}.page,.container,main{max-width:none!important;width:100%!important;padding:0!important}.panel{box-shadow:none!important;border:1px solid #d8dde3!important}.print-button,.screen-only{display:none!important}.export-location{break-inside:avoid}table{font-size:11px!important}}
        </style><div class="export-head"><div><h1>Spisak za nabavku</h1><p class="muted">Be Well · Generisano <span data-i18n-raw>' . Html::escape(date('d.m.Y. H:i')) . '</span></p><p class="muted">Lokacije su prikazane odvojeno. Količine nisu objedinjene između objekata.</p></div>'
            . '<button class="print-button screen-only" type="button" data-action="print">Štampaj / Sačuvaj kao PDF</button></div>'
            . ($sections !== '' ? $sections : '<section class="panel">Nema stavki za izvoz.</section>')
            . '<p class="muted screen-only"><a href="/procurement">Nazad na nabavni pregled</a></p>';
        $exportContent = translateUiMarkup($exportContent);
        renderPage(Translator::instance()->translate('procurement.export.title'), $exportContent, true);
    }

    foreach ($worklist as &$row) {
        $received = (string) $row['received_quantity'];
        $requested = (string) $row['requested_quantity'];
        if ($row['status'] === 'on_hold') {
            $row['procurement_stage'] = 'on_hold';
        } elseif ($row['status'] === 'delivered') {
            $row['procurement_stage'] = 'received';
        } elseif ($row['status'] === 'ordered_pending_delivery' && Decimal::isPositive($received)) {
            $row['procurement_stage'] = 'partially_received';
        } elseif ($row['status'] === 'ordered_pending_delivery') {
            $row['procurement_stage'] = 'ordered_pending_delivery';
        } elseif (Decimal::isPositive((string) $row['draft_quantity'])) {
            $row['procurement_stage'] = 'draft';
        } else {
            $row['procurement_stage'] = 'requested';
        }
    }
    unset($row);

    $statusFilter = (string) ($_GET['status'] ?? 'active');
    $allowedStatuses = ['active', 'requested', 'draft', 'ordered_pending_delivery', 'partially_received', 'received', 'on_hold'];
    if (!in_array($statusFilter, $allowedStatuses, true)) { $statusFilter = 'active'; }
    $search = trim((string) ($_GET['q'] ?? ''));
    $worklist = array_values(array_filter($worklist, static function (array $row) use ($statusFilter): bool {
        if ($statusFilter === 'active' && $row['procurement_stage'] === 'received') { return false; }
        if ($statusFilter !== 'active' && $row['procurement_stage'] !== $statusFilter) { return false; }
        return true;
    }));
    if ($search !== '') {
        $worklist = (new ProductSearchService())->filterRows($organizationId, $worklist, $search);
    }

    $groups = [];
    foreach ($worklist as $row) {
        $key = (string) $row['product_id'] . ':' . (string) $row['unit_id'];
        if (!isset($groups[$key])) {
            $groups[$key] = ['product' => $row, 'rows' => [], 'total' => '0.0000', 'locations' => []];
        }
        $groups[$key]['rows'][] = $row;
        $groups[$key]['total'] = Decimal::add($groups[$key]['total'], (string) $row['requested_quantity']);
        $groups[$key]['locations'][(string) $row['location_id']] = (string) $row['location_name'];
    }

    $labels = [
        'requested' => Translator::instance()->translate('procurement.status.requested'),
        'draft' => Translator::instance()->translate('procurement.status.draft'),
        'ordered_pending_delivery' => Translator::instance()->translate('procurement.status.ordered'),
        'partially_received' => Translator::instance()->translate('procurement.status.partial'),
        'received' => Translator::instance()->translate('procurement.status.received'),
        'on_hold' => Translator::instance()->translate('procurement.status.hold'),
    ];
    $requestedCount = count(array_filter($worklist, static fn(array $r): bool => $r['procurement_stage'] === 'requested'));
    $draftCount = count(array_filter($worklist, static fn(array $r): bool => $r['procurement_stage'] === 'draft'));
    $orderedCount = count(array_filter($worklist, static fn(array $r): bool => $r['procurement_stage'] === 'ordered_pending_delivery'));
    $partialCount = count(array_filter($worklist, static fn(array $r): bool => $r['procurement_stage'] === 'partially_received'));
    $receivedCount = count(array_filter($worklist, static fn(array $r): bool => $r['procurement_stage'] === 'received'));
    $holdCount = count(array_filter($worklist, static fn(array $r): bool => $r['procurement_stage'] === 'on_hold'));
    $cards = '';
    foreach ($groups as $group) {
        $product = $group['product'];
        $detailRows = '';
        foreach ($group['rows'] as $line) {
            $detailRows .= '<tr><td>' . '<span data-i18n-raw>' . Html::escape((string) $line['location_name']) . '</span></td><td>' .
                Html::escape(Decimal::formatLocalized((string) $line['requested_quantity'])) . ' ' . Html::escape((string) $line['unit_symbol']) .
                '</td><td>' . '<span data-i18n-raw>' . Html::escape((string) $line['request_number']) . '</span><div class="muted" data-i18n-raw>' . Html::escape((string) $line['requested_at']) . '</div></td><td><span class="status">' .
                Html::escape($labels[(string) $line['procurement_stage']] ?? (string) $line['status']) . '</span>' .
                ((string) $line['procurement_stage'] === 'on_hold' && trim((string) ($line['hold_note'] ?? '')) !== ''
                    ? '<div class="muted">Razlog: <span data-i18n-raw>' . Html::escape((string) $line['hold_note']) . '</span></div>' : '') .
                '</td><td>' .
                '<span data-i18n-raw>' . Html::escape((string) ($line['selected_supplier_name'] ?? ((string) ($line['supplier_selection_source'] ?? '') === 'ambiguous' ? 'Više povezanih dobavljača — potreban izbor' : 'Dobavljač nije povezan'))) . '</span></td><td>' .
                Html::escape(Decimal::formatLocalized((string) $line['draft_quantity'])) . ' / ' . Html::escape(Decimal::formatLocalized((string) $line['ordered_quantity'])) . ' / ' . Html::escape(Decimal::formatLocalized((string) $line['received_quantity'])) . ' ' .
                Html::escape((string) $line['unit_symbol']) . '</td><td>';
            if ((string) $line['status'] === 'requested') {
                $detailRows .= '<form method="post" action="/procurement/status" class="actions"><input type="hidden" name="_csrf" value="' .
                    Html::escape(Csrf::token()) . '"><input type="hidden" name="item_id" value="' .
                    Html::escape((string) $line['item_id']) . '"><input type="hidden" name="action" value="hold">' .
                    '<input name="hold_note" maxlength="500" placeholder="Razlog čekanja" required style="max-width:180px">' .
                    '<button class="inline secondary" type="submit">Stavi na čekanje</button></form>';
            } elseif ((string) $line['status'] === 'on_hold') {
                $detailRows .= '<form method="post" action="/procurement/status"><input type="hidden" name="_csrf" value="' .
                    Html::escape(Csrf::token()) . '"><input type="hidden" name="item_id" value="' .
                    Html::escape((string) $line['item_id']) . '"><input type="hidden" name="action" value="release">' .
                    '<button class="inline secondary" type="submit">Vrati u nabavku</button></form>';
            } else {
                $detailRows .= '—';
            }
            $detailRows .= '</td></tr>';
        }
        $total = (string) $group['total'];
        $cards .= '<section class="panel"><div class="toolbar"><div><strong>' .
            '<span data-i18n-raw>' . Html::escape((string) $product['product_name']) . '</span></strong><div class="muted" data-i18n-raw>' .
            Html::escape((string) ($product['sku'] ?? '')) . ' · ' . count($group['locations']) . ' lokacija · ' .
            count($group['rows']) . ' stavki</div></div><div><strong>' .
            Html::escape(Decimal::formatLocalized($total)) . ' ' .
            Html::escape((string) $product['unit_symbol']) . '</strong><div class="muted">Ukupno traženo</div></div></div>' .
            '<table><thead><tr><th>Objekat</th><th>Količina</th><th>Trebovanje</th><th>Status</th><th>Dobavljač</th><th>Nacrt / poručeno / primljeno</th><th>Akcija</th></tr></thead><tbody>' .
            $detailRows . '</tbody></table></section>';
    }

    $statusOptions = [
        'active' => Translator::instance()->translate('procurement.status.all'),
        'requested' => 'Za poručivanje',
        'draft' => 'U nacrtu porudžbenice',
        'ordered_pending_delivery' => 'Poručeno – čeka isporuku',
        'partially_received' => 'Delimično primljeno',
        'received' => 'Primljeno',
        'on_hold' => 'Na čekanju',
    ];
    $options = '';
    foreach ($statusOptions as $value => $label) {
        $options .= '<option value="' . Html::escape($value) . '"' . ($statusFilter === $value ? ' selected' : '') . '>' . Html::escape($label) . '</option>';
    }
    $notice = isset($_GET['updated']) ? '<p class="notice">Status stavke je ažuriran.</p>' : '';
    if (isset($_GET['error'])) { $notice = '<p class="error">' . Html::escape(ErrorPresenter::messageForCode((string) $_GET['error'])) . '</p>'; }
    $activeCount = count(array_filter($worklist, static fn(array $r): bool => $r['procurement_stage'] !== 'received'));
    $content = $notice . '<div class="toolbar"><div><h2>Nabavni pregled</h2><p>Objedinjene potrebe svih lokacija kojima imate pristup.</p></div><div><a href="/purchase-orders">Porudžbenice</a> · <a href="/purchase-orders/new">Nova porudžbenica</a> · <a href="/procurement/export" target="_blank">Izvezi spisak za nabavku</a> · <a href="/app">Kontrolna tabla</a> · <a href="/requisitions">Trebovanja</a></div></div>' .
        '<div class="grid"><section class="panel"><strong>' . $activeCount . '</strong><div class="muted">Aktivne stavke</div></section>' .
        '<section class="panel"><strong>' . $requestedCount . '</strong><div class="muted">Za poručivanje</div></section>' .
        '<section class="panel"><strong>' . $draftCount . '</strong><div class="muted">U nacrtu</div></section>' .
        '<section class="panel"><strong>' . $orderedCount . '</strong><div class="muted">Čeka isporuku</div></section>' .
        '<section class="panel"><strong>' . $partialCount . '</strong><div class="muted">Delimično primljeno</div></section>' .
        '<section class="panel"><strong>' . $receivedCount . '</strong><div class="muted">Primljeno</div></section>' .
        '<section class="panel"><strong>' . $holdCount . '</strong><div class="muted">Na čekanju</div></section></div>' .
        '<section class="panel"><form method="get" action="/procurement" class="toolbar"><div class="field"><label for="q">Pretraga</label><input id="q" name="q" placeholder="Proizvod, šifra, objekat, trebovanje, dobavljač" value="' . Html::escape($search) . '"></div><div class="field"><label for="status">Status</label><select id="status" name="status">' . $options . '</select></div><button class="inline" type="submit">Filtriraj</button><a href="/procurement">Poništi</a></form></section>' .
        ($cards !== '' ? $cards : '<section class="panel"><p>Nema aktivnih potreba koje odgovaraju filterima.</p></section>');
    $content = translateUiMarkup($content);
    renderPage(Translator::instance()->translate('procurement.title'), $content, true);
}

// Requisition entry and location-scoped worklist.
if (in_array($path, ['/requisitions', '/requisitions/create'], true)) {
    if (!isset($_SESSION['user_id'], $_SESSION['membership_id'], $_SESSION['organization_id'])) {
        redirectTo('/login');
    }
    $memberships = (new AuthService())->activeMembershipsForUser((string) $_SESSION['user_id']);
    $activeMembership = null;
    foreach ($memberships as $membership) {
        if (hash_equals((string) $membership['membership_id'], (string) $_SESSION['membership_id'])
            && hash_equals((string) $membership['organization_id'], (string) $_SESSION['organization_id'])) {
            $activeMembership = $membership;
            break;
        }
    }
    if ($activeMembership === null) {
        Session::destroy();
        redirectTo('/login');
    }
    $membershipId = (string) $activeMembership['membership_id'];
    $organizationId = (string) $activeMembership['organization_id'];
    $canCreate = Procura\Auth\Authorization::allows($membershipId, $organizationId, 'requisition.create');
    $canViewOwn = Procura\Auth\Authorization::allows($membershipId, $organizationId, 'requisition.view_own');
    $canViewLocation = Procura\Auth\Authorization::allows($membershipId, $organizationId, 'requisition.view_location');
    $canManage = Procura\Auth\Authorization::allows($membershipId, $organizationId, 'requisition.manage_location');
    $db = Database::connection();

    if ($path === '/requisitions/create' && $method === 'POST') {
        if (!Csrf::verify($_POST['_csrf'] ?? null)) {
            http_response_code(419);
            renderPage(Translator::instance()->translate('common.form_expired'), '<p class="error">' . Html::escape(Translator::instance()->translate('common.form_expired_message')) . '</p>');
        }
        try {
            if (!$canCreate) { throw new CodedRuntimeException('common.error.forbidden', 'Nemate dozvolu za kreiranje trebovanja.'); }
            $locationId = trim((string) ($_POST['location_id'] ?? ''));
            $productIds = $_POST['product_id'] ?? [];
            $quantities = $_POST['quantity'] ?? [];
            $unitIds = $_POST['unit_id'] ?? [];
            $lineNotes = $_POST['line_note'] ?? [];
            if (!is_array($productIds) || !is_array($quantities) || !is_array($unitIds) || !is_array($lineNotes)
                || count($productIds) !== count($quantities) || count($productIds) !== count($unitIds)
                || count($productIds) > 100) {
                throw new CodedRuntimeException('common.error.validation', 'Proverite stavke trebovanja.');
            }
            $lines = [];
            foreach ($productIds as $i => $productId) {
                if (trim((string) $productId) === '') { continue; }
                $lines[] = [
                    'product_id' => (string) $productId,
                    'quantity' => (string) ($quantities[$i] ?? ''),
                    'unit_id' => (string) ($unitIds[$i] ?? ''),
                    'note' => (string) ($lineNotes[$i] ?? ''),
                ];
            }
            $created = (new RequisitionService())->create(
                $membershipId, $organizationId, $locationId, $lines,
                trim((string) ($_POST['note'] ?? '')) ?: null
            );
            redirectTo('/requisitions?created=' . rawurlencode($created['request_number']));
        } catch (Throwable $exception) {
            redirectTo('/requisitions?error=' . rawurlencode(ErrorPresenter::code($exception)));
        }
    }

    if ($path === '/requisitions' && $method === 'GET') {
        if (!$canViewOwn && !$canViewLocation && !$canCreate) {
            http_response_code(403);
            renderPage(Translator::instance()->translate('common.access_denied_title'), '<p class="error">' . Html::escape(Translator::instance()->translate('common.error.forbidden')) . '</p>');
        }

        $locationQuery = $db->prepare(
            'SELECT l.id, l.name FROM locations l
             INNER JOIN membership_location_access mla
               ON mla.location_id = l.id AND mla.organization_id = l.organization_id
             WHERE l.organization_id = :org AND l.is_active = 1
               AND mla.membership_id = :member
             ORDER BY l.name'
        );
        $locationQuery->execute(['org' => $organizationId, 'member' => $membershipId]);
        $locations = $locationQuery->fetchAll(PDO::FETCH_ASSOC);

        $activeProductQuery = $db->prepare(
            'SELECT 1 FROM products WHERE organization_id = :organization_id AND is_active = 1 LIMIT 1'
        );
        $activeProductQuery->execute(['organization_id' => $organizationId]);
        $hasProducts = $activeProductQuery->fetchColumn() !== false;
        $units = (new CatalogService())->listUnits();
        $unitOptions = '';
        foreach ($units as $unit) {
            $unitOptions .= '<option data-i18n-raw value="' . Html::escape((string) $unit['id']) . '">' .
                Html::escape((string) $unit['symbol']) . '</option>';
        }
        $locationOptions = '<option value="">' . Html::escape(Translator::instance()->translate('requisition.location')) . '</option>';
        foreach ($locations as $location) {
            $locationOptions .= '<option data-i18n-raw value="' . Html::escape((string) $location['id']) . '">' .
                Html::escape((string) $location['name']) . '</option>';
        }

        $form = '';
        if ($canCreate && $locations && $hasProducts) {
            $form = '<section class="panel"><h2>Novo trebovanje</h2>
                <form method="post" action="/requisitions/create" id="requisition-form">
                <input type="hidden" name="_csrf" value="' . Html::escape(Csrf::token()) . '">
                <div class="field"><label for="location_id">Lokacija</label><select id="location_id" name="location_id" required>' . $locationOptions . '</select></div>
                <div id="requisition-lines" data-no-results="' . Html::escape(Translator::instance()->translate('requisition.search.no_results')) . '" data-select-product="' . Html::escape(Translator::instance()->translate('requisition.search.select_product')) . '" data-remove-line="' . Html::escape(Translator::instance()->translate('requisition.form.remove_line')) . '"><div class="request-line">
                    <div class="field"><label>Proizvod</label><div class="product-autocomplete"><input type="hidden" name="product_id[]" class="product-id"><input type="search" class="product-search" placeholder="' . Html::escape(Translator::instance()->translate('requisition.product.placeholder')) . '" autocomplete="off" role="combobox" aria-autocomplete="list" aria-expanded="false" required><div class="product-suggestions" role="listbox" hidden></div></div><div class="muted">Unesite bar 2 slova i izaberite proizvod sa liste.</div></div>
                    <div class="grid"><div class="field"><label>Količina</label><input name="quantity[]" type="number" min="0.0001" max="999999999999.9999" step="0.0001" inputmode="decimal" required></div>
                    <div class="field"><label>Jedinica</label><select name="unit_id[]" required>' . $unitOptions . '</select></div></div>
                    <div class="field"><label>Napomena za stavku</label><input name="line_note[]" maxlength="500"></div>
                    <div class="actions"><button class="inline secondary add-line" type="button">Dodaj još jednu stavku</button></div>
                </div></div>
                <div class="field"><label for="requisition-note">Napomena za celo trebovanje</label><input id="requisition-note" name="note" maxlength="2000"></div>
                <button type="submit">Pošalji trebovanje</button>
                </form></section>
                <script src="/assets/requisitions.js" defer></script>';
        } elseif ($canCreate) {
            $form = '<section class="panel"><p class="notice">Nema dostupne lokacije ili aktivnih proizvoda za unos trebovanja.</p></section>';
        }

        $filters = [];
        if ($canViewLocation) {
            $visibleRows = (new RequisitionService())->listVisible($membershipId, $organizationId);
        } elseif ($canViewOwn) {
            $visibleRows = (new RequisitionService())->listVisible($membershipId, $organizationId);
        } else {
            $visibleRows = [];
        }
        $grouped = [];
        foreach ($visibleRows as $row) {
            $key = (string) $row['requisition_id'];
            $grouped[$key]['head'] = $row;
            $grouped[$key]['items'][] = $row;
        }
        $statusLabels = [
            'requested' => 'Trebovano',
            'ordered_pending_delivery' => 'Poručeno – čeka isporuku',
            'on_hold' => 'Na čekanju',
            'delivered' => 'Isporučeno',
        ];
        $cards = '';
        foreach ($grouped as $group) {
            $head = $group['head'];
            $itemRows = '';
            foreach ($group['items'] as $item) {
                $itemRows .= '<tr><td>' . '<span data-i18n-raw>' . Html::escape((string) $item['product_name']) . '</span></td><td>' .
                    Html::escape(Decimal::formatLocalized((string) $item['requested_quantity'])) . ' ' . Html::escape((string) $item['unit_symbol']) .
                    '</td><td><span class="status">' . Html::escape($statusLabels[(string) $item['status']] ?? (string) $item['status']) . '</span></td></tr>';
            }
            $cards .= '<section class="panel"><div class="toolbar"><div><strong>' . '<span data-i18n-raw>' . Html::escape((string) $head['request_number']) . '</span>' .
                '</strong><div class="muted"><span data-i18n-raw>' . Html::escape((string) $head['location_name']) . ' · ' .
                Html::escape((string) $head['requested_at']) . '</span>' . '</div></div></div><table><thead><tr><th>Proizvod</th><th>Količina</th><th>Status</th></tr></thead><tbody>' .
                $itemRows . '</tbody></table></section>';
        }
        $notice = '';
        if (isset($_GET['created'])) { $notice = '<p class="notice">Trebovanje <span data-i18n-raw>' . Html::escape((string) $_GET['created']) . '</span> je evidentirano.</p>'; }
        if (isset($_GET['error'])) { $notice = '<p class="error">' . Html::escape(ErrorPresenter::messageForCode((string) $_GET['error'])) . '</p>'; }
        $content = '<div class="toolbar"><div><h2>Trebovanja</h2><p>Organizacija: <strong>' .
            '<span data-i18n-raw>' . Html::escape((string) $_SESSION['organization_name']) . '</span></strong></p></div><div><a href="/app">Kontrolna tabla</a></div></div>' .
            $notice . $form . '<h2>Pregled trebovanja</h2>' .
            ($cards !== '' ? $cards : '<section class="panel"><p>Trenutno nema trebovanja za prikaz.</p></section>');
        $content = translateUiMarkup($content);
        renderPage(Translator::instance()->translate('requisition.title'), $content, true);
    }
}


if (in_array($path, ['/admin', '/admin/users/create', '/admin/users/update', '/admin/users/permissions', '/admin/users/password', '/admin/password-policy', '/admin/default-language'], true)) {
    if (!isset($_SESSION['user_id'], $_SESSION['membership_id'], $_SESSION['organization_id'])) {
        redirectTo('/login');
    }
    $memberships = (new AuthService())->activeMembershipsForUser((string) $_SESSION['user_id']);
    $activeMembership = null;
    foreach ($memberships as $membership) {
        if (hash_equals((string) $membership['membership_id'], (string) $_SESSION['membership_id'])
            && hash_equals((string) $membership['organization_id'], (string) $_SESSION['organization_id'])) {
            $activeMembership = $membership;
            break;
        }
    }
    if ($activeMembership === null) {
        Session::destroy();
        redirectTo('/login');
    }

    $membershipId = (string) $activeMembership['membership_id'];
    $organizationId = (string) $activeMembership['organization_id'];
    $admin = new AdminService();

    if ($path !== '/admin' && $method === 'POST') {
        if (!Csrf::verify($_POST['_csrf'] ?? null)) {
            http_response_code(419);
            renderPage(Translator::instance()->translate('common.form_expired'), '<p class="error">' . Html::escape(Translator::instance()->translate('common.form_expired_message')) . '</p><p><a href="/admin">' . Html::escape(Translator::instance()->translate('common.back')) . '</a></p>');
        }
        try {
            if ($path === '/admin/users/create') {
                $locations = $_POST['location_ids'] ?? [];
                if (!is_array($locations)) { throw new CodedRuntimeException('admin.error.location_selection_invalid', 'Neispravan izbor lokacija.'); }
                $admin->createMembership(
                    $membershipId, $organizationId,
                    (string) ($_POST['email'] ?? ''),
                    (string) ($_POST['full_name'] ?? ''),
                    (string) ($_POST['initial_password'] ?? ''),
                    (string) ($_POST['role_code'] ?? ''),
                    $locations,
                    (isset($_POST['all_locations_access']) && $_POST['all_locations_access'] === '1') || (($_POST['role_code'] ?? '') === 'procurement')
                );
                redirectTo('/admin?created=1');
            }

            if ($path === '/admin/users/permissions') {
                $permissions = $_POST['permission_codes'] ?? [];
                if (!is_array($permissions)) { throw new CodedRuntimeException('admin.error.permission_selection_invalid', 'Neispravan izbor privilegija.'); }
                $admin->setMembershipPermissions(
                    $membershipId, $organizationId,
                    (string) ($_POST['membership_id'] ?? ''),
                    $permissions
                );
                redirectTo('/admin?permissions_updated=1');
            }

            if ($path === '/admin/password-policy') {
                $requirements = $_POST['requirements'] ?? [];
                if (!is_array($requirements)) { throw new CodedRuntimeException('admin.error.password_rule_selection_invalid', 'Neispravan izbor pravila lozinke.'); }
                $admin->savePasswordPolicy(
                    $membershipId, $organizationId,
                    (int) ($_POST['minimum_length'] ?? 4), $requirements
                );
                redirectTo('/admin?password_policy_updated=1');
            }

            if ($path === '/admin/default-language') {
                // listUsers enforces the existing organization administration permission.
                $admin->listUsers($membershipId, $organizationId);
                $language = trim((string) ($_POST['default_language'] ?? ''));
                if ($language !== '' && !in_array($language, Translator::supportedLocales(), true)) {
                    throw new CodedRuntimeException('common.error.invalid_language', 'Izabrani jezik nije podržan.');
                }
                $statement = Database::connection()->prepare(
                    'UPDATE organizations SET default_language = :language, updated_at = NOW() WHERE id = :organization_id'
                );
                $statement->execute([
                    'language' => $language === '' ? null : $language,
                    'organization_id' => $organizationId,
                ]);
                redirectTo('/admin?default_language_updated=1');
            }

            if ($path === '/admin/users/password') {
                $admin->setUserPassword(
                    $membershipId, $organizationId,
                    (string) ($_POST['membership_id'] ?? ''),
                    (string) ($_POST['new_password'] ?? ''),
                    isset($_POST['global_password_ack']) && $_POST['global_password_ack'] === '1'
                );
                redirectTo('/admin?password_updated=1');
            }

            $locations = $_POST['location_ids'] ?? [];
            if (!is_array($locations)) { throw new CodedRuntimeException('admin.error.location_selection_invalid', 'Neispravan izbor lokacija.'); }
            $admin->updateMembership(
                $membershipId, $organizationId,
                (string) ($_POST['membership_id'] ?? ''),
                (string) ($_POST['role_code'] ?? ''),
                $locations,
                isset($_POST['active']) && $_POST['active'] === '1',
                isset($_POST['all_locations_access']) && $_POST['all_locations_access'] === '1'
            );
            redirectTo('/admin?updated=1');
        } catch (Throwable $exception) {
            redirectTo('/admin?error=' . rawurlencode(ErrorPresenter::code($exception)));
        }
    }

    if ($path === '/admin' && $method === 'GET') {
        try {
            $users = $admin->listUsers($membershipId, $organizationId);
            $roles = $admin->listRoles($membershipId, $organizationId);
            $locations = $admin->listLocations($membershipId, $organizationId);
        } catch (Throwable $exception) {
            http_response_code(403);
            renderPage(Translator::instance()->translate('common.access_denied_title'), '<p class="error">' . Html::escape(ErrorPresenter::message($exception)) . '</p><p><a href="/app">' . Html::escape(Translator::instance()->translate('common.back')) . '</a></p>');
        }

        $roleOptions = '';
        foreach ($roles as $role) {
            $roleOptions .= '<option data-i18n-raw value="' . Html::escape((string) $role['code']) . '">' . Html::escape(translateRoleName((string) $role['code'], (string) $role['name'])) . '</option>';
        }
        $locationChecks = '';
        foreach ($locations as $location) {
            $locationChecks .= '<label><input type="checkbox" name="location_ids[]" value="' . Html::escape((string) $location['id']) . '"> <span data-i18n-raw>' . Html::escape((string) $location['name']) . '</span></label>';
        }
        $defaultLanguage = (string) ($activeMembership['organization_default_language'] ?? '');
        $defaultLanguageOptions = '<option value="">Sistemski podrazumevani jezik</option>';
        foreach (Translator::supportedLocales() as $localeOption) {
            $selected = $defaultLanguage === $localeOption ? ' selected' : '';
            $label = $localeOption === 'sr' ? 'Srpski' : 'English';
            $defaultLanguageOptions .= '<option value="' . Html::escape($localeOption) . '"' . $selected . '>' . $label . '</option>';
        }
        $defaultLanguageForm = '<section class="panel"><h2>Podrazumevani jezik organizacije</h2><form method="post" action="/admin/default-language"><input type="hidden" name="_csrf" value="' . Html::escape(Csrf::token()) . '"><div class="field"><label for="organization-language">Jezik</label><select id="organization-language" name="default_language">' . $defaultLanguageOptions . '</select></div><button class="inline" type="submit">Sačuvaj jezik organizacije</button></form></section>';
        $policyForm = '';
        $policy = null;
        try {
            $policy = $admin->passwordPolicy($membershipId, $organizationId);
            $canManagePasswordPolicy = $admin->canManagePasswordPolicy($membershipId, $organizationId);
            $policyOptions = '';
            foreach ([
                'uppercase' => ['require_uppercase', 'Veliko slovo'],
                'lowercase' => ['require_lowercase', 'Malo slovo'],
                'number' => ['require_number', 'Cifra'],
                'symbol' => ['require_symbol', 'Poseban znak'],
            ] as $key => [$column, $label]) {
                $checked = (int) $policy[$column] === 1 ? ' checked' : '';
                $policyOptions .= '<label><input type="checkbox" name="requirements[]" value="' . $key . '"' . $checked . '> ' . $label . '</label>';
            }
            if ($canManagePasswordPolicy) {
                $policyForm = '<section class="panel admin-policy"><h2>Pravila lozinki</h2><p class="muted">Podrazumevano je najmanje 4 znaka. Pravila se primenjuju pri postavljanju novih lozinki.</p><form method="post" action="/admin/password-policy"><input type="hidden" name="_csrf" value="' . Html::escape(Csrf::token()) . '"><div class="field"><label for="password-minimum">Minimalan broj znakova</label><input id="password-minimum" name="minimum_length" type="number" min="4" max="128" value="' . (int) $policy['minimum_length'] . '" required></div><div class="field policy-checks">' . $policyOptions . '</div><button class="inline" type="submit">Sačuvaj pravila</button></form></section>';
            }
        } catch (RuntimeException) {
            $policy = null;
        }

        $rows = '';
        foreach ($users as $user) {
            $userLocationIds = [];
            $locationQuery = Database::connection()->prepare(
                'SELECT location_id FROM membership_location_access WHERE organization_id = :organization_id AND membership_id = :membership_id'
            );
            $locationQuery->execute(['organization_id' => $organizationId, 'membership_id' => $user['membership_id']]);
            $userLocationIds = $locationQuery->fetchAll(PDO::FETCH_COLUMN);
            $userRoleCode = trim((string) ($user['role_codes'] ?? ''));
            $allLocations = ($user['location_access_scope'] ?? 'assigned') === 'all';
            $canEditRole = in_array($userRoleCode, array_column($roles, 'code'), true);
            $rowRoleOptions = '';
            foreach ($roles as $role) {
                $selected = $userRoleCode === $role['code'] ? ' selected' : '';
                $rowRoleOptions .= '<option data-i18n-raw value="' . Html::escape((string) $role['code']) . '"' . $selected . '>' . Html::escape(translateRoleName((string) $role['code'], (string) $role['name'])) . '</option>';
            }
            $rowLocations = '';
            foreach ($locations as $location) {
                $checked = in_array((string) $location['id'], $userLocationIds, true) ? ' checked' : '';
                $rowLocations .= '<label><input type="checkbox" name="location_ids[]" value="' . Html::escape((string) $location['id']) . '"' . $checked . '> <span data-i18n-raw>' . Html::escape((string) $location['name']) . '</span></label>';
            }
            $active = $user['membership_status'] === 'active';
            $status = $active ? '<span class="status">Aktivan</span>' : '<span class="status inactive">Neaktivan</span>';
            $roleCell = $canEditRole
                ? '<select name="role_code" required>' . $rowRoleOptions . '</select>'
                : '<strong data-i18n-raw>' . Html::escape($userRoleCode !== '' ? translateRoleName($userRoleCode, $userRoleCode) : Translator::instance()->translate('admin.role.none')) . '</strong><div class="muted">Samo administrator organizacije može menjati ovu ulogu.</div>';
            $editForm = $canEditRole
                ? '<form class="membership-edit" method="post" action="/admin/users/update"><input type="hidden" name="_csrf" value="' . Html::escape(Csrf::token()) . '"><input type="hidden" name="membership_id" value="' . Html::escape((string) $user['membership_id']) . '"><div class="field role-field"><label>Uloga</label>' . $roleCell . '</div><label class="check-row"><input type="checkbox" name="all_locations_access" value="1"' . ($allLocations ? ' checked' : '') . '> <span>Pristup svim lokacijama</span></label><div class="location-checks">' . $rowLocations . '</div><label class="check-row"><input type="checkbox" name="active" value="1"' . ($active ? ' checked' : '') . '> <span>Članstvo aktivno</span></label><div><button class="inline secondary" type="submit">Sačuvaj</button></div></form>'
                : $status . '<div class="muted">Upravljanje ovom ulogom je ograničeno.</div>';
            $permissionForm = '';
            try {
                $granted = $admin->listMembershipPermissions($membershipId, $organizationId, (string) $user['membership_id']);
                $grantedCodes = array_column($granted, 'code');
                $permissionLabels = [
                    'financial.view' => 'Pregled robno-finansijskih podataka',
                    'financial.invoice.manage' => 'Unos i izmena faktura',
                    'financial.posting.manage' => 'Knjiženja',
                    'financial.payment.manage' => 'Evidencija plaćanja',
                ];
                $permissionChecks = '';
                foreach ($permissionLabels as $code => $label) {
                    $checked = in_array($code, $grantedCodes, true) ? ' checked' : '';
                    $permissionChecks .= '<label class="check-row"><input type="checkbox" name="permission_codes[]" value="' . Html::escape($code) . '"' . $checked . '> ' . Html::escape($label) . '</label>';
                }
                $permissionForm = '<details class="admin-permissions"><summary>Posebne finansijske privilegije</summary><form method="post" action="/admin/users/permissions"><input type="hidden" name="_csrf" value="' . Html::escape(Csrf::token()) . '"><input type="hidden" name="membership_id" value="' . Html::escape((string) $user['membership_id']) . '">' . $permissionChecks . '<button class="inline secondary" type="submit">Sačuvaj privilegije</button></form></details>';
            } catch (RuntimeException) {
                $permissionForm = '';
            }
            $passwordForm = '';
            if ($canManagePasswordPolicy) {
                $passwordForm = '<details class="admin-permissions"><summary>Postavi novu lozinku</summary><form method="post" action="/admin/users/password"><input type="hidden" name="_csrf" value="' . Html::escape(Csrf::token()) . '"><input type="hidden" name="membership_id" value="' . Html::escape((string) $user['membership_id']) . '"><label for="new-password-' . Html::escape((string) $user['membership_id']) . '">Nova lozinka</label><input id="new-password-' . Html::escape((string) $user['membership_id']) . '" name="new_password" type="password" minlength="' . (int) ($policy['minimum_length'] ?? 4) . '" maxlength="4096" autocomplete="new-password" required><label class="check-row"><input type="checkbox" name="global_password_ack" value="1" required> <span>Razumem da se menja prijava ovog naloga u svim organizacijama.</span></label><button class="inline secondary" type="submit">Sačuvaj novu lozinku</button></form></details>';
            }
            $rows .= '<tr><td><strong data-i18n-raw>' . Html::escape((string) $user['full_name']) . '</strong><div class="muted" data-i18n-raw>' . Html::escape((string) $user['email']) . '</div>' . $permissionForm . $passwordForm . '</td><td>' . $status . '</td><td>' . $editForm . '</td><td>' . Html::escape($allLocations ? 'Sve lokacije' : (string) ($user['location_names'] ?? '—')) . '</td></tr>';
        }

        $notice = '';
        if (isset($_GET['created'])) { $notice = '<p class="notice">Članstvo je kreirano.</p>'; }
        if (isset($_GET['updated'])) { $notice = '<p class="notice">Izmene su sačuvane.</p>'; }
        if (isset($_GET['permissions_updated'])) { $notice = '<p class="notice">Finansijske privilegije su ažurirane.</p>'; }
        if (isset($_GET['password_policy_updated'])) { $notice = '<p class="notice">Pravila lozinki su sačuvana.</p>'; }
        if (isset($_GET['password_updated'])) { $notice = '<p class="notice">Lozinka je promenjena. Korisnik koristi novu lozinku pri prijavi u sve organizacije.</p>'; }
        if (isset($_GET['default_language_updated'])) { $notice = '<p class="notice">Podrazumevani jezik organizacije je sačuvan.</p>'; }
        if (isset($_GET['error'])) { $notice = '<p class="error">' . Html::escape(ErrorPresenter::messageForCode((string) $_GET['error'])) . '</p>'; }
        $minimumPasswordLength = (int) ($policy['minimum_length'] ?? 4);
        $complexityText = [];
        foreach ([['require_uppercase', Translator::instance()->translate('admin.password.uppercase')], ['require_lowercase', Translator::instance()->translate('admin.password.lowercase')], ['require_number', Translator::instance()->translate('admin.password.number')], ['require_symbol', Translator::instance()->translate('admin.password.symbol')]] as [$key, $label]) {
            if ((int) ($policy[$key] ?? 0) === 1) { $complexityText[] = $label; }
        }
        $passwordHint = Translator::instance()->translate('admin.password.hint_min') . ' ' . $minimumPasswordLength . ' ' . Translator::instance()->translate('admin.password.hint_characters') . ($complexityText ? ' ' . Translator::instance()->translate('admin.password.hint_and') . ' ' . implode(', ', $complexityText) : '') . '. ' . Translator::instance()->translate('admin.password.hint_existing');
        $createForm = '<section class="panel admin-create"><h2>Dodaj korisnika</h2><p class="muted">Ako email već postoji u PROCURA sistemu, dodaće se članstvo u ovu organizaciju. Postojeći globalni nalog i pristup drugim organizacijama se ne menjaju.</p><form method="post" action="/admin/users/create"><input type="hidden" name="_csrf" value="' . Html::escape(Csrf::token()) . '"><div class="grid"><div class="field"><label for="admin-name">Ime i prezime</label><input id="admin-name" name="full_name" maxlength="190" required></div><div class="field"><label for="admin-email">Email</label><input id="admin-email" name="email" type="email" maxlength="190" required></div><div class="field"><label for="admin-password">Početna lozinka (samo za novi nalog)</label><input id="admin-password" name="initial_password" type="password" minlength="' . $minimumPasswordLength . '" autocomplete="new-password"><small>' . Html::escape($passwordHint) . '</small></div><div class="field"><label for="admin-role">Uloga</label><select id="admin-role" name="role_code" required>' . $roleOptions . '</select></div></div><div class="field"><label class="check-row"><input type="checkbox" name="all_locations_access" value="1"> <span>Pristup svim lokacijama (podrazumevano za Nabavku)</span></label><p class="muted">Lokacije (ako nije uključen pristup svim lokacijama):</p><div class="location-checks">' . $locationChecks . '</div></div><button type="submit">Kreiraj članstvo</button></form></section>';
        $content = '<div class="toolbar"><div><h2>Administracija korisnika</h2><p>Organizacija: <strong data-i18n-raw>' . Html::escape((string) $_SESSION['organization_name']) . '</strong></p></div><div><a href="/app">Kontrolna tabla</a></div></div>' . $notice . $createForm .
            $defaultLanguageForm . $policyForm . '<section class="panel admin-members"><h2>Članovi organizacije (' . count($users) . ')</h2><table><thead><tr><th>Korisnik</th><th>Status</th><th>Uloga i dodela lokacija</th><th>Trenutne lokacije</th></tr></thead><tbody>' . ($rows ?: '<tr><td colspan="4">Nema članova organizacije.</td></tr>') . '</tbody></table></section>';
        renderPage(Translator::instance()->translate('admin.title'), translateUiMarkup($content), true);
    }
}

// Super-admin-only cleanup of test operational procurement documents.
if (in_array($path, ['/admin/data-cleanup'], true)) {
    if (!isset($_SESSION['user_id'], $_SESSION['membership_id'], $_SESSION['organization_id'])) {
        redirectTo('/login');
    }

    $memberships = (new AuthService())->activeMembershipsForUser((string) $_SESSION['user_id']);
    $activeMembership = null;
    foreach ($memberships as $membership) {
        if (hash_equals((string) $membership['membership_id'], (string) $_SESSION['membership_id'])
            && hash_equals((string) $membership['organization_id'], (string) $_SESSION['organization_id'])) {
            $activeMembership = $membership;
            break;
        }
    }
    if ($activeMembership === null) {
        Session::destroy();
        redirectTo('/login');
    }

    $membershipId = (string) $activeMembership['membership_id'];
    $organizationId = (string) $activeMembership['organization_id'];
    $cleanup = new \\Procura\\Admin\\OperationalDataCleanupService();

    if (!\\Procura\\Admin\\OperationalDataCleanupService::canManage($membershipId, $organizationId)) {
        http_response_code(403);
        renderPage('Čišćenje operativnih podataka', '<p class="error">Ovoj funkciji može pristupiti samo administrator organizacije.</p>');
    }

    if ($method === 'POST') {
        if (!Csrf::verify($_POST['_csrf'] ?? null)) {
            http_response_code(419);
            renderPage('Čišćenje operativnih podataka', '<p class="error">Forma je istekla. Osvežite stranicu i pokušajte ponovo.</p>');
        }
        try {
            $deletedCounts = $cleanup->purge(
                $membershipId,
                $organizationId,
                (string) ($_POST['confirmation'] ?? '')
            );
            redirectTo('/admin/data-cleanup?cleaned=1');
        } catch (Throwable $exception) {
            http_response_code(400);
            $counts = $cleanup->preview($membershipId, $organizationId);
            $error = '<p class="error">Brisanje nije izvršeno. ' . Html::escape(ErrorPresenter::messageForCode(ErrorPresenter::code($exception))) . '</p>';
        }
    }

    $counts = $cleanup->preview($membershipId, $organizationId);
    $labels = [
        'requisitions' => 'Trebovanja',
        'requisition_items' => 'Stavke trebovanja',
        'requisition_status_history' => 'Istorija statusa trebovanja',
        'requisition_quantity_adjustments' => 'Odobrena uvećanja količina',
        'purchase_orders' => 'Porudžbenice',
        'purchase_order_items' => 'Stavke porudžbenica',
        'purchase_order_allocations' => 'Raspodele porudžbenica',
        'deliveries' => 'Prijemi / otpremnice',
        'delivery_items' => 'Stavke prijema',
        'delivery_allocations' => 'Raspodele prijema',
    ];
    $rows = '';
    $total = 0;
    foreach ($labels as $key => $label) {
        $count = (int) ($counts[$key] ?? 0);
        $total += $count;
        $rows .= '<tr><td>' . Html::escape($label) . '</td><td>' . $count . '</td></tr>';
    }
    $notice = isset($_GET['cleaned'])
        ? '<p class="notice">Operativni nabavni podaci su obrisani. Katalog, kategorije, dobavljači i audit istorija su sačuvani.</p>'
        : '';
    $error = $error ?? '';
    $content = '<div class="toolbar"><div><h2>Čišćenje operativnih podataka</h2><p>Organizacija: <strong data-i18n-raw>' .
        Html::escape((string) $_SESSION['organization_name']) . '</strong></p></div><div><a href="/app">Kontrolna tabla</a></div></div>' .
        $notice . $error .
        '<section class="panel"><h2>Pregled podataka za brisanje</h2><p>Biće trajno uklonjena sva trebovanja, porudžbenice, prijemi/otpremnice i njihove povezane stavke, raspodele i istorija statusa u ovoj organizaciji.</p>' .
        '<table><thead><tr><th>Vrsta zapisa</th><th>Broj</th></tr></thead><tbody>' . $rows .
        '<tr><th>Ukupno zapisa</th><th>' . $total . '</th></tr></tbody></table></section>' .
        '<section class="panel"><h2>Trajno brisanje</h2><p class="error"><strong>Upozorenje:</strong> Ova radnja se ne može opozvati. Preporučeno je da pre toga postoji svež i proverен backup baze.</p>' .
        '<p>Neće biti obrisani: proizvodi, slike proizvoda, kategorije, dobavljači, veze proizvoda i dobavljača, korisnici, lokacije, podešavanja i audit istorija.</p>' .
        '<form method="post" action="/admin/data-cleanup"><input type="hidden" name="_csrf" value="' . Html::escape(Csrf::token()) . '">' .
        '<div class="field"><label for="cleanup-confirmation">Za potvrdu unesite tačno: <strong>OBRISI NABAVNE PODATKE</strong></label>' .
        '<input id="cleanup-confirmation" name="confirmation" autocomplete="off" required pattern="OBRISI NABAVNE PODATKE" title="Unesite tačno OBRISI NABAVNE PODATKE"></div>' .
        '<button class="danger" type="submit"' . ($total === 0 ? ' disabled' : '') . '>Trajno obriši sve operativne nabavne podatke</button></form></section>';
    renderPage('Čišćenje operativnih podataka', $content, true);
}

if ($path === '/app' && $method === 'GET') {
    if (!isset($_SESSION['user_id'], $_SESSION['membership_id'], $_SESSION['organization_id'])) {
        redirectTo('/login');
    }

    // Revalidate the active user, membership and organization on every
    // protected request. Session values alone are not proof of authorization.
    $memberships = (new AuthService())->activeMembershipsForUser((string) $_SESSION['user_id']);
    if (!$memberships) {
        Session::destroy();
        redirectTo('/login');
    }

    $activeMembership = null;
    foreach ($memberships as $membership) {
        if (
            hash_equals((string) $membership['membership_id'], (string) $_SESSION['membership_id'])
            && hash_equals((string) $membership['organization_id'], (string) $_SESSION['organization_id'])
        ) {
            $activeMembership = $membership;
            break;
        }
    }

    if ($activeMembership === null) {
        unset($_SESSION['membership_id'], $_SESSION['organization_id'], $_SESSION['organization_name']);
        $_SESSION['memberships'] = $memberships;
        redirectTo('/select-organization');
    }

    $_SESSION['organization_name'] = $activeMembership['organization_name'];
    $_SESSION['memberships'] = $memberships;

    $name = Html::escape((string) ($_SESSION['user_name'] ?? Translator::instance()->translate('dashboard.user_fallback')));
    $organization = Html::escape((string) ($_SESSION['organization_name'] ?? Translator::instance()->translate('common.organization')));
    $menuItems = [
        ['purchase_order.manage', '/procurement', Translator::instance()->translate('dashboard.menu.procurement'), Translator::instance()->translate('dashboard.menu.procurement_desc')],
        ['purchase_order.manage', '/purchase-orders', Translator::instance()->translate('dashboard.menu.orders'), Translator::instance()->translate('dashboard.menu.orders_desc')],
        ['delivery.receive', '/deliveries', Translator::instance()->translate('dashboard.menu.receiving'), Translator::instance()->translate('dashboard.menu.receiving_desc')],
        ['requisition.create', '/requisitions', Translator::instance()->translate('dashboard.menu.requisitions'), Translator::instance()->translate('dashboard.menu.requisitions_desc')],
        ['requisition.view_own', '/requisitions', Translator::instance()->translate('dashboard.menu.requisitions'), Translator::instance()->translate('dashboard.menu.requisitions_own_desc')],
        ['requisition.view_location', '/requisitions', Translator::instance()->translate('dashboard.menu.requisitions'), Translator::instance()->translate('dashboard.menu.requisitions_location_desc')],
        ['catalog.view', '/catalog', Translator::instance()->translate('dashboard.menu.products'), Translator::instance()->translate('dashboard.menu.products_desc')],
        ['catalog.view', '/categories', Translator::instance()->translate('dashboard.menu.categories'), Translator::instance()->translate('dashboard.menu.categories_desc')],
        ['supplier.view', '/suppliers', Translator::instance()->translate('dashboard.menu.suppliers'), Translator::instance()->translate('dashboard.menu.suppliers_desc')],
        ['catalog.manage', '/catalog-import', Translator::instance()->translate('dashboard.menu.import'), Translator::instance()->translate('dashboard.menu.import_desc')],
        ['users.manage', '/admin', Translator::instance()->translate('dashboard.menu.admin'), Translator::instance()->translate('dashboard.menu.admin_desc')],
    ];
    $seenMenus = [];
    $menuHtml = '';
    foreach ($menuItems as [$permission, $url, $label, $description]) {
        if (!Authorization::allows((string) $_SESSION['membership_id'], (string) $_SESSION['organization_id'], $permission)) {
            continue;
        }
        if (isset($seenMenus[$url])) { continue; }
        $seenMenus[$url] = true;
        $menuHtml .= '<a class="module-card" href="' . Html::escape($url) . '"><strong>' . Html::escape($label) . '</strong><span class="muted">' . Html::escape($description) . '</span></a>';
    }
    if (\\Procura\\Admin\\OperationalDataCleanupService::canManage(
        (string) $_SESSION['membership_id'],
        (string) $_SESSION['organization_id']
    )) {
        $menuHtml .= '<a class="module-card" href="/admin/data-cleanup"><strong>Čišćenje operativnih podataka</strong><span class="muted">Uklanjanje testnih trebovanja, porudžbenica i prijema</span></a>';
    }

    $languageOptions = '<option value="">Automatski (organizacija / sistem)</option>';
    foreach (Translator::supportedLocales() as $localeOption) {
        $selectedLanguage = (string) ($activeMembership['user_language'] ?? '') === $localeOption ? ' selected' : '';
        $languageLabel = $localeOption === 'sr' ? 'Srpski' : 'English';
        $languageOptions .= '<option value="' . Html::escape($localeOption) . '"' . $selectedLanguage . '>' . $languageLabel . '</option>';
    }
    $languageForm = '<form method="post" action="/settings/language" class="toolbar"><input type="hidden" name="_csrf" value="' . Html::escape(Csrf::token()) . '"><label for="user-language">Jezik</label><select id="user-language" name="language_preference">' . $languageOptions . '</select><button class="inline secondary" type="submit">Sačuvaj jezik</button></form>';
    $languageNotice = isset($_GET['language_updated']) ? '<p class="notice">Podešavanje jezika je sačuvano.</p>' : '';
    $dashboard = '<div class="toolbar"><div><h2>Dobro došli, <span data-i18n-raw>' . $name . '</span></h2><p>Organizacija: <strong data-i18n-raw>' . $organization . '</strong></p></div><form method="post" action="/logout"><input type="hidden" name="_csrf" value="' . Html::escape(Csrf::token()) . '"><button class="inline secondary" type="submit">Odjavi se</button></form></div>' . $languageNotice . $languageForm .
        '<section class="module-grid">' . ($menuHtml !== '' ? $menuHtml : '<section class="panel"><p>Vašem nalogu trenutno nisu dodeljene dostupne funkcije.</p></section>') . '</section><div class="muted">PROCURA · Be Well pilot</div>';
    renderPage(Translator::instance()->translate('common.dashboard'), translateUiMarkup($dashboard), true);
}

if ($path === '/' && $method === 'GET') {
    redirectTo(isset($_SESSION['user_id']) ? '/app' : '/login');
}

http_response_code(404);
    renderPage(Translator::instance()->translate('common.error.not_found'), '<p>' . Html::escape(Translator::instance()->translate('common.error.not_found')) . '</p>');

