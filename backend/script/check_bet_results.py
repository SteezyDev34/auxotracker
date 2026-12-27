#!/usr/bin/env python3
"""Contrôle des résultats des paris, lancé toutes les 5 minutes sur le Mac.

Demande à la prod quels matchs contrôler (bets:due), récupère leurs données chez
Sofascore via l'extension Chrome, puis les renvoie à la prod qui règle les paris
(bets:settle). Si un import occupe l'extension, c'est lui qui fait les requêtes
(voir _serve_result_requests dans fetch_sofascore_cache.py).

  --all      tous les matchs finis pas encore réglés (rattrapage)
  --dry-run  affiche les résultats sans modifier les paris
  --save F   garde aussi les données reçues dans F
"""
import argparse
import fcntl
import json
import os
import subprocess
import sys
import time
import uuid
from datetime import datetime, timedelta
from pathlib import Path

HOST = "sc2vagr6376@bouteille.o2switch.net"
ROOT = Path(__file__).parent.parent
REQUESTS = ROOT / ".locks" / "result_requests"
API = "https://www.sofascore.com/api/v1"
# Heure jusqu'à laquelle ne rien demander à Sofascore (voir fetch_sofascore_cache.py).
BLOCK_FILE = ROOT / ".locks" / "sofascore_blocked"


class Blocked(Exception):
    """Sofascore refuse la requête (403)."""


def blocked_until():
    try:
        return float(BLOCK_FILE.read_text())
    except (OSError, ValueError):
        return None


def remote(command, data=None):
    r = subprocess.run(["ssh", "-o", "BatchMode=yes", "-o", "ConnectTimeout=20", HOST,
                        f"cd ~/api.auxotracker && php artisan {command}"],
                       input=data, capture_output=True, text=True, timeout=180)
    if r.returncode:
        sys.exit(f"❌ {command} : {(r.stderr or r.stdout)[-400:]}")
    return r.stdout


def port_busy():
    # lsof plutôt qu'une connexion, qui ferait une erreur dans le journal de l'import
    return subprocess.run(["/usr/sbin/lsof", "-nP", "-iTCP:9998", "-sTCP:LISTEN"], capture_output=True).returncode == 0


def catch_up_slot():
    """Rattrapage à faire une fois après 1 h et une fois après 13 h."""
    now = datetime.now()
    slot = now.replace(hour=13 if now.hour >= 13 else 1, minute=0, second=0, microsecond=0)
    return (slot - timedelta(days=1)).replace(hour=13) if now.hour < 1 else slot


def via_import(urls):
    """Un import tient l'extension : lui déposer les demandes, attendre ses réponses."""
    REQUESTS.mkdir(parents=True, exist_ok=True)
    keys = {u: uuid.uuid4().hex for u in urls}
    for u, k in keys.items():
        tmp = REQUESTS / f"{k}.part"
        tmp.write_text(u)
        os.replace(tmp, REQUESTS / f"{k}.req")
    out, deadline = {}, time.time() + 240
    while len(out) < len(urls) and time.time() < deadline:
        time.sleep(2)
        for u, k in keys.items():
            f = REQUESTS / f"{k}.json"
            if u not in out and f.exists():
                answer = json.loads(f.read_text())
                f.unlink()
                if answer["status"] == 403:
                    raise Blocked
                out[u] = answer["data"]
    for k in keys.values():
        for ext in ("req", "json"):
            (REQUESTS / f"{k}.{ext}").unlink(missing_ok=True)
    return out


class Fetcher:
    bridge = None

    def get(self, urls):
        if not urls:
            return {}
        if self.bridge is None and port_busy():
            return via_import(urls)
        if self.bridge is None:
            sys.path.insert(0, str(Path(__file__).parent))
            from sofascore_extension_bridge import ExtensionBridge
            self.bridge = ExtensionBridge()
            try:
                self.bridge.wait_for_extension(timeout=60)
            except TimeoutError:
                sys.exit("❌ Extension Chrome non connectée (Chrome est-il ouvert ?)")
        out = {}
        for u in urls:
            out[u], status = self.bridge.fetch_json(u, retries=2, with_status=True)
            if status == 403:
                raise Blocked
        return out

    def close(self):
        if self.bridge is not None and hasattr(self.bridge, "quit"):
            self.bridge.quit()


