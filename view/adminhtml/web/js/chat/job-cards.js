/**
 * Copyright © Mago Assistant
 */
define([], function () {
    'use strict';

    var JOB_LINK = /\/mago\/jobs\/view\/id\/(\d+)\//;
    /** A queued job usually starts within seconds, so look sooner until it does */
    var QUEUED_REFRESH_MS = 2000;
    var REFRESH_MS = 5000;

    /**
     * A live card under an answer that links a background job: a progress bar that keeps up while the
     * job runs, and a button for what to do next ("Review and approve 14 changes"). The admin does not
     * have to open the job and wait for it; the card says when it is their turn.
     *
     * @param {{progressUrl: string, t: Function, announce: Function}} options
     */
    return function createJobCards(options) {
        var t = options.t || function (s) { return s; };
        var announce = options.announce || function () {};
        if (!options.progressUrl) {
            return {attach: function () {}};
        }

        function progressUrl(jobId) {
            return options.progressUrl + (options.progressUrl.indexOf('?') === -1 ? '?' : '&') + 'id=' + encodeURIComponent(jobId);
        }

        function element(tag, className, textContent) {
            var node = document.createElement(tag);
            if (className) node.className = className;
            if (textContent) node.textContent = textContent;
            return node;
        }

        function build(jobId) {
            var card = element('div', 'mago-job-card is-loading');
            card.setAttribute('data-job-id', jobId);

            var head = element('div', 'mago-job-card-head');
            var title = element('span', 'mago-job-card-title', t('Job #%1', jobId));
            var badge = element('span', 'mago-job-status');
            head.appendChild(title);
            head.appendChild(badge);

            var bar = element('div', 'mago-job-card-bar');
            bar.setAttribute('role', 'progressbar');
            bar.setAttribute('aria-valuemin', '0');
            bar.setAttribute('aria-valuemax', '100');
            var prepared = element('div', 'mago-job-card-prepared');
            var fill = element('div', 'mago-job-card-fill');
            bar.appendChild(prepared);
            bar.appendChild(fill);

            var line = element('div', 'mago-job-card-text', t('Loading…'));
            line.setAttribute('aria-live', 'polite');
            var message = element('div', 'mago-job-card-message');
            var action = element('a', 'mago-job-card-action');
            action.target = '_self';

            card.appendChild(head);
            card.appendChild(bar);
            card.appendChild(line);
            card.appendChild(message);
            card.appendChild(action);

            return {card: card, title: title, badge: badge, bar: bar, prepared: prepared, fill: fill, line: line, message: message, action: action};
        }

        function render(parts, job, previous) {
            parts.card.classList.remove('is-loading');
            parts.card.className = 'mago-job-card is-' + job.status;
            parts.title.textContent = t('Job #%1', job.id) + ' · ' + job.title;
            parts.badge.className = 'mago-job-status is-' + job.status;
            parts.badge.textContent = job.status_label;
            parts.fill.style.width = job.percentage + '%';
            parts.prepared.style.width = (job.prepared_percentage || job.percentage) + '%';
            parts.bar.setAttribute('aria-valuenow', String(job.percentage));
            parts.bar.setAttribute('aria-label', job.text);
            parts.line.textContent = job.text;
            parts.message.textContent = job.is_moving ? '' : (job.message || '');
            parts.message.hidden = !parts.message.textContent;
            parts.action.textContent = job.action;
            parts.action.href = job.url;
            parts.action.classList.toggle('is-primary', !job.is_moving && job.status !== 'completed');

            if (previous && previous.status !== job.status && !job.is_moving) {
                announce(t('Job #%1: %2', job.id, job.status_label));
            }
        }

        function follow(parts, jobId, previous) {
            if (!document.body.contains(parts.card)) return;

            fetch(progressUrl(jobId), {credentials: 'same-origin', headers: {'X-Requested-With': 'XMLHttpRequest'}})
                .then(function (response) {
                    return response.ok ? response.json() : null;
                })
                .then(function (job) {
                    if (!job) {
                        parts.card.remove();
                        return;
                    }
                    render(parts, job, previous);
                    if (job.is_moving) {
                        window.setTimeout(function () { follow(parts, jobId, job); }, job.status === 'queued' ? QUEUED_REFRESH_MS : REFRESH_MS);
                    }
                })
                .catch(function () {
                    window.setTimeout(function () { follow(parts, jobId, previous); }, REFRESH_MS * 3);
                });
        }

        return {
            /**
             * Add a card for every job the message links to, once
             */
            attach: function (msgEl) {
                var content = msgEl && msgEl.querySelector('.mago-message-content');
                if (!content) return;

                var seen = {};
                Array.prototype.forEach.call(content.querySelectorAll('a[href]'), function (link) {
                    var match = JOB_LINK.exec(link.getAttribute('href') || '');
                    if (!match || seen[match[1]] || msgEl.querySelector('.mago-job-card[data-job-id="' + match[1] + '"]')) return;
                    seen[match[1]] = true;

                    var parts = build(match[1]);
                    content.parentNode.insertBefore(parts.card, content.nextSibling);
                    follow(parts, match[1], null);
                });
            }
        };
    };
});
