# SFD AuxoTracker

Spécifications fonctionnelles détaillées, écrites à partir du code existant au 2026-12-27
(commit `5e21a18`). Une fonctionnalité par fichier, toutes sur le même [modèle](_modele.md).

Le bot martingale a ses propres SFD, dans `docs/sfd/` de son dépôt. Quand une fonctionnalité
touche les deux projets, elle est décrite une seule fois, là où se fait le calcul, et l'autre
sommaire y renvoie.

## Comment ça marche

1. **Rédaction** : Claude décrit ce que fait le code. Chaque règle est « Constatée ».
2. **Validation** : Steeven confirme, corrige, et répond aux questions de la partie 9.
3. **Écarts** : si la règle voulue diffère du code, la SFD garde la règle voulue et le code est corrigé.
4. **Ensuite** : la SFD est lue avant de modifier la fonctionnalité, et mise à jour dans le même commit.

Les numéros (SFD, RG, CA, Q) ne changent jamais, pour pouvoir les citer : « corrige la RG-10 de la SFD-07 ».

## Sommaire

**Priorité** : 1 = argent ou données des paris, 2 = usage quotidien, 3 = le reste.

### Compte et accès

| N° | Fonctionnalité | Ce qu'elle couvre | Priorité | Statut |
|---|---|---|---|---|
| 01 | Connexion et rôles | Inscription, connexion, cinq rôles (utilisateur, investisseur, gestionnaire, administrateur, super administrateur) et leurs droits | 1 | À écrire |
| 02 | Profil et préférences | Informations, avatar, réglages, sports favoris | 3 | À écrire |

### Paris et argent

| N° | Fonctionnalité | Ce qu'elle couvre | Priorité | Statut |
|---|---|---|---|---|
| 03 | Paris | Saisie, modification, suppression, simples et combinés, historique et filtres | 1 | À écrire |
| 04 | Bankrolls | Création, capital, bookmakers associés, suppression avec tous les paris | 1 | À écrire |
| 05 | Tipsters | Fiche, reconnaissance du nom, création automatique par le bot | 2 | À écrire |
| 06 | Paris reçus du bot | Enregistrement d'un pari placé par le bot, reconnaissance des équipes | 1 | À écrire |
| **07** | [**Mise recommandée et rattrapage des pertes**](07-mise-recommandee.md) | Calcul de la mise, rattrapage classique et par paliers | 1 | **À valider** |
| 08 | Résultats automatiques | Rattachement au match, contrôle après la fin, règles gagné / perdu / remboursé par type de pari | 1 | À écrire |
| 09 | Tableau de bord et statistiques | Capital, évolution, taux de réussite, ROI, filtres | 2 | À écrire |
| 10 | Import de paris en JSON | Aperçu puis import | 3 | À écrire |
| 11 | Espace investisseur | Investissements et intérêts versés | 2 | À écrire |

### Outils

| N° | Fonctionnalité | Ce qu'elle couvre | Priorité | Statut |
|---|---|---|---|---|
| 12 | Matchs du jour tennis | Score « match serré », probabilités par marché, value bets, filtres | 1 | À écrire |
| 13 | Probabilités fournies au bot | Statistiques de tension par joueur et par match, lien Sofascore | 1 | À écrire |
| 14 | Calculateurs | Remboursé si nul, double chance, taux de retour joueur, dutching | 3 | À écrire |
| 15 | Simulateur de martingale | Tirage de paris aléatoires et évolution du capital | 3 | À écrire |

### Données sportives et administration

| N° | Fonctionnalité | Ce qu'elle couvre | Priorité | Statut |
|---|---|---|---|---|
| 16 | Import Sofascore | Matchs, joueurs, images pour neuf sports, en deux phases (cache puis base), pause quand Sofascore bloque | 1 | À écrire |
| 17 | Équipes, joueurs, ligues | Annuaires, priorités des ligues, logos, surnoms | 2 | À écrire |
| 18 | Équipes non trouvées | Signalement et résolution | 2 | À écrire |
| 19 | Utilisateurs et journal d'activité | Rôles des comptes, journal | 3 | À écrire |

## Vu pendant l'inventaire, à trancher

| Constat | À décider |
|---|---|
| Les routes des événements (`/api/events`) et des transactions (`/api/transactions`) ne demandent pas de connexion. Le code indique « temporairement » pour les événements | Les protéger ? À voir avec la SFD-01 |
| Transactions (dépôts et retraits) : seules les statistiques existent, la saisie est vide | À terminer ou à retirer ? |
| L'écran d'administration des investissements et le composant d'import de paris existent, mais aucune page n'y mène | À brancher ou à retirer ? |
| Le menu administrateur garde les pages de démonstration du thème (UI Components, Pages, Hierarchy) | À retirer ? |
| `DOCUMENTATION_PROJET.md` décrit des fonctions absentes du simulateur (Fibonacci, D'Alembert, sauvegarde, export) | Les SFD feront foi, ce fichier serait à archiver |

## Documentation existante, conservée

Les SFD disent **ce que fait** le produit. Elles renvoient à ces documents pour le **comment** :
`backend/documentation/` (commandes), `backend/docs/` (statistiques et API Sofascore), les guides
à la racine et les skills d'import dans `.claude/skills/`.
