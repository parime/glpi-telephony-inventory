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
 * Lecture des postes enregistrés sur Asterisk par l'AMI (Asterisk Manager Interface), en lecture
 * seule : connexion TCP (TLS facultatif), Login, PJSIPShowContacts, Logoff, et aucune autre action.
 *
 * Protocole :
 * https://docs.asterisk.org/Configuration/Interfaces/Asterisk-Manager-Interface-AMI/AMI-v2-Specification/
 * Bannière « Asterisk Call Manager/<version> », messages de lignes « Clé: valeur » terminées par
 * \r\n, chaque message terminé par une ligne vide ; une liste commence par une réponse
 * « EventList: start » et finit par un événement « EventList: Complete ». Événements ContactList :
 * https://docs.asterisk.org/Latest_API/API_Documentation/AMI_Events/ContactList/
 *
 * Délais bornés : connexion, chaque lecture, et durée totale de l'échange. Taille lue bornée.
 * Un connecteur de remplacement (flux déjà ouvert) sert aux tests unitaires.
 */
final class AmiClient
{
    public const CONNECT_TIMEOUT = 5;
    public const READ_TIMEOUT = 10;
    /** Durée totale de l'échange, en secondes. */
    public const DEADLINE = 30;
    public const MAX_BYTES = 8 * 1024 * 1024;
    public const MAX_CONTACTS = 10000;

    public const ERROR_NOT_CONFIGURED = 'asterisk_not_configured';
    public const ERROR_UNREACHABLE = 'asterisk_unreachable';
    public const ERROR_TLS = 'asterisk_tls';
    public const ERROR_NOT_AMI = 'asterisk_not_ami';
    public const ERROR_AUTH = 'asterisk_auth';
    public const ERROR_PERMISSION = 'asterisk_permission';
    public const ERROR_NO_PJSIP = 'asterisk_no_pjsip';
    public const ERROR_TIMEOUT = 'asterisk_timeout';
    public const ERROR_RESPONSE = 'asterisk_response';

    /** Connecteur : (hôte, port, TLS) vers un flux ouvert, ou exception. */
    private \Closure $connector;

    /** @var resource|null */
    private $stream = null;

    private float $deadline = 0.0;

    private int $read = 0;

    private int $actionId = 0;

    /**
     * @param \Closure|null $connector (hôte, port, TLS) vers un flux ouvert ; null : TCP ou TLS réel
     */
    public function __construct(
        private readonly string $host,
        private readonly int $port,
        private readonly string $username,
        private readonly string $secret,
        private readonly bool $tls,
        ?\Closure $connector = null,
    ) {
        $this->connector = $connector ?? self::socket(...);
    }

    /** Client construit sur les réglages du plugin (secret déchiffré pour la connexion seulement). */
    public static function fromConfig(): self
    {
        $values = Config::load();

        return new self(
            $values['asterisk_host'],
            Config::port($values['asterisk_port']),
            $values['asterisk_username'],
            Config::asteriskSecret(),
            $values['asterisk_tls'] === '1'
        );
    }

    public function host(): string
    {
        return $this->host;
    }

    /**
     * Contacts enregistrés (événements ContactList), champs tels que reçus.
     *
     * @return list<array<string, string>>
     * @throws AmiError
     */
    public function contacts(): array
    {
        if (
            $this->host === '' || $this->username === '' || $this->secret === ''
            || self::unsafe($this->username . $this->secret)
        ) {
            throw new AmiError(self::ERROR_NOT_CONFIGURED);
        }
        $this->deadline = microtime(true) + self::DEADLINE;
        $this->read = 0;
        try {
            $this->stream = ($this->connector)($this->host, $this->port, $this->tls);
        } catch (AmiError $e) {
            throw $e;
        } catch (\Throwable $e) {
            throw new AmiError(self::ERROR_UNREACHABLE, '', $e);
        }
        try {
            $banner = $this->line();
            if ($banner === null || !str_starts_with($banner, 'Asterisk Call Manager/')) {
                throw new AmiError(self::ERROR_NOT_AMI);
            }
            $login = $this->action(
                'Login',
                ['Username' => $this->username, 'Secret' => $this->secret, 'Events' => 'off']
            );
            if (strcasecmp($login['response'] ?? '', 'Success') !== 0) {
                throw new AmiError(self::ERROR_AUTH);
            }
            $contacts = $this->list('PJSIPShowContacts', 'ContactList', 'ContactListComplete');
            $this->logoff();

            return $contacts;
        } finally {
            $this->close();
        }
    }

    /**
     * Envoie une action et lit sa réponse (les événements sans rapport sont ignorés).
     *
     * @param array<string, string> $fields
     * @return array<string, string> clés en minuscules
     * @throws AmiError
     */
    private function action(string $action, array $fields = []): array
    {
        $id = 'glpi-' . (++$this->actionId);
        $this->send(['Action' => $action, 'ActionID' => $id] + $fields);
        while (true) {
            $message = $this->message();
            if ($message === null) {
                throw new AmiError(self::ERROR_RESPONSE, 'connection closed');
            }
            if (isset($message['response']) && ($message['actionid'] ?? $id) === $id) {
                $message['actionid'] = $id;

                return $message;
            }
        }
    }

