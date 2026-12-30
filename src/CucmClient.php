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
 * Lecture des téléphones de Cisco Unified Communications Manager (CUCM), en lecture seule :
 * - AXL (SOAP, HTTPS, port 8443, /axl/), authentification HTTP Basic, rôles « Standard AXL API
 *   Users » et « Standard AXL Read Only API Access » (depuis la version 11.5) :
 *   https://developer.cisco.com/docs/axl/authentication/ ;
 *   version du schéma dans l'en-tête SOAPAction et dans l'espace de noms, listes de plus de 8 Mo
 *   refusées : https://developer.cisco.com/docs/axl/axl-developer-guide/ ;
 *   listPhone (searchCriteria, returnedTags, skip, first) et getPhone (lines/line/index et
 *   dirn/pattern) : WSDL et schéma publiés par Cisco,
 *   https://github.com/CiscoDevNet/axl-python-zeep-samples/tree/master/schema
 * - RisPort70 (SOAP, /realtimeservice2/services/RISService70), selectCmDeviceExt : dernier
 *   enregistrement de chaque appareil nommé ; 2000 appareils au plus par réponse, 15 requêtes par
 *   minute par défaut pour toutes les applications :
 *   https://developer.cisco.com/docs/sxml/risport70-api/ ; WSDL :
 *   https://github.com/CiscoDevNet/serviceability-php-samples/tree/master/schema
 *   rôles « Standard CCM Admin Users » et « Standard SERVICEABILITY Read Only » :
 *   https://developer.cisco.com/site/sxml/help/faq/
 *
 * listPhone ne donne pas les lignes : l'extension vient de RisPort70 quand elle y est sans
 * ambiguïté, sinon de getPhone, pour un nombre borné de téléphones.
 *
 * Jamais d'autre opération, donc aucune écriture. Un échec de RisPort70 n'arrête pas la lecture : il est
 * rendu avec les téléphones, et l'aperçu le dit.
 */
final class CucmClient extends RestClient
{
    public const AXL_PATH = '/axl/';
    public const RIS_PATH = '/realtimeservice2/services/RISService70';
    /** Port d'AXL et de RisPort70, ajouté à une adresse saisie sans port. */
    public const DEFAULT_PORT = 8443;
    /** Versions du schéma AXL proposées : celles qui ont le rôle de lecture seule. */
    public const VERSIONS = ['15.0', '14.0', '12.5', '12.0', '11.5'];
    public const DEFAULT_VERSION = '14.0';

    /** Téléphones demandés par page d'AXL (très en dessous de la limite de 8 Mo). */
    public const PAGE_SIZE = 500;
    /** Téléphones demandés par requête RisPort70 (limite documentée : 2000). */
    public const RIS_BATCH = 1000;
    /** Secondes entre deux requêtes RisPort70 : 15 par minute. */
    public const RIS_PAUSE = 4;
    /** Appels getPhone au plus par lecture, pour les extensions que RisPort70 ne donne pas. */
    public const MAX_DETAILS = 500;
    /** Durée de toute la lecture, en secondes. */
    public const MAX_SECONDS = 120;

    public const ERROR_NOT_CONFIGURED = 'cucm_not_configured';
    public const ERROR_HTTP_REFUSED = 'cucm_http_refused';
    public const ERROR_URL_NOT_ALLOWED = 'cucm_url_not_allowed';
    public const ERROR_PRIVATE_NETWORK = 'cucm_private_network';
    public const ERROR_UNREACHABLE = 'cucm_unreachable';
    public const ERROR_AUTH = 'cucm_auth';
    public const ERROR_BUSY = 'cucm_busy';
    public const ERROR_TIMEOUT = 'cucm_timeout';
    public const ERROR_RESPONSE = 'cucm_response';

    /** Nom d'un téléphone IP Cisco : SEP suivi de son adresse MAC. */
    public const DEVICE_NAME = '/^SEP([0-9A-F]{12})$/D';

    private const SOAP = 'http://schemas.xmlsoap.org/soap/envelope/';
    private const RIS_NAMESPACE = 'http://schemas.cisco.com/ast/soap'; // NOSONAR : nom d'espace XML de Cisco, aucune connexion
    /** Codes d'un nœud qui a répondu (RisReturnCode). */
    private const RIS_ANSWERED = ['Ok', 'NotFound'];
    /** Numéro d'annuaire, avec « + » international éventuellement précédé de « \ ». */
    private const NUMBER = '/^\\\\?(\+?[0-9*#]{1,50})$/D';

