<?php
// ============================================================
//  Newsletters — équipe, mails et génération IA (v2.6.0, 21/12/2026)
//
//  - Annuaire : membres des groupes Keycloak NEWSLETTERS_EQUIPE_GROUPES, lus par le client à compte de
//    service NEWSLETTERS_ANNUAIRE_CLIENT_ID (lecture seule), mis en cache 1 h dans data/newsletters/equipe.json.
//  - Mails (PHPMailer, mêmes réglages SMTP que les badges) : annonce d'ouverture, rappel automatique
//    NEWSLETTERS_RAPPEL_JOURS jours avant la date limite (aux personnes sans contribution), relances individuelles.
//    Chaque envoi est tracé dans la table `envois`.
//  - Génération WIPS'NEWS : le portail POSTe le contenu de l'édition au webhook n8n
//    (NEWSLETTERS_GENERATION_WEBHOOK, en-tête X-Wipsee-Cle) ; n8n répond aussitôt, fait rédiger l'IA,
//    met en page puis renvoie le résultat à /newsletters/api/generation.php (même clé + jeton à usage unique).
// ============================================================

use PHPMailer\PHPMailer\PHPMailer;

const NL_EMETTEUR = "Maison de l'Europe des Landes Wipsee";
const NL_GENERATION_DELAI = 15 * 60;   // au-delà, une génération « en cours » est considérée comme perdue

// ── Annuaire de l'équipe (Keycloak) ──────────────────────────

/** @return array<string, array{email:string, prenom:string, nom:string}> indexé par e-mail (minuscules), trié par prénom */
function nl_equipe(bool $forcer = false, ?string &$erreur = null): array
{
    $cache = nl_dir() . '/equipe.json';
    $lu = is_file($cache) ? json_decode((string) file_get_contents($cache), true) : null;
    if (!$forcer && is_array($lu) && ($lu['le'] ?? 0) > time() - 3600) {
        return $lu['membres'];
    }
    try {
        $membres = nl_equipe_keycloak();
        file_put_contents($cache, json_encode(['le' => time(), 'membres' => $membres], JSON_UNESCAPED_UNICODE), LOCK_EX);
        return $membres;
    } catch (Throwable $ex) {
        $erreur = $ex->getMessage();
        error_log('newsletters : annuaire Keycloak indisponible : ' . $erreur);
        return is_array($lu) ? $lu['membres'] : [];
    }
}

/** Accès en lecture à l'annuaire Keycloak (client portail-wipsee-annuaire) : [url admin du royaume, en-têtes]. */
function nl_keycloak_admin(): array
{
    $secret = defined('NEWSLETTERS_ANNUAIRE_SECRET') ? NEWSLETTERS_ANNUAIRE_SECRET : '';
    if ($secret === '') {
        throw new RuntimeException('annuaire non configuré (NEWSLETTERS_ANNUAIRE_SECRET)');
    }
    $tok = nl_http('POST', OIDC_TOKEN_URL, http_build_query([
        'grant_type'    => 'client_credentials',
        'client_id'     => defined('NEWSLETTERS_ANNUAIRE_CLIENT_ID') ? NEWSLETTERS_ANNUAIRE_CLIENT_ID : 'portail-wipsee-annuaire',
        'client_secret' => $secret,
    ]), ['Content-Type: application/x-www-form-urlencoded']);
    $jeton = $tok['access_token'] ?? '';
    if ($jeton === '') {
        throw new RuntimeException('jeton Keycloak refusé');
    }
    return [str_replace('/realms/', '/admin/realms/', OIDC_ISSUER), ['Authorization: Bearer ' . $jeton]];
}

