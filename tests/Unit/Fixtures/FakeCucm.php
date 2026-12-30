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
 * Faux Cisco CUCM (AXL et RisPort70) bâti sur les WSDL et schémas publiés par Cisco et sur la
 * documentation citée en tête de src/CucmClient.php :
 * - AXL : POST /axl/, HTTP Basic, version identique dans SOAPAction et dans l'espace de noms, pages
 *   skip/first, éléments de réponse non qualifiés, erreurs en SOAP Fault ;
 * - RisPort70 : POST /realtimeservice2/services/RISService70, réponse selectCmDeviceReturn /
 *   SelectCmDeviceResult / CmNodes / item / CmDevices / item, 15 requêtes par minute au plus (au-delà,
 *   SOAP Fault).
 * Une requête qui s'écarte du schéma reçoit une erreur. Suppositions, faute de documentation : le texte
 * des SOAP Fault, le code HTTP 500 qui les porte et le code 401 de RisPort70 pour un rôle manquant.
 * Données fictives.
 */
final class FakeCucm
{
    public const URL = 'https://cucm.example.org:8443';
    public const USER = 'glpi-lecture';
    public const PASSWORD = 'mdp-52-' . 'fictif';
    public const RIS_PER_MINUTE = 15;

    /** @var list<string> opérations reçues */
    public array $calls = [];

    /** @var array<string, array{status: int, body: string}|\Throwable> réponses imposées par opération */
    public array $answers = [];

    /** Heure du serveur et du client, avancée par pause(). */
    public int $now = 1_800_000_000;

    /** Secondes que prend chaque requête. */
    public int $latency = 0;

    /** Heures des requêtes RisPort70. @var list<int> */
    public array $risTimes = [];

    public string $version = '14.0';

    /**
     * @param array<string, array{description?: string, model?: string, owner?: string, lines?: array<int, string>}> $phones
     * @param array<string, list<array<string, mixed>>|string> $nodes appareils par nœud, ou code d'un nœud en échec
     */
    public function __construct(public array $phones, public array $nodes = [])
    {
    }

    /** Un téléphone enregistré, un à deux lignes, un non enregistré, un inconnu de RisPort70. */
    public static function documented(): self
    {
        return new self([
            'SEP00005E005301' => [
                'description' => 'Accueil & standard', 'model' => 'Cisco 8845', 'owner' => 'amartin', 'lines' => [1 => '5201'],
            ],
            'SEP00005E005302' => ['description' => 'Direction', 'model' => 'Cisco 7841', 'lines' => [2 => '5299', 1 => '5202']],
            'SEP00005E005303' => ['description' => 'Atelier', 'model' => 'Cisco 8821', 'lines' => [1 => '5203']],
            'SEP00005E005304' => ['model' => 'Cisco 7821', 'lines' => [1 => '\\+33155500104']],
            'SEPMODELE'       => ['description' => 'Modèle'],
        ], [
            'cucm-pub.example.org' => [
                self::device('SEP00005E005301', 'Registered', '192.0.2.61', ['5201'], 'sip8845_65.14-2-1-0001-14'),
                self::device('SEP00005E005303', 'UnRegistered', '192.0.2.63', ['5203'], 'sip8821.11-0-6SR5-3'),
            ],
            'cucm-sub.example.org' => [
                self::device('SEP00005E005302', 'PartiallyRegistered', '192.0.2.62', ['5202', '5299'], 'sip78xx.14-2-1-0001-14'),
            ],
        ]);
    }

    /**
     * @param list<string> $lines
     * @return array<string, mixed>
     */
    public static function device(string $name, string $status, string $ip, array $lines, string $load, int $time = 1_799_999_000): array
    {
        return ['name' => $name, 'status' => $status, 'ip' => $ip, 'lines' => $lines, 'load' => $load, 'time' => $time];
    }

    public function transport(): \Closure
    {
        return fn (string $method, string $target, ?string $body, array $headers): array
            => $this->answer($method, $target, (string) $body, $headers);
    }

    public function clock(): \Closure
    {
        return fn (): int => $this->now;
    }

    public function pause(): \Closure
    {
        return function (int $seconds): void {
            $this->now += $seconds;
        };
    }

