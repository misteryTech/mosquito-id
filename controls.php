<?php
declare(strict_types=1);

require_once __DIR__ . '/partials/layout.php';

page_header('Controls', 'controls.php');
?>
<section class="hero">
    <h1>Device controls</h1>
    <p>Fan and diffuser relays on the ESP32.</p>
</section>

<div class="controls">
    <div class="card">
        <div class="ctl-row">
            <div>
                <h3>Mode</h3>
                <p class="muted small" id="devModeHint">Loading…</p>
            </div>
            <div class="seg">
                <button class="seg-btn" id="devModeAuto">Auto</button>
                <button class="seg-btn" id="devModeManual">Manual</button>
            </div>
        </div>
    </div>

    <div class="card ctl-row">
        <div>
            <h3>🌀 Fan</h3>
            <p class="muted small">Relay 2 · GPIO 26</p>
        </div>
        <button class="switch" id="devFanBtn" disabled><span class="state">—</span></button>
    </div>

    <div class="card ctl-row">
        <div>
            <h3>💨 Diffuser</h3>
            <p class="muted small">Relay 1 · GPIO 27 · 2 clicks ON (mode 2), 1 click OFF</p>
        </div>
        <button class="switch" id="devAlarmBtn" disabled><span class="state">—</span></button>
    </div>

    <div class="card">
        <h3>Status</h3>
        <p id="devReason" class="status-line">—</p>
        <p class="small"><span id="devOnline" class="badge risk-unknown">—</span>
            <a id="devLink" class="hidden" href="#" target="_blank" rel="noopener">Open ESP32 controller →</a></p>
        <h4 class="small muted">Last detection</h4>
        <p id="devDetection" class="muted">—</p>
    </div>
    <div id="devError" class="alert error hidden"></div>
</div>

<script src="assets/device.js"></script>
<?php page_footer();
