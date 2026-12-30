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
use GlpiPlugin\Telephonyinventory\Config;
use GlpiPlugin\Telephonyinventory\CsvReader;
use GlpiPlugin\Telephonyinventory\FreePbxClient;
use GlpiPlugin\Telephonyinventory\Import;
use GlpiPlugin\Telephonyinventory\ImportBusy;
use GlpiPlugin\Telephonyinventory\ImportJournal;
use GlpiPlugin\Telephonyinventory\Install\Installer;
use GlpiPlugin\Telephonyinventory\MenuPage;
use GlpiPlugin\Telephonyinventory\PhoneImporter;
use GlpiPlugin\Telephonyinventory\PhoneInventory;
use GlpiPlugin\Telephonyinventory\PhoneTab;
use GlpiPlugin\Telephonyinventory\PluginVersion;
use GlpiPlugin\Telephonyinventory\Presence;
use GlpiPlugin\Telephonyinventory\ScheduledImport;
use GlpiPlugin\Telephonyinventory\ThreeCxClient;

/**
 * Issue #50 : import planifié. 3CX simulé (transport remplacé, aucun accès réseau) : nouveaux postes
 * à confirmer ou créés, mise à jour des seuls champs IPBX, jamais de renommage, source en échec sans
 * effet sur les postes, pas de session nécessaire, pas d'écriture concurrente. Données fictives.
 */
final class ScheduledImportTest extends IntegrationTestCase
{
    private const API_KEY = 'phpunit-cron-fictif-5050';
    private const SOURCE = PhoneImporter::SOURCE_3CX;

    protected function setUp(): void
    {
        parent::setUp();
        $_SESSION['glpiactive_entity'] = 0;
        $_SESSION['glpi_currenttime'] = '2026-03-10 09:00:00';
        Config::save(['threecx_auto_entity' => '0']);
    }

    /** Session d'une action automatique : aucun utilisateur, aucun droit. */
    private static function withoutSession(): void
    {
        unset($_SESSION['glpiactiveprofile'], $_SESSION['glpiactiveentities'], $_SESSION['glpiactiveentities_string']);
    }

    /** @param list<array{0: int, 1: string, 2: string}> $phones [identifiant, extension, adresse IP] */
    private static function client(array $phones): ThreeCxClient
    {
        $devices = array_map(static fn (array $p): array => [
            'Id' => $p[0],
            'Registrar' => ['MAC' => sprintf('02cc%08x', $p[0]), 'IpAddress' => $p[2], 'FirmwareVersion' => '1.0'],
            'DN' => ['Id' => $p[0], 'Number' => $p[1], 'Name' => 'PHPUnit cron ' . $p[1], 'Type' => 'Extension'],
        ], $phones);
        $transport = static function (string $method, string $target) use ($devices): array {
            if ($method === 'POST') {
                return ['status' => 200, 'body' => '{"token_type":"Bearer","access_token":"jeton-fictif"}'];
            }
            $items = str_contains($target, '/SipDevices') ? $devices : [];

            return ['status' => 200, 'body' => (string) json_encode(['@odata.count' => count($items), 'value' => $items])];
        };

        return new ThreeCxClient('https://pbx.example.org', 'glpi_inventaire', self::API_KEY, false, $transport);
    }

    private static function failingClient(): ThreeCxClient
    {
        return new ThreeCxClient(
            'https://pbx.example.org',
            'glpi_inventaire',
            self::API_KEY,
            false,
            static fn (): array => throw new \RuntimeException('refused ' . self::API_KEY)
        );
    }

    /** @return array<string, mixed> */
    private static function lastImport(): array
    {
        global $DB;

        return $DB->request(['FROM' => Installer::IMPORTS, 'ORDER' => 'id DESC', 'LIMIT' => 1])->current();
    }

    private static function id(): int
    {
        return mt_rand(1000000000, 2000000000);
    }

