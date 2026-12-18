/*
 * Copyright © Mago Assistant
 */

/**
 * The Processes view of the chat panel: what waits for the admin, what runs, what is planned and
 * what finished today, each linking to its own page. And the badge on its button, which counts what
 * waits for the admin and what runs. The page brings the badge's first count; after that it is
 * refreshed only while the admin is at work. Every request keeps the admin session alive, so an
 * idle tab must stop asking or it would never log out.
 *
 * Showing and hiding the view is the panel's job, like for the session log; this module only loads,
 * renders and keeps the badge up to date. Everything from the server goes in as text.
 */
define([], function () {
    'use strict';

    var BADGE_SECONDS = 60;
    var VIEW_SECONDS = 15;
    var IDLE_SECONDS = 120;
    var ACTIVITY_EVENTS = ['keydown', 'pointerdown', 'pointermove', 'wheel', 'focus'];

    function el(tag, className, text) {
        var node = document.createElement(tag);
        if (className) node.className = className;
        if (text !== undefined) node.textContent = text;
        return node;
    }

    function entry(item) {
        var link = el('a', 'mago-process' + (item.tone ? ' is-' + item.tone : ''));
        link.href = item.url;
        link.appendChild(el('span', 'mago-process-title', item.title));
        link.appendChild(el('span', 'mago-process-line', item.line));
        if (typeof item.progress === 'number') {
            var bar = el('span', 'mago-process-bar');
            var fill = el('span');
            fill.style.width = Math.max(2, Math.min(100, item.progress)) + '%';
            bar.appendChild(fill);
            bar.setAttribute('role', 'progressbar');
            bar.setAttribute('aria-valuenow', String(item.progress));
            bar.setAttribute('aria-valuemin', '0');
            bar.setAttribute('aria-valuemax', '100');
            link.appendChild(bar);
        }
        return link;
    }

    function group(data, t) {
        var section = el('section', 'mago-process-group is-' + data.key);
        section.appendChild(el('h3', 'mago-process-group-title', data.label));
        if (!data.entries.length) {
            section.appendChild(el('p', 'mago-process-none', t('Nothing here')));
            return section;
        }
        data.entries.forEach(function (item) { section.appendChild(entry(item)); });
        return section;
    }

    /**
     * @param {{url: string, badge: number, button: (HTMLElement|null), view: (HTMLElement|null), t: Function}} options
     */
    return function createProcesses(options) {
        var badge = options.button ? options.button.querySelector('.mago-processes-badge') : null;
        var viewTimer = null;
        var lastActivity = Date.now();

        function isAdminAtWork() {
            return document.visibilityState === 'visible' && Date.now() - lastActivity < IDLE_SECONDS * 1000;
        }

        function fetchJson(url) {
            return fetch(url, {headers: {'X-Requested-With': 'XMLHttpRequest'}, credentials: 'same-origin'})
                .then(function (response) {
                    if (!response.ok) throw new Error('HTTP ' + response.status);
                    return response.json();
                });
        }

        function fetchOverview() {
            return fetchJson(options.url);
        }

        function refreshBadge() {
            return fetchJson(options.url + (options.url.indexOf('?') === -1 ? '?' : '&') + 'badge=1')
                .then(function (data) { showBadge(data.badge || 0); })
                .catch(function () {});
        }

        function showBadge(count) {
            if (!badge) return;
            badge.textContent = count > 99 ? '99+' : String(count);
            badge.hidden = count === 0;
            options.button.setAttribute('aria-label', count === 0
                ? options.t('Processes')
                : options.t('Processes: %1 waiting for approval or running', count));
        }

        function heading() {
            var title = el('h2', 'mago-processes-title', options.t('Processes'));
            title.tabIndex = -1;
            return title;
        }

        // A refresh never takes away the link a keyboard user is on: it waits for the next one. Focus
        // on the heading stays on the new heading.
        function render(data) {
            var focused = document.activeElement;
            if (options.view.contains(focused) && focused.tagName === 'A') return;
            var hadHeading = options.view.contains(focused);
            options.view.innerHTML = '';
            var title = options.view.appendChild(heading());
            data.groups.forEach(function (g) { options.view.appendChild(group(g, options.t)); });
            if (hadHeading) title.focus();
        }

        function refresh() {
            return fetchOverview().then(function (data) {
                showBadge(data.badge || 0);
                if (viewTimer !== null) render(data);
            }).catch(function () {
                if (viewTimer !== null) {
                    options.view.innerHTML = '';
                    options.view.appendChild(el('p', 'mago-process-none is-error', options.t('The processes could not be loaded.')));
                }
            });
        }

        function open() {
            options.view.innerHTML = '';
            options.view.appendChild(heading()).focus();
            options.view.appendChild(el('p', 'mago-process-none', options.t('Loading...')));
            viewTimer = window.setInterval(function () {
                if (isAdminAtWork()) refresh();
            }, VIEW_SECONDS * 1000);
            refresh();
        }

        function close() {
            if (viewTimer !== null) window.clearInterval(viewTimer);
            viewTimer = null;
        }

        function startBadge() {
            if (!options.url || !options.button) return;
            options.button.hidden = false;
            showBadge(options.badge || 0);
            // Coming back after a break, or to the tab, gets a fresh count right away instead of at the next minute
            ACTIVITY_EVENTS.forEach(function (name) {
                window.addEventListener(name, function () {
                    var wasIdle = !isAdminAtWork();
                    lastActivity = Date.now();
                    if (wasIdle && viewTimer === null) refreshBadge();
                }, {passive: true, capture: true});
            });
            document.addEventListener('visibilitychange', function () {
                if (document.visibilityState === 'visible' && viewTimer === null) refreshBadge();
            });
            window.setInterval(function () {
                if (viewTimer === null && isAdminAtWork()) refreshBadge();
            }, BADGE_SECONDS * 1000);
        }

        return {open: open, close: close, startBadge: startBadge};
    };
});
