# Format `scoutmagic-payment-campaigns` — campagnes de paiement en cours

Ce document s'adresse à qui **produit**, sur un ancien site, l'archive que
l'import « Campagnes de paiement » de ScoutMagic lit. Il se suffit à
lui-même avec [`conventions.md`](conventions.md), qui fixe ce qui est commun
à toutes les archives de migration : l'archive ZIP, le manifeste, les
versions, les empreintes et les identifiants. Il ne suppose aucune lecture
du code de ScoutMagic.

| | |
|---|---|
| Identifiant du format (`format`) | `scoutmagic-payment-campaigns` |
| Version décrite (`format_version`) | `1.0.0` — ScoutMagic lit toute version `1.x.x` |
| Import dans ScoutMagic | Configuration › Migration de données › **Campagnes de paiement** |
| Module requis | Finances (`finance`) |
| Types d'objet (`source_kind`) | `campaign` et `row` |

## 1. Ce que l'import fait, et ce qu'il ne fait pas

Une campagne de paiement réclame un montant à chaque membre d'une liste.
Chacun reçoit une **communication structurée** qui lui est propre, et le site
reconnaît son virement par elle. L'archive apporte les campagnes que l'ancien
site suit encore, avec les communications **déjà données aux familles** :
ScoutMagic les reprend telles quelles et n'en recalcule aucune.

**N'exportez que les campagnes ouvertes, une seule par catégorie.** Sur
l'ancien site, la communication dépend de la catégorie et du membre, pas de
la campagne : « Cotisations 2025-2026 » et « Cotisations 2026-2027 » donnent
au même membre les mêmes douze chiffres. Un virement ne dit donc pas laquelle
il paie. Si l'archive contient deux campagnes de la même catégorie, aucune
des deux n'est importée.

L'import **ne reprend ni le montant reçu, ni l'état d'une ligne** : dans
ScoutMagic, ils se déduisent des mouvements bancaires. L'unité charge donc
ses extraits **avant** de déposer l'archive. L'import n'envoie aucun courriel
ni aucune notification, et ne crée ni compte bancaire, ni membre, ni
mouvement.

## 2. Structure de l'archive

```text
campagnes.zip
├── manifest.json
├── campaigns.jsonl
└── rows.jsonl
```

Les trois fichiers sont **obligatoires**, à la racine. Tout autre fichier fait
**refuser l'archive entière**. `manifest.json` est le manifeste commun
([`conventions.md`](conventions.md) § 2), avec
`"format": "scoutmagic-payment-campaigns"` ; son inventaire `files` cite les
deux autres avec leur empreinte SHA-256.

`campaigns.jsonl` et `rows.jsonl` sont en UTF-8, **un objet JSON par ligne**
([`conventions.md`](conventions.md) § 7). Tout champ non décrit est ignoré.

## 3. `campaigns.jsonl` : une campagne par ligne

| Champ | Type | Obligatoire | Règle |
|---|---|---|---|
| `id` | chaîne | oui | L'identifiant stable de la campagne sur l'ancien site, **toujours en chaîne** : `"412"`, jamais `412`. |
| `label` | chaîne | oui | Le nom de la campagne, 150 caractères au plus. |
| `category` | chaîne | oui | Le nom de la catégorie Finances où les paiements sont comptabilisés, 100 caractères au plus. Comparé sans tenir compte de la casse, des accents ni de la ponctuation ; créée si aucune catégorie ne le porte. |
| `scout_year` | chaîne | oui | L'année scoute, `AAAA-AAAA` : `"2026-2027"`. |
| `account_iban` | chaîne | oui | L'IBAN du compte de l'unité qui encaisse, avec ou sans espaces. |
| `reconcile_from` | chaîne | oui | Le premier jour de la campagne, `AAAA-MM-JJ`. **Aucun virement antérieur ne la paie.** |
| `merge_columns` | liste de chaînes | non | Les noms des autres colonnes du fichier d'origine, proposés dans le brouillon de rappel. Une colonne présente dans `merge_fields` et absente d'ici est ajoutée. 60 000 octets au plus en tout, colonnes ajoutées comprises : une ligne qui ferait dépasser cette taille est écartée. |

