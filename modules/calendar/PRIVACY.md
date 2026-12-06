# Calendrier — protection des données

Le détail du traitement des données personnelles par le module `calendar`, pour qui veut aller plus loin que la notice publiée par chaque site. Ce document décrit le logiciel : ce qu'une unité en active, et avec quels prestataires, c'est sa notice qui le dit.

Les faits structurés — finalité, données, base légale, durée — sont déclarés dans `modules/calendar/src/Privacy/CalendarProcessingDeclarations.php` : c'est là que la notice les lit. Ce fichier garde le récit, le pourquoi et le comment.

Le texte ci-dessous vient de l'ancienne page « Protection des données » par défaut (`core/View/rgpd_default.html`), déplacé tel quel à l'IT-05 du chantier RGPD (#1672) ; seuls les passages qui contredisaient une décision du chantier ont été corrigés.

## Ce que le module traite

**Finalité** : Permettre aux membres de synchroniser les événements de l'unité avec leur calendrier personnel (Google Calendar, Outlook, etc.) via le protocole standard iCalendar (RFC 5545).

**Données traitées** :

- Jeton ICS personnel (UUID cryptographique unique, stocké en clair dans la base de données, permet l'accès sans authentification)
- Adresse email du membre (relue depuis la fiche membre chiffrée pour l'envoi de rappels, jamais dupliquée ni stockée en clair dans les tables du module)
- Événements créés par les chefs (titre, description, date, lieu) — visibles par tous les membres ayant un jeton

**Base légale** : Intérêt légitime (faciliter la participation aux activités).

**Risque** : Le jeton ICS donne accès aux événements sans authentification. En cas de divulgation involontaire du lien iCal, il doit être régénéré via les préférences du compte.

## Durées de conservation

- **Jetons ICS (calendrier)** : Valides tant que le compte utilisateur existe. Peuvent être régénérés manuellement à tout moment.
