# Journal des modifications

Toutes les modifications notables de l'extension Sauvegarde sont consignées ici.

Le format suit [Keep a Changelog](https://keepachangelog.com/fr/1.1.0/) et le projet adhère au [versionnage sémantique](https://semver.org/lang/fr/).

## [1.1.0] - 2026-12-23

### Ajouté

- Chaque sauvegarde enregistre l'empreinte SHA-256 de son archive dans le journal des sauvegardes, qu'elle soit lancée depuis la page ou par la tâche planifiée.
- Commande `php artisan backup:trust <identifiant>` : elle affiche l'empreinte d'une archive listée par la page, telle qu'elle est sur le stockage, demande une confirmation, puis l'enregistre. L'option `--provider=<id>` nomme le fournisseur qui garde l'archive, elle est obligatoire quand aucune ligne du journal ne le désigne.

### Modifié

- Une restauration vérifie l'archive avant de l'ouvrir : elle la prend chez le fournisseur de la ligne du journal qui porte son empreinte, puis compare son contenu à cette empreinte. Sans empreinte enregistrée, ou si le contenu a changé, la restauration s'arrête avec un message, sans toucher à la base ni aux fichiers.
- Créer, consulter, modifier et supprimer un fournisseur de sauvegarde demandent la permission « Gérer les sauvegardes », comme la liste et le formulaire de création.
- Une action refusée sur un fournisseur, et une restauration refusée parce que l'archive n'a pas d'empreinte ou a changé, sont consignées dans le journal de l'application (`Backup provider action refused`, `Backup restore refused`), avec l'action ou le motif, l'identifiant du fournisseur ou de l'archive et celui du membre de l'équipe.

### Après la mise à jour

- Lancez les migrations (`php artisan migrate`) : la colonne `checksum` s'ajoute à la table `backup_logs`. La mise à jour depuis la page des extensions ne le fait pas. Tant que la colonne manque, les sauvegardes continuent sans empreinte et aucune archive ne se restaure depuis la page.
- Les archives créées avant cette version n'ont pas d'empreinte. Lancez une nouvelle sauvegarde. Pour restaurer une archive plus ancienne, une archive venue d'une autre installation ou une archive d'un fournisseur supprimé puis recréé, acceptez-la d'abord sur le serveur par `php artisan backup:trust <identifiant>`. Ajoutez `--provider=<id>` quand le journal ne désigne pas son fournisseur. Ajoutez-le aussi quand la restauration répond que l'archive est introuvable alors que la page la liste : le journal désigne un autre fournisseur que celui qui la garde.
- Accepter une archive chez un fournisseur retire l'empreinte enregistrée pour elle chez les autres : la restauration la prend chez le dernier fournisseur accepté.
- Supprimer un fournisseur supprime son journal, donc les empreintes de ses archives.
- Une base remise à l'état d'une sauvegarde retrouve le journal de ce moment-là : cette archive et les suivantes redemandent `backup:trust`.
