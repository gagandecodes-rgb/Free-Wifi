<?php
/**
 * ✅ FULL WORKING SINGLE index.php (Telegram Referral Bot + Web Verify in SAME FILE)
 * 
 * FLOW (LOCK SYSTEM):
 * 1) User MUST join 1 channel (force join)
 * 2) Then user MUST verify on web (web verify button)
 * 3) ONLY after both done -> Stats / Referral / Withdraw unlock
 *
 * FEATURES:
 * ✅ Reply Keyboard Menu (Stats / Referral Link / Withdraw)
 * ✅ Referral: 1 referral = 1 point (unique, only first time)
 * ✅ Withdraw: Jio / Airtel (points cost set by admin)
 * ✅ Admin Panel:
 *    - Add File (Jio/Airtel) -> bot asks admin to send file
 *    - Change Withdraw Points
 *    - Redeems Log (last 10)
 * ✅ Admin gets message when anyone withdraws
 * ✅ Works on Render / any PHP hosting (webhook)
 *
 * -----------------------
 * REQUIRED ENV VARS (Render):
 * BOT_TOKEN           = 123:ABC...
 * DATABASE_URL        = postgres://user:pass@host:5432/dbname
 * ADMIN_IDS           = 123456789,987654321   (comma separated numeric IDs)
 * FORCE_JOIN_CHAT_ID  = @YourChannelUsername  OR -100xxxxxxxxxx (recommended)
 * FORCE_JOIN_LINK     = https://t.me/YourChannelUsername
 * BASE_URL            = https://yourservice.onrender.com   (no trailing slash)
 *
 * -----------------------
 * DATABASE SQL (Run once in Supabase SQL editor):
 *
 * CREATE TABLE IF NOT EXISTS users (
 *   id BIGINT PRIMARY KEY,
 *   username TEXT,
 *   points INT NOT NULL DEFAULT 0,
 *   referrals INT NOT NULL DEFAULT 0,
 *   referred_by BIGINT,
 *   is_verified BOOLEAN NOT NULL DEFAULT FALSE,
 *   verify_token TEXT,
 *   state TEXT,
 *   pending_type TEXT,
 *   created_at TIMESTAMP NOT NULL DEFAULT NOW()
 * );
 *
 * CREATE TABLE IF NOT EXISTS withdraw_settings (
 *   id INT PRIMARY KEY,
 *   jio_points INT NOT NULL DEFAULT 5,
 *   airtel_points INT NOT NULL DEFAULT 5
 * );
 * INSERT INTO withdraw_settings (id) VALUES (1) ON CONFLICT (id) DO NOTHING;
 *
 * CREATE TABLE IF NOT EXISTS files (
 *   id SERIAL PRIMARY KEY,
 *   type TEXT NOT NULL, -- 'jio' or 'airtel'
 *   file_id TEXT NOT NULL,
 *   created_at TIMESTAMP NOT NULL DEFAULT NOW()
 * );
 *
 * CREATE TABLE IF NOT EXISTS withdrawals (
 *   id SERIAL PRIMARY KEY,
 *   user_id BIGINT NOT NULL,
 *   type TEXT NOT NULL,
 *   file_id TEXT,
 *   created_at TIMESTAMP NOT NULL DEFAULT NOW()
 * );
 */

// ---------------- CONFIG ----------------
$BOT_TOKEN = getenv("BOT_TOKEN");
$DB_URL    = getenv("DATABASE_URL");
$ADMIN_IDS = array_values(array_filter(array_map('trim', explode(',', getenv("ADMIN_IDS") ?: ""))));
$FORCE_JOIN_CHAT_ID = getenv("FORCE_JOIN_CHAT_ID"); // @channel or -100...
$FORCE_JOIN_LINK    = getenv("FORCE_JOIN_LINK");    // https://t.me/...
$BASE_URL           = rtrim(getenv("BASE_URL") ?: "", "/");

if (!$BOT_TOKEN) { http_response_code(500); die("BOT_TOKEN missing"); }
if (!$DB_URL)    { http_response_code(500); die("DATABASE_URL missing"); }
if (!$FORCE_JOIN_CHAT_ID || !$FORCE_JOIN_LINK || !$BASE_URL) {
  http_response_code(500); die("FORCE_JOIN_CHAT_ID/FORCE_JOIN_LINK/BASE_URL missing");
}
if (count($ADMIN_IDS) === 0) { http_response_code(500); die("ADMIN_IDS missing"); }

