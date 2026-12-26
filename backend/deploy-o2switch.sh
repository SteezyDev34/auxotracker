#!/bin/bash

# Script de déploiement backend pour O2Switch
# Auteur: Assistant IA
# Date: $(date +%Y-%m-%d)

echo "🚀 Déploiement du backend sur O2Switch..."

# Charger la configuration de déploiement
source .dploycnf

# Vérifier que les variables sont définies
if [ -z "$LOGIN" ] || [ -z "$SERVER" ] || [ -z "$REMOTEDIR" ]; then
    echo "❌ Erreur: Configuration de déploiement incomplète dans .dploycnf"
    exit 1
fi

echo "📋 Configuration:"
echo "   Serveur: $SERVER"
echo "   Login: $LOGIN"
echo "   Répertoire distant: $REMOTEDIR"

# Synchronisation des fichiers avec rsync
echo "📤 Synchronisation des fichiers..."
# Ne pas copier les droits locaux (APRÈS $OPTIONS, qui contient -p) : le SSD
# exFAT met tout en 700, ce qui rend l'API inaccessible au serveur web (panne du
# 2026-12-26). Fichiers existants : droits conservés ; ceux créés par cet envoi
# arrivent en 700 et passent en 755/644 juste après.
ssh "$LOGIN@$SERVER" "touch ~/.sync_start" || exit 1
rsync $OPTIONS \
    --no-perms --no-owner --no-group \
    --exclude-from="$EXCLUDE" \
    --delete \
    --progress \
    "$LOCALDIR" \
    "$LOGIN@$SERVER:$REMOTEDIR"

SYNC_EXIT=$?
ssh "$LOGIN@$SERVER" "cd $REMOTEDIR && find . -path ./bot-telegram -prune -o -cnewer ~/.sync_start -perm 700 \\( -type d -exec chmod 755 {} + -o -type f -exec chmod 644 {} + \\); rm -f ~/.sync_start"

if [ $SYNC_EXIT -eq 0 ]; then
    # Filet de sécurité : s'assurer que le symlink public/storage existe
    # toujours côté prod (idempotent — artisan ne recrée pas s'il est déjà
    # bon). Voir incident 2026-10-14 : supprimé une fois par ce même rsync
    # --delete, images team_logos 404 en conséquence.
    echo "🔗 Vérification du symlink public/storage..."
    ssh "$LOGIN@$SERVER" "cd $REMOTEDIR && php artisan storage:link" 2>&1

    echo "✅ Déploiement terminé avec succès!"
    echo "🌐 API disponible sur: https://auxotracker.fr//"
    echo ""
    echo "📝 Changements déployés:"
    echo "   - Configuration CORS mise à jour"
    echo "   - Headers CORS ajoutés dans .htaccess"
    echo "   - Support pour https://auxotracker.fr/"
else
    echo "❌ Erreur lors du déploiement"
    exit 1
fi