#!/usr/bin/env python3
"""Statistiques des joueurs NBA match par match, pour l'analyse des props.

Lit chez Sofascore (extension Chrome, ou l'import en cours s'il la tient) les
feuilles des matchs joués pas encore en prod, et les absents des matchs à venir.

  --backfill   remonte toute la saison à partir des matchs de chaque équipe
  --max N      au plus N feuilles de match (120 par défaut), le reste au prochain run
"""
import argparse
import fcntl
import json
import os
import sys
import time
from datetime import datetime

from check_bet_results import API, BLOCK_FILE, ROOT, Blocked, Fetcher, blocked_until, port_busy, remote

TOURNAMENT = 132
SEASON_START = datetime(2026, 10, 15).timestamp()
BATCH = 6  # l'import sert 6 demandes à la fois


def say(*a):
    print(time.strftime("%d/%m %H:%M:%S"), *a, flush=True)


def batches(items):
    return [items[i:i + BATCH] for i in range(0, len(items), BATCH)]


def side(event, name):
    return (event.get(name) or {}).get("id")


def import_running():
    try:
        os.kill(int((ROOT / ".locks" / "import_window.pid").read_text()), 0)
        return True
    except (OSError, ValueError):
        return False


class SharedFetcher(Fetcher):
    """Ne prend jamais l'extension pendant un import : entre deux sports il la
    libère un instant, et la garder ferait échouer le sport suivant."""

    def get(self, urls):
        if self.bridge is not None and import_running():
            self.close()
            self.bridge = None
        end = time.time() + 900
        while self.bridge is None and import_running() and not port_busy():
            if time.time() > end:
                return {}  # l'import ne lit plus rien (envoi en cours) : au prochain run
            time.sleep(3)
        return super().get(urls)


def main():
    p = argparse.ArgumentParser()
    p.add_argument("--backfill", action="store_true")
    p.add_argument("--max", type=int, default=120)
    a = p.parse_args()

    lock = open(ROOT / ".locks" / "nba_stats.lock", "w")
    try:
        fcntl.flock(lock, fcntl.LOCK_EX | fcntl.LOCK_NB)
    except OSError:
        return say("déjà en cours")
    until = blocked_until()
    if until and time.time() < until:
        return say("Sofascore nous bloque, reporté")

    state = json.loads(remote("nba:stats --status").strip().splitlines()[-1])
    stored = set(state["stored"])
    f, events, sent = SharedFetcher(), {}, 0
    try:
        def get(urls):
            out = {}
            for group in batches(urls):
                out.update(f.get(group))
                time.sleep(1)
            return out

        if a.backfill:
            pages = [f"{API}/team/{t}/events/last/{n}" for t in state["teams"] for n in (0, 1)]
            for d in get(pages).values():
                for e in (d or {}).get("events") or []:
                    if ((e.get("tournament") or {}).get("uniqueTournament") or {}).get("id") == TOURNAMENT \
                            and e.get("startTimestamp", 0) >= SEASON_START \
                            and (e.get("status") or {}).get("type") == "finished":
                        events[e["id"]] = e
        else:
            for d in get([f"{API}/event/{i}" for i in state["to_read"]]).values():
                e = (d or {}).get("event")
                if e and (e.get("status") or {}).get("type") == "finished":
                    events[e["id"]] = e

        todo = sorted((e for i, e in events.items() if i not in stored), key=lambda e: -e["startTimestamp"])
        say(f"{len(todo)} match(s) à lire, {min(len(todo), a.max)} dans ce run")
        # Envoi par paquets : un blocage en route ne perd rien.
        for group in batches(todo[:a.max]):
            got = f.get([f"{API}/event/{e['id']}/lineups" for e in group])
            games = [{"id": e["id"], "start": e["startTimestamp"], "home": side(e, "homeTeam"), "away": side(e, "awayTeam"),
                      "lineups": got[f"{API}/event/{e['id']}/lineups"]}
                     for e in group if got.get(f"{API}/event/{e['id']}/lineups")]
            if games:
                say(remote("nba:stats", json.dumps({"games": games})).strip())
                sent += len(games)
            time.sleep(2)

        absences = {}
        got = get([f"{API}/event/{i}/lineups" for i in state["upcoming"]])
        for i in state["upcoming"]:
            d = got.get(f"{API}/event/{i}/lineups")
            if d:
                absences[i] = [{"id": m["player"]["id"], "name": m["player"]["name"], "team": s, "type": m.get("type")}
                               for s in ("home", "away") for m in (d.get(s) or {}).get("missingPlayers") or []]
        if absences:
            say(remote("nba:stats", json.dumps({"absences": absences})).strip())
    except Blocked:
        BLOCK_FILE.write_text(str(int(time.time() + 1800)))
        say("⏸️  Sofascore refuse les requêtes, la suite au prochain run")
        sys.exit(43)
    finally:
        f.close()
    say(f"✅ {sent} match(s) envoyés")


if __name__ == "__main__":
    main()