    /**
     * @param array<string, string> $headers
     * @return array{status: int, body: string}
     */
    private function answer(string $method, string $target, string $body, array $headers): array
    {
        $this->now += $this->latency;
        $request = new \DOMDocument();
        $request->loadXML($body);
        $operation = $request->documentElement?->lastElementChild?->firstElementChild;
        $name = (string) $operation?->localName;
        $this->calls[] = $name;
        $imposed = $this->answers[$name] ?? null;
        if ($imposed instanceof \Throwable) {
            throw $imposed;
        }
        if ($imposed !== null) {
            return $imposed;
        }
        if (($headers['Authorization'] ?? '') !== 'Basic ' . base64_encode(self::USER . ':' . self::PASSWORD)) {
            return ['status' => 401, 'body' => ''];
        }
        if ($operation === null || $method !== 'POST' || !str_starts_with($headers['Content-Type'] ?? '', 'text/xml')) {
            return self::fault('Bad request');
        }
        $fields = [];
        foreach ($operation->childNodes as $child) {
            $fields[(string) $child->localName] = $child;
        }
        $action = trim($headers['SOAPAction'] ?? '', '"');
        if ($target === self::URL . '/axl/') {
            if (
                $action !== 'CUCM:DB ver=' . $this->version . ' ' . $name
                || $operation->namespaceURI !== 'http://www.cisco.com/AXL/API/' . $this->version
            ) {
                return self::fault('Wrong AXL version');
            }

            return match ($name) {
                'listPhone' => $this->listPhone($fields),
                'getPhone'  => $this->getPhone($fields),
                default     => self::fault('Operation refused: ' . $name),
            };
        }
        if ($target === self::URL . '/realtimeservice2/services/RISService70' && $name === 'selectCmDeviceExt' && $action === $name) {
            return $this->selectCmDeviceExt($operation, $fields);
        }

        return ['status' => 404, 'body' => ''];
    }

    /**
     * @param array<string, \DOMNode> $fields
     * @return array{status: int, body: string}
     */
    private function listPhone(array $fields): array
    {
        if (array_keys($fields) !== ['searchCriteria', 'returnedTags', 'skip', 'first']) {
            return self::fault('Invalid listPhone');
        }
        $prefix = rtrim($fields['searchCriteria']->textContent, '%');
        $names = array_filter(array_map(strval(...), array_keys($this->phones)), static fn (string $n): bool => str_starts_with($n, $prefix));
        $xml = '';
        foreach (array_slice($names, (int) $fields['skip']->textContent, (int) $fields['first']->textContent) as $name) {
            $phone = $this->phones[$name];
            $xml .= '<phone uuid="{00000000-0000-0000-0000-000000000052}">' . self::tag('name', $name)
                . self::tag('description', $phone['description'] ?? '') . self::tag('model', $phone['model'] ?? '')
                . self::tag('ownerUserName', $phone['owner'] ?? '') . '</phone>';
        }

        return $this->axl('listPhone', $xml);
    }

    /**
     * @param array<string, \DOMNode> $fields
     * @return array{status: int, body: string}
     */
    private function getPhone(array $fields): array
    {
        $phone = $this->phones[$fields['name']->textContent] ?? null;
        if ($phone === null) {
            return self::fault('Item not valid: The specified Phone was not found');
        }
        $xml = '';
        foreach ($phone['lines'] ?? [] as $index => $pattern) {
            $xml .= '<line>' . self::tag('index', (string) $index) . '<dirn>' . self::tag('pattern', $pattern) . '</dirn></line>';
        }

        return $this->axl('getPhone', '<phone><lines>' . $xml . '</lines></phone>');
    }

    /** @return array{status: int, body: string} */
    private function axl(string $operation, string $return): array
    {
        return self::envelope('<ns:' . $operation . 'Response xmlns:ns="http://www.cisco.com/AXL/API/' . $this->version . '"><return>'
            . $return . '</return></ns:' . $operation . 'Response>');
    }

