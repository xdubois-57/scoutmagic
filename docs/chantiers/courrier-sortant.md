# Chantier — Courrier sortant

Journal d'implémentation du document de chantier « Courrier sortant »
(itérations IT-01 à IT-07, issue #305). Une section par itération : ce qui
a été livré, les décisions prises en autonomie, les divergences constatées
entre le document de chantier et le dépôt réel, et ce qui a été reporté.
Même format que `docs/chantiers/aide-contextuelle.md`.

La maquette qui accompagne le chantier est déposée sous
`docs/chantiers/maquettes/maquette-courrier-sortant.jsx` et inscrite au
tableau du `README.md` de ce dossier.

---

## Écarté, explicitement — recopié du document de chantier

L'issue #305 demandait six choses. Trois sont écartées, avec leurs
raisons, et elles sont recopiées ici pour qu'elles ne reviennent pas par
accident.

**La réputation IP et les listes noires.** Sur hébergement mutualisé l'IP
d'envoi appartient à l'hébergeur et est partagée ; avec un relais, elle
appartient au relais — dans les deux cas on n'a aucune prise dessus.
Spamhaus et la plupart des DNSBL refusent les requêtes venant de
résolveurs publics ou d'hébergeurs et exigent un flux payant au-delà d'un
volume trivial : une interrogation naïve renvoie souvent un faux
« listé » dû à la politique de requête. Ce serait une alerte qui crie au
loup. **Ce qu'on garde à la place** : afficher sur la page quel relais et
quelle IP sont réellement utilisés, avec quelques liens de vérification
publique pour l'admin qui a un soupçon un jour précis.

**Le VERP** (adresse d'enveloppe unique par destinataire). Il rendrait
l'identification du rebond exacte sans analyser le DSN, mais il suppose un
attrape-tout ou du sous-adressage chez l'hébergeur, ce qui n'est pas
universel, et il faut savoir ce que c'est pour le configurer. À
reconsidérer si l'analyse des DSN se révèle trop peu fiable en pratique.

**Une adresse d'enveloppe distincte de l'adresse d'expédition** est
également reportée : c'est une option pour une très grosse unité, pas un
axe de conception. Le modèle retenu est une seule adresse jouant les
quatre rôles.

---

## IT-01 — Le transport à plusieurs fournisseurs, et son écran

**Livré.**

- `Core\Mail\MailPurpose` passe à trois cas (D3) : `Bulk` rejoint
  `Ordinary` et `MagicLink`. `modules/mass_mail` le déclare sur chaque
  copie envoyée ; rien d'autre ne le nomme.
- `Core\Mail\Transport` : `MailLane` (l'unique correspondance voie ←
  `MailPurpose`), `MailProvider`, `MailProviderRepository`,
  `MailProviderDirectory`, `ProviderConnections`, `LaneEntry`,
  `LaneChainRepository`, `SendCounterRepository`,
  `TransportConfigurator`, `MailTransportChain`, `BulkCadence`,
  `TransportService`, `TransportSeeder`, `TransportException`, et
  `Task\PurgeSendCountersHandler`.
- Trois tables dans `schema/core.sql` : `mail_providers`,
  `mail_lane_entries`, `mail_send_counters`.
- L'écran : `/config/courrier-sortant` (Fournisseurs) et
  `/config/courrier-sortant/acheminement`, plus le formulaire d'un
  fournisseur, sur le rail `partials/page_picker.html.twig`. Les trois
  chaînes sont éditées par `partials/list_editor.html.twig`.
- Le câblage : la chaîne s'insère **devant** le transport de livraison
  dans les deux racines de composition, le semis initial, le
  `TaskContext` qui porte la cadence, la purge des compteurs.
- Les deux réglages de `mass_mail` (`batch_size`,
  `batch_interval_minutes`) sortent de son manifeste, version montée de
  1.16.0 à 1.17.0 ; `mail_local_batch_size` et
  `mail_local_batch_interval_minutes` sont enregistrés par
  `SettingService::register()` et exclus de la page Paramètres générique.
- Le paquet de support gagne `OutboundMailCollector` et sa ligne dans
  `ArchiveContents`.
- Le journal d'événements gagne `mail_provider_added` / `_updated` /
  `_deleted`, `mail_lane_reordered`, `mail_lane_entry_enabled` /
  `_disabled` (tous en `security`) et `mail_provider_attempt_failed` (en
  `warning`).
- Documentation : `ARCHITECTURE.md` §8.106, `specifications.md` §4.5,
  `design.md` §4.4, le sujet d'aide `docs/help/courrier-sortant.md`.
- Tests : `MailTransportChainTest`, `TransportServiceTest`,
  `BulkCadenceTest`, `TransportSeederTest`, `MailLaneTest`,
  `OutboundMailControllerTest` (RBAC sur les neuf routes), plus le cas
  ajouté à `CaptureTransportTest` pour la revue de `Modules\TestTools`.

**Décisions autonomes.**

1. **Le quota et la cadence d'un relais sont des colonnes, pas des
   réglages.** Voir « Divergences » ci-dessous : c'est la plus
   structurante.
2. **L'envoi local n'a pas de ligne en base.** Il est synthétisé à l'id
   0. « Jamais supprimable » (D5) devient une propriété du code plutôt
   qu'un contrôle qu'on peut oublier d'écrire : il n'y a rien à
   supprimer. L'id 0 plutôt qu'une colonne nullable pour la raison que
   `inbound_message_links.attachment_id` documente déjà (§8.58) — MySQL
   considère deux `NULL` comme distincts dans un index unique.
3. **Le premier fournisseur porte le préfixe de secret `smtp`**, c'est-à-
   dire les clés historiques que l'assistant d'installation écrit depuis
   toujours. Sans cela, « Installation & serveur » et la page
   Fournisseurs auraient chacune leur copie du même relais, et changer le
   mot de passe sur l'une casserait l'autre en silence. Un seul stockage,
   deux écrans.
4. **La chaîne s'insère devant le transport de livraison, et
   `MailService::send()` n'est pas modifié d'une ligne.** Les transports
   s'exécutent en dernier, donc le dernier mot sur le serveur à contacter
   est celui qui compte. Conséquence heureuse : le bac à sable du module
   `test_tools` continue de fonctionner sans rien savoir de tout ceci, et
   un message capturé est routé et compté exactement comme un vrai.
5. **Une chaîne illisible n'est pas une chaîne vide.** Sur une
   installation dont les tables n'existent pas encore, la chaîne rend la
   main au transport plutôt que de refuser ; une chaîne vide, elle, est
   une vraie erreur de configuration et le dit. Confondre les deux
   donnerait soit un site incapable d'envoyer pendant sa propre
   installation, soit une mauvaise configuration silencieuse.
6. **Le compteur avance après le retour du transport, jamais avant.** Un
   compteur incrémenté sur une *tentative* ferait sauter une voie par-
   dessus un fournisseur qui marche parfaitement, dès que quoi que ce soit
   d'autre échoue.
7. **`TransportConfigurator::apply()` appelle `smtpClose()` en premier.**
   PHPMailer réutilise la connexion qu'il tient, quel que soit le `Host`
   courant : sans cela, le message de repli repartirait par le relais qui
   venait de le refuser.
8. **Un relais sans hôte est sauté plutôt que tenté.** PHPMailer avec un
   `Host` vide échoue lentement, et la voie derrière lui paierait ce délai
   sur chaque message.
9. **Un fournisseur ajouté arrive désactivé dans les trois voies.** Un
   relais qui se mettrait à porter les liens de connexion à l'instant où
   on l'enregistre serait une décision d'acheminement que personne n'a
   prise. La page le dit sous le bouton.
10. **La sous-page « Tableau de bord » n'existe pas encore**, et
    `/config/courrier-sortant` rend donc « Fournisseurs ». IT-03 la livre
    et déplace Fournisseurs sous
    `/config/courrier-sortant/fournisseurs`. Un onglet vers une page qui
    n'existe pas est un 404 à un clic ; une page de tableau de bord
    livrée à moitié serait une anticipation de l'itération suivante.
11. **Le mot de passe d'un relais utilise `partials/form_field.html.twig`
    en `type: password`, pas `partials/password_field.html.twig`.** Ce
    dernier décrit un mot de passe que quelqu'un *choisit* — liste de
    contrôle de complexité, champ de confirmation, module JS. Celui-ci est
    donné par le fournisseur.
12. **`MailProvider` ne porte aucune propriété de mot de passe.** Une
    seule classe en lit un, `TransportConfigurator`, ce qui rend
    structurellement impossible qu'un fournisseur en laisse fuiter un dans
    un gabarit, un contexte de journal ou l'archive de support.

**Divergences avec le document de chantier.**

- **« le transport les réenregistre par fournisseur » (IT-01, les deux
  réglages de `mass_mail`).** Lu à la lettre, cela veut dire des clés de
  `settings` dynamiques du genre `mail_provider_7_batch_size`, créées à
  l'ajout d'un fournisseur. Ce n'est pas ce qui a été fait, pour trois
  raisons qui vont toutes dans le même sens. `SettingService::register()`
  déclare une valeur **par défaut** par clé, et le quota par défaut d'un
  relais n'existe pas : Brevo en accepte 300, OVH 500, et le prochain
  autre chose. `SettingRepository::resetAllToDefaults()` remettrait donc
  le quota de chaque relais à un nombre qui n'a jamais rien voulu dire.
  Et la liste d'exclusion de `SettingsController::index()` est un tableau
  de clés littérales, qu'un préfixe dynamique obligerait à transformer en
  correspondance de motif. Surtout, D6 dit que le quota et la cadence
  « appartiennent au fournisseur » : ce sont donc des attributs de la
  ligne, et c'est ce qui a été écrit. **Ce que le document demandait est
  respecté là où il porte** : la cadence de l'envoi local — qui, lui, n'a
  pas de ligne — est bien enregistrée par `SettingService::register()` et
  bien exclue de la page Paramètres générique, avec le quota qui, lui,
  n'apparaît nulle part puisqu'il n'est jamais un réglage.
- **« Page `/config/courrier-sortant` … Sept sous-pages ».** Les sept
  sous-pages sont l'état final, pas l'état d'IT-01 : le rail n'en porte
  que deux ici et grandit avec les itérations. Voir la décision 10.

**Auto-revue, le relecteur automatique s'étant arrêté à mi-course deux
fois de suite sur cette PR** (9 agents lancés / 5 rendus, puis 3 / 1 —
la forme du défaut #208 décrite dans la compétence `steward`, pas un
verdict sur le diff : 4 min 18 s contre un plafond de 60, et aucun
commentaire posté). Deux constats en sont sortis.

Le premier est corrigé : le contrat de `MailTransportChain::candidates()`
a **trois** états et son commentaire n'en décrivait que deux. Une chaîne
illisible et une voie sans aucune ligne rendent toutes deux la main au
transport — la seconde parce que le seul moyen de l'atteindre est une base
migrée avant que le semis ait pu poser les chaînes, et refuser là voudrait
dire un site incapable d'envoyer pendant sa propre installation. Une voie
qui a des lignes dont aucune n'est utilisable, elle, est une vraie erreur
de configuration et le dit. Un test épingle désormais ce troisième état.

Le second est une exposition de séquencement, énoncée plutôt que corrigée :
**entre IT-01 et IT-02, une voie dont le quota est atteint échoue au lieu
d'être différée** — le report, c'est D9, et c'est IT-02. La portée réelle
est étroite : aucun quota n'existe par défaut (le semis comme l'ajout
enregistrent `null`, « aucun plafond connu »), donc il faut qu'un
administrateur en saisisse un ; et pour le publipostage,
`POST /mass-mail/recipients/{id}/resend` existe déjà pour rattraper les
destinataires marqués en échec. IT-02 referme la fenêtre.

**Trois trouvailles de relecture, toutes réelles, toutes corrigées.** Le
relecteur automatique s'était arrêté à mi-course deux fois (voir plus bas),
mais il a tout de même posé trois commentaires avant de s'arrêter, et
aucun n'était un détail.

1. **Le bloc de commentaire ajouté à `public/cron.php` était en
   français.** `AGENTS.md` § Language est explicite : le code et ses
   commentaires sont en anglais, seul ce qui est écrit *à propos* d'un
   changement est en français. Je l'avais calqué sur le bloc voisin, qui
   est en français et antérieur à cette PR — celui-là reste tel quel,
   le corriger élargirait le changement.

2. **`reorder()` et `toggle()` lisaient `$request->getBody()`, alors que
   l'écran envoie du JSON.** C'était une panne de fonctionnalité, pas une
   imprécision : `ScoutMagicApi.postJson()` envoie
   `Content-Type: application/json`, PHP ne remplit jamais `$_POST` pour
   un corps JSON, donc `Request::fromGlobals()` construit un `body` vide.
   Conséquences exactes : un réordonnancement appliquait une liste vide,
   journalisait un ordre vide en `security` et répondait `success` ; et
   une activation cherchait l'entrée `-1`, donc **aucun fournisseur
   nouvellement ajouté ne pouvait jamais être activé dans une voie depuis
   l'écran**. Le corps brut est désormais décodé explicitement, comme le
   font déjà `ConfigModulesController` et `SectionDocumentController`.
   Mes tests ne l'avaient pas vu parce que leur aide `jsonRequest()`
   construisait un `Request` avec le `body` prérempli, ce qui court-
   circuitait toute la distinction : elle envoie maintenant un vrai corps
   brut, et les trois tests concernés échouent bien contre l'ancien code.

3. **Le semis n'était pas reprenable.** Poser les chaînes, c'est plusieurs
   écritures : la ligne du relais, puis une entrée par voie. Une panne
   passagère entre les deux laissait la ligne écrite et le drapeau non
   posé — donc une nouvelle tentative au prochain démarrage, sauf que le
   garde lisait « y a-t-il des fournisseurs ? », concluait qu'il n'y avait
   rien à créer, et n'atteignait jamais les voies manquées. Le relais
   restait absent de ces voies pour la vie de l'installation, en silence,
   puisque le courrier continue de partir par l'entrée locale. La reprise
   se fait désormais sur le préfixe de secret (`findBySecretPrefix()`), et
   un test rejoue précisément la tentative interrompue.

**Une fabrique partagée pour la chaîne** (`MailTransportFactory`), née
d'un constat de couverture mais justifiée ailleurs : je construisais la
chaîne à la main dans les *deux* racines de composition, ce qui est
exactement la dérive que §8.17 raconte deux fois (`create_backup`
enregistré dans `index.php` et absent de `cron.php` ; `NotificationService`
construit avec la résolution de rôle d'un côté et sans de l'autre). Une
chaîne construite différemment sur les deux chemins donnerait un
publipostage qui respecte les quotas sous un déclencheur et les ignore
sous l'autre. La fabrique supprime le risque et, accessoirement, déplace
une quarantaine de lignes de `public/cron.php` — que rien ne peut couvrir,
ni PHPUnit ni le bout-en-bout — vers une classe qui a ses tests.

**Couverture.** Le portail qualité de SonarCloud a refusé le premier
passage à **77,5 % de couverture sur le code neuf** (seuil : 80 %). Trois
trous, tous réels et tous comblés plutôt que contournés :
`OutboundMailCollector` et `Task\PurgeSendCountersHandler` n'avaient aucun
test, `SendCounterRepository::dailyNonBulkTotals()` — la requête sur
laquelle IT-02 calculera la réserve — non plus, et le contrôleur n'était
testé qu'en lecture. Les quatre fichiers de tests ajoutés valent au-delà du
seuil : celui du collecteur épingle surtout une assertion **négative**,
qu'aucun identifiant ni destinataire n'entre dans une archive qui part
chez un tiers, contre un jeu d'essai dont le mot de passe est une chaîne
reconnaissable.

**RGPD.** La section « Sous-traitants essentiels » de
`core/View/rgpd_default.html` est mise à jour : le relais SMTP y était au
singulier, il y est désormais au pluriel, avec la phrase qui dit qu'une
unité peut en déclarer plusieurs, décider par type de message lequel sert
et lequel prend le relais, et où lire la liste en vigueur. Le prompt de
`RgpdContentService::buildSystemPrompt()` n'est **pas** touché, et c'est
un constat plutôt qu'un report : les faits propres à une installation
qu'il porte (fournisseur IA, téléphonie, stockage galerie) lui viennent
des implémentations de `Core\Module\SubProcessorProvider`, un canal qui
n'existe que pour les modules. Le relais du cœur n'en a pas, et lui en
inventer un serait une décision d'architecture, pas une mise à jour de
documentation.

**Reporté.** Rien.


**Le semis relisait une photographie, pas un état.** Deux constats d'une
passe de relecture complète, sur le même point de couture, et qui sont les
deux moitiés d'une même erreur : `TransportSeeder` décidait une fois pour
toutes, au premier démarrage, à partir de `smtp_host` seul.

Or `SetupController::handleConfigUpdate()` réécrit ce `smtp_host` dans
`secrets.enc` **à chaque enregistrement, quel que soit le mode** — le
gabarit ne masque les champs SMTP que côté navigateur quand « Local » est
choisi, ils partent quand même. Une installation passée de SMTP à Local
garde donc un hôte parfaitement lisible dont elle ne veut plus. Le semis en
faisait le premier fournisseur, **actif, en tête des trois voies**, et
`TransportConfigurator::apply()` appelant `isSMTP()` sans consulter le mode,
tout le courrier — liens magiques compris — repartait par un tiers que
l'unité avait délibérément quitté. Le mode gouverne maintenant la reprise,
et un `mail_mode` absent se lit `local`, comme `MailServiceFactory` le fait
déjà.

L'autre moitié est le drapeau. Une installation semée en local pur n'avait
rien à reprendre, le drapeau se posait quand même, et le relais que
quelqu'un configurerait un mois plus tard par l'assistant n'était jamais
repris : le courrier continuait de partir localement pendant
qu'« Installation & serveur » affichait un relais — en silence, le bouton
« Envoyer un email de test » de l'assistant appelant
`MailServiceFactory::create()` sans passer par la chaîne. D'où deux
drapeaux, parce qu'ils enregistrent deux décisions distinctes : les voies
sont posées, et le relais est repris. Un seul ne pouvait pas dire les
deux — effacé, il ressusciterait à la requête suivante un relais qu'un
administrateur a supprimé de la page Fournisseurs, dont
`ProviderConnections::forget()` conserve délibérément les quatre clés.

**Et une troisième panne, trouvée par le test écrit pour la deuxième.**
Reprendre le relais tardivement l'ajoutait *derrière* l'envoi local, qui
occupe déjà la position 0 : essayé en second, atteint seulement si l'envoi
depuis le serveur avait échoué. Le courrier serait resté local — exactement
ce que la reprise tardive existe pour faire cesser. `putFirst()` le remet
en tête, et seulement sur une entrée que la passe vient de créer, pour ne
jamais contredire un ordre choisi par un administrateur.

Les quatre morceaux du correctif sont tenus chacun par un test vérifié en
échec sur le code fautif.

**Supprimer un fournisseur effaçait sa ligne avant ses identifiants.**
Troisième constat d'une relecture complète, et le seul de cette PR qui
touche à la confidentialité plutôt qu'à l'acheminement.
`TransportService::deleteProvider()` supprimait la ligne, puis appelait
`ProviderConnections::forget()`. Or `forget()` est une écriture de fichier
sur `secrets.enc` et peut échouer. Dans ce cas l'hôte, l'identifiant et le
mot de passe du relais restaient dans le fichier **pour toujours** : la
tentative suivante ne trouve plus de ligne, sort au garde `findById()`
sans rien faire, et aucun autre chemin du site ne connaît ce préfixe. Le
mot de passe d'un tiers aurait survécu au fournisseur qui justifiait de le
garder, l'écran répondant « Fournisseur supprimé. » à chaque essai.

L'ordre est inversé : les identifiants d'abord, la ligne ensuite. L'échec
devient propre — rien d'autre n'a bougé, donc réessayer est un essai
ordinaire — et la fenêtre que cela ouvre est la bonne : une ligne dont les
secrets ont disparu n'a plus d'hôte, donc `MailProvider::isUsable()` est
faux et la chaîne l'enjambe comme elle enjambe un fournisseur épuisé.

Second effet du même constat : `ProviderConnections` lève un
`RuntimeException` nu et `TransportException` est `final`, donc le
`catch (TransportException)` du contrôleur ne l'attrapait pas et la panne
serait arrivée au visiteur en 500. Elle est désormais convertie, avec un
message écrit sur place plutôt que repris de l'exception — celle-ci nomme
un chemin sur le serveur (SECURITY.md §11).

**Et les commentaires Twig.** `main` a gagné entre-temps le cliquet
`TwigCommentsAreEnglishTest` (#327 / #329). Deux de mes gabarits portaient
un commentaire français ; ils sont traduits, et non ajoutés à la liste
d'exemption, qui ne fait que rétrécir. À noter pour la suite : la CI
construit `refs/pull/328/merge`, donc elle voyait ce test avant que mon
arbre de travail ne l'ait — la suite complète passait ici et échouait
là-bas.

**Dix-sept constats de CodeRabbit, dont trois qui comptaient.** Le reste
est réel mais mineur ; ceux-ci méritent d'être nommés.

`SecretManager::writeSecrets()` ignorait le retour de `file_put_contents()`.
Une écriture échouée était donc silencieuse — et cela vidait de sa
substance le correctif précédent, qui fait reposer la suppression d'un
fournisseur sur le fait que `forget()` lève quand l'effacement rate. Par
ce chemin-là, la ligne repartait et le mot de passe restait. Le retour est
vérifié. C'est du cœur, utilisé par l'assistant d'installation comme par
le reste, et c'est précisément pour cela qu'il fallait le corriger ici
plutôt que le noter.

`MailTransportChain` comptait l'envoi après la livraison — bien — mais
laissait l'échec du compteur remonter. Le destinataire a le message,
`MailService` annonçait un échec, et `mass_mail` réessayait : une erreur
de comptabilité mettait une seconde copie dans une boîte. Le compte vaut
moins que ça ; il est désormais journalisé et avalé.

`ProviderConnections::mutate()` mettait à jour sa copie en mémoire dans la
boucle, avant l'écriture. Un échec laissait l'objet — celui que lit le
reste de la requête — décrivant un fichier que rien n'avait changé.

**Et un constat juste dont le correctif proposé était faux.**
`nameFor('mail.infomaniak.ch')` rendait « Ch » : la liste de suffixes ne
nommait que `.com/.net/.org/.be/.fr/.eu/.io`. Le correctif suggéré —
retirer tout dernier label de trois lettres ou moins — a été essayé et
**cassé un test existant** : `ssl0.ovh.net` devenait « Ssl0 », parce que
`ovh` EST le fournisseur. Les suffixes sont donc nommés, pas mesurés, et
un test à données couvre les deux cas.

Refusés, avec la raison : la cadence « collante » après une bascule
(`BulkCadence`) demande de savoir qu'un fournisseur est écarté, ce qui est
le coupe-circuit de D15 en IT-02 — l'implémenter ici serait anticiper
l'itération suivante, qu'`AGENTS.md` et le document de chantier
interdisent tous deux ; la transactionnalité complète d'`addProvider()` et
d'`updateProvider()` à travers une base ET un fichier (la moitié qui
comptait — l'écriture silencieuse — est corrigée ci-dessus) ; et des tests
de routage passant par `FrontController`, que le job `Authorization
matrix` exerce déjà de bout en bout sur ces routes.

Le formulaire disait « les identifiants … ne sont jamais réaffichés »
alors que l'identifiant l'est. Le correctif proposé — le vider — aurait
effacé l'identifiant à chaque enregistrement, `store()` l'écrivant sans
condition. C'est donc la phrase qui est corrigée, ici et dans le sujet
d'aide : le mot de passe n'est jamais réaffiché, l'identifiant l'est, et
on dit pourquoi.

Enfin, `@group database` en doc-comment est inerte sous PHPUnit 13, que
`composer.lock` fige. Sept fichiers étaient concernés — `--group=database`
n'en exécutait aucun, ce qui s'est vu en direct : la commande répondait
« No tests executed ». L'attribut, que le reste du dépôt utilise déjà,
les sélectionne.

**Le correctif précédent en a créé un, et la relecture l'a vu.** Rendre
`SecretManager::writeSecrets()` bruyant était juste, mais cela a donné à
`addProvider()` et `updateProvider()` un nouveau chemin d'échec :
`store()` peut désormais lever, `TransportException` est `final`, donc le
`catch (TransportException)` du contrôleur ne l'attrapait pas et un
super-admin recevait un 500. Pire, l'ordre aggravait : `addProvider()`
avait déjà créé la ligne, laissant un fournisseur sans voie et sans hôte
qu'aucun écran ne pouvait réparer et que chaque réessai dupliquait ;
`updateProvider()` avait déjà enregistré le nom, le quota et la cadence à
côté de l'ANCIEN hôte et de l'ANCIEN mot de passe.

Le même principe que pour la suppression, appliqué aux deux, avec la
nuance que l'un des deux ne peut pas choisir son ordre. `updateProvider()`
le peut : identifiants d'abord, métadonnées ensuite, et un échec ne change
plus rien du tout. `addProvider()` ne le peut pas — `prefixFor($id)` a
besoin de l'id, donc la ligne doit exister avant le secret. Il compense :
`rollBack()` reprend la ligne, et le réessai redevient un essai ordinaire.

C'est la troisième fois sur cette PR qu'un correctif ouvre la porte
suivante, et les trois fois la relecture complète l'a trouvée. Vaut d'être
noté pour la suite du chantier : les corrections d'ordonnancement se
propagent aux appelants, et il faut les relire ensemble.

---

## IT-02 — La réserve, le report et les alertes

**Livré.**

- `Core\Mail\Transport\MailReserve` et `Reserve` (D14) : pointe
  quotidienne hors publipostage sur trente jours, marge de vingt,
  plancher de trente, plafond à la moitié du quota, et application au
  seul fournisseur partagé entre la voie « Masse » et une autre.
  `Reserve::provenance()` rend la phrase que l'écran imprime.
- `MailFailure`, `ProviderHealth`, `ProviderHealthRepository` et la table
  `mail_provider_health` (D15) : classification de l'erreur, trois échecs
  consécutifs, verrou de cinq minutes doublant jusqu'à quatre heures,
  refermeture au premier succès. `MailTransportChain::withoutOpenCircuits()`
  garantit qu'une voie n'est jamais vidée.
- `DeferredMessage`, `DeferredMailRepository`, `DeferredMailQueue`,
  `LaneExhaustedException`, la table `mail_deferred_messages` et
  `Task\DrainDeferredMailHandler` (D9, D16, D17, D18).
- `Core\Alert\Check\AuthenticationLaneCheck` et
  `DeferredMailBacklogCheck`, tous deux dans
  `OperationalAlertService::MAIL_KEYS`.
- Deux réglages scalaires dans la page Paramètres générique : durée de
  vie d'un message en file, rétention des abandonnés.
- L'écran : la réserve avec sa provenance sous la voie
  « Authentification », son rappel sur la fiche du fournisseur, l'état du
  coupe-circuit, le compteur de la file et le formulaire de relance.
- `OutboundMailCollector` gagne trois sections ; `mail_lane_exhausted`
  rejoint le journal, en `security` sur l'authentification.

### Décisions prises seul

**Le coupe-circuit n'est pas consulté par l'alerte de la voie
d'authentification.** La règle impérative de D15 — la chaîne essaie sa
dernière entrée même circuit ouvert — rend les deux lectures
incompatibles : compter un circuit ouvert comme un fournisseur manquant
donnerait l'alarme sur une voie qui fonctionne encore, et le ferait
pendant exactement la panne que le coupe-circuit traverse. PHPStan a
d'ailleurs signalé la dépendance comme jamais lue, ce qui était la même
observation par un autre chemin.

**`open_count` n'est jamais remis à zéro.** D15 demande la remise à zéro
« au premier succès » ; c'est le compteur d'échecs consécutifs qui l'est.
Le nombre d'ouvertures, lui, est la mémoire de la fréquence des rechutes,
et c'est lui qui allonge le verrou suivant : le remettre à zéro donnerait
à un relais qui tombe toutes les dix minutes le même verrou de cinq
minutes pour toujours.

**Complément #2117 (26 décembre 2026, décision du mainteneur) : le
candidat gardé par D15 est l'envoi local.** L'envoi local se déplace
désormais librement dans chaque voie, jusqu'en tête. Quand le
coupe-circuit écarte tous les fournisseurs d'une voie, celui qui est
essayé quand même est l'envoi local s'il est actif dans la voie, où qu'il
soit, et sinon le dernier de la liste. « Le dernier » ne disait l'envoi
local que tant qu'il ne pouvait pas quitter le bas de la liste. La chaîne
n'est jamais réordonnée pour l'atteindre.

**Complément #1831 (décembre 2026) : D15 passe avant les exceptions
d'acheminement.** Une exception par destinataire ne fait que réordonner
les candidats que la voie a déjà retenus — activation, configuration,
quota, réserve, puis coupe-circuit, **règle du dernier candidat
comprise**. Elle ne ramène donc jamais un relais mis à l'écart, et une
voie réduite à un seul candidat ne se réordonne pas : le dernier
candidat de D15 reste le dernier candidat, quelle que soit l'exception.
Voir « Suite : les exceptions d'acheminement par destinataire (#1831) »
en fin de document.

**Une erreur inconnue est celle du fournisseur.** Le sens de ce défaut a
été choisi par le coût de l'erreur : une panne réelle prise pour un refus
de destinataire laisse un relais mort réessayé quatre cents fois par un
publipostage ; l'inverse coûte à un fournisseur quelques minutes hors
d'une chaîne qui, par construction, ne se vide jamais.

**Le compte par âge ne déchiffre plus rien.** `abandonedByAge()` lisait
les messages entiers pour regarder une date. La date de mise en file est
en clair une colonne à côté : `abandonedCreatedAt()` et `abandonedIds()`
la lisent seules, et le corps ne quitte plus la base pour compter ou
relancer (D18). La relance est un `UPDATE` sur une clé primaire ; rien
n'obligeait des centaines d'e-mails à passer par la mémoire pour cela.

**Le formulaire de relance est une carte, pas une boîte de dialogue.** Le
document dit « boîte de dialogue » ; ce qu'elle devait contenir tient en
trois lignes — la répartition par âge et deux choix — et un dialogue
qu'il faut ouvrir pour savoir s'il valait la peine d'être ouvert n'est
ouvert par personne. La fenêtre par défaut la plus courte, elle, est
respectée à la lettre : c'est la sûreté du bouton.

**La voie d'authentification est refusée côté serveur à la relance**,
bien que l'écran n'en propose pas la case : elle n'a jamais rien mis en
file, donc un formulaire qui la nomme ne vient pas de l'écran.

### Écarts entre le document et le dépôt

**`MailService` ne recevait la file de personne.** La file, sa tâche de
purge et ses réglages étaient en place et testés, mais
`MailServiceFactory::create()` ne prenait pas de file : en production
`MailService::$deferred` restait nul et rien n'aurait jamais été différé.
Corrigé dans les deux racines de composition — `public/index.php` et
`public/cron.php` — parce qu'un message différé d'un côté et perdu de
l'autre serait pire que pas de file du tout. À retenir pour la suite du
chantier : une fonctionnalité entièrement testée peut n'être branchée
nulle part, et aucun test unitaire ne le dit.

**`{% for x in y if z %}` n'existe plus en Twig 3.** Remplacé par
`|filter`. Trouvé par les tests de contrôleur, pas par PHPStan.

**Le nom de la table du journal est `event_log`**, pas
`journal_entries` — le service s'appelle `JournalService`, la table non.

**Le sujet d'aide a dû être coupé en deux.** Les ajouts d'IT-02 portaient
`courrier-sortant.md` à 962 mots et sept questions ; la charte en autorise
400 et quatre, et `HelpInvariantsTest` les compte. « Quand le courrier ne
part plus » (`courrier-sortant-pannes`) prend la réserve, le
coupe-circuit, les messages différés et leur relance ; l'original garde
les fournisseurs, les voies et la cadence. La coupure suit la charte, mais
elle suit aussi l'usage : on vient sur l'une pour configurer, sur l'autre
parce que quelque chose ne marche pas.

**Sonar a trouvé le trou que la suite verte cachait.** 79,5 % de
couverture sur le code neuf pour 80 % exigés, et les deux manques étaient
les deux endroits qui comptent le plus : `Task\DrainDeferredMailHandler`
n'avait aucun test — la passe qui envoie réellement ce qui a été mis de
côté — et le `catch (LaneExhaustedException)` de `MailService`, l'entrée
même de la fonctionnalité, non plus. Seize tests ajoutés, dont ceux qui
vérifient qu'une pièce jointe remise sur le disque n'y reste pas, échec
compris.

En les écrivant, deux méthodes se sont révélées mortes :
`DeferredMessage::ageHours()` et `DeferredMailRepository::abandoned()`,
toutes deux remplacées par les lectures qui ne déchiffrent rien. La
seconde méritait de partir pour elle-même : rien sur le chemin de la
relance ne lit le contenu d'un message abandonné, et laisser une méthode
qui le ferait est une invitation.

### La relecture, et la leçon qui revient

**Les deux relecteurs ont trouvé indépendamment la même chose, et c'était
la bonne.** `MailTransportFactory::build()` — le seul endroit où la chaîne
est construite en production — n'avait pas été mis à jour : `$health` et
`$reserve` sont optionnels sur le constructeur pour qu'un test puisse s'en
passer, et c'est exactement par là qu'ils étaient absents partout où cela
comptait. L'écran affichait une réserve que rien ne retranchait et un état
de coupe-circuit que rien n'écrivait ; `MailTransportChainTest` restait
vert parce qu'il construit la chaîne lui-même.

**C'est la troisième fois dans cette itération.** La file non branchée
dans `MailServiceFactory`, puis celle-ci. La leçon est la même et mérite
d'être écrite une fois pour toutes : *une dépendance optionnelle ajoutée à
une classe est une dépendance absente de la racine de composition tant
qu'un test ne dit pas le contraire*. `MailTransportFactoryTest` affirme
désormais les deux propriétés — sur le câblage, pas sur le comportement,
parce que c'est le câblage qui a cassé.

**Le rejeu pouvait rendre un message immortel.** `DrainDeferredMailHandler`
appelait `MailService::send()` sur l'instance du `TaskContext`, laquelle
porte une file. Une voie toujours épuisée au moment du réessai attrapait
donc sa propre `LaneExhaustedException`, écrivait une NOUVELLE ligne avec
`attempts` à zéro et une échéance fraîche, et rendait la main sans
exception — la passe supprimait l'originale et comptait un envoi qui
n'avait pas eu lieu. Le palier de réessai, l'échéance fixe et l'état
« abandonné » devenaient tous inatteignables. `withoutDeferral()` rend un
clone sans file : la passe EST la file, elle ne peut pas différer.

**Une pièce jointe réelle n'est pas de l'UTF-8 valide.** `json_encode()`
refuse ce qui ne l'est pas et rend `false` ; casté en chaîne, cela donnait
`''`, chiffré et stocké sans un mot — une ligne qui affirmait qu'un
message attendait, et dont le contenu avait disparu, alors que
l'expéditeur avait vu « envoyé ». Le test qui prétendait couvrir le cas
utilisait `"%PDF-1.4\x00binary"`, qui est de l'UTF-8 valide par accident.
Les octets passent désormais en base64, `JSON_THROW_ON_ERROR` rend le
reste bruyant, et le test utilise de vrais octets de JPEG.

Reste, du même lot : `554 5.7.1` n'est plus classé comme un refus de
destinataire (RFC 3463 en fait un refus de politique, et « Relay access
denied » porte le même code) ; `mail_provider_circuit_opened` n'est plus
écrit à chaque échec d'un circuit déjà ouvert ; `settleFailure()` garde la
raison réelle au lieu de « nouvel échec » ; le palier de réessai lit le
compte d'après l'échec et non d'avant ; la fenêtre de relance par défaut
est bien la plus courte ; la route de relance rejoint le fournisseur RBAC ;
`LIMIT` est lié plutôt que concaténé ; les deux réglages passent en
`number` avec une expression régulière, `SettingService` n'ayant pas de
cas `integer` ; et une pièce jointe illisible fait échouer le report au
lieu de mettre en file un message amputé.

**Deux trouvailles que seule une relecture du schéma pouvait donner.** La
colonne était un `BLOB` — 65 535 octets — alors que la file accepte 2 Mio
de pièces jointes, que le base64 porte à environ 2,7 Mio. En mode SQL
strict l'insertion aurait échoué et le message aurait été perdu par le
mécanisme censé le garder ; en mode permissif la ligne aurait été
tronquée, son sceau d'authentification n'aurait plus jamais vérifié, et la
vidange aurait buté dessus. `MEDIUMBLOB`. Le harnais SQLite déclare cette
colonne en `TEXT`, donc aucune exécution locale ne pouvait le montrer.

Et la documentation RGPD n'avait pas été mise à jour, ce qu'`AGENTS.md`
qualifie de PR incomplète : la file garde une adresse, un objet, un corps
et des pièces jointes, avec deux durées de conservation réglables. Un
paragraphe 4octies le dit, en insistant sur ce que cette file n'est pas —
un archivage des e-mails envoyés.

**Le premier correctif ne touchait que la moitié du sujet**, et la
relecture suivante l'a vu. `RgpdContentService.php` contient deux choses :
les règles données au générateur d'IA, et `getDefaultContent()`, qui lit
`core/View/rgpd_default.html` — la page réellement servie. Avoir instruit
le générateur ne disait rien aux lecteurs de la page par défaut. Une
section 2.6 et une ligne de conservation y sont ajoutées, et les sections
suivantes renumérotées de part et d'autre.

Enfin, une ligne indéchiffrable ne bloque plus la file : `due()` l'abandonne
au lieu de la laisser en tête de tri à chaque passe, ce qui aurait arrêté
la vidange et la purge pour de bon.

**Le deuxième tour a trouvé une fenêtre qui ne pouvait rien attraper.** La
relance filtrait sur `created_at`, la date de mise en file. Or un message
n'est abandonné qu'une fois son échéance passée : avec la durée de vie par
défaut, vingt heures après sa mise en file au plus tôt. La fenêtre de six
heures — celle que la boîte propose par défaut — ne pouvait donc
structurellement rien contenir, et le bouton aurait relancé zéro message à
chaque fois. Les deux tranches d'âge récentes auraient été vides en
permanence pour la même raison. Tout passe sur `settled_at` : l'âge qui
veut dire quelque chose est celui de l'échec, pas celui du message.

Mon test le cachait — il réécrivait `created_at` après coup, ce que la
production ne fait jamais. Le fabricant de messages abandonnés place
désormais les deux horodatages à un jour d'écart, comme une vraie ligne :
une tranche ou une fenêtre qui lirait la mauvaise colonne échoue.

**Un « 550 » n'est pas une route coupée.** Une voie s'épuise quand sa
dernière entrée échoue, et sur l'installation ordinaire — un fournisseur
actif par voie, ce que pose le seeder — cette dernière entrée est aussi la
première. Un seul refus de destinataire vidait donc la voie exactement
comme une panne, et le message partait pour vingt-quatre heures de
réessais contre un relais qui répondra 550 à chaque fois, pendant que
l'expéditeur, qui aurait pu corriger l'adresse, avait vu « envoyé ». La
distinction que le coupe-circuit tirait déjà (`MailFailure`) sert
maintenant aussi à la file.

Et `hydrate()` ne fabrique plus un message vide quand la charge utile
déchiffrée n'est pas un appel rejouable : elle lève, et `due()` en fait
une ligne abandonnée comme n'importe quelle autre — la correction
précédente du `?? []` supprimé pour satisfaire PHPStan avait laissé un
`foreach(null)` à la place.

**Et `ProviderHealthRepository::forget()` n'était appelé nulle part.**
`TransportService::deleteProvider()` nettoie soigneusement les trois
autres réserves par fournisseur — secrets, entrées de voies, compteurs —
mais la table de santé n'a pas de clé étrangère (volontairement : l'envoi
local est le fournisseur 0 et n'a pas de ligne dans `mail_providers`),
donc rien ne l'effaçait. La ligne survivait au relais qu'elle décrit,
gardait sa dernière raison SMTP en base et dans toutes les archives de
support suivantes, et aurait transmis son `open_count` — voire un verrou
non expiré — à qui aurait repris cet identifiant.

**Un commentaire qui affirmait ce que le code ne faisait pas.** Le
docblock de `MailFailure::classify()` expliquait longuement pourquoi
`5.7.1` était tenu hors de la liste des refus de destinataire — c'est un
refus de politique, et « Relay access denied » porte le même code. Sauf
que `'550'` était dans la liste et que la recherche est un `str_contains`
dans l'ordre de déclaration : « 550 5.7.1 Relay access denied » trouvait
`550` au premier tour et repartait en `Recipient`. L'exclusion réfléchie
n'avait jamais eu l'occasion de s'appliquer, et depuis que
`MailService` refuse de différer un refus de destinataire, un relais
répondant cela à tout aurait vu ses messages jetés au lieu d'être mis en
file, sans que son circuit ne s'ouvre jamais. Les codes de politique sont
maintenant lus en premier.

À retenir : un commentaire qui explique une décision n'est pas une preuve
qu'elle est appliquée — ici les deux se contredisaient depuis le début, et
seule une relecture ligne à ligne pouvait le voir.

**Et les tranches d'âge étaient disjointes sous un libellé cumulatif.**
`abandonedByAge()` compte « moins de 6 h », « de 6 à 24 h », etc., mais
l'écran écrivait « de moins de 24 h » pour la deuxième. Trente messages
abandonnés il y a deux heures donnaient donc « 30 de moins de 6 h, 0 de
moins de 24 h » — à côté d'une fenêtre de relance « Les 24 dernières
heures » qui, elle, les prend bien tous. Les libellés nomment désormais
les bandes.

**La même distinction manquait au rejeu.** Le garde-fou qui refuse de
différer un refus de destinataire s'exécute à la mise en file ; or les
deux échecs ne sont pas nécessairement le même. Un message mis de côté
pendant une panne est rejoué quand le relais revient — et si l'adresse
était fausse aussi, c'est là que le 550 se fait entendre pour la première
fois. `settleFailure()` reprenait alors l'échelle depuis le début et
dépensait huit tentatives de plus, sur une journée, à réapprendre ce que
le relais avait déjà dit clairement. Il classe désormais la raison lui
aussi.

**Et la même règle manquait à la remise sur disque.** `materialise()`
passait silencieusement une pièce jointe qu'il ne pouvait pas écrire :
le message partait sans elle, était compté comme envoyé, et la ligne —
seule copie restante du reçu — était supprimée. C'est exactement ce que
`payloadFor()` refuse à la mise en file, réintroduit à la sortie. Un
disque plein est une raison de réessayer plus tard, pas de livrer un
message amputé : la méthode lève désormais.

Cette branche n'a pas de test, et pas de faux test non plus :
`sys_get_temp_dir()` est résolu une fois par processus, donc aucun test ne
peut le pointer vers un endroit non inscriptible après qu'un autre y a
touché. La lacune est écrite à côté du test voisin plutôt que masquée par
une simulation qui n'en serait pas une.

**Le même défaut, une couche plus bas, et cette fois le commentaire se
défaussait.** `hydrate()` passait une pièce jointe dont le base64 ne se
décode pas, en écrivant que « la vidange décidera ». Or la vidange
n'inspecte rien : elle écrit sur disque ce qu'on lui donne. L'entrée
gardait donc son texte base64, livré au destinataire sous le nom d'origine
— un « recu.pdf » plein d'ASCII —, et la ligne était supprimée comme un
succès propre. Elle lève désormais, et `due()` l'abandonne.

À retenir, deuxième fois aujourd'hui : **un commentaire qui délègue une
décision à un autre code doit être vérifié contre ce code**. Ici comme
pour `5.7.1`, les deux se contredisaient et seule une relecture ligne à
ligne pouvait le voir.

### Reporté

Rien de fonctionnel. La cadence « collante » après bascule, refusée en
IT-01 faute de coupe-circuit, est désormais possible : `ProviderHealth`
existe. Elle n'est pas faite ici parce qu'elle appartient à `BulkCadence`
et qu'aucune décision de ce document ne la demande — elle sera proposée
quand une itération touchera la cadence. **Suivie en #417**, qui est le
destinataire que cette phrase n'avait pas.

---

## IT-03 — Adresses, DNS, tableau de bord

**Livré.**

- `Core\Mail\MailIdentity` : l'autorité unique sur quelle adresse joue
  quel rôle, et sur le domaine que le SPF regarde.
- Un réglage de plus, `mail_reply_address` (facultatif), porté jusqu'à
  `MailService` : un message qui ne nomme pas sa propre adresse de
  réponse prend celle du site.
- La sous-page **Authentification** (`/config/courrier-sortant/
  authentification`) : les quatre adresses éditables, le tableau des
  quatre rôles, la vérification DNS et l'aller-retour.
- Le **tableau de bord** à la racine de la section ; les fournisseurs
  passent sous `/fournisseurs`. Trois lignes essentielles, les options
  avancées listées dessous avec leur état, et la phrase sur les
  indésirables en bloc à part.
- `DnsVerifier::checkSpfForHosts()` : le SPF doit autoriser *tous* les
  relais actifs, pas seulement le premier.
- `Core\Mail\Feedback` — `ReturnPathVerifier`, `ReturnProbe`,
  `ReturnProbeRepository`, `ReturnState`, `ReturnPathConsumer` — et la
  table `mail_return_probes` : l'aller-retour réel, avec ses trois états
  et sa dépendance nullable au module « Courrier entrant » (D2).
- L'assistant d'installation cesse d'éditer l'identité de courrier après
  la première passe et pointe vers la sous-page ; le panneau DNS n'y est
  plus rendu.
- Un sujet d'aide de plus, `courrier-sortant-authentification`.

### Décisions prises seul

**La vérification DNS est un POST suivi d'une redirection, pas un
chargement de page.** L'assistant la faisait en AJAX ; ici elle est une
action explicite, sur le même patron que `/config/maintenance/update/
check-now` — elle sort sur le réseau *et* écrit ce qui revient, ce qui
n'a sa place ni l'un ni l'autre sur un GET. Et elle n'est pas lancée à
l'ouverture : un `dns_get_record()` sur un résolveur qui ne répond pas
prend le temps qu'il prend, et cette page est précisément celle qu'on
ouvre quand le courrier ne part déjà plus.

Un premier jet l'avait faite en `GET ?dns=1`, en se disant qu'un GET qui
ne fait que mettre en cache une lecture est inoffensif. Il l'est ; mais le
dépôt avait déjà tranché la question ailleurs, et une deuxième réponse à
la même question est une divergence, pas une nuance.

**Ce que la vérification a vu est retenu en entier**, valeurs suggérées
comprises, et pas seulement en trois booléens. Deux raisons, dont la
seconde n'est apparue qu'en écrivant la redirection. La première : sans
mémoire, le tableau de bord n'a que deux options, mentir (« tout va
bien ») ou interroger le DNS à chaque affichage ; l'état **daté** est la
seule forme honnête, « au 12/09, le SPF ne figurait pas » se vérifiant là
où « le SPF ne figure pas » ne se vérifie pas. La seconde : les
enregistrements proposés sont ce que la personne est *en train de
recopier* chez son registraire, et les perdre au rechargement suivant
serait les perdre au milieu de la copie.

**Le SPF est vérifié contre toute la chaîne.** Le roadmap ne le demande
pas, mais déménager la vérification à côté des fournisseurs sans le faire
aurait produit un écran faux dès le premier jour : `DnsVerifier` ne
connaissait que le `smtp_host` historique, et IT-01 a donné au site une
liste ordonnée de relais. Un SPF qui ne nomme que le premier fait échouer
exactement les messages que le repli devait sauver.

**L'aller-retour porte sur l'expédition et la réponse, pas sur les
rapports DMARC.** Personne n'écrit jamais à l'adresse des rapports : ce
qui y arrive est un rapport machine, et IT-06 répondra « les rapports
arrivent-ils » en regardant les rapports eux-mêmes plutôt qu'en écrivant
à la boîte.

**Le consommateur du cœur ne revendique rien.** Un message qu'il
reconnaît est consigné puis rendu avec `AnalysisResult::nothing()` :
aucune liste de tri ne gagne une ligne pour un message que le site s'est
envoyé à lui-même, et la rétention ordinaire du courrier non rattaché
l'emporte. L'autre voie — le rattacher pour que
`Api\MessageRetentionPreference` puisse en jeter le corps — n'achetait
rien : ce corps est une phrase française que ce site a écrite, sans
aucune donnée personnelle à protéger.

**Le sélecteur DKIM suit les adresses ; la clé DKIM reste dans
l'assistant.** La sous-page affiche la clé publique et ne la régénère
pas : une seule page reste capable de le faire, et c'est la règle qu'on
voulait.

### Écarts entre le document et le dépôt

**Le piège SPF était déjà évité, et par accident.** Le roadmap demande de
vérifier que `checkSpf()` regarde le bon domaine. Il le regarde :
l'assistant dérive le domaine de `mail_from_address`, et `MailService`
force `$mail->Sender = $this->fromAddress` — donc l'enveloppe et le
`From:` portent toujours le même domaine. Mais **rien ne le disait et
rien ne le testait**, et la sous-page ajoutait justement deux adresses
(réponse, rapports DMARC) qu'il aurait été naturel de prendre pour le
domaine SPF. `MailIdentity::spfDomain()` nomme la règle et
`MailIdentityTest` l'épingle contre le vrai `MailService`, override de
`From` compris.

**Un vrai défaut voisin, trouvé en chemin, et non traité ici.** Avec un
`fromAddressOverride` sur un autre domaine — ce que le sectionnement
d'expéditeur du publipostage permet — le `From:` et l'enveloppe divergent,
et la signature DKIM porte toujours le domaine du site : DMARC échoue
alors des deux côtés, alignement SPF comme alignement DKIM. Ce n'est pas
le piège que ce document nomme, et le corriger suppose de décider ce
qu'un envoi « au nom de » doit faire — ce qui appartient à l'itération qui
touchera le publipostage. Noté ici pour ne pas être redécouvert.

**`mode=smtp` avec un hôte vide donnait un feu vert.** L'ancien
`checkSpf()` cherchait la chaîne `a:` dans l'enregistrement dès que
`$smtpHost` n'était pas `null` — or `SetupController` lui passe `''`
quand le champ est vide, jamais `null`. N'importe quel enregistrement
portant un seul mécanisme `a:` satisfaisait donc la recherche, sur un
hôte que personne n'avait nommé. Corrigé par la même passe qui introduit
la liste.

### La relecture, et ce qu'elle a coûté

**Un paramètre inséré au milieu d'un constructeur n'est pas un ajout.**
`replyAddress` se lit le mieux à côté des autres adresses de
`MailService` ; il y a été mis, et plusieurs appelants positionnels ont
aussitôt donné un entier à `$smtpHost`. Il est maintenant le dernier
paramètre, et le docblock dit pourquoi cette place-là — sinon la
prochaine relecture le déplacera pour la même raison de lisibilité.

**Un réglage que la page enregistre doit être déclaré au démarrage.**
`SettingService::set()` refuse une clé que rien n'a enregistrée, et le
test de la page construit ses propres enregistrements — il ne pouvait
donc pas voir l'oubli. `testEveryAddressThePageSavesIsDeclaredAtBoot()`
lit `public/index.php` plutôt que sa propre liste. C'est la même leçon
qu'en IT-02 sous un autre angle : **ce qu'un test construit lui-même, il
ne le vérifie pas**.

**Le consommateur du cœur devait être inscrit dans deux registres, pas
un.** Celui du planificateur est celui qui appelle `analyze()` ; celui de
`public/index.php` est celui que l'écran de configuration des boîtes lit
pour savoir à qui une boîte peut être ouverte. Inscrit dans le seul
premier, la vérification aurait été impossible à activer — et l'écran
n'aurait proposé aucune case à cocher pour dire pourquoi.

**L'ordre de construction a déplacé l'enregistrement du contrôleur.**
`ReturnPathVerifier` a besoin de la passerelle `inbound_mail`, qui
n'existe qu'après le bloc du module ; `OutboundMailController` était
construit bien avant. Il est maintenant enregistré après ce bloc, avec le
commentaire qui dit que c'est un fait d'ordonnancement et non une
dépendance du cœur au module — l'autre solution, une fermeture paresseuse,
aurait caché ce fait derrière de l'indirection.

**Une date lue avec le constructeur nu répond *maintenant*.** Le cliquet
`StoredDateReadingRatchetTest` a attrapé quatre lectures, dont celle de
la mémoire DNS : une valeur tronquée aurait daté d'un coup une
vérification qui n'a jamais eu lieu.

**Une sonde ne passe jamais par la file de report.** `MailService` sait
différer un message quand toute une voie est épuisée (D9) — et une sonde
différée n'a rien dit à personne : elle lirait « en attente », puis
« jamais arrivé » quelques heures plus tard, et enverrait le lecteur
chercher du côté du chemin de retour quand le problème était le transport.
Elle part par le clone sans file qu'IT-02 avait introduit pour la vidange
(`withoutDeferral()`). Refusé maintenant est une réponse utilisable ; mis
en file maintenant n'en est pas une.

### Les deux exigences transverses

**Le paquet de support** gagne deux sections : « Authentification du
domaine » — les deux domaines, leur alignement, le sélecteur, et les
verdicts DNS **retenus avec leur date** — et « Vérification des retours »,
par rôle. Rien n'y porte d'adresse : un nom de domaine est un serveur, une
adresse est une personne, et ce fichier part chez un tiers. Le collecteur
reçoit le *dépôt* des sondes et non le vérificateur, délibérément : un
paquet de support ne doit jamais pouvoir *envoyer* une sonde pendant qu'on
l'assemble, et un collecteur qui ne peut pas atteindre `launch()` ne se
laissera pas convaincre de le faire par une modification ultérieure.

**Le journal** gagne `mail_identity_changed`, en `security` : changer d'où
part le courrier du site est une décision de sécurité même prise de bonne
foi — une adresse d'expédition qui pointe ailleurs, ce sont tous les liens
de connexion qui pointent ailleurs. L'entrée nomme **les rôles modifiés,
jamais la valeur**, comme `member_email_added` ne porte que `member_id` ;
et une page enregistrée deux fois n'écrit rien la seconde fois, parce
qu'une décision n'a eu lieu qu'une fois. `mail_return_probe_sent` et
`mail_return_probe_received` complètent la ligne « Vérification des
retours : résultat » du tableau.

**Et la leçon d'IT-02 a été appliquée avant de se répéter.** Trois
dépendances de cette itération ont exactement la forme qui avait produit
deux mécanismes morts en production : une passerelle nullable, une clé de
réglage fusionnée à la main dans `$secrets` à chaque point d'entrée, deux
arguments de collecteur. Toutes les trois échouent en silence — la plus
discrète étant la passerelle : avec `null`, chaque état lit « vérification
impossible », **ce qui est aussi la réponse honnête** sur une installation
sans le module, donc l'écran aurait eu l'air juste partout et aurait été
faux là où le module est actif. `OutboundMailWiringTest` lit les racines
de composition et épingle les trois ; sa première assertion a été vérifiée
en cassant délibérément le câblage, parce qu'un test de câblage qui ne
tombe pas est un test qui ne sert à rien.

Un troisième nettoyage est venu de là : la mémoire DNS était analysée dans
le contrôleur **et** dans le collecteur, deux fois le même `json_decode`
et les mêmes trois booléens à trois états. `Core\Mail\DnsCheckMemory` la
porte maintenant seule — et au passage le collecteur cesse d'aller
chercher une constante sur un contrôleur pour lire un réglage, ce qui
était deux couches de travers pour un seul blob JSON.

### Ce que la relecture Claude a trouvé, et que rien d'autre n'aurait vu

**La vérification s'autorisait des boîtes qui ne lui étaient pas
ouvertes.** `isPossible()` comptait les boîtes *activées*
(`listMailboxSummaries()`), là où ce qui compte est les boîtes ouvertes à
*ce consommateur* (`probeAddressesFor()`). Une portée est `inert` tant que
le super-admin n'a rien ouvert : sur une installation neuve avec le module
actif, la sonde partait, n'était jamais proposée à `ReturnPathConsumer`,
et lisait « jamais arrivé » six heures plus tard — **la fausse alerte
exacte que l'aller-retour existe pour éviter, produite par
l'aller-retour**. Le docblock de `probeAddressesFor()` donne d'ailleurs
cette raison mot pour mot ; je ne l'avais pas lue.

Et la branche qui aurait dit quoi faire, `isCollectingWithoutScope()`,
était **démontrablement inatteignable** : elle posait la même question que
`isCollecting()`. La seule phrase actionnable de l'écran ne s'affichait
jamais.

**Mes doubles de test cachaient le défaut, et pas par hasard.** Ils
répondaient « je relève, et je n'ai aucune boîte » — une combinaison que
le vrai service ne peut pas produire, `isCollecting()` comptant
précisément les boîtes que les résumés listent. Leçon du jour, à ranger à
côté des deux autres : **un double qui ne peut pas exister en production
est un double qui cache le défaut qu'il était censé couvrir.**

**L'adresse de réponse détournait le courrier des sections.** Le
publipostage envoie avec `replyTo = null` et un `fromAddressOverride` —
l'adresse de la section. Avant, pas de `Reply-To`, donc « Répondre »
arrivait à la section. Le jour où quelqu'un remplit le nouveau champ sur
une page qui ne parle pas du publipostage, toutes les réponses des
sections partaient vers l'adresse du site. Une régression dans un module
que cette PR ne touche pas, déclenchée par un réglage d'ailleurs. La
réponse du site répond pour le `From` du site, et pour lui seul.

**Et cacher les champs a cassé deux boutons de l'assistant.** « Envoyer un
test » lisait `.value` sur des `<input>` que je venais de retirer : un
`TypeError` avant `fetch()`, le spinner qui tourne indéfiniment. La
génération de clé DKIM avait le même défaut, avalé par son propre
`.catch()` et affiché en « Erreur réseau » sur une requête qui avait
pourtant réussi. `npm run typecheck` ne peut rien y voir —
`strictNullChecks` est désactivé et le `@type` en JSDoc affirme que
l'élément existe. Trois specs Vitest le couvrent, vérifiées en cassant le
correctif.

Une subtilité au passage : un champ **absent** et un champ **vide** sont
deux réponses différentes côté serveur. `mailSecretsUnderTest()` reprend
la valeur stockée pour une clé que la requête ne porte pas, et prend un
`''` au pied de la lettre. Envoyer une chaîne vide aurait testé l'envoi
sans adresse d'expédition — ce que PHPMailer refuse net.

**Et un rapport *sur* la sonde comptait comme la sonde.** `claim()`
reconnaissait un retour à la seule présence de la clé dans le sujet. Or
une notification de non-remise cite le sujet du message qu'elle n'a pas pu
livrer — « Undeliverable: Vérification des retours RET-… » — et elle part
vers l'expéditeur d'enveloppe, qui sur ce site est toujours l'adresse
d'expédition, donc très souvent une boîte relevée. Adresse de réponse
inexistante ⇒ le rebond revient dans la boîte surveillée ⇒ l'adresse morte
était marquée **« vérifié »**. Le cas d'échec que tout l'aller-retour
existe pour détecter, annoncé comme un succès.

Deux gardes. Le message doit **nommer l'adresse sondée parmi ses
destinataires** — un alias réécrit le destinataire d'enveloppe, jamais
l'en-tête `To:`, donc une sonde délivrée dans une boîte portant un autre
nom porte toujours l'adresse à laquelle elle a été envoyée, ce qui est
précisément le cas que l'aller-retour sert. Et un message venant de
`mailer-daemon` ou `postmaster` est refusé, pour le relais qui met le
destinataire en échec dans le `To:` de sa propre notification.

Volontairement étroit : reconnaître un rebond pour de bon suppose de lire
un `multipart/report` et ses codes d'état, ce qui est le sujet d'IT-05. Ce
qu'il faut ici est seulement « ceci n'est pas mon message qui revient ».

**Une deuxième relecture, et deux fois le même genre de défaut : un état
manquant traité comme un état sain.**

Le tableau de bord appelait « Authentification du domaine » verte sans
aucune clé DKIM. La ligne ne retenait que les lectures explicitement
fausses (`array_filter(..., fn ($v) => $v === false)`), or
`DnsCheckMemory::state()` répond `null` — et non `false` — pour « aucune
clé n'a été générée », parce que ne rien publier n'est pas publier quelque
chose de faux. SPF publié plus aucune clé tombait donc dans le cas « ok »,
avec « 1 enregistrement en place », pendant que la sous-page
Authentification affichait « Clé DKIM requise » **pour la même lecture
stockée**. Deux écrans, une source, deux verdicts opposés : celui qu'on
lit en premier est celui qui rassure. Sans clé, le site ne signe rien du
tout et une bonne part des destinataires classera ses messages en
indésirables — la ligne dit maintenant `missing`.

Et un envoi qui échoue effaçait ce qu'on savait déjà.
`ReturnProbeRepository::issue()` supprime la ligne existante avant
d'insérer la nouvelle — une ligne par adresse, c'est voulu. Elle était
appelée avant `send()` : un relais qui hoquette, et une adresse
« vérifiée » il y a une heure repartait à zéro, sans rien pour la
restaurer. L'ordre est désormais l'inverse, et il est porteur **dans les
deux sens** : écrire après l'envoi ouvre en théorie la course inverse (un
retour réclamé avant que sa ligne existe), mais cette course-là passe par
une remise SMTP et un relevé de boîte, quand la fenêtre ouverte ici se
compte en microsecondes entre le retour de `send()` et l'instruction
suivante. Une perte certaine échangée contre une perte impossible.

