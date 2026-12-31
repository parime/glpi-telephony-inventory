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

namespace GlpiPlugin\Telephonyinventory\Tests\Integration;

use GlpiPlugin\Telephonyinventory\CsvReader;
use GlpiPlugin\Telephonyinventory\PhoneImporter;
use GlpiPlugin\Telephonyinventory\PhoneInventory;
use GlpiPlugin\Telephonyinventory\PhoneSearch;
use Glpi\Search\SearchEngine;
use Phone;

/**
 * Issue #91 : colonnes et critères IPBX de la liste native des téléphones. Droit de lecture du plugin,
 * vraie recherche de GLPI (filtre, affichage) et lien vers les postes absents. Données fictives.
 */
final class PhoneSearchTest extends IntegrationTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $_SESSION['glpiactive_entity'] = 0;
        $_SESSION['glpilist_limit'] = 50;
        $_SESSION['glpishowallentities'] = 0;
        $_SESSION['glpiparententities'] = [0];
        $_SESSION['glpiparententities_string'] = "'0'";
        $this->withPluginRight(ALLSTANDARDRIGHT);
    }

    /**
     * @param array<int|string, mixed> $params
     * @return array<int, array<string, mixed>> lignes par téléphone
     */
    private static function search(array $params): array
    {
        $data = SearchEngine::getData(Phone::class, ['reset' => 'reset', 'start' => 0] + $params);
        $rows = [];
        foreach ($data['data']['rows'] ?? [] as $row) {
            $rows[(int) $row['raw']['id']] = $row;
        }

        return $rows;
    }

    public function testTheOptionsNeedThePluginReadRight(): void
    {
        $ids = range(PhoneSearch::EXTENSION, PhoneSearch::LAST_REGISTRATION);
        $this->assertSame($ids, array_values(array_filter(array_column(PhoneSearch::options(), 'id'), 'is_int')));
        $this->assertSame(PhoneSearch::options(), plugin_telephonyinventory_getAddSearchOptionsNew('Phone'));
        $this->assertSame([], plugin_telephonyinventory_getAddSearchOptionsNew('Computer'));

        $this->withPluginRight(0);
        $this->assertSame([], PhoneSearch::options());
    }

    public function testThePhoneListFiltersAndShowsTheIpbxFields(): void
    {
        $recent = date('Y-m-d H:i:s', time() - DAY_TIMESTAMP);
        $old = date('Y-m-d H:i:s', time() - 60 * DAY_TIMESTAMP);
        $csv = "mac;name;firmware;ip;extension;last registration\n"
            . "02:1a:2b:3c:4d:91;PHPUnit liste A;6.3.91;192.0.2.91;79191;{$recent}\n"
            . "02:1a:2b:3c:4d:92;PHPUnit liste B;6.3.92;192.0.2.92;79192;{$old}\n"
            . "02:1a:2b:3c:4d:93;PHPUnit liste C;;;79193;\n";
        (new PhoneImporter(0))->apply(CsvReader::read($csv)['records'], PhoneImporter::SOURCE_CSV, 'liste.csv');
        [$a, $b, $c] = array_map(
            PhoneInventory::phoneForMac(...),
            ['02:1a:2b:3c:4d:91', '02:1a:2b:3c:4d:92', '02:1a:2b:3c:4d:93']
        );

        $rows = self::search(['criteria' => [
            ['field' => PhoneSearch::EXTENSION, 'searchtype' => 'contains', 'value' => '^79191$'],
            ['link' => 'AND', 'field' => PhoneSearch::FIRMWARE, 'searchtype' => 'contains', 'value' => '6.3.91'],
        ]]);
        $this->assertSame([$a], array_keys($rows));
        $this->assertStringContainsString('6.3.91', json_encode($rows[$a]['raw'], JSON_THROW_ON_ERROR));

        parse_str((string) parse_url(PhoneSearch::absentUrl(30), PHP_URL_QUERY), $query);
        $absent = array_keys(self::search($query));
        $this->assertContains($b, $absent);
        $this->assertNotContains($a, $absent);
        // Jamais vu par un IPBX : statut inconnu, pas absent.
        $this->assertNotContains($c, $absent);
    }
}