function nl_equipe_keycloak(): array
{
    [$admin, $h] = nl_keycloak_admin();
    $groupes = defined('NEWSLETTERS_EQUIPE_GROUPES') ? NEWSLETTERS_EQUIPE_GROUPES : ['Personnes travaillant chez Wipsee'];
    $membres = [];
    foreach ($groupes as $nomGroupe) {
        $trouves = nl_http('GET', $admin . '/groups?exact=true&briefRepresentation=true&search=' . rawurlencode($nomGroupe), null, $h);
        $g = array_values(array_filter($trouves, fn ($x) => ($x['name'] ?? '') === $nomGroupe))[0] ?? null;
        if (!$g) {
            throw new RuntimeException('groupe Keycloak introuvable : ' . $nomGroupe);
        }
        foreach (nl_http('GET', $admin . '/groups/' . rawurlencode($g['id']) . '/members?max=1000&briefRepresentation=true', null, $h) as $u) {
            $email = mb_strtolower(trim((string) ($u['email'] ?? '')));
            if ($email === '' || empty($u['enabled']) || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
                continue;
            }
            $membres[$email] = ['email' => $email, 'prenom' => trim((string) ($u['firstName'] ?? '')), 'nom' => trim((string) ($u['lastName'] ?? ''))];
        }
    }
    uasort($membres, fn ($a, $b) => strcoll(nl_nom_membre($a), nl_nom_membre($b)));
    return $membres;
}

function nl_nom_membre(array $m): string
{
    $n = trim($m['prenom'] . ' ' . $m['nom']);
    return $n !== '' ? $n : $m['email'];
}

/** Petite requête HTTP JSON (curl). Lève une exception si le code n'est pas 2xx. */
function nl_http(string $methode, string $url, ?string $corps, array $entetes = [], int $delai = 15): array
{
    $c = curl_init($url);
    curl_setopt_array($c, [
        CURLOPT_CUSTOMREQUEST  => $methode,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => $delai,
        CURLOPT_CONNECTTIMEOUT => 8,
        CURLOPT_HTTPHEADER     => array_merge(['Accept: application/json'], $entetes),
    ]);
    if ($corps !== null) {
        curl_setopt($c, CURLOPT_POSTFIELDS, $corps);
    }
    $rep = curl_exec($c);
    $code = (int) curl_getinfo($c, CURLINFO_RESPONSE_CODE);
    $err = curl_error($c);
    curl_close($c);
    if ($rep === false) {
        throw new RuntimeException('connexion impossible (' . $err . ')');
    }
    if ($code < 200 || $code >= 300) {
        throw new RuntimeException('réponse HTTP ' . $code);
    }
    $j = json_decode((string) $rep, true);
    return is_array($j) ? $j : [];
}

// ── Contributions et envois ──────────────────────────────────

/** Nombre de contributions par e-mail (minuscules) pour une édition. */
function nl_contributions_par_personne(int $editionId): array
{
    $q = nl_db()->prepare('SELECT LOWER(x.auteur) AS email, COUNT(*) AS n FROM elements x JOIN projets p ON p.id = x.projet_id WHERE p.edition_id = ? GROUP BY LOWER(x.auteur)');
    $q->execute([$editionId]);
    return array_map('intval', array_column($q->fetchAll(), 'n', 'email'));
}

/** L'équipe + les personnes hors équipe qui ont contribué à l'édition (indexé par e-mail). */
function nl_personnes_edition(int $editionId, array $equipe): array
{
    $q = nl_db()->prepare('SELECT LOWER(x.auteur) AS email, MAX(x.auteur_nom) AS nom FROM elements x JOIN projets p ON p.id = x.projet_id WHERE p.edition_id = ? AND x.auteur <> \'\' GROUP BY LOWER(x.auteur)');
    $q->execute([$editionId]);
    foreach ($q->fetchAll() as $c) {
        if (!isset($equipe[$c['email']]) && filter_var($c['email'], FILTER_VALIDATE_EMAIL)) {
            $parts = explode(' ', (string) $c['nom'], 2);
            $equipe[$c['email']] = ['email' => $c['email'], 'prenom' => $parts[0] !== $c['email'] ? $parts[0] : '', 'nom' => $parts[1] ?? ''];
        }
    }
    return $equipe;
}

