# Dictées facultatives · contrat apprenant du 11 décembre 2026

| Situation | Parcours antérieur | Parcours actuel |
| --- | --- | --- |
| Ouverture du module | Prérequis possible pour les cours privés | Une entrée facultative en tête. L’abonnement et la publication régissent les cours. |
| Première copie sans erreur | Attente des cours puis finalisation | « Voir mes erreurs » donne le résultat et le corrigé immédiatement. |
| Copie avec erreurs | Clôture intermédiaire puis reprise après les cours | Repères sur la première copie. « Terminer » évalue la saisie et ouvre le résultat définitif. |
| Résultat | Accès au corrigé dépendant des cours | Copie et bilan définitifs, texte corrigé, explications facultatives et historique. |
| Nouvelle dictée | Une tentative unique | « Refaire la dictée » démarre un essai vide sur la même version. Une copie en cours peut être poursuivie. |

## Recette fonctionnelle

1. Avec un abonnement actif, ouvrir un cours avant la dictée puis revenir au sommaire. La consultation du sommaire conserve les validations et le signet.
2. Commencer la dictée. Une ponctuation manquante peut donner 100 % et ouvrir l’autocorrection. Vérifier la première copie, les raccourcis du lecteur et les caractères spéciaux.
3. En autocorrection, saisir du texte et ouvrir « Consulter les cours du module ». Le sommaire s’ouvre sur le module dans un autre onglet. Vérifier le panneau mobile, y compris pour un module déjà terminé. Revenir au brouillon et attendre « Enregistré » avant de recharger.
4. Sur le texte de recette de 126 mots, remplacer « interrogeant », « peut-être », « pollueront » et « chaque mot » par « interogeant », « peut être », « polueront » et « chaques mots ». Le premier bilan compte cinq erreurs (96,0 %). Rétablir les trois premières formes et terminer. Après rechargement, le bilan compte deux erreurs (98,4 %) et seuls « chaques » et « mots » sont soulignés. Le cadre suivant contient « chaque mot ».
5. Refaire une copie sans faute. Un seul clic sur « Voir mes erreurs » affiche 100 % et le corrigé. Suivre les liens numérotés entre les résultats. Pendant une nouvelle rédaction, vérifier la coche et les deux liens distincts dans l’entrée du module.
6. Avec un compte expiré, contrôler la lecture gratuite et le refus du privé. Avec la fonctionnalité désactivée, contrôler l’absence d’entrée et le refus des routes de dictée.

## Ouvrir une session de recette manuelle

Depuis la racine du dépôt, lancer `php -d memory_limit=768M tests/manual/serve_dictation_lot5_browser.php --manual`. Ouvrir l’URL locale affichée et garder le terminal ouvert. La première dictée utilise le texte de 126 mots de la recette. Le compte abonné, les essais et les médias sont créés dans des stockages de test temporaires. Le serveur indique le fichier témoin de fermeture et expire au bout de vingt minutes.

## Vérification automatisée

Le serveur de recette utilise MySQL local, des comptes synthétiques et un stockage temporaire. Avec Chrome CDP local sur le port 8816 et un profil jetable, démarrer `php tests/manual/serve_dictation_lot5_browser.php --automated` puis lancer `node tests/manual/dictation_lot5_browser_check.cjs var/revue-dictees/captures`. Le fichier témoin indiqué par le serveur termine la session. Les recettes des lots 3 et 4 utilisent le mode `--regression` et celle du sommaire utilise `serve_dictation_lot6_browser.php --automated`.

Les tests du contrôleur couvrent les autorisations, les trois essais, le rejeu, la perte d’une piste, le changement de version et l’absence de corrigé dans les pages éditables. Les tests de persistance utilisent des connexions concurrentes. Le test de migration construit les six états historiques, y compris un brouillon vidé et des fins de ligne différentes.

[Conversion, contrôles et retour arrière proposés](../../ops/dictees_parcours.md)
