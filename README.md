# Goldofiles

**Version 1.0.0**

Gestionnaire de fichiers pour back-office, pensé pour remplacer KCFinder :
navigation en sous-dossiers, dépôt par bouton ou
glisser-déposer, vignettes, renommage, déplacement, copie et suppression,
insertion dans CKEditor.

- PHP **8.2** minimum, **8.5** recommandé
- Aucune dépendance PHP, aucune dépendance JavaScript
- Interface en français, vues grille et liste, responsive
- Installation par copie de dossier — pas de Composer requis côté projet
- Archive de distribution de 125 Ko, 61 fichiers

## Sommaire

| | |
|---|---|
| [Installation](#installation) | Trois clés obligatoires |
| [Branchement CKEditor](#branchement-ckeditor) | URL et jeton CSRF |
| [Configuration](#configuration) | Ce qui mérite une décision |
| [Confinement par type](#confinement-par-type) | `images/` et `documents/` |
| [Sécurité](#sécurité) | Ce qui est refusé, et pourquoi |
| [Apparence](#apparence) | Charte et police Figtree, non configurables |
| [Interface](#interface) | Vues, dépôt, responsive |
| [Retour à l'utilisateur](#retour-à-lutilisateur) | L'enveloppe `feedback` |
| [Vignettes](#vignettes) | Génération, cache, purge |
| [Tests](#tests) | `php tests/run.php` |
| [Développement](#développement) | Build, icônes, packaging |

## Installation

Décompresser l'archive `goldofiles-<version>.zip` dans le back-office du projet —
elle contient un dossier `goldofiles/` prêt à l'emploi — puis créer la
configuration :

```bash
cp config.example.php config.php
```

`config.php` n'est pas versionné : il contient les chemins du serveur. Trois
clés sont obligatoires — `storage.root`, `storage.url` et `auth`. Le composant
**refuse de démarrer** si `auth` est absent : un gestionnaire de fichiers qui
s'ouvrirait parce que la configuration est incomplète serait le pire des
défauts.

```php
'auth' => static function (): bool {
    require_once dirname(__DIR__, 2) . '/inc/config.php';

    return !empty($_SESSION['user']);
},
```

## Branchement CKEditor

Goldofiles parle le protocole natif de CKEditor 4 (`filebrowser*Url` +
`CKEDITOR.tools.callFunction`). Aucun plugin à installer. Dans `ck-config.js` :

```js
config.filebrowserBrowseUrl = 'goldofiles/browse.php?type=files';
config.filebrowserImageBrowseUrl = 'goldofiles/browse.php?type=images';
config.filebrowserUploadUrl = 'goldofiles/upload.php?type=files';
config.filebrowserImageUploadUrl = 'goldofiles/upload.php?type=images';
```

Les entrées `filebrowserFlash*` de KCFinder n'ont pas d'équivalent : Flash est
mort, le type `flash` n'existe pas dans Goldofiles. Les supprimer de la config.

### Jeton CSRF pour le dépôt depuis l'éditeur

Le dépôt par le bouton « Envoyer » de CKEditor exige le jeton CSRF comme toute
autre mutation. CKEditor ne le transmet pas de lui-même : il faut le lui donner.
Sans cela, l'URL de dépôt serait un formulaire ouvert à toute page tierce
visitée par une personne connectée au back-office.

Dans la page du back-office, après l'initialisation de l'éditeur, en supposant
que le jeton est exposé dans une balise `<meta name="csrf-token">` :

```js
CKEDITOR.on('instanceReady', function (evenement) {
    evenement.editor.on('fileUploadRequest', function (requete) {
        const jeton = document.querySelector('meta[name="csrf-token"]').content;

        requete.data.fileLoader.xhr.setRequestHeader('X-Goldofiles-Csrf', jeton);
    });
});
```

À combiner avec `config.filebrowserUploadMethod = 'xhr'`, mode recommandé
depuis CKEditor 4.5. Le passage par la médiathèque (bouton « Parcourir le
serveur ») n'a besoin de rien : elle gère son jeton elle-même.

## Configuration

Voir `config.example.php`, commenté clé par clé. Les points qui méritent une
décision consciente :

| Clé | Défaut | Remarque |
|---|---|---|
| `types.*.extensions` | listes blanches | Une liste déclarée **remplace** celle par défaut, elle ne s'y ajoute pas |
| `types.*.root` | `images` / `documents` | Confine le type à un sous-dossier — voir plus bas |
| `upload.overwrite` | `false` | Un doublon devient `photo-1.jpg` plutôt que d'écraser un média déjà publié |
| `svg` | `sanitize` | Un SVG est un document exécutable — voir plus bas |
| `auth` | *aucun* | Obligatoire |

### Confinement par type

Ouvrir la médiathèque depuis le bouton « image » de CKEditor et pouvoir
descendre dans le dossier des documents n'a pas de sens : on y voit des
fichiers qu'on n'a pas le droit d'y déposer, et le refus n'arrive qu'au dépôt.

Chaque type est donc confiné à un dossier, qui devient sa racine affichée. La
racine de stockage ne contient que ces deux dossiers, et **on ne voit jamais
au-dessus** :

```
storage.root/
├── images/       ← racine du type « images »
└── documents/    ← racine du type « files »
```

```php
'types' => [
    'images' => ['extensions' => 'jpg png gif webp svg', 'root' => 'images'],
    'files'  => ['extensions' => 'pdf doc docx zip',     'root' => 'documents'],
    'tout'   => 'jpg png pdf zip',
],
```

La forme courte — une simple chaîne — déclare un type **sans** confinement,
qui voit toute la médiathèque. Le dossier de confinement est créé au premier
affichage s'il manque.

Le confinement s'applique à **toutes** les opérations, pas au seul affichage :
dépôt, création, renommage, déplacement, copie et suppression sont refusés hors
du périmètre. Confiner l'affichage seul donnerait une barrière décorative — le
chemin d'un dossier hors périmètre reste devinable, et une mutation
l'atteindrait sans rien rencontrer.

## Sécurité

Le composant est écrit en reprenant point par point les failles corrigées à la
main sur KCFinder, pour ne pas les reproduire.

**Aucune protection ne repose sur un `.htaccess`.** C'est une contrainte de
conception, pas un oubli : certains hébergements imposent `AllowOverride None`, où un
`.htaccess` d'upload est purement décoratif. Les défenses sont donc dans le
code :

- Liste blanche d'extensions par type, doublée d'une liste noire en défense
  secondaire — pour qu'un `php` ajouté par mégarde dans `types.files` ne se
  traduise pas directement par une exécution de code.
- Un nom déposé est réduit à **une seule extension** : `note.php.jpg` devient
  `note-php.jpg`. Le vecteur des extensions multiples derrière un `AddHandler`
  disparaît à la source.
- **Le renommage ne peut pas changer l'extension.** Sans cette garde, la liste
  blanche se contourne en deux temps : déposer `charge.txt`, accepté, puis le
  renommer `charge.php`.
- Confinement des chemins vérifié lexicalement *et* via `realpath()`. Les liens
  symboliques sont ignorés au listing comme à la copie.
- Contrôle d'accès **injectable** : le composant ne présume ni d'un Basic Auth,
  ni d'une session maison. Il **refuse de démarrer** sans `auth`.
- **Protection CSRF sur toutes les mutations**, *fail-closed*. C'est la liste
  des actions mutantes qui décide de l'exigence, pas la méthode reçue : une
  action mutante appelée en GET est refusée, jamais exécutée sans contrôle.
- Fichiers servis avec `Content-Type` forcé, `nosniff` et une CSP
  `default-src 'none'; sandbox` — cette dernière neutralise l'exécution de
  script même pour un SVG déposé avant l'installation, donc jamais assaini.
- CSP de l'interface **sans `unsafe-inline`** : les blocs en ligne portent un
  nonce par requête. `frame-ancestors 'self'` plutôt que `X-Frame-Options`, la
  médiathèque étant précisément affichée en iframe par CKEditor.
- Le dossier de cache des vignettes est traité comme inexistant : ni listé, ni
  navigable, ni modifiable depuis l'interface.

L'ordre des gardes est fixé une fois pour toutes dans `App::handle()` et vaut
d'être lu comme tel :

```
authentification → méthode HTTP → CSRF → confinement → permission → action
```

Les points d'entrée publics ne font qu'instancier `App` : aucun ne peut oublier
un contrôle par distraction.

### SVG

Un SVG contient du JavaScript qui s'exécute sur le domaine du site dès que la
victime ouvre son URL directement. C'est la faille restée ouverte dans KCFinder,
où l'extension était conservée pour raison métier.

Trois politiques, réglées par la clé `svg` : `sanitize` (accepté et nettoyé au
dépôt, par défaut), `deny` (refusé), `allow` (accepté tel quel — à ne choisir
qu'avec une raison explicite).

### Ce qui est refusé au dépôt

| Contrôle | Exemple attrapé |
|---|---|
| Liste blanche d'extensions par type | `document.exe` dans `images` |
| Liste noire, défense secondaire | `php` autorisé par erreur dans `types.files` |
| Type MIME réel ≠ extension | archive ZIP renommée `.pdf` |
| Type MIME dangereux, quelle que soit l'extension | script PHP ou HTML nommé `photo.jpg` |
| Dimensions d'image | PNG annonçant 25 000 × 25 000 pixels — quelques octets sur le disque, processus à terre à la vignette |
| Structure SVG | entités XML, DOCTYPE à sous-ensemble interne, racine autre que `<svg>` |
| Dossier de destination | dépôt vers un chemin inventé — sans ce contrôle, `mkdir` récursif contournait la permission `dirs.create` |
| Confinement par type | dépôt, renommage ou suppression hors de la racine du type |

## Apparence

L'interface suit la charte graphique de Manu Lasnier, définie dans
`_dev/less/_var.less` : une palette tirée du bleu du logo, beaucoup de blanc,
le bleu en accent.

| Variable | Valeur | Rôle |
|---|---|---|
| `@bleu-ml` | `#135286` | couleur principale, boutons, dossiers |
| `@bleu-profond` | `#0f3d63` | survol |
| `@bleu-lumiere` | `#1c619d` | focus clavier, messages d'information |
| `@encre` | `#1d1d1b` | texte |
| `@gris` | `#6b7280` | texte secondaire, pictos |
| `@ligne` | `#e5e7eb` | bordures |
| `@fond-alt` | `#f5f7fa` | fond de l'espace de travail et du panneau latéral |
| `@fond` | `#fff` | barres, cartes, dialogues |

Le `@bleu-pale` de la charte n'est pas utilisé : le gris n'y atteint pas le
contraste minimal, et le panneau latéral porte du texte gris.

Ce n'est pas configurable par projet : l'apparence se modifie dans le LESS,
suivi d'une recompilation.

Le texte est en Figtree, en 400 et 600. La police est hébergée dans
`dist/fonts/` (sous-ensemble latin, environ 23 Ko), et non chargée depuis
Google Fonts : la politique de sécurité du composant interdit les ressources
externes, et l'auto-hébergement évite de transmettre l'adresse des visiteurs à
un tiers. Les fichiers viennent du paquet npm `@fontsource/figtree`, sous
licence SIL Open Font License 1.1 ; `npm run build:polices` les recopie.

## Interface

Vue grille ou liste, mémorisée d'une session à l'autre. Sélection au clic,
double-clic pour entrer dans un dossier ou insérer un fichier. Dépôt par le
bouton ou par glisser-déposer depuis le bureau, avec barre de progression.
Déplacement en glissant une entrée sur un dossier de l'arborescence. Filtre
sur le contenu du dossier courant.

Le dépôt par lot est **tolérant** : le refus d'un fichier n'annule pas celui
des autres, et le bandeau détaille ce qui a été refusé et pourquoi. Une
sélection de vingt images qui échoue entièrement parce que la dernière est trop
lourde serait pénible.

En responsive, deux paliers :

| Sous 900 px | Sous 640 px |
|---|---|
| boutons en icônes seules | bouton grille/liste **masqué** |
| champ de filtre resserré | vue liste imposée |
| panneau latéral masqué | champ de filtre masqué |

Le bouton de bascule est masqué plutôt que laissé inopérant — une commande
visible qui ne fait rien est plus déroutante que son absence. La préférence
d'affichage du bureau est mémorisée à part de la vue effective : en repassant
au large on retrouve la grille, pas la liste héritée du mobile.

## Retour à l'utilisateur

Toute réponse de l'API porte un objet `feedback`, **succès comme échec** :

```json
{ "ok": true,  "data": { … }, "feedback": { "level": "success", "message": "Dossier créé." } }
{ "ok": false,               "feedback": { "level": "error",   "message": "Un fichier porte déjà ce nom." } }
```

L'interface n'a donc qu'un seul chemin d'affichage : elle lit `feedback` et le
rend en bandeau, sans jamais avoir à déduire quoi dire d'un code HTTP. Aucune
erreur ne peut rester muette à l'écran.

Niveaux : `success`, `info`, `warning`, `error`.

Le message de `feedback` est **toujours** rédigé pour être lu par la personne
qui utilise le back-office. Le détail technique part au journal, séparément —
la distinction est portée par le type `HttpException`, qui transporte les deux
messages sans qu'on puisse les confondre par inadvertance :

| Situation | À l'écran | Au journal |
|---|---|---|
| Fichier non conforme | le message exact — c'est ce qui permet de corriger son geste | rien |
| Refus de sécurité | « Ce fichier a été refusé. » | motif complet |
| Erreur de stockage | message générique | chemin et cause |
| Exception inattendue | message générique | classe, message, fichier, ligne |

Un refus de sécurité ne dit pas *pourquoi* il refuse : l'expliquer donnerait à
l'attaquant le détail du contrôle qu'il vient de heurter.

## Vignettes

Les vignettes sont produites **à la demande** par `api.php?action=thumb`, pas
pendant le listing. Un dossier de deux cents photos jamais ouvert produirait
sinon deux cents redimensionnements avant le premier affichage ; ici la liste
s'affiche tout de suite et les aperçus arrivent au fil de l'eau.

Le cache vit dans le stockage, sous `.goldofiles-cache/`, et **reflète
l'arborescence réelle** :

```
.goldofiles-cache/images/vue.jpg/<condensat>.webp
```

Le condensat porte la date de modification, la taille et les réglages de
vignette : remplacer une image par une autre du même nom, ou changer la taille
configurée, régénère l'aperçu sans purge manuelle. Une vignette périmée ne peut
donc jamais être servie à la place de la bonne.

Le miroir n'est pas cosmétique, il rend la **purge** possible. Elle est
automatique et immédiate, par deux mécanismes complémentaires :

| Événement | Ce qui se passe |
|---|---|
| Suppression, renommage, déplacement depuis l'interface | les entrées du média sont retirées ; sur un dossier, toute sa descendance suit |
| Image remplacée — par l'interface, par FTP, par un script | les variantes obsolètes sont retirées à la génération suivante |
| Réglages de vignette modifiés | idem : l'ancienne taille disparaît à la régénération |
| Copie | rien à purger, la source est inchangée |

Le second mécanisme n'est pas redondant : une image remplacée par FTP, rsync ou
un script du projet ne déclenche aucune action de la médiathèque. La génération
est le seul moment où l'on repasse à coup sûr — c'est donc là que le ménage se
fait. **Un fichier n'a jamais plus d'une variante en cache.**

Avec un condensat à plat, on ne pouvait retrouver ni les entrées d'un fichier
supprimé ni celles d'un dossier, et le cache ne faisait que grossir.

Deux garde-fous côté mémoire : les fichiers de plus de 25 Mo ne sont pas
décodés, et une image dont la trame dépasserait la mémoire allouable est
refusée avant `imagecreatefromstring()`. Ce contrôle ne fait pas doublon avec
celui du dépôt — les fichiers déjà en place avant l'installation ne sont jamais
passés par la validation, et un PNG de quelques octets annonçant
30 000 × 30 000 pixels suffit à faire tomber le processus au simple affichage
d'un dossier.

L'orientation EXIF est appliquée : sans quoi une photo prise à la verticale
apparaît couchée dans la médiathèque alors qu'elle est droite partout ailleurs.

## Tests

```bash
php tests/run.php
```

**85 cas**, aucune dépendance : le harnais tient en quelques fonctions dans
`tests/bootstrap.php`. Ajouter une dépendance Composer pour la seule suite de
tests obligerait chaque poste à installer un `vendor/` avant de pouvoir
vérifier le composant.

Les cas de sécurité y sont figés sous forme de tests de régression, avec le
motif d'attaque en commentaire — c'est le seul moyen de garantir qu'un
durcissement ne se perde pas à la refonte suivante, ce qui est précisément ce
qui est arrivé aux patchs manuels de KCFinder.

## Développement

Les sources d'interface sont dans `_dev/` (LESS, JS, sous-set d'icônes) et ne
sont **pas** déployées, comme tous les dossiers préfixés `_`.

`dist/` est en revanche **versionné** :
Goldofiles est un composant distribué par copie, le projet hôte ne compile pas ses
assets.

### Chaîne de compilation

```bash
cd _dev && npm install && npm run build
```

Compile le LESS vers `dist/css/` et le JavaScript vers `dist/js/`.
`npm run watch` recompile à chaque modification.

Le sous-set d'icônes se régénère à part, et seulement si l'on modifie
`_dev/icones.json` :

```bash
python3 -m venv .venv && .venv/bin/pip install fonttools brotli
PYFTSUBSET=.venv/bin/pyftsubset php _tools/build-icones.php
```

Les icônes viennent de [Tabler Icons](https://tabler.io/icons), sous licence MIT,
installé par `npm install` dans `_dev/`. Le manifeste désigne chaque icône par
son nom Tabler ; le script lit le point de code dans la feuille CSS de la police,
extrait les 39 glyphes utilisés (environ 5 Ko au lieu de 2 Mo) et copie la
notice de licence dans `dist/fonts/`.

### Fabriquer l'archive de distribution

```bash
php _tools/build-paquet.php
```

Produit `_build/goldofiles-<version>.zip` (~125 Ko, 61 fichiers), qui ne contient que ce
qui sert à faire tourner le composant : `src/`, `views/`, `dist/`, les trois
points d'entrée, `config.example.php`, un `VERSION.txt` et les `index.php` de
protection du listing.

Le script fonctionne par **liste blanche** : il énumère ce qui entre, pas ce
qui sort. Une liste d'exclusions laisse passer tout ce qu'on n'a pas pensé à
exclure — le jour où un fichier de secrets apparaît à la racine, il part chez
le client. Il refuse par ailleurs de produire une archive si les assets ne sont
pas compilés, et relit l'archive produite pour vérifier qu'aucun `config.php`,
`tests/` ou `_dev/` ne s'y est glissé.

Sont exclus : `tests/`, `_dev/`, `_tools/`, `_build/`, `README.md`, `CHANGELOG.md`,
`.editorconfig`, `.gitignore`, et surtout `config.php`, qui porte les chemins du serveur et la
fonction d'authentification du projet.

### Mettre à jour le composant dans un projet

Le dossier déployé n'est pas une copie de travail : c'est le résultat d'un
`php _tools/build-paquet.php`. La mise à jour se fait donc en remplaçant le
dossier, **en préservant `config.php`**, qui n'est pas dans l'archive :

```bash
php _tools/build-paquet.php
cp <projet>/admin/goldofiles/config.php /tmp/config.php
rm -rf <projet>/admin/goldofiles
unzip -q _build/goldofiles-<version>.zip -d <projet>/admin
cp /tmp/config.php <projet>/admin/goldofiles/config.php
```

Le `rm -rf` est délibéré : superposer l'archive laisserait derrière elle les
fichiers d'une version antérieure qui n'existent plus.

### Mise à jour depuis la médiathèque

Le numéro de version affiché en pied de médiathèque est un bouton. Il interroge
la dernière release GitHub et, si elle est plus récente, propose de l'installer.
Le composant fait alors lui-même ce que décrit la procédure manuelle : il
remplace ses fichiers par ceux de l'archive, retire ceux qui ont disparu et
garde `config.php`.

Pour que ça marche, la release doit porter l'archive de distribution en pièce
jointe, sous son nom d'origine :

```bash
php _tools/build-paquet.php
gh release create <version> _build/goldofiles-<version>.zip --title "Goldofiles <version>"
```

L'archive des sources du tag n'est jamais utilisée : elle contient les tests et
les outils. Avant d'écrire quoi que ce soit, le composant vérifie l'empreinte
SHA-256 publiée par GitHub, que chaque entrée de l'archive reste dans son
dossier, que la version qu'elle contient est bien celle de la release, et qu'il
a le droit d'écrire partout où il le faudra. Si l'un de ces contrôles échoue,
rien n'est modifié.

Le bouton n'apparaît pas sur une copie de travail (présence de `.git` ou de
`_dev/`), ni quand `update.enabled` vaut `false`. Le serveur web doit pouvoir
écrire dans le dossier du composant ; si ce n'est pas le cas, la médiathèque le
dit et il reste la procédure manuelle. Tant que le dépôt est privé, il faut
renseigner `update.token` avec un jeton GitHub à grain fin, limité à ce dépôt et
en lecture seule sur « Contents ».

## Licence

Copyright (C) 2026 Manu Lasnier.

Goldofiles est un logiciel libre distribué sous licence GNU GPL version 3 ou
ultérieure (GPL-3.0-or-later). Le texte complet est dans [LICENSE](LICENSE).

Les icônes sont un sous-ensemble de [Tabler Icons](https://tabler.io/icons),
de Paweł Kuna, sous licence MIT
([dist/fonts/LICENSE-tabler-icons.txt](dist/fonts/LICENSE-tabler-icons.txt)).
La police Figtree est distribuée sous SIL Open Font License 1.1
([dist/fonts/LICENSE-figtree.txt](dist/fonts/LICENSE-figtree.txt)).