/** Dernier envoi réussi (et nombre de relances) par e-mail pour une édition. */
function nl_envois_par_personne(int $editionId): array
{
    $q = nl_db()->prepare('SELECT * FROM envois WHERE edition_id = ? ORDER BY id');
    $q->execute([$editionId]);
    $r = [];
    foreach ($q->fetchAll() as $x) {
        $k = mb_strtolower($x['email']);
        $r[$k] ??= ['dernier' => null, 'relances' => 0, 'erreur' => null];
        if ($x['erreur'] === null) {
            $r[$k]['dernier'] = $x;
            $r[$k]['erreur'] = null;
            $r[$k]['relances'] += $x['type'] === 'relance' ? 1 : 0;
        } else {
            $r[$k]['erreur'] = $x;
        }
    }
    return $r;
}

/** URL de l'édition sur le portail. */
function nl_url_edition(int $id): string
{
    return rtrim(APP_URL, '/') . '/equipe/newsletters/edition.php?id=' . $id;
}

/**
 * Prépare le mail. $type : ouverture | rappel | relance.
 * @return array{0:string,1:string,2:string} [objet, html, texte]
 */
function nl_mail_contenu(string $type, array $edition, array $membre, string $message = '', string $expediteur = '', int $dejaDeposees = 0): array
{
    $e = fn ($s) => htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8');
    $titre = nl_edition_titre($edition);
    $mois = NL_MOIS[(int) substr($edition['mois'], 5, 2)] . ' ' . substr($edition['mois'], 0, 4);
    $limite = $edition['date_limite'] ? nl_date_fr($edition['date_limite']) : '';
    $salut = $membre['prenom'] !== '' ? 'Bonjour ' . $membre['prenom'] . ',' : 'Bonjour,';
    $url = nl_url_edition((int) $edition['id']);

    switch ($type) {
        case 'ouverture':
            $objet = 'Newsletter de ' . $mois . ' : vos contributions sont attendues';
            $intro = 'L’édition <strong>' . $e($titre) . '</strong> est ouverte sur le portail. Déposez-y, projet par projet, ce que vous voulez voir dans la newsletter : textes, photos, liens.';
            $introT = 'L\'édition « ' . $titre . ' » est ouverte sur le portail. Déposez-y, projet par projet, ce que vous voulez voir dans la newsletter : textes, photos, liens.';
            break;
        case 'rappel':
            $objet = 'Rappel : newsletter de ' . $mois . ($limite ? ' — contributions jusqu’au ' . $limite : '');
            $intro = 'Petit rappel : les contributions pour <strong>' . $e($titre) . '</strong> se terminent ' . ($limite ? 'le <strong>' . $e($limite) . '</strong>' : 'bientôt') . '. Nous n’avons encore rien reçu de votre part : une actualité, une photo ou un lien suffit.';
            $introT = 'Petit rappel : les contributions pour « ' . $titre . ' » se terminent ' . ($limite ? 'le ' . $limite : 'bientôt') . '. Nous n\'avons encore rien reçu de votre part : une actualité, une photo ou un lien suffit.';
            break;
        default:
            $objet = ($expediteur !== '' ? $expediteur . ' vous relance' : 'Relance') . ' : newsletter de ' . $mois;
            $intro = ($dejaDeposees > 0
                ? 'Merci pour vos ' . $dejaDeposees . ' contribution' . ($dejaDeposees > 1 ? 's' : '') . ' à <strong>' . $e($titre) . '</strong> ! '
                : 'Nous attendons votre contribution à <strong>' . $e($titre) . '</strong>. ')
                . ($limite ? 'Les contributions se terminent le <strong>' . $e($limite) . '</strong>.' : '');
            $introT = ($dejaDeposees > 0 ? 'Merci pour vos ' . $dejaDeposees . ' contribution(s) à « ' . $titre . ' » ! ' : 'Nous attendons votre contribution à « ' . $titre . ' ». ')
                . ($limite ? 'Les contributions se terminent le ' . $limite . '.' : '');
    }

    $blocMessage = '';
    $messageT = '';
    if (trim($message) !== '') {
        $blocMessage = '<div style="background:#FBF6EA;border-left:4px solid #D7AA31;border-radius:6px;padding:14px 18px;margin:0 0 22px;color:#1E2B2A;font-size:15px;line-height:1.55;">'
            . nl2br($e(trim($message))) . ($expediteur !== '' ? '<br><span style="color:#52615F;font-size:13px;">— ' . $e($expediteur) . '</span>' : '') . '</div>';
        $messageT = "\n" . trim($message) . ($expediteur !== '' ? "\n— " . $expediteur : '') . "\n";
    }
    $blocConsignes = '';
    $consignesT = '';
    if ($type === 'ouverture' && trim($edition['consignes']) !== '') {
        $blocConsignes = '<p style="margin:0 0 6px;color:#4F7E7D;font-weight:bold;font-size:14px;">Consignes</p><div style="color:#52615F;font-size:14px;line-height:1.5;margin:0 0 22px;">' . nl_rendu_texte($edition['consignes']) . '</div>';
        $consignesT = "\nConsignes :\n" . trim($edition['consignes']) . "\n";
    }
    $echeance = $limite && $type === 'ouverture' ? '<p style="margin:0 0 22px;color:#1E2B2A;font-size:15px;">À déposer avant le <strong>' . $e($limite) . '</strong>.</p>' : '';
    $logo = $e(APP_LOGO_BLANC);
    $annee = date('Y');
    $emetteur = $e(NL_EMETTEUR);
    $eurl = $e($url);
    $preheader = $e(strip_tags($intro));

    $html = <<<HTML
<div style="background:#F3F5F4;padding:28px 0;font-family:Arial,Helvetica,sans-serif;">
  <span style="display:none!important;opacity:0;color:#F3F5F4;font-size:1px;line-height:1px;max-height:0;overflow:hidden;">{$preheader}</span>
  <div style="max-width:600px;margin:0 auto;background:#ffffff;border-radius:12px;overflow:hidden;">
    <div style="background:#4F7E7D;padding:26px;text-align:center;">
      <img src="{$logo}" alt="Wipsee" style="height:46px;">
      <p style="color:#ffffff;margin:14px 0 0;font-size:13px;letter-spacing:3px;text-transform:uppercase;">Wips’news · {$e($mois)}</p>
    </div>
    <div style="padding:30px 36px;">
      <p style="margin:0 0 16px;color:#1E2B2A;font-size:16px;">{$e($salut)}</p>
      <p style="margin:0 0 22px;color:#1E2B2A;font-size:15px;line-height:1.55;">{$intro}</p>
      {$blocMessage}{$echeance}{$blocConsignes}
      <table role="presentation" cellpadding="0" cellspacing="0" style="margin:0 auto 8px;"><tr><td style="background:#4F7E7D;border-radius:6px;">
        <a href="{$eurl}" style="display:inline-block;padding:13px 28px;color:#ffffff;text-decoration:none;font-weight:bold;font-size:15px;">Contribuer à la newsletter</a>
      </td></tr></table>
      <p style="margin:18px 0 0;color:#52615F;font-size:13px;line-height:1.5;text-align:center;">Connexion avec votre compte Google Wipsee.<br>Merci, votre contribution fait vivre la newsletter !</p>
    </div>
    <div style="background:#F3F5F4;padding:14px;text-align:center;">
      <p style="color:#52615F;font-size:12px;margin:0;">© {$annee} {$emetteur} · portail interne</p>
    </div>
  </div>
</div>
HTML;
    $texte = ($membre['prenom'] !== '' ? 'Bonjour ' . $membre['prenom'] . ",\n\n" : "Bonjour,\n\n")
        . $introT . "\n" . $messageT
        . ($limite && $type === 'ouverture' ? "\nÀ déposer avant le " . $limite . ".\n" : '')
        . $consignesT
        . "\nContribuer : " . $url . "\n\nMerci !\n" . NL_EMETTEUR . "\n";
    return [$objet, $html, $texte];
}

