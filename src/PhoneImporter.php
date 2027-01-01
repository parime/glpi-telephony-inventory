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
use Item_Line;
use Line;
use NetworkPort;
use Phone;
use Session;
use User;

/**
 * Rapproche des postes lus dans une source des objets Téléphone de GLPI, puis les crée ou les met à
 * jour. Rapprochement : clé de la source déjà connue du plugin (« freepbx:1001 »), adresse MAC déjà
 * connue du plugin, adresse MAC d'un port réseau de téléphone, numéro de série, puis, pour un poste
 * sans adresse MAC ni numéro de série, la seule extension connue du plugin. plan() ne modifie
 * rien (aperçu) ; apply() refait le plan et l'écrit, si bien qu'un import relancé ne crée aucun
 * doublon.
 *
 * Une valeur inconnue de la source n'efface jamais celle de GLPI. Le nom d'un téléphone existant
 * n'est pas modifié (il a pu être renommé dans GLPI).
 */
final class PhoneImporter
{
    public const SOURCE_CSV = 'csv';
    public const SOURCE_FREEPBX = 'freepbx';
    public const SOURCE_ASTERISK = 'asterisk';
    public const SOURCE_WAZO = 'wazo';
    public const SOURCE_3CX = '3cx';
    public const SOURCE_YEASTAR = 'yeastar';
    public const SOURCE_CUCM = 'cucm';
    /** Actifs non gérés convertis (#49), écrits par UnmanagedConverter. */
    public const SOURCE_NETWORK = 'network';

    public const ACTION_CREATE = 'create';
    public const ACTION_UPDATE = 'update';
    public const ACTION_UNCHANGED = 'unchanged';
    public const ACTION_REFUSED = 'refused';
    /** Import planifié sans création : nouveau poste à confirmer par un import manuel. */
    public const ACTION_PENDING = 'pending';

    /** Refus : téléphone trouvé mais non modifiable, ou création interdite. */
    public const REFUSE_NO_UPDATE_RIGHT = 'no_update_right';
    public const REFUSE_NO_CREATE_RIGHT = 'no_create_right';
    /** Import planifié : téléphone d'une entité hors de celle de la source. */
    public const REFUSE_OTHER_ENTITY = 'other_entity';

    /** Détail du journal d'un import planifié. */
    public const LOG_CREATED = 'created';
    public const LOG_UPDATED = 'updated';
    public const LOG_PENDING = 'to_confirm';

    /** Seuls champs d'un téléphone existant que l'import planifié met à jour. */
    public const AUTOMATIC_FIELDS = ['ip', 'firmware', 'user_agent', 'last_registration'];

    /** Verrou de la base : deux imports n'écrivent jamais en même temps (pas de doublons). */
    public const LOCK = 'telephonyinventory_import';

    /** Avertissements : poste importé sans cette information. */
    public const WARN_USER_UNKNOWN = 'user_unknown';
    public const WARN_NO_LINE_RIGHT = 'no_line_right';

    /**
     * Postes écrits par transaction (#40). Sans transaction, chaque écriture de GLPI (téléphone, port
     * réseau, nom réseau, adresse IP, ligne, historique...) est validée seule : sur un serveur dont le
     * disque synchronise lentement, 12 postes prenaient plus de 30 secondes. Par lots, un import de
     * 5 000 lignes ne garde pas les tables verrouillées d'un bout à l'autre.
     */
    public const BATCH_SIZE = 50;

    /** @var array<string, int> utilisateur de GLPI par adresse e-mail ou identifiant */
    private array $users = [];

    /** @var array<string, int> identifiant d'intitulé par type et valeur (fabricant, modèle, lieu) */
    private array $dropdownIds = [];

    /** @var array<string, list<string>> noms d'intitulé par table et identifiant */
    private array $dropdownNames = [];

    /** @var list<array{0: int, 1: PhoneRecord}> postes inchangés, dont la fiche native est quand même vérifiée */
    private array $unchanged = [];

    /** @var array<string, int> ligne téléphonique par extension */
    private array $lines = [];

    /** Ce que l'import écrit, pour pouvoir l'annuler ; null pour un import planifié. */
    private ?ImportTrace $trace = null;

    /**
     * @param bool $automatic import planifié : sans session, l'entité vient de la source, et un
     *                        téléphone existant ne reçoit que les champs AUTOMATIC_FIELDS
     * @param bool $createNew crée les postes inconnus ; sinon ils sont listés « à confirmer »
     */
    public function __construct(
        private readonly int $entityId,
        private readonly bool $automatic = false,
        private readonly bool $createNew = true
    ) {
    }

