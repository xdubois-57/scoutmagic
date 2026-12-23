---
id: sos-staff-numero-par-defaut
title: Le numéro par défaut et les GSM du Staff d'U
summary: Les jours sans garde, le numéro SOS sonne chez la personne choisie tant qu'elle est au Staff d'U avec un GSM valide. Sinon, le site passe seul à un autre membre au GSM valide, s'il en reste, et le signale.
category: Espace chefs d'U
role_min: admin
question: Téléphone d'urgence : et si le numéro par défaut quitte le Staff d'U ?
question: Pourquoi le numéro par défaut choisi n'est-il plus utilisé ?
question: Que faire si le numéro SOS n'a aucun destinataire ?
question: Pourquoi un membre du Staff d'U n'est-il pas proposé comme numéro par défaut ?
paths: /admin/sos/reglages
related: sos-staff-reglages, sos-staff-redirection, points-attention-modules
---

## Quand la personne choisie quitte le Staff d'U

Le numéro par défaut que vous avez choisi n'est utilisé que tant que la
personne fait partie du Staff d'U de l'année, avec un GSM valide. Si elle
change de fonction, quitte l'unité ou si son GSM n'est plus utilisable,
le site revient au choix automatique : le ou la responsable du Staff d'U
s'il ou elle a un GSM valide, sinon le premier membre du Staff d'U qui en
a un. Il n'attend pas l'échec d'une bascule pour le faire.

Un avertissement dans l'onglet **Réglages** et un point d'attention
disent qui avait été choisi et vers qui la redirection est désormais
prévue les jours sans garde. Pour les faire disparaître, enregistrez le
membre affiché (le bouton reste actif) ou choisissez-en un autre.

## Le numéro SOS n'a aucun destinataire

Si plus aucun membre du Staff d'U n'a de GSM valide, il n'y a plus de
numéro par défaut, et une garde ne peut être assurée par personne : la
ligne reste où elle est, et les appels peuvent rester sans réponse. Un
point d'attention **urgent** reste affiché tant que cela dure, et les
chefs d'unité reçoivent une alerte, une seule fois. Corrigez au moins un
GSM dans Desk, puis réimportez : le point disparaît aussitôt, et la
redirection suit au contrôle suivant.

## Le format des GSM dans Desk

Le site lit le GSM tel qu'il est saisi dans Desk : « 0470 12 34 56 »,
« 0470/12.34.56 », « +32 470 12 34 56 » ou « 0032470123456 » désignent le
même numéro, et le site l'envoie toujours sous la même forme à
l'opérateur. Un numéro sans indicatif, sans le 0 initial ou avec un
chiffre en trop ou en moins n'est pas un numéro valide. La personne
reste dans le planning, avec ses gardes, mais le numéro SOS ne peut pas
lui être redirigé : pendant sa garde, la redirection prévue est **le numéro par
défaut** (sans numéro par défaut, la ligne reste où elle est), et elle ne peut pas être ce numéro par défaut. Un avertissement
la nomme dans les onglets **Planning** et **Réglages**, et un point
d'attention urgent reste affiché tant que son GSM n'est pas corrigé ; les
chefs d'unité reçoivent un e-mail, une seule fois. Corrigez le GSM dans
Desk, puis réimportez : au contrôle suivant, la redirection suit la
personne.
