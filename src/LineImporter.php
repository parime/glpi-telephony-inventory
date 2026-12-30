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

use GlpiPlugin\Telephonyinventory\Install\Installer;
use Line;
use LineOperator;
use LineType;
use Phone;
use Session;
use User;

/**
 * Crée ou met à jour les lignes de GLPI des trunks et des numéros publics lus dans un IPBX (#55).
 * Mêmes principes que PhoneImporter : plan() ne modifie rien (aperçu), apply() refait le plan et l'écrit,
 * un import relancé ne crée aucun doublon.
 *
 * Rapprochement : clé de la source, puis la seule ligne de l'entité qui a ce numéro (ou le nom du trunk).
 * De la fiche d'une ligne existante, l'import n'écrit que l'opérateur et l'utilisateur, s'ils sont vides
 * ou s'ils ont encore la valeur du dernier import : une saisie manuelle est toujours gardée. Un numéro
 * que la source ne donne plus est signalé, jamais supprimé.
 */
final class LineImporter
{
    public const REFUSE_NO_UPDATE_RIGHT = 'line_no_update_right';
    public const REFUSE_NO_CREATE_RIGHT = 'line_no_create_right';
    public const REFUSE_IN_BIN = 'line_in_bin';
    public const REFUSE_SEVERAL = 'line_several';
    public const REFUSE_OTHER_SOURCE = 'line_other_source';

    /** La source ne donne plus cette ligne. */
    public const ACTION_GONE = 'gone';
    public const LOG_GONE = 'line_gone';

    /** Champs de la fiche gérés par l'import => dernière valeur écrite, dans la table du plugin. */
    private const MANAGED = ['lineoperators_id' => 'written_operators_id', 'users_id' => 'written_users_id'];

    /** @var array<int, string>|null opérateurs de ligne visibles depuis l'entité */
    private ?array $operators = null;

    /** @var array<string, int> opérateur de chaque trunk, par clé de source */
    private array $trunkOperators = [];

    public function __construct(private readonly int $entityId)
    {
    }

    /**
     * @param list<LineRecord> $records
     * @return list<array{
     *     record: LineRecord, action: string, lines_id: int, reason: string,
     *     changes: array<string, array{0: string, 1: string}>, input: array<string, int>
     * }>
     */
    public function plan(array $records): array
    {
        // Trunks d'abord : un numéro reprend l'opérateur de son trunk.
        usort($records, static fn (LineRecord $a, LineRecord $b): int => [$a->kind === LineRecord::DID, $a->line]
            <=> [$b->kind === LineRecord::DID, $b->line]);

        return array_map($this->planOne(...), $records);
    }

    /**
     * Lignes connues que la source ne donne plus, parmi celles que la personne peut modifier.
     *
     * @param list<LineRecord> $records
     * @return list<array{lines_id: int, name: string}>
     */
    public function gone(array $records, string $source): array
    {
        $read = array_flip(array_map(static fn (LineRecord $record): string => $record->key, $records));
        $gone = [];
        $line = new Line();
        foreach (LineInventory::forSource($source) as $row) {
            $linesId = (int) $row['lines_id'];
            if (
                !isset($read[$row['source_key']]) && (int) $row['is_gone'] === 0
                && $linesId > 0 && $line->can($linesId, UPDATE)
            ) {
                $gone[] = ['lines_id' => $linesId, 'name' => (string) $line->fields['name']];
            }
        }

        return $gone;
    }

    /**
     * Écrit le plan dans GLPI et le journal.
     *
     * @param list<LineRecord> $records
     * @param list<array{line: int, reason: string, value: string}> $rejected lignes refusées à la lecture
     * @return array{id: int, created: int, updated: int, unchanged: int, rejected: int, gone: int}
     * @throws ImportBusy un autre import écrit en ce moment
     */
    public function apply(array $records, string $source, string $filename, array $rejected = []): array
    {
        global $DB;

        if (!$DB->getLock(PhoneImporter::LOCK)) {
            throw new ImportBusy();
        }
        try {
            return PhoneImporter::inTransaction(fn (): array => $this->write($records, $source, $filename, $rejected));
        } finally {
            $DB->releaseLock(PhoneImporter::LOCK);
        }
    }