    /**
     * @param list<PhoneRecord> $records
     * @return list<array{
     *     record: PhoneRecord, action: string, phones_id: int, reason: string,
     *     changes: array<string, array{0: string, 1: string}>, warnings: list<string>
     * }>
     */
    public function plan(array $records): array
    {
        return array_map(fn (PhoneRecord $record): array => $this->planOne($record), $records);
    }

    /**
     * Écrit le plan dans GLPI et le journal.
     *
     * @param list<PhoneRecord> $records
     * @param list<array{line: int, reason: string, value: string}> $rejected lignes refusées à la lecture
     * @return array{id: int, created: int, updated: int, unchanged: int, rejected: int, pending?: int, pending_hash?: string}
     * @throws ImportBusy un autre import écrit en ce moment
     */
    public function apply(array $records, string $source, string $filename, array $rejected = []): array
    {
        global $DB;

        if (!$DB->getLock(self::LOCK)) {
            throw new ImportBusy();
        }
        try {
            return $this->write($records, $source, $filename, $rejected);
        } finally {
            $DB->releaseLock(self::LOCK);
        }
    }

    /**
     * @param list<PhoneRecord> $records
     * @param list<array{line: int, reason: string, value: string}> $rejected
     * @return array{id: int, created: int, updated: int, unchanged: int, rejected: int, pending?: int, pending_hash?: string}
     */
    private function write(array $records, string $source, string $filename, array $rejected): array
    {
        $this->trace = $this->automatic ? null : new ImportTrace();
        $counts = ['created' => 0, 'updated' => 0, 'unchanged' => 0, 'rejected' => 0];
        // La ligne 0 porte une remarque sur la lecture (information non donnée), pas un poste refusé.
        $counts['rejected'] = count(array_filter($rejected, static fn (array $row): bool => $row['line'] > 0));
        $details = $rejected;
        $done = [];
        $plans = $this->plan($records);
        $pending = [];
        foreach ($plans as $plan) {
            if ($plan['action'] === self::ACTION_PENDING) {
                $pending[] = $plan['record']->key();
                $details[] = [
                    'line' => $plan['record']->line, 'reason' => self::LOG_PENDING,
                    'value' => $plan['record']->displayName(),
                ];
            }
        }
        sort($pending);
        foreach (array_chunk($plans, self::BATCH_SIZE) as $batch) {
            self::inTransaction(function () use ($batch, &$counts, &$details, &$done): void {
                foreach ($batch as $plan) {
                    $this->applyOne($plan, $counts, $details, $done);
                }
            });
        }
        // Refus et postes à confirmer d'abord : le journal ne garde que les premières lignes de détail.
        $logged = [self::LOG_CREATED, self::LOG_UPDATED];
        usort($details, static fn (array $a, array $b): int => [in_array($a['reason'], $logged, true), $a['line']]
            <=> [in_array($b['reason'], $logged, true), $b['line']]);
        $addresses = [];
        $importId = (int) self::inTransaction(function () use ($source, $filename, $counts, $details, $done, $pending, &$addresses): int {
            $importId = ImportJournal::record(
                $this->entityId,
                $source,
                $filename,
                $counts,
                $details,
                $this->automatic,
                count($pending)
            );
            foreach ($done as [$phonesId, $record]) {
                // Adresse avant et après l'import, pour la notification des adresses publiques (#56).
                $known = PhoneInventory::forPhone($phonesId);
                $this->trace?->savingRow($phonesId, $known);
                $old = $addresses[$phonesId][0] ?? (string) ($known['ip'] ?? '');
                $addresses[$phonesId] = [$old, (string) $record->ip];
                PhoneInventory::save($phonesId, $record, $source, $importId, $this->automatic);
            }
            $this->trace?->save($importId);
            ImportUndo::forgetOld();

            return $importId;
        });

        $this->syncNativeDetails([...$done, ...$this->unchanged], $addresses);
        NetworkAlert::afterImport($importId, $addresses);

        // Les postes à confirmer n'existent que pour un import planifié.
        return ['id' => $importId] + $counts + ($this->automatic ? [
            'pending'      => count($pending),
            'pending_hash' => $pending === [] ? '' : hash('sha256', implode('|', $pending)),
        ] : []);
    }

