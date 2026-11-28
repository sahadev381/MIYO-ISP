<?php
/*
 * chat_api.php — Smart ISP Assistant (No API key needed — 100% free)
 * Uses rule-based NLP with customer account data to answer questions.
 */
session_start();
header('Content-Type: application/json');

if (!isset($_SESSION['customer_id'])) {
    echo json_encode(['error' => 'Unauthorized']); exit;
}

include '../user-config.php';

/* ── The AI Assistant switch ────────────────────────────────────────────────
   Settings -> AI Assistant can switch the assistant off. The switch used
   to exist only on that page — it hid nothing. The button is now hidden
   when it is off, but a customer who had the panel open when an
   administrator switched it off could still keep asking, so the endpoint
   checks it too. */
$ai_on = true;
$ai_q  = $conn->query("SELECT config_value FROM system_config WHERE config_key='ai_enabled' LIMIT 1");
if ($ai_q && $ai_q->num_rows) {
    $ai_on = (($ai_q->fetch_assoc()['config_value'] ?? '1') === '1');
}
if (!$ai_on) {
    echo json_encode(['error' => 'The assistant is currently unavailable. Please contact support.']);
    exit;
}

$body    = json_decode(file_get_contents('php://input'), true);
$message = strtolower(trim($body['message'] ?? ''));
$raw_msg = trim($body['message'] ?? '');

if (!$raw_msg) { echo json_encode(['error' => 'Empty message.']); exit; }

