<?php
declare(strict_types=1);
?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>PulseLink</title>
    <link rel="stylesheet" href="assets/style.css">
</head>
<body>
<div class="app-shell">
    <header class="topbar">
        <div class="brand">
            <span class="brand-mark">PL</span>
            <div>
                <h1>PulseLink</h1>
                <p>Secure Comms Grid</p>
            </div>
        </div>
        <div class="account-strip">
            <div class="account-meta">
                <strong id="accountName">Guest</strong>
                <small id="accountPulse">Not signed in</small>
            </div>
            <button id="openSettingsBtn" class="ghost-btn" type="button" hidden>Settings</button>
            <button id="logoutBtn" class="danger-btn" type="button" hidden>Log Out</button>
        </div>
    </header>

    <main class="layout">
        <aside class="sidebar">
            <div class="sidebar-tools">
                <input id="contactSearchInput" type="search" placeholder="Search contacts" aria-label="Search contacts">
                <button id="openAddModalBtn" class="icon-btn" type="button" aria-label="Add contact">+</button>
            </div>

            <div class="sidebar-tabs">
                <button id="tabChatsBtn" class="tab-btn active" type="button">Chats</button>
                <button id="tabRequestsBtn" class="tab-btn" type="button">
                    Requests
                    <span id="requestBadge" class="badge">0</span>
                </button>
            </div>

            <div id="chatList" class="list-pane"></div>
            <div id="requestList" class="list-pane hidden"></div>
        </aside>

        <section class="chat-panel">
            <header id="chatHeader" class="chat-header">
                <h2>Select a contact</h2>
                <p>No active thread</p>
            </header>

            <div id="messageList" class="message-list" aria-live="polite"></div>

            <form id="messageForm" class="composer" autocomplete="off">
                <input id="attachmentInput" type="file" class="hidden" aria-label="Attach file">
                <button id="attachBtn" type="button" class="ghost-btn">Attach</button>
                <input
                    id="messageInput"
                    type="text"
                    maxlength="4000"
                    placeholder="Type a message"
                    aria-label="Message input"
                >
                <button id="sendBtn" type="submit" class="send-btn">Send</button>
            </form>
            <p id="attachmentLine" class="attachment-line hidden"></p>
            <p id="statusLine" class="status-line">Connecting...</p>
        </section>

        <aside id="settingsPanel" class="settings-panel">
            <h3>Profile</h3>
            <form id="profileForm" class="profile-form">
                <label for="profileDisplayNameInput">Display Name</label>
                <input id="profileDisplayNameInput" type="text" maxlength="80" required>

                <label>Pulse ID</label>
                <div class="pulse-copy-row">
                    <input id="profilePulseId" type="text" readonly>
                    <button id="copyPulseIdBtn" type="button" class="ghost-btn">Copy</button>
                </div>

                <label>Email</label>
                <input id="profileEmail" type="text" readonly>

                <button type="submit" class="send-btn">Save Profile</button>
            </form>
            <p id="profileStatus" class="muted-line"></p>
        </aside>
    </main>
</div>

<section id="addContactModal" class="modal hidden" aria-live="polite">
    <div class="modal-card">
        <div class="modal-head">
            <h3>Add by Pulse ID</h3>
            <button id="closeAddModalBtn" class="icon-btn" type="button" aria-label="Close">x</button>
        </div>
        <input id="pulseIdInput" type="text" maxlength="9" placeholder="PL-XXXXXX" aria-label="Pulse ID">
        <div id="addContactResult" class="add-result muted-line">Type a Pulse ID to search.</div>
        <button id="sendContactRequestBtn" class="send-btn" type="button" disabled>Send Request</button>
    </div>
</section>

<section id="authPanel" class="auth-panel" aria-live="polite">
    <div class="auth-card">
        <div id="authTabs" class="auth-tabs">
            <button id="showLoginBtn" class="auth-tab active" type="button">Sign In</button>
            <button id="showRegisterBtn" class="auth-tab" type="button">Create Account</button>
        </div>

        <form id="loginForm" class="auth-form">
            <label for="loginEmail">Email</label>
            <input id="loginEmail" type="email" autocomplete="email" required>
            <label for="loginPassword">Password</label>
            <input id="loginPassword" type="password" autocomplete="current-password" required>
            <button type="submit" class="send-btn">Enter PulseLink</button>
        </form>

        <form id="registerForm" class="auth-form hidden">
            <label for="registerDisplayName">Display Name</label>
            <input id="registerDisplayName" type="text" maxlength="80" autocomplete="name" required>
            <label for="registerEmail">Email</label>
            <input id="registerEmail" type="email" autocomplete="email" required>
            <label for="registerPassword">Password</label>
            <input id="registerPassword" type="password" minlength="8" autocomplete="new-password" required>
            <button type="submit" class="send-btn">Create Account</button>
        </form>

        <form id="verifyForm" class="auth-form hidden">
            <label for="verifyCode">Verification Code</label>
            <input id="verifyCode" type="text" inputmode="numeric" pattern="[0-9]{6}" maxlength="6" required>
            <button type="submit" class="send-btn">Verify Email</button>
            <button id="resendCodeBtn" type="button" class="ghost-btn">Resend Code</button>
        </form>

        <p id="authStatus" class="muted-line">Sign in to continue.</p>
    </div>
</section>

<template id="chatItemTemplate">
    <button class="chat-item" type="button">
        <span class="avatar"></span>
        <span class="chat-meta">
            <strong class="name"></strong>
            <small class="preview"></small>
        </span>
        <span class="side-col">
            <small class="time"></small>
            <small class="unread hidden"></small>
        </span>
    </button>
</template>

<template id="requestItemTemplate">
    <article class="request-item">
        <div class="request-main">
            <span class="avatar"></span>
            <div>
                <strong class="name"></strong>
                <small class="pulse"></small>
            </div>
        </div>
        <div class="request-actions">
            <button class="accept-btn" type="button">Accept</button>
            <button class="decline-btn" type="button">Decline</button>
        </div>
    </article>
</template>

<template id="messageTemplate">
    <article class="message">
        <p class="text"></p>
        <div class="attachment-wrap"></div>
        <footer class="meta-line">
            <time class="stamp"></time>
            <span class="ticks"></span>
        </footer>
    </article>
</template>

<script src="assets/app.js"></script>
</body>
</html>