    /**
     * Adresse IP et firmware dans la fiche native des téléphones, si le réglage est coché (#92).
     *
     * @param list<array{0: int, 1: PhoneRecord}> $phones
     * @param array<int, array{0: string, 1: string}> $addresses adresse avant et après l'import
     */
    private function syncNativeDetails(array $phones, array $addresses): void
    {
        if ($phones === [] || !NativeDetails::isOn()) {
            return;
        }
        $native = new NativeDetails($this->automatic);
        foreach (array_chunk($phones, self::BATCH_SIZE) as $batch) {
            self::inTransaction(static function () use ($native, $batch, $addresses): void {
                foreach ($batch as [$phonesId, $record]) {
                    $native->sync($phonesId, $record, $addresses[$phonesId][0] ?? (string) $record->ip);
                }
            });
        }
    }

    /**
     * Exécute $write dans une transaction (un point de sauvegarde si une transaction est déjà ouverte),
     * annulée si une erreur survient. Rend ce que rend $write.
     */
    public static function inTransaction(callable $write): mixed
    {
        global $DB;

        $DB->beginTransaction();
        try {
            $result = $write();
        } catch (\Throwable $e) {
            $DB->rollBack();
            throw $e;
        }
        $DB->commit();

        return $result;
    }

    /**
     * Écrit un poste du plan et met à jour les compteurs, le détail et la liste des postes écrits.
     *
     * @param array{
     *     record: PhoneRecord, action: string, phones_id: int, reason: string,
     *     changes: array<string, array{0: string, 1: string}>, warnings: list<string>
     * } $plan
     * @param array{created: int, updated: int, unchanged: int, rejected: int} $counts
     * @param list<array{line: int, reason: string, value: string}> $details
     * @param list<array{0: int, 1: PhoneRecord}> $done
     */
    private function applyOne(array $plan, array &$counts, array &$details, array &$done): void
    {
        $record = $plan['record'];
        foreach ($plan['warnings'] as $warning) {
            $details[] = ['line' => $record->line, 'reason' => $warning, 'value' => $record->user];
        }
        switch ($plan['action']) {
            case self::ACTION_REFUSED:
                $counts['rejected']++;
                $details[] = [
                    'line' => $record->line, 'reason' => $plan['reason'], 'value' => $record->displayName(),
                ];
                break;
            case self::ACTION_CREATE:
                $phonesId = $this->create($record);
                if ($phonesId === 0) {
                    $counts['rejected']++;
                    $details[] = [
                        'line' => $record->line, 'reason' => self::REFUSE_NO_CREATE_RIGHT,
                        'value' => $record->displayName(),
                    ];
                    break;
                }
                $counts['created']++;
                $done[] = [$phonesId, $record];
                $this->trace?->created($phonesId);
                if ($this->automatic) {
                    $details[] = ['line' => $record->line, 'reason' => self::LOG_CREATED, 'value' => $record->displayName()];
                }
                break;
            case self::ACTION_UPDATE:
                // L'import planifié n'écrit que dans la table du plugin : ni fiche, ni port, ni ligne (sauf
                // adresse IP et firmware, si le réglage de NativeDetails est coché).
                if ($this->automatic) {
                    $details[] = ['line' => $record->line, 'reason' => self::LOG_UPDATED, 'value' => $record->displayName()];
                } else {
                    $this->trace?->updating($plan['phones_id']);
                    $this->update($plan['phones_id'], $record, $plan['changes']);
                }
                $counts['updated']++;
                $done[] = [$plan['phones_id'], $record];
                break;
            case self::ACTION_PENDING:
                break;
            default:
                $counts['unchanged']++;
                $this->unchanged[] = [$plan['phones_id'], $record];
        }
    }

