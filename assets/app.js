const APP_TITLE = 'PulseLink';
const IDENTITY_SYNC_INTERVAL_MS = 15000;
const TAB_SESSION_STORAGE_KEY = 'pulselink_tab_session_key';
const TAB_SESSION_HEADER = 'X-PulseLink-Tab-Session';

const state = {
    user: null,
    contacts: [],
    requests: [],
    activeContactId: '',
    messages: [],
    pendingAttachment: null,
    authMode: 'login',
    activeSidebarTab: 'chats',
    pollTimer: null,
    addLookupResult: null,
    pulseSearchDebounce: null,
    messageIds: new Set(),
    lastIdentityCheckAt: 0,
};

const els = {
    accountName: document.getElementById('accountName'),
    accountPulse: document.getElementById('accountPulse'),
    openSettingsBtn: document.getElementById('openSettingsBtn'),
    logoutBtn: document.getElementById('logoutBtn'),

    contactSearchInput: document.getElementById('contactSearchInput'),
    openAddModalBtn: document.getElementById('openAddModalBtn'),
    tabChatsBtn: document.getElementById('tabChatsBtn'),
    tabRequestsBtn: document.getElementById('tabRequestsBtn'),
    requestBadge: document.getElementById('requestBadge'),
    chatList: document.getElementById('chatList'),
    requestList: document.getElementById('requestList'),

    chatHeader: document.getElementById('chatHeader'),
    messageList: document.getElementById('messageList'),
    messageForm: document.getElementById('messageForm'),
    attachmentInput: document.getElementById('attachmentInput'),
    attachBtn: document.getElementById('attachBtn'),
    messageInput: document.getElementById('messageInput'),
    sendBtn: document.getElementById('sendBtn'),
    attachmentLine: document.getElementById('attachmentLine'),
    statusLine: document.getElementById('statusLine'),

    settingsPanel: document.getElementById('settingsPanel'),
    profileForm: document.getElementById('profileForm'),
    profileDisplayNameInput: document.getElementById('profileDisplayNameInput'),
    profilePulseId: document.getElementById('profilePulseId'),
    copyPulseIdBtn: document.getElementById('copyPulseIdBtn'),
    profileEmail: document.getElementById('profileEmail'),
    profileStatus: document.getElementById('profileStatus'),

    addContactModal: document.getElementById('addContactModal'),
    closeAddModalBtn: document.getElementById('closeAddModalBtn'),
    pulseIdInput: document.getElementById('pulseIdInput'),
    addContactResult: document.getElementById('addContactResult'),
    sendContactRequestBtn: document.getElementById('sendContactRequestBtn'),

    authPanel: document.getElementById('authPanel'),
    authTabs: document.getElementById('authTabs'),
    showLoginBtn: document.getElementById('showLoginBtn'),
    showRegisterBtn: document.getElementById('showRegisterBtn'),
    loginForm: document.getElementById('loginForm'),
    registerForm: document.getElementById('registerForm'),
    verifyForm: document.getElementById('verifyForm'),
    resendCodeBtn: document.getElementById('resendCodeBtn'),
    authStatus: document.getElementById('authStatus'),

    chatItemTemplate: document.getElementById('chatItemTemplate'),
    requestItemTemplate: document.getElementById('requestItemTemplate'),
    messageTemplate: document.getElementById('messageTemplate'),
};

function setStatus(text) {
    els.statusLine.textContent = text;
}

function setAuthStatus(text) {
    els.authStatus.textContent = text;
}

function setProfileStatus(text) {
    els.profileStatus.textContent = text;
}

function resetConversationState() {
    state.contacts = [];
    state.requests = [];
    state.messages = [];
    state.messageIds = new Set();
    state.activeContactId = '';
    state.pendingAttachment = null;
    state.addLookupResult = null;

    renderContacts();
    renderRequests();
    renderChatHeader();
    renderMessages();
    renderAttachmentLine();
    updateUnreadTitle();
}

function formatTime(unixSeconds) {
    if (!unixSeconds) return '';
    return new Date(unixSeconds * 1000).toLocaleTimeString([], {
        hour: '2-digit',
        minute: '2-digit',
    });
}

