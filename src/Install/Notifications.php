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

namespace GlpiPlugin\Telephonyinventory\Install;

use GlpiPlugin\Telephonyinventory\Import;
use GlpiPlugin\Telephonyinventory\NetworkAlert;
use GlpiPlugin\Telephonyinventory\ScheduledImport;
use Notification;
use Notification_NotificationTemplate;
use NotificationTarget;
use NotificationTemplate;
use NotificationTemplateTranslation;

/**
 * Notifications de l'import planifié (#50) et des adresses publiques (#56) et leurs gabarits, créés une seule fois (les réglages faits
 * ensuite dans GLPI sont conservés) et retirés à la désinstallation. Rien n'est envoyé tant que la
 * case de notification correspondante n'est pas cochée dans la page du plugin.
 */
final class Notifications
{
    public static function install(): void
    {
        // Import planifié (#50) : créées tant qu'aucune des deux n'existe.
        $scheduled = [ScheduledImport::EVENT_FAILED, ScheduledImport::EVENT_TO_CONFIRM];
        if (countElementsInTable(Notification::getTable(), ['itemtype' => Import::class, 'event' => $scheduled]) === 0) {
            self::create(
                __('Scheduled IPBX import', 'telephonyinventory'),
                "##lang.telephony.source##: ##telephony.source##\n"
                . "##lang.telephony.date##: ##telephony.date##\n"
                . "##IFtelephony.error####lang.telephony.error##: ##telephony.error##\n##ENDIFtelephony.error##"
                . "##lang.telephony.pending##: ##telephony.pending##\n"
                . "##lang.telephony.url##: ##telephony.url##\n",
                [
                    ScheduledImport::EVENT_FAILED     => __('Scheduled IPBX import failed', 'telephonyinventory'),
                    ScheduledImport::EVENT_TO_CONFIRM => __('Phones to confirm after a scheduled import', 'telephonyinventory'),
                ]
            );
        }
        // Adresses publiques (#56) : ajoutée aussi aux installations existantes.
        if (countElementsInTable(Notification::getTable(), ['itemtype' => Import::class, 'event' => NetworkAlert::EVENT]) === 0) {
            self::create(
                __('Phones registered from a public address', 'telephonyinventory'),
                "##lang.telephony.source##: ##telephony.source##\n"
                . "##lang.telephony.date##: ##telephony.date##\n"
                . "##lang.telephony.phones##:\n##telephony.phones##\n"
                . "##lang.telephony.url##: ##telephony.url##\n",
                [NetworkAlert::EVENT => __('Phones registered from a public address', 'telephonyinventory')]
            );
        }
    }

    /** @param array<string, string> $events événement => nom de la notification */
    private static function create(string $template, string $content, array $events): void
    {
        $templateId = (int) (new NotificationTemplate())->add(['name' => $template, 'itemtype' => Import::class]);
        (new NotificationTemplateTranslation())->add([
            'notificationtemplates_id' => $templateId,
            'language'                 => '',
            'subject'                  => '##telephony.action## - ##telephony.source##',
            'content_text'             => $content,
            'content_html'             => '',
        ]);
        foreach ($events as $event => $name) {
            $notificationId = (int) (new Notification())->add([
                'name' => $name, 'itemtype' => Import::class, 'event' => $event,
                'entities_id' => 0, 'is_recursive' => 1, 'is_active' => 1,
            ]);
            (new Notification_NotificationTemplate())->add([
                'notifications_id' => $notificationId, 'notificationtemplates_id' => $templateId,
                'mode' => Notification_NotificationTemplate::MODE_MAIL,
            ]);
            (new NotificationTarget())->add([
                'notifications_id' => $notificationId, 'type' => Notification::USER_TYPE,
                'items_id' => Notification::GLOBAL_ADMINISTRATOR,
            ]);
        }
    }

    public static function uninstall(): void
    {
        global $DB;

        foreach ([Notification::class, NotificationTemplate::class] as $class) {
            $item = new $class();
            foreach ($DB->request(['SELECT' => 'id', 'FROM' => $class::getTable(), 'WHERE' => ['itemtype' => Import::class]]) as $row) {
                $item->delete(['id' => $row['id']], true);
            }
        }
        $DB->delete('glpi_queuednotifications', ['itemtype' => Import::class]);
    }
}
