/* JOVION AI Assistant — Admin script
 *
 * Two responsibilities:
 *   1. Test Connection button (Setup page) — POSTs the API key to our REST
 *      endpoint and reports back inline.
 *   2. "Updated" toast — shows a green confirmation toast top-right whenever
 *      WordPress reports settings were just saved. Replaces the default WP
 *      "Settings saved." notice (which we hide via CSS for our pages).
 */
(function ($) {
    'use strict';

    var I = (window.jovionAssistantAdmin && jovionAssistantAdmin.i18n) || {};
    // Fill %1$s, %2$s … (or a single %s) in a translated string.
    function fmt(str) {
        var args = Array.prototype.slice.call(arguments, 1);
        return String(str || '').replace(/%(\d)\$[sd]/g, function (m, n) { return String(args[n - 1]); }).replace('%s', String(args[0]));
    }

    $(document).ready(function () {
        bindTestConnection();
        bindRefreshModels();
        bindTestStreaming();
        maybeShowSavedToast();
    });

    // -------------------------------------------------------------------------
    // M6.21.0: "Test streaming" (every provider). Opens the /stream-test SSE
    // endpoint with fetch() + a ReadableStream reader and watches HOW the
    // tokens land: trickling in over time = the host passes SSE through
    // (streaming viable); arriving in one block = buffered (host or provider
    // didn't stream). This is the one-click version of the curl -N check and
    // it tests whichever provider's button was clicked.
    // -------------------------------------------------------------------------
    function bindTestStreaming() {
        $(document).on('click', '.jovion-test-streaming', function () {
            var $btn       = $(this);
            var providerId = $btn.data('provider');
            var $status    = $('.jovion-stream-status[data-provider="' + providerId + '"]');

            var apiKey = '';
            var $key = $('#jovion_api_key_' + providerId);
            if ($key.length) { apiKey = String($key.val() || '').trim(); }
            var model = '';
            var $model = $('#jovion-model-input-' + providerId);
            if ($model.length) { model = String($model.val() || '').trim(); }

            var origText = $btn.text();
            $btn.prop('disabled', true).text(I.streaming);
            $status.css('color', '#666').text(I.openingStream);

            function now() { return (window.performance && performance.now) ? performance.now() : Date.now(); }
            var t0 = now();
            var firstTokenAt = null, lastTokenAt = null, tokenCount = 0;
            var probeFirst = null, probeLast = null, probeCount = 0;
            var native = null, errored = null, doneInfo = null, sseBuffer = '';

            function handleEvent(obj) {
                if (!obj || !obj.type) { return; }
                if (obj.type === 'start') {
                    native = !!obj.native;
                } else if (obj.type === 'probe') {
                    // M6.35: server-paced transport probes (120ms apart).
                    // Their arrival spread measures the pipe, not the model.
                    probeCount++;
                    var pts = now();
                    if (probeFirst === null) { probeFirst = pts; }
                    probeLast = pts;
                } else if (obj.type === 'token') {
                    tokenCount++;
                    var ts = now();
                    if (firstTokenAt === null) { firstTokenAt = ts; }
                    lastTokenAt = ts;
                    $status.css('color', '#666').text(fmt(I.streamingTokens, tokenCount));
                } else if (obj.type === 'done') {
                    doneInfo = obj;
                } else if (obj.type === 'error') {
                    errored = obj.error || I.unknownError;
                }
            }

            function drainBuffer() {
                var idx;
                while ((idx = sseBuffer.indexOf('\n')) !== -1) {
                    var line = sseBuffer.slice(0, idx).trim();
                    sseBuffer = sseBuffer.slice(idx + 1);
                    if (line === '' || line.indexOf('data:') !== 0) { continue; }
                    var data = line.slice(5).trim();
                    if (data === '') { continue; }
                    try { handleEvent(JSON.parse(data)); } catch (e) { /* ignore partial */ }
                }
            }

            function finish(transportError) {
                $btn.prop('disabled', false).text(origText);
                if (transportError) { $status.css('color', '#b32d2e').text('✗ ' + transportError); return; }
                if (errored)        { $status.css('color', '#b32d2e').text('✗ ' + errored); return; }
                if (tokenCount === 0) { $status.css('color', '#b32d2e').text('✗ ' + I.noTokens); return; }

                var spread  = (firstTokenAt !== null && lastTokenAt !== null) ? (lastTokenAt - firstTokenAt) : 0;
                var seconds = (doneInfo && typeof doneInfo.seconds !== 'undefined')
                    ? doneInfo.seconds
                    : Math.round((now() - t0) / 100) / 10;
                // M6.35: judge the TRANSPORT by the server-paced probe events
                // (sent 120ms apart), never by model-token timing — a fast
                // provider can emit its whole reply in under 100ms, which the
                // old heuristic misread as host buffering and reported with
                // an alarming ⚠ on a perfectly healthy host. Token spread is
                // kept only as a secondary confirmation.
                var probeSpread = (probeFirst !== null && probeLast !== null) ? (probeLast - probeFirst) : 0;
                var transportOk = (probeCount >= 3 && probeSpread >= 150) || (tokenCount >= 2 && spread >= 100);
                if (native === false) {
                    $status.css('color', '#6b7280')
                           .text('ℹ ' + fmt(I.noNativeStream, tokenCount, seconds));
                } else if (transportOk) {
                    $status.css('color', '#1a7f37')
                           .text('✔ ' + fmt(I.streamVerified, tokenCount, seconds));
                } else {
                    // Not an error and not worth alarm: chat works, replies
                    // are complete — they render in one piece instead of
                    // typing out. Informational grey, no warning glyph.
                    $status.css('color', '#6b7280')
                           .text('ℹ ' + fmt(I.oneBlock, tokenCount, seconds));
                }
            }

            if (!window.fetch || !window.ReadableStream) {
                $status.css('color', '#9a6a00').text(I.noStreamReader);
                $btn.prop('disabled', false).text(origText);
                return;
            }

            fetch(jovionAssistantAdmin.restUrl + 'stream-test', {
                method: 'POST',
                credentials: 'same-origin',
                headers: { 'Content-Type': 'application/json', 'X-WP-Nonce': jovionAssistantAdmin.nonce },
                body: JSON.stringify({ provider: providerId, model: model, api_key: apiKey })
            }).then(function (resp) {
                if (resp.status >= 400) {
                    return resp.text().then(function (t) {
                        var m = 'HTTP ' + resp.status;
                        try { var j = JSON.parse(t); if (j && j.error) { m = j.error; } } catch (e) {}
                        finish(m);
                    });
                }
                if (!resp.body || !resp.body.getReader) { finish(I.streamUnsupported); return; }
                var reader = resp.body.getReader();
                var decoder = new TextDecoder();
                function pump() {
                    return reader.read().then(function (res) {
                        if (res.done) { drainBuffer(); finish(null); return; }
                        sseBuffer += decoder.decode(res.value, { stream: true });
                        drainBuffer();
                        return pump();
                    });
                }
                return pump();
            }).catch(function (err) {
                finish((err && err.message) ? err.message : I.streamFailed);
            });
        });
    }

    // ------------------------------------------------------------------------- POSTs the on-screen Server
    // URL + optional key to /models, then repopulates the Model field's
    // datalist with whatever the server actually has — so the admin picks a
    // real tag instead of guessing one. Free-text entry still works as a
    // fallback. Delegated so it binds even though the button only appears
    // once Local is the selected provider.
    // -------------------------------------------------------------------------
    function bindRefreshModels() {
        $(document).on('click', '.jovion-refresh-models', function () {
            var $btn       = $(this);
            var providerId = $btn.data('provider');
            var $status    = $('.jovion-refresh-status[data-provider="' + providerId + '"]');
            var $modelIn   = $('#jovion-model-input-' + providerId);
            var $datalist  = $('#jovion-model-suggestions-' + providerId);

            // Use the unsaved on-screen values so Refresh works before Save.
            var baseUrl = $('#jovion-local-base-url').val();
            baseUrl = baseUrl ? String(baseUrl).trim() : '';
            var apiKey = $('#jovion_api_key_' + providerId).val();
            apiKey = apiKey ? String(apiKey).trim() : '';

            var origText = $btn.text();
            $btn.prop('disabled', true).text(I.refreshing);
            $status.css('color', '#666').text(I.contacting);

            $.ajax({
                url: jovionAssistantAdmin.restUrl + 'models',
                method: 'POST',
                contentType: 'application/json',
                headers: { 'X-WP-Nonce': jovionAssistantAdmin.nonce },
                data: JSON.stringify({
                    provider: providerId,
                    base_url: baseUrl,
                    api_key:  apiKey
                })
            })
                .done(function (response) {
                    $btn.prop('disabled', false).text(origText);
                    if (response && response.success) {
                        var models = response.models || [];
                        if (!models.length) {
                            $status.css('color', '#9a6a00')
                                   .text(I.noLocalModels);
                            return;
                        }
                        // M6.34: two render targets. Local uses a free-text
                        // input + datalist (suggestions only); the API
                        // providers use a <select>, rebuilt in place with the
                        // current choice kept when it still exists.
                        var $select = $('#jovion-model-select-' + providerId);
                        if ($select.length) {
                            var current     = String($select.val() || '');
                            var recommended = response.recommended || '';
                            $select.empty();
                            for (var i = 0; i < models.length; i++) {
                                var label = models[i] + (models[i] === recommended ? ' ' + I.recommended : '');
                                $('<option>').attr('value', models[i]).text(label).appendTo($select);
                            }
                            if (models.indexOf(current) !== -1) {
                                $select.val(current);
                            } else if (recommended && models.indexOf(recommended) !== -1) {
                                $select.val(recommended);
                            }
                        } else {
                            $datalist.empty();
                            for (var j = 0; j < models.length; j++) {
                                $('<option>').attr('value', models[j]).appendTo($datalist);
                            }
                            // Don't leave the box blank — seed the first model.
                            if ($modelIn.length && !String($modelIn.val()).trim()) {
                                $modelIn.val(models[0]);
                            }
                        }
                        $status.css('color', '#1a7f37')
                               .text('✔ ' + fmt(I.modelsFound, models.length));
                    } else {
                        $status.css('color', '#b32d2e')
                               .text('✗ ' + ((response && response.error) || I.noModelList));
                    }
                })
                .fail(function (xhr) {
                    $btn.prop('disabled', false).text(origText);
                    var msg = 'HTTP ' + xhr.status;
                    if (xhr.responseJSON && xhr.responseJSON.error) {
                        msg = xhr.responseJSON.error;
                    }
                    $status.css('color', '#b32d2e').text('✗ ' + msg);
                });
        });
    }

    // -------------------------------------------------------------------------
    // 1. Test Connection (M5.00: per-provider buttons)
    //
    // Setup tab renders one Test button per registered provider. Each
    // button has data-provider="gemini|openai|anthropic" and is paired
    // with an input matching that provider id. Delegated handler lets
    // a single binding serve all three buttons.
    // -------------------------------------------------------------------------
    function bindTestConnection() {
        var $buttons = $('.jovion-test-connection');
        if (!$buttons.length) return;

        $buttons.on('click', function () {
            var $btn       = $(this);
            var providerId = $btn.data('provider');
            var $input     = $('#jovion_api_key_' + providerId);
            var $resultBox = $('#jovion-test-result-' + providerId);
            var apiKey     = $input.val().trim();

            if (!apiKey) {
                showResult($resultBox, 'error', jovionAssistantAdmin.i18n.enterKey);
                return;
            }

            $btn.prop('disabled', true).text(I.testing);
            showResult($resultBox, 'info', jovionAssistantAdmin.i18n.testing);

            $.ajax({
                url: jovionAssistantAdmin.restUrl + 'test',
                method: 'POST',
                contentType: 'application/json',
                headers: { 'X-WP-Nonce': jovionAssistantAdmin.nonce },
                data: JSON.stringify({
                    api_key:  apiKey,
                    // M5.00: pass the provider explicitly so the test
                    // hits whichever provider's "Test" button the
                    // admin clicked, even if it isn't the saved active.
                    provider: providerId
                })
            })
                .done(function (response) {
                    $btn.prop('disabled', false).text(I.test);
                    if (response.success) {
                        var providerName = response.provider_label || jovionAssistantAdmin.i18n.successFallback || 'The AI provider';
                        var successMsg = jovionAssistantAdmin.i18n.success.replace('%s', providerName);
                        showResult($resultBox, 'success', '✔ ' + successMsg + (response.reply || I.emptyReply));
                    } else {
                        showResult($resultBox, 'error', '✗ ' + jovionAssistantAdmin.i18n.failed + (response.error || I.unknownError));
                    }
                })
                .fail(function (xhr) {
                    $btn.prop('disabled', false).text(I.test);
                    var msg = 'HTTP ' + xhr.status;
                    if (xhr.responseJSON && xhr.responseJSON.error) {
                        msg = xhr.responseJSON.error;
                    }
                    showResult($resultBox, 'error', '✗ ' + jovionAssistantAdmin.i18n.failed + msg);
                });
        });

        function showResult($box, state, message) {
            var cls = 'ja-callout ja-callout--' + state;
            $box.attr('class', cls + ' jovion-test-result').text(message).show();
        }

        // M6.19.39: Connect / Disconnect toggle. Connect runs a live test
        // and, on success, persists the key + marks the provider connected
        // (button flips to Disconnect). Disconnect marks it inactive but
        // keeps the key, so reconnecting only re-tests.
        $(document).on('click', '.jovion-connect-toggle', function () {
            var $btn       = $(this);
            var providerId = $btn.data('provider');
            var connected  = String($btn.attr('data-connected')) === '1';
            var $input     = $('#jovion_api_key_' + providerId);
            var $resultBox = $('#jovion-test-result-' + providerId);
            var $status    = $('.jovion-connect-status[data-provider="' + providerId + '"]');
            var i18n       = jovionAssistantAdmin.i18n || {};

            if (connected) {
                // Disconnect.
                $btn.prop('disabled', true).text(i18n.disconnecting || 'Disconnecting…');
                $.ajax({
                    url: jovionAssistantAdmin.restUrl + 'disconnect',
                    method: 'POST',
                    contentType: 'application/json',
                    headers: { 'X-WP-Nonce': jovionAssistantAdmin.nonce },
                    data: JSON.stringify({ provider: providerId })
                }).done(function () {
                    $btn.prop('disabled', false)
                        .text(i18n.connect || 'Connect')
                        .attr('data-connected', '0')
                        .removeClass('is-connected');
                    $status.hide().text('');
                }).fail(function () {
                    $btn.prop('disabled', false).text(i18n.disconnect || 'Disconnect');
                });
                return;
            }

            // Connect: needs a key (except Local).
            var apiKey = $input.length ? $input.val().trim() : '';
            if (!apiKey && providerId !== 'local') {
                showResult($resultBox, 'error', i18n.enterKey || 'Enter an API key first.');
                return;
            }
            $btn.prop('disabled', true).text(i18n.connecting || 'Connecting…');
            showResult($resultBox, 'info', i18n.testing || 'Testing…');
            $.ajax({
                url: jovionAssistantAdmin.restUrl + 'connect',
                method: 'POST',
                contentType: 'application/json',
                headers: { 'X-WP-Nonce': jovionAssistantAdmin.nonce },
                data: JSON.stringify({ provider: providerId, api_key: apiKey })
            }).done(function (response) {
                if (response.success) {
                    var label = response.provider_label || 'The AI provider';
                    showResult($resultBox, 'success', '✔ ' + (i18n.connected || 'Connected! ') + label);
                    $btn.prop('disabled', false)
                        .text(i18n.disconnect || 'Disconnect')
                        .attr('data-connected', '1')
                        .addClass('is-connected');
                    $status.text(i18n.connectedDot || '● Connected').show();
                    // M6.26.0: nudge people to persist the choice — the active
                    // provider/model only stick on a real form save.
                    var $save = $btn.siblings('.jovion-inline-save');
                    if ($save.length) {
                        $save.removeClass('jovion-pulse');
                        // force reflow so the animation restarts if re-connected
                        void $save[0].offsetWidth;
                        $save.addClass('jovion-pulse');
                        setTimeout(function () { $save.removeClass('jovion-pulse'); }, 2600);
                    }
                } else {
                    $btn.prop('disabled', false).text(i18n.connect || 'Connect');
                    showResult($resultBox, 'error', '✗ ' + (i18n.failed || 'Failed: ') + (response.error || I.unknownError));
                }
            }).fail(function (xhr) {
                $btn.prop('disabled', false).text(i18n.connect || 'Connect');
                var msg = (xhr.responseJSON && xhr.responseJSON.error) || ('HTTP ' + xhr.status);
                showResult($resultBox, 'error', '✗ ' + (i18n.failed || 'Failed: ') + msg);
            });
        });
    }

    // -------------------------------------------------------------------------
    // 2. "Updated" toast — DEPRECATED in M4.16
    //
    // The save confirmation is now an inline green banner rendered server-side
    // by Jovion_Assistant_Admin_Shell::print_save_banner(). This function is
    // kept as a no-op for backward compat; showToast() and the #ja-toast DOM
    // element remain available via window.jovionAssistantToast for any future
    // ad-hoc inline notifications, but no save flow triggers it anymore.
    // -------------------------------------------------------------------------
    function maybeShowSavedToast() {
        // Intentionally empty — see comment block above.
        return;
    }

    /**
     * Show the green confirmation toast. Auto-dismisses after 3s.
     * Exposed on window for any future inline-trigger needs.
     */
    function showToast(message) {
        // Reuse a single toast element so rapid saves don't stack.
        var $toast = $('#ja-toast');
        if (!$toast.length) {
            $toast = $(
                '<div id="ja-toast" class="ja-toast" role="status" aria-live="polite">' +
                    '<span class="ja-toast__check" aria-hidden="true">✓</span>' +
                    '<span class="ja-toast__msg"></span>' +
                '</div>'
            );
            $('body').append($toast);
        }
        $toast.find('.ja-toast__msg').text(message);

        // Force reflow so the transition runs on first show.
        // eslint-disable-next-line no-unused-expressions
        $toast[0].offsetHeight;
        $toast.addClass('is-visible');

        // Cancel any pending dismissal, then schedule a fresh one.
        if ($toast.data('dismissTimer')) {
            clearTimeout($toast.data('dismissTimer'));
        }
        var t = setTimeout(function () {
            $toast.removeClass('is-visible');
        }, 3000);
        $toast.data('dismissTimer', t);
    }

    // Expose for any inline callers.
    window.jovionAssistantToast = showToast;
})(jQuery);