function formatLastSeen(unixSeconds) {
    if (!unixSeconds) return 'last seen unavailable';
    return `Last seen ${new Date(unixSeconds * 1000).toLocaleString()}`;
}

function initials(name) {
    const parts = String(name || '').trim().split(/\s+/).filter(Boolean);
    if (parts.length === 0) return 'U';
    if (parts.length === 1) return parts[0].slice(0, 1).toUpperCase();
    return (parts[0].slice(0, 1) + parts[1].slice(0, 1)).toUpperCase();
}

function getOrCreateTabSessionKey() {
    try {
        const existing = window.sessionStorage.getItem(TAB_SESSION_STORAGE_KEY) || '';
        if (/^[A-Za-z0-9_-]{20,120}$/.test(existing)) {
            return existing;
        }

        const created = `tab_${Date.now().toString(36)}_${Math.random().toString(36).slice(2, 14)}`;
        window.sessionStorage.setItem(TAB_SESSION_STORAGE_KEY, created);
        return created;
    } catch (_) {
        return '';
    }
}

const TAB_SESSION_KEY = getOrCreateTabSessionKey();

async function apiRequest(method, path, { params, body, formData } = {}) {
    const url = new URL(path, window.location.href);
    if (params) {
        for (const [k, v] of Object.entries(params)) {
            if (v !== null && v !== undefined && String(v) !== '') {
                url.searchParams.set(k, String(v));
            }
        }
    }

    const headers = { Accept: 'application/json' };
    if (TAB_SESSION_KEY) {
        headers[TAB_SESSION_HEADER] = TAB_SESSION_KEY;
    }
    const options = { method, headers };

    if (formData) {
        options.body = formData;
    } else if (body !== undefined) {
        headers['Content-Type'] = 'application/json';
        options.body = JSON.stringify(body);
    }

    const response = await fetch(url, options);
    const payload = await response.json().catch(() => ({ ok: false, error: 'Invalid server response.' }));

    if (!response.ok || !payload.ok) {
        const err = new Error(payload.error || `Request failed (${response.status})`);
        err.status = response.status;
        throw err;
    }

    return payload.data;
}

const apiGet = (path, params) => apiRequest('GET', path, { params });
const apiPost = (path, body) => apiRequest('POST', path, { body });
const apiPostForm = (path, formData) => apiRequest('POST', path, { formData });

function setAuthMode(mode) {
    state.authMode = mode;
    const login = mode === 'login';
    const register = mode === 'register';
    const verify = mode === 'verify';

    els.authTabs.classList.toggle('hidden', verify);
    els.showLoginBtn.classList.toggle('active', login);
    els.showRegisterBtn.classList.toggle('active', register);
    els.loginForm.classList.toggle('hidden', !login);
    els.registerForm.classList.toggle('hidden', !register);
    els.verifyForm.classList.toggle('hidden', !verify);
}

function showAuthPanel() {
    els.authPanel.classList.remove('hidden');
}

function hideAuthPanel() {
    els.authPanel.classList.add('hidden');
}

function setSidebarTab(tab) {
    state.activeSidebarTab = tab;
    const chats = tab === 'chats';
    els.tabChatsBtn.classList.toggle('active', chats);
    els.tabRequestsBtn.classList.toggle('active', !chats);
    els.chatList.classList.toggle('hidden', !chats);
    els.requestList.classList.toggle('hidden', chats);
}

function setSettingsVisible(visible) {
    els.settingsPanel.classList.toggle('hidden', !visible);
}

function setCurrentUser(user) {
    state.user = user;
    if (!user) {
        els.accountName.textContent = 'Guest';
        els.accountPulse.textContent = 'Not signed in';
        els.logoutBtn.hidden = true;
        els.openSettingsBtn.hidden = true;
        els.profileDisplayNameInput.value = '';
        els.profilePulseId.value = '';
        els.profileEmail.value = '';
        return;
    }

    els.accountName.textContent = user.display_name;
    els.accountPulse.textContent = user.pulse_id;
    els.logoutBtn.hidden = false;
    els.openSettingsBtn.hidden = false;

    els.profileDisplayNameInput.value = user.display_name;
    els.profilePulseId.value = user.pulse_id;
    els.profileEmail.value = user.email;
}

