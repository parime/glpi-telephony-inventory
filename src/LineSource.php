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
 * Lecture des trunks et des numéros publics (#55) d'une source déjà réglée pour les postes. Désactivée
 * par défaut, source par source (réglage « <source>_lines »).
 */
final class LineSource
{
    /** Sources qui documentent la lecture des routes entrantes. */
    public const ALL = [
        PhoneImporter::SOURCE_FREEPBX,
        PhoneImporter::SOURCE_WAZO,
        PhoneImporter::SOURCE_3CX,
        PhoneImporter::SOURCE_YEASTAR,
    ];

    /** Préfixe de la source dans l'aperçu gardé en session et dans le journal des imports. */
    public const PREFIX = 'lines:';

    public static function isEnabled(string $source): bool
    {
        return in_array($source, self::ALL, true) && Config::load()[IpbxSource::prefix($source) . '_lines'] === '1';
    }

    public static function anyEnabled(): bool
    {
        return array_filter(self::ALL, self::isEnabled(...)) !== [];
    }

    /** Source désignée par un aperçu ou une ligne du journal, vide s'il ne s'agit pas de lignes. */
    public static function of(string $stored): string
    {
        return str_starts_with($stored, self::PREFIX) ? substr($stored, strlen(self::PREFIX)) : '';
    }

    /**
     * @return array{content: string, filename: string, source: string}
     * @throws IpbxError
     */
    public static function read(string $source, FreePbxClient|RestClient|null $client = null): array
    {
        $client ??= match ($source) {
            PhoneImporter::SOURCE_FREEPBX => FreePbxClient::fromConfig(),
            PhoneImporter::SOURCE_WAZO    => WazoClient::fromConfig(),
            PhoneImporter::SOURCE_3CX     => ThreeCxClient::fromConfig(),
            PhoneImporter::SOURCE_YEASTAR => YeastarClient::fromConfig(),
            default                       => throw new \InvalidArgumentException('unknown source'),
        };

        return [
            'content'  => (string) json_encode($client->lines()),
            'filename' => IpbxSource::name($source) . ' ' . $client->host(),
            'source'   => self::PREFIX . $source,
        ];
    }

    /**
     * Lignes de ce qui a été gardé en session.
     *
     * @param array{content: string, source: string} $stored
     * @return array{
     *     records: list<LineRecord>,
     *     rejected: list<array{line: int, reason: string, value: string}>,
     *     error: string|null
     * }
     */
    public static function records(array $stored): array
    {
        $read = json_decode($stored['content'], true);

        return LineReader::read(self::of($stored['source']), is_array($read) ? $read : []);
    }
}