    /**
     * @param list<LineRecord> $records
     * @param list<array{line: int, reason: string, value: string}> $rejected
     * @return array{id: int, created: int, updated: int, unchanged: int, rejected: int, gone: int}
     */
    private function write(array $records, string $source, string $filename, array $rejected): array
    {
        $counts = ['created' => 0, 'updated' => 0, 'unchanged' => 0, 'rejected' => count($rejected)];
        $details = $rejected;
        $done = [];
        $gone = $this->gone($records, $source);
        foreach ($this->plan($records) as $plan) {
            $record = $plan['record'];
            $linesId = $plan['lines_id'];
            $reason = $plan['reason'];
            if ($plan['action'] === PhoneImporter::ACTION_CREATE) {
                $linesId = $this->create($record, $plan['input']);
                $reason = $linesId === 0 ? self::REFUSE_NO_CREATE_RIGHT : '';
            }
            if ($reason !== '') {
                $counts['rejected']++;
                $details[] = ['line' => $record->line, 'reason' => $reason, 'value' => $record->name];
                continue;
            }
            if ($plan['action'] === PhoneImporter::ACTION_UPDATE) {
                $this->update($linesId, $record, $plan['input']);
            }
            $counts[match ($plan['action']) {
                PhoneImporter::ACTION_CREATE => 'created',
                PhoneImporter::ACTION_UPDATE => 'updated',
                default                      => 'unchanged',
            }]++;
            $done[] = [$linesId, $record, $plan['input']];
        }
        foreach ($gone as $line) {
            $details[] = ['line' => 0, 'reason' => self::LOG_GONE, 'value' => $line['name']];
        }
        $importId = ImportJournal::record($this->entityId, LineSource::PREFIX . $source, $filename, $counts, $details);
        foreach ($done as [$linesId, $record, $input]) {
            $written = [];
            foreach (array_intersect_key(self::MANAGED, $input) as $field => $column) {
                $written[$column] = $input[$field];
            }
            LineInventory::save($linesId, $record, $source, $importId, $written);
        }
        foreach ($gone as $line) {
            LineInventory::markGone($line['lines_id'], $importId);
        }

        return ['id' => $importId] + $counts + ['gone' => count($gone)];
    }

    /**
     * @return array{
     *     record: LineRecord, action: string, lines_id: int, reason: string,
     *     changes: array<string, array{0: string, 1: string}>, input: array<string, int>
     * }
     */
    private function planOne(LineRecord $record): array
    {
        $plan = [
            'record' => $record, 'action' => PhoneImporter::ACTION_REFUSED, 'lines_id' => 0, 'reason' => '',
            'changes' => [], 'input' => [],
        ];
        $row = LineInventory::forKey($record->key);
        $linesId = (int) ($row['lines_id'] ?? 0);
        if ($row === null) {
            $candidates = $this->candidates($record);
            if (count($candidates) > 1) {
                return ['reason' => self::REFUSE_SEVERAL] + $plan;
            }
            $linesId = $candidates[0] ?? 0;
            $row = $linesId > 0 ? LineInventory::forLine($linesId) : null;
            // Ligne d'une autre source : reprise seulement si cette source ne la donne plus.
            if ($row !== null && (int) $row['is_gone'] === 0) {
                return ['reason' => self::REFUSE_OTHER_SOURCE, 'lines_id' => $linesId] + $plan;
            }
        }
        $line = new Line();
        if ($linesId === 0) {
            if (!Line::canCreate() || !Session::haveAccessToEntity($this->entityId)) {
                return ['reason' => self::REFUSE_NO_CREATE_RIGHT] + $plan;
            }
            $action = PhoneImporter::ACTION_CREATE;
        } else {
            $plan['lines_id'] = $linesId;
            if (!$line->can($linesId, UPDATE)) {
                return ['reason' => self::REFUSE_NO_UPDATE_RIGHT] + $plan;
            }
            if ((int) $line->fields['is_deleted'] === 1) {
                return ['reason' => self::REFUSE_IN_BIN] + $plan;
            }
            $action = PhoneImporter::ACTION_UPDATE;
        }
        $input = $this->managedInput($line->fields, $row, $record);
        if ($record->kind === LineRecord::TRUNK) {
            $this->trunkOperators[$record->key] = $input['lineoperators_id'] ?? (int) ($line->fields['lineoperators_id'] ?? 0);
        }
        $changes = $this->diff($line->fields, $row, $record, $input);

        return [
            'action'  => $changes === [] ? PhoneImporter::ACTION_UNCHANGED : $action,
            'changes' => $changes,
            'input'   => $input,
        ] + $plan;
    }

