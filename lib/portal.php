<?php
// ============================================================
//  Librairie commune — Portail interne Wipsee (v2.0.0)
//  Session, droits admin, gestion de la grille JSON, icônes SVG
// ============================================================

require_once dirname(__DIR__) . '/config.php';
require_once __DIR__ . '/acl.php';

function portal_start_session(): void
{
    if (session_status() === PHP_SESSION_NONE) {
        $secure = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
            || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
        session_set_cookie_params([
            'lifetime' => 0,
            'path'     => '/',
            'secure'   => $secure,
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
        session_start();
    }
}

function portal_user(): ?array
{
    portal_start_session();
    if (!isset($_SESSION['user']) || !is_array($_SESSION['user'])) {
        return null;
    }
    $ttl = defined('SESSION_TTL') ? (int) SESSION_TTL : 28800;
    if (!empty($_SESSION['user']['logged_at']) && (time() - (int) $_SESSION['user']['logged_at'] > $ttl)) {
        unset($_SESSION['user']);
        return null;
    }
    return $_SESSION['user'];
}

function portal_require_auth(string $redirect = '/equipe/'): array
{
    $user = portal_user();
    if (!$user) {
        header('Location: ' . SSO_LOGIN_URL . '?redirect=' . urlencode($redirect));
        exit;
    }
    return $user;
}

function portal_is_admin(?array $user): bool
{
    if (!$user) {
        return false;
    }
    if (!empty($user['google_is_admin'])) {
        return true;
    }
    $adminEmails = defined('ADMIN_EMAILS') ? array_map('mb_strtolower', ADMIN_EMAILS) : [];
    $email = mb_strtolower((string) ($user['email'] ?? ''));
    if ($email !== '' && in_array($email, $adminEmails, true)) {
        return true;
    }

    $adminRoles = defined('ADMIN_ROLES') ? ADMIN_ROLES : ['admin', 'google-admin', 'portail-admin'];
    $userRoles  = array_merge($user['roles'] ?? [], $user['groups'] ?? []);
    foreach ($adminRoles as $r) {
        if (in_array($r, $userRoles, true)) {
            return true;
        }
    }
    return false;
}

// ── Préférences utilisateur (IA préférée par défaut : Gemini) ──

function portal_ai_providers(): array
{
    return [
        'gemini' => [
            'id'         => 'gemini',
            'name'       => 'Gemini',
            'desc'       => 'L’assistant IA de Google Workspace (par défaut)',
            'url'        => 'https://gemini.google.com/app',
            'search_url' => 'https://www.google.com/search?udm=50&q=',
            'supports_q' => true,
            'color'      => 'bleu',
        ],
        'claude' => [
            'id'         => 'claude',
            'name'       => 'Claude',
            'desc'       => 'L’assistant IA d’Anthropic (rédaction, analyse, code)',
            'url'        => 'https://claude.ai/new',
            'search_url' => 'https://claude.ai/new?q=',
            'supports_q' => true,
            'color'      => 'jaune',
        ],
        'wipsia' => [
            'id'         => 'wipsia',
            'name'       => "Wips'IA",
            'desc'       => 'L’assistant IA interne hébergé pour Wipsee',
            'url'        => 'https://ia.maison-europe-wipsee.fr/',
            'search_url' => 'https://ia.maison-europe-wipsee.fr/?q=',
            'supports_q' => true,
            'color'      => 'rose',
        ],
        'chatgpt' => [
            'id'         => 'chatgpt',
            'name'       => 'ChatGPT',
            'desc'       => 'L’assistant IA d’OpenAI',
            'url'        => 'https://chatgpt.com/',
            'search_url' => 'https://chatgpt.com/?q=',
            'supports_q' => true,
            'color'      => 'vert',
        ],
    ];
}

function portal_prefs_file(): string
{
    return dirname(__DIR__) . '/data/user_prefs.json';
}

function portal_get_user_prefs(string $email): array
{
    $defaults = ['preferred_ai' => 'gemini'];
    $key = mb_strtolower(trim($email));
    if ($key === '') {
        return $defaults;
    }
    $file = portal_prefs_file();
    if (!is_file($file)) {
        return $defaults;
    }
    $all = json_decode((string) file_get_contents($file), true);
    if (!is_array($all) || empty($all[$key]) || !is_array($all[$key])) {
        return $defaults;
    }
    $prefs = array_merge($defaults, $all[$key]);
    if (!isset(portal_ai_providers()[$prefs['preferred_ai']])) {
        $prefs['preferred_ai'] = 'gemini';
    }
    return $prefs;
}

function portal_save_user_prefs(string $email, array $prefs): bool
{
    $key = mb_strtolower(trim($email));
    if ($key === '') {
        return false;
    }
    $file = portal_prefs_file();
    $dir  = dirname($file);
    if (!is_dir($dir)) {
        @mkdir($dir, 0750, true);
    }
    $all = is_file($file) ? (json_decode((string) file_get_contents($file), true) ?: []) : [];
    $providers = portal_ai_providers();
    $ai = (string) ($prefs['preferred_ai'] ?? 'gemini');
    if (!isset($providers[$ai])) {
        $ai = 'gemini';
    }
    $all[$key] = array_merge(is_array($all[$key] ?? null) ? $all[$key] : [], ['preferred_ai' => $ai, 'updated_at' => time()]);
    return file_put_contents(
        $file,
        json_encode($all, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        LOCK_EX
    ) !== false;
}

/** Enregistre une préférence simple (ex. drive_invite_off) sans toucher aux autres. */
function portal_set_user_pref(string $email, string $name, $value): bool
{
    $key = mb_strtolower(trim($email));
    if ($key === '') {
        return false;
    }
    $file = portal_prefs_file();
    $all  = is_file($file) ? (json_decode((string) file_get_contents($file), true) ?: []) : [];
    $all[$key] = array_merge(is_array($all[$key] ?? null) ? $all[$key] : [], [$name => $value, 'updated_at' => time()]);
    return file_put_contents(
        $file,
        json_encode($all, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        LOCK_EX
    ) !== false;
}

function portal_user_ai(array $user): array
{
    $providers = portal_ai_providers();
    $prefs     = portal_get_user_prefs((string) ($user['email'] ?? $user['username'] ?? ''));
    return $providers[$prefs['preferred_ai']] ?? $providers['gemini'];
}

/** Gestion des badges : admins du portail + BADGES_GESTION_ROLES (voir lib/badges.php). */
function portal_peut_gerer_badges(?array $user): bool
{
    if (!$user) {
        return false;
    }
    if (portal_is_admin($user)) {
        return true;
    }
    return acl_autorise('badges.gerer', $user);   // règle : /admin/acces.php (défaut BADGES_GESTION_ROLES)
}

function portal_require_admin(string $redirect = '/equipe/admin/links.php'): array
{
    $user = portal_require_auth($redirect);
    if (!portal_is_admin($user)) {
        http_response_code(403);
        echo '<!doctype html><html lang="fr"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">'
           . '<title>Accès refusé — ' . htmlspecialchars(APP_SHORT) . '</title>'
           . '<link rel="stylesheet" href="' . htmlspecialchars(WIPSEE_DS_CDN) . '/css/tokens.css">'
           . '<link rel="stylesheet" href="' . htmlspecialchars(WIPSEE_DS_CDN) . '/css/wipsee.css">'
           . '<link rel="stylesheet" href="/assets/portail.css">'
           . '</head><body class="wp-page-center"><div class="wip-card wip-card--pole" style="--pole-color:var(--danger);max-width:440px;width:100%;text-align:center;">'
           . '<p class="wip-card__eyebrow" style="color:var(--danger);">403 · Accès restreint</p>'
           . '<h1 class="wip-card__title">Accès réservé aux administrateurs</h1>'
           . '<p class="wip-card__excerpt">Votre compte (' . htmlspecialchars($user['email'] ?? '') . ') ne dispose pas des droits d’administration du portail.</p>'
           . '<div style="margin-top:12px;"><a href="/equipe/" class="wip-btn wip-btn--primary">Retour au portail</a></div>'
           . '</div></body></html>';
        exit;
    }
    return $user;
}

function portal_csrf_token(string $key = 'portal_csrf'): string
{
    portal_start_session();
    if (empty($_SESSION[$key])) {
        $_SESSION[$key] = bin2hex(random_bytes(16));
    }
    return $_SESSION[$key];
}

function portal_links_file(): string
{
    return dirname(__DIR__) . '/data/links.json';
}

function portal_load_links(): array
{
    $file = portal_links_file();
    if (is_file($file)) {
        $data = json_decode((string) file_get_contents($file), true);
        if (is_array($data) && count($data) > 0) {
            return array_map(fn ($l) => ['url' => portal_url_equipe((string) ($l['url'] ?? ''))] + $l, array_values($data));
        }
    }
    return defined('PORTAL_LINKS') ? PORTAL_LINKS : [];
}

/** Adresses internes d'avant la v2.11.0 (/docs/, /admin/…) → /equipe/… (évite un détour 301). */
function portal_url_equipe(string $url): string
{
    return preg_match('#^/(docs|badges|newsletters|demandes|admin|profile)(/|$)#', $url)
        && !preg_match('#^/(docs|newsletters|badges)/media\.php|^/badges/[vr]/|^/newsletters/api/#', $url)
        ? '/equipe' . $url : $url;
}

// ── Applications du portail (modules) ──
//  Règle (21/12/2026) : chaque application ajoutée au portail va dans la GRILLE, pas dans la barre de navigation.
//  Une tuile qui pointe vers un module n'est visible que pour qui a son droit (en plus de sa propre visibilité).
//  À la première visite après l'ajout d'un module, sa tuile est ajoutée une fois à la grille
//  (mémorisé dans data/modules-grille.json : une tuile retirée par un admin ne revient pas).

function portal_modules(): array
{
    $t = fn (string $label, string $icon, string $desc) => ['categorie' => 'Outils internes Wipsee', 'label' => $label, 'icon' => $icon, 'color' => 'jaune', 'badge' => 'Portail', 'description' => $desc, 'new_tab' => false];
    return [
        'documents'   => ['chemin' => '/equipe/docs/',        'droit' => 'docs.lire',              'tuile' => $t('Base documentaire', 'book', 'Fiches pratiques et procédures internes')],
        'newsletters' => ['chemin' => '/equipe/newsletters/', 'droit' => 'newsletters.contribuer', 'tuile' => $t('Newsletters', 'kanban', 'Déposer textes et photos pour la WIPS’NEWS du mois')],
        'badges'      => ['chemin' => '/equipe/badges/',      'droit' => 'badges.gerer',           'tuile' => $t('Badges numériques', 'shield', 'Attribuer et vérifier les open badges Wipsee')],
        'demandes'    => ['chemin' => '/equipe/demandes/',    'droit' => 'demandes.traiter',       'tuile' => $t('Demandes du public', 'users', 'Demandes de rendez-vous et candidatures (mobilité, stage, service civique, bénévolat)')],
    ];
}

/** Module visé par l'adresse d'une tuile (chemin du portail, relatif ou absolu), sinon null. */
function portal_module_de_url(string $url): ?string
{
    $hote = parse_url($url, PHP_URL_HOST);
    if ($hote !== null && $hote !== parse_url(APP_URL, PHP_URL_HOST)) {
        return null;
    }
    $chemin = (string) parse_url($url, PHP_URL_PATH);
    if (!str_starts_with($chemin, '/equipe/')) {
        $chemin = '/equipe' . $chemin;   // anciennes adresses (avant v2.11.0) : /docs/, /newsletters/…
    }
    foreach (portal_modules() as $cle => $m) {
        if ($chemin === rtrim($m['chemin'], '/') || str_starts_with($chemin, $m['chemin'])) {
            return $cle;
        }
    }
    return null;
}

/** Ajoute une fois à la grille la tuile des modules qui n'y sont pas encore. */
function portal_modules_dans_grille(): void
{
    $f = dirname(__DIR__) . '/data/modules-grille.json';
    $faits = is_file($f) ? (json_decode((string) file_get_contents($f), true) ?: []) : [];
    $manquants = array_diff(array_keys(portal_modules()), $faits);
    if (!$manquants) {
        return;
    }
    $links = portal_load_links();
    $presents = array_filter(array_map(fn ($l) => portal_module_de_url((string) ($l['url'] ?? '')), $links));
    $ajout = false;
    foreach ($manquants as $cle) {
        if (!in_array($cle, $presents, true)) {
            $links[] = portal_modules()[$cle]['tuile'] + ['url' => portal_modules()[$cle]['chemin'], 'visible_pour' => 'tous'];
            $ajout = true;
        }
        $faits[] = $cle;
    }
    if (!$ajout || portal_save_links($links)) {
        @file_put_contents($f, json_encode(array_values(array_unique($faits))), LOCK_EX);
    }
}

/** Tuiles de la grille visibles par cet utilisateur (visibilité de la tuile + droit du module visé). */
function portal_links_visibles(array $user): array
{
    portal_modules_dans_grille();
    return array_values(array_filter(portal_load_links(), function ($l) use ($user) {
        $mod = portal_module_de_url((string) ($l['url'] ?? ''));
        if ($mod !== null && !acl_autorise(portal_modules()[$mod]['droit'], $user)) {
            return false;
        }
        return acl_regle_ok(acl_regle_visibilite($l), $user);
    }));
}

function portal_save_links(array $links): bool
{
    $file = portal_links_file();
    $dir  = dirname($file);
    if (!is_dir($dir)) {
        @mkdir($dir, 0750, true);
    }
    $clean = [];
    foreach (array_values($links) as $item) {
        $vis = acl_regle_visibilite($item);
        $clean[] = [
            'categorie'   => trim((string) ($item['categorie'] ?? 'Applications')),
            'label'       => trim((string) ($item['label'] ?? '')),
            'url'         => portal_url_equipe(trim((string) ($item['url'] ?? ''))),
            'icon'        => trim((string) ($item['icon'] ?? 'globe')),
            'color'       => in_array($item['color'] ?? 'bleu', ['bleu', 'jaune', 'vert', 'rose'], true) ? $item['color'] : 'bleu',
            'badge'       => trim((string) ($item['badge'] ?? '')),
            'description' => trim((string) ($item['description'] ?? '')),
            'new_tab'     => isset($item['new_tab']) ? (bool) $item['new_tab'] : true,
            // visibilité de la tuile : tous | admins | roles (+ roles / emails)
            'visible_pour' => $vis['mode'] === 'liste' ? 'roles' : $vis['mode'],
            'roles'        => $vis['roles'] ?? [],
            'emails'       => $vis['emails'] ?? [],
        ];
    }
    return file_put_contents(
        $file,
        json_encode($clean, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        LOCK_EX
    ) !== false;
}

function portal_color_var(string $color): string
{
    return match ($color) {
        'jaune' => 'var(--jaune-ocre)',
        'vert'  => 'var(--vert-olive)',
        'rose'  => 'var(--rose-corail)',
        default => 'var(--bleu-petrole)',
    };
}

function portal_badge_class(string $badge): string
{
    $b = mb_strtolower(trim($badge));
    return match ($b) {
        'google'  => 'wip-badge--info',
        'sso'     => 'wip-badge--succes',
        'interne' => 'wip-badge--avertissement',
        'nouveau' => 'wip-badge--danger',
        default   => 'wip-badge--neutre',
    };
}

function portal_initials(array $user): string
{
    $f = mb_substr(trim((string) ($user['firstname'] ?? '')), 0, 1);
    $l = mb_substr(trim((string) ($user['lastname'] ?? '')), 0, 1);
    $init = mb_strtoupper($f . $l);
    if ($init === '') {
        $init = mb_strtoupper(mb_substr((string) ($user['email'] ?? 'W'), 0, 2));
    }
    return $init;
}

function portal_greeting(): string
{
    $h = (int) date('G');
    if ($h >= 5 && $h < 12) {
        return 'Bonjour';
    }
    if ($h >= 12 && $h < 18) {
        return 'Bon après-midi';
    }
    return 'Bonsoir';
}

function portal_date_fr(): string
{
    $jours = ['Dimanche', 'Lundi', 'Mardi', 'Mercredi', 'Jeudi', 'Vendredi', 'Samedi'];
    $mois  = [1 => 'janvier', 'février', 'mars', 'avril', 'mai', 'juin', 'juillet', 'août', 'septembre', 'octobre', 'novembre', 'décembre'];
    return $jours[(int) date('w')] . ' ' . date('j') . ' ' . $mois[(int) date('n')] . ' ' . date('Y');
}

function portal_available_icons(): array
{
    return [
        'drive'    => 'Google Drive / Cloud',
        'folder'   => 'Dossier partagé',
        'mail'     => 'Messagerie / Gmail',
        'calendar' => 'Agenda / Calendrier',
        'video'    => 'Visioconférence / Meet',
        'doc'      => 'Documents / Docs & Sheets',
        'pen'      => 'Signature électronique',
        'key'      => 'Coffre-fort / Mots de passe',
        'sparkles' => 'Intelligence artificielle',
        'workflow' => 'Automatisations / n8n',
        'shield'   => 'Administration / Sécurité',
        'globe'    => 'Site web / Europe',
        'eu'       => 'Union européenne / Erasmus+',
        'kanban'   => 'Gestion de projet / Monday',
        'palette'  => 'Création graphique / Canva',
        'film'     => 'Vidéo / CapCut & TikTok',
        'camera'   => 'Photo / Instagram',
        'share'    => 'Réseaux sociaux / Facebook',
        'users'    => 'Équipe / Communauté',
        'book'     => 'Formations / Ressources',
        'send'     => 'Communication / Envoi',
        'heart'    => 'Associatif / Solidarité',
        'external' => 'Lien externe',
    ];
}

function portal_icon(string $name, int $size = 20): string
{
    $paths = [
        'drive'    => '<path d="M12 3l7.5 13H15L7.5 3H12z"/><path d="M7.5 3L3 11l4.5 8h4.5L7.5 11"/><path d="M7.5 19h12l2-3.5H9.5"/>',
        'folder'   => '<path d="M3 7a2 2 0 012-2h4l2 2h8a2 2 0 012 2v8a2 2 0 01-2 2H5a2 2 0 01-2-2V7z"/>',
        'mail'     => '<rect x="3" y="5" width="18" height="14" rx="2"/><path d="M3 7l9 6 9-6"/>',
        'calendar' => '<rect x="3" y="4" width="18" height="18" rx="2"/><path d="M16 2v4M8 2v4M3 10h18"/>',
        'video'    => '<rect x="2" y="6" width="14" height="12" rx="2"/><path d="M16 10l6-3v10l-6-3v-4z"/>',
        'doc'      => '<path d="M14 2H6a2 2 0 00-2 2v16a2 2 0 002 2h12a2 2 0 002-2V8z"/><polyline points="14 2 14 8 20 8"/><line x1="8" y1="13" x2="16" y2="13"/><line x1="8" y1="17" x2="13" y2="17"/>',
        'pen'      => '<path d="M12 20h9"/><path d="M16.5 3.5a2.121 2.121 0 013 3L7 19l-4 1 1-4L16.5 3.5z"/>',
        'key'      => '<circle cx="8" cy="15" r="4"/><path d="M11 12l9-9M17 6l3 3M14.5 8.5l2 2"/>',
        'sparkles' => '<path d="M12 3l1.9 5.1L19 10l-5.1 1.9L12 17l-1.9-5.1L5 10l5.1-1.9L12 3z"/><path d="M5 19l.7 1.8L7.5 21.5l-1.8.7L5 24l-.7-1.8-1.8-.7 1.8-.7L5 19z"/>',
        'star'     => '<polygon points="12 2 15.09 8.26 22 9.27 17 14.14 18.18 21.02 12 17.77 5.82 21.02 7 14.14 2 9.27 8.91 8.26 12 2"/>',
        'search'   => '<circle cx="11" cy="11" r="8"/><line x1="21" y1="21" x2="16.65" y2="16.65"/>',
        'workflow' => '<rect x="3" y="3" width="6" height="6" rx="1.5"/><rect x="15" y="3" width="6" height="6" rx="1.5"/><rect x="9" y="15" width="6" height="6" rx="1.5"/><path d="M6 9v3a2 2 0 002 2h8a2 2 0 002-2V9M12 14v1"/>',
        'shield'   => '<path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"/>',
        'globe'    => '<circle cx="12" cy="12" r="9"/><path d="M3.6 9h16.8M3.6 15h16.8"/><path d="M12 3a14 14 0 010 18M12 3a14 14 0 000 18"/>',
        'eu'       => '<circle cx="12" cy="12" r="9"/><circle cx="12" cy="6.5" r="0.8" fill="currentColor"/><circle cx="15.9" cy="8.1" r="0.8" fill="currentColor"/><circle cx="17.5" cy="12" r="0.8" fill="currentColor"/><circle cx="15.9" cy="15.9" r="0.8" fill="currentColor"/><circle cx="12" cy="17.5" r="0.8" fill="currentColor"/><circle cx="8.1" cy="15.9" r="0.8" fill="currentColor"/><circle cx="6.5" cy="12" r="0.8" fill="currentColor"/><circle cx="8.1" cy="8.1" r="0.8" fill="currentColor"/>',
        'kanban'   => '<rect x="3" y="4" width="18" height="16" rx="2"/><path d="M9 4v16M15 4v16M6 8v4M12 8v7M18 8v3"/>',
        'palette'  => '<path d="M12 21a9 9 0 110-18c4.97 0 9 3.58 9 8a4 4 0 01-4 4h-2a2 2 0 00-2 2 4 4 0 01-1 4z"/><circle cx="7.5" cy="10.5" r="1" fill="currentColor"/><circle cx="12" cy="7.5" r="1" fill="currentColor"/><circle cx="16.5" cy="10.5" r="1" fill="currentColor"/>',
        'film'     => '<rect x="2" y="4" width="20" height="16" rx="2"/><path d="M7 4v16M17 4v16M2 9h5M17 9h5M2 15h5M17 15h5M7 12h10"/>',
        'camera'   => '<rect x="3" y="3" width="18" height="18" rx="5"/><circle cx="12" cy="12" r="4"/><circle cx="17.5" cy="6.5" r="0.9" fill="currentColor"/>',
        'share'    => '<circle cx="18" cy="5" r="3"/><circle cx="6" cy="12" r="3"/><circle cx="18" cy="19" r="3"/><line x1="8.6" y1="13.5" x2="15.4" y2="17.5"/><line x1="15.4" y1="6.5" x2="8.6" y2="10.5"/>',
        'users'    => '<path d="M17 21v-2a4 4 0 00-4-4H5a4 4 0 00-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M23 21v-2a4 4 0 00-3-3.87"/><path d="M16 3.13a4 4 0 010 7.75"/>',
        'book'     => '<path d="M4 19.5A2.5 2.5 0 016.5 17H20"/><path d="M6.5 2H20v20H6.5A2.5 2.5 0 014 19.5v-15A2.5 2.5 0 016.5 2z"/>',
        'send'     => '<line x1="22" y1="2" x2="11" y2="13"/><polygon points="22 2 15 22 11 13 2 9 22 2"/>',
        'heart'    => '<path d="M20.84 4.61a5.5 5.5 0 00-7.78 0L12 5.67l-1.06-1.06a5.5 5.5 0 00-7.78 7.78L12 21.23l8.84-8.84a5.5 5.5 0 000-7.78z"/>',
        'external' => '<path d="M18 13v6a2 2 0 01-2 2H5a2 2 0 01-2-2V8a2 2 0 012-2h6"/><polyline points="15 3 21 3 21 9"/><line x1="10" y1="14" x2="21" y2="3"/>',
    ];
    $d = $paths[$name] ?? $paths['globe'];
    return '<svg xmlns="http://www.w3.org/2000/svg" width="' . $size . '" height="' . $size . '" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">' . $d . '</svg>';
}

/** Logo horizontal à fond transparent (celui du design system a un fond blanc opaque). Servi par le portail. */
function portal_logo_horizontal(bool $absolu = false): string
{
    return ($absolu ? rtrim(APP_URL, '/') : '') . '/assets/wipsee-logo-horizontal-transparent.png?v=' . rawurlencode(APP_VERSION);
}

function portal_render_head(string $title, string $extraHead = ''): void
{
    $fullTitle = htmlspecialchars($title . ' — ' . APP_SHORT);
    $cdn       = htmlspecialchars(WIPSEE_DS_CDN);
    $favicon   = htmlspecialchars(APP_LOGO_COULEUR);
    $ver       = htmlspecialchars(APP_VERSION);
    echo <<<HTML
<!doctype html>
<html lang="fr">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>{$fullTitle}</title>
  <link rel="icon" type="image/png" href="{$favicon}">
  <link rel="stylesheet" href="{$cdn}/css/tokens.css">
  <link rel="stylesheet" href="{$cdn}/css/wipsee.css">
  <link rel="stylesheet" href="/assets/portail.css?v={$ver}">
{$extraHead}
</head>
HTML;
}

// ── Barre de navigation (gérée dans /admin/links.php, stockée dans data/nav.json) ──
//  Entrées « intégrées » (pages du portail : adresse fixe, droit minimal non contournable) + liens libres.
//  visible_pour : 'tous' | 'admins' | 'roles' (+ roles: ['groupe:xxx', …]) ; affiche: false = masquée.

/** Entrées intégrées, dans l'ordre par défaut. « droit » = condition minimale, toujours appliquée. */
function portal_nav_integrees(): array
{
    return [
        'applications' => ['label' => 'Applications',  'url' => '/equipe/',             'actif' => 'home',        'droit' => null],
        'documents'    => ['label' => 'Documents',     'url' => '/equipe/docs/',              'actif' => 'docs',        'droit' => 'docs.lire'],
        'newsletters'  => ['label' => 'Newsletters',   'url' => '/equipe/newsletters/',       'actif' => 'newsletters', 'droit' => 'newsletters.contribuer'],
        'badges'       => ['label' => 'Badges',        'url' => '/equipe/badges/',            'actif' => 'badges',      'droit' => 'badges.gerer'],
        'drive'        => ['label' => 'Google Drive',  'url' => 'https://drive.google.com/drive/shared-drives', 'actif' => '', 'droit' => null, 'new_tab' => true],
        'gmail'        => ['label' => 'Gmail',         'url' => 'https://mail.google.com/', 'actif' => '',      'droit' => null, 'new_tab' => true],
        'grille'       => ['label' => 'Gérer la grille', 'url' => '/equipe/admin/links.php',  'actif' => 'links',       'droit' => 'admin', 'verrou' => true],
        'acces'        => ['label' => 'Droits d’accès', 'url' => '/equipe/admin/acces.php',   'actif' => 'acces',       'droit' => 'admin'],
        'connexions'   => ['label' => 'Connexions',    'url' => '/equipe/admin/security.php', 'actif' => 'security',    'droit' => 'admin'],
    ];
}

function portal_nav_file(): string
{
    return dirname(__DIR__) . '/data/nav.json';
}

/** Barre complète : réglages enregistrés + entrées intégrées manquantes (ajoutées à leur place par défaut). */
function portal_load_nav(): array
{
    $integ = portal_nav_integrees();
    $saved = is_file(portal_nav_file()) ? json_decode((string) file_get_contents(portal_nav_file()), true) : null;
    $out = [];
    $vus = [];
    foreach (is_array($saved) ? $saved : [] as $it) {
        $cle = (string) ($it['cle'] ?? '');
        if ($cle !== '' && !isset($integ[$cle])) {
            continue;   // entrée intégrée disparue du code
        }
        if ($cle !== '') {
            $vus[$cle] = true;
        }
        $out[] = portal_nav_normaliser($it);
    }
    $pos = 0;
    foreach ($integ as $cle => $d) {
        if (!isset($vus[$cle])) {
            array_splice($out, min($pos, count($out)), 0, [portal_nav_normaliser(['cle' => $cle])]);
        }
        $pos++;
    }
    return $out;
}

function portal_nav_normaliser(array $it): array
{
    $integ = portal_nav_integrees();
    $cle = (string) ($it['cle'] ?? '');
    $d = $integ[$cle] ?? null;
    $vp = in_array($it['visible_pour'] ?? 'tous', ['tous', 'admins', 'roles'], true) ? ($it['visible_pour'] ?? 'tous') : 'tous';
    $roles = array_values(array_filter(array_map(fn ($r) => mb_strtolower(trim((string) $r)), (array) ($it['roles'] ?? [])), fn ($r) => $r !== ''));
    $emails = array_values(array_filter(array_map(fn ($r) => mb_strtolower(trim((string) $r)), (array) ($it['emails'] ?? [])), fn ($r) => filter_var($r, FILTER_VALIDATE_EMAIL)));
    $r = [
        'cle'          => $d ? $cle : '',
        'label'        => mb_substr(trim((string) ($it['label'] ?? '')), 0, 40) ?: ($d['label'] ?? 'Lien'),
        'url'          => $d ? $d['url'] : portal_url_equipe(trim((string) ($it['url'] ?? ''))),
        'new_tab'      => $d ? !empty($d['new_tab']) : (bool) ($it['new_tab'] ?? true),
        'affiche'      => !empty($d['verrou']) ? true : (bool) ($it['affiche'] ?? true),
        'visible_pour' => $vp === 'roles' && !$roles && !$emails ? 'tous' : $vp,
        'roles'        => $roles,
        'emails'       => $emails,
    ];
    return $r;
}

function portal_save_nav(array $items): bool
{
    $file = portal_nav_file();
    if (!is_dir(dirname($file))) {
        @mkdir(dirname($file), 0750, true);
    }
    $clean = array_map(function ($it) {
        $n = portal_nav_normaliser($it);
        if ($n['cle'] !== '') {
            unset($n['url'], $n['new_tab']);   // adresse fixée par le code
        }
        return $n;
    }, array_values($items));
    return file_put_contents($file, json_encode($clean, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), LOCK_EX) !== false;
}

/** L'entrée est-elle visible pour cet utilisateur ? (droit minimal intégré + réglage de visibilité) */
function portal_nav_visible(array $it, array $user): bool
{
    $d = portal_nav_integrees()[$it['cle']] ?? null;
    if ($d && $d['droit'] === 'admin' && !portal_is_admin($user)) {
        return false;
    }
    if ($d && $d['droit'] && $d['droit'] !== 'admin' && !acl_autorise($d['droit'], $user)) {
        return false;   // la page elle-même serait refusée
    }
    return $it['affiche'] && acl_regle_ok(acl_regle_visibilite($it), $user);
}

function portal_render_header(array $user, string $active = 'home'): void
{
    $isAdmin  = portal_is_admin($user);
    $ai       = portal_user_ai($user);
    $logo     = htmlspecialchars(portal_logo_horizontal());
    $appName  = htmlspecialchars(APP_NAME);
    $fullName = htmlspecialchars(trim(($user['firstname'] ?? '') . ' ' . ($user['lastname'] ?? '')) ?: ($user['email'] ?? 'Membre'));
    $inits    = htmlspecialchars(portal_initials($user));

    $profCls  = $active === 'profile'  ? ' wip-nav__link--active' : '';

    echo '<header class="wip-header wp-header">';
    echo '  <div class="wp-header__inner">';
    echo '    <a class="wip-header__logo" href="/equipe/" aria-label="Accueil ' . $appName . '">';
    echo '      <img src="' . $logo . '" alt="' . $appName . '">';
    echo '      <span class="wp-header__tag">Portail interne</span>';
    echo '    </a>';

    echo '    <nav class="wip-nav" aria-label="Navigation principale">';
    $integ = portal_nav_integrees();
    foreach (portal_load_nav() as $it) {
        if (!portal_nav_visible($it, $user)) {
            continue;
        }
        $actif = $it['cle'] !== '' && $integ[$it['cle']]['actif'] !== '' && $integ[$it['cle']]['actif'] === $active;
        echo '      <a class="wip-nav__link' . ($actif ? ' wip-nav__link--active' : '') . '" href="' . htmlspecialchars($it['url']) . '"'
            . ($it['new_tab'] ? ' target="_blank" rel="noopener noreferrer"' : '') . ($actif ? ' aria-current="page"' : '') . '>' . htmlspecialchars($it['label']) . '</a>';
    }
    echo '    </nav>';

    echo '    <div class="wip-header__actions">';
    echo '      <a href="' . htmlspecialchars($ai['url']) . '" target="_blank" rel="noopener noreferrer" class="wp-ai-star-btn" title="Ouvrir mon IA préférée : ' . htmlspecialchars($ai['name']) . '">';
    echo '        ' . portal_icon('star', 16) . '<span>' . htmlspecialchars($ai['name']) . '</span>';
    echo '      </a>';
    echo '      <a href="/equipe/profile/" class="wp-user-chip' . $profCls . '" title="Voir mon profil et mes préférences">';
    echo '        <span class="wp-user-chip__avatar">' . $inits . '</span>';
    echo '        <span class="wp-user-chip__name">' . $fullName . '</span>';
    echo '      </a>';
    echo '      <a href="/equipe/?logout=1" class="wip-btn wip-btn--secondary wip-btn--sm">Déconnexion</a>';
    echo '      <button class="wip-nav-toggle" type="button" aria-label="Ouvrir le menu" aria-expanded="false">';
    echo '        <svg width="18" height="18" viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"><path d="M2 4h12M2 8h12M2 12h12"/></svg>';
    echo '      </button>';
    echo '    </div>';
    echo '  </div>';
    echo '</header>';
    // Barre réglable (longueur variable) : repli dans ☰ dès qu'elle déborde, quelle que soit la largeur
    echo '<script>(function(){var h=document.currentScript.previousElementSibling,n=h&&h.querySelector(".wip-nav"),i=h&&h.querySelector(".wp-header__inner");if(!n||!i)return;'
        . 'function f(){h.classList.remove("wp-header--replie");if(getComputedStyle(n).display==="none")return;if(i.scrollWidth>i.clientWidth+1||n.scrollWidth>n.clientWidth+1)h.classList.add("wp-header--replie");}'
        . 'f();addEventListener("resize",f);if(document.fonts)document.fonts.ready.then(f);})();</script>';
}

function portal_render_footer(): void
{
    $year = date('Y');
    $ver  = htmlspecialchars(APP_VERSION);
    $cdn  = htmlspecialchars(WIPSEE_DS_CDN);
    echo <<<HTML
<footer class="wp-footer">
  <div class="wp-footer__inner">
    <span>© {$year} Maison de l’Europe des Landes — Wipsee · Portail interne</span>
    <span>Authentification SSO <strong>wipsee-interne</strong> · v{$ver}</span>
  </div>
</footer>
<script src="{$cdn}/js/wipsee.js"></script>
HTML;
}
