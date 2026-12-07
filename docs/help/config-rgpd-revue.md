---
id: config-rgpd-revue
title: La revue annuelle du registre et de la politique RGPD
summary: Revoir chaque année le registre des traitements et la politique de protection des données, et ce que le site signale quand le registre change.
category: Configuration
role_min: superadmin
discovery: off
question: Comment confirmer la revue annuelle du registre et de la politique RGPD ?
question: Pourquoi revoir la politique RGPD après un changement du registre ?
question: Comment changer le mois de la revue RGPD ?
paths: /config/rgpd/revue
related: config-rgpd-registre, config-rgpd, points-attention, reglages
---

Le registre des traitements et la politique de protection des données ne
restent justes que si quelqu'un les relit. Configuration › RGPD › Revue
garde la trace de cette relecture. La page est réservée aux
superadministrateurs.

## Une fois par an

Chaque année, à partir du mois réglé (janvier par défaut), le point d'attention « Revoir le
registre et la politique RGPD » apparaît. Relisez alors le registre et la
politique : les traitements sont-ils toujours ceux de l'unité, les
destinataires et les durées toujours exacts ? Corrigez ce qui doit l'être,
puis revenez sur la page Revue, cochez « Le registre des activités de
traitement et la politique RGPD ont été revus et, si nécessaire, mis à
jour. » et cliquez sur « Confirmer la revue ».

La page affiche ensuite la date de la dernière revue et qui l'a confirmée,
et le point d'attention disparaît jusqu'au début du prochain cycle de
revue. Il reste affiché tant que la revue du cycle en cours n'est pas
confirmée.

Quelques points juridiques propres à votre unité restent à confirmer,
par exemple auprès de la fédération : son statut, la base légale des
photos, la durée de conservation après un départ. La documentation vers
laquelle renvoie la notice les liste ; la revue est le bon moment pour
voir s'ils ont été tranchés.

Le mois se change dans Paramètres, au réglage « Mois de la revue RGPD
annuelle » (1 pour janvier, 12 pour décembre).

## Quand le registre change

La politique publiée ne reprend pas ce que l'unité écrit au registre.
Quand un ajout ou une modification du registre touche une finalité, des
données, des destinataires, un transfert hors de l'Espace économique
européen, une durée de conservation ou une base légale — ou qu'un
traitement de l'unité est supprimé —, le site affiche « Le registre a
changé : la politique RGPD est peut-être à revoir ». Le point dit ce qui
a changé ; la page Revue liste les traitements concernés.

Vérifiez si la politique doit le dire, modifiez-la au besoin dans
Politique, puis confirmez la revue : la liste des changements est alors
remise à zéro. Une simple remarque, un nom ou une mesure de sécurité ne
déclenche rien.

Si le registre change pendant que vous relisez, la confirmation est
refusée : relisez les changements affichés, puis confirmez à nouveau.

> Le site ne modifie ni ne publie jamais la politique lui-même, et
> n'envoie aucun e-mail : il vous prévient, vous décidez.
