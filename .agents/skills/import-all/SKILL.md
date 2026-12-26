---
name: import-all
description: Importe tous les sports (football, tennis, basketball, baseball, futsal, handball, hockey, rugby, volleyball) — cache local, sync serveur, import serveur.
---

# Import tous les sports — Cycle complet

Tennis d'abord (cycle automatisé, voir `/import-tennis`), puis les 8 sports d'équipe, qui suivent tous le même déroulé (`script/cache_team_sport.sh`, voir `/import-football`). Aucun import des sports d'équipe en BDD locale.

## Instructions

### 0. Prérequis
Demander à l'utilisateur de confirmer que Chrome est ouvert avec l'extension `backend/script/chrome_extension_sofascore/` chargée. Tous les sports utilisent la même connexion : **un seul fetch à la fois**, jamais en parallèle.

Choisir la date du run (`YYYY-MM-DD`, aujourd'hui par défaut) et garder **la même** à toutes les étapes. Lancer chaque étape en arrière-plan : le tout prend plusieurs heures.

### 1. Tennis
```bash
cd "/Users/steezy/Projets/auxotracker/backend"
TENNIS_FORCE=1 TENNIS_TRANSPORT=extension bash script/cache_tennis.sh
```
Sync, import prod et BDD locale se font tout seuls.

### 2. Passe A : matchs, ligues, équipes de tous les sports d'équipe
Chaque sport est envoyé et importé dès que son fetch est fini. Un sport en échec est signalé et sauté, sans envoi ni import.
```bash
cd "/Users/steezy/Projets/auxotracker/backend"
D=YYYY-MM-DD
for s in football basketball handball volleyball ice-hockey rugby futsal baseball; do
  k=${s//-/_}; P=$(echo "$k" | tr a-z A-Z)
  env "${P}_FORCE=1" "${P}_PLAYERS=0" "${P}_DATE=$D" bash script/cache_$k.sh \
    && SKIP_ARCHIVE=1 bash script/send_cache_and_archive.sh ${k}_schedule \
    && ssh sc2vagr6376@bouteille.o2switch.net "cd ~/api.auxotracker && php artisan sport:import-from-cache $s $D --force --import-teams --download-logos" < /dev/null \
    || echo "❌ $s en échec"
done
```

### 3. Passe B : joueurs et photos, puis envoi final avec archivage
Même boucle, sans `_PLAYERS=0` ni `SKIP_ARCHIVE=1`. Très longue au premier run, les photos déjà en prod sont ignorées ensuite.
```bash
cd "/Users/steezy/Projets/auxotracker/backend"
D=YYYY-MM-DD
for s in football basketball handball volleyball ice-hockey rugby futsal baseball; do
  k=${s//-/_}; P=$(echo "$k" | tr a-z A-Z)
  env "${P}_FORCE=1" "${P}_DATE=$D" bash script/cache_$k.sh \
    && bash script/send_cache_and_archive.sh ${k}_schedule \
    && ssh sc2vagr6376@bouteille.o2switch.net "cd ~/api.auxotracker && php artisan sport:import-from-cache $s $D --force --import-teams --download-logos" < /dev/null \
    || echo "❌ $s en échec"
done
```

### 4. Report
Un tableau avec une ligne par sport : statut, ligues, équipes, matchs, joueurs, erreurs.

**Important** : la prod n'appelle jamais l'API Sofascore (403), elle lit uniquement le cache synchronisé.
