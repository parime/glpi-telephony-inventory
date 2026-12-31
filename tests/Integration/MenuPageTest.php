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

    /** Un aperçu est seul à l'écran, confirmation en tête ; ce qui ne change pas est seulement compté. */
    public function testThePreviewIsAloneAndListsOnlyWhatChanges(): void
    {
        $header = "mac;name;extension\n";
        $known = "00:1a:2b:3c:4d:83;PHPUnit connu;78301\n";
        $token = ImportUpload::store($header . $known, 'connu.csv', 0);
        $stored = (array) ImportUpload::get($token);
        (new PhoneImporter(0))->apply(ImportUpload::records($stored)['records'], PhoneImporter::SOURCE_CSV, 'connu.csv');

        $same = $this->render(MenuPage::TAB_IMPORT, $token);
        $this->assertStringNotContainsString('PHPUnit connu', $same);
        $this->assertStringNotContainsString('<table', $same);
        $this->assertStringContainsString('name="confirm"', $same);

        $token = ImportUpload::store($header . $known . "00:1a:2b:3c:4d:84;PHPUnit neuf;78302\nzz;x;\n", 'neuf.csv', 0);
        $html = $this->render(MenuPage::TAB_IMPORT, $token);
        $this->assertStringNotContainsString('PHPUnit connu', $html);
        $this->assertStringNotContainsString('name="csv_file"', $html);
        $this->assertLessThan(strpos($html, '<table'), strpos($html, 'name="confirm"'), 'confirmation avant la liste');
        $this->assertLessThan(strpos($html, 'PHPUnit neuf'), strpos($html, '<code>zz</code>'), 'refus en tête de liste');
        $this->assertSame(1, substr_count($html, 'id="telephonyinventory-confirm-form"'));

        // Fichier illisible : le formulaire reste là pour en choisir un autre.
        $token = ImportUpload::store("name\nA\n", 'sans.csv', 0);
        $this->assertStringContainsString('name="csv_file"', $this->render(MenuPage::TAB_IMPORT, $token));
    }

    /** Une source réglée a son encadré ; les autres mènent chacune à leur onglet de réglage. */
    public function testOnlyTheSourcesSetUpHaveTheirOwnCard(): void
    {
        $data = MenuPage::data(MenuPage::TAB_IMPORT);
        $keys = array_filter(array_keys($data), static fn (string $key): bool => str_ends_with($key, '_ready'));
        $this->assertCount(6, $keys);
        $data = array_fill_keys($keys, false) + $data;
        $data['wazo_ready'] = true;

        $html = TemplateRenderer::getInstance()->render('@telephonyinventory/menu.html.twig', ['can_configure' => true] + $data);
        $this->assertStringContainsString('name="wazo"', $html);
        $this->assertStringNotContainsString('config.php?tab=wazo', $html);
        $this->assertStringNotContainsString('name="freepbx"', $html);
        foreach (['freepbx', 'asterisk', 'threecx', 'yeastar', 'cucm'] as $tab) {
            $this->assertStringContainsString('config.php?tab=' . $tab . '"', $html);
        }

        $reader = TemplateRenderer::getInstance()->render('@telephonyinventory/menu.html.twig', ['can_configure' => false] + $data);
        $this->assertStringNotContainsString('config.php', $reader);
        $this->assertStringContainsString('Yeastar', $reader);
    }

    /** Page vide : le bouton d'import, ou à qui s'adresser quand le profil ne peut que lire. */
    public function testEmptyPagesOfferTheImportOnlyToThoseWhoCanRunIt(): void
    {
        $empty = ['phones' => [], 'imports' => [], 'any_phone' => false, 'any_line' => false];
        $tabs = [
            MenuPage::TAB_PHONES, MenuPage::TAB_JOURNAL, MenuPage::TAB_FIRMWARE, MenuPage::TAB_NETWORKS, MenuPage::TAB_NUMBERS,
        ];
        foreach ([ALLSTANDARDRIGHT => 1, READ => 0] as $right => $expected) {
            $this->withPluginRight($right);
            foreach ($tabs as $tab) {
                $html = TemplateRenderer::getInstance()->render('@telephonyinventory/menu.html.twig', $empty + MenuPage::data($tab));
                $this->assertSame($expected, preg_match('/tab=import" class="btn/', $html), $tab);
                $this->assertStringContainsString('class="empty-title"', $html, $tab);
            }
        }
    }

    public function testALimitedListAndAFailingSourceGiveTheNextStep(): void
    {
        $data = MenuPage::data(MenuPage::TAB_PHONES);
        $html = TemplateRenderer::getInstance()->render(
            '@telephonyinventory/menu.html.twig',
            ['failing' => ['Wazo'], 'limit' => 0] + $data
        );
        $this->assertStringContainsString('href="' . $data['list_url'] . '"', $html);
        $this->assertMatchesRegularExpression('/href="[^"]*tab=journal" class="ms-1/', $html);
    }
}
