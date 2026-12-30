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
use GlpiPlugin\Telephonyinventory\CsvReader;
use GlpiPlugin\Telephonyinventory\ImportUpload;
use GlpiPlugin\Telephonyinventory\MenuPage;
use GlpiPlugin\Telephonyinventory\PhoneImporter;
use GlpiPlugin\Telephonyinventory\PhoneInventory;
use GlpiPlugin\Telephonyinventory\PluginVersion;
use GlpiPlugin\Telephonyinventory\ThreeCxReader;

/**
 * Issue #36 : import des postes SIP lus dans l'API de configuration de 3CX. Création avec adresse
 * MAC, adresse IP, fabricant, modèle, firmware, User-Agent et extension, réimport sans doublon,
 * téléphone d'un fichier CSV complété par son adresse MAC, aperçu relu depuis la session, réglages :
 * clé d'API chiffrée et jamais rendue. Données fictives, aucun libellé traduit comparé.
 */
final class ThreeCxImportTest extends IntegrationTestCase
{
    private const API_KEY = 'phpunit-3cx-fictif-7c21';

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

    /** @return array{devices: list<array<string, mixed>>, users: list<array<string, mixed>>} */
    private static function inventory(int $id, string $mac, string $number, string $ip = '192.0.2.71'): array
    {
        return [
            'devices' => [[
                'Id' => $id,
                'Registrar' => [
                    'MAC' => $mac, 'IpAddress' => $ip, 'Vendor' => 'PHPUnit 3CX Yealink', 'Model' => 'PHPUnit 3CX T54W',
                    'FirmwareVersion' => '96.86.0.71', 'UserAgent' => 'Yealink SIP-T54W 96.86.0.71',
                ],
                'DN' => ['Id' => 7, 'Number' => $number, 'Name' => 'Poste ' . $number, 'Type' => 'Extension'],
            ]],
            'users' => [['Id' => 7, 'FirstName' => 'PHPUnit', 'LastName' => 'Trois CX', 'Number' => $number, 'EmailAddress' => '']],
        ];
    }

    /**
     * @param array<string, mixed> $inventory
     * @return array<string, mixed>
     */
    private static function import(array $inventory): array
    {
        return (new PhoneImporter(0))->apply(
            ThreeCxReader::read($inventory)['records'],
            PhoneImporter::SOURCE_3CX,
            '3CX pbx.example.org'
        );
    }

    private static function mac(int $n): string
    {
        return implode(':', str_split(sprintf('02bb%08x', $n), 2));
    }

    public function testCreatesThePhoneFromTheSipDeviceThenAgainWithoutDuplicate(): void
    {
        $n = mt_rand(1, 0xFFFFFF);
        $id = mt_rand(1000000000, 2147483647);
        $number = (string) (60000 + $n % 9999);
        $result = self::import(self::inventory($id, self::mac($n), $number));

        $this->assertSame(1, $result['created']);
        $phonesId = PhoneInventory::phoneForSourceKey('3cx:' . $id);
        $row = PhoneInventory::forPhone($phonesId);
        $this->assertSame(self::mac($n), $row['mac']);
        $this->assertSame('192.0.2.71', $row['ip']);
        $this->assertSame('96.86.0.71', $row['firmware']);
        $this->assertSame('Yealink SIP-T54W 96.86.0.71', $row['user_agent']);
        $this->assertSame($number, $row['extension']);
        $this->assertSame(PhoneImporter::SOURCE_3CX, $row['source']);
        $phone = new \Phone();
        $this->assertTrue($phone->getFromDB($phonesId));
        $this->assertSame('PHPUnit Trois CX', $phone->fields['name']);
        $this->assertSame('PHPUnit 3CX Yealink', \Dropdown::getDropdownName('glpi_manufacturers', (int) $phone->fields['manufacturers_id']));
        $this->assertSame('PHPUnit 3CX T54W', \Dropdown::getDropdownName('glpi_phonemodels', (int) $phone->fields['phonemodels_id']));

        $again = self::import(self::inventory($id, self::mac($n), $number));
        $this->assertSame(
            ['created' => 0, 'updated' => 0, 'unchanged' => 1],
            array_intersect_key($again, array_flip(['created', 'updated', 'unchanged']))
        );

        $moved = self::import(self::inventory($id, self::mac($n), $number, '192.0.2.72'));
        $this->assertSame(1, $moved['updated']);
        $this->assertSame('192.0.2.72', PhoneInventory::forPhone($phonesId)['ip']);
    }

