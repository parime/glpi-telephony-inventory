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
use GlpiPlugin\Telephonyinventory\CucmClient;
use GlpiPlugin\Telephonyinventory\CucmReader;
use GlpiPlugin\Telephonyinventory\ImportJournal;
use GlpiPlugin\Telephonyinventory\ImportUpload;
use GlpiPlugin\Telephonyinventory\IpbxSource;
use GlpiPlugin\Telephonyinventory\Labels;
use GlpiPlugin\Telephonyinventory\MenuPage;
use GlpiPlugin\Telephonyinventory\PhoneImporter;
use GlpiPlugin\Telephonyinventory\PhoneInventory;
use GlpiPlugin\Telephonyinventory\PhoneRecord;
use GlpiPlugin\Telephonyinventory\PluginVersion;
use GlpiPlugin\Telephonyinventory\ScheduledImport;
use GlpiPlugin\Telephonyinventory\Tests\Unit\Fixtures\FakeCucm;

require_once __DIR__ . '/../Unit/Fixtures/FakeCucm.php';

/**
 * Issue #52 : import des téléphones de Cisco CUCM dans GLPI, contre le faux serveur FakeCucm : création,
 * réimport sans doublon, rien d'effacé, rapprochement par adresse MAC puis extension, RisPort70 en
 * échec, réglages. Données fictives, aucun libellé traduit comparé.
 */
final class CucmImportTest extends IntegrationTestCase
{
    private const SOURCE = PhoneImporter::SOURCE_CUCM;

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

    private static function client(FakeCucm $server): CucmClient
    {
        return new CucmClient(
            FakeCucm::URL,
            FakeCucm::USER,
            FakeCucm::PASSWORD,
            $server->version,
            $server->transport(),
            $server->clock(),
            $server->pause()
        );
    }

    /** Lit le faux serveur et garde l'aperçu en session ; renvoie son jeton. */
    private static function preview(FakeCucm $server): string
    {
        $read = IpbxSource::read(self::SOURCE, self::client($server));

        return ImportUpload::store($read['content'], $read['filename'], 0, $read['source']);
    }

    /** @return array<string, mixed> */
    private static function import(FakeCucm $server): array
    {
        $records = ImportUpload::records((array) ImportUpload::get(self::preview($server)));

        return (new PhoneImporter(0))->apply($records['records'], self::SOURCE, 'Cisco CUCM', $records['rejected']);
    }

    private static function known(string $extension, ?string $mac, string $key): int
    {
        (new PhoneImporter(0))->apply([new PhoneRecord(
            line: 1,
            mac: $mac,
            serial: '',
            name: 'PHPUnit ' . $key,
            manufacturer: '',
            model: '',
            firmware: '',
            ip: null,
            extension: $extension,
            user: '',
            location: '',
            lastRegistration: null,
            sourceKey: $key,
        )], PhoneImporter::SOURCE_FREEPBX, 'PHPUnit');

        return PhoneInventory::phoneForSourceKey($key);
    }

    public function testCreatesThenKeepsWhatCucmNoLongerGives(): void
    {
        $server = FakeCucm::documented();
        $first = self::import($server);
        $this->assertSame([4, 0, 1], [$first['created'], $first['updated'], $first['rejected']]);
        $phonesId = PhoneInventory::phoneForSourceKey('cucm:sep00005e005301');
        $row = (array) PhoneInventory::forPhone($phonesId);
        $this->assertSame(
            ['00:00:5e:00:53:01', '192.0.2.61', 'sip8845_65.14-2-1-0001-14', '5201', self::SOURCE],
            [$row['mac'], $row['ip'], $row['firmware'], $row['extension'], $row['source']]
        );
        $phones = countElementsInTable('glpi_phones');

        // RisPort70 en échec et un téléphone retiré de CUCM : rien n'est effacé ni créé.
        $server->answers['selectCmDeviceExt'] = FakeCucm::fault('rate');
        unset($server->phones['SEP00005E005303']);
        $again = self::import($server);
        $this->assertSame([0, 0, 3, 1], [$again['created'], $again['updated'], $again['unchanged'], $again['rejected']]);
        $this->assertSame($phones, countElementsInTable('glpi_phones'));
        $after = (array) PhoneInventory::forPhone($phonesId);
        $this->assertSame([$row['ip'], $row['last_registration']], [$after['ip'], $after['last_registration']]);
        $this->assertSame(
            CucmReader::NOTICE_STATUS_FAILED,
            ImportJournal::latest()[0]['detail_lines'][0]['reason'],
            'the import log says that the registration was not read'
        );
    }