function updateUnreadTitle() {
    const unreadChats = state.contacts.reduce((sum, c) => sum + (c.unread_count || 0), 0);
    const unread = unreadChats + state.requests.length;
    document.title = unread > 0 ? `(${unread}) ${APP_TITLE}` : APP_TITLE;
}

function renderAttachmentLine() {
    if (!state.pendingAttachment) {
        els.attachmentLine.classList.add('hidden');
        els.attachmentLine.textContent = '';
        return;
    }

    els.attachmentLine.classList.remove('hidden');
    const kb = Math.max(1, Math.round(state.pendingAttachment.size / 1024));
    els.attachmentLine.textContent = `Attachment ready: ${state.pendingAttachment.name} (${kb} KB)`;
}

function renderContacts() {
    const filter = els.contactSearchInput.value.trim().toLowerCase();
    els.chatList.innerHTML = '';

    const filtered = state.contacts.filter((contact) => {
        if (!filter) return true;
        const haystack = `${contact.display_name} ${contact.pulse_id}`.toLowerCase();
        return haystack.includes(filter);
    });

    if (filtered.length === 0) {
        const p = document.createElement('p');
        p.className = 'muted-line';
        p.textContent = state.contacts.length === 0
            ? 'No contacts yet. Use + to add by Pulse ID.'
            : 'No contacts match your search.';
        els.chatList.append(p);
        return;
    }

    filtered.forEach((contact) => {
        const node = els.chatItemTemplate.content.firstElementChild.cloneNode(true);
        const avatar = node.querySelector('.avatar');
        avatar.textContent = initials(contact.display_name);
        avatar.style.background = contact.avatar_color;

        node.querySelector('.name').textContent = contact.display_name;
        node.querySelector('.preview').textContent = contact.last_message?.text || contact.pulse_id;
        node.querySelector('.time').textContent = formatTime(contact.last_message?.timestamp || 0);

        const unreadEl = node.querySelector('.unread');
        const unread = Number(contact.unread_count || 0);
        unreadEl.textContent = String(unread);
        unreadEl.classList.toggle('hidden', unread <= 0);

        if (contact.id === state.activeContactId) {
            node.classList.add('active');
        }

        node.addEventListener('click', async () => {
            if (state.activeContactId === contact.id) return;
            state.activeContactId = contact.id;
            state.messages = [];
            state.messageIds = new Set();
            renderContacts();
            renderChatHeader();
            await refreshMessages({ force: true });
        });

        els.chatList.append(node);
    });
}

function renderRequests() {
    els.requestList.innerHTML = '';
    els.requestBadge.textContent = String(state.requests.length);

    if (state.requests.length === 0) {
        const p = document.createElement('p');
        p.className = 'muted-line';
        p.textContent = 'No pending requests.';
        els.requestList.append(p);
        return;
    }

    state.requests.forEach((item) => {
        const node = els.requestItemTemplate.content.firstElementChild.cloneNode(true);
        const avatar = node.querySelector('.avatar');
        avatar.textContent = initials(item.user.display_name);
        avatar.style.background = item.user.avatar_color;
        node.querySelector('.name').textContent = item.user.display_name;
        node.querySelector('.pulse').textContent = item.user.pulse_id;

        node.querySelector('.accept-btn').addEventListener('click', async () => {
            await respondRequest(item.id, 'accept');
        });
        node.querySelector('.decline-btn').addEventListener('click', async () => {
            await respondRequest(item.id, 'decline');
        });

        els.requestList.append(node);
    });
}

function renderChatHeader() {
    const contact = state.contacts.find((c) => c.id === state.activeContactId);
    if (!contact) {
        els.chatHeader.querySelector('h2').textContent = 'Select a contact';
        els.chatHeader.querySelector('p').textContent = 'No active thread';
        return;
    }

    els.chatHeader.querySelector('h2').textContent = contact.display_name;
    els.chatHeader.querySelector('p').textContent = formatLastSeen(contact.last_seen);
}

