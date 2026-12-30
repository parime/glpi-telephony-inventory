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

/**
 * Lecture d'une réponse XML d'un serveur externe : aucune déclaration de type (donc aucune entité
 * interne ou externe), aucun accès réseau, éléments désignés par leur nom local. Fonctions pures.
 */
final class SafeXml
{
    /** Document lu, null s'il est illisible ou s'il contient une déclaration de type. */
    public static function parse(string $xml): ?\DOMDocument
    {
        if ($xml === '' || stripos($xml, '<!DOCTYPE') !== false || stripos($xml, '<!ENTITY') !== false) {
            return null;
        }
        $document = new \DOMDocument();
        $previous = libxml_use_internal_errors(true);
        try {
            // Entités jamais remplacées (pas de LIBXML_NOENT) et aucun accès réseau.
            $loaded = $document->loadXML($xml, LIBXML_NONET);
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }

        // Second contrôle après lecture : un autre encodage (UTF-16) cacherait la déclaration.
        return $loaded && $document->doctype === null ? $document : null;
    }

    /**
     * Éléments d'un chemin de noms locaux (« return/phone »), enfants de $from ; sans $from, le premier
     * nom est cherché dans tout le document.
     *
     * @return list<\DOMElement>
     */
    public static function all(\DOMDocument $document, string $path, ?\DOMElement $from = null): array
    {
        $names = explode('/', $path);
        $found = $from === null
            ? iterator_to_array($document->getElementsByTagNameNS('*', array_shift($names)), false)
            : [$from];
        foreach ($names as $name) {
            $children = [];
            foreach ($found as $element) {
                foreach ($element->childNodes as $child) {
                    if ($child instanceof \DOMElement && $child->localName === $name) {
                        $children[] = $child;
                    }
                }
            }
            $found = $children;
        }

        return $found;
    }

    /** Texte du premier élément d'un chemin sous $from, '' s'il manque ; tronqué à $max caractères. */
    public static function text(\DOMDocument $document, string $path, \DOMElement $from, int $max = 255): string
    {
        $found = self::all($document, $path, $from);

        return $found === [] ? '' : mb_substr(trim($found[0]->textContent), 0, $max);
    }
}
