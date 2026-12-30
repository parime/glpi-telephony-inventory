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

use CommonDBTM;
use Dropdown;
use NetworkPort;
use NetworkPort_NetworkPort;
use Phone;
use Session;
use Unmanaged;

/**
 * Téléphones repérés dans l'inventaire réseau (#49) : équipements non gérés de GLPI (Unmanaged) dont
 * une adresse MAC a le préfixe d'un fabricant de téléphones IP (PhoneMakers), et aperçu de leur
 * conversion. Lecture seule : UnmanagedConverter écrit. Une personne ne voit que les équipements
 * qu'elle peut lire, et ne convertit que ceux qu'elle peut modifier, avec le droit de créer un
 * téléphone dans leur entité.
 */
final class NetworkPhones
{
    /** Équipements affichés au plus. */
    public const LIMIT = 200;

    /** Équipements convertis en une fois au plus. */
    public const MAX_SELECTED = 100;

    public const ACTION_CONVERT = 'convert';
    public const ACTION_COMPLETE = 'complete';
    public const ACTION_REFUSED = PhoneImporter::ACTION_REFUSED;

    /** Refus : équipement disparu, déjà converti, ou qui ne correspond plus à la liste. */
    public const REFUSE_NOT_LISTED = 'not_listed';
    public const REFUSE_DEVICE_RIGHT = 'no_device_right';
    public const REFUSE_SEVERAL_PHONES = 'several_phones';
    public const REFUSE_PHONE_IN_BIN = 'phone_in_bin';
    /** Refus à la confirmation : le résultat ne serait plus celui de l'aperçu. */
    public const REFUSE_CHANGED = 'changed_since_preview';
    public const REFUSE_FAILED = 'conversion_failed';

    /** @param list<int> $entities entités recherchées, avec leurs sous-entités (vide : toutes) */
    public function __construct(private readonly PhoneMakers $makers, private readonly array $entities = [])
    {
    }

    public static function fromConfig(): self
    {
        return new self(
            PhoneMakers::fromConfig(),
            array_map('intval', Config::items(Config::load()['unmanaged_entities']))
        );
    }

    /**
     * Équipements repérés, ceux des fabricants spécialisés d'abord, puis les plus récemment vus.
     *
     * @return array{rows: list<array<string, mixed>>, more: bool}
     */
    public function candidates(int $limit = self::LIMIT): array
    {
        $rows = [];
        foreach ([false, true] as $generalist) {
            foreach ($this->search($this->makers->prefixes($generalist), $limit + 1) as $id) {
                $row = isset($rows[$id]) ? null : $this->describe($id);
                if ($row !== null) {
                    $rows[$id] = $row;
                }
            }
        }

        return ['rows' => array_slice(array_values($rows), 0, $limit), 'more' => count($rows) > $limit];
    }

    /**
     * Ce que deviendrait chaque équipement choisi. Ne modifie rien.
     *
     * @param array<int|string, mixed> $ids
     * @return list<array<string, mixed>>
     */
    public function plan(array $ids): array
    {
        $ids = array_filter($ids, static fn (mixed $id): bool => is_numeric($id) && (int) $id > 0);
        $ids = array_slice(array_values(array_unique(array_map('intval', $ids))), 0, self::MAX_SELECTED);
        $plans = [];
        foreach ($ids as $index => $id) {
            $plans[] = ['line' => $index + 1] + $this->planOne($id);
        }

        return $plans;
    }

    /** @return array<string, mixed> */
    public function planOne(int $id): array
    {
        $row = $this->describe($id);
        $plan = [
            'id' => $id, 'device' => $row, 'action' => self::ACTION_REFUSED, 'reason' => '', 'expected' => '',
            'phones_id' => 0, 'phone_name' => '', 'phone_url' => '', 'changes' => [],
        ];
        if ($row === null) {
            return ['reason' => self::REFUSE_NOT_LISTED] + $plan;
        }
        if (!$row['can_update']) {
            return ['reason' => self::REFUSE_DEVICE_RIGHT] + $plan;
        }
        $phones = PhoneInventory::phonesForMacs($row['macs']);
        if (count($phones) > 1) {
            return ['reason' => self::REFUSE_SEVERAL_PHONES] + $plan;
        }
        $phone = new Phone();
        if ($phones === []) {
            $input = ['entities_id' => $row['entities_id']];
            if (!$phone->can(-1, CREATE, $input)) {
                return ['reason' => PhoneImporter::REFUSE_NO_CREATE_RIGHT] + $plan;
            }

            return [
                'action' => self::ACTION_CONVERT, 'expected' => self::ACTION_CONVERT,
                'changes' => $this->converted($row),
            ] + $plan;
        }
        if (!$phone->can($phones[0], UPDATE)) {
            return ['reason' => PhoneImporter::REFUSE_NO_UPDATE_RIGHT] + $plan;
        }
        if ($phone->fields['is_deleted']) {
            return ['reason' => self::REFUSE_PHONE_IN_BIN] + $plan;
        }

        return [
            'action'     => self::ACTION_COMPLETE,
            'expected'   => self::ACTION_COMPLETE . ':' . $phones[0],
            'phones_id'  => $phones[0],
            'phone_name' => (string) $phone->fields['name'],
            'phone_url'  => Phone::getFormURLWithID($phones[0]),
            'changes'    => $this->completed($phone, $row),
        ] + $plan;
    }