    /**
     * @return array{
     *     record: PhoneRecord, action: string, phones_id: int, reason: string,
     *     changes: array<string, array{0: string, 1: string}>, warnings: list<string>
     * }
     */
    private function planOne(PhoneRecord $record): array
    {
        $warnings = [];
        $userId = $this->resolveUser($record->user);
        if ($record->user !== '' && $userId === 0) {
            $warnings[] = self::WARN_USER_UNKNOWN;
        }
        if (!$this->automatic && $record->extension !== '' && !Line::canCreate()) {
            $warnings[] = self::WARN_NO_LINE_RIGHT;
        }
        $plan = [
            'record' => $record, 'action' => self::ACTION_UNCHANGED, 'phones_id' => 0, 'reason' => '',
            'changes' => [], 'warnings' => $warnings,
        ];
        $phonesId = $this->findPhone($record);
        if ($phonesId === 0) {
            if (!$this->createNew) {
                return ['action' => self::ACTION_PENDING] + $plan;
            }
            if (!$this->automatic && (!Phone::canCreate() || !Session::haveAccessToEntity($this->entityId))) {
                return ['action' => self::ACTION_REFUSED, 'reason' => self::REFUSE_NO_CREATE_RIGHT] + $plan;
            }
            $changes = $this->diff([], [], $record, $userId);

            return ['action' => self::ACTION_CREATE, 'changes' => $changes] + $plan;
        }
        $phone = new Phone();
        $refused = $this->refusal($phone, $phonesId);
        if ($refused !== '') {
            return ['action' => self::ACTION_REFUSED, 'reason' => $refused, 'phones_id' => $phonesId] + $plan;
        }
        $changes = $this->diff($phone->fields, PhoneInventory::forPhone($phonesId) ?? [], $record, $userId);
        if ($this->automatic) {
            $changes = array_intersect_key($changes, array_flip(self::AUTOMATIC_FIELDS));
            $plan['warnings'] = [];
        }

        return [
            'action' => $changes === [] ? self::ACTION_UNCHANGED : self::ACTION_UPDATE,
            'phones_id' => $phonesId, 'changes' => $changes,
        ] + $plan;
    }

    /** Motif de refus de la mise à jour d'un téléphone existant, vide si elle est permise. */
    private function refusal(Phone $phone, int $phonesId): string
    {
        if (!$this->automatic) {
            return $phone->can($phonesId, UPDATE) ? '' : self::REFUSE_NO_UPDATE_RIGHT;
        }
        // Sans session : la source ne touche que les téléphones de son entité et de ses sous-entités.
        $entities = array_map('intval', getSonsOf('glpi_entities', $this->entityId));

        return $phone->getFromDB($phonesId) && in_array((int) $phone->fields['entities_id'], $entities, true)
            ? ''
            : self::REFUSE_OTHER_ENTITY;
    }

    /** Téléphone correspondant au poste (clé de source, MAC, numéro de série, extension), 0 sinon. */
    private function findPhone(PhoneRecord $record): int
    {
        global $DB;

        if ($record->sourceKey !== '') {
            $known = PhoneInventory::phoneForSourceKey($record->sourceKey);
            if ($known > 0 && (new Phone())->getFromDB($known)) {
                return $known;
            }
        }
        if ($record->mac !== null) {
            $known = PhoneInventory::phoneForMac($record->mac);
            if ($known > 0 && (new Phone())->getFromDB($known)) {
                return $known;
            }
            $ports = $DB->request([
                'SELECT' => ['items_id'],
                'FROM'   => NetworkPort::getTable(),
                'WHERE'  => ['itemtype' => Phone::class, 'mac' => $record->mac, 'is_deleted' => 0],
                'LIMIT'  => 1,
            ]);
            foreach ($ports as $row) {
                return (int) $row['items_id'];
            }
        }
        if ($record->serial !== '') {
            $phones = $DB->request([
                'SELECT' => ['id'],
                'FROM'   => Phone::getTable(),
                'WHERE'  => ['serial' => $record->serial, 'is_template' => 0],
                'ORDER'  => ['is_deleted ASC', 'id ASC'],
                'LIMIT'  => 1,
            ]);
            foreach ($phones as $row) {
                return (int) $row['id'];
            }
        }
        if ($record->mac === null && $record->serial === '' && $record->extension !== '') {
            $known = PhoneInventory::phoneForExtension($record->extension);
            if ($known > 0 && (new Phone())->getFromDB($known)) {
                return $known;
            }
        }
        if ($record->mac !== null && $record->matchExtension) {
            // Une autre adresse MAC déjà connue désigne un autre téléphone.
            $known = PhoneInventory::phoneForExtension($record->extension);
            if ($known > 0 && !$this->hasMac($known) && (new Phone())->getFromDB($known)) {
                return $known;
            }
        }

        return 0;
    }

    /** Adresse MAC déjà connue du téléphone, par un import ou par un port réseau. */
    private function hasMac(int $phonesId): bool
    {
        return (string) (PhoneInventory::forPhone($phonesId)['mac'] ?? '') !== ''
            || countElementsInTable(NetworkPort::getTable(), [
                'itemtype' => Phone::class, 'items_id' => $phonesId, 'is_deleted' => 0, 'mac' => ['<>', ''],
            ]) > 0;
    }

