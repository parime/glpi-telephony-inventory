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

use GlpiPlugin\Telephonyinventory\Compat\Http;

/**
 * Libellés traduits des codes stables du plugin (actions, champs, refus, présence), pour les
 * écrans. Les classes métier ne manipulent que les codes.
 */
final class Labels
{
    /** @return array<string, string> classes d'adresse (#56) */
    public static function networkClasses(): array
    {
        return [
            NetworkAddress::PUBLIC   => __('Public address', 'telephonyinventory'),
            NetworkAddress::LOCAL    => __('Local range not declared', 'telephonyinventory'),
            NetworkAddress::UNKNOWN  => __('Unknown address', 'telephonyinventory'),
            NetworkAddress::REMOTE   => __('Allowed remote work', 'telephonyinventory'),
            NetworkAddress::DECLARED => __('Declared network', 'telephonyinventory'),
        ];
    }

    /** @return array<string, string> */
    public static function actions(): array
    {
        return [
            PhoneImporter::ACTION_CREATE    => __('To create', 'telephonyinventory'),
            PhoneImporter::ACTION_UPDATE    => __('To update', 'telephonyinventory'),
            PhoneImporter::ACTION_UNCHANGED => __('Unchanged', 'telephonyinventory'),
            PhoneImporter::ACTION_REFUSED   => __('Refused', 'telephonyinventory'),
        ];
    }

    /**
     * Badge commun de chaque action (charte, section 8).
     * @return array<string, string>
     */
    public static function actionBadges(): array
    {
        return [
            PhoneImporter::ACTION_CREATE    => 'info',
            PhoneImporter::ACTION_UPDATE    => 'warning',
            PhoneImporter::ACTION_UNCHANGED => 'ok',
            PhoneImporter::ACTION_REFUSED   => 'danger',
        ];
    }

    /** @return array<string, string> */
    public static function fields(): array
    {
        return [
            'name'              => __('Name'),
            'serial'            => __('Serial number'),
            'otherserial'       => __('Inventory number'),
            'manufacturer'      => __('Manufacturer'),
            'model'             => __('Model'),
            'location'          => __('Location'),
            'user'              => __('User'),
            'mac'               => __('MAC address', 'telephonyinventory'),
            'ip'                => __('IP address', 'telephonyinventory'),
            'firmware'          => __('Firmware', 'telephonyinventory'),
            'user_agent'        => __('SIP User-Agent', 'telephonyinventory'),
            'extension'         => __('Extension', 'telephonyinventory'),
            'last_registration' => __('Last SIP registration', 'telephonyinventory'),
        ];
    }