    public function testTasksExistAndAreDisabledByDefault(): void
    {
        foreach (ScheduledImport::TASKS as $source => $name) {
            $task = ScheduledImport::task($source);
            $this->assertNotNull($task, $name);
            $this->assertTrue(is_callable([Import::class, 'cron' . $name]));
            $this->assertNotSame([], Import::cronInfo($name));
        }
        $this->assertSame(\CronTask::STATE_DISABLE, (int) ScheduledImport::task(self::SOURCE)->fields['state']);

        ScheduledImport::saveSettings(['threecx_auto' => '1', 'threecx_auto_hours' => '500']);
        $this->assertTrue(ScheduledImport::isEnabled(self::SOURCE));
        $this->assertSame(ScheduledImport::MAX_HOURS * HOUR_TIMESTAMP, (int) ScheduledImport::task(self::SOURCE)->fields['frequency']);
        $this->assertFalse(ScheduledImport::isEnabled(PhoneImporter::SOURCE_WAZO));
        ScheduledImport::saveSettings(['threecx_auto' => '0']);
        $this->assertFalse(ScheduledImport::isEnabled(self::SOURCE));
    }

    public function testNewPhonesAreOnlyListedUntilCreationIsAllowed(): void
    {
        $id = self::id();
        $phones = countElementsInTable('glpi_phones');
        self::withoutSession();

        $result = ScheduledImport::run(self::SOURCE, self::client([[$id, '7001', '192.0.2.10']]));

        $this->assertSame(ScheduledImport::STATUS_DONE, $result['status']);
        $this->assertSame([0, 1], [$result['created'], $result['pending']]);
        $this->assertSame($phones, countElementsInTable('glpi_phones'));
        global $DB;
        $row = $DB->request(['FROM' => Installer::IMPORTS, 'ORDER' => 'id DESC', 'LIMIT' => 1])->current();
        $this->assertSame([1, 0, 1], [(int) $row['automatic'], (int) $row['users_id'], (int) $row['pending']]);
        $this->assertStringContainsString(PhoneImporter::LOG_PENDING, (string) $row['details']);

        Config::setState(self::SOURCE, ['pending_hash' => '']);
        \Config::setConfigurationValues('plugin:telephonyinventory', ['threecx_auto_create' => '1']);
        $result = ScheduledImport::run(self::SOURCE, self::client([[$id, '7001', '192.0.2.10']]));
        $this->assertSame([1, 0], [$result['created'], $result['pending']]);
        $again = ScheduledImport::run(self::SOURCE, self::client([[$id, '7001', '192.0.2.10']]));
        $this->assertSame([0, 0, 0], [$again['created'], $again['updated'], $again['pending']]);
        $this->assertSame($phones + 1, countElementsInTable('glpi_phones'));
    }

    public function testOnlyTheIpbxFieldsOfAKnownPhoneAreUpdated(): void
    {
        \Config::setConfigurationValues('plugin:telephonyinventory', ['threecx_auto_create' => '1']);
        $id = self::id();
        ScheduledImport::run(self::SOURCE, self::client([[$id, '7002', '192.0.2.11']]));
        $phonesId = PhoneInventory::phoneForSourceKey('3cx:' . $id);
        $this->assertGreaterThan(0, $phonesId);
        (new \Phone())->update(['id' => $phonesId, 'name' => 'PHPUnit renommé']);
        self::withoutSession();

        $result = ScheduledImport::run(self::SOURCE, self::client([[$id, '7999', '192.0.2.99']]));

        $this->assertSame(1, $result['updated']);
        $row = PhoneInventory::forPhone($phonesId);
        $this->assertSame(['192.0.2.99', '7002'], [$row['ip'], $row['extension']], 'extension kept');
        $phone = new \Phone();
        $this->assertTrue($phone->getFromDB($phonesId));
        $this->assertSame('PHPUnit renommé', $phone->fields['name']);

        // Valeur inconnue ignorée.
        ScheduledImport::run(self::SOURCE, self::client([[$id, '7002', '']]));
        $this->assertSame('192.0.2.99', PhoneInventory::forPhone($phonesId)['ip']);
    }

