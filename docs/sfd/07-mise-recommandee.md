# SFD-07 : Mise recommandée et rattrapage des pertes

| | |
|---|---|
| **Statut** | À valider |
| **Décrit le code au** | 2026-12-27, commit `5e21a18` (auxotracker) et `061dfcd22` (martingale) |
| **Dépend de** | SFD-04 Bankrolls, SFD-05 Tipsters, SFD-08 Résultats automatiques |

## 1. Objectif

Dire combien miser sur un pari pour gagner un pourcentage fixe de la bankroll, quelle que soit
la cote. Si on le demande, le calcul tient aussi compte des pertes récentes du tipster. Le bot
martingale s'en sert pour fixer la mise de chaque pari reçu par Telegram.

## 2. Périmètre

**Inclus** : le calcul de la mise, les deux façons de rattraper une perte, le suivi du
rattrapage par jour, et ce que le bot fait de la réponse.

**Exclu** :
- la martingale tennis en direct, qui a son propre calcul (SFD-01 du projet martingale) ;
- la commande `bankroll:adjust-stakes`, qui recalcule des mises passées avec d'autres règles ;
- la détermination du résultat d'un pari (SFD-08).

## 3. Acteurs et déclencheurs

| Acteur | Déclencheur | Accès |
|---|---|---|
| Bot martingale | Avant de placer un pari ou d'en afficher l'aperçu dans Telegram | Jeton du bot, et numéro d'utilisateur envoyé dans la demande |
| Utilisateur connecté | Appel de l'API. Aucun écran d'AuxoTracker ne l'utilise aujourd'hui | Session utilisateur |
| AuxoTracker | Pari enregistré, corrigé ou supprimé, et contrôle automatique des résultats : met à jour le suivi du rattrapage | Interne |

## 4. Parcours

1. Le bot envoie la cote, le tipster, la bankroll, l'objectif (1 %) et demande le rattrapage.
2. AuxoTracker calcule la bankroll actuelle.
3. Il en déduit le gain visé, puis applique le rattrapage qui correspond au tipster.
4. Il renvoie la mise, avec le détail du calcul et une phrase d'explication.
5. Le bot place le pari avec cette mise, puis l'enregistre dans AuxoTracker.

### Quel rattrapage s'applique

| Situation | Rattrapage |
|---|---|
| Rattrapage non demandé, ou tipster absent ou inconnu | Aucun |
| Tipster **sans** date de départ de rattrapage | **Classique** : la dernière perte est ajoutée au gain visé (RG-10 à RG-13) |
| Tipster **avec** une date de départ, calcul sur une seule bankroll | **Par paliers** : l'objectif monte par étapes (RG-20 à RG-28) |
| Tipster avec une date de départ, calcul sur plusieurs bankrolls | Classique (Q-07) |

## 5. Règles de gestion

### Calcul de base

| N° | Règle | État |
|---|---|---|
| RG-01 | Bankroll actuelle = montant de départ + bénéfices des paris gagnés − mises des paris perdus. Les paris remboursés et en attente comptent pour zéro. | Constatée |
| RG-02 | Si une bankroll est précisée, elle seule est prise en compte. Sinon, toutes celles de l'utilisateur sont additionnées. | Constatée |
| RG-03 | Gain visé = bankroll actuelle × objectif. L'objectif est de 1 % s'il n'est pas précisé. | Constatée |
| RG-04 | **Mise = gain visé ÷ (cote − 1)**, arrondie au centime. | Constatée |
| RG-05 | Une cote absente, illisible ou inférieure ou égale à 1 est remplacée par 2,00. Une cote écrite avec une virgule (« 2,10 ») est lue comme 2,00. | À valider (Q-06) |
| RG-06 | La mise n'a ni minimum ni maximum. Elle est négative si la bankroll est négative. | À valider (Q-01, Q-02) |

### Rattrapage classique

