# Covoiturage — protection des données

Le détail du traitement des données personnelles par le module `covoiturage`, pour qui veut aller plus loin que la notice publiée par chaque site. Ce document décrit le logiciel : ce qu'une unité en active, et avec quels prestataires, c'est sa notice qui le dit.

Les faits structurés — finalité, données, base légale, durée — sont déclarés dans `modules/covoiturage/src/Privacy/CovoiturageProcessingDeclarations.php` : c'est là que la notice les lit. Ce fichier garde le récit, le pourquoi et le comment.

## Ce que le module traite

**Finalité** : Permettre aux familles de proposer les places libres de leur voiture pour une sortie de l'unité, et d'en demander une pour leurs enfants, sans passer par un service extérieur.

**Données traitées** :

- Pour un covoiturage, créé par un animateur : le lieu de la sortie (une adresse de lieu d'activité, jamais celle d'une personne), éventuellement un point sur la carte, les dates, et les évènements du calendrier ou la section concernés.
- Pour une voiture proposée : le compte qui la propose, le nom du conducteur, son numéro de téléphone, une note facultative, le point de rendez-vous, l'heure et le nombre de places. Le point de rendez-vous est visible de tous les membres, et l'écran rappelle qu'il ne doit pas être une adresse personnelle.
- Pour une demande de place : le compte qui la fait, le nom de la famille, les noms des enfants pour qui elle est faite (choisis parmi les membres liés au compte) et un numéro de téléphone.

Les noms, les numéros de téléphone et la note sont **chiffrés en base**. Le numéro est **recopié** au moment où la personne le confirme — il est pré-rempli depuis sa fiche mais modifiable — et n'est jamais relu depuis la fiche ensuite : c'est le numéro qu'elle a vu et accepté de montrer qui est partagé.

**Qui voit quoi** : un covoiturage sans évènement est visible de tous les membres identifiés ; un covoiturage lié à des évènements ne l'est que des personnes que ces évènements concernent (comme « Mes évènements » du calendrier), de ses gestionnaires et de ceux qui y ont déjà une voiture, ou une demande en attente ou acceptée. Qui voit un covoiturage voit ses voitures (conducteur, point de rendez-vous, heure, places libres). Le conducteur voit les demandes faites sur sa voiture ; une famille voit sa propre demande ; les animateurs d'une section concernée, le Staff d'Unité et les administrateurs voient qui monte dans quelle voiture. Un numéro de téléphone n'est montré qu'à l'autre partie d'une demande, et à personne d'autre, animateurs compris : celui de la famille au conducteur **dès la demande**, pour qu'il puisse l'appeler avant de répondre ; celui du conducteur à la famille **une fois la demande acceptée**.

Un animateur qui gère le covoiturage peut retirer une voiture : le journal en garde les identifiants, jamais le nom ni la note. Une demande retirée laisse, 24 heures au plus, une trace de comptage (compte, voiture, heure) qui limite les demandes répétées.

**Base légale** : Intérêt légitime (faciliter la participation des enfants aux activités).

## Durées de conservation

- **Covoiturages** : Un covoiturage est **effacé automatiquement** un nombre de jours réglable par l'unité (30 par défaut) après sa dernière date, avec ses voitures, ses demandes, les noms des passagers et les numéros de téléphone. Il reste consultable jusque-là dans la liste des covoiturages passés, puis disparaît : la page ne garde pas la trace des déplacements des familles. Voir la sous-section « Module Covoiturage » en section 2.4.

## Prestataires et services extérieurs

Le fond de carte et le géocodage, communs aux modules Camps et Covoiturage, sont décrits dans [`modules/camps/PRIVACY.md`](../camps/PRIVACY.md).
