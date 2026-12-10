define([
    'MagoAssistant_Mago/js/chat/text',
    'MagoAssistant_Mago/js/chat/i18n',
    'MagoAssistant_Mago/js/chat/navigate-intent',
    'MagoAssistant_Mago/js/chat/session-log',
    'MagoAssistant_Mago/js/chat/confirm-text',
    'MagoAssistant_Mago/js/chat/voice-input',
    'MagoAssistant_Mago/js/markdown',
    'MagoAssistant_Mago/js/vault-tokens'
], function (text, createTranslator, navigateIntent, createSessionLog, createConfirmText, createVoiceInput, markdownRenderer, vaultTokens) {
    'use strict';

    var isPlainObject = text.isPlainObject;
    var esc = text.esc;
    var skillTitle = text.skillTitle;
    var toolLabel = text.toolLabel;
    var summarizeInput = text.summarizeInput;
    var formatDate = text.formatDate;
    var formatTime = text.formatTime;
    var previewValue = text.previewValue;
    var confirmValuePreviewLength = text.confirmValuePreviewLength;

    var config = window.MAGO_CONFIG;
    var storeNavigateIntent = navigateIntent.store;
    var takeStoredNavigateIntent = navigateIntent.take;
    var isExpiredNavigateIntent = navigateIntent.isExpired;
    var translator = createTranslator(config);
    var t = translator.t;
    var entityLabel = translator.entityLabel;
    var describeEntity = translator.describeEntity;
    var fieldCountText = translator.fieldCountText;
    var confirmText = createConfirmText(function () { return formBridge; }, translator, text);
    var findLiveField = confirmText.findLiveField;
    var liveForm = confirmText.liveForm;
    var isNavigatingWrite = confirmText.isNavigatingWrite;
    var describeLiveForm = confirmText.describeLiveForm;
    var formatFieldChangeLine = confirmText.formatFieldChangeLine;
    var formatWriteFieldsHeading = confirmText.formatWriteFieldsHeading;
    var formatWriteFieldsConfirmMessage = confirmText.formatWriteFieldsConfirmMessage;
    var formatToolConfirmMessage = confirmText.formatToolConfirmMessage;
    var formatConfirmMessage = confirmText.formatConfirmMessage;
    var describeWriteFieldChanges = confirmText.describeWriteFieldChanges;
    var formatWriteFieldsIntro = confirmText.formatWriteFieldsIntro;
    var formatWriteFieldsFooter = confirmText.formatWriteFieldsFooter;
    var formatTargetDescription = confirmText.formatTargetDescription;
    var formatRefusalMessage = confirmText.formatRefusalMessage;
    var failedLabels = confirmText.failedLabels;
    var formatApplyOutcomeMessage = confirmText.formatApplyOutcomeMessage;
    var formKey = config.formKey;
    var skills = config.skills;

    // A tool can name itself (PresentableToolInterface); the rest keep the title derived from the name
    var toolTitles = {};
    (skills || []).forEach(function(s) {
        if (s && s.name && s.title) toolTitles[s.name] = s.title;
    });
    skillTitle = function(toolName) {
        return toolTitles[toolName] || text.skillTitle(toolName);
    };
    toolLabel = function(tool) {
        return skillTitle(tool.name) + (tool.input && tool.input.action ? ' · ' + tool.input.action : '');
    };
    var commands = config.commands || [];
    // Widget and skill-card builders (js/mago-ui.js); loaded before this file by panel.phtml.
    var UI = window.MagoUI;
    // The product form (W22) is drawn from an answer, so its labels are set here, globally.
    UI.labels.formFields = {
        price: t('Price'),
        qty: t('Stock'),
        weight: t('Weight'),
        description: t('Description'),
        short_description: t('Short description'),
        category: t('Category'),
        website: t('Website')
    };
    UI.labels.formRequired = t('required');
    UI.labels.formNote = t('Fill in what you know, the rest can wait.');
    UI.labels.formSubmit = t('Send');
    // A ```mago fenced block holds a widget spec ({"type": "stat", ...} or a
    // list of them) and renders as the matching widget. While the block is
    // still streaming in, the JSON is incomplete and a skeleton holds its place;
    // a block that is still invalid once the answer is complete renders nothing.
    var markdown = markdownRenderer.create({
        adminPath: config.adminPath,
        tableLabel: t('Table'),
        renderFencedBlock: function(lang, code, resolveUrls) {
            if (lang !== 'mago' || !UI) return null;
            return UI.renderJson(code, resolveUrls) || (widgetsStreaming ? UI.skeleton().outerHTML : '');
        }
    });
    var conversationId = null;
    var busy = false;
    var showingHistory = false;
    var NO_INLINE_SLASH = -1;
    var INLINE_SLASH_PATTERN = /(^|\s)\/([^\s\/]*)$/;
    var SLASH_WORD_REST_PATTERN = /^[^\s\/]*/;
    var NO_HIGHLIGHT = -1;
    var slashActive = false;
    var slashMenuNode = null;
    var announcedSlashCount = null;
    var slashIndex = 0;
    var inlineSlashStart = NO_INLINE_SLASH;
    var inlineSlashEnd = NO_INLINE_SLASH;
    var isOpenedFromSkillsHint = false;
    var filteredItems = [];
    var SS_KEY_OPEN = 'mago_open';
    var SS_KEY_CONV = 'mago_conv';
    var SS_KEY_FULL = 'mago_fullsize';
    var DIRECTIVE_TYPE_FORM_WRITE = 'form_write';
    var DIRECTIVE_TYPE_FORM_NAVIGATE = 'form_navigate';

    // A form_navigate directive (task 009) is only good for the one navigation it was issued for;
    // one minute is comfortably more than a real page load takes and short enough that nothing
    // left behind by a crashed tab or an abandoned confirmation can plausibly fire later. The form
    // itself is waited for separately, bounded by NAVIGATE_INTENT_FORM_TIMEOUT_MS below, since a UI
    // component form registers well after the page's own load event.
    var NAVIGATE_INTENT_FORM_TIMEOUT_MS = 8000;

    /* Long enough for a Page Builder stage to register on a slow admin, short enough that a form
       which never settles still sends promptly rather than appearing to hang. */
    var FORM_SETTLE_TIMEOUT_MS = 3000;
    var NAVIGATE_STATUS_CLASS = 'mago-navigate-status';
    /* How close to the bottom, in pixels, still counts as reading the end of the conversation. */
    var END_OF_CONVERSATION_MARGIN = 40;

    // send() is synchronous and cannot await a module load, so the bridge is requested once at
    // startup and held here; a reference that is still null when send() runs means "no form",
    // never an exception. A stored navigate intent (task 009) is only ever consumed here, once the
    // bridge that can actually wait for the target form exists.
    var formBridge = null;
    require(['MagoAssistant_Mago/js/form-bridge'], function(bridge) {
        formBridge = bridge;
        applyStoredNavigateIntent();
    });

    // Every request the panel posts carries what form-bridge saw at that moment, so the backend
    // can resolve "this page"/"this field" in the administrator's message. No detection happens
    // here: a page without a form (or before the bridge has loaded) simply omits page_context. A
    // denied form (task 003) is the one exception to "omit when there is nothing to report": its
    // snapshot still carries no field, namespace or entity data, but the denied flag itself is
    // still sent, which is what lets the backend explain the refusal instead of claiming no form
    // is open at all.
    function buildPageContext(settled) {
        if (!formBridge) return null;
        var snapshot = formBridge.snapshot();
        if (!snapshot.hasForm && !snapshot.denied) return null;
        snapshot.route = window.location.pathname;
        // whenFieldsSettled reports settled === false when the field count never stopped moving
        // within the timeout: the form was still registering fields, so this list may be short a
        // few that had not appeared yet. Mark it truncated so the backend warns the model it cannot
        // see the whole form, exactly as it does for a count-capped snapshot. Any other caller
        // passes nothing (settled === undefined) and the snapshot stands as taken.
        if (settled === false && snapshot.hasForm && snapshot.truncated) {
            snapshot.truncated.fields = true;
        }
        return snapshot;
    }


    // apply() itself waits on a real signal (its form's provider component, task 009) before
    // writing a single field, so it reports its outcome through a callback rather than a return
    // value; onOutcome is always invoked exactly once, with null for a directive this dispatches on
    // nothing (an unknown type, or a form_navigate, whose outcome belongs to the page it navigates
    // to rather than this one).
    function applyFormDirective(directive, onOutcome) {
        if (!isPlainObject(directive) || !formBridge) {
            onOutcome(null);

            return;
        }

        if (directive.type === DIRECTIVE_TYPE_FORM_WRITE) {
            if (typeof formBridge.apply === 'function') {
                formBridge.apply(directive, onOutcome);
            } else {
                onOutcome(null);
            }

            return;
        }

        if (directive.type === DIRECTIVE_TYPE_FORM_NAVIGATE && directive.url) {
            storeNavigateIntent(directive);
            showNavigateStatus(t('Opening %1...', formatTargetDescription(directive.target)));
            window.location.href = directive.url;
        }

        onOutcome(null);
    }

    // The browser leaves for the target page the moment form_navigate arrives, but a product edit
    // page takes a few seconds to answer, and the target page then waits for its form to register
    // before anything is staged. Without this the panel simply goes quiet for that whole stretch.
    // The status is a message of its own, with the same spinner a running tool shows, and locks
    // the input for as long as it is up; on the page being left it also stays the last thing in
    // the panel when the model's reply and the "done" event land after it.
    function showNavigateStatus(text) {
        hideNavigateStatus();
        var el = document.createElement('div');
        el.className = 'mago-message is-assistant ' + NAVIGATE_STATUS_CLASS;
        el.innerHTML = '<div class="mago-tool-status"><span class="mago-tool-status-spinner"></span>'
            + '<span class="mago-tool-status-text">' + esc(text) + '</span></div>';
        msgs.insertBefore(el, loading);
        msgs.scrollTop = msgs.scrollHeight;
        lockInput();
    }

    function hideNavigateStatus() {
        var el = navigateStatusElement();
        if (!el) return;
        el.remove();
        unlockInput();
    }

    function navigateStatusElement() {
        return msgs.querySelector('.' + NAVIGATE_STATUS_CLASS);
    }

    function keepNavigateStatusLast() {
        var el = navigateStatusElement();
        if (!el) return;
        msgs.insertBefore(el, loading);
        msgs.scrollTop = msgs.scrollHeight;
        lockInput();
    }

    // The navigate status shows a spinner of its own, so the panel's own one stays hidden for as
    // long as the status holds the lock.
    function lockInput() {
        setBusy(true);
        loading.style.display = 'none';
    }

    // Every place a turn ends releases the input through here, so the end of the turn that started
    // a navigation does not re-enable it underneath the status the navigation is still showing.
    // The status itself is what releases the input, once the target page has staged its fields or
    // given up waiting for the form.
    function releaseInput() {
        loading.style.display = 'none';
        if (navigateStatusElement()) return;
        unlockInput();
    }

    function unlockInput() {
        setBusy(false);
    }









    function formatNavigateTimeoutMessage(target) {
        return t('Navigated to %1, but its form did not load in time. Nothing was changed. Ask me again now that the page is open.', formatTargetDescription(target));
    }

    // Runs once per page load (from the require() callback above, once form-bridge itself is
    // ready). A stored intent only ever names the page the assistant sent the administrator to; it
    // is proven against whatever form actually shows up here, not trusted, by replaying it as an
    // ordinary form_write directive through the exact same apply()/isSameTarget guard task 008
    // already built for a directive that arrives while its form is already open. A wrong-entity
    // landing is refused the same way, not applied and then explained away.
    function applyStoredNavigateIntent() {
        var intent = takeStoredNavigateIntent();
        if (!intent || !intent.target || !intent.target.entity_type) return;
        if (isExpiredNavigateIntent(intent)) return;
        if (!formBridge || typeof formBridge.whenFormReady !== 'function') return;

        var entityType = intent.target.entity_type;

        showNavigateStatus(t('Waiting for the form on %1...', formatTargetDescription(intent.target)));

        formBridge.whenFormReady(entityType, NAVIGATE_INTENT_FORM_TIMEOUT_MS, function (found) {
            if (!found) {
                hideNavigateStatus();
                addTextMsg('assistant', formatNavigateTimeoutMessage(intent.target));
                return;
            }

            formBridge.apply({
                type: DIRECTIVE_TYPE_FORM_WRITE,
                target: {
                    namespace: entityType + '_form',
                    entity_type: entityType,
                    entity_id: intent.target.entity_id || '',
                    store_id: intent.target.store_id || '',
                    is_new: intent.target.is_new === true
                },
                changes: intent.changes
            }, function (result) {
                hideNavigateStatus();
                reportApplyOutcome(result);
            });
        });
    }





    function reportApplyOutcome(result) {
        if (!result) return;
        var text = formatApplyOutcomeMessage(result);
        if (!text) return;
        addTextMsg('assistant', text);
    }

    function saveState() {
        try {
            sessionStorage.setItem(SS_KEY_OPEN, chat.classList.contains('is-open') ? '1' : '0');
            sessionStorage.setItem(SS_KEY_CONV, conversationId ? String(conversationId) : '');
            sessionStorage.setItem(SS_KEY_FULL, chat.classList.contains('is-fullsize') ? '1' : '0');
        } catch(e) {}
    }

    function qs(s) { return document.querySelector(s); }
    var toggle = qs('#mago-toggle');
    var chat = qs('#mago-chat');
    var msgs = qs('#mago-messages');
    var input = qs('#mago-input');
    var loading = qs('#mago-loading');
    var sendBtn = qs('#mago-send');
    var histList = qs('#mago-history-list');
    var inputArea = qs('#mago-input-area');
    var slashMenu = qs('#mago-slash-menu');

    // A theme without the header container renders the panel without its
    // toggle, so bail out before anything binds to a missing element.
    if (!toggle || !chat) {
        return;
    }

    keepLatestInView();

    // Whatever lands at the end of the conversation (the thinking indicator, tool tags, the
    // thumbs, a product image that finishes loading) stays in view while the admin is reading the
    // end, without each of those places having to scroll. Something the admin opens themselves,
    // such as "Show 15 more" or a trace line, is not followed, or what they opened would slide
    // out of view. A sent question and a streaming answer still scroll on their own.
    function keepLatestInView() {
        var isAtEnd = true;
        var isOpenedByAdmin = false;
        function followEnd() {
            if (isAtEnd && !isOpenedByAdmin) msgs.scrollTop = msgs.scrollHeight;
        }
        function readIsAtEnd() {
            isAtEnd = msgs.scrollHeight - msgs.scrollTop - msgs.clientHeight <= END_OF_CONVERSATION_MARGIN;
        }
        msgs.addEventListener('scroll', readIsAtEnd);
        // What the admin opened grows the conversation without a scroll event, so the end is
        // measured again once it has: a later change then does not jump past what they opened.
        msgs.addEventListener('click', function() {
            isOpenedByAdmin = true;
            setTimeout(function() {
                isOpenedByAdmin = false;
                readIsAtEnd();
            }, 0);
        }, true);
        msgs.addEventListener('load', followEnd, true);
        new MutationObserver(followEnd).observe(msgs, {
            childList: true, subtree: true, characterData: true,
            attributes: true, attributeFilter: ['style', 'class', 'open']
        });
    }

    function clearMsgs() {
        var hadNavigateStatus = !!navigateStatusElement();
        var nodes = msgs.querySelectorAll('.mago-message, .mago-date-sep');
        for (var i = 0; i < nodes.length; i++) nodes[i].remove();
        loading.style.display = 'none';
        // The cards these would retire were just removed; a stale teardown firing in the next
        // conversation would log a skip that never happened.
        openConfirmCards.length = 0;

        // Starting a new chat or loading another conversation throws the navigate status away with
        // everything else, and the lock it holds on the input has to go with it, or the panel is
        // left unable to send anything.
        if (hadNavigateStatus) unlockInput();
    }

    // The header subtitle names the conversation being viewed; empty on a fresh chat.
    function setSubtitle(text) {
        var el = qs('#mago-subtitle');
        if (el) el.textContent = text || '';
    }

    /**
     * Reads a short message out to screen readers through the panel's hidden status region.
     *
     * @param {string} message
     * @returns {void}
     */
    function announce(message) {
        var region = qs('#mago-announcer');
        if (!region) return;
        // Cleared first so the same message twice in a row is still announced.
        region.textContent = '';
        setTimeout(function() { region.textContent = message; }, 50);
    }

    /**
     * Reads a finished reply out to screen readers. Streaming rewrites the message on every
     * chunk, so the message list itself is not a live region; the reply is announced once, whole.
     *
     * @param {HTMLElement|null} msgEl
     * @returns {void}
     */
    function announceReply(msgEl) {
        if (!msgEl) return;
        var content = msgEl.querySelector('.mago-message-content');
        var answer = content ? content.textContent.replace(/\s+/g, ' ').trim() : '';
        var parts = [];
        if (answer) parts.push(t('%1 replied: %2', config.assistantName, answer));
        if (msgEl.querySelector('.mago-confirm-actions')) parts.push(t('Waiting for your confirmation.'));
        if (parts.length) announce(parts.join(' '));
    }

    // Busy drives the "Working" pill in the header and the send button state.
    function setBusy(state) {
        if (state && !busy) announce(t('%1 is working…', config.assistantName));
        busy = state;
        chat.classList.toggle('is-busy', state);
        loading.style.display = state ? '' : 'none';
        sendBtn.disabled = state;
    }

    // The header icon is the only way in or out of the panel, so its tooltip,
    // aria state and active style all have to follow whatever it will do next.
    function syncToggleLabel() {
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

        inertedByFullsize.forEach(function(el) { el.inert = false; });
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

    function openPanel() {
        chat.inert = false;
        chat.classList.add('is-open');
        document.body.classList.add('mago-active');
        syncToggleLabel();
        if (msgs.children.length <= 1 && !conversationId) {
            showGreeting();
        }
        saveState();
        input.focus();
    }

    function closePanel() {
        var hadFocus = chat.contains(document.activeElement);
        setFullsize(false);
        chat.classList.remove('is-open');
        document.body.classList.remove('mago-active');
        syncToggleLabel();
        if (showingHistory) hideHistory();
        if (showingLog) hideLog();
        hideSlashMenu();
        saveState();
        // Off screen but still in the DOM, the closed panel would otherwise stay in the tab order.
        chat.inert = true;
        if (hadFocus) toggle.focus();
    }

    toggle.onclick = function() {
        if (chat.classList.contains('is-open')) {
            closePanel();
        } else {
            openPanel();
        }
    };
    qs('#mago-close').onclick = closePanel;
    qs('#mago-expand').onclick = function() {
        setFullsize(!chat.classList.contains('is-fullsize'));
        saveState();
    };
    chat.addEventListener('keydown', function(e) {
        // The input handles Escape itself while the slash menu is open.
        if (e.key === 'Escape' && !e.defaultPrevented) {
            e.preventDefault();
            closePanel();
        }
    });
    qs('#mago-new').onclick = function() {
        if (showingHistory) hideHistory();
        if (showingLog) hideLog();
        clearMsgs();
        conversationId = null;
        showGreeting();
        saveState();
    };
    qs('#mago-history').onclick = function() {
        if (showingHistory) {
            hideHistory();
        } else {
            loadHistory();
        }
    };

    // Slash menu: two kinds of entries. Commands ("/cache flush") run directly against
    // Magento and are sent as typed; skills expand to a prompt for the assistant.
    var slashItems = [];
    commands.forEach(function(c) {
        c.subcommands.forEach(function(sub) {
            slashItems.push({
                type: 'command',
                command: c.name,
                full: c.name + ' ' + sub.name,
                label: '/' + c.name + ' ' + sub.name + (sub.args ? ' ' + sub.args : ''),
                description: sub.description,
                readOnly: sub.readOnly
            });
        });
    });
    skills.forEach(function(s) {
        slashItems.push({
            type: 'skill',
            full: s.name,
            label: '/' + s.name,
            description: s.description,
            readOnly: s.readOnly,
            skill: s
        });
    });

    function matchesSlashItem(item, q) {
        // A command only runs as the whole message, so mid-sentence the menu offers skills only,
        // matched on their name: a path like /checkout in a question would otherwise hit a description.
        if (isInlineSlash()) return item.type === 'skill' && item.full.indexOf(q) !== -1;
        if (!q) return true;
        if (item.type === 'command') {
            // Once arguments follow the command the entry drops out, so Enter sends instead of completing.
            return item.full.indexOf(q) !== -1;
        }
        return item.full.indexOf(q) !== -1 || item.description.toLowerCase().indexOf(q) !== -1;
    }

    function showSlashMenu(filter) {
        var q = (filter || '').toLowerCase();
        filteredItems = slashItems.filter(function(item) { return matchesSlashItem(item, q); });
        if (!filteredItems.length) {
            hideSlashMenu();
            return;
        }
        slashIndex = hasHighlightOnOpen() ? 0 : NO_HIGHLIGHT;
        slashActive = true;
        slashMenu.innerHTML = '';
        // S14 skill menu: one row per entry with its risk colour. Commands and skills
        // get a group heading inside the one menu when both kinds survive the filter.
        var hasCommands = filteredItems.some(function(i) { return i.type === 'command'; });
        var hasSkills = filteredItems.some(function(i) { return i.type === 'skill'; });
        slashMenuNode = UI.skillMenu({
            itemClass: 'mago-slash-item',
            title: hasCommands ? (hasSkills ? 'Commands and skills' : 'Commands') : 'Skills',
            skills: filteredItems.map(function(item) {
                return {
                    name: item.full,
                    title: item.label,
                    description: item.description,
                    risk: item.readOnly ? 'read' : 'write',
                    group: hasCommands && hasSkills ? (item.type === 'command' ? 'Commands' : 'Skills') : null
                };
            }),
            activeIndex: slashIndex,
            onSelect: function(entry, i) { selectSlashItem(filteredItems[i]); }
        });
        slashMenu.appendChild(slashMenuNode);
        slashMenu.classList.add('is-visible');
        input.setAttribute('aria-controls', slashMenuNode.magoListId);
        if (isHighlighted()) {
            input.setAttribute('aria-activedescendant', slashMenuNode.magoItems[slashIndex].id);
        } else {
            input.removeAttribute('aria-activedescendant');
        }
        if (filteredItems.length !== announcedSlashCount) {
            announcedSlashCount = filteredItems.length;
            announce(slashMenuAnnouncement());
        }
    }

    // Mid-sentence a /word is often a path ("404s on /customer"), so Enter keeps sending until the
    // admin picks a row with the arrow keys; Tab and a click still insert. The skills hint is a
    // request to pick, so its menu starts on the first row.
    function hasHighlightOnOpen() {
        return !isInlineSlash() || isOpenedFromSkillsHint;
    }

    function isHighlighted() {
        return slashIndex !== NO_HIGHLIGHT;
    }

    function slashMenuAnnouncement() {
        if (!isHighlighted()) {
            return filteredItems.length === 1
                ? t('1 skill. Press Tab to insert.')
                : t('%1 skills. Use up and down to choose, Tab to insert.', filteredItems.length);
        }
        return filteredItems.length === 1
            ? t('1 suggestion. Press Enter to insert.')
            : t('%1 suggestions. Use up and down to choose, Enter to insert.', filteredItems.length);
    }




    // S12: every write the assistant ran (or skipped, or that failed) in this browser session,
    // kept in sessionStorage so it survives the page loads an admin makes between questions.
    var logBtn = qs('#mago-log');
    var logView = qs('#mago-log-view');
    var sessionLog = createSessionLog(logBtn, UI);
    var showingLog = false;



    function showLog() {
        if (!logView) return;
        if (showingHistory) hideHistory();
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
        logBtn.onclick = function() { if (showingLog) hideLog(); else showLog(); };
        logBtn.classList.toggle('has-entries', sessionLog.hasEntries());
    }

    function hideSlashMenu() {
        slashActive = false;
        inlineSlashStart = NO_INLINE_SLASH;
        inlineSlashEnd = NO_INLINE_SLASH;
        isOpenedFromSkillsHint = false;
        slashMenuNode = null;
        announcedSlashCount = null;
        slashMenu.classList.remove('is-visible');
        slashMenu.innerHTML = '';
        input.removeAttribute('aria-controls');
        input.removeAttribute('aria-activedescendant');
    }

    function selectSlashItem(item) {
        if (isInlineSlash()) {
            insertSkillAtSlash(item.skill);
        } else {
            input.value = item.type === 'command'
                ? '/' + item.full + ' '
                : 'Use the ' + item.skill.name + ' skill to ';
        }
        autoGrow();
        hideSlashMenu();
        input.focus();
    }

    function isInlineSlash() {
        return inlineSlashStart !== NO_INLINE_SLASH;
    }

    // "Make sure to use /conf" becomes "Make sure to use the config_writer skill ", the rest stays, wherever the caret went.
    function insertSkillAtSlash(skill) {
        var reference = 'the ' + skill.name + ' skill ';
        input.value = input.value.substring(0, inlineSlashStart) + reference + input.value.substring(inlineSlashEnd);
        var newCaret = inlineSlashStart + reference.length;
        input.setSelectionRange(newCaret, newCaret);
    }

    // The input already holds a complete command ("/cache flush") or a bare command name
    // ("/cache", which the backend answers with its usage), so Enter should send, not complete.
    function isTypedCommand(item) {
        if (!item || item.type !== 'command') return false;
        var typed = input.value.trim().toLowerCase();
        return typed === '/' + item.full || typed === '/' + item.command;
    }

    function updateSlashHighlight() {
        if (!slashMenuNode) return;
        slashMenuNode.magoSetActive(slashIndex);
        input.setAttribute('aria-activedescendant', slashMenuNode.magoItems[slashIndex].id);
    }

    function autoGrow() {
        var MAX = 240;
        // border-box: scrollHeight excludes the border, so add it back or the
        // field ends up 2px short and shows a scrollbar on a single line.
        var border = input.offsetHeight - input.clientHeight;
        input.style.height = 'auto';
        var full = input.scrollHeight + border;
        input.style.height = Math.min(full, MAX) + 'px';
        input.style.overflowY = full > MAX ? 'auto' : 'hidden';
    }

    // Privacy mode (#97 decision 3): non-blocking hint for FP-prone patterns (postcode, loose digit
    // runs) that the server-side scrub deliberately leaves alone; email/IBAN/BSN/VAT/phone are
    // tokenised server-side regardless. Never blocks sending.
    var privacyHint = qs('#mago-privacy-hint');
    var privacyHintPatterns = [
        /\b\d{4}\s?[A-Za-z]{2}\b/,
        /(?:\d[\s\-]?){10,}/,
        /[A-Z0-9._%+\-]+@[A-Z0-9.\-]+\.[A-Z]{2,}/i
    ];
    function updatePrivacyHint(v) {
        if (!privacyHint) return;
        var hit = v.length > 5 && privacyHintPatterns.some(function(p) { return p.test(v); });
        if (hit && privacyHint.hidden) announce(privacyHint.textContent.trim());
        privacyHint.hidden = !hit;
    }

    input.addEventListener('input', function() {
        autoGrow();
        var v = input.value;
        sendBtn.classList.toggle('is-idle', !v.trim());
        updatePrivacyHint(v);
        if (isStartOfMessageSlash(v)) {
            inlineSlashStart = NO_INLINE_SLASH;
            showSlashMenu(v.replace(/^\s+/, '').substring(1));
            return;
        }
        var caret = input.selectionStart;
        var inlineSlash = INLINE_SLASH_PATTERN.exec(v.substring(0, caret));
        if (!inlineSlash) {
            hideSlashMenu();
            return;
        }
        // The /word runs on past the caret when the admin corrects a letter inside it.
        var wordRest = SLASH_WORD_REST_PATTERN.exec(v.substring(caret))[0];
        inlineSlashStart = inlineSlash.index + inlineSlash[1].length;
        inlineSlashEnd = caret + wordRest.length;
        showSlashMenu(inlineSlash[2] + wordRest);
    });

    // send() trims the message, so " /cache flush" still runs as a command.
    function isStartOfMessageSlash(value) {
        return value.replace(/^\s+/, '').charAt(0) === '/';
    }

    // #359: the "/ for skills" hint on the welcome screen types the / for the admin: on its own
    // in an empty input, after the question otherwise, so the picked skill lands at the end of it.
    var skillsHint = qs('#mago-skills-hint');
    if (skillsHint) {
        skillsHint.onclick = function() {
            var question = input.value.replace(/\s+$/, '');
            if (!isStartOfMessageSlash(question)) {
                input.value = question === '' ? '/' : question + ' /';
            }
            isOpenedFromSkillsHint = true;
            input.focus();
            input.setSelectionRange(input.value.length, input.value.length);
            input.dispatchEvent(new Event('input'));
        };
    }

    input.onkeydown = function(e) {
        if (slashActive && e.keyCode === 13 && !isHighlighted()) hideSlashMenu(); // enter with no row picked sends, see hasHighlightOnOpen
        if (slashActive) {
            if (e.keyCode === 38) { // up
                e.preventDefault();
                slashIndex = Math.max(0, slashIndex - 1);
                updateSlashHighlight();
                return;
            }
            if (e.keyCode === 40) { // down
                e.preventDefault();
                slashIndex = Math.min(filteredItems.length - 1, slashIndex + 1);
                updateSlashHighlight();
                return;
            }
            if (e.keyCode === 13 && isTypedCommand(filteredItems[slashIndex])) { // enter on a complete command runs it
                e.preventDefault();
                hideSlashMenu();
                send();
                return;
            }
            if (e.keyCode === 13 || e.keyCode === 9) { // enter or tab
                e.preventDefault();
                selectSlashItem(filteredItems[isHighlighted() ? slashIndex : 0]);
                return;
            }
            if (e.keyCode === 27) { // escape
                e.preventDefault();
                hideSlashMenu();
                return;
            }
        }
        if (e.keyCode === 13 && !e.shiftKey) { e.preventDefault(); send(); }
    };
    sendBtn.onclick = send;

    // Voice input (#141): the browser's speech recognition adds the spoken words to the input. The
    // acknowledgement of the privacy card is remembered per browser; without storage it is asked again.
    var VOICE_CONSENT_KEY = 'mago-voice-consent';

    function hasVoiceConsent() {
        try {
            return localStorage.getItem(VOICE_CONSENT_KEY) === '1';
        } catch (e) {
            return false;
        }
    }

    function rememberVoiceConsent() {
        try {
            localStorage.setItem(VOICE_CONSENT_KEY, '1');
        } catch (e) {
            // Storage is blocked: the card is simply shown again next time.
        }
    }

    function voiceConsentText() {
        var wrap = document.createElement('div');
        [
            t('Speech is turned into text by your browser\'s own speech service (for example Google for Chrome). The audio goes to that vendor, not to %1 or the AI provider, and %1 has no control over how it is handled there. Only the resulting text reaches the assistant, and it is treated exactly like typed text.', config.assistantName),
            t('Avoid speaking customer details aloud.')
        ].forEach(function (sentence) {
            var paragraph = document.createElement('p');
            paragraph.textContent = sentence;
            wrap.appendChild(paragraph);
        });
        return wrap;
    }

    function requireVoiceConsent(proceed) {
        if (hasVoiceConsent()) {
            proceed();
            return;
        }
        if (msgs.querySelector('.mago-voice-consent')) return;
        var holder = addMsg('assistant', '');
        var removeCard = function () {
            holder.remove();
            if (!msgs.querySelector('.mago-message')) chat.classList.add('is-empty');
        };
        var card = UI.skillAsk({
            title: t('Voice input'),
            text: voiceConsentText(),
            params: [],
            allowLabel: t('I understand, turn on the microphone'),
            laterLabel: t('Not now'),
            onAllow: function () {
                rememberVoiceConsent();
                removeCard();
                proceed();
            },
            onLater: removeCard
        });
        card.classList.add('mago-voice-consent');
        holder.querySelector('.mago-message-content').appendChild(card);
        msgs.scrollTop = msgs.scrollHeight;
    }

    var voiceInput = config.voiceInput ? createVoiceInput({
        input: input,
        button: qs('#mago-mic'),
        lang: config.voiceLocale,
        t: t,
        requireConsent: requireVoiceConsent,
        onError: function (sentence) { addTextMsg('assistant', sentence); }
    }) : null;



    function loadHistory() {
        if (showingLog) hideLog();
        showingHistory = true;
        qs('#mago-history').setAttribute('aria-pressed', 'true');
        msgs.style.display = 'none';
        loading.style.display = 'none';
        inputArea.style.display = 'none';
        histList.style.display = '';
        histList.innerHTML = '<div class="mago-history-empty">Loading...</div>';

        fetch(config.historyUrl, {
            headers: {'X-Requested-With':'XMLHttpRequest'},
            credentials: 'same-origin'
        })
        .then(function(r) { return r.json(); })
        .then(function(data) {
            histList.innerHTML = '';
            if (!data.conversations || !data.conversations.length) {
                histList.innerHTML = '<div class="mago-history-empty">No previous chats</div>';
                return;
            }
            data.conversations.forEach(function(conv) {
                var item = document.createElement('div');
                item.className = 'mago-history-item';
                var title = conv.title || 'Untitled';
                item.innerHTML = '<button type="button" class="mago-history-item-title">' + esc(title) + '</button>'
                    + '<span class="mago-history-item-date">' + formatDate(conv.updated_at) + '</span>'
                    + '<button type="button" class="mago-history-item-delete">'
                    + '<svg xmlns="http://www.w3.org/2000/svg" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><polyline points="3 6 5 6 21 6"/><path d="M19 6v14a2 2 0 0 1-2 2H7a2 2 0 0 1-2-2V6m3 0V4a2 2 0 0 1 2-2h4a2 2 0 0 1 2 2v2"/></svg>'
                    + '</button>';

                item.querySelector('.mago-history-item-title').onclick = function() {
                    loadConversation(conv.entity_id, conv.title);
                    input.focus();
                };
                item.querySelector('.mago-history-item-delete').title = t('Delete conversation: %1', title);
                item.querySelector('.mago-history-item-delete').onclick = function(e) {
                    e.stopPropagation();
                    deleteConversation(conv.entity_id, item);
                };
                histList.appendChild(item);
            });
        })
        .catch(function() {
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

    function loadConversation(id, title) {
        hideHistory();
        clearMsgs();
        lastDateLabel = '';
        conversationId = id;
        chat.classList.remove('is-empty');
        setSubtitle(title || '');
        loading.style.display = '';

        var fd = new FormData();
        fd.append('form_key', formKey);
        fd.append('conversation_id', id);

        fetch(config.loadUrl, {
            method: 'POST',
            headers: {'X-Requested-With':'XMLHttpRequest'},
            body: fd,
            credentials: 'same-origin'
        })
        .then(function(r) { return r.json(); })
        .then(function(data) {
            loading.style.display = 'none';
            // The saved conversation is gone or owned by another admin (e.g. after logging in as a
            // different user in the same tab); drop the dead id and start fresh, or it fails here on
            // every page load.
            if (data && data.error) {
                conversationId = null;
                saveState();
                showGreeting();
                return;
            }
            var loaded = data.messages || [];
            var tokens = data.tokens || {};
            if (!loaded.length) {
                showGreeting();
                return;
            }
            // Tool calls live on the assistant row that ran them, but the answer they produced is
            // the next row, so they are carried forward until there is a bubble to hang them on.
            var pendingTools = [];
            loaded.forEach(function(m) {
                var tools = parseToolCalls(m).map(function(t) {
                    // Stored impact and caution lines are tokenised like message content; the
                    // rebuilt card must show the real values the admin decides over, as text,
                    // through the same token map as everything else.
                    if (t.impacts && t.impacts.length) {
                        t.impacts = t.impacts.map(function(line) {
                            return vaultTokens.replaceTokens(line, tokens);
                        });
                    }
                    // The same goes for the calls a tool previewed: stored with their tokens,
                    // shown with the values that are sent.
                    if (t.calls && t.calls.length) {
                        t.calls = previewedCallsWithValues(t.calls, tokens);
                    }
                    return t;
                });
                if (m.role === 'assistant' && tools.length) {
                    pendingTools = pendingTools.concat(tools);
                }

                var isConfirmRow = m.role === 'assistant' && !(m.content || '').trim() && tools.length;
                if (isConfirmRow) {
                    addDateSep(m.created_at);
                    // No timestamp: live this bubble only ever holds the card, and the time of the
                    // turn is printed under the answer that follows it.
                    var confirmEl = addMsg('assistant', '');
                    replayTools(confirmEl, pendingTools, tools);
                    pendingTools = [];
                    if (parseInt(m.pending_confirmation, 10) === 1) {
                        showConfirmButtons(confirmEl, {messageId: m.entity_id}, tools);
                    } else {
                        restoreWriteResult(confirmEl, tools);
                    }
                } else if ((m.role === 'user' || m.role === 'assistant') && (m.content || '').trim()) {
                    addDateSep(m.created_at);
                    // No timestamp: a live bubble never carries one, and a reloaded conversation
                    // that grows them is not the same conversation the admin was just looking at.
                    var msgEl = m.role === 'user'
                        ? addTextMsg('user', vaultTokens.replaceTokens(m.content, tokens))
                        : addMsg('assistant', renderMd(m.content, tokens));
                    if (m.role === 'assistant') {
                        attachFeedback(msgEl, m.entity_id, m.rating || null);
                    }
                    if (m.role === 'assistant' && pendingTools.length) {
                        replayTools(msgEl, pendingTools);
                        pendingTools = [];
                    }
                }
            });
            saveState();
        })
        .catch(function() {
            loading.style.display = 'none';
            conversationId = null;
            showGreeting();
            saveState();
        });
    }

    function deleteConversation(id, el) {
        var fd = new FormData();
        fd.append('form_key', formKey);
        fd.append('conversation_id', id);

        fetch(config.deleteUrl, {
            method: 'POST',
            headers: {'X-Requested-With':'XMLHttpRequest'},
            body: fd,
            credentials: 'same-origin'
        }).then(function(r) { return r.json(); }).then(function() {
            // The deleted row held focus; hand it to the next row, or back to the History button.
            var next = el.nextElementSibling || el.previousElementSibling;
            var hadFocus = el.contains(document.activeElement);
            el.remove();
            if (hadFocus) (next ? next.querySelector('.mago-history-item-title') : qs('#mago-history')).focus();
            if (conversationId === id) {
                conversationId = null;
                clearMsgs();
            }
        });
    }

    var widgetsStreaming = false;

    // Renders an answer that is still coming in: an incomplete widget block shows a skeleton.
    function renderStreamingMd(t, tokens) {
        widgetsStreaming = true;
        try {
            return renderMd(t, tokens);
        } finally {
            widgetsStreaming = false;
        }
    }

    // Only the model's own answer is markdown. Model output is attacker-influenceable (tool results
    // can carry injected instructions), so raw HTML in it shows as text, and what marked renders is
    // sanitized before innerHTML. tokens: the vault values its privacy tokens stand for, which go
    // in as text after sanitizing, so a customer's review or name can never become markup.
    function renderMd(t, tokens) {
        return markdown.renderText(t, tokens);
    }

    var lastDateLabel = '';

    function addDateSep(dateStr) {
        if (!dateStr) return;
        var d = new Date(dateStr.replace(' ', 'T') + 'Z');
        var label = d.toLocaleDateString([], {weekday:'short', month:'short', day:'numeric'});
        var today = new Date();
        if (d.toDateString() === today.toDateString()) label = 'Today';
        var yest = new Date(today); yest.setDate(yest.getDate()-1);
        if (d.toDateString() === yest.toDateString()) label = 'Yesterday';
        if (label !== lastDateLabel) {
            lastDateLabel = label;
            var sep = document.createElement('div');
            sep.className = 'mago-date-sep';
            sep.innerHTML = '<span>' + esc(label) + '</span>';
            msgs.insertBefore(sep, loading);
        }
    }


    // Anything that is not the model's answer (what the admin typed, the panel's own notices) is
    // shown exactly as written: a text node, never markdown or HTML.
    function addTextMsg(role, text) {
        const msgEl = addMsg(role, '');
        const paragraph = document.createElement('p');
        paragraph.textContent = text;
        msgEl.querySelector('.mago-message-content').appendChild(paragraph);
        return msgEl;
    }

    function addMsg(role, html, timestamp) {
        var cls = role === 'user' ? 'is-user' : 'is-assistant';
        var timeHtml = timestamp ? '<div class="mago-msg-time">' + esc(formatTime(timestamp)) + '</div>' : '';
        var div = document.createElement('div');
        div.className = 'mago-message ' + cls;
        // Tool tags, then the read-only trace (S06), then the answer itself, as in
        // the design: what Mago looked up sits above what it concluded.
        div.innerHTML = '<div class="mago-tool-tags"></div>'
            + '<div class="mago-tool-trace mago-trace is-tight"></div>'
            + '<div class="mago-message-content">' + html + '</div>' + timeHtml;
        chat.classList.remove('is-empty');
        msgs.insertBefore(div, loading);
        msgs.scrollTop = msgs.scrollHeight;
        return div;
    }

    // Thumbs under an answer let the admin say whether it helped. Either thumb
    // copies the turn, with its tool calls and whatever the provider was sent and
    // sent back, into a row the Answer Feedback screen reads. Nothing about the
    // conversation changes, and the copy is what makes the feedback survive the
    // payload purge.
    //
    // A click saves the rating straight away, so one click is all it takes. The
    // S10 card that follows asks for an optional note; leaving it empty, or
    // pressing Escape, keeps the rating as it is.
    var RATINGS = ['up', 'down'];

    function attachFeedback(msgEl, messageId, rating) {
        if (!msgEl || !messageId || msgEl.querySelector('.mago-msg-feedback')) {
            return;
        }

        var group = document.createElement('div');
        group.className = 'mago-msg-feedback';
        group.setAttribute('role', 'group');
        group.setAttribute('aria-label', t('Rate this answer'));

        RATINGS.forEach(function (value) {
            var btn = document.createElement('button');
            btn.type = 'button';
            btn.className = 'mago-msg-rate';
            btn.setAttribute('data-rating', value);
            btn.setAttribute('aria-label', value === 'up' ? t('Good answer') : t('Bad answer'));
            btn.title = btn.getAttribute('aria-label');
            btn.innerHTML = UI.icon(value === 'up' ? 'thumbsUp' : 'thumbsDown', 14).outerHTML;
            btn.addEventListener('click', function () {
                var open = msgEl.querySelector('.mago-feedback-ask');
                if (open) {
                    open.remove();
                }
                if (btn.getAttribute('aria-pressed') === 'true') {
                    sendFeedback(msgEl, group, messageId, {remove: true});
                    return;
                }
                sendFeedback(msgEl, group, messageId, {rating: value}, function () {
                    askNote(msgEl, group, messageId, value);
                });
            });
            group.appendChild(btn);
        });

        // Kept empty and in place from the start, so a screen reader announces what lands in it.
        var live = document.createElement('span');
        live.className = 'mago-feedback-live';
        live.setAttribute('role', 'status');
        group.appendChild(live);

        setRating(group, rating);
        msgEl.appendChild(group);
    }

    function setRating(group, rating) {
        group.classList.toggle('is-rated', !!rating);
        Array.prototype.forEach.call(group.querySelectorAll('.mago-msg-rate'), function (btn) {
            btn.setAttribute('aria-pressed', btn.getAttribute('data-rating') === rating ? 'true' : 'false');
        });
    }

    function setFeedbackBusy(group, busy) {
        Array.prototype.forEach.call(group.querySelectorAll('.mago-msg-rate'), function (btn) {
            btn.disabled = busy;
        });
    }

    // S10: the note is optional, so the card says so and an empty submit only
    // closes it. The chips are the reasons a thumbs down comes up with most.
    function askNote(msgEl, group, messageId, rating) {
        var isDown = rating === 'down';
        var question = isDown
            ? t('What was wrong with this answer? (optional)')
            : t('What was helpful about this answer? (optional)');
        var card = UI.paramPrompt({
            text: question,
            placeholder: isDown
                ? t('It said the order was shipped, but it was not')
                : t('It found the right orders straight away'),
            submitLabel: t('Send'),
            chips: isDown ? [
                {label: t('Wrong information'), value: t('Wrong information')},
                {label: t('Did not do what I asked'), value: t('Did not do what I asked')},
                {label: t('Missing something'), value: t('Missing something')}
            ] : null,
            onSubmit: function (note) {
                if (!note.trim()) {
                    card.remove();
                    return;
                }
                sendFeedback(msgEl, group, messageId, {rating: rating, note: note});
            }
        });
        card.classList.add('mago-feedback-ask');
        var input = card.querySelector('input');
        if (input) {
            input.setAttribute('aria-label', question);
            input.maxLength = 2000;
        }
        card.addEventListener('keydown', function (e) {
            if (e.key === 'Escape') {
                // Closes the card, not the panel: the panel only acts on an Escape nobody handled.
                e.preventDefault();
                card.remove();
                var pressed = group.querySelector('.mago-msg-rate[aria-pressed="true"]');
                if (pressed) {
                    pressed.focus();
                }
            }
        });
        msgEl.appendChild(card);
        msgs.scrollTop = msgs.scrollHeight;
        if (card.magoFocus) {
            card.magoFocus();
        }
    }

    // A note replaces the card with one quiet line, so the answer is not left
    // looking as though nothing happened. A plain rating needs no line: the
    // pressed thumb already says it.
    function sendFeedback(msgEl, group, messageId, options, onRated) {
        var card = msgEl.querySelector('.mago-feedback-ask');
        var removing = !!options.remove;
        setFeedbackBusy(group, true);

        fetch(config.flagUrl, {
            method: 'POST',
            headers: {'Content-Type': 'application/json'},
            body: JSON.stringify({
                message_id: messageId,
                remove: removing,
                rating: options.rating || '',
                note: options.note || '',
                form_key: formKey
            })
        })
            .then(function (r) { return r.json(); })
            .then(function (d) {
                setFeedbackBusy(group, false);
                if (card) {
                    card.remove();
                }
                if (d.error) {
                    showFeedbackLine(
                        msgEl,
                        removing
                            ? t('This feedback can only be removed under Answer Feedback.')
                            : t('Could not save your feedback.'),
                        'failed'
                    );
                    return;
                }
                setRating(group, d.rating || null);
                var line = msgEl.querySelector('.mago-feedback-line');
                if (line) {
                    line.remove();
                }
                if (removing) {
                    showFeedbackLine(msgEl, t('Feedback removed.'), 'done');
                } else if (options.note) {
                    showFeedbackLine(
                        msgEl,
                        d.note_saved ? t('Thanks for your feedback.') : t('This feedback was already resolved, so the note was not added.'),
                        d.note_saved ? 'done' : 'failed'
                    );
                } else if (onRated && d.rating === options.rating) {
                    onRated();
                }
            })
            .catch(function () {
                setFeedbackBusy(group, false);
                if (card) {
                    card.remove();
                }
                showFeedbackLine(msgEl, t('Could not save your feedback.'), 'failed');
            });
    }

    function showFeedbackLine(msgEl, text, state) {
        var existing = msgEl.querySelector('.mago-feedback-line');
        if (existing) {
            existing.remove();
        }
        var line = UI.readLine({text: text, state: state === 'failed' ? 'active' : 'done'});
        line.classList.add('mago-feedback-line');
        var live = msgEl.querySelector('.mago-feedback-live');
        if (live) {
            live.textContent = text;
        }
        if (state === 'failed') {
            line.classList.add('is-failed');
        }
        msgEl.appendChild(line);
        msgs.scrollTop = msgs.scrollHeight;
    }

    // The full result of a list the assistant read, as a file (#298). The server marks the calls
    // that can be downloaded, with a title and a row count; the export runs the call again with the
    // admin's own permissions. The rows only appear once the answer is stored, because the export
    // finds the call there.
    var EXPORT_FORMATS = [
        {
            format: 'csv', label: 'CSV', ariaLabel: 'Download %1 as CSV',
            some: 'Every row as CSV, not only the ones shown', all: 'All %1 rows as CSV',
            one: 'The 1 row as CSV', first: 'The first %1 of %2 rows as CSV'
        },
        {
            format: 'xlsx', label: 'Excel', ariaLabel: 'Download %1 as an Excel file',
            some: 'Every row as an Excel file, not only the ones shown', all: 'All %1 rows as an Excel file',
            one: 'The 1 row as an Excel file', first: 'The first %1 of %2 rows as an Excel file'
        }
    ];

    function exportCall(source) {
        var call = {
            id: source.tool_call_id || source.id,
            title: source.export_title || t('Full result'),
            rowCount: typeof source.export_row_count === 'number' ? source.export_row_count : null
        };
        return call.id && call.rowCount !== 0 ? call : null;
    }

    function exportTooltip(format, rowCount) {
        var max = config.exportMaxRows || 0;
        if (rowCount === null) return t(format.some);
        if (rowCount === 1) return t(format.one);
        if (max && rowCount > max) return t(format.first, UI.formatNumber(max), UI.formatNumber(rowCount));
        return t(format.all, UI.formatNumber(rowCount));
    }

    function exportLinks(call) {
        var base = config.exportUrl + (config.exportUrl.indexOf('?') === -1 ? '?' : '&')
            + 'conversation_id=' + encodeURIComponent(conversationId)
            + '&tool_call_id=' + encodeURIComponent(call.id);
        return EXPORT_FORMATS.map(function(f) {
            return {
                label: f.label,
                href: base + '&format=' + f.format,
                title: exportTooltip(f, call.rowCount),
                ariaLabel: t(f.ariaLabel, call.title)
            };
        });
    }

    function rowCountLabel(call) {
        var max = config.exportMaxRows || 0;
        if (call.rowCount === null) return call.title;
        if (call.rowCount === 1) return t('The 1 row');
        if (max && call.rowCount > max) return t('The first %1 of %2 rows', UI.formatNumber(max), UI.formatNumber(call.rowCount));
        return t('All %1 rows', UI.formatNumber(call.rowCount));
    }

    function exportRow(call, label) {
        return UI.downloadRow({title: label, links: exportLinks(call), labels: {download: t('Download')}});
    }

    // A list the answer drew: a table, a product list, or a markdown table
    var ANSWER_LIST = '.mago-table, .mago-entities, .mago-table-wrap';

    // With one downloadable lookup and a list in the answer, the download sits right under that
    // list, where the admin sees that more exists; a product list's "N more not shown" note becomes
    // the row. Otherwise there is no telling which list belongs to which lookup, so each gets a row
    // between the answer and its thumbs.
    function addExportRows(msgEl, calls) {
        if (!msgEl || !conversationId || !config.exportUrl || msgEl.querySelector('.mago-download-row')) return;
        var exportable = calls.map(exportCall).filter(Boolean);
        if (!exportable.length) return;
        var content = msgEl.querySelector('.mago-message-content');
        var list = exportable.length === 1 ? content.querySelector(ANSWER_LIST) : null;
        if (list) {
            attachToList(list, exportable[0]);
            return;
        }
        var box = document.createElement('div');
        box.className = 'mago-download-rows';
        exportable.forEach(function(call) { box.appendChild(exportRow(call, call.title)); });
        content.after(box);
    }

    function attachToList(list, call) {
        var note = list.querySelector(':scope > .mago-entity-more.is-note');
        var row = exportRow(call, note ? note.textContent : rowCountLabel(call));
        row.classList.add('is-attached');
        if (note) {
            note.replaceWith(row);
            return;
        }
        list.after(row);
    }

    // The file comes in the background, so the admin stays on the page they were on (an unsaved
    // form included) and a refusal shows here instead of on another page. A link opened in a new
    // tab or window still goes straight to the file.
    function downloadExport(link) {
        var row = link.closest('.mago-download-row');
        var previous = row.parentNode.querySelector('.mago-download-error');
        if (previous) previous.remove();
        link.setAttribute('aria-busy', 'true');
        fetch(link.href, {credentials: 'same-origin', headers: {'X-Requested-With': 'XMLHttpRequest'}})
            .then(function(r) {
                var disposition = r.headers.get('Content-Disposition') || '';
                if (r.ok && disposition.indexOf('attachment') !== -1) {
                    var name = (disposition.match(/filename="([^"]+)"/) || [])[1] || 'export';
                    return r.blob().then(function(blob) { saveFile(blob, name); });
                }
                return r.json().catch(function() { return {}; }).then(function(d) {
                    throw new Error(d.error || t('Could not download the file.'));
                });
            })
            .catch(function(e) {
                var error = UI.callout({tone: 'danger', text: e.message || t('Could not download the file.')});
                error.classList.add('mago-download-error');
                row.after(error);
            })
            .then(function() { link.removeAttribute('aria-busy'); });
    }

    function saveFile(blob, name) {
        var url = URL.createObjectURL(blob);
        var a = document.createElement('a');
        a.href = url;
        a.download = name;
        document.body.appendChild(a);
        a.click();
        a.remove();
        setTimeout(function() { URL.revokeObjectURL(url); }, 0);
    }

    msgs.addEventListener('click', function(e) {
        var link = e.target.closest('.mago-download-link');
        if (!link || e.button !== 0 || e.metaKey || e.ctrlKey || e.shiftKey || e.altKey) return;
        e.preventDefault();
        if (link.getAttribute('aria-busy') !== 'true') downloadExport(link);
    });

    // S06: a read-only call is one quiet line above the answer — spinner while
    // it runs, a check when it is done. The lines stay for as long as the answer
    // is on screen, so it is always clear what Mago looked up.
    function updateToolStatus(msgEl, toolName, status, message, doneMessage) {
        if (status === 'running') {
            var el = UI.readLine({text: message || ('Running ' + toolName + '…'), tool: toolName, state: 'active'});
            el.classList.add('mago-tool-status');
            el.setAttribute('data-tool', toolName);
            var trace = msgEl.querySelector('.mago-tool-trace');
            if (trace) {
                trace.insertBefore(el, trace.querySelector(':scope > .mago-tool-more'));
            } else {
                msgEl.querySelector('.mago-message-content').before(el);
            }
            foldTools(msgEl);
            msgs.scrollTop = msgs.scrollHeight;
        } else if (status === 'done' || status === 'failed') {
            var statusEl = msgEl.querySelector('.mago-tool-status[data-tool="' + toolName + '"]:not(.is-done)');
            if (statusEl) {
                statusEl.magoSetState(status, status === 'done' ? doneMessage : null);
                statusEl.classList.add('mago-tool-status', 'mago-readline', 'is-done');
                if (status === 'failed' && message) {
                    statusEl.title = message;
                }
                foldTools(msgEl);
            }
            return statusEl;
        }
        return null;
    }

    // Answer widgets arrive as static HTML from the markdown renderer, so their
    // interactions are wired here once, for built-in and registered widgets alike:
    // data-mago-send sends its value as the next message, data-mago-focus moves the
    // focus to the input, and a value prompt (S10) sends the value the admin typed.
    function askFromWidget(text) {
        if (!text || busy) return;
        input.value = text;
        input.dispatchEvent(new Event('input'));
        send();
    }

    // W22: an empty required field is pointed at instead of sent; a sent form locks, so the same
    // answer cannot go out twice.
    function submitForm(form) {
        if (!form || busy || form.classList.contains('is-sent')) return;
        var answer = UI.formAnswer(form);
        Array.prototype.forEach.call(form.querySelectorAll('.mago-form-input'), function(field) {
            field.removeAttribute('aria-invalid');
            field.parentNode.classList.remove('is-invalid');
        });
        if (answer.missing.length) {
            answer.missing.forEach(function(field) {
                field.setAttribute('aria-invalid', 'true');
                field.parentNode.classList.add('is-invalid');
            });
            answer.missing[0].focus();
            return;
        }
        if (!answer.text) return;
        form.classList.add('is-sent');
        Array.prototype.forEach.call(form.querySelectorAll('input, textarea, button'), function(control) {
            control.disabled = true;
        });
        askFromWidget(answer.text);
    }

    msgs.addEventListener('click', function(e) {
        var scope = e.target.closest('.mago-message-content');
        if (!scope) return;
        var focusEl = e.target.closest('[' + UI.focusAttr + ']');
        if (focusEl && scope.contains(focusEl)) {
            e.preventDefault();
            input.focus();
            return;
        }
        var formSubmit = e.target.closest('.mago-form-submit');
        if (formSubmit && scope.contains(formSubmit)) {
            e.preventDefault();
            submitForm(formSubmit.closest('[' + UI.formAttr + ']'));
            return;
        }
        var sendEl = e.target.closest('[' + UI.sendAttr + ']');
        if (sendEl && scope.contains(sendEl)) {
            e.preventDefault();
            askFromWidget(sendEl.getAttribute(UI.sendAttr).trim());
            return;
        }
        // Chips a value prompt draws carry no send value; they still ask their label
        var chip = e.target.closest('.mago-chip, .mago-suggestion:not([href])');
        if (chip) {
            e.preventDefault();
            askFromWidget(chip.textContent.trim());
            return;
        }
        var submit = e.target.closest('.mago-field-row .mago-btn');
        if (submit) {
            var field = submit.parentNode.querySelector('.mago-field-input');
            if (field && field.value.trim()) askFromWidget(field.value.trim());
        }
    });

    msgs.addEventListener('keydown', function(e) {
        if (e.key !== 'Enter' || !e.target.classList.contains('mago-field-input') || !e.target.closest('.mago-message-content')) {
            return;
        }
        var form = e.target.closest('[' + UI.formAttr + ']');
        if (form) {
            // Enter in a description starts a new line; in a one-line field it sends the form.
            if (e.target.tagName === 'TEXTAREA') return;
            e.preventDefault();
            submitForm(form);
            return;
        }
        e.preventDefault();
        if (e.target.value.trim()) askFromWidget(e.target.value.trim());
    });

    // An answered write comes back as the card it ended on: the S03 line with its request and
    // duration, the S04 card when it failed, or a muted line when it was declined. Without the
    // stored outcome there is nothing to tell these apart, so the row stays as it was asked.
    // A superseded proposal never ran and was not declined; its line says what happened to it.
    function supersededTitle(title) {
        return title + ' — ' + t('not run, replaced by your newer message');
    }

    function restoreWriteResult(msgEl, tools) {
        var first = tools[0] || null;
        if (!first || !first.status) return;

        var title = skillTitle(first.name);
        if (first.status === 'superseded') {
            title = supersededTitle(title);
        }
        var failed = tools.filter(function(t) { return t.status === 'failed'; })[0];
        if (failed) {
            msgEl.appendChild(UI.skillFailed({
                title: title + ' failed',
                text: failed.status_error || 'The action did not complete.',
                code: tools.length === 1 ? failed.name : null
            }));
            return;
        }

        // The live card sums every tool in the run; the restored one has to add up the same way
        // or a bulk confirmation comes back showing only its first action's time.
        var total = tools.reduce(function(sum, t) { return sum + (parseInt(t.status_duration_ms, 10) || 0); }, 0);
        var single = tools.length === 1 ? first : null;
        msgEl.appendChild(UI.skillLine({
            title: title,
            action: single && single.input ? single.input.action : null,
            duration: formatDuration(total),
            state: first.status === 'skipped' || first.status === 'superseded' ? 'skipped' : 'done',
            request: single ? single.input : undefined
        }));
    }

    // The live card measures in the browser and prints one decimal with a comma; a restored one
    // reads the server's milliseconds and has to land on the same shape.
    function formatDuration(ms) {
        var value = parseInt(ms, 10);
        if (!value) return undefined;

        return (value / 1000).toFixed(1).replace('.', ',') + 's';
    }

    // Draw a stored row's tools the way the live stream drew them: the tag, then the read-only
    // line with the outcome it ended on. A call that was denied or left unticked stored no status
    // and gets no line, exactly as it had none while the answer streamed.
    function replayTools(msgEl, tools, cardTools) {
        tools.forEach(function(t) {
            if (!t.name) return;
            addToolTag(msgEl, t.name);
            // A write is drawn as its own result card, which is what it collapsed into live; a
            // read line beside it would be a step the admin never saw.
            if (cardTools && cardTools.indexOf(t) !== -1) return;
            if (t.status !== 'done' && t.status !== 'failed') return;
            updateToolStatus(msgEl, t.name, 'running', t.status_message);
            updateToolStatus(msgEl, t.name, t.status, t.status_error, t.status_done_message);
        });
        addExportRows(msgEl, tools.filter(function(t) {
            return t.exportable && t.status === 'done' && !(cardTools && cardTools.indexOf(t) !== -1);
        }));
    }

    // Stored tool calls come back as a JSON string from the database and as an array from the
    // stream, and a half-written row can hold neither.
    // A value in a route is sent percent-encoded, as PHP's rawurlencode writes it; everywhere else
    // in a previewed call it is sent as it is. Every string of the call is text on the card.
    function previewedCallsWithValues(calls, tokens) {
        var encoded = {};
        Object.keys(tokens || {}).forEach(function(token) {
            encoded[token] = encodeURIComponent(String(tokens[token])).replace(/[!'()*]/g, function(c) {
                return '%' + c.charCodeAt(0).toString(16).toUpperCase();
            });
        });
        function withValues(value, map) {
            if (typeof value === 'string') return vaultTokens.replaceTokens(value, map);
            if (Array.isArray(value)) return value.map(function(item) { return withValues(item, map); });
            if (value !== null && typeof value === 'object') {
                var out = {};
                Object.keys(value).forEach(function(key) { out[key] = withValues(value[key], map); });
                return out;
            }
            return value;
        }
        return calls.map(function(call) {
            var shown = withValues(call, tokens);
            if (call && typeof call.path === 'string') {
                shown.path = vaultTokens.replaceTokens(call.path, encoded);
            }
            return shown;
        });
    }

    function parseToolCalls(m) {
        if (!m || !m.tool_calls) return [];
        try {
            var tc = typeof m.tool_calls === 'string' ? JSON.parse(m.tool_calls) : m.tool_calls;
            return Array.isArray(tc) ? tc : [];
        } catch (e) {
            return [];
        }
    }

    function addToolTag(msgEl, toolName) {
        var tags = msgEl.querySelector('.mago-tool-tags');
        if (!tags) return;
        var tag = document.createElement('span');
        tag.className = 'mago-tool-tag';
        tag.innerHTML = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M14.7 6.3a1 1 0 0 0 0 1.4l1.6 1.6a1 1 0 0 0 1.4 0l3.77-3.77a6 6 0 0 1-7.94 7.94l-6.91 6.91a2.12 2.12 0 0 1-3-3l6.91-6.91a6 6 0 0 1 7.94-7.94l-3.76 3.76z"/></svg>'
            + esc(toolName);
        tags.insertBefore(tag, tags.querySelector(':scope > .mago-tool-more'));
        foldTools(msgEl);
    }

    // #312: a turn that runs the same read twenty times should not push the answer off screen.
    // Each row shows its first TOOL_FOLD_LIMIT entries and folds the rest behind a toggle; both
    // toggles open both rows. A running or failed line is never folded, the admin has to see what
    // is happening and what broke. Runs after every tag and status change, live and on reload.
    var TOOL_FOLD_LIMIT = 5;

    function foldTools(msgEl) {
        var tags = msgEl.querySelector('.mago-tool-tags');
        var trace = msgEl.querySelector('.mago-tool-trace');
        var tagCount = tags ? foldRow(tags, '.mago-tool-tag:not(.mago-tool-more)', function() { return true; }) : 0;
        var lineCount = trace ? foldRow(trace, '.mago-tool-status', function(line) {
            return line.classList.contains('is-done') && !line.classList.contains('is-failed');
        }) : 0;
        var expanded = msgEl.classList.contains('is-tools-expanded');
        // Open, one "Show less" is enough: under the trace, or on the tags when only they fold.
        var lineLabel = lineCount ? (expanded ? t('Show less') : t('…and %1 more tool calls', lineCount)) : '';
        var tagLabel = tagCount ? (expanded ? (lineLabel ? '' : t('Show less')) : t('+%1', tagCount)) : '';

        if (tags) setFoldToggle(msgEl, tags, tagLabel, 'mago-tool-tag');
        if (trace) setFoldToggle(msgEl, trace, lineLabel, 'mago-readline');
    }

    // Marks the entries past the limit that may fold and returns how many did.
    function foldRow(row, selector, mayFold) {
        var folded = 0;
        row.querySelectorAll(':scope > ' + selector).forEach(function(item, index) {
            var fold = index >= TOOL_FOLD_LIMIT && mayFold(item);
            item.classList.toggle('is-folded', fold);
            if (fold) folded++;
        });
        return folded;
    }

    // The toggle is always the last child of its row; an empty label removes it.
    function setFoldToggle(msgEl, row, label, styleClass) {
        var toggle = row.querySelector(':scope > .mago-tool-more');
        if (!label) {
            if (toggle) toggle.remove();
            return;
        }
        if (!toggle) {
            toggle = document.createElement('button');
            toggle.type = 'button';
            toggle.className = 'mago-tool-more ' + styleClass;
            toggle.addEventListener('click', function() {
                msgEl.classList.toggle('is-tools-expanded');
                foldTools(msgEl);
                // Opening removes the +N chip; keep keyboard focus on the toggle that is left
                if (!toggle.isConnected) {
                    var next = msgEl.querySelector('.mago-tool-more');
                    if (next) next.focus();
                }
            });
        }
        toggle.textContent = label;
        toggle.setAttribute('aria-expanded', msgEl.classList.contains('is-tools-expanded') ? 'true' : 'false');
        row.appendChild(toggle);
    }

    // Errors land as a callout (W18) under whatever text already streamed.
    function showError(msgEl, text) {
        msgEl.appendChild(UI.callout({tone: 'danger', text: text || 'Unknown error'}));
        msgs.scrollTop = msgs.scrollHeight;
    }















    function showGreeting() {
        chat.classList.add('is-empty');
        setSubtitle('');
        loadAddons();
    }

    var addonsAsked = false;

    // The newest add-ons, asked for once the welcome state is on screen.
    //
    // This is the whole reason there is an endpoint for it: the panel is on every admin page, so
    // fetching while a page renders would put someone else's server in the path of all of them, and
    // firing on load would cost a request on every page view for a section most of them never show.
    function loadAddons() {
        var host = document.getElementById('mago-addons');
        if (addonsAsked || !host || !config.addonsUrl || !chat.classList.contains('is-open')) {
            return;
        }
        addonsAsked = true;

        fetch(config.addonsUrl, {credentials: 'same-origin'})
            .then(function (r) { return r.json(); })
            .then(function (d) {
                var addons = (d && d.addons) || [];
                if (!addons.length) {
                    return;
                }

                var label = document.createElement('div');
                label.className = 'mago-welcome-label';
                label.textContent = t('New available add-ons');

                // Heading and link share one row, so the link reads as part of the
                // section rather than as a footer under the last card.
                var head = document.createElement('div');
                head.className = 'mago-addons-head';
                head.appendChild(label);

                if (d.more_url) {
                    var more = document.createElement('a');
                    more.className = 'mago-addons-more';
                    more.href = d.more_url;
                    more.target = '_blank';
                    more.rel = 'noopener noreferrer';
                    more.textContent = t('All add-ons');
                    head.appendChild(more);
                }

                var list = document.createElement('div');
                list.className = 'mago-addons';
                addons.forEach(function (addon) {
                    list.appendChild(addonCard(addon));
                });

                host.appendChild(head);
                host.appendChild(list);
                host.hidden = false;
            })
            .catch(function () {
                // No add-ons is a normal answer; it is never worth telling the admin about.
            });
    }

    // Built node by node with textContent: every value here came off the network.
    function addonCard(addon) {
        var card = document.createElement(addon.url ? 'a' : 'div');
        card.className = 'mago-addon';
        if (addon.url) {
            card.href = addon.url;
            card.target = '_blank';
            card.rel = 'noopener noreferrer';
        }

        var icon = document.createElement('span');
        icon.className = 'mago-addon-icon';
        icon.setAttribute('aria-hidden', 'true');
        icon.textContent = addon.icon || '\u25C6';

        var name = document.createElement('span');
        name.className = 'mago-addon-name';
        name.textContent = addon.name || '';

        var title = document.createElement('span');
        title.className = 'mago-addon-title';
        title.appendChild(name);

        var released = releaseDate(addon.released_at);
        if (released) {
            var date = document.createElement('span');
            date.className = 'mago-addon-date';
            date.textContent = released;
            title.appendChild(date);
        }

        var body = document.createElement('span');
        body.className = 'mago-addon-body';
        body.appendChild(title);

        if (addon.description) {
            var text = document.createElement('span');
            text.className = 'mago-addon-text';
            text.textContent = addon.description;
            body.appendChild(text);
        }

        card.appendChild(icon);
        card.appendChild(body);
        return card;
    }

    // The feed dates a release as a plain day (2026-09-24); the card shows it short,
    // in the browser's own locale. A date it cannot read is left out rather than
    // printed as "Invalid Date".
    function releaseDate(value) {
        if (!value) {
            return '';
        }
        var d = new Date(value + 'T00:00:00Z');
        if (isNaN(d.getTime())) {
            return '';
        }
        return d.toLocaleDateString([], {month: 'short', day: 'numeric', timeZone: 'UTC'});
    }

    var starters = chat.querySelectorAll('.mago-starter');
    for (var si = 0; si < starters.length; si++) {
        starters[si].onclick = function() {
            var question = this.getAttribute('data-question');
            if (!question || busy) return;
            input.value = question;
            send();
        };
    }

    function send() {
        var text = input.value.trim();
        if (!text || busy) return;
        if (voiceInput) voiceInput.cancel();
        hideSlashMenu();
        input.value = '';
        sendBtn.classList.add('is-idle');
        autoGrow();
        updatePrivacyHint('');
        setBusy(true);
        supersedeOpenCards();
        addTextMsg('user', text);

        var msg = null;
        var content = null;
        var full = '';
        let tokens = {};

        /* The form's fields register over several ticks, and a Page Builder field only once its
           stage has initialised. Sending straight away describes a form that is genuinely missing
           fields, and nothing downstream can tell that from a form that really has none, so the
           request waits for the count to stop moving. Bounded, because a form that never settles
           must not hold the message hostage: the snapshot is sent as-is and reports itself early. */
        if (!formBridge) {
            postMessage();

            return;
        }

        formBridge.whenFieldsSettled(FORM_SETTLE_TIMEOUT_MS, postMessage);

        function postMessage(settled) {
        fetch(config.streamUrl, {
            method: 'POST',
            headers: {'Content-Type':'application/json','X-Requested-With':'XMLHttpRequest'},
            body: JSON.stringify({message:text, conversation_id:conversationId, form_key:formKey, page_context:buildPageContext(settled)}),
            credentials: 'same-origin'
        }).then(function(r) {
            if (!r.ok) {
                throw new Error('HTTP ' + r.status);
            }
            var ct = r.headers.get('content-type') || '';
            if (ct.indexOf('text/event-stream') === -1) {
                return r.text().then(function(t) {
                    throw new Error('Expected SSE but got: ' + ct.substring(0, 50));
                });
            }
            var reader = r.body.getReader();
            var dec = new TextDecoder();
            var buf = '', evt = '';
            var gotDone = false;
            var writeToolDetected = false;
            var exportableCalls = [];
            var applyResult = null;
            var applyPending = false;
            var doneReached = false;

            // apply() now waits on a real signal (its form's provider component, task 009) before
            // writing anything, so its outcome can arrive after the "done" event that already ended
            // the turn. Whichever of the two happens second is what reports it, so the outcome
            // message still lands after the model's own reply either way, exactly as it did when
            // apply() was synchronous.
            function handleApplyOutcome(result) {
                applyPending = false;
                applyResult = result;

                if (doneReached) {
                    reportApplyOutcome(applyResult);
                    applyResult = null;
                }
            }

            function processLine(ln) {
                ln = ln.trim();
                if (ln.indexOf('event: ')===0) { evt=ln.substring(7); }
                else if (ln.indexOf('data: ')===0) {
                    try { var d=JSON.parse(ln.substring(6)); } catch(e){return;}
                    if (evt==='text'&&d.text) {
                        if (!msg) { loading.style.display='none'; msg=addMsg('assistant',''); content=msg.querySelector('.mago-message-content'); }
                        tokens = vaultTokens.merge(tokens, d.tokens);
                        full+=d.text; content.innerHTML=renderStreamingMd(full, tokens); msgs.scrollTop=msgs.scrollHeight;
                    }
                    // The server caught a raw JSON/XML dump in the finished reply and is re-presenting it,
                    // or dropped a write proposed before its instructions were read: drop what streamed
                    // so the next answer streams into a clean message.
                    else if (evt==='replace') {
                        if (content) { full=''; content.innerHTML=''; }
                    }
                    else if (evt==='conversation') { conversationId=d.conversation_id; saveState(); }
                    else if (evt==='tool_call') {
                        if (!msg) { loading.style.display='none'; msg=addMsg('assistant',''); content=msg.querySelector('.mago-message-content'); }
                        addToolTag(msg, d.name);
                    }
                    else if (evt==='tool_status') {
                        if (!msg) { loading.style.display='none'; msg=addMsg('assistant',''); content=msg.querySelector('.mago-message-content'); }
                        updateToolStatus(msg, d.name, d.status, d.message, d.done_message);
                        if (d.status === 'done' && d.exportable) exportableCalls.push(d);
                    }
                    else if (evt==='form_apply') { applyPending = true; applyFormDirective(d, handleApplyOutcome); }
                    else if (evt==='confirm') {
                        writeToolDetected = true;
                        if (!msg) { loading.style.display='none'; msg=addMsg('assistant',''); content=msg.querySelector('.mago-message-content'); }
                        releaseInput();
                        // The event names the stored proposal (#332), so this card's Allow and
                        // Reject act on exactly the message it was drawn for.
                        showConfirmButtons(msg, {messageId: d.message_id, conversationId: conversationId}, d.tools || []);
                    }
                    else if (evt==='done') {
                        gotDone = true;
                        if (content && full) { content.innerHTML = renderMd(full, tokens); }
                        if(d.conversation_id) conversationId=d.conversation_id;
                        saveState(); releaseInput();
                        if (d.message_id && msg && !d.pending_confirmation) {
                            attachFeedback(msg, d.message_id, null);
                            addExportRows(msg, exportableCalls);
                        }
                        exportableCalls = [];
                        if (d.pending_confirmation && msg && !writeToolDetected) {
                            showConfirmButtons(msg, {messageId: d.message_id, conversationId: conversationId}, []);
                        }
                        announceReply(msg);
                        if (!d.pending_confirmation && writeToolDetected) {
                            writeToolDetected = false;
                        }
                        doneReached = true;
                        if (!applyPending) {
                            reportApplyOutcome(applyResult);
                            applyResult = null;
                        }
                        keepNavigateStatusLast();
                    }
                    else if (evt==='error') {
                        if (!msg) { loading.style.display='none'; msg=addMsg('assistant',''); content=msg.querySelector('.mago-message-content'); }
                        showError(msg, d.error);
                    }
                }
            }

            function read(res) {
                buf += res.done ? dec.decode() : dec.decode(res.value, {stream:true});
                var lines = buf.split('\n'); buf = res.done ? '' : lines.pop();
                lines.forEach(processLine);
                if (res.done || gotDone) {
                    releaseInput();
                    return;
                }
                return reader.read().then(read);
            }
            return reader.read().then(read);
        }).catch(function(e) {
            releaseInput();
            if (!msg) { msg=addMsg('assistant',''); content=msg.querySelector('.mago-message-content'); }
            showError(msg, 'Connection error: ' + e.message);
        });
        }
    }

    // S01: a write action asks first. The card names the skill, lists the
    // parameters it will run with and offers Allow / Not now. Once allowed it
    // turns into the S02 progress card, and when the run finishes into the S03
    // collapsed line; "Not now" leaves a muted line and no call is made.
    function isFormWrite(tool) {
        return !!tool && tool.name === 'page_form' && !!tool.input && tool.input.action === 'write_fields';
    }

    // Cards still waiting for an answer, each as a teardown that retires it. The server supersedes
    // every open proposal when a new message is stored (#332), and the panel mirrors that here so
    // no retired proposal is left with live buttons.
    var openConfirmCards = [];

    function supersedeOpenCards() {
        openConfirmCards.splice(0).forEach(function(retire) { retire(); });
    }

    // ids = {messageId, conversationId}: the confirm endpoints key on the message that asked.
    function showConfirmButtons(msgEl, ids, tools) {
        ids = ids || {};
        // Prevent duplicate confirm cards
        if (msgEl.querySelector('.mago-confirm-actions')) return;

        // What the model asked for, and below it, for a tool that names the calls it will make,
        // what is sent: the route and the body, with what the tool adds itself. Both, because a
        // value the model chose may only steer a lookup (which record is written) and be in no body.
        function cardParams(tool) {
            var asked = UI.paramsFromInput(tool.input);
            if (!tool.calls || !tool.calls.length) {
                return asked;
            }
            return [{section: t('Asked for')}].concat(asked, UI.paramsFromCalls(tool.calls, {
                sends: t('Sent'),
                wrapped: t('fields of'),
                store: t('store view'),
                onlyIf: t('only if')
            }));
        }

        tools = tools || [];
        var first = tools[0] || null;
        var title = first ? skillTitle(first.name) : 'Confirm action';
        var text = first && first.description ? first.description : 'I want to perform an action. Allow this?';

        /* A form write is the one confirmation the tool's own description cannot describe: what
           matters is which fields change and from what, read off the form open right now. The
           heading comes from chat/confirm-text.js and the field list from UI.fieldChanges, both as
           DOM with every value a text node; every field is listed, a long value folded but never
           cut. It replaces both the description and the parameter table, which would otherwise
           show the raw directive JSON. Every other tool keeps the generic card. */
        var formWriteMessage = isFormWrite(first) ? buildFormWriteMessage(first) : null;
        var hooks = {actions: 'mago-confirm-actions', allow: 'mago-btn--confirm', confirm: 'mago-btn--confirm', later: 'mago-btn--reject', cancel: 'mago-btn--reject'};
        var irreversible = tools.filter(function(t) { return t.irreversible; });
        var cautioned = tools.filter(function(t) { return t.caution; });
        var card;

        if (tools.length > 1) {
            // S08: several writes in one turn become a tick list; only the ticked ones run.
            title = tools.length + ' actions';
            card = UI.skillBulk({
                title: title,
                text: 'Tick each action you want to run. Nothing is ticked for you.',
                labels: {allArguments: t('Show all arguments'), fullValue: t('Show full value')},
                notice: irreversible.length ? UI.callout({tone: 'danger', text: irreversible.length + ' of these cannot be undone: ' + irreversible.map(function(t) { return toolLabel(t); }).join(', ') + '.'})
                    : cautioned.length ? UI.callout({
                        tone: 'warn',
                        text: t('Check these before you run them, and run only what you asked for yourself:') + ' '
                            + cautioned.map(function(c) { return toolLabel(c) + ': ' + (c.impacts || []).slice(0, 2).join(' '); }).join(' ')
                    }) : null,
                items: tools.map(function(t, i) {
                    return {id: t.id || String(i), label: toolLabel(t), meta: summarizeInput(t.input), params: cardParams(t), needsAck: !!(t.irreversible || t.caution)};
                }),
                ackLabel: irreversible.length ? t('I understand what these change, and that some cannot be undone') : t('I understand what these change'),
                confirmLabel: function(n) { return 'Run ' + n; },
                classes: hooks,
                // The server runs a ticked irreversible or cautioned write only with this acknowledgement
                onConfirm: function(ids, items, e, acknowledged) { decide(true, ids, acknowledged); },
                onLater: function() { decide(false); }
            });
        } else if (first && (first.irreversible || first.caution)) {
            // S07: the write has no undo, or changes something to weigh first (#245), so it asks with
            // its impact list and a ticked acknowledgement.
            card = UI.skillIrreversible({
                title: title,
                tool: first.name,
                text: text,
                params: cardParams(first),
                impacts: first.impacts || [],
                ackLabel: first.irreversible ? 'I understand this cannot be undone' : t('I understand what this changes'),
                confirmLabel: 'Allow',
                classes: hooks,
                // The button only fires once the box is ticked; the server checks that it was
                onConfirm: function() { decide(true, null, true); },
                onCancel: function() { decide(false); }
            });
        } else {
            // S01: a reversible write asks with its parameters and a plain Allow.
            card = UI.skillAsk({
                title: title,
                tool: first ? first.name : null,
                text: formWriteMessage || text,
                params: formWriteMessage || !first ? [] : cardParams(first),
                classes: hooks,
                onAllow: function() { decide(true); },
                onLater: function() { decide(false); }
            });
        }
        var actions = card.querySelector('.mago-confirm-actions');
        // A write carrying a value that was masked for privacy (#114) is allowed, but only with that value in plain sight.
        if (tools.some(function(t) { return t.sensitive; })) {
            actions.parentNode.insertBefore(UI.callout({tone: 'warn', text: t('This writes values that were masked for privacy: personal or customer data, such as a name, an email address or an order number. Check them before you allow it.')}), actions);
        }
        // A write that comes from another module's manifest names that module: Mago shows the call, the
        // module decided what it does.
        var origins = tools.map(function(tool) { return tool.origin; }).filter(function(origin, index, all) {
            return origin && all.indexOf(origin) === index;
        });
        if (origins.length) {
            actions.parentNode.insertBefore(UI.callout({tone: 'info', text: t('From the module %1, not verified by Mago.', origins.join(', '))}), actions);
        }
        msgEl.appendChild(card);
        msgs.scrollTop = msgs.scrollHeight;

        var decided = false;
        // A new message supersedes this proposal on the server (#332); the card follows by turning
        // into a muted line that says so, so it cannot be clicked and does not read as declined.
        openConfirmCards.push(function() {
            if (decided) return;
            decided = true;
            card.replaceWith(UI.skillLine({title: supersededTitle(title), action: first && first.input ? first.input.action : null, state: 'skipped'}));
            sessionLog.write(title, first && first.input ? first.input.action : null, 'skipped');
        });
        // One answer per card: a second click (or a double click) must not send a second confirm.
        // A single card sends no tool_call_ids: its proposal may bundle reads the card never
        // listed, and those must keep running with the write (#332). Only the tick list selects.
        function decide(allowed, selectedIds, acknowledged) {
            if (decided) return;
            decided = true;
            actions.innerHTML = '';
            actions.appendChild(UI.spinner());
            getMessageId(function(mid) {
                if (allowed) {
                    var running = UI.skillRunning({title: title, progress: 30});
                    card.replaceWith(running);
                    var run = {card: running, title: title, tools: tools, startedAt: Date.now(), acknowledged: !!acknowledged};
                    if (selectedIds) {
                        run.selected = selectedIds;
                        run.skipped = tools.filter(function(t, i) { return selectedIds.indexOf(t.id || String(i)) === -1; });
                    }
                    handleConfirm(mid, run);
                } else {
                    card.replaceWith(UI.skillLine({title: title, action: first && first.input ? first.input.action : null, state: 'skipped'}));
                    sessionLog.write(title, first && first.input ? first.input.action : null, 'skipped');
                    handleReject(mid);
                }
            });
        }

        // Only the id the card was built with. Looking up "the conversation's pending proposal"
        // instead answered an older card with the newest proposal (#332), and with nothing pending
        // it polled forever; a card that lost its id hands itself back as failed instead.
        function getMessageId(callback) {
            var messageId = parseInt(ids.messageId, 10);
            if (messageId) {
                callback(messageId);
                return;
            }

            failLookup('The action could not be linked to the message that proposed it. Ask again to get a fresh card.');
        }

        // The spinner replaced the buttons, so a lookup that cannot resolve has to hand the card
        // back rather than sit there: the write never ran and the admin can still ask again.
        function failLookup(text) {
            card.replaceWith(UI.skillFailed({
                title: title + ' failed',
                text: text,
                code: first ? first.name : null
            }));
            setBusy(false);
        }
    }

    function buildFormWriteMessage(tool) {
        var intro = document.createElement('div');
        var footer = document.createElement('div');
        intro.appendChild(formatWriteFieldsIntro(tool));
        [formatWriteFieldsFooter(), t('Allow this?')].forEach(function(sentence) {
            var paragraph = document.createElement('p');
            paragraph.textContent = sentence;
            footer.appendChild(paragraph);
        });
        var message = document.createElement('div');
        message.className = 'mago-form-write-message';
        message.appendChild(intro);
        message.appendChild(UI.fieldChanges({
            changes: describeWriteFieldChanges(tool),
            hiddenLabel: t('(hidden)'),
            previewLength: confirmValuePreviewLength,
            labels: {fullValue: t('Show full value')}
        }));
        message.appendChild(footer);
        return message;
    }

    // run = {card, title, tools, startedAt}: the S02 card that replaced the
    // question; tool_status events feed its step list and "done" collapses it.
    function handleConfirm(messageId, run) {
        setBusy(true);
        var msg = null, content = null, full = '';
        let tokens = {};

        var failureMessage = '';

        // The S02 card ends as the S03 line (done) or the S04 card (failed); the log gets a row either way.
        function finishRun(state) {
            if (!run || !run.card || !run.card.parentNode) return;
            var first = run.tools && run.tools[0];
            var action = run.tools && run.tools.length === 1 && first && first.input ? first.input.action : null;
            var seconds = run.durationMs
                ? formatDuration(run.durationMs)
                : ((Date.now() - run.startedAt) / 1000).toFixed(1).replace('.', ',') + 's';
            if (state === 'failed') {
                run.card.replaceWith(UI.skillFailed({
                    title: run.title + ' failed',
                    text: failureMessage || 'The action did not complete.',
                    code: first && run.tools.length === 1 ? first.name : null
                }));
            } else {
                run.card.replaceWith(UI.skillLine({
                    title: run.title,
                    action: action,
                    duration: seconds,
                    state: state,
                    request: run.tools && run.tools.length === 1 && first ? first.input : undefined
                }));
            }
            (run.tools || []).forEach(function(t, i) {
                var skipped = run.skipped && run.skipped.indexOf(t) !== -1;
                sessionLog.write(skillTitle(t.name), t.input ? t.input.action : null, skipped ? 'skipped' : state);
            });
            run.card = null;
        }

        var body = {message_id: messageId, form_key: formKey, page_context: buildPageContext()};
        if (run && run.acknowledged) {
            body.acknowledged = true;
        }
        if (run && run.selected) {
            body.tool_call_ids = run.selected;
        }

        fetch(config.confirmUrl, {
            method: 'POST',
            headers: {'Content-Type':'application/json','X-Requested-With':'XMLHttpRequest'},
            body: JSON.stringify(body),
            credentials: 'same-origin'
        }).then(function(r) {
            var ct = r.headers.get('content-type') || '';
            if (ct.indexOf('text/event-stream') === -1) {
                return r.json().then(function(d) {
                    releaseInput();
                    finishRun(d.error ? 'failed' : 'done');
                    if (d.error) showError(addMsg('assistant', ''), d.error);
                });
            }
            var reader = r.body.getReader();
            var dec = new TextDecoder();
            var buf = '', evt = '';
            var failed = false;
            var activeStep = null;

            var applyResult = null;
            var applyPending = false;
            var chainedTools = null;
            var exportableCalls = [];
            var doneReached = false;

            // See send()'s own copy of this same helper: apply() waits on a real signal (its form's
            // provider component, task 009) before writing anything, so its outcome can arrive after
            // the "done" event that already ended the turn.
            function handleApplyOutcome(result) {
                applyPending = false;
                applyResult = result;

                if (doneReached) {
                    reportApplyOutcome(applyResult);
                    applyResult = null;
                }
            }

            function processLine(ln) {
                ln = ln.trim();
                if (ln.indexOf('event: ')===0) { evt=ln.substring(7); }
                else if (ln.indexOf('data: ')===0) {
                    try { var d=JSON.parse(ln.substring(6)); } catch(e){return;}
                    if (evt==='text'&&d.text) {
                        if (!msg) { loading.style.display='none'; msg=addMsg('assistant',''); content=msg.querySelector('.mago-message-content'); }
                        tokens = vaultTokens.merge(tokens, d.tokens);
                        full+=d.text; content.innerHTML=renderStreamingMd(full, tokens); msgs.scrollTop=msgs.scrollHeight;
                    }
                    // The server dropped what streamed (a raw data dump, or a write proposed before its
                    // instructions were read): the next turn streams into a clean message.
                    else if (evt==='replace') {
                        if (content) { full=''; content.innerHTML=''; }
                    }
                    else if (evt==='tool_call') {
                        if (!msg) { loading.style.display='none'; msg=addMsg('assistant',''); content=msg.querySelector('.mago-message-content'); }
                        addToolTag(msg, d.name);
                    }
                    else if (evt==='tool_status') {
                        // The confirmed write reports into the progress card; anything
                        // after it (follow-up reads) goes under the new answer.
                        if (run && run.card) {
                            if (d.status === 'running') {
                                activeStep = run.card.magoAddStep({label: d.message || d.name, state: 'active'});
                            } else if (d.status === 'failed') {
                                failed = true;
                                failureMessage = d.message || failureMessage;
                                if (activeStep) { activeStep.magoSetState('failed'); activeStep = null; }
                            } else if (d.status === 'done' && activeStep) {
                                activeStep.magoSetState('done');
                                activeStep = null;
                                run.card.magoUpdate({progress: 90});
                            }
                            // The server timed the write itself. Printing its number instead of
                            // the round trip keeps the card the same after a reload.
                            if (d.duration_ms) { run.durationMs = (run.durationMs || 0) + d.duration_ms; }
                        } else {
                            if (!msg) { loading.style.display='none'; msg=addMsg('assistant',''); content=msg.querySelector('.mago-message-content'); }
                            updateToolStatus(msg, d.name, d.status, d.message, d.done_message);
                            if (d.status === 'done' && d.exportable) exportableCalls.push(d);
                        }
                    }
                    else if (evt==='form_apply') { applyPending = true; applyFormDirective(d, handleApplyOutcome); }
                    // The follow-up turn proposed another write: its card needs the tools' details
                    // (and their irreversible and caution flags) like a first proposal, or it
                    // asks without the acknowledgement the server requires.
                    else if (evt==='confirm') {
                        if (!msg) { loading.style.display='none'; msg=addMsg('assistant',''); content=msg.querySelector('.mago-message-content'); }
                        chainedTools = d.tools || [];
                    }
                    else if (evt==='done') {
                        if (content && full) { content.innerHTML = renderMd(full, tokens); }
                        if (d.conversation_id) conversationId=d.conversation_id;
                        saveState(); releaseInput();
                        finishRun(failed ? 'failed' : 'done');
                        doneReached = true;
                        if (!applyPending) {
                            reportApplyOutcome(applyResult);
                            applyResult = null;
                        }
                        if (d.message_id && msg && !d.pending_confirmation) {
                            attachFeedback(msg, d.message_id, null);
                            addExportRows(msg, exportableCalls);
                        }
                        exportableCalls = [];
                        if (d.pending_confirmation && msg) {
                            showConfirmButtons(msg, {messageId: d.message_id, conversationId: conversationId}, chainedTools || []);
                        }
                        announceReply(msg);
                        keepNavigateStatusLast();
                    }
                    else if (evt==='error') {
                        failed = true;
                        failureMessage = failureMessage || d.error || '';
                        if (!msg) { loading.style.display='none'; msg=addMsg('assistant',''); content=msg.querySelector('.mago-message-content'); }
                        showError(msg, d.error);
                    }
                }
            }

            function read(res) {
                if (res.done) {
                    buf += dec.decode();
                    if (buf.trim()) {
                        var lines = buf.split('\n');
                        lines.forEach(processLine);
                    }
                    releaseInput();
                    finishRun(failed ? 'failed' : 'done');
                    return;
                }
                buf += dec.decode(res.value, {stream:true});
                var lines = buf.split('\n'); buf = lines.pop();
                lines.forEach(processLine);
                return reader.read().then(read);
            }
            return reader.read().then(read);
        }).catch(function(e) {
            releaseInput();
            finishRun('failed');
            showError(addMsg('assistant', ''), 'Error confirming action: ' + e.message);
        });
    }

    function handleReject(messageId) {
        fetch(config.rejectUrl, {
            method: 'POST',
            headers: {'Content-Type':'application/json','X-Requested-With':'XMLHttpRequest'},
            body: JSON.stringify({message_id: messageId, form_key: formKey}),
            credentials: 'same-origin'
        }).then(function(r) { return r.json(); }).then(function(d) {
            if (d && d.error) {
                showError(addMsg('assistant', ''), d.error);
                return;
            }
            addTextMsg('assistant', t('Action rejected. No changes were made.'));
        }).catch(function(e) {
            showError(addMsg('assistant', ''), e.message);
        });
    }

    // Restore state from sessionStorage on page load
    try {
        var wasOpen = sessionStorage.getItem(SS_KEY_OPEN) === '1';
        var savedConv = sessionStorage.getItem(SS_KEY_CONV);
        var wasFullsize = sessionStorage.getItem(SS_KEY_FULL) === '1';
        if (wasOpen) {
            if (savedConv) {
                conversationId = parseInt(savedConv, 10) || null;
                if (conversationId) {
                    loadConversation(conversationId);
                }
            }
            if (wasFullsize) {
                setFullsize(true);
            }
            openPanel();
        }
    } catch(e) {}
});
