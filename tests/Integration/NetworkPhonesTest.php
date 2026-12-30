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
use GlpiPlugin\Telephonyinventory\ImportBusy;
use GlpiPlugin\Telephonyinventory\Install\Installer;
use GlpiPlugin\Telephonyinventory\MenuPage;
use GlpiPlugin\Telephonyinventory\NetworkPhones;
use GlpiPlugin\Telephonyinventory\PhoneImporter;
use GlpiPlugin\Telephonyinventory\PhoneMakers;
use GlpiPlugin\Telephonyinventory\UnmanagedConverter;
use NetworkPort;
use NetworkPort_NetworkPort;
use Phone;
use Unmanaged;

/**
 * Issue #49 : équipements non gérés repérés par leur préfixe MAC, aperçu sans écriture, conversion en
 * téléphone (ports, liaison au commutateur, adresses IP, historique), téléphone déjà connu complété,
 * relance sans doublon, droits et entités. Suffixes MAC fictifs ; aucun libellé traduit comparé.
 */
final class NetworkPhonesTest extends IntegrationTestCase
{
    /** Préfixe de Yealink, puis un préfixe de Cisco (fabricant généraliste), au registre de l'IEEE. */
    private const MAC = '80:5e:c0:49:00:01';
    private const CISCO = '00:00:0c:49:00:01';

    protected function setUp(): void
    {
        parent::setUp();
        $_SESSION['glpi_currenttime'] = '2026-03-10 09:00:00';
        $_SESSION['glpiactive_entity'] = 0;
        $_SESSION['glpishowallentities'] = 0;
        $this->withPluginRight(ALLSTANDARDRIGHT);
    }

    private function phones(): NetworkPhones
    {
        return new NetworkPhones(new PhoneMakers());
    }

    /**
     * @param array<string, mixed> $fields
     * @return array{0: int, 1: int} équipement et port
     */
    private function device(string $mac = self::MAC, array $fields = [], string $ip = '192.0.2.49'): array
    {
        $id = (int) (new Unmanaged())->add($fields + ['name' => 'PHPUnit sip', 'entities_id' => 0, 'is_dynamic' => 1]);
        $this->assertGreaterThan(0, $id);

        return [$id, $this->port(Unmanaged::class, $id, $mac, $ip)];
    }

    private function port(string $itemtype, int $id, string $mac, string $ip = ''): int
    {
        $portId = (int) (new NetworkPort())->add([
            'itemtype' => $itemtype, 'items_id' => $id, 'entities_id' => 0, 'mac' => $mac, 'name' => 'port ' . $mac,
            'instantiation_type' => 'NetworkPortEthernet', 'logical_number' => 1,
        ] + ($ip === '' ? [] : [
            '_create_children' => 1, 'NetworkName_name' => '', 'NetworkName_fqdns_id' => 0,
            'NetworkName__ipaddresses' => ['-1' => $ip],
        ]));
        $this->assertGreaterThan(0, $portId);

        return $portId;
    }

    /** Relie le port à un commutateur ; rend le port du commutateur. */
    private function connect(int $portId): int
    {
        $switch = (int) (new \NetworkEquipment())->add(['name' => 'PHPUnit switch', 'entities_id' => 0]);
        $switchPort = $this->port(\NetworkEquipment::class, $switch, '02:00:00:49:00:01');
        $this->assertGreaterThan(0, (int) (new NetworkPort_NetworkPort())->add([
            'networkports_id_1' => $switchPort, 'networkports_id_2' => $portId,
        ]));

        return $switchPort;
    }

    /** @return array<string, mixed>|null ligne de l'équipement dans la liste */
    private function row(int $id, ?NetworkPhones $phones = null): ?array
    {
        foreach (($phones ?? $this->phones())->candidates()['rows'] as $row) {
            if ($row['id'] === $id) {
                return $row;
            }
        }

        return null;
    }

    /** @return array{converted: int, completed: int, rejected: int} */
    private function convert(int $id): array
    {
        $phones = $this->phones();

        return (new UnmanagedConverter($phones))->apply([$id => $phones->planOne($id)['expected']]);
    }

