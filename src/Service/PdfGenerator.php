<?php
/**
 * Quince
 *
 * @author    Quince Project <quinceproject@proton.me>
 * @copyright Since 2026 Marcin Gajewski
 * @license   https://www.gnu.org/licenses/old-licenses/gpl-2.0.html GNU General Public License v2.0 only
 */

declare(strict_types=1);

namespace Quince\Offers\Service;

if (!defined('_PS_VERSION_')) {
    exit;
}

use Configuration;
use Context;
use Product;
use Quince\Offers\Settings\OfferSettings;
use Quince\Offers\Settings\OfferStore;
use Quince\Offers\Settings\PartnerLogos;

/**
 * Złożenie pliku PDF z ofertą.
 *
 * Dokument jest arkuszem produktu, a nie fakturą: zdjęcie, opis, specyfikacja
 * i cena mają wystarczyć osobie, która nigdy nie była w sklepie, żeby podjąć
 * decyzję i pokazać ją przełożonemu.
 *
 * Ceny bierzemy z zapisanych pozycji oferty, a treść opisową z katalogu.
 * To nie jest niespójność: cena ma być ta z dnia wystawienia, bo dokument jest
 * wiążący, a opis i zdjęcie mają być aktualne, bo plik bywa składany ponownie
 * po miesiącach i nikt nie chce wtedy oglądać zdjęcia sprzed dwóch wersji.
 *
 * Biblioteka wczytuje się dopiero w chwili składania pliku. mPDF ciągnie za
 * sobą kilkadziesiąt klas i własny autoloader; wczytany przy każdym żądaniu
 * sklepu byłby kosztem płaconym za coś, czego klient używa raz na kilkaset
 * odsłon.
 *
 * Plik ląduje w `var/` sklepu, czyli poza katalogiem serwowanym przez serwer
 * (PrestaShop zamyka go własnym `.htaccess`). Do klienta wychodzi wyłącznie
 * przez kontroler, który sprawdza klucz.
 */
final class PdfGenerator
{
    /** Barwa napisów dokumentu. Ciemna, ale nie czarna: czerń na papierze brudzi. */
    private const INK = '#1a1a1a';

    public function __construct(
        private readonly OfferSettings $settings,
        private readonly PartnerLogos $logos = new PartnerLogos()
    ) {
    }

    /**
     * @param array<string,mixed> $oferta
     *
     * @return string nazwa pliku albo pusty napis, gdy złożenie się nie udało
     */
    public function build(array $oferta): string
    {
        $katalog = self::directory();

        if (!is_dir($katalog) && !@mkdir($katalog, 0755, true)) {
            return '';
        }

        require_once __DIR__ . '/../../libs/autoload.php';

        // Kody QR są osobnym pakietem mPDF-a, doinstalowanym obok. Rejestrujemy
        // go własnym autoloaderem, zamiast dopisywać do map wygenerowanych przez
        // Composera: te pliki nadpisuje każda kolejna instalacja zależności,
        // a ta jedna linia zostaje.
        spl_autoload_register(static function (string $klasa): void {
            $przedrostek = 'Mpdf\\QrCode\\';

            if (!str_starts_with($klasa, $przedrostek)) {
                return;
            }

            $plik = __DIR__ . '/../../libs/mpdf/qrcode/src/'
                . str_replace('\\', '/', substr($klasa, strlen($przedrostek))) . '.php';

            if (is_file($plik)) {
                require_once $plik;
            }
        });

        // Pełny klucz oferty (128 bitów) w nazwie: numery ofert idą po kolei,
        // a katalog w `var/` chroni tylko konfiguracja serwera (OpenLiteSpeed
        // pomija `Deny` z `.htaccess`). Do pobrania sklep, panel i API podają
        // czytelną nazwę z numeru, więc tej nikt nie widzi.
        $nazwa = 'quote-' . preg_replace('/[^0-9a-zA-Z]+/', '-', (string) $oferta['number']) . '-'
            . preg_replace('/[^0-9a-f]/', '', (string) $oferta['pdf_token']) . '.pdf';

        try {
            $pdf = new \Mpdf\Mpdf([
                'mode' => 'utf-8',
                'format' => 'A4',
                'margin_left' => 15,
                'margin_right' => 15,
                'margin_top' => 14,
                'margin_bottom' => 18,
                'margin_footer' => 8,
                // Katalog roboczy w `var/`, bo katalog biblioteki bywa tylko
                // do odczytu, a mPDF pisze tam pliki tymczasowe czcionek.
                'tempDir' => $katalog . 'tmp',
                'default_font' => 'dejavusanscondensed',
                // Opis produktu idzie do PDF jako HTML: bez `http(s)` obrazek z opisu
                // nie wyśle serwera sklepu pod dowolny adres. Logo i zdjęcia bierzemy
                // z dysku, więc ich to nie dotyczy.
                'whitelistStreamWrappers' => ['file'],
            ]);

            $pdf->SetTitle((string) $oferta['number']);
            $pdf->SetHTMLFooter($this->footer($oferta));
            $pdf->WriteHTML($this->html($oferta));
            $pdf->Output($katalog . $nazwa, \Mpdf\Output\Destination::FILE);
        } catch (\Throwable $blad) {
            \PrestaShopLogger::addLog('Quince Offers: ' . $blad->getMessage(), 3);

            return '';
        }

        return $nazwa;
    }

