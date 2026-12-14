<?php
/**
 * Solar Charge Controller - Web Dashboard
 *
 * Displays live status, historical charts, and a mode toggle
 * for the solar charge controller.
 *
 * Place this file in the same directory as solar_charge.php
 * and serve via PHP's built-in server or Apache/Nginx.
 *
 * Quick start: php -S localhost:8080
 */

$baseDir = __DIR__;

// Handle API requests
if (isset($_GET['api'])) {
    header('Content-Type: application/json');

    switch ($_GET['api']) {
        case 'status':
            $state = [];
            if (file_exists("$baseDir/charge_state.json")) {
                $state = json_decode(file_get_contents("$baseDir/charge_state.json"), true) ?? [];
            }
            $mode = ['mode' => 'solar'];
            if (file_exists("$baseDir/charge_mode.json")) {
                $mode = json_decode(file_get_contents("$baseDir/charge_mode.json"), true) ?? $mode;
            }
            $config = [];
            if (file_exists("$baseDir/config.json")) {
                $config = json_decode(file_get_contents("$baseDir/config.json"), true) ?? [];
            }
            echo json_encode([
                'state'  => $state,
                'mode'   => $mode,
                'tou'    => $config['tou_schedule'] ?? [],
                'config' => [
                    'min_solar_watts'            => $config['charging']['min_solar_watts'] ?? 600,
                    'max_amps'                   => $config['charging']['max_amps'] ?? 48,
                    'powerwall_min_battery_pct'  => $config['charging']['powerwall_min_battery_pct'] ?? 20,
                    'rivian_min_battery_pct'     => $config['charging']['rivian_min_battery_pct'] ?? 20,
                    'rivian_full_charge_limit_pct' => $config['charging']['rivian_full_charge_limit_pct'] ?? 85,
                ],
            ]);
            break;

        case 'history':
            $history = [];
            if (file_exists("$baseDir/charge_history.json")) {
                $history = json_decode(file_get_contents("$baseDir/charge_history.json"), true) ?? [];
            }
            echo json_encode($history);
            break;

        case 'set_mode':
            $newMode = ($_GET['mode'] ?? '') === 'schedule' ? 'schedule' : 'solar';
            file_put_contents("$baseDir/charge_mode.json", json_encode([
                'mode'       => $newMode,
                'changed_at' => time(),
            ], JSON_PRETTY_PRINT));
            echo json_encode(['success' => true, 'mode' => $newMode]);
            break;

        case 'run_once':
            // Execute the solar charge script inline via CLI
            $phpBin = '/usr/local/bin/php';
            $script = escapeshellarg("$baseDir/solar_charge.php");
            $output = [];
            $exitCode = 0;
            exec("$phpBin $script 2>&1", $output, $exitCode);
            echo json_encode([
                'success'   => $exitCode === 0,
                'exit_code' => $exitCode,
                'output'    => implode("\n", array_slice($output, -10)),
            ]);
            break;

        case 'mfa_status':
            // A pending-OTP file exists only while re-authentication is needed;
            // the cron keeps it until the OTP is entered (or it renews on its
            // own). So its presence drives a persistent "re-auth needed" banner,
            // and its age tells us whether the last code is still enterable.
            // (We deliberately do NOT infer this from the session file's age:
            // silent renewal keeps that timestamp fresh, so it can't tell a live
            // session from a dead one.)
            $otpFresh = false;      // a recently sent code the user can still enter
            $reauthNeeded = false;  // re-login required; keep the banner up until resolved
            if (file_exists("$baseDir/rivian_mfa_pending.json")) {
                $reauthNeeded = true;
                $mfa = json_decode(file_get_contents("$baseDir/rivian_mfa_pending.json"), true);
                if ($mfa && (time() - ($mfa['created_at'] ?? 0)) < 600) {
                    $otpFresh = true;
                }
            }
            echo json_encode([
                'mfa_pending'   => $otpFresh,     // back-compat: a fresh code → show the input
                'reauth_needed' => $reauthNeeded, // persistent banner until re-auth succeeds
            ]);
            break;

        case 'submit_otp':
            $input = json_decode(file_get_contents('php://input'), true);
            $otpCode = $input['otp_code'] ?? $_POST['otp_code'] ?? $_GET['otp_code'] ?? '';

            if (empty($otpCode) || !file_exists("$baseDir/rivian_mfa_pending.json")) {
                echo json_encode(['success' => false, 'error' => 'No pending MFA challenge or missing OTP code']);
                break;
            }

            $mfa = json_decode(file_get_contents("$baseDir/rivian_mfa_pending.json"), true);
            if (!$mfa) {
                echo json_encode(['success' => false, 'error' => 'Could not read MFA challenge file.']);
                break;
            }

            // Complete MFA inline (no require_once needed)
            $otpPayload = json_encode([
                'operationName' => 'LoginWithOTP',
                'variables'     => [
                    'email'    => $mfa['email'],
                    'otpCode'  => $otpCode,
                    'otpToken' => $mfa['otp_token'],
                ],
                'query' => 'mutation LoginWithOTP($email: String!, $otpCode: String!, $otpToken: String!) { loginWithOTP(email: $email, otpCode: $otpCode, otpToken: $otpToken) { __typename accessToken refreshToken userSessionToken } }',
            ]);

            $ch = curl_init('https://rivian.com/api/gql/gateway/graphql');
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_POST           => true,
                CURLOPT_POSTFIELDS     => $otpPayload,
                CURLOPT_HTTPHEADER     => [
                    'Content-Type: application/json',
                    'a-sess: ' . $mfa['a_sess'],
                    'csrf-token: ' . $mfa['csrf_token'],
                    'apollographql-client-name: com.rivian.android.consumer',
                ],
                CURLOPT_TIMEOUT => 30,
            ]);
            $otpResp = curl_exec($ch);
            $otpData = json_decode($otpResp, true);

            $loginResult = $otpData['data']['loginWithOTP'] ?? null;

            if ($loginResult && !empty($loginResult['userSessionToken'])) {
                $session = [
                    'a_sess'        => $mfa['a_sess'],
                    'u_sess'        => $loginResult['userSessionToken'],
                    'csrf_token'    => $mfa['csrf_token'],
                    'access_token'  => $loginResult['accessToken'] ?? '',
                    'refresh_token' => $loginResult['refreshToken'] ?? '',
                    'created_at'    => time(),
                ];
                file_put_contents("$baseDir/rivian_session.json", json_encode($session, JSON_PRETTY_PRINT));
                chmod("$baseDir/rivian_session.json", 0600);
                unlink("$baseDir/rivian_mfa_pending.json");
                echo json_encode(['success' => true, 'message' => 'Rivian session restored!']);
            } else {
                echo json_encode(['success' => false, 'error' => 'Invalid OTP code. Check the code and try again.']);
            }
            break;

        case 'resend_otp':
            // Immediately trigger a fresh Rivian login to send a new OTP
            if (file_exists("$baseDir/rivian_mfa_pending.json")) {
                unlink("$baseDir/rivian_mfa_pending.json");
            }
            if (file_exists("$baseDir/rivian_session.json")) {
                unlink("$baseDir/rivian_session.json");
            }

            $config = json_decode(file_get_contents("$baseDir/config.json"), true) ?? [];
            $email = $config['rivian']['email'] ?? '';
            $password = $config['rivian']['password'] ?? '';

            if (empty($email) || empty($password)) {
                echo json_encode(['success' => false, 'error' => 'Rivian credentials not found in config.']);
                break;
            }

            // Step 1: Get CSRF token
            $ch = curl_init('https://rivian.com/api/gql/gateway/graphql');
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_POST => true,
                CURLOPT_POSTFIELDS => json_encode([
                    'operationName' => 'CreateCSRFToken',
                    'variables' => [],
                    'query' => 'mutation CreateCSRFToken { createCsrfToken { __typename csrfToken appSessionToken } }',
                ]),
                CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
                CURLOPT_TIMEOUT => 30,
            ]);
            $csrfResp = json_decode(curl_exec($ch), true);
            $csrfToken = $csrfResp['data']['createCsrfToken']['csrfToken'] ?? null;
            $aSess = $csrfResp['data']['createCsrfToken']['appSessionToken'] ?? null;

            if (!$csrfToken || !$aSess) {
                echo json_encode(['success' => false, 'error' => 'Failed to get CSRF token from Rivian.']);
                break;
            }

            // Step 2: Login (triggers MFA SMS)
            $ch = curl_init('https://rivian.com/api/gql/gateway/graphql');
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_POST => true,
                CURLOPT_POSTFIELDS => json_encode([
                    'operationName' => 'Login',
                    'variables' => ['email' => $email, 'password' => $password],
                    'query' => 'mutation Login($email: String!, $password: String!) { login(email: $email, password: $password) { __typename ... on MobileLoginResponse { accessToken refreshToken userSessionToken } ... on MobileMFALoginResponse { otpToken } } }',
                ]),
                CURLOPT_HTTPHEADER => [
                    'Content-Type: application/json',
                    "a-sess: $aSess",
                    "csrf-token: $csrfToken",
                    'apollographql-client-name: com.rivian.android.consumer',
                ],
                CURLOPT_TIMEOUT => 30,
            ]);
            $loginResp = json_decode(curl_exec($ch), true);
            $loginResult = $loginResp['data']['login'] ?? null;

            if (!$loginResult) {
                echo json_encode(['success' => false, 'error' => 'Rivian login failed.']);
                break;
            }

            if (($loginResult['__typename'] ?? '') === 'MobileMFALoginResponse') {
                // Save MFA challenge for the OTP input
                file_put_contents("$baseDir/rivian_mfa_pending.json", json_encode([
                    'otp_token' => $loginResult['otpToken'],
                    'a_sess' => $aSess,
                    'csrf_token' => $csrfToken,
                    'email' => $email,
                    'created_at' => time(),
                ], JSON_PRETTY_PRINT));
                echo json_encode(['success' => true, 'message' => 'OTP code sent! Check your phone.', 'mfa_pending' => true]);
            } elseif (!empty($loginResult['userSessionToken'])) {
                // No MFA needed, session restored directly
                $session = [
                    'a_sess' => $aSess,
                    'u_sess' => $loginResult['userSessionToken'],
                    'csrf_token' => $csrfToken,
                    'access_token' => $loginResult['accessToken'] ?? '',
                    'refresh_token' => $loginResult['refreshToken'] ?? '',
                    'created_at' => time(),
                ];
                file_put_contents("$baseDir/rivian_session.json", json_encode($session, JSON_PRETTY_PRINT));
                chmod("$baseDir/rivian_session.json", 0600);
                echo json_encode(['success' => true, 'message' => 'Rivian session restored without MFA!']);
            } else {
                echo json_encode(['success' => false, 'error' => 'Unexpected login response.']);
            }
            break;

        default:
            echo json_encode(['error' => 'unknown endpoint']);
    }
    exit;
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<link rel="icon" type="image/svg+xml" href="assets/solar-logo.svg">
<link rel="apple-touch-icon" href="assets/apple-touch-icon.png">
<meta name="apple-mobile-web-app-capable" content="yes">
<meta name="apple-mobile-web-app-title" content="Rivian Solar">
<meta name="theme-color" content="#0c0f14">
<title>Rivian Solar</title>
<link href="https://fonts.googleapis.com/css2?family=DM+Sans:wght@400;500;700&family=JetBrains+Mono:wght@400;500&display=swap" rel="stylesheet">
<style>
:root {
    --bg: #0c0f14;
    --surface: #151921;
    --surface-2: #1c2230;
    --border: #2a3142;
    --text: #e2e8f0;
    --text-dim: #8892a4;
    --solar: #f6ad35;
    --solar-glow: rgba(246, 173, 53, 0.15);
    --grid: #e53e3e;
    --battery-pw: #48bb78;
    --battery-rv: #4299e1;
    --home: #9f7aea;
    --charging: #48bb78;
    --blocked: #e53e3e;
    --accent: #f6ad35;
}

