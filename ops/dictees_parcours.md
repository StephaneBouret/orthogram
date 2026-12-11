# Mise en service proposée des dictées facultatives

Les deux migrations visent MySQL et MariaDB. Cette procédure concerne une mise en service ultérieure. Utiliser une base jetable pour la répétition. Pendant la bascule, mettre l’application en maintenance, arrêter les traitements qui écrivent dans les tables concernées et vérifier la maintenance avant la sauvegarde. Conserver la valeur prévue de `DICTATION_LEARNER_ENABLED`.

## Inventaire à blanc

Exécuter ces lectures avant toute conversion. Conserver les effectifs et le résultat de `SHOW CREATE TABLE dictation_attempt` avec la sauvegarde privée.

```sql
SELECT state, COUNT(*) AS essais FROM dictation_attempt GROUP BY state ORDER BY state;
SELECT COUNT(*) AS total, MAX(id) AS dernier_id FROM dictation_attempt;
SELECT COUNT(*) AS reprises_modifiees FROM dictation_attempt
WHERE state = 'resuming' AND BINARY draft <> BINARY COALESCE(corrected_copy, initial_copy);
SELECT COUNT(*) AS conversions FROM dictation_attempt
WHERE state IN ('awaiting_courses','reviewing')
   OR (state = 'resuming' AND BINARY draft = BINARY COALESCE(corrected_copy, initial_copy));
SELECT COUNT(*) AS copies_incompletes FROM dictation_attempt
WHERE state IN ('awaiting_courses','reviewing','resuming')
  AND (closed_at IS NULL OR COALESCE(corrected_copy, initial_copy) IS NULL
       OR COALESCE(corrected_result, initial_result) IS NULL);
```

Examiner toute copie incomplète avant de poursuivre. Effectuer un dump cohérent de la base, des métadonnées Doctrine et une sauvegarde des médias privés. Par exemple, avec un profil client MySQL autorisé, utiliser `mysqldump --login-path=<profil> --single-transaction --routines --triggers --result-file=<fichier-prive> <base>`. Restaurer dans une base de répétition et y comparer les effectifs. Conserver la révision applicative précédente, le schéma et la liste des migrations exécutées. Ces sauvegardes contiennent des copies privées.

## Conversion et schéma

Vérifier la liste des migrations en attente et le SQL en simulation. Appliquer dans cet ordre sur la cible validée sous maintenance.

1. `Version20261211090000` convertit en une transaction les attentes, les relectures et les reprises identiques octet pour octet. La date de finalisation reprend la date de reprise lorsqu’elle existe, sinon la date de clôture. Les autres dates, copies, bilans et versions restent historiques. La révision avance d’une unité et le reçu de sauvegarde est invalidé. Une deuxième exécution sur le même inventaire donne zéro conversion. Les brouillons différents, même vides, restent accessibles pour une finalisation explicite.
2. `Version20261211100000` attribue le numéro 1 aux essais existants. L’index unique du numéro protège l’historique, l’index unique du marqueur actif et la contrainte CHECK garantissent au plus une copie active par couple utilisateur/dictée. Le moteur doit appliquer les contraintes CHECK. Les nouveaux démarrages prennent un verrou sur l’utilisateur. Le jeton du formulaire « Refaire » lie le résultat d’origine et le numéro demandé.
3. En cas d’interruption du DDL MySQL, conserver la maintenance. Examiner `SHOW CREATE TABLE` et les versions Doctrine. Restaurer le point de sauvegarde validé avant de rejouer les deux migrations sur un schéma partiellement modifié.

Les commandes Doctrine à examiner sont `doctrine:migrations:status`, `doctrine:migrations:migrate --dry-run` et `doctrine:migrations:migrate`. Utiliser l’environnement de la cible. Reconstituer le cache et les assets avec la procédure normale du dépôt.

## Contrôles avant réouverture

```sql
SELECT state, COUNT(*) FROM dictation_attempt GROUP BY state;
SELECT COUNT(*) AS total, MAX(id) AS dernier_id FROM dictation_attempt;
SELECT COUNT(*) AS anomalies FROM dictation_attempt
WHERE number <> 1 OR (state = 'completed' AND active_slot IS NOT NULL)
   OR (state <> 'completed' AND (active_slot IS NULL OR active_slot <> 1));
SELECT user_id, dictation_id FROM dictation_attempt
WHERE active_slot = 1 GROUP BY user_id, dictation_id HAVING COUNT(*) > 1;
SHOW CREATE TABLE dictation_attempt;
```

Le total et les identifiants doivent correspondre à la sauvegarde. Le nombre de résultats terminés augmente du nombre prévu de conversions. Les reprises restantes correspondent aux brouillons modifiés. Vérifier sur la restauration, par identifiant, les colonnes de copie, de bilan, de dates et de version, ainsi que l’absence de modifications des leçons, signets et quiz. Tester un compte autorisé, un compte expiré, une copie ancienne et une nouvelle tentative sur la répétition avant d’ouvrir les écritures.

## Retour arrière sans perte

* **Avant réouverture**, restaurer en maintenance la sauvegarde complète validée et la révision applicative correspondante. Vérifier les effectifs et tester la lecture dans la restauration avant de reprendre le trafic.
* **Après réouverture**, conserver les nouveaux essais et les autres écritures de formation. Couper la fonctionnalité apprenant, sauvegarder l’état courant et utiliser une version compatible avec le schéma à essais multiples. Une restauration de la base antérieure écraserait les nouvelles données. Pour reconstruire une ancienne version, effectuer la restauration à côté de la base courante, conserver les deux jeux de données et réconcilier toutes les écritures depuis la bascule avant tout remplacement. Le schéma ancien à une ligne par couple ne peut représenter plusieurs essais. Garder la fonctionnalité désactivée jusqu’à disponibilité du correctif compatible.

Les migrations refusent un `down` destructif. Aucun outil de livraison ne doit recréer l’ancien index unique en présence d’un historique multiple.