    public function testCompletesThePhoneOfTheSameMacAddress(): void
    {
        $n = mt_rand(1, 0xFFFFFF);
        $mac = self::mac($n);
        $csv = CsvReader::read("mac;name;manufacturer\n{$mac};PHPUnit poste CSV 3CX;PHPUnit Telecom 3CX\n");
        (new PhoneImporter(0))->apply($csv['records'], PhoneImporter::SOURCE_CSV, 'postes.csv');
        $phonesId = PhoneInventory::phoneForMac($mac);
        $this->assertGreaterThan(0, $phonesId);
        $phones = countElementsInTable('glpi_phones');

        $result = self::import(self::inventory(mt_rand(1000000000, 2147483647), str_replace(':', '', strtoupper($mac)), '6123'));

        $this->assertSame(['created' => 0, 'updated' => 1], array_intersect_key($result, array_flip(['created', 'updated'])));
        $this->assertSame($phones, countElementsInTable('glpi_phones'));
        $phone = new \Phone();
        $this->assertTrue($phone->getFromDB($phonesId));
        $this->assertSame('PHPUnit poste CSV 3CX', $phone->fields['name'], 'name of GLPI kept');
        $this->assertSame('PHPUnit Telecom 3CX', \Dropdown::getDropdownName('glpi_manufacturers', (int) $phone->fields['manufacturers_id']));
        $this->assertSame('6123', PhoneInventory::forPhone($phonesId)['extension']);
    }

    public function testThePreviewIsReadAgainFromTheSession(): void
    {
        $inventory = self::inventory(3601, '02:bb:00:00:00:01', '6401');
        $inventory['devices'][0]['DN']['Name'] = '<script>x3cx</script>';
        $inventory['users'] = [];
        $token = ImportUpload::store((string) json_encode($inventory), '3CX pbx.example.org', 0, PhoneImporter::SOURCE_3CX);

        $records = ImportUpload::records(ImportUpload::get($token))['records'];
        $this->assertSame(['3cx:3601'], array_map(static fn ($r): string => $r->key(), $records));
        $html = TemplateRenderer::getInstance()->render('@telephonyinventory/menu.html.twig', MenuPage::data(MenuPage::TAB_IMPORT, $token));
        $this->assertStringContainsString('name="confirm"', $html);
        $this->assertStringNotContainsString('<script>x3cx</script>', $html);
    }

    public function testTheApiKeyIsEncryptedAndNeverRendered(): void
    {
        global $DB;

        Config::save([
            'threecx_url' => ' https://pbx.example.org/ ', 'threecx_client_id' => "glpi_inventaire\r\n",
            'threecx_client_secret' => self::API_KEY,
        ]);
        $values = Config::load();
        $this->assertSame('https://pbx.example.org', $values['threecx_url']);
        $this->assertSame('glpi_inventaire', $values['threecx_client_id']);
        $this->assertSame('0', $values['threecx_allow_http']);
        $stored = '';
        foreach ($DB->request(['FROM' => 'glpi_configs', 'WHERE' => ['context' => 'plugin:telephonyinventory', 'name' => 'threecx_client_secret']]) as $row) {
            $stored = (string) $row['value'];
        }
        $this->assertNotSame('', $stored);
        $this->assertStringNotContainsString(self::API_KEY, $stored);
        $this->assertSame(self::API_KEY, Config::threecxSecret());
        $this->assertTrue(MenuPage::data(MenuPage::TAB_IMPORT)['threecx_ready']);

        Config::save([
            'threecx_url' => 'http://pbx.lab:5000/xapi/v1/', 'threecx_client_id' => 'glpi_inventaire', 'threecx_allow_http' => '1',
            'threecx_client_secret' => self::API_KEY,
        ]);
        Config::save(['threecx_url' => 'http://pbx.lab:5000', 'threecx_client_id' => 'glpi_inventaire', 'threecx_allow_http' => '1']);
        $this->assertSame(self::API_KEY, Config::threecxSecret(), 'empty field keeps the API key');
        $this->assertSame('http://pbx.lab:5000', Config::load()['threecx_url'], 'API path removed from the address');
        $this->assertSame('1', Config::load()['threecx_allow_http']);
        $display = Config::forDisplay();
        $this->assertArrayNotHasKey('threecx_client_secret', $display);
        $this->assertSame('1', $display['threecx_has_secret']);
        $config = TemplateRenderer::getInstance()->render('@telephonyinventory/config.html.twig', [
            'values' => $display, 'version' => PLUGIN_TELEPHONYINVENTORY_VERSION,
            'plugin_version' => (new PluginVersion('telephonyinventory', 'parime/glpi-telephony-inventory', PLUGIN_TELEPHONYINVENTORY_VERSION))->status(false),
        ]);
        $this->assertStringContainsString('name="threecx_client_secret"', $config);
        $this->assertStringContainsString('name="threecx_forget_secret"', $config);
        $this->assertStringContainsString('name="threecx_client_id"', $config);
        $this->assertStringNotContainsString(self::API_KEY, $config);
        $this->assertStringContainsString(
            'name="threecx"',
            TemplateRenderer::getInstance()->render('@telephonyinventory/menu.html.twig', MenuPage::data(MenuPage::TAB_IMPORT))
        );

        Config::save(['threecx_url' => 'http://pbx.lab:5000', 'threecx_forget_secret' => '1']);
        $this->assertSame('', Config::threecxSecret());
        $this->assertFalse(MenuPage::data(MenuPage::TAB_IMPORT)['threecx_ready']);
    }
}
