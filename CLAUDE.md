# Notes pour Claude — auxotracker

Ce fichier remplace la mémoire locale de Claude. Il est versionné pour servir sur toutes les machines.
**Le dépôt est public** : rien de secret ici (tokens, mots de passe, `.env`, noms de serveurs).

## Façon de travailler

- Toujours répondre en français. Le code et les noms techniques restent tels quels.
- Ne jamais committer de secrets ni de données personnelles.
- Les analyses de tipsters (textes et transcriptions pour le futur « tipster IA ») ne vont jamais dans ce dépôt. Elles vont dans le projet séparé `tipster-ia` : un JSON par analyse dans `analyses/`, et la synthèse dans `INFOS_A_CHERCHER.md`.
- Extensions Chrome (Martingale et Sofascore Fetch Bridge) : augmenter `version` dans `manifest.json` à chaque modification, et donner le numéro attendu à l'utilisateur. C'est son seul moyen de vérifier que le rechargement a pris.

## Projet sur un disque exFAT

Le dépôt peut être cloné sur un SSD exFAT (c'est le cas sur le Mac mini, dans `/Volumes/SSD BLACK/auxotracker`). Ce format a quatre limites :

- **Pas de permissions Unix.** Régler `git config core.fileMode false`, sinon Git voit tous les fichiers comme modifiés.
- **Fichiers `._*` créés par macOS.** Les ignorer via `.git/info/exclude`. Les supprimer avec `dot_clean <dossier du projet>`. Ils provoquent l'erreur Git « non-monotonic index » (`._pack-*.idx` dans `.git`) et peuvent être chargés par erreur comme des fichiers PHP.
- **Pas de liens symboliques.** Ne pas en créer dans le projet. `backend/public/storage` n'est pas présent dans ce cas.
- **Projet inaccessible quand le disque est débranché.**

## Déploiement en prod : attention aux permissions

Depuis un disque exFAT, tous les fichiers sont en 700. Un rsync avec `-a` ou `-p` recopie ces droits en prod. Le 2026-12-26, ça a mis toute l'API en 403, et le navigateur l'affichait comme une erreur « blocked by CORS ».

- `backend/script/send_cache_and_archive.sh` utilise `--no-perms` : il est sûr.
- `backend/deploy-o2switch.sh`, `backend/ljdsync` et `SYNC_FULL=1` lisent `OPTIONS="-arvp"` dans `backend/.dploycnf`. Ne pas les lancer depuis un disque exFAT sans retirer le `p`. Même chose pour `frontend/.dploycnf`.
- Après tout envoi en prod, tester l'API : `/api/user` doit répondre 401, pas 403.
- Remise en état côté serveur : `chmod 750` sur le dossier racine de l'API, et 755 sur `storage`, `storage/app` et `storage/app/sofascore_cache`.

## Docker en local

- Les volumes contiennent les bases de données : ne jamais les supprimer.
- Après un nettoyage (`docker builder prune` par exemple), vérifier `docker ps -a`. Le 2026-12-22, tous les conteneurs se sont arrêtés pendant un prune. Les relancer avec `docker start $(docker ps -aq)`.