/** Connexion SMTP partagée pour une série d'envois (mêmes réglages que les badges). */
function nl_mailer(): PHPMailer
{
    static $m = null;
    if ($m) {
        $m->clearAddresses();
        $m->clearReplyTos();
        return $m;
    }
    require_once __DIR__ . '/vendor/autoload.php';
    $h = defined('NEWSLETTERS_SMTP_HOST') ? NEWSLETTERS_SMTP_HOST : (defined('BADGES_SMTP_HOST') ? BADGES_SMTP_HOST : '');
    if ($h === '') {
        throw new RuntimeException('envoi de mails non configuré (BADGES_SMTP_* dans config.php)');
    }
    $m = new PHPMailer(true);
    $m->isSMTP();
    $m->Host          = $h;
    $m->Port          = defined('BADGES_SMTP_PORT') ? BADGES_SMTP_PORT : 587;
    $m->SMTPAuth      = true;
    $m->Username      = BADGES_SMTP_USER;
    $m->Password      = BADGES_SMTP_PASS;
    $m->SMTPSecure    = PHPMailer::ENCRYPTION_STARTTLS;
    $m->SMTPKeepAlive = true;
    $m->CharSet       = PHPMailer::CHARSET_UTF8;
    $m->Timeout       = 20;
    $m->setFrom(BADGES_SMTP_FROM, 'Wipsee · Newsletter');
    return $m;
}

