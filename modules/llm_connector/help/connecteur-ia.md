---
id: connecteur-ia
title: Activer l'intelligence artificielle
summary: Avec la clé d'un fournisseur d'IA, le site peut lire un reçu, suggérer une catégorie comptable ou résumer une rétrospective. Le fournisseur facture directement l'unité.
category: Configuration
role_min: superadmin
discovery: 1
question: Comment brancher une intelligence artificielle sur le site ?
question: Combien coûte l'IA branchée sur le site ?
question: Que fait le site avec l'IA une fois branchée ?
paths: /config/llm
related: config-rgpd, recus, retrospectives
---

Le connecteur IA aide à lire un reçu, suggérer une catégorie comptable ou
résumer une rétrospective. Ces suggestions attendent votre validation.
Pour les locations, l’IA peut aussi classer directement un e-mail dans une
réservation ; « Détacher » permet au gestionnaire de corriger ce classement.
Sans modèle disponible, la saisie manuelle reste utilisable.

## Choisir un fournisseur

La page indique où se trouvent les serveurs de chaque fournisseur et ses
liens de confidentialité. Lisez-les : les textes et images envoyés quittent
le serveur de l’unité.

> Le fournisseur devient un sous-traitant au sens du RGPD. Après activation,
> vérifiez la page Protection des données du site ; son mode « Généré par
> IA » sait tenir compte du fournisseur choisi.

## Activer

Obtenez une **clé API** avec le pas-à-pas affiché, collez-la, puis cliquez
sur « **Enregistrer et activer** ». Changer la sélection seul ne l’active
pas. La clé est conservée chiffrée et jamais réaffichée ; laissez le champ
vide lors d’une modification pour garder l’actuelle.

L’enregistrement découvre les modèles et attribue automatiquement les rôles
économique, performant et OCR. Il retire les anciennes affectations
incompatibles, comme le rafraîchissement hebdomadaire.

## Si un modèle manque

Un modèle texte peut analyser un PDF contenant du texte sans savoir lire
une photo. Sans modèle image vérifié, la ligne OCR reste vide : les photos
et PDF scannés ne reçoivent pas de suggestions. Vous pouvez compléter le
reçu manuellement.

Sans modèle de conversation compatible, le test explique l’indisponibilité.
Le journal indique les exclusions. Chez Scaleway, les modèles inconnus
restent exclus jusqu’à vérification de leur documentation ; la lecture
d’images est ensuite testée avec une image synthétique, sans donnée de
l’unité.

## Les coûts

Le fournisseur facture directement l’unité. Pour qu’un emballement ne vide
pas le compte, le site compte chaque appel et s’arrête au **plafond
journalier** (1 000 appels par défaut, remis à zéro à minuit). La carte
« Budget IA » de la page de configuration montre la consommation du jour ;
le plafond s’y modifie et s’enregistre tout seul.

Une fois atteint, les fonctions IA sont indisponibles jusqu’au lendemain et
un point d’attention vous prévient ; le reste du site fonctionne. Un courrier
dont la lecture est refusée est relu le lendemain. Le plafond compte les
appels, pas les euros : surveillez aussi le tableau de bord du fournisseur.

Chez Scaleway, la vérification peut ajouter trois petits appels de test au
maximum par découverte, arrêtés au premier succès. Une réussite est
réutilisée sept jours. Le renouvellement hebdomadaire est anticipé d’une
heure pour laisser une marge au planificateur. Après une mise à jour,
la première vérification est automatique. En cas d’échec, une reprise est
planifiée après quinze minutes, puis une heure, six heures et enfin une
fois par jour jusqu’au rétablissement. Un résultat indéterminé sans preuve
positive est réutilisé pendant une heure. Ces reprises peuvent aussi être
facturées, toujours avec au plus trois sondes par découverte.
