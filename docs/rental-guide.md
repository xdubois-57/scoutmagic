# Locations — guide du Staff d'U

Ce document s'adresse aux personnes qui gèrent la location des biens de
l'unité : un local, un terrain, des tentes, une remorque, du matériel. Il
décrit **ce que le module fait et ce qu'il ne fait pas**, dans l'ordre où
vous allez le rencontrer.

Il ne remplace pas les pages elles-mêmes : chacune explique ce qu'elle
attend. Il répond aux questions qu'on se pose avant de commencer.

## 1. Deux espaces, jamais mélangés

- **L'espace public** (`/locations`) : ce que voit quelqu'un d'extérieur à
  l'unité. Une page par bien, un calendrier de disponibilité, une
  estimation de prix, un formulaire de demande. Personne n'a besoin d'un
  compte.
- **L'espace de gestion** (`Espace membres > L'unité > Gérer mes locations`) : les
  réservations, l'argent, les documents, le séjour — et les réglages du
  bien lui-même : règles de réservation, tarif, acompte et caution.
  Réservé aux gestionnaires du bien.
- **La page du parc** (`Espace chefs d'U > Locations`) : quels biens
  existent et qui les gère. Rien d'autre.

Il n'y a **qu'une seule autorité** dans ce module : « gestionnaire de ce
bien ». Le Staff d'U l'est de tous les biens, par sa fonction, sans avoir à
se désigner nulle part — il règle donc le tarif d'un bien au même endroit
que n'importe quel gestionnaire, pas sur un écran réservé aux chefs. Le
superadministrateur du site a exactement les mêmes droits, sur tous les
biens, sans être rattaché au Staff d'U ni désigné gestionnaire ; ce qu'il
fait est inscrit dans l'historique sous son compte. Le rôle `admin` seul
n'ouvre rien de plus.

Un visiteur n'atteint jamais le second, et le premier n'affiche jamais rien
qui concerne une personne : le calendrier public dit *loué* ou
*indisponible*, jamais **par qui**.

## 2. Créer un bien

`Espace chefs d'U > Biens à louer > Ajouter un bien` — le bouton en haut de
la liste des biens, qui ouvre une page de création. Le bien créé, on arrive
sur sa propre page (`/admin/locations/{id}`) : général, gestionnaires,
compte des paiements, cycle de vie.

Trois choses à décider tout de suite, parce qu'elles changent tout le
reste :

1. **Nuits ou jours pleins.** Un local se loue à la nuit : le jour du
   départ redevient libre pour l'arrivée suivante. Une remorque se loue en
   jours pleins : le jour du retour est encore occupé. Ce réglage décide à
   la fois le calendrier, le prix et la disponibilité. Il se choisit dès la
   création (« Mode de location » — une suggestion suit le type de bien) et
   reste modifiable ensuite dans les réglages du bien.
2. **La quantité.** Un local, c'est un. Huit tentes, c'est huit — et le
   public verra combien il en reste.
3. **Public ou non.** Un bien non public existe, se gère, se réserve à la
   main, mais aucun visiteur ne le voit. C'est le réglage par défaut : un
   bien n'apparaît en ligne que quand vous le décidez.

Le reste (capacité, heures d'arrivée et de départ, téléphone d'urgence) se
règle ensuite et se modifie à tout moment. Les **règles de réservation**, le
**tarif** et l'**acompte** ne se règlent pas ici : ils appartiennent au bien
et se modifient depuis son espace de gestion, onglet « Réglages ».

## 3. Désigner les gestionnaires

**Un gestionnaire n'est pas forcément un chef.** C'est souvent
l'intendant, un parent, un ancien. Vous les désignez bien par bien : ils ne
voient que leurs biens, et rien des autres. Sur leurs biens, en revanche,
ils font **tout** : les demandes, l'argent, les documents, le séjour, et les
réglages du bien.

Vous les cherchez par leur nom, leur prénom ou leur totem. Seuls les membres
d'au moins **16 ans** sont proposés — un gestionnaire accède aux coordonnées
des locataires, à l'argent et aux contrats. Cet âge est réglable
(`Paramètres > Âge minimum d'un gestionnaire de bien`).

Le Staff d'U voit tous les biens, sans avoir à se désigner nulle part ; le
superadministrateur du site aussi.

Un gestionnaire qui disparaît d'un import Desk est **suspendu, pas
supprimé** : son accès s'arrête, son attribution reste, et elle se réactive
d'elle-même s'il réapparaît. Il apparaît barré d'un « Désactivé » dans la
liste ; le décocher, lui, le retire définitivement.

Vous pouvez aussi marquer certains d'entre eux comme **contact du
locataire** : ce sont eux dont le nom, l'adresse e-mail et le téléphone
apparaissent sur la page de suivi et dans l'agenda du locataire — avec le
numéro d'urgence du bien —, **seulement une fois la réservation
confirmée**, et jusqu'à trente jours après le départ. Les mêmes contacts
— leur nom et leur téléphone — figurent aussi dans l'e-mail
« Informations pratiques », qui part une semaine avant le séjour, sous
« Vos contacts sur place » ; un gestionnaire que vous n'avez pas marqué n'y
figure pas. N'importe qui peut remplir le formulaire public et recevoir une
page de suivi : une simple demande, refusée ou expirée ne montre aucun
contact, et la page invite à écrire depuis « Messages ».

