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

/** Export CSV de la vue « Firmware » : point-virgule, UTF-8, sans formule exécutable. */
final class FirmwareExport
{
    /**
     * Cellule neutralisée contre l'injection de formules : une valeur qu'un tableur lirait comme une
     * formule est précédée d'une apostrophe (recommandation OWASP « CSV Injection »).
     */
    public static function neutralize(mixed $value): string
    {
        $value = (string) $value;

        return preg_match('/^(?:[\t\r\n]|\s*[=+\-@\x{FF1D}\x{FF0B}\x{FF0D}\x{FF20}])/u', $value) === 1
            ? "'" . $value
            : $value;
    }

    /**
     * @param list<list<mixed>> $lines en-tête compris
     */
    public static function csv(array $lines): string
    {
        $stream = fopen('php://temp', 'r+');
        if ($stream === false) {
            return '';
        }
        foreach ($lines as $line) {
            fputcsv($stream, array_map(self::neutralize(...), $line), ';', '"', '');
        }
        rewind($stream);
        $content = (string) stream_get_contents($stream);
        fclose($stream);

        // Marque d'ordre des octets : les tableurs reconnaissent l'UTF-8.
        return "\xEF\xBB\xBF" . $content;
    }

    /**
     * @param list<array<string, mixed>> $rows lignes de FirmwareView
     * @return list<list<mixed>>
     */
    public static function lines(array $rows): array
    {
        $fields = Labels::fields();
        $statuses = Labels::firmwareStatuses();
        $unknowns = Labels::firmwareUnknowns();
        $lines = [[
            $fields['name'], $fields['extension'], $fields['mac'], $fields['manufacturer'], $fields['model'],
            $fields['location'], __('Entity'), $fields['firmware'],
            __('Reference version', 'telephonyinventory'), __('Status'), __('Reason', 'telephonyinventory'),
        ]];
        foreach ($rows as $row) {
            $lines[] = [
                $row['name'], $row['extension'], $row['mac'], $row['manufacturer'], $row['model'],
                $row['location'], $row['entity'], $row['firmware'], $row['reference'],
                $statuses[$row['status']], $unknowns[$row['reason']] ?? '',
            ];
        }

        return $lines;
    }
}
