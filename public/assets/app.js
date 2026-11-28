(function () {
  'use strict';

  // Confirmation for destructive forms: <form data-confirm="...">
  document.addEventListener('submit', function (ev) {
    var form = ev.target;
    if (form && form.dataset && form.dataset.confirm) {
      if (!window.confirm(form.dataset.confirm)) {
        ev.preventDefault();
      }
    }
  });

  // Auto-submit selects (channel filter)
  document.querySelectorAll('select[data-autosubmit]').forEach(function (s) {
    s.addEventListener('change', function () { s.form.submit(); });
  });

  // ---- Player overlay ----
  var overlay = document.getElementById('player-overlay');
  var player = document.getElementById('player');
  var closeBtn = document.getElementById('player-close');

  function openPlayer(id) {
    if (!overlay || !player) { return; }
    player.src = '/media/video/' + encodeURIComponent(id);
    overlay.hidden = false;
    document.body.style.overflow = 'hidden';
    var p = player.play();
    if (p && p.catch) { p.catch(function () { /* autoplay may be blocked; controls remain */ }); }
  }

  function closePlayer() {
    if (!overlay || !player) { return; }
    player.pause();
    player.removeAttribute('src');
    player.load();            // stops any further loading
    overlay.hidden = true;
    document.body.style.overflow = '';
  }

  if (overlay && player) {
    document.querySelectorAll('.card-video').forEach(function (card) {
      card.addEventListener('click', function (ev) {
        if (ev.target.closest('.del')) { return; }
        openPlayer(card.dataset.id);
      });
      card.addEventListener('keydown', function (ev) {
        if ((ev.key === 'Enter' || ev.key === ' ') && ev.target === card) {
          ev.preventDefault();
          openPlayer(card.dataset.id);
        }
      });
    });
    closeBtn.addEventListener('click', closePlayer);
    overlay.addEventListener('click', function (ev) {
      if (ev.target === overlay) { closePlayer(); }   // click outside the player
    });
    document.addEventListener('keydown', function (ev) {
      if (ev.key === 'Escape' && !overlay.hidden) { closePlayer(); }
    });
  }

  // ---- Activity: lazy-load run detail lines ----
  document.querySelectorAll('details.run').forEach(function (d) {
    d.addEventListener('toggle', function () {
      var box = d.querySelector('.lines');
      if (!d.open || !box || box.dataset.loaded === '1') { return; }
      box.dataset.loaded = '1';
      fetch('/activity/lines?id=' + encodeURIComponent(d.dataset.run), { credentials: 'same-origin' })
        .then(function (r) { return r.text(); })
        .then(function (html) { box.innerHTML = html; })
        .catch(function () { box.textContent = 'Could not load the log.'; box.dataset.loaded = '0'; });
    });
  });
})();
