// Dengue alarm: on every page, watches for a new dengue-vector detection (Aedes aegypti etc.)
// and shows a full-screen alert with a looping siren until someone acknowledges it.
(() => {
  const API = 'api/device_control.php';
  const POLL_MS = 2000;
  const RECENT_SECONDS = 120;          // on page load, still alert for detections this recent
  const MAX_SIREN_MS = 5 * 60 * 1000;  // stop the sound by itself after 5 minutes
  const ACK_KEY = 'dengueAlertAckId';  // shared across tabs/pages

  const esc = (s) => String(s ?? '').replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
  const ackedId = () => parseInt(localStorage.getItem(ACK_KEY) || '0', 10);

  let firstPoll = true;
  let shownId = 0;
  let overlay = null;

  // ---------- Siren (Web Audio, no sound file needed) ----------
  let audioCtx = null;
  let sirenTimer = null;
  let sirenStopAt = 0;

  function unlockAudio() {
    if (!audioCtx) {
      const Ctx = window.AudioContext || window.webkitAudioContext;
      if (Ctx) audioCtx = new Ctx();
    }
    if (audioCtx && audioCtx.state === 'suspended') audioCtx.resume();
    updateSoundHint();
  }
  ['click', 'keydown', 'touchstart'].forEach((ev) => document.addEventListener(ev, unlockAudio, { passive: true }));

  function beep(freq, start, dur) {
    const osc = audioCtx.createOscillator();
    const gain = audioCtx.createGain();
    osc.type = 'square';
    osc.frequency.setValueAtTime(freq, start);
    gain.gain.setValueAtTime(0.0001, start);
    gain.gain.exponentialRampToValueAtTime(0.25, start + 0.02);
    gain.gain.exponentialRampToValueAtTime(0.0001, start + dur);
    osc.connect(gain).connect(audioCtx.destination);
    osc.start(start);
    osc.stop(start + dur + 0.05);
  }

  function sirenCycle() {
    if (Date.now() > sirenStopAt) return stopSiren();
    if (!audioCtx || audioCtx.state !== 'running') return;
    const t = audioCtx.currentTime;
    beep(960, t, 0.25);
    beep(720, t + 0.3, 0.25);
    beep(960, t + 0.6, 0.25);
    beep(720, t + 0.9, 0.25);
  }

  function startSiren() {
    stopSiren();
    sirenStopAt = Date.now() + MAX_SIREN_MS;
    sirenCycle();
    sirenTimer = setInterval(sirenCycle, 1600);
  }

  function stopSiren() {
    clearInterval(sirenTimer);
    sirenTimer = null;
  }

  function updateSoundHint() {
    const hint = overlay?.querySelector('.dengue-sound');
    if (hint) hint.classList.toggle('hidden', !!audioCtx && audioCtx.state === 'running');
  }

  // ---------- Tab title flashing ----------
  const baseTitle = document.title;
  let titleTimer = null;
  function flashTitle(on) {
    clearInterval(titleTimer);
    document.title = baseTitle;
    if (!on) return;
    let alt = false;
    titleTimer = setInterval(() => {
      alt = !alt;
      document.title = alt ? '🚨 DENGUE MOSQUITO!' : baseTitle;
    }, 800);
  }

  // ---------- Alert overlay ----------
  function showAlert(d) {
    shownId = d.id;
    overlay?.remove();
    overlay = document.createElement('div');
    overlay.className = 'dengue-overlay';
    overlay.setAttribute('role', 'alertdialog');
    overlay.innerHTML = `
      <div class="dengue-box">
        <div class="dengue-head">🚨 DENGUE MOSQUITO DETECTED</div>
        ${d.image ? `<img src="${esc(d.image)}" alt="Detected mosquito">` : ''}
        <h2><em>${esc(d.species || 'Aedes')}</em></h2>
        ${d.common_name ? `<p class="dengue-common">${esc(d.common_name)}</p>` : ''}
        <p>Confidence <strong>${d.confidence}%</strong> · ${esc(new Date(d.created_at).toLocaleString())}</p>
        <p class="dengue-advice">This mosquito can spread <strong>dengue</strong>. Remove standing water,
          use repellent, and cover skin. See a doctor if you have a sudden high fever.</p>
        <p class="dengue-sound hidden">🔇 Tap anywhere to turn the alarm sound on.</p>
        <button class="btn primary dengue-ack">Acknowledge &amp; stop alarm</button>
      </div>`;
    document.body.appendChild(overlay);
    overlay.querySelector('.dengue-ack').addEventListener('click', acknowledge);
    updateSoundHint();
    startSiren();
    flashTitle(true);
    if (navigator.vibrate) navigator.vibrate([400, 200, 400, 200, 400]);
  }

  function hideAlert() {
    overlay?.remove();
    overlay = null;
    shownId = 0;
    stopSiren();
    flashTitle(false);
  }

  function acknowledge() {
    localStorage.setItem(ACK_KEY, String(shownId));
    hideAlert();
  }

  // Another tab acknowledged it -> close here too.
  window.addEventListener('storage', (e) => {
    if (e.key === ACK_KEY && shownId && ackedId() >= shownId) hideAlert();
  });

  // ---------- Polling ----------
  async function poll() {
    try {
      const res = await fetch(API, { cache: 'no-store' });
      if (!res.ok) return;
      const d = (await res.json()).detection;
      if (!d || !d.dengue || d.id <= ackedId() || d.id === shownId) return;
      // On page load, don't alarm for old detections.
      if (firstPoll && d.age_seconds > RECENT_SECONDS) {
        localStorage.setItem(ACK_KEY, String(d.id));
        return;
      }
      showAlert(d);
    } catch {
      // server unreachable: try again next time
    } finally {
      firstPoll = false;
    }
  }

  // Let other scripts (Identify page) trigger an immediate check after a new result.
  window.checkDengueAlert = poll;

  poll();
  setInterval(poll, POLL_MS);
})();