    /**
     * @param array<string, \DOMNode> $fields
     * @return array{status: int, body: string}
     */
    private function selectCmDeviceExt(\DOMElement $operation, array $fields): array
    {
        $this->risTimes[] = $this->now;
        $recent = array_filter($this->risTimes, fn (int $time): bool => $time > $this->now - 60);
        if (count($recent) > self::RIS_PER_MINUTE) {
            return self::fault('Exceeded allowed rate for Realtime information');
        }
        $criteria = [];
        foreach ($fields['CmSelectionCriteria']->childNodes as $child) {
            $criteria[] = $child->localName;
        }
        $order = [
            'MaxReturnedDevices', 'DeviceClass', 'Model', 'Status', 'NodeName', 'SelectBy', 'SelectItems', 'Protocol', 'DownloadStatus',
        ];
        $asked = [];
        foreach ($operation->getElementsByTagNameNS('http://schemas.cisco.com/ast/soap', 'Item') as $item) {
            $asked[] = $item->textContent;
        }
        if (array_keys($fields) !== ['StateInfo', 'CmSelectionCriteria'] || $criteria !== $order || $asked === [] || count($asked) > 2000) {
            return self::fault('Invalid selectCmDeviceExt');
        }
        $xml = '';
        $total = 0;
        foreach ($this->nodes as $node => $devices) {
            $items = '';
            foreach (is_array($devices) ? $devices : [] as $device) {
                if (in_array($device['name'], $asked, true)) {
                    $items .= self::deviceXml($device);
                    $total++;
                }
            }
            $code = is_string($devices) ? $devices : ($items === '' ? 'NotFound' : 'Ok');
            $xml .= '<ns1:item>' . self::tag('ns1:ReturnCode', $code) . self::tag('ns1:Name', $node)
                . '<ns1:NoChange>false</ns1:NoChange><ns1:CmDevices>' . $items . '</ns1:CmDevices></ns1:item>';
        }

        return self::envelope('<ns1:selectCmDeviceResponse xmlns:ns1="http://schemas.cisco.com/ast/soap"><ns1:selectCmDeviceReturn>'
            . '<ns1:SelectCmDeviceResult><ns1:TotalDevicesFound>' . $total . '</ns1:TotalDevicesFound><ns1:CmNodes>' . $xml
            . '</ns1:CmNodes></ns1:SelectCmDeviceResult><ns1:StateInfo/></ns1:selectCmDeviceReturn></ns1:selectCmDeviceResponse>');
    }

    /** @param array<string, mixed> $device */
    private static function deviceXml(array $device): string
    {
        $lines = '';
        foreach ($device['lines'] as $line) {
            $lines .= '<ns1:item>' . self::tag('ns1:DirectoryNumber', $line) . '<ns1:Status>Registered</ns1:Status></ns1:item>';
        }

        return '<ns1:item>' . self::tag('ns1:Name', $device['name']) . self::tag('ns1:DirNumber', $device['dir_number'] ?? '')
            . '<ns1:DeviceClass>Phone</ns1:DeviceClass>' . self::tag('ns1:Status', $device['status'])
            . self::tag('ns1:TimeStamp', (string) $device['time']) . '<ns1:LinesStatus>' . $lines . '</ns1:LinesStatus>'
            . self::tag('ns1:ActiveLoadID', $device['load']) . '<ns1:IPAddress><ns1:item>' . self::tag('ns1:IP', $device['ip'])
            . self::tag('ns1:IPAddrType', str_contains($device['ip'], ':') ? 'ipv6' : 'ipv4')
            . '<ns1:Attribute>Unknown</ns1:Attribute></ns1:item></ns1:IPAddress></ns1:item>';
    }

    private static function tag(string $name, string $value): string
    {
        return '<' . $name . '>' . htmlspecialchars($value, ENT_XML1) . '</' . $name . '>';
    }

    /** @return array{status: int, body: string} */
    private static function envelope(string $body, int $status = 200): array
    {
        return ['status' => $status, 'body' => '<?xml version="1.0" encoding="UTF-8"?>'
            . '<soapenv:Envelope xmlns:soapenv="http://schemas.xmlsoap.org/soap/envelope/"><soapenv:Body>' . $body
            . '</soapenv:Body></soapenv:Envelope>'];
    }

    /** @return array{status: int, body: string} */
    public static function fault(string $message): array
    {
        return self::envelope('<soapenv:Fault><faultcode>soapenv:Server</faultcode>' . self::tag('faultstring', $message)
            . '</soapenv:Fault>', 500);
    }
}
