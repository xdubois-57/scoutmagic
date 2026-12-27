---
id: attestations-verifier
title: Vérifier un lot avant de le distribuer
summary: Relire l'appariement, trancher les homonymes et décider ce qui part.
category: Espace chefs d'U
role_min: admin
discovery: off
question: Comment vérifier un lot d'attestations avant de l'envoyer ?
question: Deux membres portent le même nom, laquelle est la bonne ?
paths: /admin/attestations/*
related: attestations, attestations-distribuer
---

Après le découpage, le site vous montre une ligne par attestation : le nom
lu dans le PDF, et le membre auquel il correspond. C'est le moment de
vérifier. Ensuite, plus rien ne rapproche les deux : le document s'appelle
« Attestation fiscale 2025 » sur la page de son membre, et rien n'y indique
quel nom est imprimé à l'intérieur.

L'appariement se fait sur le nom seul et couvre toutes les années scoutes :
une attestation concerne souvent quelqu'un qui a quitté l'unité.

## Contrôler le découpage

Le bouton **PDF** d'une ligne télécharge ses pages découpées. Le nom lu peut
être juste et les pages appartenir au voisin : c'est ainsi qu'on le voit.

Chaque ouverture d'une attestation rattachée à un membre est journalisée,
sauf celle d'une ligne « à vérifier » avant sa publication.

Quand les attestations n'ont pas toutes le même nombre de pages, un
avertissement nomme celles qui diffèrent de la longueur la plus fréquente
(la plus courte en cas d'égalité) : ouvrez leur PDF.

## Les lignes à traiter

**Homonymie** : plusieurs membres portent ce nom. Le site ne choisit
jamais à votre place — choisissez le bon membre dans la liste, puis
« Rattacher ». « À traiter » compte les lignes sans membre et celles « à
vérifier » non cochées.

**Plusieurs noms** : les pages citent plusieurs membres, le découpage est
peut-être décalé. Jamais cochée d'avance : ouvrez le PDF. Si toutes ses pages
concernent le même membre, choisissez-le puis « Rattacher » ; sinon
ne la rattachez pas (elle ne sera pas distribuée) et redéposez un fichier aux attestations séparées.

**Non apparié** : aucun membre de ce nom. Sans membre, il n'y a ni page où
déposer le document, ni destinataire.

**À vérifier** : le membre est reconnu, mais une page a peut-être été avalée
(illisible, sans nom de membre, avec plusieurs noms) ou tout le fichier forme
une seule attestation. Jamais cochée d'avance, ni par la commande
d'ensemble : ouvrez le PDF, puis cochez la ligne si tout concerne ce membre.
Sinon redéposez un fichier corrigé. Une page générale, strictement identique
chez au moins trois membres sans nom commun, ne compte pas : le site la
reconnaît.

Ces lignes restent affichées quel que soit le filtre.

## Choisir ce qui part

Les lignes reconnues sont cochées d'avance, sauf celles « à vérifier ». Le filtre par fonction sert à traiter un groupe d'un geste —
afficher les animateurs, tout décocher — et la commande d'ensemble
n'agit que sur les lignes affichées, ce que son libellé rappelle en
donnant leur nombre.

Le compteur « affichées » parle du filtre ; **celui « à distribuer »
décide** de ce que le lot contiendra.

Un membre qui a déjà reçu une attestation de même catégorie pour la même
année est signalé sous sa ligne. Ce n'est pas un blocage : ce peut être une
correction.

> Les lignes non cochées sont supprimées à la publication, y compris celles
> qui n'ont pas de membre. Le lot conserve leur nombre, pas leur contenu,
> et le fichier d'origine n'existe plus : pour les récupérer, il faut
> redéposer un fichier.

« Publier » dépose ensuite les attestations sur les pages des membres ; voir
**Distribuer un lot d'attestations**.