    /** @return array<string, string> */
    public static function reasons(): array
    {
        return [
            CsvReader::REJECT_IDENTIFIER          => __('No MAC address nor serial number', 'telephonyinventory'),
            CsvReader::REJECT_MAC                 => __('Invalid MAC address', 'telephonyinventory'),
            CsvReader::REJECT_IP                  => __('Invalid IP address', 'telephonyinventory'),
            CsvReader::REJECT_DATE                => __('Invalid registration date', 'telephonyinventory'),
            CsvReader::REJECT_DUPLICATE           => __('Same phone already on an earlier line', 'telephonyinventory'),
            PhoneImporter::REFUSE_NO_UPDATE_RIGHT => __('You cannot update this phone', 'telephonyinventory'),
            PhoneImporter::REFUSE_NO_CREATE_RIGHT => __(
                'You cannot create a phone in this entity',
                'telephonyinventory'
            ),
            PhoneImporter::WARN_USER_UNKNOWN      => __(
                'User not found in GLPI: imported without user',
                'telephonyinventory'
            ),
            PhoneImporter::WARN_NO_LINE_RIGHT     => __(
                'No right on lines: extension kept without a line',
                'telephonyinventory'
            ),
            FreePbxReader::REJECT_EXTENSION       => __('Missing or invalid extension number', 'telephonyinventory'),
            FreePbxReader::REJECT_NO_DEVICE       => __('Extension without a device (no phone)', 'telephonyinventory'),
            AmiReader::REJECT_ENDPOINT            => __('Contact without a valid endpoint name', 'telephonyinventory'),
            WazoReader::REJECT_DEVICE             => __('Device without a valid identifier', 'telephonyinventory'),
            ThreeCxReader::REJECT_DEVICE          => __('Device without a valid identifier', 'telephonyinventory'),
            YeastarReader::REJECT_PHONE           => __('Phone without MAC address nor extension', 'telephonyinventory'),
            YeastarReader::REJECT_NO_LIST         => __(
                'This Yeastar PBX does not give its list of phones (older firmware): only the extensions were read',
                'telephonyinventory'
            ),
            CucmReader::REJECT_DEVICE             => __('Device without a valid identifier', 'telephonyinventory'),
            CucmReader::NOTICE_STATUS_ACCESS      => __(
                'RisPort70 refused the user: registration, IP address and firmware not read. Give it the roles Standard CCM Admin Users and Standard SERVICEABILITY Read Only.',
                'telephonyinventory'
            ),
            CucmReader::NOTICE_STATUS_FAILED      => __(
                'RisPort70 did not answer correctly (it may be receiving too many requests): registration, IP address and firmware are incomplete. Read again in a minute.',
                'telephonyinventory'
            ),
            CucmReader::NOTICE_NODES              => __(
                'Some CUCM nodes did not answer: the registration of their phones is unknown',
                'telephonyinventory'
            ),
            CucmReader::NOTICE_EXTENSIONS         => __(
                'Phones whose extension was not read (limit per reading)',
                'telephonyinventory'
            ),
            PhoneImporter::LOG_CREATED            => __('Phone created', 'telephonyinventory'),
            PhoneImporter::LOG_UPDATED            => __('IPBX information updated', 'telephonyinventory'),
            PhoneImporter::LOG_PENDING            => __(
                'New phone to confirm: preview and confirm it from the Import tab',
                'telephonyinventory'
            ),
            PhoneImporter::REFUSE_OTHER_ENTITY    => __(
                'Phone of another entity than the one of the source',
                'telephonyinventory'
            ),
        ] + self::conversionReasons() + self::lineReasons();
    }

    /** @return array<string, string> trunks et numéros publics (#55) */
    public static function lineReasons(): array
    {
        return [
            LineRecord::REJECT_NUMBER            => __('Inbound route without a usable number', 'telephonyinventory'),
            LineRecord::REJECT_TRUNK             => __('Trunk without a valid identifier', 'telephonyinventory'),
            LineRecord::REJECT_DUPLICATE         => __('Same number already read', 'telephonyinventory'),
            LineRecord::REJECT_CALLER            => __(
                'Route for one caller only: the general route of this number is kept',
                'telephonyinventory'
            ),
            LineImporter::REFUSE_NO_UPDATE_RIGHT => __('You cannot update this line', 'telephonyinventory'),
            LineImporter::REFUSE_NO_CREATE_RIGHT => __('You cannot create a line in this entity', 'telephonyinventory'),
            LineImporter::REFUSE_IN_BIN          => __(
                'This line is in the trash bin: restore it or delete it first',
                'telephonyinventory'
            ),
            LineImporter::REFUSE_SEVERAL         => __(
                'Several lines already have this number: keep only one first',
                'telephonyinventory'
            ),
            LineImporter::REFUSE_OTHER_SOURCE    => __(
                'This line already comes from another source or another trunk',
                'telephonyinventory'
            ),
            LineImporter::LOG_GONE               => __(
                'No longer given by the source: line kept in GLPI',
                'telephonyinventory'
            ),
        ];
    }

    /** @return array<string, string> */
    public static function lineKinds(): array
    {
        return [
            LineRecord::TRUNK => __('SIP trunk', 'telephonyinventory'),
            LineRecord::DID   => __('Public number (DID)', 'telephonyinventory'),
        ];
    }

