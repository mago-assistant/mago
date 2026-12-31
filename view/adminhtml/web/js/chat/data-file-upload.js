/**
 * Copyright © Mago Assistant
 */
define([], function () {
    'use strict';

    var DATA_FILE_NAME = /\.(csv|tsv|txt)$/i;
    var DATA_FILE_TYPES = ['text/csv', 'text/tab-separated-values', 'text/plain', 'application/vnd.ms-excel'];

    /**
     * Text with only pictures beside it: what a spreadsheet or a word processor puts on the clipboard
     * when cells or words are copied, as opposed to a copied file
     */
    function isTextWithPicture(clipboard, files) {
        var types = clipboard && clipboard.types ? Array.prototype.slice.call(clipboard.types) : [];

        return types.indexOf('text/plain') !== -1 && files.length > 0 && files.every(function (file) {
            return /^image\//i.test(file.type || '');
        });
    }

    /**
     * A spreadsheet this upload takes: by its extension, or by its type when the name has none
     */
    function isDataFile(file) {
        if (!file) return false;
        if (DATA_FILE_NAME.test(file.name || '')) return true;

        return !/\.[a-z0-9]+$/i.test(file.name || '') && DATA_FILE_TYPES.indexOf((file.type || '').toLowerCase()) !== -1;
    }

    var ICON = '<svg xmlns="http://www.w3.org/2000/svg" width="16" height="16" viewBox="0 0 24 24" fill="none" '
        + 'stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">'
        + '<path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/><polyline points="14 2 14 8 20 8"/>'
        + '<line x1="8" y1="13" x2="16" y2="13"/><line x1="8" y1="17" x2="16" y2="17"/><line x1="11" y1="11" x2="11" y2="19"/></svg>';

    /**
     * The "Attach a spreadsheet" button of the composer. The file goes to Magento, never to the AI
     * provider: the server keeps the rows and answers with a short reference ("[Data file #12 ...]").
     * The attached file shows as a chip above the input; on send its reference goes in front of the
     * message, so the assistant knows the file and its columns but not its values.
     *
     * @param {{
     *   inputArea: ?HTMLElement,
     *   input: ?HTMLTextAreaElement,
     *   uploadUrl: string,
     *   maxBytes: number,
     *   formKey: string,
     *   t: Function,
     *   announce: Function,
     *   onChange: Function,
     *   onError: Function,
     *   dropTargets: (Array<HTMLElement>|undefined),
     *   acceptsImages: (boolean|undefined)
     * }} options
     *   dropTargets  where a spreadsheet may be dropped as well; images dropped there are the image
     *                attachments' business, which skip spreadsheets for the same reason
     */
    function createDataFileUpload(options) {
        var t = options.t || function (s) { return s; };
        var announce = options.announce || function () {};
        if (!options.uploadUrl || !options.inputArea || !options.input) {
            return null;
        }

        var files = [];
        var label = t('Attach a spreadsheet (CSV, TSV or TXT) with a column of SKUs');

        var fileInput = document.createElement('input');
        fileInput.type = 'file';
        fileInput.accept = '.csv,.tsv,.txt,text/csv,text/tab-separated-values';
        fileInput.hidden = true;

        var button = document.createElement('button');
        button.type = 'button';
        button.className = 'mago-attach-btn mago-data-file-btn';
        button.title = label;
        button.setAttribute('aria-label', label);
        button.innerHTML = ICON;

        var preview = document.createElement('div');
        preview.className = 'mago-attachments-preview mago-data-files-preview';
        preview.setAttribute('role', 'list');
        preview.setAttribute('aria-label', t('Attached spreadsheets'));
        preview.hidden = true;

        options.inputArea.insertBefore(fileInput, options.input.previousElementSibling || options.input);
        options.inputArea.insertBefore(button, options.input.previousElementSibling || options.input);
        options.inputArea.parentNode.insertBefore(preview, options.inputArea);

        // One line above the composer for a file Mago cannot read: it replaces itself instead of
        // piling up in the conversation, and goes once a file is attached or the message is sent
        var notice = document.createElement('p');
        notice.className = 'mago-drop-notice';
        notice.setAttribute('role', 'status');
        notice.hidden = true;
        options.inputArea.parentNode.insertBefore(notice, options.inputArea);

        function showNotice(text) {
            notice.textContent = text;
            notice.hidden = false;
        }

        function hideNotice() {
            notice.textContent = '';
            notice.hidden = true;
        }

        function render() {
            preview.innerHTML = '';
            preview.hidden = files.length === 0;
            files.forEach(function (file, index) {
                var chip = document.createElement('div');
                chip.className = 'mago-attachment-chip';
                chip.setAttribute('role', 'listitem');

                var meta = document.createElement('div');
                meta.className = 'mago-attachment-meta';
                var name = document.createElement('span');
                name.className = 'mago-attachment-name';
                name.textContent = file.name;
                var size = document.createElement('span');
                size.className = 'mago-attachment-size';
                size.textContent = file.summary;
                chip.title = file.name + ' \u00b7 ' + file.summary;
                meta.appendChild(name);
                meta.appendChild(size);

                var remove = document.createElement('button');
                remove.type = 'button';
                remove.className = 'mago-attachment-remove';
                remove.setAttribute('aria-label', t('Remove %1', file.name));
                remove.title = t('Remove %1', file.name);
                remove.textContent = '×';
                remove.addEventListener('click', function () {
                    files.splice(index, 1);
                    render();
                    options.onChange();
                    button.focus();
                });

                chip.appendChild(meta);
                chip.appendChild(remove);
                preview.appendChild(chip);
            });
        }

        function setBusy(isBusy, fileName) {
            button.disabled = isBusy;
            button.classList.toggle('is-busy', isBusy);
            button.setAttribute('aria-busy', isBusy ? 'true' : 'false');
            if (isBusy) {
                announce(t('Uploading %1…', fileName));
            }
        }

        function upload(file) {
            if (file.size > options.maxBytes) {
                options.onError(t('The file is too large (maximum %1 MB).', String(Math.round(options.maxBytes / 1048576))));
                return Promise.resolve();
            }

            var body = new FormData();
            body.append('form_key', options.formKey);
            body.append('data_file', file, file.name);
            setBusy(true, file.name);

            return fetch(options.uploadUrl, {
                method: 'POST',
                headers: {'X-Requested-With': 'XMLHttpRequest'},
                body: body,
                credentials: 'same-origin'
            }).then(function (response) {
                return response.json();
            }).then(function (data) {
                if (data && data.reference) {
                    hideNotice();
                    files.push({name: file.name, summary: data.summary || '', reference: data.reference});
                    render();
                    options.onChange();
                    announce(t('%1 is attached.', file.name));
                    options.input.focus();
                    return;
                }
                options.onError((data && data.error) || t('The file could not be attached.'));
            }).catch(function () {
                options.onError(t('The file could not be attached.'));
            }).then(function () {
                setBusy(false, file.name);
                fileInput.value = '';
            });
        }

        button.addEventListener('click', function () { fileInput.click(); });

        // Dropped on the chat: each spreadsheet is uploaded as if chosen with the button, one after
        // the other in the order dropped. Every file drop is taken, so the browser never opens a file
        // in place of the admin; a file Mago cannot read gets a sentence instead of nothing.
        function hasFiles(e) {
            return Boolean(e.dataTransfer) && Array.prototype.indexOf.call(e.dataTransfer.types || [], 'Files') !== -1;
        }

        function isTakenElsewhere(file) {
            return Boolean(options.acceptsImages) && /^image\//i.test(file.type || '');
        }

        // Spreadsheets are uploaded one after the other, in order; a file no attachment takes is
        // explained once, above the composer
        function take(dropped) {
            var unreadable = dropped.filter(function (file) { return !isDataFile(file) && !isTakenElsewhere(file); });
            if (unreadable.length) {
                showNotice(options.acceptsImages
                    ? t('Mago takes images and CSV, TSV or TXT spreadsheets. Save an Excel sheet as CSV and add it again.')
                    : t('Mago reads CSV, TSV or TXT spreadsheets. Save an Excel sheet as CSV and add it again.'));
            }
            dropped.filter(isDataFile).reduce(function (previous, file) {
                return previous.then(function () { return upload(file); });
            }, Promise.resolve());
        }

        // Pasted files go the same way as dropped ones; pasted images stay with the image attachments.
        // Cells copied from a spreadsheet arrive as text plus a picture of them: that stays a text
        // paste, a list of SKUs must reach the input.
        options.input.addEventListener('paste', function (e) {
            var pasted = e.clipboardData && e.clipboardData.files ? Array.prototype.slice.call(e.clipboardData.files) : [];
            if (isTextWithPicture(e.clipboardData, pasted)) return;
            var others = pasted.filter(function (file) { return !isTakenElsewhere(file); });
            if (!others.length) return;
            e.preventDefault();
            take(others);
        });

        (options.dropTargets || []).filter(Boolean).forEach(function (target) {
            var depth = 0;

            target.addEventListener('dragenter', function (e) {
                if (!hasFiles(e)) return;
                depth++;
                target.classList.add('is-drag-over');
            });
            target.addEventListener('dragleave', function (e) {
                if (!hasFiles(e)) return;
                depth = Math.max(0, depth - 1);
                if (depth === 0) target.classList.remove('is-drag-over');
            });
            target.addEventListener('dragover', function (e) {
                if (hasFiles(e)) e.preventDefault();
            });
            target.addEventListener('drop', function (e) {
                if (!hasFiles(e)) return;
                e.preventDefault();
                depth = 0;
                target.classList.remove('is-drag-over');
                take(e.dataTransfer.files ? Array.prototype.slice.call(e.dataTransfer.files) : []);
            });
        });
        fileInput.addEventListener('change', function () {
            if (fileInput.files && fileInput.files[0]) {
                upload(fileInput.files[0]);
            }
        });

        return {
            hasAny: function () {
                return files.length > 0;
            },

            /**
             * The message with the references of the attached files in front, and the chips cleared
             */
            takeInto: function (text) {
                hideNotice();
                if (!files.length) return text;
                var references = files.map(function (file) { return file.reference; }).join('\n');
                files = [];
                render();
                return text ? references + '\n' + text : references;
            },

            clear: function () {
                hideNotice();
                files = [];
                render();
            },

            destroy: function () {
                notice.remove();
                button.remove();
                fileInput.remove();
                preview.remove();
            }
        };
    }

    return createDataFileUpload;
});
