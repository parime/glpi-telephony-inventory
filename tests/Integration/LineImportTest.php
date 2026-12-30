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
use GlpiPlugin\Telephonyinventory\ImportUpload;
use GlpiPlugin\Telephonyinventory\Labels;
use GlpiPlugin\Telephonyinventory\LineImporter;
use GlpiPlugin\Telephonyinventory\LineInventory;
use GlpiPlugin\Telephonyinventory\LineRecord;
use GlpiPlugin\Telephonyinventory\LineSource;
use GlpiPlugin\Telephonyinventory\LineView;
use GlpiPlugin\Telephonyinventory\MenuPage;
use GlpiPlugin\Telephonyinventory\PhoneImporter;
use GlpiPlugin\Telephonyinventory\PhoneInventory;
use GlpiPlugin\Telephonyinventory\PhoneRecord;
use GlpiPlugin\Telephonyinventory\WazoClient;
use Line;

/**
 * Issue #55 : trunks et numéros publics en lignes de GLPI. Aperçu sans écriture, réimport sans doublon,
 * saisies manuelles gardées, numéro disparu signalé et jamais supprimé, droits, vue et export. Données
 * fictives, aucun libellé traduit comparé.
 */
final class LineImportTest extends IntegrationTestCase
{
    private const TRUNK = '3cx:trunk:9912';
    private const NUMBER = '+33199000001';

    protected function setUp(): void
    {
        parent::setUp();
        $_SESSION['glpiactive_entity'] = 0;
        $_SESSION['glpi_currenttime'] = '2026-03-10 09:00:00';
        $this->withPluginRight(ALLSTANDARDRIGHT);
    }

    protected function tearDown(): void
    {
        ImportUpload::forget();
        parent::tearDown();
    }

    private static function trunk(string $name = 'PHPUnit Telecom Paris', string $state = LineRecord::ONLINE): LineRecord
    {
        return new LineRecord(
            line: 1, kind: LineRecord::TRUNK, key: self::TRUNK, name: $name, host: 'sip.phpunit.example', channels: 8, registration: $state
        );
    }

    private static function did(
        string $number = self::NUMBER,
        string $type = LineRecord::TO_EXTENSION,
        string $to = '88101',
        bool $unknown = false,
        string $email = '',
        string $key = '',
    ): LineRecord {
        return new LineRecord(
            line: 2, kind: LineRecord::DID, key: $key !== '' ? $key : '3cx:did:' . $number, name: $number, trunkKey: self::TRUNK,
            destType: $type, destNumber: $to, destName: 'PHPUnit <b>', destUnknown: $unknown, destUser: $email
        );
    }

    /**
     * @param list<LineRecord> $records
     * @return array{id: int, created: int, updated: int, unchanged: int, rejected: int, gone: int}
     */
    private static function import(array $records, string $source = PhoneImporter::SOURCE_3CX): array
    {
        return (new LineImporter(0))->apply($records, $source, '3CX pbx.example.org');
    }

    private static function line(string $key): Line
    {
        $line = new Line();
        self::assertTrue($line->getFromDB((int) (LineInventory::forKey($key)['lines_id'] ?? 0)), $key);

        return $line;
    }

    private static function user(string $name): int
    {
        return (int) (new \User())->add(['name' => $name . mt_rand(), '_useremails' => [-1 => $name . '@phpunit.example']]);
    }

    private static function operator(string $name): int
    {
        return (int) (new \LineOperator())->add(['name' => $name, 'mcc' => mt_rand(10000, 99999), 'mnc' => mt_rand(1, 9999)]);
    }

    /**
     * @param array{id: int, created: int, updated: int, unchanged: int, rejected: int, gone: int} $result
     * @return array{0: int, 1: int, 2: int, 3: int}
     */
    private static function counts(array $result): array
    {
        return [$result['created'], $result['updated'], $result['unchanged'], $result['rejected']];
    }

