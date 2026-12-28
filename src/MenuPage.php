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

use Dropdown;
use Session;

/**
 * Données de la page d'usage (Parc > Inventaire téléphonie) : onglets selon les droits, postes,
 * formulaire d'import avec l'aperçu d'un fichier déposé, journal. Rendue par front/menu.php.
 */
final class MenuPage
{
    public const TAB_PHONES = 'phones';
    public const TAB_IMPORT = 'import';
    public const TAB_JOURNAL = 'journal';
    public const TAB_FIRMWARE = 'firmware';

    /** Onglet demandé, ramené à un onglet permis. */
    public static function tab(string $requested): string
    {
        if ($requested === self::TAB_IMPORT && self::canImport()) {
            return self::TAB_IMPORT;
        }

        return in_array($requested, [self::TAB_JOURNAL, self::TAB_FIRMWARE], true) ? $requested : self::TAB_PHONES;
    }

    public static function canImport(): bool
    {
        return (bool) Session::haveRight(Menu::RIGHTNAME, UPDATE);
    }

    /**
     * @param string $previewToken jeton d'un fichier déposé (onglet import), vide sinon
     * @param array<string, mixed> $query paramètres de l'adresse (filtres de l'onglet firmware)
     * @return array<string, mixed>
     */
    public static function data(string $tab, string $previewToken = '', array $query = []): array
    {
        global $CFG_GLPI;

        $url = Menu::getSearchURL();
        $tabs = [];
        $all = [
            self::TAB_PHONES  => [__('Phones', 'telephonyinventory'), 'ti ti-phone'],
            self::TAB_FIRMWARE => [__('Firmware', 'telephonyinventory'), 'ti ti-cpu'],
            self::TAB_IMPORT  => [__('Import', 'telephonyinventory'), 'ti ti-file-import'],
            self::TAB_JOURNAL => [__('Import log', 'telephonyinventory'), 'ti ti-history'],
        ];
        foreach ($all as $key => [$label, $icon]) {
            if ($key !== self::TAB_IMPORT || self::canImport()) {
                $tabs[] = [
                    'label' => $label, 'icon' => $icon, 'url' => $url . '?tab=' . $key, 'active' => $key === $tab,
                ];
            }
        }
        $absentDays = Config::absentDays(Config::load()['absent_days']);
        $data = [
            'tab'         => $tab,
            'tabs'        => $tabs,
            'fields'      => Labels::fields(),
            'presences'   => Labels::presences(),
            'reasons'     => Labels::reasons(),
            'absent_days' => $absentDays,
            'import_url'  => $CFG_GLPI['root_doc'] . '/plugins/telephonyinventory/front/import.php',
            'config_url'  => $CFG_GLPI['root_doc'] . '/plugins/telephonyinventory/front/config.php',
        ];

        return match ($tab) {
            self::TAB_IMPORT  => $data + self::importData($previewToken),
            self::TAB_JOURNAL => $data + ['imports' => ImportJournal::latest(), 'errors' => Labels::importErrors()],
            self::TAB_FIRMWARE => $data + FirmwareView::data($query) + [
                'failing'       => self::failingSources(),
                'menu_url'      => $url,
                'export_url'    => $CFG_GLPI['root_doc'] . '/plugins/telephonyinventory/front/firmware.export.php',
                'ticket_url'    => $CFG_GLPI['root_doc'] . '/plugins/telephonyinventory/front/firmware.ticket.php',
                'can_configure' => (bool) Session::haveRight('config', UPDATE),
            ],
            default           => $data + [
                'phones'         => PhoneInventory::overview($absentDays),
                'failing'        => self::failingSources(),
                'can_import'     => self::canImport(),
                'import_tab_url' => $url . '?tab=' . self::TAB_IMPORT,
            ],
        };
    }

    /** @return list<string> noms des sources dont l'import planifié échoue */
    private static function failingSources(): array
    {
        return array_map(
            static fn (string $source): string => IpbxSource::name($source),
            array_keys(ScheduledImport::failingSince())
        );
    }

    /** FreePBX réglé (adresse, client et secret) : le bouton de lecture est proposé. */
    private static function freepbxReady(): bool
    {
        $values = Config::load();

        return $values['freepbx_url'] !== '' && $values['freepbx_client_id'] !== ''
            && $values['freepbx_client_secret'] !== '';
    }

    /** Asterisk réglé (hôte, compte et secret AMI) : le bouton de lecture est proposé. */
    private static function asteriskReady(): bool
    {
        $values = Config::load();

        return $values['asterisk_host'] !== '' && $values['asterisk_username'] !== ''
            && $values['asterisk_secret'] !== '';
    }

    /** Wazo réglé (adresse, utilisateur et mot de passe) : le bouton de lecture est proposé. */
    private static function wazoReady(): bool
    {
        $values = Config::load();

        return $values['wazo_url'] !== '' && $values['wazo_username'] !== '' && $values['wazo_password'] !== '';
    }

    /** 3CX réglé (adresse, client et clé d'API) : le bouton de lecture est proposé. */
    private static function threecxReady(): bool
    {
        $values = Config::load();

        return $values['threecx_url'] !== '' && $values['threecx_client_id'] !== ''
            && $values['threecx_client_secret'] !== '';
    }

    /** @return array<string, mixed> */
    private static function importData(string $token): array
    {
        $data = [
            'entity'        => (int) Session::getActiveEntity(),
            'columns'       => array_keys(CsvReader::COLUMNS),
            'actions'       => Labels::actions(),
            'action_badges' => Labels::actionBadges(),
            'expired'       => false,
            'freepbx_ready' => self::freepbxReady(),
            'asterisk_ready' => self::asteriskReady(),
            'wazo_ready'    => self::wazoReady(),
            'threecx_ready' => self::threecxReady(),
            'can_configure' => (bool) Session::haveRight('config', UPDATE),
        ];
        if ($token === '') {
            return $data;
        }
        // Aperçu d'un fichier déposé : relu depuis la session, rien n'est encore écrit.
        $stored = ImportUpload::get($token);
        if ($stored === null || !Session::haveAccessToEntity($stored['entities_id'])) {
            return ['expired' => true] + $data;
        }
        $read = ImportUpload::records($stored);
        $data['preview'] = [
            'token'    => $token,
            'filename' => $stored['filename'],
            'entity'   => Dropdown::getDropdownName('glpi_entities', $stored['entities_id']),
            'source'   => $stored['source'],
            'error'    => $read['error'] !== null ? Labels::fileErrors()[$read['error']] : '',
            'rejected' => $read['rejected'],
            'plans'    => (new PhoneImporter($stored['entities_id']))->plan($read['records']),
        ];

        return $data;
    }
}
