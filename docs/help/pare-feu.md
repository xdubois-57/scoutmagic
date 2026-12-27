---
id: pare-feu
title: Pare-feu
summary: Repérer les robots qui sondent le site, les freiner, et lever un blocage posé à tort.
category: Configuration
role_min: superadmin
question: Quand passer le pare-feu en mode actif ?
question: Comment débloquer une personne que le pare-feu a freinée ?
question: Comment ne jamais freiner l'adresse du local scout ?
question: Que faire si ma propre connexion est suspendue ?
paths: /config/maintenance/pare-feu
related: pare-feu-second-avis, sante-hebergement, journal, installation-serveur
---

Des robots visitent tous les sites du web pour y chercher une page
WordPress, un fichier de mots de passe ou une sauvegarde oubliée. Le
pare-feu les reconnaît et freine leurs visites. Il n'examine jamais une
personne connectée.

## Les trois modes

- **Désactivé** : aucune requête n'est examinée. Les autres protections
  du site restent en place.
- **Observation**, le réglage de départ : le pare-feu compte ce qu'il
  aurait bloqué, sans rien bloquer.
- **Actif** : une source repérée doit passer une courte vérification
  automatique. Si elle insiste, elle est bloquée 1 heure, puis 24 heures,
  puis 7 jours.

## Passer en mode actif

Restez en observation deux à quatre semaines, puis regardez les
« 7 derniers jours ». Si la page indique qu'une source a aussi servi à
une connexion au site, il s'agit sans doute d'une personne : cherchez
pourquoi elle a été repérée, au journal, avant d'aller plus loin. Sinon,
choisissez **Actif** et enregistrez. Tout le monde repart alors de zéro.

## Les chiffres et le journal

Les « 7 derniers jours » comptent chaque requête repérée, et « Détail par
jour » les répartit. Le journal ne garde qu'une ligne par source freinée
(ou qui l'aurait été) et par heure : « Voir dans le journal » en montre
donc moins, parfois aucune.

## Lever un blocage

« Sources freinées en ce moment » donne l'adresse, la raison, le palier
et l'échéance. Le bouton au cadenas ouvert lève le blocage et efface les
récidives. Une personne bloquée peut trouver son adresse IP en la
demandant à un moteur de recherche. En IPv6, une source est un bloc /64,
c'est-à-dire toute une connexion.

Une source connue du second avis sera bloquée à sa prochaine requête
suspecte : pour elle, « Jamais freinées » est le bon moyen.

« plus au journal » signale une source dont l'adresse a été effacée du
journal avec le temps ; elle peut quand même être débloquée.

## Si votre propre connexion est suspendue

La page de connexion est freinée comme les autres. Une session déjà
ouverte ne l'est jamais : si vous êtes connecté, levez le blocage.
Sinon, connectez-vous depuis un autre réseau, comme les données mobiles
de votre téléphone.

## Ne jamais freiner une adresse

Ajoutez-la à **Jamais freinées**, avec une note pour vous en souvenir :
le local de l'unité, par exemple. Vous pouvez écrire une adresse
(192.0.2.15) ou un bloc (192.0.2.0/24, 2001:db8::/48). L'adresse d'une
connexion privée change de temps en temps : relisez la liste une fois
par an.

## Ce que le pare-feu ne fait pas

Il ne voit que les requêtes qui arrivent jusqu'au site. Contre un flot
massif de visites, activez en plus la protection de votre hébergeur, ou
placez un service spécialisé devant le site.

> Si vous placez un tel service devant le site, vérifiez d'abord avec
> votre hébergeur que le site reçoit toujours l'adresse réelle des
> visiteurs. Sinon, le pare-feu freinerait le service, donc tout le
> monde : restez en observation jusque-là.