    public function testThePreviewWritesNothingAndTheImportIsIdempotent(): void
    {
        $operator = self::operator('PHPUnit Telecom');
        $user = self::user('phpunitsda');
        // Numéro donné avant son trunk : il en reçoit tout de même l'opérateur.
        $records = [self::did(email: 'phpunitsda@phpunit.example'), self::trunk()];
        $before = [countElementsInTable('glpi_lines'), countElementsInTable('glpi_linetypes')];
        $plans = (new LineImporter(0))->plan($records);
        $this->assertSame(['create', 'create'], array_column($plans, 'action'));
        $this->assertSame($before, [countElementsInTable('glpi_lines'), countElementsInTable('glpi_linetypes')]);

        $this->assertSame([2, 0, 0, 0], self::counts(self::import($records)));
        $trunk = self::line(self::TRUNK);
        $did = self::line('3cx:did:' . self::NUMBER);
        $this->assertSame('PHPUnit Telecom Paris', $trunk->fields['name']);
        $this->assertSame([self::NUMBER, self::NUMBER], [$did->fields['name'], $did->fields['caller_num']]);
        $this->assertSame([$operator, $operator], [(int) $trunk->fields['lineoperators_id'], (int) $did->fields['lineoperators_id']]);
        $this->assertSame($user, (int) $did->fields['users_id']);
        $this->assertSame(LineImporter::typeId(LineRecord::DID), (int) $did->fields['linetypes_id']);
        $this->assertSame(LineImporter::typeId(LineRecord::TRUNK), (int) $trunk->fields['linetypes_id']);
        $this->assertNotSame((int) $did->fields['linetypes_id'], (int) $trunk->fields['linetypes_id']);

        $this->assertSame([0, 0, 2, 0], self::counts(self::import($records)));
        $offline = self::import([self::trunk(state: LineRecord::OFFLINE), $records[0]]);
        $this->assertSame([0, 1, 1, 0], self::counts($offline));
        $this->assertSame(LineRecord::OFFLINE, LineInventory::forKey(self::TRUNK)['registration']);
    }

    public function testManualValuesAreKept(): void
    {
        $first = self::operator('PHPUnit Telecom');
        $other = self::operator('PHPUnit Autre');
        self::user('phpunitsda');
        $records = [self::trunk(), self::did(email: 'phpunitsda@phpunit.example')];
        self::import($records);
        $trunk = self::line(self::TRUNK);
        $did = self::line('3cx:did:' . self::NUMBER);
        $this->assertSame($first, (int) $did->fields['lineoperators_id']);

        // L'opérateur choisi sur le trunk est gardé, et ses numéros le reprennent.
        $trunk->update(['id' => $trunk->getID(), 'lineoperators_id' => $other, 'name' => 'PHPUnit renommé']);
        self::import($records);
        $trunk = self::line(self::TRUNK);
        $this->assertSame([$other, 'PHPUnit renommé'], [(int) $trunk->fields['lineoperators_id'], $trunk->fields['name']]);
        $this->assertSame($other, (int) self::line('3cx:did:' . self::NUMBER)->fields['lineoperators_id']);

        // Valeurs vidées à la main : jamais remplies de nouveau.
        $did->update(['id' => $did->getID(), 'lineoperators_id' => 0, 'users_id' => 0]);
        self::import($records);
        $did = self::line('3cx:did:' . self::NUMBER);
        $this->assertSame([0, 0], [(int) $did->fields['lineoperators_id'], (int) $did->fields['users_id']]);

        // Utilisateur choisi à la main : gardé même si la destination change.
        $did->update(['id' => $did->getID(), 'users_id' => 2]);
        self::import([self::trunk(), self::did(type: LineRecord::TO_QUEUE, to: '88800')]);
        $this->assertSame(2, (int) self::line('3cx:did:' . self::NUMBER)->fields['users_id']);
    }

    public function testTheUserFollowsTheDestination(): void
    {
        $user = self::user('phpunitsda');
        self::import([self::did(email: 'phpunitsda@phpunit.example')]);
        $seen = [(int) self::line('3cx:did:' . self::NUMBER)->fields['users_id']];

        // Même destination, adresse e-mail devenue inconnue : rien n'est effacé.
        self::import([self::did()]);
        $seen[] = (int) self::line('3cx:did:' . self::NUMBER)->fields['users_id'];
        $this->assertSame([$user, $user], $seen);

        // Numéro renvoyé vers une file : l'utilisateur écrit par l'import n'est plus le bon.
        $result = self::import([self::did(type: LineRecord::TO_QUEUE, to: '88800')]);
        $this->assertSame(1, $result['updated']);
        $this->assertSame(0, (int) self::line('3cx:did:' . self::NUMBER)->fields['users_id']);
    }

