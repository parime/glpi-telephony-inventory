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

use Glpi\Application\View\TemplateRenderer;
use GlpiPlugin\Telephonyinventory\Config;
use GlpiPlugin\Telephonyinventory\FirmwareExport;
use GlpiPlugin\Telephonyinventory\Install\Installer;
use GlpiPlugin\Telephonyinventory\MenuPage;
use GlpiPlugin\Telephonyinventory\NetworkAddress;
use GlpiPlugin\Telephonyinventory\NetworkView;
use GlpiPlugin\Telephonyinventory\PhoneImporter;
use GlpiPlugin\Telephonyinventory\PhoneRecord;
use GlpiPlugin\Telephonyinventory\PhoneTab;

/**
 * Issue #56 : postes hors réseaux connus. Réseaux IP de GLPI dans les entités lisibles, plages de
 * télétravail, export, écrans et notification après import. Adresses de documentation ou privées.
 */
final class NetworkTest extends IntegrationTestCase
{
    private int $child = 0;

    /** @var array<string, int> */
    private array $phones = [];

    protected function setUp(): void
    {
        parent::setUp();
        global $DB;

        $_SESSION['glpi_currenttime'] = '2026-03-10 09:00:00';
        $_SESSION['glpiactive_entity'] = 0;
        $this->withPluginRight(ALLSTANDARDRIGHT);
        // Seuls les réseaux de ce test comptent (suppression annulée avec la transaction).
        $DB->delete('glpi_ipnetworks', ['id' => ['>', 0]]);
        $this->child = (int) (new \Entity())->add(['name' => 'PHPUnit réseaux', 'entities_id' => 0]);
        $this->entities([0, $this->child]);
        $ips = ['lan' => '10.56.0.5', 'other' => '192.168.56.5', 'public' => '198.51.100.56', 'remote' => '203.0.113.5', 'none' => ''];
        foreach ($ips as $key => $ip) {
            $this->phones[$key] = (int) (new \Phone())->add(['name' => 'PHPUnit net ' . $key, 'entities_id' => 0]);
            $DB->insert(Installer::PHONES, ['phones_id' => $this->phones[$key], 'ip' => $ip, 'source' => 'csv']);
        }
    }

    /** @param list<int> $entities */
    private function entities(array $entities): void
    {
        $_SESSION['glpiactiveentities'] = $entities;
        $_SESSION['glpiactiveentities_string'] = implode(',', $entities);
    }

    private function network(string $cidr, int $entity = 0): void
    {
        $id = (new \IPNetwork())->add([
            'name' => 'PHPUnit ' . $cidr, 'network' => $cidr, 'gateway' => '', 'entities_id' => $entity,
        ]);
        $this->assertGreaterThan(0, (int) $id);
    }

    /** @return array<string, string> classe par poste de ce test */
    private function classes(): array
    {
        $byId = array_column(NetworkView::rows(), 'class', 'phones_id');

        return array_map(static fn (int $id): string => $byId[$id] ?? '', $this->phones);
    }

    /** @return list<int> postes de ce test listés par défaut */
    private function outside(): array
    {
        $ids = array_map('intval', array_column(NetworkView::apply(NetworkView::rows(), NetworkView::filters([])), 'phones_id'));

        return array_values(array_intersect($this->phones, $ids));
    }

    public function testWithoutAnyDeclaredNetworkOnlyPublicAddressesAreReported(): void
    {
        $this->assertSame([$this->phones['public'], $this->phones['remote']], $this->outside());
        $this->assertSame(NetworkAddress::LOCAL, $this->classes()['lan']);
        $this->assertSame(NetworkAddress::UNKNOWN, $this->classes()['none']);
    }

