#!/usr/bin/env python3
"""
Fetch Sofascore API data via headless Chrome and write to cache files.

Usage:
  python3 fetch_sofascore_cache.py --sport tennis [--date 2026-07-11]
  python3 fetch_sofascore_cache.py --sport football [--date 2026-07-11]
  python3 fetch_sofascore_cache.py --sport all [--date 2026-07-11]

Why: Sofascore blocks server-side HTTP clients (403/Varnish IP ban).
     Chrome headless uses a real TLS fingerprint + browser session,
     which bypasses the block. Data is written to cache files; PHP
     artisan commands then run with --offline and read from cache.
"""

import argparse
import base64
import hashlib
import json
import os
import random
import re
import subprocess
import sys
import threading
import time
import unicodedata
from concurrent.futures import ThreadPoolExecutor
from datetime import date, datetime, timezone
from pathlib import Path

import requests

from selenium import webdriver
from selenium.webdriver.chrome.options import Options
from selenium.common.exceptions import WebDriverException, TimeoutException

try:
    # Import paresseux/optionnel : le module dépend de `websockets`, absent de
    # l'environnement Python système utilisé en prod pour le mode Selenium
    # (défaut). Ne pas planter tout le script pour ceux qui n'utilisent pas
    # --transport extension.
    from sofascore_extension_bridge import ExtensionBridge
except ImportError:
    ExtensionBridge = None

# ---------------------------------------------------------------------------
# Config
# ---------------------------------------------------------------------------

STORAGE_BASE = Path(__file__).parent.parent / "storage" / "app" / "sofascore_cache"

# TEMPORAIRE (demande utilisateur, 2026-09-21) : exclut les tournois UTR et
# Doubles du fetch tennis pour réduire le volume de requêtes en direct
# (moins de joueurs/matchs à traiter = moins de risque de rate-limit/challenge
# Sofascore). Ces catégories ne sont pas exploitées aujourd'hui par le
# scoring "match serré"/martingale. À retirer si on veut les réintégrer.
TENNIS_EXCLUDE_TOURNAMENT_KEYWORDS = ("utr", "doubles")


def is_tennis_doubles_event(event: dict) -> bool:
    """TEMPORAIRE (demande utilisateur, 2026-10-01) : match de double, quel
    que soit le nom du tournoi (des doubles passent sous des uniqueTournament
    de simple, ex. "Colombus, USA Men Singles"). Sofascore marque les paires
    avec team.type == 2 (1 = joueur seul)."""
    for side in ("homeTeam", "awayTeam"):
        team = event.get(side) or {}
        if team.get("type") == 2 or "/" in (team.get("name") or ""):
            return True
    return False

SPORTS_CONFIG = {
    "tennis": {
        "mode": "live_featured",
        "live_url": "https://www.sofascore.com/api/v1/sport/tennis/events/live",
        "featured_url": "https://www.sofascore.com/api/v1/odds/1/featured-events/tennis",
    },
    "football": {
        "mode": "scheduled_tournaments",
        "sport_slug": "football",
        "cache_subdir": "football_schedule",
    },
    "basketball": {
        "mode": "scheduled_tournaments",
        "sport_slug": "basketball",
        "cache_subdir": "basketball_schedule",
    },
    "handball": {
        "mode": "scheduled_tournaments",
        "sport_slug": "handball",
        "cache_subdir": "handball_schedule",
    },
    "volleyball": {
        "mode": "scheduled_tournaments",
        "sport_slug": "volleyball",
        "cache_subdir": "volleyball_schedule",
    },
    "ice-hockey": {
        "mode": "scheduled_tournaments",
        "sport_slug": "ice-hockey",
        "cache_subdir": "ice_hockey_schedule",
    },
    "rugby": {
        "mode": "scheduled_tournaments",
        "sport_slug": "rugby",
        "cache_subdir": "rugby_schedule",
    },
    "futsal": {
        "mode": "scheduled_tournaments",
        "sport_slug": "futsal",
        "cache_subdir": "futsal_schedule",
    },
    "baseball": {
        "mode": "scheduled_tournaments",
        "sport_slug": "baseball",
        "cache_subdir": "baseball_schedule",
    },
}

# ---------------------------------------------------------------------------
# Selenium helpers
# ---------------------------------------------------------------------------

def build_driver() -> webdriver.Chrome:
    opts = Options()
    opts.add_argument("--headless=new")
    opts.add_argument("--no-sandbox")
    opts.add_argument("--disable-dev-shm-usage")
    opts.add_argument("--disable-gpu")
    opts.add_argument("--disable-software-rasterizer")
    opts.add_argument("--disable-blink-features=AutomationControlled")
    opts.add_argument("--disable-web-security")  # needed to fetch api.sofascore.com images from sofascore.com context
    opts.add_experimental_option("excludeSwitches", ["enable-automation"])
    opts.add_experimental_option("useAutomationExtension", False)
    opts.add_argument(
        "--user-agent=Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) "
        "AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36"
    )
    driver = webdriver.Chrome(options=opts)
    driver.set_page_load_timeout(60)
    return driver


# L'extension ne sert qu'un script à la fois, et un import dure des heures. Le
# contrôle des résultats des paris (check_bet_results.py) dépose donc ses demandes
# ici quand un import occupe l'extension : un fichier .req (l'URL) par demande,
# l'import y répond entre deux requêtes par un .json {"status", "data"}.
RESULT_REQUESTS_DIR = Path(__file__).parent.parent / ".locks" / "result_requests"
_last_requests_check = 0.0


def _serve_result_requests(bridge) -> None:
    global _last_requests_check
    if time.time() - _last_requests_check < 5:
        return
    _last_requests_check = time.time()
    try:
        pending = [f for f in RESULT_REQUESTS_DIR.glob("*.req") if not f.name.startswith("._")][:6]
        for req in pending:
            url, age = req.read_text().strip(), time.time() - req.stat().st_mtime
            req.unlink()
            if age > 600 or not url.startswith(("https://www.sofascore.com/api/v1/event/", "https://www.sofascore.com/api/v1/team/")):
                continue
            data, status = bridge.fetch_json(url, retries=1, with_status=True)
            tmp = req.with_suffix(".tmp")
            tmp.write_text(json.dumps({"status": status, "data": data}))
            os.replace(tmp, req.with_suffix(".json"))
    except Exception as e:  # ne doit jamais interrompre l'import
        print(f"  ⚠️ demandes de résultats : {e}", file=sys.stderr)


# Protection de l'import continu contre le blocage de Sofascore (403 sur tout après
# une heure de requêtes sans interruption, nuit du 2026-12-27). Insister ne sert à
# rien : après BLOCK_AFTER refus d'affilée on ne demande plus rien pendant la pause,
# puis on retente une seule requête. Toujours refusé après la dernière pause : sortie
# avec EXIT_BLOCKED, et import_window.sh n'interroge plus Sofascore pendant ce run.
# BLOCK_FILE contient l'heure de fin de pause, respectée par check_bet_results.py.
BLOCK_FILE = Path(__file__).parent.parent / ".locks" / "sofascore_blocked"
BLOCK_AFTER = 4
BLOCK_PAUSES = (30 * 60, 60 * 60)
EXIT_BLOCKED = 43
BREAK_EVERY, BREAK_SECONDS = 400, 5 * 60  # souffler régulièrement
GUARD_BLOCKS = False  # activé par main() pour l'import continu ; le tennis a ses propres pauses
_refusals = 0
_requests_done = 0


def _block_until(timestamp: float) -> None:
    BLOCK_FILE.parent.mkdir(parents=True, exist_ok=True)
    BLOCK_FILE.write_text(str(int(timestamp)))


def _notify_unblock(*args: str) -> None:
    subprocess.Popen(["/bin/bash", str(Path(__file__).parent / "sofascore_unblock.sh"), *args],
                     stdin=subprocess.DEVNULL, stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL, start_new_session=True)


def _wait_unblocked(seconds: float) -> None:
    """Pause, écourtée si l'utilisateur a fait la vérification dans Chrome et l'a
    confirmé dans Telegram (voir sofascore_unblock.sh, BLOCK_FILE = 0)."""
    end = time.time() + seconds
    _block_until(end)
    _notify_unblock()
    while time.time() < end:
        time.sleep(3)
        try:
            if BLOCK_FILE.read_text().strip() == "0":
                print("  👤 Vérification faite par l'utilisateur")
                return
        except OSError:
            pass


def _guarded_fetch(bridge, url: str, retries: int):
    global _refusals, _requests_done
    _requests_done += 1
    if _requests_done % BREAK_EVERY == 0:
        print(f"  ☕ {_requests_done} requêtes — pause de {BREAK_SECONDS // 60} min")
        end = time.time() + BREAK_SECONDS
        while time.time() < end:
            _serve_result_requests(bridge)
            time.sleep(5)
    data, status = bridge.fetch_json(url, retries=1 if _refusals else retries, with_status=True)
    if status != 403:
        if status is not None:
            _refusals = 0
        return data, status
    _refusals += 1
    if _refusals < BLOCK_AFTER:
        return data, status
    for seconds in BLOCK_PAUSES:
        print(f"  ⏸️  Sofascore refuse {_refusals} requêtes d'affilée — pause de {seconds // 60} min")
        _wait_unblocked(seconds)
        data, status = bridge.fetch_json(url, retries=1, with_status=True)
        if status is not None and status != 403:
            print("  ▶️  Sofascore répond de nouveau, reprise")
            _block_until(0)  # expiré : le contrôle des paris fera un rattrapage
            _notify_unblock("ok")
            _refusals = 0
            return data, status
    _block_until(time.time() + 2 * 3600)
    print("  ⛔ Sofascore refuse toujours — arrêt, le reste au prochain run", file=sys.stderr)
    sys.exit(EXIT_BLOCKED)


def fetch_json(driver, url: str, retries: int = 3, with_status: bool = False):
    """Execute a fetch() inside the Sofascore page context and return parsed JSON.

    Si with_status=True, retourne un tuple (data, http_status) où http_status
    est le vrai code HTTP de la réponse (404, 429, ...) quand il a pu être
    obtenu, ou None si l'échec est survenu avant d'avoir une réponse (timeout,
    exception réseau) — pour distinguer un vrai 404 d'un raté transitoire.

    `driver` est soit un webdriver.Chrome (Selenium), soit un ExtensionBridge
    (--transport extension) — même signature d'appel dans les deux cas.
    """
    if (ExtensionBridge is not None and isinstance(driver, ExtensionBridge)):
        _serve_result_requests(driver)
        if GUARD_BLOCKS:
            data, status = _guarded_fetch(driver, url, retries)
            return (data, status) if with_status else data
        return driver.fetch_json(url, retries=retries, with_status=with_status)

    script = """
        const [url, callback] = arguments;
        fetch(url, {
            headers: {
                'Accept': 'application/json, text/plain, */*',
                'Accept-Language': 'fr-FR,fr;q=0.9,en-US;q=0.8',
            },
            credentials: 'include',
        })
        .then(r => r.json().then(data => callback({ok: r.ok, status: r.status, data}))
                          .catch(err => callback({ok: false, status: r.status, error: err.toString()})))
        .catch(err => callback({ok: false, status: null, error: err.toString()}));
    """
    last_status = None
    for attempt in range(1, retries + 1):
        try:
            result = driver.execute_async_script(script, url)
            if result:
                last_status = result.get("status")
            if result and result.get("ok"):
                return (result["data"], last_status) if with_status else result["data"]
            if last_status == 404:
                # Un 404 est définitif — la ressource n'existe pas, retenter ne
                # changera rien. On sort immédiatement au lieu d'attendre.
                print(f"  ⚠️  fetch() KO status=404 (définitif, pas de retry): {result}", file=sys.stderr)
                break
            print(f"  ⚠️  fetch() KO (tentative {attempt}/{retries}): {result}", file=sys.stderr)
            is_challenge = (
                last_status == 403
                and isinstance(result, dict)
                and (result.get("data") or {}).get("error", {}).get("reason") == "challenge"
            )
            if is_challenge:
                # Rate-limit/anti-bot côté Sofascore (distinct du ban IP initial) :
                # retenter tout de suite ne sert à rien, on attend nettement plus
                # longtemps pour laisser la fenêtre de blocage se refermer.
                time.sleep(15)
            else:
                time.sleep(2)
        except WebDriverException as e:
            print(f"  ⚠️  WebDriverException (tentative {attempt}/{retries}): {e}", file=sys.stderr)
            if "invalid session id" in str(e).lower() or "session deleted" in str(e).lower():
                # Le navigateur a crashé (session Chrome morte) : retenter ne
                # sert à rien, tout appel suivant échouera pareil jusqu'à la
                # fin du script (déjà vu deux fois en prod : le run continue
                # à boucler pendant des heures sans plus rien récupérer).
                # On sort immédiatement avec un code dédié pour que
                # cache_tennis.sh redémarre automatiquement une session fraîche.
                print("  💥 Session Chrome morte (crash navigateur) — arrêt immédiat pour relance automatique", file=sys.stderr)
                sys.exit(42)
            time.sleep(2)
    return (None, last_status) if with_status else None


# Facteur appliqué aux pauses aléatoires entre requêtes. Avec le transport
# extension, l'extension impose déjà son propre écart minimum entre requêtes
# (MIN_REQUEST_GAP_MS dans service_worker.js) : les pauses Python complètes
# s'y ajoutaient et doublaient le temps par requête. Réglé dans main() ;
# surchargeable via TENNIS_DELAY_SCALE.
DELAY_SCALE = 1.0


def _polite_sleep(bounds):
    a, b = bounds
    time.sleep(random.uniform(a, b) * DELAY_SCALE)


def warm_session(driver: webdriver.Chrome, retries: int = 3):
    """Visit Sofascore homepage to get cookies and session.

    Le tout premier chargement de sofascore.com est régulièrement plus lent
    que le timeout de page (probablement une vérification anti-bot/JS qui se
    résout une seule fois) — un rechargement juste après aboutit typiquement
    en quelques secondes. On retente donc ici avant d'abandonner, plutôt que
    de laisser planter tout le script sur ce premier chargement lent."""
    print("🌐 Ouverture de sofascore.com pour initialiser la session...")
    for attempt in range(1, retries + 1):
        try:
            driver.get("https://www.sofascore.com/")
            time.sleep(3)
            print(f"   Titre: {driver.title[:80]}")
            return
        except TimeoutException:
            print(f"   ⚠️  Timeout chargement sofascore.com (tentative {attempt}/{retries})", file=sys.stderr)
    raise TimeoutException(f"warm_session: sofascore.com inaccessible après {retries} tentatives")


# ---------------------------------------------------------------------------
# Tennis scheduled events (par tournoi du jour)
# ---------------------------------------------------------------------------