    public function testTheUserOfThePhoneOfTheExtensionIsUsed(): void
    {
        $user = self::user('phpunitposte');
        $phone = new \Phone();
        $phonesId = (int) $phone->add(['name' => 'PHPUnit poste', 'entities_id' => 0, 'users_id' => $user]);
        PhoneInventory::save($phonesId, new PhoneRecord(
            line: 1, mac: null, serial: '', name: '', manufacturer: '', model: '', firmware: '', ip: null, extension: '88101',
            user: '', location: '', lastRegistration: null, sourceKey: '3cx:phpunit'
        ), PhoneImporter::SOURCE_3CX, 0);
        self::import([self::did()]);

        $this->assertSame($user, (int) self::line('3cx:did:' . self::NUMBER)->fields['users_id']);
        $row = array_column(LineView::rows(), null, 'name')[self::NUMBER];
        $this->assertStringContainsString((string) $phonesId, $row['phone_url']);
        $this->assertSame(LineView::ROUTED, $row['status']);
    }

    public function testALineEnteredByHandIsAdoptedOnce(): void
    {
        $manual = (int) (new Line())->add(['name' => 'PHPUnit accueil', 'caller_num' => self::NUMBER, 'entities_id' => 0, 'users_id' => 2]);
        $result = self::import([self::did()]);
        $this->assertSame([0, 1, 0, 0], self::counts($result));
        $line = self::line('3cx:did:' . self::NUMBER);
        $this->assertSame([$manual, 'PHPUnit accueil', 2], [$line->getID(), $line->fields['name'], (int) $line->fields['users_id']]);
        $this->assertSame(LineImporter::typeId(LineRecord::DID), (int) $line->fields['linetypes_id']);

        // Le même numéro dans un autre IPBX : refusé tant que le premier le donne, repris ensuite.
        $wazo = self::did(key: 'wazo:did:' . self::NUMBER);
        $plan = (new LineImporter(0))->plan([$wazo])[0];
        $this->assertSame([PhoneImporter::ACTION_REFUSED, LineImporter::REFUSE_OTHER_SOURCE], [$plan['action'], $plan['reason']]);
        $this->assertSame(1, self::import([$wazo], PhoneImporter::SOURCE_WAZO)['rejected']);
        self::import([]);
        $this->assertSame([0, 1, 0, 0], self::counts(self::import([$wazo], PhoneImporter::SOURCE_WAZO)));
        $this->assertSame($manual, (int) LineInventory::forKey('wazo:did:' . self::NUMBER)['lines_id']);
        $this->assertNull(LineInventory::forKey('3cx:did:' . self::NUMBER));
    }

    public function testAnAmbiguousNumberOrADeletedLineIsRefused(): void
    {
        foreach ([1, 2] as $n) {
            (new Line())->add(['name' => 'PHPUnit ' . $n, 'caller_num' => self::NUMBER, 'entities_id' => 0]);
        }
        $this->assertSame(LineImporter::REFUSE_SEVERAL, (new LineImporter(0))->plan([self::did()])[0]['reason']);

        self::import([self::trunk()]);
        $trunk = self::line(self::TRUNK);
        $trunk->delete(['id' => $trunk->getID()]);
        $this->assertSame(LineImporter::REFUSE_IN_BIN, (new LineImporter(0))->plan([self::trunk()])[0]['reason']);
        $trunk->delete(['id' => $trunk->getID()], true);
        $this->assertNull(LineInventory::forKey(self::TRUNK), 'a purged line takes its row away');
    }

    public function testAGoneNumberIsReportedThenComesBack(): void
    {
        self::import([self::trunk(), self::did()]);
        $did = self::line('3cx:did:' . self::NUMBER);
        $gone = (new LineImporter(0))->gone([self::trunk()], PhoneImporter::SOURCE_3CX);
        $this->assertContains($did->getID(), array_column($gone, 'lines_id'));

        $result = self::import([self::trunk()]);
        $this->assertGreaterThanOrEqual(1, $result['gone']);
        $line = self::line('3cx:did:' . self::NUMBER);
        $this->assertSame(0, (int) $line->fields['is_deleted']);
        $this->assertSame(LineView::GONE, array_column(LineView::rows(), null, 'name')[self::NUMBER]['status']);
        $this->assertSame(0, self::import([self::trunk()])['gone'], 'reported once');

        $this->assertSame([0, 1, 1, 0], self::counts(self::import([self::trunk(), self::did()])));
        $this->assertSame(0, (int) LineInventory::forKey('3cx:did:' . self::NUMBER)['is_gone']);
    }

