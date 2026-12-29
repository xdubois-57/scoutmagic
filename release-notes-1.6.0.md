## Résumé

La version 1.6.0 permet de **reprendre des formulaires d'un ancien site** (réponses ajoutées à la main avec leur communication structurée, redirections d'anciens liens), garantit qu'une communication structurée n'appartient qu'à une seule demande de paiement, rend les restaurations et la réinitialisation plus sûres, allège fortement la galerie en mémoire et corrige de nombreux points en finances, locations et courrier. Les changements de schéma s'appliquent seuls ; aucune action manuelle n'est requise.

## Nouveautés

- **Formulaires** : « Ajouter une réponse » à la main, avec la communication déjà donnée, et rapprochement des anciens paiements (#2201).
- **Redirections d'URL** : Configuration › Redirections d'URL (superadmin) fait mener un ancien lien à la bonne page ; une page du site l'emporte toujours (#2201).
- **Finances** : lecture des extraits BNP exportés en néerlandais ; noms des sections dans les comptes (#2161) ; communications structurées uniques.
- **Prévisions** : effectifs et capacité maximale par année du parcours (#2155).
- **Réinscription** : un seul bouton enregistre tous les enfants, sans écraser la réponse d'un autre parent (#2153).
- **Attestations** : année précédente par défaut, fonction par attestation, seuls les animés cochés d'avance.
- **Courrier sortant** : vérification du DNS inverse et direct de l'envoi local.
- **Trombinoscope PDF** : noms normalisés et badges des animateurs (#2169).
- **Migration de données (finances)** : rapprochement par référence bancaire et reprise de toutes les catégories, sans plafond (#2222).

## Corrections

- **Finances** : la zone de danger envoie de nouveau sa requête ; le solde est exigé quand un relevé BNP apporte une opération tardive (#2147) ; un montant tapé ambigu est refusé au lieu d'être deviné (#2152) ; un libellé arrondi par un tableur est refusé puis réparé.
- **Locations** : chaque pièce est facturée, les prix hors saison sont conservés (#2151) ; un séjour engagé n'est plus annulable et la facture dit ce qui reste à payer (#2140).
- **Galerie** : vidéos et déplacements d'album ne chargent plus un fichier entier en mémoire ; un traitement abandonné passe en échec avec « Réessayer » ; vidéos HDR converties en 8 bits ; déplacer un album vers le même endroit est refusé, sans rien effacer.
- **Courrier** : les retours d'e-mails sont reconnus, les dossiers accentués relevés et les en-têtes lisibles ; l'adresse Desk ne retire plus un membre des envois groupés (#2143).
- **Formulaires et notifications** : un double appui ne crée plus deux objets (#2144) ; une courte panne ne désabonne plus les appareils des notifications push.
- **Import Desk** : un fichier Windows-1252 ne perd plus les « ’ » et les « œ » (#2214).
- **Mise à jour** : les tableaux des notes de version sont affichés (#2158).

## Sécurité

- **Restauration** : le type d'une archive téléversée se lit dans son contenu, une sauvegarde d'une autre installation est refusée et `database.sql` ne reste plus à la racine ; une restauration interrompue revient seule à la copie prise avant elle.
- **Réinitialisation complète** : la copie de sécurité est portable, vérifiée avant le premier effacement ; tout échec laisse le site intact.
- **Pare-feu** : le lien du journal montre les détections et la page les détaille (#2145).

## Dépendances mises à jour

- `phpoffice/phpspreadsheet` 5.13.0 → 5.14.0
- `phpmailer/phpmailer` 7.5.0 → 7.5.2
- `aws/aws-sdk-php` 3.415.6 → 3.416.0 ; `guzzlehttp/guzzle` 8.8.1 → 8.9.1, `promises` 3.2.0 → 3.3.0, `psr7` 3.7.0 → 3.8.0
- `masterminds/html5` 2.13.0 → 2.13.1

## Pour les mainteneurs

- La suite navigateur tourne en plusieurs jobs (#2096) : trois parties à chaque push, cinq sur une release.

## Compatibilité

Changements de schéma appliqués automatiquement : tables `url_redirects`, `creation_claims`, `finance_issued_communications`, `finance_movement_communications`, et quelques colonnes (galerie, attestations, actualités, notifications). Les communications des relevés déjà importés sont indexées en tâche de fond. Aucune action manuelle.
