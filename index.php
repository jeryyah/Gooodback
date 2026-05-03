<?php
// ============================================================
// HEADSETTING EASY DRAG — KEY MANAGER DASHBOARD
// Developer By : Himz
// Module Name : Easy Drag Key Manager
// Version : 1.0
// ============================================================
// CARA JALANKAN:
// php -S 0.0.0.0:8080
// Buka: http://localhost:8080
// ============================================================

// ============================================================
// DATABASE INIT
// ============================================================
$db = new SQLite3('easydrag.db');

$db->exec("CREATE TABLE IF NOT EXISTS keys_table (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    key_string TEXT UNIQUE NOT NULL,
    expired_date TEXT NOT NULL,
    max_devices INTEGER DEFAULT 1,
    status TEXT DEFAULT 'active',
    created_at TEXT DEFAULT (datetime('now','localtime'))
)");

$db->exec("CREATE TABLE IF NOT EXISTS devices (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    key_id INTEGER NOT NULL,
    device_id TEXT NOT NULL,
    device_name TEXT,
    android_version TEXT,
    first_activated TEXT DEFAULT (datetime('now','localtime')),
    last_checkin TEXT DEFAULT (datetime('now','localtime')),
    UNIQUE(key_id, device_id)
)");

$db->exec("CREATE TABLE IF NOT EXISTS logs (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    key_string TEXT NOT NULL,
    device_id TEXT NOT NULL,
    action TEXT NOT NULL,
    detail TEXT,
    timestamp TEXT DEFAULT (datetime('now','localtime'))
)");

// ============================================================
// CONFIG
// ============================================================
$ADMIN_USER = 'admin';
$ADMIN_PASS = 'headsetting2026';

// ============================================================
// SESSION
// ============================================================
session_start();

// ============================================================
// LOGOUT
// ============================================================
if (isset($_GET['logout'])) {
    session_destroy();
    header('Location: ' . $_SERVER['PHP_SELF']);
    exit;
}

// ============================================================
// API HANDLER
// ============================================================
$is_api = (strpos($_SERVER['REQUEST_URI'], '/api/') !== false);

