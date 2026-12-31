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

use DeviceFirmware;
use Dropdown;
use GlpiPlugin\Telephonyinventory\Install\Installer;
use IPAddress;
use Item_DeviceFirmware;
use Log;
use NetworkName;
use NetworkPort;
use Phone;

/**
 * Tient à jour l'adresse IP et le firmware dans la fiche native du téléphone (#92), si le réglage est
 * coché : adresse du port réseau, et composant « Firmware » de GLPI, que lisent aussi d'autres outils
 * (vulnérabilités du parc de GRC Manager). Seul ce que le plugin a écrit est remplacé : une valeur saisie
 * à la main ou lue par l'inventaire de GLPI est gardée. La table du plugin retient ce qu'il a écrit.
 */
final class NativeDetails
{
    /** Nom donné par PhoneImporter au port réseau qu'il crée. */
    public const PORT_NAME = 'SIP';

    /** @param bool $automatic import planifié : sans session, donc sans contrôle de droits */
    public function __construct(private readonly bool $automatic = false)
    {
    }

    public static function isOn(): bool
    {
        return Config::load()['native_details'] === '1';
    }

    /**
     * À appeler après PhoneInventory::save(). Le droit de modifier le téléphone (ou son entité, pour un
     * import planifié) est déjà vérifié par PhoneImporter.
     *
     * @param string $previousIp adresse connue du plugin avant cet import
     */
    public function sync(int $phonesId, PhoneRecord $record, string $previousIp): void
    {
        global $DB;

        $known = PhoneInventory::forPhone($phonesId);
        $phone = new Phone();
        if ($known === null || !$phone->getFromDB($phonesId)) {
            return;
        }
        $written = array_filter([
            'written_ip'               => $this->syncIp($phonesId, $record, $known, $previousIp),
            'items_devicefirmwares_id' => $this->syncFirmware($phone, $record, (int) $known['items_devicefirmwares_id']),
        ], static fn (string|int|null $value): bool => $value !== null);
        if ($written !== []) {
            $DB->update(Installer::PHONES, $written, ['phones_id' => $phonesId]);
        }
    }

    /**
     * @param array<string, mixed> $known ligne du plugin pour ce téléphone
     * @return ?string adresse écrite, null si rien n'est écrit
     */
    private function syncIp(int $phonesId, PhoneRecord $record, array $known, string $previousIp): ?string
    {
        $mac = $record->mac ?? (string) $known['mac'];
        if ($record->ip === null || $mac === '') {
            return null;
        }
        // Un seul port porte cette adresse MAC : sinon, impossible de savoir lequel mettre à jour.
        $ports = (new NetworkPort())->find([
            'itemtype' => Phone::class, 'items_id' => $phonesId, 'mac' => $mac, 'is_deleted' => 0,
        ]);
        if (count($ports) !== 1) {
            return null;
        }
        $port = reset($ports);
        $names = (new NetworkName())->find([
            'itemtype' => NetworkPort::class, 'items_id' => $port['id'], 'is_deleted' => 0,
        ]);
        if ($names === []) {
            $added = (new NetworkName())->add([
                'itemtype' => NetworkPort::class, 'items_id' => $port['id'], 'entities_id' => $port['entities_id'],
                'name' => '', 'fqdns_id' => 0, '_ipaddresses' => ['-1' => $record->ip],
            ]);

            return $added ? $record->ip : null;
        }
        if (count($names) > 1) {
            return null;
        }
        $nameId = (int) reset($names)['id'];
        $addresses = (new IPAddress())->find([
            'itemtype' => NetworkName::class, 'items_id' => $nameId, 'is_deleted' => 0,
        ]);
        $written = (string) $known['written_ip'];
        // Avant ce réglage, le plugin ne notait pas l'adresse posée à la création du port : elle est encore
        // la sienne si le port est le sien (ou l'adresse, la dernière lue) et que personne ne l'a changée.
        $first = reset($addresses);
        if (
            $written === '' && $first !== false && count($addresses) === 1
            && ($first['name'] === $previousIp || $port['name'] === self::PORT_NAME) && !self::editedByHand($nameId)
        ) {
            $written = (string) $first['name'];
        }
        if (in_array($record->ip, array_column($addresses, 'name'), true)) {
            return $written === $record->ip && $known['written_ip'] === '' ? $written : null;
        }
        $input = ['itemtype' => NetworkName::class, 'items_id' => $nameId, 'name' => $record->ip];
        if ($addresses === []) {
            return (new IPAddress())->add($input) ? $record->ip : null;
        }
        foreach ($addresses as $address) {
            if ($address['name'] === $written && !$address['is_dynamic']) {
                return (new IPAddress())->update(['id' => $address['id']] + $input) ? $record->ip : null;
            }
        }

        return null;
    }

