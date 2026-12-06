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
 * 0.7.0: lead dla CRM-u i GA4 zapisany przy ofercie.
 *
 * Kolumny sprawdzane po nazwie (wzorzec z 0.3.0). Hook podpięty wpisem do
 * `hook_module`, bez `registerHook()`: w trakcie aktualizacji w pamięci jest
 * jeszcze stara klasa modułu, bez metody nowego hooka, a `registerHook()`
 * w trybie deweloperskim rzuca wtedy wyjątek.
 *
 * Oferty wystawione wcześniej zostają bez leada (`lead` null w Admin API).
 *
 * @param Module $module
 */
function upgrade_module_0_7_0($module): bool
{
    $db = Db::getInstance();
    $table = _DB_PREFIX_ . 'quince_offer';

    $istniejace = array_column(
        $db->executeS('SHOW COLUMNS FROM `' . $table . '`') ?: [],
        'Field'
    );

    $ok = true;

    foreach ([
        'lead_uuid' => 'CHAR(36) NULL DEFAULT NULL AFTER `id_contact`',
        'lead' => 'TEXT NULL AFTER `lead_uuid`',
    ] as $kolumna => $definicja) {
        if (!in_array($kolumna, $istniejace, true)) {
            $ok = $ok && (bool) $db->execute('ALTER TABLE `' . $table . '` ADD COLUMN `' . $kolumna . '` ' . $definicja);
        }
    }

    return $ok && quince_offers_0_7_0_hook($module, 'actionFrontControllerSetMedia');
}

/** @param Module $module */
function quince_offers_0_7_0_hook($module, string $nazwa): bool
{
    $idHook = (int) Hook::getIdByName($nazwa, false);

    if ($idHook <= 0 || (int) $module->id <= 0) {
        return false;
    }

    $ok = true;

    foreach (Shop::getCompleteListOfShopsID() as $idShop) {
        $jest = (int) Db::getInstance()->getValue(
            'SELECT COUNT(*) FROM `' . _DB_PREFIX_ . 'hook_module`
             WHERE id_module = ' . (int) $module->id . ' AND id_hook = ' . $idHook . ' AND id_shop = ' . (int) $idShop
        );

        if ($jest > 0) {
            continue;
        }

        $pozycja = (int) Db::getInstance()->getValue(
            'SELECT MAX(position) FROM `' . _DB_PREFIX_ . 'hook_module`
             WHERE id_hook = ' . $idHook . ' AND id_shop = ' . (int) $idShop
        );

        $ok = $ok && Db::getInstance()->insert('hook_module', [
            'id_module' => (int) $module->id,
            'id_hook' => $idHook,
            'id_shop' => (int) $idShop,
            'position' => $pozycja + 1,
        ]);
    }

    return $ok;
}
