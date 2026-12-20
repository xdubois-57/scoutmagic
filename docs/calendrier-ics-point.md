# Le point du lieu dans les flux ICS : compatibilité des agendas

Issue #1894. Ce document dit ce que le site envoie, ce que chaque
application en fait **selon ce que l'on sait aujourd'hui**, et ce qui reste
à vérifier sur un appareil réel. Aucune de ces lignes n'a encore été
confirmée sur un téléphone : les tests automatisés prouvent que le fichier
est conforme, pas qu'une application s'en sert.

## Ce que le site envoie

Pour un évènement qui a un point, dans tous les flux (calendrier, unité,
flux personnel), juste après `LOCATION` :

```
LOCATION:Rue de la Station 12\, 5000 Namur
GEO:50.467400;4.871900
X-APPLE-STRUCTURED-LOCATION;VALUE=URI;X-ADDRESS="Rue de la Station 12, 5000 Namur";X-TITLE="Rue de la Station 12, 5000 Namur";X-APPLE-RADIUS=70:geo:50.467400,4.871900
```

(Dans le fichier réel, la dernière ligne est repliée tous les 75 octets,
comme toute ligne longue d'un fichier ICS.)

- `LOCATION` reste le texte saisi, toujours. C'est la seule propriété que
  toutes les applications lisent.
- `GEO` est la propriété de la RFC 5545 (section 3.8.1.6), latitude puis longitude,
  six décimales.
- `X-APPLE-STRUCTURED-LOCATION` est une extension d'Apple, la forme que
  Calendrier d'Apple transforme en carte et en temps de trajet.
- `DESCRIPTION` n'est pas modifiée ; l'import ICS (module de migration) ne
  lit aucune des deux propriétés.
- Sans point, l'évènement est exactement celui d'avant.

Les tests : `Tests\Modules\Calendar\Service\IcsEventPointTest` relit le flux
avec sabre/vobject et le valide (aucune erreur), y compris pour un lieu qui
contient des guillemets, des guillemets français, un point-virgule, deux-points
et un accent circonflexe ;
`EventDescriptionEnrichmentFeedTest` vérifie que le flux personnel garde le
point.

## Ce que l'on attend de chaque application

| Application | Propriété utile | Attendu | Statut |
|---|---|---|---|
| Calendrier d'Apple (iPhone, iPad, Mac), abonnement | `X-APPLE-STRUCTURED-LOCATION` | carte dans l'évènement, itinéraire et temps de trajet sur le point | à vérifier |
| Google Agenda (web, Android), abonnement par URL | aucune | le texte de `LOCATION`, que Google cherche lui-même dans Maps ; `GEO` ignoré à notre connaissance | à vérifier |
| Samsung Calendar | celle du compte qui synchronise | un abonnement passe en général par le compte Google : même résultat que Google Agenda | à vérifier |
| Outlook (web, Windows, mobile), abonnement | aucune connue | le texte de `LOCATION` | à vérifier |
| Thunderbird | `GEO` lu, pas d'usage visible connu | le texte de `LOCATION` | à vérifier |

Rien de l'interface ni de l'aide ne promet le point à une autre application
que Calendrier d'Apple, et même pour elle l'aide dit « peut s'en servir ».

## Vérifications manuelles qui restent à faire

Sur un site de test, une activité à venir avec un point placé à la main
**loin** de ce que donne son texte (pour distinguer le point du texte), dans
un calendrier auquel l'appareil est abonné :

1. **iPhone, Calendrier d'Apple** — abonnement par le lien personnel.
   Ouvrir l'activité : une carte apparaît-elle ? L'épingle est-elle sur le
   point ou sur le texte ? « Itinéraire » mène-t-il au point ? Déplacer le
   point sur le site : la carte suit-elle après l'actualisation de
   l'abonnement ?
2. **Mac, Calendrier** — les mêmes questions.
3. **Android, Google Agenda** — abonnement ajouté depuis
   calendar.google.com. Le lieu affiché est-il le texte ? Un lien vers Maps
   pointe-t-il sur le texte ? Rien d'autre n'est attendu.
4. **Android, Samsung Calendar** — avec le même compte Google, puis, si
   l'appareil le propose, avec un abonnement direct. Même questions.
5. **Outlook** — abonnement par URL : le texte seul ? Le fichier est-il
   accepté sans erreur ?
6. **Pour tous** — un lieu contenant des guillemets, un point-virgule et
   deux-points s'affiche-t-il entier, et l'abonnement continue-t-il de se mettre à
   jour ?

Consigner le résultat dans ce tableau (application, version, date,
constat). Si une application rejette le flux à cause d'une des deux
propriétés, c'est un bogue à ouvrir : le flux doit rester lisible partout,
le point étant un supplément.
