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

namespace GlpiPlugin\Telephonyinventory\Tests\Unit\Fixtures;

/**
 * Faux Yeastar série P bâti sur la documentation officielle citée en tête de src/YeastarClient.php :
 * forme des réponses {errcode, errmsg, total_number, data}, jeton dans l'adresse, huit jetons valides au
 * plus, jeton inutilisable une fois rendu, en-tête User-Agent obligatoire, pages page/page_size. Les
 * exemples de la documentation sont repris avec des données fictives. Suppositions, faute de
 * documentation : errcode -1 pour des identifiants refusés et 60002 pour un neuvième jeton.
 */
final class FakeYeastar
{
    public const URL = 'https://pbx.example.org:8088';
    public const CLIENT_ID = 'client-54-fictif';
    public const SECRET = 'secret-54-fictif';
    public const TOKEN = 'jeton-54-fictif-';

    /** @var list<string> requêtes reçues : méthode, point d'accès et paramètres (sans le jeton) */
    public array $calls = [];

    /** @var array<string, bool> jetons valides */
    public array $tokens = [];

    /** @var array<string, array{status: int, body: string}|\Throwable> réponses imposées par point d'accès */
    public array $answers = [];

    private int $issued = 0;

    /** @param array<string, list<array<string, mixed>>> $data éléments par point d'accès */
    public function __construct(public array $data)
    {
    }

