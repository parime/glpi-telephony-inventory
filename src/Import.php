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

use CommonDBTM;
use CronTask;

/**
 * Ligne du journal des imports, vue par le cœur : objet des notifications et classe des actions
 * automatiques d'import planifié (#50). L'écriture du journal reste dans ImportJournal.
 */
class Import extends CommonDBTM
{
    public static function getTypeName($nb = 0)
    {
        return __('IPBX import', 'telephonyinventory');
    }

    /** @return array{description: string}|array{} */
    public static function cronInfo(string $name): array
    {
        $source = array_search($name, ScheduledImport::TASKS, true);
        if ($source === false) {
            return [];
        }

        return ['description' => sprintf(
            __('Scheduled import of the phones from %s', 'telephonyinventory'),
            IpbxSource::name($source)
        )];
    }

    public static function cronImportFreepbx(CronTask $task): int
    {
        return self::cron(PhoneImporter::SOURCE_FREEPBX, $task);
    }

    public static function cronImportAsterisk(CronTask $task): int
    {
        return self::cron(PhoneImporter::SOURCE_ASTERISK, $task);
    }

    public static function cronImportWazo(CronTask $task): int
    {
        return self::cron(PhoneImporter::SOURCE_WAZO, $task);
    }

    public static function cronImportThreecx(CronTask $task): int
    {
        return self::cron(PhoneImporter::SOURCE_3CX, $task);
    }

    public static function cronImportYeastar(CronTask $task): int
    {
        return self::cron(PhoneImporter::SOURCE_YEASTAR, $task);
    }

    public static function cronImportCucm(CronTask $task): int
    {
        return self::cron(PhoneImporter::SOURCE_CUCM, $task);
    }

    /** Journal de l'action automatique : des nombres et un code d'erreur, jamais de secret. */
    private static function cron(string $source, CronTask $task): int
    {
        return self::report($task, ScheduledImport::run($source));
    }

    /**
     * Inscrit le résultat d'un passage dans le journal de l'action automatique ; 1 si des postes ont
     * été créés ou mis à jour, 0 sinon.
     *
     * @param array{status: string, error: string, created: int, updated: int, pending: int, rejected: int} $result
     */
    public static function report(CronTask $task, array $result): int
    {
        $task->addVolume($result['created'] + $result['updated']);
        $task->log(match ($result['status']) {
            ScheduledImport::STATUS_BUSY   => 'skipped: another import is running',
            ScheduledImport::STATUS_FAILED => 'failed: ' . $result['error'],
            default                        => sprintf(
                'created %d, updated %d, to confirm %d, refused %d',
                $result['created'],
                $result['updated'],
                $result['pending'],
                $result['rejected']
            ),
        });

        return $result['status'] === ScheduledImport::STATUS_DONE && $result['created'] + $result['updated'] > 0 ? 1 : 0;
    }
}