/**
 * Envoie un mail à une personne et trace l'envoi. Renvoie null si parti, sinon le message d'erreur.
 * Réponse : vers la personne qui relance, sinon vers contact@ (BADGES_REPLY_TO).
 */
function nl_envoyer(array $edition, string $type, array $membre, string $message = '', ?array $par = null, int $dejaDeposees = 0): ?string
{
    $expediteur = $par ? nl_nom($par) : '';
    [$objet, $html, $texte] = nl_mail_contenu($type, $edition, $membre, $message, $type === 'relance' ? $expediteur : '', $dejaDeposees);
    $erreur = null;
    try {
        $m = nl_mailer();
        $repondre = $par && !empty($par['email']) ? $par['email'] : (defined('BADGES_REPLY_TO') ? BADGES_REPLY_TO : '');
        if ($repondre !== '') {
            $m->addReplyTo($repondre, $par ? $expediteur : NL_EMETTEUR);
        }
        $m->addAddress($membre['email'], nl_nom_membre($membre));
        $m->isHTML(true);
        $m->Subject = $objet;
        $m->Body = $html;
        $m->AltBody = $texte;
        $m->send();
    } catch (Throwable $ex) {
        $erreur = mb_substr($ex->getMessage(), 0, 300);
        error_log('newsletters : mail ' . $type . ' non envoyé à ' . $membre['email'] . ' : ' . $erreur);
    }
    nl_db()->prepare('INSERT INTO envois (edition_id, email, nom, type, message, envoye_le, par, erreur) VALUES (?, ?, ?, ?, ?, ?, ?, ?)')
        ->execute([(int) $edition['id'], $membre['email'], nl_nom_membre($membre), $type, mb_substr(trim($message), 0, 2000), nl_maintenant(), (string) ($par['email'] ?? ''), $erreur]);
    return $erreur;
}

/**
 * Envoie un mail à plusieurs personnes. @return array{envoyes:int, echecs:string[]}
 */
function nl_envoyer_a(array $edition, string $type, array $membres, string $message = '', ?array $par = null): array
{
    @set_time_limit(300);
    $contrib = nl_contributions_par_personne((int) $edition['id']);
    $ok = 0;
    $ko = [];
    foreach ($membres as $mb) {
        $err = nl_envoyer($edition, $type, $mb, $message, $par, $contrib[$mb['email']] ?? 0);
        $err === null ? $ok++ : $ko[] = nl_nom_membre($mb);
    }
    return ['envoyes' => $ok, 'echecs' => $ko];
}

/** Membres sans aucune contribution à l'édition. */
function nl_sans_contribution(array $edition, array $equipe): array
{
    $contrib = nl_contributions_par_personne((int) $edition['id']);
    return array_filter($equipe, fn ($m) => empty($contrib[$m['email']]));
}