    private function phoneByMac(string $mac): Phone
    {
        $ports = (new NetworkPort())->find(['itemtype' => Phone::class, 'mac' => $mac]);
        $this->assertCount(1, $ports, 'One phone port with this MAC address');
        $phone = new Phone();
        $this->assertTrue($phone->getFromDB((int) reset($ports)['items_id']));

        return $phone;
    }

    /** @param array<string, mixed> $where */
    private function logs(array $where): int
    {
        return countElementsInTable('glpi_logs', $where);
    }

    /** @return array<string, mixed> dernière ligne écrite du journal, détail décodé */
    private function journal(): array
    {
        global $DB;

        $row = $DB->request(['FROM' => Installer::IMPORTS, 'ORDER' => ['id DESC'], 'LIMIT' => 1])->current();

        return ['details' => json_decode((string) $row['details'], true)] + $row;
    }

    private function entity(): int
    {
        $entityId = (int) (new \Entity())->add(['name' => 'PHPUnit tel ' . mt_rand(), 'entities_id' => 0]);
        $this->assertGreaterThan(0, $entityId);
        // GLPI ajoute la nouvelle entité à la session : elle en est retirée.
        $_SESSION['glpiactiveentities'] = [0];
        $_SESSION['glpiactiveentities_string'] = '0';

        return $entityId;
    }

    public function testListsOnlyTheDevicesWithAPhonePrefix(): void
    {
        [$phone, $port] = $this->device();
        $this->connect($port);
        [$cisco] = $this->device(self::CISCO, ['name' => 'PHPUnit cisco', 'last_inventory_update' => '2026-03-09 10:00:00']);
        [$other] = $this->device('02:00:00:49:00:02', ['name' => 'PHPUnit autre']);
        [$computer] = $this->device('80:5e:c0:49:00:03', ['name' => 'PHPUnit pc', 'itemtype' => \Computer::class]);
        [$hub] = $this->device('80:5e:c0:49:00:04', ['name' => 'PHPUnit hub', 'hub' => 1]);

        $row = $this->row($phone);
        $this->assertNotNull($row);
        $this->assertSame(['Yealink', false, self::MAC], [$row['maker'], $row['generalist'], $row['mac']]);
        $this->assertSame(['192.0.2.49'], $row['ips']);
        $this->assertSame('PHPUnit switch', $row['switches'][0]['name']);
        $this->assertTrue($row['can_update']);
        $this->assertTrue($this->row($cisco)['generalist'] ?? null, 'A generalist manufacturer proves nothing');
        $this->assertNull($this->row($other));
        $this->assertNull($this->row($computer), 'Already identified as something else by GLPI');
        $this->assertNull($this->row($hub));

        // Les fabricants spécialisés d'abord, même vus moins récemment ; liste bornée et signalée.
        $ids = array_column($this->phones()->candidates()['rows'], 'id');
        $this->assertLessThan(array_search($cisco, $ids, true), array_search($phone, $ids, true));
        $short = $this->phones()->candidates(1);
        $this->assertCount(1, $short['rows']);
        $this->assertTrue($short['more']);

        // Réglages : fabricant décoché, préfixe ajouté.
        $custom = new NetworkPhones(new PhoneMakers(['yealink'], '02:00:00:4 Example'));
        $this->assertNull($this->row($phone, $custom));
        $this->assertSame('Example', $this->row($other, $custom)['maker'] ?? null);
    }

    public function testThePreviewWritesNothing(): void
    {
        [$id] = $this->device();
        $before = [countElementsInTable('glpi_phones'), countElementsInTable('glpi_unmanageds')];

        $plans = $this->phones()->plan([(string) $id, $id, 'x', '-1', 999999999]);

        $this->assertSame([$id, 999999999], array_column($plans, 'id'));
        $this->assertSame(NetworkPhones::ACTION_CONVERT, $plans[0]['action']);
        $this->assertSame(['', 'Yealink'], $plans[0]['changes']['manufacturer']);
        $this->assertSame(NetworkPhones::REFUSE_NOT_LISTED, $plans[1]['reason']);
        $this->assertSame($before, [countElementsInTable('glpi_phones'), countElementsInTable('glpi_unmanageds')]);
    }

