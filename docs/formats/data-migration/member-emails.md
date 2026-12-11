# Format `scoutmagic-member-emails` — adresses e-mail secondaires des membres

Ce document s'adresse à qui **produit**, sur un ancien site, l'archive que
l'import « Adresses e-mail secondaires » de ScoutMagic lit. Il se suffit à
lui-même avec [`conventions.md`](conventions.md), qui fixe ce qui est commun
à toutes les archives de migration : l'archive ZIP, le manifeste, les
versions, les empreintes et les identifiants. Il ne suppose aucune lecture
du code de ScoutMagic.

| | |
|---|---|
| Identifiant du format (`format`) | `scoutmagic-member-emails` |
| Version décrite (`format_version`) | `1.0.0` — ScoutMagic lit toute version `1.x.x` |
| Import dans ScoutMagic | Configuration › Migration de données › **Adresses e-mail secondaires** |
| Module requis | Aucun : les adresses secondaires sont une fonction du cœur, l'import est proposé dès que « Migration de données » est activé |
| Type d'objet (`source_kind`) | `email` |

## 1. Ce que l'import fait, et ce qu'il ne fait pas

Dans ScoutMagic, chaque membre a **une adresse principale**, celle de Desk,
que le site reprend à chaque import Desk et que personne ne modifie sur le
site. Il peut avoir en plus jusqu'à **cinq adresses secondaires** : celle de
l'autre parent, d'un grand-parent, une adresse professionnelle. Une adresse
secondaire **confirmée** reçoit les messages personnels et les envois
groupés du membre, et **permet de se connecter** au site au nom de ce
membre. Une adresse **à confirmer** ne reçoit rien et ne permet pas de se
connecter tant que son titulaire n'a pas cliqué sur le lien de
confirmation.

L'archive apporte, pour des membres que ScoutMagic connaît déjà, les
adresses secondaires que l'ancien site leur connaissait :

- chaque adresse est rattachée à un membre par son **identifiant Desk**
  (`desk_id`) ;
- **toute adresse importée est confirmée** dans ScoutMagic, dès l'import,
  sans lien de confirmation (§ 4).

L'import **ne remplace et ne retire jamais** une adresse : une adresse que le
membre a déjà dans ScoutMagic, quel que soit son état, est comptée « déjà
présente » et laissée telle quelle. Il ne crée **aucun membre** : une
adresse dont le membre est introuvable est ignorée. Il ne touche ni à
l'adresse Desk, ni aux comptes de connexion, ni aux désinscriptions des
envois groupés.

L'import **n'envoie aucun courriel** : ni lien de confirmation, ni alerte de
sécurité aux autres adresses du membre (alors qu'un ajout à la main en
envoie). Chaque adresse importée est inscrite au journal du site, sans
l'adresse elle-même.

## 2. Structure de l'archive

```text
adresses-secondaires.zip
├── manifest.json
└── emails.jsonl
```

- `manifest.json` : le manifeste commun ([`conventions.md`](conventions.md)
  § 2), avec `"format": "scoutmagic-member-emails"`. Son inventaire `files`
  cite `emails.jsonl` avec son empreinte SHA-256.
- `emails.jsonl` : **obligatoire**, à la racine. Une ligne par adresse
  (§ 3). Son absence fait refuser l'archive.

Aucun autre fichier n'est admis. Les extensions acceptées dans l'archive
sont `json` et `jsonl` : un fichier d'une autre extension fait **refuser
l'archive entière**.

## 3. `emails.jsonl`

Encodage UTF-8, **un objet JSON par ligne**, lignes séparées par `\n`
([`conventions.md`](conventions.md) § 7). Les lignes vides sont ignorées.
L'ordre des lignes compte (§ 6) : ScoutMagic les lit de haut en bas.

| Champ | Type | Obligatoire | Règle |
|---|---|---|---|
| `desk_id` | chaîne | oui | L'identifiant Desk du membre (le numéro de Tiers), **toujours en chaîne** : `"004518"`, jamais `4518`. 1 à 100 octets. Jamais un identifiant interne de l'ancien site. |
| `email` | chaîne | oui | L'adresse, au plus 254 caractères. ScoutMagic retire les espaces autour et la met en minuscules avant tout contrôle et toute comparaison. Elle doit être une adresse valide au sens habituel (`nom@domaine.tld`). |
| `added_at` | chaîne | non | Le moment où l'adresse a été ajoutée sur l'ancien site, ISO 8601 avec fuseau (`2023-09-14T20:15:00+02:00`). Repris comme date d'ajout ; absent, invalide ou **dans le futur**, la date de l'import. |

Tout autre champ est ignoré, notamment un état de confirmation de l'ancien
site : l'import ne le lit pas.

**N'exportez que des adresses en service.** Une adresse importée reçoit
dès l'import les messages personnels et les envois groupés du membre, et
**permet de se connecter au site en son nom**, sans aucun échange avec son
titulaire : ScoutMagic fait confiance à l'ancien site. Une adresse que
l'ancien site a désactivée, supprimée, jamais confirmée, ou dont les
messages reviennent en erreur **ne s'exporte pas**.

Exemple de lignes (chacune sur une seule ligne dans le fichier) :

```json
{"desk_id": "004518", "email": "parent2.exemple@example.org", "added_at": "2023-09-14T20:15:00+02:00"}
{"desk_id": "004518", "email": "grand-parent.exemple@example.org", "added_at": "2024-01-03T09:00:00+01:00"}
{"desk_id": "007731", "email": "Famille.Essai@Example.org"}
```

## 4. État dans ScoutMagic