* { margin: 0; padding: 0; box-sizing: border-box; }

body {
    font-family: 'DM Sans', sans-serif;
    background: var(--bg);
    color: var(--text);
    min-height: 100vh;
}

.container {
    max-width: 1200px;
    margin: 0 auto;
    padding: 24px 20px;
}

header {
    display: flex;
    align-items: center;
    justify-content: space-between;
    margin-bottom: 32px;
    flex-wrap: wrap;
    gap: 16px;
}

h1 {
    font-size: 1.5rem;
    font-weight: 700;
    display: flex;
    align-items: center;
    gap: 10px;
}

h1 .logo {
    height: 100px;
    width: auto;
}

.mode-toggle {
    display: flex;
    background: var(--surface);
    border: 1px solid var(--border);
    border-radius: 10px;
    overflow: hidden;
}

.mode-btn {
    padding: 10px 20px;
    font-family: 'DM Sans', sans-serif;
    font-size: 0.9rem;
    font-weight: 500;
    border: none;
    background: transparent;
    color: var(--text-dim);
    cursor: pointer;
    transition: all 0.25s;
}

.mode-btn.active {
    background: var(--solar);
    color: var(--bg);
}

.mode-btn:hover:not(.active) {
    color: var(--text);
    background: var(--surface-2);
}

