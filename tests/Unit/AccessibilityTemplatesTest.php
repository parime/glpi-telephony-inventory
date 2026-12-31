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

namespace GlpiPlugin\Telephonyinventory\Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Accessibilité des gabarits (#97) : ce qui a été corrigé ne revient pas. Lecture de fichiers seulement,
 * ni GLPI ni base. Limites connues : docs/ACCESSIBILITY.md.
 */
final class AccessibilityTemplatesTest extends TestCase
{
    private const ROOT = __DIR__ . '/../..';

    /** @return array<string, array{string, string}> motif interdit, et quoi faire */
    public static function forbidden(): array
    {
        return [
            'icône lue à voix haute'      => ['#<i\b(?![^>]*aria-hidden="true")[^>]*>#', 'aria-hidden="true"'],
            'bouton ou lien sans texte'   => [
                '#<(a|button|summary)\b(?![^<]*aria-label=)[^<]*>\s*(?:<i\b[^>]*></i>\s*)*</\1>#',
                'aria-label',
            ],
            'infobulle, hors du clavier'  => ['#<[a-z][^>]*\stitle="#', 'texte visible'],
            'en-tête sans portée'         => ['#<th\b(?![^>]*\bscope=)[^>]*>#', 'scope="col"'],
            'en-tête vide'                => ['#<th\b[^<]*>\s*</th>#', 'texte en visually-hidden'],
            'tableau sans nom'            => ['#<table\b(?![^>]*aria-label=)[^>]*>#', 'aria-label'],
            'tableau hors d\'un cadre'    => [
                '#table-responsive"[^>]*>\s*<table\b(*SKIP)(*FAIL)|<table\b#',
                'bloc table-responsive',
            ],
            'titre qui saute un niveau'   => ['#<h[3-6]\b#', 'h2 sous le h1 de la page, avec une classe h3 ou h4'],
            'lien qui fait office de bouton' => ['#<a\b[^>]*role="button"#', 'button'],
            'ordre du clavier forcé'      => ['#tabindex="[1-9]#', 'tabindex="0"'],
            'image sans alternative'      => ['#<(?:img|svg|canvas)\b(?![^>]*(?:alt|aria-label|aria-hidden)=)#', 'alt'],
        ];
    }

    #[DataProvider('forbidden')]
    public function testTemplatesDoNotBringTheDefectBack(string $pattern, string $remedy): void
    {
        $found = [];
        foreach (self::templates() as $name => $source) {
            preg_match_all($pattern, $source, $matches);
            self::assertSame(PREG_NO_ERROR, preg_last_error(), $name);
            foreach ($matches[0] as $extract) {
                $found[] = $name . ' : ' . trim($extract);
            }
        }

        self::assertSame([], $found, 'À écrire : ' . $remedy);
    }

    /** @return array<string, array{string, string}> */
    public static function defects(): array
    {
        return [
            'icône'     => ['icône lue à voix haute', '<i class="ti ti-x"></i>'],
            'bouton'    => ['bouton ou lien sans texte', '<button type="submit"><i class="ti ti-x" aria-hidden="true"></i></button>'],
            'infobulle' => ['infobulle, hors du clavier', '<span title="Aide">?</span>'],
            'en-tête'   => ['en-tête sans portée', '<th>Nom</th>'],
            'vide'      => ['en-tête vide', '<th scope="col"></th>'],
            'nom'       => ['tableau sans nom', '<table class="table">'],
            'cadre'     => ['tableau hors d\'un cadre', '<div class="card"> <table class="table">'],
            'titre'     => ['titre qui saute un niveau', '<h3 class="card-title">'],
            'lien'      => ['lien qui fait office de bouton', '<a href="#x" role="button">'],
        ];
    }

    #[DataProvider('defects')]
    public function testEachRuleSeesItsDefect(string $rule, string $defect): void
    {
        self::assertMatchesRegularExpression(self::forbidden()[$rule][0], $defect);
    }

    public function testPagesHaveOneHeadingAndLinkedTabs(): void
    {
        foreach (['menu.html.twig', 'config.html.twig'] as $page) {
            self::assertSame(1, substr_count(self::templates()[$page], '<h1 '), $page);
        }
        $config = self::templates()['config.html.twig'];
        preg_match_all('#aria-controls="telephonyinventory-config-(\w+)"#', $config, $tabs);
        self::assertNotEmpty($tabs[1]);
        foreach ($tabs[1] as $tab) {
            self::assertStringContainsString('id="telephonyinventory-tab-' . $tab . '"', $config);
            self::assertStringContainsString('aria-labelledby="telephonyinventory-tab-' . $tab . '"', $config);
        }
    }

    public function testRefusedFieldsAreLinkedToTheirMessage(): void
    {
        $script = (string) file_get_contents(self::ROOT . '/public/js/telephonyinventory-a11y.js');

        self::assertStringContainsString("setAttribute('aria-invalid', 'true')", $script);
        self::assertStringContainsString("setAttribute('aria-describedby'", $script);
        self::assertStringContainsString(
            "'js/telephonyinventory-a11y.js'",
            (string) file_get_contents(self::ROOT . '/setup.php')
        );
        foreach (['menu.html.twig', 'config.html.twig'] as $page) {
            self::assertStringContainsString('data-telephonyinventory-errors=', self::templates()[$page], $page);
        }
    }

    /** @return array<string, string> gabarits affichés à l'écran, sans les commentaires Twig */
    private static function templates(): array
    {
        $files = [];
        foreach ((array) glob(self::ROOT . '/templates/*.twig') as $path) {
            // Contenu d'un ticket, affiché par GLPI.
            if (basename((string) $path) !== 'firmware_ticket.html.twig') {
                $source = (string) file_get_contents((string) $path);
                $files[basename((string) $path)] = (string) preg_replace('/\{#.*?#\}/s', '', $source);
            }
        }

        return $files;
    }
}