    /**
     * Lignes de l'entité qui ont déjà ce numéro (ou, pour un trunk, ce nom et le type du plugin), avant
     * tout import. Un numéro court qui est aussi l'extension d'un poste n'est jamais rapproché de la ligne
     * de ce poste.
     *
     * @return list<int>
     */
    private function candidates(LineRecord $record): array
    {
        global $DB;

        if ($record->kind === LineRecord::TRUNK) {
            $type = self::typeId($record->kind);
            if ($type === 0) {
                return [];
            }
            $where = ['name' => $record->name, 'linetypes_id' => $type];
        } else {
            if (countElementsInTable(Installer::PHONES, ['extension' => $record->name]) > 0) {
                return [];
            }
            $where = ['OR' => ['name' => $record->name, 'caller_num' => $record->name]];
        }
        $ids = [];
        $lines = $DB->request([
            'SELECT' => ['id'],
            'FROM'   => Line::getTable(),
            'WHERE'  => ['entities_id' => $this->entityId, 'is_deleted' => 0] + $where,
            'ORDER'  => 'id',
            'LIMIT'  => 2,
        ]);
        foreach ($lines as $row) {
            $ids[] = (int) $row['id'];
        }

        return $ids;
    }

    /**
     * Opérateur et utilisateur à écrire dans la fiche : seulement si le champ est vide sans l'avoir été
     * par une personne, ou s'il a encore la valeur du dernier import.
     *
     * @param array<string, mixed> $line
     * @param array<string, mixed>|null $row
     * @return array<string, int>
     */
    private function managedInput(array $line, ?array $row, LineRecord $record): array
    {
        $wanted = ['lineoperators_id' => $this->operator($record), 'users_id' => $this->user($record)];
        $moved = $row !== null
            && [$row['dest_type'], $row['dest_number'], $row['dest_name']] !== [$record->destType, $record->destNumber, $record->destName];
        $input = [];
        foreach ($wanted as $field => $value) {
            $current = (int) ($line[$field] ?? 0);
            if ($value === $current || $current !== (int) ($row[self::MANAGED[$field]] ?? 0)) {
                continue;
            }
            // Destination changée pour une autre sans utilisateur : celui de l'import précédent est retiré.
            if ($value > 0 || ($field === 'users_id' && $moved)) {
                $input[$field] = $value;
            }
        }

        return $input;
    }

    /**
     * Opérateur de ligne : celui du trunk du numéro ; pour un trunk, le seul opérateur de GLPI dont le nom
     * figure dans le nom ou l'hôte du trunk. Aucun opérateur n'est créé : GLPI exige des codes MCC et MNC
     * uniques, que les IPBX ne donnent pas.
     */
    private function operator(LineRecord $record): int
    {
        global $DB;

        if ($record->kind === LineRecord::DID) {
            return $record->trunkKey === '' ? 0 : ($this->trunkOperators[$record->trunkKey] ?? 0);
        }
        if ($this->operators === null) {
            $this->operators = [];
            $iterator = $DB->request([
                'SELECT' => ['id', 'name'],
                'FROM'   => LineOperator::getTable(),
                'WHERE'  => getEntitiesRestrictCriteria(LineOperator::getTable(), '', $this->entityId, true),
            ]);
            foreach ($iterator as $row) {
                $this->operators[(int) $row['id']] = trim((string) $row['name']);
            }
        }
        $found = array_filter($this->operators, static fn (string $name): bool => mb_strlen($name) >= 2
            && preg_match('/(?<![\p{L}\p{N}])' . preg_quote($name, '/') . '(?![\p{L}\p{N}])/iu', $record->name . ' ' . $record->host) === 1);

        return count($found) === 1 ? (int) array_key_first($found) : 0;
    }

    /** Utilisateur de GLPI de la destination : par son adresse e-mail, sinon celui du poste de l'extension. */
    private function user(LineRecord $record): int
    {
        if ($record->destUser !== '') {
            $user = new User();
            if ($user->getFromDBbyEmail($record->destUser) && !$user->fields['is_deleted']) {
                return (int) $user->getID();
            }
        }
        if ($record->destType !== LineRecord::TO_EXTENSION || $record->destNumber === '') {
            return 0;
        }
        $phonesId = PhoneInventory::phoneForExtension($record->destNumber);
        $phone = new Phone();

        return $phonesId > 0 && $phone->can($phonesId, READ) ? (int) $phone->fields['users_id'] : 0;
    }

