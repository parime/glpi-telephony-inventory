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

use Dropdown;
use Glpi\Error\ErrorHandler;
use Glpi\Search\SearchOption;
use IPAddress;
use Log;
use NetworkName;
use NetworkPort;
use NetworkPort_NetworkPort;
use Phone;
use RuleMatchedLog;
use Unmanaged;

/**
 * Écrit les conversions confirmées (#49), toujours après l'aperçu de NetworkPhones.
 *
 * Nouveau téléphone : conversion du cœur de GLPI (Unmanaged::convert()), qui déplace les ports réseau,
 * les règles d'import et les champs verrouillés. Le cœur efface l'historique de l'équipement avec lui :
 * il est ici rattaché au téléphone. Téléphone déjà connu avec la même adresse MAC : ses champs vides
 * sont complétés, il reçoit les ports, les liaisons et l'historique, puis l'équipement est supprimé.
 *
 * Une transaction par équipement : une conversion en échec laisse l'équipement intact.
 */
final class UnmanagedConverter
{
    /** Type temporaire de l'historique, le temps que le téléphone existe (dans la transaction). */
    private const PARKED = 'plugin_telephonyinventory_converting';

    public function __construct(private readonly NetworkPhones $phones)
    {
    }

    /**
     * @param array<int|string, mixed> $expected résultat annoncé par l'aperçu, par équipement
     * @return array{converted: int, completed: int, rejected: int}
     * @throws ImportBusy un import écrit en ce moment
     */
    public function apply(array $expected): array
    {
        global $DB;

        if (!$DB->getLock(PhoneImporter::LOCK)) {
            throw new ImportBusy();
        }
        try {
            return $this->write($expected);
        } finally {
            $DB->releaseLock(PhoneImporter::LOCK);
        }
    }

    /**
     * @param array<int|string, mixed> $expected
     * @return array{converted: int, completed: int, rejected: int}
     */
    private function write(array $expected): array
    {
        $total = ['converted' => 0, 'completed' => 0, 'rejected' => 0];
        $journal = [];
        $line = 0;
        foreach (array_slice($expected, 0, NetworkPhones::MAX_SELECTED, true) as $id => $announced) {
            $line++;
            // Refait juste avant d'écrire : droits, téléphone connu et liste ont pu changer.
            $plan = $this->phones->planOne((int) $id);
            if ($plan['reason'] === '' && $plan['expected'] !== $announced) {
                $plan = ['action' => NetworkPhones::ACTION_REFUSED, 'reason' => NetworkPhones::REFUSE_CHANGED] + $plan;
            }
            if ($plan['action'] !== NetworkPhones::ACTION_REFUSED) {
                try {
                    PhoneImporter::inTransaction(fn () => $this->convert($plan));
                } catch (\Throwable $e) {
                    ErrorHandler::logCaughtException($e);
                    $plan = ['action' => NetworkPhones::ACTION_REFUSED, 'reason' => NetworkPhones::REFUSE_FAILED] + $plan;
                }
            }
            $result = match ($plan['action']) {
                NetworkPhones::ACTION_CONVERT  => 'converted',
                NetworkPhones::ACTION_COMPLETE => 'completed',
                default                        => 'rejected',
            };
            $total[$result]++;
            // Une ligne de journal par entité : chacun n'y lit que les équipements de ses entités.
            $entity = (int) ($plan['device']['entities_id'] ?? \Session::getActiveEntity());
            $journal[$entity]['counts'][$result] = ($journal[$entity]['counts'][$result] ?? 0) + 1;
            $journal[$entity]['details'][] = [
                'line'   => $line,
                'reason' => $plan['reason'] !== '' ? $plan['reason'] : $result,
                'value'  => $plan['device'] === null ? '' : trim($plan['device']['name'] . ' ' . $plan['device']['mac']),
            ];
        }
        foreach ($journal as $entity => $entry) {
            ImportJournal::record($entity, PhoneImporter::SOURCE_NETWORK, '', [
                'created'   => $entry['counts']['converted'] ?? 0,
                'updated'   => $entry['counts']['completed'] ?? 0,
                'unchanged' => 0,
                'rejected'  => $entry['counts']['rejected'] ?? 0,
            ], $entry['details']);
        }

        return $total;
    }

