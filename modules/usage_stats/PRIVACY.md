# Fréquentation — protection des données

Le détail du traitement des données personnelles par le module `usage_stats`, pour qui veut aller plus loin que la notice publiée par chaque site. Ce document décrit le logiciel : ce qu'une unité en active, et avec quels prestataires, c'est sa notice qui le dit.

Les faits structurés — finalité, données, base légale, durée — sont déclarés dans `modules/usage_stats/src/Privacy/UsageStatsProcessingDeclarations.php` : c'est là que la notice les lit. Ce fichier garde le récit, le pourquoi et le comment.

Le texte ci-dessous vient de l'ancienne page « Protection des données » par défaut (`core/View/rgpd_default.html`), déplacé tel quel à l'IT-05 du chantier RGPD (#1672) ; seuls les passages qui contredisaient une décision du chantier ont été corrigés.

## Prestataires et services extérieurs

**Mesure de la fréquentation du site** (module « Fréquentation », optionnel) : lorsqu'il est activé, le site compte les pages ouvertes, par mois et par grande catégorie de public (visiteur anonyme, membre identifié, staff). Le comptage porte sur le *motif* de la page — « la page d'un membre » — et jamais sur l'adresse consultée, de sorte qu'aucun identifiant de membre n'est enregistré. **Aucune donnée nominative n'est conservée** : ni adresse IP, ni navigateur, ni parcours individuel, et **aucun cookie n'est déposé** pour cette mesure — c'est pourquoi elle ne figure dans aucune catégorie des préférences de cookies. Ces compteurs restent sur ce serveur, sauf le total par module si l'unité a activé l'envoi des statistiques d'utilisation ci-dessus. Ils sont supprimés après trois années scoutes.
