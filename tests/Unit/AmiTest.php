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

namespace GlpiPlugin\Telephonyinventory\Tests\Unit;

use GlpiPlugin\Telephonyinventory\AmiClient;
use GlpiPlugin\Telephonyinventory\AmiError;
use GlpiPlugin\Telephonyinventory\AmiReader;
use GlpiPlugin\Telephonyinventory\CsvReader;
use GlpiPlugin\Telephonyinventory\UserAgent;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../src/Normalizer.php';
require_once __DIR__ . '/../../src/PhoneRecord.php';
require_once __DIR__ . '/../../src/CsvReader.php';
require_once __DIR__ . '/../../src/UserAgent.php';
require_once __DIR__ . '/../../src/IpbxError.php';
require_once __DIR__ . '/../../src/AmiError.php';
require_once __DIR__ . '/../../src/AmiClient.php';
require_once __DIR__ . '/../../src/AmiReader.php';

/**
 * Issue #24 : lecture d'Asterisk par l'AMI (Login, PJSIPShowContacts, Logoff), d'après la
 * documentation (https://docs.asterisk.org/Latest_API/API_Documentation/AMI_Events/ContactList/)
 * et les textes exacts des réponses du code source d'Asterisk (main/manager.c). Le serveur est une
 * paire de sockets locale, réponses écrites d'avance : aucun accès réseau. Données fictives.
 */
final class AmiTest extends TestCase
{
    /** @var resource|null côté serveur de la paire */
    private $server = null;

    protected function tearDown(): void
    {
        if (is_resource($this->server)) {
            fclose($this->server);
        }
        parent::tearDown();
    }

    /** @param list<array<string, string>> $messages */
    private static function messages(array $messages): string
    {
        $out = '';
        foreach ($messages as $fields) {
            foreach ($fields as $k => $v) {
                $out .= $k . ': ' . $v . "\r\n";
            }
            $out .= "\r\n";
        }

        return $out;
    }

    /** @return array<string, string> */
    private static function contact(string $endpoint, string $ip, string $agent, string $status = 'Reachable'): array
    {
        return [
            'Event' => 'ContactList', 'ActionID' => 'glpi-2', 'ObjectType' => 'contact',
            'ObjectName' => $endpoint . ';@5eed', 'Endpoint' => $endpoint,
            'Uri' => 'sip:' . $endpoint . '@' . $ip . ':5060',
            'UserAgent' => $agent, 'Status' => $status, 'RoundtripUsec' => '1840',
        ];
    }

    /** Client relié à une paire de sockets dont le serveur a déjà écrit $replies. */
    private function client(string $replies, string $user = 'glpi-lecture', string $secret = 's3cret'): AmiClient
    {
        [$client, $this->server] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        fwrite($this->server, $replies);
        stream_socket_shutdown($this->server, STREAM_SHUT_WR);

        return new AmiClient('pbx.example.org', 5038, $user, $secret, false, static fn (): mixed => $client);
    }

    private function sent(): string
    {
        return (string) stream_get_contents($this->server);
    }

    private static function noConnection(): never
    {
        throw new \LogicException('no connection expected');
    }

    private static function banner(): string
    {
        return "Asterisk Call Manager/14.0.0\r\n";
    }

    /** @return array<string, string> */
    private static function accepted(): array
    {
        return ['Response' => 'Success', 'ActionID' => 'glpi-1', 'Message' => 'Authentication accepted'];
    }

    public function testLoginContactsLogoffAndNothingElse(): void
    {
        $replies = self::banner() . self::messages([
            ['Event' => 'FullyBooted', 'Privilege' => 'system,all', 'Status' => 'Fully Booted'],
            self::accepted(),
            [
                'Response' => 'Success', 'ActionID' => 'glpi-2', 'EventList' => 'start',
                'Message' => 'A listing of Contacts follows, presented as ContactList events',
            ],
            self::contact('1001', '192.0.2.21', 'Yealink SIP-T54W 96.86.0.70'),
            ['Event' => 'ContactList', 'ActionID' => 'other', 'Endpoint' => 'ignored'],
            self::contact('1002', '192.0.2.22', 'PolycomVVX-VVX_450-UA/6.4.3.5054'),
            ['Event' => 'ContactListComplete', 'ActionID' => 'glpi-2', 'EventList' => 'Complete', 'ListItems' => '2'],
        ]);

        $contacts = $this->client($replies)->contacts();

        $this->assertSame(['1001', '1002'], array_column($contacts, 'endpoint'));
        $this->assertSame('sip:1001@192.0.2.21:5060', $contacts[0]['uri']);
        $sent = $this->sent();
        $this->assertStringContainsString(
            "Action: Login\r\nActionID: glpi-1\r\nUsername: glpi-lecture\r\nSecret: s3cret\r\nEvents: off\r\n\r\n",
            $sent
        );
        $this->assertStringContainsString("Action: PJSIPShowContacts\r\nActionID: glpi-2\r\n\r\n", $sent);
        $this->assertStringContainsString("Action: Logoff\r\n", $sent);
        preg_match_all('/^Action: (.+)\r$/m', $sent, $actions);
        $this->assertSame(['Login', 'PJSIPShowContacts', 'Logoff'], $actions[1], 'read only: no other action');
    }

