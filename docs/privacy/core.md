# Le cœur du site — protection des données

Le détail du traitement des données personnelles par le cœur de ScoutMagic, présent sur toute installation, quels que soient les modules actifs. Ce document décrit le logiciel ; la notice publiée par chaque site dit ce que son unité en fait.

Les faits structurés — finalité, données, base légale, durée — sont déclarés dans `core/Privacy/CoreProvider/CoreProcessingDeclarations.php` : c'est là que la notice les lit. Ce fichier garde le récit, le pourquoi et le comment.

Les sections gardent la numérotation de l'ancienne page « Protection des données », que ce document a remplacée.

**Modifications de cette politique** : En cas de modification de cette politique de confidentialité, la date de dernière mise à jour ci-dessus sera modifiée. Nous vous encourageons à consulter régulièrement cette page pour rester informé.

## 1. Qui sommes-nous et objet de cette politique

Cette politique de confidentialité décrit de manière exhaustive comment notre unité scoute traite vos données personnelles dans le cadre de ce site web, conformément au Règlement Général sur la Protection des Données (RGPD — Règlement UE 2016/679) et à la législation belge en matière de protection de la vie privée.

### 1.1. Identité du responsable du traitement

**Responsable du traitement** : L'unité scoute, représentée par son Staff d'unité — jamais une personne physique, jamais ScoutMagic.

**Contact RGPD** : Pour toute question relative à vos données personnelles ou pour exercer vos droits, contactez-nous à l'adresse email indiquée sur la page de contact du site. Nous répondons dans un délai d'un mois, qui peut être prolongé de deux mois si la demande est complexe ; nous vous en informons alors dans le premier mois (article 12.3 du RGPD).

### 1.2. Cadre légal et fédération

