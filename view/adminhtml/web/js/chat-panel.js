define([
    'MagoAssistant_Mago/js/chat/create-chat',
    'MagoAssistant_Mago/js/chat/panel-host',
    'MagoAssistant_Mago/js/chat/panel-shell'
], function (createChat, createPanelHost, createPanelShell) {
    'use strict';

    // The admin side panel: one chat over the whole page, so its elements are found in the document
    // and the page it acts on is the admin page it sits on (form, route, navigation). The shell is
    // the panel's own chrome around the chat: toggle, open and close, full size, history, the log.
    // window.MagoUI is set by panel.phtml before this module is required.
    var config = window.MAGO_CONFIG;
    var chat = createChat({
        root: document,
        config: config,
        ui: window.MagoUI,
        host: createPanelHost()
    });
    var shell = chat ? createPanelShell({root: document, config: config, chat: chat}) : null;

    // Field assist: the assistant icon on form fields (Stores > Configuration > Mago Assistant >
    // Field Assist). Loaded only when it is on, so a store without it pays nothing for it.
    if (config && config.inlineAssist && config.inlineAssist.enabled) {
        require(['MagoAssistant_Mago/js/inline-assist'], function (startInlineAssist) {
            startInlineAssist({
                config: config,
                openConversation: shell ? shell.openConversation : null
            });
        });
    }
});