function tickStatus(message) {
    if (!state.user || message.sender_id !== state.user.id) {
        return { text: '', read: false };
    }

    if (message.pending) {
        return { text: '... ', read: false };
    }
    if (message.read_at) {
        return { text: '✓✓', read: true };
    }
    if (message.delivered_at) {
        return { text: '✓✓', read: false };
    }

    return { text: '✓', read: false };
}

function renderMessages() {
    els.messageList.innerHTML = '';

    if (!state.activeContactId) {
        const p = document.createElement('p');
        p.className = 'muted-line';
        p.textContent = 'Choose a contact to start messaging.';
        els.messageList.append(p);
        return;
    }

    if (state.messages.length === 0) {
        const p = document.createElement('p');
        p.className = 'muted-line';
        p.textContent = 'No messages yet.';
        els.messageList.append(p);
        return;
    }

    state.messages.forEach((message) => {
        const node = els.messageTemplate.content.firstElementChild.cloneNode(true);
        const mine = state.user && message.sender_id === state.user.id;
        if (mine) node.classList.add('mine');
        if (message.pending) node.classList.add('pending');

        node.querySelector('.text').textContent = message.text || '';

        const wrap = node.querySelector('.attachment-wrap');
        if (message.attachment) {
            if (String(message.attachment.mime).startsWith('image/')) {
                const img = document.createElement('img');
                img.src = message.attachment.url;
                img.alt = message.attachment.name;
                img.loading = 'lazy';
                wrap.append(img);
            } else {
                const link = document.createElement('a');
                link.href = message.attachment.url;
                link.target = '_blank';
                link.rel = 'noopener noreferrer';
                link.textContent = `Download ${message.attachment.name}`;
                wrap.append(link);
            }
        }

        node.querySelector('.stamp').textContent = formatTime(message.timestamp);
        const ticks = tickStatus(message);
        const ticksEl = node.querySelector('.ticks');
        ticksEl.textContent = ticks.text;
        ticksEl.classList.toggle('read', ticks.read);

        els.messageList.append(node);
    });

    els.messageList.scrollTop = els.messageList.scrollHeight;
}

function showVerificationPanel(message, debugCode) {
    setAuthMode('verify');
    showAuthPanel();

    let text = message || 'Verify your email to unlock messaging.';
    if (debugCode) {
        text += ` Test code: ${debugCode}`;
    }
    setAuthStatus(text);
    setStatus('Email verification required.');
}

function stopPolling() {
    if (state.pollTimer) {
        clearTimeout(state.pollTimer);
        state.pollTimer = null;
    }
}

function pollIntervalMs() {
    if (document.hidden) return 10000;
    if (state.activeContactId) return 2000;
    return 4000;
}

function schedulePolling(immediate = false) {
    stopPolling();
    const delay = immediate ? 0 : pollIntervalMs();
    state.pollTimer = setTimeout(runPollingTick, delay);
}

async function runPollingTick() {
    if (!state.user || !state.user.email_verified) return;

    try {
        const continuePolling = await syncSessionIdentity();
        if (!continuePolling) {
            return;
        }

        await Promise.all([
            refreshContacts(),
            refreshRequests(),
        ]);

        if (state.activeContactId) {
            await refreshMessages({ incremental: true });
        }
    } catch (error) {
        if (error.status === 401) {
            await handleAuthExpired();
            return;
        }
        if (error.status === 403) {
            showVerificationPanel(error.message);
            return;
        }
        setStatus(`Sync error: ${error.message}`);
    }

    schedulePolling();
}

async function syncSessionIdentity({ force = false } = {}) {
    const now = Date.now();
    if (!force && (now - state.lastIdentityCheckAt) < IDENTITY_SYNC_INTERVAL_MS) {
        return true;
    }

    state.lastIdentityCheckAt = now;
    const data = await apiGet('api/me.php');
    const serverUser = data.user;
    if (!state.user) {
        setCurrentUser(serverUser);
        return true;
    }

    const switchedUser = serverUser.id !== state.user.id;
    const profileChanged =
        serverUser.display_name !== state.user.display_name ||
        serverUser.pulse_id !== state.user.pulse_id ||
        serverUser.email !== state.user.email ||
        serverUser.email_verified !== state.user.email_verified;

    if (!switchedUser && profileChanged) {
        setCurrentUser(serverUser);
        return true;
    }

    if (!switchedUser) {
        return true;
    }

    setCurrentUser(serverUser);
    resetConversationState();

    if (!serverUser.email_verified) {
        showVerificationPanel('Session switched in another tab. Verify this account to continue.');
        return false;
    }

    setStatus(`Session switched in another tab. Synced to ${serverUser.display_name}.`);
    return true;
}

