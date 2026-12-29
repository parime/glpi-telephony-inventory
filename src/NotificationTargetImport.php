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

use NotificationTarget;

/**
 * Notifications de l'import planifié (#50) : source en échec, ou nouveaux postes à confirmer ; et postes
 * apparus depuis une adresse publique (#56). Les destinataires (administrateur, groupe responsable...) se choisissent dans Configuration >
 * Notifications de GLPI. Aucune donnée secrète dans les étiquettes.
 *
 * @extends NotificationTarget<Import>
 */
class NotificationTargetImport extends NotificationTarget
{
    /** @return array<string, string> */
    public function getEvents()
    {
        return [
            ScheduledImport::EVENT_FAILED     => __('Scheduled IPBX import failed', 'telephonyinventory'),
            ScheduledImport::EVENT_TO_CONFIRM => __('Phones to confirm after a scheduled import', 'telephonyinventory'),
            NetworkAlert::EVENT               => __('Phones registered from a public address', 'telephonyinventory'),
        ];
    }

    public function addDataForTemplate($event, $options = [])
    {
        global $CFG_GLPI;

        $fields = $this->obj->fields ?? [];
        $error = (string) ($fields['error'] ?? '');
        $errors = Labels::importErrors();

        $this->data['##telephony.action##'] = $this->getEvents()[$event] ?? '';
        $this->data['##telephony.source##'] = (string) ($fields['filename'] ?? '');
        $this->data['##telephony.date##'] = \Html::convDateTime((string) ($fields['date_creation'] ?? ''));
        $this->data['##telephony.error##'] = $error !== '' ? ($errors[$error] ?? $error) : '';
        $this->data['##telephony.pending##'] = (string) ($fields['pending'] ?? 0);
        $tab = $event === NetworkAlert::EVENT ? 'networks' : 'journal';
        $this->data['##telephony.url##'] = $CFG_GLPI['url_base'] . '/plugins/telephonyinventory/front/menu.php?tab=' . $tab;
        $this->data['##telephony.phones##'] = implode("\n", array_map(
            static fn (array $phone): string => $phone['name'] . ($phone['extension'] !== '' ? ' (' . $phone['extension'] . ')' : '')
                . ' : ' . $phone['ip'],
            $options['phones'] ?? []
        ));

        $this->getTags();
        foreach ($this->tag_descriptions[NotificationTarget::TAG_LANGUAGE] ?? [] as $tag => $values) {
            $this->data[$tag] ??= $values['label'];
        }
    }

    public function getTags()
    {
        $tags = [
            'telephony.action'  => __('Event', 'telephonyinventory'),
            'telephony.source'  => __('Source', 'telephonyinventory'),
            'telephony.date'    => __('Date'),
            'telephony.error'   => __('Error'),
            'telephony.pending' => __('Phones to confirm', 'telephonyinventory'),
            'telephony.url'     => __('Import log', 'telephonyinventory'),
            'telephony.phones'  => __('Phones', 'telephonyinventory'),
        ];
        foreach ($tags as $tag => $label) {
            $this->addTagToList(['tag' => $tag, 'label' => $label, 'value' => true]);
        }
        asort($this->tag_descriptions);
    }
}
