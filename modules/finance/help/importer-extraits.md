---
id: importer-extraits
title: Importer un extrait bancaire
summary: Déposez le fichier CODA exporté de votre banque : chaque mouvement rejoint son compte, les paiements attendus se pointent, et réimporter un fichier ne crée aucun doublon.
category: Espace animateurs
role_min: intendant
discovery: 1
question: Comment charger le relevé bancaire du mois ?
question: Qu'est-ce qu'un fichier CODA ?
question: Pourquoi mon solde ne correspond-il pas à celui de la banque ?
question: Quels relevés ont déjà été importés, et quand ?
paths: /finance/import, /finance/import/history
related: finances, recus, import-bancaire-refus
---

Les mouvements n'arrivent jamais à la main : ils viennent du fichier
d'extraits exporté depuis la banque. Importer régulièrement garde les
soldes et les paiements attendus à jour.

## Préparer le fichier

Exportez les extraits depuis l'espace en ligne de la banque, de préférence au
format **CODA** : toutes les banques belges le proposent, et un seul fichier
peut couvrir plusieurs comptes. Le CSV de BNP Paribas Fortis est lu aussi, à
raison d'un fichier par compte.

N'exportez que la période encore couverte par la durée de conservation des
mouvements (cinq ans par défaut) : un fichier contenant une ligne plus
ancienne est refusé en entier.

## Importer

1. Déposez le fichier. Il n'y a **ni compte ni format à choisir** : le format
   est reconnu tout seul, et chaque mouvement rejoint le compte du site qui
   porte son IBAN, celui que la banque écrit dans le fichier.
2. **Le solde** : un fichier CODA le donne lui-même pour chaque compte —
   laissez le champ vide. Seul le CSV BNP ne le donne pas : au **premier
   import** d'un compte, indiquez alors le solde après ce relevé, qui sert de
   point de départ ; ensuite, il se recalcule depuis les mouvements.
3. Touchez « Importer ».

Si le format n'est pas reconnu, la page le dit et propose alors, seulement
alors, la liste des formats : choisissez-le et déposez le fichier à nouveau.

La page de résultat détaille, compte par compte, les lignes lues, les
nouvelles et celles déjà présentes : réimporter un fichier qui recouvre une
période déjà chargée ne crée **aucun doublon**. Une ligne que la banque a
laissée sans référence n'est pas importée : la page la nomme, avec sa date et
son montant. Si le solde du fichier ne
correspond pas à celui que le site calcule, la page le signale : vérifiez
qu'aucune période ne manque.

## Si quelque chose est écarté ou refusé

La page de résultat nomme chaque IBAN mis de côté et chaque refus ; le sujet
d'aide consacré aux lignes écartées et aux refus explique chacun.

## Après l'import

Les règles de catégorisation passent automatiquement sur les nouvelles
lignes, et les justificatifs en attente sont confrontés aux nouveaux
mouvements, y compris ceux de « Compte inconnu », rangés sur le compte
du mouvement trouvé. Les virements qui portent la communication structurée d'une
créance lui sont rattachés : un crédit comme paiement, un débit comme
remboursement de son trop-perçu, jamais au-delà. Seul un mouvement daté de
bien avant la créance n'est pas rattaché tout seul : un paiement attend alors
dans « Paiements à traiter », un débit reste un mouvement ordinaire. Il ne reste qu'à traiter ce que le tableau de bord signale
encore « À catégoriser ».

Si l'une de ces étapes échoue, la page de résultat le signale : les
mouvements sont bien importés, ne réimportez pas le fichier. L'avertissement
dit quand l'étape est reprise.

## Retrouver un import passé

« Historique des imports », lié depuis l'écran d'import, liste les relevés
déjà importés sur un compte, du plus récent au plus ancien : la date, le
format, le fichier et le nombre de lignes nouvelles et déjà présentes.
Choisissez le compte en haut de la page ; seuls ceux auxquels vous avez accès
y figurent.
