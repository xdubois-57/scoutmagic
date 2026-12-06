# Trombinoscope — protection des données

Le détail du traitement des données personnelles par le module `trombinoscope`, pour qui veut aller plus loin que la notice publiée par chaque site. Ce document décrit le logiciel : ce qu'une unité en active, et avec quels prestataires, c'est sa notice qui le dit.

Les faits structurés — finalité, données, base légale, durée — sont déclarés dans `modules/trombinoscope/src/Privacy/TrombinoscopeProcessingDeclarations.php` : c'est là que la notice les lit. Ce fichier garde le récit, le pourquoi et le comment.

Le texte ci-dessous vient de l'ancienne page « Protection des données » par défaut (`core/View/rgpd_default.html`), déplacé tel quel à l'IT-05 du chantier RGPD (#1672) ; seuls les passages qui contredisaient une décision du chantier ont été corrigés.

## Ce que le module traite

**Finalité** : Montrer aux familles, section par section, les photos, totems, noms et fonctions des animateurs et des chefs d'unité, et leur permettre de les joindre. La page est réservée aux personnes connectées : elle n'est jamais accessible sans authentification.

**Données traitées** : Aucune donnée personnelle supplémentaire n'est collectée. Le module lit les données déjà présentes dans les fiches membres (section 2.2) et affiche celles marquées comme « responsable » par le chef d'unité. Chaque carte porte le totem (et le totem de section éventuel) **et toujours le prénom et le nom** de l'animateur, visibles de toute personne connectée. Le téléphone et l'adresse e-mail personnelle de chaque animateur sont affichés sous sa photo ; le Staff d'Unité peut les masquer pour toute l'unité au moyen d'un réglage unique. L'adresse e-mail d'une section n'est pas une donnée personnelle — elle appartient à la section et non à la personne qui l'anime — et reste affichée dans tous les cas.

**Document imprimable** : toute personne connectée peut télécharger le trombinoscope sous forme de PDF — un annuaire des responsables, puis une page par section — afin de l'imprimer ou de l'envoyer aux familles. Ce document ne contient rien de plus que ce que la page affiche déjà à la même personne : il suit le même réglage, et n'est donc jamais généré avec des coordonnées personnelles lorsque celles-ci sont masquées. Il est produit à la demande, sur le serveur, sans aucun envoi à un service externe, et n'est conservé nulle part : le fichier est transmis puis oublié. Une fois téléchargé, sa diffusion échappe au site.

**Base légale** : Intérêt légitime (permettre à une famille de joindre l'encadrement de son enfant) et consentement implicite (les animateurs acceptent la fonction en connaissance de cause).
