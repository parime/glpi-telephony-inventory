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

namespace GlpiPlugin\Telephonyinventory;

/**
 * Refus du serveur à écrire sous leur champ (#97, WCAG 3.3.1) : gardés en session le temps de la
 * redirection, puis reliés au champ par public/js/telephonyinventory-a11y.js.
 */
final class FormErrors
{
    private const SESSION_KEY = 'plugin_telephonyinventory_form_errors';

    /** @param string $field attribut name du champ */
    public static function add(string $field, string $message): void
    {
        $_SESSION[self::SESSION_KEY][$field] = $message;
    }

    /** Un champ au moins vient d'être refusé. */
    public static function any(): bool
    {
        return ($_SESSION[self::SESSION_KEY] ?? []) !== [];
    }

    /** @return array<string, string> champ => message, une seule fois */
    public static function take(): array
    {
        $errors = $_SESSION[self::SESSION_KEY] ?? [];
        unset($_SESSION[self::SESSION_KEY]);

        return is_array($errors) ? $errors : [];
    }
}
