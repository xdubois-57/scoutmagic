# Téléphone d'urgence — protection des données

Le détail du traitement des données personnelles par le module `sos_staff`, pour qui veut aller plus loin que la notice publiée par chaque site. Ce document décrit le logiciel : ce qu'une unité en active, et avec quels prestataires, c'est sa notice qui le dit.

Les faits structurés — finalité, données, base légale, durée — sont déclarés dans `modules/sos_staff/src/Privacy/SosStaffProcessingDeclarations.php` : c'est là que la notice les lit. Ce fichier garde le récit, le pourquoi et le comment.

Le texte ci-dessous vient de l'ancienne page « Protection des données » par défaut (`core/View/rgpd_default.html`), déplacé tel quel à l'IT-05 du chantier RGPD (#1672) ; seuls les passages qui contredisaient une décision du chantier ont été corrigés.

## Ce que le module traite

**Finalité** : Organiser les permanences téléphoniques des chefs et transférer automatiquement les appels entrants vers le chef de garde via un fournisseur de téléphonie sur IP.

**Fournisseurs de téléphonie supportés** : Actuellement, seul **OVH Télécom** (France, UE) est implémenté. D'autres fournisseurs (Twilio) sont prévus mais non disponibles.

**Données traitées** :

- Planning des gardes (chef assigné par jour, disponibilité)
- Numéro de téléphone de repli (chiffré au repos, utilisé si aucun chef n'est de garde)
- Identifiants API du fournisseur de téléphonie (clé d'application, secret, consumer key — chiffrés au repos avec AES-256-GCM)
- Numéro GSM du membre de garde (relu depuis la fiche membre chiffrée au moment du transfert d'appel, jamais copié dans les tables du module)
- Journal des transferts (date, chef de garde, succès/échec)

**Transfert vers OVH Télécom** : Les identifiants API sont envoyés à l'API OVH (`https://eu.api.ovh.com`) pour configurer le renvoi d'appel. OVH traite les numéros de téléphone pour le routage. Politique de confidentialité : [OVH Cloud Privacy Policy](https://www.ovhcloud.com/fr/terms-and-conditions/privacy-policy/).

**Base légale** : Intérêt légitime (organisation interne, joignabilité d'urgence).

## Durées de conservation

- **Planning des gardes SOS** : une garde (le membre de garde et sa date) est **effacée automatiquement** un an après sa date, avec les changements de numéro qui y étaient planifiés. L'effacement est appliqué chaque jour par une tâche planifiée, que quelqu'un modifie ou non le planning.

## Prestataires et services extérieurs

**Fournisseur de téléphonie sur IP** (module sos_staff) :

- **OVH Télécom** (si module SOS activé et OVH sélectionné) — [www.ovhtelecom.fr](https://www.ovhtelecom.fr)  
  Serveurs : France (UE)  
  Politique de confidentialité : [OVH Cloud Privacy Policy](https://www.ovhcloud.com/fr/terms-and-conditions/privacy-policy/)