    /** Utilisateur de GLPI désigné par son adresse e-mail ou son identifiant, 0 sinon. */
    private function resolveUser(string $value): int
    {
        if ($value === '') {
            return 0;
        }
        if (!isset($this->users[$value])) {
            $user = new User();
            $found = str_contains($value, '@') ? $user->getFromDBbyEmail($value) : $user->getFromDBbyName($value);
            $this->users[$value] = $found && !$user->fields['is_deleted'] ? (int) $user->getID() : 0;
        }

        return $this->users[$value];
    }

    /**
     * Champs que l'import changerait : [ancienne valeur, nouvelle valeur], pour l'aperçu.
     *
     * @param array<string, mixed> $phone     champs du téléphone de GLPI (vide : création)
     * @param array<string, mixed> $inventory ligne du plugin pour ce téléphone (vide si aucune)
     * @return array<string, array{0: string, 1: string}>
     */
    private function diff(array $phone, array $inventory, PhoneRecord $record, int $userId): array
    {
        $changes = [];
        $creating = $phone === [];
        if ($creating) {
            $changes['name'] = ['', $record->displayName()];
        }
        if ($record->serial !== '' && trim((string) ($phone['serial'] ?? '')) === '') {
            $changes['serial'] = ['', $record->serial];
        }
        $dropdowns = [
            'manufacturer' => ['glpi_manufacturers', 'manufacturers_id', $record->manufacturer],
            'model'        => ['glpi_phonemodels', 'phonemodels_id', $record->model],
            'location'     => ['glpi_locations', 'locations_id', $record->location],
        ];
        foreach ($dropdowns as $field => [$table, $key, $wanted]) {
            $current = $this->dropdownNames($table, (int) ($phone[$key] ?? 0));
            // Un IPBX (clé de source) déduit fabricant et modèle du User-Agent : il complète une fiche
            // vide sans jamais contredire ce qu'un inventaire ou un fichier y a déjà mis.
            if ($record->sourceKey !== '' && $current !== []) {
                continue;
            }
            if ($wanted !== '' && !in_array(mb_strtolower($wanted), array_map('mb_strtolower', $current), true)) {
                $changes[$field] = [$current[0] ?? '', $wanted];
            }
        }
        if ($userId > 0 && $userId !== (int) ($phone['users_id'] ?? 0)) {
            $old = (int) ($phone['users_id'] ?? 0);
            $changes['user'] = [$old > 0 ? getUserName($old) : '', getUserName($userId)];
        }
        $plugin = [
            'mac'               => (string) $record->mac,
            'ip'                => (string) $record->ip,
            'firmware'          => $record->firmware,
            'user_agent'        => $record->userAgent,
            'extension'         => $record->extension,
            'last_registration' => (string) $record->lastRegistration,
        ];
        foreach ($plugin as $field => $wanted) {
            $current = (string) ($inventory[$field] ?? '');
            if ($wanted !== '' && $wanted !== $current) {
                $changes[$field] = [$current, $wanted];
            }
        }

        return $changes;
    }

    /**
     * Nom et nom complet d'une valeur d'intitulé (vide si aucune).
     *
     * @return list<string>
     */
    private function dropdownNames(string $table, int $id): array
    {
        global $DB;

        if ($id <= 0) {
            return [];
        }
        $key = $table . ':' . $id;
        if (!isset($this->dropdownNames[$key])) {
            $this->dropdownNames[$key] = [];
            $fields = $DB->fieldExists($table, 'completename') ? ['name', 'completename'] : ['name'];
            foreach ($DB->request(['SELECT' => $fields, 'FROM' => $table, 'WHERE' => ['id' => $id]]) as $row) {
                $this->dropdownNames[$key] = array_values(
                    array_unique(array_filter(array_map('strval', array_reverse($row))))
                );
            }
        }

        return $this->dropdownNames[$key];
    }

    private function create(PhoneRecord $record): int
    {
        $input = [
            'name'        => $record->displayName(),
            'serial'      => $record->serial,
            'entities_id' => $this->entityId,
        ] + $this->dropdownInput($record, ['manufacturer', 'model', 'location']);
        $userId = $this->resolveUser($record->user);
        if ($userId > 0) {
            $input['users_id'] = $userId;
        }
        $phonesId = (int) (new Phone())->add($input);
        if ($phonesId > 0) {
            $this->linkNetwork($phonesId, $record);
            $this->linkLine($phonesId, $record);
        }

        return $phonesId;
    }

