/*
 * Copyright © Mago Assistant
 */

/**
 * The host of the admin side panel: what the chat needs from the page it sits on.
 *
 * A chat core does not know which page it is on. Everything bound to that page goes through a host
 * object, and this is the host for the admin: the form that is open (form-bridge), the route, and
 * the directives that write to that form or navigate to another admin page. A chat mounted
 * somewhere without an admin page to act on (a workspace) passes no host and gets the "nothing
 * here" answers of create-chat.js.
 *
 * The host answers with plain data and callbacks. It never touches the chat's elements: whatever it
 * wants shown goes through the hooks the chat hands it as `ctx`:
 *   ctx.t(text, ...args)                 translate
 *   ctx.formatTargetDescription(target)  "product 'X'" style label for a form target
 *   ctx.showStatus(text) / hideStatus()  the status line shown while a navigation is under way
 *   ctx.addAssistantMessage(text)        a message from the assistant
 *   ctx.reportOutcome(result)            the message for the outcome of a form write
 */
define([
    'MagoAssistant_Mago/js/chat/navigate-intent',
    'MagoAssistant_Mago/js/chat/text'
], function (navigateIntent, text) {
    'use strict';

    var isPlainObject = text.isPlainObject;
    var storeNavigateIntent = navigateIntent.store;
    var takeStoredNavigateIntent = navigateIntent.take;
    var isExpiredNavigateIntent = navigateIntent.isExpired;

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

    return function createPanelHost() {
        // The bridge is requested once at startup and held here; a reference that is still null
        // means "no form", never an exception.
        var formBridge = null;

        /**
         * Requests the form bridge. A stored navigate intent (task 009) is only ever consumed
         * once the bridge that can actually wait for the target form exists.
         */
        function start(ctx) {
            require(['MagoAssistant_Mago/js/form-bridge'], function (bridge) {
                formBridge = bridge;
                applyStoredNavigateIntent(ctx);
            });
        }

        /** The form bridge, or null while it has not loaded. Confirmation text reads live fields from it. */
        function formAccess() {
            return formBridge;
        }

        // Every request the panel posts carries what form-bridge saw at that moment, so the backend
        // can resolve "this page"/"this field" in the administrator's message. No detection happens
        // here: a page without a form (or before the bridge has loaded) simply omits page_context. A
        // denied form (task 003) is the one exception to "omit when there is nothing to report": its
        // snapshot still carries no field, namespace or entity data, but the denied flag itself is
        // still sent, which is what lets the backend explain the refusal instead of claiming no form
        // is open at all.
        function pageContext(settled) {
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

        /* The form's fields register over several ticks, and a Page Builder field only once its
           stage has initialised. Sending straight away describes a form that is genuinely missing
           fields, and nothing downstream can tell that from a form that really has none, so the
           request waits for the count to stop moving. Bounded, because a form that never settles
           must not hold the message hostage: the snapshot is sent as-is and reports itself early. */
        function whenSettled(callback) {
            if (!formBridge) {
                callback();

                return;
            }

            formBridge.whenFieldsSettled(FORM_SETTLE_TIMEOUT_MS, callback);
        }

        // apply() itself waits on a real signal (its form's provider component, task 009) before
        // writing a single field, so it reports its outcome through a callback rather than a return
        // value; onOutcome is always invoked exactly once, with null for a directive this dispatches on
        // nothing (an unknown type, or a form_navigate, whose outcome belongs to the page it navigates
        // to rather than this one).
        function applyDirective(directive, onOutcome, ctx) {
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
                ctx.showStatus(ctx.t('Opening %1...', ctx.formatTargetDescription(directive.target)));
                window.location.href = directive.url;
            }

            onOutcome(null);
        }

        function formatNavigateTimeoutMessage(target, ctx) {
            return ctx.t('Navigated to %1, but its form did not load in time. Nothing was changed. Ask me again now that the page is open.', ctx.formatTargetDescription(target));
        }

        // Runs once per page load (from the require() callback in start(), once form-bridge itself is
        // ready). A stored intent only ever names the page the assistant sent the administrator to; it
        // is proven against whatever form actually shows up here, not trusted, by replaying it as an
        // ordinary form_write directive through the exact same apply()/isSameTarget guard task 008
        // already built for a directive that arrives while its form is already open. A wrong-entity
        // landing is refused the same way, not applied and then explained away.
        function applyStoredNavigateIntent(ctx) {
            var intent = takeStoredNavigateIntent();
            if (!intent || !intent.target || !intent.target.entity_type) return;
            if (isExpiredNavigateIntent(intent)) return;
            if (!formBridge || typeof formBridge.whenFormReady !== 'function') return;

            var entityType = intent.target.entity_type;

            ctx.showStatus(ctx.t('Waiting for the form on %1...', ctx.formatTargetDescription(intent.target)));

            formBridge.whenFormReady(entityType, NAVIGATE_INTENT_FORM_TIMEOUT_MS, function (found) {
                if (!found) {
                    ctx.hideStatus();
                    ctx.addAssistantMessage(formatNavigateTimeoutMessage(intent.target, ctx));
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
                    ctx.hideStatus();
                    ctx.reportOutcome(result);
                });
            });
        }

        return {
            start: start,
            formAccess: formAccess,
            pageContext: pageContext,
            whenSettled: whenSettled,
            applyDirective: applyDirective
        };
    };
});