    public function testAPhoneOfAnotherEntityIsLeftAlone(): void
    {
        \Config::setConfigurationValues('plugin:telephonyinventory', ['threecx_auto_create' => '1']);
        $id = self::id();
        ScheduledImport::run(self::SOURCE, self::client([[$id, '7003', '192.0.2.12']]));
        $entity = (int) (new \Entity())->add(['name' => 'PHPUnit entité ' . $id, 'entities_id' => 0]);
        \Config::setConfigurationValues('plugin:telephonyinventory', ['threecx_auto_entity' => (string) $entity]);

        $result = ScheduledImport::run(self::SOURCE, self::client([[$id, '7003', '192.0.2.13']]));

        $this->assertSame([0, 1], [$result['updated'], $result['rejected']]);
        $this->assertSame('192.0.2.12', PhoneInventory::forPhone(PhoneInventory::phoneForSourceKey('3cx:' . $id))['ip']);
    }

    public function testAFailingSourceChangesNoPhoneAndDoesNotAgeThem(): void
    {
        $id = self::id();
        (new PhoneImporter(0))->apply(
            [new \GlpiPlugin\Telephonyinventory\PhoneRecord(
                1,
                null,
                'PHPUNIT' . $id,
                'PHPUnit panne',
                '',
                '',
                '',
                null,
                '',
                '',
                '',
                '2026-03-10 08:00:00',
                '3cx:' . $id
            )],
            self::SOURCE,
            'test'
        );
        $phonesId = PhoneInventory::phoneForSourceKey('3cx:' . $id);
        ScheduledImport::saveSettings(['threecx_auto' => '1']);
        $before = PhoneInventory::forPhone($phonesId);

        $result = ScheduledImport::run(self::SOURCE, self::failingClient());

        $this->assertSame(ScheduledImport::STATUS_FAILED, $result['status']);
        $this->assertSame(ThreeCxClient::ERROR_UNREACHABLE, $result['error']);
        $this->assertSame($before, PhoneInventory::forPhone($phonesId));
        global $DB;
        $row = $DB->request(['FROM' => Installer::IMPORTS, 'ORDER' => 'id DESC', 'LIMIT' => 1])->current();
        $this->assertSame(ThreeCxClient::ERROR_UNREACHABLE, $row['error']);
        $this->assertStringNotContainsString(self::API_KEY, (string) json_encode($row));

        // Trois mois plus tard, toujours en panne : le poste n'est pas déclaré absent.
        $_SESSION['glpi_currenttime'] = '2026-06-10 09:00:00';
        $this->assertSame(Presence::REGISTERED, PhoneTab::data($phonesId)['presence']);
        $this->assertArrayHasKey(self::SOURCE, ScheduledImport::failingSince());
        $html = TemplateRenderer::getInstance()->render('@telephonyinventory/menu.html.twig', MenuPage::data(MenuPage::TAB_PHONES));
        $this->assertStringContainsString('ti-plug-connected-x', $html);
        $this->assertNotSame([], ImportJournal::latest());
        TemplateRenderer::getInstance()->render('@telephonyinventory/menu.html.twig', MenuPage::data(MenuPage::TAB_JOURNAL));

        ScheduledImport::run(self::SOURCE, self::client([]));
        $this->assertSame([], ScheduledImport::failingSince());
        $this->assertSame(Presence::ABSENT, PhoneTab::data($phonesId)['presence']);
    }

    public function testNothingIsWrittenWhileAnotherImportRuns(): void
    {
        global $DB;

        // Une seconde connexion (classe DB de l'instance), comme un autre processus.
        $other = new ($DB::class)();
        $this->assertTrue($other->getLock(PhoneImporter::LOCK));
        $imports = countElementsInTable(Installer::IMPORTS);
        try {
            $result = ScheduledImport::run(self::SOURCE, self::client([[self::id(), '7005', '192.0.2.14']]));
            $this->assertSame(ScheduledImport::STATUS_BUSY, $result['status']);
            $this->assertSame($imports, countElementsInTable(Installer::IMPORTS));
            $this->expectException(ImportBusy::class);
            (new PhoneImporter(0))->apply([], self::SOURCE, 'test');
        } finally {
            $other->releaseLock(PhoneImporter::LOCK);
        }
    }