    /** @return array<string, string> */
    public static function lineFields(): array
    {
        return [
            'name'         => __('Number or trunk', 'telephonyinventory'),
            'operator'     => \LineOperator::getTypeName(1),
            'user'         => __('User'),
            'trunk'        => __('Trunk', 'telephonyinventory'),
            'destination'  => __('Destination', 'telephonyinventory'),
            'host'         => __('Host', 'telephonyinventory'),
            'channels'     => __('Simultaneous calls', 'telephonyinventory'),
            'registration' => __('Trunk status', 'telephonyinventory'),
            'source'       => __('Source', 'telephonyinventory'),
            'last_seen'    => __('Last read', 'telephonyinventory'),
        ];
    }

    /**
     * Ce que la source ne donne pas (#55), à dire là où l'on lit ses lignes ; vide si rien ne manque. Sans
     * lien entre un numéro et un trunk, l'opérateur du trunk n'est pas repris sur ses numéros.
     */
    public static function lineLimit(string $source): string
    {
        $limit = match ($source) {
            PhoneImporter::SOURCE_FREEPBX => __('FreePBX only gives the inbound routes: its API exposes neither the trunks nor the link between a number and a trunk.', 'telephonyinventory'),
            PhoneImporter::SOURCE_WAZO    => __('Wazo does not link a number to a trunk.', 'telephonyinventory'),
            default                       => '',
        };

        return $limit === '' ? '' : $limit . ' ' . __('Set the operator on the line of each number.', 'telephonyinventory');
    }

    /** @return array<string, string> */
    public static function registrations(): array
    {
        return [
            LineRecord::ONLINE  => __('Connected', 'telephonyinventory'),
            LineRecord::OFFLINE => __('Not connected', 'telephonyinventory'),
        ];
    }

    /** @return array<string, string> */
    public static function lineStatuses(): array
    {
        return self::registrations() + [
            LineView::UNKNOWN_EXTENSION => __('Extension not found', 'telephonyinventory'),
            LineView::UNROUTED          => __('No destination', 'telephonyinventory'),
            LineView::GONE              => __('No longer in the source', 'telephonyinventory'),
            LineView::NO_STATE          => __('Status not given', 'telephonyinventory'),
            LineView::ROUTED            => __('Routed', 'telephonyinventory'),
        ];
    }

    /**
     * Destination d'un numéro public en une ligne : type, numéro et nom.
     *
     * @param array<string, mixed> $values
     */
    public static function destination(array $values): string
    {
        $types = [
            LineRecord::TO_NOTHING    => __('No destination', 'telephonyinventory'),
            LineRecord::TO_EXTENSION  => __('Extension', 'telephonyinventory'),
            LineRecord::TO_VOICEMAIL  => __('Voicemail', 'telephonyinventory'),
            LineRecord::TO_GROUP      => __('Ring group', 'telephonyinventory'),
            LineRecord::TO_QUEUE      => __('Queue', 'telephonyinventory'),
            LineRecord::TO_IVR        => __('Voice menu (IVR)', 'telephonyinventory'),
            LineRecord::TO_CONFERENCE => __('Conference', 'telephonyinventory'),
            LineRecord::TO_FAX        => __('Fax', 'telephonyinventory'),
            LineRecord::TO_EXTERNAL   => __('External number', 'telephonyinventory'),
            LineRecord::TO_HANGUP     => __('Hang up', 'telephonyinventory'),
            LineRecord::TO_OTHER      => __('Other destination', 'telephonyinventory'),
        ];

        return implode(' ', array_filter(
            [$types[$values['dest_type']] ?? '', (string) $values['dest_number'], (string) $values['dest_name']],
            static fn (string $part): bool => $part !== ''
        ));
    }

