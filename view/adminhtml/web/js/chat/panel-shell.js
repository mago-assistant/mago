/*
 * Copyright © Mago Assistant
 */

/**
 * The chrome of the admin side panel: the header toggle, the chat bar at the bottom of the page, open
 * and close, full size, a new chat, the history list and the "changes this session" view, and the
 * state that survives a page load.
 *
 * None of this is part of having a conversation, so the chat core does not contain it: a chat that
 * lives somewhere else (a workspace with its own rail) mounts the core without a shell. The shell
 * only talks to the core through the api createChat returns:
 *   getConversationId()   the conversation on screen, or null
 *   loadConversation(id, title)
 *   newChat()             a blank conversation with the welcome state
 *   clearConversation()   forget the conversation on screen, without the welcome state
 *   showGreetingIfEmpty() the welcome state, when nothing is on screen yet
 *   focusInput(), hideSlashMenu()
 *   attachSlashField(field, host, run), submitText(text), announce(message)
 *   addAssistantMessage(text), hasVoiceConsent(), requireVoiceConsent(proceed)
 *   on('state', fn)       called whenever what the shell stores for the next page load may have changed
 *   sessionLog            the "changes this session" log (read, render, hasEntries)
 */
define([
    'MagoAssistant_Mago/js/chat/text',
    'MagoAssistant_Mago/js/chat/i18n',
    'MagoAssistant_Mago/js/chat/voice-input',
    'MagoAssistant_Mago/js/chat/processes'
], function (text, createTranslator, createVoiceInput, createProcesses) {
    'use strict';

    var esc = text.esc;
    var formatDate = text.formatDate;

    var SS_KEY_OPEN = 'mago_open';
    var SS_KEY_CONV = 'mago_conv';
    var SS_KEY_FULL = 'mago_fullsize';

    /**
     * @param {{root: (Document|Element), config: Object, chat: Object}} options
     *   chat  what createChat returned for the same root
     * @returns {Object|null} null when the page has no panel, or no toggle or chat bar to open it
     */
    return function createPanelShell(options) {
        var root = options.root;
        var config = options.config;
        var core = options.chat;

        function qs(s) { return root.querySelector(s); }

        var t = createTranslator(config).t;
        var formKey = config.formKey;
        var toggle = qs('#mago-toggle');
        var chat = qs('#mago-chat');
        var msgs = qs('#mago-messages');
        var loading = qs('#mago-loading');
        var inputArea = qs('#mago-input-area');
        var histList = qs('#mago-history-list');
        var logBtn = qs('#mago-log');
        var logView = qs('#mago-log-view');
        var sessionLog = core.sessionLog;
        var processesBtn = qs('#mago-processes');
        var processesView = qs('#mago-processes-view');
        var processes = createProcesses({url: config.processesUrl || '', badge: config.processesBadge || 0, button: processesBtn, view: processesView, t: t});
        var showingHistory = false;
        var showingLog = false;
        var showingProcesses = false;
        var dock = qs('#mago-dock');

        // The header toggle and the chat bar are each optional (Chat Settings > Display Mode), and a theme
        // without the header container renders no toggle. With neither there is no way in, so bail out.
        if (!chat || (!toggle && !dock)) {
            return null;
        }

        function saveState() {
            try {
                sessionStorage.setItem(SS_KEY_OPEN, chat.classList.contains('is-open') ? '1' : '0');
                sessionStorage.setItem(SS_KEY_CONV, core.getConversationId() ? String(core.getConversationId()) : '');
                sessionStorage.setItem(SS_KEY_FULL, chat.classList.contains('is-fullsize') ? '1' : '0');
            } catch (e) {}
        }

        core.on('state', saveState);

        // The header icon is the only way in or out of the panel, so its tooltip,
        // aria state and active style all have to follow whatever it will do next.
        function syncToggleLabel() {
            if (!toggle) {
                return;
            }
            var open = chat.classList.contains('is-open');
            var label = open ? toggle.getAttribute('data-label-close') : toggle.getAttribute('data-label-open');
            if (label) {
                toggle.title = label;
            }
            toggle.setAttribute('aria-expanded', open ? 'true' : 'false');
            toggle.classList.toggle('is-active', open);
        }

        // Full size covers the whole admin, so everything outside the panel is made inert
        // while it is up: keyboard focus cannot land on a control nobody can see.
        var inertedByFullsize = [];

        /**
         * Switches the panel between side panel and full size.
         *
         * @param {boolean} isFullsize
         * @returns {void}
         */
        function setFullsize(isFullsize) {
            chat.classList.toggle('is-fullsize', isFullsize);
            document.body.classList.toggle('mago-fullsize', isFullsize);
            var expandBtn = qs('#mago-expand');
            expandBtn.title = isFullsize ? 'Side panel' : 'Full size';
            expandBtn.innerHTML = isFullsize
                ? '<svg xmlns="http://www.w3.org/2000/svg" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><polyline points="4 14 10 14 10 20"/><polyline points="20 10 14 10 14 4"/><line x1="14" y1="10" x2="21" y2="3"/><line x1="3" y1="21" x2="10" y2="14"/></svg>'
                : '<svg xmlns="http://www.w3.org/2000/svg" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><polyline points="15 3 21 3 21 9"/><polyline points="9 21 3 21 3 15"/><line x1="21" y1="3" x2="14" y2="10"/><line x1="3" y1="21" x2="10" y2="14"/></svg>';

            inertedByFullsize.forEach(function (el) { el.inert = false; });
            inertedByFullsize = [];
            if (!isFullsize) return;
            for (var node = chat; node && node !== document.body; node = node.parentElement) {
                var siblings = node.parentElement ? node.parentElement.children : [];
                for (var i = 0; i < siblings.length; i++) {
                    var sibling = siblings[i];
                    if (sibling === node || sibling.inert || sibling.matches('script, style, .modals-wrapper')) continue;
                    sibling.inert = true;
                    inertedByFullsize.push(sibling);
                }
            }
        }

        // Where the focus goes when the panel closes: the chat bar when it was opened from there.
        let returnFocusTo = null;

        function openPanel() {
            returnFocusTo = null;
            chat.inert = false;
            chat.classList.add('is-open');
            document.body.classList.add('mago-active');
            syncToggleLabel();
            core.showGreetingIfEmpty();
            saveState();
            core.focusInput();
        }

        function closePanel() {
            var hadFocus = chat.contains(document.activeElement);
            setFullsize(false);
            chat.classList.remove('is-open');
            document.body.classList.remove('mago-active');
            syncToggleLabel();
            if (showingHistory) hideHistory();
            if (showingLog) hideLog();
            core.hideSlashMenu();
            const dockWaitHint = qs('#mago-dock-wait-hint');
            if (dockWaitHint) dockWaitHint.hidden = true;
            saveState();
            // Off screen but still in the DOM, the closed panel would otherwise stay in the tab order.
            chat.inert = true;
            const focusTarget = returnFocusTo || toggle || qs('#mago-dock-input');
            if (hadFocus && focusTarget) focusTarget.focus();
            returnFocusTo = null;
        }

        // Chat bar at the bottom of the page: what is typed there is sent from the panel, as if typed in it.
        if (dock) {
            const dockInput = qs('#mago-dock-input');
            let dockVoice = null;
            // The bar is hidden while the panel is open: its slash menu would keep catching the panel's keys,
            // and a recording still running would keep writing into it out of sight
            const openFromDock = () => {
                core.hideSlashMenu();
                if (dockVoice) dockVoice.cancel();
                openPanel();
                returnFocusTo = dockInput;
            };
            dock.addEventListener('submit', (e) => {
                e.preventDefault();
                const message = dockInput.value.trim();
                openFromDock();
                if (!message) {
                    return;
                }
                if (core.submitText(message) !== 'kept') {
                    dockInput.value = '';
                    return;
                }
                // The bar is hidden behind the panel now: say where its text went
                const hint = qs('#mago-dock-wait-hint');
                hint.hidden = false;
                core.announce(hint.textContent.trim());
            });
            qs('#mago-dock-open').addEventListener('click', openFromDock);
            qs('#mago-dock-mark').addEventListener('click', openFromDock);
            core.attachSlashField(dockInput, qs('#mago-dock-slash-menu'), () => dock.requestSubmit());

            // A narrow window has no room for the full placeholder: the short one, at the CSS's breakpoint (@screen__m)
            const narrow = window.matchMedia('(max-width: 768px)');
            const fullPlaceholder = dockInput.placeholder;
            const fitPlaceholder = () => {
                dockInput.placeholder = narrow.matches ? dockInput.dataset.placeholderShort : fullPlaceholder;
            };
            fitPlaceholder();
            narrow.addEventListener('change', fitPlaceholder);

            // Voice input in the bar, when it is on (#141). The consent card and any error need the panel,
            // so those open it; without consent yet, recording then starts from the panel's own microphone.
            if (config.voiceInput) {
                dockVoice = createVoiceInput({
                    input: dockInput,
                    button: qs('#mago-dock-mic'),
                    lang: config.voiceLocale,
                    t: t,
                    requireConsent: (start) => {
                        if (core.hasVoiceConsent()) {
                            start();
                            return;
                        }
                        openFromDock();
                        core.requireVoiceConsent(() => qs('#mago-mic').click());
                    },
                    onError: (sentence) => {
                        openFromDock();
                        core.addAssistantMessage(sentence);
                    }
                });
            }
            dock.hidden = false;
        }

        if (toggle) {
            toggle.onclick = function () {
                if (chat.classList.contains('is-open')) {
                    closePanel();
                } else {
                    openPanel();
                }
            };
        }
        qs('#mago-close').onclick = closePanel;
        // A module that offers a bigger place for the chat (a workspace) publishes config.expandUrl
        // through a PanelConfigProviderInterface; the button then goes there, on the conversation on
        // screen, instead of widening the panel. Without it the panel keeps its own full-size mode.
        function expandUrlFor(conversationId) {
            if (typeof config.expandUrl !== 'string' || !config.expandUrl) return null;
            try {
                var url = new URL(config.expandUrl, window.location.href);
                if (url.origin !== window.location.origin) return null;
                if (conversationId) url.searchParams.set('chat', String(conversationId));
                return url.toString();
            } catch (e) {
                return null;
            }
        }

        qs('#mago-expand').onclick = function () {
            var target = expandUrlFor(core.getConversationId());
            if (target) {
                saveState();
                window.location.href = target;
                return;
            }
            setFullsize(!chat.classList.contains('is-fullsize'));
            saveState();
        };
        chat.addEventListener('keydown', function (e) {
            // The input handles Escape itself while the slash menu is open.
            if (e.key === 'Escape' && !e.defaultPrevented) {
                e.preventDefault();
                closePanel();
            }
        });
        qs('#mago-new').onclick = function () {
            if (showingHistory) hideHistory();
            if (showingLog) hideLog();
            if (showingProcesses) hideProcesses();
            core.newChat();
        };
        qs('#mago-history').onclick = function () {
            if (showingHistory) {
                hideHistory();
            } else {
                loadHistory();
            }
        };

        // S12: every write the assistant ran (or skipped, or that failed) in this browser session,
        // kept in sessionStorage so it survives the page loads an admin makes between questions.
        function showLog() {
            if (!logView) return;
            if (showingHistory) hideHistory();
            if (showingProcesses) hideProcesses();
            showingLog = true;
            var entries = sessionLog.read();
            logView.innerHTML = '';
            logView.appendChild(sessionLog.render(entries));
            msgs.style.display = 'none';
            loading.style.display = 'none';
            inputArea.style.display = 'none';
            logView.style.display = '';
            if (logBtn) logBtn.setAttribute('aria-pressed', 'true');
        }

        function hideLog() {
            if (!logView) return;
            showingLog = false;
            logView.style.display = 'none';
            msgs.style.display = '';
            inputArea.style.display = '';
            if (logBtn) logBtn.setAttribute('aria-pressed', 'false');
        }

        if (logBtn) {
            logBtn.onclick = function () { if (showingLog) hideLog(); else showLog(); };
            logBtn.classList.toggle('has-entries', sessionLog.hasEntries());
        }

        // The Processes view: what waits for the admin, runs, is planned or finished today, with a
        // badge on its button that counts what waits and what runs
        function showProcesses() {
            if (!processesView) return;
            if (showingHistory) hideHistory();
            if (showingLog) hideLog();
            showingProcesses = true;
            msgs.style.display = 'none';
            loading.style.display = 'none';
            inputArea.style.display = 'none';
            processesView.style.display = '';
            processesBtn.setAttribute('aria-pressed', 'true');
            processes.open();
        }

        function hideProcesses() {
            if (!processesView) return;
            showingProcesses = false;
            processes.close();
            processesView.style.display = 'none';
            msgs.style.display = '';
            inputArea.style.display = '';
            processesBtn.setAttribute('aria-pressed', 'false');
        }

        if (processesBtn && processesView) {
            processesBtn.onclick = function () { if (showingProcesses) hideProcesses(); else showProcesses(); };
            processes.startBadge();
        }

        function loadHistory() {
            if (showingLog) hideLog();
            if (showingProcesses) hideProcesses();
            showingHistory = true;
            qs('#mago-history').setAttribute('aria-pressed', 'true');
            msgs.style.display = 'none';
            loading.style.display = 'none';
            inputArea.style.display = 'none';
            histList.style.display = '';
            histList.innerHTML = '<div class="mago-history-empty">Loading...</div>';

            fetch(config.historyUrl, {
                headers: {'X-Requested-With': 'XMLHttpRequest'},
                credentials: 'same-origin'
            })
            .then(function (r) { return r.json(); })
            .then(function (data) {
                histList.innerHTML = '';
                if (!data.conversations || !data.conversations.length) {
                    histList.innerHTML = '<div class="mago-history-empty">No previous chats</div>';
                    return;
                }
                data.conversations.forEach(function (conv) {
                    var item = document.createElement('div');
                    item.className = 'mago-history-item';
                    var title = conv.title || 'Untitled';
                    item.innerHTML = '<button type="button" class="mago-history-item-title">' + esc(title) + '</button>'
                        + '<span class="mago-history-item-date">' + formatDate(conv.updated_at) + '</span>'
                        + '<button type="button" class="mago-history-item-delete">'
                        + '<svg xmlns="http://www.w3.org/2000/svg" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><polyline points="3 6 5 6 21 6"/><path d="M19 6v14a2 2 0 0 1-2 2H7a2 2 0 0 1-2-2V6m3 0V4a2 2 0 0 1 2-2h4a2 2 0 0 1 2 2v2"/></svg>'
                        + '</button>';

                    item.querySelector('.mago-history-item-title').onclick = function () {
                        hideHistory();
                        core.loadConversation(conv.entity_id, conv.title);
                        core.focusInput();
                    };
                    item.querySelector('.mago-history-item-delete').title = t('Delete conversation: %1', title);
                    item.querySelector('.mago-history-item-delete').onclick = function (e) {
                        e.stopPropagation();
                        deleteConversation(conv.entity_id, item);
                    };
                    histList.appendChild(item);
                });
            })
            .catch(function () {
                histList.innerHTML = '<div class="mago-history-empty is-error">Failed to load history</div>';
            });
        }

        function hideHistory() {
            showingHistory = false;
            qs('#mago-history').setAttribute('aria-pressed', 'false');
            histList.style.display = 'none';
            msgs.style.display = '';
            inputArea.style.display = '';
        }

        function deleteConversation(id, el) {
            var fd = new FormData();
            fd.append('form_key', formKey);
            fd.append('conversation_id', id);

            fetch(config.deleteUrl, {
                method: 'POST',
                headers: {'X-Requested-With': 'XMLHttpRequest'},
                body: fd,
                credentials: 'same-origin'
            }).then(function (r) { return r.json(); }).then(function () {
                // The deleted row held focus; hand it to the next row, or back to the History button.
                var next = el.nextElementSibling || el.previousElementSibling;
                var hadFocus = el.contains(document.activeElement);
                el.remove();
                if (hadFocus) (next ? next.querySelector('.mago-history-item-title') : qs('#mago-history')).focus();
                if (core.getConversationId() === id) {
                    core.clearConversation();
                }
            });
        }

        // "Ask Mago about this" under an automation's answer: opens that run's conversation, so the
        // admin asks on with the report as context. The email's link does the same on arrival.
        function openConversation(conversationId) {
            if (!conversationId) return;
            if (showingHistory) hideHistory();
            if (showingLog) hideLog();
            if (showingProcesses) hideProcesses();
            core.loadConversation(conversationId);
            openPanel();
        }

        document.addEventListener('click', function (event) {
            var trigger = event.target.closest ? event.target.closest('[data-mago-follow-up]') : null;
            if (!trigger) return;
            event.preventDefault();
            openConversation(parseInt(trigger.getAttribute('data-mago-follow-up'), 10) || null);
        });

        // The email's "Ask Mago about this" link opens its conversation instead of the one the panel
        // had, and only once: the address loses the follow_up part, so a reload does not open it again
        var followUpOnLoad = document.querySelector('[data-mago-follow-up-on-load]');
        var followUpId = followUpOnLoad ? (parseInt(followUpOnLoad.getAttribute('data-mago-follow-up-on-load'), 10) || null) : null;
        if (followUpId && window.history && window.history.replaceState) {
            window.history.replaceState(
                window.history.state,
                '',
                window.location.href.replace(/\/follow_up\/\d+/, '').replace(/([?&])follow_up=\d+&?/, '$1').replace(/[?&]$/, '')
            );
        }

        // Restore state from sessionStorage on page load
        try {
            var wasOpen = sessionStorage.getItem(SS_KEY_OPEN) === '1' && !followUpId;
            var savedConv = sessionStorage.getItem(SS_KEY_CONV);
            var wasFullsize = sessionStorage.getItem(SS_KEY_FULL) === '1';
            if (wasOpen) {
                if (savedConv) {
                    var conversationId = parseInt(savedConv, 10) || null;
                    if (conversationId) {
                        core.loadConversation(conversationId);
                    }
                }
                if (wasFullsize) {
                    setFullsize(true);
                }
                openPanel();
            }
        } catch (e) {}

        if (followUpId) {
            if (sessionStorage.getItem(SS_KEY_FULL) === '1') setFullsize(true);
            openConversation(followUpId);
        }

        return {
            open: openPanel,
            close: closePanel,
            setFullsize: setFullsize
        };
    };
});
