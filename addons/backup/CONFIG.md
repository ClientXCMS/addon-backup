# Configuration des Fournisseurs de Sauvegarde

Ce document explique comment configurer chaque type de fournisseur de sauvegarde disponible dans l'addon de backup.

---

## 💡 Concepts Importants : Root vs Sub-folder

Avant de configurer un fournisseur, il est crucial de comprendre la différence entre ces deux réglages :

- **Chemin Racine (Root Path) :** C'est le dossier de base sur votre serveur distant (ex: `/` ou `/var/backups`).
- **Dossier de destination (Sub-folder) :** C'est le sous-dossier **à l'intérieur** de la racine où les fichiers seront stockés. Par défaut, il est réglé sur `backups`.
  - *Astuce :* Si vous voulez sauvegarder exactement à l'endroit défini par le "Chemin Racine", laissez le "Sub-folder" vide.

---

## 💻 1. Local (Stockage sur le serveur actuel)

Utile pour les sauvegardes temporaires ou si vous synchronisez ensuite le dossier manuellement.

- **Root Path :** Le chemin absolu sur votre serveur (ex: `/home/user/backups`). Par défaut : `storage/backups`.
- **Sub-folder :** Le sous-dossier dans ce chemin (ex: `site_web`).

---

## 📁 2. FTP / SFTP

Pour envoyer vos sauvegardes vers un serveur externe.

- **Hôte (Host) :** L'adresse IP ou le nom de domaine du serveur.
- **Utilisateur / Mot de passe :** Vos identifiants de connexion.
- **Port :** 21 pour le FTP, 22 pour le SFTP.
- **Chemin Racine (Root Path) :** Le dossier de départ sur le serveur distant (ex: `/backups`).
- **SSL :** À cocher pour le FTP explicite (FTPS).
- **Sub-folder :** Le sous-dossier utilisé pour ranger les fichiers.

> [!NOTE]
> Le **SFTP** nécessite l'installation du package `league/flysystem-sftp-v3`.

---

## ☁️ 3. S3 (Amazon S3, Minio, DigitalOcean Spaces)

Pour le stockage objet cloud compatible S3.

- **Clé d'accès (Access Key) :** Votre identifiant d'API.
- **Clé Secrète (Secret Key) :** Votre clé secrète d'API.
- **Région :** La région de votre bucket (ex: `us-east-1`, `fr-par`).
- **Bucket :** Le nom de votre bucket.
- **Endpoint (Facultatif) :** À remplir si vous n'utilisez pas Amazon (ex: `https://s3.fr-par.scw.cloud` pour Scaleway).
- **Sub-folder :** Le préfixe (dossier) dans le bucket S3.

---

## 📂 4. Google Drive

Pour sauvegarder sur votre espace Google Drive personnel ou partagé.

- **Client ID / Client Secret :** Un identifiant OAuth créé dans la Google Cloud Console, API Google Drive activée.
- **Refresh Token :** Jeton du compte Google qui garde les archives. Portée `https://www.googleapis.com/auth/drive.file` sans dossier choisi, `https://www.googleapis.com/auth/drive` avec un dossier choisi.
- **Folder ID (Facultatif) :** L'ID du dossier Google Drive où ranger les archives (visible dans l'URL du dossier sur Drive). Sans lui, elles vont dans un dossier `backups` à la racine. Donnez un dossier à chaque installation qui partage le même compte. Sur un Drive partagé, le compte doit pouvoir y supprimer des fichiers.

> [!NOTE]
> Un fournisseur activé est essayé à l'enregistrement : un identifiant refusé ou un dossier inaccessible s'affiche aussitôt. Une archive supprimée l'est définitivement, sans passer par la corbeille.
>
> Une application OAuth externe laissée au statut « Testing » reçoit un jeton valable 7 jours : publiez-la avant de créer le jeton ([documentation de Google](https://developers.google.com/identity/protocols/oauth2)).