    /**
     * Échecs de lecture des trunks et numéros : ceux de la source, avec les droits propres à cette lecture.
     *
     * @return array<string, string>
     */
    public static function lineSourceErrors(): array
    {
        return [
            FreePbxClient::ERROR_RESPONSE   => __(
                'FreePBX sent an unexpected answer. Check that the API application has the gql:core scope, which includes the inbound routes.',
                'telephonyinventory'
            ),
            WazoClient::ERROR_PERMISSION    => __(
                'The Wazo user may not read the trunks or numbers: its policy needs confd.trunks.read, confd.incalls.read, confd.extensions.read and confd.users.read (and calld.trunks.read for the status of the trunks).',
                'telephonyinventory'
            ),
            ThreeCxClient::ERROR_PERMISSION => __(
                'The 3CX API client may not read the trunks, numbers or users: give it a role that can read the whole system (System Owner or System Admin).',
                'telephonyinventory'
            ),
        ] + self::sourceErrors();
    }

    /** @return array<string, string> refus et résultats de la conversion des actifs non gérés (#49) */
    public static function conversionReasons(): array
    {
        return [
            NetworkPhones::REFUSE_NOT_LISTED     => __(
                'This device is no longer in the list: already converted, or changed since',
                'telephonyinventory'
            ),
            NetworkPhones::REFUSE_DEVICE_RIGHT   => __('You cannot update this unmanaged asset', 'telephonyinventory'),
            NetworkPhones::REFUSE_SEVERAL_PHONES => __(
                'Several phones already have this MAC address: keep only one first',
                'telephonyinventory'
            ),
            NetworkPhones::REFUSE_PHONE_IN_BIN   => __(
                'The phone with this MAC address is in the trash bin: restore it or delete it first',
                'telephonyinventory'
            ),
            NetworkPhones::REFUSE_CHANGED        => __(
                'Something changed since the preview: preview it again',
                'telephonyinventory'
            ),
            NetworkPhones::REFUSE_FAILED         => __(
                'GLPI refused the conversion: nothing was changed. See the PHP error log of GLPI.',
                'telephonyinventory'
            ),
            'converted'                          => __('Unmanaged asset converted to a phone', 'telephonyinventory'),
            'completed'                          => __('Known phone completed', 'telephonyinventory'),
        ];
    }

    /** @return array<string, string> */
    public static function conversionActions(): array
    {
        return [
            NetworkPhones::ACTION_CONVERT  => __('New phone', 'telephonyinventory'),
            NetworkPhones::ACTION_COMPLETE => __('Known phone to complete', 'telephonyinventory'),
            NetworkPhones::ACTION_REFUSED  => __('Refused', 'telephonyinventory'),
        ];
    }

    /** @return array<string, string> */
    public static function fileErrors(): array
    {
        return [
            CsvReader::ERROR_EMPTY                => __('The file is empty.', 'telephonyinventory'),
            CsvReader::ERROR_TOO_LARGE            => __('The file is larger than 2 MB.', 'telephonyinventory'),
            CsvReader::ERROR_TOO_MANY_ROWS        => __('The file has more than 5000 phones.', 'telephonyinventory'),
            CsvReader::ERROR_NO_IDENTIFIER_COLUMN => __(
                'No "MAC address" or "Serial number" column was found in the first line. Rename the column as shown under the file field, then choose the file again.',
                'telephonyinventory'
            ),
            ImportUpload::ERROR_UPLOAD            => __(
                'The file could not be received. Choose it again.',
                'telephonyinventory'
            ),
            ImportUpload::ERROR_TYPE              => __(
                'Only CSV files (.csv or .txt, plain text) are accepted.',
                'telephonyinventory'
            ),
            ImportUpload::ERROR_EXPIRED           => __(
                'This preview has expired. Choose the file again.',
                'telephonyinventory'
            ),
        ];
    }