    /**
     * Équipement lisible qui répond aux critères de la liste, null sinon.
     *
     * @return array<string, mixed>|null
     */
    private function describe(int $id): ?array
    {
        $device = new Unmanaged();
        if (
            !$device->can($id, READ) || $device->fields['is_deleted'] || $device->fields['hub']
            // La conversion de GLPI suit ce type quand il est connu : un ordinateur reste un ordinateur.
            || !in_array((string) $device->fields['itemtype'], ['', Phone::class], true)
            || !$this->inScope((int) $device->fields['entities_id'])
        ) {
            return null;
        }
        $macs = [];
        $match = null;
        $ports = $this->ports($id);
        foreach ($ports as $port) {
            $mac = Normalizer::mac((string) $port['mac']);
            if ($mac === null) {
                continue;
            }
            $macs[] = $mac;
            $maker = $this->makers->find($mac);
            if ($maker !== null && ($match === null || ($match['generalist'] && !$maker['generalist']))) {
                $match = ['mac' => $mac] + $maker;
            }
        }
        if ($match === null) {
            return null;
        }
        $ips = $this->addresses($id);
        $ip = Normalizer::ip((string) $device->fields['ip']);

        return [
            'id'               => $id,
            'url'              => Unmanaged::getFormURLWithID($id),
            'name'             => trim((string) $device->fields['name']),
            'serial'           => trim((string) $device->fields['serial']),
            'otherserial'      => trim((string) $device->fields['otherserial']),
            'manufacturers_id' => (int) $device->fields['manufacturers_id'],
            'entities_id'      => (int) $device->fields['entities_id'],
            'entity'           => Dropdown::getDropdownName('glpi_entities', (int) $device->fields['entities_id']),
            'macs'             => array_values(array_unique($macs)),
            'mac'              => $match['mac'],
            'maker'            => $match['name'],
            'generalist'       => $match['generalist'],
            'ips'              => $ips === [] && $ip !== null ? [$ip] : $ips,
            'switches'         => $this->switches($ports),
            'last_seen'        => (string) ($device->fields['last_inventory_update'] ?? $device->fields['date_mod']),
            'can_update'       => (bool) $device->can($id, UPDATE),
        ];
    }

    /**
     * Identifiants des équipements dont un port réseau a l'un des préfixes, les plus récents d'abord.
     *
     * @param list<string> $prefixes
     * @return list<int>
     */
    private function search(array $prefixes, int $limit): array
    {
        global $DB;

        if ($prefixes === []) {
            return [];
        }
        $where = [
            [
                'glpi_unmanageds.is_deleted'  => 0,
                'glpi_unmanageds.hub'         => 0,
                'glpi_networkports.itemtype'  => Unmanaged::class,
                'glpi_networkports.is_deleted' => 0,
            ],
            ['OR' => [['glpi_unmanageds.itemtype' => null], ['glpi_unmanageds.itemtype' => ['', Phone::class]]]],
            ['OR' => array_map(
                static fn (string $prefix): array => ['glpi_networkports.mac' => ['LIKE', $prefix . '%']],
                $prefixes
            )],
            getEntitiesRestrictCriteria('glpi_unmanageds', '', '', true),
            Unmanaged::getAssignableVisiblityCriteria(),
        ];
        if ($this->entities !== []) {
            $where[] = ['glpi_unmanageds.entities_id' => $this->scope()];
        }
        $iterator = $DB->request([
            'SELECT'     => ['glpi_unmanageds.id', 'glpi_unmanageds.last_inventory_update'],
            'DISTINCT'   => true,
            'FROM'       => 'glpi_unmanageds',
            'INNER JOIN' => [
                'glpi_networkports' => ['ON' => ['glpi_networkports' => 'items_id', 'glpi_unmanageds' => 'id']],
            ],
            'WHERE'      => array_values(array_filter($where)),
            'ORDER'      => ['glpi_unmanageds.last_inventory_update DESC', 'glpi_unmanageds.id DESC'],
            'LIMIT'      => $limit,
        ]);
        $ids = [];
        foreach ($iterator as $row) {
            $ids[] = (int) $row['id'];
        }

        return $ids;
    }

