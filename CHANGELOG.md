# Changelog

Toutes les évolutions notables de ce projet sont consignées ici.

Le format suit [Keep a Changelog](https://keepachangelog.com/fr/1.1.0/), et ce projet adhère au
[Semantic Versioning](https://semver.org/lang/fr/).

## [Unreleased]

## [1.11.0] - 2027-01-01

### Added

- **Annuler un import.** Un import fait à la main (fichier CSV ou IPBX) s'annule depuis le **Journal des imports**
  pendant 30 jours, après un aperçu :
  - les téléphones créés par l'import sont supprimés, avec leurs ports réseau et leurs lignes devenues inutiles ;
  - les téléphones mis à jour retrouvent leurs anciennes valeurs ;
  - ce qui a été modifié ou relié à autre chose depuis (ticket, contrat, document...) est gardé et listé.

  Le journal note qui a annulé l'import et quand. Les imports faits avant cette version et les imports planifiés ne
  s'annulent pas. Les fabricants, modèles et lieux créés avec l'import restent dans GLPI.

## [1.10.0] - 2026-12-31

### Changed

- **Prise en main** : les écrans s'adressent aussi à une personne qui administre GLPI sans connaître la téléphonie.
  - **Import** : un encadré pour chaque IPBX réglé, puis le fichier CSV avec un exemple ; les IPBX pas encore
    réglés sont réunis dans un seul encadré, et chaque bouton ouvre le bon onglet des réglages.
  - **Aperçu** : seul à l'écran, avec le nombre de téléphones à créer, à mettre à jour ou refusés et les boutons
    avant la liste. Les refus viennent en premier, et ce qui ne change pas est seulement compté.
  - **Réglages** : la page revient sur l'onglet enregistré, et les liens des autres écrans ouvrent directement le
    bon onglet. La liste des fabricants recherchés est repliée.
  - **Pages vides** : un bouton pour importer, ou à qui s'adresser pour un profil en lecture seule.
  - **Journal des imports** : au-delà de cinq lignes, le détail d'un import est replié. Un échec d'import planifié
    est signalé avec un lien vers ce journal.
  - **Firmware** : sans aucune version de référence, la page dit quoi saisir.
  - **Téléphones** : au-delà de 500 lignes, la page le dit et mène à la liste de GLPI.
  - **Listes** : les mêmes contrôles d'accès pour les onglets « Téléphones », « Firmware » et « Hors réseaux connus ».
  - **Vocabulaire** : en français, « téléphone » remplace « poste » partout ; IPBX, extension, trunk et
    enregistrement SIP sont expliqués en tête de page.

### Fixed

- **Adresse d'IPBX saisie sans `https://`** : elle vidait l'adresse et le secret enregistrés, avec le message
  « Réglages enregistrés ». Elle est maintenant refusée sous le champ, et la connexion enregistrée est gardée.
  De même pour un hôte Asterisk ou un tenant Wazo illisible.
- **Fichier vide** : annoncé comme vide, et non plus comme un fichier d'un autre type.

## [1.9.0] - 2026-12-31

### Added

- **Déclaration d'accessibilité** (#97), en français et en anglais : [docs/ACCESSIBILITY.md](docs/ACCESSIBILITY.md).
  Objectif AA (RGAA 4.1, WCAG 2.2), avec ce qui a été vérifié et ce qui ne l'a pas été.

### Fixed

- **Accessibilité des écrans** (#97) :
  - un champ refusé porte son message juste en dessous, relié au champ, et l'onglet qui le contient s'ouvre.
    Avant, un nombre hors limites dans un onglet fermé des réglages bloquait l'enregistrement sans rien dire ;
  - textes d'aide reliés à leur champ, onglets des réglages reliés à leur contenu ;
  - un titre par page, dans l'onglet du navigateur aussi, et des titres sans saut de niveau ;
  - encadré d'aide utilisable avec la barre d'espace, focus plus visible, tableaux larges atteints au clavier ;
  - plus de défilement horizontal de la page **Import** sur un écran de 320 px ;
  - liens soulignés, icônes décoratives ignorées par les lecteurs d'écran, tableaux nommés, et raison écrite
    quand un équipement ne peut pas être coché.

## [1.8.0] - 2026-12-31

### Added

- **Colonnes et critères IPBX dans Parc > Téléphones** (#91) : extension, adresse MAC, adresse IP, firmware,
  User-Agent SIP, source et dernier enregistrement SIP, à afficher, filtrer, trier et exporter dans la liste de
  GLPI. Un bouton de l'onglet **Postes** ouvre cette liste sur les seuls postes absents. Visibles avec le droit
  de lecture du plugin.
- **Adresse IP et firmware tenus à jour dans la fiche du téléphone** (#92), réglage de l'onglet **Général**
  désactivé par défaut : à chaque import, manuel ou planifié, adresse du port réseau et composant **Firmware**
  de GLPI. Seules les valeurs écrites par le plugin sont remplacées ; une valeur saisie à la main ou lue par
  l'inventaire de GLPI est gardée. Les outils qui lisent ce composant, comme le suivi des vulnérabilités de
  GRC Manager, voient alors le firmware des téléphones.

## [1.7.1] - 2026-12-31

### Fixed

- **Textes illisibles dans les palettes sombres de GLPI** (#87). Aide des formulaires, textes et boutons de
  couleur, étiquettes et fonds clairs des écrans du plugin suivent maintenant le thème, en palette sombre
  comme en palette claire. Les écrans de GLPI ne sont pas modifiés.

### Changed

- Contrôles communs de l'intégration continue en version 1.20.0 (glpi-plugin-security).

## [1.7.0] - 2026-12-30

### Added

- **Cisco CUCM** (#52), **expérimental** : nouvelle source de l'onglet **Import**, en lecture seule, avec
  aperçu et import planifié. Téléphones (modèle, description, propriétaire, extension) par AXL, puis
  enregistrement, adresse IP et firmware par RisPort70, dont la limite de requêtes est respectée. Si
  RisPort70 échoue, les téléphones sont lus quand même et l'aperçu le dit. Mot de passe chiffré, HTTPS
  exigé. Construite sur la documentation de Cisco, sans CUCM réel : vos retours sont attendus.

### Changed

- Configuration : les versions de firmware de référence passent dans l'onglet **Général**, section
  **Firmware**, pour garder 7 onglets.
- Aperçu et journal : une information que la source n'a pas donnée est dite à part et n'est plus comptée
  parmi les postes refusés.

## [1.6.1] - 2026-12-30

### Changed

- **Trunks et numéros publics** (#55) : l'aperçu de l'import et l'onglet **Numéros** disent ce que la source
  ne donne pas. FreePBX n'expose pas ses trunks, et ni FreePBX ni Wazo ne relient un numéro à un trunk :
  la colonne Trunk affiche « Non donné par la source » au lieu d'un tiret, et l'opérateur est à choisir sur
  la ligne de chaque numéro.

## [1.6.0] - 2026-12-30

### Added

- **Yeastar série P** (#54), éditions boîtier, logicielle et cloud : nouvelle source de l'onglet
  **Import**, en lecture seule, avec aperçu et import planifié. Téléphones de la liste Auto Provisioning
  (adresse MAC, fabricant, modèle, firmware), extensions (numéro, nom, adresse e-mail, adresse IP du
  téléphone SIP enregistré) et, si l'option est cochée, trunks et numéros des routes entrantes. Client
  Secret chiffré, HTTPS exigé (HTTP sur choix explicite, jamais avec l'édition cloud). Yeastar n'accepte
  que 8 jetons d'accès à la fois : le plugin rend le sien à la fin de chaque lecture.

### Changed

- Configuration : version et licence en bas de l'onglet **Général**, l'onglet « À propos » est retiré pour
  garder 7 onglets.

## [1.5.0] - 2026-12-30

### Added

- **Trunks SIP et numéros publics (SDA)** (#55) : lus dans FreePBX, Wazo et 3CX, ils deviennent des
  lignes (`Line`) de GLPI, avec leur destination (extension, file, menu vocal…), leur opérateur, leur
  utilisateur et leurs contrats. Option **désactivée par défaut**, à cocher dans l'onglet de chaque
  source ; import sur demande, toujours après un aperçu. Nouvel onglet **Numéros** avec filtres et export
  CSV : numéros sans destination, dirigés vers une extension inconnue ou disparus de la source. Une
  valeur saisie à la main n'est jamais remplacée, une ligne n'est jamais supprimée. FreePBX ne donne que
  les routes entrantes (pas les trunks). Rien n'est envoyé à l'IPBX, et les mots de passe des trunks ne
  sont ni demandés ni enregistrés.

## [1.4.0] - 2026-12-30

### Added

- **Téléphones repérés dans l'inventaire réseau** (#49) : l'onglet **Import** liste les actifs non gérés
  de GLPI dont l'adresse MAC commence par un préfixe (OUI) d'un fabricant de téléphones IP, avec
  l'adresse IP, le port du commutateur et la date de dernière vue. Conversion **proposée** en
  téléphone, un par un ou par lot, toujours après un aperçu, par la conversion de GLPI : ports réseau,
  liaisons et historique conservés. Un téléphone déjà connu avec la même adresse MAC est complété, pas
  dupliqué. Préfixes extraits du registre public de l'IEEE et livrés avec le plugin (aucun
  téléchargement) ; fabricants, préfixes ajoutés et entités concernées dans l'onglet **Général** de la
  configuration. Un fabricant qui vend aussi d'autres équipements (Cisco, Avaya, Grandstream,
  Alcatel-Lucent Enterprise) est marqué « À vérifier ».

## [1.3.1] - 2026-12-30

### Changed

- Connexions aux IPBX : le secret enregistré reste lié à son serveur ; le saisir de nouveau quand l'hôte, le
  port ou le protocole change. Les connexions existantes continuent sans nouvelle saisie.

## [1.3.0] - 2026-12-29

### Added

- **Postes enregistrés depuis une adresse publique ou un réseau inconnu** (#56) : l'adresse IP du
  dernier enregistrement de chaque poste est classée (réseau IP déclaré dans GLPI, plage de
  télétravail autorisé, plage locale non déclarée, **adresse publique**, inconnue), en IPv4 et IPv6,
  par calcul seul (aucune résolution ni géolocalisation). Badge sur la liste des postes et l'onglet
  **IPBX** ; onglet **Hors réseaux connus** avec filtres et export CSV ; plages de télétravail dans
  l'onglet **Général** de la configuration (section **Réseaux**) ; notification GLPI facultative, après un import
  manuel ou planifié, quand un poste apparaît depuis une adresse publique. Sans réseau déclaré, seules
  les adresses publiques sont signalées. Rien n'est envoyé à l'IPBX ni aux téléphones.

## [1.2.0] - 2026-12-29

### Added

- **Firmware de référence par modèle et postes en retard** (#51) : version, date et lien https de la
  note de version saisis par modèle de téléphone dans l'onglet **Firmware** de la configuration ;
  onglet **Firmware** de Parc > Inventaire téléphonie avec les postes en retard, à jour ou inconnus,
  filtres modèle, lieu, entité et état, export CSV protégé contre les formules. Deux versions
  d'écritures différentes ne sont pas devinées : « inconnu ». Ticket de mise à jour proposé par
  modèle, créé sur clic seulement avec le droit de créer un ticket, un seul ouvert par modèle ;
  rien n'est envoyé à l'IPBX ni au téléphone.
- **Import planifié des sources IPBX** (#50) : une action automatique GLPI par source (FreePBX,
  Asterisk, Wazo, 3CX), désactivée par défaut, réglée dans l'onglet de la source (fréquence, entité,
  création des nouveaux postes, notification). Sans aperçu : seuls l'adresse IP, le firmware, le
  User-Agent et le dernier enregistrement des postes connus sont mis à jour, les nouveaux postes sont
  listés « à confirmer » tant que leur création n'est pas cochée, rien n'est renommé ni supprimé. Une
  source en échec ne modifie aucun poste et ne les fait pas passer « absents ». Le journal distingue
  les imports automatiques et manuels ; notification GLPI facultative en cas d'échec ou de postes à
  confirmer. Deux imports n'écrivent jamais en même temps.
- **PHPStan niveau 6** contre GLPI 11 et 12 : `phpstan.neon`, `tools/phpstan.sh` et job `phpstan` de la CI (parime/glpi-plugin-security#88).

### Security

- **Contrôles de sécurité communs v1.18.1** (parime/glpi-plugin-security#62) : images Docker de la
  CI tirées avec miroir et relances (action `docker-pull`), et seuil du cliquet de couverture
  (`.github/coverage-baseline.txt`, 92,9 %).
- **Contrôles de sécurité communs v1.17.0** (depuis v1.16.1, parime/glpi-plugin-security#62) :
  cliquet de couverture des tests (la couverture globale, tests unitaires et d'intégration, ne peut
  plus passer de plus de 0,5 point sous le seuil `.github/coverage-baseline.txt`, qui ne fait que
  monter), OpenSSF Scorecard (`.github/workflows/scorecard.yml`), rapport qualité joint à chaque
  version publiée (couverture, notes SonarQube Cloud, PHPStan, tests, Scorecard, contrôles du
  commit), badges OpenSSF Scorecard dans les README.
- **Contrôles de sécurité communs v1.16.1** (depuis v1.15.2) : contrôle `secured` des secrets
  chiffrés dans un vrai GLPI, archive publiée sans documents internes ni consignes d'assistants
  de code, badge Weblate signalé, règle Semgrep contre un secret déchiffré écrit dans un fichier,
  téléchargement d'axe-core fiable pour le parcours des pages. Liste blanche commune
  `@documentation` (`heavy-paths` de `security.yml`, job `changes` de `ci.yml`) : une PR de
  documentation seule ne lance plus les contrôles lourds ; le push de `ci.yml` est limité à `main`.
  `AGENTS.md` sort de l'archive publiée (`export-ignore` dans `.gitattributes`), comme l'exige
  désormais le contrôle de l'archive.

### Fixed

- Commentaires CSRF de `front/config.php` et `front/import.php` corrigés, hook `csrf_compliant`
  retiré de `setup.php` : GLPI l'ignore depuis la version 11.0. Le contrôle CSRF reste fait par le
  cœur sur chaque envoi (jeton sous GLPI 11, en-têtes `Origin` et `Sec-Fetch-Site` sous GLPI 12).
  Aucun changement de comportement.

## [1.1.0] - 2026-12-27

### Added

- **Lecture des postes de 3CX** (#36), version 20 et suivantes. Dans l'onglet Import, un clic lit
  les postes SIP de 3CX par son API de configuration (XAPI) : jeton d'un client d'API
  (`POST /connect/token`, `client_credentials`), puis `GET /xapi/v1/SipDevices` et
  `GET /xapi/v1/Users`, page par page, et aucune autre requête. Adresse MAC, adresse IP, fabricant,
  modèle, firmware et User-Agent de chaque poste ; son extension, et le nom et l'utilisateur (par
  son adresse e-mail) de l'utilisateur 3CX de cette extension. 3CX ne donne pas de numéro de série
  dans ces ressources. Rapprochement par la clé `3cx:<poste>` puis par l'adresse MAC. Même aperçu,
  même confirmation (une transaction par lot de 50 postes) et même journal que les autres sources.
  Réglages dans l'onglet **3CX** de la page du plugin : adresse, identifiant du client d'API, clé
  d'API, HTTP non chiffré refusé sauf choix explicite. Testé contre un faux serveur bâti sur la
  documentation officielle de 3CX et sa spécification OpenAPI ; la validation sur un vrai 3CX est
  une **contribution attendue**. 19 chaînes traduites dans les 18 langues.

### Security

- Clé d'API du client 3CX chiffrée par la clé de GLPI, jamais renvoyée au navigateur ; client HTTP
  de GLPI sans redirection ; `$select` ne demande que les champs lus, si bien que le mot de passe
  de l'interface web des postes (`PhoneWebPassword`) et leur lien de provisionnement (`ProvLink`)
  ne quittent jamais 3CX ; aucune action (`Pbx.PushFirmware`, `Pbx.MovePhone`...) n'est appelée
  (#36).

## [1.0.2] - 2026-12-24

### Fixed

- **Import lent** (#40) : confirmer l'import de 12 postes prenait plus de 30 secondes sur une
  instance de test. Chaque écriture de GLPI (téléphone, port réseau, nom réseau, adresse IP, ligne,
  lien, historique) était validée seule, et chaque validation attend l'écriture sur disque. Les
  postes sont désormais écrits par lots de 50 dans une transaction (annulée en cas d'erreur), et
  les fabricants, modèles, lieux, utilisateurs et lignes déjà vus dans l'import ne sont plus
  recherchés à nouveau. Mesures sur GLPI 12 : 12 postes en 2 secondes environ au lieu de 37 à 40,
  200 postes en 21 secondes environ. Pendant l'import, un message d'attente s'affiche et les
  boutons sont désactivés.

### Documentation

- **Présentation du plugin revue** (catalogue des plugins GLPI et README). La description longue du
  catalogue était indentée de 16 espaces, ce que le rendu Markdown du catalogue affiche en bloc de
  code à police fixe : elle est réécrite sans indentation, en sections avec de vraies listes.
  Mots-clés : 12 par langue, alignés FR/EN (VoIP, SIP, import CSV, adresse MAC, gestion de parc).
  README : accroche en tête.
- **Captures d'écran pour le catalogue** (`docs/screenshots/`), prises sur la version publiée
  avec des données fictives (société « Démo SA ») : sources IPBX (FreePBX, Asterisk, Wazo),
  réglage d'une connexion Asterisk, aperçu avant écriture, postes avec leur dernier
  enregistrement SIP, téléphones créés dans GLPI, journal des imports.
- **Catalogue des plugins** : `telephonyinventory.xml` déclare les six captures.

## [1.0.1] - 2026-12-21

### Fixed

- **Droits à la première installation** (#32) : juste après l'activation, aucun profil n'avait les
  droits du plugin, pas même Super-Admin ; le menu restait invisible et les pages répondaient 403.
  La première installation accorde désormais tous les droits du plugin au profil Super-Admin et au
  profil actif de la personne qui installe (menu visible sans se reconnecter) ; les autres profils
  restent sans droit, et une mise à jour ne modifie pas les droits déjà réglés. Une installation
  faite en 1.0.0, où aucun profil n'a le droit, le reçoit de la même façon à la mise à jour.
- Barre d'onglets des pages du plugin (Postes, Import, Journal des imports) : rôles `tablist` et
  `tab` pour les lecteurs d'écran et contraste suffisant des onglets inactifs (repris du modèle de
  plugin). Relevé par le parcours commun des pages, qui atteint ces pages maintenant que
  l'administrateur a le droit dès l'installation.

## [1.0.0] - 2026-12-21

Première version publiée : import CSV, FreePBX, Asterisk et Wazo. La lecture directe de Mitel
attend une contribution (#26).

### Added

- **Publication automatique** : étiquette `vX.Y.Z` posée quand `setup.php` porte une nouvelle
  version dont le CHANGELOG a une section datée (`auto-tag.yml`), puis archive construite par
  `git archive` avec les `.mo` recompilés, installée sur GLPI 11 et 12, publiée avec sa somme
  SHA-256 et une attestation de provenance, et PR du catalogue de la marketplace
  (`telephonyinventory.xml`) ouverte (`release.yml`). Une PR qui touche à la publication lance
  les mêmes contrôles à blanc.
- **Import CSV des téléphones IP, premier lot de l'inventaire téléphonie** (#1). Un export CSV des
  postes de n'importe quel IPBX (séparateur « ; », « , » ou tabulation, en-têtes usuels en français
  ou en anglais, fichiers Windows-1252 acceptés) crée ou met à jour les **téléphones natifs de
  GLPI** : fabricant, modèle, lieu, utilisateur (par adresse e-mail ou identifiant), port réseau avec
  l'adresse MAC et l'adresse IP, ligne GLPI de l'extension. Rapprochement par l'adresse MAC (déjà
  importée, puis port réseau d'un téléphone), puis par le numéro de série : un import relancé ne
  crée aucun doublon. **Aperçu** de ce qui sera créé, modifié, inchangé ou refusé avant toute
  écriture, ligne par ligne avec le motif ; **journal des imports** (qui, quand, quel fichier,
  détail des refus). Une valeur inconnue de la source n'efface rien et le nom d'un téléphone
  existant est gardé ; chaque téléphone trouvé doit être modifiable par l'utilisateur.
  Emplacement : **Parc > Inventaire téléphonie** (onglets Postes, Import, Journal des imports),
  seule entrée de menu du plugin. Onglet **IPBX** sur la fiche du téléphone (extension, adresses,
  firmware, dernier enregistrement SIP, présence). Les postes sans enregistrement SIP depuis
  N jours (30 par défaut, réglable dans la page du plugin) sont **signalés absents**, jamais
  supprimés. Fichier d'exemple fictif `docs/examples/postes-exemple.csv`. Clé du plugin
  `telephonyinventory` à la place de celle du modèle. 67 chaînes traduites dans les 18 langues.
- **Lecture des postes de FreePBX** (#23). Dans l'onglet Import, un clic lit les extensions de
  FreePBX par l'API GraphQL de son module API (jeton OAuth2 `client_credentials`, portée
  `gql:core`, requête `fetchAllExtensions`, lecture seule, jamais les mots de passe des
  extensions), avec le même aperçu, la même confirmation et le même journal que l'import CSV.
  FreePBX ne donne ni adresse MAC ni adresse IP : rapprochement par la clé `freepbx:<extension>`,
  puis par l'extension d'un téléphone déjà importé d'un CSV (seulement si elle est unique). Réglages
  dans l'onglet **FreePBX** de la page du plugin : adresse, identifiant et secret du client, HTTP
  non chiffré refusé sauf choix explicite. Messages d'erreur qui disent quoi faire (identifiants
  refusés, FreePBX injoignable, réseau privé refusé par GLPI 12). Testé contre le faux serveur
  FreePBX de glpi-test-lab, bâti sur la documentation officielle. 23 chaînes traduites dans les
  18 langues.

- **Lecture des postes enregistrés sur Asterisk par l'AMI** (#24). Dans l'onglet Import, un clic
  lit les contacts PJSIP d'Asterisk (seul ou sous FreePBX) : connexion TCP ou TLS à délais bornés,
  `Login`, `PJSIPShowContacts`, `Logoff`, aucune autre action. Adresse IP (ViaAddr derrière un NAT,
  sinon l'URI du contact), User-Agent SIP gardé dans l'onglet IPBX, fabricant, modèle et firmware
  déduits du User-Agent pour les marques courantes, dernier enregistrement pour les postes
  joignables. Même aperçu, même confirmation et même journal que les autres sources ;
  rapprochement par la clé `asterisk:<endpoint>` puis par l'extension (téléphone de FreePBX ou d'un
  CSV complété). Un IPBX ne remplace jamais un fabricant ou un modèle déjà renseigné dans GLPI.
  Réglages dans l'onglet **Asterisk** de la page du plugin. Testé contre le faux serveur AMI de
  glpi-test-lab, bâti sur la documentation d'Asterisk. 23 chaînes traduites dans les 18 langues.
- **Lecture des postes de Wazo Platform** (#25). Dans l'onglet Import, un clic lit les appareils de
  Wazo par son API REST : jeton wazo-auth (`POST /api/auth/0.1/token`), puis `GET` des appareils,
  lignes et utilisateurs (vue `directory`) de wazo-confd, page par page, et aucune autre requête.
  Adresse MAC, adresse IP, numéro de série, fabricant, modèle et firmware de chaque appareil ;
  extension, nom et utilisateur (par son adresse e-mail) de sa première ligne. Rapprochement par la
  clé `wazo:<appareil>` puis par l'adresse MAC ; une ligne sans appareil (WebRTC) est ignorée. Même
  aperçu, même confirmation et même journal que les autres sources. Réglages dans l'onglet **Wazo**
  de la page du plugin : adresse, utilisateur, mot de passe, tenant facultatif, HTTP non chiffré
  refusé sauf choix explicite. Testé contre le faux serveur Wazo de glpi-test-lab, bâti sur les
  spécifications OpenAPI publiées par Wazo.

### Fixed

- Installation rejouée (mise à jour du plugin) : les droits déjà présents ne sont plus ajoutés de
  nouveau, ce qui faisait échouer l'installation sur la clé unique de `glpi_profilerights` ; la
  colonne `user_agent` est ajoutée par migration aux tables existantes (#24).

### Security

- Secret du client FreePBX chiffré par la clé de GLPI (crochet `secured_configs`, rechiffré par
  `security:change_key`, masqué dans l'historique des réglages), jamais renvoyé au navigateur ;
  appels par le client HTTP de GLPI sans redirection (#23).
- Secret du compte AMI d'Asterisk chiffré de la même façon ; identifiant et secret contenant un
  retour à la ligne refusés (ils ajouteraient des champs au message AMI) ; certificat vérifié en
  TLS (#24).
- Mot de passe du compte Wazo chiffré de la même façon, jamais renvoyé au navigateur ; client HTTP
  de GLPI sans redirection ; seules les ACL de lecture `confd.devices.read`, `confd.lines.read` et
  `confd.users.read` sont nécessaires, et les `GET` qui modifient un appareil (`synchronize`,
  `autoprov`) ne sont jamais appelés (#25).

- **Appels HTTP sortants soumis à la liste d'adresses autorisées de GLPI 11**
  (`GLPI_SERVERSIDE_URL_ALLOWLIST`, `Toolbox::isUrlSafe()`), comme les webhooks et flux RSS du cœur :
  une adresse refusée lève une exception sans aucun accès réseau (repris du modèle de plugin, #26).
  Contrôles de sécurité communs v1.15.0 ; `sonar-project.properties` exclu de l'archive publiée.

### Changed

- CI : contrôles de sécurité communs passés à v1.15.1 (workflows `plugin-security.yml` et
  `sonar.yml`, scripts du job `integration` épinglés sur le commit de v1.15.1) ; gettext est
  installé même quand un dépôt tiers du runner GitHub (packages.microsoft.com, 403 sur
  Ubuntu 26.04) fait échouer `apt-get update`.
- **Couverture des tests mesurée par SonarQube Cloud sur tout le code** (repris du modèle de
  plugin) : tests d'intégration dans un vrai GLPI 11 (`tests/Integration`,
  `phpunit-integration.xml.dist`, job `integration` de `ci.yml`, GLPI démarré par le script commun
  `start-glpi.sh`) avec couverture pcov transmise à l'analyse : configuration (valeurs par défaut,
  normalisation à l'enregistrement, retrait à la désinstallation), droit de lecture du menu,
  onglet des droits dans les profils, cache de la version du plugin et client HTTP de GLPI 11 (code
  rendu, jamais levé ; échec réseau levé ; adresse refusée par `GLPI_SERVERSIDE_URL_ALLOWLIST`
  jamais appelée). Analyse SonarQube Cloud déplacée dans le job `sonar` de `ci.yml`
  (`needs: integration`), `.github/workflows/sonar.yml` supprimé ; passe des tests d'intégration
  en français des contrôles communs activée.
- **Tests unitaires du client HTTP de GLPI 12** (`tests/Unit/HttpTest.php`, doublure de
  `Glpi\Toolbox\HttpClient`, sans réseau) : redirections jamais suivies, durée totale bornée (au
  moins une seconde), contexte du plugin transmis au cœur, codes 3xx à 5xx rendus avec leur corps
  et leurs en-têtes, échec réseau levé, normalisation des adresses (port, identifiants, IPv6).
- **CI : analyse SonarQube Cloud** (parime/glpi-plugin-security#62) : fiabilité, sécurité,
  maintenabilité et couverture des tests unitaires, réglages dans `sonar-project.properties`,
  badges qualité dans les README.

### Corrigé

- Accessibilité de l'encadré « Version du plugin » (relevé par le parcours commun des pages, axe-core) :
  badges de version, et badges « information » et « neutre » de `_badge.html.twig` (charte section 8),
  en `bg-*-subtle text-*-emphasis` (contraste suffisant) et lien
  « Voir les versions sur GitHub » souligné, reconnaissable sans la couleur.
- `src/Menu.php` ne redéclare plus `$rightname` : erreur fatale « Type of ...::$rightname must be string »
  en GLPI 12 dès l'activation du plugin ; le droit est vérifié par `canView()` (#2).

### Changed

- CI : contrôles de sécurité communs glpi-plugin-security v1.10.1 (secrets, dépendances, CodeQL, test de mise à jour depuis la version publiée, tests d'intégration en français, parcours de toutes les pages).
- CI : contrôles de sécurité communs glpi-plugin-security v1.9.0 (charte commune et contrôle des menus bloquants par défaut).
- CI : le contrôle « Sécurité commune » ne tourne plus sur chaque push de branche de travail, seulement sur les PR et les branches principales (moins d'exécutions en double et de notifications d'échec).

### Ajouté

- Composant commun « Version du plugin », repris de parime/glpi-plugin-template#12 (#2) : encadré en tête de l'onglet Général de la
  configuration (`templates/_plugin_version.html.twig`, classe `src/PluginVersion.php`, clé du plugin
  et dépôt en paramètres) avec la version installée, la dernière release GitHub et un badge « À jour »,
  « Mise à jour disponible » (notes de version, archive) ou « Dernière version inconnue » avec la raison
  et la date de la dernière vérification réussie. Lecture côté serveur par le client HTTP de GLPI
  (`src/Compat/Http.php`, proxy respecté), délai de 3 s, cache de 12 h, ETag, dernier résultat
  réutilisé en cas d'échec, option pour désactiver. Tests `tests/Unit/PluginVersionTest.php`,
  22 chaînes traduites. Emplacement : Configuration > Plugins > Mon plugin > onglet Général.
- Feuille commune `public/css/telephonyinventory.css`, chargée par `Hooks::ADD_CSS` : classes `bg-X-subtle`,
  `text-X-emphasis` et `border-X-subtle` des douze couleurs nommées de Tabler (blue, azure, indigo,
  purple, pink, red, orange, yellow, lime, green, teal, cyan), en thème clair et sombre, absentes de
  GLPI et de Tabler (badges sans fond sinon). Reprise de GRC. Test `tests/Unit/SubtleColorClassesTest.php`
  (job CI « PHPUnit ») et règle documentée dans la charte, section 8 (#10).
- Charte commune des plugins (`CHARTE.md`), dont les traductions collaboratives (Hosted Weblate).
- Modèle conforme à la charte : classes dans `src/` (`GlpiPlugin\Telephonyinventory\`), une seule entrée de
  menu d'usage, page de configuration en onglets, encadré d'aide, badges, onglets de rubrique,
  18 langues avec msgid en anglais et `.pot`, script des variantes régionales, en-têtes de licence,
  `NOTICE`, `CITATION.cff`, `AGENTS.md`, README français et anglais.
- CI : syntaxe PHP 8.2 à 8.5 et traductions complètes ; contrôles communs v1.7.0.