    public function testDeclaredNetworksOfReadableEntitiesAndRemoteRanges(): void
    {
        $this->network('10.56.0.0/24');
        $this->network('192.168.56.0/24', $this->child);
        Config::save(['remote_ranges' => "203.0.113.0/24\nabc"]);
        $this->assertSame('203.0.113.0/24', Config::load()['remote_ranges']);
        $this->assertSame([
            'lan' => NetworkAddress::DECLARED, 'other' => NetworkAddress::DECLARED,
            'public' => NetworkAddress::PUBLIC, 'remote' => NetworkAddress::REMOTE, 'none' => NetworkAddress::UNKNOWN,
        ], $this->classes());

        // Le réseau d'une entité non lisible ne compte pas.
        $this->entities([0]);
        $this->assertSame(NetworkAddress::LOCAL, $this->classes()['other']);
        $this->assertSame([$this->phones['other'], $this->phones['public']], $this->outside());

        // Sans droit de lecture des téléphones, rien n'est listé.
        $_SESSION['glpiactiveprofile']['phone'] = 0;
        $this->assertSame([], NetworkView::rows());
    }

    public function testScreensRenderEscapeAndExport(): void
    {
        global $DB;

        $this->network('10.56.0.0/24');
        $DB->update('glpi_phones', ['name' => '=1+1<script>alert(56)</script>'], ['id' => $this->phones['public']]);
        $this->assertSame(MenuPage::TAB_NETWORKS, MenuPage::tab('networks'));

        $html = TemplateRenderer::getInstance()->render(
            '@telephonyinventory/menu.html.twig',
            MenuPage::data(MenuPage::TAB_NETWORKS, '', ['class' => 'all'])
        );
        $this->assertStringContainsString('networks.export.php?class=all', $html);
        $this->assertStringContainsString('10.56.0.5', $html);
        $this->assertStringContainsString('PHPUnit 10.56.0.0/24', $html);
        $this->assertStringNotContainsString('<script>alert(56)</script>', $html);

        $list = TemplateRenderer::getInstance()->render(
            '@telephonyinventory/menu.html.twig',
            MenuPage::data(MenuPage::TAB_PHONES)
        );
        $this->assertStringContainsString('198.51.100.56', $list);
        $this->assertSame(NetworkAddress::PUBLIC, PhoneTab::data($this->phones['public'])['network']['class']);

        $csv = FirmwareExport::csv(NetworkView::lines(NetworkView::apply(NetworkView::rows(), NetworkView::filters([]))));
        $this->assertStringContainsString("'=1+1", $csv);
        $this->assertStringNotContainsString('10.56.0.5', $csv);

        $config = TemplateRenderer::getInstance()->render('@telephonyinventory/config.html.twig', [
            'values'          => Config::forDisplay(),
            'firmware_models' => [],
            'plugin_version'  => ['installed' => '0', 'latest' => null, 'state' => 'unknown', 'reason' => null,
                'checked_at' => null],
        ]);
        $this->assertStringContainsString('name="remote_ranges"', $config);
        $this->assertStringContainsString('name="public_notify"', $config);
    }

    public function testNotificationOnlyWhenAPhoneAppearsFromAPublicAddress(): void
    {
        global $CFG_GLPI;

        $saved = $CFG_GLPI;
        $CFG_GLPI['use_notifications'] = 1;
        $CFG_GLPI['notifications_mailing'] = 1;
        $CFG_GLPI['admin_email'] = 'admin@example.org';
        $queued = static fn (): int => countElementsInTable('glpi_queuednotifications', ['itemtype' => \GlpiPlugin\Telephonyinventory\Import::class]);
        $import = static function (string $ip): void {
            (new PhoneImporter(0))->apply(
                [new PhoneRecord(1, null, 'PHPUNIT56', 'PHPUnit nomade', '', '', '', $ip, '', '', '', null)],
                PhoneImporter::SOURCE_CSV,
                'test.csv'
            );
        };
        $before = $queued();

        $import('198.51.100.10');
        $this->assertSame($before, $queued(), 'Off by default');

        \Config::setConfigurationValues('plugin:telephonyinventory', ['public_notify' => '1']);
        $import('10.0.0.10');
        $this->assertSame($before, $queued());
        $import('198.51.100.11');
        $this->assertSame($before + 1, $queued());
        $import('198.51.100.12');
        $this->assertSame($before + 1, $queued(), 'Already on a public address');
        $CFG_GLPI = $saved;
    }
}
