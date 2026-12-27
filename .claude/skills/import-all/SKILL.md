---
name: import-all
description: Importe tous les sports (football, tennis, basketball, baseball, futsal, handball, hockey, rugby, volleyball) — matchs de la saison, puis joueurs, puis images, envoyés en prod.
---

# Import tous les sports — import continu

Un seul script pour les 8 sports d'équipe : `backend/script/import_window.sh`. Prévu deux fois par jour, à 1 h et 13 h. Trois étapes, chacune pour tous les sports avant de passer à la suivante :

1. **matches** : aujourd'hui et demain relus (horaires, reports, annulations) ; calendrier restant de la saison de chaque ligue, lu une fois par semaine et par ligue.
2. **players** : classements, et effectifs des équipes qui jouent dans les 7 jours, relus une fois par semaine au plus.
3. **images** : logos et photos qui manquent encore en prod, sans Chrome.

Chaque étape est envoyée et importée en prod sport par sport. Un sport en échec n'arrête pas les autres, ce qui manque est repris au run suivant.

## Instructions

### 0. Prérequis
Chrome ouvert avec l'extension `backend/script/chrome_extension_sofascore/` chargée. Une seule récupération à la fois : pas d'autre import en parallèle.

### 1. Lancer, en arrière-plan
```bash
cd "/Users/steezy/Projets/auxotracker/backend"
bash script/import_window.sh
```
Options :
- `bash script/import_window.sh ice-hockey rugby` : seulement ces sports
- `SQUADS_MAX=0` : tous les effectifs à lire (défaut : 800 par sport et par run)
- `STAGES="matches"` : seulement certaines étapes
- `WITH_TENNIS=1` : lance aussi l'import tennis du jour à la fin (voir `/import-tennis`)

### 2. Report
Lire le dernier `backend/script/logs/import_window_*.log`. Un tableau avec une ligne par sport : matchs créés / mis à jour, joueurs, photos, erreurs. Vérifier que `https://api.auxotracker.fr/api/user` répond 401 (API en service).

**Mémoire** : ce qui a déjà été lu est noté dans `storage/app/sofascore_cache/.window_state_<sport>.json`. Supprimer ce fichier force une relecture complète du sport.

**Important** : la prod n'appelle jamais l'API Sofascore (403), elle lit uniquement le cache synchronisé. Pour un seul sport et un seul jour, les skills `/import-<sport>` restent valables.
