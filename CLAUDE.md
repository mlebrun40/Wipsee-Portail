# Portail interne Wipsee — v2.6.0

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
- Génération WIPS'NEWS : bouton (gestionnaires) → `nl_lancer_generation` POSTe le contenu au webhook n8n `NEWSLETTERS_GENERATION_WEBHOOK` (en-tête `X-Wipsee-Cle` = `NEWSLETTERS_GENERATION_CLE`) ; workflow n8n `NewsletterWips01` « WIPS'NEWS — génération IA (portail) » sur coeur-01 : OVHcloud AI Endpoints DeepSeek V4.1 Flash (secours Qwen3.5) → JSON → mise en page HTML d'e-mail d'après le modèle Canva DAHdRhrcg8E → POST `/newsletters/api/generation.php` (même clé + jeton à usage unique, table `generations`). Résultat : `/newsletters/generation.php?id=` (aperçu, copier le HTML, télécharger, version texte). En cours > 15 min = échec.
- Photos dans la newsletter générée : URL publiques signées `media.php?f=…&s=<hmac>` (clé de génération) — sans connexion uniquement avec signature valide.
- Canva : le modèle est un design « email » sans champs de données → pas d'autoremplissage possible par l'API (il faut un Brand Template avec champs, offre Canva Enterprise). La mise en page est reproduite en HTML dans n8n.
