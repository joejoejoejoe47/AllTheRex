document.addEventListener('DOMContentLoaded', function () {
  var mast = document.querySelector('.mast');
  var toggle = document.querySelector('.nav-toggle');
  if (mast && toggle) {
    toggle.addEventListener('click', function () {
      var open = mast.classList.toggle('is-open');
      toggle.setAttribute('aria-expanded', open ? 'true' : 'false');
    });
  }

  document.querySelectorAll('img.js-fallback').forEach(function (img) {
    img.addEventListener('error', function () {
      var fallback = document.createElement('div');
      fallback.className = 'monogram';
      fallback.textContent = img.getAttribute('data-initials') || '';
      fallback.setAttribute('role', 'img');
      fallback.setAttribute('aria-label', img.alt || 'Poster');
      img.replaceWith(fallback);
    });
  });

  var search = document.querySelector('[data-game-search]');
  if (search) {
    var cards = Array.prototype.slice.call(document.querySelectorAll('[data-game-card]'));
    var empty = document.querySelector('[data-game-empty]');
    var apply = function () {
      var q = search.value.trim().toLowerCase();
      var shown = 0;
      cards.forEach(function (card) {
        var hay = card.getAttribute('data-hay') || '';
        var match = q === '' || hay.indexOf(q) !== -1;
        card.hidden = !match;
        if (match) shown += 1;
      });
      if (empty) empty.hidden = shown !== 0;
    };
    search.addEventListener('input', apply);
  }
});
