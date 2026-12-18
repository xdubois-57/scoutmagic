# Intelligence artificielle — protection des données

Le détail du traitement des données personnelles par le module `llm_connector`, pour qui veut aller plus loin que la notice publiée par chaque site. Ce document décrit le logiciel : ce qu'une unité en active, et avec quels prestataires, c'est sa notice qui le dit.

Les faits structurés — finalité, données, base légale, durée — sont déclarés dans `modules/llm_connector/src/Privacy/LlmConnectorProcessingDeclarations.php` : c'est là que la notice les lit. Ce fichier garde le récit, le pourquoi et le comment.

## Ce que le module traite

**Finalité** : Automatiser des tâches administratives répétitives (texte écrit par un membre ou une famille, courrier reçu et ses pièces jointes, justificatifs et mouvements bancaires, contenu du site) et répondre aux questions posées à l'assistant d'aide (section 2.7), via des modèles d'intelligence artificielle hébergés par des fournisseurs tiers.

**Fournisseurs IA supportés** :

- **Anthropic** (Claude) — API : `https://api.anthropic.com`  
  Serveurs : États-Unis (transfert hors UE, encadré par clauses contractuelles types art. 46 RGPD)  
  Politique de confidentialité : [Anthropic Privacy Policy](https://www.anthropic.com/privacy)  
  Modèles : Claude 3.5 Sonnet, Claude 3 Opus, Claude 3 Haiku, Claude 3.5 Haiku
- **Mistral AI** — API : `https://api.mistral.ai`  
  Serveurs : France (UE)  
  Politique de confidentialité : [Mistral AI Privacy Policy](https://mistral.ai/terms/#privacy-policy)  
  Modèles : Mistral Large, Mistral Small, Pixtral, Ministral
- **Scaleway** — API : `https://api.scaleway.ai`  
  Serveurs : France et Pays-Bas (UE)  
  Politique de confidentialité : [Scaleway Privacy Policy](https://www.scaleway.com/en/privacy-policy/)  
  Modèles : Llama, Qwen, divers modèles open source

**Données traitées** :

- Clé API du fournisseur (chiffrée au repos avec AES-256-GCM)
- Extraits de texte ou images envoyés pour traitement (factures, documents administratifs, selon l'utilisation)
- Réponses des modèles IA (texte généré, données extraites)
- Compteurs d'appels par jour et par catégorie de modèle (des nombres uniquement : aucune personne, aucun texte, aucun nom de fichier), conservés 62 jours pour plafonner la dépense (plafond journalier)

**Transfert vers les fournisseurs IA** : Les données envoyées dépendent de l'utilisation : le registre `Core\Llm\LlmCallers` liste chaque appelant avec ce qu'il envoie et sa limite (SECURITY.md § 18), et le `PRIVACY.md` du module concerné en donne le détail quand il en a un (ce n'est pas encore le cas de tous : voir SECURITY.md § 18). Les fournisseurs ne conservent pas les données au-delà du traitement (selon leurs politiques respectives). Pour Anthropic (USA), le transfert est encadré par les Standard Contractual Clauses (SCC) de la Commission européenne.

**Vérification technique des modèles Scaleway** : lors du test de connexion et du rafraîchissement des modèles, le site peut envoyer une petite image générée contenant un code aléatoire pour vérifier la lecture d’images. La première vérification après une mise à jour et les reprises espacées après échec sont automatiques. Ces sondes ne contiennent aucune donnée de l’unité. Seuls leurs résultats techniques sont conservés, jusqu’à la suppression du fournisseur.

**Base légale** : Intérêt légitime (efficacité administrative, réduction de la charge de travail des bénévoles).

## Prestataires et services extérieurs

**Fournisseurs d'intelligence artificielle** (module llm_connector) :

- **Anthropic** (si sélectionné) — [www.anthropic.com](https://www.anthropic.com)  
  Serveurs : États-Unis  
  Transfert hors UE encadré par les Standard Contractual Clauses (SCC) de la Commission européenne (art. 46 RGPD)  
  Politique de confidentialité : [Anthropic Privacy Policy](https://www.anthropic.com/privacy)
- **Mistral AI** (si sélectionné) — [mistral.ai](https://mistral.ai)  
  Serveurs : France (UE)  
  Politique de confidentialité : [Mistral AI Privacy Policy](https://mistral.ai/terms/#privacy-policy)
- **Scaleway** (si sélectionné) — [www.scaleway.com](https://www.scaleway.com)  
  Serveurs : France et Pays-Bas (UE)  
  Politique de confidentialité : [Scaleway Privacy Policy](https://www.scaleway.com/en/privacy-policy/)

## Transferts hors de l'Union européenne

- **Utilisation d'Anthropic (IA)** : Si le module llm_connector est activé et qu'Anthropic est sélectionné comme fournisseur, les extraits de texte ou d'images soumis pour traitement sont envoyés aux États-Unis. Ce transfert est encadré par les **Standard Contractual Clauses** (clauses contractuelles types approuvées par la Commission européenne, conformément à l'article 46.2.c du RGPD). Anthropic s'engage à respecter les principes de protection des données de l'UE.