    private \Closure $clock;
    private \Closure $pause;
    private int $deadline = 0;

    /**
     * @param \Closure|null $transport (méthode, adresse, corps, en-têtes) vers {status, body} ;
     *                                 null : Compat\Http
     * @param \Closure|null $clock     heure en secondes ; null : time()
     * @param \Closure|null $pause     attente d'un nombre de secondes ; null : sleep()
     */
    public function __construct(
        string $url,
        private readonly string $username,
        private readonly string $password,
        private readonly string $version = self::DEFAULT_VERSION,
        ?\Closure $transport = null,
        ?\Closure $clock = null,
        ?\Closure $pause = null,
    ) {
        // HTTP jamais permis : AXL ne répond qu'en HTTPS, et le mot de passe part à chaque requête.
        parent::__construct($url, false, $transport);
        $this->clock = $clock ?? time(...);
        $this->pause = $pause ?? static function (int $seconds): void {
            sleep($seconds);
        };
    }

    protected function error(string $code, string $message = '', ?\Throwable $previous = null): IpbxError
    {
        return new CucmError('cucm_' . $code, $message, $previous);
    }

    /** Client construit sur les réglages du plugin (mot de passe déchiffré pour l'appel seulement). */
    public static function fromConfig(): self
    {
        $values = Config::load();

        return new self($values['cucm_url'], $values['cucm_username'], Config::cucmPassword(), $values['cucm_version']);
    }

    /**
     * Téléphones d'AXL, état donné par RisPort70 et extensions. « status_error » est le code de
     * l'échec de RisPort70 ('' s'il a répondu), « nodes_missing » le nombre de nœuds sans réponse,
     * « extensions_missing » le nombre de téléphones dont l'extension n'a pas été lue.
     *
     * @return array{
     *     phones: list<array{name: string, description: string, model: string, owner: string}>,
     *     devices: array<string, array{status: string, number: string, firmware: string, ip: string, time: int}>,
     *     extensions: array<string, string>, status_error: string, nodes_missing: int, extensions_missing: int
     * }
     * @throws CucmError
     */
    public function inventory(): array
    {
        $this->checkSettings($this->username, $this->password);
        $this->deadline = ($this->clock)() + self::MAX_SECONDS;
        $read = [
            'phones' => $this->phones(), 'devices' => [], 'extensions' => [],
            'status_error' => '', 'nodes_missing' => 0, 'extensions_missing' => 0,
        ];
        // Au-delà de la limite d'un import, la lecture sera refusée : inutile de la compléter.
        if (count($read['phones']) > CsvReader::MAX_ROWS) {
            return $read;
        }
        $names = array_values(array_filter(
            array_column($read['phones'], 'name'),
            static fn (string $name): bool => preg_match(self::DEVICE_NAME, $name) === 1
        ));
        $missing = [];
        try {
            foreach (array_chunk($names, self::RIS_BATCH) as $i => $batch) {
                if ($i > 0) {
                    ($this->pause)(self::RIS_PAUSE);
                }
                $this->registrations($batch, $read['devices'], $missing);
            }
        } catch (CucmError $e) {
            $read['status_error'] = $e->reason;
        }
        $read['nodes_missing'] = count($missing);
        $this->extensions($names, $read);

        return $read;
    }

    /**
     * Trunks et numéros publics : non lus dans CUCM (source absente de LineSource::ALL).
     *
     * @return array<string, mixed>
     */
    public function lines(): array
    {
        return [];
    }