    /** Katalog z gotowymi plikami, poza katalogiem serwowanym przez serwer. */
    public static function directory(): string
    {
        return _PS_ROOT_DIR_ . '/var/' . OfferStore::PDF_SUBDIR . '/';
    }

    /**
     * Cały dokument.
     *
     * @param array<string,mixed> $oferta
     */
    private function html(array $oferta): string
    {
        $partner = (bool) ($oferta['domain_email'] ?? 0);
        $marka = $this->brandColour();

        $czesci = [$this->styles(), $this->header($oferta, $partner)];

        foreach (array_values($oferta['items'] ?? []) as $numer => $pozycja) {
            if ($numer > 0) {
                $czesci[] = '<hr class="sep">';
            }

            $czesci[] = $this->productSection($oferta, $pozycja, $partner, $marka);
        }

        // Kontakt raz, na końcu oferty, a nie pod każdym produktem: przy
        // ofercie zbiorczej ta sama osoba powtarzała się przy każdej pozycji.
        // Przy ofercie dla partnera odpada, jak dotąd.
        if (!$partner) {
            $czesci[] = $this->contactBlock($oferta);
        }

        $czesci[] = '<hr class="sep">';
        $czesci[] = $this->closing($oferta, $partner);

        return implode('', $czesci);
    }

    private function styles(): string
    {
        return '<style>'
            . 'body{font-family:dejavusanscondensed;font-size:9pt;color:' . self::INK . ';line-height:1.6}'
            . '.sep{border:none;border-top:0.2mm solid #e5e7eb;margin:9mm 0}'
            . '.meta{font-size:9pt;color:#6b7280;line-height:1.9}'
            . '.tiny{font-size:7.5pt;color:#9ca3af;line-height:1.8}'
            . '.band{background:#f7f7f8;padding:3mm 4mm;font-size:11pt;font-weight:bold;margin:9mm 0 3mm}'
            . '.spec{width:100%;border-collapse:collapse;margin:2mm 0}'
            . '.spec th{width:40%;text-align:left;padding:2mm 3mm;font-size:8.5pt;font-weight:600;'
            . 'color:#374151;background:#f9fafb;border-bottom:0.2mm solid #e5e7eb}'
            . '.spec td{padding:2mm 3mm;font-size:8.5pt;border-bottom:0.2mm solid #f3f4f6}'
            . '.combo{width:100%;border-collapse:collapse;margin:2mm 0}'
            . '.combo th{padding:2mm 3mm;font-size:8.5pt;font-weight:bold;color:#374151;'
            . 'background:#f9fafb;border-bottom:0.2mm solid #e5e7eb;text-align:left}'
            . '.combo td{padding:2mm 3mm;font-size:8.5pt;border-bottom:0.2mm solid #f3f4f6}'
            . '.desc{font-size:9pt;line-height:1.7;color:#374151}'
            . '.desc table{width:100%;border-collapse:collapse;margin:3mm 0}'
            . '.desc th,.desc td{padding:2mm 3mm;border:0.2mm solid #e5e7eb;font-size:8.5pt}'
            . '.card{border:0.2mm solid #e5e7eb}'
            . '</style>';
    }