def main():
    p = argparse.ArgumentParser()
    p.add_argument("--all", action="store_true")
    p.add_argument("--dry-run", action="store_true")
    p.add_argument("--save")
    a = p.parse_args()

    lock = open(ROOT / ".locks" / "bet_results.lock", "w")
    try:
        fcntl.flock(lock, fcntl.LOCK_EX | fcntl.LOCK_NB)
    except OSError:
        return  # le contrôle précédent n'est pas fini

    until = blocked_until()
    if until and time.time() < until:
        return  # Sofascore nous bloque : le laisser tranquille
    done_file, slot = ROOT / ".locks" / "bet_results_catch_up", catch_up_slot().isoformat()
    # Après un blocage, reprendre aussi les matchs dont l'heure de contrôle est passée.
    catch_up = a.all or until is not None or not done_file.exists() or done_file.read_text() != slot
    due = json.loads(remote("bets:due --take" + (" --all" if catch_up else "")).strip().splitlines()[-1])
    if not due["checks"] and not due["lookups"]:
        if catch_up and not a.dry_run:
            done_file.write_text(slot)
        return
    print(time.strftime("%d/%m %H:%M:%S"), f"— {len(due['checks'])} match(s) à contrôler, {len(due['lookups'])} à retrouver", flush=True)

    f = Fetcher()
    try:
        # Matchs absents de notre base : derniers matchs de l'équipe 1.
        teams = {l["team1"] for l in due["lookups"]}
        pages = {t: [f"{API}/team/{t}/events/last/0", f"{API}/team/{t}/events/next/0"] for t in teams}
        got = f.get([u for us in pages.values() for u in us])
        matches, checks = {}, set(due["checks"])
        for l in due["lookups"]:
            found = [e for u in pages[l["team1"]] for e in ((got.get(u) or {}).get("events") or [])
                     if {e["homeTeam"]["id"], e["awayTeam"]["id"]} == {l["team1"], l["team2"]}]
            matches[l["id"]] = [{"id": e["id"], "startTimestamp": e["startTimestamp"]} for e in found]
            checks |= {e["id"] for e in found if (e.get("status") or {}).get("type") in ("finished", "canceled")}

        results = {}
        got = f.get([f"{API}/event/{i}" for i in checks])
        for i in checks:
            event = (got.get(f"{API}/event/{i}") or {}).get("event")
            if event:
                results[i] = {"event": {k: event.get(k) for k in ("id", "status", "homeScore", "awayScore", "homeTeam", "awayTeam", "startTimestamp")}}
        done = [i for i, r in results.items() if (r["event"]["status"] or {}).get("type") == "finished"]
        got = f.get([f"{API}/event/{i}/{x}" for i in done for x in ("lineups", "incidents")])
        for i in done:
            for x in ("lineups", "incidents"):
                results[i][x] = got.get(f"{API}/event/{i}/{x}")
    except Blocked:
        BLOCK_FILE.write_text(str(int(time.time() + 1800)))
        print("⏸️  Sofascore refuse les requêtes, nouvel essai dans 30 min", flush=True)
        subprocess.Popen(["/bin/bash", str(ROOT / "script" / "sofascore_unblock.sh")],
                         stdin=subprocess.DEVNULL, stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL, start_new_session=True)
        return
    finally:
        f.close()
    if until is not None and checks:
        BLOCK_FILE.unlink(missing_ok=True)
        subprocess.run(["/bin/bash", str(ROOT / "script" / "sofascore_unblock.sh"), "ok"])

    payload = json.dumps({"matches": matches, "results": results})
    if a.save:
        Path(a.save).write_text(payload)
    print(remote("bets:settle" + (" --dry-run" if a.dry_run else ""), payload).strip(), flush=True)
    if catch_up and not a.dry_run and len(results) == len(checks):
        done_file.write_text(slot)


if __name__ == "__main__":
    main()
