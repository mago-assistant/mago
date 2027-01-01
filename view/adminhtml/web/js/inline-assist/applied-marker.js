/*
 * Copyright © Mago Assistant
 */

/**
 * The line under a field field assist filled in: "Changed by Mago, not saved yet. Undo". It stays
 * after the popover closes, so Undo is there for as long as the page is, and it goes away by itself
 * once the field holds something else: the administrator typed over it, or Undo ran.
 */
define([], function () {
    'use strict';

    function asString(value) {
        if (Array.isArray(value)) {
            return value.join(',');
        }

        return value === null || typeof value === 'undefined' ? '' : String(value);
    }

    /**
     * @param {{t: Function, assistantName: String}} options
     */
    return function createAppliedMarkers(options) {
        var markers = {};

        function remove(path) {
            var marker = markers[path];

            if (!marker) {
                return;
            }
            if (marker.subscription) {
                marker.subscription.dispose();
            }
            marker.element.remove();
            delete markers[path];
        }

        /**
         * @param {Object} component the field component that now holds the applied value
         * @param {Function} onUndo
         */
        function add(component, onUndo) {
            var path = component.dataScope;
            var control = document.querySelector('.admin__field[data-index="' + component.index + '"] .admin__field-control');
            var element;
            var undo;
            var appliedValue = asString(component.value());

            remove(path);
            if (!control) {
                return;
            }

            element = document.createElement('div');
            element.className = 'mago-inline-applied';
            element.appendChild(document.createTextNode(options.t('Changed by %1, not saved yet.', options.assistantName) + ' '));
            undo = document.createElement('button');
            undo.type = 'button';
            undo.className = 'mago-inline-applied-undo';
            undo.textContent = options.t('Undo');
            undo.addEventListener('click', function () {
                onUndo();
            });
            element.appendChild(undo);
            control.appendChild(element);
            if (options.onAdded) {
                options.onAdded(element);
            }

            markers[path] = {
                element: element,
                subscription: typeof component.value.subscribe === 'function'
                    ? component.value.subscribe(function (value) {
                        if (asString(value) !== appliedValue) {
                            remove(path);
                        }
                    })
                    : null
            };
        }

        /**
         * The same line under an element that is not a form field, such as a rule's condition
         * tree. It goes when Undo runs or the element leaves the page.
         *
         * @param {String} key
         * @param {Element} target
         * @param {Function} onUndo
         */
        function addAfter(key, target, onUndo) {
            var element = document.createElement('div');
            var undo = document.createElement('button');

            remove(key);
            element.className = 'mago-inline-applied';
            element.appendChild(document.createTextNode(options.t('Changed by %1, not saved yet.', options.assistantName) + ' '));
            undo.type = 'button';
            undo.className = 'mago-inline-applied-undo';
            undo.textContent = options.t('Undo');
            undo.addEventListener('click', function () {
                onUndo();
            });
            element.appendChild(undo);
            target.after(element);
            markers[key] = {element: element, subscription: null};
        }

        return {
            add: add,
            addAfter: addAfter,
            remove: remove
        };
    };
});