    public function testRightsAndEntitiesAreChecked(): void
    {
        self::import([self::trunk()]);
        $_SESSION['glpiactiveprofile']['line'] = READ;
        $plans = (new LineImporter(0))->plan([self::trunk(), self::did()]);
        $this->assertSame([LineImporter::REFUSE_NO_UPDATE_RIGHT, LineImporter::REFUSE_NO_CREATE_RIGHT], array_column($plans, 'reason'));
        $this->assertSame([], (new LineImporter(0))->gone([], PhoneImporter::SOURCE_3CX));
        $lines = countElementsInTable('glpi_lines');
        $this->assertSame(2, self::import([self::trunk(), self::did()])['rejected']);
        $this->assertSame($lines, countElementsInTable('glpi_lines'));

        $_SESSION['glpiactiveprofile']['line'] = 0;
        $this->assertSame([], LineView::rows());
        $this->assertFalse(LineView::isVisible());
        $this->assertSame(MenuPage::TAB_PHONES, MenuPage::tab('numbers'));

        $_SESSION['glpiactiveprofile']['line'] = ALLSTANDARDRIGHT;
        $_SESSION['glpiactiveentities'] = [999999];
        $_SESSION['glpiactiveentities_string'] = '999999';
        $this->assertNotContains('PHPUnit Telecom Paris', array_column(LineView::rows(), 'name'));
        $this->assertSame(LineImporter::REFUSE_NO_CREATE_RIGHT, (new LineImporter(0))->plan([self::did()])[0]['reason']);
    }

    public function testTheViewFiltersAndExports(): void
    {
        $operator = self::operator('PHPUnit Telecom');
        self::import([
            self::trunk(), self::did(),
            self::did('+33199000002', LineRecord::TO_NOTHING, ''),
            self::did('+33199000003', LineRecord::TO_EXTENSION, '88999', true),
        ]);
        $contract = (int) (new \Contract())->add(['name' => 'PHPUnit <i>contrat', 'entities_id' => 0]);
        (new \Contract_Item())->add([
            'contracts_id' => $contract, 'itemtype' => Line::class, 'items_id' => self::line(self::TRUNK)->getID(),
        ]);

        $names = static fn (array $filters): array => array_values(array_filter(
            array_column(LineView::apply(LineView::rows(), LineView::filters($filters)), 'name'),
            static fn (string $name): bool => str_contains($name, '+33199') || str_contains($name, 'PHPUnit')
        ));
        $this->assertSame(['+33199000003', '+33199000002'], $names(['status' => 'check', 'operator' => (string) $operator]));
        $this->assertSame(['+33199000002'], $names(['status' => LineView::UNROUTED]));
        $this->assertCount(4, $names(['operator' => (string) $operator, 'status' => '<script>']));
        $this->assertSame([], $names(['operator' => '0']));
        $this->assertSame([], $names(['entity' => '999999']));

        $html = TemplateRenderer::getInstance()->render(
            '@telephonyinventory/menu.html.twig',
            MenuPage::data(MenuPage::tab('numbers'), '', ['operator' => (string) $operator])
        );
        $this->assertStringContainsString('name="operator"', $html);
        $this->assertStringContainsString('numbers.export.php?operator=' . $operator, $html);
        $this->assertStringContainsString('PHPUnit &lt;b&gt;', $html);
        $this->assertStringNotContainsString('PHPUnit <b>', $html);
        $this->assertStringNotContainsString('PHPUnit <i>', $html);

        $csv = FirmwareExport::csv(LineView::lines(LineView::apply(LineView::rows(), LineView::filters(['operator' => $operator]))));
        $this->assertStringContainsString("'" . self::NUMBER, $csv, 'neutralised for spreadsheets');
        $this->assertStringContainsString('PHPUnit <i>contrat', $csv);
        $this->assertCount(6, explode("\n", $csv));
    }

