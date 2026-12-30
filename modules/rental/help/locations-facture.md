---
id: locations-facture
title: La facture d'une réservation
summary: La page Facture d'une réservation — le décompte final, les coordonnées de facturation, générer et envoyer la facture.
category: Espace membres
role_min: identified
discovery: off
question: Comment établir le décompte final d'une location ?
question: Comment envoyer la facture au locataire ?
question: Pourquoi ne puis-je pas encore générer la facture ?
paths: /mes-locations/*/reservations/*/facture
related: locations-etat-des-lieux, locations-documents, locations-finances, gerer-les-locations, locations-facture-complementaire
---

La page « Facture » réunit le décompte final, les coordonnées de
facturation, puis la facture.

## Le décompte final

Le décompte a ses propres lignes — consommations relevées, incidents
tranchés, caution. **Il ne modifie jamais le prix convenu** : celui-ci
reste le témoin de ce qui a été négocié.

Saisissez le nombre réel de participants, puis enregistrez un décompte.
Facturé par personne, le prix de base le suit, sauf ligne modifiée à la
main, jamais sous le minimum.
Une remise accordée après le séjour se note en « Geste commercial » : un
libellé et le montant déduit, sans nouveau contrat. Chaque enregistrement
crée une version ; validez la bonne, elle ne se modifie plus. Avec
Finances, la validation ramène la créance au montant conservé — location,
consommations et dégâts facturés, moins le geste — et ce qui a été payé en plus,
la caution à rendre d'abord, apparaît en trop-perçu. Ce qui reste dû est
attendu 30 jours après la validation.

**Un dégât en cours d'évaluation retient le décompte.** Tant qu'un
incident est « En cours d'évaluation », le décompte s'enregistre mais ne
se valide pas : « Valider » est remplacé par une phrase et le lien
« Voir l'incident ». Une version enregistrée avant une décision sur un
incident ne se valide pas non plus : enregistrez-en une nouvelle.

« Clôturer avec un solde non recouvré », sur le tableau de bord, ajoute
une version validée : les lignes du décompte validé plus « Montant non
recouvré », avec sa date et son motif. Elle ne donne jamais de facture
complémentaire.

Les incidents tranchés s'affichent en lecture seule ; une décision se
change sur la page « État des lieux ». Prise après la validation, elle est
signalée en tête de page ; si la facture était partie, voir l'aide sur la
facture complémentaire.

## Les coordonnées de facturation

Raison sociale, e-mail, adresse, numéros de TVA et d'entreprise,
référence de commande, et le responsable du groupe sur place. Le locataire
les donne avec sa demande et les corrige depuis sa page de suivi ; ici,
rien n'est obligatoire, mais sans nom ni adresse le contrat ne se génère
pas. Tout est chiffré au repos.

## La facture

Après un décompte validé, elle reprend ses lignes, le total retenu et le
nombre réel de participants ; avant, le prix convenu. Elle indique ce qui
est déjà reçu et se termine par « Reste à payer » (compte, communication,
échéance), « Rien à payer » ou « À vous rembourser ».

Le texte se rédige dans les gabarits du bien ; pour cette réservation
seulement, ajustez-le avant de générer. Chaque génération crée une
version de plus, sans écraser la précédente.

**La facture attend la fin de l'état des lieux.** Tant que celui de
sortie n'est pas validé, le bouton est remplacé par une
phrase et un lien. Un bien sans état des lieux n'attend rien.

« Envoyer la facture » l'envoie au locataire par e-mail, après une
confirmation. Son texte ne se modifie alors plus ; elle se renvoie depuis
« Documents ».
