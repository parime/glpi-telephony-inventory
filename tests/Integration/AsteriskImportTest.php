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
use GlpiPlugin\Telephonyinventory\AmiClient;
use GlpiPlugin\Telephonyinventory\AmiReader;
use GlpiPlugin\Telephonyinventory\Config;
use GlpiPlugin\Telephonyinventory\CsvReader;
use GlpiPlugin\Telephonyinventory\FreePbxClient;
use GlpiPlugin\Telephonyinventory\FreePbxReader;
use GlpiPlugin\Telephonyinventory\ImportUpload;
use GlpiPlugin\Telephonyinventory\Labels;
use GlpiPlugin\Telephonyinventory\Install\Installer;
use GlpiPlugin\Telephonyinventory\MenuPage;
use GlpiPlugin\Telephonyinventory\PhoneImporter;
use GlpiPlugin\Telephonyinventory\PhoneInventory;
use GlpiPlugin\Telephonyinventory\PluginVersion;
use GlpiPlugin\Telephonyinventory\ThreeCxClient;
use GlpiPlugin\Telephonyinventory\ThreeCxReader;
use GlpiPlugin\Telephonyinventory\WazoClient;
use GlpiPlugin\Telephonyinventory\WazoReader;

/**
 * Issue #24 : import des contacts PJSIP lus par l'AMI d'Asterisk. Création avec fabricant, modèle,
 * firmware, adresse IP et User-Agent, réimport sans doublon, téléphone de FreePBX complété par son
 * extension, fiche existante jamais contredite, aperçu relu depuis la session, réglages : secret
 * chiffré et jamais rendu. Données fictives, dates fixes, aucun libellé traduit comparé.
 */
final class AsteriskImportTest extends IntegrationTestCase
{
    private const SECRET = 'phpunit-ami-fictif-91c2';
    private const READ_AT = '2026-03-10 09:00:00';

    protected function setUp(): void
    {
        parent::setUp();
        $_SESSION['glpi_currenttime'] = self::READ_AT;
        $_SESSION['glpiactive_entity'] = 0;
        $this->withPluginRight(ALLSTANDARDRIGHT);
    }

    protected function tearDown(): void
    {
        ImportUpload::forget();
        parent::tearDown();
    }

    /** @return array<string, string> */
    private static function contact(string $endpoint, string $ip, string $agent, string $status = 'Reachable'): array
    {
        return [
            'event' => 'ContactList', 'endpoint' => $endpoint, 'uri' => 'sip:' . $endpoint . '@' . $ip . ':5060',
            'useragent' => $agent, 'status' => $status,
        ];
    }

    /**
     * @param list<array<string, string>> $contacts
     * @return array<string, mixed>
     */
    private static function import(array $contacts): array
    {
        $read = AmiReader::read($contacts, self::READ_AT);

        return (new PhoneImporter(0))->apply($read['records'], PhoneImporter::SOURCE_ASTERISK, 'Asterisk pbx.example.org');
    }

    /** Chaque échec d'un IPBX a un message qui dit quoi faire, et chaque refus de lecture un motif. */
    public function testEveryReasonHasALabel(): void
    {
        $errors = Labels::sourceErrors();
        $reasons = Labels::reasons();
        foreach ([AmiClient::class, FreePbxClient::class, WazoClient::class, ThreeCxClient::class] as $class) {
            foreach ((new \ReflectionClass($class))->getConstants() as $name => $code) {
                if (str_starts_with($name, 'ERROR_')) {
                    $this->assertNotSame('', $errors[$code] ?? '', $class . '::' . $name);
                }
            }
        }
        foreach ([AmiReader::REJECT_ENDPOINT, FreePbxReader::REJECT_EXTENSION, FreePbxReader::REJECT_NO_DEVICE, WazoReader::REJECT_DEVICE, ThreeCxReader::REJECT_DEVICE] as $code) {
            $this->assertNotSame('', $reasons[$code] ?? '', $code);
        }
        $this->assertArrayHasKey('user_agent', Labels::fields());
    }

    public function testTheUserAgentColumnIsInstalled(): void
    {
        global $DB;

        $this->assertTrue($DB->fieldExists(Installer::PHONES, 'user_agent'));
    }