Les deux correctifs sont épinglés par un test vérifié en le cassant.

**Et une troisième passe, qui a trouvé le défaut le plus coûteux des
trois : un relevé DNS qui survit à ce qu'il décrit.**

Un relevé porte sur **un domaine et un sélecteur**, pas sur « le site ».
Vérifiez `ancien.be`, obtenez un vert, changez l'adresse d'expédition pour
`nouveau.be` — et le tableau de bord continuait d'afficher la coche verte
et ses « N enregistrements en place » pour une zone que personne n'a
jamais interrogée. La sous-page proposait en prime les enregistrements de
l'ancien domaine, ceux-là mêmes qu'on recopie dans le formulaire d'un
registrar.

Le correctif ne vide pas la mémoire au moment d'enregistrer, alors que
c'était la forme la plus courte. Un relevé jeté à l'enregistrement est un
relevé perdu pour de bon — y compris les valeurs que quelqu'un était en
train de recopier — et l'adresse peut bouger sans passer par ce
formulaire, l'assistant d'installation l'écrit aussi. `DnsCheckMemory`
sait désormais dire s'il **décrit encore** l'identité configurée
(`describes()`), et les trois lecteurs — tableau de bord, sous-page
Authentification, paquet de support — passent par là. Une règle de
péremption qui vit dans un seul appelant est une règle que les deux autres
n'ont pas.

