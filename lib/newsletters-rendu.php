<?php
// ============================================================
//  Newsletters — contenu structuré et mise en page WIPS'NEWS (v2.7.0, 21/12/2026)
//
//  L'IA (n8n) renvoie un CONTENU structuré ; le portail le normalise (photo obligatoire par article),
//  le stocke (generations.contenu, original dans contenu_ia), le laisse modifier à la main (formulaire ou API)
//  et produit lui-même le HTML d'e-mail et la version texte à partir de ce contenu.
//
//  Contenu :
//  { objet, preheader,
//    edito:    { paragraphes:[texte], points:[{gras,texte}], conclusion, signature },
//    articles: [{ projet, titre, texte, une:bool, photos:[fichier], liens:[{url,titre}] }],
//    en_bref:  { titre, intro, points:[{gras,texte}] } | null,
//    a_venir:  [{ date, titre, texte, lieu }] }
//
//  Photos : recadrages générés à la demande (data/newsletters/photos/.derives/) pour des grilles nettes
//  et peu hautes — l : 16:10 (1200×750), c : carré (800×800).
// ============================================================

const NL_DERIVES = ['l' => [1200, 750], 'c' => [800, 800]];
const NL_PHOTOS_PAR_ARTICLE = 4;
const NL_TEXTE_COURT = 420;   // caractères : en dessous, l'article peut être mis en vis-à-vis d'un autre

// ── Photos : recadrages et URL signées ───────────────────────

function nl_signature_photo(string $nom, string $format = ''): string
{
    return substr(hash_hmac('sha256', 'photo:' . $nom . ($format !== '' ? ':' . $format : ''), nl_cle_generation()), 0, 32);
}

/** URL publique (sans connexion) d'une photo ou d'un recadrage, pour la newsletter envoyée. */
function nl_url_photo_publique(string $nom, string $format = ''): string
{
    return rtrim(APP_URL, '/') . '/newsletters/media.php?f=' . rawurlencode($nom) . ($format !== '' ? '&v=' . $format : '')
        . '&s=' . nl_signature_photo($nom, $format);
}

/** Chemin du recadrage (créé au besoin), ou null. */
function nl_photo_derivee(string $nom, string $format): ?string
{
    $src = nl_photo_chemin($nom);
    if (!$src || !isset(NL_DERIVES[$format])) {
        return null;
    }
    $dest = nl_dir('photos/.derives') . '/' . pathinfo($nom, PATHINFO_FILENAME) . '-' . $format . '.jpg';
    if (is_file($dest)) {
        return $dest;
    }
    [$cw, $ch] = NL_DERIVES[$format];
    $img = str_ends_with($nom, '.png') ? @imagecreatefrompng($src) : @imagecreatefromjpeg($src);
    if (!$img) {
        return null;
    }
    $w = imagesx($img);
    $h = imagesy($img);
    $r = max($cw / $w, $ch / $h);                       // couvrir le cadre…
    $sw = (int) round($cw / $r);
    $sh = (int) round($ch / $r);
    $sx = (int) max(0, ($w - $sw) / 2);                 // …centré horizontalement
    $sy = (int) max(0, ($h - $sh) * 0.4);               // …un peu au-dessus du centre (visages)
    $dst = imagecreatetruecolor($cw, $ch);
    imagefill($dst, 0, 0, imagecolorallocate($dst, 255, 255, 255));
    imagecopyresampled($dst, $img, 0, 0, $sx, $sy, $cw, $ch, $sw, $sh);
    imagejpeg($dst, $dest . '.tmp', 85);
    rename($dest . '.tmp', $dest);
    imagedestroy($img);
    imagedestroy($dst);
    return $dest;
}