    /**
     * Motifs d'échec d'un import planifié (lecture de l'IPBX, ou erreur pendant l'écriture).
     *
     * @return array<string, string>
     */
    public static function importErrors(): array
    {
        return self::sourceErrors() + self::fileErrors() + [
            ScheduledImport::ERROR_INTERNAL => __(
                'Unexpected error during the import: see the PHP error log of GLPI.',
                'telephonyinventory'
            ),
        ];
    }

    /**
     * Échecs de lecture d'un IPBX, avec ce qu'il faut faire.
     *
     * @return array<string, string>
     */
    public static function sourceErrors(): array
    {
        return [
            FreePbxClient::ERROR_NOT_CONFIGURED  => __(
                'FreePBX is not set up: fill in its address, client ID and secret in the plugin settings.',
                'telephonyinventory'
            ),
            FreePbxClient::ERROR_HTTP_REFUSED    => __(
                'FreePBX uses unencrypted HTTP: use HTTPS, or allow HTTP in the plugin settings.',
                'telephonyinventory'
            ),
            FreePbxClient::ERROR_URL_NOT_ALLOWED => __(
                'GLPI does not allow requests to this FreePBX address (server-side URL allowlist of GLPI).',
                'telephonyinventory'
            ),
            FreePbxClient::ERROR_PRIVATE_NETWORK => sprintf(
                __(
                    'GLPI refuses private network addresses: add %1$s to %2$s in config/local_define.php.',
                    'telephonyinventory'
                ),
                Http::CONTEXT,
                'GLPI_SERVERSIDE_URL_ALLOWED_PRIVATE_NETWORKS_CONTEXTS'
            ),
            FreePbxClient::ERROR_UNREACHABLE     => __(
                'FreePBX could not be reached. Check its address and that GLPI can reach it.',
                'telephonyinventory'
            ),
            FreePbxClient::ERROR_AUTH            => __(
                'FreePBX refused the client ID or secret. Check the API application (scope gql:core) in FreePBX.',
                'telephonyinventory'
            ),
            FreePbxClient::ERROR_RESPONSE        => __(
                'FreePBX sent an unexpected answer. Check that the API module is up to date.',
                'telephonyinventory'
            ),
            AmiClient::ERROR_NOT_CONFIGURED      => __(
                'Asterisk is not set up: fill in its host, AMI user and secret in the plugin settings.',
                'telephonyinventory'
            ),
            AmiClient::ERROR_UNREACHABLE         => __(
                'Asterisk could not be reached. Check the host, the AMI port (5038) and the firewall.',
                'telephonyinventory'
            ),
            AmiClient::ERROR_TLS                 => __(
                'The TLS connection to Asterisk failed. Check the certificate of the AMI (port 5039 by default).',
                'telephonyinventory'
            ),
            AmiClient::ERROR_NOT_AMI             => __(
                'The server at this address and port is not the AMI of Asterisk.',
                'telephonyinventory'
            ),
            AmiClient::ERROR_AUTH                => __(
                'Asterisk refused the AMI user or secret (manager.conf, and permit lines for the GLPI server).',
                'telephonyinventory'
            ),
            AmiClient::ERROR_PERMISSION          => __(
                'The AMI user may not list the contacts: give it write = system in manager.conf.',
                'telephonyinventory'
            ),
            AmiClient::ERROR_NO_PJSIP            => __(
                'Asterisk does not know PJSIPShowContacts: the PJSIP channel driver (res_pjsip) is required.',
                'telephonyinventory'
            ),
            AmiClient::ERROR_TIMEOUT             => __(
                'Asterisk did not answer in time.',
                'telephonyinventory'
            ),
            AmiClient::ERROR_RESPONSE            => __(
                'Asterisk sent an unexpected answer.',
                'telephonyinventory'
            ),
            WazoClient::ERROR_NOT_CONFIGURED     => __(
                'Wazo is not set up: fill in its address, user and password in the plugin settings.',
                'telephonyinventory'
            ),
            WazoClient::ERROR_HTTP_REFUSED       => __(
                'Wazo uses unencrypted HTTP: use HTTPS, or allow HTTP in the plugin settings.',
                'telephonyinventory'
            ),
            WazoClient::ERROR_URL_NOT_ALLOWED    => __(
                'GLPI does not allow requests to this Wazo address (server-side URL allowlist of GLPI).',
                'telephonyinventory'
            ),
            WazoClient::ERROR_PRIVATE_NETWORK    => sprintf(
                __(
                    'GLPI refuses private network addresses: add %1$s to %2$s in config/local_define.php.',
                    'telephonyinventory'
                ),
                Http::CONTEXT,
                'GLPI_SERVERSIDE_URL_ALLOWED_PRIVATE_NETWORKS_CONTEXTS'
            ),
            WazoClient::ERROR_UNREACHABLE        => __(
                'Wazo could not be reached. Check its address and that GLPI can reach it.',
                'telephonyinventory'
            ),
            WazoClient::ERROR_AUTH               => __(
                'Wazo refused the user or password (wazo-auth).',
                'telephonyinventory'
            ),
            WazoClient::ERROR_PERMISSION         => __(
                'The Wazo user may not read the devices, lines or users: its policy needs confd.devices.read, confd.lines.read and confd.users.read, and the tenant must be its own or a sub-tenant.',
                'telephonyinventory'
            ),
            WazoClient::ERROR_RESPONSE           => __(
                'Wazo sent an unexpected answer. Check that the address is the one of the Wazo server, without /api.',
                'telephonyinventory'
            ),
            ThreeCxClient::ERROR_NOT_CONFIGURED  => __(
                '3CX is not set up: fill in its address, API client ID and API key in the plugin settings.',
                'telephonyinventory'
            ),
            ThreeCxClient::ERROR_HTTP_REFUSED    => __(
                '3CX uses unencrypted HTTP: use HTTPS, or allow HTTP in the plugin settings.',
                'telephonyinventory'
            ),
            ThreeCxClient::ERROR_URL_NOT_ALLOWED => __(
                'GLPI does not allow requests to this 3CX address (server-side URL allowlist of GLPI).',
                'telephonyinventory'
            ),
            ThreeCxClient::ERROR_PRIVATE_NETWORK => sprintf(
                __(
                    'GLPI refuses private network addresses: add %1$s to %2$s in config/local_define.php.',
                    'telephonyinventory'
                ),
                Http::CONTEXT,
                'GLPI_SERVERSIDE_URL_ALLOWED_PRIVATE_NETWORKS_CONTEXTS'
            ),
            ThreeCxClient::ERROR_UNREACHABLE     => __(
                '3CX could not be reached. Check its address and that GLPI can reach it.',
                'telephonyinventory'
            ),
            ThreeCxClient::ERROR_AUTH            => __(
                '3CX refused the API client ID or API key (Admin Console, Integrations, API).',
                'telephonyinventory'
            ),
            ThreeCxClient::ERROR_PERMISSION      => __(
                'The 3CX API client may not read the phones or users: check the 3CX Configuration API Access box and give it a role that can read them (System Owner or System Admin for the whole system).',
                'telephonyinventory'
            ),
            ThreeCxClient::ERROR_RESPONSE        => __(
                '3CX sent an unexpected answer. Check that the address is the one of the 3CX web client, without /xapi, and that the 3CX license includes the Configuration API (8SC or higher).',
                'telephonyinventory'
            ),
            YeastarClient::ERROR_NOT_CONFIGURED => __(
                'Yeastar is not set up: fill in its edition, address, Client ID and Client Secret in the plugin settings.',
                'telephonyinventory'
            ),
            YeastarClient::ERROR_HTTP_REFUSED => __(
                'Yeastar uses unencrypted HTTP: use HTTPS, or allow HTTP in the plugin settings (never possible with the Cloud Edition).',
                'telephonyinventory'
            ),
            YeastarClient::ERROR_URL_NOT_ALLOWED => __(
                'GLPI does not allow requests to this Yeastar address (server-side URL allowlist of GLPI).',
                'telephonyinventory'
            ),
            YeastarClient::ERROR_PRIVATE_NETWORK => sprintf(
                __(
                    'GLPI refuses private network addresses: add %1$s to %2$s in config/local_define.php.',
                    'telephonyinventory'
                ),
                Http::CONTEXT,
                'GLPI_SERVERSIDE_URL_ALLOWED_PRIVATE_NETWORKS_CONTEXTS'
            ),
            YeastarClient::ERROR_UNREACHABLE  => __(
                'Yeastar could not be reached. Check its address, its port (8088 by default, none for the Cloud Edition) and its HTTPS certificate.',
                'telephonyinventory'
            ),
            YeastarClient::ERROR_AUTH         => __(
                'Yeastar did not give an access token. Check the Client ID and Client Secret (Integrations, API). If they are right, 8 tokens may already be in use: try again in 30 minutes.',
                'telephonyinventory'
            ),
            YeastarClient::ERROR_IP           => __(
                'Yeastar refuses the address of the GLPI server: add it to the permitted IP addresses (Integrations, API, IP Restriction), or unblock it on the PBX.',
                'telephonyinventory'
            ),
            YeastarClient::ERROR_DISABLED     => __(
                'The API of Yeastar is turned off: turn it on in Integrations, API.',
                'telephonyinventory'
            ),
            YeastarClient::ERROR_PERMISSION   => __(
                'Yeastar refused to give this information: a feature is turned off, or the API may not read it.',
                'telephonyinventory'
            ),
            YeastarClient::ERROR_INTERFACE    => __(
                'This Yeastar PBX does not know one of the API requests of the plugin: update its firmware.',
                'telephonyinventory'
            ),
            YeastarClient::ERROR_RESPONSE     => __(
                'Yeastar sent an unexpected answer. Check that the address is the one of the web portal of the PBX, without /openapi.',
                'telephonyinventory'
            ),
        ] + self::cucmErrors();
    }

