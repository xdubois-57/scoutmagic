---
id: scanner-un-billet
title: Contrôler les entrées à la porte
summary: L'écran « Scanner un billet » lit le code QR avec la caméra du téléphone ou retrouve quelqu'un par son nom, montre s'il a payé, et enregistre son entrée.
category: Espace animateurs
role_min: intendant
discovery: 3
question: Comment vérifier les billets à l'entrée de notre souper ?
question: Quelqu'un a perdu son billet, comment le retrouver ?
question: Que faire si le réseau ne passe pas dans la salle ?
paths: /news/scan, /news/scan/*, /news/scan/*/payment/*
related: billetterie, publier-une-actualite, reponses-au-formulaire
---

L'écran « Scanner un billet » tient la porte d'une soirée : il dit qui a
réservé, combien de places, si c'est payé, et enregistre l'entrée d'un
geste. Animateurs et intendants y ont accès, chacun pour les soirées dont
il peut lire les réponses du formulaire.

## Y arriver

Deux chemins vers le même écran. Depuis l'article, l'onglet « Scanner un
billet » mène directement à cette soirée-là ; depuis le menu de l'espace
animateurs, un raccourci demande d'abord de laquelle il s'agit.
Un intendant n'a que ce raccourci.

L'évènement est dans l'adresse : un rechargement ne vous ramène pas au
choix, et vous pouvez envoyer le lien à l'animateur qui vous relaie.

## Scanner, ou taper

« Scanner un billet » ouvre la caméra : cadrez le code, le résultat
s'affiche. L'écran reste allumé tant que vous êtes dessus.

L'e-mail d'un évènement payant porte **deux codes**, celui du billet et
celui du virement. Si le visiteur vous tend le mauvais, ce n'est pas
grave : le lecteur reconnaît les deux et vous répond le bon billet.

Le champ juste en dessous accepte une référence, un nom ou une adresse
e-mail : c'est le repli quand la caméra est refusée, et le chemin
principal quand la personne n'a plus rien sur elle. Si plusieurs
personnes correspondent, choisissez la bonne dans la liste.

## Le résultat

Il se lit dans cet ordre : le nom, ce qui a été réservé, l'état du
paiement, l'état du billet. Le paiement d'abord parce que c'est la seule
information qui peut changer votre décision.

« Valider l'entrée » enregistre le passage et ne touche jamais à la
créance : entrer et payer sont deux faits distincts, que vous recoupez à
froid depuis l'onglet « Réponses ». Un billet déjà utilisé affiche l'heure
du passage précédent, et « Annuler cette entrée » revient dessus. Un
billet d'une autre soirée est reconnu comme tel, et l'écran vous dit
laquelle.

> Sur un évènement gratuit, aucun bloc de paiement n'apparaît. Il n'y a
> pas de créance à chercher.

Une réservation ancienne peut porter une quantité impossible, négative
ou décimale : la ligne reste affichée, en orange, sous « Quantité
invalide dans cette réservation ». Le montant payé ne correspond alors
peut-être pas aux places : vérifiez avec le Staff d'Unité.

## Faire payer sur place

Sur un billet impayé, « Faire payer maintenant » ouvre, par-dessus
l'écran, le code de virement du montant restant, avec l'IBAN et la
communication : tendez votre téléphone, le visiteur scanne avec son
application bancaire. Fermez : le billet est toujours là. Le paiement
n'apparaîtra qu'après l'import du prochain extrait ; validez l'entrée
normalement entre-temps.

## Sans réseau

Valider une entrée écrit sur le serveur : sans connexion, cet écran ne
peut rien faire, et il le dit dès que le réseau tombe. Imprimez « la liste
des attendus » la veille — noms, places et état du paiement, avec une case
à cocher au stylo.

En haut de l'écran, le compteur donne les places vendues, les entrées et
celles qui manquent. C'est la cuisine qui en a le plus besoin.