/* ── Load customer context ── */
$cid = (int)$_SESSION['customer_id'];
$cu  = $conn->query("
    SELECT c.*, p.name plan_name, p.speed, p.price, p.validity,
           b.name branch_name
    FROM customers c
    LEFT JOIN plans    p ON c.plan_id    = p.id
    LEFT JOIN branches b ON c.branch_id  = b.id
    WHERE c.id = $cid LIMIT 1
")->fetch_assoc();

$u          = $conn->real_escape_string($cu['username'] ?? '');
$expiry_ts  = $cu['expiry'] ? strtotime($cu['expiry']) : 0;
$today_ts   = strtotime(date('Y-m-d'));
$days_left  = $expiry_ts ? (int)ceil(($expiry_ts - $today_ts) / 86400) : 0;
$is_online  = !empty($conn->query("SELECT 1 FROM radacct WHERE username='$u' AND acctstoptime IS NULL LIMIT 1")->fetch_assoc());
$open_tk    = (int)$conn->query("SELECT COUNT(*) c FROM tickets WHERE customer_id=$cid AND status='Open'")->fetch_assoc()['c'];

$usage = $conn->query("
    SELECT ROUND(COALESCE(SUM(acctoutputoctets),0)/1073741824,2) dl,
           ROUND(COALESCE(SUM(acctinputoctets) ,0)/1073741824,2) ul,
           COUNT(*) sess
    FROM radacct WHERE username='$u'
    AND MONTH(acctstarttime)=MONTH(NOW()) AND YEAR(acctstarttime)=YEAR(NOW())
")->fetch_assoc();

$last_inv = $conn->query("SELECT * FROM invoices WHERE username='$u' ORDER BY id DESC LIMIT 1")->fetch_assoc();

$all_inv = $conn->query("SELECT COUNT(*) c, COALESCE(SUM(final_amount),0) total FROM invoices WHERE username='$u'")->fetch_assoc();

$session = $conn->query("SELECT acctstarttime, framedipaddress, TIMESTAMPDIFF(SECOND,acctstarttime,NOW()) dur FROM radacct WHERE username='$u' AND acctstoptime IS NULL LIMIT 1")->fetch_assoc();

$name      = $cu['full_name'] ?: $cu['username'];
$plan      = $cu['plan_name'] ?? 'N/A';
$speed     = $cu['speed']     ?? 'N/A';
$price     = $cu['price']     ?? 0;
$branch    = $cu['branch_name'] ?? 'N/A';
$wallet    = number_format($cu['wallet'] ?? 0);
$status    = $cu['status']    ?? 'unknown';
$expiry    = $cu['expiry']    ?? 'N/A';
$dl_gb     = $usage['dl']     ?? 0;
$ul_gb     = $usage['ul']     ?? 0;
$sessions  = $usage['sess']   ?? 0;
$grace_used = (int)($cu['grace_used'] ?? 0);
$grace_days = (int)($cu['grace_days_given'] ?? 0);

/* ── Helper: format duration ── */
function fmtDur($s) {
    $s=(int)$s; $h=floor($s/3600); $m=floor(($s%3600)/60);
    return $h ? "{$h}h {$m}m" : "{$m}m";
}

/* ── Keyword matcher ── */
function has($msg, $keywords) {
    foreach ($keywords as $kw)
        if (strpos($msg, $kw) !== false) return true;
    return false;
}

/* ── Build response ── */
$reply = null;

/* GREETING */
if (has($message, ['hello','hi','hey','good morning','good evening','good afternoon','namaste','namaskar','howdy','yo'])) {
    $greetings = [
        "Hello {$name}! 👋 I'm your ISP assistant. How can I help you today?",
        "Hi {$name}! Great to see you. What can I help you with?",
        "Hey {$name}! I'm here to help with your internet service. What's on your mind?",
    ];
    $reply = $greetings[array_rand($greetings)];
}

/* PLAN INFO */
elseif (has($message, ['plan','package','speed','bandwidth','mbps','subscription'])) {
    $reply = "📶 Your current plan:\n\n"
           . "- Plan: {$plan}\n"
           . "- Speed: {$speed}\n"
           . "- Price: Rs " . number_format($price) . "/month\n"
           . "- Branch: {$branch}\n\n"
           . "To upgrade your plan, please contact our support team.";
}

/* EXPIRY / RENEWAL */
elseif (has($message, ['expir','renew','expire','due','when','days left','validity','extend'])) {
    if ($days_left > 0) {
        $urgency = $days_left <= 3 ? " ⚠️ Renew soon!" : ($days_left <= 7 ? " Please renew before it expires." : "");
        $reply = "📅 Your account expires on **{$expiry}** ({$days_left} day" . ($days_left!=1?'s':'') . " remaining).{$urgency}\n\n"
               . "To renew, please contact our office or your ISP representative.";
    } else {
        $reply = "⚠️ Your account **expired on {$expiry}**. Please renew immediately to restore your service.\n\nContact our support team to renew.";
    }
}

/* CONNECTION STATUS */
elseif (has($message, ['online','offline','connected','connection','status','am i','internet working','is my'])) {
    if ($is_online && $session) {
        $ip  = $session['framedipaddress'] ?? 'N/A';
        $dur = fmtDur($session['dur']);
        $reply = "✅ You are **currently online!**\n\n"
               . "- IP Address: {$ip}\n"
               . "- Session duration: {$dur}\n"
               . "- Account status: " . ucfirst($status);
    } else {
        $reply = "⚫ Your device is currently **not connected** to our network.\n\n"
               . "Things to try:\n"
               . "- Restart your router (unplug for 10 seconds)\n"
               . "- Check the cable connections\n"
               . "- Make sure your account is active (expires: {$expiry})\n\n"
               . "If the problem continues, please open a support ticket.";
    }
}

/* USAGE */
elseif (has($message, ['usage','data','download','upload','used','consumed','quota','gb','traffic'])) {
    $total = round($dl_gb + $ul_gb, 2);
    $reply = "📊 Your usage this month:\n\n"
           . "- Download: {$dl_gb} GB\n"
           . "- Upload: {$ul_gb} GB\n"
           . "- Total: {$total} GB\n"
           . "- Sessions: {$sessions}\n\n"
           . "View full usage history in the Usage section of the portal.";
}

/* INVOICE / BILLING */
elseif (has($message, ['invoice','bill','payment','paid','amount','receipt','history','charge'])) {
    if ($last_inv) {
        $inv_status = $last_inv['status']       ?? 'N/A';
        $inv_amount = $last_inv['final_amount']  ?? $last_inv['amount'];
        $inv_date   = date('d M Y', strtotime($last_inv['created_at']));
        $inv_method = $last_inv['payment_method'] ?? 'N/A';
        $reply = "💳 Your last invoice:\n\n"
               . "- Date: {$inv_date}\n"
               . "- Amount: Rs " . number_format($inv_amount) . "\n"
               . "- Status: " . ucfirst($inv_status) . "\n"
               . "- Method: " . ucfirst($inv_method) . "\n"
               . "- Total invoices: " . ($all_inv['c'] ?? 0) . "\n\n"
               . "View all invoices in the Invoices section.";
    } else {
        $reply = "No invoices found for your account yet.";
    }
}

/* WALLET */
elseif (has($message, ['wallet','balance','credit','money'])) {
    $reply = "👛 Your wallet balance is **Rs {$wallet}**.\n\nContact our office to add credit to your wallet.";
}

/* SLOW INTERNET */
elseif (has($message, ['slow','lag','latency','ping','buffering','speed test','not fast','low speed','weak'])) {
    $reply = "🐢 Troubleshooting slow internet:\n\n"
           . "1. **Restart your router** — unplug, wait 10 seconds, plug back in\n"
           . "2. Check if other devices are also slow\n"
           . "3. Move closer to your router / check WiFi signal\n"
           . "4. Check if many devices are using the network at once\n"
           . "5. Run a speed test at fast.com or speedtest.net\n\n"
           . "Your plan speed is **{$speed}**. If the speed is consistently low, open a support ticket.";
}

/* NO INTERNET / DISCONNECTED */
elseif (has($message, ['no internet','not working','down','disconnected','cannot connect','cant connect','no connection','stopped working'])) {
    $reply = "🔌 Steps to fix no internet:\n\n"
           . "1. **Restart your router** — unplug power for 30 seconds\n"
           . "2. Check that all cables are firmly connected\n"
           . "3. Check the lights on your router/ONT box\n"
           . "4. Try connecting a different device\n"
           . "5. Check your account expiry: **{$expiry}** ({$days_left}d left)\n\n"
           . "Still not working? Open a support ticket and our team will help.";
}

/* WIFI */
elseif (has($message, ['wifi','wi-fi','wireless','password','ssid','network name','hotspot','wlan'])) {
    $wifi_ssid = $cu['wifi_ssid']     ?? null;
    $wifi_pass = $cu['wifi_password'] ?? null;
    if ($wifi_ssid || $wifi_pass) {
        $reply = "📡 Your WiFi details (saved in our system):\n\n"
               . ($wifi_ssid ? "- Network Name (SSID): **{$wifi_ssid}**\n" : '')
               . ($wifi_pass ? "- Password: **{$wifi_pass}**\n" : '')
               . "\nTo change your WiFi name or password, go to **My Router** in the portal.";
    } else {
        $reply = "📡 To manage your WiFi:\n\n"
               . "- Go to **My Router** in the portal to view and change WiFi settings\n"
               . "- Or check the sticker on your router/ONT device for the default WiFi password\n\n"
               . "You can also change it remotely from the portal if your router is supported.";
    }
}

/* ROUTER / REBOOT */
elseif (has($message, ['router','reboot','restart','reset','ont','onu','modem','device'])) {
    $reply = "🔄 Router help:\n\n"
           . "- To **restart**: Go to **My Router** in the portal → Restart Router button\n"
           . "- Or manually: Unplug the power cable, wait 30 seconds, plug back in\n"
           . "- To **change WiFi**: Go to **My Router** → WiFi Settings\n\n"
           . "⚠️ Do NOT factory reset unless instructed by support — it will erase all settings.";
}

/* TICKET / SUPPORT */
elseif (has($message, ['ticket','support','help','complaint','problem','issue','report','contact'])) {
    $open_str = $open_tk > 0 ? " You have **{$open_tk} open ticket" . ($open_tk>1?'s':'') . "**." : " You have no open tickets.";
    $reply = "🎫 Support tickets:{$open_str}\n\n"
           . "To create a new ticket:\n"
           . "- Click **New Ticket** in the sidebar\n"
           . "- Describe your issue clearly\n"
           . "- Our team typically responds within a few hours\n\n"
           . "View your tickets in the **Support Tickets** section.";
}

/* PASSWORD CHANGE */
elseif (has($message, ['password','change password','forgot','reset password','update password'])) {
    $reply = "🔑 To change your password:\n\n"
           . "Go to **Account → Change Password** in the sidebar.\n\n"
           . "You'll need your current password to set a new one. If you've forgotten it, contact our support team.";
}

/* GRACE PERIOD */
elseif (has($message, ['grace','extra day','extension','extend expiry','more time'])) {
    if ($grace_used && $grace_days > 0) {
        $reply = "⏰ You currently have **{$grace_days} grace day(s)** active on your account.\n\n"
               . "This was given to you as a temporary extension. The grace days will be deducted from your next renewal period.\n\n"
               . "Expiry with grace: **{$expiry}**";
    } else {
        $reply = "ℹ️ Grace days are extra days given by our team when you need a little more time before renewing.\n\n"
               . "To request a grace extension, please open a support ticket or contact our office.";
    }
}

/* PROFILE */
elseif (has($message, ['profile','my info','my details','account info','address','phone','email','name'])) {
    $reply = "👤 Your account details:\n\n"
           . "- Name: {$name}\n"
           . "- Username: " . $cu['username'] . "\n"
           . "- Phone: " . ($cu['phone'] ?: 'Not set') . "\n"
           . "- Email: " . ($cu['email'] ?: 'Not set') . "\n"
           . "- Address: " . ($cu['address'] ?: 'Not set') . "\n\n"
           . "To update your phone, email, or address, go to **Profile** in the sidebar.";
}

/* PRICE / COST */
elseif (has($message, ['price','cost','how much','monthly','rate','fee','charge'])) {
    $reply = "💰 Your plan pricing:\n\n"
           . "- Plan: {$plan}\n"
           . "- Monthly rate: Rs " . number_format($price) . "\n"
           . "- Speed: {$speed}\n\n"
           . "For information about other plans or upgrades, please contact our office.";
}

/* THANK YOU */
elseif (has($message, ['thank','thanks','thank you','thx','ty','appreciate'])) {
    $replies = [
        "You're welcome! 😊 Is there anything else I can help you with?",
        "Happy to help! Let me know if you need anything else.",
        "Anytime! Feel free to ask if you have more questions.",
    ];
    $reply = $replies[array_rand($replies)];
}

/* BYE */
elseif (has($message, ['bye','goodbye','see you','ciao','ok thanks','all good','that\'s all','that is all'])) {
    $reply = "Goodbye {$name}! 👋 Have a great day and enjoy your internet!";
}

/* ABOUT BOT */
elseif (has($message, ['who are you','what are you','are you ai','are you robot','are you human','bot','assistant'])) {
    $reply = "🤖 I'm your ISP virtual assistant! I can help you with:\n\n"
           . "- Account & plan information\n"
           . "- Checking your connection status\n"
           . "- Usage & billing queries\n"
           . "- WiFi & router help\n"
           . "- Creating support tickets\n\n"
           . "What would you like to know?";
}

/* NEPALI / LOCAL LANGUAGE BASIC */
elseif (has($message, ['maile','mero','tapai','hajur','ramro','thik','k xa','kxa','kasto'])) {
    $reply = "Namaste {$name}! 🙏\n\nI understand some Nepali but work best in English. How can I help you with your internet service?";
}

/* WHAT CAN YOU DO */
elseif (has($message, ['what can','help me','what do','feature','option','menu'])) {
    $reply = "Here's what I can help you with:\n\n"
           . "- 📶 **Plan & speed** details\n"
           . "- 📅 **Expiry & renewal** info\n"
           . "- ✅ **Connection status** check\n"
           . "- 📊 **Data usage** this month\n"
           . "- 💳 **Invoice & billing** history\n"
           . "- 🐢 **Slow internet** troubleshooting\n"
           . "- 📡 **WiFi** help\n"
           . "- 🎫 **Support ticket** help\n"
           . "- 👤 **Profile** details\n\n"
           . "Just type your question!";
}

/* CONTACT SUPPORT — the office's own phone/email from
   Settings → System Configuration. The assistant used to send customers
   to "our support team" without ever saying how to reach them. */
elseif (has($message, ['contact','talk to','speak to','human','agent','call','reach'])) {
    $lines = [];
    $sup_ph = trim($GLOBALS['__ISP_SETTINGS']['support_phone'] ?? '');
    $sup_em = trim($GLOBALS['__ISP_SETTINGS']['support_email'] ?? '');
    if ($sup_ph !== '') $lines[] = "- 📞 Phone: {$sup_ph}";
    if ($sup_em !== '') $lines[] = "- ✉️ Email: {$sup_em}";
    $lines[] = "- 🎫 Or open a support ticket from the portal — the team replies as soon as possible.";
    $reply = "☎️ You can reach our support team:\n\n" . implode("\n", $lines);
}

/* DEFAULT fallback */
else {
    $fallbacks = [
        "I'm not sure about that, but I can help with your plan, usage, billing, connection status, and WiFi. What would you like to know?",
        "Hmm, I didn't quite get that. Try asking about your plan, expiry, usage, or internet issues.",
        "I can help with account info, internet troubleshooting, and billing. Could you rephrase your question?",
    ];
    $reply = $fallbacks[array_rand($fallbacks)];
}

echo json_encode(['reply' => $reply]);