    /**
     * Nagłówek: znak firmowy z lewej, numer i daty z prawej.
     *
     * Przy ofercie dla partnera znakiem jest jego logotyp, przy zwykłej
     * logotyp sklepu.
     *
     * @param array<string,mixed> $oferta
     */
    private function header(array $oferta, bool $partner): string
    {
        $idLang = (int) $oferta['id_lang'];
        $naglowek = $this->settings->text('PDF_HEADER', $idLang);

        if ($naglowek === '') {
            $naglowek = $this->t('Quote', $idLang);
        }

        return '<table width="100%"><tr>'
            . '<td width="50%" valign="middle">' . $this->logo($oferta, $partner) . '</td>'
            . '<td width="50%" valign="top" align="right">'
            . '<div style="font-size:16pt;font-weight:bold">' . $this->e($naglowek) . '</div>'
            . '<div class="meta" style="margin-top:3mm">'
            . $this->t('No.', $idLang) . ': <b style="color:' . self::INK . '">'
            . $this->e((string) $oferta['number']) . '</b><br>'
            . $this->t('Issued', $idLang) . ': ' . $this->date((string) $oferta['date_add']) . '<br>'
            . $this->t('Valid until', $idLang) . ': <b style="color:' . self::INK . '">'
            . $this->date((string) $oferta['valid_until']) . '</b>'
            . '</div></td></tr></table>'
            . '<hr class="sep">';
    }

    /**
     * Jeden produkt: zdjęcie, opis, cena, specyfikacja, warianty i kontakt.
     *
     * @param array<string,mixed> $oferta
     * @param array<string,mixed> $pozycja
     */
    private function productSection(array $oferta, array $pozycja, bool $partner, string $marka): string
    {
        $idLang = (int) $oferta['id_lang'];
        $dane = $this->productData((int) $pozycja['id_product'], $idLang, (int) $oferta['id_shop']);

        $kody = array_filter([
            $dane['manufacturer'],
            $dane['reference'] === '' ? '' : 'SKU: ' . $dane['reference'],
            $dane['ean'] === '' ? '' : 'EAN: ' . $dane['ean'],
        ], static fn (string $czesc): bool => $czesc !== '');

        $prawa = '<table width="100%">'
            . '<tr><td style="padding-bottom:4mm;font-size:14pt;font-weight:bold;line-height:1.3">'
            . $this->e((string) $pozycja['name']) . '</td></tr>';

        if ($kody !== []) {
            $prawa .= '<tr><td style="padding-bottom:4mm;font-size:8pt;color:#9ca3af">'
                . $this->e(implode('   ·   ', $kody)) . '</td></tr>';
        }

        if ($dane['short'] !== '') {
            $prawa .= '<tr><td style="padding-bottom:5mm;font-size:9pt;color:#4b5563;line-height:1.7">'
                . $this->e($dane['short']) . '</td></tr>';
        }

        $ilosc = max(1, (int) $pozycja['quantity']);
        $netto = (float) $pozycja['price_net'] * $ilosc;
        $brutto = (float) $pozycja['price_gross'] * $ilosc;
        $regularnaBrutto = (float) ($pozycja['price_regular_gross'] ?? 0) * $ilosc;

        // Przekreślona cena regularna pojawia się tylko, gdy faktycznie różni
        // się od ceny z wyceny. Epsilon zamiast `!==`, bo to porównanie liczb
        // zmiennoprzecinkowych po przejściu przez DECIMAL(20,6) w bazie.
        $maRabat = ($regularnaBrutto - $brutto) > 0.000001;

        $prawa .= '<tr><td style="padding-bottom:1mm;font-size:8.5pt;color:#9ca3af">'
            . $this->money($netto, $oferta) . ' ' . $this->t('net', $idLang) . '</td></tr>';

        if ($maRabat) {
            $prawa .= '<tr><td style="padding-bottom:1mm;font-size:10pt;color:#9ca3af">'
                . '<span style="text-decoration:line-through">' . $this->money($regularnaBrutto, $oferta) . '</span>'
                . '</td></tr>';
        }

        $prawa .= '<tr><td style="padding-bottom:5mm;font-size:20pt;font-weight:bold;line-height:1.2">'
            . $this->money($brutto, $oferta)
            . ' <span style="font-size:9pt;font-weight:normal;color:#9ca3af">'
            . $this->t('gross', $idLang) . '</span></td></tr>';

        if ($ilosc > 1) {
            $prawa .= '<tr><td style="padding-bottom:5mm;font-size:8.5pt;color:#9ca3af">'
                . $this->t('Quantity', $idLang) . ': ' . $ilosc . '</td></tr>';
        }

        // Wezwanie do sklepu odpada przy ofercie dla partnera: dokument idzie
        // wtedy dalej pod jego znakiem i odnośnik do naszego sklepu byłby w nim
        // ciałem obcym.
        if (!$partner && $dane['link'] !== '') {
            $prawa .= '<tr><td>'
                . '<table><tr><td style="background-color:' . $marka . ';padding:3mm 8mm">'
                . '<a href="' . $this->e($this->utm($dane['link'], 'button', (string) $oferta['number'])) . '"'
                . ' style="color:' . self::INK . ';text-decoration:none;font-size:9pt;font-weight:bold">'
                . $this->t('See it in the shop', $idLang) . ' &rarr;</a>'
                . '</td></tr></table></td></tr>';
        }

        $prawa .= '</table>';

        $sekcja = '<table width="100%"><tr>'
            . '<td width="38%" valign="top" style="padding-right:6mm">'
            . ($dane['image'] === '' ? '' : '<img src="' . $this->e($dane['image'])
                . '" style="max-width:100%;max-height:60mm;border:0.2mm solid #e5e7eb">')
            . '</td>'
            . '<td width="62%" valign="top">' . $prawa . '</td>'
            . '</tr></table>';

        if ($dane['description'] !== '') {
            $sekcja .= '<div class="band">' . $this->t('Product description', $idLang) . '</div>'
                . '<div class="desc">' . $this->localImages($dane['description']) . '</div>';
        }

        if ($dane['features'] !== []) {
            $sekcja .= '<div class="band">' . $this->t('Technical specification', $idLang) . '</div>'
                . $this->featuresTable($dane['features']);
        }

        if ($dane['combinations'] !== []) {
            $sekcja .= '<div class="band">' . $this->t('Variants', $idLang) . '</div>'
                . $this->combinationsTable($this->variantPrices($dane['combinations'], $pozycja), $oferta);
        }

        if (!$partner && $dane['link'] !== '') {
            $sekcja .= $this->qrRow($oferta, $dane['link']);
        }

        return $sekcja;
    }