    public function testConvertsWithPortsConnectionAddressAndHistory(): void
    {
        [$id, $port] = $this->device(self::MAC, ['serial' => 'PHPUNIT-49', 'comment' => 'a']);
        $switchPort = $this->connect($port);
        $device = new Unmanaged();
        $this->assertTrue($device->update(['id' => $id, 'serial' => 'PHPUNIT-49-B']));
        $this->assertTrue($device->update(['id' => $id, 'sysdescr' => 'PHPUnit sysdescr']));
        $created = $this->logs(['itemtype' => Unmanaged::class, 'items_id' => $id]);
        $this->assertGreaterThan(2, $created);

        $this->assertSame(['converted' => 1, 'completed' => 0, 'rejected' => 0], $this->convert($id));

        $phone = $this->phoneByMac(self::MAC);
        $this->assertSame(['PHPUnit sip', 'PHPUNIT-49-B'], [$phone->fields['name'], $phone->fields['serial']]);
        $this->assertSame('Yealink', \Dropdown::getDropdownName('glpi_manufacturers', (int) $phone->fields['manufacturers_id']));
        $this->assertSame(0, countElementsInTable('glpi_unmanageds', ['id' => $id]));
        $networkPort = new NetworkPort();
        $this->assertTrue($networkPort->getFromDB($port), 'Same port, moved');
        $this->assertSame($phone->getID(), (int) $networkPort->fields['items_id']);
        $this->assertSame($switchPort, (int) (new NetworkPort_NetworkPort())->getOppositeContact($port));
        $this->assertSame(1, countElementsInTable('glpi_ipaddresses', [
            'name' => '192.0.2.49', 'mainitemtype' => Phone::class, 'mainitems_id' => $phone->getID(),
        ]));

        // Historique : rien ne reste sur l'équipement ; le numéro de série (option 4) devient celui d'un
        // téléphone (option 5) ; un champ qu'un téléphone n'a pas est gardé en texte.
        $this->assertSame(0, $this->logs(['itemtype' => [Unmanaged::class, 'plugin_telephonyinventory_converting']]));
        $mine = ['itemtype' => Phone::class, 'items_id' => $phone->getID()];
        $this->assertGreaterThanOrEqual($created, $this->logs($mine));
        $this->assertSame(1, $this->logs($mine + ['id_search_option' => 5, 'new_value' => 'PHPUNIT-49-B']));
        $this->assertSame(1, $this->logs($mine + [
            'linked_action' => \Log::HISTORY_LOG_SIMPLE_MESSAGE, 'new_value' => ['LIKE', '%PHPUnit sysdescr'],
        ]));

        // Aucun champ verrouillé : l'inventaire suivant peut encore renseigner le téléphone.
        $this->assertSame(0, countElementsInTable('glpi_lockedfields', $mine + ['field' => 'manufacturers_id']));
        $journal = $this->journal();
        $this->assertSame([PhoneImporter::SOURCE_NETWORK, 1], [$journal['source'], (int) $journal['created']]);

        // Relance : plus rien à convertir, aucun doublon.
        $again = (new UnmanagedConverter($this->phones()))->apply([$id => NetworkPhones::ACTION_CONVERT]);
        $this->assertSame(['converted' => 0, 'completed' => 0, 'rejected' => 1], $again);
        $this->phoneByMac(self::MAC);
    }

    public function testADeviceWithoutNameTakesItsMacAndKeepsItsTypedAddress(): void
    {
        [$id] = $this->device(strtoupper(self::MAC), ['name' => '', 'ip' => '192.0.2.50'], '');

        $this->assertSame(1, $this->convert($id)['converted']);

        $phone = $this->phoneByMac(self::MAC);
        $this->assertSame(self::MAC, $phone->fields['name']);
        $this->assertSame(1, countElementsInTable('glpi_ipaddresses', [
            'name' => '192.0.2.50', 'mainitemtype' => Phone::class, 'mainitems_id' => $phone->getID(),
        ]));
    }