/* ---------------------------------------------------------------------------
 * Page behaviours moved out of inline <script> tags (2026-09-08).
 *
 * They were printed from the Setup and chatbot settings screens.
 * Both guard on their own elements, so loading them with the rest of the admin
 * script on every JOVION screen costs nothing on the pages they do not serve.
 * ------------------------------------------------------------------------ */

/* Setup screen. */
// M5.00: provider picker behaviour. Selecting a card swaps
// which provider block is visible. The radio inputs handle
// form submission; this script just controls visibility.
// Pure vanilla — no jQuery dependency to keep Setup loading fast.
(function() {
    var radios = document.querySelectorAll('input[name="jovion_assistant_active_provider"]');
    var blocks = document.querySelectorAll('.ja-provider-block');
    var cards  = document.querySelectorAll('.ja-provider-card');

    function showProvider(pid) {
        blocks.forEach(function(b) {
            b.style.display = (b.dataset.provider === pid) ? '' : 'none';
        });
        cards.forEach(function(c) {
            var input = c.querySelector('input[type="radio"]');
            var isActive = input && input.value === pid;
            c.style.borderColor = isActive ? 'var(--ja-accent,#2563eb)' : '#e5e5e5';
            c.style.background  = isActive ? '#f0f6ff' : '#fff';
        });
        // M6.19.49: show the standalone Local setup guide only when
        // Local is the selected provider (contextual help right where
        // it's relevant).
        var guide = document.getElementById('ja-local-setup');
        if (guide) { guide.style.display = (pid === 'local') ? '' : 'none'; }
    }

    radios.forEach(function(r) {
        r.addEventListener('change', function() {
            if (this.checked) showProvider(this.value);
        });
    });
})();

