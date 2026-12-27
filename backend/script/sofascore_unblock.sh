#!/bin/bash
# Sofascore refuse les requêtes : demander à l'utilisateur de faire la vérification
# Cloudflare dans Chrome. Le bot Telegram (martingale, Functions/SofascoreUnblock.py)
# voit ce fichier, envoie le message avec les boutons, et écrit 0 dans
# .locks/sofascore_blocked quand l'utilisateur confirme : la pause s'arrête alors.
# Lancé par fetch_sofascore_cache.py et check_bet_results.py pendant une pause, puis
# avec "ok" quand Sofascore répond de nouveau : le bot l'annonce, une fois par blocage.
cd "$(dirname "${BASH_SOURCE[0]}")/.." || exit 1
if [[ "${1:-}" == ok ]]; then
    [[ -f .locks/sofascore_waiting ]] || exit 0  # déjà annoncé
    touch .locks/sofascore_waiting
    mv .locks/sofascore_waiting .locks/sofascore_unblocked
    exit 0
fi
date +%s > .locks/sofascore_waiting
date +%s > .locks/sofascore_unblock_request