    /** @return array<string, string> */
    private static function cucmErrors(): array
    {
        return [
            CucmClient::ERROR_NOT_CONFIGURED  => __(
                'Cisco CUCM is not set up: fill in its address, user and password in the plugin settings.',
                'telephonyinventory'
            ),
            CucmClient::ERROR_HTTP_REFUSED    => __(
                'Cisco CUCM is only read over HTTPS: correct its address in the plugin settings.',
                'telephonyinventory'
            ),
            CucmClient::ERROR_URL_NOT_ALLOWED => __(
                'GLPI does not allow requests to this CUCM address (server-side URL allowlist of GLPI).',
                'telephonyinventory'
            ),
            CucmClient::ERROR_PRIVATE_NETWORK => sprintf(
                __(
                    'GLPI refuses private network addresses: add %1$s to %2$s in config/local_define.php.',
                    'telephonyinventory'
                ),
                Http::CONTEXT,
                'GLPI_SERVERSIDE_URL_ALLOWED_PRIVATE_NETWORKS_CONTEXTS'
            ),
            CucmClient::ERROR_UNREACHABLE     => __(
                'Cisco CUCM could not be reached. Check its address, its port (8443 by default) and that the GLPI server trusts its HTTPS certificate.',
                'telephonyinventory'
            ),
            CucmClient::ERROR_AUTH            => __(
                'Cisco CUCM refused the user or password, or its roles: it needs Standard AXL API Users and Standard AXL Read Only API Access.',
                'telephonyinventory'
            ),
            CucmClient::ERROR_BUSY            => __(
                'Cisco CUCM is overloaded and refused the request. Try again in a few minutes.',
                'telephonyinventory'
            ),
            CucmClient::ERROR_TIMEOUT         => __(
                'Reading Cisco CUCM took too long and was stopped. Try again at a quieter time.',
                'telephonyinventory'
            ),
            CucmClient::ERROR_RESPONSE        => __(
                'Cisco CUCM sent an unexpected answer. Check its address, that the Cisco AXL Web Service is activated and that the AXL version is the one of your CUCM.',
                'telephonyinventory'
            ),
        ];
    }

