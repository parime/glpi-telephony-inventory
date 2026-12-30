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
use GlpiPlugin\Telephonyinventory\ImportUpload;
use GlpiPlugin\Telephonyinventory\IpbxSource;
use GlpiPlugin\Telephonyinventory\Labels;
use GlpiPlugin\Telephonyinventory\LineImporter;
use GlpiPlugin\Telephonyinventory\LineInventory;
use GlpiPlugin\Telephonyinventory\LineSource;
use GlpiPlugin\Telephonyinventory\MenuPage;
use GlpiPlugin\Telephonyinventory\PhoneImporter;
use GlpiPlugin\Telephonyinventory\PhoneInventory;
use GlpiPlugin\Telephonyinventory\PluginVersion;
use GlpiPlugin\Telephonyinventory\ScheduledImport;
use GlpiPlugin\Telephonyinventory\Tests\Unit\Fixtures\FakeYeastar;
use GlpiPlugin\Telephonyinventory\YeastarClient;

require_once __DIR__ . '/../Unit/Fixtures/FakeYeastar.php';

/**
 * Issue #54 : import des téléphones, extensions, trunks et numéros publics d'un Yeastar série P (faux
 * serveur d'après la documentation officielle), relance sans doublon, aperçu relu depuis la session,
 * secret chiffré et jamais rendu. Données fictives, aucun libellé traduit comparé.
 */
final class YeastarImportTest extends IntegrationTestCase
{
    private const SOURCE = PhoneImporter::SOURCE_YEASTAR;

    protected function setUp(): void
    {
        parent::setUp();
        $_SESSION['glpiactive_entity'] = 0;
        $this->withPluginRight(ALLSTANDARDRIGHT);
    }

    protected function tearDown(): void
    {
        ImportUpload::forget();
        parent::tearDown();
    }

    private static function client(FakeYeastar $server): YeastarClient
    {
        return new YeastarClient(
            FakeYeastar::URL,
            FakeYeastar::CLIENT_ID,
            FakeYeastar::SECRET,
            YeastarClient::EDITION_APPLIANCE,
            false,
            $server->transport()
        );
    }

    /** @return array<string, mixed> aperçu gardé en session, puis importé */
    private static function import(FakeYeastar $server): array
    {
        $read = IpbxSource::read(self::SOURCE, self::client($server));
        $stored = ImportUpload::get(ImportUpload::store($read['content'], $read['filename'], 0, $read['source']));
        $records = ImportUpload::records((array) $stored);

        return (new PhoneImporter(0))->apply($records['records'], self::SOURCE, $read['filename'], $records['rejected']);
    }

    public function testCreatesThePhonesThenAgainWithoutDuplicate(): void
    {
        $server = FakeYeastar::documented();
        $first = self::import($server);
        $this->assertSame(6, $first['created']);
        $this->assertSame(4, $first['rejected']);
        $phones = countElementsInTable('glpi_phones');

        $phonesId = PhoneInventory::phoneForSourceKey('yeastar:2000');
        $row = PhoneInventory::forPhone($phonesId);
        $this->assertSame(
            ['80:5e:c0:54:00:01', '192.0.2.61', '96.86.0.70', '2000', self::SOURCE],
            [$row['mac'], $row['ip'], $row['firmware'], $row['extension'], $row['source']]
        );
        $phone = new \Phone();
        $this->assertTrue($phone->getFromDB($phonesId));
        $this->assertSame('Alice Martin', $phone->fields['name']);
        $this->assertSame('SIP-T54W', \Dropdown::getDropdownName('glpi_phonemodels', (int) $phone->fields['phonemodels_id']));

        // Un poste retiré de Yeastar reste dans GLPI.
        array_pop($server->data['extension/list']);
        unset($server->data['phone/search'][3]);
        $server->data['phone/search'] = array_values($server->data['phone/search']);
        $again = self::import($server);
        $this->assertSame(0, $again['created']);
        $this->assertSame($phones, countElementsInTable('glpi_phones'));
    }

    public function testTheScheduledImportReadsYeastar(): void
    {
        \Config::setConfigurationValues('plugin:telephonyinventory', ['yeastar_auto_create' => '1', 'yeastar_auto_entity' => '0']);
        $server = FakeYeastar::documented();
        $result = ScheduledImport::run(self::SOURCE, self::client($server));

        $this->assertSame([ScheduledImport::STATUS_DONE, 6], [$result['status'], $result['created']]);
        $this->assertNotNull(ScheduledImport::task(self::SOURCE));
        $server->answers['phone/search'] = FakeYeastar::json(['errcode' => 10005]);
        $this->assertSame(YeastarClient::ERROR_PERMISSION, ScheduledImport::run(self::SOURCE, self::client($server))['error']);
    }