Le tableau de bord distingue « jamais vérifié » de « ce relevé ne dit plus
rien » : ce sont deux consignes différentes pour celui qui lit.

**Le SPF comparait des octets là où la RFC compare des mécanismes.** Les
noms de mécanismes et les domain-specs sont insensibles à la casse
(RFC 7208 §4.6.1), et `+a:hôte` **est** `a:hôte` — le `+` est le
qualificateur par défaut, et c'est la forme qu'écrivent les générateurs
cPanel/WHM, précisément l'hébergement mutualisé que visent les fixtures de
ce fichier. Un domaine correctement configuré était donc annoncé
« Manquant ou incomplet », et la valeur proposée ajoutait un `a:` en
double — un enregistrement qui marchait poussé d'une résolution DNS vers
la limite de dix de la §4.6.4. Les trois autres qualificateurs restent
distincts : `-a:hôte` dit le contraire de `a:hôte`, et les confondre
annoncerait comme autorisé un relais explicitement refusé.

**Du français dans une charge utile stockée.** `journalAddressChange()`
écrivait `'expédition'`, `'réponse'`, `'rapports DMARC'` dans le `context`
du journal. Le `context` est imprimé tel quel dans un bloc JSON : c'est de
la donnée, pas de l'interface, et AGENTS.md la veut en anglais pour la
même raison qu'il veut les noms de colonnes en anglais. `MailIdentity`
nommait déjà les quatre rôles ; un second vocabulaire, français, pour
trois d'entre eux était une seconde chose à tenir en phase.