.grid-cards {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(180px, 1fr));
    gap: 16px;
    margin-bottom: 32px;
}

.card {
    background: var(--surface);
    border: 1px solid var(--border);
    border-radius: 12px;
    padding: 20px;
}

.card-label {
    font-size: 0.75rem;
    font-weight: 500;
    text-transform: uppercase;
    letter-spacing: 0.08em;
    color: var(--text-dim);
    margin-bottom: 8px;
}

.card-value {
    font-family: 'JetBrains Mono', monospace;
    font-size: 1.6rem;
    font-weight: 500;
}

.card-sub {
    font-size: 0.8rem;
    color: var(--text-dim);
    margin-top: 4px;
}

.card.status-charging .card-value { color: var(--charging); }
.card.status-blocked .card-value { color: var(--solar); }
.card.status-unplugged .card-value { color: var(--text-dim); }
.card.status-error .card-value { color: var(--grid); }
.card.solar .card-value { color: var(--solar); }
.card.grid-card .card-value { color: var(--grid); }
.card.pw .card-value { color: var(--battery-pw); }
.card.rv .card-value { color: var(--battery-rv); }
.card.home-card .card-value { color: var(--home); }

.chart-section {
    background: var(--surface);
    border: 1px solid var(--border);
    border-radius: 12px;
    padding: 24px;
    margin-bottom: 24px;
}

.chart-section h2 {
    font-size: 1rem;
    font-weight: 600;
    margin-bottom: 16px;
    color: var(--text-dim);
}

canvas {
    width: 100% !important;
    height: 300px !important;
    /* Let one-finger vertical swipes scroll the page, while horizontal drags
       and two-finger pinch are delivered to the chart for pan/zoom. */
    touch-action: pan-y;
}

.legend {
    display: flex;
    flex-wrap: wrap;
    gap: 16px;
    margin-top: 12px;
}

.legend-item {
    display: flex;
    align-items: center;
    gap: 6px;
    font-size: 0.8rem;
    color: var(--text-dim);
}

.legend-dot {
    width: 10px;
    height: 10px;
    border-radius: 50%;
}

.time-range-bar {
    display: flex;
    justify-content: center;
    gap: 4px;
    margin-bottom: 20px;
    background: var(--surface);
    border: 1px solid var(--border);
    border-radius: 10px;
    padding: 4px;
    width: fit-content;
    margin-left: auto;
    margin-right: auto;
}

.range-btn {
    padding: 6px 14px;
    font-family: 'JetBrains Mono', monospace;
    font-size: 0.8rem;
    font-weight: 500;
    border: none;
    background: transparent;
    color: var(--text-dim);
    cursor: pointer;
    border-radius: 7px;
    transition: all 0.2s;
}

.range-btn.active {
    background: var(--surface-2);
    color: var(--text);
}

.range-btn:hover:not(.active) {
    color: var(--text);
}

.chart-hint {
    text-align: center;
    font-size: 0.72rem;
    color: var(--text-dim);
    margin: -12px 0 20px;
    font-family: 'JetBrains Mono', monospace;
}

.tou-info {
    font-size: 0.85rem;
    color: var(--text-dim);
    padding: 12px 16px;
    background: var(--surface-2);
    border-radius: 8px;
    margin-top: 8px;
    display: none;
}

.tou-info.visible { display: block; }

.last-update {
    text-align: center;
    font-size: 0.8rem;
    color: var(--text-dim);
    margin-top: 16px;
    font-family: 'JetBrains Mono', monospace;
}

.daemon-alert {
    text-align: center;
    padding: 12px 20px;
    border-radius: 10px;
    font-size: 0.85rem;
    font-weight: 500;
    margin-bottom: 24px;
    display: none;
}