La page de suivi est répartie en quatre pages, que le même lien ouvre :
**Tableau de bord** (où en est la demande, le contrat, le paiement),
**Messages** (l'échange avec l'unité), **Informations** (le séjour, le prix,
l'agenda, les incidents et dégâts) et **Coordonnées** (la facturation, le
responsable sur place, les contacts de l'unité). Le tableau de bord signale
des coordonnées à compléter ou un dégât constaté.

## 4. Le prix

Le moteur tarifaire couvre ce qu'une unité facture réellement : au
participant et par nuit, à la nuit, au séjour, à l'unité louée. Vous y
ajoutez des frais fixes (nettoyage, chauffage) et des taxes (taxe de
séjour), un **minimum facturable** en nombre de participants, et des tarifs
différents par catégorie de locataire (mouvement de jeunesse, école,
particulier…).

Trois montants ne se confondent jamais :

- **l'estimation** montrée au visiteur au moment de sa demande, figée pour
  toujours — c'est la preuve de ce qu'on lui a annoncé ;
- **le prix convenu**, que vous négociez ensuite ;
- **ce qui a été reçu**, qui vient du module Finances.

Modifier votre tarif ne change **aucune** réservation existante.

**Aucune TVA n'est calculée.** Les prix sont ce que le locataire paie. Une
mention d'exonération configurable par bien apparaît sur la facture.

Tout cela se règle depuis le bien lui-même : `Gérer mes locations > le bien >
Réglages`. Le simulateur qui s'y trouve passe par exactement le même moteur
que la page publique et que le contrat : ce que vous y voyez est ce que le
visiteur verra.

**Tant qu'aucun tarif n'est défini** — ni tarif par défaut, ni case de
grille — la page publique affiche « Tarif sur demande » à la place d'une
estimation, et la vue d'ensemble du bien comme la page du Staff d'U vous le
signalent. Le champ « Tarif par défaut » suffit pour commencer.

**Pour fermer les demandes quelques semaines** — travaux, absence — posez un
blocage de dates sur la période depuis la page « Disponibilité » du bien : les dates
cessent d'être proposées au public. Il n'existe pas d'interrupteur séparé.

## 5. Une demande arrive

Le visiteur reçoit un accusé de réception avec **un lien personnel**. Ce
lien est sa seule façon de revenir sur sa demande : il n'a pas de compte.
Il ne part que par e-mail, à l'adresse saisie : après l'envoi, le site
affiche une page de confirmation avec la référence, sans le lien, parce que
la page de suivi montre les e-mails échangés avec cette adresse et que
n'importe qui peut saisir celle d'un autre. Seul un visiteur connecté avec
cette même adresse arrive directement sur sa page de suivi. Si l'accusé n'a
pas pu partir, la page le dit et annonce que vous renverrez le lien : l'envoi
en échec se relance depuis « Messages », sur la réservation.
Il est stocké chiffré et n'est affiché nulle part : ni sur la fiche de la
réservation, ni dans le journal, ni dans une notification. Si le locataire
le perd — ou l'a transmis à quelqu'un qui ne devait pas le recevoir —
« Régénérer le lien de suivi », sur la fiche de la réservation, en crée un
nouveau et l'envoie au locataire par email. L'ancien cesse de fonctionner
immédiatement.

Si l'accusé n'est pas parti, l'unité le sait : la notification de la
nouvelle demande le dit aux gestionnaires, le journal le note, et chaque
page de la réservation l'affiche, avec un lien vers « Messages », tant
qu'aucun accusé ni nouveau lien n'est parti.

Si le locataire s'est trompé d'adresse, « Corriger l'adresse e-mail du
locataire », sur la même fiche, la remplace. Le nouveau lien part à la
nouvelle adresse, l'ancien cesse de fonctionner, et **rien n'est envoyé à
l'ancienne adresse** : elle était peut-être celle d'un inconnu. Elle ne
rattache plus rien à la réservation, même une réponse à un e-mail que le
site lui avait envoyé ; les messages déjà rattachés avant le changement
restent, à détacher si besoin. Ce remplacement compte dans les cinq liens
par heure. Les documents déjà envoyés restent comptés comme envoyés : le
locataire les retrouve sur sa page de suivi, avec son nouveau lien.

Cet accusé part tout de suite, sans que personne ait lu la demande, vers
l'adresse saisie et au nom de l'unité. Pour une demande envoyée **sans être
connecté**, il ne reprend donc rien de ce que le visiteur a tapé : il
commence par « Bonjour Madame, Monsieur », et donne le bien, les dates, la
référence et le lien. Sinon, n'importe qui pourrait faire envoyer par
l'unité son propre texte à une adresse de son choix. Une demande envoyée
depuis un compte connecté garde le nom. Vos réponses, elles, portent
toujours le nom du locataire : vous les envoyez après avoir lu la demande.

Le nom du demandeur tient en 150 caractères, sur une ligne, sans adresse
web : le formulaire refuse le reste avec une phrase qui le dit.

Les dates sont **bloquées** pendant un délai réglable — 30 jours par
défaut, jamais au-delà du début du séjour —, le temps que vous
répondiez. Ce blocage qui expire **ne refuse rien** : la demande reste en
attente, les dates redeviennent simplement libres pour les autres, et la
page de la réservation vous en avertit. Vous recevez un rappel juste
avant. Une **option**, elle, fait expirer la réservation si elle passe
sans confirmation.

Deux exceptions, pour qu'une seule demande ne puisse pas prendre tout le
calendrier : un séjour de **plus de 30 nuits** ne bloque rien de
lui-même, et une même adresse e-mail, ou un même compte connecté, ne peut
avoir que **deux blocages en cours** à la fois, tous biens confondus (une
étiquette « + » ajoutée à l'adresse, comme `nom+2@…`, ne la change pas).
Un visiteur qui n'est pas connecté est aussi limité **par provenance**
(trois blocages en cours depuis une même connexion, quelle que soit
l'adresse tapée) et **par bien** (trois blocages anonymes en cours sur un
même bien) : au-delà, la demande est enregistrée sans blocage. La
demande est enregistrée et vous parvient comme les autres, et le visiteur
ne voit pas la différence ; c'est à vous de poser une option si elle
mérite les dates. Un blocage automatique de
plus de 14 nuits apparaît dans les points d'attention, tant que la
demande attend votre première réponse.

Chaque bien a aussi, par défaut, une **durée maximum de 30 nuits** et un
**horizon de 548 jours** (18 mois) ; les biens qui n'avaient pas de
limite les reçoivent à la mise à jour. « Illimité » reste possible en
tapant 0 dans les réglages, en connaissance de cause.

Vous recevez aussi une notification à chaque nouvelle demande — dans
l'application, en push et par email, chaque canal se réglant dans vos
préférences. **Elle ne contient aucune donnée du locataire** — le bien,
les dates, la référence et un lien vers la fiche protégée.

Elle va aux **gestionnaires déclarés sur le bien qui ont un compte** sur
le site, comme les rappels — à chacun de leurs comptes : celui de leur
adresse Desk et celui de chaque adresse personnelle confirmée avec
laquelle ils se connectent. Le Staff d'U n'est prévenu que si aucun
d'eux ne peut l'être : la page du bien le signale, et la liste des
gestionnaires dit qui ne peut pas être prévenu, et pourquoi.

## 6. Suivre une réservation

Une réservation tient en plusieurs pages, reliées par les pastilles sous
son titre : **Tableau de bord**, **Messages** (l'échange avec le
locataire, §11), **Modifications**, **Finances** (le prix et les
paiements), **Documents** (contrat, facture, fichiers), **État des
lieux** (les deux états des lieux, les compteurs, les incidents) et
**Facture** (coordonnées de facturation, décompte final, facture). Le
tableau de bord dit où en est la réservation et
propose l'étape qui la fait avancer ; dessous, le parcours, étape par
étape, dit pour chacune si le site la coche tout seul, si elle se fait
sur l'une des pages, si elle attend le locataire ou si elle se passe hors
du site. **Toute étape à faire peut être cochée à la main** en touchant
son rond numéroté — un contrat accepté par e-mail, un acompte payé en
liquide — après une confirmation : ce n'est pas la bonne pratique, mais
la coche compte comme celle du site (étape suivante, « À traiter »,
rappels). La ligne dit qui l'a cochée et quand, l'historique la garde, et
elle se rouvre du même rond. Une étape que le site a vérifiée lui-même ne
se rouvre pas.

On y trouve aussi :

- **États** : reçue, information demandée, proposée, contrat envoyé,
  confirmée, refusée, annulée, expirée, clôturée. « Contrat envoyé » se
  pose tout seul quand le contrat part : c'est votre réponse à la
  demande, et les dates restent bloquées au moins 15 jours pendant la
  signature. On ne confirme qu'au bout de l'accord — contrat, conditions
  acceptées, acompte —, chaque étape faite par le site ou cochée à la
  main. Il n'y a pas d'état « en examen » : une
  demande attend votre décision (« reçue ») ou la réponse du locataire, et
  « Remettre en attente » la ramène à « reçue ».
- **Option** : vous posez une option avec une échéance, pour laisser au
  locataire le temps de décider sans que les dates partent ailleurs.
- **Commentaires internes** : chiffrés, visibles des seuls gestionnaires,
  **jamais** affichés sur la page du locataire.
- **Historique** : ce qui est arrivé à la réservation — qui a changé quoi,
  quand, et de quoi vers quoi. Les valeurs y sont chiffrées comme partout
  ailleurs sur le site.
- **Demandes de modification** : le locataire peut demander d'autres dates
  ou un autre nombre de participants ; rien ne change tant que vous n'avez
  pas décidé.
- **Encoder un séjour passé** est possible — une réservation prise par
  téléphone, saisie après coup —, mais pas un départ antérieur au début de
  l'année scoute précédente. Un séjour déplacé vers un départ déjà passé
  laisse une ligne au journal du site, avec les anciennes et les nouvelles
  dates et son auteur.

## 7. L'argent

Le **compte** sur lequel les virements sont attendus est associé au bien
par un chef d'unité, depuis `Espace chefs d'U > Locations`. C'est le seul
réglage d'argent qui ne soit pas entre vos mains : la liste des comptes
porte les IBAN de l'unité. Tant qu'aucun compte n'est associé, vous ne
pouvez pas activer les paiements, et le message vous dit à qui le demander.

Avec le module Finances actif : une créance est créée à la confirmation,
avec une communication structurée. Acompte et solde ont leurs échéances ;
la **caution fait l'objet d'une créance séparée**, pour qu'elle ne se
confonde jamais avec le prix.

Ce qui a été reçu n'est jamais stocké : c'est recalculé à chaque affichage
depuis les virements de l'extrait de compte. La restitution de la caution
se saisit à la main — ScoutMagic ne rapproche pas les virements sortants.

**Rapprocher un virement arrivé sans communication** (page « Finances » de
la réservation) : le gestionnaire du bien saisit le montant exact reçu et
retrouve le virement parmi ceux du compte qui ne sont rapprochés de rien.
Il ne voit que la date et le montant (la liste peut donc contenir le
virement d'une autre famille de ce même montant) ; le nom du payeur n'apparaît que
s'il correspond à celui qu'il a saisi, et le libellé de la banque n'est
jamais affiché. La recherche est refusée quand la réservation n'attend
plus d'argent, ou pour un montant qui dépasse le restant dû de plus d'un
euro, et limitée à cinquante recherches par heure et par personne (les rapprochements refusés ont leur propre plafond horaire) ; un virement
qui doit tout de même être attribué (l'assurance du locataire qui paie un
dégât) est rapproché, depuis la même fenêtre, par un trésorier ou un
administrateur qui peut aussi gérer ce bien (le Staff d'U le peut toujours),
pour qui ni le restant dû ni le plafond ne comptent. Comme le
gestionnaire d'un bien n'est pas trésorier, **associez de préférence un
bien loué à un compte dédié** : sur le compte de l'unité, qui reçoit aussi
cotisations et subsides, chaque recherche fait passer sous ses yeux des
virements d'autres familles — même si le site n'en montre que la date et
le montant.

Sans le module Finances, le module fonctionne : il ne parle simplement pas
d'argent.

## 8. Contrat et facture

**Un modèle standard est fourni.** Tant que vous n'écrivez rien, le contrat
et la facture sont générés depuis le modèle standard de ScoutMagic pour la
location d'un bien scout en Belgique (inspiré des modèles Atouts Camps) —
un point de départ à relire et à adapter, jamais un avis juridique.
L'éditeur s'ouvre pré-rempli avec ce texte ; dès que vous l'enregistrez
modifié, c'est votre version qui compte, et un bouton « Réinitialiser au
modèle standard » permet d'y revenir.

Trois niveaux, chacun figé quand le suivant naît :

1. **le gabarit du bien**, que vous écrivez une fois ;
2. **le contrat de la réservation**, copie du gabarit prise à la première
   génération — modifier le gabarit ensuite ne touche aucune réservation
   existante ;
3. **le PDF**, regénérable autant de fois que nécessaire.

**Une regénération n'écrase jamais** : la v2 s'ajoute à côté de la v1, qui
est peut-être déjà signée.

Des mots-clés (`{{ bien }}`, `{{ date_arrivee }}`, `{{ prix_total }}`…)
sont remplacés à la génération. La liste est affichée à côté de l'éditeur,
et un mot-clé inconnu vous est signalé **à l'édition**, jamais rendu tel
quel dans un contrat signé.

**Le locataire ne télécharge rien depuis le site.** « Destiné au
locataire » veut dire *à lui envoyer par email*. En cas d'email perdu, vous
le renvoyez.

### La copie signée et la contresignature

Le locataire renvoie sa copie signée depuis sa page de suivi : un PDF, un
scan ou une photo. **« Ouvrir la copie reçue » montre la copie telle
qu'elle sera contresignée**, jamais le fichier brut : les pages du
locataire avec ce qu'un écran y affiche par-dessus — une signature posée
avec un outil « remplir et signer », une zone de texte, un champ de
formulaire rempli. Ghostscript dessine ces éléments dans les pages, une
fois, à la première ouverture ; c'est ce même fichier qui est ensuite
assemblé avec la page de contresignature. Une signature posée à l'écran
figure donc dans le contrat signé par les deux parties, et un prix masqué
par une zone qui en affiche un autre est contresigné tel que vous l'avez
vu. Le fichier d'origine du locataire reste conservé tel quel. Une photo
ou un scan s'ouvre tel quel.

**La page de contresignature dit ce que l'unité contresigne** : qui a
contresigné et quand ; le contrat envoyé — sa version (celle du contrat de
remplacement s'il s'agit d'une modification) et sa date d'envoi — avec le
prix total, l'acompte et la caution qu'il imprimait ; l'empreinte SHA-256
de ce contrat et celle du fichier reçu du locataire. L'empreinte du PDF
final est inscrite au journal de la signature.

**Sans Ghostscript pour le PHP du site** (ligne « Ghostscript (PHP du
site) » de Santé de l'hébergement), ou quand il échoue sur ce fichier
(l'échec est noté au journal), **c'est le navigateur du gestionnaire qui
prépare la copie**, au clic sur « Ouvrir la copie reçue » : MuPDF.js, une
bibliothèque chargée seulement à ce moment-là (environ 3 Mo compressés),
dessine les annotations et les champs remplis dans les pages, et le site
vérifie le résultat avant de le garder comme copie à contresigner. La page
propose alors « Ouvrir la copie à contresigner » et « Ouvrir la copie
reçue telle quelle » : comparez-les avant de contresigner — le fichier
vient du navigateur, le site vérifie qu'il est un PDF lisible, sans
formulaire, action ni lien actif — et, quand il sait lire l'original, aux
pages de mêmes nombre et dimensions —, pas qu'il dit la même chose que
l'original. La fenêtre de signature demande donc de
confirmer que vous l'avez ouverte et comparée à la copie reçue, même si
c'est le navigateur d'un autre gestionnaire qui l'a préparée.

Un contrat de plus de 100 pages, aux pages de plus de 3 m de côté ou
portant plus de 2 000 annotations et champs n'est pas préparé ni
contresigné : la page le
dit, et le plus simple est de refuser la copie en demandant au locataire le
contrat seul, signé.

Si le navigateur échoue aussi, la page le dit et propose « Réessayer » et,
en dernier recours, « Contresigner sans les annotations » : la copie est
alors contresignée sans ses annotations ni ses champs remplis, ce qu'il
faut confirmer dans la fenêtre de signature après l'avoir ouverte. Une
signature manquante se voit avant de signer — refusez plutôt la copie en
demandant un scan ou une photo du contrat signé.

Le navigateur prépare la copie sur Chrome, Edge et Firefox pour
ordinateur ; sur iPhone et iPad, ce n'est pas encore vérifié
(`docs/rental-browser-flattening-checks.md`).

Une copie qui donnerait un contrat de plus de 20 Mo est refusée : il ne
passerait pas par e-mail.

## 9. Le séjour

- **Compteurs** : relevés à l'entrée et à la sortie. Un compteur qui
  recule vous est signalé plutôt que deviné — c'est un compteur remplacé,
  un chiffre transposé, ou un relevé pris au mauvais endroit.
- **État des lieux** : la liste est figée dans la réservation à la
  confirmation, intitulés, ordre, sorte et nombre attendu compris. Un
  élément est une **quantité** (« 40 chaises ») ou un **oui / non** écrit
  comme ce qui doit être vrai (« cuisine propre ») ; le modèle se prépare
  sur la page « Gabarits » du bien, où l'on réordonne en faisant glisser. « Personne n'a regardé » et « quelqu'un
  a regardé, c'était bon » sont deux états distincts.
- **Dégâts** : constatés, décrits, photographiés. **Rien n'est facturé
  automatiquement** : vous choisissez explicitement de facturer, de retenir
  sur la caution, ou de ne rien réclamer. Tant que rien n'est décidé, le
  locataire n'en voit rien.
- **Décompte final** : le nombre réel de participants, les consommations,
  les dégâts facturés, ce qui a été payé, le solde. Il **ne modifie jamais
  le prix convenu**.

Ces pages ne sont **pas** disponibles hors ligne. Photographiez sur place,
encodez au retour : une page mise en cache dans une cave sans réseau vous
ferait perdre la saisie sur le chemin du retour.

## 10. Le calendrier de l'unité

Sur la page « Visibilité » du bien, vous pouvez publier son occupation
dans un ou plusieurs calendriers de l'unité, soit dès la confirmation, soit
dès le blocage des dates. Qui suit plusieurs de ces calendriers par son lien
d'agenda personnel n'y voit chaque location qu'une fois. En revanche, qui
s'abonne séparément à deux calendriers peut la voir deux fois.

Un lecteur ordinaire — animateur, parent, visiteur — voit
`Local Saint-Georges — loué` et **rien d'autre**. Seuls les gestionnaires
du bien et le Staff d'U voient l'organisation, le nombre de participants et
le contact. Ce n'est pas configurable, et ce n'est pas un affichage
masqué : le détail n'est tout simplement pas construit pour quelqu'un qui
n'y a pas droit.

Rien n'est recopié dans le calendrier : si vous désactivez la publication,
l'occupation disparaît d'elle-même. Les calendriers choisis restent en
mémoire pour la prochaine fois.

## 10 bis. Ce que le locataire reçoit de vos décisions

**Vous décidez, il est prévenu.** Confirmer, refuser, annuler, accepter
ou refuser sa demande de modification : chacune de ces actions lui envoie un email. Ce n'est pas une
option à cocher — un locataire n'a pas de compte ici, pas de centre de
notifications, et aucune raison de revenir voir une page qu'il a ouverte une
fois.

Avant chaque décision de ce type, le site vous demande confirmation **et
vous offre un cadre de texte libre**. Ce que vous y écrivez part avec la
décision, cité tel quel, séparé de la phrase automatique. C'est ce qui
transforme « nous ne pouvons pas donner suite à votre demande » en « le
local est déjà pris ce week-end-là par un autre groupe ». Le laisser vide
est parfaitement valable : l'email dit quand même ce qui s'est passé.

Après coup, le bandeau vert vous dit si le message est bien parti. S'il n'a
pas pu partir, il vous le dit aussi — la décision, elle, est enregistrée
dans tous les cas.

Les emails qui portent le **lien de suivi** sont ceux sur lesquels le
locataire peut encore agir : une confirmation, un message de l'unité. L'email d'un refus ou d'une annulation n'en porte pas : la
décision n'appelle plus rien, et un lien qui circule est un lien qui se
retrouve transféré.

Les changements qui ne sont *pas* des décisions n'envoient rien : remettre
une demande en attente, ou une option qui expire toute seule à quatre
heures du matin.

## 11. Les messages du locataire

Chaque réservation a une page « Messages », l'onglet qui suit le tableau
de bord, quelle que soit la configuration des boîtes e-mail. Elle réunit
l'échange avec le locataire de **cette** réservation, et lui seul, et se
lit comme une conversation, du plus ancien au plus récent : le locataire
à gauche, l'unité à droite, avec sous chaque message son auteur et son
canal — sa page de suivi, un e-mail, la boîte de l'unité. Un e-mail montre
son sujet, et « Voir » l'ouvre en entier ; ceux que le site envoie tout
seul (accusé de réception, décisions, contrat, facture, rappels) ne
montrent que cela. Un long message se déplie avec « Lire la suite », et ce
qu'il cite d'un e-mail précédent reste replié. Le menu « … » d'un message
propose, selon le cas, « Voir l'original », ses pièces jointes, « Marquer
comme non lu » et « Détacher ».

**Vous décidez, message par message, de ce que voit le locataire.** Un
œil barré, à côté de la date, marque ce que sa page de suivi ne montre
pas : d'origine, l'e-mail d'une autre personne, celui dont l'expéditeur
n'est pas vérifié, un e-mail du site qui n'est pas parti. « Afficher au
locataire » et « Masquer au locataire », dans le menu « … » de chaque
message, changent ce choix pour tous les gestionnaires ; il reste jusqu'à
ce que l'un d'eux en décide autrement, et le locataire n'en est pas
prévenu. Afficher demande une confirmation, parce qu'il lira tout le
texte : l'e-mail d'une autre personne lui est présenté comme tel, sans nom
ni adresse, mais ce qu'elle y a écrit reste lisible. Les pièces jointes ne
sont jamais montrées. Masquer n'efface rien et ne rappelle pas un e-mail
déjà reçu. Détacher un message oublie ce choix.

**Vous écrivez au locataire avec le bouton sous le dernier message**
(« Écrire au locataire » sur le tableau de bord ouvre la même fenêtre) : un e-mail du site, signé
de votre nom, avec le lien de suivi et, quand une boîte relève les
réponses, l'adresse de réponse de la réservation, sans pièce jointe — un document passe par « Documents ».
Le message envoyé apparaît aussitôt dans la conversation et la fenêtre se
ferme, sans recharger la page. Si l'envoi est refusé, ou si le site ne
répond pas, votre texte reste dans la fenêtre : « Envoyer » à nouveau ne
l'enverra pas deux fois.
**Le locataire, lui, écrit depuis sa page de suivi, dans « Messages »** (« Envoyer un
message », 2 000 caractères, tant que son lien fonctionne, même après une
annulation). Sa page lui montre l'échange, « Vos échanges avec nous » :
ce qu'il a écrit et ce que l'unité lui a écrit, signé du nom d'affichage
de son auteur, ou de l'unité seule pour un message parti de la boîte de
l'unité — jamais une note interne, ni un message de l'unité adressé à
quelqu'un d'autre, sauf si vous choisissez de l'afficher.

Un e-mail du site qui n'a pas pu partir est marqué « échec d'envoi »,
avec un bouton **Renvoyer** : il repart tel qu'il avait été écrit, avec
ses pièces jointes, et le lien de suivi actuel de la réservation à la
place de celui qu'il portait. Une fois parti, il perd sa marque : la page
garde un seul e-mail, quel que soit le nombre d'essais. Ce lien n'est
jamais conservé : la page affiche « [lien de suivi masqué] » à sa place.
**Un e-mail devenu sans objet ne se renvoie plus** — un rappel de la copie
signée quand elle est arrivée, une décision ou un contrat d'une
réservation annulée depuis : la raison remplace le bouton.

Avec le module Courrier entrant, les réponses du locataire y remontent
automatiquement, depuis toute boîte ouverte aux Locations — qu'elle leur
soit dédiée ou partagée avec d'autres modules ne change rien ici. Sans
boîte qui relève leur courrier, la page le dit, et explique comment en
ouvrir une. Seuls les e-mails arrivés dans une boîte de l'unité y
figurent : un e-mail écrit depuis une adresse personnelle n'y apparaît
pas.

Ce qu'un membre de l'unité écrit au locataire **depuis une boîte de
l'unité** y figure aussi, marqué « Envoyé » et adressé « À : » le
locataire : le site lit le dossier des envoyés de ces boîtes. Il ne
garde que les e-mails qu'il rattache à une réservation ; le reste du
courrier envoyé de l'unité n'entre pas sur le site. Un e-mail du site
n'apparaît jamais deux fois, même quand la boîte en garde une copie.

Le rattachement se fait d'abord par l'**adresse de réponse signée** que
portait l'e-mail du site, puis par la **référence** dans le sujet — quand
c'est le locataire qui écrit —, puis par la **conversation**, puis, à
défaut, par l'**adresse de l'expéditeur** si le message tombe dans une
fenêtre autour du séjour. Un e-mail envoyé suit les mêmes règles, en
lisant ses **destinataires** au lieu de l'expéditeur.

**L'adresse seule ne rattache que sur une boîte réservée aux locations.**
Une adresse dit qui écrit, pas de quoi : le parent qui a loué la salle
pour un anniversaire et écrit deux mois plus tard au sujet de la santé de
son enfant n'écrit pas au sujet de la location. Sur le **courrier général
de l'unité**, seuls l'adresse de réponse signée, la référence citée par le
locataire et la conversation rattachent un message ; un **nouveau**
message du locataire, sans référence ni réponse, reste dans le courrier
général, où le Chef d'Unité le rattache à la main sur la page Courrier de l'unité, et
la suite de la conversation suit alors d'elle-même. Pour un rattachement
entièrement automatique, créez une adresse **réservée au module
Locations** (voir `docs/inbound-mail-setup.md`, §2). Même là, l'adresse ne
rattache que dans la fenêtre de la réservation, y compris quand le
locataire n'en a qu'une. **En cas
d'ambiguïté, rien n'est rattaché à l'arrivée** : mieux vaut un e-mail qui
reste dans la boîte qu'un e-mail dans le mauvais dossier. Si le connecteur
IA est configuré, le modèle tranche dans l'heure, **uniquement parmi les
réservations que les règles ont retenues** (plusieurs réservations du même
locataire, ou une référence citée par une adresse inconnue), ou ne choisit
rien. Son choix est marqué « Rattachement incertain · Suggestion automatique » sur la page
Messages ; **Détacher** le défait. Sans IA, le message n'apparaît sur
aucune réservation, et personne n'a de tri à faire.

Quand un e-mail est rattaché à une réservation, ses gestionnaires
reçoivent une notification « Nouveau message du locataire », qui mène à
la page « Messages » ; un message écrit sur la page de suivi aussi.

**« Expéditeur non vérifié ».** N'importe qui peut écrire l'adresse d'un
locataire comme expéditeur d'un e-mail. Quand le serveur qui reçoit le
courrier de l'unité n'a pas pu confirmer que le message vient bien de
cette adresse, le message est quand même rattaché, mais il porte un
marquage sur la page Messages — « Authentification non renseignée » ou
« non concluante » (jaune : le serveur n'a rien dit de probant) ou « Échec
d'authentification » (rouge : il a signalé un échec) ; « Expéditeur non
vérifié » pour un ancien message —, et la notification devient « Message non
vérifié se présentant comme le locataire ». Beaucoup de messages
légitimes le portent (de petits fournisseurs de messagerie ne publient pas
de quoi le vérifier) : ce n'est pas une preuve de fraude, c'est une raison
de ne pas agir sur sa seule foi — un changement de compte bancaire ou une
annulation se confirment par téléphone. Un tel message ne fait jamais
apprendre son adresse à la réservation, même si vous le rattachez à la
main.

**Les non-lus sont ceux de l'équipe.** Un message du locataire est
compté — une pastille sur l'onglet « Messages », un bandeau sur le tableau
de bord, un encadré « Nouveaux messages » sur la vue d'ensemble du bien —
jusqu'à ce qu'**un** gestionnaire ouvre la page : elle compte alors comme
lue pour tous, et « Nouveaux messages » y marque où commencent ceux que
personne n'avait encore lus. « Marquer comme non lu » le remet à traiter pour
toute l'équipe.

Une pièce jointe — d'un e-mail reçu comme d'un e-mail envoyé depuis la
boîte de l'unité — devient un document de la réservation quand c'est un
PDF, un fichier Word (`.docx`) ou une photo, en « Non classé » et en visibilité
interne — jamais présumée être le contrat signé. Vous la reclassez en un
clic. Un fichier que la réservation a déjà, comme le contrat généré puis
renvoyé à la main, n'est pas ajouté une seconde fois. Les autres fichiers
(tableurs, par exemple) restent sur le message.

**Détacher** demande confirmation :
« Ce message ne concerne pas cette réservation ? » Il quitte la page, ses
pièces jointes encore « Non classé » aussi, et **il n'est plus jamais
rattaché automatiquement à cette réservation** — il peut l'être à une
autre. Un document déjà reclassé, un contrat signé par exemple, reste sur
la réservation.

Repliées en haut de la page, les **« Adresses du locataire »** : outre la
sienne, le
trésorier du groupe, un conjoint, une adresse de travail. Un e-mail venant
de l'une d'elles, ou envoyé à l'une d'elles, est reconnu comme s'il
s'agissait du locataire. Vous en ajoutez ou en retirez une ; chaque
changement figure dans l'historique de la réservation, et les messages
déjà rattachés restent quand vous en retirez une. Un gestionnaire qui
n'est pas du staff d'unité choisit l'adresse dans une liste : celles qui
apparaissent déjà dans le courrier de la réservation. L'expéditeur d'un
message marqué « Expéditeur non vérifié » n'y figure pas : n'importe qui
peut écrire une autre adresse que la sienne comme expéditeur. Le staff
d'unité peut en taper une autre. Une adresse de l'unité elle-même (sa
boîte, son adresse d'envoi ou de contact) est toujours refusée, comme
toute adresse du domaine depuis lequel le site envoie ses e-mails
(`tresorier@` votre domaine, par exemple) ; un domaine partagé par tout le
monde, comme `gmail.com` ou `skynet.be`, n'est jamais considéré comme celui
de l'unité. Une adresse
tapée à la main ne rattache que les messages datés de la demande à 60 jours
après le départ, et jamais plus de deux ans après la demande, même si les
dates du séjour ont été déplacées. Quand quelqu'un
rattache un message à la main depuis le courrier général de l'unité, ou
que l'IA tranche,
l'adresse de l'expéditeur (ou le destinataire unique d'un e-mail envoyé)
s'ajoute d'elle-même, marquée « ajoutée automatiquement » ; détacher ce
message la retire.

## 12. Le registre de conformité

Par bien : un intitulé libre, un document, une échéance, une remarque.

**C'est un pense-bête, pas une vérification de conformité.** ScoutMagic ne
connaît aucune règle réglementaire, ne vérifie rien et ne donne aucun avis
juridique. Ce qu'un bien doit posséder dépend de votre commune, de votre
fédération et de l'année — c'est à vous de le savoir. Le module vous
rappelle simplement ce que vous y avez inscrit, avant que ça n'expire.

## 13. Les rappels

Le module vous rappelle : une demande sans réponse, un blocage qui expire,
un acompte ou un solde non reçu, une caution non reçue, un contrat non
établi, un état des lieux à faire, un décompte à établir, une caution à
restituer, un document de conformité qui expire.

Ils arrivent dans votre centre de notifications, jamais par email, et
**aucun ne contient de donnée du locataire**. Ils suivent la même règle
que la nouvelle demande : les gestionnaires du bien qui ont un compte,
et le Staff d'U quand aucun ne peut être prévenu.

Un seul rappel part vers le locataire : les informations pratiques, une
semaine avant son séjour.

**Si votre hébergeur ne propose pas de tâche planifiée réelle**, la page de
configuration vous le dit. Les rappels partent quand même, mais seulement à
l'occasion d'une visite du site : ils peuvent donc arriver avec plusieurs
heures de retard.

## 14. Combien de temps les données sont conservées

Une réservation est **entièrement supprimée** après un délai réglable,
compté depuis la clôture de l'exercice comptable contenant son dernier
fait — pas depuis ce fait lui-même, pour que toutes les locations d'un même
exercice partent ensemble.

Ce **dernier fait** est le plus récent de : la date de départ, la réception
de la demande, le passage à un statut final, la dernière entrée de son
historique et, avec les Finances, le dernier paiement reçu. Déplacer les
dates d'un séjour ne rapproche donc jamais sa suppression : une réservation
reçue ou modifiée pendant le délai reste conservée, quelles que soient ses
dates. Le journal du site garde la liste des références supprimées.

Sont supprimés : la réservation, ses lignes, ses documents, ses jetons, ses
relevés, son état des lieux, son décompte et les emails rattachés, fichiers
compris. Une demande refusée ou restée sans suite suit exactement la même
règle.

Il ne subsiste **qu'une ligne anonyme** — le bien, le mois, le nombre de
jours, le montant — pour que les trois chiffres de la page d'accueil du
bien restent justes après la purge.

La valeur par défaut de 7 ans reprend l'usage comptable belge courant.
**C'est une aide au paramétrage, pas un conseil juridique** : vérifiez ce
qui s'applique à votre unité.

## 15. L'intelligence artificielle

Si l'unité a activé le module Intelligence artificielle, une baguette
magique apparaît à trois endroits. Sans le module, elle n'apparaît nulle part.

- **Lire l'index d'un compteur sur sa photo** (état des lieux). Dès que vous
  choisissez la photo, l'index est lu. S'il n'y a encore rien dans la case,
  il y est écrit, en surbrillance jusqu'à ce que vous la modifiiez. Si vous
  aviez déjà saisi une valeur, elle reste : la valeur lue s'affiche dessous,
  avec un lien « Utiliser ». La baguette relit la photo enregistrée.
- **Repérer ce qui manque dans un dossier** (tableau de bord de la
  réservation et page Messages). L'IA lit le dossier tel qu'il est : ce
  qui est renseigné (sans en connaître le contenu), les conditions
  acceptées, les étapes du contrat et des paiements, et la fin de
  l'échange avec le locataire. Le site écarte ensuite toute proposition
  que l'IA classe sous un élément déjà connu, sans objet, ou sous une
  étape qu'il suit lui-même (contrat, acompte, solde, caution,
  conditions) : ce n'est jamais une question pour le locataire. Le tri
  se fait sur ce classement, pas sur le sens de la phrase : une question
  mal classée peut passer, d'où la relecture avant tout envoi. La carte
  « Ce qui manque peut-être », tant que la demande est reçue, liste les
  points restants.
  La baguette de « Écrire au locataire », sur la page Messages, quel que
  soit le statut, en écrit le message qui les demande, sous ce que vous
  avez déjà tapé : à relire avant d'envoyer. S'il ne reste rien à
  demander, la carte affiche « Aucune précision supplémentaire
  identifiée. » avec la prochaine étape du dossier, et la baguette
  n'écrit rien. Si l'IA n'a pas pu répondre, le site le dit : cela ne
  veut pas dire que le dossier est complet.
- **Résumer un échange** (page Messages, à partir de quatre messages) : la
  carte « Résumé automatique » écrit trois phrases au plus. Le résumé n'est
  pas gardé.

Quand l'IA ne propose rien, un message le dit : « Pas de proposition de l'IA. »
Avant l'envoi, les adresses e-mail et les numéros de téléphone sont masqués,
et ni le nom, ni l'adresse, ni le téléphone du locataire ne sont transmis.

**Chaque proposition est une proposition.** L'IA n'accepte ni ne refuse une
réservation, ne modifie aucun prix convenu, n'impute aucun dégât, ne retient
aucune caution, ne déclenche aucun remboursement et ne change aucun statut
financier définitif. Vous validez, ou vous écartez.

Sans ce module, rien de tout cela n'apparaît et le reste fonctionne à
l'identique.
