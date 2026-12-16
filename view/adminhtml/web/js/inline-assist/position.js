/*
 * Copyright © Mago Assistant
 */

/**
 * Where the field assist popover goes: aligned to the field's input, under it when it fits and
 * above it when there is more room there, never behind the chat bar, never taller than the room it
 * has (its body scrolls instead). Called again whenever the page or the popover changes size, so
 * the popover follows its field when a section above it opens or closes.
 */
define([], function () {
    'use strict';

    var GAP = 6;
    var EDGE = 16;
    var MIN_WIDTH = 400;
    var MAX_WIDTH = 560;
    var MIN_HEIGHT = 180;

    /* Scrolling the page for less than this is not worth the jump */
    var MIN_SHIFT = 40;

    function controlOf(container) {
        return container.querySelector('.admin__field-control') || container;
    }

    function isRendered(element) {
        return !!element && document.body.contains(element) && element.getClientRects().length > 0;
    }

    /**
     * The bottom of the room the popover may use: the viewport, or the top of the chat bar when it
     * is showing.
     *
     * @returns {Number}
     */
    function roomBottom() {
        var dock = document.getElementById('mago-dock');
        var bottom = window.innerHeight;
        var dockTop;

        if (dock && !dock.hidden && dock.getClientRects().length) {
            dockTop = dock.getBoundingClientRect().top;
            if (dockTop > 0 && dockTop < bottom) {
                bottom = dockTop;
            }
        }

        return bottom - GAP;
    }

    /**
     * The top of the room the popover may use: under Magento's sticky page actions when they are
     * showing, so the popover's own title and close button are never behind them.
     *
     * @returns {Number}
     */
    function roomTop() {
        var header = document.querySelector('.page-actions._fixed');
        var bottom = header && header.getClientRects().length ? header.getBoundingClientRect().bottom : 0;

        return Math.max(EDGE, bottom + GAP);
    }

    /**
     * When the popover fits on neither side of the field, the page scrolls the field up to just
     * under the header, so the popover gets the room below it instead of being squeezed.
     *
     * @returns {Boolean} whether the page scrolled
     */
    function makeRoomBelow(rect, naturalHeight) {
        var below = roomBottom() - rect.bottom - GAP;
        var shift = Math.min(rect.top - roomTop(), naturalHeight - below);

        if (shift < MIN_SHIFT) {
            return false;
        }
        window.scrollBy(0, shift);

        return true;
    }

    /**
     * @param {Element} popover
     * @param {Element} body the part of the popover that scrolls when there is not enough room
     * @param {Element} container the field's .admin__field
     * @returns {Boolean} false when the field is no longer on the page (a section closed over it)
     */
    function place(popover, body, container) {
        var anchor = controlOf(container);
        var rect;
        var width;
        var naturalHeight;
        var below;
        var above;
        var isAbove;
        var room;

        if (!isRendered(anchor)) {
            return false;
        }

        rect = anchor.getBoundingClientRect();
        width = Math.min(Math.max(rect.width, MIN_WIDTH), MAX_WIDTH, window.innerWidth - 2 * EDGE);
        popover.style.width = width + 'px';
        popover.style.left = (Math.min(Math.max(EDGE, rect.left), window.innerWidth - width - EDGE) + window.scrollX) + 'px';

        naturalHeight = popover.offsetHeight - body.clientHeight + body.scrollHeight;
        below = roomBottom() - rect.bottom - GAP;
        above = rect.top - GAP - roomTop();
        if (naturalHeight > below && naturalHeight > above && makeRoomBelow(rect, naturalHeight)) {
            rect = anchor.getBoundingClientRect();
            below = roomBottom() - rect.bottom - GAP;
            above = rect.top - GAP - roomTop();
        }
        isAbove = naturalHeight > below && above > below;
        room = Math.max(MIN_HEIGHT, isAbove ? above : below);

        popover.style.maxHeight = room + 'px';
        popover.style.top = ((isAbove ? rect.top - GAP - Math.min(naturalHeight, room) : rect.bottom + GAP) + window.scrollY) + 'px';
        popover.classList.toggle('is-above', isAbove);
        markScrollable(body);

        return true;
    }

    /**
     * Marks a body that has more content below what is in view, so its bottom edge fades.
     *
     * @param {Element} body
     */
    function markScrollable(body) {
        body.classList.toggle('is-scrollable', body.scrollTop + body.clientHeight < body.scrollHeight - 1);
    }

    var TRIGGER_SIZE = 22;
    var TRIGGER_GAP = 6;

    /* Past the required asterisk, which Magento draws just after the label text */
    var AFTER_ASTERISK = 16;

    /**
     * The box of the label's own text, not of the label: Magento's label spans its whole column
     * with the text right-aligned in it.
     *
     * @returns {{left: Number, right: Number, top: Number, height: Number}|null}
     */
    function labelTextBox(label) {
        var range = document.createRange();
        var rects;

        range.selectNodeContents(label.querySelector('span') || label);
        rects = Array.prototype.filter.call(range.getClientRects(), function (rect) {
            return rect.width > 0;
        });
        if (!rects.length) {
            return null;
        }

        return {
            left: Math.min.apply(null, rects.map(function (rect) { return rect.left; })),
            right: Math.max.apply(null, rects.map(function (rect) { return rect.right; })),
            top: rects[0].top,
            height: rects[0].height
        };
    }

    /**
     * Puts the icon in front of the label text when the label sits beside its input (the gap
     * between them holds the required asterisk and is too narrow), and after the text when the
     * label sits above the input. A field without a label gets it above its input.
     *
     * @param {Element} trigger
     * @param {Element} container the field's .admin__field
     * @returns {Boolean} false when the field is not on screen
     */
    function placeTrigger(trigger, container) {
        var label = container.querySelector('.admin__field-label');
        var control = controlOf(container);
        var text = label && isRendered(label) ? labelTextBox(label) : null;
        var labelBox;
        var controlBox;
        var left;
        var top;
        var isAfterLabel = false;

        if (!isRendered(control)) {
            return false;
        }
        controlBox = control.getBoundingClientRect();

        if (text) {
            labelBox = label.getBoundingClientRect();
            top = text.top + (text.height - TRIGGER_SIZE) / 2;
            isAfterLabel = labelBox.right > controlBox.left;
            left = isAfterLabel
                ? text.right + AFTER_ASTERISK
                : Math.max(text.left - TRIGGER_SIZE - TRIGGER_GAP, labelBox.left - TRIGGER_SIZE - TRIGGER_GAP);
        } else {
            top = controlBox.top - TRIGGER_SIZE - 2;
            left = controlBox.left;
        }

        trigger.style.left = (left + window.scrollX) + 'px';
        trigger.style.top = (top + window.scrollY) + 'px';
        trigger.classList.toggle('is-after-label', isAfterLabel);

        return true;
    }

    /**
     * Scrolls the page just enough that an element is not hidden behind the chat bar.
     *
     * @param {Element} element
     */
    function revealAboveChatBar(element) {
        var overlap = element.getBoundingClientRect().bottom - roomBottom();

        if (overlap > 0) {
            window.scrollBy({top: overlap + EDGE, behavior: 'smooth'});
        }
    }

    return {
        place: place,
        placeTrigger: placeTrigger,
        revealAboveChatBar: revealAboveChatBar,
        markScrollable: markScrollable,
        controlOf: controlOf
    };
});