// --------------- DB ----------------
function db() {
  static $pdo = null;
  if ($pdo) return $pdo;
  $pdo = new PDO(getenv("DATABASE_URL"));
  $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
  return $pdo;
}

// -------------- Telegram API --------------
function tg($method, $data = []) {
  $url = "https://api.telegram.org/bot" . getenv("BOT_TOKEN") . "/$method";
  $ch = curl_init($url);
  curl_setopt_array($ch, [
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_POST => true,
    CURLOPT_POSTFIELDS => $data,
    CURLOPT_CONNECTTIMEOUT => 10,
    CURLOPT_TIMEOUT => 20,
  ]);
  $res = curl_exec($ch);
  curl_close($ch);
  return json_decode($res ?: "{}", true);
}

function sendMessage($chat_id, $text, $reply_markup = null, $parse_mode = "HTML") {
  $data = [
    "chat_id" => $chat_id,
    "text" => $text,
    "parse_mode" => $parse_mode,
    "disable_web_page_preview" => true
  ];
  if ($reply_markup) $data["reply_markup"] = json_encode($reply_markup);
  return tg("sendMessage", $data);
}

function sendDocument($chat_id, $file_id, $caption = "") {
  $data = [
    "chat_id" => $chat_id,
    "document" => $file_id,
    "caption" => $caption
  ];
  return tg("sendDocument", $data);
}

function answerCallbackQuery($id, $text = "", $show_alert = false) {
  return tg("answerCallbackQuery", [
    "callback_query_id" => $id,
    "text" => $text,
    "show_alert" => $show_alert ? "true" : "false"
  ]);
}

function isAdmin($user_id) {
  $admins = array_map('strval', array_values(array_filter(array_map('trim', explode(',', getenv("ADMIN_IDS") ?: "")))));
  return in_array((string)$user_id, $admins, true);
}

function randomToken($len = 32) {
  return bin2hex(random_bytes((int)($len/2)));
}

// -------------- UI helpers --------------
function mainMenuKeyboard($is_admin = false) {
  $rows = [
    ["📊 Stats", "🔗 Referral Link"],
    ["💰 Withdraw"]
  ];
  if ($is_admin) $rows[] = ["🛠 Admin Panel"];
  return ["keyboard" => $rows, "resize_keyboard" => true];
}

function adminMenuKeyboard() {
  return [
    "keyboard" => [
      ["📁 Add File", "⚙ Change Withdraw Points"],
      ["📜 Redeems Log"],
      ["⬅ Back"]
    ],
    "resize_keyboard" => true
  ];
}

function withdrawKeyboard() {
  return ["keyboard" => [["📶 Jio", "📡 Airtel"], ["⬅ Back"]], "resize_keyboard" => true];
}

function inlineGateKeyboard($user_id, $verify_url) {
  return [
    "inline_keyboard" => [
      [
        ["text" => "✅ Join Channel", "url" => getenv("FORCE_JOIN_LINK")]
      ],
      [
        ["text" => "🌐 Verify on Website", "url" => $verify_url]
      ],
      [
        ["text" => "🔄 Check Verification", "callback_data" => "check_gate"]
      ]
    ]
  ];
}

// -------------- Gate checks --------------
function userRow($user_id) {
  $st = db()->prepare("SELECT * FROM users WHERE id = ?");
  $st->execute([$user_id]);
  return $st->fetch(PDO::FETCH_ASSOC);
}

function ensureUser($user_id, $username = null) {
  $u = userRow($user_id);
  if ($u) {
    if ($username !== null && $username !== $u["username"]) {
      $st = db()->prepare("UPDATE users SET username = ? WHERE id = ?");
      $st->execute([$username, $user_id]);
    }
    return $u;
  }
  $token = randomToken(32);
  $st = db()->prepare("INSERT INTO users (id, username, verify_token) VALUES (?, ?, ?)");
  $st->execute([$user_id, $username, $token]);
  return userRow($user_id);
}

function getVerifyUrl($user_id) {
  $u = userRow($user_id);
  if (!$u || !$u["verify_token"]) {
    $token = randomToken(32);
    db()->prepare("UPDATE users SET verify_token = ? WHERE id = ?")->execute([$token, $user_id]);
    $u = userRow($user_id);
  }
  return getenv("BASE_URL") . "/index.php?mode=verify&id=" . urlencode($user_id) . "&t=" . urlencode($u["verify_token"]);
}

