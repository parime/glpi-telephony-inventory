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
 * Classement d'une adresse IP d'enregistrement (#56), par calcul seul : aucune résolution de nom, aucune
 * géolocalisation, aucun accès réseau. Les adresses sont comparées sous forme binaire (4 octets en IPv4,
 * 16 en IPv6) ; une adresse IPv4 projetée en IPv6 (::ffff:0:0/96, RFC 4291 section 2.5.5.2) est traitée
 * comme son adresse IPv4.
 */
final class NetworkAddress
{
    /** Dans un réseau IP déclaré dans GLPI. */
    public const DECLARED = 'declared';
    /** Dans une plage « télétravail autorisé » des réglages du plugin. */
    public const REMOTE = 'remote';
    /** Plage privée ou locale qu'aucun réseau déclaré ne couvre. */
    public const LOCAL = 'local';
    public const PUBLIC = 'public';
    /** Adresse absente, illisible ou qui ne désigne pas un poste : ni interne, ni publique. */
    public const UNKNOWN = 'unknown';

    /**
     * Plages privées ou locales, jamais routées sur Internet.
     * RFC 1918 (privé IPv4), RFC 6598 (CGNAT 100.64.0.0/10), RFC 3927 (lien local IPv4),
     * RFC 1122 section 3.2.1.3 (boucle locale 127.0.0.0/8), RFC 4291 (::1 et fe80::/10),
     * RFC 4193 (adresses locales uniques fc00::/7), RFC 3879 (site local fec0::/10, abandonné).
     */
    private const LOCAL_RANGES = [
        '10.0.0.0/8', '172.16.0.0/12', '192.168.0.0/16', '100.64.0.0/10', '169.254.0.0/16', '127.0.0.0/8',
        '::1/128', 'fe80::/10', 'fc00::/7', 'fec0::/10',
    ];

    /**
     * Adresses qui ne désignent pas un poste : non spécifiée ou « ce réseau » (RFC 1122, RFC 4291),
     * multidiffusion (RFC 5771, RFC 4291), réservée et diffusion limitée (RFC 1112, RFC 919).
     * Les plages de documentation (RFC 5737, RFC 3849) ne sont pas locales : elles comptent comme
     * publiques.
     */
    private const UNUSABLE_RANGES = ['0.0.0.0/8', '224.0.0.0/4', '240.0.0.0/4', '::/128', 'ff00::/8'];

    /** Adresses IPv6 publiques : unicast global (RFC 4291 section 2.4, registre IANA 2000::/3). */
    private const IPV6_GLOBAL = '2000::/3';

    /** Adresse en octets ; null si elle est absente ou illisible. L'indice de zone (%eth0) est ignoré. */
    public static function parse(string $address): ?string
    {
        $address = trim($address);
        if (str_contains($address, ':')) {
            $address = explode('%', $address, 2)[0];
        }
        if (filter_var($address, FILTER_VALIDATE_IP) === false) {
            return null;
        }
        $bytes = inet_pton($address);
        if ($bytes === false) {
            return null;
        }

        return strlen($bytes) === 16 && str_starts_with($bytes, str_repeat("\0", 10) . "\xff\xff")
            ? substr($bytes, 12)
            : $bytes;
    }

    /**
     * Plage à partir d'une adresse et d'un masque (longueur de préfixe « 24 » ou masque « 255.255.255.0 »).
     * Une longueur nulle couvrirait tout : elle est refusée, comme un masque non contigu.
     *
     * @return array{bytes: string, prefix: int}|null
     */
    public static function range(string $address, string $mask): ?array
    {
        $bytes = self::parse($address);
        if ($bytes === null) {
            return null;
        }
        // IPv4 écrite en IPv6 projetée : son préfixe compte les 96 bits de tête.
        $mapped = strlen($bytes) === 4 && str_contains($address, ':');
        $mask = trim($mask);
        if (ctype_digit($mask)) {
            $prefix = (int) $mask - ($mapped ? 96 : 0);
        } else {
            $binary = filter_var($mask, FILTER_VALIDATE_IP) === false ? false : inet_pton($mask);
            if ($binary === false) {
                return null;
            }
            $bits = '';
            foreach (str_split($binary) as $byte) {
                $bits .= sprintf('%08b', ord($byte));
            }
            if (preg_match('/^1*0*$/', $bits) !== 1) {
                return null;
            }
            $prefix = substr_count($bits, '1') - ($mapped && strlen($binary) === 16 ? 96 : 0);
            if (strlen($binary) !== strlen($bytes) && !($mapped && strlen($binary) === 16)) {
                return null;
            }
        }
        if ($prefix < 1 || $prefix > strlen($bytes) * 8) {
            return null;
        }

        return ['bytes' => $bytes, 'prefix' => $prefix];
    }

    /**
     * Plage écrite « adresse/longueur » (ou une adresse seule).
     *
     * @return array{bytes: string, prefix: int}|null
     */
    public static function cidr(string $value): ?array
    {
        $parts = explode('/', trim($value));
        if (count($parts) > 2) {
            return null;
        }
        $bytes = self::parse($parts[0]);
        if ($bytes === null) {
            return null;
        }
        $full = str_contains($parts[0], ':') ? 128 : 32;

        return self::range($parts[0], $parts[1] ?? (string) $full);
    }

    /** @param array{bytes: string, prefix: int} $range */
    public static function contains(array $range, string $bytes): bool
    {
        if (strlen($range['bytes']) !== strlen($bytes)) {
            return false;
        }
        $whole = intdiv($range['prefix'], 8);
        if (substr($bytes, 0, $whole) !== substr($range['bytes'], 0, $whole)) {
            return false;
        }
        $rest = $range['prefix'] % 8;
        if ($rest === 0) {
            return true;
        }
        $mask = (0xFF << (8 - $rest)) & 0xFF;

        return (ord($bytes[$whole]) & $mask) === (ord($range['bytes'][$whole]) & $mask);
    }

    /**
     * @param array<int, array{bytes: string, prefix: int}> $declared réseaux déclarés
     * @param list<array{bytes: string, prefix: int}> $remote plages de télétravail autorisé
     * @return array{class: string, network: int|null} network : clé du réseau déclaré le plus précis
     */
    public static function classify(string $address, array $declared, array $remote = []): array
    {
        $result = static fn (string $class, ?int $network = null): array => ['class' => $class, 'network' => $network];
        $bytes = self::parse($address);
        if ($bytes === null || self::within($bytes, self::UNUSABLE_RANGES)) {
            return $result(self::UNKNOWN);
        }
        $best = null;
        foreach ($declared as $key => $range) {
            if (self::contains($range, $bytes) && ($best === null || $range['prefix'] > $declared[$best]['prefix'])) {
                $best = $key;
            }
        }
        if ($best !== null) {
            return $result(self::DECLARED, $best);
        }
        foreach ($remote as $range) {
            if (self::contains($range, $bytes)) {
                return $result(self::REMOTE);
            }
        }
        if (self::within($bytes, self::LOCAL_RANGES)) {
            return $result(self::LOCAL);
        }
        if (strlen($bytes) === 4 || self::within($bytes, [self::IPV6_GLOBAL])) {
            return $result(self::PUBLIC);
        }

        return $result(self::UNKNOWN);
    }

    /** @param list<string> $ranges */
    private static function within(string $bytes, array $ranges): bool
    {
        foreach ($ranges as $value) {
            $range = self::cidr($value);
            if ($range !== null && self::contains($range, $bytes)) {
                return true;
            }
        }

        return false;
    }
}