    public function testTrunksAndNumbersBecomeLinesOnce(): void
    {
        $read = LineSource::read(self::SOURCE, self::client(FakeYeastar::documented()));
        $this->assertSame('lines:yeastar', $read['source']);
        $records = LineSource::records($read);
        $import = static fn (): array => (new LineImporter(0))->apply($records['records'], self::SOURCE, $read['filename'], $records['rejected']);

        $this->assertSame(12, $import()['created']);
        $did = LineInventory::forKey('yeastar:did:5503301');
        $this->assertSame(['yeastar:trunk:27', 'extension', '2000'], [$did['trunk_key'], $did['dest_type'], $did['dest_number']]);
        $again = $import();
        $this->assertSame([0, 12], [$again['created'], $again['unchanged']]);
    }

    public function testEveryFailureHasALabel(): void
    {
        $errors = Labels::sourceErrors();
        foreach ((new \ReflectionClass(YeastarClient::class))->getConstants() as $name => $code) {
            if (str_starts_with($name, 'ERROR_')) {
                $this->assertNotSame('', $errors[$code] ?? '', $name);
            }
        }
    }

    public function testTheSecretIsEncryptedAndNeverRendered(): void
    {
        global $DB;

        $render = static fn (): string => TemplateRenderer::getInstance()
            ->render('@telephonyinventory/menu.html.twig', MenuPage::data(MenuPage::TAB_IMPORT));
        $this->assertStringNotContainsString('name="yeastar"', $render());

        Config::save([
            'yeastar_edition' => 'cloud', 'yeastar_url' => ' https://pbx.example.org/openapi/v1.0/ ',
            'yeastar_client_id' => FakeYeastar::CLIENT_ID . "\r\n", 'yeastar_client_secret' => FakeYeastar::SECRET,
            'yeastar_lines' => '1',
        ]);
        $values = Config::load();
        $this->assertSame(
            ['cloud', 'https://pbx.example.org', FakeYeastar::CLIENT_ID, '0'],
            [$values['yeastar_edition'], $values['yeastar_url'], $values['yeastar_client_id'], $values['yeastar_allow_http']]
        );
        $stored = '';
        $where = ['context' => 'plugin:telephonyinventory', 'name' => 'yeastar_client_secret'];
        foreach ($DB->request(['FROM' => 'glpi_configs', 'WHERE' => $where]) as $row) {
            $stored = (string) $row['value'];
        }
        $this->assertNotSame('', $stored);
        $this->assertStringNotContainsString(FakeYeastar::SECRET, $stored);
        $this->assertSame(FakeYeastar::SECRET, Config::yeastarSecret());
        $this->assertContains('yeastar_client_secret', Config::SECURED);
        $this->assertSame('pbx.example.org', YeastarClient::fromConfig()->host());

        $display = Config::forDisplay();
        $this->assertArrayNotHasKey('yeastar_client_secret', $display);
        $html = TemplateRenderer::getInstance()->render('@telephonyinventory/config.html.twig', [
            'values' => $display, 'version' => PLUGIN_TELEPHONYINVENTORY_VERSION,
            'plugin_version' => (new PluginVersion('telephonyinventory', 'parime/glpi-telephony-inventory', PLUGIN_TELEPHONYINVENTORY_VERSION))->status(false),
        ]);
        foreach (['edition', 'url', 'client_id', 'client_secret', 'forget_secret', 'allow_http', 'lines'] as $field) {
            $this->assertMatchesRegularExpression('/name=["\']yeastar_' . $field . '["\']/', $html);
        }
        $this->assertStringNotContainsString(FakeYeastar::SECRET, $html);
        $this->assertLessThanOrEqual(7, substr_count($html, 'data-bs-toggle="tab"'));

        $page = $render();
        $this->assertStringContainsString('name="yeastar"', $page);
        $this->assertStringContainsString('name="yeastar_numbers"', $page);
        Config::save(['yeastar_edition' => 'autre', 'yeastar_url' => 'https://pbx.example.org', 'yeastar_forget_secret' => '1']);
        $this->assertSame(['appliance', ''], [Config::load()['yeastar_edition'], Config::yeastarSecret()]);
    }
}