Toute adresse importée est **confirmée**, avec la date de l'import comme
date de confirmation. Sur la fiche du membre, elle apparaît comme une
adresse ajoutée à la main puis confirmée : elle reçoit ses messages, permet
de se connecter, et le membre peut la retirer comme les autres.

## 5. Identifiants et dédoublonnage

Une adresse n'a pas d'identifiant propre dans ce format. ScoutMagic retient
chaque adresse importée sous le type d'objet **`email`** et l'identifiant
**`<desk_id>/<empreinte>`**, où `<empreinte>` est l'empreinte **à clé
propre au site** (index aveugle, HMAC) de l'adresse **normalisée**
(espaces retirés, minuscules), qu'il calcule lui-même : sans la clé du
site, l'empreinte ne permet pas de tester une adresse supposée. Ce n'est
donc pas une valeur que l'exportateur peut ou doit calculer. L'adresse elle-même n'est jamais conservée dans la table de
correspondance de la migration. Avec `source.installation_id` et le format,
c'est la clé de dédoublonnage de [`conventions.md`](conventions.md) § 5 :
réimporter la même archive, ou une archive plus récente du même site, ne
réimporte aucune adresse déjà importée.

En plus, une adresse que le membre **a déjà** dans ScoutMagic, ajoutée à la
main ou importée d'un autre site, quel que soit son état (confirmée, à
confirmer, désactivée), est comptée « déjà présente » et n'est jamais
modifiée : l'import ne confirme pas une adresse en attente de confirmation, et ne
réactive pas une adresse désactivée.

`Famille.Essai@Example.org` et `famille.essai@example.org` sont donc la même
adresse.

L'identifiant retenu est celui que **la ligne** porte : si une archive plus
récente donne la même adresse sous un **autre** identifiant Desk du même
membre (ancien identifiant d'une fiche fusionnée, par exemple), la clé est
différente. Une adresse que le membre a déjà est alors « déjà présente »,
mais une adresse que le membre avait **retirée** entre-temps serait
importée de nouveau. Gardez le même identifiant d'une archive à l'autre.

## 6. Membres et contrôles

**Membre.** `desk_id` est cherché parmi les membres de ScoutMagic, y
compris parmi les **anciens identifiants Desk des fiches fusionnées**. Un
identifiant inconnu fait ignorer l'adresse : « Membre introuvable dans
ScoutMagic ». Aucun membre n'est jamais créé. Pour que vos adresses
trouvent leurs membres, importez d'abord dans ScoutMagic l'export Desk de
l'unité.

**Contrôles, dans cet ordre**, pour chaque ligne :

| Situation | Effet, avec le motif montré au bilan |
|---|---|
| Ligne qui n'est pas un objet JSON | Ignorée : « Ligne illisible » |
| `desk_id` ou `email` absent, ou `desk_id` numérique | Ignorée : « Champ obligatoire manquant » / « Identifiant numérique » |
| Adresse invalide ou de plus de 254 caractères | Ignorée : « Adresse e-mail invalide » |
| Une ligne précédente du fichier donne déjà la même adresse (même `desk_id`, adresse normalisée) | Ignorée : « Adresse en double dans le fichier » |
| Membre introuvable | Ignorée : « Membre introuvable dans ScoutMagic » |
| C'est l'adresse Desk actuelle du membre | Ignorée : « Déjà l'adresse principale du membre (Desk) » |
| Adresse déjà importée (§ 5) ou déjà présente sur la fiche du membre | « Déjà présente », jamais modifiée |
| Le membre a déjà **5 adresses secondaires**, en comptant celles que l'import vient d'ajouter | Ignorée : « Plus de 5 adresses secondaires pour ce membre » |

Les lignes sont lues dans l'ordre du fichier : si un membre a plus de cinq
adresses, mettez d'abord les plus utiles.

ScoutMagic ne vérifie pas le domaine des adresses importées (un ajout à la
main le fait) : un import ne fait aucune requête réseau.

La même adresse peut appartenir à plusieurs membres : celle d'un parent de
plusieurs enfants, sur la fiche de chacun. Mettez alors une ligne par
membre ; chacune est importée.

Le bilan d'import ne montre jamais l'adresse : seulement la ligne
(`desk 004518 · ligne 12`) et le motif.

## 7. Limites

| Limite | Valeur | Sinon |
|---|---|---|
| Lignes de `emails.jsonl` | **50 000** au plus | Archive refusée |
| Taille décompressée de `emails.jsonl` | **16 Mio** au plus | Archive refusée |
| Taille de l'archive déposée | **16 Mio** au plus | Archive refusée |

Une unité ordinaire a quelques centaines d'adresses : une seule archive
suffit.

## 8. Exemple complet

`manifest.json` :

```json
{
  "format": "scoutmagic-member-emails",
  "format_version": "1.0.0",
  "source": {
    "installation_id": "ancien-site-unite-exemple",
    "name": "Ancien site de l'unité d'exemple"
  },
  "export_id": "2026-12-09-adresses",
  "exported_at": "2026-12-09T14:30:00+01:00",
  "files": [
    {
      "path": "emails.jsonl",
      "sha256": "<empreinte SHA-256 de emails.jsonl>",
      "size": 271
    }
  ]
}
```

`emails.jsonl` : les trois lignes du § 3, chacune terminée par un saut de ligne (271 octets).

Sur un site qui connaît les membres Desk `004518` et `007731`, sans
adresse secondaire, et dont l'adresse Desk de `007731` est
`autre@example.org`, l'aperçu annonce « 3 adresses à importer ». Après
l'import, la fiche du membre `004518` montre deux adresses secondaires
confirmées, celle de `007731` une, enregistrée en minuscules ; aucun
courriel n'est parti.
