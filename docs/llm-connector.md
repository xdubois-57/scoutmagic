# Connecteur d’intelligence artificielle

Le contrat public reste `Modules\LlmConnector\Api\LlmConnectorInterface` :
les consommateurs demandent un tier, sans connaître le fournisseur ni ses
modèles ([ARCHITECTURE.md §7.5](../ARCHITECTURE.md#75-core-optionally-consuming-a-modules-public-api)).
Les comportements attendus sont définis dans
[specifications.md §39](../specifications.md#39-intelligence-artificielle-module-llm_connector).

## Établir les capacités avant de classer

`ProviderModelCatalog` est un objet interne au module. Chaque modèle porte
une preuve indépendante pour la conversation et pour les images : `true`
établit le support, `false` l’exclut, `null` le laisse inconnu. Une preuve
image seule ne prouve pas la compatibilité avec la route de conversation.
Les doublons contradictoires restent inconnus.

| Fournisseur | Source de la preuve |
| --- | --- |
| Mistral | Les booléens `capabilities.completion_chat` et `capabilities.vision` des fiches de `/v1/models`. Un champ absent ou mal typé reste inconnu. |
| Anthropic | Le contrat Messages des modèles Claude actuellement disponibles, qui acceptent le texte et les images ; la pagination de Models est conservée. Voir la [documentation vision](https://platform.claude.com/docs/en/build-with-claude/vision). |
| Scaleway | Les identifiants exacts et modalités du [catalogue officiel](https://www.scaleway.com/en/docs/generative-apis/reference-content/supported-models/), vérifiés le 4 novembre 2026 et conservés dans `Provider/ScalewayModelCapabilities.php`. Le [guide vision](https://www.scaleway.com/en/docs/generative-apis/how-to/query-vision-models/) confirme l’usage de `/v1/chat/completions` pour les images. |

Le [schéma OpenAPI Scaleway](https://www.scaleway.com/en/developers/api/generative-apis/v1/schema.yml)
ne fournit pour un modèle que `id`, `object`, `created` et `owned_by` :
aucun champ de capacité n’est présumé. Les modèles inconnus et les entrées
dont la route reste ambiguë sont indisponibles. Les embeddings BGE, les
modèles OCR dédiés et la transcription ne sont pas des modèles de chat.
Le registre ne fait aucun téléchargement de documentation à l’exécution.
La lecture d’images requiert ensuite une sonde synthétique, susceptible d’être facturée.

Pour ajouter ou modifier une entrée Scaleway, vérifier sa modalité **et sa
route** dans les sources officielles, puis mettre à jour le registre, sa
date de vérification et les tests. Les modalités documentées orientent les sondes ; elles ne suffisent pas à affecter OCR chez Scaleway. Un nouveau nom ou une réponse du
classificateur n’est jamais une preuve. Ainsi,
`mistral-small-24b-instruct-2501` est texte seulement, tandis que
`mistral-small-3.2-24b-instruct-2506` accepte les images : « small » ne les
distingue pas.

`OcrModelSelector` appelle au plus une fois un modèle de conversation
vérifié, avec deux listes distinctes de candidats texte et image. Les
trois choix retournés sont validés. Une réponse invalide ou un échec
emploie un secours soumis aux mêmes capacités. Les motifs de noms servent
seulement à classer les coûts, jamais à accorder une capacité. Sans chat,
aucun classement n’est appelé et les trois tiers restent vides ; sans
modèle image économique vérifié, OCR reste vide.

## Vérifier la lecture d’images chez Scaleway

`ScalewayVisionVerifier` choisit une liste stable d’au plus trois candidats
économiques, en privilégiant les indications vision de la documentation.
`VisionProbeChallenge` produit un PNG monochrome contenant huit chiffres
aléatoires, sans dépendre de GD ni d’ImageMagick. La valeur attendue ne
figure ni dans le prompt ni dans une métadonnée de l’image. Le driver
accorde `VISION_VERIFIED` uniquement à une réponse exacte et non tronquée,
avec 32 tokens de sortie au maximum et un délai réseau de 5 secondes.
Une réponse quelconque ou une simple affirmation de voir n’est pas une preuve.
Aucune donnée de l’unité ne participe à ces sondes.

Le premier succès arrête les appels. Les résultats techniques sont stockés
dans le champ JSON `llm_providers.model_probe_cache`, dans la même transaction
que les modèles et les tiers. Une fusion sous verrou de ligne conserve les preuves
les plus récentes et les différents contextes de configuration ; un rafraîchissement
ancien ne peut pas rétablir un modèle refusé entre-temps. Les choix sont revérifiés
après cette fusion, avec un secours sans réseau si les capacités ont changé. Le cache est lié à l’endpoint et à la clé par
une empreinte ; la clé n’y est jamais conservée. Une preuve positive dure
sept jours ; un résultat indéterminé est réessayable après une heure.
Un renouvellement indéterminé conserve une preuve positive encore valable,
sans prolonger sa date d’expiration. Les résultats techniques, y compris
ceux des anciennes configurations, restent stockés jusqu’à la suppression
du fournisseur ; l’expiration empêche leur utilisation, elle ne les efface pas.
Un refus structuré `route_not_supported`, observé pendant une sonde ou un
appel ordinaire, neutralise également le chat et reste excluant jusqu’à une
preuve positive ou un changement d’endpoint/clé. Une sonde peut le réévaluer
après sept jours si le modèle appartient à la liste économique bornée ;
les autres modèles refusés restent exclus jusqu’au changement d’endpoint
ou de clé. Un échec temporaire n’efface jamais cette preuve négative.
Les candidats au-delà de la liste bornée restent non vérifiés. Une preuve
positive encore valable évite de lancer des sondes supplémentaires lors des
tests manuels. Le passage hebdomadaire renouvelle toujours les preuves positives,
en testant d’abord le modèle déjà confirmé : la preuve ne doit pas expirer
entre deux tâches lorsque la première était planifiée avant son acquisition
ou lors d’un changement d’heure. La prochaine exécution est calculée depuis
le début de la découverte, en secondes écoulées, une heure avant les sept jours.
Cette marge absorbe la cadence normale du cron et les reports courts liés au
budget du planificateur ; elle ne garantit pas la disponibilité si le cron
est arrêté ou durablement retardé. Une preuve expirée reste refusée.

Après une mise à jour, le point d’amorçage commun au site et au cron planifie
immédiatement la première vérification des fournisseurs déjà configurés,
sans attendre l’ouverture de la configuration. Une ancienne tâche hebdomadaire
future est avancée une seule fois ; une tâche en cours ou une chaîne déjà
initialisée reste à sa place. La page explique explicitement l’absence d’OCR
tant qu’aucun modèle image vérifié n’est disponible.

Une erreur de découverte ou une sonde indéterminée déclenche une reprise
pour le seul fournisseur actif concerné, depuis « Tester la connexion »
comme depuis la tâche automatique : après quinze minutes, puis une heure,
six heures et enfin une fois par jour tant que l’échec persiste. Ces délais
se comptent depuis le début de la tentative précédente. La première reprise
peut ainsi renouveler une preuve encore valable dans sa marge d’une heure.
Le cache d’un échec sans preuve positive reste valable une heure et peut
éviter une nouvelle sonde lors de la première reprise. Un succès ou une
réponse définitive arrête les reprises ; celles-ci ne déplacent pas la
chaîne hebdomadaire des autres fournisseurs. Les sondes restent limitées
à trois candidats par découverte et ces reprises peuvent être facturées.

Le test de connexion et le rafraîchissement hebdomadaire peuvent donc
engendrer jusqu’à trois appels supplémentaires facturés. La page et l’aide
l’indiquent avant activation. Le driver réserve le contournement du garde
image à cette image synthétique ; les requêtes métier exigent la preuve
fraîche transmise par le résolveur.

## Rafraîchir et utiliser

Les modules consommateurs vérifient le tier demandé. Sans OCR disponible,
les photos et PDF scannés des contrats de camp et des reçus ne sont ni
rasterisés ni envoyés à un modèle texte, et l’absence de configuration
n’est pas signalée comme un
document illisible. Un PDF avec du texte reste exploitable par CHEAP ;
la recherche de correspondances financières reste possible à partir des
métadonnées du reçu, indépendamment de l’extraction d’une image.

`ProviderCatalogRefresher` est commun au test de connexion et au traitement
hebdomadaire. La découverte et le classement précèdent la transaction ;
l’enregistrement des seuls modèles chat, la suppression des modèles
incompatibles ou disparus et le remplacement des tiers s’effectuent
ensemble via `ProviderModelRepository::transactional()`. La configuration
ayant servi à créer le driver est revérifiée sous verrou avant toute écriture :
une modification de clé, d’endpoint, de driver ou d’activation pendant les appels
annule ce résultat devenu obsolète. Un échec de
stockage annule l’ensemble. Une transaction déjà ouverte reste sous la
responsabilité de son appelant.

`TierModelResolver` est commun à la façade et à la configuration. Il ne
replie jamais OCR sur CHEAP. Pour Scaleway, il neutralise aussi les
anciennes affectations incompatibles avant le premier rafraîchissement ;
le driver refuse en plus tout envoi incompatible avant de transmettre le
prompt ou l’image. OCR requiert une preuve de sonde fraîche pour la configuration
courante, même si la documentation annonce la vision. Pour Mistral, les capacités
image déclarées par son API sont également conservées dans ce cache, sous un
contexte propre au driver et à ses identifiants. Une affectation OCR ancienne
sans cette preuve est indisponible jusqu’au rafraîchissement ; une nouvelle
réponse sans capacité vision explicite révoque la preuve précédente.

Le journal contient les identifiants exclus et leurs raisons
(`chat_endpoint_unsupported`, `chat_capability_unverified`), les compteurs
chat/image, le nombre de sondes, leurs statuts techniques et les tiers retenus. Il ne contient ni la réponse du
classificateur, ni son message d’exception susceptible de répéter un
contenu soumis. Les tests simulent les API localement : ils n’appellent
jamais réellement Scaleway. `ProviderCatalogRefreshOnMysqlTest` exerce les
deux entrées sur le schéma réel et vérifie aussi le rollback et l’isolation
entre fournisseurs.

## Adresse du fournisseur et clé d’API

La clé d’API part dans un en-tête à chaque appel. L’adresse du fournisseur
est donc vérifiée à l’enregistrement, puis **de nouveau avant chaque appel**
([SECURITY.md §17](../SECURITY.md#configured-endpoints-handed-to-a-library-http-client), #1269) :
`LlmConnectorService::complete()`, le rafraîchissement planifié
`RefreshModelsHandler` et le test de connexion la refusent dès qu’elle ne
mène plus à une adresse publique en https. Le refus intervient avant la
création du driver, donc avant tout envoi. Le message ne cite pas l’adresse.

Les deux contrôles ne traitent pas de la même façon un nom que le résolveur
ne sait pas résoudre sur le moment :

- le test de connexion (`ConfigController::testConnection()`) applique le
  contrôle strict, `isPublicHttpsUrl()`, et refuse ce nom ;
- l’appel et le rafraîchissement appliquent le contrôle des valeurs
  enregistrées. Ils laissent passer ce nom seulement si le serveur résout
  comme le client HTTP, c’est-à-dire si `socket_addrinfo_lookup()`
  (ext-sockets) est disponible. L’appel qui suit ne joindrait alors rien
  non plus. Sans ext-sockets, une résolution vide est refusée.

`HttpTransport` **ne suit aucune redirection**. Le flux HTTP de PHP les suit
par défaut et renvoie les en-têtes de la requête, clé comprise, à la cible.
Une réponse 3xx est une erreur, dont le message donne le statut et jamais la
cible. Une réponse au-delà de `HttpTransport::MAX_RESPONSE_BYTES` (8 Mio)
est refusée sans être lue jusqu’au bout.

Les tests des drivers parlent à un serveur local en http sur `127.0.0.1`. Ils
construisent le service avec `endpointIsStillSafe`, qui remplace la
vérification. Les tests de la vérification elle-même construisent le service
sans ce paramètre.

## Plafond journalier d’appels

Issue #1835. `Service\DailyCallBudget` compte chaque requête envoyée à un
fournisseur et refuse la suivante une fois le plafond du jour atteint
(réglage `llm_daily_call_cap`, 1 000 par défaut, entier strictement positif ;
une valeur illisible retombe sur le défaut, jamais sur « illimité »).

Le décompte se fait à un seul endroit, `Provider\HttpTransport::postJson()`,
après l’encodage et avant le réseau : les trois drivers et la sonde vision
Scaleway passent par là, les lectures de catalogue (GET) sont gratuites. Le
budget est un paramètre optionnel des drivers et du transport pour les tests ;
`tests/Architecture/LlmCallsAreBudgetedTest` interdit qu’un code de
production en construise un sans budget. La catégorie du compteur (`cheap`,
`capable`, `ocr`, `selection`, `probe`, `other`) vient de `options['budget_category']`.

## Registre des appelants (#1585)

Toute classe qui demande quelque chose à un fournisseur d'IA est inscrite dans
`Core\Llm\LlmCallers` : son module, qui la déclenche (un membre, un animateur,
une famille, **un e-mail reçu**, une tâche planifiée, un visiteur d'un tableau public, un
administrateur), ce qui part chez le fournisseur et sa limite. SECURITY.md § 18
en reprend la liste. `tests/Architecture/LlmCallersAreRegisteredTest` échoue
quand une classe appelle `LlmConnectorInterface::complete()` sans y figurer,
quand une ligne du registre ne correspond plus à aucun appel, ou quand § 18 ne
nomme pas un appelant : ajoutez la ligne au registre **et** à § 18 dans le même
changement. `OcrModelSelector` n'y est pas : il fait classer à l'IA les noms de
ses propres modèles, sans texte de l'unité.

`CallBudgetRepository::reserve()` est une seule instruction
`UPDATE … WHERE calls_used < cap` (puis un `INSERT` pour la première requête
du jour, avec reprise si deux requêtes se croisent) : pas de dépassement sous
requêtes simultanées. Le jour est celui de Bruxelles ; les lignes de plus de
62 jours sont purgées.

Un refus lève `LlmException::DAILY_BUDGET_REACHED` (avec `availableAgainAt`,
minuit) ; un compteur illisible lève `BUDGET_UNAVAILABLE` (fermé par défaut).
`LlmException::isLocalBudgetRefusal()` les distingue d’une panne du
fournisseur : `LlmConnectorService` ne les journalise pas comme
`llm_request_failed` et ne les compte pas dans `LastFailureStore`. Les
consommateurs qui lisent du courrier (location, finances, camps) demandent à
être rappelés à `availableAgainAt` (`AnalysisResult::retryAfter`) au lieu de
consommer une tentative.

La page de configuration affiche la consommation (`GET /config/llm/budget`) et
enregistre le plafond à chaque changement (`POST /config/llm/budget`, jeton
CSRF, entrée au journal `llm_daily_cap_changed`). L’alerte est un point
d’attention (`LlmAttentionProvider`) dérivé du compteur, plus une seule entrée
de journal par jour (`llm_daily_budget_reached`, réservée par un `UPDATE` de
`cap_notified_at`).

Le plafond n’est modifiable que par la route auditée (`editable: false` dans
le manifeste) : la page générique des réglages ne l’expose pas. L’écriture
passe par `SettingService::setInternal()`, et une ligne de journal qui ne peut
pas être écrite ne fait pas passer l’enregistrement pour un échec.

Limites connues : un courrier dont la lecture est refusée plusieurs jours de
suite est reporté au plus `MAX_DEFERRALS` (7) fois par le module de courrier
entrant, puis abandonné avec une ligne de journal : le message est conservé et
peut être relu à la main ; l’assistant d’aide débite son quota avant l’appel et une
question peut coûter deux appels (sélection puis réponse) ; le classement du
catalogue retombe sur ses niveaux heuristiques quand il est refusé ; le cache
de réglages d’un processus planifié est celui du processus.
