# Changelog

Toutes les évolutions notables de Goldofiles sont consignées ici.

Le format suit [Keep a Changelog](https://keepachangelog.com/fr/1.1.0/) et le
versionnement suit [SemVer](https://semver.org/lang/fr/).

La version courante fait autorité dans `src/Version.php` — c'est la source
unique, aucun numéro n'est recopié ailleurs.

## [1.0.1] — 2026-12-02

### Modifié

- L'interface reprend la charte graphique de Manu Lasnier : bleus du logo,
  fonds clairs, encre et gris pour le texte, focus clavier en bleu-lumière.
- Le texte passe en Figtree 400 et 600, hébergée dans `dist/fonts/` depuis
  Fontsource (SIL Open Font License 1.1), sans appel à Google Fonts.

## [1.0.0] — 2026-12-02

Première version publique, sous licence GPL-3.0-or-later.

### Ajouté

- Gestionnaire de fichiers pour back-office, branché sur CKEditor 4 par son
  protocole natif, sans plugin : page de rappel historique et réponse JSON
  quand `filebrowserUploadMethod` vaut `xhr`.
- Interface en JavaScript natif : arborescence, fil d'Ariane, vues grille et
  liste, filtre, dépôt par bouton ou glisser-déposer avec barre de
  progression, création, renommage, déplacement, copie et suppression.
- Confinement par type d'ouverture : `types.*.root` enferme un type dans son
  dossier, qui devient sa racine affichée. Le confinement vaut pour toutes les
  opérations, pas seulement pour l'affichage.
- Vignettes générées à la demande, orientation EXIF appliquée, cache qui suit
  l'arborescence réelle et se purge à la suppression, au renommage, au
  déplacement et au remplacement d'une image.
- Dépôt par lot : le refus d'un fichier n'annule pas les autres, et la réponse
  dit ce qui a été refusé et pourquoi.
- Une seule enveloppe de réponse, avec un message affichable en succès comme
  en échec : aucune erreur ne reste muette côté navigateur.
- Mise à jour depuis la médiathèque : le numéro de version en pied d'écran
  vérifie la dernière release GitHub et l'installe après confirmation, en
  gardant `config.php`. L'empreinte SHA-256, les chemins et la version de
  l'archive sont contrôlés avant toute écriture.
- Icônes extraites de Tabler Icons (licence MIT), environ 5 Ko.
- `_tools/build-paquet.php` fabrique l'archive de distribution par liste
  blanche ; `php tests/run.php` lance la suite de tests, sans dépendance.

### Sécurité

- Authentification obligatoire, fournie par le projet hôte : sans fonction
  `auth`, le composant refuse de démarrer.
- Protection CSRF intégrée et *fail-closed* sur toutes les actions mutantes,
  qui exigent aussi POST.
- Chemins confinés à la racine de stockage, par normalisation puis
  `realpath()` ; liens symboliques ignorés.
- Dépôts contrôlés par liste blanche d'extensions par type, liste noire en
  défense secondaire, cohérence entre extension et type MIME réel, taille et
  dimensions des images.
- Noms réduits à une seule extension (`note.php.jpg` devient `note-php.jpg`) et
  renommage interdit de changer l'extension. Aucune protection ne repose sur un
  `.htaccess`.
- SVG assainis par liste blanche, entités et instructions de traitement
  refusées.
- Fichiers servis avec `Content-Type` forcé, `nosniff` et une CSP `sandbox` ;
  interface sans `unsafe-inline`, scripts en ligne portés par un nonce.
- Message affiché et message journalisé séparés par le type : un chemin du
  serveur ne peut pas atteindre le navigateur par inadvertance.