/** Date du rappel automatique (AAAA-MM-JJ) ou null si pas de date limite. */
function nl_date_rappel(array $edition): ?string
{
    if (!$edition['date_limite']) {
        return null;
    }
    $j = defined('NEWSLETTERS_RAPPEL_JOURS') ? (int) NEWSLETTERS_RAPPEL_JOURS : 3;
    return date('Y-m-d', strtotime($edition['date_limite'] . ' -' . $j . ' days'));
}

/**
 * Rappels automatiques du jour (lancé chaque matin par outils/newsletters-rappels.php).
 * @return string[] lignes de compte rendu
 */
function nl_rappels_du_jour(?string $aujourdhui = null): array
{
    $aujourdhui ??= date('Y-m-d');
    $log = [];
    $q = nl_db()->query("SELECT * FROM editions WHERE statut = 'ouverte' AND date_limite IS NOT NULL AND rappel_envoye_le IS NULL");
    foreach ($q->fetchAll() as $ed) {
        $quand = nl_date_rappel($ed);
        if ($quand === null || $aujourdhui < $quand || $aujourdhui > $ed['date_limite']) {
            continue;
        }
        $erreur = null;
        $equipe = nl_equipe(true, $erreur);
        if (!$equipe) {
            $log[] = $ed['mois'] . ' : annuaire vide ou indisponible (' . ($erreur ?? '?') . '), rappel reporté';
            continue;
        }
        $cibles = nl_sans_contribution($ed, $equipe);
        $r = nl_envoyer_a($ed, 'rappel', $cibles);
        if ($cibles && !$r['envoyes']) {
            // rien n'est parti (SMTP en panne ?) : on retentera demain, jusqu'à la date limite
            $log[] = $ed['mois'] . ' : aucun rappel parti (' . implode(', ', $r['echecs']) . '), nouvel essai demain';
            continue;
        }
        nl_db()->prepare('UPDATE editions SET rappel_envoye_le = ? WHERE id = ?')->execute([nl_maintenant(), $ed['id']]);
        $log[] = $ed['mois'] . ' : rappel envoyé à ' . $r['envoyes'] . ' personne(s) sans contribution'
            . ($r['echecs'] ? ', échec pour ' . implode(', ', $r['echecs']) : '');
    }
    return $log;
}

// ── Clé partagée avec n8n (signature des photos publiques, retour de génération) ──

function nl_cle_generation(): string
{
    return defined('NEWSLETTERS_GENERATION_CLE') ? (string) NEWSLETTERS_GENERATION_CLE : '';
}

// ── Génération WIPS'NEWS (IA, via n8n) ───────────────────────

function nl_generation_configuree(): bool
{
    return nl_cle_generation() !== '' && defined('NEWSLETTERS_GENERATION_WEBHOOK') && NEWSLETTERS_GENERATION_WEBHOOK !== '';
}

function nl_generations(int $editionId, int $max = 5): array
{
    $q = nl_db()->prepare('SELECT id, edition_id, statut, consignes, signature, demande_le, demande_par, termine_le, modifie_le, modifie_par, objet, modele, erreur FROM generations WHERE edition_id = ? ORDER BY id DESC LIMIT ' . $max);
    $q->execute([$editionId]);
    return array_map('nl_generation_statut_reel', $q->fetchAll());
}

function nl_generation(int $id): ?array
{
    $q = nl_db()->prepare('SELECT * FROM generations WHERE id = ?');
    $q->execute([$id]);
    $g = $q->fetch();
    return $g ? nl_generation_statut_reel($g) : null;
}

/** Une génération restée « en cours » trop longtemps est affichée comme perdue. */
function nl_generation_statut_reel(array $g): array
{
    if ($g['statut'] === 'en_cours' && strtotime($g['demande_le']) < time() - NL_GENERATION_DELAI) {
        $g['statut'] = 'erreur';
        $g['erreur'] = $g['erreur'] ?: 'Pas de réponse de l’automatisation après 15 minutes.';
    }
    return $g;
}

