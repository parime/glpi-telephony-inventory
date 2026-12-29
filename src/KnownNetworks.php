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

use IPNetwork;

/**
 * Réseaux connus de l'organisation (#56) : les réseaux IP déclarés dans GLPI et les plages de
 * télétravail autorisé des réglages du plugin. Lecture seule, chargés une fois par écran.
 */
final class KnownNetworks
{
    /** @var array<int, array{bytes: string, prefix: int}> par identifiant de réseau IP */
    private array $declared = [];

    /** @var array<int, string> */
    private array $names = [];

    /** @var array<int, array{name: string, url: string}> */
    private array $visible = [];

    /** @var list<array{bytes: string, prefix: int}> */
    private array $remote = [];

    /**
     * @param list<array<string, mixed>> $networks lignes de glpi_ipnetworks
     * @param list<string> $remoteRanges
     */
    private function __construct(array $networks, array $remoteRanges)
    {
        foreach ($networks as $row) {
            $range = NetworkAddress::range((string) $row['address'], (string) $row['netmask']);
            if ($range !== null) {
                $this->declared[(int) $row['id']] = $range;
                $this->names[(int) $row['id']] = (string) $row['name'];
            }
        }
        foreach ($remoteRanges as $value) {
            $range = NetworkAddress::cidr($value);
            if ($range !== null) {
                $this->remote[] = $range;
            }
        }
    }

    /** Réseaux des entités lisibles par la session (écrans et export). */
    public static function forSession(): self
    {
        return self::load(getEntitiesRestrictCriteria('glpi_ipnetworks', '', '', true));
    }

    /**
     * Sans session (notification) : réseaux de l'entité du poste, de ses entités parentes et de ses
     * sous-entités.
     */
    public static function forEntity(int $entityId): self
    {
        $entities = array_merge(
            [$entityId],
            array_values(getAncestorsOf('glpi_entities', $entityId)),
            array_values(getSonsOf('glpi_entities', $entityId))
        );

        return self::load(['entities_id' => array_values(array_unique(array_map('intval', $entities)))]);
    }

    /** @param array<int|string, mixed> $where */
    private static function load(array $where): self
    {
        global $DB;

        $rows = [];
        $iterator = $DB->request([
            'SELECT' => ['id', 'name', 'address', 'netmask'],
            'FROM'   => 'glpi_ipnetworks',
            'WHERE'  => $where,
        ]);
        foreach ($iterator as $row) {
            $rows[] = $row;
        }

        return new self($rows, Config::ranges(Config::load()['remote_ranges'])['ranges']);
    }

    /** Sans réseau déclaré dans GLPI, une adresse privée n'est pas signalée : rien n'est deviné. */
    public function hasDeclared(): bool
    {
        return $this->declared !== [];
    }

    /**
     * Ce qu'il faut afficher pour une adresse. Le nom et le lien du réseau déclaré ne sont donnés
     * qu'à qui peut le lire.
     *
     * @return array{class: string, label: string, badge: string, outside: bool, network: string, network_url: string}
     */
    public function describe(string $address): array
    {
        $result = NetworkAddress::classify($address, $this->declared, $this->remote);
        $class = $result['class'];
        $outside = $class === NetworkAddress::PUBLIC
            || ($class === NetworkAddress::LOCAL && $this->hasDeclared());
        $network = $result['network'] === null ? ['name' => '', 'url' => ''] : $this->visible($result['network']);

        return [
            'class'       => $class,
            'label'       => Labels::networkClasses()[$class],
            'badge'       => match ($class) {
                NetworkAddress::DECLARED, NetworkAddress::REMOTE => 'ok',
                NetworkAddress::PUBLIC => 'danger',
                NetworkAddress::LOCAL  => $outside ? 'warning' : 'neutral',
                default                => 'neutral',
            },
            'outside'     => $outside,
            'network'     => $network['name'],
            'network_url' => $network['url'],
        ];
    }

    /** @return array{name: string, url: string} */
    private function visible(int $id): array
    {
        return $this->visible[$id] ??= (new IPNetwork())->can($id, READ)
            ? ['name' => $this->names[$id], 'url' => IPNetwork::getFormURLWithID($id)]
            : ['name' => '', 'url' => ''];
    }
}