**Et le DELETE + INSERT de `issue()` n'était pas une transaction**, sur une
colonne `UNIQUE`. Rien n'empêche de cliquer deux fois sur « Lancer la
vérification », et `public/index.php` relâche le verrou de session avant
le dispatch justement pour que deux requêtes d'un même navigateur ne se
mettent pas en file. Entrelacées : DELETE, DELETE, INSERT, INSERT, et le
second insert heurte la clé. Prises ensemble, elles ne peuvent plus
s'entrelacer. `verifyReturns()` attrape désormais ce qui remonte, comme
les autres écritures de ce contrôleur — une page de diagnostic qui répond
par l'écran d'erreur générique est une page de diagnostic qui a cessé de
diagnostiquer.

Un test par correctif, chacun vérifié en cassant le correctif. Au passage,
la fixture du collecteur n'enregistrait pas `dkim_selector` : elle
décrivait une installation qui ne peut pas exister — la leçon du double
impossible, une troisième fois.

**Une alarme qui ne pouvait pas sonner.** `isAligned()` promettait de dire
si le domaine du SPF et celui de la signature DKIM divergeaient. Or
`spfDomain()` vaut `domainOf(envelopeSender())`, `envelopeSender()` vaut
`fromAddress`, et `dkimDomain()` vaut `domainOf(fromAddress)` : la même
expression écrite deux fois. La méthode répondait donc « une adresse est
configurée » sous un nom qui promettait autre chose, l'avertissement
« Ces deux domaines diffèrent : DMARC échouera » de la sous-page ne
pouvait jamais s'afficher, et le paquet de support annonçait
`alignés : oui` sur toute installation ayant jamais existé.

Les trois disparaissent. Une alarme qui ne peut pas sonner est pire que
pas d'alarme : elle se lit comme une vérification que quelqu'un fait. Ce
que l'invariant dit vraiment est écrit là où il est vrai — le docblock de
`dkimDomain()` — et épinglé par un test qui compare les deux domaines sur
quatre identités, adresse de réponse et adresse DMARC chez d'autres
opérateurs comprises. Le seul cas qui les ferait diverger pour de bon est
l'envoi « au nom de » d'une section, alors porté en « Reporté » : c'est
l'itération du publipostage qui a donné à ce contrôle quelque chose à
comparer, et #418 l'a écrit là où il porte — sur l'adresse d'une section,
jamais sur l'identité du site.

**Et deux messages de commit rédigés en anglais**, alors qu'AGENTS.md
§ Langue est explicite : tout ce qui est écrit *à propos* d'un changement
est en français, y compris ce qui accompagne chaque enregistrement, sans
autre exception que la réponse sur un fil de relecture. Tout le reste de
cette PR est en français ; ces deux-là étaient les seuls écarts. La règle
est facile à énoncer et facile à rater dans le même fichier — le code et
ses commentaires en anglais, ce qui raconte le changement en français — et
la rater deux fois de suite après l'avoir tenue cinq fois est le genre de
dérive qu'aucun test ne rattrape.

**Et la même faute une fois de plus, à l'endroit le plus visible : « je
ne peux pas répondre » compté comme « tout va bien ».**

`checkSpfForHosts()` annonçait un SPF « en place » pour **n'importe quel**
`v=spf1` dès que la liste des relais était vide : la boucle qui aurait pu
l'infirmer ne tourne pas. Or la liste est vide sur toute installation sans
relais configuré — l'envoi local, qui est le réglage par défaut. Une unité
dont les boîtes sont chez un hébergeur et le site chez un autre publie
typiquement `v=spf1 include:spf.protection.outlook.com -all`, qui **fait
échouer durement** les messages partis du serveur web ; le tableau de bord
affichait une coche verte et « N enregistrements en place ».

Le dire pour de bon supposerait d'évaluer l'adresse du serveur contre
l'enregistrement entier, récursion des `include:` comprise — un évaluateur
SPF, pas cette classe. La réponse est donc `unverifiable`, troisième
manière de ne pas savoir, qui rejoint `key_missing` et `not_requested`
dans le `null` de `state()`. Sans aucun enregistrement, en revanche, la
réponse reste « absent » : rien n'autorise rien, et l'établir ne demande
aucune liste de relais.

Le corollaire était plus grave que le cas nominal. `sendingHosts()`
rattrape ses propres échecs et rendait `[]` — donc une table des
fournisseurs illisible produisait exactement la liste vide ci-dessus, et
la ligne SPF passait au vert **sur la foi d'une requête qui avait
échoué**. Un échec qui se lit comme un succès est pire qu'un échec. La
méthode rend maintenant `null` dans ce cas, et l'écran distingue les deux
phrases : « aucun relais n'est actif » et « la liste des relais n'a pas pu
être lue » n'envoient pas au même endroit.

Deux tests portaient le défaut dans leur nom — « an existing record is
enough » — et c'est le signe qui aurait dû alerter : un test qui affirme
qu'une absence de question vaut une réponse. Ils disent maintenant
l'inverse, avec la raison.

Au passage, le `tearDown()` du test du contrôleur ne nettoyait pas
récursivement : le premier test à générer une clé DKIM laissait son
répertoire temporaire derrière lui, et ne le disait que par un
avertissement PHP que personne ne lit.

**Et deux trous dans `describes()` lui-même** — la relecture est allée
regarder le correctif de la veille, ce qui était la bonne idée.

Un relevé porte aussi sur **l'adresse de rapport DMARC** : le verdict de
`checkDmarc()` est une fonction directe d'elle, puisqu'il cherche
littéralement `rua=mailto:{cette adresse}`. Changer l'adresse de A vers B
laissait donc « publié » affiché pour un enregistrement qui nomme A. Le
relevé garde maintenant une **empreinte** de l'adresse — la comparaison ne
demande que « pareil ou pas », et le blob porte déjà l'adresse une fois,
dans la valeur `expected` que l'opérateur recopie chez son registraire ;
en stocker une seconde copie aurait fait un deuxième endroit à tenir à
jour.

Et il porte sur **la clé DKIM**, que `describes()` ne peut pas voir :
le relevé contient la clé contre laquelle il a été pris, et rien en lui ne
peut nommer celle en service aujourd'hui. Seul le code qui change la clé
sait qu'elle a changé. Après une régénération, le `p=` publié contient
l'ancienne clé, donc **toutes** les signatures échouent — pendant que le
relevé annonçait encore `dkim.exists: true`, sur les trois écrans à la
fois puisqu'ils passent tous par la même porte.

C'est exactement la forme contre laquelle ce chantier s'était prémuni dans
`ReturnProbeRepository` : « une remise à zéro écrite comme une méthode est
une remise à zéro qu'on oublie d'appeler depuis le deuxième endroit ». Là
c'était évitable en indexant l'état sur l'adresse. Ici ça ne l'est pas — il
faut donc l'appeler, aux quatre endroits qui touchent la paire de clés, et
`DkimKeyChangeForgetsDnsTest` échoue si un cinquième apparaît sans
l'appel. La règle est **absolue**, sans liste d'exemptions à tenir en
phase : `forgetDnsReading()` avale son propre échec, donc les deux chemins
qui tournent pendant qu'on installe ou qu'on démonte peuvent l'appeler
aussi sûrement que les deux qui tournent sur un site vivant. Un `forget()`
et non un drapeau de péremption, parce qu'après un changement de clé
l'enregistrement publié n'est pas seulement invérifié, il est **faux**, et
la valeur à recopier est la nouvelle.

Un test à moi a d'ailleurs pris en défaut un commentaire à moi : j'avais
justifié l'empreinte par « le blob ne doit pas porter d'adresse », ce qui
est faux — il en porte une, nécessairement, dans `expected`. Le
commentaire dit maintenant la vraie raison.

**À l'œil du mainteneur, et volontairement pas ouvert en ticket public.**
`ConfigurationParametersCollector` verse dans le paquet de support la
valeur courante de **tous** les réglages, ne masquant que ceux de type
`secret` — dont il note lui-même qu'aucun n'existe encore. Les adresses de
configuration du site (`mail_from_address`, `dmarc_report_email`, et
désormais le relevé DNS qui reprend la seconde dans `expected`) y
figurent donc en clair, alors que `OutboundMailCollector` se donne
justement pour règle de n'en porter aucune. Ce n'est pas une régression de
cette itération — les deux réglages y étaient déjà — et ce sont des
adresses de service, pas de membres ; mais les deux collecteurs appliquent
deux règles opposées au même fichier, et cela mérite un arbitrage.

### Reporté

- ~~L'alignement DMARC d'un envoi « au nom de » (ci-dessus), à l'itération
  qui touchera le publipostage.~~ **Traitée dans #418**, et le contrôle
  retiré ici est revenu à l'endroit où il a enfin quelque chose à comparer :
  `MailIdentity::canAlignFrom()` répond pour l'adresse d'une section, pas
  pour l'identité du site — où les deux domaines ne pouvaient pas diverger.
  L'arbitrage du ticket est une **substitution, pas un refus** : le message
  part de l'adresse du site, au nom de « Baladins (Unité X) », avec
  l'adresse de la section en « Répondre à ». Et il est annoncé aux deux
  endroits où il se configure — sous le champ de Correspondances Desk et
  dans la liste d'Authentification — parce que la mesure faite le
  24 septembre 2026 dit que Telenet et Yahoo publient `p=reject` : sans
  cette substitution le publipostage d'une section était refusé partout,
  l'écran entièrement vert, et aucun rapport DMARC ne pouvait le dire
  puisqu'il part vers le `rua=` du domaine du `From:`.
- ~~La régénération de la clé DKIM depuis la sous-page.~~ **Traitée dans
  #336**, qui a tranché comme ce paragraphe l'annonçait : elle est
  maintenant sur « Authentification » et **retirée de l'assistant dans le
  même changement**, si bien que la règle « pas de champ éditable aux deux
  endroits » tient toujours — par déplacement plutôt que par abstention.
  L'arbitrage était le bon endroit : c'est la sous-page qui montre la clé,
  propose son enregistrement DNS et le vérifie, donc la seule qui peut dire
  ce qu'une rotation coûte tant que la zone n'a pas suivi.

## IT-04 — La sonde manuelle

La seule page de ce chantier dont l'instrument est une personne. Aucun
site ne peut voir l'intérieur de la boîte de quelqu'un d'autre : la seule
façon de savoir où arrivent les messages est d'en envoyer un et d'aller
regarder. Tout le reste de l'écran découle de ça.

### Livré

`/config/courrier-sortant/sonde` envoie un message **bâti comme un vrai
envoi de l'unité** — cadre `email/base.html.twig`, expéditeur affiché,
signature DKIM, les deux moitiés du multipart — vers une destination
libre, **par un fournisseur choisi et par lui seul**, sur une voie
choisie, « Masse » par défaut. Un code court dans le sujet, à chercher
dans une boîte encombrée. Le verdict — réception, indésirables, jamais
reçu — est saisi à la main et consigné avec sa date, sa destination, son
fournisseur et sa voie.

Le paquet de support gagne sa section « Sondes de délivrabilité », et le
journal deux entrées (`mail_probe_sent`, `mail_probe_verdict`). Nouveau
sujet d'aide, nouvel onglet dans le rail, trois routes en `superadmin`,
une table `mail_probes` (58 tables).

### Décisions prises seul

**Pas de repli, et c'est la fonctionnalité.** `MailTransportChain`
parcourt une voie jusqu'à ce que quelqu'un prenne le message, ce qui est
exactement juste pour du vrai courrier et exactement faux ici : à la
question « est-ce que mes messages arrivent quand ils partent par
celui-ci », un message parti discrètement par un autre relais répond à
côté. Toute la valeur de l'historique tient à ce que chaque ligne nomme
le relais par lequel le message est *réellement* parti. Un relais qui
refuse fait donc échouer la sonde, bruyamment — et le quota, le
coupe-circuit et la réserve ne sont pas consultés non plus : ils
protègent le vrai courrier d'un relais en difficulté, et un diagnostic
est le seul message qui veut rencontrer la difficulté.

Le compteur d'envoi est incrémenté quand même : une sonde est un vrai
message sur un vrai relais, et l'allocation du jour en a vraiment une de
moins.

**Le fournisseur est conservé par son nom autant que par son id.** Un
relais supprimé six mois plus tard emporterait sinon la preuve de ce
qu'il a fait, et la ligne se lirait « indésirables via … » avec un blanc
là où était la réponse. Pas de clé étrangère non plus, pour la même
raison : supprimer un fournisseur ne doit ni effacer cette histoire ni
être refusé à cause d'elle.

**La destination est chiffrée et n'a pas d'index aveugle.** Rien ne
cherche une sonde par adresse — l'écran liste les derniers essais et le
verdict s'enregistre par id. Un index aveugle ajouté « au cas où » est
une empreinte déterministe d'une adresse conservée pour une question que
personne ne pose.

**Et elle est montrée à l'écran, contrairement à partout ailleurs.** Ce
n'est pas une contradiction : c'est l'adresse que l'opérateur a tapée une
minute plus tôt, et la comparaison pour laquelle la table existe — même
destinataire, deux relais, deux verdicts — ne se fait pas sans elle. Elle
reste hors du journal et hors du paquet de support, qui sont lus
ailleurs et conservés bien plus longtemps.

**« Ne le sortez pas des indésirables » est à l'écran, pas dans l'aide.**
C'est la seule consigne capable d'invalider toutes les mesures suivantes,
et la seconde où quelqu'un s'apprête à la transgresser est celle où il
lit les boutons de verdict. Une règle qui ne vit que dans la
documentation est une règle lue après la faute.

**Aucune cadence périodique, et l'absence est écrite sur l'écran.** Le
document prévoit une cadence hebdomadaire en option, désactivée par
défaut. Je ne l'ai pas livrée : un réglage désactivé par défaut est un
réglage qu'on active, et la garantie qui compte — que l'instrument ne
devienne pas la cause de ce qu'il mesure — vaut mieux comme impossibilité
que comme défaut. Un test (`testNothingButARequestCanSendAProbe`) échoue
si un gestionnaire de tâche apprend à en envoyer une. La carte « Pourquoi
pas d'envoi automatique » dit pourquoi, parce qu'une fonctionnalité
absente sans explication se lit comme un oubli que quelqu'un comblera
obligeamment.

### Écarts entre le document et le dépôt

