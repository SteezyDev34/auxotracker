#!/bin/bash
set -uo pipefail
# Import continu des sports d'équipe, prévu à 1 h et 13 h. Trois étapes, chacune
# pour TOUS les sports avant de passer à la suivante :
#   1. matchs   : aujourd'hui et demain relus ; calendrier restant de la saison de
#                 chaque ligue, une fois par semaine et par ligue
#   2. joueurs  : effectifs des équipes qui jouent dans les 7 jours, et classements,
#                 une fois par semaine au plus
#   3. images   : logos et photos qui manquent encore en prod
# Chaque étape est envoyée et importée en prod sport par sport. Un sport en échec
# n'arrête pas les autres ; ce qui manque est repris au run suivant.
#
# Usage : import_window.sh [sport...]        (défaut : les 8 sports)
#   SQUADS_MAX=400  effectifs lus au plus par sport et par run (0 = tous)
#   STAGES="matches players images"   étapes à faire
#   WITH_TENNIS=1   lance l'import tennis du jour à la fin

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
cd "$SCRIPT_DIR/.." || exit 1
HOST="sc2vagr6376@bouteille.o2switch.net"
CACHE="storage/app/sofascore_cache"
SPORTS=("$@"); [[ $# -eq 0 ]] && SPORTS=(football basketball ice-hockey handball volleyball rugby futsal baseball)
STAGES="${STAGES:-matches players images}"
SQUADS_MAX="${SQUADS_MAX:-400}"
mkdir -p .locks script/logs
LOG="script/logs/import_window_$(date +%Y-%m-%d_%H-%M-%S).log"
exec > >(tee -a "$LOG") 2>&1
log() { echo "$(date '+%d/%m %H:%M:%S') : $*"; }

# Verrou avec pid : un verrou laissé par un run tué est repris.
LOCK=".locks/import_window.pid"
if [[ -f "$LOCK" ]] && kill -0 "$(cat "$LOCK")" 2>/dev/null; then
    log "⏭️  Un import continu tourne déjà (pid $(cat "$LOCK")), sortie."; exit 0
fi
echo $$ > "$LOCK"; trap 'rm -f "$LOCK"' EXIT
# Le Mac ne doit pas s'endormir pendant le run.
command -v caffeinate >/dev/null && caffeinate -i -w $$ &

DATES=""; for i in 0 1 2 3 4 5 6 7; do DATES="$DATES${DATES:+,}$(date -v+${i}d +%Y-%m-%d)"; done
TODAY="${DATES%%,*}"
FAILED=()
BLOCKED=0   # 1 : Sofascore refuse nos requêtes, ne plus rien lui demander pendant ce run

api_ok() { [[ "$(curl -s -m 20 -o /dev/null -w '%{http_code}' -H 'Accept: application/json' https://api.auxotracker.fr/api/user)" == "401" ]]; }

# envoi SPORT OPTIONS_IMPORT : envoie le cache du sport, l'importe pour chaque date
# présente, puis l'archive. En cas d'échec le cache reste là pour le run suivant.
send() {
    local sport="$1" opts="$2" key="${1//-/_}_schedule" d dates=""
    for d in "$CACHE/$key"/20*; do [[ -d "$d" ]] && dates="$dates $(basename "$d")"; done
    [[ -z "$dates" ]] && return 0
    SKIP_ARCHIVE=1 bash script/send_cache_and_archive.sh "$key" > "$LOG.envoi" 2>&1
    grep -q "Synchronisation réussie" "$LOG.envoi" || { log "❌ $sport : envoi raté"; tail -5 "$LOG.envoi"; return 1; }
    api_ok || { log "⛔ L'API ne répond plus après l'envoi — arrêt"; exit 1; }
    for d in $dates; do
        ssh -o BatchMode=yes "$HOST" "cd ~/api.auxotracker && php -d memory_limit=1G artisan sport:import-from-cache $sport $d --force $opts > ~/import_window.log 2>&1; e=\$?; grep -aE '^(⚽ Matchs traités|✅ Matchs créés|🔄 Matchs mis|👋|✅ Joueurs|🔀|❌ Erreurs|📸 Images)' ~/import_window.log | tr '\n' '|'; echo; exit \$e" < /dev/null \
            || { log "❌ $sport $d : import raté"; return 1; }
    done
    # Importé : ranger en local, et vider la copie du serveur. Entre "matches" et
    # "players", garder le programme d'aujourd'hui et demain (il sert à trouver les
    # classements à lire), sans les calendriers de saison déjà importés.
    local arch="$CACHE/archives/$key/$(date +%Y-%m-%d_%H-%M-%S)"; mkdir -p "$arch"
    for d in $dates; do
        if [[ "$stage" == "matches" && "$STAGES" == *players* && ",${DATES:0:21}," == *",$d,"* ]]; then
            mkdir -p "$arch/$d"
            find "$CACHE/$key/$d" -maxdepth 1 -name 'season_events_*.json' -exec mv {} "$arch/$d/" \;
            ssh -o BatchMode=yes "$HOST" "find ~/api.auxotracker/$CACHE/$key/$d -maxdepth 1 -name 'season_events_*.json' -delete" < /dev/null || true
            continue
        fi
        mv "$CACHE/$key/$d" "$arch/"
        ssh -o BatchMode=yes "$HOST" "rm -r ~/api.auxotracker/$CACHE/$key/$d" < /dev/null || true
    done
}

for stage in $STAGES; do
    log "════ Étape $stage"
    for sport in "${SPORTS[@]}"; do
        if [[ $BLOCKED -eq 1 && "$stage" != "images" ]]; then FAILED+=("$stage/$sport"); continue; fi
        log "── $stage : $sport"
        # Un contrôle de résultats peut tenir l'extension une minute : attendre un peu.
        for _ in $(seq 1 36); do lsof -nP -iTCP:9998 -sTCP:LISTEN >/dev/null 2>&1 || break; sleep 5; done
        if [[ "$stage" != "images" ]] && lsof -nP -iTCP:9998 -sTCP:LISTEN >/dev/null 2>&1; then
            log "❌ L'extension Chrome est déjà utilisée par un autre import"; FAILED+=("$stage/$sport"); continue
        fi
        case "$stage" in
            matches) OPTS="--download-logos" ;;
            players) OPTS="--import-teams --download-logos" ;;
            images)  OPTS="--images-only" ;;
        esac
        /usr/bin/python3 -W ignore -u script/fetch_sofascore_cache.py --sport "$sport" --dates "$DATES" \
            --phase "$stage" --max-squads "$SQUADS_MAX" --transport extension
        code=$?
        [[ $code -eq 43 ]] && { BLOCKED=1; log "⛔ Sofascore bloque les requêtes : la suite est reportée au prochain run"; }
        [[ $code -ne 0 ]] && { log "⚠️ $sport : récupération incomplète"; FAILED+=("$stage/$sport"); }
        send "$sport" "$OPTS" || FAILED+=("envoi $stage/$sport")
    done
done

if [[ "${WITH_TENNIS:-0}" == "1" && $BLOCKED -eq 1 ]]; then
    log "⏭️  Tennis reporté : Sofascore bloque les requêtes"; FAILED+=("tennis")
elif [[ "${WITH_TENNIS:-0}" == "1" ]]; then
    log "════ Tennis"
    TENNIS_FORCE=1 TENNIS_TRANSPORT=extension TENNIS_FETCH_DATE="$TODAY" bash script/cache_tennis.sh || log "⚠️ Tennis terminé avec une erreur (voir son journal)"
fi
rm -f "$LOG.envoi"
if [[ ${#FAILED[@]} -gt 0 ]]; then log "⚠️ Terminé avec des manques : ${FAILED[*]}"; exit 1; fi
log "✅ Import continu terminé"
