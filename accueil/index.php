<?php
// ============================================================
//  Page d'atterrissage publique (sans connexion) — servie à la racine « / » (réécriture dans .htaccess)
//  Remplace l'accueil de wipseeconnect.eu : candidature, rendez-vous, e-learning (resté sur wipseeconnect.eu).
// ============================================================

require_once dirname(__DIR__) . '/lib/demandes.php';

$projets = demandes_lieux(true);
$e = fn ($s) => htmlspecialchars((string) $s);

demandes_public_debut('Votre espace mobilité et formation citoyenne', 'accueil');
?>
<section class="wp-acc-hero">
  <div class="wp-acc-hero__inner">
    <p class="wp-acc-hero__eyebrow">Maison de l’Europe des Landes · Wipsee</p>
    <h1 class="wp-acc-hero__titre">Votre espace mobilité et formation citoyenne</h1>
    <p class="wp-acc-hero__texte">Candidatez à nos projets, prenez rendez-vous avec un conseiller et accédez à nos ressources pédagogiques.</p>
    <div class="wp-acc-hero__actions">
      <a class="wip-btn wp-acc-btn wp-acc-btn--plein" href="/candidature/">Candidater</a>
      <a class="wip-btn wp-acc-btn wp-acc-btn--clair" href="/rdv/">Prendre rendez-vous</a>
    </div>
  </div>
</section>

<div class="wp-dem-page wp-acc">
  <h2 class="wp-acc-rubrique">Accès rapide</h2>
  <div class="wp-acc-acces">
    <a class="wp-acc-carte" href="/candidature/">
      <span class="wp-acc-carte__icone wp-acc-carte__icone--bleu" aria-hidden="true"><?= portal_icon('pen', 24) ?></span>
      <span class="wp-acc-carte__corps"><span class="wp-acc-carte__titre">Candidature</span><span class="wp-acc-carte__desc">Mobilité, stage, service civique, bénévolat : sans créer de compte, vous suivez votre dossier avec un lien personnel.</span></span>
      <span class="wp-acc-carte__fleche" aria-hidden="true">›</span>
    </a>
    <a class="wp-acc-carte" href="/rdv/">
      <span class="wp-acc-carte__icone wp-acc-carte__icone--vert" aria-hidden="true"><?= portal_icon('calendar', 24) ?></span>
      <span class="wp-acc-carte__corps"><span class="wp-acc-carte__titre">Rendez-vous / information</span><span class="wp-acc-carte__desc">Une question, un projet ? Un conseiller vous répond en visio, à Pontonx-sur-l’Adour ou par téléphone.</span></span>
      <span class="wp-acc-carte__fleche" aria-hidden="true">›</span>
    </a>
    <a class="wp-acc-carte" href="<?= $e(DEMANDES_ELEARNING_URL) ?>" target="_blank" rel="noopener">
      <span class="wp-acc-carte__icone wp-acc-carte__icone--rose" aria-hidden="true"><?= portal_icon('book', 24) ?></span>
      <span class="wp-acc-carte__corps"><span class="wp-acc-carte__titre">E-learning</span><span class="wp-acc-carte__desc">Cours en ligne pour développer vos compétences (sur wipseeconnect.eu).</span></span>
      <span class="wp-acc-carte__fleche" aria-hidden="true">↗</span>
    </a>
  </div>

  <?php if ($projets): ?>
  <h2 class="wp-acc-rubrique">Projets de mobilité ouverts</h2>
  <div class="wp-acc-projets">
    <?php foreach ($projets as $l): $dates = trim(($l['date_debut'] ? 'Du ' . demandes_date_fr($l['date_debut']) : '') . ($l['date_fin'] ? ' au ' . demandes_date_fr($l['date_fin']) : '')); ?>
    <article class="wp-acc-projet">
      <h3 class="wp-acc-projet__nom"><?= $e($l['nom']) ?></h3>
      <?php if ($dates !== ''): ?><p class="wp-acc-projet__dates"><?= $e($dates) ?></p><?php endif; ?>
      <?php if ($l['description'] !== ''): ?><p class="wp-acc-projet__desc"><?= $e(mb_strimwidth($l['description'], 0, 220, '…')) ?></p><?php endif; ?>
      <div class="wp-acc-projet__actions">
        <a class="wip-btn wip-btn--secondary wip-btn--sm" href="/candidature/?type=mobilite&amp;projet=<?= (int) $l['id'] ?>">Candidater à ce projet</a>
        <?php if ($l['infopack_url'] !== ''): ?><a class="wip-btn wip-btn--tertiary wip-btn--sm" href="<?= $e($l['infopack_url']) ?>" target="_blank" rel="noopener">Info pack ↗</a><?php endif; ?>
      </div>
    </article>
    <?php endforeach; ?>
  </div>
  <?php endif; ?>

  <p class="wp-dem-aparte wp-acc-aparte">Vous avez déjà candidaté ? <a href="/candidature/lien.php">Retrouver mon lien de suivi</a>.<br>
  Membre de l’équipe Wipsee ? <a href="/equipe/">Connexion de l’équipe</a>.</p>
</div>
<?php demandes_public_fin(false);
