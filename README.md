# Inventaire téléphonie pour GLPI

[![Licence: GPLv3](https://img.shields.io/badge/licence-GPLv3-blue)](LICENSE) [![PHP 8.2+](https://img.shields.io/badge/PHP-8.2%2B-777bb4)](setup.php) [![GLPI 11 | 12](https://img.shields.io/badge/GLPI-11%20%7C%2012-green)](setup.php) [![CI](https://img.shields.io/github/actions/workflow/status/parime/glpi-telephony-inventory/ci.yml?branch=main&label=CI)](https://github.com/parime/glpi-telephony-inventory/actions/workflows/ci.yml) [![PHPStan : niveau 6](https://img.shields.io/badge/PHPStan-niveau%206-blue)](phpstan.neon) [![Barrière qualité](https://sonarcloud.io/api/project_badges/measure?project=parime_glpi-telephony-inventory&metric=alert_status)](https://sonarcloud.io/summary/new_code?id=parime_glpi-telephony-inventory) [![Couverture](https://sonarcloud.io/api/project_badges/measure?project=parime_glpi-telephony-inventory&metric=coverage)](https://sonarcloud.io/summary/new_code?id=parime_glpi-telephony-inventory) [![Sécurité](https://sonarcloud.io/api/project_badges/measure?project=parime_glpi-telephony-inventory&metric=security_rating)](https://sonarcloud.io/summary/new_code?id=parime_glpi-telephony-inventory) [![Fiabilité](https://sonarcloud.io/api/project_badges/measure?project=parime_glpi-telephony-inventory&metric=reliability_rating)](https://sonarcloud.io/summary/new_code?id=parime_glpi-telephony-inventory) [![Maintenabilité](https://sonarcloud.io/api/project_badges/measure?project=parime_glpi-telephony-inventory&metric=sqale_rating)](https://sonarcloud.io/summary/new_code?id=parime_glpi-telephony-inventory) [![OpenSSF Scorecard](https://api.scorecard.dev/projects/github.com/parime/glpi-telephony-inventory/badge)](https://scorecard.dev/viewer/?uri=github.com/parime/glpi-telephony-inventory)

<p align="center"><strong>Arrêtez de saisir vos téléphones IP à la main : GLPI les crée et les tient à jour depuis FreePBX, Asterisk, Wazo, 3CX, Yeastar, Cisco CUCM (expérimental) ou l'export CSV de n'importe quel IPBX.</strong></p>

Plugin GLPI (11 et 12) qui tient à jour les **téléphones IP** du parc depuis les IPBX : les téléphones
(modèle, adresse MAC, adresse IP, firmware, extension, utilisateur, dernier enregistrement SIP)
deviennent des objets **Téléphone** natifs de GLPI, sans saisie à la main.

> English version: [README.en.md](README.en.md). Charte commune des plugins :
> [CHARTE.md du modèle](https://github.com/parime/glpi-plugin-template/blob/main/CHARTE.md).

## Principes

- **Lecture seule vers les IPBX** : le plugin lit les téléphones, il ne modifie rien sur l'IPBX.
- **Objets natifs de GLPI** : téléphones (`Phone`), ports réseau avec l'adresse MAC et l'adresse IP,
  lignes (`Line`) des extensions, des trunks SIP et des numéros publics, fabricants, modèles et lieux. Ce que GLPI n'a pas de champ pour
  (firmware, dernier enregistrement SIP) est dans l'onglet **IPBX** de la fiche du téléphone.
- **Imports idempotents avec aperçu** : un téléphone est rapproché par son adresse MAC, puis par son
  numéro de série ; relancer le même import ne crée aucun doublon. Un aperçu montre ce qui sera créé
  ou modifié avant toute écriture, et un journal garde le résultat de chaque import. Un import fait à la main s'annule
  depuis ce journal pendant 30 jours : ce qui a été modifié depuis est gardé.
- **Rien n'est effacé** : une valeur inconnue de la source ne remplace pas celle de GLPI, et le nom
  d'un téléphone existant n'est pas modifié. Un téléphone qui ne s'enregistre plus est **signalé absent**,
  jamais supprimé.
- **Entités et droits respectés** : chaque téléphone trouvé doit être modifiable par l'utilisateur ;
  les nouveaux sont créés dans l'entité choisie.

## Compatibilité

GLPI 11.0 à 12.x ; PHP 8.2 à 8.5 (GLPI 12 : 8.3 à 8.5).

## Installation

Copier le dossier dans `plugins/telephonyinventory` (ou passer par la marketplace), puis
**Configuration > Plugins** : installer et activer. À la première installation, le profil
Super-Admin et le profil de la personne qui installe reçoivent tous les droits du plugin : le menu
est visible tout de suite. Donner ensuite le droit **Inventaire téléphonie** aux autres profils
concernés (onglet du plugin dans **Administration > Profils**) : lecture pour consulter,
modification pour importer. Une mise à jour ne modifie pas les droits déjà réglés.

## Utilisation

- **Parc > Inventaire téléphonie**, onglet **Téléphones** : les téléphones connus, les absents en premier
  (badge orange), avec leur extension, leur utilisateur et leur dernier enregistrement SIP.
- Onglet **Firmware** : compare le firmware de chaque téléphone à la **version de référence de son
  modèle** (saisie dans la configuration du plugin, onglet **Général**, section **Firmware** : version, date, lien https
  vers la note de version). Chaque téléphone est **à jour**, **en retard** ou **inconnu** (avec la
  raison : pas de modèle, pas de référence, firmware non fourni, écritures non comparables), avec
  filtres par modèle, lieu, entité et état, et export CSV. Écritures comparées : nombres séparés par
  des points (Yealink, Poly, Grandstream, Snom…) et écritures Cisco ; deux écritures différentes,
  ou deux familles de matériel Yealink différentes, ne sont jamais devinées. Le nombre de versions
  de retard n'est pas affiché : le plugin ne connaît pas la liste des versions publiées. Pour un
  modèle en retard, un **ticket de mise à jour** est proposé (créé sur clic seulement, avec le droit
  de créer un ticket ; un seul ticket ouvert par modèle). Rien n'est envoyé à l'IPBX ni au téléphone.
- Onglet **Hors réseaux connus** : les téléphones dont le dernier enregistrement vient d'une **adresse
  publique** ou d'une plage locale qu'aucun réseau déclaré ne couvre (télétravail sans VPN, téléphone
  emporté, compte SIP utilisé par un tiers), avec utilisateur, extension, source, filtres et export
  CSV. Réseaux connus : les **réseaux IP** déclarés dans GLPI (Configuration > Intitulés > Réseaux
  IP) des entités lisibles, et les **plages de télétravail autorisé** saisies dans l'onglet
  **Général** de la configuration, section **Réseaux** (une par ligne, IPv4 ou IPv6). Sont locales les plages privées
  (RFC 1918, RFC 4193), CGNAT 100.64.0.0/10, lien local et boucle locale ; une adresse IPv4 projetée
  en IPv6 est traitée comme IPv4 ; une adresse absente ou illisible est « inconnue ». Sans aucun
  réseau déclaré, seules les adresses publiques sont signalées. Notification facultative après chaque
  import, manuel ou planifié, quand un téléphone apparaît depuis une adresse publique (destinataires dans
  Configuration > Notifications, par exemple le groupe responsable de la téléphonie ; sans session,
  les réseaux pris en compte sont ceux de l'entité du téléphone, de ses parentes et de ses
  sous-entités). Aucune action sur l'IPBX, aucune résolution ni géolocalisation d'adresse.
- Onglet **Import** : un encadré par IPBX déjà réglé, puis le fichier CSV ; les IPBX pas encore réglés sont
  réunis dans un seul encadré, qui mène à leur onglet de réglage. L'aperçu dit combien de téléphones seront
  créés, mis à jour ou refusés, et ne liste que ceux-là ; rien n'est écrit avant la confirmation.
- Onglet **Import**, encadré **Importer un fichier CSV** : choisir l'entité et le fichier exporté de l'IPBX,
  vérifier l'aperçu, puis confirmer. Première ligne : noms des colonnes ; séparateur point-virgule, virgule ou tabulation ;
  2 Mo et 5000 téléphones au plus. Colonnes reconnues (en français ou en anglais, sans tenir compte de la
  casse ni des accents) : adresse MAC, numéro de série, nom, fabricant, modèle, firmware, adresse IP,
  extension (« Directory Number », « Poste »), utilisateur (adresse e-mail ou identifiant GLPI), lieu,
  dernier enregistrement. Une adresse MAC ou un numéro de série est obligatoire sur chaque ligne.
  Exemple fictif : [docs/examples/postes-exemple.csv](docs/examples/postes-exemple.csv).
- Onglet **Import**, encadré **Lire les téléphones de FreePBX** : lit les extensions de FreePBX par
  son API GraphQL (module API, lecture seule), avec le même aperçu puis la même confirmation.
  FreePBX ne donne ni adresse MAC ni adresse IP : les téléphones sont rapprochés par leur extension
  (clé `freepbx:<extension>`), et un téléphone déjà importé d'un CSV avec la même extension est
  complété, pas dupliqué.
- Onglet **Import**, encadré **Lire les téléphones enregistrés sur Asterisk** : lit les contacts PJSIP
  d'Asterisk (seul ou sous FreePBX) par l'AMI, en lecture seule (Login, PJSIPShowContacts, Logoff,
  aucune autre action) : adresse IP, User-Agent SIP (fabricant, modèle et firmware des marques
  courantes : Yealink, Poly, Cisco, Grandstream, Snom, Mitel, Fanvil), enregistrement. Rapprochement
  par la clé `asterisk:<endpoint>` puis par l'extension : un téléphone importé de FreePBX ou d'un CSV
  est complété, et un fabricant ou un modèle déjà renseigné dans GLPI n'est jamais remplacé.
- Onglet **Import**, encadré **Lire les téléphones de Wazo Platform** : lit les appareils de Wazo par
  son API REST (jeton wazo-auth, puis `GET` des appareils, lignes et utilisateurs de wazo-confd,
  aucune autre requête) : adresse MAC, adresse IP, numéro de série, fabricant, modèle, firmware,
  avec l'extension et l'utilisateur (par son adresse e-mail) de la première ligne de l'appareil.
  Rapprochement par la clé `wazo:<appareil>` puis par l'adresse MAC : un téléphone importé d'un CSV
  est complété. Une ligne sans appareil (WebRTC, softphone) n'est pas un téléphone et est ignorée.
- Onglet **Import**, encadré **Lire les téléphones de 3CX** (version 20 et suivantes) : lit les téléphones
  SIP de 3CX par son API de configuration (jeton d'un client d'API, puis `GET /xapi/v1/SipDevices`
  et `GET /xapi/v1/Users`, aucune autre requête) : adresse MAC, adresse IP, fabricant, modèle,
  firmware et User-Agent, avec l'extension du téléphone et l'utilisateur 3CX de cette extension (par
  son adresse e-mail). Rapprochement par la clé `3cx:<poste>` puis par l'adresse MAC : un téléphone
  importé d'un CSV ou d'un autre IPBX est complété.
- Onglet **Import**, encadré **Lire les téléphones de Yeastar série P** (éditions boîtier, logicielle et
  cloud) : lit par l'API de Yeastar les téléphones de sa liste **Auto Provisioning** (`phone/search` :
  adresse MAC, fabricant, modèle, firmware, extensions) et les extensions (`extension/list` : numéro, nom,
  adresse e-mail, adresse IP du téléphone SIP enregistré). Une extension enregistrée sur un téléphone SIP
  absent de cette liste est ajoutée sans adresse MAC ; une extension sans téléphone SIP en ligne (client
  Linkus seul) est signalée, pas créée. Rapprochement par la clé `yeastar:<extension>` puis par l'adresse
  MAC. L'API ne donne ni User-Agent ni numéro de série, et l'adresse IP privée d'un téléphone seulement
  s'il a été trouvé par PnP (jamais avec l'édition cloud, où l'adresse vue est celle d'où il s'enregistre).
- Onglet **Import**, encadré **Lire les téléphones de Cisco CUCM** (**expérimental** : construit sur la
  documentation de Cisco, pas encore confirmé sur un CUCM réel ; vos retours sont bienvenus dans les
  issues) : lit par AXL (`listPhone`) les appareils `SEP<adresse MAC>` (modèle, description, propriétaire),
  puis par RisPort70 (`selectCmDeviceExt`) leur enregistrement, leur adresse IP et leur firmware, par lots
  de 1000 à raison de 15 requêtes par minute au plus. L'extension vient de RisPort70, sinon de `getPhone`
  (première ligne, 500 téléphones au plus par lecture ; l'aperçu dit combien restent sans extension).
  Rapprochement par la clé `cucm:<appareil>`, puis par l'adresse MAC, puis par l'extension si un seul
  téléphone la porte et si celui de GLPI n'a pas d'adresse MAC. Un téléphone non enregistré garde sa
  dernière adresse IP et son dernier enregistrement, puis devient absent. Si RisPort70 échoue, les
  téléphones sont lus quand même et l'aperçu le dit. Les softphones (Jabber) et passerelles ne sont pas lus.
- Onglet **Import**, encadré **Téléphones repérés dans l'inventaire réseau** : les **actifs non gérés** de
  GLPI (`Unmanaged`, remplis par la découverte réseau) dont l'adresse MAC commence par un préfixe d'un
  fabricant de téléphones IP, avec adresse IP, port du commutateur et dernière vue. Cocher ceux qui
  sont des téléphones (100 au plus à la fois), vérifier l'aperçu, confirmer : rien n'est converti sans
  confirmation, et une ligne qui a changé depuis l'aperçu est refusée. La conversion est celle de GLPI :
  le téléphone garde les ports réseau, les liaisons, les adresses IP et l'historique. Si un téléphone a
  déjà cette adresse MAC, il est complété (champs vides seulement), reçoit les ports et l'historique,
  et aucun second téléphone n'est créé ; s'il est déjà relié à un autre port de commutateur, sa liaison
  est gardée. Un préfixe donne le **fabricant de la carte réseau, pas le type de matériel** : les
  fabricants marqués « À vérifier » (Cisco, Avaya, Grandstream, Alcatel-Lucent Enterprise) vendent
  aussi des commutateurs, des bornes ou des passerelles. Droits exigés : modification du plugin,
  modification de l'actif non géré, et création d'un téléphone dans son entité (ou modification du
  téléphone déjà connu). Un actif que GLPI a déjà identifié comme un autre type n'est pas listé.
- Onglet **Import**, bouton **Aperçu des trunks et numéros publics** (encadrés FreePBX, Wazo, 3CX et
  Yeastar, si l'option **Lire les trunks et les numéros publics** est cochée dans l'onglet de la source ;
  désactivée par défaut) : après l'aperçu et la confirmation, chaque trunk SIP et chaque numéro public
  (SDA) devient une **ligne** de GLPI, avec un type de ligne créé au premier import (renommable). Une
  ligne est rapprochée par la clé de la source, puis par son numéro dans l'entité choisie. Sur une ligne
  connue, seuls l'opérateur et l'utilisateur sont écrits, et seulement s'ils sont vides ou s'ils viennent
  du dernier import : une saisie manuelle est toujours gardée. Un numéro disparu de la source est
  signalé, jamais supprimé. L'import planifié ne lit pas les trunks ni les numéros.

  | Source | Trunks | Numéros et destination | Lien numéro / trunk |
  | --- | --- | --- | --- |
  | FreePBX | non (absents de son API) | routes entrantes | non |
  | Wazo | oui, avec leur état | oui | non |
  | 3CX | oui, avec leur état et le nombre d'appels simultanés | oui, destination pendant les heures d'ouverture | oui |
  | Yeastar | oui, avec leur état | routes entrantes, destination pendant les heures d'ouverture (ou de la première plage horaire) | oui, si la route n'a qu'un trunk |

- Onglet **Numéros** (affiché dès qu'une option est cochée ou qu'une ligne est connue) : trunks et
  numéros publics avec opérateur, destination, utilisateur, contrats liés à la ligne et état, ceux à
  vérifier en premier (sans destination, extension inconnue, disparu de la source, trunk non connecté),
  filtres et export CSV. L'IPBX ne donne pas l'opérateur : il est repris si le nom d'un **opérateur de
  ligne** de GLPI figure dans le nom ou l'hôte du trunk, sinon le choisir sur la fiche de la ligne du
  trunk ; avec 3CX et Yeastar, ses numéros le reprennent à l'import suivant.
  Avec FreePBX et Wazo, qui ne relient pas un numéro à un trunk, le choisir sur la ligne de chaque numéro.
- Onglet **Journal des imports** : qui a importé quel fichier, quand, et le détail des lignes
  refusées ; chaque import est marqué « manuel » ou « automatique ».
- **Import planifié** (bloc de l'onglet de chaque source dans la configuration du plugin, désactivé
  par défaut) : une action automatique GLPI lit l'IPBX toutes les 1 à 168 heures, sans aperçu. Sur un
  téléphone connu, seuls l'adresse IP, le firmware, le User-Agent SIP et le dernier enregistrement sont
  mis à jour ; rien n'est renommé ni supprimé ; une valeur inconnue est ignorée. Les nouveaux téléphones
  sont listés « à confirmer » (à importer depuis l'onglet Import), ou créés dans l'entité de la source
  si l'option est cochée. Les téléphones d'une autre entité (hors sous-entités) ne sont pas modifiés.
  Une source en échec est inscrite au journal, ne modifie aucun téléphone, et leur présence reste
  calculée à la date du premier échec. Notification facultative (Configuration > Notifications, type
  « Import IPBX »). Les actions automatiques de GLPI doivent fonctionner (de préférence par le cron
  du système).
- Fiche d'un téléphone, onglet **IPBX** : extension, adresses, firmware, dernier enregistrement SIP
  et présence du téléphone.
- **Parc > Téléphones** : colonnes et critères « Inventaire téléphonie » à ajouter à la liste de GLPI
  (extension, adresse MAC, adresse IP, firmware, User-Agent SIP, source, dernier enregistrement SIP), pour
  filtrer, trier et exporter. Dans l'onglet **Téléphones** du plugin, le bouton **Voir les téléphones absents dans la liste des
  téléphones** ouvre cette liste déjà filtrée.
- **Adresse IP et firmware tenus à jour dans la fiche** (Configuration > Plugins > Inventaire téléphonie,
  onglet **Général**, désactivé par défaut) : à chaque import, manuel ou planifié, l'adresse du port réseau
  et le composant **Firmware** du téléphone (onglet **Composants**) suivent la source. Seul ce que le plugin
  a écrit est remplacé : une valeur saisie à la main ou lue par l'inventaire de GLPI est gardée. À l'import
  manuel, le firmware demande aussi le droit « Composants » de GLPI. Les outils qui lisent ce composant,
  comme le suivi des vulnérabilités de GRC Manager, voient alors le firmware des téléphones.
- **Configuration > Plugins > Inventaire téléphonie** : seul l'onglet de l'IPBX utilisé est à remplir ; après
  l'enregistrement, la page revient sur cet onglet. Une adresse incomplète (sans `https://`) est refusée avec
  la forme attendue, et la connexion déjà enregistrée est gardée. Onglet **Général** : délai au-delà duquel un téléphone est absent
  (30 jours par défaut), vérification des nouvelles versions ; onglet **FreePBX** : adresse,
  identifiant et secret d'une application API « Machine-to-Machine » de FreePBX (portée
  `gql:core`). Le secret est chiffré par la clé de GLPI et jamais réaffiché ; HTTP non chiffré
  refusé sauf choix explicite. GLPI 12 refuse par défaut les adresses de réseau privé : pour un
  FreePBX du réseau local, ajouter `GlpiPlugin\Telephonyinventory\Menu` à
  `GLPI_SERVERSIDE_URL_ALLOWED_PRIVATE_NETWORKS_CONTEXTS` dans `config/local_define.php`.

- Onglet **Général**, section **Téléphones repérés dans l'inventaire réseau** : fabricants recherchés
  (à décocher au besoin), autres préfixes MAC (un par ligne, suivi du nom du fabricant ; 6, 7 ou 9
  chiffres hexadécimaux) et entités concernées, avec leurs sous-entités. Les préfixes livrés
  (`data/phone-makers.json`) viennent du
  [registre public de l'IEEE](https://standards-oui.ieee.org/), organisation par organisation ; le
  plugin ne télécharge rien, une mise à jour du registre arrive avec une nouvelle version.
- Onglet **Asterisk** de la même page : hôte, port AMI (5038, ou 5039 en TLS), utilisateur et secret
  AMI (chiffré par la clé de GLPI, jamais réaffiché), TLS avec vérification du certificat. Dans
  `manager.conf`, un utilisateur dédié avec `write = system` (PJSIPShowContacts l'exige),
  `read = system` et une ligne `permit` pour le seul serveur GLPI. Connexion TCP bornée (5 s pour se
  connecter, 30 s pour tout l'échange).
- Onglet **Wazo** : adresse du serveur Wazo (sans `/api`), utilisateur et mot de passe wazo-auth
  (chiffré par la clé de GLPI, jamais réaffiché), tenant facultatif (UUID, en-tête `Wazo-Tenant`),
  HTTP non chiffré refusé sauf choix explicite. Dans Wazo, un utilisateur wazo-auth dédié dont la
  politique n'accorde que `confd.devices.read`, `confd.lines.read` et `confd.users.read` (pour les trunks et
  les numéros publics, ajouter `confd.trunks.read`, `confd.incalls.read`, `confd.extensions.read` et,
  pour l'état des trunks, `calld.trunks.read`) : le plugin
  n'appelle jamais `/devices/{id}/synchronize` ni `/autoprov`, qui modifient l'appareil. Jeton
  demandé pour 5 minutes, non révoqué (ce serait une écriture). Même règle que FreePBX pour les
  adresses de réseau privé sous GLPI 12.
- Onglet **3CX** : adresse du client web de 3CX (sans `/xapi`), identifiant et clé d'un client
  d'API (clé chiffrée par la clé de GLPI, jamais réaffichée), HTTP non chiffré refusé sauf choix
  explicite. Dans la console d'administration de 3CX, **Intégrations > API** : ajouter un client,
  cocher **3CX Configuration API Access**, choisir son département et son rôle (System Owner ou
  System Admin pour lire tout le système, un autre rôle limite la lecture à son département). 3CX
  n'affiche la clé qu'une fois. La licence doit inclure l'API de configuration (8SC ou plus, d'après
  la documentation de 3CX). Même règle que FreePBX pour les adresses de réseau privé sous GLPI 12.
- Onglet **Yeastar** : édition (boîtier, logicielle ou cloud), adresse du portail web de l'IPBX avec son
  port (8088 par défaut, aucun pour l'édition cloud), Client ID et Client Secret (chiffré par la clé de
  GLPI, jamais réaffiché), HTTP non chiffré refusé sauf choix explicite, et toujours refusé avec l'édition
  cloud. Dans le portail de l'IPBX, **Integrations > API** : activer l'API, copier les deux valeurs et, si
  **IP Restriction** est activé, autoriser l'adresse du serveur GLPI. Yeastar n'accepte que **8 jetons
  d'accès à la fois** : le plugin en demande un par lecture et le rend à la fin, même après un échec ; si
  l'IPBX ne répond plus à ce moment, le jeton expire seul en 30 minutes. Même règle que FreePBX pour les
  adresses de réseau privé sous GLPI 12.
- Onglet **Cisco CUCM** : adresse du serveur principal (Publisher), en HTTPS seulement (port 8443 par
  défaut), version, utilisateur et mot de passe (chiffré par la clé de GLPI, jamais réaffiché, lié à ce
  serveur). Dans CUCM : activer **Cisco AXL Web Service** (Cisco Unified Serviceability), créer un groupe
  de contrôle d'accès dédié avec ces seuls rôles, puis y mettre un utilisateur d'application dédié :
  - **Standard AXL API Users** et **Standard AXL Read Only API Access** : lecture par AXL, sans écriture
    (depuis CUCM 11.5, [documentation de Cisco](https://developer.cisco.com/docs/axl/authentication/)) ;
  - **Standard CCM Admin Users** et **Standard SERVICEABILITY Read Only** : lecture par RisPort70
    ([documentation de Cisco](https://developer.cisco.com/site/sxml/help/faq/)).

  Ne pas donner **Standard AXL API Access**, qui permet d'écrire. Le serveur GLPI doit reconnaître
  l'autorité du certificat Tomcat de CUCM : la vérification n'est jamais désactivée. La limite de RisPort70
  est commune à toutes les applications (supervision comprise). Même règle que FreePBX pour les adresses
  de réseau privé sous GLPI 12.

La lecture directe de Mitel attend une contribution (matériel de test absent), voir l'issue #26.

## Documentation

- [CHANGELOG.md](CHANGELOG.md)
- [SECURITY.md](SECURITY.md) : signalement d'une vulnérabilité.
- Accessibilité : [déclaration](docs/ACCESSIBILITY.md).

## Réutilisation et citation

Ce plugin est sous GPL-3.0-or-later : conserver l'en-tête de chaque fichier et `NOTICE`, et citer
le projet d'origine (voir `CITATION.cff`).

## Licence

GPL-3.0-or-later, voir [LICENSE](LICENSE).
