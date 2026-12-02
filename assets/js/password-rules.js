/* S.P.O.T.-IT — password rules checklist
   assets/js/password-rules.js
   Mirrors config/security.php spotit_password_problem(). If you change a rule,
   change it in both places — the server is the one that actually enforces it. */
(function () {
  var RULES = {
    len:     function (p) { return p.length >= 8; },
    upper:   function (p) { return /[A-Z]/.test(p); },
    lower:   function (p) { return /[a-z]/.test(p); },
    num:     function (p) { return /\d/.test(p); },
    special: function (p) { return /[^A-Za-z0-9]/.test(p); }
  };

  /** Ticks each <li data-rule> in `list`; returns true when every rule passes. */
  window.spotitCheckPasswordRules = function (pw, list) {
    var all = true;
    Object.keys(RULES).forEach(function (k) {
      var ok = RULES[k](pw);
      all = all && ok;
      if (!list) return;
      var li = list.querySelector('[data-rule="' + k + '"]');
      if (!li) return;
      li.classList.toggle('is-met', ok);
      var i = li.querySelector('i');
      if (i) i.className = ok ? 'fa-solid fa-circle-check' : 'fa-solid fa-circle';
    });
    return all;
  };
})();