/* Chatbot settings — colour-picker resets. */
// M6.19.16: reset-to-default for color pickers. Each reset
// button restores the color input that immediately precedes
// it (its label) to that input's data-default value.
(function () {
    document.addEventListener('click', function (e) {
        var btn = e.target.closest ? e.target.closest('.ja-color-reset') : null;
        if (!btn || btn.disabled) return;
        e.preventDefault();
        // Find the nearest color input before this button.
        var scope = btn.closest('td') || document;
        var inputs = scope.querySelectorAll('.ja-color-reset-target');
        var target = null;
        for (var i = 0; i < inputs.length; i++) {
            // The input physically before the button in DOM order.
            if (inputs[i].compareDocumentPosition(btn) & Node.DOCUMENT_POSITION_FOLLOWING) {
                target = inputs[i];
            }
        }
        if (target && target.getAttribute('data-default')) {
            target.value = target.getAttribute('data-default');
            target.dispatchEvent(new Event('change', { bubbles: true }));
        }
    });
})();


/* Unsaved-changes guard for the settings tabs.
 * Was inline in admin-shell.php; the one translated string it needs now
 * arrives through the jovionAssistantAdmin object. */
// M6.19.22: warn before leaving a tab with unsaved changes.
// Settings tabs are plain links (full page loads), so an
// unsaved edit is otherwise lost silently when switching tabs.
(function () {
    var forms = document.querySelectorAll('.ja-main form[action="options.php"], .ja-main form.ja-guard-form');
    if (!forms.length) return;
    var dirty = false;
    function markDirty() { dirty = true; }
    forms.forEach(function (f) {
        f.addEventListener('input', markDirty);
        f.addEventListener('change', markDirty);
        // Submitting the form is a save — clear the guard so we
        // don't warn on the resulting navigation.
        f.addEventListener('submit', function () { dirty = false; });
    });
    // Intercept tab links and Pro rail links while dirty.
    var navLinks = document.querySelectorAll('.ja-tabs a, .ja-rail__item');
    navLinks.forEach(function (a) {
        a.addEventListener('click', function (e) {
            if (!dirty) return;
            var ok = window.confirm((window.jovionAssistantAdmin && jovionAssistantAdmin.unsavedWarning) || '');
            if (!ok) { e.preventDefault(); }
        });
    });
    // Native guard for closing the tab / hard navigation.
    window.addEventListener('beforeunload', function (e) {
        if (!dirty) return;
        e.preventDefault();
        e.returnValue = '';
    });
})();