    /**
     * Kod QR pod produktem.
     *
     * Kod prowadzi do karty produktu, więc oferta wydrukowana i położona na
     * biurku dalej prowadzi do sklepu. Napis stoi w tym samym wierszu, po lewej,
     * w barwie tekstu: to polecenie dla czytelnika, a nie przypis.
     *
     * @param array<string,mixed> $oferta
     */
    private function qrRow(array $oferta, string $link): string
    {
        $idLang = (int) $oferta['id_lang'];

        return '<table width="100%" class="card" style="margin-top:6mm"><tr>'
            . '<td width="65%" valign="middle" align="left" style="padding:6mm;font-size:10pt;color:' . self::INK . '">'
            . $this->t('Scan to open the product', $idLang)
            . '</td>'
            . '<td width="35%" valign="middle" align="right" style="padding:6mm">'
            . '<barcode code="' . $this->e($this->utm($link, 'qr_code', (string) $oferta['number']))
            . '" type="QR" class="barcode" size="1.2" error="M">'
            . '</td></tr></table>';
    }

    /**
     * Kontakt na końcu oferty.
     *
     * Osobę bierzemy z modułu kontaktów, jeśli sklep go ma: zdjęcie po lewej,
     * obok imię i nazwisko, pod nim stanowisko, potem telefon i adres. Bez
     * modułu zostaje nazwa, telefon i adres sklepu.
     *
     * @param array<string,mixed> $oferta
     */
    private function contactBlock(array $oferta): string
    {
        $idLang = (int) $oferta['id_lang'];
        $osoba = $this->expert((int) ($oferta['id_contact'] ?? 0), $idLang);

        $dane = $osoba === null
            ? '<b>' . $this->e((string) Configuration::get('PS_SHOP_NAME')) . '</b><br>'
                . $this->e((string) Configuration::get('PS_SHOP_PHONE')) . '<br>'
                . $this->e((string) Configuration::get('PS_SHOP_EMAIL'))
            : '<b>' . $this->e($osoba['name']) . '</b>'
                . ($osoba['job'] === '' ? '' : '<br><span style="color:#6b7280">' . $this->e($osoba['job']) . '</span>')
                . ($osoba['phone'] === '' ? '' : '<br>' . $this->e($osoba['phone']))
                . ($osoba['email'] === '' ? '' : '<br>' . $this->e($osoba['email']));

        $zdjecie = $osoba['photo'] ?? '';

        return '<div class="band">' . $this->t('Questions? Talk to us', $idLang) . '</div>'
            . '<table width="100%" class="card"><tr>'
            . ($zdjecie === '' ? '' : '<td width="28mm" valign="middle" style="padding:6mm 0 6mm 6mm">'
                . '<img src="' . $this->e($zdjecie) . '" style="width:22mm;height:22mm">'
                . '</td>')
            . '<td valign="middle" style="padding:6mm;font-size:9pt">' . $dane . '</td>'
            . '</tr></table>';
    }

