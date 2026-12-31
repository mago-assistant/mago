/**
 * Copyright © Mago Assistant
 */
define([
    'jquery',
    'Magento_Ui/js/modal/confirm',
    'Magento_Ui/js/modal/alert',
    'MagoAssistant_Mago/js/live-refresh',
    'MagoAssistant_Mago/js/toast'
], function ($, confirm, alert, liveRefresh, toast) {
    'use strict';

    /**
     * Posts an action on a job or an automation with the form key, after a confirmation whose buttons
     * say what they do ("Keep the job" / "Cancel the job") instead of a plain OK and Cancel. An action
     * with ajax set is sent in the background and the page updates in place, so the admin keeps their
     * place in a long list; the others reload the page.
     *
     * @param {{action: string, data: Object, ajax: ?boolean,
     *     confirm: ?{title: string, message: string, ok: string, cancel: string}}} options
     */
    function post(action, data) {
        var form = $('<form>', {method: 'post', action: action}).hide();
        $.each($.extend({form_key: window.FORM_KEY}, data), function (name, value) {
            form.append($('<input>', {type: 'hidden', name: name, value: value}));
        });
        form.appendTo('body').trigger('submit');
    }

    function postInBackground(action, data, trigger) {
        var body = new FormData();
        $.each($.extend({form_key: window.FORM_KEY}, data), function (name, value) {
            body.append(name, value);
        });
        if (trigger) {
            trigger.disabled = true;
        }

        fetch(action, {method: 'POST', body: body, credentials: 'same-origin', headers: {'X-Requested-With': 'XMLHttpRequest'}})
            .then(function (response) {
                return response.json();
            })
            .then(function (result) {
                if (!result.success) {
                    alert({content: $('<p>').text(result.message).prop('outerHTML')});
                }
                return liveRefresh.refreshNow().then(function () {
                    if (result.success) {
                        toast(result.message);
                    }
                });
            })
            .catch(function () {
                post(action, data);
            });
    }

    function send(options, trigger) {
        if (options.ajax) {
            postInBackground(options.action, options.data, trigger);
            return;
        }
        post(options.action, options.data);
    }

    /**
     * Magento's modal prints the title and the button labels as HTML, and a title can hold a stored
     * name (an automation's, which an admin chose): everything goes in as text
     */
    function asText(value) {
        return $('<span>').text(value || '').html();
    }

    return function (options, trigger) {
        if (!options.confirm) {
            send(options, trigger);
            return;
        }

        confirm({
            title: asText(options.confirm.title),
            focus: '.action-dismiss',
            content: $('<p>').text(options.confirm.message).prop('outerHTML'),
            buttons: [{
                text: asText(options.confirm.cancel),
                class: 'action-secondary action-dismiss',
                click: function (event) {
                    this.closeModal(event);
                }
            }, {
                text: asText(options.confirm.ok),
                class: 'action-primary action-accept',
                click: function (event) {
                    this.closeModal(event);
                    send(options, trigger);
                }
            }]
        });
    };
});