    /**
     * Téléphones dont le nom commence par SEP, page après page.
     *
     * @return list<array{name: string, description: string, model: string, owner: string}>
     * @throws CucmError
     */
    private function phones(): array
    {
        $phones = [];
        for ($skip = 0; $skip < self::MAX_ITEMS; $skip += self::PAGE_SIZE) {
            $xml = $this->axl(
                'listPhone',
                '<searchCriteria><name>SEP%</name></searchCriteria>'
                . '<returnedTags><name/><description/><model/><ownerUserName/></returnedTags>'
                . '<skip>' . $skip . '</skip><first>' . self::PAGE_SIZE . '</first>'
            );
            $page = SafeXml::all($xml, 'listPhoneResponse/return/phone');
            $known = count($phones);
            foreach ($page as $phone) {
                $name = strtoupper(SafeXml::text($xml, 'name', $phone, 128));
                $phones[$name] ??= [
                    'name'        => $name,
                    'description' => SafeXml::text($xml, 'description', $phone),
                    'model'       => SafeXml::text($xml, 'model', $phone),
                    'owner'       => SafeXml::text($xml, 'ownerUserName', $phone),
                ];
            }
            // Dernière page, ou page déjà vue (un serveur qui ignorerait « skip »).
            if (count($page) < self::PAGE_SIZE || count($phones) === $known) {
                break;
            }
        }

        return array_values($phones);
    }

    /**
     * Complète $read des extensions que RisPort70 n'a pas données, par getPhone : première ligne
     * (indice le plus petit) du téléphone. Un échec arrête ces appels, pas la lecture.
     *
     * @param list<string> $names
     * @param array<string, mixed> $read
     */
    private function extensions(array $names, array &$read): void
    {
        $wanted = array_values(array_filter(
            $names,
            static fn (string $name): bool => ($read['devices'][$name]['number'] ?? '') === ''
        ));
        $done = 0;
        try {
            foreach (array_slice($wanted, 0, self::MAX_DETAILS) as $name) {
                $xml = $this->axl('getPhone', '<name>' . $name . '</name><returnedTags><lines><line><index/>'
                    . '<dirn><pattern/></dirn></line></lines></returnedTags>');
                $first = null;
                foreach (SafeXml::all($xml, 'getPhoneResponse/return/phone/lines/line') as $line) {
                    $index = (int) SafeXml::text($xml, 'index', $line);
                    if ($first === null || $index < $first[0]) {
                        $first = [$index, self::number(SafeXml::text($xml, 'dirn/pattern', $line))];
                    }
                }
                if ($first !== null && $first[1] !== '') {
                    $read['extensions'][$name] = $first[1];
                }
                $done++;
            }
        } catch (CucmError) {
            // Le nombre d'extensions non lues suffit : les téléphones sont tout de même rendus.
        }
        $read['extensions_missing'] = count($wanted) - $done;
    }

    /**
     * État des appareils nommés : le plus récent de chacun, quel que soit le nœud.
     *
     * @param list<string> $names
     * @param array<string, array{status: string, number: string, firmware: string, ip: string, time: int}> $devices
     * @param array<string, true> $missing nœuds sans réponse
     * @throws CucmError
     */
    private function registrations(array $names, array &$devices, array &$missing): void
    {
        $items = implode('', array_map(
            static fn (string $name): string => '<ast:item><ast:Item>' . $name . '</ast:Item></ast:item>',
            $names
        ));
        $xml = $this->soap(
            self::RIS_PATH,
            'selectCmDeviceExt',
            'ast',
            self::RIS_NAMESPACE,
            'selectCmDeviceExt',
            '<ast:StateInfo></ast:StateInfo><ast:CmSelectionCriteria>'
            . '<ast:MaxReturnedDevices>' . self::RIS_BATCH . '</ast:MaxReturnedDevices>'
            . '<ast:DeviceClass>Phone</ast:DeviceClass><ast:Model>255</ast:Model><ast:Status>Any</ast:Status>'
            . '<ast:NodeName></ast:NodeName><ast:SelectBy>Name</ast:SelectBy>'
            . '<ast:SelectItems>' . $items . '</ast:SelectItems>'
            . '<ast:Protocol>Any</ast:Protocol><ast:DownloadStatus>Any</ast:DownloadStatus>'
            . '</ast:CmSelectionCriteria>'
        );
        if (SafeXml::all($xml, 'selectCmDeviceReturn/SelectCmDeviceResult') === []) {
            throw new CucmError(self::ERROR_RESPONSE, 'selectCmDeviceExt');
        }
        foreach (SafeXml::all($xml, 'SelectCmDeviceResult/CmNodes/item') as $node) {
            if (!in_array(SafeXml::text($xml, 'ReturnCode', $node), self::RIS_ANSWERED, true)) {
                $missing[SafeXml::text($xml, 'Name', $node)] = true;
                continue;
            }
            foreach (SafeXml::all($xml, 'CmDevices/item', $node) as $device) {
                $name = strtoupper(SafeXml::text($xml, 'Name', $device, 128));
                $time = (int) SafeXml::text($xml, 'TimeStamp', $device);
                if (isset($devices[$name]) && $devices[$name]['time'] >= $time) {
                    continue;
                }
                $devices[$name] = [
                    'status'   => SafeXml::text($xml, 'Status', $device),
                    'number'   => self::directoryNumber($xml, $device),
                    'firmware' => SafeXml::text($xml, 'ActiveLoadID', $device),
                    'ip'       => self::address($xml, $device),
                    'time'     => $time,
                ];
            }
        }
    }

