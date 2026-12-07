(() => {
  const $ = (id) => document.getElementById(id);
  const MAX_BYTES = 8 * 1024 * 1024;

  let selectedFile = null;   // File from upload
  let capturedData = null;   // data URL from camera
  let stream = null;
  let facingMode = 'environment';

  // ---------- Tabs ----------
  document.querySelectorAll('.tab').forEach((tab) => {
    tab.addEventListener('click', () => {
      document.querySelectorAll('.tab').forEach((t) => t.classList.toggle('active', t === tab));
      $('panel-upload').classList.toggle('hidden', tab.dataset.tab !== 'upload');
      $('panel-camera').classList.toggle('hidden', tab.dataset.tab !== 'camera');
      if (tab.dataset.tab !== 'camera') stopCamera();
    });
  });

  // ---------- Upload ----------
  const fileInput = $('fileInput');
  const dropzone = $('dropzone');

  fileInput.addEventListener('change', () => fileInput.files[0] && useFile(fileInput.files[0]));
  ['dragover', 'dragenter'].forEach((ev) => dropzone.addEventListener(ev, (e) => {
    e.preventDefault(); dropzone.classList.add('drag');
  }));
  ['dragleave', 'drop'].forEach((ev) => dropzone.addEventListener(ev, (e) => {
    e.preventDefault(); dropzone.classList.remove('drag');
  }));
  dropzone.addEventListener('drop', (e) => e.dataTransfer.files[0] && useFile(e.dataTransfer.files[0]));

  function useFile(file) {
    if (!/^image\/(jpeg|png|webp|gif)$/.test(file.type)) return showError('Please choose a JPG, PNG, WebP or GIF image.');
    if (file.size > MAX_BYTES) return showError('Image is larger than 8 MB.');
    selectedFile = file;
    capturedData = null;
    showPreview(URL.createObjectURL(file));
  }

  // ---------- Camera ----------
  async function startCamera() {
    stopCamera();
    if (!navigator.mediaDevices?.getUserMedia) {
      return showError('Camera is not supported here. Open the site via http://localhost or HTTPS.');
    }
    try {
      stream = await navigator.mediaDevices.getUserMedia({
        video: { facingMode, width: { ideal: 1920 }, height: { ideal: 1080 } }, audio: false,
      });
      $('video').srcObject = stream;
      $('cameraPlaceholder').classList.add('hidden');
      $('capture').disabled = false;
      $('switchCamera').disabled = false;
      $('autoDetect').disabled = false;
      $('startCamera').textContent = 'Restart camera';
    } catch (err) {
      showError('Could not access the camera: ' + err.message);
    }
  }

  function stopCamera() {
    setAuto(false);
    $('autoDetect').disabled = true;
    if (stream) stream.getTracks().forEach((t) => t.stop());
    stream = null;
    $('video').srcObject = null;
    $('cameraPlaceholder').classList.remove('hidden');
    $('capture').disabled = true;
    $('switchCamera').disabled = true;
  }

  $('startCamera').addEventListener('click', startCamera);
  $('switchCamera').addEventListener('click', () => {
    facingMode = facingMode === 'environment' ? 'user' : 'environment';
    startCamera();
  });
  $('capture').addEventListener('click', () => {
    const video = $('video');
    const canvas = $('canvas');
    canvas.width = video.videoWidth;
    canvas.height = video.videoHeight;
    canvas.getContext('2d').drawImage(video, 0, 0);
    capturedData = canvas.toDataURL('image/jpeg', 0.92);
    selectedFile = null;
    showPreview(capturedData);
    stopCamera();
  });

  // ---------- Auto detect ----------
  // Watches the live camera. When the picture changes (motion), it sends one frame to be identified.
  // The server saves the frame only if it is a mosquito; the gallery then updates.
  const AUTO_TICK_MS = 700;          // how often frames are compared
  const MIN_GAP_MS = 6000;           // at least this long between two checks (saves credits)
  const MOTION_PIXEL_DIFF = 28;      // per-pixel brightness change that counts as "changed"
  const MOTION_RATIO = 0.015;        // share of changed pixels that counts as motion

  let autoOn = false;
  let autoTimer = null;
  let autoBusy = false;
  let lastSentAt = 0;
  let prevFrame = null;
  let pendingMotion = false;
  const probe = document.createElement('canvas');
  probe.width = 64; probe.height = 48;
  const probeCtx = probe.getContext('2d', { willReadFrequently: true });

  function autoStatus(text, cls = '') {
    const el = $('autoStatus');
    el.textContent = text;
    el.className = 'auto-status ' + cls;
    el.classList.toggle('hidden', !text);
  }

  function setAuto(on) {
    autoOn = on;
    clearInterval(autoTimer);
    autoTimer = null;
    prevFrame = null;
    pendingMotion = false;
    const btn = $('autoDetect');
    btn.textContent = on ? '🎯 Auto detect: ON' : '🎯 Auto detect: OFF';
    btn.classList.toggle('on', on);
    if (on) {
      pendingMotion = true;            // check the first frame right away
      autoStatus('Watching for mosquitoes…');
      autoTimer = setInterval(autoTick, AUTO_TICK_MS);
    } else {
      autoStatus('');
    }
  }

  function motionDetected() {
    const video = $('video');
    if (!video.videoWidth) return false;
    probeCtx.drawImage(video, 0, 0, probe.width, probe.height);
    const px = probeCtx.getImageData(0, 0, probe.width, probe.height).data;
    const gray = new Uint8Array(probe.width * probe.height);
    for (let i = 0, j = 0; i < px.length; i += 4, j++) gray[j] = (px[i] * 3 + px[i + 1] * 6 + px[i + 2]) / 10;

    let changed = 0;
    if (prevFrame) {
      for (let j = 0; j < gray.length; j++) if (Math.abs(gray[j] - prevFrame[j]) > MOTION_PIXEL_DIFF) changed++;
    }
    prevFrame = gray;
    return changed / gray.length > MOTION_RATIO;
  }

  async function autoTick() {
    if (!autoOn || !stream) return;
    if (motionDetected()) pendingMotion = true;
    if (autoBusy || !pendingMotion || Date.now() - lastSentAt < MIN_GAP_MS) return;

    pendingMotion = false;
    autoBusy = true;
    lastSentAt = Date.now();
    autoStatus('Movement seen, checking for a mosquito…');

    const video = $('video');
    const canvas = $('canvas');
    canvas.width = video.videoWidth;
    canvas.height = video.videoHeight;
    canvas.getContext('2d').drawImage(video, 0, 0);

    const form = new FormData();
    form.append('image_data', canvas.toDataURL('image/jpeg', 0.92));
    form.append('auto', '1');

    try {
      const res = await fetch('api/identify.php', { method: 'POST', body: form });
      const data = await res.json().catch(() => ({ error: 'Server returned an invalid response.' }));
      if (!res.ok || data.error) throw new Error(data.error || 'Identification failed.');
      if (!autoOn) return;

      if (data.saved) {
        const r = data.result;
        const name = r.scientific_name || (r.genus ? r.genus + ' sp.' : 'mosquito');
        autoStatus(`✔ Mosquito captured: ${name} (${r.confidence}%). Still watching…`, 'found');
        hideError();
        $('resultEmpty').classList.add('hidden');
        renderResult(data, false);
        loadCaptures(data.id);
        window.checkDengueAlert?.();
      } else {
        autoStatus(`No mosquito (saw: ${data.result.detected_subject || 'nothing'}). Still watching…`);
      }
    } catch (err) {
      autoStatus('⚠ ' + err.message + ' Retrying on next movement…', 'error');
      if (/credit|rate limit|too many/i.test(err.message)) setAuto(false);
    } finally {
      autoBusy = false;
    }
  }

  $('autoDetect').addEventListener('click', () => setAuto(!autoOn));

  // ---------- Captured gallery ----------
  async function loadCaptures(highlightId = null) {
    const grid = $('captureGrid');
    try {
      const res = await fetch('api/captures.php', { cache: 'no-store' });
      const data = await res.json();
      $('captureCount').textContent = `(${data.count})`;
      if (!data.items.length) {
        grid.innerHTML = '<p class="muted">No mosquitoes captured yet.</p>';
        return;
      }
      grid.innerHTML = data.items.map((c) => `
        <article class="capture ${c.id === highlightId ? 'new' : ''}">
          <a href="${esc(c.image)}" target="_blank" rel="noopener"><img src="${esc(c.image)}" alt="${esc(c.name)}" loading="lazy"></a>
          <div class="cap-body">
            <div class="cap-name" title="${esc(c.name)}">${esc(c.name)}</div>
            <div class="chips">
              <span class="chip">${c.confidence}%</span>
              ${c.dengue ? '<span class="badge risk-high">dengue</span>' : ''}
              ${c.source === 'auto' ? '<span class="chip ok">auto</span>' : ''}
            </div>
            <div class="muted small">${esc(new Date(c.created_at).toLocaleString())}</div>
          </div>
        </article>`).join('');
    } catch {
      grid.innerHTML = '<p class="muted">Could not load captured images.</p>';
    }
  }

  // ---------- Preview ----------
  function showPreview(src) {
    hideError();
    $('preview').src = src;
    $('previewWrap').classList.remove('hidden');
    $('previewWrap').scrollIntoView({ behavior: 'smooth', block: 'nearest' });
  }

  $('clearImage').addEventListener('click', () => {
    selectedFile = null;
    capturedData = null;
    fileInput.value = '';
    $('previewWrap').classList.add('hidden');
  });

  // ---------- Identify ----------
  $('identifyBtn').addEventListener('click', async () => {
    if (!selectedFile && !capturedData) return showError('Choose or capture a photo first.');

    const form = new FormData();
    if (selectedFile) form.append('photo', selectedFile);
    else form.append('image_data', capturedData);

    setLoading(true);
    try {
      const res = await fetch('api/identify.php', { method: 'POST', body: form });
      const data = await res.json().catch(() => ({ error: 'Server returned an invalid response.' }));
      if (!res.ok || data.error) throw new Error(data.error || 'Identification failed.');
      renderResult(data);
      if (data.result.is_mosquito) { loadCaptures(data.id); window.checkDengueAlert?.(); }
    } catch (err) {
      showError(err.message);
    } finally {
      setLoading(false);
    }
  });

  function setLoading(on) {
    $('identifyBtn').disabled = on;
    $('loading').classList.toggle('hidden', !on);
    $('resultEmpty').classList.add('hidden');
    if (on) { $('result').classList.add('hidden'); hideError(); }
  }

  function showError(msg) {
    $('error').textContent = msg;
    $('error').classList.remove('hidden');
    $('resultEmpty').classList.add('hidden');
  }
  function hideError() { $('error').classList.add('hidden'); }

  // ---------- Render ----------
  const esc = (s) => String(s ?? '').replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
  const list = (arr) => arr && arr.length ? '<ul>' + arr.map((x) => `<li>${esc(x)}</li>`).join('') + '</ul>' : '<p class="muted">—</p>';
  const field = (label, value) => value ? `<div class="field"><h4>${label}</h4><p>${esc(value)}</p></div>` : '';
  const riskBadge = (r) => `<span class="badge risk-${esc((r || 'unknown').toLowerCase())}">${esc(r || 'Unknown')} risk</span>`;

  function confClass(c) { return c >= 75 ? 'high' : c >= 45 ? 'mid' : 'low'; }

  function renderResult({ result: r, catalog: c, match_type: match }, scroll = true) {
    const el = $('result');

    if (!r.is_mosquito) {
      el.innerHTML = `
        <div class="verdict not">
          <span class="verdict-icon">✖</span>
          <div><h2>Not a mosquito</h2><p>Detected: <strong>${esc(r.detected_subject)}</strong></p></div>
        </div>
        ${field('Notes', r.notes)}
        ${field('Photo tips', r.photo_tips)}`;
      el.classList.remove('hidden');
      return;
    }

    // Prefer curated catalog info when we have an exact species match.
    const info = match === 'species' ? {
      diseases: c.diseases.split(',').map((s) => s.trim()),
      risk: c.risk_level, habitat: c.habitat, biting: c.biting_behavior,
      prevention: c.prevention, distribution: c.distribution, features: c.identifying_features,
    } : {
      diseases: r.diseases, risk: r.risk_level, habitat: r.habitat, biting: r.biting_behavior,
      prevention: r.prevention, distribution: null, features: null,
    };

    const name = r.scientific_name || (r.genus ? `${r.genus} sp.` : 'Unidentified mosquito');
    const common = r.common_name || (c && match === 'species' ? c.common_name : '');

    el.innerHTML = `
      <div class="verdict yes">
        <span class="verdict-icon">✔</span>
        <div>
          <h2><em>${esc(name)}</em></h2>
          ${common ? `<p class="common">${esc(common)}</p>` : ''}
          <div class="chips">
            ${riskBadge(info.risk)}
            <span class="chip">${esc(r.identification_level.replace('_', ' '))} level</span>
            ${r.subfamily ? `<span class="chip">${esc(r.subfamily)}</span>` : ''}
            ${r.life_stage !== 'unknown' ? `<span class="chip">${esc(r.life_stage)}</span>` : ''}
            ${r.sex !== 'unknown' && r.sex !== 'not_applicable' ? `<span class="chip">${esc(r.sex)}</span>` : ''}
            ${match === 'species' ? '<span class="chip ok">In species guide</span>' : ''}
          </div>
        </div>
      </div>

      <div class="confidence">
        <div class="conf-label"><span>Confidence</span><strong>${r.confidence}%</strong></div>
        <div class="bar"><div class="fill ${confClass(r.confidence)}" style="width:${r.confidence}%"></div></div>
        <p class="muted small">Image quality: ${esc(r.image_quality)}</p>
      </div>

      <div class="field danger"><h4>Diseases transmitted</h4>${list(info.diseases)}</div>
      <div class="field"><h4>Features seen in your photo</h4>${list(r.observed_features)}</div>
      ${info.features ? field('Key identifying features', info.features) : ''}
      ${field('Habitat & breeding sites', info.habitat)}
      ${field('Biting behavior', info.biting)}
      ${info.distribution ? field('Distribution', info.distribution) : ''}
      ${field('Prevention & control', info.prevention)}

      ${r.alternatives.length ? `
        <div class="field"><h4>Other possibilities</h4>
          <table class="alt">
            ${r.alternatives.map((a) => `<tr><td><em>${esc(a.scientific_name)}</em></td><td>${esc(a.confidence)}%</td><td class="muted">${esc(a.reason)}</td></tr>`).join('')}
          </table>
        </div>` : ''}
      ${field('Notes', r.notes)}
      ${r.photo_tips ? `<div class="alert info">💡 ${esc(r.photo_tips)}</div>` : ''}`;
    el.classList.remove('hidden');
    if (scroll) el.scrollIntoView({ behavior: 'smooth', block: 'start' });
  }

  loadCaptures();
})();