    public function testCreatesThePhoneFromTheContactThenAgainWithoutDuplicate(): void
    {
        $endpoint = (string) mt_rand(60000, 69999);
        $result = self::import([self::contact($endpoint, '192.0.2.41', 'Yealink SIP-T54W 96.86.0.70')]);

        $this->assertSame(1, $result['created']);
        $phonesId = PhoneInventory::phoneForSourceKey('asterisk:' . $endpoint);
        $row = PhoneInventory::forPhone($phonesId);
        $this->assertSame('192.0.2.41', $row['ip']);
        $this->assertSame('96.86.0.70', $row['firmware']);
        $this->assertSame('Yealink SIP-T54W 96.86.0.70', $row['user_agent']);
        $this->assertSame(self::READ_AT, $row['last_registration']);
        $this->assertSame(PhoneImporter::SOURCE_ASTERISK, $row['source']);
        $phone = new \Phone();
        $this->assertTrue($phone->getFromDB($phonesId));
        $this->assertSame($endpoint, $phone->fields['name']);
        $this->assertSame('Yealink', \Dropdown::getDropdownName('glpi_manufacturers', (int) $phone->fields['manufacturers_id']));
        $this->assertSame('T54W', \Dropdown::getDropdownName('glpi_phonemodels', (int) $phone->fields['phonemodels_id']));

        $again = self::import([self::contact($endpoint, '192.0.2.41', 'Yealink SIP-T54W 96.86.0.70')]);
        $this->assertSame(['created' => 0, 'updated' => 0, 'unchanged' => 1], array_intersect_key($again, array_flip(['created', 'updated', 'unchanged'])));
    }

    public function testCompletesTheFreePbxPhoneOfTheSameExtension(): void
    {
        $number = (string) mt_rand(50000, 59999);
        $freepbx = FreePbxReader::read([[
            'extensionId' => $number, 'user' => ['name' => 'PHPUnit Accueil'], 'coreDevice' => ['deviceId' => $number],
        ]]);
        (new PhoneImporter(0))->apply($freepbx['records'], PhoneImporter::SOURCE_FREEPBX, 'FreePBX pbx.example.org');
        $phonesId = PhoneInventory::phoneForSourceKey('freepbx:' . $number);
        $this->assertGreaterThan(0, $phonesId);
        $phones = countElementsInTable('glpi_phones');

        $result = self::import([self::contact($number, '192.0.2.42', 'snomD785/10.1.73.16')]);

        $this->assertSame(['created' => 0, 'updated' => 1], array_intersect_key($result, array_flip(['created', 'updated'])));
        $this->assertSame($phones, countElementsInTable('glpi_phones'));
        $row = PhoneInventory::forPhone($phonesId);
        $this->assertSame('192.0.2.42', $row['ip']);
        $this->assertSame($number, $row['extension']);
        $phone = new \Phone();
        $this->assertTrue($phone->getFromDB($phonesId));
        $this->assertSame('PHPUnit Accueil', $phone->fields['name'], 'name of GLPI kept');
        $this->assertSame('Snom', \Dropdown::getDropdownName('glpi_manufacturers', (int) $phone->fields['manufacturers_id']));
    }

    public function testNeverContradictsTheManufacturerAlreadyInGlpi(): void
    {
        $number = (string) mt_rand(40000, 49999);
        $csv = CsvReader::read("mac;manufacturer;model;extension\n00:1a:2b:3c:4d:b1;PHPUnit Telecom;PHPUnit ET-1;{$number}\n");
        (new PhoneImporter(0))->apply($csv['records'], PhoneImporter::SOURCE_CSV, 'postes.csv');
        $phonesId = PhoneInventory::phoneForMac('00:1a:2b:3c:4d:b1');

        $plan = (new PhoneImporter(0))->plan(AmiReader::read([self::contact($number, '192.0.2.43', 'Cisco-CP8865/14.2.1')], self::READ_AT)['records']);

        $this->assertSame($phonesId, $plan[0]['phones_id']);
        $this->assertArrayNotHasKey('manufacturer', $plan[0]['changes']);
        $this->assertArrayNotHasKey('model', $plan[0]['changes']);
        $this->assertSame('192.0.2.43', $plan[0]['changes']['ip'][1]);
        $this->assertSame('14.2.1', $plan[0]['changes']['firmware'][1]);
    }