    /** Données des exemples de la documentation (éditions boîtier, logicielle et cloud), fictives. */
    public static function documented(): self
    {
        $sip = static fn (string ...$ips): array => ['sip_phone' => ['status' => 0, 'ext_dev_type' => 'sip'] + ($ips === [] ? [] : [
            'status_list' => array_map(static fn (string $ip): array => ['status' => 1, 'ip' => $ip], $ips),
        ])];
        $extension = static fn (int $id, string $number, string $name, string $email, array $online): array => [
            'id' => $id, 'online_status' => $online + ['linkus_desktop' => ['status' => 0]], 'presence_status' => 'available',
            'number' => $number, 'caller_id_name' => $name, 'role_name' => 'Administrator', 'email_addr' => $email,
            'mobile_number' => '0600000054',
        ];
        $phone = static fn (int $id, string $mac, string $vendor, string $model, array $more, string ...$numbers): array => $more + [
            'id' => $id, 'mac' => $mac, 'vendor' => $vendor, 'model' => $model, 'template_name' => 'YSDP_' . $model, 'ip' => '',
            'firmware' => '', 'assigned_ext_status' => 'Unregistered', 'assigned_ext_num' => $numbers[0] ?? 'Unassigned',
            'assigned_ext_name' => 'Unassigned', 'rps_pin' => 'pin-54-fictif', 'onsite_proxy_uuid' => '',
            'assigned_list' => array_map(static fn (int $i, string $number): array => [
                'status' => 'Unregistered', 'ext_num' => $number, 'ext_name' => '', 'sip_line' => $i + 1,
            ], array_keys($numbers), $numbers),
        ];
        $linkus = ['sip_phone' => ['status' => 0], 'linkus_mobile' => [
            'status' => 1, 'ext_dev_type' => 'linkusmobile',
            'status_list' => [['status' => 1, 'ip' => '203.0.113.71', 'linkus_dev_type' => 'android']],
        ]];
        $route = static fn (int $id, string $name, string $dest, string $value, array $more = []): array => $more + [
            'id' => $id, 'pos' => $id, 'name' => $name, 'default_destination' => $dest, 'default_desination_value' => $value,
            'current_destination' => $dest, 'time_condition' => 'disabled',
        ];
        $detail = static fn (int $id, array $trunks, array $more): array => $more + [
            'id' => $id, 'cid_option' => 'patterns', 'trunk_list' => array_map(
                static fn (int $trunk): array => ['id' => $trunk, 'name' => 'trunk ' . $trunk, 'type' => 'register'],
                $trunks
            ),
        ];
        $patterns = static fn (string ...$dids): array => ['did_option' => 'patterns', 'did_pattern_list' => array_map(
            static fn (string $did): array => ['id' => 1, 'did_pattern' => $did],
            $dids
        )];

        return new self([
            'extension/list' => [
                $extension(238, '2000', 'Alice Martin', 'alice.martin@labo.example', $sip('192.0.2.90:5060')),
                $extension(223, '2001', 'Bruno Petit', '', $sip('192.0.2.91:5062')),
                $extension(227, '2002', 'Chloé Durand', 'chloe@labo.example', $linkus),
                $extension(229, '2003', '2003', 'pas une adresse', $sip('[2001:db8::54]:5060', '192.0.2.93:5060')),
                $extension(230, '2004', 'Accueil', '', $sip()),
                $extension(231, '2005', 'Atelier', '', $sip()),
                $extension(232, 'pas un numéro', '', '', $sip()),
            ],
            'phone/search' => [
                $phone(48, '00:04:13:54:00:03', 'Snom', 'D785', ['assigned_ext_status' => 'Registered'], '2004'),
                $phone(14, '80:5e:c0:54:00:01', 'Yealink', 'SIP-T54W', ['ip' => '192.0.2.61', 'firmware' => '96.86.0.70'], '2000', '2005'),
                $phone(21, '80:5e:c0:54:00:02', 'Yealink', 'SIP-T46U', ['assigned_ext_status' => 'Registered'], '2004'),
                $phone(50, '80:5e:c0:54:00:05', 'Yealink', 'SIP-T31P', []),
                $phone(51, 'illisible', 'Yealink', 'SIP-T31P', []),
                $phone(52, '80:5e:c0:54:00:05', 'Yealink', 'SIP-T31P', []),
            ],
            'trunk/list' => [
                ['id' => 27, 'status' => 1, 'name' => 'Opérateur fictif', 'type' => 'register', 'host_port' => 'sip.example.org:5060', 'username' => 'compte-54-fictif'],
                ['id' => 28, 'status' => 41, 'name' => '', 'type' => 'peer', 'host_port' => '192.0.2.200:5060'],
                ['id' => 29, 'status' => 3, 'name' => 'Agence', 'type' => 'account'],
                ['id' => 'x', 'status' => 1, 'name' => 'Sans identifiant'],
            ],
            'inbound_route/list' => [
                $route(1, 'Appelants choisis', 'end_call', ''),
                $route(2, 'Direct', 'extension', '2000-Alice Martin'),
                $route(3, 'Accueil', 'disabled', '', [
                    'time_condition' => 'global', 'business_hours_destination' => 'ring_group',
                    'business_hours_destination_value' => '6300-Accueil', 'outside_business_hours_destination' => 'group_vm',
                ]),
                $route(4, 'Plages horaires', 'disabled', '', ['time_condition' => 'custom', 'time_condition_value' => [
                    ['id' => 9, 'pos' => 2, 'dest' => 'ivr', 'dest_prefix' => '', 'dest_value' => '1'],
                    ['id' => 8, 'pos' => 1, 'dest' => 'extension', 'dest_prefix' => '', 'dest_value' => '223'],
                ]]),
                $route(5, 'Plage de SDA', 'range_to_ext', '2001-2010'),
                $route(6, 'Un pour un', 'pattern_to_ext_list', ''),
                $route(7, 'Tous les numéros', 'extension', '2000-Alice Martin'),
                $route(8, 'Répertoire', 'external_num', '0600000054'),
                $route(9, 'Messagerie', 'ext_vm', '2999-Partie'),
            ],
            'inbound_route/query' => [
                $detail(1, [27], $patterns('5503301') + ['cid_pattern_list' => [['id' => 1, 'cid_pattern' => '06.']]]),
                $detail(2, [27], $patterns('5503301', '5503302')),
                $detail(3, [27, 28], $patterns('5503303')),
                $detail(4, [28], $patterns('5503304')),
                $detail(5, [28], ['did_option' => 'range_to_ext', 'did_to_ext_start' => '5503310', 'did_to_ext_end' => '5503319']),
                $detail(6, [28], ['did_option' => 'pattern_to_ext_list', 'did_pattern_to_ext_list' => [
                    ['id' => 1, 'did_pattern' => '5503305', 'did_pattern_to_ext' => '223'],
                    ['id' => 2, 'did_pattern' => '5503306', 'did_pattern_to_ext' => '999'],
                ]]),
                $detail(7, [27], $patterns()),
                $detail(8, [27], $patterns('5503307') + ['cid_option' => 'phonebook', 'cid_to_phonebook' => '[10,5]']),
                $detail(9, [27], ['did_option' => 'pattern_to_ext', 'did_pattern_to_ext' => '550340X']),
            ],
        ]);
    }

