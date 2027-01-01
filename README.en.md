# Telephony inventory for GLPI

[![License: GPLv3](https://img.shields.io/badge/license-GPLv3-blue)](LICENSE) [![PHP 8.2+](https://img.shields.io/badge/PHP-8.2%2B-777bb4)](setup.php) [![GLPI 11 | 12](https://img.shields.io/badge/GLPI-11%20%7C%2012-green)](setup.php) [![CI](https://img.shields.io/github/actions/workflow/status/parime/glpi-telephony-inventory/ci.yml?branch=main&label=CI)](https://github.com/parime/glpi-telephony-inventory/actions/workflows/ci.yml) [![PHPStan: level 6](https://img.shields.io/badge/PHPStan-level%206-blue)](phpstan.neon) [![Quality Gate](https://sonarcloud.io/api/project_badges/measure?project=parime_glpi-telephony-inventory&metric=alert_status)](https://sonarcloud.io/summary/new_code?id=parime_glpi-telephony-inventory) [![Coverage](https://sonarcloud.io/api/project_badges/measure?project=parime_glpi-telephony-inventory&metric=coverage)](https://sonarcloud.io/summary/new_code?id=parime_glpi-telephony-inventory) [![Security](https://sonarcloud.io/api/project_badges/measure?project=parime_glpi-telephony-inventory&metric=security_rating)](https://sonarcloud.io/summary/new_code?id=parime_glpi-telephony-inventory) [![Reliability](https://sonarcloud.io/api/project_badges/measure?project=parime_glpi-telephony-inventory&metric=reliability_rating)](https://sonarcloud.io/summary/new_code?id=parime_glpi-telephony-inventory) [![Maintainability](https://sonarcloud.io/api/project_badges/measure?project=parime_glpi-telephony-inventory&metric=sqale_rating)](https://sonarcloud.io/summary/new_code?id=parime_glpi-telephony-inventory) [![OpenSSF Scorecard](https://api.scorecard.dev/projects/github.com/parime/glpi-telephony-inventory/badge)](https://scorecard.dev/viewer/?uri=github.com/parime/glpi-telephony-inventory)

<p align="center"><strong>Stop typing your IP phones by hand: GLPI creates and updates them from FreePBX, Asterisk, Wazo, 3CX, Yeastar, Cisco CUCM (experimental) or the CSV export of any IPBX.</strong></p>

GLPI (11 and 12) plugin that keeps the **IP phones** of the inventory up to date from the IPBX: the
phones (model, MAC address, IP address, firmware, extension, user, last SIP registration) become
native GLPI **Phone** items, with no manual entry.

> Version française : [README.md](README.md). Common plugin charter (in French):
> [template CHARTE.md](https://github.com/parime/glpi-plugin-template/blob/main/CHARTE.md).

## Principles

- **Read-only towards the IPBX**: the plugin reads the phones, it changes nothing on the IPBX.
- **Native GLPI items**: phones, network ports with the MAC and IP address, lines for the
  extensions, SIP trunks and public numbers, manufacturers, models and locations. What GLPI has no field for (firmware, last SIP
  registration) is in the **IPBX** tab of the phone.
- **Idempotent imports with a preview**: a phone is matched by its MAC address, then by its serial
  number; running the same import again creates no duplicate. A preview shows what will be created
  or changed before anything is written, and a log keeps the result of each import. A manual import can be
  undone from this log for 30 days: anything changed since is kept.
- **Nothing is erased**: a value unknown to the source never replaces the GLPI one, and the name of
  an existing phone is kept. A phone that no longer registers is **shown as absent**, never deleted.
- **Entities and rights respected**: each matched phone must be updatable by the user; new phones
  are created in the chosen entity.

## Compatibility

GLPI 11.0 to 12.x; PHP 8.2 to 8.5 (GLPI 12: 8.3 to 8.5).

## Installation

Copy the folder to `plugins/telephonyinventory` (or use the marketplace), then **Setup > Plugins**:
install and enable. On first install, the Super-Admin profile and the installer's profile get all the
plugin rights, so the menu shows right away. Then give the **Telephony inventory** right to the other
relevant profiles (plugin tab in **Administration > Profiles**): read to consult, update to import.
An update never changes rights already set.

## Usage

- **Assets > Telephony inventory**, **Phones** tab: the known phones, absent ones first (orange
  badge), with their extension, user and last SIP registration.
- **Firmware** tab: compares the firmware of each phone with the **reference version of its model**
  (entered in the plugin settings, **General** tab, **Firmware** section: version, date, https link to the release notes).
  Each phone is **up to date**, **late** or **unknown** (with the reason: no model, no reference,
  firmware not given, formats not comparable), with filters by model, location, entity and status,
  and a CSV export. Compared formats: dot separated numbers (Yealink, Poly, Grandstream, Snom...) and
  Cisco formats; two different formats, or two different Yealink hardware families, are never
  guessed. The number of versions behind is not shown: the plugin does not know the list of published
  versions. For a late model, an **update ticket** is offered (created on click only, with the right
  to create tickets; one open ticket per model). Nothing is ever sent to the IPBX or the phone.
- **Outside known networks** tab: the phones whose last registration comes from a **public
  address**, or from a local range that no declared network covers (remote work without VPN, a phone
  taken away, a SIP account used by someone else), with user, extension, source, filters and a CSV
  export. Known networks: the **IP networks** declared in GLPI (Setup > Dropdowns > IP networks) in
  the readable entities, and the **allowed remote work ranges** entered in the **General** tab of the
  settings, **Networks** section (one per line, IPv4 or IPv6). Local ranges are the private ones (RFC 1918, RFC 4193), CGNAT
  100.64.0.0/10, link-local and loopback; an IPv4-mapped IPv6 address is treated as IPv4; a missing or
  unreadable address is "unknown". Without any declared network, only public addresses are reported.
  Optional notification after each import, manual or scheduled, when a phone appears from a public
  address (recipients in Setup > Notifications, for example the group in charge of telephony; with no
  session, the networks considered are those of the phone's entity, its parents and its
  sub-entities). Nothing is done on the IPBX, no address resolution nor geolocation.
- **Import** tab: one box per IPBX already set up, then the CSV file; the IPBX not set up yet share a single
  box, which leads to their settings tab. The preview tells how many phones will be created, updated or
  refused, and lists only those; nothing is written before the confirmation.
- **Import** tab, **Import a CSV file** box: choose the entity and the file exported from the IPBX, check the
  preview, then confirm. First line: column names; separator semicolon, comma or tab; 2 MB and 5000 phones at most.
  Recognised columns (English or French, case and accents ignored): MAC address, serial number,
  name, manufacturer, model, firmware, IP address, extension ("Directory Number"), user (email
  address or GLPI login), location, last registration. A MAC address or a serial number is required
  on each line. Fictitious example: [docs/examples/postes-exemple.csv](docs/examples/postes-exemple.csv).
- **Import** tab, **Read the phones from FreePBX** box: reads the extensions of FreePBX through its
  GraphQL API (API module, read only), with the same preview and confirmation. FreePBX gives neither
  MAC nor IP address: phones are matched by extension (key `freepbx:<extension>`), and a phone
  already imported from a CSV file with the same extension is completed, not duplicated.
- **Import** tab, **Read the registered phones from Asterisk** box: reads the PJSIP contacts of
  Asterisk (bare or under FreePBX) through the AMI, read only (Login, PJSIPShowContacts, Logoff, no
  other action): IP address, SIP User-Agent (manufacturer, model and firmware of the usual brands:
  Yealink, Poly, Cisco, Grandstream, Snom, Mitel, Fanvil), registration. Matched by the key
  `asterisk:<endpoint>` then by extension: a phone imported from FreePBX or a CSV file is completed,
  and a manufacturer or model already filled in GLPI is never replaced.
- **Import** tab, **Read the phones from Wazo Platform** box: reads the devices of Wazo through its
  REST API (wazo-auth token, then `GET` of the devices, lines and users of wazo-confd, no other
  request): MAC address, IP address, serial number, manufacturer, model, firmware, with the
  extension and the user (by email address) of the first line of the device. Matched by the key
  `wazo:<device>` then by MAC address: a phone imported from a CSV file is completed. A line without
  a device (WebRTC, softphone) is not a phone and is ignored.
- **Import** tab, **Read the phones from 3CX** box (version 20 or later): reads the SIP phones of 3CX
  through its Configuration API (API client token, then `GET /xapi/v1/SipDevices` and
  `GET /xapi/v1/Users`, no other request): MAC address, IP address, manufacturer, model, firmware
  and User-Agent, with the extension of the phone and the 3CX user of that extension (by email
  address). Matched by the key `3cx:<device>` then by MAC address: a phone imported from a CSV file
  or another IPBX is completed.
- **Import** tab, **Read the phones from Yeastar P-Series** box (Appliance, Software and Cloud editions):
  reads, through the API of Yeastar, the phones of its **Auto Provisioning** list (`phone/search`: MAC
  address, manufacturer, model, firmware, extensions) and the extensions (`extension/list`: number, name,
  email address, IP address of the registered SIP phone). An extension registered on a SIP phone that is
  not in that list is added without a MAC address; an extension without a SIP phone online (Linkus client
  only) is reported, not created. Matched by the key `yeastar:<extension>` then by MAC address. The API
  gives neither the User-Agent nor the serial number, and the private IP address of a phone only when it was
  found by PnP (never with the Cloud Edition, where the address seen is the one it registers from).
- **Import** tab, **Read the phones from Cisco CUCM** box (**experimental**: built from the documentation of
  Cisco, not yet confirmed on a real CUCM; feedback is welcome in the issues): reads through AXL
  (`listPhone`) the `SEP<MAC address>` devices (model, description, owner), then through RisPort70
  (`selectCmDeviceExt`) their registration, IP address and firmware, in batches of 1000 and at most 15
  requests per minute. The extension comes from RisPort70, otherwise from `getPhone` (first line, 500
  phones at most per reading; the preview says how many are left without extension). Matched by the key
  `cucm:<device>`, then by MAC address, then by extension when a single phone has it and the phone of GLPI
  has no MAC address. An unregistered phone keeps its last IP address and last registration, then becomes
  absent. If RisPort70 fails, the phones are still read and the preview says so. Softphones (Jabber) and
  gateways are not read.
- **Import** tab, **Phones found in the network inventory** box: the **unmanaged assets** of GLPI
  (`Unmanaged`, filled in by the network discovery) whose MAC address starts with a prefix of an IP
  phone manufacturer, with IP address, switch port and last seen date. Tick the ones that are phones
  (100 at most at a time), check the preview, confirm: nothing is converted without confirmation, and a
  line that changed since the preview is refused. The conversion is the one of GLPI: the phone keeps the
  network ports, connections, IP addresses and history. If a phone already has this MAC address, it is
  completed (empty fields only), receives the ports and the history, and no second phone is created; if
  it is already connected to another switch port, its connection is kept. A prefix gives the
  **manufacturer of the network card, not the type of device**: the manufacturers marked "To check"
  (Cisco, Avaya, Grandstream, Alcatel-Lucent Enterprise) also make switches, access points or gateways.
  Rights needed: update on the plugin, update on the unmanaged asset, and creation of a phone in its
  entity (or update of the known phone). An asset that GLPI already identified as another type is not
  listed.
- **Import** tab, **Preview the trunks and public numbers** button (FreePBX, Wazo, 3CX and Yeastar boxes, when the
  **Read the trunks and public numbers** option is ticked in the tab of the source; off by default):
  after the preview and the confirmation, each SIP trunk and each public number (DID) becomes a **line**
  of GLPI, with a line type created at the first import (it can be renamed). A line is matched by the key
  of the source, then by its number in the chosen entity. On a known line, only the operator and the user
  are written, and only when they are empty or come from the last import: a value entered by hand is
  always kept. A number that is no longer in the source is reported, never deleted. The scheduled import
  does not read the trunks or the numbers.

  | Source | Trunks | Numbers and destination | Number to trunk link |
  | --- | --- | --- | --- |
  | FreePBX | no (not in its API) | inbound routes | no |
  | Wazo | yes, with their status | yes | no |
  | 3CX | yes, with their status and simultaneous calls | yes, destination during office hours | yes |
  | Yeastar | yes, with their status | inbound routes, destination during business hours (or of the first time period) | yes, when the route has a single trunk |

- **Numbers** tab (shown once an option is ticked or a line is known): trunks and public numbers with
  operator, destination, user, contracts linked to the line and status, those to check first (no
  destination, unknown extension, no longer in the source, trunk not connected), filters and a CSV
  export. The IPBX does not give the operator: it is set when the name of a **line operator** of GLPI is
  in the name or host of the trunk, otherwise choose it on the line of the trunk; with 3CX and Yeastar, its numbers
  take it at the next import.
  With FreePBX and Wazo, which do not link a number to a trunk, choose it on the line of each number.
- **Import log** tab: who imported which file, when, and the refused lines; each import is marked
  "manual" or "automatic".
- **Scheduled import** (block of each source tab in the plugin configuration, disabled by default): a
  GLPI automatic action reads the IPBX every 1 to 168 hours, without preview. On a known phone, only
  the IP address, firmware, SIP User-Agent and last registration are updated; nothing is renamed or
  deleted; unknown values are ignored. New phones are listed "to confirm" (import them from the Import
  tab), or created in the entity of the source when the option is checked. Phones of another entity
  (sub-entities excepted) are not changed. A failing source is recorded in the log, changes no phone,
  and their presence stays computed at the date of the first failure. Optional notification (Setup >
  Notifications, type "IPBX import"). The automatic actions of GLPI must be running (preferably from
  the system cron).
- Phone form, **IPBX** tab: extension, addresses, firmware, last SIP registration and presence.
- **Assets > Phones**: "Telephony inventory" columns and criteria to add to the GLPI list (extension,
  MAC address, IP address, firmware, SIP User-Agent, source, last SIP registration), to filter, sort and export. In the
  **Phones** tab of the plugin, the **See the absent phones in the phone list** button opens this list
  already filtered.
- **IP address and firmware kept up to date in the phone** (Setup > Plugins > Telephony inventory,
  **General** tab, off by default): at each import, manual or scheduled, the address of the network port and
  the **Firmware** component of the phone (**Components** tab) follow the source. Only what the plugin wrote
  is replaced: a value typed in by hand or read by the GLPI inventory is kept. For a manual import, the
  firmware also needs the "Components" right of GLPI. Tools that read this component, such as the
  vulnerability tracking of GRC Manager, then see the firmware of the phones.
- **Setup > Plugins > Telephony inventory**: only the tab of the IPBX in use has to be filled in; after saving,
  the page comes back to that tab. An incomplete address (without `https://`) is refused with the expected form,
  and the connection already saved is kept. **General** tab: delay after which a phone is absent (30 days by
  default), check for new versions; **FreePBX** tab: address, client ID and secret of a FreePBX
  "Machine-to-Machine" API application (scope `gql:core`). The secret is encrypted with the GLPI key
  and never displayed again; unencrypted HTTP is refused unless explicitly allowed. GLPI 12 refuses
  private network addresses by default: for a FreePBX on the local network, add
  `GlpiPlugin\Telephonyinventory\Menu` to `GLPI_SERVERSIDE_URL_ALLOWED_PRIVATE_NETWORKS_CONTEXTS` in
  `config/local_define.php`.

- **General** tab, **Phones found in the network inventory** section: manufacturers searched (untick
  them if needed), other MAC prefixes (one per line, followed by the name of the manufacturer; 6, 7 or 9
  hexadecimal digits) and entities searched, with their sub-entities. The shipped prefixes
  (`data/phone-makers.json`) come from the [public registry of the IEEE](https://standards-oui.ieee.org/),
  organization by organization; the plugin downloads nothing, an update of the registry comes with a new
  version.
- **Asterisk** tab of the same page: host, AMI port (5038, or 5039 with TLS), AMI user and secret
  (encrypted with the GLPI key, never displayed again), TLS with certificate check. In
  `manager.conf`, a dedicated user with `write = system` (required by PJSIPShowContacts),
  `read = system` and a `permit` line for the GLPI server only. Bounded TCP connection (5 s to
  connect, 30 s for the whole exchange).
- **Wazo** tab: address of the Wazo server (without `/api`), wazo-auth user and password (encrypted
  with the GLPI key, never displayed again), optional tenant (UUID, `Wazo-Tenant` header),
  unencrypted HTTP refused unless explicitly allowed. In Wazo, a dedicated wazo-auth user whose
  policy only grants `confd.devices.read`, `confd.lines.read` and `confd.users.read` (for the trunks and
  the public numbers, add `confd.trunks.read`, `confd.incalls.read`, `confd.extensions.read` and, for the
  status of the trunks, `calld.trunks.read`): the plugin
  never calls `/devices/{id}/synchronize` nor `/autoprov`, which change the device. Token requested
  for 5 minutes, not revoked (that would be a write). Same rule as FreePBX for private network
  addresses under GLPI 12.
- **3CX** tab: address of the 3CX web client (without `/xapi`), ID and key of an API client (key
  encrypted with the GLPI key, never displayed again), unencrypted HTTP refused unless explicitly
  allowed. In the 3CX Admin Console, **Integrations > API**: add a client, check **3CX Configuration
  API Access**, choose its department and role (System Owner or System Admin to read the whole
  system; another role limits the reading to its department). 3CX shows the key only once. The
  license must include the Configuration API (8SC or higher, according to the 3CX documentation).
  Same rule as FreePBX for private network addresses under GLPI 12.
- **Yeastar** tab: edition (Appliance, Software or Cloud), address of the web portal of the PBX with its
  port (8088 by default, none for the Cloud Edition), Client ID and Client Secret (encrypted with the GLPI
  key, never displayed again), unencrypted HTTP refused unless explicitly allowed, and always refused with
  the Cloud Edition. In the portal of the PBX, **Integrations > API**: turn on the API, copy both values
  and, if **IP Restriction** is on, permit the address of the GLPI server. Yeastar only accepts **8 access
  tokens at a time**: the plugin asks for one per reading and gives it back at the end, even after a
  failure; if the PBX no longer answers at that moment, the token expires by itself after 30 minutes. Same
  rule as FreePBX for private network addresses under GLPI 12.
- **Cisco CUCM** tab: address of the publisher, HTTPS only (port 8443 by default), version, user and
  password (encrypted with the GLPI key, never displayed, tied to this server). In CUCM: activate **Cisco
  AXL Web Service** (Cisco Unified Serviceability), create a dedicated access control group with only these
  roles, then put a dedicated application user in it:
  - **Standard AXL API Users** and **Standard AXL Read Only API Access**: reading through AXL, no writing
    (since CUCM 11.5, [Cisco documentation](https://developer.cisco.com/docs/axl/authentication/));
  - **Standard CCM Admin Users** and **Standard SERVICEABILITY Read Only**: reading through RisPort70
    ([Cisco documentation](https://developer.cisco.com/site/sxml/help/faq/)).

  Do not give **Standard AXL API Access**, which allows writing. The GLPI server must trust the authority of
  the Tomcat certificate of CUCM: the check is never turned off. The limit of RisPort70 is shared by all
  applications (monitoring included). Same rule as FreePBX for private network addresses under GLPI 12.

Reading Mitel directly awaits a contribution (no test hardware), see issue #26.

## Documentation

- [CHANGELOG.md](CHANGELOG.md) (in French)
- [SECURITY.md](SECURITY.md): reporting a vulnerability.
- Accessibility: [statement](docs/ACCESSIBILITY.en.md).

## Reuse and citation

This plugin is licensed under GPL-3.0-or-later: keep the header of each file and `NOTICE`, and cite
the original project (see `CITATION.cff`).

## License

GPL-3.0-or-later, see [LICENSE](LICENSE).