    /**
     * Zakończenie: zdanie sklepu, jego dane i klauzula.
     *
     * Dane firmy odpadają przy ofercie dla partnera: dokument idzie wtedy pod
     * jego znakiem, do jego klienta.
     *
     * @param array<string,mixed> $oferta
     */
    private function closing(array $oferta, bool $partner): string
    {
        $idLang = (int) $oferta['id_lang'];
        $stopka = $this->settings->text('PDF_FOOTER', $idLang);
        $klauzula = $this->settings->text('PDF_NOTE', $idLang);
        $out = '';

        if ($stopka !== '') {
            $out .= '<div style="font-size:8.5pt;color:#6b7280;margin-bottom:4mm">' . $this->e($stopka) . '</div>';
        }

        if (!$partner) {
            $adres = trim(implode(', ', array_filter([
                (string) Configuration::get('PS_SHOP_ADDR1'),
                (string) Configuration::get('PS_SHOP_ADDR2'),
                trim((string) Configuration::get('PS_SHOP_CODE') . ' ' . (string) Configuration::get('PS_SHOP_CITY')),
            ])));

            $czesci = array_filter([
                $adres,
                (string) Configuration::get('PS_SHOP_DETAILS'),
                (string) Configuration::get('PS_SHOP_PHONE'),
                (string) Configuration::get('PS_SHOP_EMAIL'),
            ]);

            $out .= '<div class="tiny">'
                . '<b style="color:#6b7280">' . $this->e((string) Configuration::get('PS_SHOP_NAME')) . '</b><br>'
                . $this->e(implode('  |  ', $czesci))
                . '</div>';
        }

        if ($klauzula !== '') {
            $out .= '<div class="tiny" style="margin-top:3mm;font-style:italic">' . nl2br($this->e($klauzula)) . '</div>';
        }

        return $out;
    }

    /**
     * Treść opisowa produktu z katalogu.
     *
     * @return array{image:string,manufacturer:string,reference:string,ean:string,short:string,description:string,link:string,features:array<int,array{name:string,value:string}>,combinations:array<int,array<string,mixed>>}
     */
    private function productData(int $idProduct, int $idLang, int $idShop): array
    {
        $produkt = new Product($idProduct, false, $idLang, $idShop);

        if (!$produkt->id) {
            return [
                'image' => '', 'manufacturer' => '', 'reference' => '', 'ean' => '',
                'short' => '', 'description' => '', 'link' => '', 'features' => [], 'combinations' => [],
            ];
        }

        $okladka = Product::getCover($idProduct);
        $idImage = (int) ($okladka['id_image'] ?? 0);

        // Ścieżka z dysku, a nie adres: mPDF pobierający obraz po sieci czekałby
        // na własny serwer, a przy zablokowanym ruchu wychodzącym nie dostałby nic.
        $sciezkaObrazu = $idImage > 0
            ? _PS_PRODUCT_IMG_DIR_ . implode('/', str_split((string) $idImage)) . '/' . $idImage . '.jpg'
            : '';

        $cechy = [];

        foreach ($produkt->getFrontFeatures($idLang) as $cecha) {
            $cechy[] = ['name' => (string) $cecha['name'], 'value' => (string) $cecha['value']];
        }

        return [
            'image' => is_file($sciezkaObrazu) ? $sciezkaObrazu : '',
            'manufacturer' => (string) $produkt->manufacturer_name,
            'reference' => (string) $produkt->reference,
            'ean' => (string) $produkt->ean13,
            'short' => trim(strip_tags((string) $produkt->description_short)),
            'description' => (string) $produkt->description,
            'link' => Context::getContext()->link->getProductLink($produkt),
            'features' => $cechy,
            'combinations' => $this->combinations($produkt, $idLang),
        ];
    }

