---
id: courrier-sortant-acheminement
title: Les exceptions d'acheminement par destinataire
summary: Pour une famille de messagerie (Microsoft, Google…) ou un domaine précis, faites essayer d'abord un autre de vos relais, voie par voie. L'ordre change, jamais ce qui est autorisé.
category: Configuration
role_min: superadmin
discovery: off
question: Comment faire passer les adresses Hotmail par un autre relais ?
question: Pourquoi une exception d'acheminement est-elle marquée ⚠ ?
question: Comment savoir par quel relais partira un e-mail ?
question: Une exception d'acheminement peut-elle bloquer les liens de connexion ?
paths: /config/courrier-sortant/acheminement
related: courrier-sortant, courrier-sortant-routage, courrier-sortant-pannes
---

Certains fournisseurs de messagerie acceptent mieux vos messages par un
relais que par un autre. Une **exception** fait passer ces destinataires
par le relais de votre choix, sans toucher aux autres.

## Une famille ou un domaine exact

Dans « Acheminement », « Ajouter une exception » vise soit **une
famille** — Microsoft, Google, Apple, Yahoo ou Proton —, soit **un
domaine exact**, la partie après « @ », sans sous-domaine. Une famille
couvre ses domaines publics (hotmail.com, live.be, gmail.com…) dès le
premier message, puis les domaines personnels hébergés chez elle une
fois que le site a lu leurs enregistrements MX. Si un domaine accentué
est refusé, saisissez sa forme `xn--`.

Pour chaque voie, gardez « Ordre habituel » ou choisissez le relais à
essayer d'abord. Dans le tableau « Ordre des relais », chaque case montre
l'ordre complet, en gras là où l'exception le change.

La première ligne qui correspond décide : domaines exacts, puis
familles, puis propositions des boîtes témoins (voie « Masse »
seulement), puis « Tous les autres ». Une voie laissée sur « Ordre habituel » suit l'ordre par
défaut, sans consulter la famille ni les témoins : un domaine hébergé
chez Microsoft peut ainsi échapper à la règle Microsoft.

## Prioritaire, jamais exclusif

Une exception ne fait que changer l'ordre : si le relais choisi refuse,
les suivants prennent le relais. Elle ne réactive jamais un relais
désactivé dans la voie, à quota épuisé ou mis de côté par le
coupe-circuit — ces raisons-là priment toujours.

Un relais désactivé, supprimé ou sans serveur SMTP laisse l'exception en place, marquée ⚠
dans le tableau et signalée sur le « Tableau de bord ». Elle est ignorée
jusqu'au retour du relais ; un relais supprimé ou retiré de la voie est
toutefois oublié au prochain enregistrement de l'exception.

## Les trois voies, liens de connexion compris

Une exception vaut aussi pour les liens de connexion, la réinitialisation
du mot de passe et les confirmations d'adresse. Pour chacun de ces
messages accepté par un relais, le journal note, sans l'adresse, le
relais et la règle suivis, sauf panne du journal.

Sur la voie « Masse », dès qu'une règle désigne un autre relais que le
premier, les publipostages prennent la cadence la plus prudente de tous
ces relais — même ceux qu'aucun de leurs destinataires ne concerne.

Un message adressé à plusieurs destinataires directs suit l'ordre
habituel, et la « Sonde » part toujours par le relais choisi sur sa
page. Un message mis en attente suit l'exception en vigueur au moment
où il repart, pas celle du jour où il a été écrit.

## Tester une adresse

Sous le tableau, saisissez une adresse ou un domaine : la page dit, pour
chaque voie, quelle règle s'applique, comment la famille a été reconnue
et dans quel ordre les relais seraient essayés maintenant. Rien n'est
envoyé ni enregistré.

> Un relais qui accepte un message ne garantit pas qu'il arrive en boîte
> de réception. Les boîtes témoins sont là pour le vérifier.
