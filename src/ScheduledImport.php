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

use CronTask;
use Glpi\Error\ErrorHandler;
use NotificationEvent;
use Session;

/**
 * Import planifié (#50) : une action automatique GLPI par source, désactivée par défaut, qui lit
 * l'IPBX et applique le résultat sans aperçu avec des règles prudentes (voir PhoneImporter). La
 * tâche n'a pas de session utilisateur : l'entité vient du réglage de la source. L'activation et la
 * fréquence sont celles de l'action automatique elle-même ; le reste est dans les réglages du plugin.
 *
 * Une lecture en échec n'écrit aucun téléphone, et le statut « absent » des postes de la source reste
 * calculé à la date du premier échec : une panne de connexion ne rend pas tout le parc absent.
 */
final class ScheduledImport
{
    /** @var array<string, string> source => nom de l'action automatique */
    public const TASKS = [
        PhoneImporter::SOURCE_FREEPBX  => 'importFreepbx',
        PhoneImporter::SOURCE_ASTERISK => 'importAsterisk',
        PhoneImporter::SOURCE_WAZO     => 'importWazo',
        PhoneImporter::SOURCE_3CX      => 'importThreecx',
        PhoneImporter::SOURCE_YEASTAR  => 'importYeastar',
        PhoneImporter::SOURCE_CUCM     => 'importCucm',
    ];

    public const DEFAULT_HOURS = 24;
    public const MAX_HOURS = 168;

    public const STATUS_DONE = 'done';
    public const STATUS_FAILED = 'failed';
    public const STATUS_BUSY = 'busy';

    /** Erreur inattendue pendant l'import (détail dans les journaux PHP de GLPI). */
    public const ERROR_INTERNAL = 'internal';

    public const EVENT_FAILED = 'import_failed';
    public const EVENT_TO_CONFIRM = 'to_confirm';

    /** Actions automatiques créées désactivées ; une mise à jour ne change pas les existantes. */
    public static function register(): void
    {
        foreach (self::TASKS as $name) {
            CronTask::register(Import::class, $name, self::DEFAULT_HOURS * HOUR_TIMESTAMP, [
                'state' => CronTask::STATE_DISABLE,
            ]);
        }
    }

    public static function task(string $source): ?CronTask
    {
        $task = new CronTask();

        return $task->getFromDBbyName(Import::class, self::TASKS[$source]) ? $task : null;
    }

    public static function isEnabled(string $source): bool
    {
        $task = self::task($source);

        return $task !== null && (int) $task->fields['state'] !== CronTask::STATE_DISABLE;
    }

    /** Fréquence saisie, bornée entre 1 heure et une semaine ; 24 heures par défaut. */
    public static function hours(mixed $value): int
    {
        return is_numeric($value) ? max(1, min(self::MAX_HOURS, (int) $value)) : self::DEFAULT_HOURS;
    }

    /**
     * Activation et fréquence de chaque source, depuis le formulaire de la page du plugin (champs
     * « <source>_auto » et « <source>_auto_hours » ; une source absente du formulaire ne change pas).
     *
     * @param array<string, mixed> $input
     */
    public static function saveSettings(array $input): void
    {
        foreach (array_keys(self::TASKS) as $source) {
            $prefix = IpbxSource::prefix($source);
            $task = self::task($source);
            if ($task === null || !isset($input[$prefix . '_auto'])) {
                continue;
            }
            $enabled = !empty($input[$prefix . '_auto']);
            $values = ['id' => $task->getID()];
            if (isset($input[$prefix . '_auto_hours'])) {
                $values['frequency'] = self::hours($input[$prefix . '_auto_hours']) * HOUR_TIMESTAMP;
            }
            if (!$enabled) {
                $values['state'] = CronTask::STATE_DISABLE;
                Config::setState($source, ['failing_since' => '', 'pending_hash' => '']);
            } elseif ((int) $task->fields['state'] === CronTask::STATE_DISABLE) {
                $values['state'] = CronTask::STATE_WAITING;
            }
            $task->update($values);
        }
    }

    /**
     * État de chaque source pour la page de configuration.
     *
     * @return array<string, array{enabled: bool, hours: int, last_run: string, task_url: string}>
     */
    public static function forDisplay(): array
    {
        $display = [];
        foreach (array_keys(self::TASKS) as $source) {
            $task = self::task($source);
            $display[IpbxSource::prefix($source)] = [
                'enabled'  => self::isEnabled($source),
                'hours'    => $task === null
                    ? self::DEFAULT_HOURS
                    : max(1, intdiv((int) $task->fields['frequency'], HOUR_TIMESTAMP)),
                'last_run' => (string) ($task->fields['lastrun'] ?? ''),
                'task_url' => $task === null ? '' : CronTask::getFormURLWithID($task->getID()),
            ];
        }

        return $display;
    }

