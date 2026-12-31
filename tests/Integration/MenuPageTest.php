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
use GlpiPlugin\Telephonyinventory\FormErrors;
use GlpiPlugin\Telephonyinventory\ImportUpload;
use GlpiPlugin\Telephonyinventory\MenuPage;
use GlpiPlugin\Telephonyinventory\PhoneImporter;

/**
 * Issue #1 : page d'usage (postes, import avec aperçu, journal) rendue par son vrai gabarit, onglet
 * d'import réservé au droit de modification, aperçu qui n'écrit rien et échappe les valeurs du
 * fichier. Assertions sur la structure, jamais sur un libellé traduit.
 */
final class MenuPageTest extends IntegrationTestCase
{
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

    private function render(string $tab, string $token = ''): string
    {
        return TemplateRenderer::getInstance()->render('@telephonyinventory/menu.html.twig', MenuPage::data($tab, $token));
    }

    public function testTheImportTabNeedsTheUpdateRight(): void
    {
        $this->assertSame(MenuPage::TAB_IMPORT, MenuPage::tab('import'));
        $this->assertSame(MenuPage::TAB_JOURNAL, MenuPage::tab('journal'));
        $this->assertSame(MenuPage::TAB_PHONES, MenuPage::tab('<script>'));

        $this->withPluginRight(READ);
        $this->assertSame(MenuPage::TAB_PHONES, MenuPage::tab('import'));
        $urls = array_column(MenuPage::data(MenuPage::TAB_PHONES)['tabs'], 'url');
        $this->assertCount(4, $urls);
        $this->assertStringNotContainsString('tab=import', implode(' ', $urls));
    }

    public function testEachTabRenders(): void
    {
        (new PhoneImporter(0))->apply([], PhoneImporter::SOURCE_CSV, 'phpunit-vide.csv');

        $phones = $this->render(MenuPage::TAB_PHONES);
        $this->assertStringContainsString('tab=import', $phones);

        $import = $this->render(MenuPage::TAB_IMPORT);
        $this->assertStringContainsString('enctype="multipart/form-data"', $import);
        $this->assertStringContainsString('name="csv_file"', $import);

        // Refus du serveur (#97) : transmis une fois au formulaire, échappé.
        FormErrors::add('csv_file', '<b>refus</b>');
        $refused = $this->render(MenuPage::TAB_IMPORT);
        $this->assertStringContainsString('data-telephonyinventory-errors="{&quot;csv_file', $refused);
        $this->assertStringNotContainsString('<b>refus</b>', $refused);
        $this->assertStringContainsString('data-telephonyinventory-errors="[]"', $this->render(MenuPage::TAB_IMPORT));
        $this->assertStringContainsString('name="_glpi_csrf_token"', $import);

        $journal = $this->render(MenuPage::TAB_JOURNAL);
        $this->assertStringContainsString('phpunit-vide.csv', $journal);
    }

    public function testThePreviewWritesNothingAndEscapesTheFile(): void
    {
        $before = countElementsInTable('glpi_phones');
        $csv = "mac;name;ip\n00:1a:2b:3c:4d:81;<script>alert(1)</script>;\nzz;x;\n";
        $token = ImportUpload::store($csv, 'phpunit<b>.csv', 0);

        $html = $this->render(MenuPage::TAB_IMPORT, $token);

        $this->assertSame($before, countElementsInTable('glpi_phones'));
        $this->assertStringContainsString('name="confirm"', $html);
        $this->assertStringContainsString('value="' . $token . '"', $html);
        $this->assertStringNotContainsString('<script>alert(1)</script>', $html);
        $this->assertStringContainsString('&lt;script&gt;alert(1)&lt;/script&gt;', $html);
        $this->assertStringNotContainsString('phpunit<b>.csv', $html);
        $this->assertCount(1, MenuPage::data(MenuPage::TAB_IMPORT, $token)['preview']['rejected']);
    }

    public function testAnUnknownOrForeignPreviewIsExpired(): void
    {
        $this->assertTrue(MenuPage::data(MenuPage::TAB_IMPORT, 'unknown-token')['expired']);

        $token = ImportUpload::store("mac\n00:1a:2b:3c:4d:82\n", 'a.csv', 999999);
        $data = MenuPage::data(MenuPage::TAB_IMPORT, $token);
        $this->assertTrue($data['expired'], 'Entity outside the session');
        $this->assertArrayNotHasKey('preview', $data);

        $token = ImportUpload::store("name\nA\n", 'b.csv', 0);
        $this->assertNotSame('', MenuPage::data(MenuPage::TAB_IMPORT, $token)['preview']['error']);
        $this->assertStringNotContainsString('name="confirm"', $this->render(MenuPage::TAB_IMPORT, $token));
    }
}
