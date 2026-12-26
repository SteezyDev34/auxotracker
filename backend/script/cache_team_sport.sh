#!/bin/bash
set -euo pipefail

# Phase 1 (fetch Sofascore → cache local) commune à TOUS les sports d'équipe.
# Les scripts cache_<sport>.sh ne font qu'appeler celui-ci : toute évolution se
# fait ici, une seule fois. Le tennis (individuel) garde cache_tennis.sh.
#
# Usage : cache_team_sport.sh <football|basketball|handball|volleyball|ice-hockey|rugby|futsal|baseball>
#
# Variables, préfixées par le sport (FOOTBALL_, ICE_HOCKEY_, ...) :
#   <SPORT>_FORCE=1      relance même si le marker du jour existe
#   <SPORT>_DATE         date du programme, YYYY-MM-DD (défaut : aujourd'hui)
#   <SPORT>_PLAYERS=0    matchs, ligues, équipes et logos seulement (sans les joueurs)
#   <SPORT>_TRANSPORT    extension (défaut, Chrome ouvert avec chrome_extension_sofascore)
#                        ou selenium (bloqué par Sofascore, 403 challenge depuis 2026)

SPORT="${1:-}"
case "$SPORT" in
    football)   LABEL="Football" ;;
    basketball) LABEL="Basketball" ;;
    handball)   LABEL="Handball" ;;
    volleyball) LABEL="Volleyball" ;;
    ice-hockey) LABEL="Ice Hockey" ;;
    rugby)      LABEL="Rugby" ;;
    futsal)     LABEL="Futsal" ;;
    baseball)   LABEL="Baseball" ;;
    *) echo "❌ Sport inconnu : '$SPORT'" >&2; exit 2 ;;
esac
KEY="${SPORT//-/_}"
PREFIX="$(echo "$KEY" | tr '[:lower:]' '[:upper:]')"

# opt NOM DEFAUT : valeur de <SPORT>_NOM
opt() { local v="${PREFIX}_$1"; echo "${!v:-$2}"; }
FORCE="$(opt FORCE 0)"
PLAYERS="$(opt PLAYERS 1)"
TRANSPORT="$(opt TRANSPORT extension)"
# Figée au lancement : un run peut passer minuit.
FETCH_DATE="$(opt DATE "$(date +%Y-%m-%d)")"

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
PROJECT_DIR="${PROJECT_DIR:-$(dirname "$SCRIPT_DIR")}"
LOG_DIR="$PROJECT_DIR/script/logs"
mkdir -p "$LOG_DIR"
LOG="$LOG_DIR/cache_${KEY}_$(date +%Y-%m-%d_%H-%M-%S).log"
log() { echo "$(date) : $*" 2>&1 | tee -a "$LOG"; }

echo "=== Cache $SPORT exécuté à $(date) ===" 2>&1 | tee -a "$LOG"
cd "$PROJECT_DIR" || { log "❌ Impossible de changer de dossier vers $PROJECT_DIR"; exit 1; }

LOCK_DIR="$PROJECT_DIR/.locks"
mkdir -p "$LOCK_DIR"
LOCK="$LOCK_DIR/cache_${KEY}.lock"
if ! mkdir "$LOCK" 2>/dev/null; then
    log "Script cache_${KEY} déjà en cours (verrou), sortie."
    exit 0
fi
trap 'rm -rf "$LOCK"' EXIT

CACHE_ROOT="$PROJECT_DIR/storage/app/sofascore_cache"
CACHE_MARKER="$CACHE_ROOT/${KEY}_CACHE_DONE_${FETCH_DATE}"
LEAGUE_PATTERN="$CACHE_ROOT/${KEY}_LEAGUE_DONE_${FETCH_DATE}_*"

if [[ "$FORCE" == "1" ]]; then
    log "⚠️ $LABEL force demandé (${PREFIX}_FORCE=1) — exécution Phase 1"
elif [[ -f "$CACHE_MARKER" ]] || compgen -G "$LEAGUE_PATTERN" >/dev/null; then
    log "⏭️  $LABEL Phase 1 déjà faite (marker présent). Skip API."
    exit 0
fi

# Tous les sports (tennis compris) partagent la même connexion à l'extension.
if [[ "$TRANSPORT" == "extension" ]] && lsof -nP -iTCP:9998 -sTCP:LISTEN >/dev/null 2>&1; then
    log "❌ Un autre import utilise déjà l'extension Chrome (port 9998) — attendre sa fin"
    exit 1
fi

PLAYERS_OPT=""
if [[ "$PLAYERS" == "0" ]]; then
    PLAYERS_OPT="--skip-players"
fi

# Seule étape locale : l'import en BDD se fait sur le serveur
# (sport:import-from-cache). Le cache déjà écrit est réutilisé en cas de relance
# pour la même date.
log "Fetch Sofascore cache via $TRANSPORT ($SPORT, $FETCH_DATE)..."
FETCH_EXIT=0
/usr/bin/python3 -u "$SCRIPT_DIR/fetch_sofascore_cache.py" --sport "$SPORT" --date "$FETCH_DATE" --transport "$TRANSPORT" $PLAYERS_OPT 2>&1 | tee -a "$LOG" || FETCH_EXIT=$?

if [[ "$FETCH_EXIT" -ne 0 ]]; then
    log "❌ Fetch $LABEL échoué (code=$FETCH_EXIT) — ne pas lancer le sync ni l'import"
    exit "$FETCH_EXIT"
fi

printf "%s" "done" > "$CACHE_MARKER" 2>/dev/null || true
log "✅ $LABEL Phase 1 (cache) terminée pour $FETCH_DATE"
exit 0