    public function testTheOptionIsOffByDefaultAndThePreviewIsReadFromTheSession(): void
    {
        foreach (['freepbx_lines', 'wazo_lines', 'threecx_lines', 'yeastar_lines'] as $field) {
            $this->assertSame('0', Config::DEFAULTS[$field]);
        }
        Config::save(['wazo_lines' => '0', 'freepbx_lines' => '0', 'threecx_lines' => '0', 'yeastar_lines' => '0']);
        $this->assertFalse(LineSource::anyEnabled());
        $wazo = ['wazo_url' => 'https://wazo.example.org', 'wazo_username' => 'glpi', 'wazo_password' => 'phpunit-fictif'];
        Config::save($wazo);
        $render = static fn (string $token = ''): string => TemplateRenderer::getInstance()
            ->render('@telephonyinventory/menu.html.twig', MenuPage::data(MenuPage::TAB_IMPORT, $token));
        $this->assertStringNotContainsString('name="wazo_numbers"', $render());
        Config::save(['wazo_lines' => '1'] + $wazo);
        $this->assertTrue(LineSource::isEnabled('wazo'));
        $this->assertFalse(LineSource::isEnabled('asterisk'));
        $this->assertTrue(LineView::isVisible());
        $this->assertSame(MenuPage::TAB_NUMBERS, MenuPage::tab('numbers'));
        $this->assertStringContainsString('name="wazo_numbers"', $render());

        $page = static fn (array $items): array => [
            'status' => 200, 'body' => (string) json_encode(['items' => $items, 'total' => count($items)]),
        ];
        $server = static fn (string $method, string $url): array => match (true) {
            str_contains($url, '/auth/')   => ['status' => 200, 'body' => '{"data":{"token":"jeton-fictif"}}'],
            str_contains($url, '/incalls') => $page([
                ['id' => 1, 'extensions' => [['exten' => '0199000009']], 'destination' => ['type' => 'ivr', 'ivr_name' => '<script>x</script>']],
                ['id' => 2, 'extensions' => [], 'destination' => ['type' => 'none']],
            ]),
            default                        => $page([]),
        };
        $read = LineSource::read('wazo', new WazoClient('https://wazo.example.org', 'u', 'p', '', false, $server));
        $this->assertSame('wazo', LineSource::of($read['source']));
        $this->assertSame('', LineSource::of(PhoneImporter::SOURCE_WAZO));
        $token = ImportUpload::store($read['content'], $read['filename'], 0, $read['source']);
        $html = $render($token);
        $this->assertStringContainsString('0199000009', $html);
        $this->assertStringContainsString('name="confirm"', $html);
        $this->assertStringNotContainsString('<script>x</script>', $html);

        $lines = LineSource::records(ImportUpload::get($token));
        $result = (new LineImporter(0))->apply($lines['records'], 'wazo', $read['filename'], $lines['rejected']);
        $this->assertSame([1, 0, 0, 1], self::counts($result));
        $journal = TemplateRenderer::getInstance()->render('@telephonyinventory/menu.html.twig', MenuPage::data(MenuPage::TAB_JOURNAL));
        $this->assertStringContainsString('Wazo wazo.example.org', $journal);

        // Ce que la source ne donne pas est dit dans l'aperçu et dans l'onglet Numéros.
        $limit = htmlspecialchars(Labels::lineLimit(PhoneImporter::SOURCE_WAZO), ENT_QUOTES);
        $this->assertStringContainsString($limit, $html);
        $this->assertStringContainsString($limit, TemplateRenderer::getInstance()
            ->render('@telephonyinventory/menu.html.twig', MenuPage::data(MenuPage::TAB_NUMBERS, '')));
    }

    public function testTheLimitsOfASourceAreStatedOnlyWhereTheyApply(): void
    {
        $this->assertNotSame('', Labels::lineLimit(PhoneImporter::SOURCE_FREEPBX));
        $this->assertNotSame(
            Labels::lineLimit(PhoneImporter::SOURCE_FREEPBX),
            Labels::lineLimit(PhoneImporter::SOURCE_WAZO)
        );
        // 3CX et Yeastar donnent les trunks, les numéros et leur lien.
        $this->assertSame('', Labels::lineLimit(PhoneImporter::SOURCE_3CX));
        $this->assertSame('', Labels::lineLimit(PhoneImporter::SOURCE_YEASTAR));
    }

    public function testEveryCodeHasALabel(): void
    {
        $this->assertSame([], array_diff(LineView::STATUSES, array_keys(Labels::lineStatuses())));
        $reasons = Labels::reasons();
        foreach ((new \ReflectionClass(LineImporter::class))->getConstants() as $name => $value) {
            if (str_starts_with($name, 'REFUSE_') || str_starts_with($name, 'LOG_')) {
                $this->assertArrayHasKey($value, $reasons);
            }
        }
        foreach ((new \ReflectionClass(LineRecord::class))->getConstants() as $name => $value) {
            if (str_starts_with($name, 'REJECT_')) {
                $this->assertArrayHasKey($value, $reasons);
            }
        }
        $this->assertArrayHasKey(WazoClient::ERROR_PERMISSION, Labels::lineSourceErrors());
        $this->assertGreaterThan(count(Labels::lineSourceErrors()) - 1, count(Labels::sourceErrors()));
    }
}