function hasJoinedForce($user_id) {
  $resp = tg("getChatMember", [
    "chat_id" => getenv("FORCE_JOIN_CHAT_ID"),
    "user_id" => $user_id
  ]);
  if (!isset($resp["ok"]) || !$resp["ok"]) return false;
  $status = $resp["result"]["status"] ?? "";
  return in_array($status, ["member", "administrator", "creator"], true);
}

function gatePassed($user_id) {
  $u = userRow($user_id);
  if (!$u) return [false, false, false];
  $joined = hasJoinedForce($user_id);
  $verified = (bool)($u["is_verified"] ?? false);
  return [($joined && $verified), $joined, $verified];
}

function showGateMessage($chat_id, $user_id) {
  $verify_url = getVerifyUrl($user_id);
  $text =
    "🔒 <b>Verification Required</b>\n\n" .
    "1) You must <b>join our channel</b>\n" .
    "2) Then <b>verify on website</b>\n\n" .
    "After that, all options will unlock ✅";
  sendMessage($chat_id, $text, inlineGateKeyboard($user_id, $verify_url));
}

// -------------- Referral logic --------------
function applyReferralIfAny($new_user_id, $start_param) {
  if (!$start_param) return;
  if (!ctype_digit($start_param)) return;
  $ref_id = (int)$start_param;
  if ($ref_id <= 0 || $ref_id === (int)$new_user_id) return;

  $new = userRow($new_user_id);
  if (!$new) return;

  // Only set referred_by once
  if (!empty($new["referred_by"])) return;

  // Ensure referrer exists
  $ref = userRow($ref_id);
  if (!$ref) return;

  // set referred_by
  db()->prepare("UPDATE users SET referred_by = ? WHERE id = ?")->execute([$ref_id, $new_user_id]);

  // add +1 point + referrals
  db()->prepare("UPDATE users SET points = points + 1, referrals = referrals + 1 WHERE id = ?")->execute([$ref_id]);
}

// -------------- State management --------------
function setState($user_id, $state = null, $pending_type = null) {
  db()->prepare("UPDATE users SET state = ?, pending_type = ? WHERE id = ?")->execute([$state, $pending_type, $user_id]);
}

function getWithdrawSettings() {
  $st = db()->query("SELECT jio_points, airtel_points FROM withdraw_settings WHERE id = 1");
  $row = $st->fetch(PDO::FETCH_ASSOC);
  if (!$row) return ["jio_points" => 5, "airtel_points" => 5];
  return $row;
}

function getRandomFileId($type) {
  // latest file (you can randomize if you want)
  $st = db()->prepare("SELECT file_id FROM files WHERE type = ? ORDER BY id DESC LIMIT 1");
  $st->execute([$type]);
  $row = $st->fetch(PDO::FETCH_ASSOC);
  return $row ? $row["file_id"] : null;
}

function logWithdrawal($user_id, $type, $file_id) {
  db()->prepare("INSERT INTO withdrawals (user_id, type, file_id) VALUES (?, ?, ?)")->execute([$user_id, $type, $file_id]);
}

function notifyAdmins($text) {
  $admins = array_values(array_filter(array_map('trim', explode(',', getenv("ADMIN_IDS") ?: ""))));
  foreach ($admins as $aid) {
    if ($aid) sendMessage($aid, $text);
  }
}

