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

use Glpi\Application\View\TemplateRenderer;
use Session;
use Ticket;

/**
 * Ticket de mise à jour proposé par modèle : créé seulement sur clic, par une personne qui a le droit
 * de créer un ticket, et un seul ticket ouvert par modèle. Rien n'est envoyé à l'IPBX ni au
 * téléphone, rien n'est écrit dans un autre plugin.
 */
final class FirmwareTicket
{
    public const CREATED = 'created';
    public const ALREADY_OPEN = 'already_open';
    public const NOTHING_LATE = 'nothing_late';
    public const FORBIDDEN = 'forbidden';
    public const BUSY = 'busy';
    public const FAILED = 'failed';

    private const LOCK = 'telephonyinventory_firmware_ticket';

    public static function canPropose(): bool
    {
        return (bool) Session::haveRight('ticket', CREATE);
    }

    /** Le ticket existe-t-il encore, ni résolu, ni clos, ni à la corbeille ? */
    public static function isOpen(int $ticketId): bool
    {
        $ticket = new Ticket();
        if ($ticketId <= 0 || !$ticket->getFromDB($ticketId) || (int) $ticket->fields['is_deleted'] === 1) {
            return false;
        }
        $done = array_merge(Ticket::getSolvedStatusArray(), Ticket::getClosedStatusArray());

        return !in_array((int) $ticket->fields['status'], array_map('intval', $done), true);
    }

    /**
     * Modèles qui ont au moins un poste en retard parmi les postes visibles.
     *
     * @param list<array<string, mixed>> $rows lignes de FirmwareView
     * @return list<array<string, mixed>>
     */
    public static function proposals(array $rows, int $modelFilter = 0): array
    {
        $references = FirmwareReference::all();
        $proposals = [];
        foreach ($rows as $row) {
            $modelId = (int) $row['phonemodels_id'];
            if ($row['status'] !== FirmwareView::LATE || ($modelFilter > 0 && $modelId !== $modelFilter)) {
                continue;
            }
            if (!isset($proposals[$modelId])) {
                $ticketId = $references[$modelId]['tickets_id'] ?? 0;
                $open = self::isOpen($ticketId);
                $visible = $open && (new Ticket())->can($ticketId, READ);
                $proposals[$modelId] = [
                    'id'        => $modelId,
                    'model'     => (string) $row['model'],
                    'reference' => (string) $row['reference'],
                    'date'      => (string) $row['reference_date'],
                    'url'       => (string) $row['reference_url'],
                    'late'      => 0,
                    'open'      => $open,
                    // Numéro et lien seulement pour qui peut lire le ticket.
                    'ticket_id'  => $visible ? $ticketId : 0,
                    'ticket_url' => $visible ? Ticket::getFormURLWithID($ticketId) : '',
                    'can_create' => !$open && self::canPropose(),
                ];
            }
            $proposals[$modelId]['late']++;
        }
        usort($proposals, static fn (array $a, array $b): int => strnatcasecmp($a['model'], $b['model']));

        return $proposals;
    }

    /**
     * Crée le ticket du modèle dans l'entité active, avec ses postes en retard visibles.
     *
     * @return array{result: string, tickets_id: int}
     */
    public static function create(int $modelId): array
    {
        global $DB;

        $refused = static fn (string $result): array => ['result' => $result, 'tickets_id' => 0];
        if (!self::canPropose()) {
            return $refused(self::FORBIDDEN);
        }
        // Deux clics simultanés ne créent pas deux tickets.
        if (!$DB->getLock(self::LOCK)) {
            return $refused(self::BUSY);
        }
        try {
            $reference = FirmwareReference::all()[$modelId] ?? null;
            if ($reference !== null && self::isOpen($reference['tickets_id'])) {
                return $refused(self::ALREADY_OPEN);
            }
            $late = array_values(array_filter(
                FirmwareView::rows(),
                static fn (array $row): bool => (int) $row['phonemodels_id'] === $modelId
                    && $row['status'] === FirmwareView::LATE
            ));
            if ($reference === null || $late === []) {
                return $refused(self::NOTHING_LATE);
            }
            $input = [
                'entities_id' => (int) Session::getActiveEntity(),
                'type'        => Ticket::DEMAND_TYPE,
                'name'        => sprintf(
                    __('Firmware update to plan: %1$s (version %2$s)', 'telephonyinventory'),
                    $late[0]['model'],
                    $reference['version']
                ),
                'content'     => TemplateRenderer::getInstance()->render(
                    '@telephonyinventory/firmware_ticket.html.twig',
                    ['phones' => $late, 'model' => $late[0]['model'], 'reference' => $reference]
                ),
                'items_id'    => ['Phone' => array_map(static fn (array $row): int => (int) $row['phones_id'], $late)],
            ];
            $ticket = new Ticket();
            if (!$ticket->can(-1, CREATE, $input)) {
                return $refused(self::FORBIDDEN);
            }
            $ticketId = (int) $ticket->add($input);
            if ($ticketId <= 0) {
                return $refused(self::FAILED);
            }
            FirmwareReference::setTicket($modelId, $ticketId);

            return ['result' => self::CREATED, 'tickets_id' => $ticketId];
        } finally {
            $DB->releaseLock(self::LOCK);
        }
    }
}
