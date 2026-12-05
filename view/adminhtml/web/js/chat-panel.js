define([
    'MagoAssistant_Mago/js/chat/create-chat',
    'MagoAssistant_Mago/js/chat/panel-host'
], function (createChat, createPanelHost) {
    'use strict';

    // The admin side panel: one chat over the whole page, so its elements are found in the document
    // and the page it acts on is the admin page it sits on (form, route, navigation).
    // window.MagoUI is set by panel.phtml before this module is required.
    createChat({
        root: document,
        config: window.MAGO_CONFIG,
        ui: window.MagoUI,
        host: createPanelHost()
    });
});