    public function testThePreviewIsReadAgainFromTheSession(): void
    {
        $token = ImportUpload::store(
            (string) json_encode(['read_at' => self::READ_AT, 'contacts' => [
                self::contact('7401', '192.0.2.44', '<script>x</script>'),
                self::contact('7402', '192.0.2.45', 'Fanvil X4U 2.12.1', 'Unreachable'),
            ]]),
            'Asterisk pbx.example.org',
            0,
            PhoneImporter::SOURCE_ASTERISK
        );

        $records = ImportUpload::records(ImportUpload::get($token))['records'];
        $this->assertSame(['asterisk:7401', 'asterisk:7402'], array_map(static fn ($r): string => $r->key(), $records));
        $this->assertSame(self::READ_AT, $records[0]->lastRegistration);
        $this->assertNull($records[1]->lastRegistration);
        $html = TemplateRenderer::getInstance()->render('@telephonyinventory/menu.html.twig', MenuPage::data(MenuPage::TAB_IMPORT, $token));
        $this->assertStringContainsString('name="confirm"', $html);
        $this->assertStringNotContainsString('<script>x</script>', $html);
    }

    public function testTheSecretIsEncryptedAndNeverRendered(): void
    {
        global $DB;

        Config::save([
            'asterisk_host' => ' PBX.example.org ', 'asterisk_port' => '99999', 'asterisk_username' => "glpi-lecture\r\nAction: Originate",
            'asterisk_secret' => self::SECRET, 'asterisk_tls' => '1',
        ]);
        $values = Config::load();
        $this->assertSame('pbx.example.org', $values['asterisk_host']);
        $this->assertSame('5038', $values['asterisk_port']);
        $this->assertSame('glpi-lectureAction: Originate', $values['asterisk_username'], 'no line break kept');
        $this->assertSame('1', $values['asterisk_tls']);
        $stored = '';
        foreach ($DB->request(['FROM' => 'glpi_configs', 'WHERE' => ['context' => 'plugin:telephonyinventory', 'name' => 'asterisk_secret']]) as $row) {
            $stored = (string) $row['value'];
        }
        $this->assertNotSame('', $stored);
        $this->assertStringNotContainsString(self::SECRET, $stored);
        $this->assertSame(self::SECRET, Config::asteriskSecret());

        Config::save(['asterisk_host' => 'PBX.example.org', 'asterisk_port' => '5038', 'asterisk_username' => 'glpi-lecture', 'asterisk_tls' => '1']);
        $this->assertSame(self::SECRET, Config::asteriskSecret(), 'empty field keeps the secret');
        $display = Config::forDisplay();
        $this->assertArrayNotHasKey('asterisk_secret', $display);
        $this->assertSame('1', $display['asterisk_has_secret']);
        $config = TemplateRenderer::getInstance()->render('@telephonyinventory/config.html.twig', [
            'values' => $display, 'version' => PLUGIN_TELEPHONYINVENTORY_VERSION,
            'plugin_version' => (new PluginVersion('telephonyinventory', 'parime/glpi-telephony-inventory', PLUGIN_TELEPHONYINVENTORY_VERSION))->status(false),
        ]);
        $this->assertStringContainsString('name="asterisk_secret"', $config);
        $this->assertStringContainsString('name="asterisk_forget_secret"', $config);
        $this->assertStringNotContainsString(self::SECRET, $config);
        $this->assertStringContainsString('name="asterisk"', TemplateRenderer::getInstance()->render('@telephonyinventory/menu.html.twig', MenuPage::data(MenuPage::TAB_IMPORT)));

        Config::save(['asterisk_host' => '192.0.2.10', 'asterisk_forget_secret' => '1']);
        $this->assertSame('', Config::asteriskSecret());
        $this->assertFalse(MenuPage::data(MenuPage::TAB_IMPORT)['asterisk_ready']);
        $this->assertSame('', Config::host('bad host!'));
        $this->assertSame('2001:db8::10', Config::host('[2001:db8::10]'));
    }
}