    public function testAnUnconfiguredSourceIsReportedByItsAutomaticAction(): void
    {
        self::withoutSession();
        $actions = [
            PhoneImporter::SOURCE_FREEPBX  => 'freepbx_not_configured',
            PhoneImporter::SOURCE_ASTERISK => 'asterisk_not_configured',
            PhoneImporter::SOURCE_WAZO     => 'wazo_not_configured',
            PhoneImporter::SOURCE_3CX      => '3cx_not_configured',
            PhoneImporter::SOURCE_YEASTAR  => 'yeastar_not_configured',
            PhoneImporter::SOURCE_CUCM     => 'cucm_not_configured',
        ];
        foreach ($actions as $source => $error) {
            Config::setState($source, ['failing_since' => '']);
            $action = [Import::class, 'cron' . ScheduledImport::TASKS[$source]];

            $this->assertSame(0, $action(ScheduledImport::task($source)));

            $row = self::lastImport();
            $this->assertSame([$source, $error, 1], [$row['source'], $row['error'], (int) $row['automatic']]);
        }
        $this->assertSame([], Import::cronInfo('unknown'));
        $this->assertNotSame('', Import::getTypeName(1));
    }

    public function testTheAutomaticActionCountsOnlyTheRunsThatWrite(): void
    {
        \Config::setConfigurationValues('plugin:telephonyinventory', ['threecx_auto_create' => '1']);
        $task = ScheduledImport::task(self::SOURCE);
        $this->assertNotNull($task);
        $phones = [[self::id(), '7010', '192.0.2.20']];

        $this->assertSame(1, Import::report($task, ScheduledImport::run(self::SOURCE, self::client($phones))));
        $this->assertSame(0, Import::report($task, ScheduledImport::run(self::SOURCE, self::client($phones))));
        $this->assertSame(0, Import::report($task, ScheduledImport::run(self::SOURCE, self::failingClient())));

        $other = new ($GLOBALS['DB']::class)();
        $this->assertTrue($other->getLock(PhoneImporter::LOCK));
        try {
            $this->assertSame(0, Import::report($task, ScheduledImport::run(self::SOURCE, self::client($phones))));
        } finally {
            $other->releaseLock(PhoneImporter::LOCK);
        }
    }

    /** @param list<array<string, mixed>> $extensions */
    private static function freepbx(array $extensions): FreePbxClient
    {
        $transport = static function (string $url, string $body, array $headers) use ($extensions): array {
            $answer = str_ends_with($url, '/token')
                ? ['access_token' => 'jeton-fictif', 'token_type' => 'Bearer']
                : ['data' => ['fetchAllExtensions' => ['status' => true, 'extension' => $extensions]]];

            return ['status' => 200, 'body' => (string) json_encode($answer)];
        };

        return new FreePbxClient('https://pbx.example.org', 'glpi', self::API_KEY, false, $transport);
    }

    public function testFreePbxAndAsteriskAreReadLikeTheManualImport(): void
    {
        $number = (string) mt_rand(100000, 999999);
        $result = ScheduledImport::run(PhoneImporter::SOURCE_FREEPBX, self::freepbx([
            ['extensionId' => $number, 'coreDevice' => ['deviceId' => $number]],
        ]));
        $this->assertSame([ScheduledImport::STATUS_DONE, 1], [$result['status'], $result['pending']]);

        [$client, $server] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        fwrite($server, "Asterisk Call Manager/14.0.0\r\n"
            . "Response: Success\r\nActionID: glpi-1\r\n\r\n"
            . "Response: Success\r\nActionID: glpi-2\r\nEventList: start\r\n\r\n"
            . "Event: ContactList\r\nActionID: glpi-2\r\nEndpoint: {$number}\r\nStatus: Reachable\r\n\r\n"
            . "Event: ContactListComplete\r\nActionID: glpi-2\r\n\r\n"
            . "Response: Goodbye\r\nActionID: glpi-3\r\n\r\n");
        stream_socket_shutdown($server, STREAM_SHUT_WR);
        $ami = new AmiClient('pbx.example.org', 5038, 'glpi', self::API_KEY, false, static fn (): mixed => $client);

        $result = ScheduledImport::run(PhoneImporter::SOURCE_ASTERISK, $ami);

        $this->assertSame([ScheduledImport::STATUS_DONE, 1], [$result['status'], $result['pending']]);
        $this->assertSame('Asterisk pbx.example.org', self::lastImport()['filename']);
    }

