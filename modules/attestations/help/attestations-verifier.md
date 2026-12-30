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
lu dans le PDF, et le membre auquel il correspond. Vérifiez maintenant : sur la
page du membre, rien n'indiquera quel nom est imprimé dans le document.

L'appariement se fait sur le nom seul et couvre toutes les années scoutes :
une attestation concerne souvent quelqu'un qui a quitté l'unité.

## Contrôler le découpage

Le bouton **PDF** d'une ligne télécharge ses pages découpées. Le nom lu peut
être juste et les pages appartenir au voisin.

Chaque ouverture d'une attestation rattachée à un membre est journalisée,
sauf celle d'une ligne « à vérifier » avant sa publication.

Un avertissement nomme les attestations qui n'ont pas la longueur la plus
fréquente : ouvrez leur PDF.

## Les lignes à traiter

**Homonymie** : plusieurs membres portent ce nom. Le site ne choisit
jamais : choisissez le bon membre, puis « Rattacher ».

**Plusieurs noms** : les pages citent plusieurs membres, le découpage est
peut-être décalé. Ouvrez le PDF. Si toutes ses pages concernent le même
membre, rattachez-le ; sinon redéposez un fichier corrigé.

**Non apparié** : aucun membre de ce nom. Sans membre, elle ne peut pas
être distribuée.

**À vérifier** : le membre est reconnu, mais une page a peut-être été avalée
(illisible, sans nom de membre, avec plusieurs noms) ou tout le fichier forme
une seule attestation. Elle n'est jamais cochée d'avance : ouvrez le PDF, puis
cochez-la si tout concerne ce membre. Une page sans nom ne compte pas si la
première et la dernière page nomment ce membre, ou si elle est identique chez
au moins trois membres sans nom commun.

**Fonction indéterminée** : l'attestation cite plusieurs sections, une
section inconnue ou une section où ce membre n'avait pas de fonction, ou il
n'en avait aucune cette année-là. Cochez-la si elle doit partir.

Ces lignes restent affichées quel que soit le filtre.

## Choisir ce qui part

Seules les attestations d'**animés** sans rien à vérifier sont cochées
d'avance, d'après le rôle confirmé dans « Correspondances Desk ». Ajoutez les
animateurs ou les intendants si leur attestation doit partir.

La fonction affichée est celle de l'année du lot, dans la section que
l'attestation cite ; sans section citée, la fonction principale.

**Sélectionner les lignes affichées** coche ou décoche d'un clic toutes celles
qui peuvent l'être, « à vérifier » comprises : contrôlez leur PDF avant de
publier. Avec le filtre par fonction, elle n'agit que sur les fonctions
choisies. Filtrer ne change aucune coche.

Le compteur « affichées » parle du filtre ; **celui « à distribuer »
décide** de ce que le lot contiendra. Sans ligne cochée, « Publier » est inactif.

Un membre qui a déjà reçu une attestation de même catégorie pour la même
année est signalé sous sa ligne, sans blocage : ce peut être une correction.

> Les lignes non cochées sont supprimées à la publication, y compris celles
> qui n'ont pas de membre. Le lot conserve leur nombre, pas leur contenu,
> et le fichier d'origine n'existe plus : redéposez-le pour les récupérer.

Suite : **Distribuer un lot d'attestations**.
