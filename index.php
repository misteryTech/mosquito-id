<?php
declare(strict_types=1);

require_once __DIR__ . '/partials/layout.php';

page_header('Identify', 'index.php');
?>
<section class="hero">
    <h1>Identify a mosquito</h1>
    <p>Take a photo with your camera or upload one. The system checks whether it's a mosquito, identifies the species, and shows its disease risk and prevention tips.</p>
</section>

<section class="card device-bar">
    <div class="device-bar-status">
        <span id="devOnline" class="badge risk-unknown">ESP32…</span>
        <span id="devReason" class="muted small"></span>
    </div>
    <div class="device-bar-controls">
        <div class="seg">
            <button class="seg-btn" id="devModeAuto">Auto</button>
            <button class="seg-btn" id="devModeManual">Manual</button>
        </div>
        <button class="switch compact" id="devFanBtn" disabled>🌀 Fan <span class="state">—</span></button>
        <button class="switch compact" id="devAlarmBtn" disabled>💨 Diffuser <span class="state">—</span></button>
        <a class="small" href="controls.php">All controls →</a>
    </div>
    <div id="devError" class="alert error hidden"></div>
</section>

<div class="grid-2">
    <section class="card">
        <div class="tabs" role="tablist">
            <button class="tab active" data-tab="upload" role="tab">📁 Upload photo</button>
            <button class="tab" data-tab="camera" role="tab">📷 Use camera</button>
        </div>

        <div class="tab-panel" id="panel-upload">
            <label class="dropzone" id="dropzone">
                <input type="file" id="fileInput" accept="image/jpeg,image/png,image/webp,image/gif" hidden>
                <span class="dz-icon">⬆️</span>
                <strong>Click to choose a photo</strong>
                <span class="muted">or drag and drop · JPG, PNG, WebP · max 8 MB</span>
            </label>
        </div>

        <div class="tab-panel hidden" id="panel-camera">
            <div class="camera-box">
                <video id="video" autoplay playsinline muted></video>
                <div class="camera-placeholder" id="cameraPlaceholder">Camera is off</div>
            </div>
            <div class="row">
                <button class="btn" id="startCamera">Start camera</button>
                <button class="btn" id="switchCamera" disabled>Switch camera</button>
                <button class="btn primary" id="capture" disabled>Capture</button>
                <button class="btn" id="autoDetect" disabled>🎯 Auto detect: OFF</button>
            </div>
            <p class="auto-status hidden" id="autoStatus"></p>
            <p class="muted small">
                <strong>Auto detect</strong> watches the camera. When something moves, it checks the frame and
                saves it automatically only if a mosquito is identified. Each check uses one identification credit.
            </p>
            <p class="muted small">Camera access needs <code>localhost</code> or HTTPS.</p>
        </div>

        <div id="previewWrap" class="preview hidden">
            <img id="preview" alt="Selected photo">
            <div class="row">
                <button class="btn" id="clearImage">Remove</button>
                <button class="btn primary" id="identifyBtn">🔍 Identify mosquito</button>
            </div>
        </div>

        <div class="tips">
            <strong>Tips for an accurate result</strong>
            <ul>
                <li>Get close and in focus. Use your phone's macro mode if it has one.</li>
                <li>Show the thorax (back), legs and wings in good light.</li>
                <li>Use a plain, light background. A specimen in a clear jar works well.</li>
            </ul>
        </div>
    </section>

    <section class="card" id="resultCard">
        <div id="resultEmpty" class="empty-state">
            <span class="big">🦟</span>
            <p>Your result will appear here.</p>
        </div>
        <div id="loading" class="hidden loading">
            <div class="spinner"></div>
            <p>Analyzing the image. This can take up to a minute.</p>
        </div>
        <div id="error" class="hidden alert error"></div>
        <div id="result" class="hidden"></div>
    </section>
</div>

<section class="captures">
    <div class="captures-head">
        <h2>📸 Captured mosquitoes <span class="muted" id="captureCount"></span></h2>
        <a class="small" href="history.php">Full history →</a>
    </div>
    <div id="captureGrid" class="capture-grid">
        <p class="muted">Loading…</p>
    </div>
</section>

<canvas id="canvas" hidden></canvas>
<script src="assets/app.js"></script>
<script src="assets/device.js"></script>
<?php page_footer();
