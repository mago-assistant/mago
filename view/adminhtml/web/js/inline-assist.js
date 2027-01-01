/*
 * Copyright © Mago Assistant
 */

/**
 * Field assist: the assistant icon next to the label of the form field the administrator is on.
 *
 * Focus or hover a field and the icon appears beside its label; click it, or press Ctrl+I (Cmd+I on
 * a Mac) in the field, and a popover opens by the field. What is typed there goes to the chat's
 * stream endpoint as a field assist turn (the "inline" part of the request names the field). A
 * proposed value comes back as an inline_proposal directive and is shown as a preview; "Use this
 * value" stages it through form-bridge, the same way a confirmed write_fields does, and Undo puts
 * back what the field held, from the popover or from the line left under the field. Nothing is
 * saved until the administrator clicks Save on the page.
 *
 * Which fields get the icon is form-bridge's isAssistableField(): the same fields the snapshot
 * describes with a value, minus disabled, write-blocked and rich text fields. A store view field
 * that follows the default value does get it: using a proposal there unticks "Use Default Value".
 */
define([
    'ko',
    'MagoAssistant_Mago/js/form-bridge',
    'MagoAssistant_Mago/js/chat/i18n',
    'MagoAssistant_Mago/js/vault-tokens',
    'MagoAssistant_Mago/js/inline-assist/stream',
    'MagoAssistant_Mago/js/inline-assist/preview',
    'MagoAssistant_Mago/js/inline-assist/position',
    'MagoAssistant_Mago/js/inline-assist/applied-marker',
    'MagoAssistant_Mago/js/inline-assist/rule-trees'
], function (ko, formBridge, createTranslator, vaultTokens, postStream, renderPreview, position, createAppliedMarkers, ruleTrees) {
    'use strict';

    var PROPOSAL_TYPE = 'inline_proposal';
    var FORM_WRITE_TYPE = 'form_write';
    var POPOVER_ID = 'mago-inline-popover';
    var SHORTCUT_KEY = 'i';
    var MAX_PARENT_HOPS = 12;
    var SUMMARY_VALUE_LENGTH = 60;
    var PRICE_PATH = /price|cost|amount|discount/i;

    var STATE_OPEN = 'open';
    var STATE_APPLIED = 'applied';
    var STATE_DISCARDED = 'discarded';

    var TOOL_STATUS = {
        field_assist: 'Preparing a proposal…',
        page_form: 'Reading the form…',
        docs_search: 'Looking it up in the documentation…'
    };

    return function startInlineAssist(options) {
        var config = options.config;
        var settings = config.inlineAssist || {};
        var t = createTranslator({i18n: settings.i18n || {}}).t;
        var assistantName = config.assistantName || 'Mago';
        var isMac = /Mac|iPhone|iPad/.test(navigator.platform || navigator.userAgent || '');
        var shortcutLabel = isMac ? '⌘I' : 'Ctrl+I';
        var markers = createAppliedMarkers({t: t, assistantName: assistantName, onAdded: position.revealAboveChatBar});

        /* One conversation per page visit: follow-up questions on this page keep their context,
           a new page starts clean. proposalStates tells the model, per field, what became of its
           last proposal for that field. */
        var conversationId = null;
        var proposalStates = {};
        var isKeyboardMode = false;
        var focused = null;
        var shown = null;
        var popover = null;
        /* Chrome sends mouse events without any movement when the layout changes under a still
           pointer. Only a pointer that really moved since the focus last moved the icon may move it
           to a hovered field, or it is pulled away from the field being typed in. */
        var lastPointer = {x: -1, y: -1};
        var hasPointerMoved = false;
        var trigger = createTrigger();

        /* The shortcut is only shown to someone working from the keyboard */
        document.addEventListener('keydown', function (event) {
            if (event.key === 'Tab' || event.key === 'Shift') {
                isKeyboardMode = true;
            }
        }, true);
        document.addEventListener('pointerdown', function () {
            isKeyboardMode = false;
        }, true);

        /* What became of a field's last proposal: sent with the next question about that field */
        function setProposalState(path, state) {
            proposalStates[path] = state;
        }

        function el(tag, className, text) {
            var node = document.createElement(tag);

            if (className) {
                node.className = className;
            }
            if (typeof text === 'string') {
                node.textContent = text;
            }

            return node;
        }

        function button(className, text, onClick) {
            var node = el('button', 'mago-inline-button ' + className, text);

            node.type = 'button';
            node.addEventListener('click', onClick);

            return node;
        }

        /**
         * The field component an element belongs to, through the Knockout binding it was rendered
         * with, or null when it belongs to none field assist may work on.
         *
         * @param {Element} element
         * @returns {Object|null}
         */
        function componentFor(element) {
            var node = element;
            var hops = 0;
            var data;

            while (node && node !== document.body && hops < MAX_PARENT_HOPS) {
                data = node.nodeType === 1 ? ko.dataFor(node) : null;
                if (data && typeof data.value === 'function' && typeof data.dataScope === 'string') {
                    return formBridge.isAssistableField(data) ? data : null;
                }
                node = node.parentNode;
                hops++;
            }

            return null;
        }

        function containerOf(element) {
            return element && element.closest ? element.closest('.admin__field') : null;
        }

        function labelOf(component) {
            var label = typeof component.label === 'function' ? component.label() : component.label;

            return label || component.index || '';
        }

        function createTrigger() {
            var node = el('button', 'mago-inline-trigger');

            node.type = 'button';
            node.tabIndex = -1;
            node.hidden = true;
            node.setAttribute('aria-haspopup', 'dialog');
            node.setAttribute('aria-expanded', 'false');
            node.appendChild(el('span', 'mago-inline-trigger-mark'));
            node.firstChild.setAttribute('aria-hidden', 'true');
            node.appendChild(el('kbd', 'mago-inline-trigger-key', shortcutLabel));
            node.lastChild.setAttribute('aria-hidden', 'true');
            node.addEventListener('mousedown', function (event) {
                event.preventDefault();
            });
            node.addEventListener('mouseleave', function (event) {
                if (!popover && shown && !shown.container.contains(event.relatedTarget)) {
                    restoreTriggerToFocused();
                }
            });
            document.body.appendChild(node);
            node.addEventListener('click', function (event) {
                event.preventDefault();
                event.stopPropagation();
                if (popover && shown && popover.container === shown.container) {
                    closePopover(true);

                    return;
                }
                if (shown) {
                    openPopover(shown.component, shown.container);
                }
            });

            return node;
        }

        /**
         * Puts the icon by the field's label (position.placeTrigger()). It lives on the body, not
         * in the field, so it never shifts the label or covers the input or its addons. From the
         * keyboard it also shows the shortcut, the only way to reach it without a mouse.
         */
        function showTrigger(component, container, isFromFocus) {
            shown = {component: component, container: container};
            trigger.setAttribute('aria-label', t('Ask %1 about %2', assistantName, labelOf(component)));
            trigger.title = t('Ask %1 about this field', assistantName) + ' (' + shortcutLabel + ')';
            trigger.classList.toggle('is-from-keyboard', !!isFromFocus && isKeyboardMode);
            trigger.hidden = !position.placeTrigger(trigger, container);
        }

        function hideTrigger() {
            shown = null;
            trigger.hidden = true;
        }

        function restoreTriggerToFocused() {
            if (popover) {
                return;
            }
            hasPointerMoved = false;
            if (focused && document.body.contains(focused.container)) {
                showTrigger(focused.component, focused.container, true);

                return;
            }
            hideTrigger();
        }

        function isInsideOpenPopover(target) {
            return !!popover && (popover.element.contains(target) || popover.container.contains(target) || trigger.contains(target));
        }

        /* While an answer is on its way the popover stays: clicking elsewhere to read another field
           is natural, and closing would throw away an answer that is already paid for. */
        function shouldCloseOnLeaving(target) {
            return !!popover && !popover.busy && !isInsideOpenPopover(target);
        }

        document.addEventListener('focusin', function (event) {
            var component;
            var container;

            if (popover && (popover.busy || isInsideOpenPopover(event.target))) {
                return;
            }
            if (popover) {
                closePopover(false);
            }
            component = componentFor(event.target);
            container = component ? containerOf(event.target) : null;
            focused = container ? {component: component, container: container} : null;
            restoreTriggerToFocused();
        });


        document.addEventListener('mousemove', function (event) {
            if (event.clientX !== lastPointer.x || event.clientY !== lastPointer.y) {
                hasPointerMoved = true;
            }
            lastPointer = {x: event.clientX, y: event.clientY};
        }, true);

        document.addEventListener('mouseover', function (event) {
            var container = containerOf(event.target);
            var component;

            if (!hasPointerMoved || popover || !container || (shown && shown.container === container) || trigger.contains(event.target)) {
                return;
            }
            component = componentFor(container);
            if (component) {
                showTrigger(component, container, false);
            }
        });

        document.addEventListener('mouseout', function (event) {
            var container = containerOf(event.target);

            if (!popover && container && shown && shown.container === container
                && !container.contains(event.relatedTarget) && !trigger.contains(event.relatedTarget)) {
                restoreTriggerToFocused();
            }
        });

        document.addEventListener('mousedown', function (event) {
            if (shouldCloseOnLeaving(event.target)) {
                closePopover(false);
            }
        }, true);

        document.addEventListener('keydown', function (event) {
            var key = String(event.key || '').toLowerCase();

            if (key === 'escape' && popover && isInsideOpenPopover(event.target)) {
                event.preventDefault();
                event.stopPropagation();
                closePopover(true);

                return;
            }
            if (!(event.ctrlKey || event.metaKey) || event.altKey || key !== SHORTCUT_KEY) {
                return;
            }
            if (!focused || !focused.container.contains(event.target)) {
                return;
            }
            event.preventDefault();
            if (popover && popover.container === focused.container) {
                popover.input.focus();

                return;
            }
            openPopover(focused.component, focused.container);
        }, true);

        function schedulePlacement() {
            if (!popover || popover.placementQueued) {
                return;
            }
            popover.placementQueued = true;
            window.requestAnimationFrame(function () {
                if (!popover) {
                    return;
                }
                popover.placementQueued = false;
                if (!position.place(popover.element, popover.body, popover.container)) {
                    closePopover(false);

                    return;
                }
                position.placeTrigger(trigger, popover.container);
            });
        }

        window.addEventListener('resize', function () {
            if (shown && !popover) {
                trigger.hidden = !position.placeTrigger(trigger, shown.container);
            }
            schedulePlacement();
        });

        function closePopover(returnFocus) {
            var state = popover;

            if (!state) {
                return;
            }
            popover = null;
            if (proposalStates[state.field.path] === STATE_OPEN) {
                setProposalState(state.field.path, STATE_DISCARDED);
            }
            if (state.controller) {
                state.controller.abort();
            }
            if (state.observer) {
                state.observer.disconnect();
            }
            state.element.remove();
            trigger.classList.remove('is-active');
            trigger.setAttribute('aria-expanded', 'false');
            trigger.removeAttribute('aria-controls');
            if (returnFocus && state.returnTo && document.body.contains(state.returnTo)) {
                state.returnTo.focus();
            }
            restoreTriggerToFocused();
        }

        function placeholderFor(field) {
            var isEmpty = field.value === null || field.value === '' || (Array.isArray(field.value) && !field.value.length);

            if (!settings.canPropose) {
                return t('Ask about %1', field.label || field.path);
            }
            if (field.kind === 'select' || field.kind === 'boolean') {
                return t('For example: which option fits this product?');
            }
            if (field.kind === 'multiselect') {
                return t('For example: add the ones that match the name');
            }
            if (field.kind === 'text' && PRICE_PATH.test(field.path)) {
                return t('For example: add 15%');
            }
            if (isEmpty) {
                return t('For example: fill it in from the rest of the form');
            }

            return field.kind === 'textarea' ? t('For example: make it shorter') : t('For example: rewrite this');
        }

        function openPopover(component, container) {
            var field = formBridge.describeField(component, settings.valueCap);
            var label = field.label || field.path;
            var element = el('div', 'mago-inline-popover');
            var header = el('div', 'mago-inline-header');
            var title = el('span', 'mago-inline-title', t('Ask %1 about %2', assistantName, label));
            var form = el('form', 'mago-inline-form');
            var input = el('textarea', 'mago-inline-input');
            var send = el('button', 'mago-inline-button mago-inline-send', t('Send'));
            var body = el('div', 'mago-inline-body');
            var content = el('div', 'mago-inline-content');
            var state;

            closePopover(false);

            element.id = POPOVER_ID;
            element.setAttribute('role', 'dialog');
            element.setAttribute('aria-labelledby', POPOVER_ID + '-title');
            title.id = POPOVER_ID + '-title';
            header.appendChild(title);
            header.appendChild(el('kbd', 'mago-inline-header-key', 'Esc'));
            header.lastChild.setAttribute('aria-hidden', 'true');
            header.appendChild(button('mago-inline-close', '×', function () { closePopover(true); }));
            header.lastChild.setAttribute('aria-label', t('Close'));

            input.rows = field.kind === 'textarea' ? 3 : 2;
            input.placeholder = placeholderFor(field);
            input.setAttribute('aria-label', settings.canPropose
                ? t('Ask a question or ask for a value. Enter sends, Escape closes.')
                : t('Ask a question about this field. Enter sends, Escape closes.'));
            send.type = 'submit';
            form.appendChild(input);
            form.appendChild(send);

            body.appendChild(content);
            element.appendChild(header);
            element.appendChild(form);
            element.appendChild(body);
            element.appendChild(el('div', 'mago-inline-actions'));
            element.appendChild(el('div', 'mago-inline-sr'));
            element.lastChild.setAttribute('aria-live', 'polite');
            document.body.appendChild(element);

            state = {
                element: element,
                container: container,
                component: component,
                field: field,
                returnTo: container.querySelector('input:not([type="hidden"]), select, textarea') || null,
                input: input,
                send: send,
                body: body,
                content: content,
                actions: element.querySelector('.mago-inline-actions'),
                sr: element.querySelector('.mago-inline-sr'),
                busy: false,
                lastMessage: '',
                controller: null,
                observer: null,
                placementQueued: false
            };
            popover = state;

            showTrigger(component, container, false);
            trigger.classList.add('is-active');
            trigger.setAttribute('aria-expanded', 'true');
            trigger.setAttribute('aria-controls', POPOVER_ID);

            if (typeof window.ResizeObserver === 'function') {
                state.observer = new window.ResizeObserver(schedulePlacement);
                state.observer.observe(document.body);
                state.observer.observe(content);
            }
            position.place(element, body, container);
            body.addEventListener('scroll', function () {
                position.markScrollable(body);
            }, {passive: true});

            element.addEventListener('keydown', function (event) {
                if (event.key === 'Tab') {
                    keepTabInside(state, event);
                }
            });
            input.addEventListener('keydown', function (event) {
                if (event.key === 'Enter' && !event.shiftKey && !event.isComposing) {
                    event.preventDefault();
                    form.requestSubmit();
                }
            });
            form.addEventListener('submit', function (event) {
                event.preventDefault();
                if (state.busy) {
                    stop(state);

                    return;
                }
                ask(state, input.value);
            });
            input.focus({preventScroll: true});
        }

        /**
         * Tab and Shift+Tab go round the popover's own controls instead of leaving for the end of
         * the page, where the popover lives in the DOM. Escape is the way out.
         */
        function keepTabInside(state, event) {
            var focusable = Array.prototype.filter.call(
                state.element.querySelectorAll('button, textarea, [href]'),
                function (node) {
                    return !node.disabled && node.getClientRects().length > 0;
                }
            );
            var first = focusable[0];
            var last = focusable[focusable.length - 1];

            if (!first) {
                return;
            }
            if (event.shiftKey && document.activeElement === first) {
                event.preventDefault();
                last.focus();
            } else if (!event.shiftKey && document.activeElement === last) {
                event.preventDefault();
                first.focus();
            }
        }

        /* An answer can arrive after the admin went on typing in another field; focus only moves
           into the popover when it was there already (or nowhere), so no keystroke lands here. */
        function focusInputIfStillHere(state) {
            var active = document.activeElement;

            if (!active || active === document.body || state.element.contains(active)) {
                state.input.focus({preventScroll: true});
            }
        }

        function setBusy(state, isBusy) {
            state.busy = isBusy;
            state.input.readOnly = isBusy;
            state.send.textContent = isBusy ? t('Stop') : t('Send');
            state.send.classList.toggle('is-stop', isBusy);
            state.element.classList.toggle('is-busy', isBusy);
        }

        function stop(state) {
            if (state.controller) {
                state.controller.abort();
            }
        }

        function announce(state, text) {
            state.sr.textContent = '';
            window.setTimeout(function () {
                state.sr.textContent = text;
            }, 50);
        }

        /**
         * Empties what the last answer showed and puts the new question on top, so a follow-up
         * still says what it answers.
         */
        function startAnswer(state, message) {
            var asked = el('p', 'mago-inline-asked');

            state.content.textContent = '';
            state.actions.textContent = '';
            asked.appendChild(el('span', 'mago-inline-tag', t('You')));
            asked.appendChild(document.createTextNode(message));
            state.content.appendChild(asked);
            state.status = state.content.appendChild(el('div', 'mago-inline-status', t('Thinking…')));
            state.skeleton = state.content.appendChild(el('div', 'mago-inline-skeleton'));
            state.skeleton.setAttribute('aria-hidden', 'true');
            state.skeleton.appendChild(el('span'));
            state.skeleton.appendChild(el('span'));
            state.reply = state.content.appendChild(el('div', 'mago-inline-reply'));
            state.result = state.content.appendChild(el('div', 'mago-inline-result'));
        }

        /* The model is asked not to use em dashes; one that slips through reads as a comma */
        function readable(text) {
            return text.replace(/\s*\u2014\s*/g, ', ');
        }

        function toolStatusText(name) {
            return t(TOOL_STATUS[name] || 'Looking up store data…');
        }

        function ask(state, rawMessage) {
            var message = String(rawMessage || '').trim();
            var field;
            var replyText = '';
            var tokens = {};
            var proposal = null;
            var errorText = null;

            if (!message || state.busy || popover !== state) {
                return;
            }
            field = formBridge.describeField(state.component, settings.valueCap);
            state.field = field;
            state.lastMessage = message;
            startAnswer(state, message);
            if (field.isTooLong) {
                showTooLong(state);

                return;
            }
            setBusy(state, true);
            state.controller = typeof window.AbortController === 'function' ? new window.AbortController() : null;

            postStream(config.streamUrl, {
                message: message,
                conversation_id: conversationId,
                form_key: config.formKey,
                page_context: pageContext(),
                inline: {path: field.path, value: field.value, validation: field.validation, proposal_state: proposalStates[field.path] || ''}
            }, function (name, data) {
                if (popover !== state) {
                    return;
                }
                if (name === 'conversation' && data.conversation_id) {
                    conversationId = data.conversation_id;
                } else if (name === 'text' && data.text) {
                    tokens = vaultTokens.merge(tokens, data.tokens);
                    replyText += data.text;
                    state.reply.textContent = readable(vaultTokens.replaceTokens(replyText, tokens));
                    state.status.textContent = '';
                    state.skeleton.hidden = true;
                } else if (name === 'replace') {
                    replyText = '';
                    state.reply.textContent = '';
                } else if (name === 'tool_status' && data.status === 'running') {
                    state.status.textContent = toolStatusText(data.name);
                } else if (name === 'form_apply' && data && data.type === PROPOSAL_TYPE) {
                    proposal = data;
                } else if (name === 'error') {
                    errorText = data.error || t('Something went wrong. Try again, or ask in the chat.');
                } else if (name === 'done' && data.conversation_id) {
                    conversationId = data.conversation_id;
                }
            }, state.controller ? state.controller.signal : undefined).then(function () {
                finishAnswer(state, proposal, errorText, false);
            }, function (error) {
                var isStopped = !!error && error.name === 'AbortError';

                finishAnswer(state, proposal, isStopped ? null : t('Something went wrong. Try again, or ask in the chat.'), isStopped);
            });
        }

        function finishAnswer(state, proposal, errorText, isStopped) {
            if (popover !== state) {
                return;
            }
            state.controller = null;
            setBusy(state, false);
            state.status.textContent = '';
            state.skeleton.hidden = true;

            if (isStopped) {
                state.reply.textContent = t('Stopped.');
                showFollowUpActions(state);
                announce(state, t('Stopped.'));
                focusInputIfStillHere(state);

                return;
            }
            if (errorText) {
                showError(state, errorText);

                return;
            }

            state.input.value = '';
            if (proposal) {
                showProposal(state, proposal);
            } else {
                showFollowUpActions(state);
                announce(state, state.reply.textContent);
            }
            focusInputIfStillHere(state);
        }

        function showError(state, errorText) {
            state.reply.textContent = '';
            state.reply.classList.add('is-error');
            state.reply.setAttribute('role', 'alert');
            state.reply.textContent = errorText;
            state.actions.textContent = '';
            state.actions.appendChild(button('mago-inline-retry', t('Try again'), function () {
                ask(state, state.lastMessage);
            }));
            appendOpenInChat(state);
            focusInputIfStillHere(state);
        }

        /*
         * Refused before anything is sent: the model would only see part of the value, and its
         * proposal would replace the whole field with it
         */
        function showTooLong(state) {
            state.status.textContent = '';
            state.skeleton.hidden = true;
            state.reply.classList.add('is-error');
            state.reply.setAttribute('role', 'alert');
            state.reply.textContent = t('This field holds more than %1 characters, too long for field assist. Ask in the chat instead.', settings.valueCap);
            focusInputIfStillHere(state);
        }

        function pageContext() {
            var snapshot = formBridge.snapshot();

            snapshot.route = window.location.pathname;

            return snapshot;
        }

        function describeAt(path) {
            var component = formBridge.fieldAt(path);

            return component ? formBridge.describeField(component, settings.valueCap) : null;
        }

        function showProposal(state, proposal) {
            var preview = renderPreview(proposal, {t: t, describe: describeAt});
            var trees = proposal.rule_trees || [];
            var useLabel = preview.changes.length + trees.length > 1 ? t('Use these values') : t('Use this value');

            state.result.appendChild(preview.element);
            state.actions.textContent = '';

            if (!preview.changes.length && !trees.length) {
                showFollowUpActions(state);
                announce(state, state.reply.textContent + ' ' + t('The field already holds this value.'));

                return;
            }

            setProposalState(state.field.path, STATE_OPEN);
            if (preview.hasWarnings && preview.shortenTo) {
                state.actions.appendChild(button('mago-inline-primary mago-inline-shorten', t('Shorten to %1 characters', preview.shortenTo), function () {
                    ask(state, t('Make it at most %1 characters.', preview.shortenTo));
                }));
                state.actions.appendChild(button('mago-inline-apply', t('Use anyway'), function () {
                    apply(state, proposal, preview.changes);
                }));
            } else {
                state.actions.appendChild(button('mago-inline-primary mago-inline-apply', useLabel, function () {
                    apply(state, proposal, preview.changes);
                }));
            }
            state.actions.appendChild(button('mago-inline-discard', t('Discard'), function () {
                setProposalState(state.field.path, STATE_DISCARDED);
                state.result.textContent = '';
                state.reply.textContent = '';
                showFollowUpActions(state);
                announce(state, t('Discarded.'));
                focusInputIfStillHere(state);
            }));
            appendOpenInChat(state);
            state.result.appendChild(el('p', 'mago-inline-hint', t('Nothing is saved until you click Save on the page.')));
            state.input.placeholder = refinePlaceholderFor(state.field);
            announce(state, [state.reply.textContent, t('A proposal is ready to review.')].join(' '));
        }

        function refinePlaceholderFor(field) {
            if (field.kind === 'select' || field.kind === 'boolean' || field.kind === 'multiselect') {
                return t('Refine it: why this one? another option?');
            }
            if (field.kind === 'text' && PRICE_PATH.test(field.path)) {
                return t('Refine it: round to .95, a bit lower, …');
            }

            return field.kind === 'textarea' ? t('Refine it: shorter, more formal, …') : t('Refine it: shorter, another idea, …');
        }

        function showFollowUpActions(state) {
            state.actions.textContent = '';
            appendOpenInChat(state);
        }

        function appendOpenInChat(state) {
            if (!conversationId || typeof options.openConversation !== 'function') {
                return;
            }
            state.actions.appendChild(button('mago-inline-open-chat', t('Open in chat'), function () {
                var id = conversationId;

                closePopover(false);
                options.openConversation(id);
            }));
        }

        function currentValueOf(path) {
            var component = formBridge.fieldAt(path);
            var value = component ? component.value() : null;

            return Array.isArray(value) ? value.join(',') : (value === null || typeof value === 'undefined' ? '' : String(value));
        }

        function shorten(value) {
            var text = String(value === null || typeof value === 'undefined' ? '' : value);

            return text.length > SUMMARY_VALUE_LENGTH ? text.substring(0, SUMMARY_VALUE_LENGTH - 1) + '…' : text;
        }

        function directive(target, changes) {
            return {type: FORM_WRITE_TYPE, target: target, changes: changes, focus: false};
        }

        /**
         * What each field held before, so Undo can put it back, "Use Default Value" included.
         */
        function snapshotBefore(changes) {
            return changes.map(function (change) {
                var component = formBridge.fieldAt(change.path);

                return {
                    path: change.path,
                    label: change.label,
                    value: currentValueOf(change.path),
                    restore_use_default: !!component && formBridge.usesDefaultValue(component)
                };
            });
        }

        function undo(target, previous, focusedPath, onDone) {
            formBridge.apply(directive(target, previous), function (outcome) {
                previous.forEach(function (change) { markers.remove(change.path); });
                setProposalState(focusedPath, STATE_DISCARDED);
                if (onDone) {
                    onDone(outcome);
                }
            });
        }

        /**
         * Fields go through form-bridge; condition trees, when the proposal has them, are swapped
         * in after the fields landed, and only on the form the proposal was made for.
         */
        function apply(state, proposal, changes) {
            var previous = snapshotBefore(changes);
            var trees = proposal.rule_trees || [];

            state.actions.textContent = '';
            applyFields(proposal.target, changes, function (outcome) {
                var applied = outcome.applied || [];

                if (applied.length) {
                    markApplied(proposal.target, previous, applied, state.field.path);
                }
                applyTrees(outcome.refused ? [] : trees, function (treeOutcome) {
                    if (applied.length || treeOutcome.applied.length) {
                        setProposalState(state.field.path, STATE_APPLIED);
                    }
                    markTreesApplied(treeOutcome, state.field.path);
                    if (popover === state) {
                        showApplied(state, proposal.target, previous, changes, outcome, treeOutcome);
                    }
                });
            });
        }

        function applyFields(target, changes, callback) {
            if (!changes.length) {
                callback({applied: [], failed: [], refused: !isSameForm(target)});

                return;
            }
            formBridge.apply(directive(target, changes), function (outcome) {
                callback(outcome || {});
            });
        }

        function isSameForm(target) {
            var identity = formBridge.formIdentity();

            return !!target && target.namespace === identity.namespace && (target.entity_id || '') === identity.entityId;
        }

        function applyTrees(trees, callback) {
            if (!trees.length) {
                callback({applied: [], failed: [], undo: function () {}});

                return;
            }
            ruleTrees.apply(trees, callback);
        }

        function markTreesApplied(treeOutcome, focusedPath) {
            treeOutcome.applied.forEach(function (tree) {
                markers.addAfter('rule-tree-' + tree.part, tree.element, function () {
                    undoTrees(treeOutcome, focusedPath);
                });
            });
        }

        function undoTrees(treeOutcome, focusedPath) {
            treeOutcome.undo();
            treeOutcome.applied.forEach(function (tree) { markers.remove('rule-tree-' + tree.part); });
            setProposalState(focusedPath, STATE_DISCARDED);
        }

        function markApplied(target, previous, applied, focusedPath) {
            applied.forEach(function (change) {
                var component = formBridge.fieldAt(change.path);
                var before = previous.filter(function (item) { return item.path === change.path; });

                if (component && before.length) {
                    markers.add(component, function () {
                        undo(target, before, focusedPath, null);
                    });
                }
            });
        }

        function showApplied(state, target, previous, changes, outcome, treeOutcome) {
            var applied = outcome.applied || [];
            var appliedPaths = applied.map(function (change) { return change.path; });
            var done = el('div', 'mago-inline-done');
            var undoButton;

            state.reply.textContent = '';
            state.result.textContent = '';

            if (outcome.refused || (!applied.length && !treeOutcome.applied.length)) {
                state.reply.classList.add('is-error');
                state.reply.textContent = outcome.refused
                    ? t('Could not use it: the form on screen changed. Ask again.')
                    : t('Could not set: %1.', changes.map(function (change) { return change.label || change.path; }).join(', '));
                showFollowUpActions(state);
                announce(state, state.reply.textContent);

                return;
            }

            changes.filter(function (change) { return appliedPaths.indexOf(change.path) !== -1; }).forEach(function (change) {
                var before = previous.filter(function (item) { return item.path === change.path; })[0] || {};
                var line = el('p', 'mago-inline-done-line');
                var field = describeAt(change.path);

                line.appendChild(el('strong', '', (change.label || change.path) + ': '));
                line.appendChild(el('del', '', before.value === '' ? t('(empty)') : shorten(renderPreview.displayValue(field, before.value, t))));
                line.appendChild(document.createTextNode(' → '));
                line.appendChild(el('ins', '', shorten(renderPreview.displayValue(field, change.value, t))));
                done.appendChild(line);
            });
            treeOutcome.applied.forEach(function (tree) {
                done.appendChild(el('p', 'mago-inline-done-line', tree.part === 'actions'
                    ? t('The items to apply the rule to are set.')
                    : t('The conditions are set.')));
            });
            if (treeOutcome.failed.length) {
                done.appendChild(el('p', 'mago-inline-hint is-error', t('Could not set the conditions on this form.')));
            }
            done.appendChild(el('p', 'mago-inline-hint', t('In the field now. Not saved yet: click Save on the page to keep it.')));
            if (outcome.failed && outcome.failed.length) {
                done.appendChild(el('p', 'mago-inline-hint is-error', t('Could not set: %1.', outcome.failed.map(function (change) {
                    return change.label || change.path;
                }).join(', '))));
            }
            state.result.appendChild(done);

            undoButton = button('mago-inline-undo', t('Undo'), function () {
                if (treeOutcome.applied.length) {
                    undoTrees(treeOutcome, state.field.path);
                }
                undo(target, previous.filter(function (change) { return appliedPaths.indexOf(change.path) !== -1; }), state.field.path, function () {
                    if (popover !== state) {
                        return;
                    }
                    state.result.textContent = '';
                    state.result.appendChild(el('p', 'mago-inline-hint', t('Undone. The field holds its earlier value again.')));
                    showFollowUpActions(state);
                    announce(state, t('Undone.'));
                    focusInputIfStillHere(state);
                });
            });
            state.actions.appendChild(undoButton);
            appendOpenInChat(state);
            undoButton.focus({preventScroll: true});
            announce(state, t('In the field now. Not saved yet: click Save on the page to keep it.'));
        }

        return {
            close: function () { closePopover(false); }
        };
    };
});
