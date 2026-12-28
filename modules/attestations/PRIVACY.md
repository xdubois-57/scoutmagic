# Attestations — protection des données

Le détail du traitement des données personnelles par le module `attestations`, pour qui veut aller plus loin que la notice publiée par chaque site. Ce document décrit le logiciel : ce qu'une unité en active, et avec quels prestataires, c'est sa notice qui le dit.

Les faits structurés — finalité, données, base légale, durée — sont déclarés dans `modules/attestations/src/Privacy/AttestationsProcessingDeclarations.php` : c'est là que la notice les lit. Ce fichier garde le récit, le pourquoi et le comment.

## Ce que le module traite

**Finalité** : Découper le PDF unique d'attestations nominatives envoyé par la fédération (attestation fiscale, attestation de présence après un camp) en un document par membre, le déposer sur la page du membre concerné et l'envoyer à sa famille.

**Données traitées** : Le PDF déposé contient, pour toute l'unité, les attestations nominatives de chaque membre — nom et montants. Le site le lit pour en déduire où commence et où finit chaque attestation, et pour rapprocher chaque document d'un membre **sur le seul nom**. Le nom tel qu'imprimé dans le PDF est conservé sur la ligne correspondante, **chiffré au repos**, le temps que le chef d'unité vérifie l'appariement. Quand l'attestation cite une section, son **code** (par exemple « SV025B1 ») est conservé sur la même ligne, et rien d'autre du texte : il sert à retrouver la fonction que le membre avait dans cette section cette année-là, donc à ne cocher d'avance que les attestations des animés. Il disparaît avec la ligne. Pour reconnaître une page générale identique dans toutes les attestations, le site compare aussi les pages entre elles pendant le découpage : cette comparaison se fait sur le serveur du site, sans aucun service extérieur, et rien n'en est conservé, sinon le nombre de pages reconnues.

**Le fichier déposé n'est jamais conservé** : il contient les données de toutes les familles dans un seul document et n'a plus d'utilité une fois les attestations découpées. Il est supprimé immédiatement après le découpage, que celui-ci ait réussi ou échoué.

**Chaque attestation découpée est chiffrée au repos** et rattachée à son membre : elle n'est lisible que par les comptes liés à ce membre et par les chefs d'unité, comme tout document privé (section 2.2). Un chef d'unité l'ouvre depuis la fiche du membre pour répondre à une famille, jamais depuis l'écran du lot, et chaque ouverture est consignée au journal d'audit. Un animateur de section n'y a aucun accès.

**Envoi par e-mail** : sur décision explicite du chef d'unité — jamais automatiquement — chaque attestation est envoyée en pièce jointe à la **dernière adresse connue du membre dans Desk**. C'est ce qui permet à une famille ayant quitté l'unité, et donc sans accès au site, de recevoir malgré tout son document. L'adresse est celle des données de membre décrites en section 2.2 : aucune adresse nouvelle n'est collectée. Le message ne contient que le libellé du lot et la pièce jointe.

**Notifications** : une seule notification par compte, jamais une par enfant, prévenant qu'un document est disponible. Elle ne porte que le libellé du lot — jamais un montant, jamais un nom.

**Reprise d'un lot** : un chef d'unité peut reprendre un lot entier — les documents que ce lot avait déposés sur les pages des membres sont alors **supprimés définitivement**, fichiers compris, et le lot disparaît. Cette action existe parce qu'un découpage décalé donnerait à chaque famille l'attestation d'une autre. Elle ne rattrape évidemment pas les e-mails déjà envoyés.

**Journal** : les dépôts, publications, reprises et envois sont consignés sous forme de **compteurs et d'identifiants numériques uniquement** — jamais un nom, jamais une adresse, jamais le contenu d'une attestation. Il en va de même de chaque consultation d'une attestation par un chef d'unité et de chaque renvoi effectué depuis la fiche d'un membre, consignés au niveau « sécurité ».

**Base légale** : Intérêt légitime (transmettre à chaque famille un document nominatif que la fédération a émis à son intention).