def fetch_tennis_scheduled_events(driver: webdriver.Chrome, sched_dir, target_date: str) -> list:
    """
    Pour chaque tournoi dans les pages tennis_schedule du jour, fetche
    unique-tournament/{id}/events/next/0 et filtre les events dont
    startTimestamp tombe dans la journée cible (±1h de marge).
    """
    # Bornes de la journée cible en timestamp UTC
    dt = datetime.strptime(target_date, "%Y-%m-%d")
    day_start = int(dt.replace(tzinfo=timezone.utc).timestamp()) - 3600       # -1h marge
    day_end   = int(dt.replace(tzinfo=timezone.utc).timestamp()) + 86400 + 3600  # +1h marge

    # Extraire les uniqueTournament.id depuis les pages
    unique_ids = {}
    excluded_count = 0
    for p in sorted(sched_dir.glob("page_*.json")):
        try:
            data = json.loads(p.read_text())
            if data.get("_negative_cache"):
                continue
            for entry in data.get("scheduled", []):
                ut = entry.get("tournament", {}).get("uniqueTournament", {})
                uid = ut.get("id")
                name = ut.get("name", f"ID:{uid}")
                if uid and uid not in unique_ids:
                    if any(kw in name.lower() for kw in TENNIS_EXCLUDE_TOURNAMENT_KEYWORDS):
                        excluded_count += 1
                        continue
                    unique_ids[uid] = name
        except Exception:
            pass

    total = len(unique_ids)
    print(f"\n  🎾 Fetch events pour {total} tournois tennis du jour...")
    if excluded_count:
        print(f"  ⏭️  {excluded_count} tournoi(s) exclus (UTR/Doubles, filtre temporaire)")

    all_events = []
    seen_ids = set()

    for i, (uid, name) in enumerate(unique_ids.items(), 1):
        # Cache fichier pour éviter de re-fetcher si déjà fait aujourd'hui
        cache_file = sched_dir / f"tournament_events_{uid}.json"
        if cache_file.exists():
            try:
                cached = json.loads(cache_file.read_text())
                if not cached.get("_negative_cache"):
                    events = cached.get("events", [])
                    today_events = [e for e in events if day_start <= e.get("startTimestamp", 0) <= day_end]
                    for e in today_events:
                        if e.get("id") not in seen_ids:
                            seen_ids.add(e["id"])
                            all_events.append(e)
                    print(f"  [{i}/{total}] {name} — cache ({len(today_events)} matchs aujourd'hui)")
                    continue
            except Exception:
                pass

        url = f"https://www.sofascore.com/api/v1/unique-tournament/{uid}/scheduled-events/{target_date}"
        data = fetch_json(driver, url)

        # scheduled-events/{date} renvoie aussi des matchs des jours voisins
        # (ex. 168 matchs terminés du 30/09 dans la réponse du 01/10, constaté
        # le 2026-10-01) — même filtre de journée que la branche cache.
        today_events = []
        if data and "error" not in data:
            for e in data.get("events", []):
                if not (day_start <= e.get("startTimestamp", 0) <= day_end):
                    continue
                if e.get("id") not in seen_ids:
                    seen_ids.add(e["id"])
                    today_events.append(e)
                    all_events.append(e)

        if today_events:
            cache_file.write_text(json.dumps({"events": today_events}, ensure_ascii=False))
            print(f"  [{i}/{total}] {name} — {len(today_events)} matchs")
        else:
            cache_file.write_text(json.dumps({"_negative_cache": True, "fetched_at": datetime.now().isoformat()}, ensure_ascii=False))
        _polite_sleep((0.7, 1.4))

    print(f"  📊 Total matchs tennis du jour: {len(all_events)}")
    return all_events


# ---------------------------------------------------------------------------
# Tennis (live + featured)
# ---------------------------------------------------------------------------

# Sous ce seuil, une "image" est le PNG transparent 1x1 (68 octets) que
# api.sofascore.com renvoie parfois à la place de la vraie photo. Il était
# enregistré comme une vraie image et jamais retenté (cf. team_logos/80570.png,
# Rafael Jódar, alors que la photo existe sur img.sofascore.com).
MIN_REAL_IMAGE_BYTES = 200


def _is_real_image_file(path: Path) -> bool:
    """True si le fichier existe et n'est pas un placeholder 1x1."""
    try:
        return path.exists() and path.stat().st_size >= MIN_REAL_IMAGE_BYTES
    except OSError:
        return False


class CdnImageClient:
    """Images seules, en HTTP direct sur img.sofascore.com : contrairement à
    l'API, ce CDN n'est pas bloqué (vérifié le 2026-12-26, photos identiques à
    celles de l'extension). Laisse l'extension libre pour un autre sport."""
    image_hosts = ("img",)

    def __init__(self):
        self.last_binary_status = None
        self.session = requests.Session()

    def fetch_binary(self, url: str):
        self.last_binary_status = None
        try:
            r = self.session.get(url, timeout=20)
            self.last_binary_status = r.status_code
            return r.content if r.ok else None
        except requests.RequestException:
            return None


def _browser_fetch_image(driver, url: str):
    """Fetch une image et rejette les placeholders 1x1 : si api.sofascore.com
    renvoie un PNG vide, on retente sur le CDN img.sofascore.com (qui sert la
    vraie photo). Retourne None si aucune vraie image n'est obtenue."""
    content = _browser_fetch_image_raw(driver, url)
    if content and len(content) >= MIN_REAL_IMAGE_BYTES:
        return content
    if "://api.sofascore.com/" in url:
        cdn_url = url.replace("://api.sofascore.com/", "://img.sofascore.com/")
        cdn_content = _browser_fetch_image_raw(driver, cdn_url)
        if cdn_content and len(cdn_content) >= MIN_REAL_IMAGE_BYTES:
            return cdn_content
    return None


def _browser_fetch_image_raw(driver, url: str):
    """Fetch une image via fetch() dans le contexte du navigateur (credentials:
    include) et retourne les octets décodés, ou None en cas d'échec. Contourne
    le blocage HTTP direct (403 confirmé) qui touche aussi bien l'API JSON que
    les images sur ce serveur.

    `driver` est soit un webdriver.Chrome (Selenium), soit un ExtensionBridge."""
    if os.environ.get("SKIP_LOGOS") == "1":
        return None
    if hasattr(driver, "fetch_binary"):  # ExtensionBridge ou CdnImageClient
        return driver.fetch_binary(url)

    script = """
        const [url, callback] = arguments;
        fetch(url, {credentials: 'include'})
        .then(r => {
            if (!r.ok) return callback({ok: false, status: r.status});
            return r.arrayBuffer().then(buf => {
                const bytes = new Uint8Array(buf);
                let binary = '';
                for (let i = 0; i < bytes.length; i++) binary += String.fromCharCode(bytes[i]);
                callback({ok: true, data: btoa(binary)});
            });
        })
        .catch(err => callback({ok: false, error: err.toString()}));
    """
    try:
        result = driver.execute_async_script(script, url)
        if result and result.get("ok") and result.get("data"):
            return base64.b64decode(result["data"])
    except Exception:
        pass
    return None


def extract_team_ids_from_event_files(cache_dir: Path, pattern: str = "tournament_events_*.json") -> dict:
    """Scanne les fichiers d'événements déjà écrits (tournament_events_*.json)
    pour en extraire les ID+nom des équipes/joueurs (homeTeam/awayTeam)."""
    ids = {}
    for p in cache_dir.glob(pattern):
        try:
            data = json.loads(p.read_text())
            if data.get("_negative_cache"):
                continue
            for event in data.get("events", []):
                for side in ("homeTeam", "awayTeam"):
                    team = event.get(side)
                    if team and team.get("id"):
                        ids[team["id"]] = team.get("name", f"ID:{team['id']}")
        except Exception:
            pass
    return ids


def _fetch_sofascore_ids_via_ssh(query: str, what: str) -> set:
    """Exécute une requête SQL en lecture seule sur prod (1 colonne de
    sofascore_id) et retourne les ids. Set vide en cas d'échec."""
    cmd = (
        "cd ~/api.auxotracker && set -a && source .env && set +a && "
        f"MYSQL_PWD=\"$DB_PASSWORD\" mysql -h \"$DB_HOST\" -u \"$DB_USERNAME\" -N \"$DB_DATABASE\" "
        f"-e \"{query}\" 2>/dev/null"
    )
    try:
        r = subprocess.run(["ssh", "-o", "BatchMode=yes", "sc2vagr6376@bouteille.o2switch.net", cmd],
                           capture_output=True, text=True, timeout=60)
        if r.returncode != 0:
            raise RuntimeError(r.stderr.strip() or f"code {r.returncode}")
        return {int(x) for x in r.stdout.split() if x.isdigit()}
    except Exception as e:
        print(f"  ⚠️  Impossible de récupérer {what} en prod: {e}", file=sys.stderr)
    return set()


def _fetch_teams_with_logo_from_prod() -> set:
    """Équipes ayant un vrai logo en prod (team_logos/{id}.png). Lu en base et
    non via /teams/with-logo : cet endpoint renvoie aussi des équipes sans logo
    (orWhereHas non groupé) et celles à ancien nom de fichier (ex:
    sig-strasbourg.png, absent du serveur), qui n'étaient donc jamais récupérées."""
    return _fetch_sofascore_ids_via_ssh(
        "SELECT sofascore_id FROM teams WHERE sofascore_id IS NOT NULL "
        "AND img LIKE 'team_logos/%'",
        "les équipes déjà logotées")


def _fetch_leagues_with_logo_from_prod() -> set:
    """Ligues ayant un vrai logo en prod (league_logos/{id}.png)."""
    return _fetch_sofascore_ids_via_ssh(
        "SELECT sofascore_id FROM leagues WHERE sofascore_id IS NOT NULL "
        "AND img LIKE 'league_logos/%'",
        "les ligues déjà logotées")


# Logos d'équipes/ligues absents chez Sofascore : retenus 7 jours.
LOGO_MISSING_PATH = STORAGE_BASE / ".team_league_logo_missing.json"
LOGO_MISSING_TTL = 7 * 86400
_logos_fetched_this_run = set()


def _fetch_logos(kind: str, ids, path_for, already_in_prod: set, label: str) -> None:
    """Logos manquants (kind : team ou unique-tournament), en direct sur le CDN
    (non bloqué, voir CdnImageClient), 3 à la fois. Ignore ceux déjà en prod, en
    cache, déjà pris pour une autre date du même run, ou absents depuis < 7 jours."""
    if os.environ.get("SKIP_LOGOS") == "1":
        return
    now = time.time()
    try:
        missing = {k: v for k, v in json.loads(LOGO_MISSING_PATH.read_text()).items() if now - v < LOGO_MISSING_TTL}
    except Exception:
        missing = {}
    todo = [int(i) for i in ids
            if int(i) not in already_in_prod
            and (kind, int(i)) not in _logos_fetched_this_run
            and f"{kind}:{i}" not in missing
            and not _is_real_image_file(path_for(i))]
    print(f"\n  📸 Logos {label}: {len(todo)} à télécharger sur {len(ids)}")
    if not todo:
        return

    def _one(i):
        client = CdnImageClient()
        content = _browser_fetch_image(client, f"https://img.sofascore.com/api/v1/{kind}/{i}/image")
        time.sleep(0.4)
        # 200 trop petit = image vide 1x1 : absente, comme un 404.
        return i, content, client.last_binary_status in (200, 404)

    downloaded = 0
    with ThreadPoolExecutor(3) as pool:
        for i, content, answered in pool.map(_one, todo):
            if content:
                path_for(i).write_bytes(content)
                _logos_fetched_this_run.add((kind, i))
                downloaded += 1
            elif answered:
                missing[f"{kind}:{i}"] = now
    try:
        LOGO_MISSING_PATH.write_text(json.dumps(missing))
    except Exception:
        pass
    print(f"  📊 Logos {label} téléchargés: {downloaded}/{len(todo)}")


def fetch_league_logos(driver: webdriver.Chrome, cache_dir: Path, unique_ids: dict, label: str) -> None:
    """Logos des ligues du jour, dans {cache_dir}/league_logos/{uid}-light.png
    (lu par LeagueLogoService.findCachedLeagueLogo)."""
    logos_dir = cache_dir / "league_logos"
    logos_dir.mkdir(parents=True, exist_ok=True)
    _fetch_logos("unique-tournament", unique_ids, lambda i: logos_dir / f"{i}-light.png",
                 _fetch_leagues_with_logo_from_prod(), f"ligues {label}")


def fetch_team_logos(driver: webdriver.Chrome, cache_dir: Path, team_ids: dict, label: str) -> None:
    """Logos des équipes des matchs, dans {cache_dir}/team_logos/{sofascoreId}.png
    (lu par TeamLogoService.findCachedTeamLogo)."""
    logos_dir = cache_dir / "team_logos"
    logos_dir.mkdir(parents=True, exist_ok=True)
    _fetch_logos("team", team_ids, lambda i: logos_dir / f"{i}.png",
                 _fetch_teams_with_logo_from_prod(), f"équipes {label}")


def _fetch_tennis_leagues_with_logo_from_prod() -> set:
    """sofascore_id (unique-tournament) des ligues tennis qui ont déjà un logo
    en base de prod. Le cache local est archivé à chaque fin de run, donc sans
    ce check les ~100 logos de tournois du jour étaient retéléchargés à chaque
    run. Pas d'endpoint API dédié : requête lecture seule via SSH (même
    mécanisme que refresh_local_db_from_prod, le mot de passe reste côté
    serveur). En cas d'échec, set vide = on retombe sur le comportement
    d'avant (tout télécharger)."""
    query = ("SELECT l.sofascore_id FROM leagues l JOIN sports s ON s.id = l.sport_id "
             "WHERE s.slug = 'tennis' AND l.sofascore_id IS NOT NULL "
             "AND l.img IS NOT NULL AND l.img <> ''")
    cmd = (
        "cd ~/api.auxotracker && set -a && source .env && set +a && "
        f"MYSQL_PWD=\"$DB_PASSWORD\" mysql -h \"$DB_HOST\" -u \"$DB_USERNAME\" -N \"$DB_DATABASE\" "
        f"-e \"{query}\" 2>/dev/null"
    )
    try:
        r = subprocess.run(["ssh", "sc2vagr6376@bouteille.o2switch.net", cmd],
                           capture_output=True, text=True, timeout=60)
        if r.returncode != 0:
            raise RuntimeError(r.stderr.strip() or f"code {r.returncode}")
        out = set()
        for line in r.stdout.splitlines():
            try:
                out.add(int(line.strip()))
            except ValueError:
                pass
        return out
    except Exception as e:
        print(f"  ⚠️  Impossible de récupérer les tournois déjà logotés en prod: {e}", file=sys.stderr)
    return set()