    /** @param array<string, mixed> $plan */
    private function convert(array $plan): void
    {
        $id = (int) $plan['id'];
        $this->keepAddress($id, $plan['device']['ips']);
        if ($plan['action'] === NetworkPhones::ACTION_COMPLETE) {
            $this->complete($id, $plan);

            return;
        }
        $this->moveHistory(Unmanaged::class, $id, self::PARKED, $id);
        $phonesId = (int) (new Unmanaged())->convert($id, Phone::class);
        if ($phonesId <= 0) {
            throw new \RuntimeException('GLPI refused the phone converted from unmanaged device ' . $id);
        }
        $this->moveHistory(self::PARKED, $id, Phone::class, $phonesId);
        $phone = new Phone();
        $phone->getFromDB($phonesId);
        $this->fill($phone, $plan['changes']);
    }

    /** @param array<string, mixed> $plan */
    private function complete(int $id, array $plan): void
    {
        $phone = new Phone();
        if (!$phone->getFromDB((int) $plan['phones_id'])) {
            throw new \RuntimeException('Phone not found: ' . $plan['phones_id']);
        }
        $this->fill($phone, $plan['changes']);
        $port = new NetworkPort();
        foreach ($port->find(['itemtype' => Unmanaged::class, 'items_id' => $id]) as $row) {
            $known = (string) $row['mac'] === '' ? [] : $port->find([
                'itemtype' => Phone::class, 'items_id' => $phone->getID(), 'mac' => $row['mac'], 'is_deleted' => 0,
            ], ['id ASC'], 1);
            if ($known !== []) {
                $this->mergePort((int) $row['id'], (int) array_key_first($known));
                continue;
            }
            $this->check($port->update([
                'id'          => (int) $row['id'],
                'itemtype'    => Phone::class,
                'items_id'    => $phone->getID(),
                'entities_id' => (int) $phone->fields['entities_id'],
            ]));
        }
        $matched = new RuleMatchedLog();
        foreach ($matched->find(['itemtype' => Unmanaged::class, 'items_id' => $id]) as $row) {
            $this->check($matched->update([
                'id' => (int) $row['id'], 'itemtype' => Phone::class, 'items_id' => $phone->getID(),
            ]));
        }
        $this->moveHistory(Unmanaged::class, $id, Phone::class, (int) $phone->getID());
        $this->check((new Unmanaged())->delete(['id' => $id], true));
    }

    /**
     * Port que le téléphone a déjà (même adresse MAC) : il reçoit la liaison au commutateur s'il n'est
     * relié à rien, et les adresses IP qu'il n'a pas. L'autre port disparaît avec l'équipement.
     */
    private function mergePort(int $from, int $to): void
    {
        $link = new NetworkPort_NetworkPort();
        if (!$link->getOppositeContact($to) && $link->getFromDBForNetworkPort($from)) {
            // Mise à jour et non suppression : supprimer la liaison supprimerait aussi le port d'un hub.
            $side = (int) $link->fields['networkports_id_1'] === $from ? 'networkports_id_1' : 'networkports_id_2';
            $this->check($link->update(['id' => $link->getID(), $side => $to]));
        }
        $known = self::portAddresses($to);
        foreach ((new NetworkName())->find(['itemtype' => NetworkPort::class, 'items_id' => $from]) as $row) {
            $addresses = array_diff(self::nameAddresses((int) $row['id']), $known);
            if ($addresses !== []) {
                $this->addAddresses($to, array_values($addresses));
            }
        }
    }

    /**
     * Adresse saisie sur l'équipement lui-même (un téléphone n'a pas ce champ) : portée par son
     * premier port, si aucun port n'a d'adresse.
     *
     * @param list<string> $ips
     */
    private function keepAddress(int $id, array $ips): void
    {
        $used = countElementsInTable('glpi_ipaddresses', ['mainitemtype' => Unmanaged::class, 'mainitems_id' => $id]);
        $ports = (new NetworkPort())->find(['itemtype' => Unmanaged::class, 'items_id' => $id], ['id ASC'], 1);
        if ($used === 0 && $ips !== [] && $ports !== []) {
            $this->addAddresses((int) array_key_first($ports), $ips);
        }
    }

    /** @param list<string> $addresses */
    private function addAddresses(int $portId, array $addresses): void
    {
        $values = [];
        foreach ($addresses as $index => $address) {
            $values[-1 - $index] = $address;
        }
        $port = new NetworkPort();
        $this->check($port->getFromDB($portId));
        $this->check((new NetworkName())->add([
            'itemtype'     => NetworkPort::class,
            'items_id'     => $portId,
            'entities_id'  => (int) $port->fields['entities_id'],
            'name'         => '',
            'fqdns_id'     => 0,
            '_ipaddresses' => $values,
        ]));
    }

