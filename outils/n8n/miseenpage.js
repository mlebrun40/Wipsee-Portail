// Met en page la WIPS'NEWS (HTML d'e-mail, d'après le modèle Canva « Newsletter - Proposition de modèle »)
// à partir de la réponse JSON de l'IA, puis prépare le retour vers le portail.
const d = $('Demande du portail').first().json.body;
const rep = $input.first().json;
const retour = { generation_id: d.generation_id, jeton: d.jeton, retour_url: d.retour_url };

try {
  // ── Lecture de la réponse de l'IA ──
  let r;
  if (rep.error) throw new Error('IA indisponible : ' + (rep.error.message || JSON.stringify(rep.error)));
  let brut = typeof rep.text === 'string' ? rep.text : JSON.stringify(rep.text || rep.output || '');
  brut = brut.replace(/^\s*```(?:json)?/i, '').replace(/```\s*$/, '').trim();
  r = JSON.parse(brut.slice(brut.indexOf('{'), brut.lastIndexOf('}') + 1));

  // ── Charte (couleurs du modèle Canva / design system Wipsee) ──
  const C = { petrole: '#4F7E7D', petroleFonce: '#3F6766', ocre: '#D7AA31', ocreTexte: '#8A6A12', encre: '#1E2B2A', gris: '#52615F', creme: '#FBF8F1', fond: '#F1F3F2', bord: '#E3E7E5', blanc: '#FFFFFF' };
  const POLICE = "'Dosis','Trebuchet MS',Arial,Helvetica,sans-serif";
  const TEXTE = "Arial,Helvetica,sans-serif";
  const CONTACT = { mail: 'contact@maison-europe-wipsee.fr', tel: '06 49 87 17 36', adresse: '5 rue de Lesbordes, 40465 Pontonx-sur-l’Adour', site: 'https://www.maison-europe-wipsee.fr' };
  const LOGO = d.logo || 'https://cdn.jsdelivr.net/gh/MDE40-Wipsee/Wipsee-Design-System@v1.0.0/assets/logos/wipsee-logo-horizontal.png';

  const e = t => String(t == null ? '' : t).replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;');
  const MAJ = t => String(t || '').toLocaleUpperCase('fr-FR');
  const lien2 = (g, t) => (g ? '<strong>' + e(g) + '</strong>' + (/^\s*[:,.;!?]/.test(t || '') ? '' : ' : ') : '');
  const enrichi = t => e(t).replace(/\*\*(.+?)\*\*/g, '<strong>$1</strong>');
  const paras = (t, coul, taille) => String(t || '').split(/\n\s*\n/).map(x => x.trim()).filter(Boolean)
    .map(x => `<p style="margin:0 0 12px;font-family:${TEXTE};font-size:${taille || 15}px;line-height:1.6;color:${coul || C.encre};">${enrichi(x).replace(/\n/g, '<br>')}</p>`).join('');

  // Références photos / liens fournies par le portail
  const photos = {}, liens = {};
  for (const p of d.projets || []) for (const x of p.elements || []) {
    if (x.type === 'photo') photos[x.ref] = x;
    if (x.type === 'lien') liens[x.ref] = x;
  }
  const utilisees = new Set();
  const prendre = (refs, table) => (Array.isArray(refs) ? refs : []).filter(k => table[k] && !utilisees.has(k)).map(k => { utilisees.add(k); return table[k]; });

  const img = (p, largeur, rayon) => `<img src="${e(p.url)}" alt="${e(p.legende || '')}" width="${largeur}" style="display:block;width:100%;max-width:${largeur}px;height:auto;border:0;border-radius:${rayon || 12}px;">`;
  const legende = p => (p.legende || p.credit) ? `<p style="margin:6px 0 0;font-family:${TEXTE};font-size:12px;line-height:1.4;color:${C.gris};">${e(p.legende)}${p.credit ? ' <span style="color:#8A9593;">© ' + e(p.credit) + '</span>' : ''}</p>` : '';
  const boutonsLiens = (ls, clair) => ls.map(l => `<p style="margin:10px 0 0;"><a href="${e(l.url)}" style="font-family:${TEXTE};font-size:14px;font-weight:bold;color:${clair ? C.blanc : C.petrole};text-decoration:underline;text-decoration-color:${C.ocre};">→ ${e(l.titre || l.description || l.url)}</a></p>`).join('');
  const titreSection = t => `<tr><td class="wn-pad" style="padding:30px 32px 12px;"><h2 style="margin:0;font-family:${POLICE};font-size:21px;line-height:1.3;font-weight:700;color:${C.petrole};">${e(t)}</h2></td></tr>`;

  // ── Article : carte pétrole + photo (côté alterné), comme dans le modèle ──
  let n = 0;
  const article = (a, une) => {
    const ph = prendre(a.photos, photos), ls = prendre(a.liens, liens);
    const gauche = n++ % 2 === 0;
    const carte = `<td class="wn-col" valign="top" style="background:${C.petrole};border-radius:14px;padding:22px 22px 14px;">
        ${une ? `<p style="margin:0 0 8px;font-family:${POLICE};font-size:12px;letter-spacing:2px;font-weight:700;color:${C.ocre};">À LA UNE</p>` : ''}
        <h3 style="margin:0 0 10px;font-family:${POLICE};font-size:${une ? 20 : 17}px;line-height:1.3;font-weight:700;color:${C.blanc};">${e(MAJ(a.titre))}</h3>
        ${paras(a.texte, C.blanc, 14)}${boutonsLiens(ls, true)}</td>`;
    let bloc;
    if (ph.length && !une) {
      const photo = `<td class="wn-col" valign="top" width="230" style="width:230px;">${img(ph[0], 230)}${legende(ph[0])}</td>`;
      bloc = `<table role="presentation" width="100%" cellpadding="0" cellspacing="0"><tr>${gauche ? carte + '<td class="wn-sep" width="16" style="width:16px;"></td>' + photo : photo + '<td class="wn-sep" width="16" style="width:16px;"></td>' + carte}</tr></table>`;
    } else if (ph.length) {
      bloc = `${img(ph[0], 536)}${legende(ph[0])}<div style="height:14px;"></div><table role="presentation" width="100%" cellpadding="0" cellspacing="0"><tr>${carte}</tr></table>`;
    } else {
      bloc = `<table role="presentation" width="100%" cellpadding="0" cellspacing="0"><tr>${carte}</tr></table>`;
    }
    const autres = ph.slice(1, 3);
    if (autres.length) {
      bloc += `<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="margin-top:14px;"><tr>${autres.map((p, i) => `${i ? '<td class="wn-sep" width="16" style="width:16px;"></td>' : ''}<td class="wn-col" valign="top" width="${autres.length > 1 ? 260 : 536}">${img(p, autres.length > 1 ? 260 : 536)}${legende(p)}</td>`).join('')}</tr></table>`;
    }
    return `<tr><td class="wn-pad" style="padding:10px 32px 18px;">${bloc}</td></tr>`;
  };

  // ── En-tête : logo, photo, carte « WIPS'NEWS / MOIS – ANNÉE » ──
  const mois = String(d.edition.mois_nom || '').toUpperCase(), annee = String(d.edition.annee || '');
  const espace = s => s.split('').join(' ');
  const une = r.a_la_une && r.a_la_une.titre ? r.a_la_une : null;
  const refsUne = une && Array.isArray(une.photos) ? une.photos : [];
  // Bandeau : uniquement une photo paysage (une photo portrait ferait un bandeau démesuré), de préférence celle de la une
  const paysage = p => p && p.largeur > 0 && p.largeur >= p.hauteur * 1.25;
  const photoEntete = refsUne.map(k => photos[k]).find(paysage) || Object.values(photos).find(paysage);
  const entete = `
  <tr><td align="center" style="padding:26px 32px 18px;"><img src="${e(LOGO)}" alt="Maison de l'Europe des Landes WIPSEE" width="170" style="display:block;width:170px;height:auto;border:0;"></td></tr>
  ${photoEntete ? `<tr><td style="padding:0;"><img src="${e(photoEntete.url)}" alt="" width="600" style="display:block;width:100%;max-width:600px;height:auto;border:0;"></td></tr>` : ''}
  <tr><td class="wn-pad" style="padding:${photoEntete ? '20px 48px 0' : '34px 48px'};${photoEntete ? '' : 'background:' + C.petrole + ';'}"><table role="presentation" width="100%" cellpadding="0" cellspacing="0"><tr>
    <td align="center" style="background:${C.blanc};border-radius:18px;padding:22px 18px 20px;${photoEntete ? 'border:1px solid ' + C.bord + ';' : ''}">
      <p class="wn-titre" style="margin:0;font-family:${POLICE};font-size:46px;line-height:1.05;font-weight:800;color:${C.ocre};letter-spacing:1px;">WIPS’NEWS</p>
      <p class="wn-mois" style="margin:10px 0 0;font-family:${POLICE};font-size:18px;font-weight:700;color:${C.encre};letter-spacing:2px;">${e(espace(mois))} – ${e(espace(annee))}</p>
    </td></tr></table></td></tr>`;

  // ── Édito ──
  const ed = r.edito || {};
  const points = (ed.points || []).filter(p => p && (p.gras || p.texte));
  const edito = `
  <tr><td style="padding:30px 32px 6px;" align="center"><h2 style="margin:0;font-family:${POLICE};font-size:20px;font-weight:700;color:${C.encre};">L’édito :</h2></td></tr>
  <tr><td class="wn-pad" style="padding:8px 32px 10px;"><table role="presentation" width="100%" cellpadding="0" cellspacing="0"><tr>
    <td valign="top" width="34" style="width:34px;font-family:Georgia,serif;font-size:46px;line-height:1;color:${C.encre};">“</td>
    <td valign="top" style="padding:6px 4px 0;">
      ${(ed.paragraphes || []).map(p => paras(p, C.encre, 15)).join('')}
      ${points.length ? `<ul style="margin:0 0 12px;padding-left:20px;">${points.map(p => `<li style="margin:0 0 6px;font-family:${TEXTE};font-size:15px;line-height:1.55;color:${C.encre};">${lien2(p.gras, p.texte)}${enrichi(p.texte)}</li>`).join('')}</ul>` : ''}
      ${ed.conclusion ? paras(ed.conclusion, C.encre, 15) : ''}
      ${d.signature_edito ? `<p style="margin:4px 0 0;font-family:${TEXTE};font-size:16px;font-weight:bold;color:${C.encre};">— ${e(d.signature_edito)}</p>` : ''}
    </td>
    <td valign="bottom" width="34" style="width:34px;font-family:Georgia,serif;font-size:46px;line-height:1;color:${C.encre};text-align:right;">”</td>
  </tr></table></td></tr>`;

  // ── Articles ──
  let corps = '';
  if (une) corps += titreSection(une.projet || 'À la une') + article(une, true);
  for (const a of (r.articles || []).filter(a => a && a.titre)) corps += article(a, false);

  // ── En bref ──
  const eb = r.en_bref && (r.en_bref.points || []).length ? r.en_bref : null;
  const enBref = eb ? `
  <tr><td class="wn-pad" style="padding:12px 32px 18px;"><table role="presentation" width="100%" cellpadding="0" cellspacing="0"><tr><td style="background:${C.creme};border:1px solid ${C.bord};border-radius:14px;padding:22px 24px 12px;">
    <p style="margin:0 0 4px;font-family:${POLICE};font-size:13px;letter-spacing:2px;font-weight:700;color:${C.ocreTexte};">EN BREF</p>
    ${eb.titre ? `<h3 style="margin:0 0 8px;font-family:${POLICE};font-size:18px;font-weight:700;color:${C.petrole};">${e(eb.titre)}</h3>` : ''}
    ${eb.intro ? paras(eb.intro, C.encre, 14) : ''}
    <ul style="margin:0 0 10px;padding-left:20px;">${eb.points.map(p => `<li style="margin:0 0 8px;font-family:${TEXTE};font-size:14px;line-height:1.55;color:${C.encre};">${p.gras ? '<strong>' + e(p.gras) + '</strong> : ' : ''}${enrichi(p.texte)}</li>`).join('')}</ul>
  </td></tr></table></td></tr>` : '';

  // ── À venir ──
  const av = (r.a_venir || []).filter(x => x && x.titre);
  const aVenir = av.length ? titreSection('À venir') + `<tr><td class="wn-pad" style="padding:0 32px 18px;">${av.map(x => `
    <table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="margin:0 0 12px;"><tr>
      <td width="6" style="width:6px;background:${C.ocre};border-radius:3px;"></td>
      <td style="padding:4px 0 4px 16px;">
        ${x.date ? `<p style="margin:0;font-family:${POLICE};font-size:13px;font-weight:700;letter-spacing:1px;color:${C.ocreTexte};text-transform:uppercase;">${e(x.date)}</p>` : ''}
        <p style="margin:2px 0 4px;font-family:${POLICE};font-size:17px;font-weight:700;color:${C.encre};">${e(MAJ(x.titre))}</p>
        ${x.texte ? `<p style="margin:0;font-family:${TEXTE};font-size:14px;line-height:1.5;color:${C.encre};">${enrichi(x.texte)}</p>` : ''}
        ${x.lieu ? `<p style="margin:4px 0 0;font-family:${TEXTE};font-size:13px;color:${C.gris};">Lieu : ${e(x.lieu)}</p>` : ''}
      </td></tr></table>`).join('')}</td></tr>` : '';

  // ── Pied : merci + contact ──
  const pied = `
  <tr><td style="padding:24px 32px 8px;" align="center">
    <h2 style="margin:0 0 8px;font-family:${POLICE};font-size:21px;font-weight:700;color:${C.petrole};">Merci !</h2>
    <p style="margin:0 0 16px;font-family:${TEXTE};font-size:14px;line-height:1.6;color:${C.encre};">Cette newsletter est le fruit du travail collectif des salariés, des volontaires et des bénévoles de la Maison de l’Europe des Landes WIPSEE. Merci à toutes celles et ceux qui y contribuent !</p>
    <table role="presentation" cellpadding="0" cellspacing="0"><tr><td style="background:${C.ocre};border-radius:999px;"><a href="mailto:${CONTACT.mail}" style="display:inline-block;padding:12px 28px;font-family:${POLICE};font-size:16px;font-weight:700;color:${C.encre};text-decoration:none;">Nous écrire !</a></td></tr></table>
  </td></tr>
  <tr><td style="padding:22px 32px 26px;background:${C.petrole};" align="center">
    <p style="margin:0;font-family:${TEXTE};font-size:13px;line-height:1.7;color:${C.blanc};"><strong>Maison de l’Europe des Landes WIPSEE</strong><br>${e(CONTACT.adresse)}<br><a href="mailto:${CONTACT.mail}" style="color:${C.blanc};">${CONTACT.mail}</a> · ${CONTACT.tel}</p>
  </td></tr>`;

  const objet = String(r.objet || `WIPS’NEWS — ${d.edition.mois_nom} ${annee}`).slice(0, 200);
  const html = `<!doctype html>
<html lang="fr"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>${e(objet)}</title>
<link href="https://fonts.googleapis.com/css2?family=Dosis:wght@500;700;800&display=swap" rel="stylesheet">
<style>body{margin:0;padding:0;background:${C.fond};}img{-ms-interpolation-mode:bicubic;}@media (max-width:620px){.wn-page{width:100%!important;border-radius:0!important;}.wn-pad{padding-left:16px!important;padding-right:16px!important;}.wn-titre{font-size:34px!important;}.wn-mois{font-size:14px!important;letter-spacing:1px!important;}.wn-col{display:block!important;width:100%!important;max-width:100%!important;box-sizing:border-box!important;}.wn-col img{max-width:100%!important;}.wn-sep{display:none!important;}.wn-col+.wn-sep+.wn-col,.wn-sep+.wn-col{margin-top:14px!important;}}</style></head>
<body style="margin:0;padding:0;background:${C.fond};">
<span style="display:none!important;opacity:0;color:${C.fond};font-size:1px;line-height:1px;max-height:0;overflow:hidden;">${e(r.preheader || '')}</span>
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:${C.fond};"><tr><td align="center" style="padding:24px 0;">
<table role="presentation" class="wn-page" width="600" cellpadding="0" cellspacing="0" style="width:600px;max-width:600px;background:${C.blanc};border-radius:16px;overflow:hidden;">
${entete}${edito}${corps}${enBref}${aVenir}${pied}
</table></td></tr></table></body></html>`;

  // ── Version texte ──
  const sansMd = t => String(t || '').replace(/\*\*(.+?)\*\*/g, '$1');
  const T = [`WIPS'NEWS — ${d.edition.mois_nom} ${annee}`.toUpperCase(), '', "L'ÉDITO", ...(ed.paragraphes || []).map(sansMd), ...points.map(p => `• ${p.gras ? p.gras + ' : ' : ''}${sansMd(p.texte)}`), sansMd(ed.conclusion), d.signature_edito ? '— ' + d.signature_edito : ''];
  for (const a of [une, ...(r.articles || [])].filter(a => a && a.titre)) T.push('', MAJ(a.titre), sansMd(a.texte));
  if (eb) T.push('', 'EN BREF' + (eb.titre ? ' — ' + eb.titre : ''), sansMd(eb.intro), ...eb.points.map(p => `• ${p.gras ? p.gras + ' : ' : ''}${sansMd(p.texte)}`));
  if (av.length) T.push('', 'À VENIR', ...av.map(x => `• ${x.date ? x.date + ' — ' : ''}${x.titre}${x.texte ? ' : ' + sansMd(x.texte) : ''}${x.lieu ? ' (' + x.lieu + ')' : ''}`));
  T.push('', 'Maison de l’Europe des Landes WIPSEE — ' + CONTACT.adresse, CONTACT.mail + ' — ' + CONTACT.tel);
  const texte = T.filter(x => x !== undefined && x !== null).join('\n').replace(/\n{3,}/g, '\n\n').trim();

  return [{ json: { ...retour, statut: 'prete', objet, html, texte, modele: rep.modele || 'OVHcloud AI Endpoints' } }];
} catch (x) {
  return [{ json: { ...retour, statut: 'erreur', erreur: String(x.message || x).slice(0, 900) } }];
}