    /**
     * Lit la source et applique le résultat. Une source en échec est inscrite au journal et ne
     * modifie aucun téléphone ; les autres sources ont leur propre action automatique.
     *
     * @return array{status: string, error: string, created: int, updated: int, pending: int, rejected: int}
     */
    public static function run(
        string $source,
        AmiClient|FreePbxClient|RestClient|null $client = null
    ): array {
        $values = Config::load();
        $prefix = IpbxSource::prefix($source);
        $entityId = (int) $values[$prefix . '_auto_entity'];
        $none = ['status' => self::STATUS_FAILED, 'error' => '', 'created' => 0, 'updated' => 0, 'pending' => 0, 'rejected' => 0];
        $filename = IpbxSource::name($source);
        try {
            $client ??= IpbxSource::client($source);
            $filename = trim($filename . ' ' . $client->host());
            $stored = IpbxSource::read($source, $client);
            $read = ImportUpload::records($stored);
            if ($read['error'] !== null) {
                return self::fail($source, $entityId, $filename, $read['error']) + $none;
            }
            $result = (new PhoneImporter($entityId, true, $values[$prefix . '_auto_create'] === '1'))
                ->apply($read['records'], $source, $filename, $read['rejected']);
        } catch (IpbxError $e) {
            return self::fail($source, $entityId, $filename, $e->reason) + $none;
        } catch (ImportBusy) {
            return ['status' => self::STATUS_BUSY] + $none;
        } catch (\Throwable $e) {
            ErrorHandler::logCaughtException($e);

            return self::fail($source, $entityId, $filename, self::ERROR_INTERNAL) + $none;
        }
        self::succeeded($source);
        // Notification des postes à confirmer quand leur liste change, pas à chaque passage.
        $hash = $result['pending'] > 0 ? $result['pending_hash'] : '';
        if ($hash !== $values[$prefix . '_auto_pending_hash']) {
            Config::setState($source, ['pending_hash' => $hash]);
            if ($hash !== '') {
                self::notify($source, self::EVENT_TO_CONFIRM, $result['id']);
            }
        }

        return [
            'status' => self::STATUS_DONE, 'error' => '', 'created' => $result['created'],
            'updated' => $result['updated'], 'pending' => $result['pending'], 'rejected' => $result['rejected'],
        ];
    }

    /** Lecture réussie de la source (planifiée ou confirmée à la main) : l'échec est oublié. */
    public static function succeeded(string $source): void
    {
        if (isset(self::TASKS[$source]) && Config::load()[IpbxSource::prefix($source) . '_auto_failing_since'] !== '') {
            Config::setState($source, ['failing_since' => '']);
        }
    }

    /**
     * Date à laquelle la présence des postes de cette source se calcule : maintenant, ou la date du
     * premier échec tant que l'import planifié de la source échoue.
     */
    public static function referenceTime(string $source): string
    {
        return self::failingSince()[$source] ?? (string) Session::getCurrentTime();
    }

    /** @return array<string, string> source en échec (import planifié actif) => date du premier échec */
    public static function failingSince(): array
    {
        $values = Config::load();
        $failing = [];
        foreach (array_keys(self::TASKS) as $source) {
            $since = $values[IpbxSource::prefix($source) . '_auto_failing_since'];
            if ($since !== '' && self::isEnabled($source)) {
                $failing[$source] = $since;
            }
        }

        return $failing;
    }

    /** @return array{error: string} */
    private static function fail(string $source, int $entityId, string $filename, string $error): array
    {
        $importId = ImportJournal::record(
            $entityId,
            $source,
            $filename,
            ['created' => 0, 'updated' => 0, 'unchanged' => 0, 'rejected' => 0],
            [],
            true,
            0,
            $error
        );
        // Notification au premier échec seulement, pas à chaque passage de la panne.
        if (Config::load()[IpbxSource::prefix($source) . '_auto_failing_since'] === '') {
            Config::setState($source, ['failing_since' => (string) Session::getCurrentTime()]);
            self::notify($source, self::EVENT_FAILED, $importId);
        }

        return ['error' => $error];
    }

    private static function notify(string $source, string $event, int $importId): void
    {
        if (Config::load()[IpbxSource::prefix($source) . '_auto_notify'] !== '1') {
            return;
        }
        $import = new Import();
        if ($import->getFromDB($importId)) {
            NotificationEvent::raiseEvent($event, $import);
        }
    }
}
