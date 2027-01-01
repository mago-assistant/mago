/*
 * Copyright © Mago Assistant
 */

/**
 * Posts one field assist message to the chat's stream endpoint and hands every server-sent event
 * to onEvent(name, data), in order. The same endpoint and event names the chat panel reads; field
 * assist only listens to the few it shows.
 */
define([], function () {
    'use strict';

    var EVENT_PREFIX = 'event: ';
    var DATA_PREFIX = 'data: ';

    /**
     * @param {String} url
     * @param {Object} payload
     * @param {Function} onEvent called with (name, data) for every event
     * @param {AbortSignal} [signal] stops the request: Stop, or the popover closing
     * @returns {Promise} resolved when the stream ends, rejected with an AbortError when stopped
     */
    return function postStream(url, payload, onEvent, signal) {
        return fetch(url, {
            method: 'POST',
            signal: signal,
            headers: {'Content-Type': 'application/json', 'X-Requested-With': 'XMLHttpRequest'},
            body: JSON.stringify(payload),
            credentials: 'same-origin'
        }).then(function (response) {
            var contentType = response.headers.get('content-type') || '';

            if (!response.ok || contentType.indexOf('text/event-stream') === -1) {
                throw new Error('HTTP ' + response.status);
            }

            return readEvents(response.body.getReader(), onEvent);
        });
    };

    function readEvents(reader, onEvent) {
        var decoder = new TextDecoder();
        var buffer = '';
        var eventName = '';

        function handleLine(rawLine) {
            var line = rawLine.trim();
            var data;

            if (line.indexOf(EVENT_PREFIX) === 0) {
                eventName = line.substring(EVENT_PREFIX.length);
                return;
            }

            if (line.indexOf(DATA_PREFIX) !== 0) {
                return;
            }

            try {
                data = JSON.parse(line.substring(DATA_PREFIX.length));
            } catch (e) {
                return;
            }

            onEvent(eventName, data);
        }

        function pump() {
            return reader.read().then(function (chunk) {
                var lines;

                if (chunk.done) {
                    if (buffer) {
                        handleLine(buffer);
                    }
                    return;
                }

                buffer += decoder.decode(chunk.value, {stream: true});
                lines = buffer.split('\n');
                buffer = lines.pop();
                lines.forEach(handleLine);

                return pump();
            });
        }

        return pump();
    }
});
