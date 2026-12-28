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
use GlpiPlugin\Telephonyinventory\FirmwareExport;
use GlpiPlugin\Telephonyinventory\FirmwareReference;
use GlpiPlugin\Telephonyinventory\FirmwareTicket;
use GlpiPlugin\Telephonyinventory\FirmwareView;
use GlpiPlugin\Telephonyinventory\Install\Installer;
use GlpiPlugin\Telephonyinventory\MenuPage;
use GlpiPlugin\Telephonyinventory\PhoneImporter;
use GlpiPlugin\Telephonyinventory\PhoneRecord;

/**
 * Issue #51 : référence de firmware par modèle, postes en retard, filtres, export, entités, et
 * ticket de mise à jour créé sur demande seulement, un seul ouvert par modèle. Données fictives.
 */
final class FirmwareTest extends IntegrationTestCase
{
    private int $model = 0;

    /** @var array<string, int> */
    private array $phones = [];

    protected function setUp(): void
    {
        parent::setUp();
        $_SESSION['glpi_currenttime'] = '2026-03-10 09:00:00';
        $_SESSION['glpiactive_entity'] = 0;
        $this->withPluginRight(ALLSTANDARDRIGHT);
        $this->model = (int) (new \PhoneModel())->add(['name' => 'PHPUnit T99']);
        foreach (['late' => '1.0.0', 'ok' => '2.0.0', 'odd' => 'beta'] as $key => $firmware) {
            $this->phones[$key] = $this->phone('PHPUnit fw ' . $key, $firmware);
        }
    }

    private function phone(string $name, string $firmware, int $entity = 0): int
    {
        global $DB;

        $id = (int) (new \Phone())->add(['name' => $name, 'entities_id' => $entity, 'phonemodels_id' => $this->model]);
        $this->assertGreaterThan(0, $id);
        $DB->insert(Installer::PHONES, ['phones_id' => $id, 'firmware' => $firmware, 'source' => 'csv']);

        return $id;
    }

    private function reference(string $version = '2.0.0'): void
    {
        FirmwareReference::save([$this->model => [
            'version' => $version, 'release_date' => '2026-02-01', 'url' => 'https://example.org/notes',
        ]]);
    }

    /** @return array<int, string> état par téléphone de ce test */
    private function statuses(): array
    {
        $statuses = [];
        foreach (FirmwareView::rows() as $row) {
            if ((int) $row['phonemodels_id'] === $this->model) {
                $statuses[(int) $row['phones_id']] = $row['status'];
            }
        }

        return $statuses;
    }

    public function testReferenceIsSavedAndValidated(): void
    {
        $this->reference();
        $refused = FirmwareReference::save([$this->model => [
            'version' => '2.1.0', 'release_date' => '2026-13-01', 'url' => 'http://example.org',
        ]]);

        $this->assertSame(['invalid_date' => 1, 'invalid_url' => 1, 'missing_version' => 0], $refused);
        $saved = FirmwareReference::all()[$this->model];
        $this->assertSame('2.1.0', $saved['version']);
        $this->assertSame('2026-02-01', $saved['release_date']);
        $this->assertSame('https://example.org/notes', $saved['url']);
        $this->assertContains($this->model, array_column(FirmwareReference::forSettings(), 'id'));

        FirmwareReference::save([$this->model => ['version' => '', 'release_date' => '', 'url' => '']]);
        $this->assertSame('', FirmwareReference::all()[$this->model]['version']);

        (new \PhoneModel())->delete(['id' => $this->model], true);
        $this->assertArrayNotHasKey($this->model, FirmwareReference::all());
    }

    public function testPhonesAreLateUpToDateOrUnknownWithinTheSessionEntities(): void
    {
        $this->assertSame([FirmwareView::UNKNOWN], array_values(array_unique($this->statuses())));
        $this->reference();
        $entity = (int) (new \Entity())->add(['name' => 'PHPUnit firmware', 'entities_id' => 0]);
        $_SESSION['glpiactiveentities'] = [0, $entity];
        $_SESSION['glpiactiveentities_string'] = "0,$entity";
        $hidden = $this->phone('PHPUnit fw hidden', '1.0.0', $entity);
        $this->assertArrayHasKey($hidden, $this->statuses());

        $_SESSION['glpiactiveentities'] = [0];
        $_SESSION['glpiactiveentities_string'] = '0';
        $this->assertSame([
            $this->phones['late'] => FirmwareView::LATE,
            $this->phones['odd']  => FirmwareView::UNKNOWN,
            $this->phones['ok']   => FirmwareView::UP_TO_DATE,
        ], $this->statuses());

        $data = FirmwareView::data(['model' => (string) $this->model, 'status' => 'late']);
        $this->assertSame(1, $data['total']);
        $this->assertSame(1, $data['counts'][FirmwareView::UNKNOWN]);
        $this->assertSame('model=' . $this->model . '&status=late', $data['export_query']);
    }

