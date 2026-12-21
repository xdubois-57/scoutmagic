# La copie signée préparée dans le navigateur : essais dus sur iPhone et Safari

Issue #1947. Quand Ghostscript manque sur l'hébergement ou échoue sur un
fichier, c'est le navigateur du gestionnaire qui dessine les annotations et
les champs remplis de la copie signée reçue en PDF (MuPDF.js, dans un Web
Worker — voir `ARCHITECTURE.md`, contrat contresigné). L'issue dit que ce
cas compte surtout sur iPhone.

Depuis l'issue #1955, le Worker est servi par une route du site
(`/mes-locations/aplatissement-pdf.js`) avec sa propre politique de
sécurité du contenu (CSP) : scripts limités à `/assets/vendor/mupdf/` avec
`'wasm-unsafe-eval'`, connexions limitées au fichier `.wasm`, rien d'autre.
Le navigateur l'applique au Worker parce qu'elle accompagne le script du
Worker lui-même.

**Rien de ceci n'a été vérifié sur un iPhone, un iPad ni dans Safari.**
Les tests automatisés tournent sur Chromium — le moteur WebKit de
Playwright, s'il était ajouté, ne remplacerait pas non plus un appareil
réel (même moteur, pas les mêmes limites de mémoire ni la même version) :

- `tests/js/pdf-flatten-worker.test.js` fait aplatir des PDF par le vrai
  MuPDF.js, dans Node ;
- `tests/js/rental-review-copy.test.js` vérifie la page (jsdom) ;
- `tests/e2e/specs/rental-review-copy.spec.js` va du dépôt d'un PDF signé
  à l'écran jusqu'à la contresignature, dans Chromium, avec le vrai
  Worker, la vraie WebAssembly et le vrai serveur.

Ce document liste ce qu'il reste à essayer sur un appareil réel, et ce qui
peut y échouer.

## Préparer l'essai

Un site de test où la préparation passe par le navigateur. Le plus simple :
un hébergement sans Ghostscript pour le PHP du site (Santé de
l'hébergement, ligne « Ghostscript (PHP du site) » : « Absent ou
inutilisable »). Une réservation dont le contrat est envoyé, et une copie
signée déposée en PDF depuis la page de suivi du locataire, signée à
l'écran (Aperçu sur Mac, Fichiers ou Mail sur iPhone : « Annoter » puis
« Signature »), avec au moins une zone de texte ajoutée.

## Les essais

Pour chaque appareil : iPhone (Safari), iPad (Safari), Safari sur Mac, et
si possible Chrome sur iPhone (qui utilise le moteur de Safari).

| # | Geste | Résultat attendu | Ce qui peut échouer |
|---|---|---|---|
| 1 | Sur le tableau de bord de la réservation, « Ouvrir la copie reçue ». | Un onglet s'ouvre puis se ferme ; la page dit « votre navigateur la prépare », puis les étapes. | Safari bloque l'onglet vide ouvert au clic (bloqueur de fenêtres) : le lien « Ouvrir la copie à contresigner » doit quand même apparaître. |
| 2 | Attendre la fin. | « Votre navigateur a préparé la copie à contresigner », avec « Ouvrir la copie à contresigner » et « Ouvrir la copie reçue telle quelle ». Noter le temps. | Les Web Workers de type `module` (Safari 15 et plus) ; la mémoire : MuPDF.js réserve sa WebAssembly, un long scan peut dépasser ce qu'iOS accorde à un onglet — l'onglet se recharge ou la page dit que le navigateur n'a pas pu. |
| 3 | « Ouvrir la copie à contresigner ». | La signature et la zone de texte sont dessinées dans la page, au même endroit que dans la copie reçue. | Une police manquante dans une zone de texte ; une annotation masquée qui apparaît. |
| 4 | « Valider et contresigner », cocher « J'ai ouvert la copie à contresigner, préparée par un navigateur… », signer. | Sans la case cochée, la signature est refusée ; cochée, le jalon « Contrat contresigné » passe à « Fait » et le PDF final montre la signature du locataire. | — |
| 5 | Recommencer sur une autre réservation avec un PDF de 20 pages scanné par un téléphone. | Comme 2, en un temps raisonnable (noter le temps). | Le délai de 3 minutes de la page ; la mémoire (voir 2). |
| 6 | Mode avion juste après le clic sur « Ouvrir la copie reçue ». | « Le serveur ne répond pas » ou « n'a pas pu être téléchargée », et « Réessayer » ; après retour du réseau, « Réessayer » aboutit. | — |
| 7 | « Contresigner sans les annotations » après un échec. | La fenêtre de signature affiche la case « J'ai ouvert la copie à contresigner… » ; sans la cocher, la signature est refusée. | — |
| 8 | Le premier chargement, sur 4G. | La bibliothèque (environ 10 Mo, 3 Mo compressés si l'hébergement compresse `application/wasm`) se télécharge une fois ; une deuxième préparation est plus rapide (cache). | Un hébergement qui ne sert pas `.wasm` en `application/wasm` : plus lent, mais doit fonctionner. |
| 9 | Ouvrir l'inspecteur Web de Safari (Mac relié à l'iPhone), onglet Console, pendant l'essai 2. | Aucune violation de CSP (« Refused to… ») pendant une préparation réussie. | Safari applique au Worker la CSP de la page plutôt que celle du script (versions anciennes), ou ne connaît pas `'wasm-unsafe-eval'` (avant Safari 16) : la préparation échoue avec une violation `wasm-eval` ou `script-src` — le noter avec la version. |
| 10 | Déposer un PDF de plus de 100 pages, puis le préparer. | La page dit que le PDF dépasse ce que le navigateur prépare (100 pages, 3 m de côté, 2 000 annotations) ; « Contresigner sans les annotations » le refuse aussi en nommant les limites. | — |

## Où noter le résultat

Un commentaire sur l'issue #1947 (ou une nouvelle issue si elle est
fermée), par appareil : modèle, version d'iOS ou de macOS, navigateur,
essais réussis, temps des essais 2 et 5, et pour un échec le message
affiché. Une ligne qui échoue mérite une issue à elle.
