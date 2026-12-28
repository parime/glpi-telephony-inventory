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
use GlpiPlugin\Telephonyinventory\FreePbxReader;
use GlpiPlugin\Telephonyinventory\ImportUpload;
use GlpiPlugin\Telephonyinventory\MenuPage;
use GlpiPlugin\Telephonyinventory\PhoneImporter;
use GlpiPlugin\Telephonyinventory\PhoneInventory;
use GlpiPlugin\Telephonyinventory\PhoneRecord;
use GlpiPlugin\Telephonyinventory\PluginVersion;

/**
 * Issue #23 : import des extensions de FreePBX (sans adresse MAC ni numéro de série). Création puis
 * import relancé sans doublon grâce à la clé de source, téléphone d'un import CSV complété par son
 * extension, extension ambiguë jamais rapprochée, aperçu relu depuis la session, réglages : secret
 * chiffré par la clé de GLPI et jamais rendu. Données fictives, aucun libellé traduit comparé.
 */
final class FreePbxImportTest extends IntegrationTestCase
{
    private const SECRET = 'phpunit-secret-fictif-7f3a';

    protected function setUp(): void
    {
        parent::setUp();
        $_SESSION['glpi_currenttime'] = '2026-03-10 09:00:00';
        $_SESSION['glpiactive_entity'] = 0;
        $this->withPluginRight(ALLSTANDARDRIGHT);
    }

    protected function tearDown(): void
    {
        ImportUpload::forget();
        parent::tearDown();
    }

    /**
     * @param array<int|string, string> $names extension => nom de l'utilisateur FreePBX
     * @return list<array<string, mixed>>
     */
    private static function extensions(array $names): array
    {
        $out = [];
        foreach ($names as $number => $name) {
            $out[] = [
                'extensionId' => (string) $number, 'user' => ['name' => $name],
                'coreDevice'  => ['deviceId' => (string) $number, 'tech' => 'pjsip', 'description' => $name],
            ];
        }

        return $out;
    }

    /**
     * @return list<PhoneRecord>
     * @param array<int|string, string> $names
     */
    private static function records(array $names): array
    {
        return FreePbxReader::read(self::extensions($names))['records'];
    }

    /**
     * @param array<string, mixed> $result
     * @return array<string, mixed>
     */
    private static function counts(array $result): array
    {
        return array_diff_key($result, ['id' => 1]);
    }

    public function testCreatesThenFindsAgainByTheSourceKey(): void
    {
        $number = (string) mt_rand(70000, 79999);
        $first = (new PhoneImporter(0))->apply(
            self::records([$number => 'PHPUnit Accueil']),
            PhoneImporter::SOURCE_FREEPBX,
            'FreePBX pbx.example.org'
        );

        $this->assertSame(
            ['created' => 1, 'updated' => 0, 'unchanged' => 0, 'rejected' => 0],
            self::counts($first)
        );
        $phonesId = PhoneInventory::phoneForSourceKey('freepbx:' . $number);
        $this->assertGreaterThan(0, $phonesId);
        $row = PhoneInventory::forPhone($phonesId);
        $this->assertSame(PhoneImporter::SOURCE_FREEPBX, $row['source']);
        $this->assertSame($number, $row['extension']);
        $this->assertSame('', (string) $row['mac']);
        $phone = new \Phone();
        $this->assertTrue($phone->getFromDB($phonesId));
        $this->assertSame('PHPUnit Accueil', $phone->fields['name']);
        $this->assertSame(
            0,
            countElementsInTable('glpi_networkports', ['itemtype' => \Phone::class, 'items_id' => $phonesId])
        );

        // Renommé dans FreePBX : le nom de GLPI est gardé, aucun doublon.
        $again = (new PhoneImporter(0))->apply(
            self::records([$number => 'PHPUnit Accueil renommé']),
            PhoneImporter::SOURCE_FREEPBX,
            'FreePBX pbx.example.org'
        );
        $this->assertSame(
            ['created' => 0, 'updated' => 0, 'unchanged' => 1, 'rejected' => 0],
            self::counts($again)
        );
        $this->assertTrue($phone->getFromDB($phonesId));
        $this->assertSame('PHPUnit Accueil', $phone->fields['name']);
    }

    public function testCompletesThePhoneOfACsvImportWithTheSameExtension(): void
    {
        $number = (string) mt_rand(80000, 89999);
        $csv = CsvReader::read(
            "mac;serial;name;extension\n00:1a:2b:3c:4d:91;PHPUNIT-SN-91;PHPUnit poste CSV;{$number}\n"
        );
        (new PhoneImporter(0))->apply($csv['records'], PhoneImporter::SOURCE_CSV, 'postes.csv');
        $phonesId = PhoneInventory::phoneForMac('00:1a:2b:3c:4d:91');
        $this->assertGreaterThan(0, $phonesId);
        $phones = countElementsInTable('glpi_phones');

        $plan = (new PhoneImporter(0))->plan(self::records([$number => 'PHPUnit Accueil']));
        $this->assertSame($phonesId, $plan[0]['phones_id']);
        $this->assertSame(PhoneImporter::ACTION_UNCHANGED, $plan[0]['action']);

        $result = (new PhoneImporter(0))->apply(
            self::records([$number => 'PHPUnit Accueil']),
            PhoneImporter::SOURCE_FREEPBX,
            'FreePBX pbx.example.org'
        );
        $this->assertSame(0, $result['created']);
        $this->assertSame($phones, countElementsInTable('glpi_phones'));
        $this->assertSame('00:1a:2b:3c:4d:91', PhoneInventory::forPhone($phonesId)['mac'], 'MAC from the CSV kept');
    }

