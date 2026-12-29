# Format `finance-movement-notes` — catégories et commentaires des mouvements

Ce document s'adresse à qui **produit**, sur un ancien site, le fichier que
l'import « Catégories et commentaires des mouvements » de ScoutMagic lit
(issue #2074). Contrairement aux autres imports, ce n'est **pas une archive
ZIP avec un manifeste** : c'est un classeur Excel, tel qu'une page Finances
l'exporte. [`conventions.md`](conventions.md) ne s'applique donc pas, sauf
ses règles sur le bilan (§ 8 : jamais le nom d'une personne).

| | |
|---|---|
| Identifiant du format | `finance-movement-notes` (aucun manifeste ne le porte) |
| Fichier | un classeur Excel `.xlsx`, 10 Mo au plus |
| Import dans ScoutMagic | Configuration › Migration de données › **Catégories et commentaires des mouvements** |
| Module requis | Finances (`finance`) |

## 1. Ce que l'import fait, et ce qu'il ne fait pas

Les mouvements bancaires sont importés dans ScoutMagic **depuis les extraits
de la banque** (CODA ou CSV BNP Paribas Fortis, page Finances › Importer des
extraits). Ils arrivent sans ce que le trésorier y avait ajouté sur l'ancien
site : la catégorie et le commentaire. Ce fichier les apporte.

- Pour chaque ligne, ScoutMagic cherche **le mouvement déjà importé** auquel
  elle correspond (§ 4) et en remplace la **catégorie** et le **commentaire**.
- Il ne crée **ni mouvement ni compte** — seulement les catégories que
  ScoutMagic ne connaît pas encore (§ 3). Une ligne sans mouvement
  correspondant est ignorée.
- Il ne touche à rien d'autre du mouvement : montant, date, libellé,
  contrepartie, exercice, reçus et imputations restent ceux de ScoutMagic.
- Il n'envoie aucun courriel ni aucune notification, et ne relance pas la
  catégorisation automatique.

Importez donc **d'abord les extraits bancaires** de toute la période, puis
ce fichier.

## 2. Le classeur

- La **première feuille** est lue ; les autres sont ignorées.
- Sa **première ligne** nomme les colonnes. Elles sont reconnues par leur
  intitulé, sans tenir compte de la casse, des accents, de la ponctuation
  ni de l'ordre des colonnes. Toute autre colonne est ignorée, de sorte que
  le fichier exporté peut être déposé tel quel.
- Chaque ligne suivante est un mouvement. Les lignes entièrement vides sont
  ignorées. 20 000 lignes de mouvements au plus, et 40 000 lignes, vides comprises, sur la première feuille ; les autres feuilles ne sont pas lues.

| Intitulé | Obligatoire | Contenu |
|---|---|---|
| `Numéro de compte` | oui | L'IBAN du compte de l'unité qui porte le mouvement (`BE10 0000 0000 0101`, avec ou sans espaces). |
| `Date` | oui | La date du mouvement : une date Excel, ou du texte `j/m/aa`, `jj/mm/aaaa` ou `aaaa-mm-jj`. Une année sur deux chiffres est dans les années 2000. |
| `Montant` | oui | Le montant signé, en euros : négatif pour une sortie. Un nombre Excel, ou du texte écrit à la belge (`-4,31`, `1.234,50`) ou avec un point décimal sans séparateur de milliers (`-4.31`). Deux décimales au plus. |
| `Catégorie` | l'une des deux | Le nom de la catégorie. |
| `Commentaires` | l'une des deux | Le commentaire libre, 5 000 caractères au plus. `Commentaire` est aussi reconnu. |
| `Séquence` | non | La référence de la ligne sur l'ancien site. `0` désigne un mouvement **non finalisé**, qui peut encore changer : la ligne est ignorée. |
| `Contrepartie` | non | L'IBAN de l'autre partie : il départage deux mouvements du même jour et du même montant. |
| `Communication` | non | La communication du virement, structurée (`+++100/0000/00101+++`) ou libre : elle départage ensuite. Une cellule numérique est lue comme ses chiffres, sans remettre le zéro initial qu'un nombre perd : le libellé bancaire qui contient ces chiffres départage. |
| `Détails` | non | Le texte que la banque donne du mouvement, tel que le CSV de BNP Paribas Fortis l'écrit. La référence qu'il porte (`REFERENCE BANQUE : 2612050000001`) retrouve le mouvement à elle seule (§ 4). Écrit comme du texte, jamais comme un nombre. `Details` est aussi reconnu. Elle exige la colonne `Communication` : c'est en les comparant que la référence de la banque se distingue de celle qu'un payeur aurait recopiée ; un fichier qui a l'une sans l'autre est refusé. |

Une colonne obligatoire absente, ou une colonne nommée deux fois, fait
**refuser le fichier entier**, avant toute écriture, avec le nom de la
colonne. De même pour un fichier qui n'est pas un classeur `.xlsx` lisible,
qui ne contient aucune ligne de mouvement ou qui en contient trop.

Exemple de lignes (les colonnes du milieu sont omises) :

| Séquence | Date | Numéro de compte | Montant | Contrepartie | … | Catégorie | Commentaires |
|---|---|---|---|---|---|---|---|
| 0 | 8/12/26 | BE10000000000101 | -4,31 | | | | Mouvement non finalisé… |
| 2026-01393 | 5/12/26 | BE10000000000101 | 82 | BE20000000000202 | | Cotisations | Cotisations Camille Exemple |
| 2026-01391 | 4/12/26 | BE10000000000101 | -1,20 | FR7600000000000000000000099 | | Infrastructure IT | |

## 3. Ce qui est repris

- **Une cellule remplie remplace** la valeur de ScoutMagic, **même choisie
  ou saisie à la main** ; **une cellule vide** (ou d'espaces) **la laisse
  intacte**, chaque colonne indépendamment. Le commentaire est remplacé en
  entier, jamais complété.
- **La catégorie** est cherchée par son nom parmi les catégories **actives**
  de ScoutMagic, sans tenir compte de la casse, des accents ni des espaces.
  Elle devient un **choix manuel** : ni les règles automatiques, ni l'IA, ni
  le paiement d'une créance ne la changent ensuite. La même catégorie,
  posée par une règle, l'IA ou une créance, est donc reprise elle aussi :
  elle devient ce choix manuel.
- **Une catégorie inconnue est créée**, active, sous le nom que le fichier
  lui donne, par la première ligne écrite qui la porte ; sa description dit
  qu'elle vient de l'ancien site. L'aperçu nomme chaque catégorie à créer
  avec son nombre de lignes, parmi les cinquante premiers noms de catégorie
  du fichier ; au-delà, il compte leurs lignes sans les nommer. **Toutes sont créées**, quelle que
  soit leur position dans le fichier, et seulement pour une ligne écrite.
- Une catégorie n'est **pas créée** quand ScoutMagic en a déjà une
  **désactivée** de ce nom, ou plusieurs : la catégorie du mouvement ne
  change pas, l'aperçu le dit. Dans ces deux cas, le commentaire de la
  ligne est repris quand même ; une ligne au commentaire vide n'a rien à
  reprendre : elle est ignorée.
- Un mouvement qui a déjà cette catégorie et ce commentaire est compté
  « déjà présent ».

## 4. Retrouver le mouvement

### Par la référence bancaire

Quand `Détails` porte la référence que la banque y a écrite, la ligne
désigne **le seul mouvement**, des comptes du site qui portent l'IBAN de
`Numéro de compte` (archivés compris, tout exercice confondu), **qui a
cette référence**. Rien d'autre n'est comparé : une date, un montant, une
contrepartie ou une communication différents, ou arrondis par un tableur,
n'empêchent rien. La référence est lue comme l'import des extraits BNP la
lit : le **dernier** `REFERENCE BANQUE :` suivi de chiffres, à condition que
`Détails` en compte plus que `Communication` (sinon le seul est celui du
payeur), tous ses chiffres gardés, zéros initiaux compris.

| Situation | Effet |
|---|---|
| Un seul mouvement porte la référence | La ligne s'applique ; l'aperçu compte les lignes retrouvées ainsi |
| Aucun | Ignorée : « Aucun mouvement de ce compte ne porte cette référence bancaire ». **La ligne n'est pas cherchée autrement** : un mouvement du même jour et du même montant pourrait être une autre opération |
| Plusieurs (plusieurs comptes du même IBAN) | Ambiguë : « Plusieurs mouvements portent cette référence bancaire » |
| `Détails` nomme une référence que la banque n'a pas écrite en entier (celle du payeur seule, un intitulé sans chiffres, des chiffres arrondis) | Ignorée : « Référence bancaire illisible dans la colonne « Détails » ». Rien n'est deviné |
| Une autre ligne a le même compte et la même référence, où qu'elle soit dans le fichier | Ambiguës toutes les deux : « Une autre ligne du fichier porte la même référence bancaire » |

Un mouvement importé d'un extrait **CODA** n'est pas identifié par cette
référence : une ligne qui la porte ne le retrouve pas. Importez ces périodes
depuis le CSV de BNP Paribas Fortis, ou déposez un fichier sans `Détails`.

### Sans référence bancaire

Une ligne sans `Détails`, ou dont `Détails` ne nomme aucune référence,
désigne le mouvement de ScoutMagic :

1. d'un compte du site qui porte l'IBAN de `Numéro de compte`, archivé ou
   non ;
2. du **même montant**, au centime près et du même signe ;
3. de la **même date** ; s'il n'y en a aucun à cette date, daté à **3 jours**
   d'écart au plus, parce qu'un extrait CODA et un export de la banque ne
   donnent pas toujours la même date au même mouvement. L'aperçu compte les
   lignes rapprochées ainsi ;
4. s'il en reste plusieurs, ceux dont l'IBAN de contrepartie est celui de
   `Contrepartie` ; s'il en reste encore plusieurs, ceux dont le libellé
   bancaire contient la `Communication`.

| Situation | Effet, avec le motif montré au bilan |
|---|---|
| Un seul mouvement | La ligne s'applique |
| Aucun compte du site ne porte cet IBAN | Ignorée : « Compte inconnu dans ScoutMagic » |
| Aucun mouvement | Ignorée : « Aucun mouvement correspondant dans ScoutMagic » |
| Plusieurs mouvements, que rien ne départage | Ambiguë : « Plusieurs mouvements correspondent ». Rien n'est écrit |
| Plusieurs mouvements, dont un au libellé qu'un tableur a arrondi (`1,03195E+11`) | Ambiguë : « … dont un au libellé arrondi par un tableur ». Réimporter l'extrait d'origine de la banque le répare |
| Plusieurs mouvements, et la `Communication` du fichier est arrondie | Ambiguë : « … la communication du fichier est arrondie par un tableur ». Rien n'est deviné |
| Une autre ligne du fichier a le même compte, la même date, le même montant, la même contrepartie et la même communication | Ambiguës toutes les deux : « Ligne identique à une autre ligne du fichier ». Rien n'est écrit |
| Deux lignes du fichier, même différentes, retrouvent le même mouvement, l'une par sa référence et l'autre sans, ou toutes deux sans | Ambiguës toutes les deux : « Une autre ligne du fichier désigne le même mouvement ». Rien n'est écrit |
| `Séquence` vaut `0` | Ignorée : « Mouvement non finalisé sur l'ancien site » |
| Ni catégorie ni commentaire | Ignorée : « Rien à reprendre sur cette ligne » |
| Numéro de compte absent, date ou montant illisibles, commentaire trop long | Ignorée : « Ligne illisible : … » |

Le bilan désigne une ligne par son numéro dans le fichier, sa date et son
montant (`ligne 3 · 05/12/2026 · 82,00 €`), jamais par un nom, une
communication ni un commentaire.

## 5. Redéposer un fichier

Chaque dépôt est examiné à neuf. Redéposer un export plus récent de l'ancien
site reprend ce qui y a changé ; ce qui est déjà à jour est « déjà
présent ». « Relancer le même fichier », sur la page du bilan, ne réapplique
rien de ce qui a déjà été écrit.

**Attention :** un fichier remplace ce que vous avez saisi dans ScoutMagic
depuis. N'en redéposez un que pour reprendre l'ancien site, pas après avoir
commencé à commenter vos mouvements dans ScoutMagic.

## 6. Exemple

`tests/fixtures/data-migration/finance-movement-notes/exemple.xlsx` : un
export à ce format, avec des données inventées.
