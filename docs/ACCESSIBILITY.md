# Déclaration d'accessibilité d'Inventaire téléphonie

[English version](ACCESSIBILITY.en.md)

Cette déclaration porte sur le plugin Inventaire téléphonie pour GLPI 11 et GLPI 12 : la page
**Parc > Inventaire téléphonie** et ses six onglets, la page de réglages et ses sept onglets, les onglets du
plugin sur la fiche d'un téléphone et d'un profil. Elle suit
l'issue [#97](https://github.com/parime/glpi-telephony-inventory/issues/97).

## État de conformité

Le niveau **visé** est le niveau **AA** du RGAA 4.1 et des WCAG 2.2. La conformité **n'est pas établie** :
aucun audit des 106 critères du RGAA n'a été mené, et aucun taux n'est donc annoncé.

Ce qui suit vient de **mesures automatiques** et de la relecture de captures d'écran. Ces mesures ne
détectent qu'une partie des défauts possibles : un écran sans défaut mesuré n'est pas forcément conforme.

## Ce qui a été vérifié

Mesures du 31 décembre 2026, GLPI 12.0.2, compte super-administrateur, interface en anglais, données
fictives. 22 écrans : onglets de la page avec leurs filtres, aperçus (fichier CSV accepté et refusé, trunks et
numéros, conversion d'équipements), aperçu expiré, onglets des réglages, onglet **IPBX** d'un téléphone.

| Mesure | Avant | Après |
|---|---|---|
| Écrans sans défaut axe-core, thème clair (`auror`) | 20 sur 22 | 22 sur 22 |
| Écrans sans défaut axe-core, thème sombre (`midnight`) | 20 sur 22 | 22 sur 22 |
| Écrans qui défilent dans les deux sens à 320 px | 6 | 0 |
| Écrans dont un tableau large ne s'atteint pas au clavier | 2 | 0 |
| Pages du plugin sans titre de niveau 1 | 21 sur 21 | 0 |
| Textes d'aide des réglages reliés à leur champ | 0 sur 57 | 57 sur 57 |

- **Écrans vides** (aucun import) : les six onglets n'ont aucun défaut axe-core en thème clair.
- **GLPI 11.0.13**, thème clair : mêmes 22 écrans, aucun défaut axe-core.
- **Zoom de 200 %** : simulé par une fenêtre de 720 px, soit la moitié de 1440 px. Aucun écran ne déborde.
- **Clavier** : la touche Tab parcourt chaque écran. Aucun piège, et le focus est visible sur chaque élément du
  plugin. Les onglets des réglages se parcourent avec les flèches, l'encadré d'aide s'ouvre avec Espace.
- **Erreurs de saisie** : le champ refusé porte `aria-invalid` et un message écrit dessous, relié par
  `aria-describedby`. L'onglet qui le contient s'ouvre et le champ reçoit le focus. Essayé pour un nombre hors
  limites, un secret à ressaisir, des plages, des préfixes MAC et un fichier refusés.
- **Infobulles** : le plugin n'en a pas, les explications sont écrites dans la page.
- **Graphiques** : le plugin n'en a pas.

## Défauts connus

### Dans le plugin

- **Firmware de référence** : une date ou une adresse refusée par le serveur est signalée dans une notification
  de GLPI, sans indiquer la ligne en cause.
- **Onglets de la page Parc > Inventaire téléphonie** : ce sont des liens annoncés comme des onglets. Ils se
  parcourent avec Tab, pas avec les flèches.
- **Compléments posés par script** (`public/js/telephonyinventory-a11y.js`) : sans JavaScript, il manque le lien
  des aides et des erreurs avec leur champ et l'accès au clavier des tableaux qui défilent.

### Dans le cœur de GLPI

Ces éléments ne se corrigent pas dans le plugin. Les mesures excluent l'en-tête, le menu, la barre d'onglets
des fiches et les listes déroulantes select2.

- Onglet du plugin sur un profil : GLPI dessine la grille des droits. Ses cases n'ont pas de libellé relié et un
  en-tête de colonne est vide.
- Bouton « + » des listes déroulantes : inaccessible au clavier dans GLPI 11.
- Menu d'actions et bouton de retour des fiches : focus peu visible.

## Ce qui n'a pas été vérifié

- **Lecteur d'écran réel** (NVDA, JAWS, VoiceOver) : aucun essai. Les liens entre champs, aides et erreurs
  sont contrôlés dans la page, pas à l'écoute.
- **Essai par une personne concernée**, commande vocale, agrandisseur d'écran.
- **Comptes aux droits limités**, et message d'un équipement qui ne peut pas être coché.
- **Autres palettes** de GLPI que `auror` et `midnight`, thème sombre sous GLPI 11, contraste des boutons
  survolés ou enfoncés.
- **Autres navigateurs** que Chromium, autres langues que l'anglais.
- **Colonnes du plugin** dans la liste des téléphones de GLPI, exports CSV, courriels et contenu des tickets.

## Méthode

- **axe-core 4.10.3**, dans Chromium (image Playwright 1.57.0), fenêtre de 1440 x 1000 pixels. Règles WCAG 2.0,
  2.1 et 2.2 A et AA, et bonnes pratiques.
- **En intégration continue** : `tests/Unit/AccessibilityTemplatesTest.php` refuse le retour des défauts corrigés
  dans les gabarits, et `tests/Unit/ScreenContrastTest.php` contrôle les couleurs.

## Signaler un défaut

Ouvrez une issue sur [GitHub](https://github.com/parime/glpi-telephony-inventory/issues) avec l'étiquette
`accessibility`. Indiquez la page, le navigateur et, si vous en utilisez une, l'aide technique (lecteur
d'écran, agrandisseur, commande vocale).
