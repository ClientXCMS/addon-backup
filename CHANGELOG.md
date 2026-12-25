# Journal des modifications

Toutes les modifications notables de l'extension Sauvegarde sont consignées ici.

Le format suit [Keep a Changelog](https://keepachangelog.com/fr/1.1.0/) et le projet adhère au [versionnage sémantique](https://semver.org/lang/fr/).

## [1.2.0] - 2026-12-24

### Ajouté

- Les sauvegardes vont vers Google Drive : elles s'y envoient, s'y listent, s'en téléchargent et s'en restaurent, et la durée de conservation s'y applique. Les archives vont dans le dossier choisi, ou dans un dossier `backups` à la racine du Drive.
- Activer un fournisseur Google Drive vérifie ses identifiants et son dossier à l'enregistrement. S'il ne peut pas garder de sauvegarde, un message dit pourquoi.
- Restaurer la base, ou tout restaurer, propose une case « Supprimer aussi les tables créées après cette sauvegarde, avec leurs données ». Cochée, elle remet la base dans l'état où `php artisan migrate` aboutit après la restauration d'une archive antérieure à une mise à jour. Elle est décochée par défaut : ces tables restent alors en place, et un message les nomme.
- L'export de la base se termine par une ligne qui le déclare complet et nomme les tables qu'il laisse de côté. Une archive sans cette ligne (export partiel, export venu d'un autre outil, archive créée jusqu'à 1.1.2) ne supprime aucune autre table, case cochée ou non.

### Corrigé

- Une sauvegarde que le stockage n'accepte pas est notée en échec dans le journal des sauvegardes, avec un message. La cause est écrite dans le journal de l'application, et l'archive temporaire est supprimée du serveur.
- Télécharger ou supprimer une archive aboutit quand un autre fournisseur ne répond pas : la recherche continue chez les suivants, et le journal de l'application nomme celui qui a échoué (`Backup provider not searched`). Si l'archive n'est trouvée nulle part, un message le dit.

### Modifié

- Pour un intégrateur : `BackupService::findAndSetProviderForBackup()` est retirée. `BackupService::getBackup()` cherche chez tous les fournisseurs et garde celui qui a l'archive, à lire par `getDestination()`.
- Quand un fournisseur ne répond pas, le journal de l'application donne la cause sans ses identifiants de connexion. Une adresse saisie avec un nom et un mot de passe (`nom:motdepasse@serveur`) est utilisée sans eux : ils ont leurs propres champs.
- L'export lit toutes les tables dans une seule transaction, telles qu'elles sont à l'instant où il commence : ce qui est écrit pendant la sauvegarde n'est pas dans l'archive.
- La fiche d'un fournisseur ne remplit plus les champs d'identification (nom d'utilisateur, mot de passe, clés, secrets, jeton). Un champ laissé vide garde la valeur enregistrée, un champ rempli la remplace.
- Changer le pilote, l'hôte, le port ou l'endpoint d'un fournisseur demande de saisir à nouveau ses identifiants.
- La configuration d'un fournisseur n'accepte que les champs de son pilote, et chacun est contrôlé : port entre 1 et 65535, endpoint en `http` ou `https`.
- La fiche `backup.json` d'une archive décrit la sauvegarde : identifiant, type, date, adresse du site, sections incluses, connexion et nom du fichier.

### Après la mise à jour

- Aucune migration.
- Un fournisseur Google Drive déjà enregistré : ouvrez sa fiche et enregistrez-la, elle est vérifiée. `CONFIG.md` dit quels accès donner au jeton.
- Lancez une nouvelle sauvegarde : elle seule porte la ligne qui permet de reconnaître les tables créées après elle.
- Conservez la clé de l'application (`APP_KEY`) à part, en lieu sûr : une archive ne la contient pas, et une base restaurée sur un autre serveur en a besoin pour relire ses données chiffrées.
- Une base partagée avec une autre application : la case supprime aussi les tables que cette application a créées depuis la sauvegarde. Laissez-la décochée dans ce cas.

## [1.1.2] - 2026-12-24

### Modifié

- L'extension déclare la permission de ses pages d'administration (`admin.manage_backups`). Avec ClientXCMS 2.18 ou plus récent, le cœur la demande avant d'ouvrir chacune d'elles. Une version plus ancienne ignore cette déclaration, et les pages demandent la permission comme avant.
- Avec ClientXCMS 2.18 ou plus récent, une page des fournisseurs refusée l'est avant d'atteindre l'extension : la ligne `Backup provider action refused` n'est plus écrite dans le journal de l'application.

### Après la mise à jour

- Rien à faire.

## [1.1.1] - 2026-12-24

### Corrigé

- Restaurer la base depuis la page aboutit sur l'installation qui a créé la sauvegarde : la base retrouve l'état de la sauvegarde, structure comprise.
- Avec plusieurs fournisseurs actifs, la tâche planifiée écrit chaque archive sur le stockage de son fournisseur et applique à chaque stockage sa propre durée de conservation. La page liste chaque archive sous le fournisseur qui la garde.

### Modifié

- L'export de la base écrit la structure de chaque table (`DROP TABLE IF EXISTS`, `CREATE TABLE`) avant ses lignes, regroupées en instructions d'un mégaoctet environ. Une archive se restaure après un changement de structure : chaque table de l'archive revient telle qu'elle était, table `migrations` comprise.
- La restauration rejoue l'export par la connexion de l'application : le client en ligne de commande `mysql` n'est plus nécessaire sur le serveur.
- Une archive créée par une version jusqu'à 1.1.0 ne contient que des lignes. Elle se restaure sur l'installation qui l'a créée tant que ses tables ont gardé les mêmes colonnes : elles sont vidées puis remplies dans une seule transaction, et le journal des sauvegardes reste tel qu'il est. Si une table n'a plus le même nombre de colonnes, l'import est annulé et la base reste telle qu'elle était.
- Un import qui échoue affiche un message qui dit si la base est restée telle qu'elle était ou n'est restaurée qu'en partie. La cause est écrite dans le journal de l'application (`Database restore failed`).
- Après un import, le cache de l'application est vidé : les réglages et le catalogue sont relus dans la base restaurée.

### Après la mise à jour

- Aucune migration.
- Lancez une nouvelle sauvegarde : elle seule contient la structure des tables. Une archive plus ancienne reste restaurable tant que ses tables ont gardé les mêmes colonnes. Après une mise à jour qui en a remplacé une par une autre, ne la restaurez pas : ses valeurs iraient dans la mauvaise colonne.
- Avec plusieurs fournisseurs actifs, chaque passage de la tâche planifiée écrivait jusqu'ici toutes ses archives sur le stockage du premier fournisseur traité, et la durée de conservation des autres s'y appliquait. La page liste désormais ces archives sous le fournisseur qui les garde, d'où elles se téléchargent et se suppriment. Pour en restaurer une que le journal attribue à un autre fournisseur, acceptez-la chez celui qui la garde par `php artisan backup:trust <identifiant> --provider=<id>`.
- Une restauration de la base supprime puis recrée chaque table de l'archive : lancez-la à un moment calme. Une table créée après la sauvegarde n'est pas dans l'archive, elle reste en place. Après avoir restauré une archive antérieure à une mise à jour, relancez `php artisan migrate`. Si une migration s'arrête parce que sa table existe déjà, cette table date d'après la sauvegarde : supprimez-la, puis relancez la commande.

## [1.1.0] - 2026-12-23

### Ajouté

- Chaque sauvegarde enregistre l'empreinte SHA-256 de son archive dans le journal des sauvegardes, qu'elle soit lancée depuis la page ou par la tâche planifiée.
- Commande `php artisan backup:trust <identifiant>` : elle affiche l'empreinte d'une archive listée par la page, telle qu'elle est sur le stockage, demande une confirmation, puis l'enregistre. L'option `--provider=<id>` nomme le fournisseur qui garde l'archive, elle est obligatoire quand aucune ligne du journal ne le désigne.

### Modifié

- Une restauration vérifie l'archive avant de l'ouvrir : elle la prend chez le fournisseur de la ligne du journal qui porte son empreinte, puis compare son contenu à cette empreinte. Sans empreinte enregistrée, ou si le contenu a changé, la restauration s'arrête avec un message, sans toucher à la base ni aux fichiers.
- Créer, consulter, modifier et supprimer un fournisseur de sauvegarde demandent la permission « Gérer les sauvegardes », comme la liste et le formulaire de création.
- Une action refusée sur un fournisseur, et une restauration refusée parce que l'archive n'a pas d'empreinte ou a changé, sont consignées dans le journal de l'application (`Backup provider action refused`, `Backup restore refused`), avec l'action ou le motif, l'identifiant du fournisseur ou de l'archive et celui du membre de l'équipe.

### Après la mise à jour

- Une migration ajoute la colonne `checksum` à la table `backup_logs` : avec ClientXCMS 2.18 ou plus récent, la mise à jour de l'extension activée la joue, avec une version antérieure, lancez `php artisan migrate`. Tant que la colonne manque, les sauvegardes continuent sans empreinte et aucune archive ne se restaure depuis la page.
- Les archives créées avant cette version n'ont pas d'empreinte. Lancez une nouvelle sauvegarde. Pour restaurer une archive plus ancienne, une archive venue d'une autre installation ou une archive d'un fournisseur supprimé puis recréé, acceptez-la d'abord sur le serveur par `php artisan backup:trust <identifiant>`. Ajoutez `--provider=<id>` quand le journal ne désigne pas son fournisseur. Ajoutez-le aussi quand la restauration répond que l'archive est introuvable alors que la page la liste : le journal désigne un autre fournisseur que celui qui la garde.
- Accepter une archive chez un fournisseur retire l'empreinte enregistrée pour elle chez les autres : la restauration la prend chez le dernier fournisseur accepté.
- Supprimer un fournisseur supprime son journal, donc les empreintes de ses archives.
- Une base remise à l'état d'une sauvegarde retrouve le journal de ce moment-là : cette archive et les suivantes redemandent `backup:trust`.
