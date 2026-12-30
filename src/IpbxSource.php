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

use Session;

/**
 * Lecture d'un IPBX avec les réglages du plugin, commune à l'aperçu manuel (front/import.php) et à
 * l'import planifié (ScheduledImport) : même contenu, relu ensuite par ImportUpload::records().
 */
final class IpbxSource
{
    /** Sources lisibles, dans l'ordre des onglets de la configuration. */
    public const ALL = [
        PhoneImporter::SOURCE_FREEPBX,
        PhoneImporter::SOURCE_ASTERISK,
        PhoneImporter::SOURCE_WAZO,
        PhoneImporter::SOURCE_3CX,
        PhoneImporter::SOURCE_YEASTAR,
        PhoneImporter::SOURCE_CUCM,
    ];

    /** Sources qu'aucun utilisateur n'a encore confirmées sur un IPBX réel. */
    public const EXPERIMENTAL = [PhoneImporter::SOURCE_CUCM];

    /** Préfixe des réglages et des champs du formulaire de la source. */
    public static function prefix(string $source): string
    {
        return $source === PhoneImporter::SOURCE_3CX ? 'threecx' : $source;
    }

    /** Nom du produit (non traduit). */
    public static function name(string $source): string
    {
        return match ($source) {
            PhoneImporter::SOURCE_FREEPBX  => 'FreePBX',
            PhoneImporter::SOURCE_ASTERISK => 'Asterisk',
            PhoneImporter::SOURCE_WAZO     => 'Wazo',
            PhoneImporter::SOURCE_3CX      => '3CX',
            PhoneImporter::SOURCE_YEASTAR  => 'Yeastar',
            PhoneImporter::SOURCE_CUCM     => 'Cisco CUCM',
            default                        => $source,
        };
    }

    /** Client de la source d'après les réglages du plugin. */
    public static function client(string $source): AmiClient|FreePbxClient|RestClient
    {
        return match ($source) {
            PhoneImporter::SOURCE_FREEPBX  => FreePbxClient::fromConfig(),
            PhoneImporter::SOURCE_ASTERISK => AmiClient::fromConfig(),
            PhoneImporter::SOURCE_WAZO     => WazoClient::fromConfig(),
            PhoneImporter::SOURCE_3CX      => ThreeCxClient::fromConfig(),
            PhoneImporter::SOURCE_YEASTAR  => YeastarClient::fromConfig(),
            PhoneImporter::SOURCE_CUCM     => CucmClient::fromConfig(),
            default                        => throw new \InvalidArgumentException('unknown source'),
        };
    }

    /**
     * Lit la source.
     *
     * @return array{content: string, filename: string, source: string}
     * @throws IpbxError
     */
    public static function read(
        string $source,
        AmiClient|FreePbxClient|RestClient|null $client = null
    ): array {
        $client ??= self::client($source);
        $content = match (true) {
            $client instanceof FreePbxClient => $client->extensions(),
            $client instanceof AmiClient     => [
                'contacts' => $client->contacts(), 'read_at' => Session::getCurrentTime(),
            ],
            // Date de la lecture : dernier enregistrement des postes que Yeastar ou CUCM dit enregistrés.
            default                          => $client->inventory() + ['read_at' => Session::getCurrentTime()],
        };

        return [
            'content'  => (string) json_encode($content),
            'filename' => self::name($source) . ' ' . $client->host(),
            'source'   => $source,
        ];
    }
}