| N° | Règle | État |
|---|---|---|
| RG-10 | Le montant à rattraper est le **retour potentiel** du dernier pari perdu du tipster (mise × cote), pas seulement la mise perdue. Il s'ajoute au gain visé. | À valider (Q-03) |
| RG-11 | Une perte n'est reprise qu'une fois : elle est ignorée dès qu'un autre pari du tipster a été enregistré après son résultat. | Constatée |
| RG-12 | Si le pari de rattrapage perd aussi, c'est lui qui devient la perte à rattraper. Sa mise contient déjà la perte précédente. | Constatée |
| RG-13 | Si plusieurs paris du tipster sont perdus sans nouveau pari entre-temps, seul le plus récent est repris. | À valider (Q-04) |

### Rattrapage par paliers

| N° | Règle | État |
|---|---|---|
| RG-20 | Il s'applique aux paris du tipster datés de la date de départ ou après. | Constatée |
| RG-21 | La perte n'est jamais ajoutée à la mise : seul l'objectif par pari monte. | Constatée |
| RG-22 | Un jour négatif pour le tipster ajoute sa perte au montant à rattraper et fait monter l'objectif de 0,5 point dès le jour suivant, sans dépasser 3 %. | Constatée |
| RG-23 | Un jour positif garde d'abord 1 % de la bankroll du matin. Seul le bénéfice au-delà rattrape la perte. | Constatée |
| RG-24 | Tant qu'il reste une perte, un jour positif laisse l'objectif au même niveau. | Constatée |
| RG-25 | Quand tout est rattrapé, l'objectif revient à 1 %. | Constatée |
| RG-26 | L'objectif du jour dépend des jours passés : il ne bouge pas avec les résultats du jour. | Constatée |
| RG-27 | Un pari compte pour le jour de sa date de pari, même si son résultat arrive plus tard. En attente, il est ignoré. | Constatée |
| RG-28 | Le suivi est recalculé en entier depuis les paris à chaque changement. Corriger un ancien pari corrige donc tous les jours suivants. | Constatée |

### Utilisation par le bot

| N° | Règle | État |
|---|---|---|
| RG-30 | Le bot demande toujours un objectif de 1 %, avec rattrapage, sur la bankroll n° 2. | Constatée |
| RG-31 | Pour un combiné, la cote envoyée est celle de la **première sélection**, pas la cote totale. | À valider (Q-05) |
| RG-32 | Pour un code coupon 1xBet, la cote envoyée n'est pas celle du coupon : c'est la valeur en mémoire dans le bot, 3 par défaut. | À valider (Q-05) |
| RG-33 | Une mise nulle ou négative bloque les paris de la file d'attente. Ce contrôle n'existe pas pour tous les chemins (voir partie 7). | À valider (Q-02) |

## 6. Données

### Demande

| Donnée | Signification | Valeurs | Obligatoire |
|---|---|---|---|
| `user_id` | Utilisateur concerné | numéro | Oui, pour le bot seulement |
| `odds` | Cote du pari | nombre avec un point | Non, 2,00 par défaut |
| `tipster` | Nom ou numéro du tipster. Majuscules, emojis et symboles ® ™ sont ignorés | texte | Non |
| `target_percentage` | Objectif de gain, en % de la bankroll | nombre, sans contrôle | Non, 1 par défaut |
| `recover_losses` | Demander le rattrapage | `1` ou `true` | Non |
| `bankroll_id` | Bankroll à utiliser | numéro | Non |

### Réponse

| Donnée | Signification |
|---|---|
| `recommended_stake` | Mise recommandée, en euros |
| `bankroll` | Bankroll actuelle |
| `target_gain` | Gain visé avant rattrapage classique |
| `target_percentage` | Objectif appliqué, palier compris |
| `lost_sum`, `last_lost_bet_id` | Rattrapage classique : montant ajouté et pari perdu concerné |
| `loss_to_recover` | Rattrapage par paliers : perte restante. Vide si ce rattrapage ne s'applique pas |
| `gain_voulu`, `odds`, `message` | Gain total recherché, cote utilisée, phrase d'explication |

### Données enregistrées

| Donnée | Signification | Origine |
|---|---|---|
| Date de départ du rattrapage (tipster) | Active le rattrapage par paliers. Vide = classique | Directement en base, aucun écran ne permet de la saisir (Q-08) |
| Suivi du rattrapage | Une ligne par jour, tipster et bankroll : objectif, 1 % gardé, bilan, paris en attente, perte avant, quantité rattrapée, perte restante | Calculé. Aucun écran ne l'affiche (Q-08) |