**`reconcile_from` se prend sur `FROM_DATE`, jamais sur `TO_DATE`.**
L'ancien site réécrit `TO_DATE` : quatorze jours après la clôture, sept jours
après la modification d'une ligne. Ce n'est plus la date de la campagne. Une
date trop récente écarte des virements qui la paient ; une date trop ancienne
lui attribue ceux de l'année d'avant.

## 4. `rows.jsonl` : une ligne par membre

| Champ | Type | Obligatoire | Règle |
|---|---|---|---|
| `id` | chaîne | oui | L'identifiant stable de la ligne, **en chaîne**. Une ligne et une campagne peuvent porter le même. |
| `campaign_id` | chaîne | oui | L'`id` de sa campagne. |
| `desk_id` | chaîne | oui | L'identifiant Desk du membre (le numéro de Tiers), **toujours en chaîne** : `"004518"`. Un ancien identifiant d'une fiche fusionnée est reconnu. |
| `communication` | chaîne | oui | La communication structurée **telle que la famille l'a reçue** : `+++123/4567/89002+++`, `123/4567/89002` ou `123456789002`. Les deux derniers chiffres contrôlent les dix premiers (reste de la division par 97, ou 97 s'il est nul). |
| `amount_cents` | nombre entier | oui | Le montant demandé **en centimes** : `4500` pour 45 €. De `1` à `500000`. |
| `waived` | booléen | non | `true` si la ligne a été clôturée à la main sans être soldée : elle n'est plus réclamée. Absent : `false`. |
| `note` | chaîne | non | La note du trésorier, 5 000 caractères au plus. Jamais montrée à la famille. |
| `merge_fields` | objet | non | Les autres colonnes du fichier d'origine : `{"Section": "Louveteaux"}`. Chaque valeur est une **chaîne**. 60 000 octets au plus en tout. Un objet dont les noms sont `0`, `1`, `2`… est pris pour une liste et refusé. |
| `source_line` | nombre entier | non | Le numéro de la ligne dans le fichier d'origine. |

**Reconstituez le montant depuis `ORIGINAL_FIELDS`.** Sur l'ancien site, une
cellule « 12,50 » a été tronquée à `12` dans la colonne `EXPECTED`. ScoutMagic
refuse tout montant qui n'est pas un entier de centimes (`45.5`, `4500.0`,
`"4500"`) et ne devine rien.

**`waived` ne se lit pas dans `CLOSED_AUTOMATICALLY` seul.** Malgré son nom,
ce champ vaut `1` tant que personne n'a modifié la ligne à la main. Une ligne
abandonnée est une ligne où `CLOSED` vaut `1`, `CLOSED_AUTOMATICALLY` vaut `0`
et le solde n'est pas atteint.

Un champ facultatif à `null` vaut un champ absent.

## 5. Identifiants et dédoublonnage

**Ne mettez jamais un nom de personne ni une communication dans un `id` ou
dans `category`** : le bilan montre les identifiants, et le journal du site le
nom d'une catégorie créée.

ScoutMagic retient chaque campagne et chaque ligne importée sous son type
(`campaign` ou `row`) et son `id`. Avec `source.installation_id` et le format,
c'est la clé de [`conventions.md`](conventions.md) § 5 : redéposer la même
archive, ou une archive corrigée, n'ajoute que ce qui manque et ne modifie
rien de ce qui est là. Une ligne ajoutée à une campagne déjà importée la
rejoint et se paie sur le compte que cette campagne a déjà ; l'archive doit
encore contenir cette campagne.

## 6. Contrôles

Les campagnes sont lues avant les lignes.