# Tournois sans logo chez Sofascore (API + CDN en échec) : retenus 7 jours
# pour ne pas les retenter à chaque run (~20s perdues par tournoi). Fichier à
# la racine de sofascore_cache, hors des dossiers archivés (comme
# STATS_404_BLACKLIST_PATH).
TOURNAMENT_LOGO_MISSING_PATH = STORAGE_BASE / ".tennis_tournament_logo_missing.json"
TOURNAMENT_LOGO_MISSING_TTL = 7 * 86400


def fetch_tennis_tournament_logos(driver: webdriver.Chrome, unique_ids: dict) -> None:
    """
    Télécharge les logos des tournois tennis via un fetch JS dans le contexte du
    navigateur (mêmes contraintes que les images joueurs : l'endpoint image est
    bloqué en HTTP direct depuis le serveur — 403 confirmé — mais accessible
    via Chrome avec une session/cookies réels).

    Écrit dans tennis_leagues/league_logos/{uid}-light.png — le chemin lu par
    LeagueLogoService.findCachedLeagueLogo(), le service PHP partagé déjà
    utilisé par football/basketball/etc. pour peupler `leagues.img`.
    """
    logos_dir = STORAGE_BASE / "tennis_leagues" / "league_logos"
    logos_dir.mkdir(parents=True, exist_ok=True)

    total = len(unique_ids)
    already_in_prod = _fetch_tennis_leagues_with_logo_from_prod()
    print(f"\n  📸 Fetch logos pour {total} tournois tennis...")

    try:
        missing = json.loads(TOURNAMENT_LOGO_MISSING_PATH.read_text()) if TOURNAMENT_LOGO_MISSING_PATH.exists() else {}
    except Exception:
        missing = {}
    now = time.time()
    missing = {k: v for k, v in missing.items() if now - v < TOURNAMENT_LOGO_MISSING_TTL}

    downloaded = 0
    skipped_prod = 0
    skipped_missing = 0
    for i, (uid, name) in enumerate(unique_ids.items(), 1):
        logo_file = logos_dir / f"{uid}-light.png"
        if _is_real_image_file(logo_file):
            continue
        try:
            if int(uid) in already_in_prod:
                skipped_prod += 1
                continue
        except (TypeError, ValueError):
            pass
        if str(uid) in missing:
            skipped_missing += 1
            continue

        img_url = f"https://api.sofascore.com/api/v1/unique-tournament/{uid}/image"
        try:
            content = _browser_fetch_image(driver, img_url)
            if content:
                logo_file.write_bytes(content)
                downloaded += 1
                print(f"  [{i}/{total}] {name} — logo téléchargé")
            else:
                missing[str(uid)] = time.time()
                print(f"  [{i}/{total}] {name} — pas de logo (ignoré 7 jours)")
                try:
                    TOURNAMENT_LOGO_MISSING_PATH.write_text(json.dumps(missing))
                except Exception:
                    pass
        except Exception as e:
            print(f"  [{i}/{total}] {name} — erreur logo: {e}", file=sys.stderr)
        _polite_sleep((1.0, 1.8))

    if skipped_prod:
        print(f"  ⏭️  Logos tournois ignorés (déjà en prod): {skipped_prod}")
    if skipped_missing:
        print(f"  ⏭️  Logos tournois ignorés (absents chez Sofascore, < 7 jours): {skipped_missing}")
    print(f"  📊 Logos tournois téléchargés: {downloaded}/{total}")


def fetch_tennis(driver: webdriver.Chrome, target_date: str, fetch_players: bool = True):
    cfg = SPORTS_CONFIG["tennis"]
    print(f"\n🎾 Tennis — date: {target_date}")

    all_events = []

    # 1. Scheduled tournaments (paginated) — récupère Wimbledon et tous les matchs du jour
    sched_dir = STORAGE_BASE / "tennis_schedule" / target_date
    sched_dir.mkdir(parents=True, exist_ok=True)
    page = 1
    while True:
        url = f"https://www.sofascore.com/api/v1/sport/tennis/scheduled-tournaments/{target_date}/page/{page}"
        print(f"  📡 Scheduled page {page}: {url}")
        data = fetch_json(driver, url)
        if data is None or "error" in (data or {}):
            print(f"  ⚠️  Fin de pagination scheduled à la page {page}")
            break
        tournaments = data.get("scheduled", data.get("uniqueTournaments", []))
        has_next = data.get("hasNextPage", False)
        print(f"  ✅ {len(tournaments)} tournois (page {page}), hasNextPage={has_next}")
        (sched_dir / f"page_{page}.json").write_text(json.dumps(data, ensure_ascii=False), encoding="utf-8")
        print(f"  💾 Écrit: {sched_dir}/page_{page}.json")
        if not has_next:
            break
        page += 1

    # 1bis. Logos des tournois (fetch navigateur — endpoint image bloqué en HTTP direct)
    # SKIP_LOGOS=1 : contournement temporaire — le fetch d'images (domaine
    # api.sofascore.com, différent de www.sofascore.com) bloque en silence via
    # le tunnel extension en ce moment (2026-09-29), en cours de diagnostic.
    unique_tournament_ids = extract_unique_tournament_ids(sched_dir)
    if unique_tournament_ids and os.environ.get("SKIP_LOGOS") != "1":
        fetch_tennis_tournament_logos(driver, unique_tournament_ids)
    elif unique_tournament_ids:
        print("  ⏭️  Logos tournois ignorés (SKIP_LOGOS=1)")

    # 2. Events par tournoi (scheduled pour aujourd'hui) → source_scheduled_{date}.json
    scheduled_events = fetch_tennis_scheduled_events(driver, sched_dir, target_date)
    if scheduled_events:
        out_path = STORAGE_BASE / f"source_scheduled_{target_date}.json"
        out_path.write_text(json.dumps({"events": scheduled_events}, ensure_ascii=False), encoding="utf-8")
        print(f"  💾 source_scheduled: {len(scheduled_events)} matchs → {out_path}")
        all_events.extend(scheduled_events)

    # 3. Live + featured
    for key, url, filename_key, json_key in [
        ("live",     cfg["live_url"],     "source_live",     "events"),
        ("featured", cfg["featured_url"], "source_featured", "featuredEvents"),
    ]:
        print(f"  📡 Fetching [{key}]: {url}")
        data = fetch_json(driver, url)
        if data is None:
            print(f"  ❌ Impossible de récupérer [{key}]", file=sys.stderr)
            continue

        events = data.get(json_key, [])
        all_events.extend(events)
        print(f"  ✅ {len(events)} événement(s) [{key}]")

        out_path = STORAGE_BASE / f"{filename_key}_{target_date}.json"
        out_path.parent.mkdir(parents=True, exist_ok=True)
        out_path.write_text(json.dumps(data, ensure_ascii=False), encoding="utf-8")
        print(f"  💾 Écrit: {out_path}")

    # Traite les matchs du jour par urgence : en cours > à venir (le plus tôt
    # d'abord) > déjà terminés. Un tri par simple startTimestamp ascendant
    # (ancienne version) plaçait les matchs déjà terminés en tête dès que le
    # fetch tournait tard dans la journée (leur timestamp passé est le plus
    # petit), retardant d'autant les matchs en cours/imminents qui ont
    # vraiment besoin de données fraîches (constaté le 2026-10-15 : beaucoup
    # de matchs finis au moment du lancement du fetch).
    def _match_priority(e: dict) -> tuple:
        status = (e.get("status") or {}).get("type")
        rank = 0 if status == "inprogress" else (2 if status == "finished" else 1)
        return (rank, e.get("startTimestamp", 0))

    seen_event_ids = set()
    deduped_events = []
    doubles_count = 0
    for e in all_events:
        if is_tennis_doubles_event(e):
            doubles_count += 1
            continue
        eid = e.get("id")
        if eid is not None and eid in seen_event_ids:
            continue
        if eid is not None:
            seen_event_ids.add(eid)
        deduped_events.append(e)
    deduped_events.sort(key=_match_priority)
    all_events = deduped_events
    if doubles_count:
        print(f"  ⏭️  {doubles_count} match(s) de double exclus (filtre temporaire)")

    # Fetch player details for all players in the events + all already-cached players
    if fetch_players:
        cache_dir = STORAGE_BASE / "tennis_players"
        current_year = int(target_date[:4])

        # Note : plus d'appel local à tennis:import-from-schedule ici — la BDD
        # locale n'est plus alimentée au fil du run (voir refresh_local_db_from_prod,
        # appelé une fois en toute fin de run), et maybe_run_prod_sync() lance
        # déjà sa propre tennis:import-from-schedule --offline côté PROD à
        # partir du cache schedule synchronisé (demandé le 2026-10-15).

        # Traitement par LOT de MATCH_BATCH_SIZE matchs, dans l'ordre de
        # démarrage (all_events est déjà trié plus haut) : pour chaque lot,
        # on fetch les joueurs concernés (détails, stats, classement,
        # H2H/cotes, point-by-point) puis on importe en local + calcule les
        # probas + envoie en prod, avant de passer au lot suivant. Le temps
        # que ça prend (~2min30 d'import + calcul + sync) EST le délai voulu
        # entre deux paquets de requêtes Sofascore — pas un sleep()
        # artificiel. Un lot de 10 (plutôt qu'un seul match) ramène le total
        # à quelques heures au lieu d'un cycle par match qui, mesuré, donnait
        # ~34h pour un run complet (2026-09-30) — demandé explicitement par
        # l'utilisateur pour garder l'esprit "ordre de démarrage + envoi
        # progressif" sans que le coût fixe de l'import/sync domine le run.
        MATCH_BATCH_SIZE = 10
        processed_player_ids = set()
        for i, event in enumerate(all_events, 1):
            home = event.get("homeTeam") or {}
            away = event.get("awayTeam") or {}
            match_player_ids = []
            for team in (home, away):
                pid = team.get("id")
                if pid:
                    match_player_ids.append((pid, team.get("name", f"ID:{pid}")))
            if not match_player_ids:
                continue

            match_label = f"{home.get('name', '?')} vs {away.get('name', '?')}"
            print(f"\n🎾 Match {i}/{len(all_events)}: {match_label}")

            fetch_player_details(driver, match_player_ids, cache_dir, current_year)
            fetch_player_rankings(driver, match_player_ids, cache_dir)
            fetch_h2h_and_odds_for_events(driver, [event], cache_dir)
            fetch_player_point_by_point_history(driver, match_player_ids, cache_dir)
            processed_player_ids.update(pid for pid, _ in match_player_ids)

            # Sync prod (import + calcul probas là-bas) tous les
            # MATCH_BATCH_SIZE matchs (force=True : pas d'attente
            # d'intervalle, seul le compteur de matchs traités décide).
            # archive=False : le fetch tourne encore, on ne doit pas vider
            # les dossiers de cache sous ses pieds — seul le flush final
            # archive. Plus de BDD locale alimentée ici (voir
            # refresh_local_db_from_prod, appelé une fois en fin de run).
            if i % MATCH_BATCH_SIZE == 0:
                maybe_run_prod_sync(force=True, target_date=target_date)

        # Joueurs déjà en cache (jours précédents) mais pas liés à un match
        # du jour : moins urgent (pas de match imminent), traités en bloc
        # après la boucle par match, avec l'ancien rythme par intervalle.
        players_dir = cache_dir / "players"
        extra_ids = {}
        for f in players_dir.glob("player_basic_*.json"):
            try:
                d = json.loads(f.read_text())
                pid = d.get("sofascore_id")
                name = d.get("name", f"ID:{pid}")
                if pid and pid not in processed_player_ids:
                    extra_ids[pid] = name
            except Exception:
                pass
        if extra_ids:
            extra_list = list(extra_ids.items())
            print(f"\n👤 Joueurs additionnels (cache, hors matchs du jour): {len(extra_list)}")
            fetch_player_details(driver, extra_list, cache_dir, current_year)
            fetch_player_rankings(driver, extra_list, cache_dir)
            maybe_run_prod_sync(target_date=target_date)

    # Flush final : synchroniser/archiver le dernier lot partiel, même s'il
    # n'a pas atteint le seuil normal (sinon perdu jusqu'au prochain run).
    # C'est le SEUL point du run qui archive réellement.
    maybe_run_prod_sync(force=True, archive=True, target_date=target_date)
    # BDD locale (Docker) remise à l'identique de prod une seule fois ici, en
    # toute fin de run complet — plus simple et plus fiable que de la tenir
    # à jour incrémentalement en local pendant le run (demandé le 2026-10-15,
    # prod étant déjà la source de vérité via maybe_run_prod_sync ci-dessus).
    refresh_local_db_from_prod()


# ---------------------------------------------------------------------------
# Tennis player details (details + stats + images)
# ---------------------------------------------------------------------------

def extract_player_ids_from_events(events: list) -> list:
    """Extract unique player sofascore IDs from a list of events."""
    ids = {}
    for event in events:
        for side in ("homeTeam", "awayTeam"):
            team = event.get(side)
            if team and team.get("id"):
                ids[team["id"]] = team.get("name", f"ID:{team['id']}")
    return list(ids.items())  # [(id, name), ...]


def _slugify(text: str) -> str:
    text = unicodedata.normalize("NFKD", text).encode("ascii", "ignore").decode("ascii")
    text = re.sub(r"[^a-zA-Z0-9]+", "-", text).strip("-").lower()
    return text or "player"


def _build_player_basic(details_json: dict):
    """Aplatit la réponse Sofascore team/{id} (imbriquée sous 'team') vers le
    format plat attendu par ImportTennisPlayersFromCache::processBasicPlayerCacheFile
    (mêmes clés que les champs fillable du modèle Team)."""
    team = details_json.get("team") if isinstance(details_json, dict) else None
    if not team or not team.get("id"):
        return None

    info = team.get("playerTeamInfo") or {}
    basic = {
        "sofascore_id": team["id"],
        "name": team.get("name"),
        "slug": team.get("slug") or _slugify(team.get("name") or str(team["id"])),
        "gender": team.get("gender"),
    }
    if isinstance(team.get("ranking"), int):
        basic["ranking"] = team["ranking"]
    country_code = (team.get("country") or {}).get("alpha2")
    if country_code:
        basic["country_code"] = country_code

    birth_ts = info.get("birthDateTimestamp")
    if birth_ts:
        basic["date_of_birth"] = time.strftime("%Y-%m-%d", time.gmtime(birth_ts))

    height_m = info.get("height")
    if isinstance(height_m, (int, float)) and height_m > 0:
        basic["height"] = round(height_m * 100)  # m -> cm (colonne stockée en cm)

    weight_kg = info.get("weight")
    if isinstance(weight_kg, (int, float)) and weight_kg > 0:
        basic["weight"] = round(weight_kg)

    plays = info.get("plays")
    if plays:
        basic["playing_hand"] = "left" if "left" in plays.lower() else ("right" if "right" in plays.lower() else plays)

    if info.get("birthplace"):
        basic["birthplace"] = info["birthplace"]
    if info.get("residence"):
        basic["residence"] = info["residence"]

    return basic


