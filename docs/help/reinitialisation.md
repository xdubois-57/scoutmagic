---
id: reinitialisation
title: Réinitialiser le site
summary: La zone de danger : paramètres par défaut et remise à zéro complète.
category: Configuration
role_min: superadmin
discovery: off
question: Comment remettre les paramètres par défaut ?
question: Comment remettre le site complètement à zéro ?
paths: /config/maintenance/reinitialisation
related: sauvegardes, restaurer, mises-a-jour
---

Le bloc rouge « Réinitialisation » regroupe les deux actions les plus
lourdes du site. Chacune exige de
taper un mot de confirmation exact, vérifié par le site. Ces
actions demandent le rôle d'administrateur du site.

## Paramètres par défaut

Remet tous les réglages (généraux et modules) à leurs valeurs
d'origine. Les comptes, les membres, les contenus et les fichiers ne
sont pas touchés, ni la trace de la dernière revue RGPD. Confirmation : tapez REINITIALISER. Une nouvelle connexion
sera demandée.

Restaurer une sauvegarde n'est pas réinitialiser : cela se fait dans
« Sauvegardes récentes », et le sujet « Restaurer une sauvegarde »
l'explique.

## Réinitialisation complète

Efface définitivement toutes les données : le prochain visiteur
retrouvera l'assistant d'installation, comme sur un site neuf. Il faut
cocher la case de compréhension, taper EFFACER, puis confirmer encore
une fois.

Toutes les anciennes connexions sont invalidées : après la nouvelle installation, chaque personne doit se reconnecter.

Juste avant, le site prend une copie de sécurité : une sauvegarde
portable, laissée sur le serveur dans `storage/maintenance/`, à
récupérer puis à supprimer par FTP : elle contient les clés du site. Son mot de passe est effacé avec tout le reste :
affichez-le, notez-le, puis cochez « J'ai noté le mot de passe ». C'est
la phrase de passe que l'assistant d'installation demande pour la
restaurer. Si la copie ne peut pas être créée ou relue, rien n'est
effacé.

Si l'hébergement ne sait pas chiffrer les archives, aucune copie n'est
prise : la page le dit, et une case de plus demande de l'accepter.

Les dossiers déclarés comme **emplacements de stockage** ne sont pas
effacés : leur contenu n'est repris dans aucune archive, il serait donc
perdu sans retour. Le site cesse simplement de les connaître ;
supprimez-les vous-même si vous vouliez repartir d'un disque vide.

> Cette action est irréversible. Les clés du site sont effacées : seule
> une **sauvegarde portable** permet de revenir en arrière, une
> sauvegarde complète ne suffit plus. La copie automatique disparaît
> avec le serveur si l'hébergement est résilié : téléchargez-en une
> **avant**.

## En pratique

Ces actions servent rarement : une remise à zéro avant de céder
l'hébergement, ou pour repartir proprement après des essais. Dans le doute, commencez
toujours par télécharger une sauvegarde portable.
