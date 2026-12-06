# Réseaux sociaux — protection des données

Le détail du traitement des données personnelles par le module `social`, pour qui veut aller plus loin que la notice publiée par chaque site. Ce document décrit le logiciel : ce qu'une unité en active, et avec quels prestataires, c'est sa notice qui le dit.

Les faits structurés — finalité, données, base légale, durée — sont déclarés dans `modules/social/src/Privacy/SocialProcessingDeclarations.php` : c'est là que la notice les lit. Ce fichier garde le récit, le pourquoi et le comment.

Le texte ci-dessous vient de l'ancienne page « Protection des données » par défaut (`core/View/rgpd_default.html`), déplacé tel quel à l'IT-05 du chantier RGPD (#1672) ; seuls les passages qui contredisaient une décision du chantier ont été corrigés.

## Ce que le module traite

**Finalité** : Relier au site la Page Facebook et le compte Instagram de l'unité, et y publier un album ou une actualité.

**Fonctionnement** : l'unité relie **sa propre** Page Facebook et/ou **son propre** compte Instagram professionnel au moyen de **sa propre** application Meta. Le site **ne publie jamais de lui-même** : chaque publication est décidée par un animateur qui gère l'album ou peut modifier l'actualité, après avoir vu l'image exacte qui partira. Une publication est **publique** et le site ne peut pas la reprendre : elle se retire sur Facebook ou Instagram.

**Données traitées** :

- L'identifiant de l'application Meta de l'unité, le nom de la Page et le nom du compte Instagram raccordés.
- La clé secrète de l'application et les autorisations délivrées par Meta, **chiffrées en base**. Le journal ne nomme aucun compte et ne contient aucune autorisation.
- Ce qui est publié : le titre, la légende et une image. Pour un album, l'image est sa photo de couverture **systématiquement floutée**, de sorte qu'on n'y reconnaisse personne ; pour une actualité, c'est l'image choisie pour l'illustrer, déjà publique, et sur la Page Facebook le lien vers l'actualité ; pour une communication libre, c'est une photo de la galerie, floutée elle aussi, ou une image que l'animateur téléverse lui-même et qui part telle quelle. Meta récupère l'image par un lien temporaire, valable une heure, puis effacé.
- L'historique des publications : quoi, où, quand, par quel compte du site et, en cas d'échec, la raison donnée par Meta. Il est conservé pour que rien ne soit publié deux fois au même endroit.

**Base légale** : Intérêt légitime (faire connaître les activités de l'unité).

## Prestataires et services extérieurs

**Meta** (module social, uniquement si une Page Facebook ou un compte Instagram est raccordé) :

- **Meta Platforms Ireland Limited** — [www.meta.com](https://www.meta.com)  
  Reçoit les demandes d'autorisation et de vérification des comptes de l'unité raccordés au site.  
  Serveurs : Irlande (UE) ; transferts possibles vers Meta Platforms, Inc. aux États-Unis  
  Politique de confidentialité : [Meta Privacy Policy](https://www.facebook.com/privacy/policy/)

## Transferts hors de l'Union européenne

- **Raccordement à Facebook et Instagram** (si le module social est actif et qu'un compte est raccordé) : les demandes d'autorisation et de vérification des comptes de l'unité, et les publications décidées par un animateur, sont reçues par Meta Platforms Ireland Limited, qui peut les transférer à Meta Platforms, Inc. aux États-Unis. Ce transfert est encadré par le cadre de protection des données UE–États-Unis (décision d'adéquation de la Commission européenne du 10 juillet 2023) et par les Standard Contractual Clauses.