    public function testCompletesTheKnownPhoneWithTheSameMac(): void
    {
        $phonesId = (int) (new Phone())->add(['name' => 'PHPUnit accueil', 'serial' => 'PHPUNIT-GARDE', 'entities_id' => 0]);
        $phonePort = $this->port(Phone::class, $phonesId, self::MAC, '192.0.2.49');
        [$id, $port] = $this->device(self::MAC, ['serial' => 'PHPUNIT-AUTRE', 'otherserial' => 'PHPUNIT-INV']);
        $second = $this->port(Unmanaged::class, $id, '80:5e:c0:49:00:09', '192.0.2.59');
        $switchPort = $this->connect($port);
        $before = countElementsInTable('glpi_phones');

        $plan = $this->phones()->planOne($id);
        $this->assertSame(NetworkPhones::ACTION_COMPLETE, $plan['action']);
        $this->assertSame($phonesId, $plan['phones_id']);
        $this->assertSame(['manufacturer', 'otherserial'], array_keys($plan['changes']));
        $this->assertSame(['converted' => 0, 'completed' => 1, 'rejected' => 0], $this->convert($id));

        $this->assertSame($before, countElementsInTable('glpi_phones'));
        $phone = $this->phoneByMac(self::MAC);
        $this->assertSame($phonesId, $phone->getID());
        $this->assertSame(
            ['PHPUnit accueil', 'PHPUNIT-GARDE', 'PHPUNIT-INV'],
            [$phone->fields['name'], $phone->fields['serial'], $phone->fields['otherserial']]
        );
        $this->assertSame($switchPort, (int) (new NetworkPort_NetworkPort())->getOppositeContact($phonePort));
        $moved = new NetworkPort();
        $this->assertTrue($moved->getFromDB($second), 'Port with another MAC address: moved');
        $this->assertSame([Phone::class, $phonesId], [$moved->fields['itemtype'], (int) $moved->fields['items_id']]);
        $this->assertSame(1, countElementsInTable('glpi_ipaddresses', ['name' => '192.0.2.49', 'mainitems_id' => $phonesId]));
        $this->assertSame(0, countElementsInTable('glpi_unmanageds', ['id' => $id]));
        $this->assertSame(0, countElementsInTable('glpi_networkports', ['id' => $port]));
        $this->assertSame(0, $this->logs(['itemtype' => Unmanaged::class, 'items_id' => $id, 'linked_action' => \Log::HISTORY_CREATE_ITEM]));
    }

    public function testAnotherAddressOfTheKnownPhoneIsAdded(): void
    {
        $phonesId = (int) (new Phone())->add(['name' => 'PHPUnit accueil', 'entities_id' => 0]);
        $phonePort = $this->port(Phone::class, $phonesId, self::MAC, '192.0.2.48');
        $kept = $this->connect($phonePort);
        [$id, $port] = $this->device();
        $this->connect($port);

        $this->assertSame(1, $this->convert($id)['completed']);

        foreach (['192.0.2.48', '192.0.2.49'] as $ip) {
            $this->assertSame(1, countElementsInTable('glpi_ipaddresses', ['name' => $ip, 'mainitems_id' => $phonesId]), $ip);
        }
        $this->assertSame($kept, (int) (new NetworkPort_NetworkPort())->getOppositeContact($phonePort), 'Connection kept');
    }

    public function testAPhoneKnownFromAnIpbxKeepsItsSource(): void
    {
        global $DB;

        $phonesId = (int) (new Phone())->add(['name' => 'PHPUnit ipbx', 'entities_id' => 0]);
        $row = ['phones_id' => $phonesId, 'mac' => self::MAC, 'source' => 'freepbx', 'source_key' => 'freepbx:4901'];
        $DB->insert(Installer::PHONES, $row);
        [$id, $port] = $this->device();

        $this->assertSame(1, $this->convert($id)['completed']);

        $this->assertSame(1, countElementsInTable(Installer::PHONES, $row));
        $moved = new NetworkPort();
        $this->assertTrue($moved->getFromDB($port));
        $this->assertSame($phonesId, (int) $moved->fields['items_id']);
    }

