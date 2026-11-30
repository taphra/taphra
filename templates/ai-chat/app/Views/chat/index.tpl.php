<?php if ($closed): ?>
<p>The chat is closed: set <code>CHAT_PASSWORD</code> (at least 12 characters) in <code>.env</code> or in the environment.</p>
<?php elseif (!$signedIn): ?>
<form method="post" action="/login" class="login">
    <?= $this->csrf() ?>
    <label for="password">Password</label>
    <input type="password" id="password" name="password" required autofocus autocomplete="current-password">
    <button type="submit">Sign in</button>
    <?php if ($failed): ?><p class="error" role="alert">Wrong password.</p><?php endif; ?>
</form>
<style>
.login { display: flex; flex-wrap: wrap; gap: .5rem; align-items: center; }
.login input { padding: .55rem .8rem; border: 1px solid #ccc; border-radius: 8px; font-size: 1rem; }
.login button { padding: .55rem 1.2rem; background: #1a1a2e; color: #fff; border: none; border-radius: 8px; cursor: pointer; }
.login .error { flex-basis: 100%; color: #b00020; margin: 0; }
</style>
<?php else: ?>
<div id="chat-box" aria-live="polite">
<?php foreach ($messages as $m): ?>
    <div class="msg <?= $m['role'] === 'user' ? 'user' : 'assistant' ?>"><?= e($m['content']) ?></div>
<?php endforeach; ?>
</div>

<form id="chat-form" autocomplete="off">
    <input type="text" id="message" name="message" placeholder="Type a message" aria-label="Message" required autofocus>
    <button type="button" id="clear-btn">Clear</button>
    <button type="submit" id="send-btn">Send</button>
</form>

<style>
#chat-box { display: flex; flex-direction: column; gap: .75rem; background: #fff; border: 1px solid #dde1e7; border-radius: 12px; padding: 1.25rem; min-height: 400px; max-height: 60vh; overflow-y: auto; }
.msg { max-width: 78%; padding: .6rem .9rem; border-radius: 10px; line-height: 1.5; white-space: pre-wrap; word-break: break-word; }
.msg.user { align-self: flex-end; background: #1a1a2e; color: #fff; }
.msg.assistant { align-self: flex-start; background: #eef1f6; color: #1a1a2e; }
.msg.streaming { opacity: .8; }
#chat-form { display: flex; gap: .5rem; margin-top: 1rem; }
#message { flex: 1; padding: .65rem 1rem; border: 1px solid #ccc; border-radius: 8px; font-size: 1rem; }
#chat-form button { padding: .65rem 1.2rem; border-radius: 8px; cursor: pointer; font-size: 1rem; }
#send-btn { background: #1a1a2e; color: #fff; border: none; }
#send-btn:disabled { opacity: .5; cursor: default; }
#clear-btn { background: transparent; border: 1px solid #ccc; color: #555; }
</style>

<script>
(function () {
    const box   = document.getElementById('chat-box');
    const form  = document.getElementById('chat-form');
    const input = document.getElementById('message');
    const send  = document.getElementById('send-btn');
    const token = document.querySelector('meta[name="csrf-token"]').content;

    function bubble(role, text) {
        const el = document.createElement('div');
        el.className = 'msg ' + role;
        el.textContent = text;
        box.appendChild(el);
        box.scrollTop = box.scrollHeight;
        return el;
    }

    function post(url, data) {
        return fetch(url, {
            method: 'POST',
            headers: { 'X-CSRF-Token': token, 'Content-Type': 'application/x-www-form-urlencoded' },
            body: new URLSearchParams(data),
        });
    }

    // The reply arrives as Server-Sent Events: data: {"chunk": "..."} lines,
    // data: {"error": "..."} on failure, then data: [DONE].
    form.addEventListener('submit', async function (e) {
        e.preventDefault();
        const text = input.value.trim();
        if (!text) return;
        bubble('user', text);
        input.value = '';
        send.disabled = true;
        const reply = bubble('assistant streaming', '...');
        let full = '';
        try {
            const res = await post('/chat/stream', { message: text });
            if (!res.ok) {
                const body = await res.json().catch(() => ({}));
                throw new Error(body.error || 'Error ' + res.status);
            }
            const reader = res.body.getReader();
            const decoder = new TextDecoder();
            let buffer = '';
            for (;;) {
                const { done, value } = await reader.read();
                if (done) break;
                buffer += decoder.decode(value, { stream: true });
                const lines = buffer.split('\n');
                buffer = lines.pop();
                for (const line of lines) {
                    if (!line.startsWith('data: ') || line === 'data: [DONE]') continue;
                    const data = JSON.parse(line.slice(6));
                    if (data.error) throw new Error(data.error);
                    if (data.chunk !== undefined) {
                        full += data.chunk;
                        reply.textContent = full;
                        box.scrollTop = box.scrollHeight;
                    }
                }
            }
        } catch (err) {
            reply.textContent = full + (full ? '\n' : '') + err.message;
        }
        reply.classList.remove('streaming');
        send.disabled = false;
        input.focus();
    });

    document.getElementById('clear-btn').addEventListener('click', async function () {
        const res = await post('/chat/clear', {});
        if (res.ok) box.textContent = '';
    });
})();
</script>
<?php endif; ?>
