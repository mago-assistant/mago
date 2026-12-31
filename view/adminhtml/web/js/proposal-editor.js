/**
 * Copyright © Mago Assistant
 */
define([
    'MagoAssistant_Mago/js/live-refresh',
    'MagoAssistant_Mago/js/toast'
], function (liveRefresh, toast) {
    'use strict';

    function element(tag, className, text) {
        var node = document.createElement(tag);
        node.className = className;
        if (text) {
            node.textContent = text;
        }
        return node;
    }

    function counterText(template, length, max) {
        return template.replace('%1', String(length)).replace('%2', String(max));
    }

    /**
     * Lets the admin rewrite a text the AI proposed, right in its row. The server checks the text
     * against the job's rules; a refusal is shown under the field and the typing is kept. The page
     * does not refresh itself while the editor is open.
     *
     * @param {{action: string, data: Object, text: string, maxLength: number,
     *     labels: {saveAndApprove: string, save: string, cancel: string, count: string, field: string, offline: string}}} options
     * @param {HTMLElement} trigger The Edit button
     */
    return function (options, trigger) {
        var row = trigger.closest('tr');
        var cell = row ? row.querySelector('.mago-job-item-changes') : null;
        if (!cell || cell.querySelector('.mago-proposal-editor')) {
            return;
        }

        var editor = element('div', 'mago-proposal-editor');
        var fieldId = 'mago-proposal-' + options.data.item_id;
        var label = element('label', 'mago-proposal-editor-label', options.labels.field);
        var textarea = element('textarea', 'admin__control-textarea');
        var counter = element('span', 'mago-job-change-length');
        var error = element('p', 'mago-proposal-editor-error');
        var actions = element('div', 'mago-proposal-editor-actions');
        var saveAndApprove = element('button', 'action-primary', options.labels.saveAndApprove);
        var save = element('button', 'action-secondary', options.labels.save);
        var cancel = element('button', 'action-tertiary', options.labels.cancel);

        label.htmlFor = fieldId;
        textarea.id = fieldId;
        textarea.rows = 4;
        textarea.value = options.text;
        error.setAttribute('role', 'alert');
        saveAndApprove.type = 'button';
        save.type = 'button';
        cancel.type = 'button';

        function update() {
            var length = textarea.value.length;
            counter.textContent = counterText(options.labels.count, length, options.maxLength);
            counter.classList.toggle('is-too-long', length > options.maxLength);
        }

        function grow() {
            textarea.style.height = 'auto';
            textarea.style.height = textarea.scrollHeight + 2 + 'px';
        }

        function close() {
            editor.remove();
            row.removeAttribute('data-mago-editing');
            trigger.focus();
        }

        textarea.addEventListener('input', function () {
            update();
            grow();
        });
        editor.addEventListener('keydown', function (event) {
            if (event.key === 'Escape') {
                event.preventDefault();
                close();
            }
        });
        function submit(isApproving) {
            var body = new FormData();
            body.append('form_key', window.FORM_KEY);
            Object.keys(options.data).forEach(function (name) {
                body.append(name, options.data[name]);
            });
            body.append('text', textarea.value);
            if (isApproving) {
                body.append('and_approve', '1');
            }
            save.disabled = true;
            saveAndApprove.disabled = true;
            error.textContent = '';

            fetch(options.action, {method: 'POST', body: body, credentials: 'same-origin', headers: {'X-Requested-With': 'XMLHttpRequest'}})
                .then(function (response) {
                    return response.json();
                })
                .then(function (result) {
                    save.disabled = false;
                    saveAndApprove.disabled = false;
                    if (!result.success) {
                        error.textContent = result.message;
                        textarea.focus();
                        return;
                    }
                    row.removeAttribute('data-mago-editing');
                    liveRefresh.refreshNow().then(function () {
                        toast(result.message);
                    });
                })
                .catch(function () {
                    save.disabled = false;
                    saveAndApprove.disabled = false;
                    error.textContent = options.labels.offline;
                });
        }

        cancel.addEventListener('click', close);
        saveAndApprove.addEventListener('click', function () { submit(true); });
        save.addEventListener('click', function () { submit(false); });

        actions.appendChild(saveAndApprove);
        actions.appendChild(save);
        actions.appendChild(cancel);
        editor.appendChild(label);
        editor.appendChild(textarea);
        editor.appendChild(counter);
        editor.appendChild(error);
        editor.appendChild(actions);
        cell.appendChild(editor);
        row.setAttribute('data-mago-editing', '1');
        update();
        grow();
        textarea.focus();
    };
});
