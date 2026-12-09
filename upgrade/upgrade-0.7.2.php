<?php
/**
 * Quince
 *
 * @author    Quince Project <quinceproject@proton.me>
 * @copyright Since 2026 Marcin Gajewski
 * @license   https://www.gnu.org/licenses/old-licenses/gpl-2.0.html GNU General Public License v2.0 only
 */

declare(strict_types=1);

if (!defined('_PS_VERSION_')) {
    exit;
}

/**
 * 0.7.2: pełny klucz oferty w nazwach zapisanych PDF-ów.
 *
 * Nowe pliki dostają go przy tworzeniu (PdfGenerator). Tu zmieniamy nazwy
 * plików sprzed tej wersji, które miały w nazwie tylko 8 znaków klucza.
 * Katalog leży w `var/`, który chroni tylko konfiguracja serwera.
 *
 * Tylko rdzeń, bez klas modułu: w trakcie aktualizacji działają jeszcze stare.
 * Plik, którego nie ma na dysku, zostaje w bazie bez zmian. Plik z pełnym
 * kluczem w nazwie pomijamy, więc ponowne uruchomienie niczego nie psuje.
 *
 * @param Module $module
 */
function upgrade_module_0_7_2($module): bool
{
    $db = Db::getInstance();
    $katalog = _PS_ROOT_DIR_ . '/var/quince_offers/';
    $wiersze = $db->executeS(
        'SELECT `id_offer`, `pdf_file`, `pdf_token` FROM `' . _DB_PREFIX_ . 'quince_offer`
         WHERE `pdf_file` <> ""'
    ) ?: [];

    foreach ($wiersze as $wiersz) {
        $stara = basename((string) $wiersz['pdf_file']);
        $klucz = preg_replace('/[^0-9a-f]/', '', (string) $wiersz['pdf_token']);

        if (strlen($klucz) < 32 || str_contains($stara, $klucz) || !is_file($katalog . $stara)) {
            continue;
        }

        // `quote-OF-2026-12-0001-a1b2c3d4.pdf`: krótki kawałek klucza zastępujemy pełnym.
        $nowa = preg_replace('/-[0-9a-f]{8}\.pdf$/i', '', $stara);
        $nowa = preg_replace('/\.pdf$/i', '', $nowa) . '-' . $klucz . '.pdf';

        if (!@rename($katalog . $stara, $katalog . $nowa)) {
            PrestaShopLogger::addLog('Quince Offers 0.7.2: could not rename ' . $stara, 2);

            continue;
        }

        $db->update(
            'quince_offer',
            ['pdf_file' => pSQL($nowa)],
            '`id_offer` = ' . (int) $wiersz['id_offer']
        );
    }

    // Pliki bez wiersza w bazie (np. po usuniętej ofercie) też mają dane
    // klienta i tylko krótki kawałek klucza. Nie kasujemy ich, tylko dokładamy
    // losową część do nazwy.
    foreach (glob($katalog . 'quote-*.pdf') ?: [] as $plik) {
        $stara = basename($plik);

        if (preg_match('/-[0-9a-f]{32}\.pdf$/', $stara)) {
            continue;
        }

        $nowa = preg_replace('/\.pdf$/i', '', $stara) . '-' . bin2hex(random_bytes(16)) . '.pdf';

        if (!@rename($plik, $katalog . $nowa)) {
            PrestaShopLogger::addLog('Quince Offers 0.7.2: could not rename ' . $stara, 2);
        }
    }

    return true;
}