    public function testDoubtfulPhonesAreRefused(): void
    {
        [$id] = $this->device();
        $first = (int) (new Phone())->add(['name' => 'PHPUnit un', 'entities_id' => 0]);
        $this->port(Phone::class, $first, self::MAC);
        $this->assertTrue((new Phone())->delete(['id' => $first]));
        $this->assertSame(NetworkPhones::REFUSE_PHONE_IN_BIN, $this->phones()->planOne($id)['reason']);

        $second = (int) (new Phone())->add(['name' => 'PHPUnit deux', 'entities_id' => 0]);
        $this->port(Phone::class, $second, self::MAC);
        $this->assertSame(NetworkPhones::REFUSE_SEVERAL_PHONES, $this->phones()->planOne($id)['reason']);
        $this->assertSame(1, $this->convert($id)['rejected']);
        $this->assertSame(1, countElementsInTable('glpi_unmanageds', ['id' => $id]));
    }

    public function testAChangeSinceThePreviewIsRefused(): void
    {
        [$id] = $this->device();
        $announced = $this->phones()->planOne($id)['expected'];
        $phonesId = (int) (new Phone())->add(['name' => 'PHPUnit entre-temps', 'entities_id' => 0]);
        $this->port(Phone::class, $phonesId, self::MAC);

        $result = (new UnmanagedConverter($this->phones()))->apply([$id => $announced]);

        $this->assertSame(['converted' => 0, 'completed' => 0, 'rejected' => 1], $result);
        $this->assertSame(NetworkPhones::REFUSE_CHANGED, $this->journal()['details'][0]['reason']);
        $this->assertSame(1, countElementsInTable('glpi_unmanageds', ['id' => $id]));
    }

    public function testARefusalOfGlpiLeavesTheDeviceUntouched(): void
    {
        global $PLUGIN_HOOKS;

        [$id, $port] = $this->device();
        $logs = $this->logs(['itemtype' => Unmanaged::class, 'items_id' => $id]);
        $hooks = $PLUGIN_HOOKS;
        // Un autre plugin refuse le téléphone : la conversion du cœur supprimerait quand même l'équipement.
        $PLUGIN_HOOKS['pre_item_add']['telephonyinventory'] = [
            Phone::class => static function (Phone $phone): void {
                $phone->input = false;
            },
        ];
        try {
            $result = $this->convert($id);
        } finally {
            $PLUGIN_HOOKS = $hooks;
        }

        $this->assertSame(['converted' => 0, 'completed' => 0, 'rejected' => 1], $result);
        $this->assertSame(NetworkPhones::REFUSE_FAILED, $this->journal()['details'][0]['reason']);
        $this->assertSame(1, countElementsInTable('glpi_unmanageds', ['id' => $id]));
        $this->assertSame(1, countElementsInTable('glpi_networkports', ['id' => $port, 'itemtype' => Unmanaged::class]));
        $this->assertSame($logs, $this->logs(['itemtype' => Unmanaged::class, 'items_id' => $id]));
    }