async function refreshContacts() {
    const contacts = await apiGet('api/contacts.php');
    state.contacts = contacts;

    if (!state.activeContactId && contacts.length > 0) {
        state.activeContactId = contacts[0].id;
    }

    if (state.activeContactId && !contacts.some((c) => c.id === state.activeContactId)) {
        state.activeContactId = contacts[0]?.id || '';
        state.messages = [];
        state.messageIds = new Set();
    }

    renderContacts();
    renderChatHeader();
    updateUnreadTitle();
}

async function refreshRequests() {
    const requests = await apiGet('api/contact_requests.php');
    state.requests = requests;
    renderRequests();
    updateUnreadTitle();
}

function mergeMessages(incoming) {
    incoming.forEach((m) => {
        if (state.messageIds.has(m.id)) {
            const idx = state.messages.findIndex((x) => x.id === m.id);
            if (idx !== -1) {
                state.messages[idx] = m;
            }
            return;
        }

        state.messageIds.add(m.id);
        state.messages.push(m);
    });

    state.messages.sort((a, b) => a.timestamp - b.timestamp);
}

async function maybeMarkThreadRead() {
    if (!state.user || !state.activeContactId) return;
    const hasUnreadIncoming = state.messages.some((m) => m.sender_id === state.activeContactId && !m.read_at);
    if (!hasUnreadIncoming) return;

    try {
        await apiPost('api/read_receipt.php', { contact_id: state.activeContactId });
        const now = Math.floor(Date.now() / 1000);
        state.messages = state.messages.map((m) => {
            if (m.sender_id === state.activeContactId && !m.read_at) {
                return {
                    ...m,
                    delivered_at: m.delivered_at || now,
                    read_at: now,
                };
            }
            return m;
        });
    } catch (_) {
        // best effort
    }
}

async function refreshMessages({ incremental = false, force = false } = {}) {
    if (!state.activeContactId) {
        renderMessages();
        return;
    }

    const params = { contact_id: state.activeContactId };
    if (incremental && state.messages.length > 0) {
        const last = state.messages[state.messages.length - 1];
        params.since = Math.max(0, Number(last.timestamp || 0) - 1);
    }

    const data = await apiGet('api/messages.php', params);
    if (!incremental || force) {
        state.messages = data;
        state.messageIds = new Set(data.map((m) => m.id));
    } else {
        mergeMessages(data);
    }

    await maybeMarkThreadRead();
    renderMessages();
}

async function startAuthenticatedApp() {
    setStatus('Syncing channels...');

    try {
        const continueStartup = await syncSessionIdentity({ force: true });
        if (!continueStartup) {
            return;
        }

        await Promise.all([
            refreshContacts(),
            refreshRequests(),
        ]);

        if (state.activeContactId) {
            await refreshMessages({ force: true });
        } else {
            renderMessages();
        }

        setStatus(state.contacts.length === 0 ? 'Connected. No accepted contacts yet.' : 'Connected.');
    } catch (error) {
        if (error.status === 401) {
            await handleAuthExpired();
            return;
        }
        if (error.status === 403) {
            showVerificationPanel(error.message);
            return;
        }
        setStatus(`Sync failed: ${error.message}`);
        return;
    }

    schedulePolling();
}

async function handleAuthExpired() {
    stopPolling();
    state.lastIdentityCheckAt = 0;
    setCurrentUser(null);
    resetConversationState();
    setAuthMode('login');
    showAuthPanel();
    setAuthStatus('Session expired. Please sign in again.');
    setStatus('Authentication required.');
}

function applyAuthSuccess(data) {
    const user = data.user;
    setCurrentUser(user);
    state.lastIdentityCheckAt = Date.now();

    if (!user.email_verified) {
        showVerificationPanel(
            data.verification?.delivery === 'email'
                ? 'Verification code sent to your email.'
                : 'Verification code logged to outbox (local mode).',
            data.verification?.debug_code
        );
        return false;
    }

    hideAuthPanel();
    setAuthStatus('');
    return true;
}