// =====================================================
// WEB VERIFY MODE (same index.php)
// =====================================================
if (isset($_GET["mode"]) && $_GET["mode"] === "verify") {
  $id = $_GET["id"] ?? "";
  $t  = $_GET["t"] ?? "";

  $id_ok = ctype_digit($id);
  if (!$id_ok) { http_response_code(400); die("Invalid id"); }

  $u = userRow((int)$id);
  if (!$u || !$u["verify_token"] || !hash_equals($u["verify_token"], $t)) {
    http_response_code(403);
    die("Invalid or expired token.");
  }

  if ($_SERVER["REQUEST_METHOD"] === "POST") {
    db()->prepare("UPDATE users SET is_verified = TRUE WHERE id = ?")->execute([(int)$id]);
    ?>
    <!doctype html>
    <html>
    <head>
      <meta charset="utf-8">
      <meta name="viewport" content="width=device-width,initial-scale=1">
      <title>Verified</title>
      <style>
        body{margin:0;min-height:100vh;display:flex;align-items:center;justify-content:center;font-family:system-ui,Arial;background:linear-gradient(135deg,#0ea5e9,#8b5cf6);}
        .card{background:#fff;border-radius:18px;padding:28px 22px;max-width:420px;width:92%;box-shadow:0 18px 50px rgba(0,0,0,.25);text-align:center}
        .tick{width:74px;height:74px;border-radius:999px;margin:0 auto 14px;background:#22c55e;display:flex;align-items:center;justify-content:center;color:#fff;font-size:40px}
        h1{margin:0 0 8px;font-size:22px}
        p{margin:0;color:#334155;line-height:1.4}
        .hint{margin-top:14px;font-size:14px;color:#64748b}
      </style>
    </head>
    <body>
      <div class="card">
        <div class="tick">✓</div>
        <h1>Verified Successfully</h1>
        <p>Your verification is complete. Go back to Telegram and tap <b>Check Verification</b>.</p>
        <div class="hint">You can close this page now.</div>
      </div>
    </body>
    </html>
    <?php
    exit;
  }

  ?>
  <!doctype html>
  <html>
  <head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width,initial-scale=1">
    <title>Verify</title>
    <style>
      body{margin:0;min-height:100vh;display:flex;align-items:center;justify-content:center;font-family:system-ui,Arial;background:radial-gradient(circle at 20% 10%, #38bdf8, transparent 45%),radial-gradient(circle at 80% 90%, #a78bfa, transparent 45%),linear-gradient(135deg,#0ea5e9,#8b5cf6);}
      .card{background:rgba(255,255,255,.94);backdrop-filter:blur(10px);border-radius:20px;padding:26px 20px;max-width:440px;width:92%;box-shadow:0 18px 50px rgba(0,0,0,.25)}
      h1{margin:0 0 8px;font-size:22px;color:#0f172a}
      p{margin:0 0 16px;color:#334155;line-height:1.5}
      .btn{width:100%;padding:14px 16px;border:none;border-radius:14px;background:#0f172a;color:#fff;font-size:16px;font-weight:700;cursor:pointer}
      .sub{margin-top:10px;font-size:13px;color:#64748b;text-align:center}
      .badge{display:inline-block;padding:6px 10px;border-radius:999px;background:#e2e8f0;color:#0f172a;font-size:12px;margin-bottom:10px}
    </style>
  </head>
  <body>
    <div class="card">
      <div class="badge">Secure Verification</div>
      <h1>Verify your account</h1>
      <p>Tap the button below to complete verification. After success, return to Telegram and press <b>Check Verification</b>.</p>
      <form method="POST">
        <button class="btn" type="submit">✅ Verify Now</button>
      </form>
      <div class="sub">If the button doesn’t work, refresh and try again.</div>
    </div>
  </body>
  </html>
  <?php
  exit;
}

// =====================================================
// TELEGRAM WEBHOOK HANDLER
// =====================================================
$update = json_decode(file_get_contents("php://input"), true);
if (!$update) { echo "OK"; exit; }

// Handle callback query
if (isset($update["callback_query"])) {
  $cq = $update["callback_query"];
  $cq_id = $cq["id"];
  $from = $cq["from"];
  $user_id = $from["id"];
  $chat_id = $cq["message"]["chat"]["id"];
  $data = $cq["data"] ?? "";

  ensureUser($user_id, $from["username"] ?? null);

  if ($data === "check_gate") {
    [$ok, $joined, $verified] = gatePassed($user_id);

    if (!$joined) {
      answerCallbackQuery($cq_id, "❌ Please join the channel first.", true);
      showGateMessage($chat_id, $user_id);
      exit;
    }
    if (!$verified) {
      answerCallbackQuery($cq_id, "❌ Please verify on website first.", true);
      showGateMessage($chat_id, $user_id);
      exit;
    }

    answerCallbackQuery($cq_id, "✅ Verified! Menu unlocked.", false);
    sendMessage($chat_id, "✅ Access unlocked! Choose an option:", mainMenuKeyboard(isAdmin($user_id)));
    exit;
  }

  answerCallbackQuery($cq_id, "Done.");
  exit;
}

// Handle messages
$message = $update["message"] ?? null;
if (!$message) { echo "OK"; exit; }

$chat_id = $message["chat"]["id"];
$user_id = $message["from"]["id"];
$username = $message["from"]["username"] ?? null;
$text = $message["text"] ?? "";
$document = $message["document"] ?? null;

ensureUser($user_id, $username);

// /start referral param
if (isset($message["text"]) && preg_match('~^/start(?:\s+(\S+))?~', $message["text"], $m)) {
  $param = $m[1] ?? "";
  applyReferralIfAny($user_id, $param);

  // Show gate first always
  [$ok, $joined, $verified] = gatePassed($user_id);
  if (!$joined || !$verified) {
    showGateMessage($chat_id, $user_id);
    echo "OK"; exit;
  }

  sendMessage($chat_id, "✅ Welcome! Use the menu below:", mainMenuKeyboard(isAdmin($user_id)));
  echo "OK"; exit;
}

// Gate check for every action (lock options until both done)
[$ok, $joined, $verified] = gatePassed($user_id);
if (!$ok) {
  showGateMessage($chat_id, $user_id);
  echo "OK"; exit;
}

// Load user state
$u = userRow($user_id);
$state = $u["state"] ?? null;
$pending_type = $u["pending_type"] ?? null;

// Admin: receiving file upload after "Add File"
if ($document && isAdmin($user_id) && $state === "await_file" && in_array($pending_type, ["jio","airtel"], true)) {
  $file_id = $document["file_id"] ?? null;
  if ($file_id) {
    db()->prepare("INSERT INTO files (type, file_id) VALUES (?, ?)")->execute([$pending_type, $file_id]);
    setState($user_id, null, null);
    sendMessage($chat_id, "✅ File saved for <b>" . strtoupper($pending_type) . "</b>.", adminMenuKeyboard());
  } else {
    sendMessage($chat_id, "❌ Could not read file_id. Please send the file again.");
  }
  echo "OK"; exit;
}

// Admin: changing withdraw points step
if (isAdmin($user_id) && $state === "await_points_jio" && isset($message["text"])) {
  $val = trim($text);
  if (!ctype_digit($val) || (int)$val < 0) {
    sendMessage($chat_id, "❌ Send a valid number for Jio points.");
    echo "OK"; exit;
  }
  db()->prepare("UPDATE withdraw_settings SET jio_points = ? WHERE id = 1")->execute([(int)$val]);
  setState($user_id, "await_points_airtel", null);
  sendMessage($chat_id, "✅ Jio points updated.\nNow send <b>Airtel</b> withdraw points (number):");
  echo "OK"; exit;
}

if (isAdmin($user_id) && $state === "await_points_airtel" && isset($message["text"])) {
  $val = trim($text);
  if (!ctype_digit($val) || (int)$val < 0) {
    sendMessage($chat_id, "❌ Send a valid number for Airtel points.");
    echo "OK"; exit;
  }
  db()->prepare("UPDATE withdraw_settings SET airtel_points = ? WHERE id = 1")->execute([(int)$val]);
  setState($user_id, null, null);
  sendMessage($chat_id, "✅ Airtel points updated.\n\nAdmin menu:", adminMenuKeyboard());
  echo "OK"; exit;
}

// ---------------- Menu handling ----------------
$is_admin = isAdmin($user_id);

if ($text === "📊 Stats") {
  $u = userRow($user_id);
  sendMessage(
    $chat_id,
    "📊 <b>Your Stats</b>\n\n" .
    "⭐ Points: <b>{$u['points']}</b>\n" .
    "👥 Referrals: <b>{$u['referrals']}</b>\n",
    mainMenuKeyboard($is_admin)
  );
  echo "OK"; exit;
}

if ($text === "🔗 Referral Link") {
  $bot_username = tg("getMe")["result"]["username"] ?? "YOUR_BOT";
  $link = "https://t.me/{$bot_username}?start={$user_id}";
  sendMessage(
    $chat_id,
    "🔗 <b>Your Referral Link</b>\n\n" .
    "$link\n\n" .
    "Invite friends using this link.\n1 Referral = 1 Point ✅",
    mainMenuKeyboard($is_admin)
  );
  echo "OK"; exit;
}

if ($text === "💰 Withdraw") {
  sendMessage($chat_id, "Choose withdraw type:", withdrawKeyboard());
  echo "OK"; exit;
}

if ($text === "⬅ Back") {
  if ($is_admin) {
    sendMessage($chat_id, "Main menu:", mainMenuKeyboard(true));
  } else {
    sendMessage($chat_id, "Main menu:", mainMenuKeyboard(false));
  }
  echo "OK"; exit;
}

// Withdraw selection
if ($text === "📶 Jio" || $text === "📡 Airtel") {
  $type = ($text === "📶 Jio") ? "jio" : "airtel";
  $settings = getWithdrawSettings();
  $need = ($type === "jio") ? (int)$settings["jio_points"] : (int)$settings["airtel_points"];

  $u = userRow($user_id);
  if ((int)$u["points"] < $need) {
    sendMessage($chat_id, "❌ Not enough points.\nRequired: <b>$need</b>\nYour points: <b>{$u['points']}</b>", mainMenuKeyboard($is_admin));
    echo "OK"; exit;
  }

  $file_id = getRandomFileId($type);
  if (!$file_id) {
    sendMessage($chat_id, "❌ No file available for " . strtoupper($type) . " right now. Please try later.", mainMenuKeyboard($is_admin));
    echo "OK"; exit;
  }

  // Deduct points + log
  db()->prepare("UPDATE users SET points = points - ? WHERE id = ?")->execute([$need, $user_id]);
  logWithdrawal($user_id, $type, $file_id);

  // Send file
  sendDocument($chat_id, $file_id, "✅ Here is your " . strtoupper($type) . " file.\nPoints deducted: $need");

  // Notify admins
  $uname = $u["username"] ? "@".$u["username"] : "(no username)";
  notifyAdmins(
    "🚨 <b>New Withdrawal</b>\n\n" .
    "User: $uname\n" .
    "ID: <code>$user_id</code>\n" .
    "Type: <b>" . strtoupper($type) . "</b>\n" .
    "Points Deducted: <b>$need</b>"
  );

  sendMessage($chat_id, "✅ Withdrawal successful!", mainMenuKeyboard($is_admin));
  echo "OK"; exit;
}

// Admin panel entry
if ($text === "🛠 Admin Panel") {
  if (!$is_admin) {
    sendMessage($chat_id, "❌ You are not admin.");
    echo "OK"; exit;
  }
  sendMessage($chat_id, "🛠 <b>Admin Panel</b>", adminMenuKeyboard());
  echo "OK"; exit;
}

// Admin: Add File
if ($text === "📁 Add File") {
  if (!$is_admin) { sendMessage($chat_id, "❌ Not admin."); echo "OK"; exit; }
  $kb = [
    "keyboard" => [
      ["📶 Add Jio File", "📡 Add Airtel File"],
      ["⬅ Back"]
    ],
    "resize_keyboard" => true
  ];
  sendMessage($chat_id, "Choose file type to add:", $kb);
  echo "OK"; exit;
}

if ($is_admin && ($text === "📶 Add Jio File" || $text === "📡 Add Airtel File")) {
  $type = ($text === "📶 Add Jio File") ? "jio" : "airtel";
  setState($user_id, "await_file", $type);
  sendMessage($chat_id, "Now send the <b>" . strtoupper($type) . "</b> file as a document.");
  echo "OK"; exit;
}

// Admin: Change Withdraw Points
if ($text === "⚙ Change Withdraw Points") {
  if (!$is_admin) { sendMessage($chat_id, "❌ Not admin."); echo "OK"; exit; }
  $settings = getWithdrawSettings();
  setState($user_id, "await_points_jio", null);
  sendMessage(
    $chat_id,
    "Current settings:\n" .
    "📶 Jio: <b>{$settings['jio_points']}</b>\n" .
    "📡 Airtel: <b>{$settings['airtel_points']}</b>\n\n" .
    "Send new <b>Jio</b> withdraw points (number):"
  );
  echo "OK"; exit;
}

// Admin: Redeems Log
if ($text === "📜 Redeems Log") {
  if (!$is_admin) { sendMessage($chat_id, "❌ Not admin."); echo "OK"; exit; }

  $st = db()->query("
    SELECT w.created_at, w.user_id, w.type, u.username
    FROM withdrawals w
    LEFT JOIN users u ON u.id = w.user_id
    ORDER BY w.id DESC
    LIMIT 10
  ");
  $rows = $st->fetchAll(PDO::FETCH_ASSOC);

  if (!$rows) {
    sendMessage($chat_id, "No withdrawals yet.", adminMenuKeyboard());
    echo "OK"; exit;
  }

  $out = "📜 <b>Last 10 Withdrawals</b>\n\n";
  $i = 1;
  foreach ($rows as $r) {
    $uname = $r["username"] ? "@".$r["username"] : "(no username)";
    $type = strtoupper($r["type"]);
    $time = $r["created_at"];
    $uid  = $r["user_id"];
    $out .= "{$i}) <b>$type</b> — $uname — <code>$uid</code>\n🕒 $time\n\n";
    $i++;
  }
  sendMessage($chat_id, $out, adminMenuKeyboard());
  echo "OK"; exit;
}

// Default fallback
sendMessage($chat_id, "Choose an option from the menu 👇", mainMenuKeyboard($is_admin));
echo "OK";
