// Shared ESP32 relay controls. Works on any page that contains elements with these ids:
//   devModeAuto / devModeManual (buttons), devFanBtn / devAlarmBtn (buttons),
//   and optionally devModeHint, devReason, devOnline, devDetection, devError.
(() => {
  const API = 'api/device_control.php';
  const $ = (id) => document.getElementById(id);
  if (!$('devFanBtn')) return;

  let state = null;
  let busy = false;

  const esc = (s) => String(s ?? '').replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
  const setText = (id, text) => { if ($(id)) $(id).textContent = text; };

  async function call(body) {
    busy = true;
    try {
      const res = await fetch(API, body ? { method: 'POST', body: new URLSearchParams(body) } : { cache: 'no-store' });
      const data = await res.json();
      if (!res.ok) throw new Error(data.error || 'Request failed');
      $('devError')?.classList.add('hidden');
      state = data;
      render();
    } catch (e) {
      if ($('devError')) {
        $('devError').textContent = e.message;
        $('devError').classList.remove('hidden');
      }
    } finally {
      busy = false;
    }
  }

  function render() {
    const manual = state.mode === 'manual';
    $('devModeAuto').classList.toggle('active', !manual);
    $('devModeManual').classList.toggle('active', manual);

    setText('devModeHint', manual
      ? 'Manual: you switch the relays. Detections do not change them.'
      : `Auto: fan runs on standby and turns off for ${state.settings.fan_off_seconds}s when a mosquito is detected. `
        + `Diffuser turns on for ${state.settings.alarm_seconds}s on a dengue mosquito.`);

    for (const [key, id] of [['fan', 'devFanBtn'], ['alarm', 'devAlarmBtn']]) {
      const b = $(id);
      b.querySelector('.state').textContent = state[key] ? 'ON' : 'OFF';
      b.classList.toggle('on', state[key]);
      b.disabled = !manual;
      b.title = manual ? '' : 'Switch to Manual to control';
    }

    setText('devReason', state.reason);

    if ($('devOnline')) {
      const dev = state.device;
      $('devOnline').textContent = dev.online ? `ESP32 online${dev.ip ? ' (' + dev.ip + ')' : ''}` : 'ESP32 offline';
      $('devOnline').className = 'badge ' + (dev.online ? 'risk-none' : 'risk-high');
    }

    if ($('devLink')) {
      const ip = state.device.ip;
      const isLan = /^(192\.168|10\.|172\.(1[6-9]|2\d|3[01]))\./.test(ip || '');
      $('devLink').classList.toggle('hidden', !isLan);
      if (isLan) $('devLink').href = `http://${ip}/`;
    }

    if ($('devDetection')) {
      const d = state.detection;
      $('devDetection').innerHTML = d
        ? `#${d.id} · <em>${esc(d.species || 'unknown')}</em> (${d.confidence}%) · `
          + `${d.mosquito ? 'mosquito' : 'not a mosquito'}${d.dengue ? ' · <strong class="danger-text">dengue vector</strong>' : ''}`
          + `<br><span class="small">${new Date(d.created_at).toLocaleString()}</span>`
        : 'No detections yet.';
    }
  }

  $('devModeAuto').addEventListener('click', () => call({ mode: 'auto' }));
  $('devModeManual').addEventListener('click', () => call({ mode: 'manual' }));
  $('devFanBtn').addEventListener('click', () => state && call({ relay: 'fan', on: state.fan ? '0' : '1' }));
  $('devAlarmBtn').addEventListener('click', () => state && call({ relay: 'alarm', on: state.alarm ? '0' : '1' }));

  call();
  setInterval(() => { if (!busy) call(); }, 2000);
})();
