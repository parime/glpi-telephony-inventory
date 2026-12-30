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

use GlpiPlugin\Telephonyinventory\PhoneMakers;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../src/Normalizer.php';
require_once __DIR__ . '/../../src/PhoneMakers.php';

/** Issue #49 : fabricants reconnus par le préfixe MAC, liste livrée (registre de l'IEEE) et préfixes ajoutés. */
final class PhoneMakersTest extends TestCase
{
    public function testTheShippedListCitesItsSourceAndIsWellFormed(): void
    {
        $registry = PhoneMakers::registry();
        $this->assertStringStartsWith('https://standards-oui.ieee.org/', $registry['url']);
        $this->assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}$/', $registry['date']);
        $all = [];
        foreach ($registry['makers'] as $maker) {
            $this->assertNotSame([], $maker['organizations'], $maker['key']);
            $this->assertNotSame([], $maker['prefixes'], $maker['key']);
            foreach ($maker['prefixes'] as $prefix) {
                $this->assertMatchesRegularExpression('/^(?:[0-9A-F]{6}|[0-9A-F]{7}|[0-9A-F]{9})$/', $prefix);
                $all[] = $prefix;
            }
        }
        $this->assertSame($all, array_values(array_unique($all)), 'A prefix belongs to one manufacturer');
    }

    public function testSpecialisedAndGeneralistManufacturers(): void
    {
        $makers = new PhoneMakers();

        $this->assertSame(['name' => 'Yealink', 'generalist' => false], $makers->find('80:5e:c0:00:00:01'));
        $cisco = null;
        foreach (PhoneMakers::registry()['makers'] as $maker) {
            $cisco = $maker['key'] === 'cisco' ? $maker : $cisco;
        }
        $this->assertNotNull($cisco);
        $prefix = strtolower(implode(':', str_split($cisco['prefixes'][0], 2)));
        $this->assertSame(['name' => 'Cisco', 'generalist' => true], $makers->find($prefix . ':00:00:01'));
        $this->assertContains($prefix, $makers->prefixes(true));
        $this->assertNotContains($prefix, $makers->prefixes(false));
        $this->assertNull($makers->find('02:00:00:00:00:01'));

        // Fabricant décoché : ses préfixes ne sont plus recherchés.
        $without = new PhoneMakers(['yealink', 'cisco']);
        $this->assertNull($without->find('80:5e:c0:00:00:01'));
        $this->assertNull($without->find($prefix . ':00:00:01'));
        $this->assertNotNull($without->find('00:04:13:00:00:01'));
    }

    public function testCustomPrefixesWinAndTheLongestOneIsUsed(): void
    {
        $makers = new PhoneMakers([], "02:00:00:1 Example Mini\n02-00-00 Example\n805EC0 Reception phones");

        $this->assertSame('Example Mini', $makers->find('02:00:00:1f:00:01')['name'] ?? null);
        $this->assertSame('Example', $makers->find('02:00:00:2f:00:01')['name'] ?? null);
        $this->assertSame('Reception phones', $makers->find('80:5e:c0:00:00:01')['name'] ?? null);
        $this->assertContains('02:00:00:1', $makers->prefixes(false));
    }

    /** @return iterable<string, array{string, array<string, string>, int}> */
    public static function customTexts(): iterable
    {
        yield 'empty' => ["\n  \n", [], 0];
        yield 'separators' => ["80:5E:C0;Yealink\r\n00-04-13, Snom", ['80:5e:c0' => 'Yealink', '00:04:13' => 'Snom'], 0];
        yield 'prefix alone' => ['0004.13', ['00:04:13' => ''], 0];
        yield 'block sizes of the registry' => ["0200001\n020000123", ['02:00:00:1' => '', '02:00:00:12:3' => ''], 0];
        yield 'invalid lines' => ["80:5E\n805EC01234\nYealink\nzz:zz:zz X", [], 4];
    }

    /** @param array<string, string> $expected */
    #[DataProvider('customTexts')]
    public function testReadsTheCustomPrefixes(string $text, array $expected, int $refused): void
    {
        $this->assertSame(['prefixes' => $expected, 'refused' => $refused], PhoneMakers::custom($text));
        $this->assertSame($expected, PhoneMakers::custom(PhoneMakers::customText($expected))['prefixes']);
    }

    public function testTheNumberOfCustomPrefixesIsLimited(): void
    {
        $lines = array_map(static fn (int $i): string => sprintf('%06x', $i), range(1, PhoneMakers::MAX_CUSTOM + 2));
        $read = PhoneMakers::custom(implode("\n", $lines));

        $this->assertCount(PhoneMakers::MAX_CUSTOM, $read['prefixes']);
        $this->assertSame(2, $read['refused']);
    }
}