    /** @return array<string, string> */
    public static function presences(): array
    {
        return [
            Presence::REGISTERED => __('Registered', 'telephonyinventory'),
            Presence::ABSENT     => __('Absent', 'telephonyinventory'),
            Presence::UNKNOWN    => __('Unknown', 'telephonyinventory'),
        ];
    }

    /** @return array<string, string> */
    public static function firmwareStatuses(): array
    {
        return [
            FirmwareView::LATE       => __('Late', 'telephonyinventory'),
            FirmwareView::UP_TO_DATE => __('Up to date', 'telephonyinventory'),
            FirmwareView::UNKNOWN    => __('Unknown', 'telephonyinventory'),
        ];
    }

    /** @return array<string, string> */
    public static function firmwareUnknowns(): array
    {
        return [
            FirmwareView::NO_MODEL       => __('Phone without model', 'telephonyinventory'),
            FirmwareView::NO_REFERENCE   => __('No reference version for this model', 'telephonyinventory'),
            FirmwareView::NO_FIRMWARE    => __('Firmware not given by the source', 'telephonyinventory'),
            FirmwareView::NOT_COMPARABLE => __('The two versions cannot be compared', 'telephonyinventory'),
        ];
    }

    /** @return array<string, string> */
    public static function firmwareTicketResults(): array
    {
        return [
            FirmwareTicket::CREATED      => __('Update ticket created.', 'telephonyinventory'),
            FirmwareTicket::ALREADY_OPEN => __('A ticket is already open for this model.', 'telephonyinventory'),
            FirmwareTicket::NOTHING_LATE => __('No late phone of this model.', 'telephonyinventory'),
            FirmwareTicket::FORBIDDEN    => __('You may not create this ticket in the current entity.', 'telephonyinventory'),
            FirmwareTicket::BUSY         => __('A ticket is being created. Try again in a moment.', 'telephonyinventory'),
            FirmwareTicket::FAILED       => __('The ticket could not be created.', 'telephonyinventory'),
        ];
    }