Notre unité est affiliée à la fédération [Les Scouts ASBL](https://www.lesscouts.be) (n° d'entreprise BE0409580916, 21 rue de Dublin, 1050 Ixelles). Les données des membres sont également soumises à la [politique de protection des données de la fédération](https://www.lesscouts.be/fr/ressources-scouts/administratif-1/web-et-vie-privee/protection-des-donnees-personnelles), qui s'applique en complément de la présente page, notamment pour les traitements effectués via la plateforme [Desk](https://desk.lesscouts.be).

### 1.3. Prise de connaissance de cette politique

Cette politique informe les membres et leurs représentants légaux de la façon dont leurs données sont traitées. Elle ne se signe pas et ne s'accepte pas : ni la participation aux activités, ni l'inscription d'un membre, ni la création d'un compte ne valent consentement à un traitement.

**Chaque version publiée est archivée.** Le texte en vigueur — la notice que le site remplit lui-même, ou le texte que l'unité a rédigé ou fait rédiger par l'IA — est enregistré la première fois qu'il est affiché, avec sa date : c'est la date « Dernière mise à jour » de la page. La page `/rgpd` montre la version en vigueur ; chaque version reste consultable à l'adresse `/rgpd/` suivie de son numéro tant qu'elle est conservée (voir la durée de conservation plus bas), et une version qui n'est plus en vigueur le dit. Un texte sans la mention « Dernière mise à jour » affiche quand même la date de sa version. Seul le compte qui a enregistré un texte de l'unité est noté avec la version ; à l'effacement de ce compte, la version reste et son auteur est retiré.

**À la connexion**, la case « J'ai pris connaissance de la politique de protection des données » est obligatoire, quelle que soit la méthode. Elle constate une lecture, elle ne recueille aucun accord. Quand la session s'ouvre, le site enregistre **quelle version** était affichée, **quand**, l'adresse e-mail utilisée (**chiffrée**, avec son empreinte) et le compte. Pour le lien envoyé par e-mail, la version cochée est gardée avec le lien jusqu'à l'ouverture de la session. Une version périmée ne bloque pas la connexion : c'est celle qui était affichée qui est enregistrée. Aucune ligne n'est écrite au journal pour une prise de connaissance, aucun rappel n'est envoyé, et aucune liste de « retardataires » n'existe. Le Staff d'unité voit, sur la fiche d'un membre, la dernière prise de connaissance par l'une de ses adresses, avec un lien vers la version lue. La case du formulaire public d'inscription dit la même chose, sans que rien ne soit enregistré.

### 1.4. Formation des animateurs

Tous les animateurs de notre unité suivent régulièrement la formation [Code Qualité des Adultes](https://www.lesscouts.be/fr/le-scoutisme/la-federation-les-scouts/les-positions-federales/code-qualite-des-adultes) de la fédération Les Scouts, qui inclut une sensibilisation à la gestion des données personnelles et au respect de la vie privée des membres.

### 1.5. Logiciel open source

Ce site utilise un logiciel open source développé pour les unités scoutes belges, publié sous licence [AGPL-3.0](https://www.gnu.org/licenses/agpl-3.0.html). Le code source est disponible publiquement et auditable. Les principales dépendances open source utilisées sont :

- **PHP** (≥8.1) — langage de programmation
- **Twig** (^3.0) — moteur de templates avec auto-échappement pour prévenir les failles XSS
- **PHPMailer** (^6.9) — envoi d'emails sécurisés avec support DKIM
- **Bootstrap** (5.3.3) — framework CSS responsive

Ces composants sont maintenus par leurs communautés respectives et font l'objet de mises à jour de sécurité régulières.

### 1.6. Vérification des mises à jour

Le site est averti par GitHub, via un webhook (une requête entrante depuis github.com vers le site), lorsqu'une nouvelle version du logiciel est publiée, ou — si le mode développement est activé, réservé aux environnements de test — lorsqu'un nouveau commit est envoyé sur la branche surveillée. Le site interroge également ponctuellement l'API publique de GitHub (api.github.com) pour télécharger l'archive d'une mise à jour lors de son installation, automatique ou déclenchée par un administrateur. Aucune donnée personnelle ne transite dans ces échanges, dans un sens comme dans l'autre : il s'agit uniquement de métadonnées publiques (numéro de version, notes de version) et du code source du logiciel lui-même. GitHub n'est donc pas un sous-traitant au sens du RGPD pour ce site — il s'agit d'une intégration technique, mentionnée ici par souci de transparence.

### 1.7. Contrôle de sécurité de l'hébergement

Une fois par semaine, le site compare les versions des logiciels que l'hébergeur fait tourner pour lui (PHP, serveur de base de données, OpenSSL, cURL) avec trois sources publiques : la liste des versions de PHP publiée par php.net, le service endoflife.date pour les fins de support, et la base nationale des vulnérabilités des États-Unis (NVD, tenue par le NIST) pour les failles de sécurité connues. Ces requêtes ne transmettent que les numéros de version consultés et, comme toute connexion, l'adresse du serveur qui héberge le site. Aucune donnée personnelle ne transite dans ces échanges : ces services ne sont donc pas des sous-traitants au sens du RGPD pour ce site — il s'agit d'une intégration technique, mentionnée ici par souci de transparence.

## 2. Quelles données collectons-nous et pourquoi

### 2.1. Gestion des comptes et authentification

**Finalité** : Permettre l'accès sécurisé au site et gérer l'identité des utilisateurs.

**Données traitées** :

- **Adresse email** (chiffrée) — authentification et envoi de liens magiques
- **Nom et prénom** (chiffrés) — affichage du profil
- **Mot de passe** (haché de manière irréversible) — authentification par mot de passe
- **Clés WebAuthn** (optionnel) — authentification par passkey
- **Application d'authentification** (optionnel) — si vous en configurez une depuis « Mon compte », le site garde la **clé secrète** que votre téléphone partage avec lui pour calculer le code à 6 chiffres demandé après votre mot de passe. Cette clé est **chiffrée** dans la base ; elle ne vous est montrée qu'au moment de l'ajout, n'est jamais envoyée par e-mail ni inscrite au journal. Le site retient aussi la **date d'ajout**, celle de la **dernière utilisation** et le numéro de la dernière période de 30 secondes acceptée (pour qu'un même code ne serve qu'une fois). Vous pouvez la retirer à tout moment ; elle disparaît avec votre compte. L'ajout, le remplacement et le retrait sont inscrits au journal d'audit, sans la clé.
- **Connexion renforcée** (optionnel) — si vous l'activez vous-même depuis « Mon compte », le site retient la **date** de ce choix, effacée si vous la désactivez. Quand l'unité l'exige pour votre rôle, rien n'est retenu sur votre compte : le site le déduit de votre rôle. L'activation et la désactivation sont inscrites au journal d'audit.
- **Date à laquelle le site a constaté que l'adresse du compte n'est plus celle d'un membre** — notée seulement pour un compte qui a un mot de passe, une clé, un appareil synchronisé, une application d'authentification ou la connexion renforcée choisie. Au plus tôt 30 jours après cette date, et 30 jours après le premier import Desk de l'année, le mot de passe, les clés, l'application d'authentification et le choix de connexion renforcée sont supprimés et les appareils synchronisés révoqués (ils n'ouvrent plus rien ; leur empreinte et leur nom restent avec le compte) ; la date est alors effacée. Elle l'est aussi quand l'adresse redevient celle d'un membre : les accès sont alors gardés. Le délai recommence si le contrôle quotidien s'est arrêté plus de sept jours. Les comptes des administrateurs du site ne sont pas concernés
- **Photo de compte** (optionnel) — une photo que vous choisissez vous-même depuis « Mon compte », affichée à côté de votre nom sur le site (menu, en-tête, messages des groupes de discussion). Vous seul pouvez la déposer ou la retirer : personne d'autre, administrateur compris, ne peut la modifier depuis le site. Elle n'est visible que des personnes connectées, elle n'est jamais publiée publiquement ni transmise à un tiers, et la retirer supprime réellement le fichier. Sans photo, ce sont vos initiales qui s'affichent — cette donnée est facultative et le site fonctionne entièrement sans elle.
- **Signature personnelle** (optionnel) — une signature que vous choisissez vous-même d'enregistrer depuis « Mon compte » (« Ma signature »), tracée ou importée, pour signer plus tard des documents sur le site sans la refaire à chaque fois. Le site n'en garde que l'**image**, réencodée en PNG (sans les métadonnées du fichier d'origine), et **jamais la manière dont elle a été tracée** (vitesse, pression, ordre des traits) : ce n'est donc pas une donnée biométrique. Elle est **chiffrée au repos** (AES-256-GCM), rattachée à votre compte et non à une fiche de membre, et vous seul pouvez la voir, la remplacer, la supprimer ou l'utiliser : personne d'autre, administrateur compris, ne peut la lire ni l'apposer à votre place, et elle n'est jamais servie depuis une adresse publique. Elle n'est apposée sur un document qu'après votre confirmation explicite, document par document. Le journal d'audit n'en retient que l'identifiant de votre compte, la date de l'action et, si votre compte est désactivé, l'identifiant de l'administrateur qui l'a fait ; jamais l'image. **Base légale** : votre consentement, que vous retirez à tout moment en la supprimant. Elle est effacée quand vous la supprimez, quand votre compte est désactivé, et avec votre compte. Un document que vous avez déjà signé garde la signature qui y a été incorporée au moment de la signature : il est conservé selon la durée propre au module qui l'a produit (pour les locations, le délai de conservation des réservations décrit en section 3.1), et ni le remplacement ni la suppression de votre signature ne le modifient.
- **Centre de notifications** (identifiants connectés) — le site conserve un historique de vos notifications (par exemple : nouvel évènement au calendrier, nouvel album photo, email groupé reçu, tâche d'arrière-plan terminée), chacune associée à un type déclaré et affichée dans votre centre de notifications personnel. Le titre et le contenu de chaque notification sont chiffrés au repos ; ils ne sont jamais partagés avec un tiers ni consignés en clair dans le journal d'audit (celui-ci n'enregistre que le type de notification et le compte destinataire). Quand une notification vient du geste d'une autre personne, une empreinte chiffrée à sens unique (qui, pour qui, de quel type) est conservée avec elle : elle permet d'en limiter le nombre par heure, sans que la notification dise qui en est l'auteur.
- **Astuces déjà vues** (identifiants connectés) — le site vous propose de temps en temps, dans une petite fenêtre, un sujet d'aide que vous n'avez jamais vu (« Le saviez-vous ? »). Il conserve pour cela la liste des sujets déjà proposés à votre compte et, le cas échéant, la date avant laquelle plus rien ne vous sera proposé (fermeture ordinaire, ou report d'une semaine que vous avez demandé). Ce sont des **préférences d'affichage** et non une trace de lecture : le site n'enregistre jamais que vous avez ouvert une page d'aide, personne d'autre que vous ne voit cette liste, aucune statistique n'en est tirée, et rien n'est inscrit au journal d'audit. Aucun cookie n'est déposé pour cela — l'état est rattaché à votre compte, de sorte que vous retrouvez la même progression sur tous vos appareils. Le bouton « Revoir les astuces » de « Mon compte » efface cette liste ; le réglage peut par ailleurs être désactivé pour toute l'unité.
- **Souscription aux notifications push** (optionnel, par appareil) — endpoint et clés de chiffrement générées par votre navigateur (chiffrées au repos), ainsi qu'un nom d'appareil dérivé automatiquement de votre navigateur (ex. « Chrome sur Windows », pour vous aider à distinguer vos appareils dans « Mon compte »). Vous choisissez, par type de notification, si vous souhaitez le recevoir en notification push, dans le centre de notifications, et/ou par email (certains types sont imposés par l'unité et ne peuvent pas être désactivés). Vous pouvez également définir une plage horaire de silence (aucune notification push envoyée durant cette plage, elle attend la fin de la plage) et activer un mode discret (le contenu de la notification push n'affiche alors qu'un texte générique, le détail restant visible uniquement dans le centre de notifications une fois le site ouvert).
- **Fin d'une souscription aux notifications push** — une souscription n'appartient qu'au compte connecté sur l'appareil : elle est supprimée quand vous vous déconnectez, et quand un autre compte active les notifications sur le même appareil. Une notification destinée à un autre compte que celui connecté n'affiche jamais son contenu sur l'appareil, sauf sur un appareil dont la configuration a été enregistrée avant la mise à jour, jusqu'au chargement de la prochaine page.
- **Carte « Bien démarrer dans votre unité »** (identifiants connectés) — la page d'accueil propose quelques raccourcis pour bien démarrer (installer l'application, une clé numérique, les notifications, l'abonnement au calendrier, une adresse e-mail familiale). Le site retient uniquement la **date** à laquelle vous avez choisi « Ne plus afficher », et, pour l'abonnement au calendrier et l'adresse familiale, le fait que vous les avez marqués « C'est fait » ou « Pas utile » — sans distinguer les deux réponses. Les autres étapes ne sont jamais enregistrées : le site les déduit de votre compte et de votre appareil à chaque visite. Ce sont des **préférences d'affichage**, rattachées à votre compte et non à l'appareil ; aucun cookie n'est déposé pour cela, aucune empreinte de votre appareil n'est créée, personne d'autre que vous ne les voit, et rien n'est inscrit au journal d'audit. Ils figurent dans la copie de vos données (bloc « Compte d'accès »). L'étape de l'agenda disparaît aussi quand le module Calendrier présume votre agenda abonné ; ce qu'il retient pour cela est décrit dans `modules/calendar/PRIVACY.md`. Le bouton « Revoir les astuces » de « Mon compte » efface ces choix, et eux seuls : la carte et ses étapes vous sont alors reproposées, sans que vos réglages réels (clé numérique, notifications, adresses, abonnements) soient modifiés.
- **Réponses à la fenêtre de bienvenue de l'application** (identifiants connectés) — lorsque le site est installé comme application sur votre appareil, il vous propose, après une connexion, de configurer une clé numérique et d'activer les notifications. Pour chacune des deux propositions que vous écartez (« Plus tard » ou fermeture de la fenêtre), le site retient la **date** de cette réponse, et uniquement elle, afin de ne plus vous la reposer ; vous gardez la main depuis « Mon compte ». Configurer l'une ou l'autre n'inscrit rien ici : la clé est enregistrée comme toute clé numérique, et l'autorisation des notifications vaut appareil par appareil et c'est votre navigateur qui la conserve. Ce sont des **préférences d'affichage**, aucun cookie n'est déposé pour cela, aucune empreinte de votre appareil n'est créée, personne d'autre que vous ne les voit, et rien n'est inscrit au journal d'audit. Elles figurent dans la copie de vos données (bloc « Compte d'accès »).

**Base légale** : Exécution d'un contrat (accès au service) et intérêt légitime (sécurité, information des membres).

### 2.2. Gestion des membres de l'unité

**Finalité** : Gérer les inscriptions, organiser les activités, communiquer avec les membres et leurs familles.

**Données traitées** : Les données des membres sont importées depuis la plateforme [Desk](https://desk.lesscouts.be) de la fédération Les Scouts. L’identité, les coordonnées, les totems et les qualis sont chiffrés au repos (AES-256-GCM). Les codes techniques, dates de fonction et indicateurs sont conservés en clair :

- **Identité** : prénom, nom, genre, date de naissance
- **Contact** : téléphone, GSM, email (avec index aveugle), adresse postale (avec index aveugle sur une forme normalisée non lisible de l'adresse, utilisé uniquement pour suggérer une catégorie de cotisation selon le nombre de personnes au même foyer — jamais pour afficher ou retrouver l'adresse elle-même)
- **Vie scoute** : totem, quali, sizaine, fonction, branche — et, pour un animateur, l'éventuel **totem de section** qu'il porte dans une section pour une année (par exemple « Akela »), saisi par les chefs sur la page Staffs, chiffré au repos, jamais repris d'une année à l'autre
- **Photo** (optionnel, protégée par rôle) — affichage sur le site (trombinoscope, listes)

**Base légale** : Intérêt légitime (gestion de l'unité scoute).

**Documents privés** : L'espace personnel d'un membre (« Espace des animés ») peut afficher des documents qui lui sont propres — une attestation fiscale, une attestation de présence après un camp. Ces documents sont **chiffrés au repos** et ne sont accessibles qu'aux comptes explicitement liés à ce membre et aux **chefs d'unité**. Ces derniers y ont accès depuis la fiche du membre, dans un seul but : répondre à une famille qui n'a pas reçu son document et le lui renvoyer. **Chaque ouverture et chaque renvoi sont consignés au journal d'audit** (identifiants techniques uniquement, jamais de contenu, jamais d'adresse). Un animateur de section n'y a **aucun accès**, quel que soit son rôle. Ces documents sont déposés par le module Attestations lorsqu'il est actif (section 2.4).

**Adresse postale du responsable de section** : Le nom complet et l'adresse postale du chef désigné responsable d'une section sont affichés, sur la page de chaque membre de cette section, aux comptes liés à ce membre (le membre lui-même, ses parents) — afin de faciliter le contact avec le responsable. Cette information reste soumise aux mêmes règles de chiffrement et n'est jamais publique. Sur la page « Sections », le **nom complet** du responsable — jamais son adresse — est également affiché à **tout visiteur connecté**, qu'il soit ou non lié à cette section, afin qu'une famille puisse savoir qui anime chaque section ; un visiteur **non connecté** n'y voit que son nom d'usage — le totem, ou le prénom à défaut, jamais le nom de famille.

**Adresses email supplémentaires** : Depuis son espace personnel (« Espace des animés »), un membre peut ajouter une ou plusieurs adresses email en complément de celle importée depuis Desk (chiffrées au repos avec index aveugle, au même titre que l'adresse Desk). Le domaine d'une adresse ajoutée est vérifié par une requête DNS au moment de l'ajout (limiter les fautes de frappe) — cette vérification ne transmet l'adresse à aucun tiers, seul le nom de domaine est interrogé. L'adresse doit ensuite être confirmée via un lien de validation envoyé par email (valable 48h, à usage unique) avant d'être utilisée pour l'envoi des communications groupées ou pour se connecter au site. Ces adresses sont liées au membre lui-même (et non à l'année scoute en cours) : elles sont donc conservées d'une année à l'autre. Un membre peut supprimer une adresse secondaire à tout moment ; l'adresse Desk ne peut ni être modifiée ni supprimée depuis le site, mais peut, elle aussi, être désinscrite des envois groupés (voir « Module Envoi de mails » ci-dessous pour les modalités de désinscription, sans changement de la connexion).

**Fichier d'import Desk conservé** : Chaque import conserve le fichier CSV exporté depuis Desk qui l'a produit. Ce fichier contient, en clair à l'intérieur du document, l'ensemble des données listées ci-dessus pour toute l'unité — c'est l'artefact de données personnelles le plus dense du site. Il est **chiffré au repos**, n'est jamais écrit en clair de façon durable sur le serveur, n'est accessible qu'aux chefs d'unité, et **chaque téléchargement est consigné** dans le journal d'audit (identifiants techniques uniquement, jamais de contenu). Sa finalité est vérifiable : pouvoir réexaminer un import douteux en confrontant son rapport au fichier exact qui l'a produit. Sa durée de conservation figure en section 3.1.

**Photographies d’effectifs** : Chaque import conserve l’identifiant interne du membre, ses codes (tarif, section, fonction et formation), les indicateurs de départ et les faits suivants : première date de début de fonction connue parmi toutes les fonctions, indication que toutes les dates de début sont connues et présence dans l’année précédente (y compris inactive). Ces identifiants, codes, dates et indicateurs sont conservés en clair, sans dupliquer les données d’identité : aucun nom ni aucune date de naissance n’est recopié. La photographie est prise par le cœur du site, même si le module Cotisations est désactivé. Les données absentes des anciennes photographies restent inconnues, jamais reconstruites à partir des données actuelles. La conservation suit celle des imports Desk : deux années scoutes par défaut, durée configurable, puis suppression de la saison entière.

**Fiches fusionnées** : Lorsqu'un membre revient après une absence et qu'il a été recréé dans Desk au lieu de voir son ancienne fiche rouverte, un chef d'unité peut réunir les deux fiches. Rien n'est alors supprimé : l'historique (années, photos, badges, documents, périodes de section) est rattaché à la fiche conservée, et l'ancienne fiche est gardée, marquée comme fusionnée. L'ancien numéro de tiers Desk est enregistré comme alias de la fiche conservée, afin qu'un import ultérieur ne recrée pas la scission. Chaque fusion est consignée au journal d'audit sous forme d'identifiants numériques uniquement, jamais de noms.

**Historique d'appartenance aux sections** : Le site conserve, pour chaque membre, l'historique des sections auxquelles il a appartenu au fil des années scoutes (y compris un changement de section en cours d'année) — cette information (aucune donnée personnelle au-delà de la référence au membre et à la section) sert uniquement à déterminer quels documents de section (voir ci-dessous) un membre peut consulter, aujourd'hui comme pour les années passées.

**Marquage de départ** : Un chef ou un animateur peut indiquer qu'un animé ne reviendra probablement pas l'année scoute suivante, bien qu'il soit encore inscrit sur Desk — cette information alimente les projections de places et d'effectifs de l'unité. Le motif éventuellement renseigné (souvent une information sensible : conflit, situation familiale, difficulté de l'enfant, parfois de santé) est chiffré au repos et n'est jamais visible dans le journal d'audit ni dans un message d'erreur.

**Notes internes sur un membre** : Les chefs d'unité peuvent consigner, sur la fiche d'un membre, des notes libres datées — chacune portant son auteur et sa date. Elles servent à transmettre d'un staff au suivant ce qu'il faut savoir pour bien accompagner un enfant (par exemple une allergie signalée par la famille, ou une difficulté à prendre en compte lors d'une activité). Ce texte est écrit librement : il peut donc contenir des informations sensibles, y compris de santé ou relatives à la situation familiale. Il est **chiffré au repos** et n'apparaît **jamais** dans le journal d'audit, ni dans un message d'erreur, ni dans un export, ni dans un publipostage. Ces notes ne sont **pas visibles par le membre ni par ses parents** sur le site, ni sur sa page personnelle ni ailleurs, et ne sont accessibles qu'aux chefs d'unité — un animateur de section n'y a pas accès. La seule exception est le droit d'accès : la copie des données préparée pour répondre à une demande d'accès (section 2.17) contient ces notes, avec leurs dates mais sans leur auteur, sauf si le superadministrateur qui la relit les en écarte ou y masque un passage qui concerne un tiers. Chaque ajout, modification et suppression est consigné au journal d'audit sous forme d'identifiants numériques uniquement, jamais de contenu. Toute personne y ayant accès peut corriger ou supprimer une note, y compris celle d'un autre : une note écrite par erreur sur la mauvaise personne doit pouvoir disparaître. Les notes sont rattachées à la personne et non à une année scoute : voir leur durée de conservation en section 3.1.

**Documents de section** : Les responsables d'une section (carnets de camp, feuilles d'activité, listes de matériel) peuvent y déposer des documents, chiffrés au repos. Chaque document reste visible, sur sa propre page « Espace des animés », par tout membre ayant appartenu à cette section l'année scoute concernée — y compris les années précédentes, et même si la section a depuis été masquée ou n'a plus de membres actifs. Les documents PDF peuvent être compressés automatiquement en arrière-plan pour réduire leur taille (traitement effectué entièrement sur le serveur, jamais transmis à un service externe) ; le fichier reste consultable pendant toute la durée de cette opération.

### 2.3. Photos et droit à l'image

**Finalité** : Documenter les activités de l'unité, partager les souvenirs avec les parents et les membres, illustrer la vie scoute.

**Intérêt légitime et droit d'opposition** : Des photos des membres peuvent être prises lors des activités (réunions, camps, sorties) et partagées dans les espaces réservés aux membres et aux familles. Les parents et les membres **peuvent s'y opposer** et demander le retrait d'une photo. Toute **publication publique** d'une photo demande leur **accord**.

**Utilisation des photos** :

- **Partage aux parents** : Les photos sont partagées avec les parents et les membres de l'unité via des espaces privés (galeries protégées, emails aux parents).
- **Pas d'usage promotionnel** : Les photos ne sont pas utilisées à des fins promotionnelles ou commerciales par l'unité.
- **Pas de partage à la fédération sans consentement** : Les photos ne sont pas partagées avec la fédération Les Scouts ou des tiers externes sans consentement explicite supplémentaire.
- **Publication publique limitée** : Seules les photos des animateurs (trombinoscope) peuvent être publiées publiquement sur le site, avec leur accord.

**Droit de retrait** : Les parents ou les membres peuvent à tout moment demander le retrait d'une photo les concernant en contactant le responsable de l'unité. La demande est traitée dans un délai d'un mois au plus.

**Base légale** : Intérêt légitime pour la prise de photos, leur partage dans les espaces réservés et la documentation des activités de l'unité, avec droit d'opposition. Accord de la personne, ou de ses parents, pour toute publication publique.

### 2.4. Fonctionnalités optionnelles (modules)

Les fonctionnalités suivantes peuvent être activées ou désactivées par l'administrateur. Seuls les modules actifs traitent des données.

Le détail de chaque module est dans son propre fichier, `modules/<id>/PRIVACY.md` ; le [sommaire](README.md) les liste.

### 2.5. Sécurité et traçabilité

**Finalité** : Détecter et prévenir les abus, assurer la sécurité du site.

**Données traitées** : Journal d'audit contenant l'adresse IP, l'identifiant du compte (jamais l'email en clair), la date et l'action effectuée. Le site reconnaît aussi les robots qui cherchent des failles : il garde alors un index chiffré de l'adresse IP, jamais l'adresse elle-même dans ce relevé, et le nom de la règle reconnue. Selon le réglage choisi, il peut demander une courte vérification au navigateur, ou suspendre l'accès pour une durée limitée. Aucun cookie n'est déposé pour cela. Si l'unité l'a configuré, le site compare l'adresse d'une connexion **qui s'est déjà comportée comme un robot** à une liste d'adresses signalées, téléchargée chaque nuit de CrowdSec et consultée sur place : rien n'est transmis à CrowdSec sur les visiteurs. Si elle n'y figure pas, il peut demander sa réputation au service que l'unité a choisi (voir la section 4.1). Une visite ordinaire n'est jamais comparée ni transmise.

**Base légale** : Intérêt légitime (sécurité du système).

### 2.6. Messages en attente d'envoi

**Finalité** : Ne pas perdre un e-mail que le site voulait vous adresser lorsque aucun serveur d'envoi n'est disponible au moment voulu.

**Données traitées** : Le message entier — votre adresse, l'objet, le contenu et les pièces jointes éventuelles — conservé chiffré au repos (AES-256-GCM) et déchiffré uniquement au moment de la nouvelle tentative d'envoi.

**Portée** : Cette file ne contient que ce qui n'est pas encore parti ; ce n'est pas un archivage des e-mails envoyés. Un message parti en est effacé immédiatement, contenu compris. Les liens de connexion n'y entrent jamais : ils échouent tout de suite plutôt que d'être livrés trop tard.

**Base légale** : Intérêt légitime (fiabilité des communications du site).

### 2.7. Consultation hors ligne (uniquement avec votre consentement fonctionnel)

**Finalité** : Permettre de consulter certaines pages du site sans connexion internet, lorsque le site est installé comme application sur votre appareil.

**Données traitées** : Si vous acceptez les cookies fonctionnels et utilisez l'application installée, une copie des pages suivantes est enregistrée localement sur votre appareil : les pages publiques (accueil, contact, sections, protection des données), le calendrier, le centre de notifications, le trombinoscope, les staffs, les statistiques et les prévisions (pour les chefs), ainsi que **votre propre page personnelle et « Mon compte »** (accessibles uniquement à vous). La page personnelle d'un membre peut afficher le nom complet et l'adresse postale du chef désigné responsable de sa section, ainsi que ses fonctions — ces informations sont alors conservées localement dans les mêmes conditions que le reste de la page. Le trombinoscope affiche de même le téléphone et l'adresse e-mail des animateurs lorsque le réglage de l'unité le prévoit ; sa copie locale les contient alors aussi, et cesse de les contenir dès que ce réglage est désactivé et la page rafraîchie. Chaque page affiche les photos qu'elle montre normalement (photo du membre, photo de groupe d'une section, logo de branche d'âge), dans la même résolution réduite que celle utilisée en ligne. Cette copie locale n'inclut jamais vos documents privés, les données financières ni le contenu des emails groupés — ces contenus restent uniquement accessibles en ligne, quel que soit l'appareil. Chaque page consultée hors ligne affiche la date et l'heure de la copie enregistrée.

**Portée** : Cette copie locale est propre à l'appareil et au compte utilisé — un autre membre se connectant sur le même appareil ne peut pas y accéder, elle est effacée automatiquement à sa connexion. Elle est également effacée intégralement à votre déconnexion, ainsi qu'en cas de retrait du consentement aux cookies fonctionnels (page /cookies). Seule l'application installée enregistre de nouvelles copies ou les met à jour ; une simple visite du site depuis un onglet de navigateur ordinaire n'écrit jamais dans cette copie locale, même si elle peut continuer à la lire tant qu'elle reste valable.

**Base légale** : Consentement (retirable à tout moment depuis la page de gestion des cookies).

### 2.8. Assistant d'aide (uniquement si un fournisseur d'IA est configuré)

**Finalité** : Répondre en français à une question sur l'utilisation du site, à partir de sa documentation intégrée.

**Données traitées** : Uniquement le texte de la question que vous écrivez, et les sujets d'aide du site — qui sont de la documentation livrée avec le logiciel et ne contiennent aucune donnée de l'unité. **L'assistant ne consulte jamais la base de données** : ni les membres, ni les sections, ni les montants, ni sous forme agrégée ou anonymisée. Il ne peut donc pas répondre à une question portant sur une personne ou sur un montant, et il n'a aucun moyen technique d'y accéder.

**Transfert** : Votre question est transmise au fournisseur d'IA choisi par l'unité et **quitte les serveurs de ScoutMagic** ; ce fournisseur est alors un sous-traitant à part entière (voir section 4). Écrivez donc votre question sans y mettre de nom ni de coordonnées : rien de tel n'est nécessaire pour obtenir une réponse, et rien d'autre que votre question n'est envoyé — ni votre nom, ni votre adresse email, ni votre identifiant.

**Conservation** : Aucune. La conversation vit uniquement dans votre session : elle disparaît à votre déconnexion et après une heure d'inactivité. Elle n'est enregistrée dans aucune table, et le journal du site n'en retient que des compteurs — jamais le texte de vos questions. Les réponses de l'assistant, qui ne décrivent que le fonctionnement du site, sont mises en cache pour éviter de refaire le même appel ; ce cache ne contient aucune donnée personnelle et est purgé automatiquement.

**Base légale** : Intérêt légitime (aide à l'utilisation du site). La recherche dans l'aide, elle, fonctionne entièrement sur votre appareil, sans aucun appel extérieur, et reste disponible si l'unité n'a configuré aucun fournisseur d'IA.

### 2.9. Vérification de la délivrabilité des e-mails (sonde)

**Finalité** : Savoir où arrivent réellement les messages de l'unité — dans la boîte de réception ou dans les indésirables — ce qu'aucun site ne peut observer depuis l'extérieur. Un administrateur envoie un message de test à une adresse qu'il choisit, va regarder, et note lui-même le résultat.

**Données traitées** : L'adresse de destination saisie par l'administrateur, conservée **chiffrée** au repos (AES-256-GCM) et déchiffrée uniquement pour être réaffichée sur la page de configuration. Sont conservés avec elle la date d'envoi, le fournisseur d'envoi utilisé, la voie empruntée et le verdict saisi à la main. Il s'agit en pratique de l'adresse de l'administrateur lui-même, ou de l'adresse témoin d'un service d'analyse extérieur ; le site n'y écrit jamais l'adresse d'un membre de sa propre initiative.

**Si le message de test revient** : Lorsqu'un serveur de messagerie nous renvoie ce message de test comme non remis, nous ajoutons sur la même ligne la **catégorie** du refus (boîte pleine, adresse inexistante, message refusé, serveur injoignable), le code technique renvoyé et la date de ce refus — de quoi expliquer un « jamais reçu » qui, sans cela, resterait une énigme. Le texte que le serveur distant a écrit n'est **ni conservé ni affiché**, ici comme ailleurs : il recite l'adresse et n'apprendrait rien de plus. Ce rapprochement est souvent impossible — un serveur qui refuse avant de citer le message refusé ne renvoie aucune référence —, et la page se contente alors de ce que l'administrateur a constaté lui-même.

**Destinataire** : Le message de test part par le relais SMTP choisi (voir section 4.1) et arrive à l'adresse indiquée, comme n'importe quel e-mail du site. Aucun service d'analyse n'est appelé par le site : si un administrateur utilise l'adresse témoin d'un tel service, c'est lui qui consulte le résultat chez ce service, et le site ne communique avec lui d'aucune autre manière.

**Portée** : L'adresse n'apparaît ni dans le journal technique ni dans l'archive de diagnostic (« paquet de support »), qui ne portent que le fournisseur, la voie et le verdict. La sonde n'est jamais envoyée automatiquement : chaque envoi est une action explicite d'un administrateur.

**Base légale** : Intérêt légitime (fiabilité des communications du site).

### 2.10. Adresses qui refusent nos messages (rebonds)

**Finalité** : Savoir qu'une de vos adresses a cessé de recevoir nos messages, vous le dire, et arrêter d'écrire à une adresse qui refuse — ce qui protège l'acheminement du courrier de toute l'unité. Sans cela, l'unité continue d'écrire dans le vide et sa réputation d'expéditeur se dégrade pour tout le monde.

**Données traitées** : Lorsqu'un serveur de messagerie nous renvoie un message comme non remis, nous conservons l'adresse concernée **chiffrée** au repos (AES-256-GCM), la catégorie du refus (boîte pleine, adresse inexistante, message refusé, serveur injoignable), le code technique renvoyé, le nombre d'échecs, les dates du premier et du dernier refus, et la date de suspension le cas échéant. Une ligne par adresse, jamais une par fiche : une même adresse figurant sur les fiches de plusieurs enfants n'est enregistrée qu'une fois.

**La preuve que nous vous avons écrit** : Nous gardons, séparément, la date du dernier message envoyé à chaque destinataire. **L'adresse elle-même n'y figure pas**, même chiffrée : seule une empreinte irréversible permettant de reconnaître la même adresse, et une date. Sans cela, n'importe qui pourrait nous envoyer un faux avis de non-remise nommant votre adresse et la faire suspendre. Nous n'enregistrons donc un refus que si un message est effectivement parti vers cette adresse depuis le dernier refus enregistré : un refus est une réponse, et il lui faut un envoi à quoi répondre. Ce refus doit aussi citer le message auquel il répond : chacun de nos messages porte, dans ses en-têtes techniques, une marque signée (une date, une valeur aléatoire et une signature) qui ne contient pas votre adresse et que nous ne conservons pas. Cette date sert aussi à constater qu'une adresse refonctionne : un envoi qui ne provoque aucun refus efface le compteur du précédent.

**Ce que nous ne conservons pas** : Le texte que le serveur distant nous a renvoyé n'est jamais conservé ni affiché. Il cite votre adresse, il est rédigé par un logiciel tiers, et il ne vous apprendrait rien — nous le lisons pour en extraire le code, puis nous le jetons. L'adresse n'apparaît ni dans le journal technique, ni dans les notifications qui vous sont envoyées, ni dans l'archive de diagnostic.

**Ce que vous pouvez faire** : La raison et la marche à suivre s'affichent sur la page de vos adresses, en français ordinaire, pour votre adresse principale et pour toute adresse secondaire dont vous avez suivi le lien de confirmation — une adresse que vous avez seulement déclarée, sans l'avoir confirmée, n'y montre rien, faute de quoi il suffirait de déclarer l'adresse d'un autre pour lire son état et lever sa suspension. Vous pouvez y réactiver vous-même une adresse suspendue : c'est le site qui l'a suspendue, c'est donc à vous de décider qu'elle refonctionne. Un administrateur peut lui aussi lever une suspension, mais il ne peut pas réactiver une adresse que vous avez vous-même désactivée : ce sont deux décisions différentes et elles appartiennent à deux personnes différentes.

**Destinataire** : Personne. Ces informations ne quittent pas le site et ne sont transmises à aucun tiers.

**Base légale** : Intérêt légitime (fiabilité des communications du site, et information de la personne concernée).

### 2.11. Rapports d'authentification du domaine (DMARC)

**Finalité** : Savoir quels serveurs envoient du courrier en se présentant sous le nom de domaine de l'unité, et si ces messages sont correctement authentifiés. Cela permet de repérer un outil oublié qui écrit encore au nom de l'unité, et d'éviter de durcir la politique d'authentification du domaine d'une manière qui ferait disparaître silencieusement des messages légitimes.

**Données traitées** : **Aucune donnée vous concernant.** Les grands fournisseurs de messagerie nous envoient chaque jour un résumé statistique de ce qu'ils ont reçu en notre nom. Ce résumé ne contient **que des compteurs et des adresses de serveurs expéditeurs** : le nom du fournisseur qui rapporte, le domaine concerné, la période, la politique publiée, l'adresse du serveur ayant envoyé, le nombre de messages et le résultat de l'authentification. Il ne nomme **aucun destinataire**, ne contient **aucun objet** et **aucun contenu de message**. Nous conservons ces résumés tels quels, sans les rapprocher d'aucune fiche ni d'aucune adresse de membre. Pour reconnaître nos propres serveurs, nous relevons aussi, sur les messages que le site s'envoie à lui-même (boîtes témoins, vérification des retours), l'adresse du serveur d'où ils sont partis ; elle est oubliée après 90 jours.

**Ce que nous refusons** : Il existe une seconde sorte de rapport, dite « forensique », qui joint une copie du message en cause — et donc l'adresse de la personne à qui nous écrivions, l'objet et le contenu. Notre configuration ne les demande pas, et le site ne les traite pas.

**Destinataire** : Personne. Ces résumés ne quittent pas le site. Pour dire à qui appartient un serveur expéditeur, le site interroge le DNS public sur l'adresse de ce serveur, et sur rien d'autre. L'archive de diagnostic qu'un administrateur peut produire pour obtenir de l'aide n'en emporte que des totaux, jamais une adresse de serveur.

**Base légale** : Intérêt légitime (sécurité et fiabilité des communications de l'unité).

### 2.12. Fiche de contact d'un membre (code QR et fichier)

**Finalité** : Permettre à un chef d'unité d'enregistrer les coordonnées d'un membre dans le carnet d'adresses de son propre téléphone ou de son ordinateur, sans les recopier à la main.

**Données traitées** : Le nom et le prénom, le totem, l'unité et la section, la fonction de l'année scoute en cours, les adresses e-mail connues, les deux numéros de téléphone provenant de Desk, les adresses postales, la photo et l'historique des fonctions année par année. Ces données existent déjà sur la fiche du membre : aucune nouvelle donnée n'est collectée pour cette fonctionnalité.

**Ce qui n'y figure jamais** : Le **champ Handicap, qui est une donnée de santé**, l'assurance complémentaire, le sexe, la date de naissance, l'identifiant Desk, la patrouille, le niveau de formation et les consentements de communication. Le code QR ne porte pas la photo.

**Qui peut la produire** : Uniquement un chef d'unité (*role_min: admin*), depuis la fiche d'un membre dans l'Espace chefs d'U. Le bouton n'existe sur aucune autre page du site, et en particulier pas sur le trombinoscope.

**Destinataire** : L'appareil personnel de la personne qui produit la fiche, et lui seul. Aucun service extérieur n'intervient : le code QR est fabriqué par le site lui-même, et la fiche n'est jamais écrite sur le disque du serveur — elle est produite en mémoire et transmise directement.

**Ce que cela implique** : Une fois descendue sur un appareil, la copie appartient à cet appareil : elle suit ses sauvegardes, elle ne se met pas à jour toute seule, et le site n'a plus aucun moyen de l'effacer. C'est la raison pour laquelle chaque fiche produite est consignée au journal du site, avec l'identifiant du membre concerné et rien d'autre — ni son nom, ni son adresse, ni un numéro.

**Base légale** : Intérêt légitime (organisation de l'unité et communication entre l'équipe d'animation et les familles).

### 2.13. Identifiants d'appareil pour la synchronisation des contacts

**Finalité** : Permettre au carnet d'adresses d'un téléphone ou d'un ordinateur de se tenir à jour tout seul avec les coordonnées des animateurs et du Staff d'unité. Les clients de carnet d'adresses ne savent s'authentifier qu'avec un identifiant et un mot de passe dédiés : aucune des méthodes de connexion du site ne convient à un logiciel qui se synchronise en arrière-plan.

**Données traitées** : Pour chaque appareil enregistré, le compte auquel il appartient, le nom que son propriétaire lui a donné, la date de création, la date de dernière synchronisation et la date de révocation éventuelle. **Le mot de passe n'est jamais conservé en clair** : seule une empreinte irréversible l'est, et le mot de passe lui-même n'est affiché qu'une seule fois, à la création.

**Qui peut en créer** : Uniquement un chef d'unité ou un superadministrateur, pour son propre compte. Le droit est revérifié **à chaque requête** : une personne qui quitte le Staff d'unité perd la synchronisation au passage suivant, sans qu'aucune révocation manuelle soit nécessaire.

**Ce qui est consigné** : La création d'un appareil, sa révocation et les échecs d'authentification, avec des identifiants techniques et rien d'autre — jamais un mot de passe, jamais un nom, jamais une adresse. Les synchronisations réussies ne sont pas consignées : elles arrivent toutes les quelques minutes.

**Destinataire** : L'appareil personnel de la personne qui l'a enregistré, et lui seul. Aucun service extérieur n'intervient.

**Ce que cela implique** : La copie descendue appartient à l'appareil : elle suit ses sauvegardes et le site n'a plus aucun moyen de l'effacer. Révoquer un appareil arrête les synchronisations suivantes, rien de plus. Un superadministrateur peut à tout moment couper la synchronisation pour tout le site et révoquer n'importe quel appareil.

**Base légale** : Intérêt légitime (organisation de l'unité et communication au sein de l'équipe d'animation).

### 2.14. Carnet d'adresses synchronisé (CardDAV)

**Finalité** : Ce que les identifiants d'appareil ci-dessus permettent de lire. Le carnet d'adresses d'un téléphone ou d'un ordinateur autorisé se tient à jour tout seul avec les coordonnées de l'équipe d'animation, au lieu qu'un fichier soit réexporté et renvoyé à chaque changement.

**Qui figure dans ce carnet** : **Les animateurs et le Staff d'unité de l'année en cours, et personne d'autre.** Aucun animé, aucun numéro de téléphone de parent. C'est exactement l'ensemble que le trombinoscope montre déjà à tout membre identifié du site.

**Données transmises** : Pour chaque animateur, les mêmes informations que la fiche de contact décrite au point 2.12 — nom, prénom, totem, fonction et section, adresses électroniques, numéros de téléphone, adresse postale, photo de profil et historique des fonctions. **Ni la date de naissance, ni le genre, ni le numéro de membre, ni aucune donnée de santé** — la mention d'un handicap, notamment, ne quitte jamais le site.

**Qui peut y accéder** : Uniquement un chef d'unité ou un superadministrateur, depuis un appareil qu'il a lui-même enregistré. Le droit est revérifié à chaque requête, et un superadministrateur peut couper la synchronisation pour tout le site.

**Sens de circulation** : Le carnet est en **lecture seule**. Rien de ce qui est modifié sur l'appareil ne remonte vers le site : la source de vérité reste la plateforme Desk de la fédération.

**Ce que cela implique** : Les coordonnées des animateurs se retrouvent dans le carnet d'adresses d'un appareil personnel, avec les sauvegardes de cet appareil. Le site ne peut plus les en retirer ; révoquer l'appareil arrête seulement les mises à jour suivantes. C'est la raison pour laquelle ce carnet ne contient que l'équipe d'animation, jamais les animés.

**Base légale** : Intérêt légitime (organisation de l'unité et communication au sein de l'équipe d'animation).

### 2.15. Appeler ou écrire depuis un numéro de téléphone

**Finalité** : Permettre de joindre une personne dont le site affiche le numéro — un parent, un animateur, le gestionnaire d'une location — sans le recopier : sur un téléphone, toucher le numéro propose de l'appeler, de lui envoyer un SMS, de lui écrire sur WhatsApp ou sur Signal, ou de copier le numéro.

**Données traitées** : Le numéro que la page affiche déjà, et rien d'autre. Aucune règle de visibilité ne change : un numéro qu'une page ne montre pas n'est proposé nulle part. Le site ne conserve rien de ce choix.

**Appel et SMS** : Le numéro est confié à l'application de téléphone ou de messages de l'appareil. Aucun serveur, ni celui du site ni un autre, n'intervient.

**WhatsApp et Signal** : Toucher l'une de ces entrées suit un lien vers wa.me (WhatsApp, service de Meta) ou vers signal.me (Signal, service de la Signal Technology Foundation, aux États-Unis), qui ouvre l'application installée sur une conversation avec ce numéro. **Le numéro est alors transmis à ce service par l'appareil de la personne qui a choisi de le suivre, comme pour n'importe quel lien** : le site ne lui envoie rien, rien ne part tant que personne ne touche l'entrée, et le lien n'indique pas de quelle page du site il a été suivi. Ces services ne sont donc pas des sous-traitants du site.

**Base légale** : Intérêt légitime (organisation de l'unité et communication entre l'équipe d'animation, les familles et les locataires).

### 2.16. Registre des activités de traitement

**Finalité** : Tenir le registre que l'article 30 du RGPD demande au responsable du traitement. Le site y inscrit lui-même ce qu'il traite, à partir de ses propres déclarations ; l'unité y ajoute des compléments à ces traitements et ceux qu'elle mène en dehors du site (un dossier partagé, un fichier papier, un service extérieur). Configuration › RGPD › Registre, réservé aux superadministrateurs ; le registre n'est pas public.

**Données traitées** : Les textes que l'unité y écrit. Ils décrivent des traitements, pas des personnes, mais peuvent nommer quelqu'un (« le classeur tenu par la responsable des camps ») : chacun est donc **chiffré au repos**, n'est jamais recopié dans le journal ni dans un message d'erreur, et n'en sort que par les exports Excel et PDF qu'un superadministrateur télécharge. Le journal note qui a modifié quelle entrée et quels champs, jamais leur contenu.

**Revue annuelle** : Chaque année, à partir du mois réglé dans les paramètres (janvier par défaut), un point d'attention demande de revoir le registre et la politique de protection des données, jusqu'à ce qu'un superadministrateur confirme la revue sur Configuration › RGPD › Revue. La confirmation garde sa date et le **compte** qui l'a faite, remplacés par ceux de la revue suivante ; une fois ce compte effacé, la page dit « un compte supprimé ». Quand une modification du registre touche une finalité, des données, des destinataires, un transfert, une durée ou une base légale, le site le note — la référence du traitement et le nom des champs, jamais leur contenu — et invite à revoir la politique, jusqu'à la confirmation suivante. Il ne modifie ni ne publie jamais la politique lui-même, et n'envoie aucun e-mail.

**Durée** : Tant que l'unité garde l'entrée ; elle la supprime ou la vide elle-même. Le registre est la mémoire de l'unité sur ses traitements : rien ne l'efface automatiquement. La date et l'auteur d'une revue sont remplacés par ceux de la suivante.

**Base légale** : Obligation légale (article 30 du RGPD).

### 2.17. Demandes d'exercice des droits

**Finalité** : Suivre chaque demande qu'une personne adresse à l'unité pour exercer un de ses droits (section 7) — accès, rectification, effacement, opposition, limitation ou portabilité —, respecter le délai de réponse d'un mois, prolongé de deux mois au plus si la personne en a été informée dans le premier mois (article 12.3 du RGPD), et pouvoir prouver que la demande a été traitée. Les demandes arrivent par e-mail, courrier ou de vive voix ; un superadministrateur les note sur Configuration › RGPD › Demandes, réservé aux superadministrateurs. Le site calcule l'échéance et la signale à l'approche, et n'envoie aucun e-mail. Pour répondre à une demande d'accès ou de portabilité, un superadministrateur relit tout ce que le site détient sur la personne, en écarte ce qui concerne seulement quelqu'un d'autre et masque les passages qui nomment un tiers, puis le site prépare une **archive ZIP chiffrée** (un document lisible, les mêmes données au format JSON et les fichiers gardés), dont le mot de passe est affiché une seule fois au superadministrateur, pour être transmis à part. Pour une demande d'effacement, il montre ce qu'effacer la personne supprimerait, anonymiserait ou garderait, puis l'exécute après une confirmation renforcée. La copie d'un parent ne contient pas la fiche de ses enfants : celle d'un enfant n'est copiée que pour une demande faite pour cet enfant. Ce que le site retrouve par l'adresse du parent elle-même — une demande d'inscription qu'il a envoyée, avec le nom, la date de naissance et les remarques de l'enfant — est sa propre démarche : la relecture la montre, et le superadministrateur l'écarte ou la masque si elle ne concerne que l'enfant.

**Données traitées** : La personne concernée — une fiche de membre, un compte du site ou une adresse e-mail, et la façon dont elle a été désignée à la réception —, le demandeur s'il s'agit d'une autre personne (un parent pour un enfant mineur), le type de demande, son contenu, ses dates (réception, prolongation annoncée, clôture), son statut et les notes de suivi. La personne, le demandeur, le contenu et chaque note sont **chiffrés au repos** ; une adresse e-mail n'est gardée que sous forme d'empreinte. Le journal note qu'une demande a été enregistrée ou que son statut a changé — son numéro, son type, son statut et le compte qui l'a fait —, jamais un nom, une adresse, le contenu ou une note. Le point d'attention, que voit aussi un chef d'unité, ne donne que des nombres et des dates. Une copie de vos données reprend vos demandes, sans leur contenu ni leurs notes ; un effacement de vos données les garde, car elles prouvent la réponse de l'unité. **Copie des données** : pendant sa préparation, la copie telle qu'elle a été relue (sans ce qui a été écarté ni les passages masqués) et le mot de passe de l'archive sont gardés **chiffrés**, puis effacés dès que l'archive est écrite ; l'archive elle-même est chiffrée, rangée hors de toute adresse publique et de toute sauvegarde, et ne se télécharge qu'une fois, par le superadministrateur qui l'a préparée. Le journal note qu'une copie a été préparée ou téléchargée, ou qu'un effacement a été exécuté pour une demande — le numéro de la demande, des nombres et le compte —, jamais un nom, une adresse, un passage ou le mot de passe ; la note de suivi ajoutée à la demande ne donne que des nombres.

**Durée** : Tant que la demande est en cours, puis **3 ans** après sa clôture ; elle est alors effacée avec ses notes par la tâche quotidienne de conservation, sans réglage. Une demande enregistrée par erreur peut être supprimée par un superadministrateur tant qu'elle est « Reçue », n'a aucune note de suivi et qu'aucune copie des données n'existe pour elle (une copie se supprime d'abord) ; le journal note alors son numéro et le compte qui l'a supprimée, rien d'autre. Au-delà, elle n'est jamais supprimée à la main : elle prouve la réponse de l'unité. La copie des données préparée pour une demande ne se télécharge que pendant **24 heures** ; elle est supprimée dès son téléchargement, dès la clôture de la demande, sinon par la tâche de nettoyage qui suit son expiration (une minute après en temps normal, le lendemain si ce passage échoue).

**Base légale** : Obligation légale (articles 12 et 15 à 22 du RGPD, et article 5.2 : pouvoir démontrer le respect du règlement).

## 3. Combien de temps conservons-nous vos données

Conformément au principe de limitation de la conservation (art. 5.1.e RGPD), nous ne conservons vos données personnelles que pendant la durée strictement nécessaire aux finalités pour lesquelles elles ont été collectées, ou lorsque la loi l'impose.

### 3.1. Durées de conservation actives

- **Données des membres actifs** : Conservées pendant toute la durée de la participation active du membre à l'unité, synchronisées annuellement avec la plateforme Desk de la fédération.
- **Comptes utilisateurs actifs** : Conservés tant qu'une fiche de membre conservée sur le site porte l'adresse du compte. Quand plus aucune fiche ne la porte, le compte est supprimé automatiquement, avec ce qui lui est rattaché, une fois écoulée depuis sa dernière connexion la durée de conservation des anciens membres décrite en section 3.2 (5 ans par défaut, réglable par l'unité). Un compte dont l'adresse porte une demande d'inscription en cours, ou encodée depuis la date limite de cette suppression, est gardé : la demande compte comme une activité. Le compte d'un superadministrateur n'est jamais supprimé de cette manière. Un administrateur peut aussi désactiver un compte inutilisé à tout moment.
- **Liens magiques d'authentification** : Valables 15 minutes ; leur trace est supprimée par la purge quotidienne, au plus tard le surlendemain.
- **Prises de connaissance de cette politique** : Conservées **3 ans**, puis supprimées par une tâche quotidienne. La dernière de chaque adresse est gardée au-delà tant qu'un membre de l'année scoute en cours y est rattaché (par l'adresse de son année ou par une adresse ajoutée à sa fiche). Une version de la politique est gardée tant qu'une prise de connaissance, un lien de connexion encore valable ou une réservation de location la cite ; une version plus ancienne que 3 ans que plus rien ne cite est supprimée, sauf la version en vigueur et la dernière archivée.
- **Demandes d'exercice de vos droits** : Conservées tant qu'elles sont en cours, puis **3 ans** après leur clôture, notes de suivi comprises ; elles sont alors supprimées par une tâche quotidienne (section 2.17). Une demande en cours n'est jamais supprimée de cette manière. La **copie de vos données** préparée pour répondre à votre demande d'accès ne se télécharge que pendant **24 heures** ; elle est supprimée du serveur dès qu'elle a été téléchargée, dès la clôture de la demande, sinon par la tâche de nettoyage qui suit son expiration.
- **Documents ouverts depuis l'application installée** : Dans l'application installée sur un téléphone, un fichier que vous ouvrez (un PDF, un export, une autorisation parentale) est mis de côté quelques minutes, **chiffré au repos**, pour vous proposer de l'ouvrir dans votre navigateur ou de l'enregistrer sans bloquer l'application. Seule votre propre session, ou une adresse à usage unique valable cinq minutes qui vous est remise, peut l'ouvrir ; aucun administrateur n'y a accès. Il est **supprimé automatiquement au plus tard une heure et demie après**, ouvert ou non.
- **Messages en attente d'envoi** : Un e-mail mis de côté faute de serveur disponible est réessayé pendant une durée réglée par l'unité (24 heures par défaut), puis abandonné. Un message parti est effacé immédiatement, contenu compris ; un message abandonné reste proposable à une relance pendant une seconde durée réglée par l'unité (30 jours par défaut), puis est effacé automatiquement avec son contenu.
- **Sondes de délivrabilité** : L'historique des messages de test est conservé tant que l'unité ne le supprime pas — c'est sa raison d'être, puisqu'il sert à comparer deux essais séparés de plusieurs mois. Il ne contient que des adresses saisies par un administrateur, jamais celles des membres.
- **Adresses qui refusent nos messages** : L'information disparaît d'elle-même dès qu'un message repart normalement vers cette adresse — la ligne est alors effacée, échecs et suspension compris. C'est le seul signal fiable que le problème est réglé, et il vaut mieux qu'un délai : une boîte pleine est vidée quand son propriétaire y pense, pas au bout d'un nombre de jours fixé à l'avance. Réactiver l'adresse vous-même remet le compteur à zéro de la même manière.
- **Rapports d'authentification du domaine (DMARC)** : Conservés **90 jours**, puis supprimés automatiquement. La page qui les présente n'en montre que les trente derniers jours ; les soixante autres servent à dater un serveur que l'on vient de remarquer. Le décompte part de la **fin de la période décrite par le rapport** et non de son arrivée, car un fournisseur peut nous l'envoyer plusieurs jours après. Ces rapports ne contiennent aucune donnée personnelle (section 2.11).
- **Domaines destinataires rattachés à un fournisseur de messagerie** : Le rapprochement entre un domaine auquel l'unité écrit et le fournisseur qui l'héberge (lu dans ses enregistrements MX) est relu au plus tard tous les 7 jours, et oublié **180 jours** après le dernier message envoyé vers ce domaine (publipostage, ou copie de contrôle vers une boîte témoin). Il ne contient **aucune adresse**.
- **Résultats des boîtes témoins** : Une copie de publipostage envoyée à une boîte témoin est **retirée de cette boîte** dès que le site a relevé dans quel dossier elle avait atterri ; une copie qu'il n'a pas retrouvée au bout de **2 jours** est déclarée jamais arrivée et n'est plus attendue. Ne subsiste alors qu'un constat — un fournisseur de messagerie, le relais d'envoi qui a porté la copie, un nom de dossier, une date —, conservé **90 jours** puis supprimé automatiquement, comme les rapports DMARC et pour la même raison : la page n'en montre que les trente derniers jours, les soixante autres servant à dater une dégradation que l'on vient de remarquer. Ce constat ne contient **aucune adresse**, ni celle de la boîte témoin ni celle d'un membre, et le contenu du message n'est conservé nulle part.
- **Photos des membres** : Conservées pour l'année scoute en cours. Les photos des années précédentes peuvent être supprimées lors de l'import annuel ou conservées si pertinentes.
- **Documents privés des membres (dont les attestations)** : **Aucune purge automatique.** Le document vit aussi longtemps que la fiche du membre existe sur le site, et disparaît avec elle — donc au terme de la période d'archivage décrite en section 3.2, ou immédiatement sur demande d'effacement. Ce choix est délibéré : une attestation fiscale sert au moment de la déclaration, mais une famille peut avoir à la reproduire des années plus tard en cas de contrôle, et une suppression automatique la lui retirerait sans prévenir. Le PDF d'origine envoyé par la fédération, lui, n'est **jamais** conservé : il est supprimé aussitôt après le découpage (voir la sous-section « Module Attestations » en section 2.4).
- **Fichiers d'import Desk et photographies du roster** : Conservés pendant un nombre d'**années scoutes** réglable par l'administrateur (2 par défaut : l'année en cours et la précédente). Le décompte est volontairement exprimé en saisons et non en nombre d'imports, afin qu'une photographie du roster prise en novembre reste disponible pour vérifier la facture de cotisation correspondante, quel que soit le nombre d'imports effectués entre-temps. Au terme du délai, une saison entière est supprimée d'un bloc : la ligne d'import, le fichier CSV chiffré et la photographie du roster partent ensemble. Cette suppression est effectuée chaque jour par une tâche planifiée, y compris si l'unité a cessé d'importer. Si un membre demande l'effacement de ses données, celles-ci figurent aussi dans les fichiers conservés : un fichier CSV ne pouvant être retouché sans perdre sa raison d'être, la réponse est la suppression du fichier entier concerné.
- **Notes internes sur un membre** : Conservées tant que la fiche du membre existe sur le site, sans limite propre — elles sont rattachées à la personne et non à une année scoute, précisément pour survivre au changement d'année qui les rendrait sinon inutiles. Elles disparaissent avec la fiche du membre, donc au terme de la période d'archivage décrite en section 3.2, ou immédiatement sur demande d'effacement. Un chef d'unité peut aussi en supprimer une à tout moment.
- **Marquage de départ** : Lié à l'année scoute concernée — il n'est jamais reporté d'une année à l'autre et disparaît naturellement dès le prochain import Desk qui crée les données de la nouvelle année.
- **Signature personnelle** : Conservée tant que vous ne la supprimez ni ne la remplacez, sans purge automatique — son seul rôle est de vous éviter de la refaire. Elle est **effacée** dès que vous la supprimez, dès que votre compte est désactivé (une réactivation ne la rend pas) et avec votre compte. Les documents déjà signés gardent leur propre copie et suivent la durée de conservation du module qui les a produits.
- **Astuces déjà vues** : Conservées tant que votre compte existe et supprimées avec lui, sans purge automatique — leur seul rôle est d'éviter qu'une astuce vous soit reproposée, ce qu'une suppression au bout de quelques mois défairait. Vous pouvez les effacer vous-même à tout moment depuis « Mon compte » (« Revoir les astuces »).
- **Carte « Bien démarrer dans votre unité »** : Vos choix sont conservés tant que votre compte existe et supprimés avec lui, sans purge automatique — leur seul rôle est d'éviter que la carte ou une étape vous soit reproposée.
- **Réponses à la fenêtre de bienvenue de l'application** : Conservées tant que votre compte existe et supprimées avec lui, sans purge automatique — leur seul rôle est d'éviter qu'une proposition vous soit refaite, ce qu'une suppression au bout de quelques mois défairait.
- **Notifications** : Une notification lue est automatiquement supprimée après une durée configurable (par défaut 90 jours). Une notification non lue n'est jamais supprimée automatiquement, quelle que soit son ancienneté — **à une exception près** : la notification « Nouvel email » d'un publipostage disparaît en même temps que les données importées qu'elle décrit, lue ou non, au terme de la durée de conservation de ces données — 18 mois après l'envoi, voir « Publipostage depuis un fichier Excel » en section 2.4. Son texte peut en effet reprendre le sujet personnalisé qui vous était destiné ; le conserver sans limite reviendrait à garder cette valeur après l'avoir effacée partout ailleurs. Les notifications d'un envoi groupé ordinaire, dont le sujet est le même pour tout le monde, ne sont pas concernées. Une souscription aux notifications push est retirée tout de suite quand le service push la déclare disparue, et sinon seulement après au moins 10 échecs de livraison consécutifs étalés sur au moins 7 jours (appareil désinstallé ou hors ligne durablement) : une courte panne du service push ou de l'hébergeur ne désinscrit personne. La date du premier échec de la série en cours est conservée à cette fin, et effacée au premier envoi réussi.
- **Copies locales pour la consultation hors ligne** : Une copie de page enregistrée localement sur votre appareil (section 2.6) n'est plus affichée au-delà d'une durée configurable (par défaut 30 jours) — la page hors ligne générique est montrée à la place plutôt qu'un contenu obsolète. Ces copies sont également effacées intégralement à la déconnexion ou au retrait du consentement aux cookies fonctionnels.

### 3.2. Archivage et conservation prolongée

**Données des anciens membres** : Après le départ d'un membre de l'unité (fin de participation, démission, passage dans une autre unité), ses données personnelles sont conservées pendant une durée réglée par l'unité — **5 ans par défaut** — puis supprimées définitivement par une tâche automatique. Cette suppression automatique ne commence qu'une fois la durée vérifiée et confirmée par un superadministrateur de l'unité ; tant que ce n'est pas fait, les données restent conservées, et une demande d'effacement (section 7) est traitée par l'unité comme auparavant. Cette période permet :

- La gestion des litiges éventuels (responsabilité civile : prescription de 5 ans en droit belge)
- Les obligations comptables et fiscales (conservation des justificatifs liés aux paiements)
- Le maintien des liens alumni (sur consentement explicite)

Passé ce délai, toutes les données sont supprimées de manière irréversible, à l'exception des données strictement nécessaires au respect d'une obligation légale (par exemple, conservation des pièces comptables pour l'administration fiscale : 7 ans). Les statistiques des années passées gardent des effectifs, en nombres seulement : aucun nombre de moins de 5 personnes n'y est conservé, pour que personne ne puisse y être reconnu.

### 3.3. Journaux et traces techniques

- **Journal d'audit (actions sensibles)** : Conservé pendant une durée configurable, par défaut 2 ans, puis suppression automatique. Contient l'adresse IP, l'identifiant du compte (pas l'email), la date et l'action.
- **Pare-feu applicatif** : L'index chiffré d'une adresse IP est conservé au plus 7 jours, ou 30 jours après un comportement de robot, puis supprimé automatiquement. Le score donné par un service de réputation est effacé après 24 heures ; seul le nom de ce service, ou de la liste CrowdSec, reste noté tant que l'adresse est freinée.
- **Tentatives de connexion échouées** : Conservées 7 jours puis supprimées automatiquement. Ne contiennent jamais l'adresse email ni l'adresse IP en clair — uniquement leurs index de recherche chiffrés, utilisés pour la protection contre les attaques par force brute.
- **Demandes de lien de connexion ou de réinitialisation du mot de passe refusées par la limite horaire** : pour n'inscrire au journal qu'une seule ligne par adresse et par heure, le site retient l'index de recherche chiffré de l'adresse (jamais l'adresse elle-même) et l'heure du dernier signalement. Supprimé automatiquement une fois l'heure écoulée, au plus tard le lendemain. La ligne du journal ne contient ni l'adresse ni l'identifiant du compte.
- **Gestes limités par heure** : pour empêcher qu'une personne en importune une autre en répétant un geste (envoyer un e-mail de test, retirer puis refaire une demande de covoiturage, changer l'absence d'un enfant), le site retient le compte, le geste concerné et l'heure — jamais l'adresse visée ni ce qui a été écrit. Ces lignes sont effacées après 24 heures, au geste suivant de n'importe quel compte.
- **Logs serveur (erreurs, accès)** : Conservés 30 jours maximum pour le débogage et la sécurité, puis supprimés automatiquement.

### 3.4. Suppression sur demande

Vous pouvez demander la suppression anticipée de vos données à tout moment en exerçant votre droit à l'effacement (section 7). La suppression sera effectuée dans un délai d'un mois, sauf obligation légale de conservation.

## 4. Avec qui partageons-nous vos données

Vos données personnelles ne sont jamais vendues à des tiers. Nous faisons appel à des sous-traitants pour assurer le fonctionnement du site :

### 4.1. Sous-traitants essentiels

**Hébergeur web** : L'hébergeur web stocke la base de données, les fichiers uploadés et exécute l'application. La localisation des serveurs et l'identité de l'hébergeur dépendent de la configuration technique de l'unité. Conformément à l'article 28 du RGPD, l'unité s'assure que l'hébergeur présente des garanties suffisantes quant à la sécurité des données. Si l'hébergeur est situé hors de l'Espace économique européen, des garanties appropriées sont mises en place (clauses contractuelles types de la Commission européenne, art. 46 RGPD).

**Relais SMTP** (optionnel) : Si l'unité utilise un ou plusieurs services SMTP externes pour l'envoi d'emails (au lieu de l'envoi direct depuis le serveur), les emails transitent par ces fournisseurs — liens de connexion, notifications et envois groupés. L'unité peut en déclarer plusieurs et décider, par type de message, lequel est utilisé et lequel prend le relais en cas de panne ou de quota atteint ; la liste en vigueur est consultable dans la configuration du site, page « Courrier sortant ». Les mêmes garanties contractuelles s'appliquent à chacun.

**Boîtes témoins de délivrabilité** (optionnel, désactivé par défaut, activable et désactivable par l'unité) : Pour savoir si ses envois groupés arrivent bien dans la boîte de réception des familles ou s'ils sont classés en indésirables, l'unité peut déclarer quelques boîtes aux lettres lui appartenant chez différents fournisseurs de messagerie (par exemple une adresse Gmail, une adresse Outlook), puis demander au site d'envoyer à ces boîtes une copie de chaque publipostage. **Cette copie porte le texte réel du publipostage**, celui que l'unité a écrit et que toutes les familles reçoivent ; elle peut donc contenir les données personnelles que ce texte comporte lui-même. Elle est en revanche débarrassée de tout ce que le site fabrique **pour une personne en particulier** : le lien de désinscription d'un membre n'y figure jamais — c'est un lien qui permettrait d'agir à la place de cette personne, et il ne sort pas du message qui lui est adressé —, et lorsque le publipostage est personnalisé (les champs de fusion « Bonjour {{Prénom}} », remplis depuis le fichier de l'unité), **aucune valeur d'aucune famille n'est recopiée** : chaque champ porte, dans la copie, le nom de sa propre colonne. Les pièces jointes ne sont pas recopiées non plus. Les fournisseurs qui hébergent ces boîtes sont, pour ces copies, des **sous-traitants au sens de l'article 28 du RGPD**, et l'unité choisit lesquels en décidant où elle ouvre ces boîtes ; si elles sont hébergées hors de l'Espace économique européen, les garanties appropriées de l'article 46 s'appliquent. Trois points limitent la portée de ce traitement : les copies ne partent **que vers des boîtes appartenant à l'unité**, jamais vers un service d'analyse extérieur ; **aucune adresse de famille n'y figure**, puisque la copie est adressée à la boîte témoin seule ; et le site **supprime chaque copie de la boîte témoin** dès qu'il a relevé dans quel dossier elle avait atterri, ne conservant ensuite que ce constat — un nom de fournisseur, le relais d'envoi, un dossier, une date. Tant que l'unité n'a pas activé cette option, aucune copie n'est envoyée nulle part.

Le constat tiré de ces boîtes peut amener l'unité — ou, si elle l'a expressément demandé, le site lui-même — à faire passer les envois destinés à un fournisseur de messagerie donné par un autre de ses relais. Ce choix ne concerne que les envois groupés et **n'introduit aucun nouveau sous-traitant** : il ne fait que désigner, parmi les relais déjà déclarés ci-dessus, lequel est essayé en premier.

**Rattachement d'un domaine à son fournisseur de messagerie** : Une adresse sur un domaine personnel (par exemple prenom@famille.be) peut être hébergée chez un grand fournisseur sans que rien dans l'adresse ne le dise. Pour compter ces adresses chez leur vrai fournisseur, dans les résultats des boîtes témoins comme dans le choix du relais, le site lit les **enregistrements MX** publics de chaque domaine auquel il envoie un message — publipostage, notification ou message d'accès au compte (lien de connexion, réinitialisation du mot de passe, confirmation d'adresse), puisque les exceptions d'acheminement décrites ci-dessous peuvent viser ces trois voies —, et de celui de chaque boîte témoin configurée : c'est une requête DNS ordinaire, faite une fois par jour en tâche de fond et jamais au moment d'un envoi, par le résolveur DNS du serveur d'hébergement. **Seul le nom de domaine est interrogé, jamais l'adresse**, et le site ne conserve que le rapprochement « domaine → fournisseur », sans aucune adresse ni aucun nombre de destinataires ; le nom de domaine y est **chiffré au repos**, comme les adresses email, puisqu'un domaine personnel peut désigner une famille. Cette lecture **n'introduit aucun nouveau sous-traitant** : elle passe par l'hébergeur déjà mentionné et interroge des informations que chaque domaine publie lui-même.

**Exceptions d'acheminement par destinataire** : Le superadmin peut demander que les messages destinés à une famille de messagerie (Microsoft, Google…) ou à un **domaine exact** partent d'abord par un relais d'envoi plutôt qu'un autre, et les boîtes témoins peuvent le proposer pour les publipostages. Seul le nom de domaine est enregistré, jamais une adresse ; comme un domaine personnel peut désigner une famille, il est **chiffré au repos**, et le journal comme l'archive de support ne le nomment jamais — ils disent « domaine exact » et le numéro de l'exception. Chaque message d'accès au compte (lien de connexion, réinitialisation du mot de passe, confirmation d'adresse) laisse dans le journal le relais et la règle qu'il a suivis, sans l'adresse du destinataire. Ces exceptions restent tant que le superadmin ne les supprime pas ; aucun nouveau sous-traitant n'est introduit : les relais sont ceux que l'unité a déjà configurés.

**Service de réputation d'adresses IP** (optionnel, désactivé par défaut) : L'unité peut choisir **un** service, qui dit si une adresse IP a déjà été signalée pour des attaques : **ReportedIP** (Allemagne, UE) ou **AbuseIPDB** (États-Unis). Le site ne lui transmet que l'adresse IP d'une connexion qui s'est déjà comportée comme un robot (recherche de failles, rafale de pages inexistantes, champ piège rempli) et qui n'est pas dans la liste CrowdSec — jamais la page demandée, un contenu saisi ou un compte. L'adresse d'une personne connectée n'est jamais transmise. La réponse sert 24 heures. Sans service choisi, rien n'est transmis.

**Service de notifications push du navigateur** (optionnel, uniquement si vous activez les notifications push dans « Mon compte ») : Les notifications sont transmises via le protocole standard Web Push (RFC 8030) jusqu'à votre appareil, en passant par le service de push propre à votre navigateur — non choisi par l'unité, mais imposé par le navigateur que vous utilisez :

- **Google** (Chrome, Edge, navigateurs basés sur Chromium) — [www.google.com](https://www.google.com)
- **Mozilla** (Firefox) — [www.mozilla.org](https://www.mozilla.org)
- **Apple** (Safari) — [www.apple.com](https://www.apple.com)

Ce service ne reçoit que le contenu chiffré de la notification (que lui seul ne peut pas déchiffrer, la clé restant entre le serveur de l'unité et votre appareil) et l'endpoint technique de votre souscription — jamais de donnée personnelle en clair.

**Statistiques d'utilisation** (optionnel, activable et désactivable par l'unité) : Si l'unité l'autorise, le site transmet une fois par jour un rapport d'utilisation agrégé à l'équipe qui développe ScoutMagic, afin de fournir un meilleur support, de repérer les fonctionnalités réellement utilisées et de décider des développements à venir. Ce rapport **n'est pas anonyme** : il contient l'adresse de ce site, ce qui permet de rattacher un rapport à l'unité qui demande de l'aide. Il ne contient en revanche **aucune donnée de membre** — ni nom, ni adresse email, ni photo, ni contenu — mais uniquement des compteurs (nombre de membres actifs, nombre de sections actives, et — si le module « Fréquentation » est activé — le nombre de pages ouvertes par module sur les douze derniers mois) et des informations techniques sur le logiciel et l'hébergement (version installée, modules actifs, version de PHP, moteur de base de données, mode d'envoi des emails, espace disque libre). Il contient en outre le **vocabulaire Desk de l'unité** : les libellés des fonctions, des branches et des catégories de tarif tels qu'ils ont été importés, et — parmi les fonctions et les branches — ceux que le site n'a pas su rattacher à ses propres tables, afin que ces correspondances manquantes soient ajoutées dans une version suivante du logiciel. Ce sont des mots de la fédération, jamais une donnée de personne : **aucun nom de section n'est transmis**, parce qu'il est choisi par l'unité et l'identifie bien plus qu'un libellé fédéral, et aucun dénombrement de personnes n'accompagne ces libellés. Si ce site a été remonté ailleurs depuis une sauvegarde emportée — un changement d'hébergeur, une reprise après sinistre — le rapport porte en plus l'identifiant technique de l'installation d'origine, afin que les deux ne soient pas comptées comme deux unités différentes ; c'est un identifiant de site, jamais une donnée de personne. Le détail page par page ne quitte jamais ce site : seul le total par module est transmis. Le destinataire est configurable par l'unité et figure, avec le contenu exact du rapport, sur la page Configuration \> Diagnostic du site.

**Sauvegarde hors site** (optionnel, raccordé et déraccordé par l'unité) : L'unité peut raccorder son propre compte Google Drive afin que les sauvegardes du site ne dorment pas sur le seul serveur qui les héberge. Le raccordement se fait avec un projet Google créé par l'unité elle-même : c'est son compte, sa console, ses identifiants — l'équipe ScoutMagic n'y a aucun accès et ne reçoit rien. L'autorisation demandée à Google est volontairement la plus étroite qui existe (*drive.file*) : elle ne donne accès qu'aux fichiers que ce site a lui-même créés, jamais au reste du Drive. Tant que le raccordement est actif, Google connaît l'existence de ce site. L'adresse du compte raccordé s'affiche sur la page Configuration \> Maintenance ; elle est conservée chiffrée sur le serveur, au même endroit que les clés du site, et n'apparaît ni dans les réglages ni dans le journal.

Une fois la destination raccordée, l'envoi est **récurrent et automatique** : le site y dépose une sauvegarde toutes les vingt-quatre heures, sans intervention. Ce qui part est une sauvegarde **portable** — l'archive complète du site, base de données comprise, donc les données des membres — et elle **réside durablement chez Google**, et non le temps d'un échange : c'est précisément ce qui lui permet de servir le jour où l'hébergeur a disparu. Google est donc, pour cette copie, un **sous-traitant au sens de l'article 28 du RGPD**, et les données peuvent être stockées ou traitées **hors de l'Espace économique européen** ; les transferts reposent sur les garanties appropriées de l'article 46 (clauses contractuelles types) et sur la décision d'adéquation dont bénéficie le cadre de protection des données UE—États-Unis. C'est l'unité, en raccordant son propre compte, qui décide de ce recours et en contracte les conditions avec Google.

L'archive est **chiffrée avant de quitter le serveur**, avec une phrase de passe que ce site génère lui-même et conserve avec ses clés de chiffrement : son contenu est illisible pour quiconque ne la connaît pas, Google compris, qui ne détient qu'un fichier chiffré dont il n'a pas la clé. La phrase est consultable par un administrateur depuis Configuration \> Maintenance, et peut y être régénérée. La **galerie photo n'est pas envoyée**, sauf si l'unité le demande explicitement par un réglage. Le site éclaircit les archives conservées chez la destination : il garde la plus récente, puis une par semaine sur le mois écoulé, puis une par mois au-delà, ce qui fait remonter les copies **jusqu'à environ un an** ; ce qui reste est en outre borné en nombre et en volume, et tout le reste est supprimé automatiquement. Le bouton « Déraccorder » efface le jeton d'autorisation et les identifiants du projet : à partir de là, le site ne peut plus rien écrire chez Google, et plus rien ne part. Les sauvegardes déjà déposées restent dans le Drive de l'unité : déraccordé, le site n'y touche plus du tout, ni pour déposer ni pour purger, et **leur suppression relève alors de l'unité seule**.

**Archive de diagnostic** : L'unité peut générer, depuis cette même page, une archive de diagnostic destinée à accompagner une demande d'assistance. Cette archive reste sur le serveur et **n'est jamais transmise automatiquement** : ni tâche planifiée, ni courriel, ni envoi décidé par le site. Elle peut contenir des adresses IP (extraits des journaux de ce site ; dans un dossier de journaux partagé avec d'autres sites, seuls sont repris les fichiers qui portent le nom de ce site et les journaux d'erreurs sans nom de site, lesquels peuvent contenir des lignes d'autres sites) et des identifiants internes de membres (journal d'événements du site). Les jetons des adresses consultées, les valeurs de leurs paramètres et les secrets connus du site y sont masqués, mais le masquage est automatique : une adresse saisie par un visiteur dans une page qui n'existe pas, ou un nom écrit dans une adresse, peut subsister dans un journal du serveur. Elle ne reprend à dessein aucun nom, adresse email ni contenu de membre : ce qui la protège, c'est ce masquage, pas une relecture.

**Transmission d'une archive de diagnostic au support ScoutMagic** : un administrateur peut choisir de transmettre cette archive à l'équipe qui développe ScoutMagic, en la joignant à un ticket de support depuis Configuration \> Diagnostic. Cette transmission n'a jamais lieu sans une action explicite : la page affiche d'abord le contenu de l'archive et sa taille, et demande de cocher que l'administrateur en accepte la transmission. Parce que l'archive peut contenir des adresses IP et des identifiants internes de membres, **l'équipe ScoutMagic devient alors sous-traitante** pour ces données, au sens de l'article 28 du RGPD. L'archive reçue y est conservée chiffrée, accessible aux seuls administrateurs de l'installation qui la reçoit, et supprimée avec le ticket auquel elle est rattachée. Tant qu'aucun administrateur n'a effectué cette démarche, aucune archive n'a quitté ce serveur.

**Copie anonymisée pour le triage des signalements publics** : lorsqu'un administrateur cite la référence d'un ticket de support dans un signalement de dysfonctionnement sur le dépôt public du logiciel (GitHub), le triage automatique de ce signalement peut demander à l'équipe ScoutMagic une copie réduite et anonymisée de l'archive transmise avec ce ticket : les adresses IP, les identifiants de compte, les adresses e-mail et les identifiants de membres reconnaissables y sont remplacés par des jetons sans correspondance conservée, et la configuration détaillée du serveur, les paramètres du site, la description du ticket et l'identifiant de l'installation en sont retirés. Cette copie est produite à la demande, n'est pas conservée, et est lue par un service d'intelligence artificielle exécuté sur l'infrastructure de GitHub, qui rédige la première réponse au signalement ; ces deux prestataires, établis aux États-Unis, sont alors sous-traitants pour cette copie. Elle n'est jamais produite sans qu'un administrateur ait lui-même cité la référence du ticket, et la case d'acceptation de la transmission de l'archive le dit expressément.

### 4.2. Sous-traitants pour fonctionnalités spécifiques (modules)

Ces sous-traitants ne sont sollicités que si les modules correspondants sont activés.

### 4.3. Garanties contractuelles

Conformément à l'article 28 du RGPD, nous nous assurons que tous nos sous-traitants :

- Présentent des garanties suffisantes quant à la mise en œuvre de mesures techniques et organisationnelles appropriées
- Traitent les données personnelles uniquement sur instruction documentée du responsable du traitement
- Garantissent la confidentialité des personnes autorisées à traiter les données
- Notifient toute violation de données dans les meilleurs délais
- Assistent le responsable dans le respect de ses obligations (droits des personnes, analyse d'impact, etc.)

## 5. Où sont stockées vos données et transferts internationaux

### 5.1. Localisation principale du stockage

La base de données et les fichiers sont stockés sur les serveurs de l'hébergeur web. La localisation géographique des serveurs dépend de l'hébergeur sélectionné par l'unité. Pour toute question sur la localisation précise des données, vous pouvez contacter le responsable de l'unité à l'adresse email indiquée sur la page de contact.

### 5.2. Transferts hors de l'Union européenne

Certains transferts de données peuvent avoir lieu hors de l'Espace économique européen (EEE) dans les cas suivants :

- **Hébergement hors UE** (si applicable) : Si l'hébergeur web est situé hors de l'EEE, toutes les données stockées (base de données, fichiers) sont transférées hors UE. Dans ce cas, des garanties appropriées conformes à l'article 46 du RGPD sont mises en place (clauses contractuelles types de la Commission européenne ou autre mécanisme de transfert légal).
- **Notifications push** (si vous activez cette option) : Le contenu chiffré de la notification transite par le service de push propre à votre navigateur (Google pour Chrome/Edge, Apple pour Safari — tous deux situés aux États-Unis ; Mozilla pour Firefox). Ce service ne peut pas déchiffrer le contenu de la notification, mais le transfert technique de l'endpoint et du message chiffré vers un serveur hors UE a bien lieu pour Google et Apple ; ce choix résulte de votre navigateur, pas d'une décision de l'unité.
- **Réputation d'adresses IP** (si l'unité a choisi AbuseIPDB) : L'adresse IP d'une connexion qui s'est déjà comportée comme un robot est transmise à ce service, situé aux États-Unis. ReportedIP, l'autre choix possible, est situé en Allemagne.

Aucun autre transfert hors UE n'est effectué. Les fournisseurs Mistral AI, Scaleway et OVH Télécom opèrent tous au sein de l'Union européenne, de même que Hetzner Object Storage, Scaleway Object Storage et OVHcloud Object Storage pour le module galerie. Un partage WebDAV se trouve là où son hébergeur l'héberge, et un dossier Google Drive relève de Google Ireland Limited : lorsque l'un de ces deux emplacements est configuré, sa localisation est celle décrite en section 4.2.

## 6. Comment protégeons-nous vos données

Conformément à l'article 32 du RGPD, nous mettons en œuvre des mesures techniques et organisationnelles appropriées pour garantir un niveau de sécurité adapté au risque.

### 6.1. Mesures techniques de sécurité

**Chiffrement des données au repos** :

- Toutes les données personnelles sensibles (emails, noms, prénoms, téléphones, adresses, etc.) sont chiffrées dans la base de données avec l'algorithme **AES-256-GCM** (Advanced Encryption Standard, mode Galois/Counter)
- La clé de chiffrement est stockée séparément de la base de données, dans un fichier protégé au niveau du système de fichiers
- Index aveugles (blind index) pour permettre les recherches sur champs chiffrés sans déchiffrer toutes les données
- Les **documents et pièces jointes qui portent des données personnelles** sont chiffrés sur le disque avec la même clé : reçus de l'unité, documents de section, documents d'un séjour de camp, documents d'un dossier de location, pièces jointes des e-mails reçus et des mails groupés. Ils ne sont déchiffrés qu'au moment d'être consultés ou envoyés ; les fichiers enregistrés avant cette protection sont chiffrés en arrière-plan par des tâches planifiées
- **Les photos ne sont pas chiffrées** : la photo d'un membre ou d'un compte, les photos et vidéos des galeries et les photos des relevés et des dégâts d'une location sont des fichiers ordinaires, en clair sur le serveur (ou sur le stockage externe d'un album, et sur sa copie de secours quand l'administrateur en a désigné une). Les photos des membres et des comptes figurent aussi dans les sauvegardes complètes, où seul le mot de passe de l'archive les protège — et aucun quand le serveur ne sait pas chiffrer une archive ZIP : la sauvegarde est alors créée sans mot de passe, ce que la page de maintenance annonce avant de la lancer. Les photos des albums n'entrent dans aucune sauvegarde, sauf une sauvegarde « Complète (avec galerie) » faite par une version antérieure du site. Sur le site, leur accès est réservé aux personnes connectées qui y ont droit, mais quiconque accède directement aux fichiers du serveur, du stockage externe, d'une copie de secours ou d'une sauvegarde ouverte peut les voir. Les documents déposés (justificatifs, documents de section, autorisations, fichiers d'import) sont, eux, chiffrés au repos

**Protection des mots de passe** :

- Hachage irréversible avec l'algorithme **bcrypt** (fonction de dérivation de clé adaptative avec coût configurable)
- Sel aléatoire unique par mot de passe
- Aucun stockage du mot de passe en clair, même temporaire

**Protection des API et secrets** :

- Toutes les clés API (IA, téléphonie, SMTP) sont chiffrées au repos avec AES-256-GCM
- Clés DKIM pour l'authentification des emails chiffrées
- Jetons CSRF pour prévenir les attaques de type Cross-Site Request Forgery

**Chiffrement en transit** :

- HTTPS obligatoire sur tout le site (TLS 1.2 minimum recommandé)
- Connexions SMTP chiffrées (STARTTLS) pour l'envoi d'emails
- Connexions API vers les fournisseurs tiers chiffrées (HTTPS)

### 6.2. Contrôle d'accès et authentification

- **Système de rôles (RBAC)** : 6 niveaux de rôles hiérarchiques (public, identified, intendant, chief, admin, superadmin) limitant l'accès aux fonctionnalités et données selon la fonction
- **Authentification multi-facteurs** : Support des passkeys (WebAuthn/FIDO2) pour une authentification forte sans mot de passe
- **Liens magiques à usage unique** : Expiration automatique après 15 minutes, invalidés après utilisation
- **Throttling des tentatives de connexion** : Protection contre les attaques par force brute

### 6.3. Mesures de sécurité applicative

- **Content Security Policy (CSP)** : En-têtes HTTP restrictifs pour prévenir les attaques XSS et injection de scripts
- **Auto-échappement des templates** : Twig échappe automatiquement toutes les variables pour prévenir les failles XSS
- **Requêtes préparées** : Protection contre les injections SQL (toutes les requêtes utilisent des paramètres liés)
- **Validation et sanitisation des entrées** : Toutes les données utilisateur sont validées côté serveur
- **Protection des fichiers sensibles** : Stockage hors de la racine web publique

### 6.4. Journal d'audit et traçabilité

- Journalisation de toutes les actions sensibles (création/suppression de comptes, modifications de rôles, accès aux données chiffrées)
- Horodatage précis, identifiant de l'auteur, adresse IP, description de l'action
- Conservation sécurisée pendant 2 ans (par défaut, configurable)
- Consultation restreinte aux administrateurs

### 6.5. Mesures organisationnelles

- **Mises à jour de sécurité** : Application régulière des correctifs de sécurité pour PHP, les dépendances et le système d'exploitation
- **Analyse statique du code** : PHPStan niveau 6 activé sur l'intégralité du code source (détection automatique des failles)
- **Tests automatisés** : Suite de tests unitaires et d'intégration exécutée à chaque modification
- **Principe du moindre privilège** : Chaque composant et utilisateur dispose uniquement des droits strictement nécessaires
- **Documentation** : Architecture de sécurité documentée dans `SECURITY.md`

### 6.6. Plan de réponse aux incidents

En cas de violation de données personnelles, nous nous engageons à :

- En cas de violation de données devant être notifiée, en informer l'Autorité de protection des données (APD) dans les meilleurs délais et, si possible, dans les 72 heures après en avoir pris connaissance, conformément à l'article 33 du RGPD
- Informer les personnes concernées si la violation présente un risque élevé pour leurs droits et libertés (art. 34 RGPD)
- Documenter la violation, ses effets et les mesures prises
- Prendre des mesures immédiates pour limiter les conséquences et éviter toute nouvelle violation

## 7. Vos droits sur vos données personnelles

Conformément au RGPD, vous disposez des droits suivants concernant vos données personnelles :

- **Droit d'accès** : obtenir une copie des données que nous détenons sur vous.
- **Droit de rectification** : corriger des données inexactes ou incomplètes.
- **Droit à l'effacement** : demander la suppression de vos données dans certaines conditions.
- **Droit à la portabilité** : recevoir vos données dans un format structuré et couramment utilisé.
- **Droit d'opposition** : vous opposer au traitement de vos données pour des raisons tenant à votre situation particulière.
- **Droit à la limitation** : demander la limitation du traitement dans certaines conditions.
- **Droit de retrait du consentement** : retirer votre consentement à tout moment pour les traitements basés sur celui-ci (sans affecter la licéité du traitement antérieur).

**Comment exercer vos droits** : Contactez-nous via l'adresse email indiquée sur la page de contact du site. Nous vous répondons dans un délai d'un mois, qui peut être prolongé de deux mois si la demande est complexe ; nous vous en informons alors dans le premier mois.

**Réclamation** : Si vous estimez que vos droits ne sont pas respectés, vous avez le droit d'introduire une réclamation auprès de l'[Autorité de protection des données (APD)](https://www.autoriteprotectiondonnees.be/citoyen) belge.

## 8. Cookies et technologies similaires

Ce site utilise des cookies pour assurer son bon fonctionnement et améliorer votre expérience.

**Gestion de vos préférences** : Vous pouvez consulter la liste complète des cookies utilisés et gérer vos préférences (accepter ou refuser les cookies non essentiels) à tout moment sur la [page de préférences cookies](/cookies). Les cookies essentiels au fonctionnement du site (authentification, sécurité) ne peuvent pas être désactivés.

**Base légale** : Consentement pour les cookies non essentiels (art. 6.1.a RGPD), intérêt légitime pour les cookies essentiels (art. 6.1.f RGPD).

## 9. Politique de la fédération Les Scouts

En tant qu'unité affiliée aux Scouts ASBL, les données de nos membres sont également soumises à la [politique de protection des données de la fédération Les Scouts](https://www.lesscouts.be/fr/ressources-scouts/administratif-1/web-et-vie-privee/protection-des-donnees-personnelles). Nous vous invitons à consulter leur [charte de protection des données personnelles](https://lesscouts.be/api/file/3240) pour plus d'informations sur les traitements effectués au niveau fédéral.

## 10. Modifications de cette politique

Nous nous réservons le droit de modifier cette politique de confidentialité à tout moment pour refléter les évolutions de nos pratiques ou de la législation. La date de dernière mise à jour est indiquée en haut de cette page : c'est la date de la version affichée. Les versions précédentes restent consultables tant qu'elles sont conservées (section 1.3). Une modification ne demande rien à personne : la version en vigueur est celle que la case de connexion porte à partir de ce moment. Nous vous encourageons à consulter régulièrement cette page pour rester informé de la manière dont nous protégeons vos données.
