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
use Phone;
use Session;
use Unmanaged;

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
    public const TAB_NETWORKS = 'networks';
    public const TAB_NUMBERS = 'numbers';

    /**
     * Aperçu de l'annulation d'un import, null si rien n'est demandé ou si l'import ne s'annule pas.
     *
     * @return array<string, mixed>|null
     */
    private static function undoData(int $importId): ?array
    {
        $import = $importId > 0 ? ImportUndo::find($importId) : null;
        if ($import === null) {
            return null;
        }
        $plan = ImportUndo::plan($import);
        $counts = array_count_values(array_column($plan, 'action'));
        $kept = array_values(array_filter($plan, static fn (array $step): bool => in_array(
            $step['action'],
            [ImportUndo::KEEP_MODIFIED, ImportUndo::KEEP_DENIED],
            true
        )));

        return [
            'id'        => $importId,
            'filename'  => (string) $import['filename'],
            'date'      => (string) $import['date_creation'],
            'delete'    => $counts[ImportUndo::DELETE] ?? 0,
            'restore'   => $counts[ImportUndo::RESTORE] ?? 0,
            'gone'      => $counts[ImportUndo::GONE] ?? 0,
            'kept'      => $kept,
            'scheduled' => (string) $import['source'] !== PhoneImporter::SOURCE_CSV,
        ];
    }

    /** Onglet demandé, ramené à un onglet permis. */
    public static function tab(string $requested): string
    {
        if ($requested === self::TAB_IMPORT && self::canImport()) {
            return self::TAB_IMPORT;
        }
        if ($requested === self::TAB_NUMBERS && LineView::isVisible()) {
            return self::TAB_NUMBERS;
        }

        return in_array($requested, [self::TAB_JOURNAL, self::TAB_FIRMWARE, self::TAB_NETWORKS], true) ? $requested : self::TAB_PHONES;
    }

    public static function canImport(): bool
    {
        return (bool) Session::haveRight(Menu::RIGHTNAME, UPDATE);
    }

    /**
     * @param string $previewToken jeton d'un fichier déposé (onglet import), vide sinon
     * @param array<string, mixed> $query paramètres de l'adresse (filtres des onglets firmware et réseaux)
     * @return array<string, mixed>
     */
    public static function data(string $tab, string $previewToken = '', array $query = []): array
    {
        global $CFG_GLPI;

        $url = Menu::getSearchURL();
        $tabs = [];
        $all = [
            self::TAB_PHONES  => [__('Phones', 'telephonyinventory'), 'ti ti-phone'],
            self::TAB_NUMBERS => [__('Numbers', 'telephonyinventory'), 'ti ti-phone-calling'],
            self::TAB_NETWORKS => [__('Outside known networks', 'telephonyinventory'), 'ti ti-network'],
            self::TAB_FIRMWARE => [__('Firmware', 'telephonyinventory'), 'ti ti-cpu'],
            self::TAB_IMPORT  => [__('Import', 'telephonyinventory'), 'ti ti-file-import'],
            self::TAB_JOURNAL => [__('Import log', 'telephonyinventory'), 'ti ti-history'],
        ];
        foreach ($all as $key => [$label, $icon]) {
            if (match ($key) {
                self::TAB_IMPORT  => self::canImport(),
                self::TAB_NUMBERS => LineView::isVisible(),
                default           => true,
            }) {
                $tabs[] = [
                    'label' => $label, 'icon' => $icon, 'url' => $url . '?tab=' . $key, 'active' => $key === $tab,
                ];
            }
        }
        $absentDays = Config::absentDays(Config::load()['absent_days']);
        $data = [
            'page_title'  => $all[$tab][0],
            'menu_title'  => Menu::getTypeName(),
            'tab'         => $tab,
            'tabs'        => $tabs,
            'fields'      => Labels::fields(),
            'presences'   => Labels::presences(),
            'reasons'     => Labels::reasons(),
            'absent_days' => $absentDays,
            'import_url'  => $CFG_GLPI['root_doc'] . '/plugins/telephonyinventory/front/import.php',
            'config_url'  => Menu::configUrl(Config::TAB_GENERAL),
            'journal_url' => $url . '?tab=' . self::TAB_JOURNAL,
            'can_import'     => self::canImport(),
            'import_tab_url' => $url . '?tab=' . self::TAB_IMPORT,
            'can_configure'  => (bool) Session::haveRight('config', UPDATE),
        ];

        return match ($tab) {
            self::TAB_IMPORT  => $data + self::importData($previewToken) + self::networkPhones($query),
            self::TAB_JOURNAL => $data + [
                'imports' => ImportJournal::latest(),
                'errors'  => Labels::importErrors(),
                'undo'    => self::undoData((int) ($query['undo'] ?? 0)),
            ],
            self::TAB_FIRMWARE => $data + FirmwareView::data($query) + [
                'failing'       => self::failingSources(),
                'no_reference'  => FirmwareReference::all() === [],
                'menu_url'      => $url,
                'export_url'    => $CFG_GLPI['root_doc'] . '/plugins/telephonyinventory/front/firmware.export.php',
                'ticket_url'    => $CFG_GLPI['root_doc'] . '/plugins/telephonyinventory/front/firmware.form.php',
            ],
            self::TAB_NETWORKS => $data + NetworkView::data($query) + [
                'failing'       => self::failingSources(),
                'menu_url'      => $url,
                'export_url'    => $CFG_GLPI['root_doc'] . '/plugins/telephonyinventory/front/networks.export.php',
            ],
            self::TAB_NUMBERS => $data + LineView::data($query) + [
                'line_fields'    => Labels::lineFields(),
                'menu_url'       => $url,
                'export_url'     => $CFG_GLPI['root_doc'] . '/plugins/telephonyinventory/front/numbers.export.php',
            ],
            default           => $data + [
                'absent_url'     => PhoneSearch::absentUrl($absentDays),
                'phones'         => self::withNetworks(PhoneInventory::overview($absentDays)),
                'failing'        => self::failingSources(),
                'limit'          => PhoneInventory::DISPLAY_LIMIT,
                'list_url'       => Phone::getSearchURL(),
            ],
        };
    }

    /**
     * @param list<array<string, mixed>> $phones
     * @return list<array<string, mixed>>
     */
    private static function withNetworks(array $phones): array
    {
        $networks = KnownNetworks::forSession();

        return array_map(
            static fn (array $phone): array => $phone + ['network' => $networks->describe((string) $phone['ip'])],
            $phones
        );
    }

    /** @return list<string> noms des sources dont l'import planifié échoue */
    private static function failingSources(): array
    {
        return array_map(
            static fn (string $source): string => IpbxSource::name($source),
            array_keys(ScheduledImport::failingSince())
        );
    }

    /** Source réglée (aucun de ces réglages n'est vide) : le bouton de lecture est proposé. */
    private static function isReady(string ...$settings): bool
    {
        $values = Config::load();

        return !in_array('', array_map(static fn (string $setting): string => $values[$setting], $settings), true);
    }

    /**
     * Encadré « Téléphones repérés dans l'inventaire réseau » (#49) : la liste, ou l'aperçu de la
     * conversion des équipements choisis (« devices » dans l'adresse).
     *
     * @param array<string, mixed> $query
     * @return array<string, mixed>
     */
    private static function networkPhones(array $query): array
    {
        $visible = (bool) Unmanaged::canView();
        $phones = NetworkPhones::fromConfig();
        $selected = is_array($query['devices'] ?? null) ? $query['devices'] : [];

        return [
            'menu_url'       => Menu::getSearchURL(),
            'network'        => [
                'visible'      => $visible,
                'max_selected' => NetworkPhones::MAX_SELECTED,
                'limit'        => NetworkPhones::LIMIT,
                'actions'      => Labels::conversionActions(),
                'plans'        => $visible && $selected !== [] ? $phones->plan($selected) : [],
            ] + ($visible && $selected === [] ? $phones->candidates() : ['rows' => [], 'more' => false]),
        ];
    }

    /**
     * Aperçu des trunks et des numéros publics lus (#55).
     *
     * @param array{content: string, filename: string, entities_id: int, source: string} $stored
     * @return array<string, mixed>
     */
    private static function linePreview(string $token, array $stored, string $source): array
    {
        $read = LineSource::records($stored);
        $importer = new LineImporter($stored['entities_id']);

        return [
            'token'    => $token,
            'filename' => $stored['filename'],
            'entity'   => Dropdown::getDropdownName('glpi_entities', $stored['entities_id']),
            'error'    => $read['error'] !== null ? Labels::fileErrors()[$read['error']] : '',
            'rejected' => $read['rejected'],
            'plans'    => $importer->plan($read['records']),
            'limit'    => Labels::lineLimit($source),
            'gone'     => $read['error'] === null ? $importer->gone($read['records'], $source) : [],
            'kinds'    => Labels::lineKinds(),
            'fields'   => Labels::lineFields(),
        ];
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
            'form_errors'   => FormErrors::take(),
            'freepbx_ready' => self::isReady('freepbx_url', 'freepbx_client_id', 'freepbx_client_secret'),
            'asterisk_ready' => self::isReady('asterisk_host', 'asterisk_username', 'asterisk_secret'),
            'wazo_ready'    => self::isReady('wazo_url', 'wazo_username', 'wazo_password'),
            'threecx_ready' => self::isReady('threecx_url', 'threecx_client_id', 'threecx_client_secret'),
            'yeastar_ready' => self::isReady('yeastar_url', 'yeastar_client_id', 'yeastar_client_secret'),
            'cucm_ready'    => self::isReady('cucm_url', 'cucm_username', 'cucm_password'),
            'config_urls'   => array_combine(
                array_map(IpbxSource::prefix(...), IpbxSource::ALL),
                array_map(static fn (string $source): string => Menu::configUrl(IpbxSource::prefix($source)), IpbxSource::ALL)
            ),
            'experimental'  => IpbxSource::EXPERIMENTAL,
            'line_sources'  => array_values(array_filter(LineSource::ALL, LineSource::isEnabled(...))),
        ];
        if ($token === '') {
            return $data;
        }
        // Aperçu d'un fichier déposé : relu depuis la session, rien n'est encore écrit.
        $stored = ImportUpload::get($token);
        if ($stored === null || !Session::haveAccessToEntity($stored['entities_id'])) {
            return ['expired' => true] + $data;
        }
        $lineSource = LineSource::of($stored['source']);
        if ($lineSource !== '') {
            return ['line_preview' => self::linePreview($token, $stored, $lineSource)] + $data;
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