if ($is_api) {
    header('Content-Type: application/json');

    $path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
    $method = $_SERVER['REQUEST_METHOD'];
    $input = json_decode(file_get_contents('php://input'), true);

    function api_response($data) {
        echo json_encode($data);
        exit;
    }

    function gen_key() {
        $chars = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789';
        $key = '';
        for ($i = 0; $i < 4; $i++) {
            for ($j = 0; $j < 4; $j++) {
                $key .= $chars[rand(0, strlen($chars) - 1)];
            }
            if ($i < 3) $key .= '-';
        }
        return $key;
    }

    // === VERIFY KEY ===
    if ($path == '/api/verify' && $method == 'POST') {
        $key_string = $input['key'] ?? '';
        $device_id = $input['device_id'] ?? '';
        $device_name = $input['device_name'] ?? 'Unknown';
        $android_version = $input['android_version'] ?? '0';

        if (empty($key_string) || empty($device_id)) {
            api_response(['status' => 'error', 'message' => 'Missing parameters']);
        }

        $stmt = $db->prepare("SELECT * FROM keys_table WHERE key_string = ?");
        $stmt->bindValue(1, $key_string, SQLITE3_TEXT);
        $result = $stmt->execute();
        $key = $result->fetchArray(SQLITE3_ASSOC);

        if (!$key) {
            $db->exec("INSERT INTO logs (key_string, device_id, action, detail) VALUES ('$key_string', '$device_id', 'invalid', 'Key not found')");
            api_response(['status' => 'invalid']);
        }

        if ($key['status'] == 'banned') {
            $db->exec("INSERT INTO logs (key_string, device_id, action, detail) VALUES ('$key_string', '$device_id', 'banned', 'Key is banned')");
            api_response(['status' => 'banned']);
        }

        if (date('Y-m-d') > $key['expired_date']) {
            $db->exec("UPDATE keys_table SET status = 'expired' WHERE id = {$key['id']}");
            $db->exec("INSERT INTO logs (key_string, device_id, action, detail) VALUES ('$key_string', '$device_id', 'expired', 'Expired: {$key['expired_date']}')");
            api_response(['status' => 'expired', 'expired_date' => $key['expired_date']]);
        }

        $stmt = $db->prepare("SELECT * FROM devices WHERE key_id = ? AND device_id = ?");
        $stmt->bindValue(1, $key['id'], SQLITE3_INTEGER);
        $stmt->bindValue(2, $device_id, SQLITE3_TEXT);
        $result = $stmt->execute();
        $device = $result->fetchArray(SQLITE3_ASSOC);

        if ($device) {
            $db->exec("UPDATE devices SET last_checkin = datetime('now','localtime'), device_name = '$device_name', android_version = '$android_version' WHERE id = {$device['id']}");
            $db->exec("INSERT INTO logs (key_string, device_id, action, detail) VALUES ('$key_string', '$device_id', 'verify_success', 'Existing device')");
            api_response(['status' => 'valid', 'slot' => 'existing']);
        }

        $stmt = $db->prepare("SELECT COUNT(*) as count FROM devices WHERE key_id = ?");
        $stmt->bindValue(1, $key['id'], SQLITE3_INTEGER);
        $result = $stmt->execute();
        $row = $result->fetchArray(SQLITE3_ASSOC);
        $device_count = $row['count'];

        if ($device_count >= $key['max_devices']) {
            $db->exec("INSERT INTO logs (key_string, device_id, action, detail) VALUES ('$key_string', '$device_id', 'device_limit', '{$device_count}/{$key['max_devices']}')");
            api_response(['status' => 'device_limit', 'current' => $device_count, 'max' => $key['max_devices']]);
        }

        $stmt = $db->prepare("INSERT INTO devices (key_id, device_id, device_name, android_version) VALUES (?, ?, ?, ?)");
        $stmt->bindValue(1, $key['id'], SQLITE3_INTEGER);
        $stmt->bindValue(2, $device_id, SQLITE3_TEXT);
        $stmt->bindValue(3, $device_name, SQLITE3_TEXT);
        $stmt->bindValue(4, $android_version, SQLITE3_TEXT);
        $stmt->execute();

        $db->exec("INSERT INTO logs (key_string, device_id, action, detail) VALUES ('$key_string', '$device_id', 'activate', 'New device')");
        api_response(['status' => 'valid', 'slot' => 'new']);
    }

    // === HEARTBEAT ===
    if ($path == '/api/heartbeat' && $method == 'POST') {
        $key_string = $input['key'] ?? '';
        $device_id = $input['device_id'] ?? '';

        if (empty($key_string) || empty($device_id)) {
            api_response(['status' => 'error']);
        }

        $db->exec("UPDATE devices SET last_checkin = datetime('now','localtime') 
                   WHERE device_id = '$device_id' 
                   AND key_id = (SELECT id FROM keys_table WHERE key_string = '$key_string')");

        api_response(['status' => 'ok']);
    }

    exit;
}

// ============================================================
// LOGIN HANDLER
// ============================================================
$login_error = '';
if (isset($_POST['login'])) {
    if ($_POST['username'] === $ADMIN_USER && $_POST['password'] === $ADMIN_PASS) {
        $_SESSION['logged_in'] = true;
    } else {
        $login_error = 'Username atau password salah!';
    }
}

// ============================================================
// AJAX HANDLERS
// ============================================================
if (isset($_POST['ajax'])) {
    header('Content-Type: application/json');

    $action = $_POST['ajax'];

    if ($action === 'generate_key') {
        $days = intval($_POST['days'] ?? 30);
        $max_devices = intval($_POST['max_devices'] ?? 1);
        $expired_date = date('Y-m-d', strtotime("+$days days"));
        $key_string = gen_key();

        $stmt = $db->prepare("INSERT INTO keys_table (key_string, expired_date, max_devices) VALUES (?, ?, ?)");
        $stmt->bindValue(1, $key_string, SQLITE3_TEXT);
        $stmt->bindValue(2, $expired_date, SQLITE3_TEXT);
        $stmt->bindValue(3, $max_devices, SQLITE3_INTEGER);
        $stmt->execute();

        echo json_encode(['success' => true, 'key' => $key_string, 'expired_date' => $expired_date, 'max_devices' => $max_devices]);
        exit;
    }

    if ($action === 'delete_key') {
        $key_id = intval($_POST['key_id'] ?? 0);
        $db->exec("DELETE FROM devices WHERE key_id = $key_id");
        $db->exec("DELETE FROM keys_table WHERE id = $key_id");
        echo json_encode(['success' => true]);
        exit;
    }

    if ($action === 'ban_key') {
        $key_id = intval($_POST['key_id'] ?? 0);
        $db->exec("UPDATE keys_table SET status = 'banned' WHERE id = $key_id");
        echo json_encode(['success' => true]);
        exit;
    }

    if ($action === 'unban_key') {
        $key_id = intval($_POST['key_id'] ?? 0);
        $db->exec("UPDATE keys_table SET status = 'active' WHERE id = $key_id");
        echo json_encode(['success' => true]);
        exit;
    }

    if ($action === 'edit_key') {
        $key_id = intval($_POST['key_id'] ?? 0);
        $expired_date = $_POST['expired_date'] ?? '';
        $max_devices = intval($_POST['max_devices'] ?? 1);
        if ($expired_date) {
            $db->exec("UPDATE keys_table SET expired_date = '$expired_date' WHERE id = $key_id");
        }
        $db->exec("UPDATE keys_table SET max_devices = $max_devices WHERE id = $key_id");
        echo json_encode(['success' => true]);
        exit;
    }

    if ($action === 'reset_devices') {
        $key_id = intval($_POST['key_id'] ?? 0);
        $db->exec("DELETE FROM devices WHERE key_id = $key_id");
        echo json_encode(['success' => true]);
        exit;
    }

    if ($action === 'get_stats') {
        $total_keys = $db->querySingle("SELECT COUNT(*) FROM keys_table");
        $active_keys = $db->querySingle("SELECT COUNT(*) FROM keys_table WHERE status = 'active' AND expired_date >= date('now')");
        $expired_keys = $db->querySingle("SELECT COUNT(*) FROM keys_table WHERE status = 'expired' OR expired_date < date('now')");
        $banned_keys = $db->querySingle("SELECT COUNT(*) FROM keys_table WHERE status = 'banned'");
        $total_devices = $db->querySingle("SELECT COUNT(*) FROM devices");
        $today_activations = $db->querySingle("SELECT COUNT(*) FROM logs WHERE action = 'activate' AND date(timestamp) = date('now')");

        echo json_encode([
            'total_keys' => $total_keys,
            'active_keys' => $active_keys,
            'expired_keys' => $expired_keys,
            'banned_keys' => $banned_keys,
            'total_devices' => $total_devices,
            'today_activations' => $today_activations
        ]);
        exit;
    }

    if ($action === 'get_keys') {
        $result = $db->query("SELECT k.*, (SELECT COUNT(*) FROM devices WHERE key_id = k.id) as device_count FROM keys_table k ORDER BY k.created_at DESC");
        $keys = [];
        while ($row = $result->fetchArray(SQLITE3_ASSOC)) {
            $keys[] = $row;
        }
        echo json_encode(['keys' => $keys]);
        exit;
    }

    if ($action === 'get_key_devices') {
        $key_id = intval($_POST['key_id'] ?? 0);
        $result = $db->query("SELECT * FROM devices WHERE key_id = $key_id ORDER BY last_checkin DESC");
        $devices = [];
        while ($row = $result->fetchArray(SQLITE3_ASSOC)) {
            $devices[] = $row;
        }
        echo json_encode(['devices' => $devices]);
        exit;
    }

    if ($action === 'get_logs') {
        $result = $db->query("SELECT * FROM logs ORDER BY timestamp DESC LIMIT 100");
        $logs = [];
        while ($row = $result->fetchArray(SQLITE3_ASSOC)) {
            $logs[] = $row;
        }
        echo json_encode(['logs' => $logs]);
        exit;
    }

    exit;
}

function gen_key() {
    $chars = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789';
    $key = '';
    for ($i = 0; $i < 4; $i++) {
        for ($j = 0; $j < 4; $j++) {
            $key .= $chars[rand(0, strlen($chars) - 1)];
        }
        if ($i < 3) $key .= '-';
    }
    return $key;
}

// ============================================================
// LOGIN PAGE
// ============================================================
if (!isset($_SESSION['logged_in'])) {
    ?>
    <!DOCTYPE html>
    <html lang="id">
    <head>
        <meta charset="UTF-8">
        <meta name="viewport" content="width=device-width, initial-scale=1.0">
        <title>HEADSETTING — Login</title>
        <style>
            * { margin: 0; padding: 0; box-sizing: border-box; }
            body {
                background: #0a0a0a; color: #fff;
                font-family: 'Segoe UI', system-ui, sans-serif;
                display: flex; justify-content: center; align-items: center;
                min-height: 100vh;
            }
            .login-box {
                background: #111; border: 1px solid #ff0000;
                border-radius: 12px; padding: 40px; width: 380px; text-align: center;
            }
            .logo { font-size: 28px; font-weight: 900; color: #ff0000; letter-spacing: 4px; margin-bottom: 5px; }
            .logo-sub { font-size: 13px; color: #888; margin-bottom: 30px; }
            input {
                width: 100%; padding: 12px 16px; background: #0a0a0a;
                border: 1px solid #333; border-radius: 8px; color: #fff;
                font-size: 14px; margin-bottom: 12px; outline: none; transition: 0.3s;
            }
            input:focus { border-color: #ff0000; }
            button {
                width: 100%; padding: 12px; background: #ff0000;
                border: none; border-radius: 8px; color: #000;
                font-size: 14px; font-weight: 700; cursor: pointer; transition: 0.3s;
            }
            button:hover { background: #cc0000; }
            .error { color: #ff0000; font-size: 13px; margin-bottom: 10px; }
        </style>
    </head>
    <body>
        <div class="login-box">
            <div class="logo">HEADSETTING</div>
            <div class="logo-sub">Easy Drag Key Manager</div>
            <?php if ($login_error): ?>
                <div class="error"><?= $login_error ?></div>
            <?php endif; ?>
            <form method="post">
                <input type="text" name="username" placeholder="Username" required>
                <input type="password" name="password" placeholder="Password" required>
                <button type="submit" name="login">MASUK</button>
            </form>
        </div>
    </body>
    </html>
    <?php
    exit;
}
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>HEADSETTING — Easy Drag Key Manager</title>
    <style>
        :root {
            --bg: #0a0a0a; --card: #111; --border: #1a1a1a;
            --red: #ff0000; --red-dark: #cc0000;
            --green: #00ff88; --yellow: #ffaa00;
            --text: #fff; --text-secondary: #aaa; --radius: 10px;
        }
        * { margin: 0; padding: 0; box-sizing: border-box; }
        body {
            background: var(--bg); color: var(--text);
            font-family: 'Segoe UI', system-ui, -apple-system, sans-serif;
            min-height: 100vh;
        }
        .sidebar {
            position: fixed; top: 0; left: 0; width: 240px; height: 100vh;
            background: var(--card); border-right: 1px solid var(--border);
            padding: 20px; z-index: 100;
        }
        .sidebar-logo { font-size: 22px; font-weight: 900; color: var(--red); letter-spacing: 3px; margin-bottom: 5px; }
        .sidebar-sub { font-size: 11px; color: var(--text-secondary); margin-bottom: 30px; }
        .sidebar-menu { list-style: none; }
        .sidebar-menu li { margin-bottom: 5px; }
        .sidebar-menu a {
            display: flex; align-items: center; gap: 10px;
            padding: 10px 14px; color: var(--text-secondary);
            text-decoration: none; border-radius: 8px; font-size: 13px; transition: 0.2s;
        }
        .sidebar-menu a:hover, .sidebar-menu a.active { background: #1a1a1a; color: var(--text); }
        .sidebar-menu a.active { color: var(--red); border-left: 2px solid var(--red); }
        .sidebar-footer { position: absolute; bottom: 20px; left: 20px; right: 20px; }
        .sidebar-footer a { color: var(--text-secondary); text-decoration: none; font-size: 12px; display: block; padding: 8px 0; }
        .main { margin-left: 240px; padding: 25px 30px; }
        .header { display: flex; justify-content: space-between; align-items: center; margin-bottom: 25px; }
        .header-title { font-size: 22px; font-weight: 700; }
        .header-subtitle { font-size: 13px; color: var(--text-secondary); }
        .stats-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(180px, 1fr)); gap: 15px; margin-bottom: 25px; }
        .stat-card {
            background: var(--card); border: 1px solid var(--border);
            border-radius: var(--radius); padding: 20px; position: relative; overflow: hidden;
        }
        .stat-card .stat-icon { position: absolute; top: 15px; right: 15px; font-size: 24px; opacity: 0.3; }
        .stat-card .stat-value { font-size: 28px; font-weight: 700; }
        .stat-card .stat-label { font-size: 12px; color: var(--text-secondary); margin-top: 3px; }
        .stat-card.red .stat-value { color: var(--red); }
        .stat-card.green .stat-value { color: var(--green); }
        .stat-card.yellow .stat-value { color: var(--yellow); }
        .card {
            background: var(--card); border: 1px solid var(--border);
            border-radius: var(--radius); padding: 20px; margin-bottom: 20px;
        }
        .card-header { display: flex; justify-content: space-between; align-items: center; margin-bottom: 15px; }
        .card-title { font-size: 16px; font-weight: 600; }
        .btn {
            padding: 8px 16px; border: none; border-radius: 6px; cursor: pointer;
            font-size: 12px; font-weight: 600; transition: 0.2s; font-family: inherit;
        }
        .btn-red { background: var(--red); color: #000; }
        .btn-red:hover { background: var(--red-dark); }
        .btn-outline { background: transparent; border: 1px solid var(--red); color: var(--red); }
        .btn-outline:hover { background: var(--red); color: #000; }
        .btn-sm { padding: 5px 10px; font-size: 11px; }
        .btn-danger { background: transparent; border: 1px solid #ff4444; color: #ff4444; }
        .btn-danger:hover { background: #ff4444; color: #fff; }
        .btn-green { background: transparent; border: 1px solid var(--green); color: var(--green); }
        .btn-green:hover { background: var(--green); color: #000; }
        .generate-row { display: flex; gap: 10px; align-items: end; flex-wrap: wrap; }
        .form-group { display: flex; flex-direction: column; gap: 5px; }
        .form-group label { font-size: 11px; color: var(--text-secondary); text-transform: uppercase; letter-spacing: 1px; }
        .form-group input, .form-group select {
            padding: 8px 12px; background: var(--bg); border: 1px solid var(--border);
            border-radius: 6px; color: var(--text); font-size: 13px; outline: none; font-family: inherit;
        }
        .form-group input:focus, .form-group select:focus { border-color: var(--red); }
        table { width: 100%; border-collapse: collapse; }
        th {
            text-align: left; padding: 10px 12px; font-size: 11px;
            text-transform: uppercase; letter-spacing: 1px;
            color: var(--text-secondary); border-bottom: 1px solid var(--border);
        }
        td { padding: 10px 12px; font-size: 13px; border-bottom: 1px solid #111; }
        .key-code { font-family: 'Courier New', monospace; color: var(--red); font-weight: 600; letter-spacing: 1px; }
        .badge { display: inline-block; padding: 3px 8px; border-radius: 12px; font-size: 10px; font-weight: 700; }
        .badge-active { background: #002211; color: var(--green); }
        .badge-expired { background: #221100; color: var(--yellow); }
        .badge-banned { background: #220000; color: #ff4444; }
        .modal-overlay {
            display: none; position: fixed; top: 0; left: 0; right: 0; bottom: 0;
            background: rgba(0,0,0,0.8); z-index: 200;
            justify-content: center; align-items: center;
        }
        .modal-overlay.active { display: flex; }
        .modal {
            background: var(--card); border: 1px solid var(--border);
            border-radius: var(--radius); padding: 25px;
            width: 500px; max-height: 70vh; overflow-y: auto;
        }
        .modal-header { display: flex; justify-content: space-between; align-items: center; margin-bottom: 15px; }
        .modal-close { background: none; border: none; color: var(--text-secondary); font-size: 20px; cursor: pointer; }
        .toast {
            position: fixed; top: 20px; right: 20px;
            background: var(--green); color: #000; padding: 12px 20px;
            border-radius: 8px; font-weight: 600; font-size: 13px;
            z-index: 300; display: none;
            animation: slideIn 0.3s ease;
        }
        @keyframes slideIn {
            from { transform: translateX(100%); opacity: 0; }
            to { transform: translateX(0); opacity: 1; }
        }
        .empty-state { text-align: center; padding: 40px; color: var(--text-secondary); }
        .device-item { padding: 5px 0; border-bottom: 1px solid #1a1a1a; font-size: 12px; color: var(--text-secondary); }
        .text-red { color: var(--red); }
        .text-green { color: var(--green); }
        .text-yellow { color: var(--yellow); }
        @media (max-width: 768px) {
            .sidebar { display: none; }
            .main { margin-left: 0; }
            .generate-row { flex-direction: column; }
        }
    </style>
</head>
<body>

<div class="sidebar">
    <div class="sidebar-logo">HEADSETTING</div>
    <div class="sidebar-sub">Easy Drag Key Manager</div>
    <ul class="sidebar-menu">
        <li><a href="#" class="active" onclick="showTab('dashboard')">📊 Dashboard</a></li>
        <li><a href="#" onclick="showTab('generate')">🔑 Generate Key</a></li>
        <li><a href="#" onclick="showTab('keys')">📋 All Keys</a></li>
        <li><a href="#" onclick="showTab('logs')">📜 Activity Log</a></li>
    </ul>
    <div class="sidebar-footer">
        <a href="?logout">🚪 Logout</a>
        <div style="font-size:10px;color:#444;margin-top:8px;">v1.0 — Himz</div>
    </div>
</div>

<div class="main">
    <div id="tab-dashboard">
        <div class="header">
            <div>
                <div class="header-title">Dashboard</div>
                <div class="header-subtitle">Real-time key statistics</div>
            </div>
        </div>
        <div class="stats-grid" id="statsGrid">
            <div class="stat-card red"><div class="stat-icon">🔑</div><div class="stat-value" id="statTotalKeys">0</div><div class="stat-label">Total Keys</div></div>
            <div class="stat-card green"><div class="stat-icon">✅</div><div class="stat-value" id="statActiveKeys">0</div><div class="stat-label">Active Keys</div></div>
            <div class="stat-card yellow"><div class="stat-icon">⏰</div><div class="stat-value" id="statExpiredKeys">0</div><div class="stat-label">Expired Keys</div></div>
            <div class="stat-card"><div class="stat-icon">🚫</div><div class="stat-value" id="statBannedKeys" style="color:#ff4444;">0</div><div class="stat-label">Banned Keys</div></div>
            <div class="stat-card green"><div class="stat-icon">📱</div><div class="stat-value" id="statTotalDevices">0</div><div class="stat-label">Total Devices</div></div>
            <div class="stat-card red"><div class="stat-icon">⚡</div><div class="stat-value" id="statTodayActivations">0</div><div class="stat-label">Today Activations</div></div>
        </div>
        <div class="card">
            <div class="card-header"><div class="card-title">Recent Keys</div></div>
            <div id="recentKeysTable"></div>
        </div>
    </div>

    <div id="tab-generate" style="display:none;">
        <div class="header">
            <div>
                <div class="header-title">Generate New Key</div>
                <div class="header-subtitle">Create license key for users</div>
            </div>
        </div>
        <div class="card">
            <div class="generate-row">
                <div class="form-group">
                    <label>Durasi (Hari)</label>
                    <select id="genDays">
                        <option value="1">1 Hari</option><option value="3">3 Hari</option>
                        <option value="7">7 Hari</option><option value="14">14 Hari</option>
                        <option value="30" selected>30 Hari</option><option value="60">60 Hari</option>
                        <option value="90">90 Hari</option><option value="365">365 Hari</option>
                    </select>
                </div>
                <div class="form-group">
                    <label>Max Devices</label>
                    <select id="genDevices">
                        <option value="1">1 Device</option><option value="2">2 Devices</option>
                        <option value="3">3 Devices</option><option value="5">5 Devices</option>
                        <option value="10">10 Devices</option>
                    </select>
                </div>
                <div class="form-group">
                    <label>&nbsp;</label>
                    <button class="btn btn-red" onclick="generateKey()">+ Generate Key</button>
                </div>
            </div>
            <div id="generatedKey" style="margin-top:15px;display:none;">
                <div style="font-size:20px;font-weight:700;color:#ff0000;font-family:'Courier New',monospace;letter-spacing:2px;" id="generatedKeyText"></div>
                <div style="font-size:12px;color:#aaa;margin-top:5px;">
                    Expired: <span id="generatedKeyExpired"></span> | Max Devices: <span id="generatedKeyDevices"></span>
                </div>
            </div>
        </div>
    </div>

    <div id="tab-keys" style="display:none;">
        <div class="header">
            <div>
                <div class="header-title">All Keys</div>
                <div class="header-subtitle">Manage all license keys</div>
            </div>
            <button class="btn btn-outline btn-sm" onclick="loadKeys()">🔄 Refresh</button>
        </div>
        <div class="card"><div id="keysTable"></div></div>
    </div>

    <div id="tab-logs" style="display:none;">
        <div class="header">
            <div>
                <div class="header-title">Activity Log</div>
                <div class="header-subtitle">Real-time key usage logs</div>
            </div>
        </div>
        <div class="card">
            <div id="logsTable"><div class="empty-state">📜 Log aktivitas akan tampil di sini</div></div>
        </div>
    </div>
</div>

<div class="modal-overlay" id="deviceModal">
    <div class="modal">
        <div class="modal-header">
            <div class="card-title">📱 Devices</div>
            <button class="modal-close" onclick="closeModal()">✕</button>
        </div>
        <div id="deviceModalContent"></div>
    </div>
</div>

<div class="toast" id="toast"></div>

<script>
const BASE_URL = window.location.pathname;

function showToast(msg) {
    const t = document.getElementById('toast');
    t.textContent = msg; t.style.display = 'block';
    setTimeout(() => t.style.display = 'none', 2500);
}

function showTab(tab) {
    document.querySelectorAll('[id^="tab-"]').forEach(el => el.style.display = 'none');
    document.getElementById('tab-' + tab).style.display = 'block';
    document.querySelectorAll('.sidebar-menu a').forEach(a => a.classList.remove('active'));
    const links = document.querySelectorAll('.sidebar-menu a');
    if (tab === 'dashboard') { links[0].classList.add('active'); loadStats(); loadRecentKeys(); }
    if (tab === 'generate') links[1].classList.add('active');
    if (tab === 'keys') { links[2].classList.add('active'); loadKeys(); }
    if (tab === 'logs') { links[3].classList.add('active'); loadLogs(); }
}

async function ajax(data) {
    const formData = new FormData();
    for (const key in data) formData.append(key, data[key]);
    const resp = await fetch(BASE_URL, { method: 'POST', body: formData });
    return resp.json();
}

async function loadStats() {
    const stats = await ajax({ ajax: 'get_stats' });
    document.getElementById('statTotalKeys').textContent = stats.total_keys;
    document.getElementById('statActiveKeys').textContent = stats.active_keys;
    document.getElementById('statExpiredKeys').textContent = stats.expired_keys;
    document.getElementById('statBannedKeys').textContent = stats.banned_keys;
    document.getElementById('statTotalDevices').textContent = stats.total_devices;
    document.getElementById('statTodayActivations').textContent = stats.today_activations;
}

async function loadRecentKeys() {
    const data = await ajax({ ajax: 'get_keys' });
    const keys = data.keys.slice(0, 5);
    let html = '<table><thead><tr><th>Key</th><th>Expired</th><th>Devices</th><th>Status</th></tr></thead><tbody>';
    if (keys.length === 0) {
        html += '<tr><td colspan="4" class="empty-state">No keys yet</td></tr>';
    } else {
        keys.forEach(k => {
            let badge = '';
            if (k.status === 'banned') badge = '<span class="badge badge-banned">BANNED</span>';
            else if (k.status === 'expired' || k.expired_date < new Date().toISOString().split('T')[0]) badge = '<span class="badge badge-expired">EXPIRED</span>';
            else badge = '<span class="badge badge-active">ACTIVE</span>';
            html += `<tr>
                <td><span class="key-code">${k.key_string}</span></td>
                <td>${k.expired_date}</td>
                <td>${k.device_count}/${k.max_devices}</td>
                <td>${badge}</td>
            </tr>`;
        });
    }
    html += '</tbody></table>';
    document.getElementById('recentKeysTable').innerHTML = html;
}

async function generateKey() {
    const days = document.getElementById('genDays').value;
    const maxDevices = document.getElementById('genDevices').value;
    const data = await ajax({ ajax: 'generate_key', days: days, max_devices: maxDevices });
    if (data.success) {
        document.getElementById('generatedKeyText').textContent = data.key;
        document.getElementById('generatedKeyExpired').textContent = data.expired_date;
        document.getElementById('generatedKeyDevices').textContent = data.max_devices;
        document.getElementById('generatedKey').style.display = 'block';
        showToast('✅ Key berhasil dibuat!');
    }
}

async function loadKeys() {
    const data = await ajax({ ajax: 'get_keys' });
    let html = '<table><thead><tr><th>Key</th><th>Expired</th><th>Devices</th><th>Status</th><th>Actions</th></tr></thead><tbody>';
    if (data.keys.length === 0) {
        html += '<tr><td colspan="5" class="empty-state">No keys yet</td></tr>';
    } else {
        data.keys.forEach(k => {
            let badge = '';
            if (k.status === 'banned') badge = '<span class="badge badge-banned">BANNED</span>';
            else if (k.status === 'expired' || k.expired_date < new Date().toISOString().split('T')[0]) badge = '<span class="badge badge-expired">EXPIRED</span>';
            else badge = '<span class="badge badge-active">ACTIVE</span>';

            let actions = '';
            if (k.status === 'banned') {
                actions = `<button class="btn btn-green btn-sm" onclick="unbanKey(${k.id})">Unban</button>`;
            } else {
                actions = `<button class="btn btn-sm btn-outline" onclick="viewDevices(${k.id})">Devices</button>
                           <button class="btn btn-sm btn-danger" onclick="banKey(${k.id})">Ban</button>`;
            }
            actions += ` <button class="btn btn-sm btn-danger" onclick="deleteKey(${k.id})" style="margin-top:3px;">Hapus</button>`;

            html += `<tr>
                <td><span class="key-code">${k.key_string}</span></td>
                <td>${k.expired_date}</td>
                <td>${k.device_count}/${k.max_devices}</td>
                <td>${badge}</td>
                <td>${actions}</td>
            </tr>`;
        });
    }
    html += '</tbody></table>';
    document.getElementById('keysTable').innerHTML = html;
}

async function deleteKey(id) {
    if (!confirm('Yakin hapus key ini? Semua device akan terlepas.')) return;
    await ajax({ ajax: 'delete_key', key_id: id });
    showToast('🗑️ Key dihapus');
    loadKeys(); loadStats();
}

async function banKey(id) {
    if (!confirm('Ban key ini?')) return;
    await ajax({ ajax: 'ban_key', key_id: id });
    showToast('🚫 Key dibanned');
    loadKeys(); loadStats();
}

async function unbanKey(id) {
    await ajax({ ajax: 'unban_key', key_id: id });
    showToast('✅ Key di-unban');
    loadKeys(); loadStats();
}

async function viewDevices(id) {
    const data = await ajax({ ajax: 'get_key_devices', key_id: id });
    let html = '';
    if (data.devices.length === 0) {
        html = '<div class="empty-state">No devices registered</div>';
    } else {
        data.devices.forEach(d => {
            html += `<div class="device-item">
                <strong>${d.device_name}</strong> (Android ${d.android_version})<br>
                <span style="font-size:10px;color:#555;">ID: ${d.device_id.substring(0,20)}...</span><br>
                <span style="font-size:10px;color:#555;">Last: ${d.last_checkin}</span>
            </div>`;
        });
    }
    html += `<button class="btn btn-danger btn-sm" style="margin-top:10px;" onclick="resetDevices(${id})">Reset All Devices</button>`;
    document.getElementById('deviceModalContent').innerHTML = html;
    document.getElementById('deviceModal').classList.add('active');
}

async function resetDevices(id) {
    if (!confirm('Reset semua device di key ini?')) return;
    await ajax({ ajax: 'reset_devices', key_id: id });
    showToast('🔄 Devices direset');
    closeModal();
    loadKeys();
}

function closeModal() {
    document.getElementById('deviceModal').classList.remove('active');
}

async function loadLogs() {
    const data = await ajax({ ajax: 'get_logs' });
    let html = '<table><thead><tr><th>Time</th><th>Key</th><th>Device</th><th>Action</th><th>Detail</th></tr></thead><tbody>';
    if (data.logs.length === 0) {
        html += '<tr><td colspan="5" class="empty-state">No logs yet</td></tr>';
    } else {
        data.logs.forEach(l => {
            let actionColor = '#fff';
            if (l.action === 'activate' || l.action === 'verify_success') actionColor = 'var(--green)';
            else if (l.action === 'expired' || l.action === 'banned' || l.action === 'invalid') actionColor = '#ff4444';
            else if (l.action === 'device_limit') actionColor = 'var(--yellow)';
            html += `<tr>
                <td style="font-size:11px;color:#888;">${l.timestamp}</td>
                <td style="font-size:11px;">${l.key_string ? l.key_string.substring(0,10)+'...' : '-'}</td>
                <td style="font-size:10px;color:#888;">${l.device_id.substring(0,12)}...</td>
                <td style="color:${actionColor};font-weight:600;">${l.action}</td>
                <td style="font-size:11px;">${l.detail || '-'}</td>
            </tr>`;
        });
    }
    html += '</tbody></table>';
    document.getElementById('logsTable').innerHTML = html;
}

// Initial load
loadStats();
loadRecentKeys();
</script>

</body>
</html>