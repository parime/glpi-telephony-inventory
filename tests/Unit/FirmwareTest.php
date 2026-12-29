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

use GlpiPlugin\Telephonyinventory\FirmwareExport;
use GlpiPlugin\Telephonyinventory\FirmwareReference;
use GlpiPlugin\Telephonyinventory\FirmwareVersion;
use GlpiPlugin\Telephonyinventory\FirmwareView;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../src/FirmwareVersion.php';
require_once __DIR__ . '/../../src/FirmwareReference.php';
require_once __DIR__ . '/../../src/FirmwareView.php';
require_once __DIR__ . '/../../src/FirmwareExport.php';

/**
 * Issue #51 : comparaison des versions de firmware des marques courantes (« inconnu » plutôt que
 * deviner), cellules CSV sans formule, validation de la saisie. Versions fictives.
 */
final class FirmwareTest extends TestCase
{
    /** @return iterable<string, array{0: string, 1: string, 2: ?int, 3?: string}> */
    public static function versions(): iterable
    {
        yield 'Yealink older' => ['96.86.0.70', '96.86.0.75', -1, 'Yealink'];
        yield 'Yealink numbers, not text' => ['96.86.0.9', '96.86.0.10', -1, 'Yealink'];
        yield 'Yealink same' => ['96.86.0.75', '96.86.0.75', 0, 'Yealink'];
        yield 'Yealink newer' => ['96.87.0.5', '96.86.0.75', 1, 'Yealink'];
        yield 'Yealink other family' => ['66.86.0.15', '96.86.0.75', null, 'YEALINK'];
        yield 'Poly major' => ['6.4.3.4250', '8.2.0.0345', -1, 'Poly'];
        yield 'Grandstream' => ['1.0.5.52', '1.0.11.4', -1, 'Grandstream'];
        yield 'Snom' => ['10.1.141.13', '8.9.3.80', 1, 'Snom'];
        yield 'v prefix' => ['v2.12.1', '2.12.1', 0];
        yield 'Cisco image name' => ['sip88xx.14-2-1-0101-100.loads', '14-2-1-0101-101', -1];
        yield 'Cisco image name with model' => ['SIP8845_65.12-8-1-0101-482', '14-1-1-0101-100', -1];
        yield 'Cisco SR' => ['12.8(1)SR2', '12.8(1)SR3', -1];
        yield 'Cisco without SR' => ['14.2(1)', '12.8(1)SR3', 1];
        yield 'Cisco multiplatform' => ['11-3-7MPP0001-272', '12-0-1MPP0001-100', -1];
        yield 'Cisco multiplatform against enterprise' => ['11-3-7MPP0001-272', '14-2-1-0101-100', null];
        yield 'Cisco parenthesis against dashes' => ['12.8(1)', '14-2-1-0101-100', null];
        yield 'different number of parts' => ['6.4.3', '6.4.3.4250', null];
        yield 'letters' => ['1.0.5.52b', '1.0.11.4', null];
        yield 'free text, identical' => ['Release B', 'release b', 0];
        yield 'free text, different' => ['Release A', 'Release B', null];
        yield 'single number' => ['75', '80', null];
        yield 'empty' => ['', '1.0', null];
    }

    #[DataProvider('versions')]
    public function testVersionsAreComparedOrUnknown(
        string $current,
        string $reference,
        ?int $expected,
        string $manufacturer = ''
    ): void {
        $this->assertSame($expected, FirmwareVersion::compare($current, $reference, $manufacturer));
    }

    public function testStatusAndItsReason(): void
    {
        $status = static fn (int $model, string $firmware, string $reference): array
            => array_values(FirmwareView::status($model, $firmware, $reference, ''));

        $this->assertSame([FirmwareView::UNKNOWN, FirmwareView::NO_MODEL], $status(0, '1.0', '1.0'));
        $this->assertSame([FirmwareView::UNKNOWN, FirmwareView::NO_REFERENCE], $status(1, '1.0', ''));
        $this->assertSame([FirmwareView::UNKNOWN, FirmwareView::NO_FIRMWARE], $status(1, ' ', '1.0'));
        $this->assertSame([FirmwareView::UNKNOWN, FirmwareView::NOT_COMPARABLE], $status(1, 'beta', '1.0'));
        $this->assertSame([FirmwareView::LATE, ''], $status(1, '1.0', '1.1'));
        $this->assertSame([FirmwareView::UP_TO_DATE, ''], $status(1, '1.2', '1.1'));
    }

    public function testFormulasAreNeutralisedInTheCsv(): void
    {
        foreach (['=1+1', '+33100000000', '-2', '@SUM(A1)', ' =cmd', "\t=1", "\r=1", "\u{FF1D}1"] as $value) {
            $this->assertSame("'" . $value, FirmwareExport::neutralize($value), $value);
        }
        $this->assertSame('96.86.0.75', FirmwareExport::neutralize('96.86.0.75'));
        $this->assertSame('', FirmwareExport::neutralize(''));

        $csv = FirmwareExport::csv([['a;b', '=1', 'x "y"']]);
        $this->assertStringStartsWith("\xEF\xBB\xBF", $csv);
        $this->assertStringContainsString('"a;b";\'=1;"x ""y"""', $csv);
    }

    public function testInputValidation(): void
    {
        $url = 'https://example.org/notes?version=1#top';
        $this->assertSame($url, FirmwareReference::url(' ' . $url . ' '));
        foreach (['http://example.org', 'javascript:alert(1)', 'https://', 'https://u:p@example.org', 'https://example.org/"x'] as $bad) {
            $this->assertSame('', FirmwareReference::url($bad), $bad);
        }
        $this->assertSame('2026-02-28', FirmwareReference::date('2026-02-28'));
        $this->assertSame('', FirmwareReference::date('2026-02-30'));
        $this->assertSame('', FirmwareReference::date('28/02/2026'));
        $this->assertSame('1.2', FirmwareReference::version(" 1.2\n"));
    }
}