## 7. Cas d'erreur

### Côté AuxoTracker

| Situation | Comportement |
|---|---|
| Jeton du bot absent ou faux | Refus (403) |
| `user_id` absent / inconnu | Refus (422 / 404) |
| Utilisateur non connecté, sur l'accès utilisateur | Refus (401) |
| Bankroll inexistante ou d'un autre utilisateur | Pas d'erreur : bankroll 0 €, donc mise 0 € |
| Erreur pendant le calcul | Erreur 500, détail dans le journal |

### Côté bot

| Chemin | AuxoTracker ne répond pas | Mise à 0 | Mise négative |
|---|---|---|---|
| File d'attente automatique | Mise de 1 € | Pari non placé, marqué en échec, message Telegram | Pareil |
| Aperçu `/echecs` | Mise de 1 € | Bouton « Auto » masqué, « Manuel » reste possible | Pareil |
| France Pronos Live, placement direct | Mise de 1 € | Mise de 1 € | **Aucun contrôle trouvé dans le bot** |
| Code coupon 1xBet | Mise de 0,20 € | Mise de 0,20 € | **Aucun contrôle trouvé dans le bot** |

Le comportement du bookmaker face à une mise négative n'a pas été vérifié.

## 8. Critères d'acceptation

Sauf mention contraire : bankroll de départ 1 000 €, objectif 1 %, aucun autre pari. Tous ces
résultats ont été obtenus en exécutant le code actuel sur une base de test. Ils décrivent
l'existant : ceux liés à une question changeront si la règle change.

| N° | Étant donné | Quand | Alors | Règles |
|---|---|---|---|---|
| CA-01 | Aucun pari | Cote 1,80 | Mise **12,50 €** | RG-03, RG-04 |
| CA-02 | Aucun pari | Cote 1,05 | Mise **200,00 €**, soit 20 % de la bankroll | RG-06 |
| CA-03 | Un pari en attente de 10 € | Cote 2,00 | Mise **10,00 €** : la mise engagée n'est pas déduite | RG-01 |
| CA-04 | 10 € perdus à la cote 2,00, rattrapage classique | Cote 2,00 | Bankroll 990 €, mise **29,90 €** (9,90 visés + 20,00) | RG-10 |
| CA-05 | Suite de CA-04, le pari de 29,90 € est en cours | Cote 2,00 | Mise **9,90 €** : la perte n'est pas reprise deux fois | RG-11 |
| CA-06 | Suite de CA-05, le pari de 29,90 € est perdu | Cote 2,00 | Mise **69,40 €** (9,60 visés + 59,80) | RG-12 |
| CA-07 | Deux paris en cours en même temps, 10 € et 20 € à 2,00, tous deux perdus | Cote 2,00 | Seuls les 20 € sont repris : mise **49,70 €** | RG-13 |
| CA-08 | 1 500 € perdus, bankroll à −500 € | Cote 2,00 | Mise **−5,00 €** | RG-06 |
| CA-09 | Neuf jours perdants de suite, rattrapage par paliers | Objectif de chaque jour | 1 / 1,5 / 2 / 2,5 / 3 / 3 / 3 / 3 / 3 % | RG-22 |

**CA-10, rattrapage par paliers sur cinq jours**, un pari par jour à la cote 2,00 (RG-20 à RG-26) :

| Jour | Bankroll le matin | Objectif | Mise recommandée | Bilan du jour | Rattrapé | Reste à rattraper |
|---|---|---|---|---|---|---|
| 1 | 1 000 € | 1 % | 10,00 € | −30 € | 0 | 30,00 € |
| 2 | 970 € | 1,5 % | 14,55 € | −20 € | 0 | 50,00 € |
| 3 | 950 € | 2 % | 19,00 € | +40 € | 30,50 € (40 − 9,50) | 19,50 € |
| 4 | 990 € | 2 % | 19,80 € | +40 € | 19,50 € | 0 |
| 5 | 1 030 € | 1 % | 10,30 € | | | |