    /**
     * Extension d'un appareil de RisPort70 si elle est sans ambiguïté : une seule ligne dans
     * LinesStatus, ou DirNumber réduit à un numéro (son format n'est pas documenté). '' sinon.
     */
    private static function directoryNumber(\DOMDocument $xml, \DOMElement $device): string
    {
        $lines = SafeXml::all($xml, 'LinesStatus/item', $device);
        if (count($lines) > 1) {
            return '';
        }

        return self::number(
            $lines !== []
                ? SafeXml::text($xml, 'DirectoryNumber', $lines[0])
                : SafeXml::text($xml, 'DirNumber', $device)
        );
    }

    /** Adresse IP de l'appareil : IPv4 d'abord, sinon IPv6. */
    private static function address(\DOMDocument $xml, \DOMElement $device): string
    {
        $found = [];
        foreach (SafeXml::all($xml, 'IPAddress/item', $device) as $address) {
            $ip = SafeXml::text($xml, 'IP', $address);
            if (filter_var($ip, FILTER_VALIDATE_IP) !== false) {
                $found[SafeXml::text($xml, 'IPAddrType', $address)] ??= $ip;
            }
        }

        return $found['ipv4'] ?? $found['ipv6'] ?? '';
    }

    private static function number(string $value): string
    {
        return preg_match(self::NUMBER, $value, $match) === 1 ? $match[1] : '';
    }

    /** @throws CucmError */
    private function axl(string $operation, string $body): \DOMDocument
    {
        $version = in_array($this->version, self::VERSIONS, true) ? $this->version : self::DEFAULT_VERSION;
        $xml = $this->soap(
            self::AXL_PATH,
            'CUCM:DB ver=' . $version . ' ' . $operation,
            'ns',
            'http://www.cisco.com/AXL/API/' . $version, // NOSONAR : nom d'espace XML, aucune connexion
            $operation,
            $body
        );
        if (SafeXml::all($xml, $operation . 'Response/return') === []) {
            throw new CucmError(self::ERROR_RESPONSE, $operation);
        }

        return $xml;
    }

    /**
     * Appel SOAP 1.1. AXL et RisPort70 refusent les identifiants, ou un rôle manquant, par 401 ou 403 ;
     * AXL répond 503 quand il est surchargé.
     *
     * @throws CucmError
     */
    private function soap(
        string $path,
        string $action,
        string $prefix,
        string $namespace,
        string $operation,
        string $body
    ): \DOMDocument {
        if (($this->clock)() >= $this->deadline) {
            throw new CucmError(self::ERROR_TIMEOUT, $operation);
        }
        $envelope = '<?xml version="1.0" encoding="UTF-8"?>'
            . '<soapenv:Envelope xmlns:soapenv="' . self::SOAP . '" xmlns:' . $prefix . '="' . $namespace . '">'
            . '<soapenv:Header/><soapenv:Body><' . $prefix . ':' . $operation . '>' . $body
            . '</' . $prefix . ':' . $operation . '></soapenv:Body></soapenv:Envelope>';
        $response = $this->send('POST', $this->url . $path, $envelope, [
            'Authorization' => 'Basic ' . base64_encode($this->username . ':' . $this->password),
            'Content-Type'  => 'text/xml; charset=utf-8',
            'SOAPAction'    => '"' . $action . '"',
        ]);
        if (in_array($response['status'], [401, 403], true)) {
            throw new CucmError(self::ERROR_AUTH, $operation . ' HTTP ' . $response['status']);
        }
        if ($response['status'] === 503) {
            throw new CucmError(self::ERROR_BUSY, $operation . ' HTTP 503');
        }

        return SafeXml::parse($this->body($response, $operation))
            ?? throw new CucmError(self::ERROR_RESPONSE, $operation . ' XML');
    }
}