def _fetch_tennis_players_with_details_from_prod() -> set:
    """Sofascore_id des joueurs tennis dont les détails statiques (naissance,
    taille, main directrice...) sont déjà en base de prod — permet de ne pas
    refaire ce fetch quand le cache local a été archivé/vidé, ces infos ne
    changeant plus une fois connues. Ne concerne QUE les détails."""
    try:
        url = "https://api.auxotracker.fr/api/tennis/players/with-details"
        r = requests.get(url, timeout=10)
        if r.status_code == 200 and r.json().get("success"):
            out = set()
            for v in r.json().get("data", []):
                try:
                    out.add(int(v))
                except (TypeError, ValueError):
                    pass
            return out
    except Exception as e:
        print(f"  ⚠️  Impossible de récupérer les joueurs tennis déjà détaillés en prod: {e}", file=sys.stderr)
    return set()


def _fetch_tennis_players_with_fresh_season_stats_from_prod(days: int = 7) -> set:
    """Sofascore_id des joueurs tennis dont les stats de la saison en cours
    ont été fetchées il y a moins de `days` jours en base de prod — évite de
    refetcher year-statistics à chaque run alors que le cache local est
    archivé/vidé après chaque sync. Les stats saison ne changent
    significativement qu'après plusieurs matchs joués, pas besoin de les
    refetcher tous les jours (réduit fortement le volume de requêtes en
    direct, utile pour éviter le rate-limit/challenge Sofascore)."""
    try:
        url = f"https://api.auxotracker.fr/api/tennis/players/with-fresh-season-stats?days={days}"
        r = requests.get(url, timeout=10)
        if r.status_code == 200 and r.json().get("success"):
            out = set()
            for v in r.json().get("data", []):
                try:
                    out.add(int(v))
                except (TypeError, ValueError):
                    pass
            return out
    except Exception as e:
        print(f"  ⚠️  Impossible de récupérer les joueurs tennis avec stats fraîches en prod: {e}", file=sys.stderr)
    return set()


# Le dossier "tennis_players" (comme tout top-level dir sous sofascore_cache)
# est archivé après chaque sync (voir send_cache_and_archive.sh), donc le
# cache négatif 24h des stats ne survit jamais d'un run au suivant. Ce fichier
# vit directement à la racine de sofascore_cache (pas un target d'archivage)
# pour retenir durablement les joueurs déjà établis (détails en prod) dont on
# sait qu'ils n'ont pas de stats — évite de les re-fetcher/404 à chaque run.
STATS_404_BLACKLIST_PATH = STORAGE_BASE / ".tennis_stats_404_blacklist.json"
STATS_404_BLACKLIST_TTL = 183 * 86400  # ~6 mois


def _load_stats_404_blacklist() -> dict:
    try:
        if STATS_404_BLACKLIST_PATH.exists():
            return json.loads(STATS_404_BLACKLIST_PATH.read_text())
    except Exception:
        pass
    return {}


def _save_stats_404_blacklist(blacklist: dict) -> None:
    try:
        STATS_404_BLACKLIST_PATH.write_text(json.dumps(blacklist))
    except Exception as e:
        print(f"  ⚠️  Impossible d'écrire le blacklist stats 404: {e}", file=sys.stderr)


def _fetch_tennis_players_with_stats_not_found_from_prod(year: int, days: int = 183) -> set:
    """Sofascore_id des joueurs tennis dont l'absence de stats year-statistics
    a été confirmée (404) il y a moins de `days` jours, EN PROD — partagé
    entre toutes les machines (contrairement au blacklist local qui ne vit
    que sur l'ordi où le fetch a tourné). Évite de re-tenter un 404 déjà
    découvert ailleurs."""
    try:
        url = "https://api.auxotracker.fr/api/tennis/players/with-stats-not-found"
        r = requests.get(url, params={"year": year, "days": days}, timeout=10)
        if r.status_code == 200 and r.json().get("success"):
            out = set()
            for v in r.json().get("data", []):
                try:
                    out.add(int(v))
                except (TypeError, ValueError):
                    pass
            return out
    except Exception as e:
        print(f"  ⚠️  Impossible de récupérer les joueurs tennis sans stats confirmées en prod: {e}", file=sys.stderr)
    return set()


def _report_tennis_player_stats_not_found_to_prod(pid: int, year: int) -> None:
    """Signale immédiatement à prod qu'un 404 year-statistics a été confirmé
    pour ce joueur/année, pour que les autres machines en bénéficient sans
    attendre le prochain cycle sync+import. Best-effort : une erreur ici ne
    doit jamais faire échouer le fetch."""
    try:
        url = f"https://api.auxotracker.fr/api/tennis/players/{pid}/stats-not-found"
        requests.post(url, data={"year": year}, timeout=10)
    except Exception as e:
        print(f"  ⚠️  Impossible de signaler le 404 stats joueur {pid} en prod: {e}", file=sys.stderr)


# Fiches joueurs déjà en prod : relues chez Sofascore tous les 30 jours (photo,
# résidence, poids...), au plus 50 par run pour ne pas rallonger l'import.
DETAILS_REFRESH_PATH = STORAGE_BASE / ".tennis_details_refreshed.json"
DETAILS_REFRESH_AGE = 30 * 86400
DETAILS_REFRESH_MAX_PER_RUN = 50


# Le tennis appelle fetch_player_details() match par match : ces états valent
# pour tout le run.
_details_refreshed_this_run = 0
_tennis_photos_in_prod = None


def _details_due(pid: int, refreshed: dict, now: float) -> bool:
    """Fiche déjà en prod, à relire maintenant ?"""
    return (_details_refreshed_this_run < DETAILS_REFRESH_MAX_PER_RUN
            and now - refreshed.get(str(pid), 0) > DETAILS_REFRESH_AGE)


