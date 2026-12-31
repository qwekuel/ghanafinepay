// Small helpers for every page. The site still works without them.
(function () {
  // Show / hide on every password box
  document.querySelectorAll('input[type=password]').forEach(function (input) {
    var box = document.createElement('span'), button = document.createElement('button');
    box.className = 'pw';
    button.type = 'button';
    button.textContent = 'Show';
    button.setAttribute('aria-label', 'Show password');
    input.parentNode.insertBefore(box, input);
    box.append(input, button);
    function set(show) {
      input.type = show ? 'text' : 'password';
      button.textContent = show ? 'Hide' : 'Show';
      button.setAttribute('aria-label', show ? 'Hide password' : 'Show password');
    }
    button.addEventListener('click', function (e) { e.preventDefault(); set(input.type === 'password'); input.focus(); });
    if (input.form) input.form.addEventListener('submit', function () { set(false); });
  });
  // Ask before actions that are hard to undo, and block double submits
  document.addEventListener('submit', function (e) {
    var source = e.submitter && e.submitter.dataset.confirm ? e.submitter : e.target;
    if (source.dataset.confirm && !window.confirm(source.dataset.confirm)) { e.preventDefault(); return; }
    if (e.target.dataset.sent) { e.preventDefault(); return; }
    e.target.dataset.sent = '1';
  });
  window.addEventListener('pageshow', function () { document.querySelectorAll('form').forEach(function (f) { delete f.dataset.sent; }); });
  document.querySelectorAll('[data-print]').forEach(function (b) { b.addEventListener('click', function () { window.print(); }); });
})();