.daemon-alert.warning {
    display: block;
    background: rgba(246, 173, 53, 0.1);
    border: 1px solid rgba(246, 173, 53, 0.3);
    color: var(--solar);
}

.daemon-alert.error {
    display: block;
    background: rgba(229, 62, 62, 0.1);
    border: 1px solid rgba(229, 62, 62, 0.3);
    color: var(--grid);
}

.mfa-panel {
    display: none;
    background: var(--surface);
    border: 1px solid var(--solar);
    border-radius: 12px;
    padding: 20px 24px;
    margin-bottom: 24px;
}

.mfa-panel.visible { display: block; }

.mfa-title {
    font-size: 1rem;
    font-weight: 700;
    margin-bottom: 6px;
}

.mfa-desc {
    font-size: 0.85rem;
    color: var(--text-dim);
    margin-bottom: 14px;
}

.mfa-input-row {
    display: flex;
    gap: 10px;
}

.mfa-input {
    flex: 1;
    max-width: 200px;
    padding: 10px 14px;
    font-family: 'JetBrains Mono', monospace;
    font-size: 1.1rem;
    letter-spacing: 0.15em;
    background: var(--surface-2);
    border: 1px solid var(--border);
    border-radius: 8px;
    color: var(--text);
    outline: none;
}

.mfa-input:focus { border-color: var(--solar); }

.mfa-btn {
    padding: 10px 20px;
    font-family: 'DM Sans', sans-serif;
    font-size: 0.9rem;
    font-weight: 600;
    background: var(--solar);
    color: var(--bg);
    border: none;
    border-radius: 8px;
    cursor: pointer;
    transition: opacity 0.2s;
}

.mfa-btn:hover { opacity: 0.85; }

.mfa-status {
    font-size: 0.85rem;
    margin-top: 10px;
}

.mfa-status.success { color: var(--charging); }
.mfa-status.error { color: var(--grid); }

@media (max-width: 600px) {
    .grid-cards { grid-template-columns: repeat(2, 1fr); }
    .card-value { font-size: 1.3rem; }
    header { flex-direction: column; align-items: flex-start; }
}
</style>
</head>
<body>
<div class="container">
    <header>
        <h1><img src="assets/solar-logo.svg" alt="Rivian Solar" class="logo"> Rivian Solar</h1>
        <div>
            <div class="mode-toggle">
                <button class="mode-btn" data-mode="solar" onclick="setMode('solar')">Solar Mode</button>
                <button class="mode-btn" data-mode="schedule" onclick="setMode('schedule')">Schedule Mode</button>
            </div>
            <div class="tou-info" id="touInfo"></div>
        </div>
    </header>

    <div class="daemon-alert" id="daemonAlert"></div>

    <div class="mfa-panel" id="mfaPanel">
        <div class="mfa-title">🔐 Rivian Session Expired</div>
        <div class="mfa-desc" id="mfaDesc">An OTP code has been sent to your phone/email. Enter it below to restore the connection.</div>
        <div class="mfa-input-row" id="mfaInputRow">
            <input type="text" id="otpInput" class="mfa-input" placeholder="Enter OTP code" maxlength="10" inputmode="numeric" autocomplete="one-time-code">
            <button class="mfa-btn" onclick="submitOtp()">Submit</button>
        </div>
        <div class="mfa-resend" id="mfaResend" style="display:none;">
            <button class="mfa-btn" onclick="resendOtp()" style="background:var(--surface-2); color:var(--text); border:1px solid var(--border);">Resend OTP Code</button>
        </div>
        <div class="mfa-status" id="mfaStatus"></div>
    </div>

    <div class="grid-cards">
        <div class="card solar">
            <div class="card-label">Solar Production</div>
            <div class="card-value" id="solarW">--</div>
            <div class="card-sub">watts</div>
        </div>
        <div class="card home-card">
            <div class="card-label">Home Usage</div>
            <div class="card-value" id="homeW">--</div>
            <div class="card-sub">watts</div>
        </div>
        <div class="card grid-card">
            <div class="card-label">Grid</div>
            <div class="card-value" id="gridW">--</div>
            <div class="card-sub" id="gridDir">watts</div>
        </div>
        <div class="card pw">
            <div class="card-label">Powerwall</div>
            <div class="card-value" id="pwPct">--</div>
            <div class="card-sub" id="pwFlow">--</div>
        </div>
        <div class="card rv">
            <div class="card-label">Rivian Battery</div>
            <div class="card-value" id="rvPct">--</div>
            <div class="card-sub" id="rvLimit">--</div>
        </div>
        <div class="card" id="statusCard">
            <div class="card-label">Charge Status</div>
            <div class="card-value" id="chargeStatus">--</div>
            <div class="card-sub" id="chargeAmps">--</div>
        </div>
    </div>

    <div class="time-range-bar">
        <button class="range-btn" data-hours="1" onclick="setTimeRange(1)">1h</button>
        <button class="range-btn active" data-hours="3" onclick="setTimeRange(3)">3h</button>
        <button class="range-btn" data-hours="6" onclick="setTimeRange(6)">6h</button>
        <button class="range-btn" data-hours="12" onclick="setTimeRange(12)">12h</button>
        <button class="range-btn" data-hours="24" onclick="setTimeRange(24)">24h</button>
        <button class="range-btn" data-hours="168" onclick="setTimeRange(168)">1wk</button>
    </div>
    <div class="chart-hint">Drag or two-finger swipe to pan · pinch or Ctrl+scroll to zoom · tap a range to reset</div>

    <div class="chart-section">
        <h2>Power Flow</h2>
        <canvas id="powerChart"></canvas>
        <div class="legend">
            <div class="legend-item"><div class="legend-dot" style="background:var(--solar)"></div> Solar</div>
            <div class="legend-item"><div class="legend-dot" style="background:var(--home)"></div> Home</div>
            <div class="legend-item"><div class="legend-dot" style="background:var(--battery-rv)"></div>  Rivian</div>
            <div class="legend-item"><div class="legend-dot" style="background:var(--grid)"></div> Grid</div>
            <div class="legend-item"><div class="legend-dot" style="background:var(--battery-pw)"></div> Powerwall</div>
        </div>
    </div>

    <div class="chart-section">
        <h2>Charging Rate &amp; Battery Levels</h2>
        <canvas id="chargeChart"></canvas>
        <div class="legend">
            <div class="legend-item"><div class="legend-dot" style="background:var(--accent)"></div> Charge Rate (A)</div>
            <div class="legend-item"><div class="legend-dot" style="background:var(--battery-rv)"></div> Rivian %</div>
            <div class="legend-item"><div class="legend-dot" style="background:var(--battery-pw)"></div> Powerwall %</div>
        </div>
    </div>

    <div class="last-update" id="lastUpdate">Loading...</div>
