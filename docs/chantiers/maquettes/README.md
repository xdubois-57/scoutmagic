# Maquettes des chantiers

Ce que ces fichiers font foi pour : **la hiérarchie de l'écran ou de la
page, les libellés français et les états d'interaction**. Rien d'autre.

Ils ne font **pas** foi pour les classes CSS ni pour l'iconographie : le
produit est en Bootstrap 5 et suit `design.md` §7. Tailwind n'apparaît ici
que parce qu'une maquette React se dessine plus vite avec.

Rien ici n'est du code de production, et rien n'est exécuté :
`tsconfig.json` n'analyse que `public/assets/js/**/*.js`, et Vitest ne lit
que `tests/js/**/*.test.js`. Ces fichiers sont de la documentation qui se
trouve être exécutable ailleurs.

| Fichier | Chantier | Écran | Itération |
|---|---|---|---|
| `maquette-config-courrier-v2.jsx` | Courrier entrant transversal | `/config/courrier-entrant` — superadmin | IT-05 |
| `maquette-courrier-entrant.jsx` | Courrier entrant transversal | `/courrier` — Chef d'Unité, et le composant de tri métier | IT-06, IT-07 |
| `maquette-trombinoscope-pdf.jsx` | Trombinoscope imprimable | Le PDF A4 — page d'annuaire et page de section | IT-02, IT-03 |
| `maquette-courrier-sortant.jsx` | Courrier sortant | `/config/courrier-sortant` — superadmin, les sept sous-pages | IT-01 à IT-07 |
| `maquette-menus.jsx` | Réorganisation des menus | Les cinq menus, persona par persona, aujourd'hui et proposés | IT-02 |
| `maquette-modules.jsx` | Réorganisation des menus | `/config/modules` — superadmin | IT-03 |
| `maquette-stockage.jsx` | Emplacements de stockage | `/config/stockage` — superadmin, les deux sous-pages | IT-02, IT-07 |
| `maquette-galerie-config.jsx` | Emplacements de stockage | `/config/gallery` — superadmin, les quatre onglets | IT-02 |
| `maquette-reservation-462.jsx` | Lisibilité de la page d'une réservation (#462) | `/mes-locations/{bien}/reservations/{id}` — gestionnaire du bien, les quatre pages et le parcours | IT-01, IT-02, IT-04 |
| `maquette-correspondances-desk.jsx` | Correspondances Desk non résolues (#356) | `/support-dashboard/correspondances` — le mainteneur, et l'encadré de `/config/functions` — Chef d'Unité | IT-01, IT-03 |
| `maquette-covoiturage.jsx` | Module Covoiturage (#365) | `/covoiturage` — membre identifié (liste, un covoiturage, proposer des places) et l'écran d'organisation du staff, plus les huit notifications et la ligne d'agenda | IT-01 (recherche d'évènements), IT-04, IT-05 |
| `maquette-documents.jsx` | Module Documents (#508) | `/documents` — lecteur anonyme, membre, chef ; `/admin/documents` — Staff d'U (liste, ajout, modification) | IT-01, IT-02 |
| `partage-social.html` | Partage vers Facebook et Instagram | Le dialogue de partage d'un album — chef, avec le choix des groupes de discussion ; `Nouvelle communication` et son sélecteur de photo — chef ; l'historique « Ce qui est parti » et la confirmation d'un réessai ; l'écran de configuration du module | IT-01, IT-03, IT-04, IT-05 |
| `maintenance.html` | Maintenance : sous-pages, sauvegardes et chiffrement (#509) | `/config/maintenance` — superadmin, les six sous-pages (Santé de l'hébergement, Mise à jour, Sauvegarde manuelle, Sauvegarde automatique, Sauvegardes récentes, Réinitialisation) et le dialogue du mot de passe au téléchargement | IT-01, IT-02, IT-04, IT-05, IT-06 |
| `sauvegardes-restauration.html` | Sauvegardes : une liste qui dit vrai, une restauration qui n'efface rien (#847) | `/config/maintenance` — superadmin, sous-page Sauvegardes récentes : la liste après une restauration (présence réelle, « Sur ce serveur », export, « Avant restauration ») et à 320 px ; le fichier disparu au clic ; le sélecteur de restauration et son refus ; la carte Copies hors site dans ses états ; les dialogues de restauration d'une copie hors site, de l'ancienne phrase de passe et d'annulation d'une restauration | Parties 1 à 4 |
| `badges.html` | Badges : déménagement, porteurs par année (#367) | Espace chefs d'U — admin, les trois sous-pages du rail : porteurs de l'année en cours, porteurs de l'année précédente, configuration des badges | IT-01, IT-02, IT-03 |
| `medias-sociaux.html` | Médias sociaux : composeur unique, carte dans le navigateur, page publique | `/medias-sociaux` — chef : la nouvelle communication, le même composeur ouvert depuis « Partager » sur un album, la confirmation destination par destination, l'historique « Ce qui est parti » ; la page publique à jeton — visiteur anonyme | IT-01, IT-02, IT-04, IT-05 |
| `maquette-telephone.jsx` | Numéros de téléphone cliquables (#757) | La feuille d'actions d'un numéro — liste, tableau, page d'un membre, et la table de normalisation de l'affichage | IT-02 |
| `maquette-reinscriptions.jsx` | Réinscriptions : campagne par année visée, sous-pages, dates prévues et confirmation (#796) | `/config/reinscription` (tableau de bord) et `/config/reinscription/reglages` — Chef d'Unité : les cinq états d'étape, les huit situations de l'année et les dialogues de confirmation | IT-03, IT-04 |
| `actualites-brouillon.html` | Actualités : brouillon, publication et programmation (#845) | L'éditeur d'une actualité — gestionnaire, dans ses trois états (brouillon, programmée, publiée), et son bloc « Référencement » selon la visibilité ; la liste de gestion ; la page d'un brouillon vue par un gestionnaire, et celle d'une actualité pas encore en ligne vue par un visiteur ; les dialogues Publier, Programmer et Repasser en brouillon | Partie 1, Partie 2 |
| `maquette-formulaire-inscription.jsx` | Formulaire d'inscription : sous-pages, recommandation et décisions automatisées (#843) | `/config/inscriptions` : Tableau de bord, Demandes (liste, dialogue de décision), Gabarits, Réglages, fiche d'une demande | IT-01, IT-03, IT-04, IT-07, IT-08, IT-09, IT-10 |
| `maquette-applications-connectees.jsx` | Applications connectées : ScoutMagic fournisseur d'identité OpenID Connect (#895) | Configuration › Modules (activation) ; `/config/applications-connectees` — superadmin : la liste, la fiche d'une application (adresses de retour, rôle minimum, informations transmises, identifiants, secret affiché une fois, instructions d'intégration et leur aperçu, suppression), la clé de signature ; l'écran de consentement et sa variante « informations supplémentaires » ; la page « Accès refusé » ; Mon profil › Applications connectées | IT-01, IT-02, IT-03, IT-04 |
| `annee-scoute.html` | Parcours « Année scoute » et années importables (#930) | `/admin/scout-year` — Chef d'Unité : les trois phases et quatorze étapes, le rond de marquage, le dialogue Détails, les confirmations d'action, la revue avant bascule ; `/admin/import` — Chef d'Unité, aux trois périodes et en mode configuration, avec le dialogue de confirmation d'année ; les deux dates dans `/config/settings` — superadmin | Lots A, B, D, E — livré |
| `locations-modifications.html` | Locations : dates exclusives, modifications par contrat de remplacement, créance unique (#927) | Réservation — gestionnaire du bien : « Prochaine action » du tableau de bord, Modifications (en cours, historique), page dédiée d'une modification et sa boîte Prix, Documents (contrat de remplacement, copie, contresignature), Finances (Résumé, Mouvements, Informations de paiement et QR, remboursement), Facture (ordre et repli), Courrier (bouton icône) ; page de suivi du locataire (contrat, paiement et QR) ; les dialogues de confirmation | Lots A, C, D, E — livré |
| `listes-de-diffusion.html` | Listes de diffusion : une page par liste, groupes de membres et groupes de contacts (#729) | `/admin/listes-de-diffusion` — admin : la liste des listes, la page d'une liste (vide et remplie), le choix de la sorte de bloc, les dialogues Nouvelle liste, Groupe de membres, Groupe de contacts (création et modification par fichier), la confirmation de retrait, « Voir les destinataires » ; la phrase d'année de `/mass-mail/{id}` | Lots A, B, C, D, E — livré |
| `envois-groupes.html` | Envois groupés : un message par adresse, un historique par animé, une notification par compte (#999) | « Communications récentes » et détail d'une communication sur la fiche d'un animé ; suivi d'un envoi (`/mass-mail/{id}/tracking`) ; aperçu du publipostage ; avertissements d'import | Lots A, B — livré |
| `migration-donnees.html` | Module « Migration de données » : import des données d'un ancien site (#1142) | `/config/migration-donnees` — superadmin (décision du mainteneur, roadmap D13 : la maquette montrait Espace chefs d'U et `admin`) : l'accueil du module, un import ZIP à ses six étapes (source, analyse et aperçu, confirmation, exécution, interrompu, bilan) pour chacun des six formats, le calendrier ICS ; les marques « Importé » sur les actualités, l'historique d'envoi, la fiche d'un animé et la décision « Communiquée par l'ancien site » d'une demande d'inscription | Lots A à I |
| `courrier-entrant-simplifie.html` | Courrier entrant : une configuration simple, deux usages et fin du réglage par module (#1333) | `/config/courrier-entrant` — superadmin : la liste des adresses (relevée, en échec) ; le formulaire « Ajouter une adresse » dans ses cinq états (première adresse, deuxième adresse, fournisseur inconnu, échec de la vérification, vérifiée et enregistrée) ; « Qui voit quoi » sur l'adresse de l'unité (seule la règle A est retenue, la règle B n'est là que pour comparer) ; la page « Portée » actuelle, qui disparaît | Lots A, B |
| `locations-reglages.html` | Locations : équivalence superadmin et réglages d'un bien (#1355) | « Gérer mes locations » — superadmin (menu, liste, sous-titre, historique), avec et sans fiche membre ; les réglages d'un bien — gestionnaire : Tarification et minimum (par personne ou non), Grille des prix (défaut en grisé, dialogue), Périodes (chevauchement refusé à l'ajout, conflit déjà enregistré), Frais, Paiements (suivi activé, désactivé, refusé faute de compte, sans Finances, toast), dialogues Acompte et Caution, Bailleur (par défaut, spécifique, adresse manquante, dialogue), Rappels (résumé, dialogue) ; « Compte des paiements » dans Biens à louer — superadmin et chef d'U ; l'écran « Analyse et estimation » | Lots A à E |
| `presences-absences-familles.html` | Présences : les familles préviennent d'une absence (#1713) | `/presences/absences` — parent connecté (vue par défaut, recherche, quatre moments du délai) ; feuille de présence — chef (état effectif, mot de la famille, notification tardive) ; Configuration › Paramètres › Présences — superadmin ; la ligne d'agenda | Lots B, C, D |
| `acheminement-exceptions.html` | Préférences d'acheminement par destinataire (#1831) | `/config/courrier-sortant/acheminement` — superadmin : tableau « Ordre des relais » (domaines exacts, familles, propositions des témoins, ordre par défaut), dialogues de modification, « Tester une adresse » | Roadmap `docs/chantiers/CHANTIER-1831-acheminement-par-destinataire.md`, lots B et C |
| `locations-parcours-exception.html` | Locations : parcours d'exception et discussion avec le locataire (#1966) | Page de suivi — locataire : fil « Vos échanges avec nous » et « Envoyer un message », états copie reçue, contrat final non reçu par e-mail, remplacement non reçu, annulée ; réservation — gestionnaire : tableau de bord (non-lus, « Écrire au locataire », « Demander une nouvelle copie » et son dialogue), page Messages (ex-Courrier, juste après le tableau de bord), réservation annulée dont la créance n'a pas pu être ramenée à 0 € | Roadmap `docs/chantiers/CHANTIER-1966-locations-parcours-exception.md`, lots A, B, D, E, F — livré |
| `pare-feu-applicatif.html` | Pare-feu applicatif : freiner les robots sans gêner les visiteurs (#2108) | Pages publiques « Vérification rapide » (en cours, terminée) et « Accès momentanément suspendu » — visiteur ; `/config/maintenance` › Pare-feu — superadmin : le mode, les sept derniers jours, les adresses freinées, « Second avis », « Jamais freinées » ; la ligne « Pare-feu » de Santé de l'hébergement | Lots 1 à 4 — livré |
| `reponses-manuelles-redirections.html` | Réponses manuelles, OGM imposée et redirections d'URL (#2201) | Actualités › Réponses — superadmin : fenêtre « Ajouter une réponse » (formulaire public, identifié ou gratuit ; OGM libre avec paiements trouvés, libre sans paiement, déjà attribuée, invalide) ; Configuration › Redirections d'URL — superadmin : liste (active, inactive, conflit) et fenêtre de règle (valide, chemin réservé, chevauchement, autre domaine) | Roadmap `docs/chantiers/CHANTIER-reponses-manuelles-ogm-redirections.md`, lots B et C — livré |
| `connexion-renforcee.html` | Connexion renforcée : mot de passe + application d'authentification (#2261) | Mon compte › Sécurité (normale, choisie, exigée par le rôle) ; la connexion avec le code dans la même carte ; l'e-mail « lien refusé » ; l'assistant « Protégez votre compte » (clé, mot de passe, application, code) ; la proposition de clé numérique ; Membres › Sécurité de la connexion — staff d'U ; la carte Connexion de la fiche du membre | Roadmap `docs/chantiers/CHANTIER-connexion-renforcee.md`, lots A à E — livré |
| `comptes-connexion.html` | Espace Comptes, sessions et ergonomie de la connexion renforcée (#2284) | Connexion (écran distinct du code, clé non aboutie) ; assistant « Protégez votre compte » (mot de passe, application, code, clé facultative) ; Mon compte › Sécurité (Vos sessions, Activité de sécurité, Déconnecter partout) et › Notifications (e-mails groupés) ; Comptes › Rechercher ; fiche du compte ; Comptes › Sécurité de la connexion avec Utilisation de la connexion ; fiche du membre ; Points d'attention | Roadmap `docs/chantiers/CHANTIER-comptes-connexion.md`, lots A1 à I |

## Le cas du trombinoscope imprimable

Sa maquette ne dessine pas un écran mais **un document** : une feuille A4
à l'échelle, marges comprises. Elle fait foi pour la structure des pages,
les libellés et le comportement de densité — et pour rien d'autre, la
règle ci-dessus valant ici doublement : le rendu réel passe par dompdf,
qui ne connaît ni flexbox ni grid, et la composition livrée est en
tableaux (`ARCHITECTURE.md` §8.92). Ses classes Tailwind montrent le
résultat, jamais la technique.

## Deux points de lecture sur le courrier entrant

**La v2 de la configuration remplace la v1.** `maquette-courrier-entrant.jsx`
contient encore un écran `MailboxConfig` de première génération (une case à
cocher plus trois boutons radio). Il est périmé : `maquette-config-courrier-v2.jsx`
le remplace par deux questions distinctes — l'usage de la boîte d'abord,
puis, pour une boîte partagée seulement, un interrupteur « analyse » et un
choix segmenté « qui peut lire ». C'est la v2 qui fait foi.

**Le rôle `rental` de la maquette est le composant de tri d'IT-07**, pas un
second écran : même liste, filtrée au périmètre de l'utilisateur, sans
filtres de boîte ni bascule de courrier automatique.

## Les deux maquettes du stockage se lisent ensemble

`maquette-stockage.jsx` fait foi pour l'écran où l'on **déclare** un
emplacement ; `maquette-galerie-config.jsx` pour l'écran où un
consommateur en **choisit** un. C'est le partage du chantier : les
emplacements sont déclarés au centre, chacun choisit chez soi.

Deux points que ces maquettes portent et qui ne sont pas de la mise en
page :

- **Les capacités techniques n'apparaissent jamais telles quelles.**
  Personne ne choisit un stockage sur « lecture par plage d'octets ».
  L'écran montre des conséquences — Photos, Vidéos, Sauvegardes, Place
  restante — produites à partir des capacités déclarées par les backends.
- **L'espace se mesure par volume, pas par emplacement.** Deux dossiers
  sur le même disque partagent la même place libre ; les afficher
  séparément laisserait croire qu'on en a deux fois plus.
