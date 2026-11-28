/* ═══════════════════════════════════════
   ISP AI CHAT WIDGET
   Loaded at bottom of every customer page
═══════════════════════════════════════ */
var _chat = {
    open:     false,
    msgs:     [],
    typing:   false,
    unread:   0,
    welcomed: false
};

function toggleChat() {
    _chat.open = !_chat.open;
    var win  = document.getElementById('aiChatWin');
    var icon = document.getElementById('aiChatIcon');
    if (!win || !icon) return;
    if (_chat.open) {
        win.style.display = 'flex';
        icon.className = 'fa fa-xmark';
        _chat.unread = 0;
        chatBadge();
        if (!_chat.welcomed) chatWelcome();
        setTimeout(function(){
            var inp = document.getElementById('aiInput');
            if (inp) inp.focus();
        }, 100);
    } else {
        win.style.display = 'none';
        icon.className = 'fa fa-robot';
    }
}

function chatWelcome() {
    _chat.welcomed = true;
    /* The greeting is whatever the administrator wrote in
       Settings -> AI Assistant; the fallback is the old hard-coded one. */
    var g = window.AI_GREETING || "👋 Hi! I'm your ISP Assistant. How can I help you today?";
    chatAddBot(g);
}

function chatAddBot(text) {
    chatRemoveTyping();
    var msgs = document.getElementById('aiMessages');
    if (!msgs) return;
    var d = document.createElement('div');
    d.className = 'ai-msg bot';
    d.innerHTML = '<div class="ai-msg-av"><i class="fa fa-robot"></i></div>'
                + '<div class="ai-msg-bubble">' + chatEsc(text) + '</div>';
    msgs.appendChild(d);
    chatScroll();
    if (!_chat.open) { _chat.unread++; chatBadge(); }
}

function chatAddUser(text) {
    var msgs = document.getElementById('aiMessages');
    if (!msgs) return;
    var d = document.createElement('div');
    d.className = 'ai-msg user';
    d.innerHTML = '<div class="ai-msg-bubble">' + chatEsc(text) + '</div>'
                + '<div class="ai-msg-av"><i class="fa fa-user"></i></div>';
    msgs.appendChild(d);
    chatScroll();
}

function chatShowTyping() {
    chatRemoveTyping();
    var msgs = document.getElementById('aiMessages');
    if (!msgs) return;
    var d = document.createElement('div');
    d.className = 'ai-msg bot';
    d.id = 'aiTypingRow';
    d.innerHTML = '<div class="ai-msg-av"><i class="fa fa-robot"></i></div>'
                + '<div class="ai-msg-bubble"><div class="ai-dots">'
                + '<div class="ai-dot"></div><div class="ai-dot"></div><div class="ai-dot"></div>'
                + '</div></div>';
    msgs.appendChild(d);
    chatScroll();
}

function chatRemoveTyping() {
    var t = document.getElementById('aiTypingRow');
    if (t) t.remove();
}

function chatScroll() {
    var m = document.getElementById('aiMessages');
    if (m) m.scrollTop = m.scrollHeight;
}

function chatBadge() {
    var b = document.getElementById('aiBadge');
    if (!b) return;
    if (_chat.unread > 0) {
        b.textContent = _chat.unread > 9 ? '9+' : _chat.unread;
        b.classList.add('show');
    } else {
        b.textContent = '';
        b.classList.remove('show');
    }
}

function chatEsc(s) {
    return String(s)
        .replace(/&/g,'&amp;')
        .replace(/</g,'&lt;')
        .replace(/>/g,'&gt;')
        .replace(/\n/g,'<br>');
}

function sendMessage() {
    var inp = document.getElementById('aiInput');
    if (!inp) return;
    var text = inp.value.trim();
    if (!text || _chat.typing) return;

    inp.value = '';
    inp.style.height = '';
    var qb = document.getElementById('aiQuickBtns');
    if (qb) qb.style.display = 'none';

    chatAddUser(text);
    _chat.msgs.push({ role: 'user', content: text });
    _chat.typing = true;
    var btn = document.getElementById('aiSendBtn');
    if (btn) btn.disabled = true;
    chatShowTyping();

    fetch('chat_api.php', {
        method:  'POST',
        headers: { 'Content-Type': 'application/json' },
        body:    JSON.stringify({ message: text, messages: _chat.msgs.slice(-10) })
    })
    .then(function(r) { return r.json(); })
    .then(function(d) {
        _chat.typing = false;
        if (btn) btn.disabled = false;
        if (d.error) {
            chatAddBot('⚠️ ' + d.error);
        } else {
            chatAddBot(d.reply);
            _chat.msgs.push({ role: 'assistant', content: d.reply });
            if (_chat.msgs.length > 20) _chat.msgs = _chat.msgs.slice(-20);
        }
    })
    .catch(function() {
        _chat.typing = false;
        if (btn) btn.disabled = false;
        chatRemoveTyping();
        chatAddBot('⚠️ Connection error. Please try again.');
    });
}

function sendQuick(text) {
    var inp = document.getElementById('aiInput');
    if (inp) inp.value = text;
    sendMessage();
}

/* Auto-resize textarea */
document.addEventListener('DOMContentLoaded', function() {
    var inp = document.getElementById('aiInput');
    if (inp) {
        inp.addEventListener('input', function() {
            this.style.height = '';
            this.style.height = Math.min(this.scrollHeight, 80) + 'px';
        });
        inp.addEventListener('keydown', function(e) {
            if (e.key === 'Enter' && !e.shiftKey) {
                e.preventDefault();
                sendMessage();
            }
        });
    }
});
