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

use GlpiPlugin\Telephonyinventory\FormErrors;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../src/FormErrors.php';

/** Refus du serveur écrits sous leur champ (#97) : gardés pour un seul affichage. */
final class FormErrorsTest extends TestCase
{
    /** @var array<string, mixed> */
    private array $session = [];

    protected function setUp(): void
    {
        $this->session = $_SESSION ?? [];
        $_SESSION = [];
    }

    protected function tearDown(): void
    {
        $_SESSION = $this->session;
    }

    public function testErrorsAreGivenOnce(): void
    {
        self::assertSame([], FormErrors::take());
        self::assertFalse(FormErrors::any());

        FormErrors::add('remote_ranges', 'refus 1');
        FormErrors::add('phone_prefixes', 'refus 2');

        self::assertTrue(FormErrors::any());
        self::assertSame(['remote_ranges' => 'refus 1', 'phone_prefixes' => 'refus 2'], FormErrors::take());
        self::assertSame([], FormErrors::take());
    }
}
