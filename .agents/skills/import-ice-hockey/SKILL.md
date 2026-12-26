---
name: import-ice-hockey
description: Cycle complet d'import Hockey sur glace 🏒 — Phase 1 cache (local, via l'extension Chrome), sync serveur, Phase 2 import (serveur o2switch).
---

# Import Hockey sur glace 🏒 — Cycle complet

Fetch Sofascore via l'extension Chrome (local) → sync du cache vers o2switch → import-from-cache sur le serveur. Aucun import en BDD locale.

## Instructions

Exécuter les étapes dans l'ordre. **S'arrêter dès qu'une étape échoue** : ne jamais lancer le sync ou l'import après un fetch raté.

### 0. Prérequis
Demander à l'utilisateur de confirmer que Chrome est ouvert avec l'extension `backend/script/chrome_extension_sofascore/` chargée (la recharger ↻ dans `chrome://extensions` si son code a changé). Ne pas lancer pendant un import tennis ou d'un autre sport : ils utilisent le même port (9998).

Choisir la date du run (`YYYY-MM-DD`, aujourd'hui par défaut) et utiliser **la même** à toutes les étapes : le run peut passer minuit.

L'import se fait en **deux passes** : d'abord les matchs (rapide), pour qu'ils soient en prod avant d'être joués, puis les joueurs et leurs photos (long). La passe B réutilise le cache de la passe A.

### 1. Passe A : matchs, ligues, équipes
Lancer en arrière-plan, sans `| tail` (qui masquerait le code de sortie) :
```bash
cd "/Users/steezy/Projets/auxotracker/backend"
ICE_HOCKEY_FORCE=1 ICE_HOCKEY_PLAYERS=0 ICE_HOCKEY_DATE=YYYY-MM-DD bash script/cache_ice_hockey.sh
```
Continuer seulement si le code de sortie est 0 et que `✅ Ice Hockey Phase 1 (cache) terminée` est affiché. En cas d'interruption, relancer avec la même date : le cache déjà écrit est réutilisé.

Envoyer **sans archiver** (la passe B a besoin du cache) :
```bash
cd "/Users/steezy/Projets/auxotracker/backend"
SKIP_ARCHIVE=1 bash script/send_cache_and_archive.sh ice_hockey_schedule
```
Continuer seulement si `✅ Synchronisation réussie` est affiché, puis importer sur le serveur :
```bash
ssh sc2vagr6376@bouteille.o2switch.net "cd ~/api.auxotracker && php artisan sport:import-from-cache ice-hockey YYYY-MM-DD --force --import-teams --download-logos 2>&1 | tail -30"
```

### 2. Passe B : joueurs et photos
Uniquement les équipes qui jouent ce jour-là. Les photos déjà en base de prod (`players.img`) sont ignorées, celles absentes chez Sofascore le sont pendant 7 jours : le premier run est très long (plusieurs heures), les suivants de plus en plus courts. En arrière-plan :
```bash
cd "/Users/steezy/Projets/auxotracker/backend"
ICE_HOCKEY_FORCE=1 ICE_HOCKEY_DATE=YYYY-MM-DD bash script/cache_ice_hockey.sh
```

### 3. Envoi final (avec archivage) et import
```bash
cd "/Users/steezy/Projets/auxotracker/backend"
bash script/send_cache_and_archive.sh ice_hockey_schedule
```
Si `✅ Synchronisation réussie`, relancer la même commande d'import `ssh` qu'à la passe A (même date).

### 4. Report
Résumer les ligues, équipes, matchs, joueurs et photos créés/mis à jour (sortie du serveur), et signaler toute erreur.

**Important** : `ICE_HOCKEY_TRANSPORT=selenium` (Chrome headless) est bloqué par Sofascore (403 challenge, vérifié le 2026-12-26). La prod n'appelle jamais l'API Sofascore (403), elle lit uniquement le cache synchronisé.

**Script commun** : tous les sports d'équipe passent par `script/cache_team_sport.sh` et suivent ce même déroulé. Toute modification se fait dans ce script, et se répercute dans les skills des 8 sports.