    public function testAnAnswerWithTooManyPhonesWritesNoneOfThem(): void
    {
        $extensions = array_fill(0, CsvReader::MAX_ROWS + 1, ['extensionId' => '1', 'coreDevice' => ['deviceId' => '1']]);
        $phones = countElementsInTable('glpi_phones');

        $result = ScheduledImport::run(PhoneImporter::SOURCE_FREEPBX, self::freepbx($extensions));

        $this->assertSame([ScheduledImport::STATUS_FAILED, CsvReader::ERROR_TOO_MANY_ROWS], [$result['status'], $result['error']]);
        $this->assertSame($phones, countElementsInTable('glpi_phones'));
        $this->assertSame(CsvReader::ERROR_TOO_MANY_ROWS, self::lastImport()['error']);
    }

    public function testANotificationIsSentWhenTheListToConfirmChanges(): void
    {
        global $CFG_GLPI;

        \Config::setConfigurationValues('plugin:telephonyinventory', ['threecx_auto_notify' => '1']);
        $first = [self::id(), '7020', '192.0.2.30'];
        $second = [$first[0] + 1, '7021', '192.0.2.31'];
        $queued = static fn (): int => countElementsInTable('glpi_queuednotifications', ['itemtype' => Import::class]);
        $before = $queued();
        $saved = $CFG_GLPI;
        $CFG_GLPI['use_notifications'] = 1;
        $CFG_GLPI['notifications_mailing'] = 1;
        $CFG_GLPI['admin_email'] = 'admin@example.org';
        $CFG_GLPI['from_email'] = 'glpi@example.org';
        try {
            ScheduledImport::run(self::SOURCE, self::client([$first]));
            $this->assertSame($before + 1, $queued());
            $this->assertSame(64, strlen(Config::load()['threecx_auto_pending_hash']));
            ScheduledImport::run(self::SOURCE, self::client([$first]));
            $this->assertSame($before + 1, $queued(), 'same list: no new notification');
            ScheduledImport::run(self::SOURCE, self::client([$first, $second]));
            $this->assertSame($before + 2, $queued());
        } finally {
            $CFG_GLPI = $saved;
        }
    }

    public function testTheSourceTabsShowTheScheduledImportSettings(): void
    {
        $html = TemplateRenderer::getInstance()->render('@telephonyinventory/config.html.twig', [
            'values'         => Config::forDisplay(),
            'scheduled'      => ScheduledImport::forDisplay(),
            'version'        => PLUGIN_TELEPHONYINVENTORY_VERSION,
            'plugin_version' => (new PluginVersion('telephonyinventory', 'parime/glpi-telephony-inventory', PLUGIN_TELEPHONYINVENTORY_VERSION))->status(false),
        ]);
        foreach (['freepbx', 'asterisk', 'wazo', 'threecx', 'yeastar', 'cucm'] as $prefix) {
            foreach (['_auto', '_auto_hours', '_auto_entity', '_auto_create', '_auto_notify'] as $field) {
                $this->assertStringContainsString('name="' . $prefix . $field . '"', $html);
            }
        }
    }

    public function testAFirstFailureQueuesOneNotificationWithoutSecret(): void
    {
        global $CFG_GLPI, $DB;

        $this->assertSame(3, countElementsInTable('glpi_notifications', ['itemtype' => Import::class]));
        $saved = $CFG_GLPI;
        $CFG_GLPI['use_notifications'] = 1;
        $CFG_GLPI['notifications_mailing'] = 1;
        $CFG_GLPI['admin_email'] = 'admin@example.org';
        $CFG_GLPI['from_email'] = 'glpi@example.org';
        \Config::setConfigurationValues('plugin:telephonyinventory', ['threecx_auto_notify' => '1']);
        try {
            ScheduledImport::run(self::SOURCE, self::failingClient());
            ScheduledImport::run(self::SOURCE, self::failingClient());
        } finally {
            $CFG_GLPI = $saved;
        }

        $queued = iterator_to_array($DB->request(['FROM' => 'glpi_queuednotifications', 'WHERE' => ['itemtype' => Import::class]]), false);
        $this->assertCount(1, $queued);
        $this->assertStringContainsString('3CX pbx.example.org', $queued[0]['body_text']);
        $this->assertStringNotContainsString(self::API_KEY, (string) json_encode($queued[0]));
    }
}