</div>

<!-- Chart.js (pinned) + Luxon time adapter + pan/zoom plugin -->
<script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.1/dist/chart.umd.min.js"></script>
<script src="https://cdn.jsdelivr.net/npm/luxon@3.4.4/build/global/luxon.min.js"></script>
<script src="https://cdn.jsdelivr.net/npm/chartjs-adapter-luxon@1.3.1/dist/chartjs-adapter-luxon.umd.min.js"></script>
<!-- Hammer.js must load before the zoom plugin: the plugin uses it for touch
     gesture recognition (pinch / drag), without which pinch falls through to
     the browser's page zoom on phones. -->
<script src="https://cdn.jsdelivr.net/npm/hammerjs@2.0.8/hammer.min.js"></script>
<script src="https://cdn.jsdelivr.net/npm/chartjs-plugin-zoom@2.0.1/dist/chartjs-plugin-zoom.min.js"></script>
<script>
let powerChart, chargeChart;
let timeRangeHours = 3;
let lastHistory = [];

const CHART_FONT_MONO = { family: 'JetBrains Mono', size: 10 };
const GRID_COLOR = 'rgba(42,49,66,0.5)';
// Don't let the wheel/pinch zoom go tighter than ~15 minutes.
const MIN_ZOOM_RANGE_MS = 15 * 60 * 1000;

// When true, each 30s refresh keeps the view pinned to the most recent
// `timeRangeHours`. A pan or wheel/pinch zoom turns this off so the chart
// stays where the user left it; a range button or Reset turns it back on.
let liveFollow = true;

function timeScale() {
    return {
        type: 'time',
        time: {
            tooltipFormat: 'MMM d, h:mm a',
            displayFormats: { minute: 'h:mm a', hour: 'h a', day: 'MMM d' },
        },
        grid: { color: GRID_COLOR },
        ticks: { color: '#8892a4', font: CHART_FONT_MONO, maxTicksLimit: 10, autoSkip: true, maxRotation: 0 },
    };
}

function zoomConfig() {
    return {
        pan: { enabled: true, mode: 'x', onPanComplete: () => { liveFollow = false; } },
        zoom: {
            // Require a modifier so plain two-finger scrolling over the chart
            // doesn't zoom. A trackpad pinch sends ctrl+wheel, so it still
            // zooms; a mouse user holds Cmd/Ctrl. speed is lowered so it's not
            // so twitchy. pinch is the touchscreen (phone) gesture.
            wheel: { enabled: true, modifierKey: 'ctrl', speed: 0.05 },
            pinch: { enabled: true },
            mode: 'x',
            onZoomComplete: () => { liveFollow = false; },
        },
        limits: { x: { minRange: MIN_ZOOM_RANGE_MS } },
    };
}

function baseOptions() {
    return {
        responsive: true,
        maintainAspectRatio: false,
        animation: false,
        // No hover/tap readout: the value popup and active-point marker got in
        // the way of pan/zoom. Disabling the tooltip and hover activation (not
        // the whole event system) leaves the zoom plugin's drag/pan intact.
        hover: { mode: null },
        plugins: {
            legend: { display: false },
            tooltip: { enabled: false },
            zoom: zoomConfig(),
        },
        scales: {
            x: timeScale(),
            y: {
                grid: { color: GRID_COLOR },
                ticks: { color: '#8892a4', font: CHART_FONT_MONO },
            },
        },
    };
}

function formatTime(ts) {
    return new Date(ts * 1000).toLocaleTimeString([], { hour: '2-digit', minute: '2-digit' });
}

function formatW(w) {
    if (w === null || w === undefined) return '--';
    const abs = Math.abs(w);
    if (abs >= 1000) return (w / 1000).toFixed(1) + ' kW';
    return Math.round(w) + ' W';
}

