---
id: camps-carte
title: La carte des lieux de camp
summary: La page Camps place chaque terrain sur une carte. Le point vient de l'adresse, ou de l'épingle placée à la main — et celle-là, le site ne la déplace plus de lui-même.
category: Espace animateurs
role_min: chief
discovery: 3
question: Où voir nos lieux de camp sur une carte ?
question: Pourquoi un terrain n'apparaît-il pas sur la carte ?
paths: /chefs/camps/lieux/*
related: camps, config-camps
---

La carte montre **les lieux**, pas les séjours : un terrain où l'unité est
allée quatre fois est une seule épingle. Touchez-en une, puis « Ouvrir la fiche ».

Elle est **dépliée par défaut**, et se charge donc avec la page. Cela a un
coût qu'il faut connaître : afficher une carte télécharge son fond depuis
les serveurs d'OpenStreetMap, qui reçoivent alors votre adresse IP.

Le bouton « Carte » la replie, et **votre choix est retenu** d'une visite à
l'autre : repliée, elle ne contacte plus rien tant que vous ne la rouvrez
pas. Ce souvenir est rangé dans le stockage local de votre navigateur, et
n'y est écrit que si vous avez accepté les cookies fonctionnels — sinon
rien n'est retenu et la carte est dépliée à chaque visite.

## D'où viennent les coordonnées

**Automatiquement**, à partir de l'adresse du lieu. Le site interroge
Nominatim (OpenStreetMap) en tâche de fond, **un lieu à la fois** — le
service impose une requête par seconde maximum. Sans
véritable cron, cela peut prendre du temps ; les coordonnées sont un
confort.

C'est l'adresse d'un terrain qui est envoyée, jamais celle d'une personne ;
le géocodage automatique se coupe dans la configuration du module.

Les formulaires « Modifier le lieu » et « Nouveau camp » (pour **un
nouveau lieu**) cherchent aussi l'adresse dès que vous quittez un de ses
champs. Leur carte est **toujours affichée**, même avant l'adresse, avec
les champs **Latitude** et **Longitude** en dessous ; une étiquette dit si
le point est « Trouvé depuis l'adresse » (souvent approximatif) ou « Placé
à la main ». « Aucun point défini » n'est pas une erreur : le lieu
s'enregistre quand même. Cette carte aussi télécharge son fond depuis
OpenStreetMap.

**À la main**, sur cette même carte : touchez-la pour placer l'épingle,
faites-la glisser, ou tapez les coordonnées. C'est souvent le seul moyen
pour un pré sans adresse utilisable — et le plus fiable.

## La règle qui compte

**Dès que quelqu'un saisit ou corrige les coordonnées à la main, le
géocodage automatique ne touche plus ce lieu**, même si son adresse
change. Qui a déplacé l'épingle sur le bon pré sait ce
qu'un annuaire d'adresses ignore : le passage automatique suivant ne la
remettra pas sur la place du village.

Seul le bouton **« Réinitialiser »**, sous la carte, rend le point à
l'adresse actuelle ; si elle n'est pas reconnue, le point est vidé et le
géocodage automatique le retrouvera peut-être plus tard. Vider les deux
champs revient au même. Cela compte à l'enregistrement, et l'historique du
lieu le note.

Un lieu sans coordonnées n'apparaît pas sur la carte ; leur nombre est
indiqué sous celle-ci.

## Adresse non reconnue, ou service indisponible

Le journal des évènements distingue les deux. **Adresse non reconnue** :
Nominatim ne connaît pas l'adresse, le lieu n'est plus réessayé ; placez le
point à la main. **Service indisponible** (« Géocodage des lieux
interrompu ») : Nominatim n'a pas répondu ou a refusé ; aucun lieu n'est
marqué, et le site réessaie seul une demi-heure plus tard.
