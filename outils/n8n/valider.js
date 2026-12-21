// Lit la réponse JSON de l'IA et la renvoie telle quelle (contenu structuré) au portail.
// La mise en page, la photo obligatoire par article et l'édition manuelle sont faites par le portail
// (lib/newsletters-rendu.php) : n8n ne fait que la rédaction.
const d = $('Demande du portail').first().json.body;
const rep = $input.first().json;
const retour = { generation_id: d.generation_id, jeton: d.jeton, retour_url: d.retour_url };
try {
  if (rep.error) throw new Error('IA indisponible : ' + (rep.error.message || JSON.stringify(rep.error)));
  let brut = typeof rep.text === 'string' ? rep.text : JSON.stringify(rep.text || rep.output || '');
  brut = brut.replace(/^\s*```(?:json)?/i, '').replace(/```\s*$/, '').trim();
  const contenu = JSON.parse(brut.slice(brut.indexOf('{'), brut.lastIndexOf('}') + 1));
  if (!contenu || typeof contenu !== 'object') throw new Error('réponse de l\'IA illisible');
  return [{ json: { ...retour, statut: 'prete', contenu, modele: 'OVHcloud AI Endpoints (DeepSeek V4.1 Flash / Qwen3.5)' } }];
} catch (x) {
  return [{ json: { ...retour, statut: 'erreur', erreur: String(x.message || x).slice(0, 900) } }];
}