    public function testAnAmbiguousExtensionIsNeverMatched(): void
    {
        $number = (string) mt_rand(90000, 99999);
        $csv = CsvReader::read(
            "mac;name;extension\n00:1a:2b:3c:4d:a1;PHPUnit A;{$number}\n00:1a:2b:3c:4d:a2;PHPUnit B;{$number}\n"
        );
        (new PhoneImporter(0))->apply($csv['records'], PhoneImporter::SOURCE_CSV, 'postes.csv');
        $this->assertSame(0, PhoneInventory::phoneForExtension($number));

        $plan = (new PhoneImporter(0))->plan(self::records([$number => 'PHPUnit Accueil']));
        $this->assertSame(PhoneImporter::ACTION_CREATE, $plan[0]['action']);
    }

    public function testThePreviewIsReadAgainFromTheSession(): void
    {
        $before = countElementsInTable('glpi_phones');
        $token = ImportUpload::store(
            (string) json_encode(self::extensions(['7301' => '<b>PHPUnit</b>', '7302' => 'PHPUnit B'])),
            'FreePBX pbx.example.org',
            0,
            PhoneImporter::SOURCE_FREEPBX
        );

        $data = MenuPage::data(MenuPage::TAB_IMPORT, $token);
        $this->assertSame(PhoneImporter::SOURCE_FREEPBX, $data['preview']['source']);
        $this->assertCount(2, $data['preview']['plans']);
        $html = TemplateRenderer::getInstance()->render('@telephonyinventory/menu.html.twig', $data);
        $this->assertStringContainsString('name="confirm"', $html);
        $this->assertStringNotContainsString('<b>PHPUnit</b>', $html);
        $this->assertSame($before, countElementsInTable('glpi_phones'));

        $records = ImportUpload::records(ImportUpload::get($token));
        $this->assertSame(
            ['freepbx:7301', 'freepbx:7302'],
            array_map(static fn (PhoneRecord $r): string => $r->key(), $records['records'])
        );
    }

    public function testTheSecretIsEncryptedAndNeverRendered(): void
    {
        global $DB;

        Config::save([
            'absent_days'           => '30',
            'freepbx_url'           => 'https://pbx.example.org/',
            'freepbx_client_id'     => 'glpi-lecture',
            'freepbx_client_secret' => self::SECRET,
        ]);
        $stored = '';
        foreach (
            $DB->request([
                'FROM'  => 'glpi_configs',
                'WHERE' => ['context' => 'plugin:telephonyinventory', 'name' => 'freepbx_client_secret'],
            ]) as $row
        ) {
            $stored = (string) $row['value'];
        }
        $this->assertNotSame('', $stored);
        $this->assertStringNotContainsString(self::SECRET, $stored);
        $this->assertSame(self::SECRET, Config::freepbxSecret());
        $this->assertSame('https://pbx.example.org', Config::load()['freepbx_url']);

        // Champ vide : le secret est gardé ; jamais renvoyé dans les réglages affichés ni les pages.
        Config::save(['freepbx_url' => 'https://pbx.example.org', 'freepbx_client_id' => 'glpi-lecture']);
        $this->assertSame(self::SECRET, Config::freepbxSecret());
        $display = Config::forDisplay();
        $this->assertArrayNotHasKey('freepbx_client_secret', $display);
        $this->assertSame('1', $display['freepbx_has_secret']);
        $config = TemplateRenderer::getInstance()->render('@telephonyinventory/config.html.twig', [
            'values' => $display, 'version' => PLUGIN_TELEPHONYINVENTORY_VERSION,
            'plugin_version' => (new PluginVersion(
                'telephonyinventory',
                'parime/glpi-telephony-inventory',
                PLUGIN_TELEPHONYINVENTORY_VERSION
            ))->status(false),
        ]);
        $this->assertStringContainsString('name="freepbx_client_secret"', $config);
        $this->assertStringContainsString('name="freepbx_forget_secret"', $config);
        $this->assertStringNotContainsString(self::SECRET, $config);
        $this->assertStringNotContainsString($stored, $config);

        $import = TemplateRenderer::getInstance()->render(
            '@telephonyinventory/menu.html.twig',
            MenuPage::data(MenuPage::TAB_IMPORT)
        );
        $this->assertStringContainsString('name="freepbx"', $import);
        $this->assertStringNotContainsString(self::SECRET, $import);

        Config::save(['freepbx_url' => 'https://pbx.example.org', 'freepbx_forget_secret' => '1']);
        $this->assertSame('', Config::freepbxSecret());
        $this->assertFalse(MenuPage::data(MenuPage::TAB_IMPORT)['freepbx_ready']);
        $this->assertStringNotContainsString(
            'name="freepbx"',
            TemplateRenderer::getInstance()->render(
                '@telephonyinventory/menu.html.twig',
                MenuPage::data(MenuPage::TAB_IMPORT)
            )
        );
    }

    /** @return iterable<string, array{string, string}> */
    public static function urls(): iterable
    {
        yield 'https' => ['https://pbx.example.org', 'https://pbx.example.org'];
        yield 'trailing slash and port' => [' http://192.0.2.10:8080/ ', 'http://192.0.2.10:8080'];
        yield 'credentials' => ['https://admin:pw@pbx.example.org', ''];
        yield 'query' => ['https://pbx.example.org/?a=1', ''];
        yield 'other scheme' => ['ftp://pbx.example.org', ''];
        yield 'no host' => ['pbx.example.org', ''];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('urls')]
    public function testUrlsAreValidated(string $value, string $expected): void
    {
        $this->assertSame($expected, Config::url($value));
    }
}