async function fetchStatus() {
    try {
        const resp = await fetch('?api=status');
        const data = await resp.json();

        const history = (await (await fetch('?api=history')).json()) || [];
        const latest = history.length > 0 ? history[history.length - 1] : {};

        // Update cards
        document.getElementById('solarW').textContent = formatW(latest.solar_w);
        document.getElementById('homeW').textContent = formatW(latest.load_w);

        const gridW = latest.grid_w ?? 0;
        document.getElementById('gridW').textContent = formatW(Math.abs(gridW));
        document.getElementById('gridDir').textContent = gridW < 0 ? 'exporting' : gridW > 0 ? 'importing' : 'balanced';

        const pwPct = latest.powerwall_pct;
        document.getElementById('pwPct').textContent = pwPct !== null && pwPct !== undefined ? pwPct.toFixed(0) + '%' : '--';
        const battW = latest.battery_w ?? 0;
        document.getElementById('pwFlow').textContent = battW < 0 ? 'Charging ' + formatW(Math.abs(battW)) : battW > 0 ? 'Discharging ' + formatW(battW) : 'Idle';

        const rvPct = latest.rivian_pct;
        document.getElementById('rvPct').textContent = rvPct !== null && rvPct !== undefined ? rvPct.toFixed(0) + '%' : '--';
        document.getElementById('rvLimit').textContent = latest.rivian_limit ? 'Limit: ' + latest.rivian_limit + '%' : '--';

        const state = data.state;

        // Use the latest history point for current status since charge_state.json
        // only updates when a change is made, not on "no change needed" cycles
        const isCharging = latest.charging ?? state.charging_enabled ?? false;
        const currentAmps = latest.target_amps ?? state.last_amps ?? 0;
        const displayStatus = latest.status ?? (isCharging ? 'Solar Charging' : 'Waiting for the Sun');

        const statusCard = document.getElementById('statusCard');
        const isActiveCharge = ['Solar Charging', 'Override Charging', 'Scheduled Charging'].includes(displayStatus);
        const isWaiting = ['Waiting for the Sun', 'Scheduled'].includes(displayStatus);
        const isComplete = displayStatus === 'Charge Complete';
        const isUnplugged = displayStatus === 'Unplugged';
        const isError = displayStatus === 'Error';
        const isAway = displayStatus === 'Away';

        statusCard.className = 'card'
            + (isActiveCharge ? ' status-charging' : '')
            + (isWaiting ? ' status-blocked' : '')
            + (isComplete ? ' pw' : '')
            + (isError ? ' status-error' : '')
            + (isAway ? ' rv' : '');

        document.getElementById('chargeStatus').textContent = displayStatus;

        if (isError) {
            document.getElementById('chargeAmps').textContent = 'Cannot reach Rivian API';
        } else if (isAway) {
            document.getElementById('chargeAmps').textContent = 'Truck is away from home';
        } else if (isActiveCharge) {
            document.getElementById('chargeAmps').textContent = currentAmps + 'A / ' + (currentAmps * 240) + 'W';
        } else if (isUnplugged) {
            document.getElementById('chargeAmps').textContent = 'Rivian disconnected';
        } else if (isComplete) {
            document.getElementById('chargeAmps').textContent = 'Reached charge limit';
        } else if (displayStatus === 'Scheduled') {
            document.getElementById('chargeAmps').textContent = 'Waiting for off-peak window';
        } else {
            document.getElementById('chargeAmps').textContent = 'Monitoring solar production';
        }

        // Mode toggle
        const mode = data.mode?.mode || 'solar';
        document.querySelectorAll('.mode-btn').forEach(btn => {
            btn.classList.toggle('active', btn.dataset.mode === mode);
        });

        const touInfo = document.getElementById('touInfo');
        if (mode === 'schedule' && data.tou) {
            touInfo.textContent = 'Off-peak: ' + (data.tou.start_time || '00:00') + ' to ' + (data.tou.end_time || '06:00') + ' at ' + (data.tou.amps || 48) + 'A';
            touInfo.classList.add('visible');
        } else {
            touInfo.classList.remove('visible');
        }

        // Use latest history timestamp for "last update" if more recent than state
        const latestTimestamp = latest.timestamp ?? state.last_update;
        document.getElementById('lastUpdate').textContent = latestTimestamp
            ? 'Last update: ' + new Date(latestTimestamp * 1000).toLocaleString()
            : 'No data yet';

        // Daemon health check (use history timestamp, which updates every cycle)
        const daemonAlert = document.getElementById('daemonAlert');
        const lastActivityTimestamp = latest.timestamp ?? state.last_update;
        if (lastActivityTimestamp) {
            const ageSeconds = Math.floor(Date.now() / 1000) - lastActivityTimestamp;
            const ageMinutes = Math.floor(ageSeconds / 60);

            if (ageSeconds > 1800) {
                daemonAlert.className = 'daemon-alert error';
                daemonAlert.textContent = '⚠ Daemon appears to have stopped (' + ageMinutes + ' min since last update). Check the terminal or restart with: php solar_charge.php --daemon';
            } else if (ageSeconds > 600) {
                daemonAlert.className = 'daemon-alert warning';
                daemonAlert.textContent = '⚠ Daemon may be stalled (' + ageMinutes + ' min since last update). Expected every 5 minutes.';
            } else {
                daemonAlert.className = 'daemon-alert';
            }
        } else {
            daemonAlert.className = 'daemon-alert error';
            daemonAlert.textContent = '⚠ No data found. Start the daemon with: php solar_charge.php --daemon';
        }

        // Update charts
        lastHistory = history;
        updateCharts(history);
    } catch (e) {
        console.error('Fetch error:', e);
    }
}

const AXIS_TITLE_FONT = { family: 'JetBrains Mono', size: 11 };

function toXY(data, fn) {
    return data.map(h => ({ x: h.timestamp * 1000, y: fn(h) }));
}

