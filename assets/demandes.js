// Formulaires publics des demandes (RDV, candidatures) — affichage conditionnel, projets de mobilité, envoi unique.
(function () {
  var form = document.querySelector('[data-dem-form]');
  if (!form) return;

  function valeur(cle) {
    var els = form.querySelectorAll('[name="' + cle + '"]');
    if (!els.length) return '';
    var el = els[0];
    if (el.type === 'checkbox') return el.checked ? '1' : '';
    if (el.type === 'radio') {
      for (var i = 0; i < els.length; i++) if (els[i].checked) return els[i].value;
      return '';
    }
    return el.value;
  }

  function mineur() {
    var v = valeur('date_naissance');
    if (!/^\d{4}-\d{2}-\d{2}$/.test(v)) return false;
    var n = new Date(v + 'T00:00:00'), a = new Date();
    var age = a.getFullYear() - n.getFullYear();
    if (a.getMonth() < n.getMonth() || (a.getMonth() === n.getMonth() && a.getDate() < n.getDate())) age--;
    return age < 18;
  }

  function cond(el, prefixe) {
    if (el.hasAttribute('data-' + prefixe + '-mineur')) return mineur();
    var cle = el.getAttribute('data-' + prefixe + '-cle');
    if (cle === null) return null;
    return valeur(cle) === el.getAttribute('data-' + prefixe + '-val');
  }

  function maj() {
    form.querySelectorAll('[data-si-cle],[data-si-mineur]').forEach(function (el) {
      var ok = cond(el, 'si');
      el.hidden = !ok;
      el.querySelectorAll('input,select,textarea').forEach(function (i) { i.disabled = !ok; });
    });
    form.querySelectorAll('[data-requis-cle],[data-requis-mineur]').forEach(function (el) {
      var ok = !!cond(el, 'requis');
      el.querySelectorAll('input,select,textarea').forEach(function (i) { if (i.type !== 'checkbox') i.required = ok; });
      var e = el.querySelector('[data-req-cond]');
      if (e) e.hidden = !ok;
    });
    // Description du projet de mobilité choisi
    var lieux = document.getElementById('dem-lieux'), sel = form.querySelector('[name="lieu_id"]');
    if (lieux && sel) {
      var info = document.getElementById('dem-lieu-info');
      if (!info) {
        info = document.createElement('div');
        info.id = 'dem-lieu-info';
        info.className = 'wp-dem-lieu';
        sel.parentNode.appendChild(info);
      }
      var l = JSON.parse(lieux.textContent)[sel.value];
      info.hidden = !l || (!l.description && !l.dates && !l.infopack);
      info.textContent = '';
      if (l) {
        if (l.dates) { var d = document.createElement('strong'); d.textContent = l.dates; info.appendChild(d); }
        if (l.description) { var p = document.createElement('p'); p.textContent = l.description; info.appendChild(p); }
        if (l.infopack && /^https?:\/\//i.test(l.infopack)) {
          var a = document.createElement('a'); a.href = l.infopack; a.target = '_blank'; a.rel = 'noopener';
          a.className = 'wp-dem-infopack'; a.textContent = 'Lire l’info pack du projet ↗'; info.appendChild(a);
        }
      }
    }
  }

  form.addEventListener('change', maj);
  form.addEventListener('input', function (e) { if (e.target.name === 'date_naissance') maj(); });
  maj();

  // Au moins une case cochée (attentes)
  form.addEventListener('submit', function (e) {
    var bloque = false;
    form.querySelectorAll('[data-une-au-moins]').forEach(function (fs) {
      if (!fs.querySelector('input:checked')) {
        bloque = true;
        fs.classList.add('wp-dem-choix--erreur');
        fs.scrollIntoView({ behavior: 'smooth', block: 'center' });
      } else fs.classList.remove('wp-dem-choix--erreur');
    });
    if (!bloque && !form.checkValidity()) {
      bloque = true;
      form.reportValidity();
    }
    if (bloque) { e.preventDefault(); return; }
    var b = form.querySelector('button[type=submit]');
    if (b) { b.disabled = true; b.textContent = 'Envoi en cours…'; }
  });
})();
