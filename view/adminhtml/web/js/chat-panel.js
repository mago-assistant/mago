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
    var chat = createChat({
        root: document,
        config: window.MAGO_CONFIG,
        ui: window.MagoUI,
        host: createPanelHost()
    });

    if (chat) {
        createPanelShell({root: document, config: window.MAGO_CONFIG, chat: chat});
    }
});