    public function testRightsOnTheDeviceAndOnThePhone(): void
    {
        [$id] = $this->device();
        $rights = $_SESSION['glpiactiveprofile'];

        // Lecture seule de l'équipement : visible, jamais convertible.
        $_SESSION['glpiactiveprofile']['unmanaged'] = READ;
        $this->assertFalse($this->row($id)['can_update'] ?? null);
        $this->assertSame(NetworkPhones::REFUSE_DEVICE_RIGHT, $this->phones()->planOne($id)['reason']);
        $this->assertRefusedWithoutChange($id);

        // Aucun droit sur les équipements non gérés : ni liste, ni nom dans l'aperçu.
        $_SESSION['glpiactiveprofile']['unmanaged'] = 0;
        $this->assertNull($this->row($id));
        $this->assertNull($this->phones()->planOne($id)['device']);
        $this->assertFalse(MenuPage::data(MenuPage::TAB_IMPORT, '', ['devices' => [$id]])['network']['visible']);
        $this->assertRefusedWithoutChange($id);

        // Équipement modifiable, sans le droit de créer un téléphone.
        $_SESSION['glpiactiveprofile'] = ['phone' => READ | UPDATE] + $rights;
        $this->assertSame(PhoneImporter::REFUSE_NO_CREATE_RIGHT, $this->phones()->planOne($id)['reason']);
        $this->assertRefusedWithoutChange($id);

        // Téléphone connu en lecture seule : ni complété, ni nommé.
        $_SESSION['glpiactiveprofile'] = $rights;
        $phonesId = (int) (new Phone())->add(['name' => 'PHPUnit lecture', 'entities_id' => 0]);
        $this->port(Phone::class, $phonesId, self::MAC);
        $_SESSION['glpiactiveprofile'] = ['phone' => READ | CREATE] + $rights;
        $plan = $this->phones()->planOne($id);
        $this->assertSame([PhoneImporter::REFUSE_NO_UPDATE_RIGHT, ''], [$plan['reason'], $plan['phone_name']]);
        $this->assertRefusedWithoutChange($id);
    }

    private function assertRefusedWithoutChange(int $id): void
    {
        $before = countElementsInTable('glpi_phones');
        $result = (new UnmanagedConverter($this->phones()))->apply([$id => NetworkPhones::ACTION_CONVERT]);
        $this->assertSame(['converted' => 0, 'completed' => 0, 'rejected' => 1], $result);
        $this->assertSame($before, countElementsInTable('glpi_phones'));
        $this->assertSame(1, countElementsInTable('glpi_unmanageds', ['id' => $id]));
    }

    public function testEntitiesOfTheSessionAndOfTheSettings(): void
    {
        $hidden = $this->entity();
        [$foreign] = $this->device(self::MAC, ['entities_id' => $hidden]);
        $this->assertNull($this->row($foreign), 'Entity outside the session');
        $this->assertSame(NetworkPhones::REFUSE_NOT_LISTED, $this->phones()->planOne($foreign)['reason']);
        $this->assertRefusedWithoutChange($foreign);

        // Équipement récursif d'une entité parente : visible depuis la sous-entité, pas modifiable.
        [$parent] = $this->device('80:5e:c0:49:00:05', ['is_recursive' => 1]);
        $_SESSION['glpiactiveentities'] = [$hidden];
        $_SESSION['glpiactiveentities_string'] = (string) $hidden;
        $_SESSION['glpiparententities'] = [0];
        $this->assertFalse($this->row($parent)['can_update'] ?? null);
        $this->assertRefusedWithoutChange($parent);

        // Entités des réglages, avec leurs sous-entités.
        $_SESSION['glpiactiveentities'] = [0, $hidden];
        $_SESSION['glpiactiveentities_string'] = "0,$hidden";
        $scoped = new NetworkPhones(new PhoneMakers(), [$hidden]);
        $this->assertNotNull($this->row($foreign, $scoped));
        $this->assertNull($this->row($parent, $scoped));
        $this->assertSame(NetworkPhones::REFUSE_NOT_LISTED, $scoped->planOne($parent)['reason']);
        $this->assertNotNull($this->row($foreign, new NetworkPhones(new PhoneMakers(), [0])));

        $this->assertSame(1, $this->convert($foreign)['converted']);
        $this->assertSame($hidden, (int) $this->phoneByMac(self::MAC)->fields['entities_id']);
    }

