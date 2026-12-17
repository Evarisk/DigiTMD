# DoliTMD sur [DOLIBARR ERP CRM](https://www.dolibarr.org)

## Informations

- Numéro du module : 436303
- Dernière mise à jour : 12/11/2026
- Éditeur : [Evarisk](https://www.evarisk.com)
- Modules requis : Saturne, Tiers, Tickets ; module Inbox pour la réception des mails
- Thème : eldy (thème moderne de Saturne)
- Licence : GPLv3
- Disponible sur : Windows - MacOS - Linux

### Version

- Version : 23.0.0
- PHP : 7.4.33
- Compatibilité : Dolibarr 23.0.0 - 24.0.0
- Saturne Framework : 23.7.0

## Liens

- Support & Assistance : [Forum www.dolibarr.fr](https://www.dolibarr.fr) / Par mail à contact@evarisk.com
- Demo : [Demo DoliTMD](https://www.demodoli.digirisk.com) - ID: demo - Password: demo
- Documentation : [Wiki DoliTMD](https://wiki.dolibarr.org/index.php/Module_DoliTMD)
- Projet GitHub : [Projet DoliTMD](https://github.com/Evarisk/DoliTMD/projects?query=is%3Aopen)
- D'autres modules développés par Evarisk disponibles sur [DoliStore.com](https://www.dolistore.com)

## Fonctionnalités

### Demandes TMD reçues par mail

Chaque mail reçu dans la Réception de la boîte choisie dans la configuration (boîte du module Inbox) crée :

- un **ticket** attribué à la ou aux personnes choisies dans la configuration (la première de la liste dans
  « Assigné à », toutes comme utilisateurs contact support du ticket), avec le texte du mail, ses pièces jointes
  (onglet Documents) et le mail lui-même (onglet Mails, lien Inbox) ;
- le **tiers** du ticket : celui qui a l'adresse de l'expéditeur, sinon celui d'un contact qui a cette adresse
  (le contact est alors ajouté au ticket comme contact client) ;
- une **demande TMD** (`TMD2611-0001`...) liée au ticket.

C'est la tâche planifiée « DoliTMD : mails de la boîte TMD » (toutes les 5 minutes) qui s'en charge : elle récupère
les nouveaux mails de la boîte (sans attendre la tâche de synchronisation d'Inbox), puis traite chaque mail qui n'a pas
encore de demande. Une seule demande par mail (Message-ID unique) ; seuls les mails reçus depuis le choix de la boîte
sont pris, jamais l'historique. Les tâches planifiées de Dolibarr doivent tourner sur le serveur (cron).

Le déclencheur `INBOX_MAIL_RECEIVED` (traitement immédiat à chaque synchronisation d'Inbox) est prêt mais désactivé
dans `core/triggers/` tant que le module Inbox ne l'envoie pas.

### Réponses du client

Un mail qui répond à une demande ne crée ni demande ni ticket : il devient un message du ticket de la demande (avec
ses pièces jointes, rattachées à ce message, et le mail lié dans l'onglet Mails). Il est reconnu au Message-ID de la
demande ou d'un mail déjà rangé dans la demande (une réponse, le mail d'une demande fusionnée) dans ses références, au
numéro de suivi Dolibarr du ticket (mail écrit depuis le ticket), ou à la référence du ticket (`[TS2611-0043]`) ou de
la demande dans son objet. La liste montre le nombre de réponses devant l'objet.

Sur la fiche, le bloc « Demande du client » montre le mail puis les messages du ticket avec leurs pièces jointes
(aperçu, téléchargement). Les pièces jointes d'un mail reçu restent sous ce mail, jamais sous un mail envoyé (l'accusé
de réception) ni sous une note. **Tout télécharger**, au-dessus des pièces jointes d'un message, les récupère d'un coup : une
archive ZIP s'il y en a plusieurs, le fichier lui-même s'il n'y en a qu'une.

Un mail du fil d'une demande qui parle d'autre chose est une **nouvelle demande** : un client écrit souvent sa
nouvelle demande en répondant dans Outlook à l'ancienne et en changeant l'objet. L'objet du mail doit reprendre
celui de la demande (« RE: », « TR: », « RELANCE », les balises entre crochets et la ponctuation ne comptent pas) sans
autre numéro, ou citer la référence de la demande ou de son ticket : « DEMANDE DGD X1234567 PANAMA » écrit en
réponse à « DEMANDE DGD X7654321 COLOMBIE » crée sa demande. Quand la boîte n'est qu'en copie, le mail reste un
message du ticket du fil, quel que soit son objet.

### Fusionner deux demandes, sortir un message en demande

Quand le tri s'est trompé, on corrige depuis la fiche, sans mail envoyé :

- **Fusionner** (action de masse de la liste) : on coche au moins deux demandes, puis on choisit celle à garder (la
  plus ancienne est proposée). Le mail, les messages et les fichiers du ticket, les documents et les contacts du ticket
  des autres arrivent dans la demande gardée, qui garde sa référence, son état, son échéance et son numéro de suivi ;
  l'ID nomeref, la catégorie, le tiers et l'expéditeur qui lui manquaient sont repris des autres. Les autres demandes
  sont supprimées et leurs tickets annulés (avec une note). Ensuite, les réponses à leurs fils, leurs fiches et leurs
  liens de suivi mènent à la demande gardée.
- **Nouvelle demande** (lien sur une réponse reçue du bloc « Demande du client ») : pour une nouvelle demande écrite en
  répondant à une ancienne sans changer l'objet. Le message, ses pièces jointes et son mail (objet, expéditeur, personnes
  en copie) deviennent une demande à part, avec son propre ticket ; l'objet proposé est celui du mail, modifiable. Les
  réponses à ce mail vont dans la nouvelle demande ; une note privée de l'ancienne dit où il est parti.

### Les demandes dans Inbox

Dans Inbox, le panneau d'un mail montre un bloc **TMD** quand le mail est dans une demande (le mail de la demande,
une réponse, un mail lié) ou dans sa conversation : référence, objet, état, retard, catégorie, tiers, échéance et
« Ouvrir la demande ». Le mail reste aussi lié au ticket de la demande (onglet Mails du ticket).

**Lier à une TMD** (bouton d'un mail qui n'est dans aucune demande), ou **Ajouter à la demande** (bloc TMD d'un mail
de sa conversation qui n'y est pas encore) : une fenêtre d'Inbox propose les demandes, celle de la conversation et
celles de l'expéditeur ou de son tiers d'abord. Le mail devient un message du ticket de la demande, à sa date, avec ses
pièces jointes ; les personnes en copie deviennent contacts du ticket (jamais la boîte TMD ni la boîte du mail). Les
réponses à ce mail vont ensuite dans cette demande. Aucun mail n'est envoyé. Un mail de n'importe quelle boîte que
l'utilisateur lit dans Inbox (une boîte personnelle comprise), pour qui a le droit de modifier les demandes TMD. Un
mail déjà dans une demande y reste : deux demandes se regroupent par « Fusionner » dans la liste.

Le module doit être désactivé puis réactivé après la mise à jour (contexte de hook `inbox`).

### Délais et retards

Chaque demande reçoit une échéance : date de réception plus le délai de la configuration (15 jours par défaut,
0 = pas d'échéance, modifiable sur la fiche). Une demande saisie à la main après coup (date de réception passée) part
du jour de sa saisie : elle n'est pas en retard dès son enregistrement. Une demande pas faite, ni sous-traitée, dont
l'échéance est passée est **en retard** : badge rouge dans la liste et sur la fiche, compteur « En retard » au-dessus de la liste.

### Sous-traitance

Une information à part de l'état et de la facturation : une demande peut être sous-traitée, faite et facturée. Case
**Sous-traitance** (picto violet de la colonne Suivi, action de masse, fiche), avec le **sous-traitant** (tiers
fournisseur), le **n° de document du sous-traitant** (PB00xx, en tête de la ligne de facture) et le **coût** : de quoi
rapprocher la facture du sous-traitant de la refacturation. Cochée, la demande passe à **Fait** par défaut (remise En
attente ensuite, elle y reste ; une demande erronée le reste) et reprend le sous-traitant et le coût de la dernière
demande sous-traitée s'ils sont vides ; elle n'est jamais en retard, son ticket est fermé, et « Faite par » montre le
sous-traitant, jamais la personne qui a coché Fait.

Une demande **IATA ou IMDG** (aérien, maritime) est sous-traitée dès sa création (mail reçu, fiche, API sauf si
« subcontracted » est donné) : elle passe à Fait, son ticket est fermé sans mail et **aucun mail ne part vers le
client**, ni « Nouveau ticket » du module Ticket, ni accusé de réception. Le sous-traitant lui répond. Une catégorie
trouvée ou changée après la création ne touche pas à la sous-traitance.

### Facturation

La facturation d'une demande se lit **uniquement sur sa facture**, elle ne se coche jamais : Non facturée, Facture en
brouillon, Facturée (facture validée, date et auteur de la facture), Payée. Elle suit la facture (validée, remise en
brouillon, payée, rouverte, abandonnée, supprimée : déclencheurs des factures, relue aussi à l'affichage de la liste,
de la fiche, des statistiques, par l'API et la tâche planifiée). Changer l'état ou la sous-traitance d'une demande ne
touche pas à sa facturation. Une facture abandonnée ou supprimée rend la demande à facturer de nouveau. Les demandes
cochées « Facturé » à la main avant ce fonctionnement, sans facture liée, restent **Facturée (sans facture liée)** et ne
sont jamais refacturées.

Action de masse **Créer les factures** : une facture brouillon par tiers (ou **une par demande** pour les tiers choisis
dans la configuration), service de la configuration à son prix pour le tiers. Les demandes gardent leur état, leur
sous-traitance et « Faite par ». En-tête : le **projet** de la configuration, la **réf. client** (le bon de commande des
demandes quand elles ont toutes le même, toujours pour une facture par demande ; sinon celle de la dernière facture du
tiers), les **conditions et le mode de règlement** du tiers (sinon ceux de sa dernière facture).

Lignes, comme les factures faites à la main, avec ce dont le client a besoin pour retrouver sa demande et rien d'autre
(ni ticket, ni objet du mail) : une ligne par demande, la plus récente d'abord, au libellé du service :

```text
N° de demande : TMD2611-0042
Document : PB8 ADR ALLEMAGNE X1234567
Date : 07/12/2026
Demandeur : demandeur@client.example
```

Une information par ligne, avec son libellé : en n° de demande (en gras), le n° du sous-traitant (PB00xx), sinon la
référence de la demande ; en document, son nom dans nomeref (sinon le type, la destination et le n° du document) ; la date
de traitement (« Faite le » : remplie quand Fait est coché, modifiable sur la fiche quand la DGD est partie un autre
jour) ; le demandeur. Une partie inconnue est laissée de côté. Option **Regrouper par demandeur** : une seule ligne, quantité = nombre de demandes ; sa
description donne la description du service, « Détail des N DGD par demandeur », chaque demandeur (et son nombre de DGD)
suivi de ses demandes, une ligne chacune (« PB0094 - Cde X1675577 - Thaïlande / IATA - 20/11/2026 »), puis la période facturée
(« (Du 01/10/2026 au 31/10/2026) », du premier jour du mois de la première demande au dernier jour du mois de la
dernière). Une demande sans tiers, erronée ou déjà sur une facture (non abandonnée) est laissée de côté.

**Annexe « Détail des DGD »** : à chaque génération du PDF d'une facture de demandes (quel que soit son modèle : à la
validation ou par « Générer »), un **PDF à part** est fait à côté, dans les documents de la facture :
`FA…-detail-dgd.pdf`. Le PDF de la facture n'est jamais touché, et reste le seul pris pour le mail de la facture et la
fusion des PDF (le « - » après la référence l'en écarte) ; l'annexe est renommée avec le dossier à la validation d'un
brouillon, supprimée si la facture n'a plus de demande. Elle donne « Annexe à la facture FA… », un encadré **Client**,
**Période** (« du 01/11/2026 au 30/11/2026 », du premier jour du mois de la première demande au dernier jour du mois de
la dernière) et **Nombre de DGD** (« 44 (quantité facturée sur la facture FA…) »), puis un tableau par demandeur (le plus
de DGD d'abord) : N° de traitement, N° de commande, Destination, Mode, Date de réception, triés par date. Un tableau
court n'est jamais coupé ; un long reprend sur la page suivante avec « (suite) ». Pied de page « Annexe FA… - page 1 / 2 ».
Une annexe qui ne peut pas être faite donne un avertissement ; la facture est faite quand même.

### Documents et page de suivi client

Chaque demande a un onglet **Documents** (PDF ou tout autre fichier) et une **page de suivi publique**, sans compte :
l'état de la demande (reçue, en cours de traitement, traitée), ses dates, la référence à rappeler et ses documents à
télécharger. Tous les fichiers de l'onglet Documents y sont visibles (l'onglet le rappelle).

- La page s'ouvre avec le **numéro de suivi** de la demande (`XXXX-XXXX-XXXX-XXXX`, 16 caractères tirés au hasard) :
  lien direct dans les mails automatiques, ou numéro saisi sur la page (`public/tmd/tracking.php?entity=1`).
  Un numéro inconnu ne dit rien de plus qu'« aucune demande ».
- Les documents ne sont servis qu'avec ce numéro, et seulement ceux de la demande. Le bouton « Télécharger » les
  télécharge tous, PDF et images compris : la visionneuse du navigateur n'entre pas en jeu.
- Sur la fiche : le numéro, le lien de la page (à copier) et le bouton « Page de suivi ». L'ID nomeref n'y
  apparaît jamais.

### Mails automatiques

Désactivés par défaut, activés un par un dans la configuration, écrits à partir de leur modèle (Configuration > Emails >
Modèles, type « Demandes TMD ») et envoyés depuis l'adresse d'expédition de la configuration (voir plus bas) :

- **Accusé de réception** au client à la réception (référence du ticket, échéance, lien de sa page de suivi), dans la
  conversation de son mail ; jamais pour une demande IATA ou IMDG, sous-traitée dès sa réception ;
- **Demande traitée** au client quand la demande passe à Fait, avec le lien de sa page de suivi ;
- **Rappel des retards**, chaque matin, à chaque personne assignée au ticket.

Depuis la fiche, relus avant l'envoi (destinataires, copies, objet, texte, documents) :

- **Envoyer un message** : une question ou une pièce manquante pendant le traitement, dans la conversation de la
  demande ; la demande garde son état. Modèle « Message au client » (objet et formule de politesse) ;
- **Envoyer « demande traitée »** : les documents de la demande joints, puis la demande passe à Fait. Celui qui envoie
  devient **Faite par**, même si quelqu'un d'autre l'avait déjà cochée Fait (sa date « Faite le » ne bouge pas).

Quand une boîte d'Inbox envoie (la boîte TMD), la signature de son identité est à la fin du texte proposé, ses
variables remplacées comme dans Inbox : on la voit avant l'envoi, on peut la modifier ou l'enlever. Rien n'est ajouté
quand la configuration mail de Dolibarr envoie, ni à l'accusé de réception automatique.

Les mails envoyés au client sont écrits dans les messages du ticket. L'ID nomeref, interne, n'est
jamais proposé aux modèles.

### Liste des demandes TMD

Menu DoliTMD (liste générique de Saturne) : tiers, état, suivi, faite par, document nomeref, n° de commande, bon de
commande, destination, ticket, objet (et l'expéditeur, colonne à ajouter ; sans tiers connu, l'adresse s'affiche dans la
colonne Tiers ; colonnes Facturation, Sous-traitant, N° de document du sous-traitant, Coût de sous-traitance à ajouter).

- **État** (En attente, Fait, Demande erronée) : l'avancement seul, choisi directement dans la liste, aux couleurs de son
  badge. **Demande erronée** : un mail qui n'est pas une demande ; grisée dans la liste, jamais en retard ni facturée,
  son ticket est annulé ; sur sa page de suivi, le client la voit « Clôturée ».
- **Suivi** : trois pictos, Fait et Sous-traitance changés d'un clic (Sous-traitance coche aussi Fait) ; Facturation lue
  sur la facture (rouge non facturée, ambre brouillon, bleu facturée, vert d'eau payée), suivie du lien vers la facture.
- **Faite par** : qui a fait la demande, c'est-à-dire qui a envoyé « demande traitée » depuis la fiche ; sans ce mail,
  qui a coché Fait ; le sous-traitant d'une demande sous-traitée. Jamais la personne assignée au ticket en tant que telle.
- **N° de commande, Bon de commande, Destination** : repris sur la facture (Cde, réf. client, destination). Le n° de
  commande et la destination se remplissent tout seuls s'ils sont vides, depuis le nom du document nomeref
  (« PB2 ADR BULGARIE X1667682 » → X1667682, Bulgarie), sinon depuis l'objet du mail (« DEMANDE DGD X1671637 PANAMA »).
- **Document nomeref** : saisi directement dans la liste (Entrée enregistre, Échap annule). Vide, il prend tout seul le nom
  complet, sans l'extension, du premier document de l'onglet Documents dont le nom contient un identifiant nomeref
  (« PB2 ADR BULGARIE X1667682.pdf » → PB2 ADR BULGARIE X1667682) ; ce document donne aussi la catégorie si elle est
  vide. Un ID réduit au seul identifiant (règle précédente) est remplacé par le nom de son document. Un document dont
  le nom porte un autre préfixe (premier mot, le site du client) ou un autre identifiant que l'ID nomeref de la
  demande est signalé sur la fiche, dans l'onglet Documents et dans le mail au client (« Le document … ne correspond
  pas à l'ID nomeref de la demande »), sans être refusé : un autre nom peut être voulu.
- **Catégorie** (ADR, IATA, IMDG) : reprise de l'objet du mail, sinon de son texte (avion, bateau, navire en plus),
  sinon du **pays d'envoi** : hors d'Europe la route ne passe pas, ce n'est pas de l'ADR, la demande passe en IATA
  (« DEMANDE DGD X1234567 PANAMA »). Le pays cité dans l'objet compte d'abord : un pays d'Europe seul n'y décide rien
  (le texte n'est pas lu, l'adresse d'une signature ne compte pas). Les demandes sans catégorie sont relues par la
  tâche planifiée.
- **Ticket** : une demande qui passe à Fait ou en Sous-traitance ferme son ticket (résolu : le sous-traitant répond au
  client, la boîte TMD en copie, et sa réponse arrive quand même dans le fil) ; une demande erronée ou supprimée
  l'annule, sans mail ; remise En attente (et pas sous-traitée), elle le rouvre. Créée faite, sous-traitée (IATA,
  IMDG) ou erronée, elle le ferme dès sa création, sans mail. La facture n'y touche pas.
- **Actions de masse** : Créer les factures, Passer à Fait, Remettre en attente, Passer en demande erronée, Passer en
  sous-traitance, Retirer la sous-traitance (avec confirmation), Fusionner, export, suppression.
- Au-dessus : deux blocs de compteurs, chacun un filtre (cliqué de nouveau, il est retiré) et mis à jour en direct.
  **Traitement** : Toutes, En retard (en rouge), En attente, Fait, Erronées. **Facturation** : Sous-traitées, À facturer
  (faites, facture pas encore validée), En brouillon, Facturées, Payées, avec leur montant HT : pour « Sous-traitées »,
  le total des coûts de sous-traitance saisis ; sinon la part de chaque facture partagée entre ses demandes, et pour
  « À facturer » le prix du service de la configuration (pour le tiers) des demandes faites sans facture.
- **Période de réception** et **Personne** : deux menus à côté du titre de la liste. Période : Toutes les dates, Ce
  mois-ci, Mois dernier, Ce trimestre, Trimestre dernier, Cette année, Année dernière, sur la date de réception de la
  demande (une demande saisie à la main est reçue le jour de sa saisie) ; les dates choisies s'affichent dans le filtre
  de la colonne « Reçue le ». Personne : qui a fait la demande (« Faite par »), sinon la personne à qui son ticket est
  attribué ; une demande sous-traitée n'est à personne (le sous-traitant l'a faite), elle n'apparaît que sans personne
  choisie. Les compteurs suivent la période, la personne et la catégorie choisies ; tout se combine (« À facturer » du
  mois dernier pour une personne) et reste au tri, au changement de page et à l'export.

Un expéditeur inconnu (aucun tiers ni contact n'a son adresse) est rattaché au tiers de ses demandes précédentes, sinon
au seul tiers dont l'adresse ou les contacts sont de son domaine d'entreprise (jamais gmail & co) ; plusieurs tiers du
même domaine (les sites d'un client) : la demande reste sans tiers, à rattacher à la main.

Une demande peut aussi être saisie à la main (Nouvelle demande TMD).

### Statistiques TMD

Menu DoliTMD → Statistiques TMD, dans le design de la page d'accueil de ReedCRM. Période : mois, trimestre ou année en
cours (le mois par défaut), comparée à la période précédente au même avancement. Menu **Personne** : toute la page ne
compte plus que ses demandes (qui l'a faite, sinon à qui son ticket est attribué ; jamais une sous-traitée), et chaque
lien vers la liste la garde.

- **Chiffres clés** (chaque tuile ouvre la liste derrière son chiffre), sur deux rangées. Le traitement : demandes
  reçues (date du mail, dont en sous-traitance, erronées à part), demandes traitées (passées à Fait, délai moyen et
  médian du mail à Fait), part traitée au plus tard le jour de l'échéance (et les demandes en retard aujourd'hui).
  L'argent, en HT : **chiffre d'affaires** de la période (factures validées, à la date de la facture, comparé à la
  période précédente ; dont payé), **à facturer** aujourd'hui (montant, nombre de demandes, dont en brouillon),
  **sous-traitance** (coût des demandes sous-traitées reçues sur la période).
- **Demandes reçues sur 12 mois**, à côté des mêmes mois un an plus tôt (détail au survol et en tableau), et leur
  **état** sur la période.
- **Chiffre d'affaires HT sur 12 mois** (date de la facture), à côté des mêmes mois un an plus tôt, et les **montants
  des demandes reçues** sur la période : à facturer, facturées, payées, coût de la sous-traitance, leur valeur et la
  marge après sous-traitance.
- **Catégories** des demandes reçues sur la période, **délais de traitement** par tranches de jours.
- **En retard aujourd'hui**, **clients les plus demandeurs** (reçues, traitées, délai moyen, à facturer, montant HT),
  **dernières demandes traitées** (qui, quand).

Les montants sont ceux des compteurs au-dessus de la liste pour la même période et la même personne : une demande sur
une facture pèse sa part de la facture (le total HT partagé entre ses demandes), une demande faite sans facture (ou
dont la facture a été abandonnée) le prix du service de la configuration pour son tiers, une demande sous-traitée le
coût de sa sous-traitance saisi sur la demande.

Les demandes erronées sont comptées à part, jamais dans les autres chiffres ; les demandes supprimées (et donc
fusionnées) ne comptent jamais.

### Configuration

Menu DoliTMD → Configuration DoliTMD (droit « Accéder à la configuration du module DoliTMD »), ou Configuration >
Modules > DoliTMD : la boîte mail des demandes TMD et les personnes à qui les tickets sont attribués.

**Facturation** : le service facturé, le projet des factures, les tiers facturés une facture par demande (bon de
commande en réf. client), le regroupement des lignes par demandeur.

**Adresse d'expédition des mails** : tous les mails de DoliTMD partent de l'adresse choisie (accusé de réception,
rappel des retards, messages et « demande traitée » de la fiche, et les mails du module Ticket pour les tickets des
demandes : création, clôture, messages écrits depuis le ticket). La liste propose les boîtes actives d'Inbox et leurs
identités, envoyées par le serveur de leur boîte, puis les adresses de la configuration mail de Dolibarr et ses profils
d'expéditeur, envoyées par le serveur mail de Dolibarr. Les mails du module Ticket partent toujours par le serveur mail
de Dolibarr : il doit avoir le droit d'envoyer pour le domaine de l'adresse. Quand l'adresse n'est pas celle de la boîte
des demandes TMD, celle-ci est donnée comme adresse de réponse : les réponses des clients y reviennent. Par défaut : la
boîte des demandes TMD (sinon la configuration mail de Dolibarr), et l'adresse du module Ticket pour ses mails.

## Traductions

- Français
- Anglais

## Installation

### Méthode 1 :

- Depuis le menu "Déployer/Installer un module externe" de Dolibarr :
- Glisser l'archive ZIP 'module_DoliTMD-X.Y.Z' et cliquer sur "ENVOYER FICHIER"
- Activer le module dans la liste des Modules/Applications installés

### Méthode 2 :

- Dans le dossier "dolibarr/htdocs/custom" copier la ligne suivante (le dossier doit s'appeler `dolitmd`) :
```
git clone https://github.com/Evarisk/DigiTMD.git dolitmd
```