    private function inScope(int $entityId): bool
    {
        return $this->entities === [] || in_array($entityId, $this->scope(), true);
    }

    /** @return list<int> entités des réglages et leurs sous-entités */
    private function scope(): array
    {
        $scope = [];
        foreach ($this->entities as $entityId) {
            $scope = array_merge($scope, array_map('intval', array_values(getSonsOf('glpi_entities', $entityId))));
        }

        return array_values(array_unique($scope));
    }

    /** @return list<array<string, mixed>> */
    private function ports(int $id): array
    {
        global $DB;

        return array_values(iterator_to_array($DB->request([
            'SELECT' => ['id', 'mac'],
            'FROM'   => NetworkPort::getTable(),
            'WHERE'  => ['itemtype' => Unmanaged::class, 'items_id' => $id, 'is_deleted' => 0],
            'ORDER'  => ['id ASC'],
        ])));
    }

    /** @return list<string> adresses IP des ports de l'équipement */
    private function addresses(int $id): array
    {
        global $DB;

        $addresses = [];
        $iterator = $DB->request([
            'SELECT'   => ['name'],
            'DISTINCT' => true,
            'FROM'     => 'glpi_ipaddresses',
            'WHERE'    => ['mainitemtype' => Unmanaged::class, 'mainitems_id' => $id, 'is_deleted' => 0],
            'ORDER'    => ['name ASC'],
        ]);
        foreach ($iterator as $row) {
            if ((string) $row['name'] !== '') {
                $addresses[] = (string) $row['name'];
            }
        }

        return $addresses;
    }

    /**
     * Ports de commutateur reliés à l'équipement, si la personne peut lire le commutateur.
     *
     * @param list<array<string, mixed>> $ports
     * @return list<array{name: string, port: string, url: string}>
     */
    private function switches(array $ports): array
    {
        $switches = [];
        foreach ($ports as $port) {
            $opposite = (new NetworkPort_NetworkPort())->getOppositeContact((int) $port['id']);
            $contact = new NetworkPort();
            if (!$opposite || !$contact->getFromDB((int) $opposite)) {
                continue;
            }
            $item = getItemForItemtype((string) $contact->fields['itemtype']);
            if ($item instanceof CommonDBTM && $item->can((int) $contact->fields['items_id'], READ)) {
                $switches[] = [
                    'name' => (string) $item->getName(),
                    'port' => (string) $contact->fields['name'],
                    'url'  => $item::getFormURLWithID((int) $contact->fields['items_id']),
                ];
            }
        }

        return $switches;
    }

    /**
     * Champs du téléphone créé, pour l'aperçu.
     *
     * @param array<string, mixed> $row
     * @return array<string, array{0: string, 1: string}>
     */
    private function converted(array $row): array
    {
        $values = [
            'name'         => $row['name'] !== '' ? $row['name'] : $row['mac'],
            'manufacturer' => $this->manufacturer($row),
            'serial'       => $row['serial'],
            'otherserial'  => $row['otherserial'],
            'mac'          => implode(', ', $row['macs']),
            'ip'           => implode(', ', $row['ips']),
        ];

        return self::changes($values);
    }

    /**
     * Champs vides du téléphone connu que l'équipement complète : rien n'est remplacé.
     *
     * @param array<string, mixed> $row
     * @return array<string, array{0: string, 1: string}>
     */
    private function completed(Phone $phone, array $row): array
    {
        return self::changes([
            'manufacturer' => (int) $phone->fields['manufacturers_id'] === 0 ? $this->manufacturer($row) : '',
            'serial'       => trim((string) $phone->fields['serial']) === '' ? $row['serial'] : '',
            'otherserial'  => trim((string) $phone->fields['otherserial']) === '' ? $row['otherserial'] : '',
        ]);
    }

    /**
     * @param array<string, string> $values
     * @return array<string, array{0: string, 1: string}>
     */
    private static function changes(array $values): array
    {
        return array_map(
            static fn (string $value): array => ['', $value],
            array_filter($values, static fn (string $value): bool => $value !== '')
        );
    }

    /** @param array<string, mixed> $row */
    private function manufacturer(array $row): string
    {
        return $row['manufacturers_id'] > 0
            ? Dropdown::getDropdownName('glpi_manufacturers', $row['manufacturers_id'])
            : $row['maker'];
    }
}
