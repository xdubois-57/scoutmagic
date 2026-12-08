# Rétrospectives — protection des données

Le détail du traitement des données personnelles par le module `retro`, pour qui veut aller plus loin que la notice publiée par chaque site. Ce document décrit le logiciel : ce qu'une unité en active, et avec quels prestataires, c'est sa notice qui le dit.

Les faits structurés — finalité, données, base légale, durée — sont déclarés dans `modules/retro/src/Privacy/RetroProcessingDeclarations.php` : c'est là que la notice les lit. Ce fichier garde le récit, le pourquoi et le comment.

## Ce que le module traite

**Finalité** : Permettre aux chefs de créer des tableaux de rétrospective anonymes après un événement d'unité (trois colonnes de commentaires libres — ce qui a bien marché, à améliorer, suggestions — et un vote), accessibles via un lien ou un QR code.

**Données traitées** :

- Métadonnées du tableau (titre, date, réglages) créées par un chef identifié — cette création, sa modification et sa clôture sont journalisées comme une action de gestion de l'unité (identifiant du compte, pas l'email, voir section 2.5), au même titre que toute autre action de gestion
- Commentaires et votes déposés par les participants : **aucune information n'associe un commentaire ou un vote à une personne** — ni compte, ni session, ni adresse IP n'est jamais stockée avec ces contenus, y compris pour les chefs et les administrateurs du site, et ces actions ne sont jamais journalisées. Le texte d'un commentaire, qui peut nommer quelqu'un, est **chiffré au repos**, comme la synthèse IA d'un tableau clôturé qui en est tirée. Sur un site mis à jour depuis une version antérieure, les commentaires et synthèses déjà enregistrés restent en clair jusqu'à leur première lecture, qui les chiffre et efface leur version en clair — l'ouverture de la liste des rétrospectives pour les synthèses, l'ouverture d'un tableau pour les commentaires ; si ce chiffrement échoue, ils restent en clair et le site le retente à la lecture suivante
- Anti-doublon des votes : selon le réglage choisi par le chef pour un tableau donné, soit un identifiant anonyme (cookie fonctionnel) soit la connexion au compte est utilisé, mais uniquement via un code à sens unique (empreinte cryptographique) prouvant qu'un vote a déjà été déposé sur un commentaire précis, sans jamais permettre de retrouver qui a voté — ce code est stocké dans une table dédiée, distincte du journal d'audit
- Anti-abus (fréquence de publication) : un code à sens unique similaire, à très courte durée de vie (quelques heures), purgé automatiquement
- Notification de clôture (optionnelle, activée par défaut) : une adresse email est enregistrée avec le tableau — préremplie avec celle du chef qui crée le tableau, modifiable à tout moment — pour recevoir par email, à la clôture, les mots visibles (hors mots masqués) et la synthèse IA si elle a été générée. Cette adresse est **chiffrée au repos** ; une empreinte à sens unique permet seulement de retrouver les tableaux qui préviennent une adresse donnée, pour répondre à une demande d'accès ou d'effacement

**Modération et synthèse par IA (optionnelles)** : si le module *Connecteur Intelligence Artificielle* est actif, le texte d'un commentaire peut être analysé avant publication pour détecter une attaque personnelle ou un propos irrespectueux, avec une reformulation plus respectueuse proposée par l'IA en cas de signalement. Le niveau de vérification est configurable par l'unité (désactivée, avertissement — le participant choisit de publier son texte tel quel ou d'accepter la suggestion — ou obligatoire — le participant doit reformuler ou accepter la suggestion avant de pouvoir publier) ; son propre texte reste toujours modifiable, jamais rejeté silencieusement. Un participant peut aussi demander à raccourcir son propre texte avant de l'envoyer. À la clôture d'un tableau, une courte synthèse thématique des commentaires visibles peut être générée automatiquement. Ces appels ne transmettent que le texte du commentaire lui-même, jamais d'identité — voir la section « Module Connecteur Intelligence Artificielle » pour le fournisseur et les transferts concernés.

**Masquage d'un commentaire** : un chef peut masquer un commentaire jugé injurieux ou irrespectueux (action réversible), sans jamais découvrir qui l'a écrit.

**Base légale** : Intérêt légitime (amélioration continue des activités de l'unité).
