# Encadrement — protection des données

Le détail du traitement des données personnelles par le module `leadership`, pour qui veut aller plus loin que la notice publiée par chaque site. Ce document décrit le logiciel : ce qu'une unité en active, et avec quels prestataires, c'est sa notice qui le dit.

Le texte ci-dessous vient de l'ancienne page « Protection des données » par défaut (`core/View/rgpd_default.html`), déplacé tel quel à l'IT-05 du chantier RGPD (#1672) ; seuls les passages qui contredisaient une décision du chantier ont été corrigés.

## Ce que le module traite

**Finalité** : Aider l'équipe d'unité à savoir qui contacter au sujet de sa formation d'animateur, des échéances légales liées à l'âge, et des inscriptions d'intendants. Ce module ne collecte rien : il relit les données déjà importées de Desk et les présente sous forme de listes.

**Données traitées** : uniquement des données déjà présentes dans le site et importées de Desk — nom et prénom, totem, date de naissance, niveau de formation, fonction, section, date de début de fonction. Le module **ne stocke aucune donnée personnelle** : sa seule table enregistre la correspondance entre une formulation de niveau de formation utilisée par Desk (par exemple « Animateur breveté ») et l'étape normalisée correspondante — une information sur un mot, jamais sur une personne. Tout le reste est recalculé à chaque affichage.

**Ce que ce module ne contient jamais** : aucune information relative au Code Qualité des Adultes (CQA) ni à un extrait de casier judiciaire — ni le document, ni une date, ni un statut, ni un motif, sous aucune forme et dans aucune table. Le site n'affiche donc jamais qu'un tel document serait en ordre, manquant, valide ou expiré : il se limite à répercuter le fait que Desk signale, ou non, une fonction comme « candidat » au moment de l'import, et à rappeler la date à laquelle un animateur atteindra 20 ans. La vérification elle-même se fait dans Desk, jamais ici.

**Note d'unité** : une note libre unique, rédigée par l'équipe d'unité et visible d'elle seule, est enregistrée avec les autres contenus éditables du site et **n'est pas chiffrée au repos**. La page qui permet de la rédiger le rappelle explicitement et invite à n'y consigner aucune information sensible.

**Visibilité** : les quatre pages du module sont réservées aux chefs d'unité. Chaque membre voit en revanche, sur sa propre page personnelle et sur elle seule, son propre parcours de formation — un chef consultant la page de quelqu'un d'autre ne le voit pas.

**Base légale** : Intérêt légitime (organisation de l'encadrement de l'unité et respect des obligations de formation de la fédération).
