/* HexMind - shared UI behaviour. */
(function () {
  'use strict';

  // Chatbot: submit on Enter, keep the log pinned to the newest message.
  var log = document.getElementById('chatLog');
  if (log) log.scrollTop = log.scrollHeight;

  document.querySelectorAll('.suggest').forEach(function (b) {
    b.addEventListener('click', function () {
      var input = document.getElementById('chatInput');
      if (!input) return;
      input.value = b.textContent.trim();
      input.form.requestSubmit ? input.form.requestSubmit() : input.form.submit();
    });
  });

  // Confirm destructive actions declaratively.
  document.querySelectorAll('[data-confirm]').forEach(function (el) {
    el.addEventListener('click', function (ev) {
      if (!window.confirm(el.getAttribute('data-confirm'))) ev.preventDefault();
    });
  });

  // Filter a table by typing, via [data-filter="#tableId"].
  document.querySelectorAll('[data-filter]').forEach(function (input) {
    var table = document.querySelector(input.getAttribute('data-filter'));
    if (!table) return;
    input.addEventListener('input', function () {
      var needle = input.value.toLowerCase();
      table.querySelectorAll('tbody tr').forEach(function (tr) {
        tr.hidden = needle !== '' && tr.textContent.toLowerCase().indexOf(needle) === -1;
      });
    });
  });
})();

// Accessible mobile navigation and quick search.
(function () {
  'use strict';
  var toggle = document.querySelector('.mobile-menu');
  var backdrop = document.querySelector('.nav-backdrop');
  var sidebar = document.getElementById('workspace-nav');
  var mobile = window.matchMedia('(max-width: 900px)');
  var focusBefore;
  function sync(closingFocus) {
    if (!toggle || !sidebar) return;
    var open = document.body.classList.contains('nav-open');
    toggle.setAttribute('aria-expanded', String(open));
    toggle.setAttribute('aria-label', open ? 'Close navigation' : 'Open navigation');
    sidebar.inert = mobile.matches && !open;
    if (backdrop) backdrop.hidden = !open;
    if (closingFocus && focusBefore) focusBefore.focus();
  }
  function close() { document.body.classList.remove('nav-open'); sync(true); }
  if (toggle) {
    toggle.addEventListener('click', function () {
      focusBefore = toggle;
      document.body.classList.toggle('nav-open');
      sync();
      if (document.body.classList.contains('nav-open')) sidebar.querySelector('a').focus();
    });
    backdrop.addEventListener('click', close);
    mobile.addEventListener('change', function () { document.body.classList.remove('nav-open'); sync(); });
    document.addEventListener('keydown', function (event) {
      if (event.key === 'Escape') close();
      if (event.key === 'Tab' && document.body.classList.contains('nav-open')) {
        var links = sidebar.querySelectorAll('a,button,input');
        var first = links[0], last = links[links.length - 1];
        if (event.shiftKey && document.activeElement === first) { event.preventDefault(); last.focus(); }
        if (!event.shiftKey && document.activeElement === last) { event.preventDefault(); first.focus(); }
      }
    });
    sync();
  }
  document.addEventListener('keydown', function (event) {
    if (event.key !== '/' || event.ctrlKey || event.metaKey || /INPUT|TEXTAREA|SELECT/.test(document.activeElement.tagName)) return;
    var search = document.querySelector('.quick-search input');
    if (search && search.offsetParent !== null) { event.preventDefault(); search.focus(); }
  });
  document.querySelectorAll('[data-demo-email]').forEach(function (button) {
    button.addEventListener('click', function () {
      document.getElementById('email').value = button.getAttribute('data-demo-email');
      document.getElementById('password').value = button.getAttribute('data-demo-password');
      document.getElementById('password').focus();
    });
  });
})();

(function () {
  document.querySelectorAll('[data-password-toggle]').forEach(function (button) {
    button.addEventListener('click', function () {
      var input = document.getElementById(button.getAttribute('data-password-toggle'));
      var show = input.type === 'password';
      input.type = show ? 'text' : 'password';
      button.setAttribute('aria-pressed', String(show));
      button.setAttribute('aria-label', show ? 'Hide password' : 'Show password');
    });
  });
  var help = document.querySelector('.help-toggle');
  if (help) help.addEventListener('click', function () {
    var panel = document.getElementById(help.getAttribute('aria-controls'));
    panel.hidden = !panel.hidden;
    help.setAttribute('aria-expanded', String(!panel.hidden));
  });
  var confirm = document.getElementById('password2');
  var password = document.getElementById('password');
  if (confirm && password) {
    function match() { confirm.setCustomValidity(confirm.value && confirm.value !== password.value ? 'The two passwords do not match.' : ''); }
    confirm.addEventListener('input', match);
    password.addEventListener('input', match);
  }
})();
