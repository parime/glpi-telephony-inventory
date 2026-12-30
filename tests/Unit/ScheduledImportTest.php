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

use GlpiPlugin\Telephonyinventory\IpbxSource;
use GlpiPlugin\Telephonyinventory\ScheduledImport;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../src/PhoneImporter.php';
require_once __DIR__ . '/../../src/IpbxSource.php';
require_once __DIR__ . '/../../src/ScheduledImport.php';

/** Issue #50 : réglages de l'import planifié indépendants de GLPI. */
final class ScheduledImportTest extends TestCase
{
    public function testEverySourceHasItsTaskAndSettingsPrefix(): void
    {
        $this->assertSame(IpbxSource::ALL, array_keys(ScheduledImport::TASKS));
        $this->assertSame(
            ['freepbx', 'asterisk', 'wazo', 'threecx', 'yeastar', 'cucm'],
            array_map(IpbxSource::prefix(...), IpbxSource::ALL)
        );
    }

    public function testTheFrequencyStaysBetweenOneHourAndOneWeek(): void
    {
        $this->assertSame(1, ScheduledImport::hours('0'));
        $this->assertSame(12, ScheduledImport::hours('12'));
        $this->assertSame(ScheduledImport::MAX_HOURS, ScheduledImport::hours('1000'));
        $this->assertSame(ScheduledImport::DEFAULT_HOURS, ScheduledImport::hours(''));
    }
}
