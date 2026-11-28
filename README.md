# ESGA Studio

Application web de création de visuels pour **ESGA Handball (ES Genas Azieu)** : Match day, Résultat, Composition, Classement, Joueur du match, Matchs à domicile — avec gestion du planning, des catégories, de l'effectif, des sponsors et des clubs adverses, export image et légende Instagram.

## Contenu

- `esga-studio/app/index.html` — l'application (fichier autonome, aussi distribué sous le nom `ESGA_STUDIO.html`).
- `esga-studio/esga-studio.php` — extension WordPress qui sert l'application à l'adresse `/studio/` et synchronise les données du club entre appareils (API REST `esga/v1/fb`, protégée par un code d'accès).
- `esga-studio/readme.txt` — notice d'installation de l'extension.

## Construire le zip de l'extension

```sh
zip -r esga-studio-wordpress.zip esga-studio
```

Installation : Extensions > Ajouter > Téléverser, puis Réglages > ESGA Studio pour définir le code d'accès.