/**
 * Contenu de l'édition tel qu'envoyé à l'IA, et table des références (photoN → fichier, lienN → lien).
 * @return array{0:array,1:array}
 */
function nl_contenu_pour_generation(array $edition): array
{
    $projets = [];
    $refs = ['photos' => [], 'liens' => []];
    foreach (nl_projets((int) $edition['id']) as $p) {
        if (!$p['elements']) {
            continue;
        }
        $el = [];
        foreach ($p['elements'] as $x) {
            $base = ['type' => $x['type'], 'auteur' => $x['auteur_nom'] ?: $x['auteur']];
            if ($x['type'] === 'photo') {
                $ref = 'photo' . (count($refs['photos']) + 1);
                $refs['photos'][$ref] = $x['fichier'];
                $dim = @getimagesize((string) nl_photo_chemin($x['fichier'])) ?: [0, 0];
                $base += ['ref' => $ref, 'legende' => $x['texte'], 'credit' => $x['credit'],
                          'orientation' => $dim[0] >= $dim[1] * 1.15 ? 'paysage' : ($dim[1] >= $dim[0] * 1.15 ? 'portrait' : 'carrée')];
            } elseif ($x['type'] === 'lien') {
                $ref = 'lien' . (count($refs['liens']) + 1);
                $refs['liens'][$ref] = ['url' => $x['url'], 'titre' => $x['titre']];
                $base += ['ref' => $ref, 'url' => $x['url'], 'titre' => $x['titre'], 'description' => $x['texte']];
            } else {
                $base += ['titre' => $x['titre'], 'texte' => $x['texte']];
            }
            $el[] = $base;
        }
        $projets[] = ['nom' => $p['nom'], 'elements' => $el];
    }
    return [$projets, $refs];
}

/** Projets qui ont du contenu mais aucune photo (la photo est obligatoire pour la WIPS'NEWS). */
/** Projets de rubrique (agenda, à venir, en bref, édito) : pas d'article, donc pas de photo exigée. */
function nl_projet_sans_photo_permis(string $nom): bool
{
    return (bool) preg_match('/^\s*(agenda|[àa] venir|en bref|[ée]dito|brèves?|breves?)\b/iu', $nom);
}

function nl_projets_sans_photo(int $editionId): array
{
    $r = [];
    foreach (nl_projets($editionId) as $p) {
        if ($p['elements'] && !nl_projet_sans_photo_permis($p['nom']) && !array_filter($p['elements'], fn ($x) => $x['type'] === 'photo')) {
            $r[] = $p['nom'];
        }
    }
    return $r;
}

