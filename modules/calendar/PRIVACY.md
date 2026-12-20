# Calendrier — protection des données

Le détail du traitement des données personnelles par le module `calendar`, pour qui veut aller plus loin que la notice publiée par chaque site. Ce document décrit le logiciel : ce qu'une unité en active, et avec quels prestataires, c'est sa notice qui le dit.

Les faits structurés — finalité, données, base légale, durée — sont déclarés dans `modules/calendar/src/Privacy/CalendarProcessingDeclarations.php` : c'est là que la notice les lit. Ce fichier garde le récit, le pourquoi et le comment.

## Ce que le module traite

**Finalité** : Permettre aux membres de synchroniser les événements de l'unité avec leur calendrier personnel (Google Calendar, Outlook, etc.) via le protocole standard iCalendar (RFC 5545).

**Données traitées** :

- Jeton ICS personnel (valeur aléatoire unique, chiffrée dans la base de données avec un index aveugle pour la retrouver, permet l'accès sans authentification)
- Dates de la première et de la dernière consultation observées de ce lien (#1867) : deux consultations à au moins 6 heures d'intervalle font présumer qu'un agenda y est abonné, et la carte « Bien démarrer » de l'accueil cesse alors de proposer l'abonnement. Rien d'autre n'est retenu d'une consultation — ni adresse IP, ni application, ni appareil, ni historique — et rien n'est inscrit au journal. Ce n'est qu'une présomption : deux téléchargements faits à la main donnent le même signal, et une absence de consultation ne dit pas qu'un agenda s'est désabonné.
- Adresse email du membre (relue depuis la fiche membre chiffrée pour l'envoi de rappels, jamais dupliquée ni stockée en clair dans les tables du module)
- Événements créés par les chefs (titre, description, date, lieu et, éventuellement, un point sur la carte pour ce lieu, #1894) — visibles par tous les membres ayant un jeton. Le point part dans les flux ICS avec le lieu ; le fond de carte et le géocodage du lieu, communs avec les modules Camps et Covoiturage, sont décrits dans [`modules/camps/PRIVACY.md`](../camps/PRIVACY.md)

**Base légale** : Intérêt légitime (faciliter la participation aux activités).

**Risque** : Le jeton ICS donne accès aux événements sans authentification. En cas de divulgation involontaire du lien iCal, il doit être régénéré via les préférences du compte.

## Durées de conservation

- **Jetons ICS (calendrier)** : Valides tant que le compte utilisateur existe. Peuvent être régénérés manuellement à tout moment.
- **Dates de consultation du lien** : effacées quand le lien est régénéré (elles décrivent un lien, pas le compte) et supprimées avec le compte. La copie des données les contient, jamais le lien lui-même.