    /** @return list<string> */
    private static function portAddresses(int $portId): array
    {
        $addresses = [];
        foreach ((new NetworkName())->find(['itemtype' => NetworkPort::class, 'items_id' => $portId]) as $row) {
            $addresses = array_merge($addresses, self::nameAddresses((int) $row['id']));
        }

        return $addresses;
    }

    /** @return list<string> */
    private static function nameAddresses(int $nameId): array
    {
        $rows = (new IPAddress())->find(['itemtype' => NetworkName::class, 'items_id' => $nameId, 'is_deleted' => 0]);

        return array_values(array_map('strval', array_column($rows, 'name')));
    }

    /**
     * Champs vides du téléphone annoncés par l'aperçu. « is_dynamic » : comme un inventaire, sans
     * verrouiller ces champs pour les inventaires suivants.
     *
     * @param array<string, array{0: string, 1: string}> $changes
     */
    private function fill(Phone $phone, array $changes): void
    {
        $input = [];
        foreach (['name', 'serial', 'otherserial'] as $field) {
            if (isset($changes[$field]) && trim((string) $phone->fields[$field]) === '') {
                $input[$field] = $changes[$field][1];
            }
        }
        if (isset($changes['manufacturer']) && (int) $phone->fields['manufacturers_id'] === 0) {
            $input['manufacturers_id'] = (int) Dropdown::importExternal(
                'Manufacturer',
                $changes['manufacturer'][1],
                (int) $phone->fields['entities_id']
            );
        }
        if ($input !== []) {
            $dynamic = $phone->fields['is_dynamic'] ? ['is_dynamic' => 1] : [];
            $this->check($phone->update(['id' => $phone->getID()] + $input + $dynamic));
        }
    }

    /**
     * Rattache l'historique à un autre élément. Vers un téléphone, le numéro de chaque champ (option de
     * recherche) devient celui du même champ d'un téléphone ; un champ qu'un téléphone n'a pas est gardé
     * en texte.
     */
    private function moveHistory(string $fromType, int $fromId, string $toType, int $toId): void
    {
        global $DB;

        $where = ['itemtype' => $fromType, 'items_id' => $fromId];
        $target = ['itemtype' => $toType, 'items_id' => $toId];
        if ($toType === Phone::class) {
            $fields = self::historyFields();
            foreach ($DB->request(['FROM' => Log::getTable(), 'WHERE' => ['linked_action' => 0] + $where]) as $row) {
                $field = $fields[(int) $row['id_search_option']] ?? ['id' => 0, 'name' => ''];
                $values = $field['id'] > 0 ? ['id_search_option' => $field['id']] : [
                    'id_search_option' => 0,
                    'linked_action'    => Log::HISTORY_LOG_SIMPLE_MESSAGE,
                    'old_value'        => '',
                    'new_value'        => Normalizer::text(
                        trim($field['name'] . ' : ' . $row['old_value'] . ' > ' . $row['new_value'], ' :')
                    ),
                ];
                $DB->update(Log::getTable(), $values + $target, ['id' => (int) $row['id']]);
            }
        }
        $DB->update(Log::getTable(), $target, $where);
    }

    /**
     * Champ de l'équipement non géré, par option de recherche : option du même champ d'un téléphone
     * (0 si le téléphone ne l'a pas) et nom.
     *
     * @return array<int, array{id: int, name: string}>
     */
    private static function historyFields(): array
    {
        $key = static function (array $option, string $table): string {
            $where = $option['table'] === $table ? '' : $option['table'];

            return $where . '.' . $option['field'] . '.' . ($option['linkfield'] ?? '');
        };
        $phone = [];
        foreach (SearchOption::getOptionsForItemtype(Phone::class) as $id => $option) {
            if (is_int($id) && isset($option['table'], $option['field'])) {
                $phone[$key($option, Phone::getTable())] ??= $id;
            }
        }
        $fields = [];
        foreach (SearchOption::getOptionsForItemtype(Unmanaged::class) as $id => $option) {
            if (is_int($id) && isset($option['table'], $option['field'])) {
                $fields[$id] = [
                    'id'   => $phone[$key($option, Unmanaged::getTable())] ?? 0,
                    'name' => (string) ($option['name'] ?? ''),
                ];
            }
        }

        return $fields;
    }

    /** Une écriture refusée par GLPI annule toute la conversion de l'équipement. */
    private function check(mixed $written): void
    {
        if (!$written) {
            throw new \RuntimeException('GLPI refused a write during the conversion of an unmanaged device');
        }
    }
}
