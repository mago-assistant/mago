/**
 * Copyright © Mago Assistant
 */
define([], function () {
    'use strict';

    var TOAST_MS = 4000;

    /**
     * A short confirmation at the bottom of the page that a screen reader announces and that goes
     * away on its own, e.g. after an action on a job that did not reload the page
     *
     * @param {string} message
     */
    return function (message) {
        var element = document.createElement('div');
        element.className = 'mago-toast';
        element.setAttribute('role', 'status');
        element.textContent = message;
        document.body.appendChild(element);
        window.setTimeout(function () { element.remove(); }, TOAST_MS);
    };
});