    public function testTheScreenProposesThenPreviewsAndEscapes(): void
    {
        [$id] = $this->device(self::MAC, ['name' => '<script>alert(49)</script>']);
        [$cisco] = $this->device(self::CISCO);
        $render = static fn (array $query): string => TemplateRenderer::getInstance()->render(
            '@telephonyinventory/menu.html.twig',
            MenuPage::data(MenuPage::TAB_IMPORT, '', $query)
        );

        $list = $render([]);
        $this->assertStringContainsString('name="devices[]" value="' . $id . '"', $list);
        $this->assertStringNotContainsString('network_convert', $list);
        $this->assertStringNotContainsString('<script>alert(49)</script>', $list);

        $preview = $render(['devices' => [(string) $id, (string) $cisco, '999999999']]);
        $this->assertStringContainsString('name="devices[' . $id . ']" value="convert"', $preview);
        $this->assertStringContainsString('name="devices[' . $cisco . ']" value="convert"', $preview);
        $this->assertStringNotContainsString('name="devices[999999999]"', $preview);
        $this->assertStringContainsString('name="network_convert"', $preview);
        $this->assertStringNotContainsString('<script>alert(49)</script>', $preview);

        // Rien d'accepté : pas de bouton de confirmation.
        $this->assertStringNotContainsString('name="network_convert"', $render(['devices' => ['999999999']]));

        $this->convert($id);
        $journal = TemplateRenderer::getInstance()->render('@telephonyinventory/menu.html.twig', MenuPage::data(MenuPage::TAB_JOURNAL));
        $this->assertStringContainsString(self::MAC, $journal);
        $this->assertStringNotContainsString('<script>alert(49)</script>', $journal);
    }

    public function testNoConversionWhileAnImportIsRunning(): void
    {
        global $DB;

        [$id] = $this->device();
        $real = $DB;
        $DB = new class {
            public function getLock(string $name): bool
            {
                return $name !== PhoneImporter::LOCK;
            }
        };
        try {
            (new UnmanagedConverter($this->phones()))->apply([$id => NetworkPhones::ACTION_CONVERT]);
            $this->fail('ImportBusy expected');
        } catch (ImportBusy $busy) {
            $this->assertInstanceOf(ImportBusy::class, $busy);
        } finally {
            $DB = $real;
        }
        $this->assertSame(1, countElementsInTable('glpi_unmanageds', ['id' => $id]));
    }

    public function testSettings(): void
    {
        $keys = array_column(PhoneMakers::registry()['makers'], 'key');
        Config::save([
            'phone_makers'       => ['', ...array_diff($keys, ['cisco']), 'unknown'],
            'phone_prefixes'     => "020000 Example\nnot a prefix",
            'unmanaged_entities' => ['', '0', 'x', '999999999'],
        ]);
        $config = Config::load();
        $this->assertSame(
            ['cisco', '02:00:00 Example', '0'],
            [$config['phone_makers_off'], $config['phone_prefixes'], $config['unmanaged_entities']]
        );
        $makers = PhoneMakers::fromConfig();
        $this->assertNull($makers->find(self::CISCO));
        $this->assertSame('Example', $makers->find('02:00:00:00:00:01')['name'] ?? null);

        // Champs absents : réglages conservés. Entité hors de la session : conservée aussi.
        Config::save([]);
        $this->assertSame($config['phone_prefixes'], Config::load()['phone_prefixes']);
        $this->assertSame('0', Config::load()['unmanaged_entities']);
        Config::save(['unmanaged_entities' => '']);
        $this->assertSame('', Config::load()['unmanaged_entities'], 'List emptied: GLPI sends an empty string');
        Config::save(['unmanaged_entities' => ['0']]);
        $_SESSION['glpiactiveentities'] = [];
        $_SESSION['glpiactiveentities_string'] = '';
        Config::save(['unmanaged_entities' => '']);
        $this->assertSame('0', Config::load()['unmanaged_entities']);

        $html = TemplateRenderer::getInstance()->render('@telephonyinventory/_phone_makers.html.twig', [
            'values' => $config, 'phone_makers' => PhoneMakers::registry(), 'phone_makers_off' => ['cisco'],
            'unmanaged_entities' => [0],
        ]);
        $this->assertStringContainsString('name="phone_prefixes"', $html);
        $this->assertMatchesRegularExpression('/value="yealink" checked/', $html);
        $this->assertDoesNotMatchRegularExpression('/value="cisco" checked/', $html);
        $this->assertStringContainsString('name="unmanaged_entities[]"', $html);
    }
}
