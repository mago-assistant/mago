/**
 * Copyright © Mago Assistant
 */
define([], function () {
    'use strict';

    var MARKER = '[data-mago-live-refresh]';

    /** While the admin edits a text on the page, a refresh would throw their typing away */
    var EDITING = '[data-mago-editing]';

    /** Magento's script moves the buttons into this wrapper after load; the HTML from the server has them in .page-actions */
    var LIVE_BUTTONS = '.page-actions-buttons';
    var SERVER_BUTTONS = '.page-actions';

    var root = null;
    var seconds = 10;
    var timer = null;

    function replace(current, fresh) {
        if (current && fresh && current.innerHTML !== fresh.innerHTML) {
            current.innerHTML = fresh.innerHTML;
        }
    }

    function buttons(page) {
        var container = page.querySelector(SERVER_BUTTONS);
        var holder = document.createElement('div');
        holder.innerHTML = container
            ? Array.prototype.map.call(container.querySelectorAll(':scope > button'), function (button) {
                return button.outerHTML;
            }).join('')
            : '';

        return holder;
    }

    function stop() {
        window.clearInterval(timer);
        timer = null;
    }

    /**
     * Follow the page while it asks for it (a job runs, a run is due), and stop once it no longer does
     */
    function followIfAsked() {
        var isAsked = !!document.querySelector(root + ' ' + MARKER);
        if (isAsked && timer === null) {
            timer = window.setInterval(function () {
                if (!document.hidden && !document.querySelector('.modal-popup._show') && !document.querySelector(EDITING)) {
                    swap();
                }
            }, seconds * 1000);
        }
        if (!isAsked) {
            stop();
        }
    }

    /**
     * Fetch the page in the background and put in its content and its buttons, so the scroll position,
     * the chat panel and anything the admin is reading stay where they are
     *
     * @returns {Promise}
     */
    function swap() {
        return fetch(window.location.href, {credentials: 'same-origin', headers: {'X-Requested-With': 'XMLHttpRequest'}})
            .then(function (response) {
                return response.ok ? response.text() : Promise.reject(response.status);
            })
            .then(function (html) {
                var page = new DOMParser().parseFromString(html, 'text/html');
                var fresh = page.querySelector(root);
                if (!fresh) {
                    stop();
                    return;
                }
                replace(document.querySelector(root), fresh);
                replace(document.querySelector(LIVE_BUTTONS) || document.querySelector(SERVER_BUTTONS), buttons(page));
                followIfAsked();
            })
            .catch(stop);
    }

    return {
        /**
         * Keep a job or automation page current without reloading it
         *
         * @param {{root: string, seconds: number}} options
         */
        watch: function (options) {
            root = options.root;
            seconds = options.seconds || seconds;
            followIfAsked();
        },

        /**
         * Show the page's current state now, e.g. right after an action on it
         *
         * @returns {Promise}
         */
        refreshNow: function () {
            return root === null ? Promise.resolve() : swap();
        }
    };
});
