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

use Db;
use Module;

/**
 * Ekspert oferty: jedna osoba z modułu kontaktów (`quince_contacts`), która
 * prowadzi ofertę. Pokazuje ją PDF i mail, a Admin API oddaje ją CEP-owi,
 * żeby przypisał ofertę do właściwego pracownika.
 *
 * Każdy produkt ma swojego eksperta tak samo jak na karcie produktu: osobę
 * przypisaną do kategorii domyślnej produktu albo do działu nad nią, a gdy
 * nikt nie jest przypisany, osobę domyślną sklepu
 * (`People::expertForCategory()`). Oferta z produktami kilku ekspertów idzie
 * do tego, czyje produkty mają w niej największą łączną wartość netto.
 * Przy równych sumach wygrywa ekspert, który pojawia się w ofercie pierwszy.
 *
 * Ekspert jest wybierany RAZ, przy wystawieniu, i zapisany przy ofercie
 * (`id_contact`). Przypisania kategorii zmieniają się w czasie, a oferta ma
 * zostać u osoby, która ją dostała.
 */
final class OfferExpert
{
    /**
     * Identyfikator kontaktu eksperta oferty albo 0, gdy sklep nie ma modułu
     * kontaktów albo nikt nie jest do niczego przypisany.
     *
     * @param array<int,array<string,mixed>> $pozycje pozycje oferty (`id_product`, `price_net`, `quantity`)
     */
    public function choose(array $pozycje, int $idLang, int $idShop): int
    {
        if (!$this->contactsAvailable()) {
            return 0;
        }

        $ludzie = new \Quince\Contacts\Settings\People();

        // Kolejność kluczy to kolejność pierwszego pojawienia się eksperta
        // w ofercie: przy remisie wygrywa ten wcześniejszy.
        $sumy = [];

        foreach ($pozycje as $pozycja) {
            $idCategory = (int) Db::getInstance()->getValue(
                'SELECT id_category_default FROM `' . _DB_PREFIX_ . 'product_shop`'
                . ' WHERE id_product = ' . (int) $pozycja['id_product'] . ' AND id_shop = ' . $idShop
            );

            $osoba = $ludzie->expertForCategory($idCategory, $idLang);
            $idContact = (int) ($osoba['id_contact'] ?? 0);

            if ($idContact === 0) {
                continue;
            }

            $sumy[$idContact] = ($sumy[$idContact] ?? 0.0)
                + (float) $pozycja['price_net'] * max(1, (int) ($pozycja['quantity'] ?? 1));
        }

        $wybrany = 0;
        $najwiecej = -1.0;

        foreach ($sumy as $idContact => $suma) {
            // Ostro większa: równa suma nie odbiera oferty wcześniejszemu.
            if ($suma > $najwiecej) {
                $wybrany = (int) $idContact;
                $najwiecej = $suma;
            }
        }

        return $wybrany;
    }

    /**
     * Osoba do pokazania w PDF i w mailu, w postaci wiersza `People::all()`.
     *
     * Ekspert zapisany przy ofercie, jeśli dalej jest włączony w module
     * kontaktów. Oferty sprzed wyboru eksperta (`id_contact` 0) i oferty,
     * których ekspert został wyłączony, pokazują pierwszą włączoną osobę
     * z listy, tak jak wcześniej.
     *
     * @return array<string,mixed>|null
     */
    public function person(int $idContact, int $idLang): ?array
    {
        if (!$this->contactsAvailable()) {
            return null;
        }

        $pierwsza = null;

        foreach ((new \Quince\Contacts\Settings\People())->all($idLang) as $wiersz) {
            if (empty($wiersz['active'])) {
                continue;
            }

            if ($idContact > 0 && (int) $wiersz['id_contact'] === $idContact) {
                return $wiersz;
            }

            $pierwsza ??= $wiersz;
        }

        return $pierwsza;
    }

    /**
     * Ekspert zapisany przy ofercie, do Admin API: identyfikator kontaktu,
     * nazwa i adres z kontaktu sklepu. Bez zastępowania inną osobą: CEP
     * przypisuje ofertę po adresie i ma dostać dokładnie to, co zapisano.
     *
     * @return array{contactId:int,name:string,email:string}
     */
    public function forApi(int $idContact, int $idLang): array
    {
        $wiersz = $idContact > 0 ? Db::getInstance()->getRow(
            'SELECT c.email, cl.name FROM `' . _DB_PREFIX_ . 'contact` c'
            . ' LEFT JOIN `' . _DB_PREFIX_ . 'contact_lang` cl'
            . ' ON cl.id_contact = c.id_contact AND cl.id_lang = ' . $idLang
            . ' WHERE c.id_contact = ' . $idContact
        ) : false;

        return [
            'contactId' => $wiersz ? $idContact : 0,
            'name' => $wiersz ? (string) ($wiersz['name'] ?? '') : '',
            'email' => $wiersz ? (string) ($wiersz['email'] ?? '') : '',
        ];
    }

    private function contactsAvailable(): bool
    {
        $modul = Module::getInstanceByName('quince_contacts');

        return $modul && $modul->active && class_exists(\Quince\Contacts\Settings\People::class);
    }
}
