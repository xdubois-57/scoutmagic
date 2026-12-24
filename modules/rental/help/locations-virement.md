---
id: locations-virement
title: Rapprocher un virement sans communication
summary: Retrouver le paiement arrivé sans la communication de la réservation — celui de l'assurance du locataire — et le rapprocher, ou le détacher.
category: Espace membres
role_min: identified
discovery: off
question: Comment rapprocher le paiement de l'assurance du locataire ?
question: Un virement est arrivé sans la communication, comment le retrouver ?
question: Comment annuler un virement rapproché par erreur ?
paths: /mes-locations/*/reservations/*/finances
related: locations-finances, locations-incidents, locations-facture
---

Un virement qui porte la communication de la réservation est rapproché
tout seul à l'import de l'extrait bancaire. Celui qui arrive sans elle —
l'assurance du locataire qui paie un dégât, un parent qui paie pour le
groupe — reste parmi les virements non rapprochés du compte : il se
retrouve depuis la page « Finances » de la réservation.

## Chercher le virement

Sous « Mouvements du compte », choisissez « Rapprocher un virement ».
Indiquez le « Montant reçu » — obligatoire — et, si vous le connaissez,
le « Nom du payeur », puis « Chercher ».

Le site ne propose que les virements entrants du compte du bien qui ne
sont rapprochés de rien, reçus depuis le premier contrat envoyé (à
défaut, depuis la demande), **de ce montant exact**. Jamais la liste
complète du compte — mais la liste peut contenir le virement d'une autre
famille de ce même montant : vérifiez la date. Un virement qui porte la communication d'une autre créance n'est jamais
proposé.

Pour chacun : la date et le montant. Le nom du payeur n'apparaît que s'il
correspond au « Nom du payeur » que vous avez saisi (majuscules, accents
et ponctuation ignorés ; chaque mot d'au moins trois lettres doit s'y
trouver en entier ; un seul mot suffit) ; la communication libre de la banque n'est jamais
affichée. Un virement n'apparaît qu'après l'import, dans les Finances, de
l'extrait qui le contient ; sans extrait récent, la fenêtre dit « Aucun
extrait importé depuis le … ».

La recherche n'est possible qu'**après l'envoi au locataire d'un contrat ou
d'une facture**, tant que la réservation attend encore de l'argent. Le montant
ne peut dépasser de plus d'un euro ce qui reste à recevoir du dernier de ces
documents, caution et dégâts facturés compris : changer le prix sans rien
envoyer n'y change rien. Sinon elle est refusée : un virement qui doit tout de même être
attribué — l'assurance du locataire qui paie un dégât — se rapproche, depuis
cette fenêtre par un trésorier ou un administrateur qui gère aussi ce bien
(le Staff d'U le peut toujours). Les recherches sont limitées à cinquante par
heure et par personne.

## Rapprocher

« Rapprocher », puis confirmez. Le virement compte comme un paiement de la
réservation, dans la limite de ce qu'elle attend encore. Aucun e-mail n'est envoyé.

Dans « Mouvements du compte », le virement porte « Rapproché à la main
par … », avec la date et le montant, sans le nom du payeur ni le libellé.

## Détacher

Un virement choisi par erreur se reprend avec « Détacher », puis
confirmez : il redevient un virement non rapproché du compte, et ce qu'il
payait est à nouveau attendu. Aucun e-mail n'est envoyé. « Détacher »
disparaît dès qu'un décompte validé après le rapprochement en tient
compte.
