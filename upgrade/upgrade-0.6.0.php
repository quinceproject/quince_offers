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
 * 0.6.0: ekspert oferty (`id_contact`) zapisany przy ofercie.
 *
 * Oferty wystawione wcześniej zostają z zerem: nie miały wybranego eksperta,
 * a ich PDF i mail pokazały pierwszą włączoną osobę z modułu kontaktów.
 * Dopisanie eksperta teraz, z dzisiejszych przypisań kategorii, mówiłoby
 * o nich co innego niż dokument, który klient dostał.
 *
 * Sprawdzane po nazwie kolumny, nie dodawane na ślepo (wzorzec z 0.3.0).
 *
 * @param Module $module
 */
function upgrade_module_0_6_0($module): bool
{
    $db = Db::getInstance();
    $table = _DB_PREFIX_ . 'quince_offer';

    $istniejace = array_column(
        $db->executeS('SHOW COLUMNS FROM `' . $table . '`') ?: [],
        'Field'
    );

    if (in_array('id_contact', $istniejace, true)) {
        return true;
    }

    return $db->execute(
        'ALTER TABLE `' . $table . '` ADD COLUMN `id_contact` INT(11) UNSIGNED NOT NULL DEFAULT 0 AFTER `newsletter`'
    );
}