| Campagne | Effet, avec le motif montré au bilan |
|---|---|
| Ligne qui n'est pas un objet JSON, champ absent ou invalide | Ignorée : « Ligne illisible : … » |
| `id` déjà porté par une campagne précédente du fichier | Ignorée : « Identifiant déjà porté par une ligne précédente du fichier » |
| Aucun compte du site n'a cet IBAN | Ignorée : « Compte inconnu dans ScoutMagic » |
| Plusieurs comptes ont cet IBAN | Ambiguë : « Plusieurs comptes portent cet IBAN » |
| Une catégorie désactivée porte ce nom, ou plusieurs | Ignorée : « Catégorie Finances inutilisable » |
| Une autre campagne de l'archive a la même catégorie | **Les deux** ambiguës : « Une autre campagne de l'archive porte la même catégorie » |
| Le site n'a pas cette année scoute | Année passée : proposée à la création dans l'aperçu. Année en cours ou à venir : ignorée |

| Ligne | Effet, avec le motif montré au bilan |
|---|---|
| Ligne qui n'est pas un objet JSON, champ absent ou invalide | Ignorée : « Ligne illisible : … » |
| `id` déjà porté par une ligne précédente du fichier | Ignorée : « Identifiant déjà porté par une ligne précédente du fichier » |
| Sa campagne n'est ni importée ni importable | Ignorée : « Campagne inconnue » |
| Membre introuvable | Ignorée : « Membre introuvable dans ScoutMagic » |
| Communication qui n'a pas douze chiffres, ou au contrôle faux | Ignorée : « Communication structurée invalide » |
| Communication déjà donnée par ce site, même à une créance supprimée | Ambiguë : « Communication déjà utilisée sur ce site » |
| Une autre ligne de l'archive porte la même communication | **Les deux** ambiguës : « Une autre ligne de l'archive porte la même communication » |
| `amount_cents` absent, non entier ou négatif | Ignorée : « Montant illisible » |
| `amount_cents` nul | Ignorée : « Montant nul » |
| `amount_cents` au-delà de `500000` | Ignorée : « Montant au-delà du plafond » |

Un objet ambigu n'est pas écrit. Un objet écarté n'empêche pas les autres.

Le bilan ne montre que l'identifiant de l'ancien site (`campagne 412`,
`ligne 8817`), ou à défaut le rang dans le fichier : jamais un nom, une
communication ni une note.

## 7. Limites

| Limite | Valeur | Sinon |
|---|---|---|
| Lignes de `campaigns.jsonl` | **20** au plus | Archive refusée |
| Lignes de `rows.jsonl` | **5 000** au plus | Archive refusée |
| Taille décompressée de chaque fichier | **2 Mio** au plus | Archive refusée |
| Taille de l'archive déposée | **6 Mio** au plus | Archive refusée |

## 8. Exemple complet

`manifest.json` :

```json
{
  "format": "scoutmagic-payment-campaigns",
  "format_version": "1.0.0",
  "source": {
    "installation_id": "ancien-site-unite-exemple",
    "name": "Ancien site de l'unité d'exemple"
  },
  "export_id": "2026-12-31-campagnes",
  "exported_at": "2026-12-31T09:00:00+01:00",
  "files": [
    {"path": "campaigns.jsonl", "sha256": "<empreinte SHA-256>"},
    {"path": "rows.jsonl", "sha256": "<empreinte SHA-256>"}
  ]
}
```

`campaigns.jsonl` :

```json
{"id": "412", "label": "Cotisations 2026-2027", "category": "Cotisations", "scout_year": "2026-2027", "account_iban": "BE68 5390 0754 7034", "reconcile_from": "2026-09-01", "merge_columns": ["Section", "Fratrie"]}
```

`rows.jsonl` :

```json
{"id": "8817", "campaign_id": "412", "desk_id": "004518", "communication": "+++412/0000/45144+++", "amount_cents": 9000, "note": "Paie en deux fois", "merge_fields": {"Section": "Louveteaux", "Fratrie": "non"}, "source_line": 2}
{"id": "8818", "campaign_id": "412", "desk_id": "007731", "communication": "412/0000/77375", "amount_cents": 4500, "waived": true}
```

Une archive complète est dans
[`tests/fixtures/data-migration/scoutmagic-payment-campaigns/exemple.zip`](../../../tests/fixtures/data-migration/scoutmagic-payment-campaigns/).