    public function testNoContactIsAnEmptyList(): void
    {
        // Asterisk : astman_send_error(s, m, "No Contacts found\n"), saut de ligne compris.
        $replies = self::banner() . self::messages([self::accepted()])
            . "Response: Error\r\nActionID: glpi-2\r\nMessage: No Contacts found\n\r\n\r\n";

        $this->assertSame([], $this->client($replies)->contacts());
    }

    /** @return iterable<string, array{string, string}> */
    public static function failures(): iterable
    {
        yield 'not AMI' => ["HTTP/1.1 400 Bad Request\r\n\r\n", AmiClient::ERROR_NOT_AMI];
        yield 'closed at once' => ['', AmiClient::ERROR_NOT_AMI];
        yield 'bad secret' => [
            self::banner() . self::messages([
                ['Response' => 'Error', 'ActionID' => 'glpi-1', 'Message' => 'Authentication failed'],
            ]),
            AmiClient::ERROR_AUTH,
        ];
        yield 'no write = system' => [
            self::banner() . self::messages([
                self::accepted(),
                ['Response' => 'Error', 'ActionID' => 'glpi-2', 'Message' => 'Permission denied'],
            ]),
            AmiClient::ERROR_PERMISSION,
        ];
        yield 'no res_pjsip' => [
            self::banner() . self::messages([self::accepted(), [
                'Response' => 'Error', 'ActionID' => 'glpi-2',
                'Message' => 'Invalid/unknown command: PJSIPShowContacts. '
                    . 'Use Action: ListCommands to show available commands.',
            ]]),
            AmiClient::ERROR_NO_PJSIP,
        ];
        yield 'list cut' => [
            self::banner() . self::messages([
                self::accepted(),
                ['Response' => 'Success', 'ActionID' => 'glpi-2', 'EventList' => 'start'],
            ]),
            AmiClient::ERROR_RESPONSE,
        ];
    }

    #[DataProvider('failures')]
    public function testFailuresGiveAStableReason(string $replies, string $reason): void
    {
        try {
            $this->client($replies)->contacts();
            $this->fail('AmiError expected');
        } catch (AmiError $e) {
            $this->assertSame($reason, $e->reason);
            $this->assertStringNotContainsString('s3cret', $e->getMessage());
        }
    }

    public function testNothingIsSentWithoutSettingsOrWithALineBreakInThem(): void
    {
        foreach (
            [
                new AmiClient('', 5038, 'u', 's', false, self::noConnection(...)),
                new AmiClient('pbx.example.org', 5038, 'u', '', false, self::noConnection(...)),
                new AmiClient('pbx.example.org', 5038, "u\r\nAction: Originate", 's', false, self::noConnection(...)),
            ] as $client
        ) {
            try {
                $client->contacts();
                $this->fail('AmiError expected');
            } catch (AmiError $e) {
                $this->assertSame(AmiClient::ERROR_NOT_CONFIGURED, $e->reason);
            }
        }
    }

    public function testConnectionFailureAndRealSocketRefusal(): void
    {
        $failing = new AmiClient(
            'pbx.example.org',
            5038,
            'u',
            's',
            false,
            static fn (): mixed => throw new \RuntimeException('refused')
        );
        try {
            $failing->contacts();
            $this->fail('AmiError expected');
        } catch (AmiError $e) {
            $this->assertSame(AmiClient::ERROR_UNREACHABLE, $e->reason);
        }

        // Vrai connecteur TCP vers un port local fermé : refus immédiat, délai borné.
        $probe = stream_socket_server('tcp://127.0.0.1:0');
        $port = (int) substr(strrchr((string) stream_socket_get_name($probe, false), ':'), 1);
        fclose($probe);
        $start = microtime(true);
        try {
            (new AmiClient('127.0.0.1', $port, 'u', 's', false))->contacts();
            $this->fail('AmiError expected');
        } catch (AmiError $e) {
            $this->assertSame(AmiClient::ERROR_UNREACHABLE, $e->reason);
        }
        $this->assertLessThan(AmiClient::CONNECT_TIMEOUT + 1, microtime(true) - $start);
    }

