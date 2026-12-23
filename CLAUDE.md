# Portail interne Wipsee — v2.14.0

Portail PHP 8.3 hébergé sur `wipsee-pologne` (100.116.32.2:8121, publié par le nginx de `coeur-01`, depuis le 17/12/2026) via le système `site` (`/srv/sites/portail-wipsee/src/`, domaine `https://portail.maison-europe-wipsee.fr`).

## Architecture

- Authentification : OpenID Connect sur Keycloak `https://auth.sourirenumerique.fr/realms/wipsee-interne`, client `portail-wipsee`, rôle client `admin` (ou `ADMIN_EMAILS` dans `config.php`).
- Design system : `MDE40-Wipsee/Wipsee-Design-System@v1.0.0` (CDN jsDelivr) + `assets/portail.css`.
- Grille d'applications : `PORTAL_LINKS` par défaut dans `config.php`, surchargé dynamiquement par `data/links.json` via `/admin/links.php`.
- Zéro dépendance Synology / DSM / LDAP.

## Recherche unifiée (v2.2.0, 20/12/2026)

- `GET /api/search?q=` (`api/search.php`, réécriture dans `api/.htaccess`) : base documentaire interne + Google Drive, en parallèle (`curl_multi`), réponse JSON unifiée.
- Drive **sans compte de service** : jeton d'accès Keycloak du portail (gardé en session PHP, `$_SESSION['kc']`, rafraîchi) → `GET /realms/wipsee-interne/broker/google-drive/token` → jeton Google de l'utilisateur → `files.list` (`corpora=allDrives`, `supportsAllDrives`, `includeItemsFromAllDrives`, `trashed = false`).
- Keycloak : la connexion reste l'IdP **SAML** `google` (pas de jeton OAuth). L'IdP OIDC `google-drive` est en **liaison seule** + masqué + Store Tokens ; liaison par l'action applicative `kc_action=idp_link:google-drive` (`sso/drive-link.php`).
- Rôle `broker/read-token` donné **uniquement au client portail** par un mappeur « Hardcoded Role » (`broker-read-token-portail`) — ne pas l'ajouter aux rôles par défaut (13 autres clients en fullScopeAllowed).
- Interrupteurs dans `config.php` : `GDRIVE_ENABLED`, `GDRIVE_OAUTH_CLIENT_ID/SECRET` (refresh facultatif), `DOCS_INTERNES_MODE` (`off|mock|http`).

## Base documentaire interne (v2.3.0, 20/12/2026)

- `/docs/` (liste, recherche, rubriques), `/docs/<identifiant>` (fiche rendue par Parsedown en mode sûr), `/docs/editer.php` (Toast UI Editor 3.2.2 embarqué dans `assets/vendor/`, visuel par défaut, enregistre en Markdown), `/docs/media.php` (images, connexion obligatoire).
- Stockage : `data/docs/<slug>.md` (en-tête titre/rubrique/acces/auteur/dates), versions précédentes dans `data/docs/.historique/<slug>/`, suppressions dans `data/docs/.corbeille/`, images dans `data/docs-medias/`.
- Droits : lecture = toute l'équipe (`acces: equipe`) ou rédacteurs (`acces: administration`) ; écriture = `DOCS_EDITEURS_ROLES` (défaut `groupe:administration`) + admins du portail. Ces droits s'appliquent aussi dans `/api/search` (mode `DOCS_INTERNES_MODE = 'local'`).
- Protection contre l'écrasement : un enregistrement est refusé si la fiche a changé depuis l'ouverture de l'éditeur.

## Badges numériques (v2.4.0, 21/12/2026)

