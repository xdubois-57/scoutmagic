---
id: pare-feu-second-avis
title: Second avis du pare-feu
summary: Demander à CrowdSec, ReportedIP ou AbuseIPDB si une adresse suspecte est déjà connue.
category: Configuration
role_min: superadmin
question: Comment obtenir l'accès à la liste CrowdSec ?
question: Où trouver une clé ReportedIP ou AbuseIPDB ?
question: Quelles données le pare-feu envoie-t-il à un service extérieur ?
question: Pourquoi une adresse est-elle bloquée dès sa première requête ?
paths: /config/maintenance/pare-feu
related: pare-feu, journal
---

Le second avis est facultatif et ne sert que pour une requête **déjà
suspecte**. Si l'adresse est connue pour des attaques, elle est bloquée
24 heures dès cette première requête, ou 7 jours si son score est de 100.
Sinon, ou si personne ne répond, le pare-feu suit ses paliers habituels.

Il confirme aussi les **honeypots** remplis, ces champs cachés des
formulaires qu'un robot complète. Sans second avis, le formulaire est
refusé, et c'est tout.

## La liste CrowdSec

Elle est téléchargée chaque nuit et lue sur place : aucune adresse de
visiteur n'est envoyée.

1. Créez un compte gratuit sur la console CrowdSec.
2. Ajoutez une intégration de pare-feu de type « Raw IP List » et
   abonnez-la à une liste gratuite.
3. Copiez tout de suite les trois valeurs affichées : elles n'y sont
   montrées qu'une fois.

« Tester l'accès » télécharge la liste. Un compte gratuit n'y a droit
qu'une fois par 24 heures : « déjà téléchargée » n'est donc pas une panne.

## Le service de réputation

Il est interrogé si l'adresse n'est pas dans la liste. Choisissez-en un,
créez un compte gratuit sur son site, puis une clé API. Chacun autorise
1 000 consultations par jour ; le site s'arrête avant de dépasser.

- **ReportedIP**, en Allemagne : le test de la clé est gratuit.
- **AbuseIPDB**, aux États-Unis : chaque test compte pour une
  consultation, faite sur une adresse qui n'est à personne.

Le service reçoit l'adresse IP suspecte, et rien d'autre : ni la page
demandée, ni un contenu, ni un compte. Votre page de protection des
données le mentionne dès qu'une clé est enregistrée. **En mode
Observation aussi**, il est interrogé ; en mode Désactivé, jamais.

Le **score** va de 0 à 100. À 75, le réglage de départ, seules les
adresses souvent signalées sont bloquées d'emblée. Plus bas, vous
risquez de bloquer des personnes.

## Une personne bloquée à tort

Une adresse peut avoir changé de mains, ou être partagée. **Lever le
blocage ne suffit pas** si elle est toujours connue : sa prochaine
requête suspecte la bloque de nouveau. Ajoutez-la à **Jamais freinées**.

> L'accès et la clé restent chiffrés et ne sont plus jamais affichés.
> Pour en changer, retirez-les, puis enregistrez les nouveaux.