    /**
     * Ceny wariantu liczone od ceny z oferty, a nie z katalogu.
     *
     * Powód techniczny: `Product::getPriceStatic` z wariantem wymaga koszyka
     * w kontekście, a plik bywa składany z panelu i z konsoli, gdzie koszyka
     * nie ma. Powód ważniejszy: dokument ma mówić o cenach z dnia wystawienia,
     * więc wariant liczymy jako cena pozycji plus wpływ wariantu.
     *
     * @param array<int,array<string,mixed>> $warianty
     * @param array<string,mixed>            $pozycja
     *
     * @return array<int,array<string,mixed>>
     */
    private function variantPrices(array $warianty, array $pozycja): array
    {
        $netto = (float) $pozycja['price_net'];
        $stawka = (float) $pozycja['tax_rate'];

        foreach ($warianty as $i => $wariant) {
            $wariantNetto = $netto + (float) $wariant['impact'];
            $warianty[$i]['net'] = $wariantNetto;
            $warianty[$i]['gross'] = $wariantNetto * (1 + $stawka / 100);
        }

        return $warianty;
    }

    /**
     * Warianty produktu z wpływem na cenę.
     *
     * @return array<int,array{name:string,reference:string,impact:float,net:float,gross:float}>
     */
    private function combinations(Product $produkt, int $idLang): array
    {
        $surowe = $produkt->getAttributeCombinations($idLang);

        if (!$surowe) {
            return [];
        }

        $zebrane = [];

        foreach ($surowe as $wiersz) {
            $id = (int) $wiersz['id_product_attribute'];

            if (!isset($zebrane[$id])) {
                $zebrane[$id] = [
                    'name' => [],
                    'reference' => (string) ($wiersz['reference'] ?? ''),
                    'impact' => (float) ($wiersz['price'] ?? 0),
                ];
            }

            $zebrane[$id]['name'][] = (string) $wiersz['attribute_name'];
        }

        $out = [];

        foreach ($zebrane as $wariant) {
            $out[] = [
                'name' => implode(' / ', $wariant['name']),
                'reference' => $wariant['reference'],
                'impact' => $wariant['impact'],
                'net' => 0.0,
                'gross' => 0.0,
            ];
        }

        return $out;
    }

    /**
     * Osoba do kontaktu: ekspert zapisany przy ofercie (`OfferExpert`), ta
     * sama co w mailu.
     *
     * @return array{name:string,job:string,phone:string,email:string}|null
     */
    private function expert(int $idContactOferty, int $idLang): ?array
    {
        $osoba = (new OfferExpert())->person($idContactOferty, $idLang);

        if ($osoba === null) {
            return null;
        }

        $idContact = (int) ($osoba['id_contact'] ?? 0);

        // Stanowisko przychodzi po językach (`job_titles`). Wcześniej
        // czytaliśmy nieistniejące `job_title` i `phone`, więc PDF
        // pokazywał samo imię i adres, choć dane były wpisane.
        return [
            'name' => (string) ($osoba['name'] ?? ''),
            'job' => (string) ($osoba['job_titles'][$idLang] ?? ''),
            'phone' => $this->expertPhone($idContact),
            'email' => (string) ($osoba['email'] ?? ''),
            'photo' => $this->expertPhoto((string) ($osoba['photo'] ?? '')),
        ];
    }

    /**
     * Telefon osoby: pole dodatkowe encji kontaktu, które dokłada moduł
     * kontaktów (ta sama kolumna, którą czyta `People::card()`). Starsza wersja
     * modułu może tej kolumny nie mieć, wtedy telefonu po prostu nie ma.
     */
    private function expertPhone(int $idContact): string
    {
        if ($idContact <= 0) {
            return '';
        }

        try {
            $telefon = \Db::getInstance()->getValue(
                'SELECT `quince_contacts_phone` FROM `' . _DB_PREFIX_ . 'contact_extra`'
                . ' WHERE id_contact = ' . $idContact
            );
        } catch (\Throwable $e) {
            return '';
        }

        return is_string($telefon) ? trim($telefon) : '';
    }

    /**
     * Zdjęcie osoby jako ścieżka z dysku: mPDF nie pobiera obrazów po sieci.
     * Tylko formaty, które mPDF czyta; nazwa pliku bez katalogów, żeby z bazy
     * nie dało się wskazać pliku spoza katalogu zdjęć.
     */
    private function expertPhoto(string $plik): string
    {
        $plik = basename($plik);

        if ($plik === '' || !preg_match('/\.(jpe?g|png|webp)$/i', $plik)) {
            return '';
        }

        $sciezka = _PS_IMG_DIR_ . 'quince/contacts/' . $plik;

        return is_file($sciezka) ? $sciezka : '';
    }