function normalizePulseInput(value) {
    const raw = value.toUpperCase().replace(/[^A-Z0-9-]/g, '');
    if (raw.startsWith('PL-')) {
        return `PL-${raw.slice(3).replace(/-/g, '').slice(0, 6)}`;
    }
    const stripped = raw.replace(/-/g, '');
    return `PL-${stripped.slice(0, 6)}`;
}

function openAddModal() {
    els.addContactModal.classList.remove('hidden');
    els.pulseIdInput.value = '';
    state.addLookupResult = null;
    els.addContactResult.textContent = 'Type a Pulse ID to search.';
    els.sendContactRequestBtn.disabled = true;
    els.pulseIdInput.focus();
}

function closeAddModal() {
    els.addContactModal.classList.add('hidden');
}

async function lookupPulseId() {
    const pulseId = normalizePulseInput(els.pulseIdInput.value);
    els.pulseIdInput.value = pulseId;

    if (!/^PL-[A-Z0-9]{6}$/.test(pulseId)) {
        state.addLookupResult = null;
        els.addContactResult.textContent = 'Enter a full Pulse ID, e.g. PL-A3F9X2.';
        els.sendContactRequestBtn.disabled = true;
        return;
    }

    try {
        const sessionOk = await syncSessionIdentity({ force: true });
        if (!sessionOk) return;

        const data = await apiGet('api/find_user.php', { pulse_id: pulseId });
        state.addLookupResult = data;
        const user = data.user;
        const relation = data.relation?.status || 'none';

        let statusText = `Found: ${user.display_name} (${user.pulse_id})`;
        let canSend = relation === 'none' || relation === 'declined';

        if (relation === 'accepted') statusText += ' - already a contact.';
        if (relation === 'pending' && data.relation?.is_requester) statusText += ' - request already sent.';
        if (relation === 'pending' && !data.relation?.is_requester) statusText += ' - this user already requested you.';
        if (relation === 'blocked') statusText += ' - contact is blocked.';

        els.addContactResult.textContent = statusText;
        els.sendContactRequestBtn.disabled = !canSend;
    } catch (error) {
        if (error.status === 401) {
            await handleAuthExpired();
            return;
        }
        if (error.status === 403) {
            showVerificationPanel(error.message);
            return;
        }
        state.addLookupResult = null;
        els.sendContactRequestBtn.disabled = true;
        els.addContactResult.textContent = error.message;
    }
}

async function sendContactRequestFromModal() {
    if (!state.addLookupResult?.user?.pulse_id) return;

    try {
        const sessionOk = await syncSessionIdentity({ force: true });
        if (!sessionOk) return;

        await apiPost('api/contact_request.php', {
            pulse_id: state.addLookupResult.user.pulse_id,
        });
        els.addContactResult.textContent = 'Request sent.';
        els.sendContactRequestBtn.disabled = true;
        await refreshRequests();
    } catch (error) {
        if (error.status === 401) {
            await handleAuthExpired();
            return;
        }
        if (error.status === 403) {
            showVerificationPanel(error.message);
            return;
        }
        els.addContactResult.textContent = error.message;
    }
}

async function respondRequest(requestId, action) {
    const requestNumericId = Number.parseInt(String(requestId ?? ''), 10);
    if (!Number.isInteger(requestNumericId) || requestNumericId <= 0) {
        setStatus('Request metadata was stale. Refreshing requests...');
        await refreshRequests();
        return;
    }

    try {
        const sessionOk = await syncSessionIdentity({ force: true });
        if (!sessionOk) return;

        await apiPost('api/contact_respond.php', {
            request_id: requestNumericId,
            id: requestNumericId,
            action,
        });
        await Promise.all([refreshRequests(), refreshContacts()]);
        if (action === 'accept' && !state.activeContactId && state.contacts.length > 0) {
            state.activeContactId = state.contacts[0].id;
            await refreshMessages({ force: true });
        }
    } catch (error) {
        if (error.status === 401) {
            await handleAuthExpired();
            return;
        }
        if (error.status === 403) {
            showVerificationPanel(error.message);
            return;
        }
        setStatus(`Request update failed: ${error.message}`);
    }
}

