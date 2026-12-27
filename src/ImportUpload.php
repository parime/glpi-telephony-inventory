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
 * Fichier CSV déposé pour un import : contrôles du dépôt (taille, extension, type réel) puis
 * conservation en session le temps de l'aperçu. Le fichier n'est jamais écrit sur le disque de
 * GLPI ; l'aperçu et l'import relisent le même contenu.
 */
final class ImportUpload
{
    public const ERROR_UPLOAD = 'upload';
    public const ERROR_TYPE = 'type';
    public const ERROR_EXPIRED = 'expired';

    private const SESSION_KEY = 'plugin_telephonyinventory_import';

    /** Types MIME qu'un export CSV peut avoir selon l'outil qui l'a produit. */
    private const MIME_TYPES = ['text/plain', 'text/csv', 'application/csv', 'text/x-csv', 'application/vnd.ms-excel'];

    /**
     * @param array<string, mixed> $file entrée de $_FILES
     * @return array{content: string, filename: string}|string contenu, ou code d'erreur
     */
    public static function receive(array $file): array|string
    {
        $tmp = (string) ($file['tmp_name'] ?? '');
        if ((int) ($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || $tmp === '' || !is_uploaded_file($tmp)) {
            return self::ERROR_UPLOAD;
        }
        if ((int) ($file['size'] ?? 0) > CsvReader::MAX_BYTES || (int) filesize($tmp) > CsvReader::MAX_BYTES) {
            return CsvReader::ERROR_TOO_LARGE;
        }
        $filename = basename((string) ($file['name'] ?? ''));
        $mime = (string) (new \finfo(FILEINFO_MIME_TYPE))->file($tmp);
        if (!self::acceptable($filename, $mime)) {
            return self::ERROR_TYPE;
        }

        return ['content' => (string) file_get_contents($tmp), 'filename' => $filename];
    }

    /** Extension .csv ou .txt et contenu texte. */
    public static function acceptable(string $filename, string $mime): bool
    {
        $extension = strtolower(pathinfo($filename, PATHINFO_EXTENSION));

        return in_array($extension, ['csv', 'txt'], true) && in_array($mime, self::MIME_TYPES, true);
    }

    /**
     * Garde ce qui a été lu pour l'aperçu (fichier CSV, ou extensions de FreePBX en JSON) ; renvoie
     * le jeton qui le désigne. La confirmation relit exactement ce que l'aperçu a montré.
     */
    public static function store(
        string $content,
        string $filename,
        int $entityId,
        string $source = PhoneImporter::SOURCE_CSV
    ): string {
        $token = bin2hex(random_bytes(16));
        // Un seul aperçu à la fois par session : un nouveau dépôt remplace le précédent.
        $_SESSION[self::SESSION_KEY] = [
            $token => [
                'content' => $content, 'filename' => $filename, 'entities_id' => $entityId, 'source' => $source,
            ],
        ];

        return $token;
    }

    /** @return array{content: string, filename: string, entities_id: int, source: string}|null */
    public static function get(string $token): ?array
    {
        $stored = $_SESSION[self::SESSION_KEY][$token] ?? null;

        return is_array($stored) ? $stored + ['source' => PhoneImporter::SOURCE_CSV] : null;
    }

    /**
     * Postes de ce qui a été gardé, selon la source.
     *
     * @param array{content: string, source: string} $stored
     * @return array{
     *     records: list<PhoneRecord>,
     *     rejected: list<array{line: int, reason: string, value: string}>,
     *     error: string|null
     * }
     */
    public static function records(array $stored): array
    {
        if ($stored['source'] === PhoneImporter::SOURCE_ASTERISK) {
            // Contacts lus et date de la lecture (dernier enregistrement des postes joignables).
            $read = json_decode($stored['content'], true);
            $read = is_array($read) ? $read : [];

            return AmiReader::read(
                is_array($read['contacts'] ?? null) ? $read['contacts'] : [],
                is_string($read['read_at'] ?? null) ? $read['read_at'] : (string) \Session::getCurrentTime()
            );
        }
        if ($stored['source'] === PhoneImporter::SOURCE_3CX) {
            $inventory = json_decode($stored['content'], true);

            return ThreeCxReader::read(is_array($inventory) ? $inventory : []);
        }
        if ($stored['source'] === PhoneImporter::SOURCE_WAZO) {
            $inventory = json_decode($stored['content'], true);

            return WazoReader::read(is_array($inventory) ? $inventory : []);
        }
        if ($stored['source'] === PhoneImporter::SOURCE_FREEPBX) {
            $extensions = json_decode($stored['content'], true);

            return FreePbxReader::read(is_array($extensions) ? $extensions : []);
        }
        $read = CsvReader::read($stored['content']);

        return ['records' => $read['records'], 'rejected' => $read['rejected'], 'error' => $read['error']];
    }

    public static function forget(): void
    {
        unset($_SESSION[self::SESSION_KEY]);
    }
}
