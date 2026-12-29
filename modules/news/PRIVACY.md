# Actualités — protection des données

Le détail du traitement des données personnelles par le module `news`, pour qui veut aller plus loin que la notice publiée par chaque site. Ce document décrit le logiciel : ce qu'une unité en active, et avec quels prestataires, c'est sa notice qui le dit.

Les faits structurés — finalité, données, base légale, durée — sont déclarés dans `modules/news/src/Privacy/NewsProcessingDeclarations.php` : c'est là que la notice les lit. Ce fichier garde le récit, le pourquoi et le comment.

## Ce que le module traite

**Finalité** : Publier les articles de l'unité et, quand l'auteur en ajoute un, recueillir les inscriptions à une activité par un formulaire — puis, pour un évènement ouvert au public, contrôler les entrées à la porte.

**Données traitées** : une adresse email de contact, toujours demandée et **chiffrée au repos** (avec index aveugle pour permettre les recherches sans déchiffrement), et les réponses aux champs configurés par l'auteur de l'article — qui peuvent contenir un nom, un téléphone, une adresse ou du texte libre, et sont **toutes chiffrées au repos, sans distinction**. Un formulaire peut être ouvert à des personnes extérieures à l'unité, qui n'ont donc pas de fiche membre ici : leur réponse est la seule donnée les concernant.

**Billet d'entrée (facultatif)** : l'auteur peut demander qu'un formulaire délivre un billet. Chaque réponse reçoit alors une **référence aléatoire** — une suite de dix lettres et chiffres tirée au hasard, qui ne nomme personne et ne se déduit de rien — envoyée au répondant par email avec le code QR qui l'encode. À la porte, valider ce billet enregistre **la date et l'heure du passage** : c'est une donnée de présence à un évènement, conservée et supprimée avec la réponse à laquelle elle appartient, et utilisée uniquement pour compter les entrées et les recouper avec les paiements. Un animateur peut annuler cette validation.

**Réponse ajoutée à la main** : un superadministrateur peut encoder une réponse au nom d'une famille, avec les mêmes données et la même protection qu'en ligne. La réponse le signale (« Ajoutée à la main »), et le journal retient quel compte l'a ajoutée, sans l'adresse ni les réponses. Aucun e-mail ne part si la case n'est pas cochée.

**Image du code QR d'un billet** : pour qu'un logiciel de messagerie puisse afficher le code dans un rappel, il est servi par une adresse web publique portant la référence et une empreinte cryptographique de celle-ci. Cette adresse ne révèle **que la référence** — jamais un nom, un montant ou le nom de l'évènement — et il n'existe **aucune page publique du billet** : le contrôle à l'entrée se fait derrière une connexion.

**Date et lieu, fichier d'agenda** : si l'auteur renseigne la date et le lieu de l'évènement, l'email de confirmation emporte un fichier d'agenda standard (iCalendar). Ce fichier part chez le destinataire et n'est plus modifiable ensuite ; il ne contient que le titre, la date et le lieu de l'évènement, aucune donnée du répondant.

**Paiement** : si le module *Finances* est actif et que le formulaire déclare un prix, l'inscription génère une communication structurée bancaire belge et un code QR de virement SEPA. **Aucune donnée de carte bancaire n'est jamais collectée ni stockée**, et la génération est entièrement locale au site — aucun sous-traitant n'intervient. Entrer et payer restent deux faits distincts : valider un billet à la porte ne modifie jamais la créance.

**Conservation** : toutes les réponses, leurs billets et leurs horodatages d'entrée sont conservés aussi longtemps que l'article existe et sont supprimés automatiquement avec lui. Il n'y a pas de purge automatique séparée. **La photo de couverture et les images insérées dans le texte** que seul cet article utilise sont supprimées avec lui, et la photo de couverture remplacée est supprimée à l'enregistrement : une image qu'un autre article utilise encore est conservée. Les articles supprimés avant ce changement n'ont pas de rattrapage.

**Base légale** : Intérêt légitime (organisation des activités de l'unité) et exécution d'une demande de la personne concernée pour une inscription qu'elle a elle-même déposée.