    /** Adresse modifiée ou retirée dans GLPI, d'après l'historique du nom de réseau. */
    private static function editedByHand(int $networkNamesId): bool
    {
        return countElementsInTable('glpi_logs', [
            'itemtype'      => NetworkName::class,
            'items_id'      => $networkNamesId,
            'itemtype_link' => IPAddress::class,
            'linked_action' => [Log::HISTORY_UPDATE_SUBITEM, Log::HISTORY_DELETE_SUBITEM],
        ]) > 0;
    }

    /** @return ?int composant écrit (glpi_items_devicefirmwares), null si rien n'est écrit */
    private function syncFirmware(Phone $phone, PhoneRecord $record, int $writtenId): ?int
    {
        global $DB;

        if ($record->firmware === '' || (!$this->automatic && !$this->canWriteFirmware())) {
            return null;
        }
        $links = [];
        $iterator = $DB->request([
            'SELECT'     => ['glpi_items_devicefirmwares.id', 'glpi_devicefirmwares.version'],
            'FROM'       => 'glpi_items_devicefirmwares',
            'INNER JOIN' => ['glpi_devicefirmwares' => ['ON' => [
                'glpi_items_devicefirmwares' => 'devicefirmwares_id', 'glpi_devicefirmwares' => 'id',
            ]]],
            'WHERE'      => [
                'glpi_items_devicefirmwares.itemtype'   => Phone::class,
                'glpi_items_devicefirmwares.items_id'   => (int) $phone->getID(),
                'glpi_items_devicefirmwares.is_deleted' => 0,
            ],
        ]);
        foreach ($iterator as $row) {
            $links[(int) $row['id']] = (string) $row['version'];
        }
        $ours = $links[$writtenId] ?? null;
        unset($links[$writtenId]);
        // Firmware saisi à la main ou lu par l'inventaire de GLPI : ni modifié ni doublé.
        if ($ours === $record->firmware || ($ours === null && $links !== [])) {
            return null;
        }
        $device = (int) (new DeviceFirmware())->import([
            'designation'      => $this->designation($phone),
            'version'          => $record->firmware,
            'manufacturers_id' => (int) $phone->fields['manufacturers_id'],
            'entities_id'      => 0,
            'is_recursive'     => 1,
        ]);
        if ($device <= 0) {
            return null;
        }
        $linkId = (int) (new Item_DeviceFirmware())->add([
            'itemtype'           => Phone::class,
            'items_id'           => (int) $phone->getID(),
            'devicefirmwares_id' => $device,
            'entities_id'        => (int) $phone->fields['entities_id'],
        ]);
        if ($linkId <= 0) {
            return null;
        }
        if ($ours !== null) {
            (new Item_DeviceFirmware())->delete(['id' => $writtenId], true);
        }

        return $linkId;
    }

    /** Composants de GLPI : droit « composants » de la personne qui importe. */
    private function canWriteFirmware(): bool
    {
        return Item_DeviceFirmware::canCreate() && Item_DeviceFirmware::canUpdate() && DeviceFirmware::canCreate();
    }

    /** Nom du firmware : le modèle du téléphone, que l'on retrouve dans les catalogues de vulnérabilités. */
    private function designation(Phone $phone): string
    {
        $model = (int) $phone->fields['phonemodels_id'];

        return $model > 0 ? (string) Dropdown::getDropdownName('glpi_phonemodels', $model) : 'Firmware';
    }
}