**Le bump de version pour un changement de `schema.sql` n'existe plus.**
Le document de chantier le demande ; AGENTS.md (§ Architecture, dernier
point) dit l'inverse depuis que `ModuleManager` a cessé de conditionner
l'application du schéma à une comparaison de versions — c'était une règle
que rien n'appliquait, et qui produisait de vraies erreurs `Unknown
column` en production. Le schéma déclaré entier est migré comme un tout.
J'ai suivi AGENTS.md, qui est la règle non négociable du dépôt.

**Le contrat exact : « bâti comme un vrai envoi », pas « identique ».**
La différence tient en un en-tête, et elle est nommée plutôt que
sous-entendue — un mot absolu dans une documentation est un mot que
quelqu'un cite six mois plus tard contre le code. Un vrai
publipostage porte l'en-tête sous sa forme URL à un clic, construite avec
le jeton du destinataire — qu'une sonde n'a pas, et un lien fabriqué qui
répondrait 404 serait pire que rien. L'omettre n'est pas neutre non plus :
les destinataires le pèsent, donc une sonde sans en-tête serait plus
légère que le publipostage qu'elle représente, sur exactement le signal
qu'on mesure. La forme `mailto:` est un canal de désinscription réel — il
arrive à l'unité — et c'est l'approximation honnête la plus proche. C'est
donc « presque identique », et c'est écrit ici plutôt que passé sous
silence.

### Le défaut que le test a trouvé en se bloquant

`MailProbeSender` construisait `new PhpMailerTransport()` pour le
transport sous la couche épinglée. La sonde contournant la chaîne, elle
contournait du même coup **le transport que l'installation utilise
vraiment** : sur un site faisant tourner le transport de capture de
`test_tools` — dont tout le rôle est d'assembler les messages sans les
envoyer — la sonde aurait mis du vrai courrier sur le fil, depuis le seul
écran dont le métier est d'être honnête sur ce qui part.

Le symptôme a été un test qui ne rendait pas la main : il composait vers
un vrai serveur SMTP. `MailTransportFactory::build()` rend désormais le
transport qu'il a résolu, `MailProbeSender` le prend en dépendance
**obligatoire** — un défaut ici serait la décision de la racine de
composition prise silencieusement au mauvais endroit — et trois
assertions de câblage l'épinglent, vérifiées en les cassant.

C'est la même leçon que celle d'IT-02, une quatrième fois, sous un
nouveau déguisement : ce n'était pas une dépendance oubliée dans la
racine, mais une dépendance que la classe s'était fabriquée elle-même
pour ne pas avoir à la demander.

### La couverture qui manquait, et ce qu'elle cachait

La porte qualité de SonarCloud a refusé la PR à **66,0 % de couverture
sur le code neuf** (seuil : 80 %), et la relecture Claude a nommé la même
chose d'un autre côté : AGENTS.md demande, pour chaque route de
contrôleur, **et** un test d'intégration sur la réponse **et** la
frontière RBAC. Les trois routes de la sonde n'avaient que la seconde
moitié.

Ce n'était pas une exigence bureaucratique. Le bloc sonde du contrôleur
— les trois actions, le rendu, les deux projections — n'était couvert par
**aucune** ligne : ni le message de succès qui porte le code, ni la
distinction `warning`/`error` qui est toute la raison d'être de
`MailProbeNotRecordedException`, ni la page d'une installation sans
sonde. Quinze tests d'intégration plus tard, le bloc est couvert à 100 %,
et le code neuf de la PR à **98,8 %**.

Trois de ces quinze ont trouvé quelque chose :

**Un décor impossible, une cinquième fois.** Mon test du jeton périmé
passait un jeton mort dans le corps de la requête tout en laissant le
jeton valide dans `$_POST` — or `guardCsrf()` regarde aussi les
superglobales, donc la requête était acceptée. Ce n'est pas une session
expirée, c'est un état qu'aucune requête ne peut produire ; un refus
prouvé contre lui n'aurait rien prouvé. Le test vide `$_POST` d'abord, et
tombe alors correctement quand on retire la garde.

**Une garde qui ne pouvait pas être atteinte.** `headersFor()` refusait
de bâtir `List-Unsubscribe` quand l'adresse d'expédition était vide —
sauf que cette adresse *est* le `From`, donc PHPMailer refuse le message
bien avant l'assemblage des en-têtes. Une branche où aucune requête ne
peut entrer. Elle est retirée, et le test dit ce qui se passe vraiment :
sans adresse d'expédition, la sonde est refusée plutôt qu'envoyée de la
part de personne — et le refus ne cite aucune adresse.

**Une méthode que personne n'appelait.** `MailProbe::isPending()` n'avait
aucun appelant : la page filtre en SQL, par `MailProbeRepository::
pending()`. L'écrire avait l'air prudent ; la couvrir d'un test aurait
été fabriquer de la couverture au lieu de la gagner. Elle est retirée.

Le reste — journal indisponible, compteur d'envoi indisponible, table des
sondes illisible, fournisseur inconnu, verdict inconnu, sonde disparue,
second verdict — sont les branches écrites exprès pour avaler leur propre
échec. Chacune est maintenant tenue par un test **vérifié en le cassant**,
ce qui est la seule manière de distinguer « la branche fait ce qu'il
faut » de « rien n'entre jamais dedans ».

### Reporté

- **`@group database` en docblock ne fait plus rien.** PHPUnit 13 ne lit
  plus les métadonnées des commentaires, et 509 fichiers de tests portent
  encore cette étiquette : elle est décorative. Sans conséquence de
  correction — ces tests tournent bien, dans la suite par défaut — mais
  leur classe affirme une appartenance au job `database-mariadb` qu'elle
  n'a pas. Découvert en vérifiant que mes propres tests tournaient bien
  sur MariaDB. Hors périmètre d'IT-04 : c'est une reprise de 509
  fichiers, à faire d'un bloc et sur sa propre PR. **Suivi en #416.**
- La cadence hebdomadaire optionnelle (ci-dessus), tant que personne ne
  la demande : l'absence est plus sûre que le défaut. **Sans ticket,
  délibérément** : ouvrir une issue pour une fonctionnalité que l'on ne
  veut pas, c'est la faire revenir.
- ~~Le rattachement d'un rebond à une sonde précise.~~ **Livré, #419.** Le
  lecteur de `delivery-status` d'IT-05 appelle `codeIn()` sur le corps du
  rebond et pose sur la ligne de la sonde la **catégorie** et le code d'état
  — jamais le motif verbatim, que `DeliveryStatusReport` lit et jette parce
  qu'il recite l'adresse. Voir le récapitulatif d'IT-05 ci-dessous.

---

## IT-05 — Les rebonds

### Livré

Un rebond (`message/delivery-status`, RFC 3464) arrivant dans une boîte du
courrier entrant est lu, attribué à l'adresse qui a échoué, compté, et au
deuxième échec définitif l'adresse cesse d'être écrite. La personne
concernée est prévenue, voit la raison en français ordinaire sur sa page
d'adresses, et peut remettre son adresse en service elle-même. Le
super-admin dispose d'une page « Rebonds » pour la même levée, parce que
beaucoup de parents ne se connectent jamais.

### Décisions structurantes

**Une ligne par adresse, pas par fiche.** L'adresse d'un parent figure sur
la fiche de chacun de ses enfants ; sans cela « bloquée » serait vrai sur
un écran et faux sur un autre, pour une seule boîte aux lettres. C'est le
raisonnement que `MemberEmailService::unsubscribe()` applique déjà.

**À côté de `status`, jamais dedans** (D19). Les trois valeurs de cette
colonne enregistrent des décisions du **membre** ; le blocage est une
décision du **site**. De là découle la règle d'accès : un super-admin peut
lever un blocage qu'il n'a pas posé lui-même, et ne peut toujours pas
réactiver une adresse qu'un parent a éteinte.

**L'index aveugle partagé, et pourquoi.** `EncryptionService::blindIndex()`
pose la règle : les index comparés entre tables partagent un usage. Celui
des rebonds est comparé à `member_emails`. En face,
`mass_mail_list_addresses` garde son usage séparé — donc le module ne
compare jamais d'index à travers la frontière, il interroge le cœur avec
l'adresse en clair qu'il tient déjà.

### Ce que les tests ont trouvé

**Un « envoi réussi » qui aurait désarmé tous les blocages du site.**
`recordSuccess()` effaçait l'état quand le relais acceptait le message. Or
un relais qui accepte ne prouve rien, et le rebond de cet envoi-là arrive
trente secondes plus tard : le compteur aurait été vidé avant chaque
rebond, jamais deux échecs, jamais un blocage — et silencieusement, puisque
aucun test de la règle de blocage n'envoie quoi que ce soit. « Réussi » ne
peut vouloir dire qu'une chose : n'a produit aucun rebond. Ce n'est
connaissable qu'après coup, donc chaque envoi juge le précédent
(`last_send_at`). Le décalage d'un envoi est inhérent, pas un raccourci.

**Et ce même `recordSend()` n'avait aucun appelant en production**,
découvert en construisant les statistiques par domaine. Toute la logique de
règlement était morte. Câblée dans `SendBatchHandler`, le seul endroit du
site où un message est confirmé remis à un relais pour une adresse nommée.

**Une garde inatteignable, la même qu'en IT-04.** Le service testait « seul
un définitif bloque » ; en le cassant, rien ne tombait, parce que seul le
dépôt incrémente le compteur. Retirée.

**Deux faits d'`inbound_mail` que rien n'écrivait**, vérifiés plutôt que
supposés et désormais épinglés : la partie `message/delivery-status` arrive
dans le corps texte (elle n'a ni nom de fichier ni `Content-Disposition`),
et le drapeau « automatique » de `BulkMailDetector` ne filtre ni le
stockage ni l'analyse. Les casser rendrait le site aveugle aux rebonds sans
qu'aucun test ne rougisse.

### Ce que la relecture a trouvé

**N'importe qui pouvait faire suspendre l'adresse de n'importe quel
membre.** Les deux relecteurs l'ont vu indépendamment. Une boîte surveillée
est, par construction, une boîte où le monde entier peut écrire ; le
consommateur lisait tout corps ayant la forme d'un `multipart/report` et
rien ne rattachait ce rapport à un envoi du site. Deux faux rapports
nommant l'adresse d'un parent la coupaient du site et déclenchaient la
notification qui va avec, sans qu'un seul message soit jamais parti.

La frontière est posée dans le **dépôt** plutôt que dans l'analyseur : un
analyseur reconnaît une forme, il n'a aucun moyen d'établir une provenance,
et l'y mettre aurait donné une garde qui a seulement l'air d'en être une.

La première version de cette garde demandait « avons-nous déjà écrit à
cette adresse ? ». Les relecteurs ont montré, en trois angles distincts,
que c'était trop faible. La règle est donc devenue une phrase :
**un rapport ne compte que si un message est parti depuis le dernier
rapport qui a compté.** Un rebond est une réponse, et une réponse demande
une question plus récente que la réponse précédente. Une table
`mail_send_receipts` retient, par index aveugle et **sans jamais stocker
l'adresse**, la date du dernier envoi vers chaque destinataire ; `record()`
compare cette date au `last_seen_at` de l'état.

Cette phrase remplace quatre gardes :

- une adresse à qui le site n'a jamais écrit n'a aucune preuve, donc rien
  ne peut jamais être enregistré à son sujet ;
- **un seul message nommant deux fois le même destinataire compte une
  fois.** Deux paragraphes séparés par une ligne vide coûtent une ligne à
  écrire, et suffisaient à atteindre le seuil de deux échecs d'un coup :
  la règle « deux événements distincts » était devenue « un message » ;
- **le même message relu compte une fois.** `MailboxSyncService` appelle
  `analyzeAll()` **avant** son contrôle de Message-ID — délibérément, son
  propre commentaire dit qu'une relecture est attendue après une remise à
  zéro d'UIDVALIDITY ou quand un message tombe dans deux dossiers
  surveillés. Un vrai rebond relu bloquait donc en moitié moins d'échecs
  qu'il n'en faut ;
- et **une vieille preuve d'envoi n'autorise qu'un seul rapport**, pas une
  provision sans fin. Sinon, connaître une adresse à qui l'unité a écrit
  un jour — n'importe quel parent, n'importe quel publipostage — suffisait
  à forcer le blocage message après message.

Ce qu'elle ne refuse pas, et c'est tout l'enjeu : envoi, rebond, envoi,
rebond, blocage. Chaque envoi rouvre la porte pour exactement une réponse.

**Et la preuve d'envoi est posée dans `MailService::send()`**, le seul
point par lequel tout message passe. Posée dans la tâche de publipostage
seule, comme au premier jet, une installation sans le module `mass_mail`
n'aurait jamais rien pu bloquer pendant que sa page Rebonds promettait le
contraire — et le rebond le plus probable qui soit, une adresse fraîchement
mal tapée refusée dès son courriel de confirmation, était précisément celui
que le site jetait.

**Un `rowCount()` qui aurait fait tomber un publipostage en plein milieu.**
L'upsert de la preuve lisait `rowCount()` pour savoir si la ligne existait.
Sans `PDO::MYSQL_ATTR_FOUND_ROWS`, que ce site ne pose pas, MySQL compte
les lignes *modifiées* et non les lignes trouvées — le piège que
`SettingRepository::replaceIfUnchanged()` documente déjà pour lui-même.
`last_send_at` est un `DATETIME` : deux messages à la même adresse dans la
même seconde sont la règle, pas l'exception, puisque des frères et sœurs
partagent la boîte d'un parent et qu'un lot les parcourt à la suite. La
seconde écriture est identique, `rowCount()` répond 0, l'INSERT part et
l'index unique lève une `PDOException` que la boucle d'envoi — qui ne
rattrape que `MailException` — aurait emportée hors du lot, à moitié
distribué. L'existence est donc demandée, jamais déduite.

**Et ce défaut-là était invisible à toute la suite.** SQLite, sur lequel
tourne la quasi-totalité des tests, rapporte les lignes *trouvées* qu'un
UPDATE ait changé quelque chose ou non : l'upsert fautif y est correct.
`#[Group('database')]` ne suffit pas non plus — le groupe sert à
sélectionner les tests dans le job CI, il ne bascule aucune connexion. Un
test n'atteint MySQL que s'il ouvre lui-même une connexion depuis
`TEST_DB_*`, comme le font `MigrationRunnerTest` ou `SchemaIntrospectorTest`.
D'où `BounceSendReceiptMysqlTest`, qui se connecte pour de bon, se
*skippe* sans serveur, et commence par vérifier sa propre prémisse : que
ce moteur-ci rapporte bien les lignes modifiées. Cassé-vérifié, il
reproduit exactement l'erreur annoncée (`Duplicate entry … for key
'idx_msr_blind'`).

**Une date d'écran qui vieillissait à l'envers.** La page du membre
affichait « Suspendue depuis le … » à partir de `last_seen_at`, qui avance
à chaque refus — y compris après le blocage, puisque le chemin « adresse
de liste » du module peut encore écrire à une adresse bloquée. `blocked_at`
est écrit une fois. Quelqu'un coupé en mars lisait donc « depuis
aujourd'hui », tous les jours, et contredisait la page du super-admin qui,
elle, retombait déjà sur le bon champ. `MemberPageServiceTest` n'avait
aucune couverture des rebonds : c'est pour cela que rien ne l'avait dit.

**Un envoi qui se jugeait lui-même propre avant d'en avoir eu le temps.**
Le commentaire disait déjà « un envoi doit avoir eu le temps de ne pas
rebondir » ; le code ne vérifiait que l'ordre des dates, jamais le délai.
Or un rebond n'est pas refusé à la porte : le serveur d'en face répond, et
cette réponse attend ensuite le relevé de la boîte, jusqu'à une journée
entière (`MAX_INTERVAL_MINUTES` = 1440). Deux messages vers la même boîte
avant le relevé suivant — deux frères et sœurs partageant l'adresse d'un
parent, résolus dans un même lot, c'est-à-dire précisément le cas pour
lequel cette fonctionnalité existe — et le second déclarait le premier
propre, effaçant la ligne et son compteur. À chaque lot. Le second échec
n'arrivait donc jamais et rien n'était jamais bloqué.
Le test existant ne pouvait pas le voir : son montage bloquait l'adresse
d'abord, donc `recordSend()` sortait au garde `isBlocked()` avant même
d'examiner le règlement.

**Et le premier correctif posait la mauvaise question.** Une fenêtre de
grâce comparée à l'écart entre deux envois consécutifs n'est pas « depuis
combien de temps cet envoi se tait-il ? » : `lastSendAt()` ne retient que
le dernier envoi, donc sur une cadence quotidienne — du courrier
transactionnel, pas une campagne — deux envois ne sont jamais séparés de
deux jours et rien ne se règle **jamais**. Un échec ancien restait alors
sur la ligne indéfiniment, et le rebond suivant, sans rapport et des mois
plus tard, comptait pour un second au lieu d'un premier : l'adresse était
bloquée. Le commentaire qui disait « se tromper en long ne fait que
retarder un oubli » était donc faux pour cette cadence : il l'empêchait.

L'horloge appartient à l'envoi qui l'a lancée, pas à l'intervalle entre
deux : `settling_since` est posé par le premier envoi qui suit le dernier
rebond, laissé tel quel par les suivants, et effacé par tout nouveau
rebond — qui est précisément la réponse que l'horloge attendait. La
colonne n'a coûté aucune migration : la table naît dans cette même PR.

**Et la preuve d'envoi pouvait être fabriquée par la victime d'à côté.**
`addEmail()` accepte n'importe quelle adresse comme ligne `pending` —
c'est ce qu'est revendiquer une adresse — et la confirmation qui suit
partait par le même `send()` qui pose les preuves. Le verrou tombait donc
de « aucun compte nécessaire » à « n'importe quel compte » : revendiquer
l'adresse d'un tiers, déposer un faux rapport, supprimer et revendiquer,
déposer un second, et l'adresse était coupée pour tout le site. Le premier correctif a
ajouté à `send()` un drapeau `countsAsProofOfSend`, faux pour cette
confirmation — et c'était la mauvaise forme deux fois : **une valeur par
défaut de sécurité qui échoue en mode ouvert**, que 42 sites d'appel
devaient penser à poser, et que la file des messages différés perdait au
rejeu puisqu'elle ne la transporte pas. Le relecteur a trouvé les deux :
le jumeau du module `registration`, et trois formulaires publics où un
visiteur anonyme suffisait.

Poser la question à l'**adresse** seule ne suffisait pas non plus, et le
relecteur l'a montré au tour suivant : l'index unique de `member_emails`
étant par membre, un membre peut revendiquer l'adresse **confirmée d'un
autre** comme sa propre ligne `pending`, et la confirmation part alors
vers la victime — dont l'adresse, elle, est bel et bien « sur les
livres ». Un formulaire public suffit tout autant.

Il faut donc les deux, et **oublier l'une ou l'autre échoue du bon
côté** : l'appelant déclare que le site a *choisi* ce destinataire
(`vouchesForRecipient`, **faux tant qu'on ne dit rien**), et `recordSend()`
refuse séparément une adresse que le site ne détient pas. Oubliée, la
déclaration ne coûte qu'un rebond non remarqué ; c'est l'inverse qui
donnait à quelqu'un le moyen de faire couper une adresse. Le rejeu différé
se referme tout seul, puisqu'il ne transporte rien et que ne rien
transporter vaut désormais « non ». Rien de réel n'est perdu : une adresse que
le site ne détient pas est une adresse à laquelle il n'écrira pas non
plus, donc un rebond enregistré contre elle ne protège aucun envoi à
venir. La seule qui échappe à la déduction est l'adresse d'une liste de
diffusion, qui vit dans la table d'un module et qu'un membre du staff a
saisie : ce module s'en porte garant lui-même, à son propre envoi.

**Lever un blocage qui n'existe pas remettait le compteur à zéro.**
`unblock()` écrivait sur `WHERE id = ?` sans exiger que l'adresse soit
bloquée, là où `block()` se garde déjà par la condition miroir. Le bouton
« Réessayer » ne s'affiche que pour une adresse bloquée, mais le bouton
n'est pas la garde : un POST direct — onglet périmé, double soumission, ou
quelqu'un qui essaie — atteignait une adresse à un seul échec et effaçait
son compteur. Répété après chaque rebond, le second échec n'arrivait
jamais : l'unité continuait d'écrire à une boîte morte, sans rien sur aucun
écran pour le dire.

**Et un rebond de plus sur une adresse déjà bloquée envoyait le message
doux.** `$blocking` est l'instant où le blocage est posé, donc faux pour
tous les rebonds suivants ; un échec portant un code *différent* passait
alors le test « déjà dit » et envoyait « un message n'a pas pu être remis
… réactivez l'adresse ci-dessous » à quelqu'un dont l'adresse était en
réalité suspendue pour tout le site — en écrasant au passage
`notified_code`, ce qui rendait l'erreur d'origine à nouveau « neuve ». Une
adresse bloquée n'a plus rien à dire : le membre a déjà été prévenu, et
c'est l'état courant jusqu'à ce que lui ou le super-admin le lève.

**Et la branche « adresse suspendue » du publipostage n'avait aucun test.**
C'est le seul trou que le filtre côté membre ne peut pas couvrir, puisque
`resolveValidAddressesForMassMail()` ne voit jamais une adresse de liste.
Deux tests dans `ListAddressFlowTest`, cassés-vérifiés.

**Le consommateur n'était inscrit que sur un registre sur deux**, et pas
celui qui travaille. Celui de `public/index.php` dit à l'écran de
configuration quelles portées existent ; celui de
`public/scheduler-bootstrap.php` est celui contre lequel la passe de
synchronisation appelle `analyze()`. Un super-admin pouvait donc cocher
« Rebonds » sur une boîte et aucun rebond n'aurait jamais été enregistré —
toute l'itération inerte, sans autre symptôme que le silence. C'est la
cinquième fois de ce chantier que la même leçon revient sous un autre
visage : **une dépendance optionnelle ajoutée à une classe est une
dépendance absente de la racine de composition tant qu'un test ne dit pas
le contraire.** Le test qui l'épingle désormais est celui qui construit
réellement le registre de l'ordonnanceur et compte ses consommateurs, pas
celui qui lit le texte source.

**Posséder une ligne n'est pas prouver qu'on lit la boîte.** `addEmail()`
accepte n'importe quelle adresse syntaxiquement valide comme ligne
`pending` — c'est précisément ce qu'est *revendiquer* une adresse — et
l'index unique est par membre, donc nommer l'adresse d'un autre réussit. Or
l'état de rebond est indexé sur l'adresse, pas sur la ligne : cette
revendication non prouvée affichait la catégorie et les dates de rebond du
voisin, et surtout **levait** le blocage posé sur sa boîte défaillante.
`bounceFor()` et `unblockBounce()` exigent maintenant une preuve de
contrôle — ligne importée de Desk, ou lien de confirmation suivi. Le refus
emprunte le mot d'une adresse inconnue (« Adresse introuvable. ») : nommer
la vraie raison confirmerait à qui demande que l'adresse est connue ici et
suspendue.

### Le silence qui se faisait passer pour un envoi

Trouvé par la relecture Claude, sur le dernier tour, et c'est le défaut le
plus coûteux de l'itération : **la suppression revenait d'une méthode
`void`.**

`MailService::send()` répondait à une adresse suspendue en retournant
normalement. Or c'est exactement ce que fait un envoi réussi — un `void`
qui revient sans lever veut dire « parti » chez tous les appelants. Trois
d'entre eux le lisaient ainsi :

- `BatchDistributionService` (attestations) inscrivait `DeliveryState::Sent`,
  un état *réglé* qu'il ne réessaie jamais. Une famille sur une adresse
  suspendue gardait donc une attestation marquée « Envoyée » pour
  toujours — et le journal de suppression ne porte aucune adresse
  (SECURITY.md §11), donc rien n'aurait permis de la retrouver après coup.
- La fiche membre affichait « Document renvoyé par e-mail » et journalisait
  `member_document_resent`, pour un message que le site avait délibérément
  retenu.
- `NotificationMailer` renvoyait `true`, donc le canal e-mail d'une
  notification était consigné comme porté.

Le correctif est un signal, pas une vérification recopiée chez chaque
appelant : `Core\Mail\SuppressedRecipientException`, sous-classe de
`MailException`. Un appelant qui ne connaît que les échecs d'envoi fait
déjà ce qu'il faut — `NotificationMailer` attrape `MailException` et répond
`false`, ce qui est vrai. Un appelant qui a mieux à dire attrape la
sous-classe : les attestations inscrivent un `DeliveryState::Suppressed`
neuf, et la fiche membre affiche la phrase de l'exception.

**`Suppressed` à côté de `Failed`, et pas dedans.** « Envoi refusé » enverrait
un chef d'unité chez le fournisseur de la famille, qui fonctionne très
bien ; ce qu'il faut, c'est lever la suspension. C'est la même raison qui
avait déjà séparé `NoAddress` de `Failed`.

**La phrase nomme les deux sorties**, parce que son lecteur n'a peut-être
ni l'une ni l'autre : le seul écran qui l'affiche — le renvoi d'un document
depuis la fiche membre — a un plancher `admin`, alors que « Rebonds » est
`superadmin`. Renvoyer un admin vers une page qu'il ne peut pas ouvrir
aurait été pire que se taire, donc la page d'adresses du membre est citée
à côté.

Les deux tests de non-régression ont été vérifiés en cassant le correctif :
sans lui, l'attestation repasse à `Sent` et le bandeau repasse à
`success`. `schema.sql` du module gagne la cinquième valeur et
`module.json` passe en 1.5.0, dans le même changement.

### La notification qui partait chez le mauvais parent

Trouvée par la relecture sur le tour suivant, et c'est la même leçon que la
précédente sous un autre angle : **un second chemin de résolution
ratissait tout le profil.**

Il rassemblait les autres adresses valides de chaque membre portant
l'adresse en échec, pour attraper « une personne, deux adresses, dont une
qui tombe ». Mais `member_emails` accroche les adresses à l'**enfant**, et
le profil d'un enfant porte couramment une adresse par parent — sans
aucune colonne disant laquelle appartient à qui. L'appartenance dont ce
chemin avait besoin n'est pas dans le schéma et ne s'y déduit pas.

Conséquence : la boîte de la mère tombe, et le père reçoit « Une de tes
adresses est suspendue … réactivez l'adresse ci-dessous » à propos d'une
boîte qu'il ne possède pas, ne peut pas réactiver, et n'avait pas à
connaître — entre deux personnes que le site prend soin de séparer
ailleurs. Et ça **comptait** : `notify()` qui répond `true` fait écrire
« déjà dit » par `BounceService`, donc prévenir le mauvais parent pouvait
dépenser l'alerte que le bon n'a jamais reçue.

La roadmap avait déjà écarté la même forme un cran plus bas — « `dispatch()`
enverrait vers **toutes** les adresses actives du membre » — et c'est ce
danger-là qui revenait par la liste des destinataires.

**Le test en place épinglait le défaut au lieu de l'attraper.**
`testASiblingAddressOfTheSameMemberCarriesTheNews` construisait exactement
cette situation à deux adresses valides sur un profil et vérifiait que le
second compte *était* prévenu. C'est la couverture la plus coûteuse qui
soit : elle faisait passer le comportement pour délibéré. Elle est
remplacée par son contraire, vérifié en cassant le correctif.

### Deux phrases qui mentaient, dans le même tour de relecture

**« Réactivez l'adresse ci-dessous », sans rien en dessous.** Trois des
quatre catégories terminaient leur conseil ainsi, alors que le bouton qui
réactive ne s'affiche qu'une fois l'adresse bloquée. Un premier échec
définitif — et *tous* les échecs temporaires, qui par construction ne
bloquent jamais puisque seul `Permanent` incrémente le compteur —
désignaient donc un bouton absent de la page. La même phrase partait aussi
dans la notification non bloquante, dont la charge porte `'url' => null` et
se lit sur un écran verrouillé : là, « ci-dessous » ne nomme rien du tout.

`guidance()` ne dit plus que ce qui est vrai dans tous les cas ;
l'invitation vit dans `reactivationHint()`, affichée uniquement à côté du
bouton. `null` pour `Unreachable`, et ce n'est pas un oubli : rien de ce
que le membre fait ne répare le serveur injoignable de son fournisseur, et
l'inviter à réessayer serait l'inviter à échouer une seconde fois.

**« Adresse réactivée » pour un non-événement.** `unblockBounce()` côté
membre renvoyait `void` et le contrôleur affichait le succès quoi qu'il
arrive, alors que le chemin super-admin, lui, lisait déjà le booléen de
`BounceService::unblock()` et disait « Cette adresse n'est plus dans la
liste » le cas échéant. Aucune mauvaise intention n'est nécessaire pour y
arriver : un double-clic, un retour arrière (le jeton CSRF n'est pas
consommé à l'usage), l'onglet resté ouvert du second parent, ou un
super-admin passé avant. Le service renvoie maintenant `bool` et le
contrôleur dit l'un ou l'autre.

**Au passage, un test instable sans rapport.**
`PostControllerTest::testCreateAcceptsExactlyFourMedia` (module Groupes)
tirait quatre `random_int(1000, 9999)` pour ses identifiants de média,
contre un `UNIQUE (post_id, gallery_media_id)` bien réel : environ une
exécution sur mille cinq cents échouait, dans un module qui n'avait rien
changé. C'est ce tirage qui a cassé une passe locale de cette PR. Les
identifiants sont maintenant comptés plutôt que tirés — distincts par
construction. Correction hors périmètre, assumée et signalée ici plutôt
que glissée sans le dire : la laisser en place, c'était livrer sciemment
un test qui casse la CI de temps en temps.

### Le reçu qui pouvait emporter tout un publipostage

Dernière trouvaille de la relecture, et la plus chère si elle était
passée. Le tampon de reçu ajouté dans `SendBatchHandler` n'était pas
protégé, alors que son jumeau dans `MailService::send()` l'est —
`try { … } catch (\Throwable) {}`, avec le commentaire qui explique
pourquoi ce silence est voulu.

Ici, le tampon tombe **après** le départ de la copie et après le
`recordSendSuccess()` déjà écrit, et le seul `catch` autour de la boucle
attrape `MailException`. Tout le reste s'échappait donc : une
`DecryptionException` sur une ligne chiffrée avec une clé tournée, un
`\ValueError` sur une catégorie stockée qui n'est plus un cas, une
`\PDOException`. Et comme `rescheduleIfPendingRemain()` ne tourne
qu'après la boucle, et que rien d'autre ne replanifie un `send_batch` en
échec, **tous les destinataires restants restaient `pending`** jusqu'à ce
qu'un humain s'en aperçoive et relance l'envoi à la main.

Un reçu ne vaut pas un publipostage : même garde que le jumeau, même
raison. Le test retire la table `mail_send_receipts` sous les pieds du
tampon — ce qui représente toute la famille, l'essentiel étant que la
panne n'ait rien à voir avec l'envoi qui vient de réussir — et vérifie
que les deux copies restent `sent` et que le lot suivant est bien
replanifié. Vérifié en retirant la garde : la `PDOException` s'échappe.

### Deux fois où la suppression s'ouvrait au lieu de se fermer

La garde de suppression est branchée sur `$vouchesForRecipient`, et deux
chemins la contournaient — dans les deux cas en **échouant ouvert**, ce
qui est le mauvais sens pour une garde.

**La file des messages différés perdait le drapeau.**
`DrainDeferredMailHandler::trySend()` reconstruit l'appel depuis la charge
stockée, laquelle ne portait pas `vouchesForRecipient`. Chaque rejeu
lisait donc « false » — « le site n'a pas choisi ce destinataire » — pour
une notification que le site avait très exactement choisie. Un message
différé alors que l'adresse allait bien, puis drainé après deux refus
définitifs qui l'ont bloquée, partait quand même : vers quelqu'un à qui
l'on venait d'annoncer que le site avait cessé de lui écrire. La charge
porte maintenant le drapeau. Sur une ligne mise en file avant l'existence
de la clé, `?? false` s'applique, et c'est le bon sens de lecture ici :
un courrier d'authentification supprimé à tort enferme quelqu'un dehors,
ce qui est la pire des deux erreurs (D9).

Un rejeu supprimé est **abandonné**, pas réessayé : tous les passages
suivants décideraient à l'identique tant que la suspension tient, et
l'échelle de réessai dépenserait une journée à réapprendre la même chose.
Abandonné plutôt que supprimé, pour que l'écran Relance puisse dire
pourquoi il n'est jamais parti.

**Et le publipostage passait par l'autre porte.** `freezeMergeRecipients()`
ne vérifiait que `isSuppressed()`, jamais `isBlocked()`, alors que son
voisin `freezeListAddressRecipient()` fait les deux. Or une ligne
d'audience sans « Tiers » porte une adresse brute —
`AudienceImportService` en écrit une dès qu'une ligne importée a une
colonne « Email » sans correspondance — et rien d'autre ne la filtre : la
branche membre passe par `resolveValidAddressesForMassMail()`, qui écarte
bien les adresses bloquées mais seulement pour les lignes qui ONT un
membre, et la garde de `MailService::send()` ne se déclenche pas puisque
les destinataires de fusion ne se portent pas garants. Une adresse
suspendue après deux refus définitifs continuait donc d'être écrite par
une campagne de fusion : exactement le « continue d'être écrite par une
liste » que la vérification voisine existe pour fermer.

**Le test est écrit dans `ListAddressFlowTest`, pas dans
`MassMailServiceTest`**, et c'est délibéré : cette dernière construit son
`MassMailService` sans `BounceStateRepository`, donc
`$this->bounces?->isBlocked()` y court-circuite et le test passerait quoi
que fasse le gel. C'est la cinquième fois de ce chantier qu'une
dépendance optionnelle absente d'une racine de composition rend une
couverture creuse ; ici elle a été vue avant d'écrire le test plutôt
qu'après.

### L'adresse Desk n'était pas « connue du site »

Le plus grave du lot, et le dernier trouvé : `isOnFile()` n'interrogeait
que `member_emails` en `valid` et `user_accounts`. Or **l'adresse Desk vit
dans `member_years` et nulle part ailleurs**. Un membre n'obtient une
ligne `member_emails` que tardivement, à sa désinscription, et elle est
alors `inactive` et non `valid` ; un parent qui ne se connecte jamais n'a
pas non plus de ligne `user_accounts`.

Donc l'adresse la plus courante du site — celle que porte le listing de la
fédération, celle à laquelle `MemberDocumentMailer` envoie une attestation
— n'était pas « connue du site » au sens de cette méthode. Aucune preuve
d'envoi n'était tamponnée pour elle. Et comme `record()` exige une preuve,
**tous ses rebonds étaient écartés en silence** : le site aurait continué
d'écrire indéfiniment à une boîte morte, ce qui est exactement le dommage
de réputation que cette itération existe pour empêcher. L'itération était
aveugle à la population qu'elle vise.

La branche manquante se justifie sur le fond, ce n'est pas une rustine : une
adresse Desk vient du listing, jamais d'un visiteur qui l'a tapée, donc
c'est précisément « une adresse que le site détient déjà ». L'index
aveugle est directement comparable — `member_years` et `user_accounts`
partagent l'unique finalité `'email'`, ce dont `UserAccountRepository`
dépend déjà en joignant les deux colonnes l'une à l'autre.

**L'autre correctif proposé par la relecture a été écarté** : faire suivre
`$vouchesForRecipient` jusqu'au `$vouchedFor` de `recordSend()` aurait
rétabli la forme « déclarée » que cette classe a mis trois itérations à
supprimer — une valeur de sécurité qui dépend de la mémoire de
quarante-deux appelants. La question reste posée à l'adresse.

Le test assert la FIN de la chaîne — un rebond d'une adresse Desk est cru
— et non `isOnFile()` : ce qui compte n'est pas quelles tables sont
consultées, mais qu'un vrai rebond d'un vrai membre soit cru.
Vérifié en retirant la troisième branche.

### Poser la question pouvait casser l'envoi

Même famille que le reçu du publipostage, de l'autre côté de la méthode.
La garde de suppression interroge `find()` — une requête plus un
`decrypt()` — et elle tourne **avant** le `try` qui convertit tout en
`MailException`. Une panne passagère de base, ou une ligne chiffrée avec
une clé tournée, lançait donc une `PDOException` brute hors d'une méthode
dont tout le contrat est `MailException`. Or `NotificationMailer`
n'attrape que celle-là, et son appelant
`NotificationService::deliverPendingEmails()` n'attrape rien : une seule
ligne abîmée interrompait toute la boucle de distribution au lieu de
coûter un message.

**Et elle échoue ouvert, contrairement au reçu.** Les deux ne sont pas
symétriques : un reçu non écrit coûte sa preuve à un futur rebond, une
suppression non appliquée coûte un message vers une adresse peut-être
suspendue. Retenir le document de quelqu'un parce qu'une lecture a échoué
est la pire des deux erreurs, et c'est le jugement que D9 porte déjà sur
le courrier qu'on attend. C'est la réputation que cette garde protège, et
la réputation survit à un message ; un membre qui ne reçoit jamais son
attestation n'a aucun moyen de savoir qu'il devrait la réclamer.

### « Adresse invalide » pour une adresse parfaitement valide

Quand toutes les adresses d'un membre sont bloquées,
`resolveValidAddressesForMassMail()` renvoie `[]` — et le gel lisait ce
vide comme « ce membre n'a pas d'adresse », inscrivant « Adresse
invalide » sur la page de suivi et dans le journal. Un chef d'unité part
alors chercher une faute de frappe dans une adresse parfaitement bien
formée, qui fonctionnait le mois dernier, au lieu d'aller lever la
suspension sur la page Rebonds. Les deux causes de « vide » demandent le
contraire l'une de l'autre, et le même fichier disait déjà « suspendue »
sur ses autres chemins.

Le cas est devenu **atteignable par le correctif précédent** : tant que
`isOnFile()` ignorait `member_years`, un membre à adresse Desk seule ne
pouvait jamais être bloqué. C'est maintenant la forme la plus courante de
membre sur le site.

`everyAddressIsBlockedForMassMail()` répond à la question que les deux
appelants posaient sans le savoir. Elle renvoie `false` quand le membre
n'a aucune adresse : c'est l'autre cause, et elle garde ses mots.

**Et, trouvée en écrivant le test : la sixième dépendance optionnelle
absente d'une racine de composition.** `SendBatchHandler` construit son
*propre* `MemberEmailService`, sans le service de rebonds — là où
`public/index.php` le câble. Rien sur ce chemin ne résout d'adresses
aujourd'hui (le gel a lieu dans la requête web), donc l'omission ne
coûtait rien encore ; c'est précisément pourquoi elle aurait survécu. Un
`null` y répond « jamais rebondi » en silence, et le jour où quelque
chose demande sur le chemin du planificateur, la mauvaise réponse
n'échoue nulle part. Les deux racines sont câblées, et
`OutboundMailWiringTest` épingle désormais la seconde comme il épinglait
déjà la première : qu'une racine soit juste ne veut pas dire que le
câblage l'est.

Le montage de test avait la même lacune, ce qui aurait rendu le nouveau
test creux — il est passé au premier essai pour cette raison, avant
câblage, ce qui est le signal qu'il fallait lire.

### Le publipostage ne se portait pas garant de ses propres destinataires

La garde de suppression de `MailService::send()` est entièrement
conditionnée à `$vouchesForRecipient`. Or la documentation de ce
paramètre nomme elle-même les trois appels qui doivent le poser : « une
notification à un membre, un document envoyé à la personne qu'il
concerne, **un publipostage** ». Les deux premiers passaient `true`. Le
troisième — l'envoi de masse lui-même — ne le passait pas, donc la garde
vivante ne s'est jamais déclenchée pour le courrier de masse.

Le gel filtre bien les adresses bloquées, mais **une seule fois**, au
moment de la mise en file. Un lot se vide ensuite sur une cadence qui
s'étale sur des heures, et une adresse bloquée *pendant* ce parcours —
typiquement parce qu'elle a fait rebondir un lot précédent du même
publipostage — continuait de recevoir tous les lots suivants, le seul
contrôle restant étant cet instantané périmé. Exactement les adresses que
le site venait de décider de ne plus écrire.

Correction d'un argument. Le refus qui en découle est attrapé avant le
cas général pour que la page de suivi garde un seul vocabulaire :
« Adresse suspendue après des refus répétés », la phrase que le gel écrit
déjà pour une adresse bloquée avant l'envoi. Le message de l'exception,
lui, est écrit pour le **membre** — il nomme sa page d'adresses — et
cette colonne est lue par le staff.

**Une erreur de ma part en chemin**, notée parce qu'elle dit quelque
chose : j'ai d'abord incrémenté un `$failedCount` qui n'existe pas, le
compteur réel étant `$errorCount`. Relue avant exécution, donc sans
conséquence — mais c'est le genre de détail qu'une garde de sécurité
ajoutée à la hâte emporte avec elle.

### Une bombe à retardement dans les tests

`BounceConsumerTest` tamponnait sa preuve d'envoi à une date littérale
(`2026-09-19 08:00:00`), alors que le chemin testé **ne fige pas son
horloge** : `BounceConsumer::analyze()` appelle `BounceService::record()`
sans `$now`, donc le dépôt compare cette preuve à l'horloge réelle et
refuse tout reçu plus vieux que `RECEIPT_MAX_AGE`, soit un mois.

À partir du 19 octobre 2026, sans la moindre modification de code, cinq
tests de cette classe se seraient mis à échouer. Et le sixième —
`testAForgedBounceForAnAddressWeNeverWroteToIsRefused` — aurait continué
de **passer pour la mauvaise raison** : il aurait épinglé la garde d'âge
au lieu de la règle « pas de preuve, pas de rebond » qu'il existe pour
protéger. C'est la même leçon que le test qui épinglait le défaut du
notifieur, sous une autre forme : un test qui change discrètement ce
qu'il prouve est pire qu'un test qui casse.

La preuve est maintenant relative (`-1 hour`), et le commentaire dit
pourquoi, pour que personne ne la « range » en date littérale plus tard.

Vérifié en simulant la date d'expiration : cinq échecs, exactement les
cinq annoncés, et le sixième vert. Le reste de la suite a été relu pour
le même motif — partout ailleurs les deux côtés de la comparaison sont
figés ensemble (`$t` puis `$t->modify('+1 minute')`), et
`BounceSendReceiptMysqlTest` n'appelle jamais `record()`. Cette classe
était la seule.

### Écarts et limites, assumés

**La preuve d'envoi réduit la falsification, elle ne la supprime pas.** La
preuve dit « le site a écrit ici récemment », pas « ce rapport répond à ce
message-là ». La séquence honnête — envoi, rebond, envoi, rebond — est
délibérément autorisée, et rien ne distingue un faux rapport arrivant dans
la même fenêtre. Contre l'adresse d'un membre à qui le site écrit
régulièrement, il reste donc possible de déposer un faux rapport juste
après un envoi réel, d'attendre le courrier ordinaire suivant, et d'en
déposer un second. Un rapport refusé ne laisse aucune trace, donc l'essai
ne coûte rien.

La preuve a aussi une **durée de validité** (`RECEIPT_MAX_AGE`, un mois) :
un vrai avis de non-remise suit son message de quelques minutes, et un
rapport désignant un envoi d'il y a deux ans ne répond à rien. Sans elle,
la garde disait « le site a-t-il déjà écrit ici », ce qui est vrai de
toute adresse que l'unité a jamais écrite : le premier faux rapport
passait sur une preuve de n'importe quel âge, et seul le second demandait
d'être synchronisé.

Ce qui est fermé : l'attaque sans compte et sans interaction, où deux faux
rapports suffisaient contre **n'importe quelle** adresse. Ce qui reste
demande de synchroniser avec les envois réels du site vers cette
adresse-là. La corrélation exacte par message existe — c'est ce que fait
`ReturnPathConsumer` avec une clé qu'il émet lui-même — mais elle suppose
VERP, écarté pour le courrier des membres sur des critères de
déployabilité (D-transport). Le risque résiduel est donc assumé, et il est
écrit ici plutôt que sous-entendu.

**Fermé depuis, #1920, sans VERP.** Chaque message part avec un en-tête
`X-ScoutMagic-Send` signé pour son destinataire (`SendMarker`) ; un vrai
rebond renvoie les en-têtes du message refusé, donc la marque, et `record()`
refuse un rapport qui n'en cite aucune valable pour l'adresse qu'il nomme.
Reste possible : un faux rebond sur sa propre adresse, ou sur celle d'un
message reçu en copie. Et un serveur qui ne renvoie rien du message refusé
n'est plus compté.


**Seul un échec définitif bloque**, comme le demande la roadmap.
Conséquence : une boîte pleine depuis six mois rebondit en temporaire
indéfiniment et continue d'être écrite — exactement la réputation que ce
chantier protège. Implémenté tel que spécifié ; `FAILURES_BEFORE_BLOCK` et
la condition de sévérité sont les deux points à toucher si l'on veut
changer cela.

**Le notifieur ne joint pas tout le monde**, et c'est maintenant un choix
plutôt qu'une conséquence. Il ne s'adresse qu'au compte dont l'identité de
connexion **est** l'adresse qui a rebondi. Une adresse qui n'appartient à
personne qui se connecte n'est donc pas alertée, et un membre dont le
compte est son adresse Desk et dont une adresse *secondaire* rebondit non
plus — l'adresse Desk vit dans `member_years` et est toujours fournie par
l'appelant. Aucun des deux n'est laissé sans rien : la raison et le bouton
les attendent sur leur page, et le super-admin voit le blocage de son côté.
Répondre `false` pour eux est ce qui laisse l'erreur non classée, donc
l'alerte reste disponible le jour où un chemin existe.

**Les statistiques par domaine ne comptent que les refus.** La roadmap
demande « envoyés et refusés » ; compter les envois par domaine
destinataire demanderait une table de compteurs que rien d'autre ne
justifie aujourd'hui. Le refus par domaine répond déjà à la question qui
compte — une adresse qui échoue est une famille, dix chez le même
fournisseur est ce fournisseur qui refuse l'unité.

### Reporté

- ~~Le rattachement d'un rebond à une sonde précise.~~ **Livré, #419**, avec
  le report jumeau d'IT-04.

  Le mécanisme avait été laissé en place exprès, et il l'était vraiment :
  `codeIn()` savait déjà lire le code, `mail_probes` portait déjà
  `idx_mail_probes_code` sans que rien s'en serve, et le docblock de
  `subjectFor()` annonçait ce rattachement. `BounceConsumer::analyze()`
  cherche le code dans le corps du rebond qu'il vient de lire et appelle
  `MailProbeRepository::recordBounce()`.

  **Ce qui est posé est la catégorie et le code d'état, pas le motif.** Le
  ticket demandait « le motif exact renvoyé par le serveur distant » ;
  `DeliveryStatusReport` interdit explicitement de le mettre à l'écran ou
  dans un journal, parce qu'il recite l'adresse du destinataire et que
  `mail_probes.destination_encrypted` est chiffrée pour cette raison même.
  « Adresse inexistante (5.1.1) » dit la même chose utile sans remettre une
  adresse en clair à côté de sa version chiffrée.

  **L'absence de rattachement reste un état normal de la page.** Un serveur
  qui refuse avant de citer le message refusé ne renvoie aucun code ; un code
  peut appartenir à une sonde purgée ; une réponse humaine cite le code sans
  être un rebond. Dans les trois cas la page dit ce que l'opérateur a vu, et
  le motif s'ajoute au verdict au lieu de le remplacer : « Jamais reçu » et
  « Adresse inexistante » sont l'observation et sa raison.

---

## IT-06 — Les rapports DMARC

### Livré

Un rapport agrégé (RFC 7489) déposé par un fournisseur dans une boîte du
courrier entrant est ouvert, lu, stocké, et l'écran « Rapports DMARC »
répond à la question qui compte : **qui envoie du courrier au nom de
l'unité, et est-ce que ça s'authentifie ?** Les relais déclarés de l'unité
y portent leur nom ; le reste est classé « Autre ». Un avertissement se
déclenche sur le seul cas qui coûte cher — une source inconnue qui
**réussit** — et les rapports se purgent d'eux-mêmes à quatre-vingt-dix
jours.

### L'écart avec la roadmap, et pourquoi il fallait le prendre

La roadmap suppose que la pièce jointe arrive par `AttachmentPolicy`, la
politique de pièces jointes de `inbound_mail`. Elle ne le peut pas, et pour
deux raisons qui sont toutes deux des choix délibérés du module : elle
**refuse les archives**, et `CandidateAttachment` **ne porte aucun octet**.

Élargir une liste d'autorisation qui protège toutes les boîtes du site,
pour un seul consommateur, est le mauvais marché : la protection est
générale, le besoin est particulier. D'où une **porte étroite et
déclarée**, `Api\PayloadConsumerInterface`, à côté du contrat existant et
**facultative** : un consommateur y annonce les types MIME qu'il veut et
**son propre** plafond d'octets, le registre ne lui remet que ce qui
correspond, et rien n'est stocké — les octets vivent le temps d'une
analyse. Un flux au-dessus du plafond est **refusé, jamais tronqué** :
une demi-archive n'est pas une archive plus petite.

### La bombe de décompression, et le test qui certifiait le contraire

C'est la leçon de l'itération, et elle a eu deux temps.

**Premier temps : un test qui ne pouvait pas échouer.** Ma première
vérification mesurait `memory_get_usage()` avant et après. Elle passait au
vert — y compris quand je remplaçais l'implémentation par un `gzdecode()`
naïf, c'est-à-dire la bombe elle-même. La mémoire était rendue avant la
seconde mesure ; le test observait l'état final d'un pic qu'il prétendait
surveiller. Réécrit avec `memory_reset_peak_usage()` et
`memory_get_peak_usage()` — la comptabilité de PHP, pas l'arène de l'OS,
qui ne rétrécit pas.

**Second temps : le test corrigé a trouvé une vraie bombe dans mon propre
code.** Il échouait à 34 Mo. J'avais borné l'**entrée** — 32 Ko de données
compressées à la fois dans `inflate_add()` — ce qui n'est pas une borne du
tout : 32 Ko de zéros compressés se déplient en quelque 32 Mo **à
l'intérieur d'un seul appel**, avant que la moindre vérification de ma part
ne s'exécute. La borne doit être sur la **sortie**, d'où le filtre de flux
`zlib.inflate` lu par tranches. Le test discrimine maintenant les trois
états : 84 Mo pour le `gzdecode()` naïf, 34 Mo pour la version bornée à
l'entrée, sous le plafond pour la bonne.

`ext-zip` est gardé par `class_exists(\ZipArchive::class)` : `composer.json`
ne déclare aucune extension, et l'hébergement mutualisé peut ne pas l'avoir.

### Deux autres tests qui ne cassaient pas

**Le dédoublonnage.** Retirer `alreadyHave()` ne change rien d'observable :
l'insertion touche alors l'index unique, le `catch` annule, et l'appelant
reçoit le même `false`. Ce n'est pas un défaut du test, c'est la nature de
la chose — **l'index est la garantie, la lecture est une économie** — et
c'est maintenant écrit dans le docblock, parce que la lecture inverse
ferait retirer l'index un jour avec des tests toujours verts.

**La purge.** Mon fixture avait `begin` *et* `end` avant la coupe, donc
`period_begin` et `period_end` étaient indiscernables et le test passait
quelle que soit la colonne lue — alors que le choix de colonne est
précisément la décision à protéger. Corrigé avec un rapport **à cheval**
sur la coupe.

### Décisions prises seul

**SPF *ou* DKIM, pas les deux** (RFC 7489 §6.6.2). Un écran qui exigerait
les deux montrerait le propre relais d'une unité comme défaillant alors que
tout son courrier arrive parfaitement, et ferait chercher un problème qui
n'existe pas.

**L'avertissement est lié à « inconnue ET qui réussit »**, jamais à
« inconnue ». Une source inconnue dont tout échoue est une usurpation qu'on
arrête — le système qui fonctionne — et crier au loup là ferait cesser de
lire l'avertissement qui compte. Les deux moitiés de la condition ont été
cassées séparément pour vérifier que chacune fait échouer son test.

**Une résolution DNS qui échoue verse la source dans « autres ».** Se
tromper dans ce sens coûte dix minutes à quelqu'un qui enquête sur son
propre relais ; se tromper dans l'autre étiquette un expéditeur inconnu
« votre relais » et personne n'y revient jamais. Et `dns_get_record` pour
A **et** AAAA : `gethostbyname` est IPv4 seulement, et un relais joint en
IPv6 serait classé « autres » à jamais — exactement l'erreur d'étiquetage
que la classe existe pour éviter.

**Le nom d'hôte du relais ne quitte pas le serveur** (SECURITY.md §11) :
c'est le nom du fournisseur qui s'affiche.

**Quatre-vingt-dix jours, coupés sur la fin de la période.** Voir le
message de commit de la purge : couper sur l'arrivée effacerait un rapport
posté après coup le jour même où il arrive.

**L'archive de support porte les compteurs, jamais une adresse source.**
Même raisonnement que la section Rebonds — l'archive part chez un tiers et
survit à l'écran qu'elle reflète — et l'instinct tire dans l'autre sens,
puisqu'une liste de sources est précisément ce que veut quelqu'un qui
diagnostique.

### Les deux exigences transverses

`OutboundMailCollector` gagne sa section DMARC (compteurs seuls), et
`DmarcConsumer` journalise chaque rapport enregistré — organisation,
domaine, nombre de sources, messages, authentifiés. **Aucune adresse IP au
journal**, comme aucune adresse de membre ailleurs.

### Ce que la suite complète a rattrapé

Deux cliquets, tous deux faisant leur travail : `SqlParserTest` compte les
tables du schéma, et `SchedulerBootstrapTest` compte les consommateurs du
registre de l'ordonnanceur — ce second test étant celui qu'IT-05 avait
ajouté après avoir découvert qu'un consommateur inscrit sur le mauvais
registre rend toute une itération inerte. Le premier ne faisait que
compter ; les deux nouvelles tables y sont maintenant **nommées**, parce
qu'un compteur passe au vert pour les mauvaises tables aussi volontiers que
pour les bonnes.

`controllerWithout()`, dans les tests du contrôleur, lisait des positions
**comptées depuis la fin**, au motif écrit noir sur blanc qu'un ajout ne
pouvait pas les décaler. C'est exactement l'inverse, et les deux
dépendances ajoutées ici l'ont montré : tout se décalait de deux sans que
rien ne le dise. Les positions sont désormais lues sur le constructeur
lui-même par réflexion, qui ne peut pas dériver puisqu'elle interroge la
chose même.

### Écarts et limites, assumés

**Un rapport DMARC dit « authentifié », jamais « lu ».** Jumelle exacte de
la limite de la page Rebonds, et écrite à l'écran plutôt que seulement dans
le sujet d'aide : un message parfaitement signé peut très bien être dans
les indésirables, et seule la Sonde le dit.

**Les rapports forensiques ne sont ni demandés ni traités** (D12) : ils
joindraient le message, donc l'adresse de la famille à qui le site
écrivait. C'est ce qui sépare les deux sortes du point de vue des données
personnelles, et c'est écrit dans le RGPD §2.11.

**Rien ne vérifie que le rapport vient bien du fournisseur qu'il nomme.**
L'organisation est un champ du XML, que n'importe qui peut écrire. La
conséquence est bornée : un faux rapport ajoute des compteurs à un écran de
lecture, ne bloque rien, ne suspend personne, et n'a aucun effet
automatique — contrairement aux rebonds, où la même question imposait une
preuve d'envoi. Assumé, et écrit ici plutôt que sous-entendu.

**Le plafond de 2 Mo par flux** écarte les rapports d'un très gros domaine.
Deux mégaoctets compressés sont déjà des dizaines de milliers de lignes ;
une unité scoute n'en produit pas le centième. Refusé et non tronqué, donc
le silence est lisible au journal plutôt que déguisé en rapport partiel.

### Ce que la relecture a trouvé

Onze trouvailles, toutes de CodeRabbit, et aucune de mes tests. Cinq
méritent d'être écrites ici parce qu'elles décrivent des défauts que rien
de ce que j'avais écrit ne pouvait voir.

**La page interrogeait un résolveur DNS à chaque affichage** — deux
lookups bloquants par relais, devant l'écran qu'on ouvre précisément
quand le courrier est déjà cassé. Et la règle était déjà écrite, dans ce
même namespace, pour ces mêmes écrans : le docblock de
`Core\Mail\DnsCheckMemory` dit mot pour mot « **la page affiche ceci et
jamais une recherche à elle** », avec le raisonnement complet. Je l'avais
lu en IT-03 et je l'ai enfreint en IT-06. La résolution vit désormais
dans l'action « Vérifier les enregistrements », la seule de ce site
autorisée à bloquer sur un résolveur, et la page lit ce qu'elle a laissé.

**L'avertissement était calculé sur les deux cents lignes du tableau.**
Le plafond était une décision de présentation, et il est devenu une
décision de fond sans que personne l'écrive : un outil oublié envoyant
quarante messages se classe derrière deux cents expéditeurs bruyants,
tombe hors du tableau, et emporte avec lui la seule phrase qui le
nommait — sur l'installation précisément assez chargée pour en avoir
besoin. Les comptes et le verdict viennent maintenant de requêtes non
plafonnées ; le tableau seul reste plafonné, et le dit.

**Un rapport dont la période se termine en 2099 ne serait jamais purgé.**
La purge coupe sur `period_end`, donc une date lointaine écrite par un
inconnu survit à toutes les règles de conservation du site et figure dans
chaque fenêtre de trente jours. Le lecteur refuse désormais une fin
antérieure à son début et une fin au-delà de notre horloge plus deux
jours — deux jours parce que le décalage toléré est celui du **rapporteur**.

**`record()` rendait `false` pour tout échec PDO**, pas seulement pour la
course perdue. Une base qui refuse d'écrire était donc indiscernable d'un
« on l'avait déjà » : pas de ligne au journal, pas d'exception pour le
registre, une installation cassée qui ressemble à une synchronisation
tranquille. C'est le défaut récurrent de ce chantier — un échec qui
emprunte la forme d'un succès — pour la quatrième fois. Seule la
violation d'index rend `false`, reconnue au code du pilote et non au seul
SQLSTATE `23000`, qui couvre aussi bien une clé étrangère.

**Et mon commentaire sur la bombe surestimait sa propre garantie.** Il
annonçait `CHUNK` comme borne du pic mémoire ; le relecteur a mesuré
environ 12 Mio pour une bombe de 40 Mio, contre un plafond de 4 Mio. Ce
qui est borné, c'est la **sortie accumulée**, pas le transitoire du
filtre — propriété parfaitement suffisante, mais ce n'est pas celle qui
était écrite.

**Et le plafond que j'avais posé pour corriger le plafond.** Ma première
correction a déplacé la limite du calcul de l'avertissement de deux cents
à cinq mille — ce qui est le même défaut à un ordre de grandeur près. Au
delà, les lignes qui survivent sont celles qui se trient en premier, donc
l'unique expéditeur non reconnu au milieu du trafic d'un domaine usurpé
est précisément celui qui peut tomber, et l'avertissement disparaît là où
il servait le plus. Il a fallu un second tour de relecture pour le voir.
La requête est maintenant **diffusée ligne à ligne et sans plafond** : le
compteur avance sans jamais détenir la liste, et ce qui borne l'ensemble
est la purge à quatre-vingt-dix jours — une borne réelle plutôt
qu'inventée.

**Une trouvaille m'a fait trouver un défaut de plus**, en écrivant son
test. `json_decode` transforme une clé de tableau entièrement numérique
en entier : les adresses étant stockées en hexadécimal, `33440101` —
c'est-à-dire `51.68.1.1` — revenait en `int`, était écartée à la lecture,
et le relais derrière devenait silencieusement « autre ». Un seul relais,
ou deux dont les adresses contiennent une lettre, passe au vert sans
rien dire. C'est le test à deux relais qui l'a attrapé.

### Reporté

- ~~Une **tendance** (le taux d'authentification semaine après semaine)
  demanderait une agrégation que rien ne réclame tant que personne n'a
  regardé la page une deuxième fois.~~ **Livré, #420**, avec celle
  d'IT-07 : même question, même justification, un seul ticket — et une
  seule classe, `WeeklySeries`, parce que les trois décisions qui
  façonnent une tendance sont les mêmes des deux côtés et que deux copies
  auraient fini par répondre différemment à « cette semaine est-elle
  finie ? ».

  **Un trou n'est pas un zéro**, et c'est toute l'arbitration du ticket.
  Sous le seuil, il n'y a pas de point : la ligne se coupe. Un point gris
  ou à zéro finit par se lire comme les autres, et une pente au-dessus
  d'un trou serait une mesure que personne n'a prise. Le bord gauche de
  la courbe est **lu dans la constante de rétention de la purge**, jamais
  recopié : une courbe qui remonterait plus loin promettrait un « avant »
  qui a été supprimé. Et « purgé » et « jamais arrivé » reçoivent la même
  réponse, la seule honnête, qui est « pas mesuré ».

  **Le seuil DMARC est en messages, vingt**, décidé plutôt que supposé
  (mainteneur, 27 septembre) : c'est ce que les rapports portent
  réellement, un rapport ne disant rien de quel message appartenait à
  quel envoi. Ce n'est pas les cinq de `MINIMUM_RUNS` — cinq messages,
  c'est deux e-mails individuels, et un taux sur eux bascule à 0 % ou
  100 % sur un seul.

  **Le mutant qui a survécu** mérite d'être noté : aplatir un trou en
  zéro à la sortie du contrôleur passait tous les tests, parce qu'aucun
  ne rendait une série ayant à la fois une semaine mesurée **et** un
  trou. Le garde manquant était exactement celui de l'arbitration.
- ~~Le **rapprochement d'une source avec un fournisseur connu par plages
  d'adresses publiées** (les `include:` du SPF).~~ **Livré, #421** — le seul
  report de ce chantier qui était écrit comme souhaitable plutôt que comme
  délibérément écarté.

  Ce n'est pas un annuaire de fournisseurs qui a été construit, mais la
  lecture de la chaîne d'`include:` de l'unité elle-même : `SpfCoverage`
  parcourt son propre enregistrement SPF et rend, pour une source que
  `KnownSenders` ne place pas, **le jeton que l'opérateur peut retrouver
  dans sa propre zone** — « déclarée dans votre SPF, via
  `_spf.google.com` ». Un annuaire tenu ici aurait vieilli sans que
  personne le sache ; la zone de l'unité, elle, est la vérité du jour.

  **Les trois points d'attention du ticket, chacun avec sa réponse.** Une
  résolution qui échoue est « Autre », jamais une page en erreur, et la
  lecture se prend derrière le bouton « Vérifier les enregistrements » comme
  celle des relais — la page ne résout rien. « Reconnu » n'est pas
  « autorisé » : une source que le SPF nomme **garde** son « À identifier »
  et reste dans le compte qui avertit avant `p=reject`, parce que « je l'ai
  mis dans le SPF il y a trois ans » est la façon la plus courante dont un
  outil oublié s'y trouve. Et le relevé **expire** au bout de trente jours,
  parce que les plages publiées d'un fournisseur bougent sans que personne à
  l'unité y touche : au-delà, la page ne nomme plus personne et dit
  pourquoi.

  *Corrigé par #2016 : `p=reject` ne vise que les messages qui échouent à
  DMARC. Une telle source s'affiche désormais « Source non reconnue », et le
  compte n'annonce plus aucun rejet.*

  Trois bornes sont empruntées plutôt que choisies : dix résolutions, le
  nombre que RFC 7208 §4.6.4 donne aux destinataires ; 256 plages, un
  **compte** dont la taille stockée est bornée à part — chaque attribution
  est écrite une fois et désignée par son rang, donc au plus une douzaine de
  noms et 256 adresses en hexadécimal, moins de 12 Ko ; trente jours, la
  fenêtre de rapports que la page montre déjà. La première version répétait
  le nom dans chaque plage et pouvait dépasser les 65 535 octets de la
  colonne, ce que la revue a relevé. Ce qui n'est pas lu — `a`,
  `mx`, `exists:`, `ptr`, et tout mécanisme portant un qualificateur `-`,
  `~` ou `?` — laisse ses adresses **non placées** plutôt que mal placées.

---

## IT-07 — Boîtes témoins et routage par domaine

### Livré

Chaque publipostage part aussi vers quelques boîtes aux lettres de
l'unité, ouvertes chez des fournisseurs différents. Le site regarde dans
quel dossier la copie a atterri — réception ou indésirables —, consigne
le verdict, puis **efface le message**. L'écran « Boîtes témoins » montre
une ligne par envoi et une colonne par fournisseur, puis, en dessous, ce
que ces résultats suggèrent : quel fournisseur écarte une part notable
des envois, et un bouton pour faire passer ses messages par un autre
relais. L'automatisme existe, derrière un interrupteur explicite et un
échantillon minimal. La section « Sous-traitants » de la politique de
confidentialité nomme les fournisseurs qui hébergent ces boîtes, et le
paquet de support porte les compteurs par fournisseur sans jamais une
adresse de boîte.

C'est la dernière itération du chantier : les huit onglets de
« Courrier sortant » sont en place.

### L'écart avec la roadmap, et pourquoi il fallait le prendre

La roadmap demande que le consommateur **supprime le message après
lecture**, en précisant que ce doit être « une capacité explicite du
consommateur ». Elle a raison, et le mur était plus haut qu'il n'y
paraît : `IncomingMailboxClientInterface` écrit noir sur blanc que
« chacune de ses méthodes est une lecture », et `ImapMailboxClient`
ouvre les dossiers en `EXAMINE`, jamais en `SELECT` — le module s'est
délibérément interdit le vocabulaire de l'écriture, ce qui est la seule
garantie qui tienne (§7.5).

Élargir ce contrat pour un consommateur aurait rendu la suppression
possible depuis n'importe lequel. D'où **deux interfaces facultatives
qui doivent se rencontrer** : un client peut implémenter
`PruningMailboxClientInterface` — une seule méthode, seul endroit du
fichier où un verbe d'écriture a le droit d'apparaître — et un
consommateur `PruningConsumerInterface`. Un message n'est supprimé que
si les deux moitiés sont d'accord **et** que la portée de la boîte
nommait ce consommateur. La même forme que la porte étroite d'IT-06, et
le confinement est la portée : le mécanisme qui décide déjà de tout le
reste ici.

`NonIntrusiveReadTest` a été **resserré, pas relâché** : la moitié
lisante du client est toujours passée au crible des verbes d'écriture,
et un nouveau test vérifie que l'unique méthode d'exception est bien la
seule.

### Une seule question fonctionnelle posée

Comment le transport identifie-t-il une campagne, pour rapprocher une
copie de l'envoi dont elle vient ? La réponse retenue : **une référence
de série passée par l'appelant**, opaque au transport. `mass_mail` passe
`mass_mail:<id>`, et tout futur envoyeur en nombre hérite de la mesure
sans code. Le reste des décisions de l'itération est noté ci-dessous.

### Décisions prises en autonomie

**La copie est émise au transport, pas dans `mass_mail`** — c'est la
roadmap — et son échec n'échoue jamais l'envoi : une mesure vaut moins
que le message qu'elle mesure.

**Un en-tête `X-ScoutMagic-Seed` plutôt qu'une reconnaissance au sujet.**
Deviner à quel publipostage appartient une copie en lisant son objet est
faux le jour où deux envois portent le même titre.

**Le dossier d'arrivée est un champ de plus sur `CandidateMessage`**,
`null` signifiant « le relais ne l'a pas dit » et jamais « INBOX » — la
roadmap le prévoyait en toutes lettres : une donnée à ajouter au message
relevé, pas une architecture à changer.

**L'index aveugle des adresses témoins a sa propre finalité**
(`seed_mailbox`) au lieu de la finalité partagée `email`. Une adresse
témoin n'est jamais comparée à celle d'un membre ; partager la finalité
aurait rendu ces deux tables rapprochables sans raison.

**Le consommateur témoin ne revendique rien.** Une revendication créerait
une association, donc conserverait une copie entière de chaque
publipostage dans la base — l'inverse de ce que la mesure demande. Il
lit, consigne, supprime, et ne renvoie rien.

**Le routage est une préférence d'ordre à l'intérieur d'une voie**, pas
une voie. `MailLane` dit qu'une voie se déduit de `MailPurpose` et de
rien d'autre, jamais du destinataire ; cette règle est intacte. Ce qui
change, c'est lequel des relais de la voie masse est essayé en premier.

> **Révision de D13 par #1831 (décision D1 du mainteneur, 14/12/2026).**
> D13 limitait le routage à la voie masse : un lien de connexion ne vit
> qu'un quart d'heure, et une route qui varierait selon le fournisseur
> du destinataire serait impossible à diagnostiquer. C'est vrai pour
> l'**automatisme**, qui reste limité à la voie masse, la seule où les
> boîtes témoins mesurent quelque chose. Mais une exception **manuelle**
> peut désormais désigner un relais sur les trois voies, Authentification
> comprise, sans restriction ni avertissement particulier. L'objection
> de diagnostic reçoit une réponse au lieu d'une interdiction : chaque
> message d'accès au compte qu'un relais accepte laisse au journal son
> relais et sa règle (`mail_account_access_routed`, au mieux : une
> écriture du journal qui échoue ne fait pas échouer l'envoi), et « Tester une adresse » montre la
> route d'un destinataire sans rien envoyer. La règle de `MailLane`
> ci-dessus, elle, ne change pas.

**L'automatisme vit dans le balayage quotidien**, là où les copies
deviennent déjà des faits établis, plutôt que dans une tâche de plus :
étaler les deux sur deux horaires laisserait un écran lire un verdict que
le routage n'aurait pas encore vu.

**Il agit une fois par fournisseur et ne défait jamais.** `apply()`
avance d'un cran dans la chaîne, donc rappliquer chaque jour ferait
tourner un domaine autour de la chaîne indéfiniment. Et défaire
ramènerait un fournisseur sur le relais qui le maltraitait, donc les deux
lectures alterneraient tant que l'interrupteur resterait mis. Revenir est
une décision humaine.

**Le routage des boîtes témoins a son propre sujet d'aide.** La charte
coupe un sujet à quatre cents mots ; le sujet des boîtes témoins y était
déjà. Deux sujets sur la même page, ce qui existe déjà ailleurs.

### Ce qu'un test a attrapé et que je n'aurais pas vu

**`DomainRouting` comptait des copies, pas des envois**, en contredisant
son propre docblock, qui expliquait pourtant très bien pourquoi il ne
fallait pas. Cinq boîtes chez un fournisseur sur un seul publipostage
auraient franchi le seuil de cinq observations sur une campagne unique —
exactement le bruit que la décision D13 existe pour refuser.

**Un test qui ne pouvait pas échouer**, encore une fois, et c'est la
leçon récurrente de tout le chantier. « Trois balayages, une seule
décision » passait aussi bien sans le garde : avec deux relais la chaîne
boucle, donc un nombre impair de balayages revient au point de départ.
Deux balayages, et il discrimine.

**Le paquet de support perdait un domaine routé.** La section rendait la
main sur « aucun envoi mesuré » avant d'avoir listé les décisions en
vigueur : un fournisseur routé il y a trois mois et depuis silencieux
disparaissait du fichier tout en continuant d'orienter chaque envoi qu'il
nomme. Remettre à un tiers les chiffres d'une configuration qui n'est
plus celle en vigueur est pire que de ne rien lui remettre.

**Le formulaire d'activation posait son jeton CSRF avec
`{{ csrf_token }}`** — une recherche de variable, vide dès que le
contrôleur oublie de la fournir, et tous les POST échouent alors au garde
CSRF sans qu'aucun message ne le dise. `UxConventionsTest` l'a attrapé.

### Ce que la relecture a trouvé

**La cause est une et elle revient**, et je l'ai écrite aux relecteurs
plutôt que de corriger cinq fois la même chose : presque tous les défauts
de cette itération viennent d'un *fixture de test qui fabrique une
condition que la production ne fournit pas*. Le câblage de `cron.php`, le
réglage non enregistré, le garde de récursion, l'entrée d'envoi local
absente de la voie, le corps personnalisé jamais exercé — à chaque fois
le test passait parce qu'il s'était donné ce que le code n'obtient pas
tout seul.

**La copie arrivée après l'abandon coûtait un corps, pas un verdict.**
`markMissingBefore()` n'observe rien : au bout de deux jours elle écrit
« jamais arrivé » sur ce qui est encore en attente. Un fournisseur qui a
gardé le message en file, ou une boîte relevée plus lentement, le livre
ensuite — et l'écriture répondait alors faux, donc le consommateur ne
reconnaissait pas le message, donc il ne demandait pas sa suppression,
donc `store()` le conservait avec son corps. **Le publipostage complet,
données des membres comprises, restait dans `inbound_messages`** — ce
que la notice de confidentialité écrite dans cette même PR dit
expressément qu'il ne fait pas. Une observation l'emporte désormais sur
un abandon, et sur lui seul : un verdict lu dans un vrai dossier n'est
jamais réécrit.

**Une colonne disparaissait avec sa boîte.** Les colonnes du tableau se
déduisaient des boîtes *actuelles*, et `addresses()` répond « aucune »
plutôt que de lever quand le module est injoignable : retirer une boîte
de la portée, ou un seul échec de résolution, vidait un tableau dont
toutes les lignes étaient pourtant là. La page affichait « rien mesuré »
pour une période mesurée, pendant que la recommandation, elle, continuait
d'agir sur ces lignes. Les colonnes viennent maintenant des mesures.

**Et le plus grave : la mesure était aveugle à ce qu'elle mesure.** Une
boîte déclarée dans « Courrier entrant » est lue dans sa boîte de
réception et nulle part ailleurs tant qu'on ne lui ajoute pas de
dossiers. Pour toutes les autres boîtes c'est le bon réglage ; pour une
boîte témoin c'est l'inverse : la copie classée en indésirables n'est
jamais relevée, jamais consignée, et le balayage écrit « jamais arrivé »
dessus deux jours plus tard. Le pire verdict de l'écran était donc
produit, systématiquement, par le seul résultat que l'écran existe pour
détecter — et ce faux « jamais arrivé » nourrissait ensuite la
recommandation de routage.

`Api\InboundMailInterface` gagne `watchedFoldersFor()` — des noms de
dossiers, jamais une adresse — l'écran nomme les boîtes aveugles avant
qu'on ne lise ses chiffres, l'aide explique le réglage, et **le routage
automatique est refusé tant qu'une boîte témoin est aveugle** : c'est le
seul endroit où un avertissement ne suffit pas, puisque cet interrupteur
déplace le courrier de toute une unité sans que personne relise la
décision.

**Et la copie emportait encore les données d'un membre — les champs de
fusion.** La relecture précédente avait retiré le jeton de désinscription
en faisant porter la copie par `$baseBodyHtml`. Le nom trompe : « base »
ne l'est que par rapport au lien ajouté après lui. Sur un publipostage
personnalisé, `$baseBodyHtml` et le sujet ont déjà été rendus depuis la
ligne d'audience du destinataire courant — et une copie est émise une
fois par série, donc c'est la première personne traitée dont le prénom,
le montant, ce que porte le fichier de l'unité, partait vers chaque boîte
témoin. Chez Gmail, chez Outlook. À chaque campagne.

Le correctif ne prend pas le gabarit brut : `{{Prénom}}` dans une ligne
d'objet est exactement le genre d'anomalie qu'un filtre pèse, et une
copie notée là-dessus mesurerait elle-même au lieu de mesurer la
campagne — la raison pour laquelle le tampon voyage déjà dans un en-tête
et non dans le sujet. La copie est donc **rendue aussi, mais depuis la
ligne de personne** : chaque colonne est remplacée par son propre
en-tête, « Bonjour Prénom ». Même forme, même longueur, aucune valeur —
et la même chaîne pour toutes les boîtes, ce qui est aussi ce qui en
fait une mesure plutôt qu'un échantillon. `SeedCopyContent` porte
désormais le sujet, parce qu'il se personnalise comme le corps et qu'il
est la seule ligne que toute boîte affiche dans sa liste.

**Deux constats plus petits du même tour.** L'en-tête de tampon était
fusionné avec `+`, qui garde la valeur de GAUCHE : un appelant nommant
cet en-tête aurait remplacé le tampon anti-falsification par le sien, et
une copie dont le tampon ne vérifie pas est une copie que le
consommateur ne reconnaît jamais, ne consigne jamais et ne supprime
jamais — elle reste dans la boîte témoin avec le texte du publipostage
dedans. Latent avec l'unique appelant d'aujourd'hui, hérité en silence
par le suivant. `array_merge()`, et le commentaire dit enfin ce que le
code fait.

Et le garde du routage automatique ne gardait rien quand il n'y avait
aucune boîte : `boxesBlindToSpam()` compte les boîtes aveugles, donc sans
boîte il compte zéro — « rien d'anormal » et « rien de mesuré » donnant
le même chiffre, ce qui est le plus vieux piège de cette page et ce que
le tableau des résultats énonce justement à part. Une unité pouvait armer
l'interrupteur avant d'avoir rien déclaré, ajouter ensuite une boîte
limitée à sa réception, et voir le balayage rerouter un fournisseur sur
exactement la preuve que le garde existe pour refuser.
`measuresSpamReliably()` pose les deux conditions en un seul endroit, et
**le balayage quotidien la repose avant d'appliquer** : l'écran arme,
mais la configuration bouge ensuite et c'est le balayage qui agit. Le
renoncement est journalisé plutôt que silencieux, sinon personne ne peut
dater le jour où le site a cessé d'appliquer.

Et le même garde **échouait encore ouvert** de deux manières qu'un
second passage a trouvées : `toggleRouting()` était la seule des quatre
routes témoins sans retour anticipé sur « module absent », donc une
chaîne `?->` lisait « pas de module » comme « rien d'anormal » ; et
`boxesBlindToSpam()`, qui attrape ses erreurs et rend zéro, servait à la
fois d'affichage et de garde — « je ne sais pas répondre » y devenait
« tout va bien ». Les deux usages sont maintenant séparés : la lecture
des dossiers rend `null` quand elle échoue, l'écran continue de lire
zéro, et le garde refuse. **Une leniency juste sur un écran est fausse
sur une porte.**

### Reporté

- ~~Rapprocher un fournisseur de messagerie d'un domaine destinataire
  autre que le sien.~~ **Livré en #422**, voir « Suite : le vrai
  fournisseur d'un domaine » ci-dessous.
- ~~**Une tendance dans le temps** (ce fournisseur se dégrade-t-il ?) :
  même raison qu'en IT-06, rien ne la réclame tant que personne n'a
  regardé la page deux fois.~~ **Livré, #420**, avec celle d'IT-06, dont
  le report porte le détail. Deux choses tiennent à cette page-ci :
  **une courbe par fournisseur**, parce que la question est comparative —
  un fournisseur qui se met à filtrer se lit contre ceux qui ne le font
  pas (mainteneur, 27 septembre) ; et **un seuil propre à la semaine**,
  `LandingTrend::MINIMUM_MAILINGS`, un publipostage mesuré (mainteneur,
  27 septembre).

  **La première version réutilisait `MINIMUM_RUNS` et c'était faux**, pour
  une raison qui vaut d'être gardée : l'argument était « même preuve, même
  jugement », et il ignorait la fenêtre. Ces cinq publipostages sont cinq
  **par trente jours** (`SEEDS_WINDOW`) ; réutilisés comme seuil
  hebdomadaire ils sont quatre fois plus stricts que la constante ne l'a
  jamais voulu. À « trois à cinq boîtes et quelques publipostages par an »
  — le volume que ce dépôt énonce lui-même — aucune semaine n'atteint
  cinq : toutes les séries étaient vides, le filtre `drawable()` que cette
  classe portait alors ne rendait rien, et la carte ne pouvait afficher que
  son propre état vide. La fonction était inerte, et mesurée inerte avant
  d'être corrigée (`Claude review`).

  **Et ce filtre a disparu avec le seuil**, parce que son mutant survivait :
  à un publipostage, il ne pouvait plus jamais filtrer. La requête écarte
  déjà les copies en attente, donc un fournisseur n'entre dans la table
  qu'avec au moins un envoi répondu, qui franchit un seuil de un. Une
  frontière à deux mécanismes est la forme dont le mutant survit parce que
  chaque copie masque l'absence de l'autre — cinquième occurrence dans ce
  chantier. Un test épingle l'invariant à la place du garde.

  **Un seuil calibré pour une fenêtre n'est pas un seuil pour une autre**,
  quelle que soit la ressemblance des preuves qu'il juge. Celui qui l'a
  remplacé refuse zéro preuve au lieu d'en exiger cinq, parce que
  `MINIMUM_RUNS` garde une action automatique là où celui-ci ne fait que
  montrer un chiffre à quelqu'un qui peut le pondérer — et `sample` va
  jusqu'à l'infobulle pour qu'il le puisse.

  Ironie utile : `AuthenticationTrend`, écrit dans la même PR, refuse
  explicitement de réutiliser `MINIMUM_RUNS` pour exactement cette
  raison. J'avais écrit l'argument et ne l'avais pas appliqué une classe
  plus loin.

  Un fournisseur mesuré trop mince est **laissé hors du graphique**
  plutôt que dessiné en ligne vide : une entrée de légende sans ligne se
  lit « il n'a rien délivré », l'inverse de « pas assez mesuré pour le
  dire ». Il reste dans le tableau au-dessus, qui ne prétend pas faire
  une tendance.
- **Proposer un relais autrement que « le suivant dans la voie ».** Un
  classement calculé à partir des résultats par relais supposerait
  d'avoir mesuré chaque fournisseur depuis chaque relais, ce qu'une unité
  qui envoie quelques fois par an n'aura jamais. **Suivi en #423**, qui
  existe surtout pour porter cette raison : sans elle, l'idée revient
  périodiquement comme une évidence.

### Suite : le vrai fournisseur d'un domaine (#422)

Une famille écrite à `prenom@famille.be` mais hébergée chez Google est
désormais comptée dans « gmail.com » et suit le relais choisi pour
gmail.com. Le vrai fournisseur se lit dans les enregistrements MX du
domaine, et trois décisions portent tout le reste.

**Aucune résolution DNS sur le chemin d'envoi.** Le transport lit un
cache, `mail_domain_providers`, et n'y écrit qu'une chose : qu'un domaine
existe. La lecture des MX appartient à une tâche quotidienne, bornée en
nombre (sept cent cinquante domaines, de quoi relire le plafond du cache en
une semaine) et en temps (vingt secondes d'horloge, puisque
`dns_get_record()` n'a pas de délai propre), avec une réponse valable
sept jours et, en cas d'échec, la dernière bonne réponse conservée et un
recul de 1, 2, 4 puis 7 jours. Un test lit le code du chemin d'envoi et
refuse toute fonction de résolution.

**Les domaines viennent des envois eux-mêmes.** Rien n'agrégeait les
domaines destinataires ; les déduire des adresses aurait voulu
déchiffrer chaque jour l'adresse de chaque membre pour lire ce que le
transport voit déjà passer en clair. Le chemin d'envoi note donc un
domaine inconnu — une ligne, sans adresse — et la tâche l'oublie six mois
après le dernier envoi.

**Les clés restent celles de l'écran.** Google devient « gmail.com »,
Microsoft « outlook.com » : un vocabulaire neuf aurait coupé en deux
chaque résultat mesuré et chaque décision de routage déjà enregistrée.
Le rattachement se fait à la lecture des résultats, pas à leur écriture,
si bien qu'une boîte mesurée avant que son domaine soit résolu rejoint sa
colonne avec tout son historique. Un MX que la liste ne connaît pas
garde le nom du domaine, ce que le site faisait déjà : mieux vaut ne pas
rattacher que rattacher au mauvais fournisseur.

L'écran dit combien de domaines ont été rattachés, jamais lesquels : un
domaine personnel peut nommer une famille. C'est aussi pourquoi le
domaine est **chiffré** dans `mail_domain_providers` (SECURITY.md §5),
avec un index aveugle pour l'unicité et chaque recherche exacte ; seule
la clé du fournisseur reste en clair. Conséquence : plus aucune jointure
SQL n'est possible sur le domaine, et `SeedCopyRepository` regroupe ses
résultats en PHP, à travers le cache lu une fois en mémoire — les envois
toujours comptés une seule fois par fournisseur, et la case partagée par
deux boîtes gardant le pire verdict. La page RGPD énonce la lecture
DNS (seul le domaine est interrogé, aucun nouveau sous-traitant) et sa
durée de conservation.

### Suite : les exceptions d'acheminement par destinataire (#1831)

Le superadmin peut maintenant faire passer une **famille de messagerie**
(Microsoft, Google, Apple, Yahoo, Proton) ou un **domaine exact** par un
autre relais, voie par voie, depuis un tableau unique « Ordre des
relais » sur la page « Acheminement ». Feuille de route :
`CHANTIER-1831-acheminement-par-destinataire.md` ; décisions D1 à D8 et
constats C1 à C10 : `ANALYSE-1831-acheminement-par-destinataire.md`.

**Une table et un seul résolveur.** `mail_routing_rules` remplace le
réglage JSON des boîtes témoins, supprimé à la migration sans reprise
(D3) : une ligne par cible et par origine (manuelle ou témoins), une
colonne par voie où NULL veut dire « ordre habituel » (D2), le domaine
exact chiffré avec un index aveugle. `DomainPreferences` décide dans un
ordre fixe : domaine exact, famille, proposition des témoins (masse
seulement), ordre habituel (D7). La première ligne trouvée décide pour
la voie, même vide.

**Deux décisions de ce document sont révisées.** D13 : voir la révision
dans IT-07 ci-dessus. D15 : inchangée, et c'est elle qui passe en
premier — voir le complément dans IT-02.

**La voie Authentification dit enfin vrai.** La réinitialisation du mot
de passe et les confirmations d'adresse partaient en transactionnel
(constat C2) ; une finalité `MailPurpose::AccountAccess` les fait passer
par la voie Authentification, avec ses relais, son quota et ses
exceptions. La capture continue de n'exempter que le lien de connexion
(D5).

**Un publipostage partagé entre deux relais prend la cadence la plus
prudente** des relais concernés (D4, `BulkCadence`), et chaque copie
témoin retient le relais qui l'a acceptée (`relay_id`, constat C4) : la
page des boîtes témoins dit par quels relais un fournisseur a été mesuré.

**Ce qui reste tel quel, et documenté** (ARCHITECTURE §8.106) : les
sondes à relais imposé hors de la chaîne (C7), le coupe-circuit qui ne
voit que les refus synchrones (C8), un message à plusieurs `To` sans
préférence (C9), une relance qui applique l'exception du moment où elle
repart (C10).