    public function testMatchesByMacThenByExtensionWithoutKnownMac(): void
    {
        $byMac = self::known('8801', '00:00:5e:00:53:01', 'freepbx:8801');
        $byExtension = self::known('5202', null, 'freepbx:5202');
        $otherPhone = self::known('5203', '00:00:5e:00:53:99', 'freepbx:5203');
        $result = self::import(FakeCucm::documented());

        $this->assertSame([2, 2], [$result['created'], $result['updated']]);
        $this->assertSame($byMac, PhoneInventory::phoneForSourceKey('cucm:sep00005e005301'));
        $this->assertSame($byExtension, PhoneInventory::phoneForSourceKey('cucm:sep00005e005302'));
        $this->assertNotSame($otherPhone, PhoneInventory::phoneForSourceKey('cucm:sep00005e005303'));
        $this->assertSame('00:00:5e:00:53:99', PhoneInventory::forPhone($otherPhone)['mac'] ?? '');
    }

    public function testThePreviewSaysWhatWasNotRead(): void
    {
        $server = FakeCucm::documented();
        $server->phones['SEP00005E005301']['description'] = '<script>x</script>';
        $server->answers['selectCmDeviceExt'] = ['status' => 403, 'body' => ''];
        $token = self::preview($server);
        $phones = countElementsInTable('glpi_phones');
        $html = TemplateRenderer::getInstance()
            ->render('@telephonyinventory/menu.html.twig', MenuPage::data(MenuPage::TAB_IMPORT, $token));

        $this->assertStringContainsString(htmlescape(Labels::reasons()[CucmReader::NOTICE_STATUS_ACCESS]), $html);
        $this->assertStringContainsString('name="confirm"', $html);
        $this->assertStringNotContainsString('<script>x</script>', $html);
        $this->assertSame($phones, countElementsInTable('glpi_phones'), 'a preview writes nothing');
    }

    public function testTheScheduledImportReadsCucm(): void
    {
        \Config::setConfigurationValues('plugin:telephonyinventory', ['cucm_auto_create' => '1', 'cucm_auto_entity' => '0']);
        $server = FakeCucm::documented();
        $result = ScheduledImport::run(self::SOURCE, self::client($server));
        $this->assertSame([ScheduledImport::STATUS_DONE, 4, 1], [$result['status'], $result['created'], $result['rejected']]);

        $server->answers['listPhone'] = ['status' => 401, 'body' => ''];
        $failed = ScheduledImport::run(self::SOURCE, self::client($server));
        $this->assertSame(CucmClient::ERROR_AUTH, $failed['error']);
        foreach ((new \ReflectionClass(CucmClient::class))->getConstants() as $name => $code) {
            if (str_starts_with($name, 'ERROR_')) {
                $this->assertArrayHasKey($code, Labels::sourceErrors());
            }
        }
    }

    public function testSettingsAreCheckedAndThePasswordNeverRendered(): void
    {
        global $DB;

        $this->assertSame('https://cucm.example.org:8443', Config::cucmUrl(' https://cucm.example.org/axl/ '));
        $this->assertSame('https://cucm.example.org:9443', Config::cucmUrl('https://cucm.example.org:9443'));
        $this->assertSame('', Config::cucmUrl('cucm'));

        Config::save([
            'cucm_url' => 'https://cucm.example.org', 'cucm_username' => "glpi-lecture\r\n",
            'cucm_password' => FakeCucm::PASSWORD, 'cucm_version' => '1.0',
        ]);
        $values = Config::load();
        $this->assertSame(
            ['https://cucm.example.org:8443', 'glpi-lecture', CucmClient::DEFAULT_VERSION],
            [$values['cucm_url'], $values['cucm_username'], $values['cucm_version']]
        );
        $criteria = ['context' => 'plugin:telephonyinventory', 'name' => 'cucm_password'];
        foreach ($DB->request(['FROM' => 'glpi_configs', 'WHERE' => $criteria]) as $row) {
            $this->assertStringNotContainsString(FakeCucm::PASSWORD, (string) $row['value']);
        }
        $this->assertSame(FakeCucm::PASSWORD, Config::cucmPassword());
        $this->assertInstanceOf(CucmClient::class, IpbxSource::client(self::SOURCE));
        $this->assertTrue(MenuPage::data(MenuPage::TAB_IMPORT)['cucm_ready']);

        $display = Config::forDisplay();
        $this->assertArrayNotHasKey('cucm_password', $display);
        $version = new PluginVersion('telephonyinventory', 'parime/glpi-telephony-inventory', PLUGIN_TELEPHONYINVENTORY_VERSION);
        $html = TemplateRenderer::getInstance()->render('@telephonyinventory/config.html.twig', [
            'values' => $display, 'version' => PLUGIN_TELEPHONYINVENTORY_VERSION, 'plugin_version' => $version->status(false),
        ]);
        foreach (['cucm_url', 'cucm_username', 'cucm_password', 'cucm_version', 'cucm_forget_secret'] as $field) {
            $this->assertMatchesRegularExpression('/name=["\']' . $field . '["\']/', $html);
        }
        $this->assertStringNotContainsString(FakeCucm::PASSWORD, $html);
        $this->assertLessThanOrEqual(7, substr_count($html, 'data-bs-toggle="tab"'));
        $this->assertSame([self::SOURCE], IpbxSource::EXPERIMENTAL);
    }
}