async function uploadSelectedFile(file) {
    const formData = new FormData();
    formData.append('file', file);

    try {
        setStatus('Uploading attachment...');
        const attachment = await apiPostForm('api/upload.php', formData);
        state.pendingAttachment = attachment;
        renderAttachmentLine();
        setStatus('Attachment ready.');
    } catch (error) {
        setStatus(`Upload failed: ${error.message}`);
    }
}

async function sendMessage(event) {
    event.preventDefault();
    if (!state.user || !state.activeContactId) return;

    try {
        const sessionOk = await syncSessionIdentity({ force: true });
        if (!sessionOk) return;
    } catch (error) {
        if (error.status === 401) {
            await handleAuthExpired();
            return;
        }
        if (error.status === 403) {
            showVerificationPanel(error.message);
            return;
        }
        setStatus(`Session check failed: ${error.message}`);
        return;
    }

    const text = els.messageInput.value.trim();
    if (!text && !state.pendingAttachment) {
        return;
    }

    const optimistic = {
        id: `temp_${Date.now()}_${Math.random().toString(16).slice(2)}`,
        sender_id: state.user.id,
        receiver_id: state.activeContactId,
        text,
        attachment: state.pendingAttachment,
        timestamp: Math.floor(Date.now() / 1000),
        delivered_at: null,
        read_at: null,
        pending: true,
    };

    state.messages.push(optimistic);
    renderMessages();

    els.messageInput.value = '';
    state.pendingAttachment = null;
    renderAttachmentLine();

    try {
        const sent = await apiPost('api/send.php', {
            contact_id: state.activeContactId,
            text,
            attachment: optimistic.attachment,
        });

        const idx = state.messages.findIndex((m) => m.id === optimistic.id);
        if (idx !== -1) {
            state.messages[idx] = sent;
        }
        state.messageIds.add(sent.id);

        renderMessages();
        await refreshContacts();
        setStatus('Message sent.');
    } catch (error) {
        state.messages = state.messages.filter((m) => m.id !== optimistic.id);
        renderMessages();
        setStatus(`Send failed: ${error.message}`);
    }
}

async function loadProfile() {
    const data = await apiGet('api/profile.php');
    const user = data.user;
    setCurrentUser(user);
}

async function saveProfile(event) {
    event.preventDefault();
    try {
        const displayName = els.profileDisplayNameInput.value.trim();
        const data = await apiPost('api/profile.php', { display_name: displayName });
        setCurrentUser(data.user);
        setProfileStatus('Profile updated.');
    } catch (error) {
        setProfileStatus(error.message);
    }
}

async function bootstrap() {
    setStatus('Checking session...');
    try {
        const data = await apiGet('api/me.php');
        setCurrentUser(data.user);
        state.lastIdentityCheckAt = Date.now();

        if (!data.user.email_verified) {
            showVerificationPanel('Verify your email to unlock messaging.');
            return;
        }

        hideAuthPanel();
        await loadProfile();
        await startAuthenticatedApp();
    } catch (error) {
        if (error.status === 401) {
            showAuthPanel();
            setAuthMode('login');
            setAuthStatus('Sign in to continue.');
            setStatus('Waiting for authentication.');
            return;
        }

        setStatus(error.message);
    }
}

els.showLoginBtn.addEventListener('click', () => setAuthMode('login'));
els.showRegisterBtn.addEventListener('click', () => setAuthMode('register'));

els.loginForm.addEventListener('submit', async (event) => {
    event.preventDefault();
    const button = els.loginForm.querySelector('button[type="submit"]');
    button.disabled = true;

    try {
        setAuthStatus('Signing in...');
        const email = document.getElementById('loginEmail').value.trim();
        const password = document.getElementById('loginPassword').value;
        const data = await apiPost('api/auth_login.php', { email, password });
        if (applyAuthSuccess(data)) {
            await loadProfile();
            await startAuthenticatedApp();
        }
    } catch (error) {
        setAuthStatus(error.message);
    } finally {
        button.disabled = false;
    }
});

