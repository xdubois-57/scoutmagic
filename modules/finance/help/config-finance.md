---
id: config-finance
title: Configurer les finances
summary: Dans la configuration des Finances, des règles (mot-clé, contrepartie, montant) rangent chaque mouvement importé dans sa catégorie ; la première qui correspond l'emporte.
category: Configuration
role_min: superadmin
question: Comment faire classer automatiquement les mouvements bancaires ?
question: Comment déclarer un compte bancaire de l'unité ?
paths: /config/finance, /config/finance/accounts, /config/finance/categories
related: finances, importer-extraits
---

La configuration du module Finances se fait en trois pages : la vue
d'ensemble, les comptes et les catégories (avec leurs règles).

## Les comptes

Créez un compte par compte bancaire réel, ou une caisse pour les
espèces. Un compte bancaire reste « Brouillon » tant que son IBAN et
son titulaire ne sont pas renseignés ; son activation crée d'office la
catégorie « Virement » correspondante. Le réglage « Visible à partir
de » décide qui voit le compte et ses justificatifs : intendant, chef
ou chef d'unité — changer ce niveau se répercute sur les
justificatifs déjà déposés.

Changer l'IBAN ou le titulaire d'un compte change aussi les codes QR
des demandes de paiement déjà envoyées : ils suivent le compte, même
dans les e-mails reçus avant. Le site demande donc une connexion
récente, et une seconde confirmation s'il reste des demandes ouvertes.
Le changement apparaît pendant 30 jours dans les points d'attention.

On ne supprime pas un compte utilisé : on le désactive, l'historique
reste consultable.

## Les catégories et les règles

Les catégories structurent le bilan ; leur description est obligatoire
car elle sert aussi à l'IA pour trancher entre deux catégories
proches. Une catégorie utilisée ne se supprime pas — désactivez-la.

Les règles catégorisent automatiquement les mouvements à l'import :
chaque règle combine jusqu'à trois conditions (mot-clé ou expression
sur le libellé, contrepartie, montant), et **la première règle qui
correspond gagne** — leur ordre se change par glisser-déposer.
« Tester » essaie une règle à blanc, « Exécuter les règles » repasse
sur l'existant, en arrière-plan et par petits lots : la page indique
combien de mouvements ont déjà été parcourus, et une exécution
interrompue reprend d'elle-même là où elle s'était arrêtée. Une
exécution qui n'avance plus du tout finit par s'arrêter : la page dit
alors combien de mouvements ont été examinés, et vous pouvez la
relancer. La règle « IA », toujours en dernier, est active par
défaut lorsque l'IA est disponible : elle envoie au connecteur IA les
libellés que les autres règles n'ont pas su classer, ce qui peut
engendrer des coûts. Désactivez-la pour éviter ces appels.

## La zone de danger

Sur la vue d'ensemble, deux actions irréversibles : supprimer tous les
mouvements d'un compte, et archiver tous les reçus. Elles ne servent
qu'à repartir de zéro après des essais. Après les deux confirmations,
la page annonce la suppression en cours puis le nombre d'éléments
supprimés ; si la réponse n'arrive pas, rechargez et vérifiez avant de
recommencer.

> Vérifiez l'exercice comptable courant en début d'année : sans
> exercice couvrant leurs dates, les imports bancaires sont refusés.
> Les mouvements plus vieux que la durée de conservation réglée (cinq
> ans par défaut, deux ans au minimum) sont purgés automatiquement, un
> exercice par mois, le plus ancien d'abord. Un mouvement rattaché à la
> main à un exercice antérieur à sa date est conservé jusqu'à la purge
> de l'exercice de sa date : le solde du compte ne change pas. Une
> créance qu'ils payaient reste payée : son règlement est conservé. Un
> mouvement ne se rattache pas à un exercice antérieur au précédent.