def fetch_player_details(driver: webdriver.Chrome, player_ids: list, cache_dir: Path, year: int):
    """Fetch and cache player details, stats, and images for all given player IDs."""
    players_dir = cache_dir / "players"
    stats_dir = players_dir / "statistics"
    logos_dir = players_dir / "logos"
    meta_dir = cache_dir / "metadata"
    for d in (players_dir, stats_dir, logos_dir, meta_dir):
        d.mkdir(parents=True, exist_ok=True)

    total = len(player_ids)
    print(f"\n👤 Fetch détails joueurs: {total} joueur(s)")

    already_detailed_prod = _fetch_tennis_players_with_details_from_prod()
    if already_detailed_prod:
        print(f"  ⏭️  {len(already_detailed_prod)} joueur(s) déjà détaillé(s) en prod — skip détails")

    fresh_stats_prod = _fetch_tennis_players_with_fresh_season_stats_from_prod(days=7)
    if fresh_stats_prod:
        print(f"  ⏭️  {len(fresh_stats_prod)} joueur(s) avec stats saison < 7 jours en prod — skip stats")

    stats_not_found_prod = _fetch_tennis_players_with_stats_not_found_from_prod(year, days=STATS_404_BLACKLIST_TTL // 86400)
    if stats_not_found_prod:
        print(f"  ⏭️  {len(stats_not_found_prod)} joueur(s) avec 404 stats confirmé en prod (partagé) — skip stats")

    stats_404_blacklist = _load_stats_404_blacklist()

    try:
        details_refreshed = json.loads(DETAILS_REFRESH_PATH.read_text())
    except Exception:
        details_refreshed = {}

    global _details_refreshed_this_run, _tennis_photos_in_prod
    if _tennis_photos_in_prod is None:
        _tennis_photos_in_prod = _fetch_teams_with_logo_from_prod()

    for i, (pid, name) in enumerate(player_ids, 1):
        print(f"  [{i}/{total}] {name} (ID: {pid})")
        made_request = False

        # --- Details ---
        details_file = players_dir / f"player_details_{pid}.json"
        meta_key = f"player_details_{pid}"
        meta_file = meta_dir / (hashlib.md5(meta_key.encode()).hexdigest() + ".meta")

        if details_file.exists() and meta_file.exists():
            try:
                meta = json.loads(meta_file.read_text())
                age = time.time() - (meta.get("timestamp") or 0)
                if not meta.get("negative_cache") and age < 7 * 86400:
                    print(f"    ⏭️  Détails en cache (âge: {age/3600:.1f}h)")
                elif meta.get("negative_cache") and age < 86400:
                    print(f"    ⏭️  Cache négatif détails (âge: {age/3600:.1f}h)")
                    # Ne pas faire continue ici — on vérifie quand même les stats
            except Exception:
                pass
        elif pid in already_detailed_prod and not _details_due(pid, details_refreshed, time.time()):
            print(f"    ⏭️  Détails déjà en prod — skip")
        else:
            url = f"https://www.sofascore.com/api/v1/team/{pid}"
            made_request = True
            if pid in already_detailed_prod:
                _details_refreshed_this_run += 1
                print(f"    🔄 Fiche de plus de 30 jours — relecture")
            data, http_status = fetch_json(driver, url, with_status=True)
            if data and "error" not in data:
                details_file.write_text(json.dumps(data, ensure_ascii=False))
                meta_file.write_text(json.dumps({
                    "timestamp": int(time.time()),
                    "url": url,
                    "player_id": pid,
                    "player_name": data.get("team", {}).get("name", name),
                }, ensure_ascii=False))
                print(f"    ✅ Détails écrits")
                details_refreshed[str(pid)] = int(time.time())
                try:
                    DETAILS_REFRESH_PATH.write_text(json.dumps(details_refreshed))
                except Exception:
                    pass
            elif http_status == 404:
                # Vraie absence confirmée — seul cas qui justifie un cache
                # négatif de 24h (voir même logique pour les stats/last_events :
                # un 403 est un blocage temporaire, pas une absence de donnée,
                # et ne doit jamais être mis en cache négatif — sinon un
                # blocage anti-bot passager marque à tort des joueurs réels
                # comme indisponibles pendant 24h, constaté le 2026-09-30).
                meta_file.write_text(json.dumps({
                    "timestamp": int(time.time()),
                    "url": url,
                    "player_id": pid,
                    "player_name": name,
                    "negative_cache": True,
                }, ensure_ascii=False))
                print(f"    ⚠️  Détails non disponibles (404 confirmé, cache négatif)")
            else:
                print(f"    ⚠️  Détails non disponibles (statut: {http_status}, pas de cache négatif — retenté au prochain passage)")

        # --- Basic (fichier plat pour l'import PHP, dérivé des détails) ---
        if details_file.exists():
            try:
                details_json = json.loads(details_file.read_text())
                basic = _build_player_basic(details_json)
                if basic:
                    basic_file = players_dir / f"player_basic_{pid}.json"
                    basic_file.write_text(json.dumps(basic, ensure_ascii=False))
            except Exception as e:
                print(f"    ⚠️  Erreur génération player_basic: {e}", file=sys.stderr)

        # --- Statistics ---
        stats_file = stats_dir / f"player_statistics_{pid}.json"
        need_stats_fetch = True

        if pid in stats_not_found_prod:
            print(f"    ⏭️  Stats 404 confirmé en prod (partagé entre machines) — skip")
            need_stats_fetch = False

        blacklist_entry = stats_404_blacklist.get(str(pid))
        if (
            need_stats_fetch
            and blacklist_entry
            and pid in already_detailed_prod
            and time.time() - blacklist_entry < STATS_404_BLACKLIST_TTL
        ):
            age_days = (time.time() - blacklist_entry) / 86400
            print(f"    ⏭️  Stats 404 confirmé (joueur établi, blacklist âge: {age_days:.1f}j) — skip")
            need_stats_fetch = False

        if need_stats_fetch and pid in fresh_stats_prod:
            print(f"    ⏭️  Stats saison < 7 jours en prod — skip")
            need_stats_fetch = False

        if need_stats_fetch and stats_file.exists():
            try:
                existing = json.loads(stats_file.read_text())
                if existing.get("_negative_cache"):
                    # Un vrai 404 (donnée confirmée absente) reste en cache ~6 mois.
                    # Un échec ambigu (statut inconnu/transitoire) est retenté
                    # immédiatement plutôt que bloqué tout ce temps.
                    if existing.get("_http_status") == 404:
                        cached_at = existing.get("_cached_at", 0)
                        if time.time() - cached_at < STATS_404_BLACKLIST_TTL:
                            print(f"    ⏭️  Stats cache négatif (404 confirmé, âge: {(time.time()-cached_at)/86400:.1f}j)")
                            need_stats_fetch = False
                else:
                    print(f"    ⏭️  Stats déjà en cache")
                    need_stats_fetch = False
            except Exception:
                pass  # fichier corrompu → on re-fetch

        if need_stats_fetch:
            url = f"https://www.sofascore.com/api/v1/team/{pid}/year-statistics/{year}"
            made_request = True
            data, http_status = fetch_json(driver, url, with_status=True)
            if data and "error" not in data and not data.get("_negative_cache"):
                data["_fetched_year"] = year
                stats_file.write_text(json.dumps(data, ensure_ascii=False))
                print(f"    ✅ Stats {year} écrites")
            else:
                # Écrire un negative cache — TTL ~6 mois uniquement si le
                # statut confirme une vraie absence (404), sinon retenté au
                # prochain passage (voir vérification ci-dessus).
                stats_file.write_text(json.dumps({
                    "_negative_cache": True,
                    "_url": url,
                    "_http_status": http_status,
                    "_cached_at": int(time.time()),
                    "_expires_at": time.strftime("%Y-%m-%d %H:%M:%S", time.localtime(time.time() + STATS_404_BLACKLIST_TTL)),
                }, ensure_ascii=False))
                print(f"    ⚠️  Stats non disponibles (statut: {http_status}, cache négatif écrit)")
                if http_status == 404 and pid in already_detailed_prod:
                    stats_404_blacklist[str(pid)] = time.time()
                    _save_stats_404_blacklist(stats_404_blacklist)
                    _report_tennis_player_stats_not_found_to_prod(pid, year)

        # --- Statistics année précédente (plus de données pour le score) ---
        # Cache PERMANENT : une saison passée ne change plus une fois terminée,
        # pas besoin de TTL comme pour l'année en cours — mais un 404 doit
        # quand même être marqué (fichier négatif, sans TTL) sinon rien n'est
        # écrit et ce joueur est re-fetché/re-404 à chaque run indéfiniment
        # (constaté le 2026-10-14).
        prev_year = year - 1
        stats_prev_file = stats_dir / f"player_statistics_prevyear_{pid}.json"
        if not stats_prev_file.exists():
            url = f"https://www.sofascore.com/api/v1/team/{pid}/year-statistics/{prev_year}"
            made_request = True
            data, http_status = fetch_json(driver, url, with_status=True)
            if data and "error" not in data and not data.get("_negative_cache"):
                data["_fetched_year"] = prev_year
                stats_prev_file.write_text(json.dumps(data, ensure_ascii=False))
                print(f"    ✅ Stats {prev_year} (année précédente) écrites")
            elif http_status == 404:
                stats_prev_file.write_text(json.dumps({
                    "_negative_cache": True,
                    "_http_status": 404,
                    "_fetched_year": prev_year,
                    "_cached_at": int(time.time()),
                }, ensure_ascii=False))

        # --- Image ---
        logo_file = logos_dir / f"{pid}.png"
        img_meta_file = meta_dir / f"player_image_{pid}.meta"
        if pid in _tennis_photos_in_prod:
            print(f"    ⏭️  Image déjà en prod — skip")
        elif not _is_real_image_file(logo_file):
            # Check tombstone
            if img_meta_file.exists():
                try:
                    m = json.loads(img_meta_file.read_text())
                    if m.get("negative_cache") and (time.time() - (m.get("timestamp") or 0)) < 86400:
                        print(f"    ⏭️  Image tombstone valide")
                        continue
                except Exception:
                    pass

            img_url = f"https://api.sofascore.com/api/v1/team/{pid}/image"
            made_request = True
            try:
                content = _browser_fetch_image(driver, img_url)
                if content:
                    logo_file.write_bytes(content)
                    print(f"    ✅ Image téléchargée")
                else:
                    img_meta_file.write_text(json.dumps({
                        "timestamp": int(time.time()),
                        "url": img_url,
                        "player_id": pid,
                        "player_name": name,
                        "negative_cache": True,
                    }, ensure_ascii=False))
                    print(f"    ⚠️  Image non disponible (tombstone)")
            except Exception as e:
                print(f"    ⚠️  Erreur image: {e}", file=sys.stderr)

        if made_request:
            _polite_sleep((0.9, 1.8))
            # Pas d'appel à maybe_run_prod_sync() ici : le déclenchement se
            # fait désormais explicitement dans la boucle par lot de matchs
            # de fetch_tennis (voir MATCH_BATCH_SIZE) — un appel ici en plus
            # créait un import déclenché en plein milieu du fetch d'un match,
            # avec un sync prod parfois sauté silencieusement (force=False
            # ici vs force=True dans la boucle), constaté le 2026-09-30.


def fetch_player_rankings(driver: webdriver.Chrome, player_ids: list, cache_dir: Path):
    """Fetch team/{id}/rankings (ATP/WTA + UTR + livetennis) pour chaque joueur.

    Cache local avec TTL 7 jours (le classement ne change qu'une fois par
    semaine côté ATP/WTA) — évite de re-fetcher à chaque run."""
    rankings_dir = cache_dir / "players" / "rankings"
    rankings_dir.mkdir(parents=True, exist_ok=True)

    total = len(player_ids)
    print(f"\n🏅 Fetch rankings/UTR: {total} joueur(s)")
    fetched = 0
    for i, (pid, name) in enumerate(player_ids, 1):
        out_file = rankings_dir / f"rankings_{pid}.json"
        if out_file.exists():
            try:
                age = time.time() - out_file.stat().st_mtime
                if age < 7 * 86400:
                    continue
            except Exception:
                pass

        url = f"https://www.sofascore.com/api/v1/team/{pid}/rankings"
        data = fetch_json(driver, url)
        if data and "rankings" in data:
            out_file.write_text(json.dumps(data, ensure_ascii=False))
            fetched += 1
        _polite_sleep((0.9, 1.8))
        # Pas d'appel à maybe_run_prod_sync() ici — voir fetch_player_details.
        if i % 50 == 0:
            print(f"  [{i}/{total}] traités... ({fetched} nouveaux)")
    print(f"  📊 Rankings fetchés: {fetched}/{total}")


def fetch_player_point_by_point_history(driver: webdriver.Chrome, player_ids: list, cache_dir: Path, max_recent: int = 3):
    """Fetch event/{id}/point-by-point pour les derniers matchs TERMINÉS de chaque
    joueur (via team/{id}/events/last/0) — sert à calculer empiriquement la
    fréquence réelle d'atteindre 15-15/30-30/40-40 dans le 1er set, plutôt
    qu'un modèle théorique. Cache PERMANENT (un match passé ne change plus) :
    au fil des jours, de moins en moins de nouveaux fetches sont nécessaires."""
    pbp_dir = cache_dir / "players" / "point_by_point"
    pbp_processed_dir = pbp_dir / "processed"
    pbp_dir.mkdir(parents=True, exist_ok=True)

    # Cache de team/{id}/events/last/0 — jamais mis en cache jusqu'ici, alors
    # que ce même endpoint est rappelé pour TOUS les joueurs à CHAQUE run (les
    # derniers matchs d'un joueur ne changent qu'une fois par jour au plus,
    # quand il joue). Ce fetch, non caché, est celui qui génère le plus gros
    # volume de vraies requêtes live du pipeline — la cause principale du
    # rate-limit atteint pendant cette étape (constaté le 2026-09-29).
    last_events_dir = cache_dir / "players" / "last_events"
    last_events_dir.mkdir(parents=True, exist_ok=True)
    LAST_EVENTS_CACHE_TTL = 20 * 3600  # 20h

    total = len(player_ids)
    print(f"\n🎯 Fetch historique point-by-point: {total} joueur(s) (max {max_recent} matchs récents/joueur)")
    fetched, skipped_cached = 0, 0

    # Backoff adaptatif : ce endpoint (team/{id}/events/last/0), appelé en
    # boucle rapide pour ~centaines/milliers de joueurs avec un intervalle
    # quasi fixe, est repéré par l'anti-bot comme un pattern de scraping même
    # via un vrai navigateur — contrairement aux autres étapes (moins
    # répétitives) qui passent sans souci. Un 403 isolé ne déclenche qu'une
    # pause courte (retries internes de fetch_json), mais des 403 consécutifs
    # signalent qu'on a franchi le seuil de rate-limit : on marque alors une
    # vraie pause pour laisser la fenêtre se refermer, au lieu d'enchaîner à
    # la même cadence qui ne fait qu'aggraver le blocage.
    consecutive_403 = 0
    LONG_PAUSE_AFTER = 3
    LONG_PAUSE_SECONDS = 90
    # Joueurs dont le fetch a échoué en 403 (bloqué temporairement, PAS une
    # vraie absence de données) — on ne les met PAS en cache négatif (sinon on
    # les traiterait comme "confirmé sans events" pendant 20h), on les
    # retentera une fois à la fin, après une pause plus longue.
    retry_queue_403 = []

    def _fetch_last_events_once(pid):
        nonlocal consecutive_403
        url = f"https://www.sofascore.com/api/v1/team/{pid}/events/last/0"
        data, http_status = fetch_json(driver, url, with_status=True)

        if http_status == 403:
            consecutive_403 += 1
            if consecutive_403 >= LONG_PAUSE_AFTER:
                print(f"  ⏸️  {consecutive_403} x 403 consécutifs — pause de {LONG_PAUSE_SECONDS}s pour laisser le rate-limit se refermer...", file=sys.stderr)
                time.sleep(LONG_PAUSE_SECONDS)
                consecutive_403 = 0
        else:
            consecutive_403 = 0

        if data and "events" in data:
            (last_events_dir / f"last_events_{pid}.json").write_text(json.dumps(data, ensure_ascii=False))
        elif http_status != 403:
            (last_events_dir / f"last_events_{pid}.json").write_text(json.dumps({"_negative_cache": True, "_http_status": http_status}, ensure_ascii=False))
        return data, http_status

    def _process_player_events(data):
        """Traite les events['events'] d'un joueur : fetch le point-by-point
        des derniers matchs terminés (hors doubles), jusqu'à max_recent."""
        nonlocal fetched, skipped_cached, consecutive_403
        new_for_player = 0
        for event in data["events"]:
            if new_for_player >= max_recent:
                break
            if (event.get("status", {}).get("type") != "finished"):
                continue
            tournament_name = (event.get("tournament") or {}).get("name", "").lower()
            if "doubles" in tournament_name:
                continue

            event_id = event.get("id")
            if not event_id:
                continue

            pbp_file = pbp_dir / f"pbp_{event_id}.json"
            pbp_processed_file = pbp_processed_dir / f"pbp_{event_id}.json"
            if pbp_file.exists() or pbp_processed_file.exists():
                skipped_cached += 1
                continue

            pbp_url = f"https://www.sofascore.com/api/v1/event/{event_id}/point-by-point"
            pbp_data, pbp_status = fetch_json(driver, pbp_url, with_status=True)
            if pbp_status == 403:
                consecutive_403 += 1
                if consecutive_403 >= LONG_PAUSE_AFTER:
                    print(f"  ⏸️  {consecutive_403} x 403 consécutifs — pause de {LONG_PAUSE_SECONDS}s pour laisser le rate-limit se refermer...", file=sys.stderr)
                    time.sleep(LONG_PAUSE_SECONDS)
                    consecutive_403 = 0
            else:
                consecutive_403 = 0
            if pbp_data and "pointByPoint" in pbp_data:
                pbp_data["_home_team_id"] = (event.get("homeTeam") or {}).get("id")
                pbp_data["_away_team_id"] = (event.get("awayTeam") or {}).get("id")
                pbp_file.write_text(json.dumps(pbp_data, ensure_ascii=False))
                fetched += 1
                new_for_player += 1
            elif pbp_status == 404:
                # Match terminé sans point-by-point dispo sur Sofascore : fait
                # acquis et permanent (un match passé ne change plus), cache
                # négatif sans TTL pour ne jamais re-fetcher ce match.
                pbp_file.write_text(json.dumps({
                    "_negative_cache": True,
                    "_http_status": 404,
                    "_cached_at": int(time.time()),
                }, ensure_ascii=False))
            _polite_sleep((1.2, 2.2))

    for i, (pid, name) in enumerate(player_ids, 1):
        last_events_file = last_events_dir / f"last_events_{pid}.json"
        data = None

        if last_events_file.exists():
            try:
                age = time.time() - last_events_file.stat().st_mtime
                if age < LAST_EVENTS_CACHE_TTL:
                    cached = json.loads(last_events_file.read_text())
                    if not cached.get("_negative_cache"):
                        data = cached
                    skipped_cached += 1
            except Exception:
                pass

        if data is None:
            data, http_status = _fetch_last_events_once(pid)
            if http_status == 403:
                retry_queue_403.append((pid, name))

        if not data or "events" not in data:
            _polite_sleep((1.2, 2.2))
            continue

        _process_player_events(data)

        if i % 50 == 0:
            print(f"  [{i}/{total}] traités... ({fetched} nouveaux, {skipped_cached} déjà en cache)")
        _polite_sleep((1.0, 1.8))
        # Pas d'appel à maybe_run_prod_sync() ici — voir fetch_player_details.

    # Retry final : les joueurs dont le fetch team/{id}/events/last/0 a
    # échoué en 403 (bloqué temporairement, pas mis en cache négatif) sont
    # retentés une seule fois après une pause plus longue — le rate-limit
    # s'est souvent refermé entre-temps, sans perdre ces données pour autant.
    if retry_queue_403:
        print(f"\n🔁 Retry final pour {len(retry_queue_403)} joueur(s) bloqués en 403 (pause de 3 min avant de retenter)...")
        time.sleep(180)
        retried_ok = 0
        for pid, name in retry_queue_403:
            data, http_status = _fetch_last_events_once(pid)
            if data and "events" in data:
                retried_ok += 1
                _process_player_events(data)
            _polite_sleep((1.2, 2.2))
        print(f"  📊 Retry 403: {retried_ok}/{len(retry_queue_403)} récupérés avec succès")

    print(f"  📊 Point-by-point nouveaux: {fetched} | déjà en cache (skip): {skipped_cached}")


def fetch_h2h_and_odds_for_events(driver: webdriver.Chrome, events: list, cache_dir: Path):
    """Fetch H2H détaillé (event/{customId}/h2h/events) et cotes (event/{id}/odds/1/all)
    pour chaque match du jour. Volume borné par le nombre de matchs (pas de joueurs)."""
    h2h_dir = cache_dir / "tournaments" / "h2h"
    odds_dir = cache_dir / "tournaments" / "odds"
    h2h_dir.mkdir(parents=True, exist_ok=True)
    odds_dir.mkdir(parents=True, exist_ok=True)

    total = len(events)
    print(f"\n🤝 Fetch H2H + cotes: {total} match(s) du jour")
    h2h_ok, odds_ok = 0, 0
    for i, event in enumerate(events, 1):
        event_id = event.get("id")
        custom_id = event.get("customId")
        if not event_id:
            continue

        h2h_file = h2h_dir / f"h2h_{event_id}.json"
        if not h2h_file.exists() and custom_id:
            url = f"https://www.sofascore.com/api/v1/event/{custom_id}/h2h/events"
            data = fetch_json(driver, url)
            if data and "events" in data:
                h2h_file.write_text(json.dumps(data, ensure_ascii=False))
                h2h_ok += 1
            _polite_sleep((0.9, 1.8))

        odds_file = odds_dir / f"odds_{event_id}.json"
        if not odds_file.exists():
            url = f"https://www.sofascore.com/api/v1/event/{event_id}/odds/1/all"
            data = fetch_json(driver, url)
            if data and "markets" in data:
                odds_file.write_text(json.dumps(data, ensure_ascii=False))
                odds_ok += 1
            _polite_sleep((0.9, 1.8))

        # Pas d'appel à maybe_run_prod_sync() ici — voir fetch_player_details.
        if i % 50 == 0:
            print(f"  [{i}/{total}] traités...")

    print(f"  📊 H2H écrits: {h2h_ok} | Cotes écrites: {odds_ok} (sur {total} matchs)")


# ---------------------------------------------------------------------------
# Generic sports (scheduled-tournaments pagination + featured-events + standings)
# ---------------------------------------------------------------------------

def extract_unique_tournament_ids(cache_dir: Path) -> dict:
    """Extract unique tournament sofascore IDs from cached page_*.json files."""
    ids = {}
    for p in sorted(cache_dir.glob("page_*.json")):
        try:
            data = json.loads(p.read_text())
            if data.get("_negative_cache"):
                continue
            for entry in data.get("scheduled", data.get("uniqueTournaments", [])):
                t = entry.get("tournament", {})
                ut = t.get("uniqueTournament", {})
                uid = ut.get("id")
                if uid:
                    ids[uid] = ut.get("name", f"ID:{uid}")
        except Exception:
            pass
    return ids


# Import sur plusieurs jours (import_window.sh) : date de dernière lecture des
# classements et des effectifs, relus au plus une fois par semaine. À la racine
# de sofascore_cache, hors des dossiers envoyés et archivés.
WINDOW_REREAD_AGE = 7 * 86400


class ReadMemory:
    """{"standings": {tournoi: epoch}, "squads": {équipe: epoch}} pour un sport."""

    def __init__(self, sport: str):
        self.path = STORAGE_BASE / f".window_state_{sport.replace('-', '_')}.json"
        try:
            self.data = json.loads(self.path.read_text())
        except Exception:
            self.data = {}

    def recent(self, kind: str, key) -> bool:
        return time.time() - self.data.get(kind, {}).get(str(key), 0) < WINDOW_REREAD_AGE

    def mark(self, kind: str, key) -> None:
        self.data.setdefault(kind, {})[str(key)] = int(time.time())
        tmp = self.path.with_suffix(".tmp")
        tmp.write_text(json.dumps(self.data))
        tmp.replace(self.path)


def _season_from_events(cache_dir: Path, uid):
    """Saison du tournoi d'après ses matchs déjà en cache (évite une requête
    featured-events par tournoi)."""
    try:
        for e in json.loads((cache_dir / f"tournament_events_{uid}.json").read_text()).get("events", []):
            if (e.get("season") or {}).get("id"):
                return e["season"]
    except Exception:
        pass
    return None


def fetch_sport_standings(driver: webdriver.Chrome, cache_dir: Path, unique_ids: dict, memory: "ReadMemory" = None):
    """Classements de chaque tournoi. `memory` : ignore ceux lus depuis < 7 jours."""
    if memory is not None:
        unique_ids = {u: n for u, n in unique_ids.items() if not memory.recent("standings", u)}
    total = len(unique_ids)
    print(f"\n  👥 Fetch standings pour {total} ligues via Chrome...")
    standings_count = 0

    for i, (uid, name) in enumerate(unique_ids.items(), 1):
        # --- featured-events → get season ID ---
        featured_file = cache_dir / f"featured_events_{uid}.json"
        season_id = None

        if not featured_file.exists():
            season = _season_from_events(cache_dir, uid)
            if season:
                # Même forme que featured-events : lu par getSeasonIdFromCache (PHP).
                featured_file.write_text(json.dumps({"featuredEvents": [{"season": season}]}, ensure_ascii=False))

        if featured_file.exists():
            try:
                cached = json.loads(featured_file.read_text())
                if not cached.get("_negative_cache"):
                    events = cached.get("featuredEvents", [])
                    for ev in events:
                        sid = (ev.get("tournament", {}).get("season", {}).get("id")
                               or ev.get("season", {}).get("id"))
                        if sid:
                            season_id = sid
                            break
                    if season_id:
                        print(f"  [{i}/{total}] {name} — featured-events en cache, season={season_id}")
            except Exception:
                pass

        if season_id is None and not (featured_file.exists() and
                                       json.loads(featured_file.read_text()).get("_negative_cache")):
            url = f"https://www.sofascore.com/api/v1/unique-tournament/{uid}/featured-events"
            data = fetch_json(driver, url)
            if data and "error" not in data:
                featured_file.write_text(json.dumps(data, ensure_ascii=False))
                events = data.get("featuredEvents", [])
                for ev in events:
                    sid = (ev.get("tournament", {}).get("season", {}).get("id")
                           or ev.get("season", {}).get("id"))
                    if sid:
                        season_id = sid
                        break
                if season_id:
                    print(f"  [{i}/{total}] {name} — featured-events OK, season={season_id}")
                else:
                    print(f"  [{i}/{total}] {name} — featured-events sans season ID ({len(events)} events)")
            else:
                neg = {"_negative_cache": True, "error": str(data), "fetched_at": datetime.now().isoformat()}
                featured_file.write_text(json.dumps(neg, ensure_ascii=False))
                print(f"  [{i}/{total}] {name} — featured-events KO (cache négatif)")
            _polite_sleep((0.9, 1.8))

        if season_id is None:
            continue

        # --- standings ---
        standings_file = cache_dir / f"standings_{uid}_{season_id}.json"
        if standings_file.exists():
            try:
                cached = json.loads(standings_file.read_text())
                if not cached.get("_negative_cache"):
                    print(f"  [{i}/{total}] {name} — standings déjà en cache")
                    standings_count += 1
                    if memory is not None:
                        memory.mark("standings", uid)
                    continue
            except Exception:
                pass

        url = f"https://www.sofascore.com/api/v1/unique-tournament/{uid}/season/{season_id}/standings/total"
        data, status = fetch_json(driver, url, with_status=True)
        if memory is not None and status in (200, 404):
            memory.mark("standings", uid)
        if data and "error" not in data:
            standings_file.write_text(json.dumps(data, ensure_ascii=False))
            rows = sum(len(g.get("rows", [])) for g in data.get("standings", []))
            print(f"  [{i}/{total}] {name} — standings OK ({rows} équipes)")
            standings_count += 1
        else:
            neg = {"_negative_cache": True, "error": str(data), "fetched_at": datetime.now().isoformat()}
            standings_file.write_text(json.dumps(neg, ensure_ascii=False))
            print(f"  [{i}/{total}] {name} — standings KO (cache négatif)")
        _polite_sleep((0.9, 1.8))

    print(f"  📊 Standings mis en cache: {standings_count}/{total}")


def fetch_generic_scheduled_events(driver: webdriver.Chrome, cache_dir: Path, unique_ids: dict, target_date: str, sport_label: str,
                                   max_age: float = None) -> int:
    """
    Pour chaque tournoi (unique_ids), fetche
    unique-tournament/{id}/scheduled-events/{target_date} et cache le résultat
    dans tournament_events_{id}.json (même format que fetch_tennis_scheduled_events,
    généralisé aux sports en mode scheduled_tournaments : football, basketball, etc.)

    Ces fichiers sont ensuite lus par le trait PHP ImportsMatchesFromCache pour
    persister les matchs en BDD. Contrairement à featured_events_{id}.json (un
    seul match "à la une", pas forcément du jour), ceci contient le programme
    réel du jour pour ce tournoi.

    max_age (secondes) : relit les fichiers plus anciens (horaires modifiés,
    reports). Si la relecture échoue, l'ancien contenu est gardé.
    """
    dt = datetime.strptime(target_date, "%Y-%m-%d")
    day_start = int(dt.replace(tzinfo=timezone.utc).timestamp()) - 3600
    day_end   = int(dt.replace(tzinfo=timezone.utc).timestamp()) + 86400 + 3600

    total = len(unique_ids)
    print(f"\n  📅 Fetch scheduled-events du jour pour {total} tournois {sport_label}...")

    total_events = 0
    for i, (uid, name) in enumerate(unique_ids.items(), 1):
        cache_file = cache_dir / f"tournament_events_{uid}.json"
        has_events = False

        if cache_file.exists():
            try:
                cached = json.loads(cache_file.read_text())
                has_events = not cached.get("_negative_cache")
                if has_events and (max_age is None or time.time() - cache_file.stat().st_mtime < max_age):
                    n = len(cached.get("events", []))
                    print(f"  [{i}/{total}] {name} — cache ({n} matchs)")
                    total_events += n
                    continue
            except Exception:
                pass

        url = f"https://www.sofascore.com/api/v1/unique-tournament/{uid}/scheduled-events/{target_date}"
        data = fetch_json(driver, url)

        today_events = []
        if data and "error" not in data:
            for e in data.get("events", []):
                ts = e.get("startTimestamp", 0)
                if day_start <= ts <= day_end:
                    today_events.append(e)

        if today_events:
            cache_file.write_text(json.dumps({"events": today_events}, ensure_ascii=False))
            print(f"  [{i}/{total}] {name} — {len(today_events)} matchs")
            total_events += len(today_events)
        elif not has_events or (data and "error" not in data):
            cache_file.write_text(json.dumps({"_negative_cache": True, "fetched_at": datetime.now().isoformat()}, ensure_ascii=False))

        _polite_sleep((0.7, 1.4))

    print(f"  📊 Total matchs {sport_label} du jour: {total_events}")
    return total_events


def fetch_team_players(driver: webdriver.Chrome, cache_dir: Path, team_ids: dict, label: str,
                       memory: "ReadMemory" = None, limit: int = 0) -> int:
    """
    Télécharge l'effectif complet de chaque équipe via team/{id}/players —
    endpoint qui renvoie la liste réelle des joueurs (contrairement à
    team/.../top-players/overall, qui ne renvoie que les meneurs statistiques
    par catégorie et 404 pour beaucoup de petites équipes/compétitions, cf.
    tests manuels lors du développement). Pas besoin de league_id/season_id.

    Écrit dans {cache_dir}/team_players/{teamId}.json — lu par le pipeline PHP
    (ImportSportFromCache::importPlayersForTeam) pour créer/mettre à jour les
    Player, sans jamais taper l'API Sofascore depuis le serveur (bloquée 403).

    `memory` : ignore les effectifs lus depuis moins de 7 jours. `limit` : au
    plus ce nombre d'équipes (0 = toutes), le reste au run suivant. Retourne le
    nombre d'équipes demandées.
    """
    players_dir = cache_dir / "team_players"
    players_dir.mkdir(parents=True, exist_ok=True)

    if memory is not None:
        team_ids = {t: n for t, n in team_ids.items() if not memory.recent("squads", t)}
        if limit:
            team_ids = dict(list(team_ids.items())[:limit])
    total = len(team_ids)
    if total == 0:
        return 0
    print(f"\n  🧑‍🤝‍🧑 Fetch effectifs pour {total} équipes {label}...")

    # Un 404 (Sofascore n'a pas d'effectif) est définitif pour la journée ; toute
    # autre erreur (extension muette, 403) est retentée en fin de passe, puis au
    # prochain run — sinon de grands clubs restent sans joueurs.
    todo = []
    for tid in team_ids:
        try:
            cached = json.loads((players_dir / f"{tid}.json").read_text())
            if not cached.get("_negative_cache") or cached.get("status") == 404:
                if memory is not None:
                    memory.mark("squads", tid)
                continue
        except Exception:
            pass
        todo.append(tid)

    fetched = 0
    for attempt in range(2):
        failed = []
        for tid in todo:
            url = f"https://www.sofascore.com/api/v1/team/{tid}/players"
            data, status = fetch_json(driver, url, with_status=True)
            cache_file = players_dir / f"{tid}.json"
            if data and "error" not in data and data.get("players"):
                cache_file.write_text(json.dumps(data, ensure_ascii=False))
                fetched += 1
            else:
                # Réponse 200 sans joueurs = effectif vide, même sens qu'un 404.
                status = 404 if status == 200 else status
                neg = {"_negative_cache": True, "status": status, "fetched_at": datetime.now().isoformat()}
                cache_file.write_text(json.dumps(neg, ensure_ascii=False))
                if status != 404:
                    failed.append(tid)
            if memory is not None and tid not in failed:
                memory.mark("squads", tid)
            _polite_sleep((0.7, 1.4))
        todo = failed
        if not todo:
            break
        print(f"  🔁 {len(todo)} effectifs en échec{', nouvelle tentative' if attempt == 0 else ', à reprendre au prochain run'}")

    print(f"  📊 Effectifs équipes mis en cache: {fetched}/{total}")
    return total


def extract_player_ids_from_team_players_files(cache_dir: Path) -> dict:
    """Scanne team_players/*.json pour en extraire l'id+nom de chaque joueur trouvé."""
    ids = {}
    dir_path = cache_dir / "team_players"
    if not dir_path.is_dir():
        return ids
    for p in dir_path.glob("*.json"):
        try:
            data = json.loads(p.read_text())
            if data.get("_negative_cache"):
                continue
            for entry in data.get("players", []):
                player = entry.get("player")
                if player and player.get("id"):
                    ids[player["id"]] = player.get("name", f"ID:{player['id']}")
        except Exception:
            pass
    return ids


# Joueurs sans photo chez Sofascore : retenus 7 jours, comme les logos de
# tournois. À la racine de sofascore_cache, hors des dossiers archivés.
PLAYER_IMAGE_MISSING_PATH = STORAGE_BASE / ".player_image_missing.json"
PLAYER_IMAGE_MISSING_TTL = 7 * 86400
# Échecs non définitifs d'affilée (403, extension muette) avant d'abandonner
# les photos : insister pendant des heures sur un blocage ne sert à rien.
PLAYER_IMAGE_MAX_FAILURES = 10
PLAYER_IMAGE_WORKERS = 3


def _fetch_players_with_image_from_prod() -> set:
    """sofascore_id des joueurs qui ont déjà une photo en base de prod
    (players.img), pour ne pas la re-télécharger. En cas d'échec SSH, set vide
    = tout est téléchargé."""
    query = ("SELECT sofascore_id FROM players WHERE sofascore_id IS NOT NULL "
             "AND img IS NOT NULL AND img <> ''")
    cmd = (
        "cd ~/api.auxotracker && set -a && source .env && set +a && "
        f"MYSQL_PWD=\"$DB_PASSWORD\" mysql -h \"$DB_HOST\" -u \"$DB_USERNAME\" -N \"$DB_DATABASE\" "
        f"-e \"{query}\" 2>/dev/null"
    )
    try:
        r = subprocess.run(["ssh", "-o", "BatchMode=yes", "sc2vagr6376@bouteille.o2switch.net", cmd],
                           capture_output=True, text=True, timeout=60)
        if r.returncode != 0:
            raise RuntimeError(r.stderr.strip() or f"code {r.returncode}")
        return {int(line) for line in r.stdout.split() if line.isdigit()}
    except Exception as e:
        print(f"  ⚠️  Impossible de lister les photos joueurs déjà en prod: {e}", file=sys.stderr)
    return set()


def _fetch_player_image(driver, pid):
    """Retourne (contenu, absente). `absente` est vrai seulement si Sofascore a
    confirmé qu'il n'y a pas de photo (404 ou placeholder 1x1) sur l'API et le
    CDN — jamais sur un 403 ou une absence de réponse."""
    confirmed = 0
    hosts = getattr(driver, "image_hosts", ("api", "img"))
    for host in hosts:
        content = _browser_fetch_image_raw(driver, f"https://{host}.sofascore.com/api/v1/player/{pid}/image")
        if content and len(content) >= MIN_REAL_IMAGE_BYTES:
            return content, False
        if content or getattr(driver, "last_binary_status", None) == 404:
            confirmed += 1
    return None, confirmed == len(hosts)


def fetch_player_images(driver: webdriver.Chrome, cache_dir: Path, player_ids: dict, label: str) -> None:
    """
    Télécharge les images des joueurs listés dans team_players/*.json, via fetch
    navigateur (même contrainte 403 directe que les logos équipe/ligue/catégorie).
    Écrit dans {cache_dir}/player_images/{playerId}.png.

    Ignore les photos déjà en cache local, déjà sur le serveur, ou absentes
    chez Sofascore depuis moins de 7 jours.
    """
    if not player_ids or os.environ.get("SKIP_LOGOS") == "1":
        return
    images_dir = cache_dir / "player_images"
    images_dir.mkdir(parents=True, exist_ok=True)

    already_in_prod = _fetch_players_with_image_from_prod()
    try:
        missing = json.loads(PLAYER_IMAGE_MISSING_PATH.read_text()) if PLAYER_IMAGE_MISSING_PATH.exists() else {}
    except Exception:
        missing = {}
    now = time.time()
    missing = {k: v for k, v in missing.items() if now - v < PLAYER_IMAGE_MISSING_TTL}

    in_cache = {p for p in player_ids if _is_real_image_file(images_dir / f"{p}.png")}
    in_prod = {p for p in player_ids if p in already_in_prod} - in_cache
    no_image = {p for p in player_ids if str(p) in missing} - in_cache - in_prod
    todo = [p for p in player_ids if p not in in_cache and p not in in_prod and p not in no_image]

    print(f"\n  📸 Photos joueurs {label}: {len(todo)} à télécharger sur {len(player_ids)} "
          f"(ignorées: {len(in_prod)} déjà en prod, {len(in_cache)} en cache, {len(no_image)} sans photo)")

    # En direct sur le CDN (non bloqué, voir CdnImageClient), 3 à la fois : les
    # effectifs du foot représentent des dizaines de milliers de photos.
    clients = threading.local()

    def _one(pid):
        if not hasattr(clients, "cdn"):
            clients.cdn = CdnImageClient()
        result = _fetch_player_image(clients.cdn, pid)
        time.sleep(0.4)
        return pid, result

    downloaded = 0
    failures = 0
    with ThreadPoolExecutor(PLAYER_IMAGE_WORKERS) as pool:
        for start in range(0, len(todo), 60):
            for pid, (content, absent) in pool.map(_one, todo[start:start + 60]):
                if content:
                    (images_dir / f"{pid}.png").write_bytes(content)
                    downloaded += 1
                    failures = 0
                elif absent:
                    missing[str(pid)] = time.time()
                    failures = 0
                else:
                    failures += 1
            try:
                PLAYER_IMAGE_MISSING_PATH.write_text(json.dumps(missing))
            except Exception:
                pass
            if failures >= PLAYER_IMAGE_MAX_FAILURES:
                print(f"  ⛔ {failures} échecs d'affilée — arrêt des photos, le reste sera repris au prochain run", file=sys.stderr)
                break
            print(f"  [{min(start + 60, len(todo))}/{len(todo)}] photos traitées ({downloaded} téléchargées)")

    print(f"  📊 Photos joueurs téléchargées: {downloaded}/{len(todo)}")


def _fetch_schedule_pages(driver, slug: str, cache_dir: Path, target_date: str):
    """Programme du jour (page_N.json). None si la 1re page a échoué."""
    cache_dir.mkdir(parents=True, exist_ok=True)
    page = 1
    total_tournaments = 0
    while True:
        url = f"https://www.sofascore.com/api/v1/sport/{slug}/scheduled-tournaments/{target_date}/page/{page}"
        print(f"  📡 Page {page}: {url}")
        data = fetch_json(driver, url)

        if data is None:
            print(f"  ❌ Échec page {page}", file=sys.stderr)
            if page == 1:
                return None
            break

        if "error" in data:
            print(f"  ⚠️  Erreur API page {page}: {data['error']}")
            if page == 1:
                return None
            # Write negative cache so PHP skips this page
            neg = {"_negative_cache": True, "error": data["error"], "fetched_at": datetime.now().isoformat()}
            (cache_dir / f"page_{page}.json").write_text(json.dumps(neg, ensure_ascii=False))
            break

        tournaments = data.get("scheduled", data.get("uniqueTournaments", []))
        has_next = data.get("hasNextPage", False)
        total_tournaments += len(tournaments)
        print(f"  ✅ {len(tournaments)} tournois (page {page}), hasNextPage={has_next}")

        out_path = cache_dir / f"page_{page}.json"
        out_path.write_text(json.dumps(data, ensure_ascii=False), encoding="utf-8")
        print(f"  💾 Écrit: {out_path}")

        if not has_next:
            break
        page += 1
        _polite_sleep((1.2, 2.2))

    print(f"  📊 Total: {total_tournaments} tournois sur {page} page(s)")
    return total_tournaments


def fetch_sport_scheduled(driver: webdriver.Chrome, sport: str, target_date: str, fetch_players: bool = True,
                          matches_only: bool = False, max_age: float = None) -> bool:
    """Retourne False si la 1re page du programme n'a pas pu être récupérée
    (403 anti-bot, extension muette...) : rien d'exploitable, main() sort alors
    en erreur au lieu d'annoncer un fetch réussi avec 0 tournoi."""
    cfg = SPORTS_CONFIG[sport]
    slug = cfg["sport_slug"]
    cache_subdir = cfg["cache_subdir"]
    cache_dir = STORAGE_BASE / cache_subdir / target_date
    cache_dir.mkdir(parents=True, exist_ok=True)

    print(f"\n⚽ {sport.capitalize()} — date: {target_date}")

    if _fetch_schedule_pages(driver, slug, cache_dir, target_date) is None:
        return False

    # Fetch featured-events + standings for all unique tournaments via Chrome
    unique_ids = extract_unique_tournament_ids(cache_dir)
    if unique_ids:
        # Matchs du jour EN PREMIER : c'est ce qui presse, et ils peuvent être
        # envoyés en prod sans attendre les classements (15 à 25 min au foot).
        # Lus par ImportsMatchesFromCache.php pour peupler la table matches.
        fetch_generic_scheduled_events(driver, cache_dir, unique_ids, target_date, sport, max_age)
        if matches_only:
            return True
        fetch_sport_standings(driver, cache_dir, unique_ids)

        # Logos des équipes apparaissant dans les matchs du jour (mêmes contraintes
        # que les logos de tournois : bloqué en HTTP direct, fetch navigateur requis)
        team_ids = extract_team_ids_from_event_files(cache_dir)
        fetch_league_logos(driver, cache_dir, unique_ids, sport)
        fetch_team_logos(driver, cache_dir, team_ids, sport)

        if not fetch_players:
            print("  ⏭️  Effectifs et photos joueurs ignorés (--skip-players)")
            return True

        # Effectifs + photos des seules équipes qui jouent ce jour-là, pas de tout
        # le classement (foot du 2026-07-27 : 648 équipes au lieu de 6506).
        fetch_team_players(driver, cache_dir, team_ids, sport)
        player_ids = extract_player_ids_from_team_players_files(cache_dir)
        fetch_player_images(driver, cache_dir, player_ids, sport)

    return True


# id des sports dans notre base (table sports)
DB_SPORT_IDS = {"football": 3, "basketball": 4, "rugby": 5, "handball": 8, "ice-hockey": 9,
                "baseball": 10, "volleyball": 13, "futsal": 17}
SEASON_MAX_PAGES = 80
# Ligues dont on lit le calendrier par run ; les suivantes au prochain run.
CALENDARS_MAX = 150


def _fetch_season_calendar(driver, cache_dir: Path, uid, name: str, season) -> str:
    """Tous les matchs restants de la saison (events/next, 30 par page) dans
    season_events_{uid}.json. Retourne 'ok', 'vide' ou 'échec'."""
    if not season:
        data, status = fetch_json(driver, f"https://www.sofascore.com/api/v1/unique-tournament/{uid}/seasons", with_status=True)
        _polite_sleep((0.7, 1.4))
        seasons = (data or {}).get("seasons") or []
        if not seasons:
            return "vide" if status in (200, 404) else "échec"
        season = seasons[0]
    events = {}
    for page in range(SEASON_MAX_PAGES):
        data, status = fetch_json(driver, f"https://www.sofascore.com/api/v1/unique-tournament/{uid}/season/{season['id']}/events/next/{page}", with_status=True)
        _polite_sleep((0.7, 1.4))
        if not data or "events" not in data:
            if status != 404:
                return "échec"  # rien d'écrit : ligue relue au prochain run
            break
        for e in data["events"]:
            t = e.get("tournament") or {}
            # Seulement ce que lit ImportsMatchesFromCache (fichier 10 fois plus léger).
            events[e["id"]] = {
                "id": e["id"], "slug": e.get("slug"), "customId": e.get("customId"),
                "startTimestamp": e.get("startTimestamp"), "status": {"type": (e.get("status") or {}).get("type")},
                "season": {"id": season["id"]},
                "tournament": {"id": t.get("id"), "name": t.get("name"),
                               "uniqueTournament": {k: (t.get("uniqueTournament") or {}).get(k) for k in ("id", "name")}},
                "homeTeam": {k: (e.get("homeTeam") or {}).get(k) for k in ("id", "name")},
                "awayTeam": {k: (e.get("awayTeam") or {}).get(k) for k in ("id", "name")},
            }
        if not data.get("hasNextPage"):
            break
    if not events:
        return "vide"
    (cache_dir / f"season_events_{uid}.json").write_text(json.dumps({"events": list(events.values())}, ensure_ascii=False))
    print(f"    {name} — {len(events)} matchs à venir")
    return "ok"


def _window_matches(driver, sport: str, dates: list, memory: "ReadMemory") -> bool:
    """dates = aujourd'hui, demain, puis les jours suivants. Aujourd'hui et demain
    sont toujours relus (horaires, reports) ; les suivants ne servent qu'à
    découvrir les ligues, dont on lit une fois par semaine tout le calendrier."""
    cfg = SPORTS_CONFIG[sport]
    root = STORAGE_BASE / cfg["cache_subdir"]
    ok = True
    tournaments, seasons = {}, {}
    for n, d in enumerate(dates):
        if n < 2:
            # < 3 h : reprise d'un run interrompu, sinon relecture.
            ok = fetch_sport_scheduled(driver, sport, d, matches_only=True, max_age=3 * 3600) and ok
        elif not memory.recent("pages", d):
            if _fetch_schedule_pages(driver, cfg["sport_slug"], root / d, d) is None:
                ok = False
                continue
            memory.mark("pages", d)
        found = extract_unique_tournament_ids(root / d)
        tournaments.update(found)
        for uid in found:
            season = _season_from_events(root / d, uid)
            if season:
                seasons[uid] = season

    # Avant l'import : une ligue créée prend son logo dans le cache.
    fetch_league_logos(None, root / dates[0], tournaments, sport)

    todo = [u for u in tournaments if not memory.recent("seasons", u)]
    print(f"\n🗓️  {sport} — calendrier complet de {len(todo)} ligue(s) (sur {len(tournaments)}, les autres lues depuis < 7 jours)")
    if len(todo) > CALENDARS_MAX:
        print(f"  ({len(todo) - CALENDARS_MAX} reportée(s) au prochain run)")
        todo = todo[:CALENDARS_MAX]
    failures = 0
    for i, uid in enumerate(todo, 1):
        print(f"  [{i}/{len(todo)}] {tournaments[uid]}")
        result = _fetch_season_calendar(driver, root / dates[0], uid, tournaments[uid], seasons.get(uid))
        if result == "échec":
            failures += 1
            print("    ⚠️ échec, sera relu au prochain run")
            if failures >= 8:
                print("  ⛔ 8 échecs d'affilée — arrêt, le reste au prochain run", file=sys.stderr)
                ok = False
                break
            continue
        failures = 0
        memory.mark("seasons", uid)
    return ok


def _window_players(driver, sport: str, dates: list, memory: "ReadMemory", max_squads: int) -> None:
    """Classements des ligues d'aujourd'hui et demain, puis effectifs des équipes
    qui jouent dans les 7 jours (d'après la prod), pas relus depuis 7 jours."""
    root = STORAGE_BASE / SPORTS_CONFIG[sport]["cache_subdir"]
    for d in dates[:2]:
        with_events = {u: n for u, n in extract_unique_tournament_ids(root / d).items() if _season_from_events(root / d, u)}
        fetch_sport_standings(driver, root / d, with_events, memory)


    # Une requête par jour, pour garder l'ordre : les matchs les plus proches d'abord.
    teams = {}
    for d in dates:
        for side in (1, 2):
            for t in sorted(_fetch_sofascore_ids_via_ssh(
                    f"SELECT DISTINCT team_{side}_sofascore_id FROM matches WHERE sport_id={DB_SPORT_IDS[sport]} "
                    f"AND match_start_date='{d}' AND team_{side}_sofascore_id IS NOT NULL", f"les équipes du {d}")):
                teams.setdefault(t, str(t))
    print(f"\n  🧑 {sport} — {len(teams)} équipes jouent du {dates[0]} au {dates[-1]}")
    fetch_team_players(driver, root / dates[0], teams, sport, memory, max_squads)


def _window_images(sport: str, dates: list) -> None:
    """Logos et photos qui manquent encore en prod, sans Chrome."""
    root = STORAGE_BASE / SPORTS_CONFIG[sport]["cache_subdir"] / dates[0]
    root.mkdir(parents=True, exist_ok=True)
    sid = DB_SPORT_IDS[sport]
    no_img = "IFNULL({}.img,'') NOT LIKE '{}/%'"
    teams = set()
    for side in (1, 2):
        teams |= _fetch_sofascore_ids_via_ssh(
            f"SELECT DISTINCT t.sofascore_id FROM matches m JOIN teams t ON t.sofascore_id=m.team_{side}_sofascore_id "
            f"WHERE m.sport_id={sid} AND m.match_start_date>='{dates[0]}' AND " + no_img.format("t", "team_logos"),
            "les équipes sans logo")
    (root / "team_logos").mkdir(exist_ok=True)
    _fetch_logos("team", teams, lambda i: root / "team_logos" / f"{i}.png", set(), f"équipes {sport}")
    players = _fetch_sofascore_ids_via_ssh(
        "SELECT p.sofascore_id FROM players p JOIN teams t ON t.id=p.team_id JOIN leagues l ON l.id=t.league_id "
        f"WHERE l.sport_id={sid} AND p.sofascore_id IS NOT NULL AND " + no_img.format("p", "player_images"),
        "les joueurs sans photo")
    fetch_player_images(None, root, {p: str(p) for p in players}, sport)


def fetch_window(driver, sport: str, dates: list, phase: str, max_squads: int) -> bool:
    """Import continu (import_window.sh), en trois étapes : matches, players, images."""
    memory = ReadMemory(sport)
    if phase == "matches":
        return _window_matches(driver, sport, dates, memory)
    if phase == "players":
        _window_players(driver, sport, dates, memory, max_squads)
    else:
        _window_images(sport, dates)
    return True


# ---------------------------------------------------------------------------
# Main
# ---------------------------------------------------------------------------

# ---------------------------------------------------------------------------
# Interleaving import/sync — au lieu de tout fetcher puis tout importer/
# synchroniser en une seule fois à la fin (rafale de requêtes Sofascore sans
# interruption, repérable par l'anti-bot), on déclenche l'import PHP local et
# la synchronisation prod PAR LOTS pendant le fetch. Le temps de calcul local
# (import PHP) et le temps réseau (rsync/SSH vers prod) créent un délai
# "utile" entre les paquets de requêtes Sofascore, au lieu d'un sleep() pur.
# ---------------------------------------------------------------------------

PROJECT_DIR = Path(__file__).parent.parent
# Basé sur le TEMPS écoulé (pas un compteur d'éléments traités) : la commande
# d'import PHP retraite tout le cache à chaque appel, donc un seuil par
# volume devient vite trop fréquent/coûteux quand le fetch avance vite (cache
# hits) ou trop rare quand il ralentit (vrais fetch + 403). Les matchs sont
# fetchés dans l'ordre de leur heure de départ (voir tri dans fetch_tennis),
# donc même un intervalle fixe profite déjà aux matchs qui commencent le
# plus tôt.
PROD_SYNC_INTERVAL_SECONDS = 9 * 60       # ~9 min — limite le nb de connexions SSH hors boucle par lot

# Initialisé au moment du chargement du module (proche du démarrage réel du
# run) plutôt qu'à 0 — un compteur à 0 déclencherait le tout premier appel
# immédiatement (temps écoulé depuis l'epoch = énorme), ce qui a provoqué un
# archivage prématuré (voir maybe_run_prod_sync) alors que le fetch venait à
# peine de commencer.
_interleave_counter = {"last_prod_sync_at": time.time()}


def _run(cmd: list, cwd=None, timeout=180, env=None) -> bool:
    try:
        run_env = {**os.environ, **env} if env else None
        result = subprocess.run(cmd, cwd=cwd or PROJECT_DIR, capture_output=True, text=True, timeout=timeout, env=run_env)
        if result.returncode != 0:
            print(f"  ⚠️  Commande échouée ({' '.join(cmd)}): {result.stderr[-500:]}", file=sys.stderr)
            return False
        return True
    except subprocess.TimeoutExpired:
        print(f"  ⚠️  Timeout sur commande: {' '.join(cmd)}", file=sys.stderr)
        return False
    except Exception as e:
        print(f"  ⚠️  Erreur commande: {e}", file=sys.stderr)
        return False


def _cleanup_stale_sync_lock() -> None:
    """subprocess.run(timeout=...) tue le process via SIGKILL quand il dépasse
    son délai — le `trap ... EXIT` de send_cache_and_archive.sh (qui supprime
    LOCK et restaure les markers déplacés) ne peut pas s'exécuter sur SIGKILL,
    laissant le verrou bloqué pour de bon et empêchant tout sync ultérieur
    (incident répété le 2026-10-15/17/18 : verrou resté jusqu'à 2 jours,
    nécessitant une intervention manuelle à chaque fois). Appelé juste après
    un _run() en échec sur send_cache_and_archive.sh pour que le run suivant
    ne reste jamais bloqué plus d'un cycle — reproduit exactement la logique
    de restauration du script bash (mv des fichiers, pas de suppression)."""
    lock_dir = PROJECT_DIR / ".locks" / "send_cache_and_archive.lock"
    if lock_dir.is_dir():
        try:
            lock_dir.rmdir()
            print(f"  🔓 Verrou de sync périmé supprimé ({lock_dir})")
        except OSError as e:
            print(f"  ⚠️  Impossible de supprimer le verrou périmé {lock_dir}: {e}", file=sys.stderr)

    locks_dir = PROJECT_DIR / ".locks"
    if not locks_dir.is_dir():
        return
    for marker_tmp_dir in locks_dir.glob("sofascore_markers_tmp_*"):
        if not marker_tmp_dir.is_dir():
            continue
        restored = 0
        for f in marker_tmp_dir.rglob("*"):
            if not f.is_file():
                continue
            rel = f.relative_to(marker_tmp_dir)
            dest_dir = STORAGE_BASE / rel.parent
            dest_dir.mkdir(parents=True, exist_ok=True)
            try:
                f.replace(dest_dir / f.name)
                restored += 1
            except OSError as e:
                print(f"  ⚠️  Impossible de restaurer le marker {f}: {e}", file=sys.stderr)
        # Supprime l'arborescence temporaire désormais vide (sous-dossiers puis racine).
        for d in sorted((p for p in marker_tmp_dir.rglob("*") if p.is_dir()), key=lambda p: -len(p.parts)):
            try:
                d.rmdir()
            except OSError:
                pass
        try:
            marker_tmp_dir.rmdir()
        except OSError:
            pass
        if restored:
            print(f"  🔓 {restored} marker(s) restauré(s) depuis {marker_tmp_dir}")


def maybe_run_prod_sync(force: bool = False, archive: bool = False, target_date=None):
    """Synchronise le cache vers prod et relance l'import + calcul de probas
    là-bas. Appelé après chaque lot (force=True) depuis la boucle de fetch_tennis,
    donc en pratique quasi jamais gaté par PROD_SYNC_INTERVAL_SECONDS (ce
    seuil ne sert plus que pour le pool de joueurs additionnels hors matchs
    du jour, traité en bloc à la fin de fetch_tennis).
    `archive` contrôle l'archivage (déplacement des dossiers de cache après
    envoi) — voir send_cache_and_archive.sh : archiver PENDANT que le fetch
    tourne encore viderait le dossier de travail sous ses pieds et le ferait
    planter (FileNotFoundError constaté le 2026-09-30). Seul le flush final
    de fetch_tennis passe archive=True.
    `target_date` (YYYY-MM-DD) est passé en `--date` absolue à l'import prod —
    sans ça, `tennis:import-from-schedule --offline` défaut à `--date-offset=0`,
    c'est-à-dire "aujourd'hui" calculé CÔTÉ PROD au moment de l'appel SSH. Pour
    un fetch visant un jour futur (J+1/J+2), ça importait silencieusement le
    jour courant de prod au lieu du jour réellement fetché — aucune des
    données J+1/J+2 n'atteignait jamais prod via ce chemin (incident
    2026-10-18/19 : import local "réussi" pour J+1/J+2 mais rien côté prod,
    car seul ce chemin SSH écrit en base prod)."""
    now = time.time()
    if not force and (now - _interleave_counter["last_prod_sync_at"]) < PROD_SYNC_INTERVAL_SECONDS:
        return
    _interleave_counter["last_prod_sync_at"] = now
    archive_env = None if archive else {"SKIP_ARCHIVE": "1"}
    label = "final (avec archivage)" if archive else "match par match (sans archivage)"
    print(f"  ☁️  Sync + import prod {label}...")
    # Timeout généreux (15 min) : un gros backlog (ex. après plusieurs jours sans
    # sync réussi) peut légitimement dépasser les 300s historiques — mieux vaut
    # laisser le temps à ljdsync de finir que de le tuer en pleine progression.
    # En dernier recours (timeout quand même atteint), _cleanup_stale_sync_lock()
    # évite que le verrou reste bloqué pour les tentatives suivantes (voir sa
    # docstring : subprocess tue en SIGKILL, le trap EXIT du script ne peut pas
    # s'exécuter).
    if _run(["bash", "script/send_cache_and_archive.sh"], timeout=900, env=archive_env):
        # tennis:import-from-schedule --offline génère les fichiers
        # tournaments/events/event_*.json (source de création des lignes
        # `matches`) à partir du cache schedule synchronisé juste au-dessus —
        # lancé ici côté PROD (seul endroit qui écrit en base désormais, voir
        # refresh_local_db_from_prod), idempotent, sans appel réseau (--offline).
        # --date=target_date (absolue) si connue : sans elle, la commande
        # défaute à --date-offset=0 = "aujourd'hui" CÔTÉ PROD au moment de cet
        # appel SSH, pas le jour réellement fetché (voir docstring).
        date_opt = f" --date={target_date}" if target_date else ""
        # --download-images/--download-logos seulement au flush final (archive=True) :
        # pour un joueur absent du cache local déjà synchronisé, import-from-cache
        # retombe sur un téléchargement HTTP direct depuis Sofascore, qui échoue
        # systématiquement (même blocage anti-bot que la raison d'être du fetch par
        # extension Chrome — ~7s perdues par joueur, 3 stratégies tentées en vain).
        # Avec des centaines de joueurs sans photo en cache pendant un run, ça épuise
        # à lui seul le timeout de 300s AVANT d'atteindre compute-tightness-scores,
        # qui ne s'exécute alors jamais pour ce lot (incident 2026-10-19 : matchs
        # importés mais tightness_score/probas restés null sur la quasi-totalité).
        # Les images ne sont pas nécessaires au calcul des probas — les récupérer
        # seulement une fois, à la fin du run, suffit.
        images_opt = " --download-images --download-logos" if archive else ""
        _run(["ssh", "sc2vagr6376@bouteille.o2switch.net",
              f"cd ~/api.auxotracker && php artisan tennis:import-from-schedule --offline{date_opt} "
              f"&& php artisan tennis:import-from-cache --force{images_opt} "
              "&& php artisan tennis:compute-tightness-scores --force"], timeout=300)
    else:
        _cleanup_stale_sync_lock()


LOCAL_SYNC_SCRIPT = PROJECT_DIR.parent / "scripts" / "sync-prod-to-local.sh"


def refresh_local_db_from_prod() -> None:
    """Remet l'environnement local (Docker, docker-compose.local.yml) à
    l'identique de prod via scripts/sync-prod-to-local.sh : dump MariaDB prod
    (lecture seule) importé dans le conteneur `db`, puis rsync des images
    storage/app/public. Appelé une seule fois, à la toute fin d'un run complet.
    Remplace l'ancien import direct dans MAMP (port 8889), retiré depuis le
    passage du local sous Docker. Échoue proprement (message, pas de crash)
    si Docker ou le conteneur db ne répond pas."""
    print("\n💾 Rafraîchissement de la BDD locale (Docker) depuis un dump prod...")
    if not LOCAL_SYNC_SCRIPT.exists():
        print(f"  ⚠️  {LOCAL_SYNC_SCRIPT} introuvable — BDD locale non rafraîchie", file=sys.stderr)
        return
    if subprocess.run(["docker", "info"], capture_output=True).returncode != 0:
        print("  ⚠️  Docker ne répond pas — BDD locale non rafraîchie", file=sys.stderr)
        return
    if _run(["bash", str(LOCAL_SYNC_SCRIPT)], timeout=900):
        print("  ✅ BDD locale rafraîchie depuis prod")
    else:
        print("  ⚠️  sync-prod-to-local.sh a échoué — BDD locale non rafraîchie", file=sys.stderr)


def main():
    parser = argparse.ArgumentParser(description="Fetch Sofascore cache via Chrome headless")
    parser.add_argument("--sport", default="tennis",
                        help="Sport à fetcher (tennis, football, basketball, all…)")
    parser.add_argument("--date", default=date.today().strftime("%Y-%m-%d"),
                        help="Date au format YYYY-MM-DD (défaut: aujourd'hui)")
    parser.add_argument("--transport", choices=["selenium", "extension"], default="selenium",
                        help="selenium (défaut, Chrome headless) ou extension "
                             "(pont WebSocket vers l'extension Chrome — nécessite "
                             "Chrome ouvert avec chrome_extension_sofascore chargée)")
    parser.add_argument("--skip-players", action="store_true",
                        help="Sports hors tennis : ne pas fetcher les effectifs ni les photos "
                             "des joueurs (une requête par équipe puis par joueur)")
    parser.add_argument("--player-images-only", action="store_true",
                        help="Seulement les photos des joueurs des effectifs déjà en cache, "
                             "en direct sur le CDN (ni Chrome ni extension)")
    parser.add_argument("--dates", default="",
                        help="Import sur plusieurs jours : dates séparées par des virgules (voir import_window.sh)")
    parser.add_argument("--phase", choices=["matches", "players", "images"], default="matches",
                        help="Avec --dates : étape de l'import continu")
    parser.add_argument("--max-squads", type=int, default=0,
                        help="Avec --phase players : nombre max d'effectifs lus par sport (0 = tous)")
    args = parser.parse_args()

    target_date = args.date
    window_dates = [d for d in args.dates.split(",") if d]
    sports_to_fetch = list(SPORTS_CONFIG.keys()) if args.sport == "all" else [args.sport]

    for sp in sports_to_fetch:
        if sp not in SPORTS_CONFIG:
            print(f"❌ Sport inconnu: {sp}. Disponibles: {', '.join(SPORTS_CONFIG)}", file=sys.stderr)
            sys.exit(1)

    print(f"🚀 fetch_sofascore_cache.py — sport(s): {sports_to_fetch}, date: {target_date}, transport: {args.transport}")

    if window_dates and args.phase == "images":  # CDN direct, sans Chrome
        for sp in sports_to_fetch:
            fetch_window(None, sp, window_dates, "images", 0)
        print("\n✅ Images terminées.")
        return

    if args.player_images_only:
        for sp in sports_to_fetch:
            if SPORTS_CONFIG[sp]["mode"] == "scheduled_tournaments":
                cache_dir = STORAGE_BASE / SPORTS_CONFIG[sp]["cache_subdir"] / target_date
                fetch_player_images(CdnImageClient(), cache_dir,
                                    extract_player_ids_from_team_players_files(cache_dir), sp)
        print("\n✅ Photos joueurs terminées.")
        return

    global DELAY_SCALE, GUARD_BLOCKS
    GUARD_BLOCKS = bool(window_dates)
    default_scale = "1.0"
    try:
        DELAY_SCALE = float(os.environ.get("TENNIS_DELAY_SCALE", default_scale))
    except ValueError:
        DELAY_SCALE = float(default_scale)

    if args.transport == "extension":
        driver = ExtensionBridge()
        print("⏳ En attente de connexion de l'extension Chrome (ouvrez Chrome avec "
              "chrome_extension_sofascore chargée)...")
        driver.wait_for_extension(timeout=120)
    else:
        driver = build_driver()
        warm_session(driver)

    failed_sports = []
    try:
        for sport in sports_to_fetch:
            cfg = SPORTS_CONFIG[sport]
            if cfg["mode"] == "live_featured":
                fetch_tennis(driver, target_date)
            elif window_dates:
                if not fetch_window(driver, sport, window_dates, args.phase, args.max_squads):
                    failed_sports.append(sport)
            elif not fetch_sport_scheduled(driver, sport, target_date, fetch_players=not args.skip_players):
                failed_sports.append(sport)

    finally:
        if (ExtensionBridge is not None and isinstance(driver, ExtensionBridge)):
            pass  # rien à fermer : le WS reste ouvert le temps du process
        else:
            driver.quit()

    if failed_sports:
        print(f"\n❌ Programme du jour non récupéré pour : {', '.join(failed_sports)}", file=sys.stderr)
        sys.exit(1)

    print("\n✅ Fetch terminé.")


if __name__ == "__main__":
    main()