    /** @return iterable<string, array{string, string, string, string}> */
    public static function userAgents(): iterable
    {
        yield 'Yealink' => ['Yealink SIP-T54W 96.86.0.70', 'Yealink', 'T54W', '96.86.0.70'];
        yield 'Poly' => ['PolycomVVX-VVX_450-UA/6.4.3.5054', 'Poly', 'VVX 450', '6.4.3.5054'];
        yield 'Cisco' => ['Cisco-CP8865/14.2.1', 'Cisco', 'CP8865', '14.2.1'];
        yield 'Grandstream' => ['Grandstream GXP2170 1.0.11.6', 'Grandstream', 'GXP2170', '1.0.11.6'];
        yield 'Snom' => ['snomD785/10.1.73.16', 'Snom', 'D785', '10.1.73.16'];
        yield 'Mitel' => ['Mitel 6930/6.3.0.1020', 'Mitel', '6930', '6.3.0.1020'];
        yield 'Fanvil' => ['Fanvil X4U 2.12.1', 'Fanvil', 'X4U', '2.12.1'];
        yield 'unknown softphone' => ['Zoiper rv2.10.20.3', '', '', ''];
        yield 'empty' => ['', '', '', ''];
    }

    #[DataProvider('userAgents')]
    public function testUserAgentsOfTheUsualBrands(
        string $agent,
        string $manufacturer,
        string $model,
        string $firmware
    ): void
    {
        $this->assertSame(
            ['manufacturer' => $manufacturer, 'model' => $model, 'firmware' => $firmware],
            UserAgent::parse($agent)
        );
    }

    public function testContactsBecomeRecordsKeyedByEndpoint(): void
    {
        $contacts = [
            self::contact('1001', '192.0.2.21', 'Yealink SIP-T54W 96.86.0.70'),
            self::contact('1006', '198.51.100.26', 'Mitel 6930/6.3.0.1020') + ['ViaAddr' => '192.0.2.26'],
            self::contact('1007', '192.0.2.27', 'Fanvil X4U 2.12.1', 'Unreachable'),
            self::contact('1001', '192.0.2.99', 'Zoiper rv2.10.20.3', 'Unreachable'),
            ['Endpoint' => '<b>', 'Uri' => 'sip:x@192.0.2.1'],
            [
                'Endpoint' => '1008', 'Uri' => 'sip:1008@[2001:db8::8]:5060;transport=udp',
                'Status' => 'NonQualified', 'ViaAddress' => 'n/a',
            ],
        ];

        $read = AmiReader::read($contacts, '2026-03-10 09:00:00');

        $this->assertNull($read['error']);
        $this->assertSame(['asterisk:1001', 'asterisk:1006', 'asterisk:1007', 'asterisk:1008'], array_map(
            static fn ($r): string => $r->key(),
            $read['records']
        ));
        [$yealink, $mitel, $fanvil, $v6] = $read['records'];
        $this->assertSame('192.0.2.21', $yealink->ip, 'the reachable contact is kept, not the unreachable one');
        $this->assertSame(
            ['Yealink', 'T54W', '96.86.0.70'],
            [$yealink->manufacturer, $yealink->model, $yealink->firmware]
        );
        $this->assertSame('2026-03-10 09:00:00', $yealink->lastRegistration);
        $this->assertSame('1001', $yealink->extension);
        $this->assertSame('Yealink SIP-T54W 96.86.0.70', $yealink->userAgent);
        $this->assertSame('192.0.2.26', $mitel->ip, 'ViaAddr before the contact URI (NAT)');
        $this->assertNull($fanvil->lastRegistration, 'unreachable: no registration date');
        $this->assertSame('2001:db8::8', $v6->ip);
        $this->assertSame('2026-03-10 09:00:00', $v6->lastRegistration);
        $this->assertSame([[5, AmiReader::REJECT_ENDPOINT, '<b>']], array_map(
            static fn (array $r): array => [$r['line'], $r['reason'], $r['value']],
            $read['rejected']
        ));
        $tooMany = AmiReader::read(array_fill(0, CsvReader::MAX_ROWS + 1, []), '');
        $this->assertSame(CsvReader::ERROR_TOO_MANY_ROWS, $tooMany['error']);
    }
}
