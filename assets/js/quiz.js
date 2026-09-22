/* HexMind - quiz runner: navigation, countdown, per-question timing. */
(function () {
  'use strict';

  var form    = document.getElementById('quizForm');
  var slides  = Array.prototype.slice.call(document.querySelectorAll('.q-slide'));
  var nav     = document.getElementById('qnav');
  var timerEl = document.getElementById('timer');
  var counter = document.getElementById('answeredCount');
  var elapsed = document.getElementById('elapsed');
  if (!form || !slides.length) return;

  var limit    = (window.HEXMIND_QUIZ && window.HEXMIND_QUIZ.limit) || 600;
  var current  = 0;
  var started  = Date.now();
  var enteredAt = Date.now();          // when the visible question was opened
  var submitted = false;

  // ---------------------------------------------------------- navigator
  slides.forEach(function (_, i) {
    var b = document.createElement('button');
    b.type = 'button';
    b.className = 'q-dot';
    b.textContent = String(i + 1);
    b.addEventListener('click', function () { show(i); });
    nav.appendChild(b);
  });
  var dots = Array.prototype.slice.call(nav.children);

  /** Bank the time spent on the question being left. */
  function bankTime() {
    var field = slides[current].querySelector('.q-time');
    if (!field) return;
    var spent = Math.round((Date.now() - enteredAt) / 1000);
    field.value = String((parseInt(field.value, 10) || 0) + Math.max(0, spent));
  }

  function show(i) {
    if (i < 0 || i >= slides.length || i === current) return;
    bankTime();
    slides[current].hidden = true;
    current = i;
    slides[current].hidden = false;
    enteredAt = Date.now();
    paint();
    window.scrollTo({ top: 0, behavior: 'smooth' });
  }

  function paint() {
    var answered = 0;
    slides.forEach(function (s, i) {
      var picked = s.querySelector('input[type=radio]:checked');
      if (picked) answered++;
      dots[i].classList.toggle('answered', !!picked);
      dots[i].classList.toggle('current', i === current);
    });
    counter.textContent = String(answered);
  }

  // ------------------------------------------------------------ events
  form.addEventListener('click', function (ev) {
    if (ev.target.closest('.js-next')) show(current + 1);
    else if (ev.target.closest('.js-prev')) show(current - 1);
  });

  form.addEventListener('change', function (ev) {
    if (ev.target.matches('input[type=radio]')) {
      var slide = ev.target.closest('.q-slide');
      slide.querySelectorAll('.opt').forEach(function (o) { o.classList.remove('is-picked'); });
      ev.target.closest('.opt').classList.add('is-picked');
      paint();
    }
  });

  document.addEventListener('keydown', function (ev) {
    if (ev.target.matches('input, textarea')) return;
    if (ev.key === 'ArrowRight') show(current + 1);
    if (ev.key === 'ArrowLeft')  show(current - 1);
  });

  // ----------------------------------------------------------- countdown
  function tick() {
    var spent = Math.round((Date.now() - started) / 1000);
    var left  = Math.max(0, limit - spent);
    var m = Math.floor(left / 60), s = left % 60;
    timerEl.textContent = m + ':' + (s < 10 ? '0' : '') + s;
    timerEl.classList.toggle('warn', left <= 60);
    if (left === 0 && !submitted) doSubmit(true);
  }
  setInterval(tick, 1000);
  tick();

  function doSubmit(auto) {
    if (submitted) return;
    submitted = true;
    bankTime();
    elapsed.value = String(Math.round((Date.now() - started) / 1000));
    if (auto) {
      var b = document.getElementById('submitBtn');
      if (b) { b.disabled = true; b.textContent = 'Time up - submitting...'; }
    }
    form.submit();
  }

  form.addEventListener('submit', function (ev) {
    if (submitted) return;
    ev.preventDefault();
    var answered = slides.filter(function (s) { return s.querySelector('input:checked'); }).length;
    if (answered < slides.length) {
      var msg = 'You have answered ' + answered + ' of ' + slides.length +
                ' questions. Unanswered questions are marked wrong. Submit anyway?';
      if (!window.confirm(msg)) return;
    }
    doSubmit(false);
  });

  window.addEventListener('beforeunload', function (ev) {
    if (submitted) return;
    ev.preventDefault();
    ev.returnValue = '';
  });

  paint();
})();
