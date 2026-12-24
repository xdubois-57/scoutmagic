---
id: mise-a-jour-refusee
title: Une mise à jour refusée
summary: Pourquoi le site refuse d'installer une archive, et quoi faire.
category: Configuration
role_min: superadmin
discovery: off
question: Pourquoi la mise à jour a-t-elle été refusée ?
question: Que faire quand une mise à jour est refusée ?
paths: /config/maintenance/mise-a-jour
related: mises-a-jour, journal
---

Avant même la sauvegarde de sécurité, le site compare l'archive
téléchargée à l'empreinte que GitHub publie pour cette version. Il
vérifie aussi que l'archive porte bien le numéro de la version annoncée.
Dès que la version installée a une liste de ses fichiers, il refuse
enfin une archive sans liste lisible.

Si l'une de ces vérifications échoue, aucun fichier du site n'est
remplacé : l'archive a peut-être été remplacée en chemin ou chez GitHub. Un point
d'attention le signale sur le tableau de bord jusqu'à la prochaine
installation réussie, et le journal des événements en garde le détail.

## Que faire

Relancez « Vérifier maintenant » un peu plus tard, puis l'installation.
Si le refus se répète pour la même version, n'insistez pas : signalez-le
au mainteneur du site, avec la date du refus indiquée par le journal.
