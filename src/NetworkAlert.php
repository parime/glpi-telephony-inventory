<?php

/**
 * -------------------------------------------------------------------------
 * Telephony inventory for GLPI
 * Copyright (C) 2026 Vincent GUILLOTTE
 * https://github.com/parime/glpi-telephony-inventory
 * -------------------------------------------------------------------------
 * LICENSE
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version. See LICENSE for the full text.
 * -------------------------------------------------------------------------
 */

declare(strict_types=1);

namespace GlpiPlugin\Telephonyinventory;

use NotificationEvent;
use Phone;

/**
 * Notification facultative (#56) après un import, manuel ou planifié : postes qui apparaissent depuis
 * une adresse publique hors des réseaux connus, c'est-à-dire dont la nouvelle adresse l'est et pas la
 * précédente. Rien n'est envoyé à l'IPBX ni aux téléphones.
 */
final class NetworkAlert
{
    public const EVENT = 'public_address';

    /**
     * @param array<int, array{0: string, 1: string}> $addresses par téléphone : [ancienne, nouvelle]
     */
    public static function afterImport(int $importId, array $addresses): void
    {
        if (Config::load()['public_notify'] !== '1') {
            return;
        }
        $networks = [];
        $appeared = [];
        $phone = new Phone();
        foreach ($addresses as $phonesId => [$old, $new]) {
            if ($new === '' || $new === $old || !$phone->getFromDB($phonesId)) {
                continue;
            }
            $entity = (int) $phone->fields['entities_id'];
            $networks[$entity] ??= KnownNetworks::forEntity($entity);
            if (
                $networks[$entity]->describe($new)['class'] !== NetworkAddress::PUBLIC
                || $networks[$entity]->describe($old)['class'] === NetworkAddress::PUBLIC
            ) {
                continue;
            }
            $appeared[$entity][] = [
                'name'      => (string) $phone->fields['name'],
                'extension' => (string) (PhoneInventory::forPhone($phonesId)['extension'] ?? ''),
                'ip'        => $new,
            ];
        }
        $import = new Import();
        if ($appeared === [] || !$import->getFromDB($importId)) {
            return;
        }
        // Une notification par entité : chacune n'énumère que les postes de la sienne.
        foreach ($appeared as $entity => $phones) {
            $import->fields['entities_id'] = $entity;
            NotificationEvent::raiseEvent(self::EVENT, $import, ['entities_id' => $entity, 'phones' => $phones]);
        }
    }
}
