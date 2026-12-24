# Migration de données — protection des données

Le détail du traitement des données personnelles par le module `data_migration`, pour qui veut aller plus loin que la notice publiée par chaque site. Ce document décrit le logiciel : ce qu'une unité en active, et avec quels prestataires, c'est sa notice qui le dit.

## Ce que le module traite

**Finalité** : Reprendre une seule fois, lors de l'adoption du site, des données que l'unité tenait sur son ancien site (courriels envoyés, actualités, photos des membres, adresses e-mail secondaires des membres, galeries, endroits de camp, demandes d'inscription, événements de calendrier, catégories et commentaires des mouvements bancaires). Chaque import ne fonctionne que si le module qui accueille ces données est actif.

**Données traitées** : Le fichier déposé par l'administrateur du site — une archive préparée sur l'ancien site — peut contenir des données personnelles des membres et de leurs familles, selon l'import. Il n'est lu que le temps de l'analyse et de l'import ; ce qui est importé rejoint ensuite le module concerné et suit **ses** règles (droits d'accès, chiffrement au repos, durées de conservation) exactement comme s'il avait été saisi sur ce site.

**Le fichier déposé est effacé automatiquement** au plus tard **24 heures** après la fin de l'import, son abandon ou son dernier mouvement s'il a été interrompu, **y compris si le module a été désactivé entre-temps**. Il n'est jamais extrait sur le disque ni inclus dans une sauvegarde, et l'administrateur du site peut l'effacer à tout moment avec « Abandonner et effacer le fichier ». Les seules copies faites pendant l'import — une pièce jointe ou une image, le temps de l'enregistrer — sont placées au même endroit que le fichier, effacées dès l'élément enregistré, et à défaut selon la même règle.

**Ce que le site garde de l'import** : pour chaque élément importé, la référence qu'il portait sur l'ancien site et l'objet qu'il est devenu ici, ce qui permet de relancer un import sans créer de doublon ; et, pour chaque import, des compteurs et les motifs pour lesquels des éléments ont été ignorés, accompagnés de la référence de l'ancien site — **jamais le nom d'une personne**. Le journal ne contient que des compteurs et des identifiants numériques.

**Aucun envoi** : un import n'envoie aucun courriel ni aucune notification, et ne crée ni compte ni membre à partir d'une référence inconnue.

**Copie d'un calendrier en ligne** : pour l'import « Calendrier (fichier ICS) », le site télécharge **une seule fois** le fichier de l'agenda dont l'administrateur du site indique l'adresse. La requête part vers le serveur de cet agenda et n'y envoie **aucune donnée de l'unité**, seulement la demande du fichier. L'adresse elle-même n'est pas conservée — elle peut donner accès à un agenda privé — mais seulement une empreinte qui permet de reconnaître un nouvel import de la même adresse. Les événements copiés (titre, dates, lieu, description) rejoignent le calendrier choisi et en suivent les règles ; le fichier téléchargé suit la règle d'effacement ci-dessous.

**Galeries photo** : pour chaque album importé, le site consulte une fois la page de l'album sur le site qui l'héberge, pour en reprendre le titre, la description et l'image d'aperçu publics (Open Graph) — exactement comme pour un album externe ajouté à la main (voir le module Galerie). Seule l'adresse de l'album est transmise à ce site ; aucune donnée de membre ne l'accompagne.

**Catégories et commentaires des mouvements** : l'import du même nom lit le classeur Excel que la page Finances de l'ancien site exporte. Il contient les mouvements bancaires de l'unité, avec le nom et l'IBAN des personnes qui ont payé ou été payées, et des commentaires qui peuvent nommer un enfant. Le classeur est converti, à son dépôt, en un fichier de travail qui suit la règle d'effacement ci-dessous ; le classeur lui-même n'est pas gardé. L'import ne crée aucun mouvement : il remplace la catégorie et le commentaire de mouvements déjà importés des extraits bancaires, et le commentaire est **chiffré** comme tout commentaire saisi sur la page des mouvements. Ni le journal ni le bilan ne citent un nom, un commentaire ou un montant rattaché à une personne : le bilan désigne une ligne par son numéro, sa date et son montant.

**Base légale** : Intérêt légitime (assurer la continuité des données de l'unité lors du changement de site).

## Durées de conservation

- **Fichiers déposés pour la migration de données** : Effacés automatiquement au plus tard **24 heures** après la fin de l'import, son abandon ou son dernier mouvement, même si le module a été désactivé entre-temps (voir la sous-section « Module Migration de données » en section 2.4). La correspondance entre les références de l'ancien site et les éléments importés est conservée tant que le site existe, sans donnée personnelle.

**Adresses e-mail secondaires** : l'import « Adresses e-mail secondaires » ajoute à la fiche d'un membre des adresses que l'ancien site lui connaissait. Chacune est **confirmée aussitôt, sans courriel**, et permet dès lors de se connecter au nom du membre et de recevoir ses messages : l'import fait confiance à l'ancien site, et seul l'administrateur du site en décide. L'adresse rejoint la fiche comme une adresse ajoutée à la main (chiffrée, avec les mêmes durées de conservation, que le membre peut retirer). Pour reconnaître une adresse déjà importée, le site ne garde de l'adresse que **son empreinte à clé** (celle que le site utilise déjà pour retrouver une adresse sans la lire, jointe à l'identifiant Desk), jamais l'adresse elle-même ni une empreinte que n'importe qui pourrait recalculer ; ni le journal ni le bilan ne la citent.
