# Photos et vidéos — protection des données

Le détail du traitement des données personnelles par le module `gallery`, pour qui veut aller plus loin que la notice publiée par chaque site. Ce document décrit le logiciel : ce qu'une unité en active, et avec quels prestataires, c'est sa notice qui le dit.

Les faits structurés — finalité, données, base légale, durée — sont déclarés dans `modules/gallery/src/Privacy/GalleryProcessingDeclarations.php` : c'est là que la notice les lit. Ce fichier garde le récit, le pourquoi et le comment.

## Ce que le module traite

**Finalité** : Permettre le partage de photos et vidéos des activités de l'unité entre les membres identifiés (animés, chefs), organisées en albums associés à une date, un titre et éventuellement une section.

**Données traitées** :

- Photos et vidéos des activités de l'unité (le droit à l'image s'applique, voir section 2.3 pour le consentement et les modalités de retrait)
- Métadonnées des albums : titre, sous-titre, date, section associée (aucune donnée personnelle). Fait exception le titre d'un album créé à la demande d'un autre module (par exemple l'album d'un séjour de camp, dont le titre reprend le nom d'un lieu qui peut être celui d'une famille) : il est **chiffré au repos** ; les albums créés avant cette règle gardent leur titre en clair
- Pour les albums externes (lien vers un site tiers) : titre, description et image de couverture récupérés automatiquement depuis les métadonnées publiques (Open Graph) du lien fourni par le chef
- Téléchargement d'un album entier (archive ZIP) : le compte et l'heure du téléchargement, conservés au plus un jour pour limiter chaque compte à dix albums entiers par heure, et une ligne au journal d'audit qui ne contient que l'identifiant de l'album et du compte

**Stockage des fichiers** : l'administrateur peut configurer plusieurs emplacements de stockage à la fois (le serveur de l'hébergeur pour le stockage local, et/ou un ou plusieurs stockages externes : fournisseur de stockage objet compatible S3, partage WebDAV, dossier Google Drive) — chaque album est associé, dès sa création, à l'un de ces emplacements, qui ne change jamais ensuite pour cet album, même si l'emplacement proposé par défaut pour les nouveaux albums change par la suite (voir section 4.2 pour le ou les sous-traitants de stockage effectivement configurés). Un emplacement local n'introduit aucun sous-traitant supplémentaire. Les fichiers ne sont pas chiffrés au repos : une photo où l'on reconnaît quelqu'un est une donnée personnelle, mais elle est conservée en clair sur l'emplacement de stockage de son album, et recopiée telle quelle, en clair elle aussi, sur la copie de secours de cet emplacement quand l'administrateur en a désigné une. Les archives de sauvegarde ne reprennent le contenu d'aucun emplacement de stockage ; seule une sauvegarde « Complète (avec galerie) » faite par une version antérieure du site contient encore les photos des albums stockés sur le serveur. Sur le site, leur accès est restreint aux utilisateurs identifiés (rôle minimum requis) ; quiconque accède directement aux fichiers de l'emplacement de stockage, de sa copie de secours ou d'une telle sauvegarde peut néanmoins les voir.

**Suppression** : la suppression d'un album entraîne la suppression immédiate et définitive de l'ensemble des photos et vidéos qu'il contient, quel que soit le support de stockage utilisé.

**Base légale** : Intérêt légitime (partage de souvenirs entre membres de l'unité) et consentement explicite pour la prise et le partage de photos (voir section 2.3).

## Prestataires et services extérieurs

**Fournisseurs de stockage externe** (module gallery, uniquement si au moins un emplacement de stockage externe est configuré — stockage objet compatible S3, partage WebDAV ou dossier Google Drive, et plusieurs peuvent l'être simultanément ; pour un emplacement en stockage local, les fichiers restent sur le serveur de l'hébergeur, déjà couvert en 4.1) :

- **Hetzner Object Storage** (si sélectionné) — [www.hetzner.com](https://www.hetzner.com)  
  Serveurs : Allemagne et Finlande (UE)  
  Politique de confidentialité : [Hetzner Privacy Policy](https://www.hetzner.com/legal/privacy-policy/)
- **Cloudflare R2** (si sélectionné) — [www.cloudflare.com](https://www.cloudflare.com)  
  Serveurs : réseau mondial ; localisation des données selon la région choisie lors de la configuration du bucket (transfert hors UE encadré par les Standard Contractual Clauses si une région non-UE est sélectionnée, art. 46 RGPD)  
  Politique de confidentialité : [Cloudflare Privacy Policy](https://www.cloudflare.com/privacypolicy/)
- **Scaleway Object Storage** (si sélectionné) — [www.scaleway.com](https://www.scaleway.com)  
  Serveurs : France et Pays-Bas (UE)  
  Politique de confidentialité : [Scaleway Privacy Policy](https://www.scaleway.com/en/privacy-policy/)
- **OVHcloud Object Storage** (si sélectionné) — [www.ovhcloud.com](https://www.ovhcloud.com)  
  Serveurs : France, Allemagne, Pologne (UE)  
  Politique de confidentialité : [OVH Cloud Privacy Policy](https://www.ovhcloud.com/fr/terms-and-conditions/privacy-policy/)
- **Partage WebDAV** (si sélectionné) — l'hébergeur du partage indiqué par l'administrateur (Nextcloud, kDrive, Koofr, Hetzner Storage Box ou tout autre service parlant ce protocole)  
  Serveurs : selon l'hébergeur choisi ; la page « Stockage » de la configuration nomme l'hébergeur réellement utilisé  
  Politique de confidentialité : celle de cet hébergeur
- **Google Drive** (si sélectionné) — Google Ireland Limited, [www.google.com](https://www.google.com)  
  Serveurs : réseau mondial de Google ; des transferts hors Union européenne sont possibles, encadrés par les Standard Contractual Clauses (art. 46 RGPD)  
  Politique de confidentialité : [Google Privacy Policy](https://policies.google.com/privacy)

## Transferts hors de l'Union européenne

- **Stockage galerie sur Cloudflare R2 avec une région hors UE** (si applicable) : Si le module galerie est actif et qu'au moins un emplacement de stockage configuré utilise Cloudflare R2 avec une région hors UE sélectionnée lors de la configuration du bucket, les photos et vidéos des albums utilisant cet emplacement sont transférées hors UE. Ce transfert est encadré par les Standard Contractual Clauses de la Commission européenne (art. 46.2.c RGPD).