    /** @param array<int,array{name:string,value:string}> $cechy */
    private function featuresTable(array $cechy): string
    {
        $wiersze = '';

        foreach ($cechy as $cecha) {
            $wiersze .= '<tr><th>' . $this->e($cecha['name']) . '</th>'
                . '<td>' . $this->e($cecha['value']) . '</td></tr>';
        }

        return '<table class="spec">' . $wiersze . '</table>';
    }

    /**
     * @param array<int,array<string,mixed>> $warianty
     * @param array<string,mixed>            $oferta
     */
    private function combinationsTable(array $warianty, array $oferta): string
    {
        $idLang = (int) $oferta['id_lang'];

        $wiersze = '<tr><th>' . $this->t('Variant', $idLang) . '</th>'
            . '<th>' . $this->t('Reference', $idLang) . '</th>'
            . '<th>' . $this->t('Price change', $idLang) . '</th>'
            . '<th>' . $this->t('Net', $idLang) . '</th>'
            . '<th>' . $this->t('Gross', $idLang) . '</th></tr>';

        foreach ($warianty as $wariant) {
            $wplyw = (float) $wariant['impact'];
            $opisWplywu = $wplyw > 0
                ? '+' . $this->money($wplyw, $oferta)
                : ($wplyw < 0 ? $this->money($wplyw, $oferta) : '-');

            $wiersze .= '<tr>'
                . '<td>' . $this->e((string) $wariant['name']) . '</td>'
                . '<td>' . $this->e((string) $wariant['reference']) . '</td>'
                . '<td>' . $opisWplywu . '</td>'
                . '<td>' . $this->money((float) $wariant['net'], $oferta) . '</td>'
                . '<td>' . $this->money((float) $wariant['gross'], $oferta) . '</td>'
                . '</tr>';
        }

        return '<table class="combo">' . $wiersze . '</table>';
    }

    /** @param array<string,mixed> $oferta */
    private function footer(array $oferta): string
    {
        return '<div style="font-size:7.5pt;color:#888;border-top:0.2mm solid #ddd;padding-top:1.5mm">'
            . '<table width="100%"><tr>'
            . '<td>' . $this->e((string) $oferta['number']) . '</td>'
            . '<td align="right">{PAGENO}/{nbpg}</td>'
            . '</tr></table></div>';
    }

    /**
     * Znak firmowy nagłówka.
     *
     * @param array<string,mixed> $oferta
     */
    private function logo(array $oferta, bool $partner): string
    {
        $sciezka = $partner ? $this->logos->fileFor((string) $oferta['email']) : '';

        if ($sciezka === '') {
            $sklepowe = _PS_IMG_DIR_ . (string) Configuration::get('PS_LOGO');
            $sciezka = is_file($sklepowe) ? $sklepowe : '';
        }

        return $sciezka === ''
            ? '<div style="font-size:13pt;font-weight:bold">'
                . $this->e((string) Configuration::get('PS_SHOP_NAME')) . '</div>'
            : '<img src="' . $this->e($sciezka) . '" style="max-height:16mm;max-width:60mm">';
    }

    /**
     * Obrazki z opisu produktu leżące w tym sklepie: adres zamieniony na plik na dysku.
     *
     * mPDF nie pobiera niczego przez `http(s)` (`whitelistStreamWrappers`), więc bez
     * tego zdjęcia wstawione w opis zniknęłyby z oferty. Obce adresy zostają
     * bez zmian, a mPDF je pomija.
     */
    private function localImages(string $html): string
    {
        $hosty = array_values(array_filter(array_map('strtolower', [
            (string) \Tools::getShopDomain(false),
            (string) \Tools::getShopDomainSsl(false),
        ])));
        $baza = (string) (Context::getContext()->shop->physical_uri ?? '');
        $korzen = realpath(_PS_ROOT_DIR_);

        if ($korzen === false) {
            return $html;
        }

        // Błąd wyrażenia (null) nie może skasować opisu: wtedy zostaje oryginał.
        return preg_replace_callback(
            '#(<img\b[^>]*?\bsrc\s*=\s*)(["\'])(.*?)\2#is',
            function (array $m) use ($hosty, $baza, $korzen): string {
                $adres = html_entity_decode($m[3], ENT_QUOTES, 'UTF-8');
                $czesci = parse_url($adres);

                if ($czesci === false || empty($czesci['path'])) {
                    return $m[0];
                }

                if (isset($czesci['host'])) {
                    $schemat = strtolower($czesci['scheme'] ?? 'https');

                    if (!in_array($schemat, ['http', 'https'], true) || !in_array(strtolower($czesci['host']), $hosty, true)) {
                        return $m[0];
                    }
                } elseif (isset($czesci['scheme']) || !str_starts_with($adres, '/')) {
                    return $m[0];
                }

                $sciezka = rawurldecode((string) $czesci['path']);

                if ($baza !== '' && str_starts_with($sciezka, $baza)) {
                    $sciezka = substr($sciezka, strlen($baza));
                }

                // Tylko plik obrazka wewnątrz katalogu sklepu.
                $plik = realpath($korzen . '/' . ltrim($sciezka, '/'));

                if ($plik === false || !str_starts_with($plik, $korzen . DIRECTORY_SEPARATOR)
                    || !preg_match('/\.(jpe?g|png|gif|webp)$/i', $plik) || !is_file($plik)) {
                    return $m[0];
                }

                return $m[1] . $m[2] . $this->e($plik) . $m[2];
            },
            $html
        ) ?? $html;
    }