function powerDatasets(data) {
    return [
        { label: 'Solar', data: toXY(data, h => (h.solar_w ?? 0) / 1000), borderColor: '#f6ad35', backgroundColor: 'rgba(246,173,53,0.1)', fill: true, tension: 0.3, pointRadius: 0, borderWidth: 2 },
        { label: 'Home', data: toXY(data, h => {
            const load = h.load_w ?? 0;
            const actuallyCharging = h.charger_state === 'charging_active';
            const vehicleW = actuallyCharging ? (h.target_amps ?? 0) * 240 : 0;
            return Math.max(0, load - vehicleW) / 1000;
        }), borderColor: '#9f7aea', backgroundColor: 'transparent', tension: 0.3, pointRadius: 0, borderWidth: 2 },
        { label: 'Rivian', data: toXY(data, h => {
            const actuallyCharging = h.charger_state === 'charging_active';
            return actuallyCharging ? ((h.target_amps ?? 0) * 240) / 1000 : 0;
        }), borderColor: '#4299e1', backgroundColor: 'rgba(66,153,225,0.08)', fill: true, tension: 0.3, pointRadius: 0, borderWidth: 2 },
        { label: 'Grid', data: toXY(data, h => (h.grid_w ?? 0) / 1000), borderColor: '#e53e3e', backgroundColor: 'transparent', tension: 0.3, pointRadius: 0, borderWidth: 1.5, borderDash: [4, 4] },
        { label: 'Powerwall', data: toXY(data, h => (h.battery_w ?? 0) / 1000), borderColor: '#48bb78', backgroundColor: 'transparent', tension: 0.3, pointRadius: 0, borderWidth: 1.5 },
    ];
}

function chargeDatasets(data) {
    return [
        { label: 'Charge Rate', data: toXY(data, h => h.target_amps ?? 0), borderColor: '#f6ad35', backgroundColor: 'rgba(246,173,53,0.08)', fill: true, tension: 0.1, pointRadius: 0, borderWidth: 2, yAxisID: 'y' },
        { label: 'Rivian %', data: toXY(data, h => h.rivian_pct ?? null), borderColor: '#4299e1', backgroundColor: 'transparent', tension: 0.3, pointRadius: 0, borderWidth: 2, yAxisID: 'y1', spanGaps: true },
        { label: 'Powerwall %', data: toXY(data, h => h.powerwall_pct ?? null), borderColor: '#48bb78', backgroundColor: 'transparent', tension: 0.3, pointRadius: 0, borderWidth: 1.5, borderDash: [4, 4], yAxisID: 'y1', spanGaps: true },
    ];
}

function liveWindow() {
    const now = Date.now();
    return { min: now - timeRangeHours * 3600 * 1000, max: now };
}

function applyWindow(chart, win) {
    if (!chart) return;
    // Clamp the requested window to the data range so a range wider than the
    // available history (e.g. "1wk" with only a couple of days) still fills
    // the chart instead of showing empty space.
    const lim = chart.options.plugins.zoom.limits.x;
    let min = win.min, max = win.max;
    if (lim && typeof lim.min === 'number') min = Math.max(min, lim.min);
    if (lim && typeof lim.max === 'number') max = Math.min(max, lim.max);
    chart.options.scales.x.min = min;
    chart.options.scales.x.max = max;
}

// Bound pan/zoom-out to the actual data range, so the furthest you can zoom
// out is the data filling the chart edge-to-edge (no empty space beyond the
// first/last point). Refreshed each cycle as the 7-day window shifts.
function applyDataLimits(chart, data) {
    if (!chart || !data.length) return;
    const lim = chart.options.plugins.zoom.limits.x;
    lim.min = data[0].timestamp * 1000;
    lim.max = data[data.length - 1].timestamp * 1000;
}

// Two-finger horizontal scroll (trackpad) pans the chart in time. Vertical
// scroll is left alone so the page still scrolls when the pointer is over a
// chart, and Ctrl+scroll stays reserved for the zoom plugin.
function enableWheelPan(chart) {
    chart.canvas.addEventListener('wheel', (e) => {
        if (e.ctrlKey) return;                                 // zoom gesture
        if (Math.abs(e.deltaX) <= Math.abs(e.deltaY)) return;  // vertical → let the page scroll
        e.preventDefault();                                    // also stops the browser back/forward swipe
        liveFollow = false;
        chart.pan({ x: -e.deltaX }, undefined, 'default');     // scroll right → later in time
    }, { passive: false });
}

function updateCharts(history) {
    // Load the full retained history (~7 days); what's visible is controlled
    // by the x-axis window so the user can pan/zoom to any past span.
    const data = history;

    if (!powerChart || !chargeChart) {
        const win0 = liveWindow();

        const powerOpts = baseOptions();
        powerOpts.scales.x.min = win0.min;
        powerOpts.scales.x.max = win0.max;
        powerOpts.scales.y.title = { display: true, text: 'kW', color: '#8892a4', font: AXIS_TITLE_FONT };
        powerChart = new Chart(document.getElementById('powerChart'), {
            type: 'line', data: { datasets: powerDatasets(data) }, options: powerOpts,
        });

        const chargeOpts = baseOptions();
        chargeOpts.scales.x.min = win0.min;
        chargeOpts.scales.x.max = win0.max;
        chargeOpts.scales.y = {
            ...chargeOpts.scales.y,
            position: 'left',
            title: { display: true, text: 'Amps', color: '#8892a4', font: AXIS_TITLE_FONT },
            min: 0,
        };
        chargeOpts.scales.y1 = {
            position: 'right',
            grid: { drawOnChartArea: false },
            ticks: { color: '#8892a4', font: CHART_FONT_MONO },
            title: { display: true, text: 'Battery %', color: '#8892a4', font: AXIS_TITLE_FONT },
            min: 0,
            max: 100,
        };
        chargeChart = new Chart(document.getElementById('chargeChart'), {
            type: 'line', data: { datasets: chargeDatasets(data) }, options: chargeOpts,
        });
        applyDataLimits(powerChart, data);
        applyDataLimits(chargeChart, data);
        enableWheelPan(powerChart);
        enableWheelPan(chargeChart);
        return;
    }

    // Refresh data in place so the current pan/zoom survives the 30s cycle.
    const pds = powerDatasets(data);
    powerChart.data.datasets.forEach((ds, i) => { ds.data = pds[i].data; });
    const cds = chargeDatasets(data);
    chargeChart.data.datasets.forEach((ds, i) => { ds.data = cds[i].data; });

    // Keep the pan/zoom bounds in step with the (shifting) data range.
    applyDataLimits(powerChart, data);
    applyDataLimits(chargeChart, data);

    // Only slide the window forward if the user hasn't panned/zoomed away.
    if (liveFollow) {
        const win = liveWindow();
        applyWindow(powerChart, win);
        applyWindow(chargeChart, win);
    }

    powerChart.update('none');
    chargeChart.update('none');
}