    /** Connexion d'une source non modifiée : autre serveur, secret à saisir de nouveau. */
    public static function secretRequired(string $source): string
    {
        return sprintf(
            __('%s: connection not changed, because the server address changed. Enter the secret again: a saved secret is only used with the server it was entered for.', 'telephonyinventory'),
            IpbxSource::name($source)
        );
    }

    /** Champ de connexion illisible (Config::unreadable()) : ce qui était enregistré est gardé. */
    public static function unreadableConnection(string $field, string $source): string
    {
        // Mêmes consignes que sous les champs de templates/config.html.twig.
        return sprintf(__('%s: connection not changed.', 'telephonyinventory'), IpbxSource::name($source)) . ' '
            . match ($field) {
                'asterisk_host' => __(
                    'Enter only the name or the IP address of the server, such as pbx.example.org.',
                    'telephonyinventory'
                ),
                'wazo_tenant'   => __(
                    'The tenant is a UUID, such as 00000000-0000-0000-0000-000000000000.',
                    'telephonyinventory'
                ),
                default         => __(
                    'Enter the full address, starting with https://, such as https://pbx.example.org.',
                    'telephonyinventory'
                ),
            };
    }

    /** @return array<string, string> */
    public static function firmwareRefusals(): array
    {
        return [
            'invalid_date'    => __('Invalid release date: not saved.', 'telephonyinventory'),
            'invalid_url'     => __('Release notes link not saved: only https addresses are accepted.', 'telephonyinventory'),
            'missing_version' => __('A date or a link without a reference version is not saved.', 'telephonyinventory'),
        ];
    }
}