    /**
     * Ce que l'import changerait : [ancienne valeur, nouvelle valeur], pour l'aperçu.
     *
     * @param array<string, mixed> $line
     * @param array<string, mixed>|null $row
     * @param array<string, int> $input
     * @return array<string, array{0: string, 1: string}>
     */
    private function diff(array $line, ?array $row, LineRecord $record, array $input): array
    {
        $changes = $line === [] ? ['name' => ['', $record->name]] : [];
        if (isset($input['lineoperators_id'])) {
            $changes['operator'] = [
                self::operatorName((int) ($line['lineoperators_id'] ?? 0)), self::operatorName($input['lineoperators_id']),
            ];
        }
        if (isset($input['users_id'])) {
            $old = (int) ($line['users_id'] ?? 0);
            $changes['user'] = [
                $old > 0 ? getUserName($old) : '', $input['users_id'] > 0 ? getUserName($input['users_id']) : '',
            ];
        }
        $known = $row === null ? null : self::known($row);
        foreach (self::known(LineInventory::values($record)) as $field => $value) {
            if ($value !== ($known[$field] ?? '')) {
                $changes[$field] = [$known[$field] ?? '', $value];
            }
        }
        if ($row === null && $line !== [] && $changes === []) {
            // Ligne saisie à la main, suivie désormais : la première prise en compte est annoncée.
            $changes['source'] = ['', $record->key];
        }
        if ((int) ($row['is_gone'] ?? 0) === 1) {
            $changes['source'] = ['', $record->key];
        }

        return $changes;
    }

    /**
     * Valeurs de la table du plugin, comparables et affichables.
     *
     * @param array<string, mixed> $values
     * @return array<string, string>
     */
    private static function known(array $values): array
    {
        return [
            'host'         => (string) $values['host'],
            'channels'     => (int) $values['channels'] > 0 ? (string) $values['channels'] : '',
            'registration' => (string) (Labels::registrations()[$values['registration']] ?? ''),
            'destination'  => $values['kind'] === LineRecord::DID ? Labels::destination($values) : '',
        ];
    }

    private static function operatorName(int $id): string
    {
        return $id > 0 ? (string) \Dropdown::getDropdownName(LineOperator::getTable(), $id) : '';
    }

    /** @param array<string, int> $managed */
    private function create(LineRecord $record, array $managed): int
    {
        $input = $managed + [
            'name'         => $record->name,
            'caller_num'   => $record->kind === LineRecord::DID ? $record->name : '',
            'linetypes_id' => self::typeId($record->kind, true),
            'entities_id'  => $this->entityId,
        ];
        $line = new Line();
        if (!$line->can(-1, CREATE, $input)) {
            return 0;
        }

        return (int) $line->add($input);
    }

    /** @param array<string, int> $input */
    private function update(int $linesId, LineRecord $record, array $input): void
    {
        $line = new Line();
        if (!$line->getFromDB($linesId)) {
            return;
        }
        // Première prise en compte d'une ligne saisie à la main : son type, s'il est vide.
        if (LineInventory::forLine($linesId) === null && (int) $line->fields['linetypes_id'] === 0) {
            $input['linetypes_id'] = self::typeId($record->kind, true);
        }
        if ($input !== []) {
            $line->update(['id' => $linesId] + $input);
        }
    }

    /**
     * Type de ligne du plugin (« Numéro public (SDA) », « Trunk SIP »). Son identifiant est gardé dans les
     * réglages : il peut être renommé dans GLPI. Créé au premier import seulement ; 0 s'il manque.
     */
    public static function typeId(string $kind, bool $create = false): int
    {
        $id = (int) Config::load()['linetype_' . $kind];
        if ($id > 0 && countElementsInTable(LineType::getTable(), ['id' => $id]) > 0) {
            return $id;
        }
        if (!$create) {
            return 0;
        }
        $input = ['name' => Labels::lineKinds()[$kind]];
        $id = max(0, (int) (new LineType())->import($input));
        Config::setLineType($kind, $id);

        return $id;
    }
}
