#!/bin/bash
# Sofascore refuse les requêtes : demander à l'utilisateur de faire la vérification
# Cloudflare dans Chrome. Le bot Telegram (martingale, Functions/SofascoreUnblock.py)
# voit ce fichier, envoie le message avec les boutons, et écrit 0 dans
# .locks/sofascore_blocked quand l'utilisateur confirme : la pause s'arrête alors.
# Lancé par fetch_sofascore_cache.py et check_bet_results.py pendant une pause.
cd "$(dirname "${BASH_SOURCE[0]}")/.." || exit 1
date +%s > .locks/sofascore_unblock_request