function setTimeRange(hours) {
    timeRangeHours = hours;
    liveFollow = true;
    document.querySelectorAll('.range-btn').forEach(btn => {
        if (btn.dataset.hours) {
            btn.classList.toggle('active', parseInt(btn.dataset.hours) === hours);
        }
    });
    const win = liveWindow();
    applyWindow(powerChart, win);
    applyWindow(chargeChart, win);
    if (powerChart) powerChart.update('none');
    if (chargeChart) chargeChart.update('none');
}

async function setMode(mode) {
    // Disable buttons while processing
    document.querySelectorAll('.mode-btn').forEach(btn => btn.disabled = true);
    document.getElementById('chargeStatus').textContent = 'Updating...';

    try {
        // Step 1: Set the mode
        await fetch('?api=set_mode&mode=' + encodeURIComponent(mode));

        // Step 2: Run the script (waits for it to complete)
        await fetch('?api=run_once');

        // Step 3: Refresh the dashboard with new data
        await fetchStatus();
    } catch (e) {
        console.error('Mode set error:', e);
    }

    document.querySelectorAll('.mode-btn').forEach(btn => btn.disabled = false);
}

async function checkMfa() {
    try {
        const resp = await fetch('?api=mfa_status');
        const data = await resp.json();
        const panel = document.getElementById('mfaPanel');
        const inputRow = document.getElementById('mfaInputRow');
        const resendRow = document.getElementById('mfaResend');
        const desc = document.getElementById('mfaDesc');

        if (data.mfa_pending) {
            // A freshly sent code the user can still enter.
            panel.classList.add('visible');
            inputRow.style.display = 'flex';
            resendRow.style.display = 'none';
            desc.textContent = 'An OTP code has been sent to your phone/email. Enter it below to restore the connection.';
        } else if (data.reauth_needed) {
            // Re-auth is required but the last code has expired. Keep the banner
            // up (it stays until re-auth actually succeeds) and offer a new code.
            panel.classList.add('visible');
            inputRow.style.display = 'none';
            resendRow.style.display = 'block';
            desc.textContent = 'Your Rivian OTP code has expired. Request a new one to restore the connection.';
        } else {
            panel.classList.remove('visible');
            document.getElementById('mfaStatus').textContent = '';
            document.getElementById('otpInput').value = '';
        }
    } catch (e) {
        console.error('MFA check error:', e);
    }
}

async function resendOtp() {
    const statusEl = document.getElementById('mfaStatus');
    statusEl.className = 'mfa-status';
    statusEl.textContent = 'Requesting new OTP...';

    try {
        const resp = await fetch('?api=resend_otp');
        const data = await resp.json();

        if (data.success) {
            statusEl.className = 'mfa-status success';
            statusEl.textContent = data.message;

            if (data.mfa_pending) {
                // SMS sent, show the OTP input immediately
                document.getElementById('mfaInputRow').style.display = 'flex';
                document.getElementById('mfaResend').style.display = 'none';
                document.getElementById('mfaDesc').textContent = 'An OTP code has been sent to your phone/email. Enter it below to restore the connection.';
                document.getElementById('otpInput').value = '';
                document.getElementById('otpInput').focus();
            } else {
                // Session restored without MFA
                setTimeout(() => {
                    document.getElementById('mfaPanel').classList.remove('visible');
                    fetchStatus();
                }, 2000);
            }
        } else {
            statusEl.className = 'mfa-status error';
            statusEl.textContent = data.error || 'Failed to request new OTP.';
        }
    } catch (e) {
        statusEl.className = 'mfa-status error';
        statusEl.textContent = 'Network error: ' + e.message;
    }
}

async function submitOtp() {
    const otpCode = document.getElementById('otpInput').value.trim();
    const statusEl = document.getElementById('mfaStatus');

    if (!otpCode) {
        statusEl.className = 'mfa-status error';
        statusEl.textContent = 'Please enter the OTP code.';
        return;
    }

    statusEl.className = 'mfa-status';
    statusEl.textContent = 'Submitting...';

    try {
        const resp = await fetch('?api=submit_otp&otp_code=' + encodeURIComponent(otpCode));
        const text = await resp.text();
        let data;
        try {
            data = JSON.parse(text);
        } catch (parseErr) {
            statusEl.className = 'mfa-status error';
            statusEl.textContent = 'Server error: ' + text.substring(0, 200);
            return;
        }

        if (data.success) {
            statusEl.className = 'mfa-status success';
            statusEl.textContent = data.message;
            setTimeout(() => {
                document.getElementById('mfaPanel').classList.remove('visible');
                fetchStatus();
            }, 2000);
        } else {
            statusEl.className = 'mfa-status error';
            statusEl.textContent = data.error;
        }
    } catch (e) {
        statusEl.className = 'mfa-status error';
        statusEl.textContent = 'Network error: ' + e.message;
    }
}

// Allow Enter key to submit OTP
document.getElementById('otpInput').addEventListener('keydown', (e) => {
    if (e.key === 'Enter') submitOtp();
});

// Initial load and auto-refresh
fetchStatus();
checkMfa();
setInterval(fetchStatus, 30000);
setInterval(checkMfa, 30000);
</script>
</body>
</html>