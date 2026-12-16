/*
 * Copyright © Mago Assistant
 */

/**
 * The preview of a field assist proposal: per field, what it holds now and what it would hold, in
 * the shape that reads best for the kind of field. A short input shows old and new on two lines,
 * a select its option labels, a multiselect what is added and removed, a textarea a word diff with
 * its length against the field's limit and recommended range. A change that would not change the
 * field is left out.
 *
 * Everything is built with textContent, never markup: a proposed value is model output and a
 * current value is store data.
 */
define([], function () {
    'use strict';

    var MULTI_VALUE_SEPARATOR = ',';

    /* Above this many token pairs the diff costs more than it shows; the new text is shown whole. */
    var MAX_DIFF_CELLS = 250000;

    /* Words, whitespace and punctuation as separate tokens, so "warm" and "warm," share "warm". */
    var TOKEN_SPLIT = /(\s+|[.,;:!?()"'])/;

    /* When more than this share of the text changed, the diff is mostly strikethrough: the new text
       is shown whole, with the diff one click away. */
    var REWRITE_SHARE = 0.5;

    function el(tag, className, text) {
        var node = document.createElement(tag);

        if (className) {
            node.className = className;
        }
        if (typeof text !== 'undefined' && text !== null) {
            node.textContent = text;
        }

        return node;
    }

    function asString(value) {
        if (Array.isArray(value)) {
            return value.join(MULTI_VALUE_SEPARATOR);
        }

        return value === null || typeof value === 'undefined' ? '' : String(value);
    }

    function splitValues(value) {
        return asString(value).split(MULTI_VALUE_SEPARATOR).map(function (part) {
            return part.trim();
        }).filter(function (part) {
            return part !== '';
        });
    }

    function sameValue(kind, a, b) {
        if (kind === 'multiselect') {
            return splitValues(a).sort().join(MULTI_VALUE_SEPARATOR) === splitValues(b).sort().join(MULTI_VALUE_SEPARATOR);
        }

        return asString(a) === asString(b);
    }

    function optionLabel(options, value) {
        var match = (options || []).filter(function (option) {
            return String(option.value) === String(value);
        })[0];

        return match ? String(match.label) : String(value);
    }

    function maxLengthOf(validation) {
        var parsed = parseInt(validation && (validation.max_text_length || validation['validate-length']), 10);

        return parsed > 0 ? parsed : null;
    }

    function recommendedRangeOf(validation) {
        var match = String((validation && validation.recommended_length) || '').match(/^(\d+)-(\d+)$/);

        return match ? {min: parseInt(match[1], 10), max: parseInt(match[2], 10)} : null;
    }

    /**
     * @returns {{element: Element, isTooLong: Boolean, maxLength: ?Number}|null}
     */
    function lengthInfo(value, validation, t) {
        var maxLength = maxLengthOf(validation);
        var range = recommendedRangeOf(validation);
        var isTooLong = maxLength !== null && value.length > maxLength;
        var isOutOfRange = !!range && (value.length < range.min || value.length > range.max);
        var parts = [t('%1 characters', value.length)];
        var node;

        if (maxLength === null && !range) {
            return null;
        }
        if (range) {
            parts.push(t('%1 to %2 recommended', range.min, range.max));
        }
        if (maxLength !== null) {
            parts.push(t('at most %1', maxLength));
        }

        node = el('div', 'mago-inline-length' + (isTooLong ? ' is-too-long' : (isOutOfRange ? ' is-out-of-range' : '')), parts.join(' · '));
        if (isTooLong) {
            node.setAttribute('role', 'alert');
            node.appendChild(el('strong', 'mago-inline-length-warning', ' ' + t('Too long for this field.')));
        }

        return {element: node, isTooLong: isTooLong, maxLength: range ? Math.min(range.max, maxLength || range.max) : maxLength};
    }

    function lineDiff(previous, next, t) {
        var block = el('div', 'mago-inline-diff mago-inline-diff--line');
        var old = el('div', 'mago-inline-old');
        var now = el('div', 'mago-inline-new');

        old.appendChild(el('span', 'mago-inline-tag', t('Now')));
        old.appendChild(el(previous === '' ? 'span' : 'del', previous === '' ? 'mago-inline-empty' : '', previous === '' ? t('(empty)') : previous));
        now.appendChild(el('span', 'mago-inline-tag', t('New')));
        now.appendChild(el('ins', '', next === '' ? t('(empty)') : next));
        block.appendChild(old);
        block.appendChild(now);

        return block;
    }

    function renderText(previous, next, field, t) {
        var block = lineDiff(previous, next, t);
        var length = lengthInfo(next, field.validation, t);

        if (length) {
            block.appendChild(length.element);
        }

        return {element: block, isTooLong: !!length && length.isTooLong, maxLength: length ? length.maxLength : null};
    }

    function renderSelect(previous, next, field, t) {
        return {
            element: lineDiff(previous === '' ? '' : optionLabel(field.options, previous), next === '' ? '' : optionLabel(field.options, next), t),
            isTooLong: false,
            maxLength: null
        };
    }

    function renderBoolean(previous, next, t) {
        function label(value) {
            return value === '1' || value === 'true' ? t('Yes') : t('No');
        }

        return {element: lineDiff(label(previous), label(next), t), isTooLong: false, maxLength: null};
    }

    function renderMultiselect(previous, next, field, t) {
        var before = splitValues(previous);
        var after = splitValues(next);
        var block = el('div', 'mago-inline-diff mago-inline-diff--set');

        function listOf(className, tag, values) {
            var row;

            if (!values.length) {
                return;
            }
            row = el('div', className);
            row.appendChild(el('span', 'mago-inline-tag', tag));
            values.forEach(function (value) {
                row.appendChild(el('span', 'mago-inline-chip', optionLabel(field.options, value)));
            });
            block.appendChild(row);
        }

        listOf('mago-inline-added', t('Added'), after.filter(function (value) { return before.indexOf(value) === -1; }));
        listOf('mago-inline-removed', t('Removed'), before.filter(function (value) { return after.indexOf(value) === -1; }));

        return {element: block, isTooLong: false, maxLength: null};
    }

    /**
     * Token-level diff through the longest common subsequence of the two token lists, whitespace
     * kept as its own tokens so the text reads exactly as it will be stored.
     *
     * @returns {Array<{type: String, text: String}>}
     */
    function diffWords(previous, next) {
        var a = previous.split(TOKEN_SPLIT).filter(Boolean);
        var b = next.split(TOKEN_SPLIT).filter(Boolean);
        var table;
        var i;
        var j;
        var parts = [];

        if (a.length * b.length > MAX_DIFF_CELLS) {
            return [{type: 'ins', text: next}];
        }

        table = new Array(a.length + 1);
        for (i = 0; i <= a.length; i++) {
            table[i] = new Uint32Array(b.length + 1);
        }
        for (i = a.length - 1; i >= 0; i--) {
            for (j = b.length - 1; j >= 0; j--) {
                table[i][j] = a[i] === b[j] ? table[i + 1][j + 1] + 1 : Math.max(table[i + 1][j], table[i][j + 1]);
            }
        }

        function push(type, text) {
            var last = parts[parts.length - 1];

            if (last && last.type === type) {
                last.text += text;

                return;
            }
            parts.push({type: type, text: text});
        }

        i = 0;
        j = 0;
        while (i < a.length && j < b.length) {
            if (a[i] === b[j]) {
                push('same', a[i]);
                i++;
                j++;
            } else if (table[i + 1][j] >= table[i][j + 1]) {
                push('del', a[i++]);
            } else {
                push('ins', b[j++]);
            }
        }
        while (i < a.length) {
            push('del', a[i++]);
        }
        while (j < b.length) {
            push('ins', b[j++]);
        }

        return parts;
    }

    function diffBody(parts) {
        var body = el('div', 'mago-inline-text');

        parts.forEach(function (part) {
            body.appendChild(part.type === 'same' ? document.createTextNode(part.text) : el(part.type, '', part.text));
        });

        return body;
    }

    function changedShare(parts, previous, next) {
        var changed = parts.filter(function (part) {
            return part.type !== 'same' && part.text.trim() !== '';
        }).reduce(function (total, part) {
            return total + part.text.length;
        }, 0);

        return changed / Math.max(1, previous.length + next.length);
    }

    /**
     * A light edit reads best as a diff; a rewrite reads best as the new text, with a toggle to
     * the diff for whoever wants to see what went.
     */
    function renderTextBody(previous, next, t) {
        var parts;
        var wrapper;
        var whole;
        var diff;
        var toggle;

        if (previous === '') {
            whole = el('div', 'mago-inline-text');
            whole.appendChild(el('ins', '', next));

            return whole;
        }

        parts = diffWords(previous, next);
        if (changedShare(parts, previous, next) <= REWRITE_SHARE) {
            return diffBody(parts);
        }

        wrapper = el('div', 'mago-inline-rewrite');
        whole = el('div', 'mago-inline-text', next);
        diff = diffBody(parts);
        diff.hidden = true;
        toggle = el('button', 'mago-inline-toggle', t('Show changes'));
        toggle.type = 'button';
        toggle.setAttribute('aria-expanded', 'false');
        toggle.addEventListener('click', function () {
            var isShowingDiff = whole.hidden;

            whole.hidden = !isShowingDiff;
            diff.hidden = isShowingDiff;
            toggle.textContent = isShowingDiff ? t('Show changes') : t('Show new text');
            toggle.setAttribute('aria-expanded', isShowingDiff ? 'false' : 'true');
        });
        wrapper.appendChild(whole);
        wrapper.appendChild(diff);
        wrapper.appendChild(toggle);

        return wrapper;
    }

    function renderTextarea(previous, next, field, t) {
        var block = el('div', 'mago-inline-diff mago-inline-diff--text');
        var length = lengthInfo(next, field.validation, t) || {element: el('div', 'mago-inline-length', t('%1 characters', next.length)), isTooLong: false, maxLength: null};

        block.appendChild(renderTextBody(previous, next, t));
        block.appendChild(length.element);

        return {element: block, isTooLong: length.isTooLong, maxLength: length.maxLength};
    }

    function renderChange(previous, next, field, t) {
        switch (field.kind) {
            case 'multiselect':
                return renderMultiselect(previous, next, field, t);
            case 'select':
                return renderSelect(previous, next, field, t);
            case 'boolean':
                return renderBoolean(previous, next, t);
            case 'textarea':
                return renderTextarea(previous, next, field, t);
            default:
                return renderText(previous, next, field, t);
        }
    }

    /**
     * A value as the administrator reads it: option labels for a select or multiselect, Yes or No
     * for a toggle, the value itself otherwise.
     *
     * @param {Object|null} field as form-bridge describeField() reports it
     * @param {*} value
     * @param {Function} t
     * @returns {String}
     */
    function displayValue(field, value, t) {
        var text = asString(value);

        if (!field || text === '') {
            return text;
        }
        if (field.kind === 'multiselect') {
            return splitValues(text).map(function (part) { return optionLabel(field.options, part); }).join(', ');
        }
        if (field.kind === 'select') {
            return optionLabel(field.options, text);
        }
        if (field.kind === 'boolean') {
            return text === '1' || text === 'true' ? t('Yes') : t('No');
        }

        return text;
    }

    /**
     * @param {Object} proposal the inline_proposal directive
     * @param {{t: Function, describe: Function}} ctx describe(path) returns the live field as
     *     form-bridge describeField() reports it, or null when the field is not on the form
     * @returns {{element: Element, changes: Array, hasWarnings: Boolean, shortenTo: ?Number}}
     *     changes holds only the changes that would change their field; shortenTo is the length a
     *     too long value should be cut to: the recommended maximum, or else the field's limit
     */
    function renderPreview(proposal, ctx) {
        var root = el('div', 'mago-inline-preview');
        var list = el('div', 'mago-inline-changes');
        var changed = [];
        var hasWarnings = false;
        var maxLength = null;
        var showLabels;

        (proposal.changes || []).forEach(function (change) {
            var field = ctx.describe(change.path) || {kind: change.type === 'textarea' ? 'textarea' : 'text', validation: {}, options: null};
            var previous = asString(field.value !== undefined ? field.value : change.previous_value);

            if (!sameValue(field.kind, previous, change.value)) {
                changed.push({change: change, field: field, previous: previous});
            }
        });

        if (proposal.note) {
            root.appendChild(el('p', 'mago-inline-note', proposal.note));
        }

        if (!changed.length && !(proposal.rule_trees || []).length) {
            root.appendChild(el('p', 'mago-inline-unchanged', ctx.t('The field already holds this value.')));

            return {element: root, changes: [], hasWarnings: false, shortenTo: null};
        }

        showLabels = changed.length > 1 || (proposal.rule_trees || []).length > 0
            || (changed.length === 1 && changed[0].change.path !== proposal.focused_path);
        changed.forEach(function (item) {
            var row = el('div', 'mago-inline-change');
            var rendered = renderChange(item.previous, asString(item.change.value), item.field, ctx.t);

            if (showLabels) {
                row.appendChild(el('div', 'mago-inline-change-label', item.change.label || item.field.label || item.change.path));
            }
            row.appendChild(rendered.element);
            if (item.change.clear_use_default) {
                row.appendChild(el('p', 'mago-inline-scope', ctx.t('This store view stops using the default value for this field.')));
            }
            list.appendChild(row);
            hasWarnings = hasWarnings || rendered.isTooLong;
            maxLength = rendered.isTooLong ? rendered.maxLength : maxLength;
        });
        (proposal.rule_trees || []).forEach(function (tree) {
            var row = el('div', 'mago-inline-change mago-inline-change--tree');
            var block = el('div', 'mago-inline-diff mago-inline-diff--line');
            var now = el('div', 'mago-inline-new');

            row.appendChild(el('div', 'mago-inline-change-label', tree.part === 'actions'
                ? ctx.t('Apply to these items')
                : ctx.t('Conditions')));
            now.appendChild(el('span', 'mago-inline-tag', ctx.t('New')));
            now.appendChild(el('ins', '', tree.description || ''));
            block.appendChild(now);
            row.appendChild(block);
            row.appendChild(el('p', 'mago-inline-scope', ctx.t('Replaces what is set in this section now. You can change every condition afterwards.')));
            list.appendChild(row);
        });
        root.appendChild(list);

        return {
            element: root,
            changes: changed.map(function (item) { return item.change; }),
            hasWarnings: hasWarnings,
            shortenTo: maxLength
        };
    };
    renderPreview.displayValue = displayValue;

    return renderPreview;
});