- Repris de `wipseeconnect.eu/badges` (code PHP du client, MySQL `wipseefbdd` sur pologne) ; données importées par `outils/importer-badges-wipseeconnect.php` (liens uniques conservés).
- Gestion `/badges/` (tableau de bord, `attribuer.php`, `historique.php`, `catalogue.php`, `badge.php`) : `BADGES_GESTION_ROLES` (défaut `groupe:administration` + `groupe:coordinateurs`) + admins ; lien « Badges » dans l'en-tête (`portal_peut_gerer_badges`).
- Pages publiques sans connexion : `/badges/v/<lien>` (vérification, cible du QR et de LinkedIn), `/badges/r/<lien>` (titulaire : téléchargement + LinkedIn), `/badges/media.php` (images). Badge révoqué → la vérification l'indique, QR et image finale en 404.
- Stockage : `data/badges/badges.sqlite` (badges, destinataires, attributions) + `images/` (PNG ré-encodés, noms aléatoires), `qr/`, `finaux/` (régénérables).
- Mail : PHPMailer via `BADGES_SMTP_*` (Gmail notifications@, mot de passe d'application dans `config.php` seulement). Échec → `mail_erreur`, bouton « Renvoyer » dans l'historique.
- Bibliothèques embarquées dans `lib/vendor/` (pas de Composer dans le conteneur) : chillerlan/php-qrcode 6.0.1, PHPMailer 7.1.1.

## Newsletters (v2.5.0, 21/12/2026)

- `/newsletters/` (éditions, ouverture d'une édition mensuelle `AAAA-MM` unique, reprise facultative des projets du mois précédent), `/newsletters/edition.php?id=` (projets → éléments texte Markdown / photos multiples / liens), `apercu.php` (contenu assemblé, copie HTML + texte, impression), `photos.php` (ZIP rangé par projet + `legendes.txt`), `media.php` (photos, connexion obligatoire).
- Droits : contributeurs = toute personne connectée (ou `NEWSLETTERS_CONTRIBUTEURS_ROLES` si non vide) ; ils ajoutent des projets/éléments et modifient **leurs** éléments tant que l'édition est ouverte. Gestion = `NEWSLETTERS_GESTION_ROLES` (défaut `groupe:administration` — le groupe Google « Newsletters » est un groupe de TEST, ne pas l'utiliser) + admins : ouvrir/clôturer/marquer envoyée, ordonner, tout modifier jusqu'à l'envoi.
- Stockage : `data/newsletters/newsletters.sqlite` (editions, projets, elements) + `photos/` (ré-encodées JPEG q88 ou PNG si transparence, orientation EXIF appliquée en PHP pur — pas d'extension exif —, max 2400 px, noms aléatoires), suppressions dans `photos/.corbeille/`.
- En-tête : la navigation se replie dans le bouton ☰ sous 1200 px (trop de liens pour les admins).

## Newsletters : mails et génération IA (v2.6.0, 21/12/2026) — `lib/newsletters-equipe.php`

- Annuaire : membres des groupes Keycloak `NEWSLETTERS_EQUIPE_GROUPES` (défaut « Personnes travaillant chez Wipsee », miroir Google), lus par le client confidentiel **`portail-wipsee-annuaire`** (compte de service, rôles `realm-management` view-users + query-groups, scope mappé ; secret `NEWSLETTERS_ANNUAIRE_SECRET` dans config.php de prod). Cache 1 h `data/newsletters/equipe.json` (repli sur le cache si Keycloak tombe).
- Mails (PHPMailer, réglages `BADGES_SMTP_*`, expéditeur « Wipsee · Newsletter ») tracés dans la table `envois` : annonce à l'ouverture (case cochée par défaut), relance individuelle avec message (réponse → la personne qui relance), relance groupée des personnes sans contribution, « Annoncer à toute l'équipe ».
- Rappel automatique : `outils/newsletters-rappels.php` (CLI uniquement), cron de pologne `/etc/cron.d/portail-wipsee-newsletters` chaque matin ; `NEWSLETTERS_RAPPEL_JOURS` (3) avant la date limite, aux personnes sans contribution, une fois (`editions.rappel_envoye_le`) ; si aucun mail ne part, nouvel essai le lendemain.
- Génération WIPS'NEWS : bouton (gestionnaires) → `nl_lancer_generation` POSTe le contenu au webhook n8n `NEWSLETTERS_GENERATION_WEBHOOK` (en-tête `X-Wipsee-Cle` = `NEWSLETTERS_GENERATION_CLE`) ; workflow n8n `NewsletterWips01` « WIPS'NEWS — génération IA (portail) » sur coeur-01 : OVHcloud AI Endpoints DeepSeek V4.1 Flash (secours Qwen3.5) → contenu structuré JSON (depuis v2.7 : plus de HTML côté n8n) → POST `/newsletters/api/generation.php` (même clé + jeton à usage unique, table `generations`). Résultat : `/newsletters/generation.php?id=` (aperçu, « Copier pour Gmail » = presse-papiers text/html mis en forme à coller dans un nouveau message, copier le HTML, télécharger, version texte). En cours > 15 min = échec.
- Photos dans la newsletter générée : URL publiques signées `media.php?f=…&s=<hmac>` (clé de génération) — sans connexion uniquement avec signature valide.
- Canva : le modèle est un design « email » sans champs de données → pas d'autoremplissage possible par l'API (il faut un Brand Template avec champs, offre Canva Enterprise). La mise en page est reproduite en HTML par le portail (`lib/newsletters-rendu.php`).

## WIPS'NEWS : photos, mise en page, relecture, API (v2.7.0, 21/12/2026)

- **Contenu structuré** (`generations.contenu`, JSON ; `contenu_ia` = version d'origine) : `objet, preheader, edito{paragraphes,points[{gras,texte}],conclusion,signature}, articles[{projet,titre,texte,une,photos[fichier],liens[{url,titre}]}], en_bref{titre,intro,points} , a_venir[{date,titre,lieu,texte}]`. Normalisé par `nl_normaliser_contenu` (photos de l'édition uniquement, 4 max par article, une seule « une » en tête). n8n reçoit des références courtes (`photoN`, `lienN`, table `generations.refs`) et renvoie `contenu` (`outils/n8n/preparer.js` + `valider.js`).
- **Photo obligatoire** : génération refusée si un projet avec du contenu n'a pas de photo (`nl_projets_sans_photo`), sauf case « Générer quand même » (le projet part en « En bref ») ; projets de rubrique (Agenda, À venir, En bref, Édito, Brèves : `nl_projet_sans_photo_permis`) exemptés ; un article sans photo reçoit automatiquement une photo inutilisée de son projet.
- **Mise en page** (`nl_rendu_wipsnews`, HTML e-mail à tableaux, 600 px) : « À la une » photo 16:10 pleine largeur ; deux articles courts consécutifs côte à côte ; 1 photo → carré 200 px à côté du texte (côté alterné) ; 2 → deux 16:10 ; 3 → trois carrés ; 4 → quatre vignettes (2×2 sur mobile). Sur mobile les grilles 2-3 restent côte à côte (moins de défilement). Variantes recadrées `media.php?v=l|c` (1200×750, 800×800, cache `photos/.derives/`), signées.
- **Relecture manuelle** : `/newsletters/generation.php?id=&modifier=1` (gestionnaires, tant que l'édition n'est pas envoyée) — tous les textes, ordre, photos cochées, liens, ajout/suppression d'articles, « À venir » ; aperçu à droite ; « Revenir à la version de l'IA ».
- **API JSON `/api/v1/`** (`api/v1/index.php`, `lib/api.php`, `api/v1/openapi.json`) : base du futur serveur MCP. Écritures = jeton d'accès Keycloak `Authorization: Bearer` (signature JWKS, `azp` dans `API_CLIENTS_AUTORISES`, défaut `portail-wipsee` + `portail-wipsee-mcp`) ; session du portail = lecture seule. Mêmes droits que l'interface (`nl_peut_gerer`, `nl_edition_modifiable`, `nl_peut_modifier_element`). Photos en `image_base64`.
- **Pour brancher un MCP** : créer le client `portail-wipsee-mcp` dans wipsee-interne (public + PKCE ou confidentiel, scopes `openid email profile google-workspace-roles` pour les rôles `groupe:xxx`), le serveur MCP obtient le jeton de l'utilisateur via OAuth Keycloak et appelle `/api/v1/` ; un outil MCP par route de `openapi.json`. Étendre l'API aux docs/badges/liens au même modèle.

## Barre de navigation et droits d'accès (v2.8.0, 21/12/2026)

- **Barre de navigation** réglable dans `/admin/links.php#navbar` (`data/nav.json`, `portal_load_nav` / `portal_save_nav` / `portal_nav_visible` dans `lib/portal.php`) : ordre, nom, masquer, liens libres, visibilité (tous / admins / groupes et personnes). Entrées intégrées (`portal_nav_integrees`) : adresse fixe + droit minimal toujours appliqué (Badges → `badges.gerer`, Documents → `docs.lire`, Newsletters → `newsletters.contribuer`, Gérer la grille / Droits d'accès / Connexions → admins) ; « Gérer la grille » ne peut pas être masquée. La barre se replie dans ☰ dès qu'elle déborde (script dans `portal_render_header`, classe `wp-header--replie`).
- **ACL** (`lib/acl.php`) : règle = `{mode: tous|admins|liste, roles[], emails[]}` ; `acl_autorise($perm, $user)` ; admins du portail (ADMIN_ROLES / ADMIN_EMAILS, config.php, non modifiables dans l'interface) ont toujours tout. Permissions : `docs.lire`, `docs.ecrire`, `newsletters.contribuer`, `newsletters.gerer`, `badges.gerer` — réglées dans `/admin/acces.php` (`data/acl.json`), sinon valeurs de config.php (DOCS_EDITEURS_ROLES, NEWSLETTERS_*_ROLES, BADGES_GESTION_ROLES). Branchées dans `docs_peut_*`, `nl_peut_*`, `portal_peut_gerer_badges`, pages (`nl_require_acces`, `portal_acces_refuse`), médias et API `/api/v1/` (403 si pas `newsletters.contribuer`).
- **Tuiles** : champs `visible_pour` / `roles` / `emails` par tuile (`portal_links_visibles`), réglés dans le formulaire de la grille.
- **Page `/admin/acces.php`** (`lib/acl-annuaire.php`) : annuaire Keycloak via le client `portail-wipsee-annuaire` (groupes → `groupe:<slug>` comme la synchro Google, rôles effectifs de chaque personne lus par `/users/{id}/role-mappings/realm/composite`), cache 1 h `data/acl-annuaire.json` ; « qui a ce droit » pour chaque permission, tuile et entrée ; « Voir le portail comme » une personne.

## Demandes du public : RDV et candidatures (v2.9.0, 21/12/2026) — `lib/demandes.php`, `lib/demandes-champs.php`

- Reconstruction (et non copie) de wipseeconnect `?page=rdv_demande_info` et `?page=formulaires` : tables d'origine vides, code d'origine bogué (champs mobilité non enregistrés, colonnes service civique absentes). Les comptes candidats sont remplacés par un **lien privé de suivi** (`/candidature/suivi/<jeton 40 hex>`, réécriture `candidature/.htaccess`, jeton conservé en base pour pouvoir le renvoyer, régénérable depuis la fiche).
- **Définition unique des formulaires** (`demandes_sections($type)`) : sert à l'affichage public, la validation (`demandes_valider`), la fiche équipe et l'export CSV. Conditions `si` / `requis` : `true`, `'mineur'` (âge < 18 d'après la date de naissance) ou `['cle'=>…, 'val'=>…]`, reproduites côté navigateur par `assets/demandes.js`. Champs `sensible` (santé, alimentation) repliés dans la fiche et exclus de l'export sauf `?sensibles=1`.
- **Parcours candidature** : `recue` → (Valider les informations, mail) `documents` → (toutes les pièces obligatoires déposées, mail à l'équipe) `documents_recus` → `acceptee` / `refusee` (mail). Pièces requises par type : `demandes_documents_requis` (règles de wipseeconnect : mineur → autorisation de sortie du territoire + pièce du parent ; projet Discover EU → RIB). Pièces supplémentaires : table `pieces_demandees` (clé de fichier `sup<id>`). RDV : statuts libres de wipseeconnect (`demandes_statuts_rdv`).
- **Stockage** : `data/demandes/demandes.sqlite` (tables demandes, fichiers, pieces_demandees, historique, lieux, envois) ; fichiers `data/demandes/fichiers/<id>/<aléa>.{pdf,png,jpg}` (type vérifié par finfo, 10 Mo), servis seulement par `/demandes/fichier.php` (équipe connectée). `data/demandes/.secret` : clé HMAC locale (jeton de formulaire, empreinte d'IP).
- **Anti-robot** : champ piège `site_web`, jeton signé avec délai minimum 4 s (conservé après une erreur de saisie), 6 envois / heure / IP (IP réelle via `X-Real-IP` posé par le nginx du cœur).
- **Droits** : permission ACL `demandes.traiter` (défaut DEMANDES_GESTION_ROLES = Administration + Coordinateurs), entrée de barre intégrée « Demandes ». Mails : PHPMailer avec les réglages BADGES_SMTP_*, notifications à DEMANDES_NOTIF_EMAILS, réponses des messages de l'équipe vers l'adresse de la personne connectée ; chaque mail (ou son échec) est tracé dans l'historique.
- **v2.9.1** : documents demandés par projet de mobilité (table `lieux_documents`, clé de fichier `lieu<id>`, gérés dans `/demandes/lieux.php`, ajout = candidatures au dépôt ouvert prévenues et rouvertes si obligatoire) ; dépôt toujours possible après acceptation ; présentiel à Pontonx-sur-l'Adour ; logo horizontal transparent servi par le portail (`portal_logo_horizontal()`, `assets/wipsee-logo-horizontal-transparent.png`).

## Règle : applications du portail = tuiles de la grille, pas la barre (21/12/2026)
- Chaque nouvelle application du portail se déclare dans `portal_modules()` (`lib/portal.php` : chemin, droit ACL, tuile par défaut), **pas** dans `portal_nav_integrees()`. Sa tuile est ajoutée une fois à la grille (`portal_modules_dans_grille`, mémoire `data/modules-grille.json`) et n'est visible que pour qui a le droit du module (`portal_links_visibles`).

## Page d'atterrissage publique /accueil/ (v2.10.0, 21/12/2026)
- Remplace l'accueil de wipseeconnect.eu : hero (photo `assets/accueil-fond.jpg`, reprise de wipsee.fr, hébergée localement), accès rapide Candidature / Rendez-vous / E-learning (lien DEMANDES_ELEARNING_URL vers wipseeconnect.eu), projets de mobilité ouverts, liens « retrouver mon lien de suivi » et « portail interne ». Gabarit `demandes_public_debut` (barre publique : Accueil, Prendre rendez-vous, Candidater, E-learning ↗ ; logo → /accueil/).

## Adresses : accueil public à la racine, portail de l'équipe sous /equipe/ (v2.11.0, 21/12/2026)
- `https://portail.maison-europe-wipsee.fr/` = page d'atterrissage publique (`accueil/index.php`, servie par la réécriture du `.htaccess` racine ; `/accueil/` → 301 vers `/`). Bouton « Connexion équipe » dans la barre publique → `/equipe/`.
- **Tout le portail de l'équipe est sous `/equipe/`** : `/equipe/` (grille, `index.php`), `/equipe/docs/`, `/equipe/newsletters/`, `/equipe/badges/`, `/equipe/demandes/`, `/equipe/admin/…`, `/equipe/profile/`. Pas de déplacement de fichiers : le `.htaccess` racine réécrit `equipe/(.+)` → `$1` (les `.htaccess` des dossiers s'appliquent ensuite, ex. slug des docs).
- Anciennes adresses (`/docs/…`, `/admin/…`, `/badges/`, `/newsletters/`, `/demandes/`, `/profile/`, `/index.php`) → 301 vers `/equipe/…` (`.htaccess` de chaque dossier, condition `REDIRECT_STATUS` vide pour ne pas boucler). `/?logout=1` et `/?drive=` → `/equipe/`.
- **Restent hors /equipe/** (adresses publiques ou signées, ne pas changer) : `/rdv/`, `/candidature/…`, `/badges/v/` et `/badges/r/` (QR, LinkedIn), `*/media.php` (photos signées des newsletters), `/newsletters/api/` (retour n8n), `/api/`, `/sso/` (URI de redirection Keycloak inchangées), `/assets/`.
- Liens internes : toujours écrire `/equipe/…` ; `portal_url_equipe()` corrige les URL de tuiles et liens de barre enregistrés avant la v2.11.0 (`data/links.json`, `data/nav.json`).

## Info pack, offre publiée, notifications à la personne référente (v2.12.0, 21/12/2026)
- **Info pack** : colonne `lieux.infopack_url` (ajoutée automatiquement par `demandes_db()`, URL http(s) validée par `demandes_url_web`), saisie dans `/equipe/demandes/lieux.php`. Affichée sur l'accueil public (bouton « Info pack ↗ »), dans le formulaire mobilité (sous le choix du projet), sur la page de suivi, dans l'accusé de réception et dans la fiche équipe.
- **Offre publiée** : `demandes_champs_offre()` ajoute à toutes les candidatures (mobilité, stage, service civique, bénévolat) `offre_publiee` (oui/non, obligatoire) + `offre_reference` (lien ou intitulé, facultatif, affiché si oui). Visible dans la fiche, l'export CSV et la notification.
- **Notifications des démarches du public** (`demandes_destinataires_notif($d)`) : demande non attribuée → `DEMANDES_NOTIF_EMAILS` (contact@maison-europe-wipsee.fr) ; attribuée → uniquement la personne référente (`suivi_par`). Concerne la nouvelle demande et **chaque dépôt de pièces** (« Nouveau dépôt » ou « Pièces déposées » si complet). À l'attribution, mail « Une demande vous est attribuée » à la personne (pas si elle se l'attribue elle-même). Chaque envoi ou échec est tracé dans l'historique avec ses destinataires.

## Recherche « avec l'IA » retirée (v2.13.0, 21/12/2026)
- Supprimés à la demande : boutons « Rechercher avec <IA> », bouton « Mon IA préférée » (accueil) et étoile IA de l'en-tête, réglage « Mon IA préférée » du profil, `portal_ai_providers()` / `portal_user_ai()`. La barre centrale cherche les applications, les documents (base interne + Drive) et propose Google.
- `data/user_prefs.json` reste utilisé pour les préférences simples (`drive_invite_off`) ; l'ancienne clé `preferred_ai` y est ignorée. La tuile « Wips'IA » de la grille (application) n'est pas concernée.
- **v2.13.1** : le bouton « Rechercher avec Google » n'existe plus que dans la liste déroulante de la recherche (retiré sous la barre et dans le bloc « aucune application ») ; Genre des candidatures = Homme / Femme / Autre (`autre`) / Je ne souhaite pas répondre (`nsp`, clé conservée pour les réponses existantes).

## Application installable — PWA (v2.14.0, 23/12/2026)
- `manifest.webmanifest` (racine, `id`/`start_url` = `/equipe/`, `scope` = `/` pour que la connexion `/sso/` reste dans la fenêtre de l'application, raccourcis Documents / Demandes / Newsletters), icônes `assets/pwa/` (any + maskable 192/512, `apple-touch-icon.png` 180, générées depuis `wipsee-logo-couleur.png` du design system).
- `sw.js` (racine, portée `/`) : **aucune page, API ni média mis en cache** (données personnelles, postes partagés) ; navigations = réseau seul, repli sur `hors-ligne.html` (précachée) ; cache « stale-while-revalidate » uniquement pour `/assets/` et le design system jsDelivr. Changer la constante `VERSION` de `sw.js` à chaque version qui touche aux assets précachés (purge des anciens caches à l'activation).
- `portal_render_head($titre, $extra, $pwa = true)` ajoute `portal_pwa_head()` (manifeste, theme-color #538584, balises Apple, enregistrement du SW, capture de `beforeinstallprompt` dans `window.wipInstallation` + évènement `wip-installable`). Les gabarits publics (`demandes_public_debut`, `badges_public_debut`) passent `false` : pas d'installation proposée au public.
- `.htaccess` racine : type MIME `application/manifest+json`, `Cache-Control: no-cache` sur `sw.js`, le manifeste et la page hors connexion.
- Profil (`/equipe/profile/#application`) : carte « Installer le portail comme une application » (bouton natif quand le navigateur le propose, sinon marche à suivre Chrome/Edge, Android, iPhone, Mac Safari).