    /**
     * Action de liste : réponse « EventList: start », événements, puis événement de fin.
     *
     * @return list<array<string, string>>
     * @throws AmiError
     */
    private function list(string $action, string $event, string $complete): array
    {
        $response = $this->action($action);
        if (strcasecmp($response['response'] ?? '', 'Success') !== 0) {
            $message = $response['message'] ?? '';
            // Asterisk répond « No Contacts found » en erreur quand aucun poste n'est enregistré.
            if (stripos($message, 'No Contacts found') === 0) {
                return [];
            }
            if (stripos($message, 'Permission denied') === 0) {
                throw new AmiError(self::ERROR_PERMISSION);
            }
            if (stripos($message, 'Invalid/unknown command') === 0) {
                throw new AmiError(self::ERROR_NO_PJSIP);
            }
            throw new AmiError(self::ERROR_RESPONSE, $action);
        }
        $items = [];
        while (true) {
            $message = $this->message();
            if ($message === null) {
                throw new AmiError(self::ERROR_RESPONSE, 'list not complete');
            }
            if (($message['actionid'] ?? $response['actionid']) !== $response['actionid']) {
                continue;
            }
            $name = $message['event'] ?? '';
            if (strcasecmp($name, $complete) === 0) {
                return $items;
            }
            if (strcasecmp($name, $event) === 0) {
                if (count($items) >= self::MAX_CONTACTS) {
                    throw new AmiError(self::ERROR_RESPONSE, 'too many items');
                }
                $items[] = $message;
            }
        }
    }

    /** Logoff de politesse : son échec n'annule pas une lecture réussie. */
    private function logoff(): void
    {
        try {
            $this->send(['Action' => 'Logoff', 'ActionID' => 'glpi-' . (++$this->actionId)]);
        } catch (AmiError) {
            // La connexion est fermée juste après.
        }
    }

    /**
     * @param array<string, string> $fields
     * @throws AmiError
     */
    private function send(array $fields): void
    {
        $out = '';
        foreach ($fields as $key => $value) {
            $out .= $key . ': ' . $value . "\r\n";
        }
        $out .= "\r\n";
        if (!is_resource($this->stream) || @fwrite($this->stream, $out) !== strlen($out)) {
            throw new AmiError(self::ERROR_UNREACHABLE, 'write');
        }
    }

    /**
     * Prochain message (clés en minuscules, premier champ gardé en cas de doublon) ; null si la
     * connexion est fermée.
     *
     * @return array<string, string>|null
     * @throws AmiError
     */
    private function message(): ?array
    {
        $message = [];
        while (true) {
            $line = $this->line();
            if ($line === null) {
                return $message === [] ? null : $message;
            }
            if ($line === '') {
                if ($message !== []) {
                    return $message;
                }
                continue;
            }
            $colon = strpos($line, ':');
            if ($colon === false) {
                continue;
            }
            $key = strtolower(trim(substr($line, 0, $colon)));
            $message[$key] ??= trim(substr($line, $colon + 1));
        }
    }

    /**
     * Ligne suivante sans sa fin de ligne ; null en fin de connexion.
     *
     * @throws AmiError
     */
    private function line(): ?string
    {
        if (!is_resource($this->stream)) {
            return null;
        }
        $remaining = $this->deadline - microtime(true);
        if ($remaining <= 0) {
            throw new AmiError(self::ERROR_TIMEOUT);
        }
        stream_set_timeout($this->stream, (int) max(1, min(self::READ_TIMEOUT, ceil($remaining))));
        $line = fgets($this->stream, 8192);
        if ($line === false) {
            if ((stream_get_meta_data($this->stream)['timed_out'] ?? false) === true) {
                throw new AmiError(self::ERROR_TIMEOUT);
            }

            return null;
        }
        $this->read += strlen($line);
        if ($this->read > self::MAX_BYTES) {
            throw new AmiError(self::ERROR_RESPONSE, 'too large');
        }

        return rtrim($line, "\r\n");
    }

    private function close(): void
    {
        if (is_resource($this->stream)) {
            fclose($this->stream);
        }
        $this->stream = null;
    }

    /** Retour à la ligne ou caractère de contrôle : il ajouterait des champs au message AMI. */
    private static function unsafe(string $value): bool
    {
        return preg_match('/[\x00-\x1F\x7F]/', $value) === 1;
    }

    /**
     * Connexion TCP, ou TLS avec vérification du certificat et du nom d'hôte.
     *
     * @return resource
     * @throws AmiError
     */
    private static function socket(string $host, int $port, bool $tls)
    {
        $target = (str_contains($host, ':') ? '[' . $host . ']' : $host) . ':' . $port;
        $context = stream_context_create(['ssl' => [
            'verify_peer' => true, 'verify_peer_name' => true, 'peer_name' => $host, 'SNI_enabled' => true,
        ]]);
        $errno = 0;
        $error = '';
        $stream = @stream_socket_client(
            ($tls ? 'tls://' : 'tcp://') . $target,
            $errno,
            $error,
            self::CONNECT_TIMEOUT,
            STREAM_CLIENT_CONNECT,
            $context
        );
        if ($stream === false) {
            throw new AmiError($tls && $errno === 0 ? self::ERROR_TLS : self::ERROR_UNREACHABLE, $error);
        }

        return $stream;
    }
}