    /**
     * Odnośnik z oznaczeniem źródła.
     *
     * Bez tego wejście z oferty ginie w statystykach jako ruch bezpośredni
     * i nie widać, czy dokument w ogóle działa.
     */
    private function utm(string $adres, string $medium, string $numer): string
    {
        return $adres . (str_contains($adres, '?') ? '&' : '?') . http_build_query([
            'utm_source' => 'quote_pdf',
            'utm_medium' => $medium,
            'utm_campaign' => 'product_offer',
            'utm_content' => $numer,
        ]);
    }

    /**
     * Barwa marki z palety silnika.
     *
     * Silnik trzyma ją jako kod barwy w konfiguracji, więc dokument zmienia się
     * razem ze sklepem, a nie zostaje przy barwie wpisanej w dniu instalacji.
     */
    private function brandColour(): string
    {
        $marka = (string) Configuration::get('QUINCE_PRIMARY');

        return preg_match('/^#[0-9a-fA-F]{6}$/', $marka) === 1 ? $marka : '#ffcb04';
    }

    /** @param array<string,mixed> $oferta */
    private function money(float $kwota, array $oferta): string
    {
        $waluta = new \Currency((int) $oferta['id_currency']);
        $locale = Context::getContext()->getCurrentLocale();

        if ($locale !== null && $waluta->iso_code) {
            return $locale->formatPrice($kwota, (string) $waluta->iso_code);
        }

        // Bez ustawień regionalnych (składanie z konsoli albo z zadania w tle)
        // zostaje sam zapis liczby, więc dokładamy kod waluty. Kwota bez waluty
        // w ofercie handlowej jest gorsza niż brzydka.
        return number_format($kwota, 2, ',', ' ')
            . ($waluta->iso_code ? ' ' . $waluta->iso_code : '');
    }

    private function date(string $data): string
    {
        return date('d.m.Y', strtotime($data) ?: time());
    }

    /**
     * Napis dokumentu w języku KLIENTA, nie panelu.
     *
     * Oferta wychodzi do kupującego, więc język bierzemy z niej samej. Napisy
     * z panelu jechałyby po polsku do niemieckiego klienta tylko dlatego, że
     * po polsku pracuje sprzedawca.
     *
     * Tłumacz bieżącego żądania ma wczytane tłumaczenia modułów tylko dla
     * języka tego żądania. Poproszony o inny język oddaje napis źródłowy, więc
     * PDF wychodził po angielsku. `getTranslatorFromLocale()` wczytuje komplet
     * dla wskazanego języka (rdzeń używa go do maili do klienta). Jeden tłumacz
     * na język, na czas składania pliku.
     */
    private function t(string $napis, int $idLang): string
    {
        $locale = (string) (\Language::getLocaleById($idLang) ?: '');

        if ($locale === '') {
            return Context::getContext()->getTranslator()->trans($napis, [], 'Modules.Quinceoffers.Pdf');
        }

        if (!isset($this->tlumacze[$locale])) {
            $this->tlumacze[$locale] = Context::getContext()->getTranslatorFromLocale($locale);
        }

        return $this->tlumacze[$locale]->trans($napis, [], 'Modules.Quinceoffers.Pdf', $locale);
    }

    /** @var array<string,\Symfony\Contracts\Translation\TranslatorInterface> tłumacze po języku */
    private array $tlumacze = [];

    private function e(string $tekst): string
    {
        return htmlspecialchars($tekst, ENT_QUOTES, 'UTF-8');
    }
}