els.registerForm.addEventListener('submit', async (event) => {
    event.preventDefault();
    const button = els.registerForm.querySelector('button[type="submit"]');
    button.disabled = true;

    try {
        setAuthStatus('Creating account...');
        const display_name = document.getElementById('registerDisplayName').value.trim();
        const email = document.getElementById('registerEmail').value.trim();
        const password = document.getElementById('registerPassword').value;
        const data = await apiPost('api/auth_register.php', { display_name, email, password });
        if (applyAuthSuccess(data)) {
            await loadProfile();
            await startAuthenticatedApp();
        }
    } catch (error) {
        setAuthStatus(error.message);
    } finally {
        button.disabled = false;
    }
});

els.verifyForm.addEventListener('submit', async (event) => {
    event.preventDefault();
    const button = els.verifyForm.querySelector('button[type="submit"]');
    button.disabled = true;

    try {
        const code = document.getElementById('verifyCode').value.trim();
        const data = await apiPost('api/auth_verify_email.php', { code });
        setCurrentUser(data.user);
        hideAuthPanel();
        setAuthStatus('');
        await startAuthenticatedApp();
    } catch (error) {
        setAuthStatus(error.message);
    } finally {
        button.disabled = false;
    }
});

els.resendCodeBtn.addEventListener('click', async () => {
    try {
        setAuthStatus('Resending verification code...');
        const data = await apiPost('api/auth_resend_verification.php', {});
        let message = data.verification?.delivery === 'email'
            ? 'Verification code sent to your email.'
            : 'Verification code logged to outbox.';
        if (data.verification?.debug_code) {
            message += ` Test code: ${data.verification.debug_code}`;
        }
        setAuthStatus(message);
    } catch (error) {
        setAuthStatus(error.message);
    }
});

els.logoutBtn.addEventListener('click', async () => {
    try {
        await apiPost('api/auth_logout.php', {});
    } catch (_) {
        // no-op
    }

    stopPolling();
    state.lastIdentityCheckAt = 0;
    state.user = null;

    setCurrentUser(null);
    resetConversationState();

    showAuthPanel();
    setAuthMode('login');
    setAuthStatus('Signed out.');
    setStatus('Disconnected.');
});

els.openSettingsBtn.addEventListener('click', () => {
    const currentlyHidden = els.settingsPanel.classList.contains('hidden');
    setSettingsVisible(currentlyHidden);
});

els.profileForm.addEventListener('submit', saveProfile);
els.copyPulseIdBtn.addEventListener('click', async () => {
    try {
        await navigator.clipboard.writeText(els.profilePulseId.value);
        setProfileStatus('Pulse ID copied.');
    } catch (_) {
        setProfileStatus('Copy failed in this browser context.');
    }
});

els.tabChatsBtn.addEventListener('click', () => setSidebarTab('chats'));
els.tabRequestsBtn.addEventListener('click', () => setSidebarTab('requests'));
els.contactSearchInput.addEventListener('input', renderContacts);

els.openAddModalBtn.addEventListener('click', openAddModal);
els.closeAddModalBtn.addEventListener('click', closeAddModal);
els.addContactModal.addEventListener('click', (event) => {
    if (event.target === els.addContactModal) {
        closeAddModal();
    }
});

els.pulseIdInput.addEventListener('input', () => {
    if (state.pulseSearchDebounce) {
        clearTimeout(state.pulseSearchDebounce);
    }
    state.pulseSearchDebounce = setTimeout(lookupPulseId, 400);
});
els.sendContactRequestBtn.addEventListener('click', sendContactRequestFromModal);

els.attachBtn.addEventListener('click', () => els.attachmentInput.click());
els.attachmentInput.addEventListener('change', async (event) => {
    const file = event.target.files && event.target.files[0];
    event.target.value = '';
    if (!file) return;
    await uploadSelectedFile(file);
});

els.messageForm.addEventListener('submit', sendMessage);

document.addEventListener('visibilitychange', () => {
    if (state.user && state.user.email_verified) {
        schedulePolling(true);
    }
});

setSettingsVisible(window.matchMedia('(max-width: 1200px)').matches ? false : true);
setSidebarTab('chats');
renderAttachmentLine();
updateUnreadTitle();
bootstrap();