    /** Transport à donner au client. */
    public function transport(): \Closure
    {
        return $this->answer(...);
    }

    /**
     * @param array<string, string> $headers
     * @return array{status: int, body: string}
     */
    public function answer(string $method, string $url, ?string $body, array $headers): array
    {
        [$path, $query] = explode('?', $url . '?');
        $endpoint = (string) preg_replace('#^.*/openapi/v1\.0/#', '', $path);
        parse_str($query, $parameters);
        $token = (string) ($parameters['access_token'] ?? '');
        unset($parameters['access_token']);
        $this->calls[] = trim($method . ' ' . $endpoint . ' ' . http_build_query($parameters));
        $forced = $this->answers[$endpoint] ?? null;
        if ($forced instanceof \Throwable) {
            throw $forced;
        }
        if ($forced !== null) {
            return $forced;
        }
        if (($headers['User-Agent'] ?? '') === '') {
            return ['status' => 400, 'body' => ''];
        }
        if ($endpoint === 'get_token') {
            return $this->token($method, (array) json_decode((string) $body, true));
        }
        if (!isset($this->tokens[$token])) {
            return self::json(['errcode' => 10004, 'errmsg' => 'TOKEN EXPIRED']);
        }
        if ($endpoint === 'del_token') {
            unset($this->tokens[$token]);

            return self::json(['errcode' => 0, 'errmsg' => 'SUCCESS']);
        }
        if (!isset($this->data[$endpoint])) {
            return self::json(['errcode' => 10001, 'errmsg' => 'INTERFACE NOT EXISTED']);
        }

        return self::json(['errcode' => 0, 'errmsg' => 'SUCCESS'] + $this->page($endpoint, $parameters));
    }

    /**
     * @param array<mixed> $sent
     * @return array{status: int, body: string}
     */
    private function token(string $method, array $sent): array
    {
        if ($method !== 'POST' || $sent !== ['username' => self::CLIENT_ID, 'password' => self::SECRET]) {
            return self::json(['errcode' => -1, 'errmsg' => 'FAILURE']);
        }
        if (count($this->tokens) >= 8) {
            return self::json(['errcode' => 60002, 'errmsg' => 'MAX LIMITATION EXCEEDED']);
        }
        $token = self::TOKEN . ++$this->issued;
        $this->tokens[$token] = true;

        return self::json([
            'errcode' => 0, 'errmsg' => 'SUCCESS', 'access_token_expire_time' => 1800, 'access_token' => $token,
            'refresh_token_expire_time' => 86400, 'refresh_token' => 'rafraichissement-54-fictif',
        ]);
    }

    /**
     * @param array<mixed> $parameters
     * @return array<string, mixed>
     */
    private function page(string $endpoint, array $parameters): array
    {
        $items = $this->data[$endpoint];
        if (isset($parameters['ids'])) {
            $ids = explode(',', (string) $parameters['ids']);

            return ['data' => array_values(array_filter(
                $items,
                static fn (array $item): bool => in_array((string) $item['id'], $ids, true)
            ))];
        }
        $size = (int) $parameters['page_size'];

        return ['total_number' => count($items), 'data' => array_slice($items, ((int) $parameters['page'] - 1) * $size, $size)];
    }

    /**
     * @param array<string, mixed> $json
     * @return array{status: int, body: string}
     */
    public static function json(array $json): array
    {
        return ['status' => 200, 'body' => (string) json_encode($json)];
    }
}