/** Photos d'une édition indexées par fichier : légende, crédit, projet, dimensions. */
function nl_photos_edition(int $editionId): array
{
    $q = nl_db()->prepare("SELECT x.fichier, x.texte AS legende, x.credit, p.nom AS projet FROM elements x JOIN projets p ON p.id = x.projet_id
                           WHERE p.edition_id = ? AND x.type = 'photo' ORDER BY p.ordre, p.id, x.ordre, x.id");
    $q->execute([$editionId]);
    $r = [];
    foreach ($q->fetchAll() as $p) {
        $f = nl_photo_chemin($p['fichier']);
        if ($f) {
            $d = @getimagesize($f) ?: [0, 0];
            $r[$p['fichier']] = $p + ['largeur' => (int) $d[0], 'hauteur' => (int) $d[1]];
        }
    }
    return $r;
}

// ── Normalisation (réponse de l'IA, formulaire, API) ─────────

function nl_txt($v, int $max = 4000): string
{
    return mb_substr(trim(str_replace("\r", '', (string) (is_scalar($v) ? $v : ''))), 0, $max);
}

function nl_points($l): array
{
    $r = [];
    foreach (is_array($l) ? $l : [] as $p) {
        if (is_string($p)) {   // tolérance (IA, API) : « Gras : texte » ou texte simple
            $p = preg_match('/^([^:]{1,80}?)\s+:\s+(.+)$/su', trim($p), $m) ? ['gras' => $m[1], 'texte' => $m[2]] : ['texte' => $p];
        }
        $g = nl_txt($p['gras'] ?? '', 200);
        $t = nl_txt($p['texte'] ?? '', 1000);
        if ($g !== '' || $t !== '') {
            $r[] = ['gras' => $g, 'texte' => $t];
        }
    }
    return $r;
}

/**
 * Contenu propre et sûr. $refs : correspondance « photoN » / « lienN » → fichier / lien (réponse de l'IA) ;
 * les photos inconnues de l'édition sont ignorées. $imposerPhotos : chaque article reçoit au moins une photo
 * de son projet si possible (photos non encore utilisées).
 */
function nl_normaliser_contenu(array $c, array $photosEdition, array $refs = [], bool $imposerPhotos = true): array
{
    $photo = function ($v) use ($refs, $photosEdition) {
        $v = is_string($v) ? trim($v) : '';
        $f = $refs['photos'][$v] ?? $v;
        return isset($photosEdition[$f]) ? $f : null;
    };
    $lien = function ($v) use ($refs) {
        if (is_string($v) && isset($refs['liens'][$v])) {
            return $refs['liens'][$v];
        }
        if (is_array($v) && !empty($v['url'])) {
            try {
                return ['url' => nl_url_valide((string) $v['url']), 'titre' => nl_txt($v['titre'] ?? '', 200)];
            } catch (Throwable) {
                return null;
            }
        }
        return null;
    };

    // « a_la_une » séparé (réponse de l'IA) → premier article marqué « une »
    $articles = $c['articles'] ?? [];
    if (!empty($c['a_la_une']['titre'])) {
        array_unshift($articles, ['une' => true] + $c['a_la_une']);
    }
    $utilisees = [];
    $out = [];
    foreach (is_array($articles) ? $articles : [] as $a) {
        if (!is_array($a) || nl_txt($a['titre'] ?? '') === '' && nl_txt($a['texte'] ?? '') === '') {
            continue;
        }
        $ph = [];
        foreach ((array) ($a['photos'] ?? []) as $v) {
            $f = $photo($v);
            if ($f && !in_array($f, $ph, true) && count($ph) < NL_PHOTOS_PAR_ARTICLE) {
                $ph[] = $f;
            }
        }
        $ls = array_values(array_filter(array_map($lien, (array) ($a['liens'] ?? []))));
        $out[] = [
            'projet' => nl_txt($a['projet'] ?? '', 120),
            'titre'  => nl_txt($a['titre'] ?? '', 200),
            'texte'  => nl_txt($a['texte'] ?? '', 4000),
            'une'    => !empty($a['une']),
            'photos' => $ph,
            'liens'  => $ls,
        ];
        array_push($utilisees, ...$ph);
    }
    // une seule « une », en tête
    $iUne = null;
    foreach ($out as $i => $a) {
        if ($a['une'] && $iUne === null) {
            $iUne = $i;
        }
        $out[$i]['une'] = false;
    }
    if ($iUne !== null) {
        $u = $out[$iUne];
        $u['une'] = true;
        array_splice($out, $iUne, 1);
        array_unshift($out, $u);
    }
    // Photo obligatoire : on complète avec une photo inutilisée du même projet
    if ($imposerPhotos) {
        foreach ($out as $i => $a) {
            if ($a['photos']) {
                continue;
            }
            foreach ($photosEdition as $f => $p) {
                if (!in_array($f, $utilisees, true) && mb_strtolower($p['projet']) === mb_strtolower($a['projet'])) {
                    $out[$i]['photos'][] = $f;
                    $utilisees[] = $f;
                    break;
                }
            }
        }
    }
    $ed = is_array($c['edito'] ?? null) ? $c['edito'] : [];
    $paras = $ed['paragraphes'] ?? [];
    if (is_string($paras)) {
        $paras = preg_split('/\n\s*\n/', $paras);
    }
    $eb = is_array($c['en_bref'] ?? null) ? $c['en_bref'] : [];
    $av = [];
    foreach ((array) ($c['a_venir'] ?? []) as $x) {
        if (is_array($x) && nl_txt($x['titre'] ?? '') !== '') {
            $av[] = ['date' => nl_txt($x['date'] ?? '', 80), 'titre' => nl_txt($x['titre'], 200), 'texte' => nl_txt($x['texte'] ?? '', 1000), 'lieu' => nl_txt($x['lieu'] ?? '', 200)];
        }
    }
    $pointsEb = nl_points($eb['points'] ?? []);
    return [
        'objet'     => nl_txt($c['objet'] ?? '', 200),
        'preheader' => nl_txt($c['preheader'] ?? '', 250),
        'edito'     => [
            'paragraphes' => array_values(array_filter(array_map(fn ($p) => nl_txt($p, 3000), (array) $paras), fn ($p) => $p !== '')),
            'points'      => nl_points($ed['points'] ?? []),
            'conclusion'  => nl_txt($ed['conclusion'] ?? '', 2000),
            'signature'   => nl_txt($ed['signature'] ?? '', 120),
        ],
        'articles'  => $out,
        'en_bref'   => $pointsEb ? ['titre' => nl_txt($eb['titre'] ?? '', 200), 'intro' => nl_txt($eb['intro'] ?? '', 1000), 'points' => $pointsEb] : null,
        'a_venir'   => $av,
    ];
}

/** Articles sans photo (pour avertir dans l'éditeur). */
function nl_articles_sans_photo(array $contenu): array
{
    return array_values(array_map(fn ($a) => $a['titre'], array_filter($contenu['articles'], fn ($a) => !$a['photos'])));
}

// ── Mise en page HTML (e-mail) ───────────────────────────────

const NL_C = ['petrole' => '#4F7E7D', 'ocre' => '#D7AA31', 'ocreTexte' => '#8A6A12', 'encre' => '#1E2B2A', 'gris' => '#52615F',
              'creme' => '#FBF8F1', 'fond' => '#F1F3F2', 'bord' => '#E3E7E5', 'blanc' => '#FFFFFF'];
const NL_CONTACT = ['mail' => 'contact@maison-europe-wipsee.fr', 'tel' => '06 49 87 17 36', 'adresse' => '5 rue de Lesbordes, 40465 Pontonx-sur-l’Adour'];

function nl_maj(string $t): string
{
    return mb_strtoupper($t, 'UTF-8');
}

/** @return array{0:string,1:string} [html, texte] */
function nl_rendu_wipsnews(array $c, array $edition, array $photos): array
{
    $C = NL_C;
    $POLICE = "'Dosis','Trebuchet MS',Arial,Helvetica,sans-serif";
    $TEXTE = 'Arial,Helvetica,sans-serif';
    $e = fn ($s) => htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8');
    $riche = fn ($t) => preg_replace('/\*\*(.+?)\*\*/u', '<strong>$1</strong>', $e($t));
    $paras = function (string $t, string $coul, int $taille) use ($riche, $TEXTE) {
        $h = '';
        foreach (preg_split('/\n\s*\n/', $t) as $p) {
            if (trim($p) !== '') {
                $h .= '<p style="margin:0 0 10px;font-family:' . $TEXTE . ';font-size:' . $taille . 'px;line-height:1.55;color:' . $coul . ';">' . nl2br($riche(trim($p)), false) . '</p>';
            }
        }
        return $h;
    };
    $img = function (string $f, string $format, int $largeur, string $rayon = '12px') use ($photos, $e) {
        [$cw, $ch] = NL_DERIVES[$format];
        $h = (int) round($largeur * $ch / $cw);
        return '<img src="' . $e(nl_url_photo_publique($f, $format)) . '" alt="' . $e($photos[$f]['legende'] ?? '') . '" width="' . $largeur . '" height="' . $h
            . '" style="display:block;width:100%;max-width:' . $largeur . 'px;height:auto;border:0;border-radius:' . $rayon . ';">';
    };
    $legende = function (string $f) use ($photos, $e, $TEXTE, $C) {
        $p = $photos[$f] ?? null;
        if (!$p || ($p['legende'] === '' && $p['credit'] === '')) {
            return '';
        }
        return '<p style="margin:5px 0 0;font-family:' . $TEXTE . ';font-size:11px;line-height:1.35;color:' . $C['gris'] . ';">' . $e($p['legende'])
            . ($p['credit'] !== '' ? ' <span style="color:#8A9593;">© ' . $e($p['credit']) . '</span>' : '') . '</p>';
    };
    $liens = fn (array $ls, bool $clair) => implode('', array_map(fn ($l) => '<p style="margin:8px 0 0;"><a href="' . $e($l['url']) . '" style="font-family:' . $TEXTE
        . ';font-size:14px;font-weight:bold;color:' . ($clair ? $C['blanc'] : $C['petrole']) . ';text-decoration:underline;text-decoration-color:' . $C['ocre'] . ';">→ '
        . $e($l['titre'] !== '' ? $l['titre'] : $l['url']) . '</a></p>', $ls));
    $sep = '<td class="wn-sep" width="16" style="width:16px;font-size:0;line-height:0;">&nbsp;</td>';
    $carte = fn (array $a, int $taille = 17, string $etiquette = '') => '<td class="wn-col" valign="top" style="background:' . $C['petrole'] . ';border-radius:14px;padding:18px 20px 12px;">'
        . ($etiquette !== '' ? '<p style="margin:0 0 6px;font-family:' . $POLICE . ';font-size:12px;letter-spacing:2px;font-weight:700;color:' . $C['ocre'] . ';">' . $etiquette . '</p>' : '')
        . '<h3 style="margin:0 0 8px;font-family:' . $POLICE . ';font-size:' . $taille . 'px;line-height:1.3;font-weight:700;color:' . $C['blanc'] . ';">' . $e(nl_maj($a['titre'])) . '</h3>'
        . $paras($a['texte'], $C['blanc'], 14) . $liens($a['liens'], true) . '</td>';
    $table = fn (string $cellules, string $style = '') => '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="' . $style . '"><tr>' . $cellules . '</tr></table>';
    // Grille de photos sous une carte : 2 → 2 colonnes 16:10, 3 → 3 carrés, 4 → 4 carrés (2×2 sur mobile)
    $grille = function (array $fs) use ($img, $legende, $sep, $table) {
        $n = count($fs);
        if (!$n) {
            return '';
        }
        $format = $n === 2 ? 'l' : 'c';
        $larg = [1 => 536, 2 => 260, 3 => 168, 4 => 122][$n];
        // 1 → pleine largeur ; 2-3 → restent côte à côte sur mobile (moins de défilement) ; 4 → 2×2 sur mobile
        $cl = $n === 4 ? 'wn-vign' : ($n === 1 ? 'wn-col' : 'wn-g');
        $cells = [];
        foreach ($fs as $f) {
            $cells[] = '<td class="' . $cl . '" valign="top" width="' . $larg . '" style="width:' . $larg . 'px;">' . $img($f, $n === 1 ? 'l' : $format, $larg, '10px') . ($n <= 2 ? $legende($f) : '') . '</td>';
        }
        return $table(implode($n === 4 ? '<td class="wn-sep4" width="16" style="width:16px;font-size:0;">&nbsp;</td>' : ($n === 1 ? $sep : '<td class="wn-sepg" width="16" style="width:16px;font-size:0;">&nbsp;</td>'), $cells), 'margin-top:14px;');
    };
    $ligne = fn (string $contenu, string $pad = '10px 32px 16px') => '<tr><td class="wn-pad" style="padding:' . $pad . ';">' . $contenu . '</td></tr>';
    $titreSection = fn (string $t) => '<tr><td class="wn-pad" style="padding:26px 32px 10px;"><h2 style="margin:0;font-family:' . $POLICE . ';font-size:21px;line-height:1.3;font-weight:700;color:' . $C['petrole'] . ';">' . $e($t) . '</h2></td></tr>';

    // ── En-tête compact ──
    $mois = NL_MOIS[(int) substr($edition['mois'], 5, 2)];
    $annee = substr($edition['mois'], 0, 4);
    $espace = fn ($s) => implode(' ', mb_str_split($s));
    $logo = $e(APP_LOGO_HORIZONTAL);
    $h = '<tr><td align="center" style="padding:24px 32px 16px;"><img src="' . $logo . '" alt="Maison de l’Europe des Landes WIPSEE" width="170" style="display:block;width:170px;height:auto;border:0;"></td></tr>'
       . '<tr><td class="wn-pad" style="padding:26px 48px;background:' . $C['petrole'] . ';">' . $table('<td align="center" style="background:' . $C['blanc'] . ';border-radius:18px;padding:20px 16px 18px;">'
       . '<p class="wn-titre" style="margin:0;font-family:' . $POLICE . ';font-size:44px;line-height:1.05;font-weight:800;color:' . $C['ocre'] . ';letter-spacing:1px;">WIPS’NEWS</p>'
       . '<p class="wn-mois" style="margin:8px 0 0;font-family:' . $POLICE . ';font-size:17px;font-weight:700;color:' . $C['encre'] . ';letter-spacing:2px;">' . $e($espace(nl_maj($mois))) . ' – ' . $e($espace($annee)) . '</p></td>') . '</td></tr>';

    // ── Édito ──
    $ed = $c['edito'];
    if ($ed['paragraphes'] || $ed['points'] || $ed['conclusion']) {
        $corps = implode('', array_map(fn ($p) => $paras($p, $C['encre'], 15), $ed['paragraphes']));
        if ($ed['points']) {
            $corps .= '<ul style="margin:0 0 10px;padding-left:20px;">' . implode('', array_map(fn ($p) => '<li style="margin:0 0 5px;font-family:' . $TEXTE . ';font-size:15px;line-height:1.5;color:' . $C['encre'] . ';">'
                . ($p['gras'] !== '' ? '<strong>' . $e($p['gras']) . '</strong>' . (preg_match('/^\s*[:,.;!?]/u', $p['texte']) ? '' : ' : ') : '') . $riche($p['texte']) . '</li>', $ed['points'])) . '</ul>';
        }
        $corps .= $ed['conclusion'] !== '' ? $paras($ed['conclusion'], $C['encre'], 15) : '';
        $corps .= $ed['signature'] !== '' ? '<p style="margin:2px 0 0;font-family:' . $TEXTE . ';font-size:15px;font-weight:bold;color:' . $C['encre'] . ';">— ' . $e($ed['signature']) . '</p>' : '';
        $h .= '<tr><td style="padding:24px 32px 4px;" align="center"><h2 style="margin:0;font-family:' . $POLICE . ';font-size:20px;font-weight:700;color:' . $C['encre'] . ';">L’édito :</h2></td></tr>'
            . $ligne($table('<td valign="top" width="30" style="width:30px;font-family:Georgia,serif;font-size:42px;line-height:1;color:' . $C['encre'] . ';">“</td><td valign="top" style="padding:6px 4px 0;">'
            . $corps . '</td><td valign="bottom" width="30" style="width:30px;font-family:Georgia,serif;font-size:42px;line-height:1;color:' . $C['encre'] . ';text-align:right;">”</td>'), '6px 32px 8px');
    }

    // ── Articles ──
    $articles = $c['articles'];
    $court = fn ($a) => !$a['une'] && count($a['photos']) <= 1 && mb_strlen($a['texte']) <= NL_TEXTE_COURT;
    $cote = 0;
    for ($i = 0; $i < count($articles); $i++) {
        $a = $articles[$i];
        if ($a['une']) {
            $h .= $titreSection($a['projet'] !== '' ? $a['projet'] : 'À la une');
            $bloc = $a['photos'] ? $img($a['photos'][0], 'l', 536) . $legende($a['photos'][0]) . '<div style="height:12px;line-height:12px;font-size:0;">&nbsp;</div>' : '';
            $h .= $ligne($bloc . $table($carte($a, 20, 'À LA UNE')) . $grille(array_slice($a['photos'], 1)));
            continue;
        }
        // deux articles courts consécutifs → côte à côte (photo 16:10 au-dessus de chaque carte)
        if ($court($a) && isset($articles[$i + 1]) && $court($articles[$i + 1])) {
            $cells = [];
            foreach ([$a, $articles[$i + 1]] as $b) {
                $cells[] = '<td class="wn-col" valign="top" width="260" style="width:260px;">' . ($b['photos'] ? $img($b['photos'][0], 'l', 260, '12px 12px 0 0') : '')
                    . $table($carte($b, 16), '') . '</td>';
            }
            $h .= $ligne($table(implode($sep, $cells)));
            $i++;
            continue;
        }
        // une photo : carré à côté de la carte (côté alterné) ; plusieurs : grille sous la carte
        if (count($a['photos']) === 1) {
            $p = '<td class="wn-col wn-cote" valign="top" width="200" style="width:200px;">' . $img($a['photos'][0], 'c', 200) . $legende($a['photos'][0]) . '</td>';
            $h .= $ligne($table($cote++ % 2 === 0 ? $carte($a) . $sep . $p : $p . $sep . $carte($a)));
        } else {
            $h .= $ligne($table($carte($a)) . $grille($a['photos']));
        }
    }

    // ── En bref ──
    if ($c['en_bref']) {
        $eb = $c['en_bref'];
        $h .= $ligne($table('<td style="background:' . $C['creme'] . ';border:1px solid ' . $C['bord'] . ';border-radius:14px;padding:18px 22px 10px;">'
            . '<p style="margin:0 0 4px;font-family:' . $POLICE . ';font-size:13px;letter-spacing:2px;font-weight:700;color:' . $C['ocreTexte'] . ';">EN BREF</p>'
            . ($eb['titre'] !== '' && mb_strtolower($eb['titre']) !== 'en bref' ? '<h3 style="margin:0 0 6px;font-family:' . $POLICE . ';font-size:18px;font-weight:700;color:' . $C['petrole'] . ';">' . $e($eb['titre']) . '</h3>' : '')
            . ($eb['intro'] !== '' ? $paras($eb['intro'], $C['encre'], 14) : '')
            . '<ul style="margin:0 0 8px;padding-left:20px;">' . implode('', array_map(fn ($p) => '<li style="margin:0 0 6px;font-family:' . $TEXTE . ';font-size:14px;line-height:1.5;color:' . $C['encre'] . ';">'
                . ($p['gras'] !== '' ? '<strong>' . $e($p['gras']) . '</strong> : ' : '') . $riche($p['texte']) . '</li>', $eb['points'])) . '</ul></td>'), '8px 32px 14px');
    }

    // ── À venir : 2 colonnes ──
    if ($c['a_venir']) {
        $h .= $titreSection('À venir');
        $cases = array_map(fn ($x) => '<td class="wn-col" valign="top" width="260" style="width:260px;">' . $table('<td width="5" style="width:5px;background:' . $C['ocre'] . ';border-radius:3px;"></td><td style="padding:2px 0 2px 14px;">'
            . ($x['date'] !== '' ? '<p style="margin:0;font-family:' . $POLICE . ';font-size:13px;font-weight:700;letter-spacing:1px;color:' . $C['ocreTexte'] . ';">' . $e(nl_maj($x['date'])) . '</p>' : '')
            . '<p style="margin:2px 0 4px;font-family:' . $POLICE . ';font-size:16px;font-weight:700;color:' . $C['encre'] . ';">' . $e(nl_maj($x['titre'])) . '</p>'
            . ($x['texte'] !== '' ? '<p style="margin:0;font-family:' . $TEXTE . ';font-size:13px;line-height:1.5;color:' . $C['encre'] . ';">' . $riche($x['texte']) . '</p>' : '')
            . ($x['lieu'] !== '' ? '<p style="margin:4px 0 0;font-family:' . $TEXTE . ';font-size:12px;color:' . $C['gris'] . ';">Lieu : ' . $e($x['lieu']) . '</p>' : '') . '</td>') . '</td>', $c['a_venir']);
        foreach (array_chunk($cases, 2) as $paire) {
            $h .= $ligne($table(implode($sep, $paire) . (count($paire) === 1 ? $sep . '<td class="wn-col" width="260"></td>' : '')), '4px 32px 12px');
        }
    }

    // ── Pied ──
    $h .= '<tr><td class="wn-pad" style="padding:22px 32px 8px;" align="center"><h2 style="margin:0 0 6px;font-family:' . $POLICE . ';font-size:21px;font-weight:700;color:' . $C['petrole'] . ';">Merci !</h2>'
        . '<p style="margin:0 0 14px;font-family:' . $TEXTE . ';font-size:14px;line-height:1.55;color:' . $C['encre'] . ';">Cette newsletter est le fruit du travail collectif des salariés, des volontaires et des bénévoles de la Maison de l’Europe des Landes WIPSEE. Merci à toutes celles et ceux qui y contribuent !</p>'
        . '<table role="presentation" cellpadding="0" cellspacing="0"><tr><td style="background:' . $C['ocre'] . ';border-radius:999px;"><a href="mailto:' . NL_CONTACT['mail'] . '" style="display:inline-block;padding:11px 26px;font-family:' . $POLICE . ';font-size:16px;font-weight:700;color:' . $C['encre'] . ';text-decoration:none;">Nous écrire !</a></td></tr></table></td></tr>'
        . '<tr><td style="padding:20px 32px 22px;background:' . $C['petrole'] . ';" align="center"><p style="margin:0;font-family:' . $TEXTE . ';font-size:13px;line-height:1.7;color:' . $C['blanc'] . ';"><strong>Maison de l’Europe des Landes WIPSEE</strong><br>'
        . $e(NL_CONTACT['adresse']) . '<br><a href="mailto:' . NL_CONTACT['mail'] . '" style="color:' . $C['blanc'] . ';">' . NL_CONTACT['mail'] . '</a> · ' . NL_CONTACT['tel'] . '</p></td></tr>';

    $objet = $c['objet'] !== '' ? $c['objet'] : 'WIPS’NEWS — ' . $mois . ' ' . $annee;
    $css = '@media (max-width:620px){.wn-page{width:100%!important;border-radius:0!important;}.wn-pad{padding-left:16px!important;padding-right:16px!important;}'
         . '.wn-titre{font-size:34px!important;}.wn-mois{font-size:14px!important;letter-spacing:1px!important;}'
         . '.wn-col{display:block!important;width:100%!important;max-width:100%!important;box-sizing:border-box!important;margin-bottom:12px!important;}.wn-col img{max-width:100%!important;}'
         . '.wn-sep{display:none!important;}.wn-vign{display:inline-block!important;width:48%!important;margin:0 1% 8px!important;}.wn-sep4{display:none!important;}'
         . '.wn-g{width:auto!important;}.wn-g img{width:100%!important;height:auto!important;}.wn-sepg{width:8px!important;}'
         . '.wn-cote{text-align:center!important;}.wn-cote img{width:64%!important;height:auto!important;margin:0 auto!important;}}';
    $html = '<!doctype html><html lang="fr"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>' . $e($objet) . '</title>'
        . '<link href="https://fonts.googleapis.com/css2?family=Dosis:wght@500;700;800&display=swap" rel="stylesheet"><style>body{margin:0;padding:0;background:' . $C['fond'] . ';}' . $css . '</style></head>'
        . '<body style="margin:0;padding:0;background:' . $C['fond'] . ';"><span data-preheader="1" style="display:none!important;opacity:0;color:' . $C['fond'] . ';font-size:1px;line-height:1px;max-height:0;overflow:hidden;">' . $e($c['preheader']) . '</span>'
        . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:' . $C['fond'] . ';"><tr><td align="center" style="padding:20px 0;">'
        . '<table role="presentation" class="wn-page" width="600" cellpadding="0" cellspacing="0" style="width:600px;max-width:600px;background:' . $C['blanc'] . ';border-radius:16px;overflow:hidden;">'
        . $h . '</table></td></tr></table></body></html>';

    // ── Version texte ──
    $sansMd = fn ($t) => preg_replace('/\*\*(.+?)\*\*/u', '$1', (string) $t);
    $T = [nl_maj("WIPS'NEWS — " . $mois . ' ' . $annee), '', "L'ÉDITO"];
    foreach ($ed['paragraphes'] as $p) {
        $T[] = $sansMd($p);
    }
    foreach ($ed['points'] as $p) {
        $T[] = '• ' . ($p['gras'] !== '' ? $p['gras'] . ' : ' : '') . $sansMd($p['texte']);
    }
    $T[] = $sansMd($ed['conclusion']);
    if ($ed['signature'] !== '') {
        $T[] = '— ' . $ed['signature'];
    }
    foreach ($articles as $a) {
        $T[] = '';
        $T[] = nl_maj($a['titre']);
        $T[] = $sansMd($a['texte']);
        foreach ($a['liens'] as $l) {
            $T[] = '→ ' . ($l['titre'] !== '' ? $l['titre'] . ' : ' : '') . $l['url'];
        }
    }
    if ($c['en_bref']) {
        $T[] = '';
        $T[] = 'EN BREF' . ($c['en_bref']['titre'] !== '' ? ' — ' . $c['en_bref']['titre'] : '');
        $T[] = $sansMd($c['en_bref']['intro']);
        foreach ($c['en_bref']['points'] as $p) {
            $T[] = '• ' . ($p['gras'] !== '' ? $p['gras'] . ' : ' : '') . $sansMd($p['texte']);
        }
    }
    if ($c['a_venir']) {
        $T[] = '';
        $T[] = 'À VENIR';
        foreach ($c['a_venir'] as $x) {
            $T[] = '• ' . ($x['date'] !== '' ? $x['date'] . ' — ' : '') . $x['titre'] . ($x['texte'] !== '' ? ' : ' . $sansMd($x['texte']) : '') . ($x['lieu'] !== '' ? ' (' . $x['lieu'] . ')' : '');
        }
    }
    $T[] = '';
    $T[] = 'Maison de l’Europe des Landes WIPSEE — ' . NL_CONTACT['adresse'];
    $T[] = NL_CONTACT['mail'] . ' — ' . NL_CONTACT['tel'];
    $texte = trim(preg_replace("/\n{3,}/", "\n\n", implode("\n", $T)));
    return [$html, $texte];
}

/** Rendu d'une génération (contenu actuel) : [html, texte]. */
function nl_rendu_generation(array $g): array
{
    $edition = nl_edition((int) $g['edition_id']);
    $c = json_decode((string) ($g['contenu'] ?? ''), true);
    if (!$edition || !is_array($c)) {
        return [(string) ($g['html'] ?? ''), (string) ($g['texte'] ?? '')];
    }
    return nl_rendu_wipsnews(nl_normaliser_contenu($c, nl_photos_edition((int) $edition['id']), [], false), $edition, nl_photos_edition((int) $edition['id']));
}

/** Enregistre un contenu modifié à la main (formulaire ou API). */
function nl_enregistrer_contenu(array $g, array $contenu, array $user): array
{
    $propre = nl_normaliser_contenu($contenu, nl_photos_edition((int) $g['edition_id']), [], false);
    nl_db()->prepare('UPDATE generations SET contenu = ?, objet = ?, modifie_le = ?, modifie_par = ? WHERE id = ?')
        ->execute([json_encode($propre, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), $propre['objet'], nl_maintenant(), (string) ($user['email'] ?? ''), $g['id']]);
    return $propre;
}