/* Spoken-voice picker on the Setup tab. Was inline; the one translated
 * label now arrives through jovionAssistantAdmin. */
(function () {
    var sel = document.getElementById('jovion-admin-voice-name');
    if (!sel || !window.speechSynthesis) return;
    function fill() {
        var voices = window.speechSynthesis.getVoices() || [];
        if (!voices.length) return;
        var saved = sel.getAttribute('data-saved') || '';
        sel.innerHTML = '';
        var def = document.createElement('option');
        def.value = ''; def.textContent = (window.jovionAssistantAdmin && jovionAssistantAdmin.browserDefaultVoice) || 'Browser default';
        if (saved === '') def.selected = true;
        sel.appendChild(def);
        voices.forEach(function (v) {
            var o = document.createElement('option');
            o.value = v.name;
            o.textContent = v.name + ' (' + v.lang + ')';
            if (v.name === saved) o.selected = true;
            sel.appendChild(o);
        });
    }
    fill();
    window.speechSynthesis.addEventListener('voiceschanged', fill);
})();


/* ---------------------------------------------------------------------------
 * Confirm-before-submit for destructive forms and buttons.
 *
 * Markup carries data-jovion-confirm="…question…" on a <form> (asked on
 * submit) or on a submit button (asked on click), instead of an inline
 * onsubmit/onclick handler. Cancelling stops the submit.
 * ------------------------------------------------------------------------ */
(function () {
    document.addEventListener('click', function (e) {
        var btn = e.target && e.target.closest ? e.target.closest('button[data-jovion-confirm], input[data-jovion-confirm], a[data-jovion-confirm]') : null;
        if (btn && !window.confirm(btn.getAttribute('data-jovion-confirm'))) {
            e.preventDefault();
            e.stopImmediatePropagation();
        }
    }, true);
    document.addEventListener('submit', function (e) {
        var form = e.target;
        if (form && form.matches && form.matches('form[data-jovion-confirm]')
            && !window.confirm(form.getAttribute('data-jovion-confirm'))) {
            e.preventDefault();
            e.stopImmediatePropagation();
        }
    }, true);
})();