Les bilans des jours 1 à 4 sont choisis pour l'exemple, ils ne découlent pas de la mise recommandée.

## 9. Points à valider

| N° | Question | Aujourd'hui | Proposition | Décision |
|---|---|---|---|---|
| Q-01 | Faut-il une mise maximum ? | Aucune limite. À la cote 1,05, la mise atteint 20 % de la bankroll, et 60 % au palier de 3 % | Fixer un plafond en % de la bankroll | |
| Q-02 | Que faire si la bankroll est à zéro ou négative ? | La file bloque le pari, les placements directs n'ont pas ce contrôle | Refuser côté AuxoTracker, pour que tous les chemins soient protégés | |
| Q-03 | Rattrapage classique : reprendre la mise perdue, ou la mise × cote ? | Mise × cote. Pour 10 € perdus à 2,00, on cherche à regagner 20 € | Reprendre la mise perdue seule, sauf si regagner aussi le gain manqué est voulu | |
| Q-04 | Plusieurs paris perdus en même temps : reprendre seulement le dernier ? | Oui, les autres pertes ne sont jamais reprises | Additionner les pertes non reprises, ou passer ces tipsters aux paliers | |
| Q-05 | Combiné et code coupon : calculer sur la cote totale ? | Combiné : cote de la première sélection, donc une mise plus élevée que nécessaire. Coupon : une cote sans rapport avec le coupon | Utiliser la cote totale dans les deux cas | |
| Q-06 | Cote illisible ou absente : continuer avec 2,00 ? | Oui, sans avertissement | Accepter la virgule, et refuser une cote illisible | |
| Q-07 | Tipster par paliers sans bankroll précisée, avec plusieurs bankrolls : garder le classique ? | Oui, sans avertissement. Le bot précise toujours la bankroll, il n'est pas concerné | Rendre la bankroll obligatoire dans ce cas | |
| Q-08 | Faut-il un écran pour activer les paliers et suivre le rattrapage ? | Activation en base, suivi non affiché | Ajouter la date de départ à la fiche tipster et un tableau de suivi | |
| Q-09 | Les paliers doivent-ils remplacer le classique pour tous les tipsters ? | Les deux coexistent | À décider : cela rendrait Q-03 et Q-04 sans objet | |
| Q-10 | Si AuxoTracker ne répond pas, garder une mise par défaut ? | 1 € ou 0,20 € selon le chemin | Une seule valeur pour tous les chemins | |

Autre effet constaté : modifier un ancien pari perdu (son code, par exemple) peut le faire
reprendre une seconde fois par le rattrapage classique, car la date de modification sert de date
de résultat. À corriger avec Q-03 et Q-04.

## 10. Où c'est dans le code

| Élément | Emplacement |
|---|---|
| Calcul de la mise, rattrapage classique | `backend/app/Services/StakeRecommendationService.php` |
| Rattrapage par paliers | `backend/app/Services/LossRecoveryService.php` |
| Accès du bot et de l'utilisateur | `GET /api/auxobot/recommended-stake`, `GET /api/bankrolls/recommended-stake`, dans `UserBankrollController.php` |
| Mise à jour du suivi | `backend/app/Models/Bet.php`, `backend/app/Console/Commands/BetsSettle.php` |
| Tables | `users_bankrolls`, `bets`, `tipsters.recovery_since`, `rattrapages` |
| Appel depuis le bot (dépôt martingale) | `Functions/GetMise.py`, fonction `get_recommended_stake` |
| Contrôle de la mise dans la file | `Functions/ProcessTelegramBets.py`, fonction `compute_recommended_stake` |
| Placement direct France Pronos Live | `SCRIPTS_WATCH/main-1.py`, fonction `_place_live_bet_direct` |
| Code coupon 1xBet | `Functions/PlacerCode.py` |
| Test existant | `backend/tests/Feature/StakeRecommendationTest.php` : vérifie seulement l'accès, pas le calcul |

## Historique

| Date | Changement |
|---|---|
| 2026-12-27 | Première version, d'après le code |
