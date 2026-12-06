# Cotisations — protection des données

Le détail du traitement des données personnelles par le module `fees`, pour qui veut aller plus loin que la notice publiée par chaque site. Ce document décrit le logiciel : ce qu'une unité en active, et avec quels prestataires, c'est sa notice qui le dit.

Les faits structurés — finalité, données, base légale, durée — sont déclarés dans `modules/fees/src/Privacy/FeesProcessingDeclarations.php` : c'est là que la notice les lit. Ce fichier garde le récit, le pourquoi et le comment.

Le texte ci-dessous vient de l'ancienne page « Protection des données » par défaut (`core/View/rgpd_default.html`), déplacé tel quel à l'IT-05 du chantier RGPD (#1672) ; seuls les passages qui contredisaient une décision du chantier ont été corrigés.

## Ce que le module traite

**Finalité** : Vérifier que les cotisations facturées par la fédération correspondent à ce que l'unité a encodé dans Desk. Le module lit ; il n'écrit jamais dans Desk et ne demande jamais de paiement à une famille.

**Données traitées** : le module lit les photographies d’effectifs prises par le cœur du site et décrites en section 2.2. Les noms et les dates de naissance restent dans les fiches annuelles des membres et ne sont pas recopiés dans ces photographies. Leur durée de conservation suit celle des imports Desk (section 3.1).

**Foyers mis de côté** : un chef d'unité peut écarter une adresse de la vérification — garde alternée, colocation, deux familles au même numéro — en écrivant pourquoi. Ce motif est du texte libre pouvant décrire une situation familiale : il est **chiffré au repos**, n'apparaît jamais dans le journal d'audit, et n'est visible que sur cet écran. L'adresse elle-même n'est jamais enregistrée ici en clair, seulement son index de recherche chiffré.

**Factures de la fédération** : les factures reçues peuvent être importées pour être vérifiées. Le site en enregistre l'en-tête (numéro, date, total, communication structurée) et les lignes tarifaires. Les personnes que chaque ligne facture nommément sont rapprochées des fiches annuelles au moment de l'import, et **seul l'identifiant interne du membre reconnu est conservé** : ni nom, ni prénom, ni date de naissance ne sont recopiés depuis la facture, et une personne que le site n'a pas reconnue devient une ligne anonyme qui préserve le compte sans conserver son identité. Ces données sont conservées aussi longtemps que l'année scoute concernée.

**PDF conservé (facultatif)** : si le module *Finances* est actif, le chef d'unité peut demander que le PDF de la facture soit rattaché à un compte de l'unité comme justificatif de dépense ordinaire. Ce document **contient, lui, les noms et les dates de naissance** imprimés par la fédération : il est alors chiffré au repos comme tout justificatif du module Finances, visible uniquement des personnes autorisées sur ce compte, et soumis à la durée de conservation du module Finances (purge de l'exercice comptable le plus ancien dépassant la durée configurée). Si la case n'est pas cochée, ou si le module Finances n'est pas actif, **aucun PDF n'est conservé** et la vérification fonctionne à l'identique.

**Recherche des montants de cotisation (facultatif, IA)** : le barème du module comporte cinq montants et les deux bornes annuelles de la période Invités, saisis à la main : les montants chiffrent les écarts en euros et contrôlent les prix des cotisations pour l'année scoute confirmée ; les dates déterminent le tarif Invités et le décompte retenu pour Couple/Familial. Si le module *Intelligence artificielle* est actif et configuré, un chef d'unité peut demander au site de les chercher. Le serveur consulte alors, en lecture seule, **une page publique du site de la fédération** dont l'adresse est un réglage du site — c'est une requête sortante vers un tiers, **sans aucune donnée personnelle et sans aucune donnée de l'unité** : rien n'est envoyé, seule la page est demandée. Le texte de cette page est ensuite transmis au fournisseur d'IA configuré pour en extraire cinq montants, deux dates et l’année scoute demandée. **Aucune donnée de membre, de foyer ou de facture n'est transmise à l'occasion de cette recherche**, et le résultat n'est jamais enregistré automatiquement : les montants sont pré-remplis à l'écran et un chef d'unité doit les valider lui-même. Sans connecteur IA actif, cette fonction n'est pas proposée et aucune requête n'est faite.

**Base légale** : Intérêt légitime (contrôle des sommes facturées à l'unité par sa fédération).