    /** @param array<string, array{0: string, 1: string}> $changes */
    private function update(int $phonesId, PhoneRecord $record, array $changes): void
    {
        $fields = array_intersect(['manufacturer', 'model', 'location'], array_keys($changes));
        $input = $this->dropdownInput($record, $fields);
        if (isset($changes['serial'])) {
            $input['serial'] = $record->serial;
        }
        if (isset($changes['user'])) {
            $input['users_id'] = $this->resolveUser($record->user);
        }
        if ($input !== []) {
            (new Phone())->update(['id' => $phonesId] + $input);
        }
        $this->linkNetwork($phonesId, $record);
        $this->linkLine($phonesId, $record);
    }

    /**
     * Identifiants des intitulés (fabricant, modèle, lieu), créés dans GLPI au besoin.
     *
     * @param array<int, string> $fields
     * @return array<string, int>
     */
    private function dropdownInput(PhoneRecord $record, array $fields): array
    {
        $map = [
            'manufacturer' => ['Manufacturer', 'manufacturers_id', $record->manufacturer],
            'model'        => ['PhoneModel', 'phonemodels_id', $record->model],
            'location'     => ['Location', 'locations_id', $record->location],
        ];
        $input = [];
        foreach ($fields as $field) {
            [$itemtype, $key, $value] = $map[$field];
            if ($value === '') {
                continue;
            }
            // Une valeur déjà vue dans cet import n'est pas recherchée (ni passée aux règles) à nouveau.
            $cacheKey = $itemtype . ':' . mb_strtolower($value);
            $this->dropdownIds[$cacheKey] ??= (int) Dropdown::importExternal($itemtype, $value, $this->entityId);
            if ($this->dropdownIds[$cacheKey] > 0) {
                $input[$key] = $this->dropdownIds[$cacheKey];
            }
        }

        return $input;
    }

    /** Port réseau du téléphone avec son adresse MAC (et son adresse IP), s'il n'existe pas encore. */
    private function linkNetwork(int $phonesId, PhoneRecord $record): void
    {
        if ($record->mac === null) {
            return;
        }
        $existing = countElementsInTable(NetworkPort::getTable(), [
            'itemtype' => Phone::class, 'items_id' => $phonesId, 'mac' => $record->mac,
        ]);
        if ($existing > 0) {
            return;
        }
        $input = [
            'itemtype'           => Phone::class,
            'items_id'           => $phonesId,
            'entities_id'        => $this->entityId,
            'instantiation_type' => 'NetworkPortEthernet',
            'name'               => NativeDetails::PORT_NAME,
            'mac'                => $record->mac,
            'logical_number'     => 0,
        ];
        if ($record->ip !== null) {
            $input += [
                '_create_children'         => 1,
                'NetworkName_name'         => '',
                'NetworkName_fqdns_id'     => 0,
                'NetworkName__ipaddresses' => ['-1' => $record->ip],
            ];
        }
        $portId = (int) (new NetworkPort())->add($input);
        if ($portId > 0) {
            $this->trace?->port($portId);
        }
    }

    /** Ligne téléphonique (objet Ligne de GLPI) de l'extension, liée au téléphone. */
    private function linkLine(int $phonesId, PhoneRecord $record): void
    {
        global $DB;

        if ($record->extension === '' || (!$this->automatic && !Line::canCreate())) {
            return;
        }
        $lineId = $this->lines[$record->extension] ?? 0;
        if ($lineId === 0) {
            $lines = $DB->request([
                'SELECT' => ['id'],
                'FROM'   => Line::getTable(),
                'WHERE'  => ['name' => $record->extension, 'is_deleted' => 0, 'entities_id' => $this->entityId],
                'LIMIT'  => 1,
            ]);
            foreach ($lines as $row) {
                $lineId = (int) $row['id'];
            }
        }
        if ($lineId === 0) {
            $lineId = (int) (new Line())->add([
                'name'        => $record->extension,
                'caller_num'  => $record->extension,
                'entities_id' => $this->entityId,
            ]);
            if ($lineId > 0) {
                $this->trace?->line($lineId);
            }
        }
        $this->lines[$record->extension] = $lineId;
        $link = ['itemtype' => Phone::class, 'items_id' => $phonesId, 'lines_id' => $lineId];
        if ($lineId > 0 && countElementsInTable(Item_Line::getTable(), $link) === 0) {
            $linkId = (int) (new Item_Line())->add($link);
            if ($linkId > 0) {
                $this->trace?->link($linkId);
            }
        }
    }
}
