---
id: reponses-au-formulaire
title: Dépouiller les réponses à un formulaire
summary: L'onglet « Réponses » d'un article liste chaque inscription et, pour un évènement payant, ce qui est attendu et reçu ; « Exporter » télécharge le tout pour un tableur.
category: Espace animateurs
role_min: intendant
question: Où voir qui s'est inscrit à notre activité ?
question: Comment exporter les inscriptions reçues en Excel ?
paths: /news/*/form/responses
related: publier-une-actualite, modifier-une-reponse, ajouter-une-reponse, suivi-apres-un-evenement, publipostage
---

Cette page rassemble les réponses reçues au formulaire d'un article :
une ligne par réponse, une colonne par question. Y accède qui voit
l'article et passe le réglage « qui peut consulter les réponses » du
formulaire.

## Lire les réponses

Chaque ligne montre l'adresse de contact utilisée pour répondre et les
réponses données, question par question. Un membre choisi porte son nom
actuel ; « Membre indisponible » : fiche introuvable.

Le bouton « Modifier » n'apparaît que sur les lignes que vous pouvez
corriger : les vôtres tant que le formulaire est ouvert, et — pour un
chef d'unité seulement — n'importe laquelle. Corriger à la place de
quelqu'un sert à rectifier une erreur manifeste, jamais à décider pour
lui.

La première ligne, **Total (N)**, additionne les champs de type Nombre
et les montants des N réponses du filtre affiché, toutes pages
comprises.

## Suivre les paiements

Si l'évènement est payant, deux colonnes s'ajoutent : **Attendu**, la
créance ouverte au moment de l'inscription, et **Reçu**, ce qui est
réellement arrivé sur le compte. L'état résume les deux — **Payé**,
**Partiel** ou **Non payé**. Une réponse modifiée après coup qui change
le total ajuste aussi la créance : le montant attendu suit.

Ce rapprochement vient des extraits bancaires importés dans les
Finances : tant qu'un extrait n'a pas été importé, un paiement pourtant
effectué s'affiche encore comme non reçu. Ce n'est pas une relance à
envoyer, c'est un import à faire. Un **Partiel** signale le plus souvent
un virement fait en une fois pour plusieurs enfants.

## Exporter et écrire

« Exporter » télécharge ce que le filtre affiche, dans le même ordre :
réponses, montant attendu, montant reçu, état du paiement et état du
billet. Le fichier est réutilisable tel quel comme audience de
publipostage.

« Écrire » prépare un brouillon de publipostage adressé aux personnes
que le filtre affiche, et vous dépose dans l'écran de composition.
Chaque réponse a son propre e-mail, avec ses propres valeurs. Sur
un formulaire qui attend un paiement, il demande d'abord à qui écrire :
tous les répondants, ou seulement ceux qui n'ont pas fini de payer. Le
dialogue rappelle alors la date du dernier extrait bancaire importé —
un virement fait après cette date n'est pas encore connu ici, et la
seconde liste contient donc peut-être des personnes en règle. Pour
elle, le brouillon est un rappel de paiement avec son code QR, sans le
billet.

**Toutes les colonnes de l'export sont des variables**, paiement
compris : reste à payer, IBAN, QR de paiement… Rien ne part avant que
vous ne l'envoyiez. Le bouton demande le rôle animateur et le module
Envoi de mails.

Sur un évènement billetté, le brouillon s'ouvre sur un bloc portant la
référence et le code QR de chaque destinataire : c'est ce qui permet de
redonner son billet à qui l'a perdu.

> Les réponses contiennent des données de familles : noms, adresses,
> parfois des informations de santé. Un export part sur votre
> ordinateur, hors du site et hors de sa protection — effacez-le une
> fois le travail terminé.
