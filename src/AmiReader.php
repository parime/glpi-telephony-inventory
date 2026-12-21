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
 * Convertit les contacts PJSIP d'Asterisk (événements ContactList de PJSIPShowContacts) en postes à
 * importer. Clé de rapprochement « asterisk:<endpoint> » ; extension : le nom de l'endpoint.
 * Adresse IP : ViaAddr (ViaAddress selon les versions), sinon l'hôte de l'URI du contact.
 * Un contact joignable (Reachable) ou non surveillé (NonQualified) compte comme enregistré au moment
 * de la lecture ; un endpoint à plusieurs contacts garde le plus joignable.
 * https://docs.asterisk.org/Latest_API/API_Documentation/AMI_Events/ContactList/
 */
final class AmiReader
{
    public const KEY_PREFIX = 'asterisk:';

    /** Contact sans endpoint ou endpoint au nom invalide. */
    public const REJECT_ENDPOINT = 'asterisk_endpoint';

    /** États du contact qui valent un enregistrement en cours, par ordre de préférence. */
    private const REGISTERED = ['reachable' => 0, 'nonqualified' => 1];

    /**
     * @param array<int, mixed> $contacts
     * @param string $readAt date de la lecture (Y-m-d H:i:s), dernier enregistrement des postes joignables
     * @return array{
     *     records: list<PhoneRecord>,
     *     rejected: list<array{line: int, reason: string, value: string}>,
     *     error: string|null
     * }
     */
    public static function read(array $contacts, string $readAt): array
    {
        $result = ['records' => [], 'rejected' => [], 'error' => null];
        if (count($contacts) > CsvReader::MAX_ROWS) {
            return ['error' => CsvReader::ERROR_TOO_MANY_ROWS] + $result;
        }
        $best = [];
        $line = 0;
        foreach ($contacts as $contact) {
            $line++;
            $contact = is_array($contact) ? array_change_key_case($contact) : [];
            $endpoint = trim(self::text($contact['endpoint'] ?? ''));
            if (preg_match('/^[0-9A-Za-z*#+_.@-]{1,64}$/', $endpoint) !== 1) {
                $result['rejected'][] = [
                    'line' => $line, 'reason' => self::REJECT_ENDPOINT, 'value' => mb_substr($endpoint, 0, 64),
                ];
                continue;
            }
            $key = self::KEY_PREFIX . mb_strtolower($endpoint);
            $rank = self::REGISTERED[strtolower(self::text($contact['status'] ?? ''))] ?? 9;
            if (!isset($best[$key]) || $rank < $best[$key]['rank']) {
                $best[$key] = ['rank' => $rank, 'line' => $line, 'endpoint' => $endpoint, 'contact' => $contact];
            }
        }
        foreach ($best as $key => $entry) {
            $contact = $entry['contact'];
            $agent = Normalizer::text(self::text($contact['useragent'] ?? ''));
            $parsed = UserAgent::parse($agent);
            $result['records'][] = new PhoneRecord(
                line: $entry['line'],
                mac: null,
                serial: '',
                name: '',
                manufacturer: $parsed['manufacturer'],
                model: $parsed['model'],
                firmware: $parsed['firmware'],
                ip: self::ip($contact),
                extension: $entry['endpoint'],
                user: '',
                location: '',
                lastRegistration: $entry['rank'] < 9 ? $readAt : null,
                sourceKey: $key,
                userAgent: $agent,
            );
        }
        usort($result['records'], static fn (PhoneRecord $a, PhoneRecord $b): int => $a->line <=> $b->line);

        return $result;
    }

    /**
     * ViaAddr (adresse vue par Asterisk derrière un NAT), sinon l'hôte de l'URI du contact.
     *
     * @param array<string, mixed> $contact
     */
    private static function ip(array $contact): ?string
    {
        foreach (['viaaddr', 'viaaddress'] as $field) {
            $ip = Normalizer::ip(self::text($contact[$field] ?? ''));
            if ($ip !== null) {
                return $ip;
            }
        }
        // sip:1001@192.0.2.21:5060;transport=udp ou sip:1001@[2001:db8::1]:5060
        if (preg_match('/^sips?:(?:[^@]*@)?(\[[^\]]+\]|[^:;>]+)/i', self::text($contact['uri'] ?? ''), $m) === 1) {
            return Normalizer::ip(trim($m[1], '[]'));
        }

        return null;
    }

    private static function text(mixed $value): string
    {
        return is_scalar($value) ? (string) $value : '';
    }
}