    public function testExportNeutralisesFormulas(): void
    {
        $this->reference();
        $id = $this->phone('=HYPERLINK("https://example.org")', '1.0.0');
        $rows = FirmwareView::apply(FirmwareView::rows(), FirmwareView::filters(['model' => $this->model]));
        $csv = FirmwareExport::csv(FirmwareExport::lines($rows));

        $this->assertStringContainsString('\'=HYPERLINK(', $csv);
        $this->assertCount(4, $rows);
        $this->assertContains($id, array_map('intval', array_column($rows, 'phones_id')));
    }

    public function testATicketIsOnlyCreatedOnDemandAndOnlyOneStaysOpen(): void
    {
        $this->reference();
        $before = countElementsInTable('glpi_tickets');
        FirmwareView::data([]);
        $this->assertSame($before, countElementsInTable('glpi_tickets'), 'Never automatic');

        $result = FirmwareTicket::create($this->model);
        $this->assertSame(FirmwareTicket::CREATED, $result['result']);
        $this->assertSame($before + 1, countElementsInTable('glpi_tickets'));
        $this->assertSame(1, countElementsInTable('glpi_items_tickets', [
            'tickets_id' => $result['tickets_id'], 'itemtype' => 'Phone', 'items_id' => $this->phones['late'],
        ]));
        $ticket = new \Ticket();
        $this->assertTrue($ticket->getFromDB($result['tickets_id']));
        $this->assertStringContainsString('PHPUnit fw late', (string) $ticket->fields['content']);
        $this->assertStringNotContainsString('PHPUnit fw ok', (string) $ticket->fields['content']);

        $this->assertSame(FirmwareTicket::ALREADY_OPEN, FirmwareTicket::create($this->model)['result']);
        $this->assertSame($before + 1, countElementsInTable('glpi_tickets'));

        global $DB;
        $DB->update('glpi_tickets', ['status' => \Ticket::CLOSED], ['id' => $result['tickets_id']]);
        $this->assertSame(FirmwareTicket::CREATED, FirmwareTicket::create($this->model)['result']);
    }

    public function testATicketNeedsTheRightAndALatePhone(): void
    {
        $this->assertSame(FirmwareTicket::NOTHING_LATE, FirmwareTicket::create($this->model)['result']);
        $this->reference();
        $_SESSION['glpiactiveprofile']['ticket'] = READ;

        $this->assertSame(FirmwareTicket::FORBIDDEN, FirmwareTicket::create($this->model)['result']);
        $proposal = FirmwareTicket::proposals(FirmwareView::rows(), $this->model)[0];
        $this->assertFalse($proposal['can_create']);
    }

    public function testTheTabAndTheSettingsRenderAndEscape(): void
    {
        $this->reference();
        $this->phone('<script>alert(51)</script>', '1.0.0');
        $this->assertSame(MenuPage::TAB_FIRMWARE, MenuPage::tab('firmware'));

        $html = TemplateRenderer::getInstance()->render(
            '@telephonyinventory/menu.html.twig',
            MenuPage::data(MenuPage::TAB_FIRMWARE, '', ['model' => $this->model])
        );
        $this->assertStringContainsString('firmware.export.php?model=' . $this->model, $html);
        $this->assertStringContainsString('firmware.ticket.php', $html);
        $this->assertStringContainsString('name="_glpi_csrf_token"', $html);
        $this->assertStringNotContainsString('<script>alert(51)</script>', $html);

        $config = TemplateRenderer::getInstance()->render('@telephonyinventory/config.html.twig', [
            'values'          => \GlpiPlugin\Telephonyinventory\Config::forDisplay(),
            'firmware_models' => FirmwareReference::forSettings(),
            'plugin_version'  => ['installed' => '0', 'latest' => null, 'state' => 'unknown', 'reason' => null,
                'checked_at' => null],
        ]);
        $this->assertStringContainsString('name="firmware[' . $this->model . '][version]"', $config);
    }
}
