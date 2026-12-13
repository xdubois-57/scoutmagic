---
id: cotisations
title: Vérifier les cotisations de la fédération
summary: Dès le premier import Desk, le site garde une photographie de vos membres : c'est elle qui permet de comparer ligne par ligne une facture de la fédération à Desk.
category: Espace chefs d'U
role_min: admin
question: Comment vérifier ce que la fédération va nous facturer ?
question: Faut-il activer le module Cotisations tôt pour vérifier les factures ?
paths: /admin/fees
related: import-desk, annee-scoute, membres-admin
---

La page Cotisations sert à vérifier ce que la fédération vous facture.
Elle lit Desk et les factures que vous recevez. Elle n'écrit jamais dans
Desk : c'est vous qui y corrigez ce qu'il faut corriger, et le site vous
dit seulement quoi.

Elle ne s'adresse pas non plus aux familles : aucun appel de fonds,
aucune demande de paiement ne part d'ici.

## Pourquoi une photographie à chaque import

Une facture décrit Desk le jour où elle a été émise. Le site, lui,
réécrit la liste des membres à chaque import : il ne garde aucune trace
de l'état précédent. Comparer une facture de février à la situation de
mars ferait donc apparaître des écarts qui n'ont jamais existé.

À chaque import Desk, même si ce module est désactivé, le site laisse
une photographie de la composition du roster. C'est elle, et non la
situation du jour, qui sera comparée à une facture.

Cette photographie retient les identifiants et les codes (tarif, section,
fonction, formation), les indicateurs de départ, la première date connue de
toutes les fonctions, la complétude de ces dates et la présence précédente.
Les anciennes photographies sans ces faits restent non déterminables :
le site ne les complète pas avec la situation actuelle.
Aucun nom, aucune date de naissance n'y est recopié.

> Les factures antérieures à votre première photographie ne seront
> jamais vérifiables ligne par ligne. La mémoire commence au premier import
> Desk du site, sans devoir activer ce module auparavant.

## Ce que la page affiche aujourd'hui

La date de la dernière photographie et le nombre de personnes qu'elle
contient, le nombre de photographies prises pour l'année scoute en
cours, et la date du dernier import Desk. Rien de ce que vous lirez ici
n'est plus frais que cet import.

## Ce qui arrive ensuite

La justesse des tarifs — les foyers dont la catégorie encodée dans Desk
ne correspond pas au nombre de personnes qui y vivent —, la lecture des
factures de la fédération, et le rapport qui compare ligne à ligne ce
que la fédération a compté avec ce que le site attendait.
