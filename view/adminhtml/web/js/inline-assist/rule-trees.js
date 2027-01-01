/*
 * Copyright © Mago Assistant
 */

/**
 * Puts proposed condition trees on a cart price rule form, and takes them off again for Undo.
 *
 * The server rendered each tree with Magento's own block (RuleTreeRenderer), so the new tree holds
 * exactly the inputs Magento would have rendered: the form collects them on Save the way it always
 * does (form.js re-reads every [data-form-part] input when it validates). Here the form's current
 * tree is swapped for the new one and given its own VarienRulesForm, the script that makes the
 * tree editable, so the administrator can tweak every condition before saving. The old tree is
 * kept as it is, with its own script object, so Undo puts back exactly what was there.
 */
define(['jquery', 'uiRegistry'], function ($, registry) {
    'use strict';

    var SCRIPT_URL = /new VarienRulesForm\('[^']*',\s*'([^']+)'\)/;
    var WAIT_STEP_MS = 50;
    var WAIT_LIMIT_MS = 4000;

    /**
     * Magento renders a collapsed section's contents only once it has been opened, so the tree
     * is not on the page yet; opening the section the server named renders it, and the
     * administrator sees the result there.
     *
     * @param {Object} tree a proposal's rule tree: form namespace and section index
     */
    function openSection(tree) {
        var section = registry.get(function (component) {
            return !!component && component.index === tree.section
                && typeof component.name === 'string' && component.name.indexOf(tree.form + '.') === 0
                && typeof component.opened === 'function';
        });

        if (section && !section.opened()) {
            section.opened(true);
        }
    }

    function whenOnPage(id, callback) {
        var waited = 0;
        var timer;

        if (document.getElementById(id)) {
            callback(document.getElementById(id));

            return;
        }
        timer = window.setInterval(function () {
            var element = document.getElementById(id);

            waited += WAIT_STEP_MS;
            if (element || waited >= WAIT_LIMIT_MS) {
                window.clearInterval(timer);
                callback(element);
            }
        }, WAIT_STEP_MS);
    }

    function treeOf(fieldset) {
        return fieldset.closest('.rule-tree') || fieldset;
    }

    function parseTree(html, fieldsetId) {
        var template = document.createElement('template');
        var fieldset;

        template.innerHTML = html;
        fieldset = template.content.getElementById(fieldsetId);

        return fieldset ? treeOf(fieldset) : null;
    }

    function newChildUrlOf(html, current) {
        var match = html.match(SCRIPT_URL);

        if (current && current.newChildUrl) {
            return current.newChildUrl;
        }

        return match ? match[1] : '';
    }

    /**
     * @param {String} fieldsetId
     * @param {String} newChildUrl
     * @param {Function} callback called once the tree is editable
     */
    function makeEditable(fieldsetId, newChildUrl, callback) {
        require(['Magento_Rule/rules'], function (VarienRulesForm) {
            window[fieldsetId] = new VarienRulesForm(fieldsetId, newChildUrl);
            callback();
        });
    }

    /**
     * @param {Array} trees the proposal's rule_trees: {part, fieldset_id, html, description}
     * @param {Function} callback called with {applied: Array, failed: Array, undo: Function}
     */
    function apply(trees, callback) {
        var swapped = [];
        var failed = [];
        var pending = (trees || []).length;

        function settle() {
            pending--;
            if (pending === 0) {
                finish();
            }
        }

        function finish() {
            callback({
                applied: swapped.map(function (item) { return {part: item.part, element: item.next}; }),
                failed: failed,
                undo: function () {
                    swapped.forEach(function (item) {
                        item.next.replaceWith(item.previous);
                        window[item.fieldsetId] = item.previousScript;
                    });
                }
            });
        }

        if (pending === 0) {
            finish();

            return;
        }

        trees.forEach(function (tree) {
            openSection(tree);
            whenOnPage(tree.fieldset_id, function (currentFieldset) {
                var next = parseTree(String(tree.html || ''), tree.fieldset_id);
                var previous;
                var previousScript;

                if (!currentFieldset || !next) {
                    failed.push({part: tree.part});
                    settle();

                    return;
                }

                previous = treeOf(currentFieldset);
                previousScript = window[tree.fieldset_id];
                swapped.push({
                    part: tree.part,
                    fieldsetId: tree.fieldset_id,
                    previous: previous,
                    previousScript: previousScript,
                    next: next
                });
                previous.replaceWith(next);
                $(next).trigger('contentUpdated');
                makeEditable(tree.fieldset_id, newChildUrlOf(String(tree.html || ''), previousScript), settle);
            });
        });
    }

    return {
        apply: apply
    };
});
