/**
 * Keeps the background queue moving, and shows the student that it is moving.
 *
 * On a server with cron this finds nothing to do and goes quiet after one
 * call. On a laptop with no cron - the way this is usually demonstrated - the
 * pages someone is already looking at drain the queue one job at a time, so
 * mastery scores, rewritten paths and fresh questions still arrive.
 */
(function () {
  'use strict';

  var script  = document.currentScript;
  var workUrl = script && script.dataset.workUrl;
  var token   = (document.querySelector('meta[name="csrf-token"]') || {}).content;
  if (!workUrl || !token) return;

  var indicator = null;
  var idleRuns  = 0;

  function showWorking(queued) {
    if (!indicator) {
      indicator = document.createElement('div');
      indicator.className = 'ai-working';
      indicator.style.cssText = 'position:fixed;right:18px;bottom:18px;z-index:80;' +
        'padding:8px 14px;border-radius:999px;background:rgba(255,255,255,.82);' +
        'border:1px solid rgba(16,21,50,.08);box-shadow:0 8px 24px -12px rgba(16,21,50,.35);' +
        '-webkit-backdrop-filter:blur(14px);backdrop-filter:blur(14px)';
      document.body.appendChild(indicator);
    }
    indicator.innerHTML = '<span class="spark"></span><span></span>';
    indicator.lastChild.textContent = queued === 1
      ? 'Working on 1 background task'
      : 'Working on ' + queued + ' background tasks';
  }

  function hideWorking() {
    if (!indicator) return;
    indicator.remove();
    indicator = null;
  }

  function tick() {
    // A hidden tab should not be spending anyone's model budget.
    if (document.hidden) { setTimeout(tick, 5000); return; }

    fetch(workUrl, {
      method: 'POST',
      headers: { 'X-CSRF-Token': token, 'Content-Type': 'application/json' },
      credentials: 'same-origin'
    })
      .then(function (r) { return r.ok ? r.json() : null; })
      .then(function (d) {
        if (!d) { hideWorking(); return; }

        if (d.queued > 0) {
          showWorking(d.queued);
          idleRuns = 0;
          setTimeout(tick, 1200);
          return;
        }

        hideWorking();
        // Nothing waiting: fall back to a slow poll, then stop entirely.
        if (++idleRuns < 3) setTimeout(tick, 30000);
      })
      .catch(function () { hideWorking(); });
  }

  /* ---- dashboard narration ------------------------------------------- */
  /* The numbers are the page. The sentence about them arrives afterwards, and
     if it never arrives the placeholder simply disappears. */
  function narrate() {
    var slot = document.querySelector('[data-ai-narrate]');
    if (!slot) return;

    var url = slot.getAttribute('data-ai-narrate');
    fetch(url, { credentials: 'same-origin' })
      .then(function (r) { return r.ok ? r.json() : null; })
      .then(function (d) {
        if (!d || !d.text) { slot.remove(); return; }
        slot.textContent = d.text;
        slot.hidden = false;
      })
      .catch(function () { slot.remove(); });
  }

  // Let the page finish painting before asking the server for more work.
  function start() { narrate(); setTimeout(tick, 1500); }
  if (document.readyState === 'complete') start();
  else window.addEventListener('load', start);
})();