/** Lance une génération : crée la ligne, appelle n8n. Renvoie l'id de génération. */
function nl_lancer_generation(array $edition, string $consignes, string $signature, array $user, bool $sansPhotoOk = false): int
{
    if (!nl_generation_configuree()) {
        throw new RuntimeException('La génération n’est pas encore configurée (NEWSLETTERS_GENERATION_* dans config.php).');
    }
    [$projets, $refs] = nl_contenu_pour_generation($edition);
    if (!$projets) {
        throw new RuntimeException('Rien à mettre en page : aucune contribution dans cette édition.');
    }
    $sansPhoto = nl_projets_sans_photo((int) $edition['id']);
    if ($sansPhoto && !$sansPhotoOk) {
        throw new RuntimeException('Une photo est obligatoire par projet. Il en manque pour : ' . implode(', ', $sansPhoto)
            . '. Ajoutez-en (ou relancez les auteurs), ou cochez « Générer quand même ».');
    }
    foreach (nl_generations((int) $edition['id'], 1) as $g) {
        if ($g['statut'] === 'en_cours') {
            throw new RuntimeException('Une génération est déjà en cours pour cette édition : patientez quelques minutes.');
        }
    }
    $jeton = bin2hex(random_bytes(16));
    $db = nl_db();
    $db->prepare('INSERT INTO generations (edition_id, jeton, consignes, signature, demande_le, demande_par, refs) VALUES (?, ?, ?, ?, ?, ?, ?)')
       ->execute([(int) $edition['id'], $jeton, mb_substr(trim($consignes), 0, 3000), mb_substr(trim($signature), 0, 120), nl_maintenant(), (string) ($user['email'] ?? ''),
                  json_encode($refs, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)]);
    $gid = (int) $db->lastInsertId();
    $charge = [
        'generation_id' => $gid,
        'jeton'         => $jeton,
        'retour_url'    => rtrim(APP_URL, '/') . '/newsletters/api/generation.php',
        'edition'       => [
            'id'        => (int) $edition['id'],
            'mois'      => $edition['mois'],
            'mois_nom'  => NL_MOIS[(int) substr($edition['mois'], 5, 2)],
            'annee'     => substr($edition['mois'], 0, 4),
            'titre'     => nl_edition_titre($edition),
            'consignes' => $edition['consignes'],
        ],
        'consignes_ia'  => trim($consignes),
        'signature_edito' => trim($signature),
        'demande_par'   => nl_nom($user),
        'projets'       => $projets,
    ];
    try {
        nl_http('POST', NEWSLETTERS_GENERATION_WEBHOOK, json_encode($charge, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            ['Content-Type: application/json', 'X-Wipsee-Cle: ' . nl_cle_generation()], 20);
    } catch (Throwable $ex) {
        $db->prepare("UPDATE generations SET statut = 'erreur', erreur = ?, termine_le = ? WHERE id = ?")
           ->execute(['Automatisation injoignable : ' . $ex->getMessage(), nl_maintenant(), $gid]);
        throw new RuntimeException('L’automatisation n’a pas répondu (' . $ex->getMessage() . ') : réessayez plus tard.');
    }
    return $gid;
}

/**
 * Réception du résultat envoyé par n8n : {generation_id, jeton, statut: prete|erreur, contenu: {...}, modele, erreur}.
 * Le contenu de l'IA est normalisé (références → fichiers, photo obligatoire par article) puis stocké ;
 * le HTML est produit par le portail (lib/newsletters-rendu.php). Lève une exception si la demande est invalide.
 */
function nl_recevoir_generation(array $r): void
{
    $g = nl_generation((int) ($r['generation_id'] ?? 0));
    if (!$g || !hash_equals($g['jeton'], (string) ($r['jeton'] ?? ''))) {
        throw new InvalidArgumentException('génération inconnue');
    }
    $q = nl_db()->prepare('SELECT statut FROM generations WHERE id = ?');
    $q->execute([$g['id']]);
    if ($q->fetchColumn() !== 'en_cours') {
        throw new InvalidArgumentException('génération déjà terminée');
    }
    $erreur = null;
    $contenu = null;
    if (($r['statut'] ?? '') !== 'prete') {
        $erreur = mb_substr((string) ($r['erreur'] ?? 'réponse vide'), 0, 1000);
    } elseif (!is_array($r['contenu'] ?? null)) {
        $erreur = 'Réponse de l’IA sans contenu structuré.';
    } else {
        $contenu = nl_normaliser_contenu($r['contenu'], nl_photos_edition((int) $g['edition_id']), json_decode((string) $g['refs'], true) ?: []);
        $contenu['edito']['signature'] = $g['signature'];
        if (!$contenu['articles']) {
            $erreur = 'L’IA n’a produit aucun article.';
        }
    }
    $json = $contenu ? json_encode($contenu, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : '';
    nl_db()->prepare('UPDATE generations SET statut = ?, objet = ?, contenu = ?, contenu_ia = ?, modele = ?, erreur = ?, termine_le = ? WHERE id = ?')->execute([
        $erreur === null ? 'prete' : 'erreur',
        $contenu['objet'] ?? '',
        $json,
        $json,
        mb_substr((string) ($r['modele'] ?? ''), 0, 120),
        $erreur,
        nl_maintenant(),
        $g['id'],
    ]);
}
