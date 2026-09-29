/* JOVION AI Assistant — floating assistant bubble + command centre.
 *
 * Was 1,951 lines printed inline from Bubble_Renderer::render_script(). The 47
 * values it needs from PHP — translated strings, REST endpoints, nonces and a
 * couple of limits — now arrive through wp_localize_script as `jovionBubble`
 * rather than being interpolated into the script body, which is what let this
 * become a static, cacheable file.
 */
(function() {
    var JB = window.jovionBubble || {};
    // Fill the first %s in a translated string.
    function jvFmt(str, value) { return String(str || '').replace('%s', String(value)); }
    // Escape a translated string for use inside markup.
    function jvEsc(str) { var d = document.createElement('div'); d.textContent = String(str || ''); return d.innerHTML; }
    const REST_URL    = JB.urlChat;
    const STREAM_URL  = JB.urlChatStream; // M6.25.0 live streaming
    const CHATS_BASE  = JB.urlChats;
    const NONCE       = JB.nonce;
    // M6.29.29: provider connect/disconnect. Both endpoints already
    // existed for the settings screen; the panel just calls them.
    const CONNECT_URL    = JB.urlV1Connect;
    const DISCONNECT_URL = JB.urlV1Disconnect;
    const CC_REFRESH_URL = JB.urlCcRefresh;
    // page=jovion-assistant is the Setup tab (the first submenu item),
    // which is where a provider's API key is entered.
    const SETUP_URL      = JB.urlSetup;
    const POSITION    = JB.position; // 'bottom-right' | 'bottom-center' | 'bottom-left'
    const VOICE_ENABLED = JB.voiceEnabled; // M6.19.15
    const VOICE_NAME = JB.voiceName; // M6.28.5 exact voice name
    const VOICE_GENDER = ''; // M6.28.5: gender heuristic retired in favour of named voices
    // M6.29.22: image attachments (screenshots → vision).
    const VISION_ENABLED  = JB.visionEnabled;
    // Both limits come from Chat_Handler so the browser and the REST
    // endpoint can never enforce two different numbers.
    const MAX_ATTACH      = JB.attachMaxCount;  // images per message
    const MAX_ATTACH_BYTES = JB.attachMaxBytes; // per file, BEFORE downscaling
    const ATTACH_MAX_EDGE = 1568;    // long-edge px after downscale
    const ATTACH_HISTORY_TURNS = 2;  // user turns that keep their images on the wire
    // Declared up here, not beside the code that uses it: `const` is not
    // hoisted, and the saved-size restore below runs immediately — reading
    // IS_TOUCH before its declaration would throw and take the panel down.
    const IS_TOUCH = !!(window.matchMedia
        && window.matchMedia('(hover: none) and (pointer: coarse)').matches);
    const LS_KEY      = 'jovion_assistant.edge_rail.size.v2'; // M6.19.25: v2 → adopt the new larger default once
    // Personalized strings, computed server-side.
    const WELCOME_MSG = JB.txtWelcome;
    const RESET_MSG   = JB.txtReset;

    const toggleBtn  = document.getElementById('jovion-bubble-toggle');
    const windowEl   = document.getElementById('jovion-bubble-window');
    const colsBtn    = document.getElementById('jovion-bubble-cols');
    const closeBtn   = document.getElementById('jovion-bubble-close');
    const resetBtn   = document.getElementById('jovion-bubble-reset');
    const trashBtn   = document.getElementById('jovion-bubble-trash');
    const messagesEl = document.getElementById('jovion-bubble-messages');
    const inputEl    = document.getElementById('jovion-bubble-input');
    const sendBtn    = document.getElementById('jovion-bubble-send');

    // === Chat history state (M4.20) ===
    // history[] is the in-memory message list, mirrored to the
    // server after each turn. currentConversationId is null until
    // the first turn is persisted; after that it's the DB row id
    // we keep updating in place. Reset deletes the row server-side
    // and resets both fields to a fresh state.
    let history = [];
    let currentConversationId = null;
    // Used to suppress the "Hi I'm JOVION" welcome bubble when we're
    // restoring an existing conversation on panel open.
    let hasLoadedFromServer = false;
    // M6.27.0: whether the panel has been detached from its docked
    // corner and is free-floating (top/left positioned).
    let floating = false;

    // === Persisted size + position ===
    try {
        const saved = IS_TOUCH ? {} : JSON.parse(localStorage.getItem(LS_KEY) || '{}');
        if (saved && saved.w && saved.h) {
            applySize(saved.w, saved.h);
        }
        if (saved && typeof saved.x === 'number' && typeof saved.y === 'number') {
            floating = true;
            windowEl.classList.add('jv-floating');
            applyPosition(saved.x, saved.y);
        }
    } catch (e) {}
    // M6.29.29: the command center needs room for three columns, so the
    // floor went from 480x520 to 1140x660 — that's 250 + 250 for the
    // side columns plus a workable stream, and enough height that the
    // right column never scrolls, which turned out to be the wrong
    // column to size against: it needs 463px where the LEFT one needs
    // 568px, and 660 also left out the 44px chips footer. Together that
    // put the floor 34px short, so the left column scrolled at the
    // minimum and clipped the last row of the column — hence 700. If either column
    // gains a section, measure BOTH and add header + footer before
    // touching JV_MIN_H.
    // The first cut at 620 left the column
    // content exactly equal to its box: fine with the fallback mono, but
    // a scrollbar the moment IBM Plex Mono is actually installed and the
    // rows render a shade taller. The floor also auto-corrects
    // a size saved by an older version: it bumps up on the next open,
    // and anyone who sized it LARGER keeps their size.
    //
    // The floor is itself clamped to the viewport. On a laptop narrower
    // than 1040 we must not force the panel off-screen — it shrinks and
    // the width tiers below drop the columns instead.
    // 660 was 34px short: the floor accounted for the header and the
    // grid but not the chips footer, so the left column — the taller of
    // the two at 568px — scrolled at the minimum size and clipped the
    // last row of the column. Measured: header 56 + footer 44 + column 568 = 668.
    // 700 keeps ~30px of headroom for a wrapped provider label or a
    // browser that rounds line boxes differently, and still fits a
    // 768px-tall screen under the max-height: calc(100vh - 48px) cap.
    const JV_MIN_W = 1140, JV_MIN_H = 700;
    function applySize(w, h) {
        const maxW = Math.max(320, window.innerWidth  - 48);
        const maxH = Math.max(380, window.innerHeight - 48);
        w = Math.min(maxW, Math.max(Math.min(JV_MIN_W, maxW), w));
        h = Math.min(maxH, Math.max(Math.min(JV_MIN_H, maxH), h));
        windowEl.style.width  = w + 'px';
        windowEl.style.height = h + 'px';
        applyWidthTiers(w);
        return { w: w, h: h };
    }
    // M6.29.29: column visibility keys off the PANEL's own width, not
    // the viewport — the panel is resizable independently of the window,
    // so a media query is the wrong instrument (that was the M6.29.4
    // bug, where a max-width query never fired on desktop).
    function applyWidthTiers(w) {
        // Must sit BELOW the JV_MIN_W floor: that floor exists so all
        // three columns fit, so dragging down to it has to keep them.
        // At 1060 the panel dropped a column the moment it hit its own
        // minimum, which made the floor pointless.
        windowEl.classList.toggle('jv-w2', w < 1020);  // drop the right column
        windowEl.classList.toggle('jv-w1', w < 820);   // drop both columns
        windowEl.classList.toggle('jv-narrow', w < 620);
    }
    // === Focus mode: hide the side columns ===
    //
    // Persisted in the same localStorage object as size and position
    // rather than a key of its own — it is the same kind of fact about
    // how this browser likes the panel, and IS_TOUCH already guards
    // that object from being written by a phone session.
    //
    // The button is hidden by CSS at .jv-w1, where both columns are
    // already gone. Keying off the panel's own width rather than a
    // media query is deliberate: the panel is resizable independently
    // of the viewport, which is what made the M6.29.4 media query
    // never fire on desktop.
    function applyColsHidden(hidden) {
        windowEl.classList.toggle('jv-cols-hidden', !!hidden);
        if (!colsBtn) return;
        const label = hidden
            ? JB.txtShowSideColumns
            : JB.txtHideSideColumns;
        colsBtn.setAttribute('aria-expanded', hidden ? 'false' : 'true');
        colsBtn.setAttribute('title', label);
        colsBtn.setAttribute('aria-label', label);
        colsBtn.classList.toggle('is-on', !!hidden);
    }
    if (colsBtn) {
        colsBtn.addEventListener('click', function () {
            const nowHidden = !windowEl.classList.contains('jv-cols-hidden');
            applyColsHidden(nowHidden);
            if (IS_TOUCH) return;
            try {
                const d = JSON.parse(localStorage.getItem(LS_KEY) || '{}');
                d.colsHidden = nowHidden;
                localStorage.setItem(LS_KEY, JSON.stringify(d));
            } catch (e) {}
        });
        try {
            const d = IS_TOUCH ? {} : JSON.parse(localStorage.getItem(LS_KEY) || '{}');
            if (d && d.colsHidden) applyColsHidden(true);
        } catch (e) {}
    }

    // Keep the tier classes in sync with the panel's actual rendered
    // width (covers the no-saved-size open + viewport resize).
    function syncNarrow() {
        const rw = windowEl.getBoundingClientRect().width;
        if (rw > 0) applyWidthTiers(rw);
    }
    // M6.27.0: place the panel at an absolute viewport position,
    // clamped so the header stays grabbable on-screen.
    function applyPosition(x, y) {
        const r = windowEl.getBoundingClientRect();
        const maxX = Math.max(0, window.innerWidth  - r.width);
        const maxY = Math.max(0, window.innerHeight - r.height);
        x = Math.max(0, Math.min(maxX, x));
        y = Math.max(0, Math.min(maxY, y));
        // M6.27.1: the panel's entry animation uses fill-mode "both",
        // so its final keyframe's transform (translateX(var(--jv-pos-x)))
        // keeps overriding our inline transform even after it ends — on
        // a centered install that yanks the panel left by half its width
        // the moment it floats. Clearing the animation lets transform:
        // none actually take, so left/top position cleanly.
        windowEl.style.animation = 'none';
        windowEl.style.left      = x + 'px';
        windowEl.style.top       = y + 'px';
        windowEl.style.right     = 'auto';
        windowEl.style.bottom    = 'auto';
        windowEl.style.transform = 'none';
        return { x: x, y: y };
    }
    // M6.27.0: switch from docked (bottom/corner) to floating, keeping
    // the panel exactly where it currently sits so there's no jump.
    function enterFloatMode() {
        if (IS_TOUCH) return;   // a phone shows a fixed sheet, not a window
        if (floating) return;
        const r = windowEl.getBoundingClientRect();
        floating = true;
        windowEl.classList.add('jv-floating');
        applyPosition(r.left, r.top);
    }
    // M6.27.0: re-dock to the configured corner and forget the float
    // position (double-click the header).
    // M6.29.29: double-clicking the header is the "put it back" gesture,
    // so it resets SIZE as well as position — back to the floor, which
    // is the smallest the panel goes and still shows all three columns.
    // applySize() re-clamps against the viewport, so on a screen too
    // small for the floor this lands at the largest size that fits
    // rather than overflowing.
    function redock() {
        floating = false;
        windowEl.classList.remove('jv-floating');
        windowEl.style.left = '';
        windowEl.style.top = '';
        windowEl.style.right = '';
        windowEl.style.bottom = '';
        windowEl.style.transform = '';
        windowEl.style.animation = ''; // M6.27.1: restore CSS animation
        applySize(JV_MIN_W, JV_MIN_H);
        persistSize();
    }
    function persistSize() {
        // Never let a touch session write its sheet dimensions back —
        // they would become the saved size for this browser's desktop
        // sessions too.
        if (IS_TOUCH) return;
        const r = windowEl.getBoundingClientRect();
        const data = { w: Math.round(r.width), h: Math.round(r.height) };
        if (floating) { data.x = Math.round(r.left); data.y = Math.round(r.top); }
        try { localStorage.setItem(LS_KEY, JSON.stringify(data)); }
        catch (e) {}
    }

    // === Open / close ===
    toggleBtn.addEventListener('click', function() {
        openPanel();
    });
    closeBtn.addEventListener('click', function() {
        closePanel();
    });
    document.addEventListener('keydown', function(e) {
        if (e.key === 'Escape' && !windowEl.hidden) closePanel();
    });

    function openPanel() {
        windowEl.hidden = false;
        toggleBtn.style.display = 'none';
        syncNarrow(); // M6.29.4: set the narrow-class for the current size

        // M6.27.0: if the panel was floated, the position restored on
        // load was clamped against a zero-size hidden element. Now that
        // it's visible and measurable, re-clamp so it can't sit partly
        // off-screen.
        if (floating) {
            const r = windowEl.getBoundingClientRect();
            applyPosition(r.left, r.top);
        }

        // First open of this page-load: try to restore the user's
        // most recent conversation from the server. If they have one,
        // populate history + UI from it. If they don't (or the fetch
        // fails), fall back to the welcome bubble.
        //
        // hasLoadedFromServer guards against re-fetching every time
        // the user opens/closes the panel within the same pageload.
        // After Reset, hasLoadedFromServer stays true (no need to
        // re-check the server — we just deleted that conversation).
        if (!hasLoadedFromServer) {
            hasLoadedFromServer = true;
            loadLatestConversation();
        } else if (history.length === 0) {
            addBotMessage(WELCOME_MSG);
        }

        // re-trigger entry animation (skip when floating — the slide-in
        // from the docked corner looks wrong on a free-placed panel).
        if (!floating) {
            windowEl.style.animation = 'none';
            void windowEl.offsetWidth;
            windowEl.style.animation = '';
        }
        setTimeout(() => inputEl.focus(), 100);
    }
    function closePanel() {
        windowEl.hidden = true;
        toggleBtn.style.display = '';
    }

    /**
     * Fetch the user's most recent conversation and replay it into
     * the panel. 204 = no conversations yet (first-time use); 200
     * with a conversation payload = restore it. Anything else = log
     * and fall through to a fresh welcome.
     */
    function loadLatestConversation() {
        fetch(CHATS_BASE + '/latest', {
            method: 'GET',
            credentials: 'same-origin',
            headers: { 'X-WP-Nonce': NONCE },
        })
        .then(r => {
            if (r.status === 204) return null; // no conversations yet
            if (!r.ok) throw new Error('HTTP ' + r.status);
            return r.json();
        })
        .then(data => {
            if (!data || !data.conversation) {
                // First-time use → welcome message.
                addBotMessage(WELCOME_MSG);
                return;
            }
            const conv = data.conversation;
            currentConversationId = conv.id;
            const msgs = Array.isArray(conv.messages) ? conv.messages : [];
            if (msgs.length === 0) {
                addBotMessage(WELCOME_MSG);
                return;
            }
            // Replay messages into the UI in-order, syncing the
            // in-memory history array as we go.
            history = [];
            msgs.forEach(m => {
                if (m.role === 'user') {
                    addUserMessage(m.content);
                    history.push({ role: 'user', content: m.content });
                } else if (m.role === 'assistant') {
                    addBotMessage(m.content);
                    history.push({ role: 'assistant', content: m.content });
                }
                // 'system' messages aren't displayed (the persona is
                // built server-side and not stored in the per-user
                // history blob anyway).
            });
        })
        .catch(err => {
            // Don't surface persistence errors in chat — the user
            // can still chat fine, just without history. Log for
            // debugging.
            console.error('JOVION: failed to load chat history:', err);
            addBotMessage(WELCOME_MSG);
        });
    }

    /**
     * Persist the current message list to the server. Creates a new
     * conversation if currentConversationId is null, otherwise
     * updates that conversation in place. Server returns the row id;
     * we pin it for subsequent saves.
     *
     * Fire-and-forget — the chat experience doesn't block on persist.
     * If persist fails, the user's session continues; on next panel
     * open we'd just see whatever the server last successfully saved.
     */
    function persistConversation() {
        fetch(CHATS_BASE, {
            method: 'POST',
            credentials: 'same-origin',
            headers: {
                'Content-Type': 'application/json',
                'X-WP-Nonce': NONCE,
            },
            body: JSON.stringify({
                conversation_id: currentConversationId,
                // M6.29.22: attachments are deliberately NOT persisted.
                // A stored conversation is a text transcript; writing
                // multi-megabyte base64 into every saved chat row would
                // bloat the table for something the admin already has
                // on disk. Image-only turns keep a short marker so the
                // restored transcript still reads sensibly.
                messages: history.map(function (m) {
                    if (!m || !m.images || !m.images.length) return m;
                    var label = (m.content && m.content.length)
                        ? m.content
                        : JB.txtScreenshotAttached;
                    return { role: m.role, content: label };
                }),
            }),
        })
        .then(r => r.ok ? r.json() : null)
        .then(data => {
            if (data && data.conversation_id) {
                currentConversationId = data.conversation_id;
            }
        })
        .catch(err => {
            console.error('JOVION: failed to persist chat:', err);
        });
    }

    // === Reset / new chat ===
    resetBtn.addEventListener('click', function() {
        // Server-side: delete the current conversation so it doesn't
        // clutter the history list. Fire-and-forget; we don't block
        // the local Reset on the network call.
        if (currentConversationId) {
            fetch(CHATS_BASE + '/' + currentConversationId, {
                method: 'DELETE',
                credentials: 'same-origin',
                headers: { 'X-WP-Nonce': NONCE },
            }).catch(err => {
                console.error('JOVION: failed to delete conversation on reset:', err);
            });
        }
        // Local-side: clear UI and start fresh.
        // M6.29.22: purge attached images BEFORE the DOM is torn down
        // — the transcript nodes still hold their data URIs at this
        // point, and they are what we need to clear.
        purgeAttachmentData();
        history = [];
        currentConversationId = null;
        messagesEl.innerHTML = '';
        addBotMessage(RESET_MSG);
        inputEl.focus();
    });

    // === Trash / delete conversation ===
    // M6.19.40: explicit delete — same effect as New chat but framed
    // as a deliberate wipe. Confirms first so a misclick doesn't lose
    // the conversation.
    if (trashBtn) {
        trashBtn.addEventListener('click', function() {
            var confirmMsg = JB.txtDeleteThisConversation;
            if (VISION_ENABLED) {
                confirmMsg += ' ' + JB.txtAnyAttachedScreenshots;
            }
            if (!window.confirm(confirmMsg)) {
                return;
            }
            // M6.19.44: delete ALL of the user's conversations, not
            // just the current one. Deleting only the current one let
            // an older conversation resurface on the next page load
            // (the /latest endpoint would find it). Wiping all means
            // a cleared chat stays cleared until the user chats again.
            fetch(CHATS_BASE, {
                method: 'DELETE',
                credentials: 'same-origin',
                headers: { 'X-WP-Nonce': NONCE },
            }).catch(err => {
                console.error('JOVION: failed to delete conversations:', err);
            });
            // M6.29.22: deleting the conversation deletes the
            // screenshots with it. They live only in this browser
            // (never in the database), so this is the whole job.
            purgeAttachmentData();
            history = [];
            currentConversationId = null;
            messagesEl.innerHTML = '';
            addBotMessage(WELCOME_MSG);
            inputEl.focus();
        });
    }

    // === Input handling ===
    inputEl.addEventListener('input', function() {
        inputEl.style.height = 'auto';
        inputEl.style.height = Math.min(inputEl.scrollHeight, 120) + 'px';
        updateSendState();
    });
    inputEl.addEventListener('keydown', function(e) {
        if (e.key === 'Enter' && !e.shiftKey) {
            e.preventDefault();
            if (!sendBtn.disabled) sendMessage();
        }
    });
    sendBtn.addEventListener('click', sendMessage);

    // === Voice (M6.19.15) — only when the voice setting is on ===
    if (VOICE_ENABLED) {
        var micBtn = document.getElementById('jovion-bubble-mic');
        var spkBtn = document.getElementById('jovion-bubble-speak');
        var SR = window.SpeechRecognition || window.webkitSpeechRecognition;
        var isFirefox = /firefox/i.test(navigator.userAgent || '');

        // M6.27.3: Whisper (and some browser engines) hallucinate filler
        // like "you", "thank you", or a lone "." on silence/near-silence.
        // Drop those so they don't get typed or auto-sent after the mic
        // is released.
        function jovionIsLikelyHallucination(text) {
            var t = (text || '').toLowerCase().trim();
            // Strip wrapping punctuation/quotes/dashes — turns "." "..." into "".
            t = t.replace(/^[\s.,!?…"'`\-—–]+|[\s.,!?…"'`\-—–]+$/g, '').trim();
            if (t === '') return true;
            var bad = [
                'you', 'thank you', 'thank you very much', 'thanks',
                'thanks for watching', 'thank you for watching',
                'please subscribe', 'subscribe', 'bye', 'bye bye',
                'see you next time', 'see you', 'the end'
            ];
            return bad.indexOf(t) !== -1;
        }

        // M6.27.3: speaking visualizer under the input. Reactive to mic
        // level when the Web Audio API + a stream are available; a CSS
        // keyframe animation covers everything else.
        var vizEl   = document.getElementById('jovion-bubble-voiceviz');
        var vizBars = vizEl ? vizEl.querySelectorAll('span') : [];
        var vizCtx = null, vizAnalyser = null, vizRAF = null;
        function jovionStartViz(stream) {
            if (!vizEl) return;
            vizEl.hidden = false;
            if (!stream) return; // no stream → CSS animation only
            try {
                var AC = window.AudioContext || window.webkitAudioContext;
                if (!AC) return;
                vizCtx = new AC();
                var src = vizCtx.createMediaStreamSource(stream);
                vizAnalyser = vizCtx.createAnalyser();
                vizAnalyser.fftSize = 64;
                vizAnalyser.smoothingTimeConstant = 0.75;
                src.connect(vizAnalyser);
                var data = new Uint8Array(vizAnalyser.frequencyBinCount);
                vizEl.classList.add('is-reactive');
                (function frame() {
                    if (!vizAnalyser) return;
                    vizAnalyser.getByteFrequencyData(data);
                    // M6.28.1: map symmetrically around the centre bar so
                    // the loudest (low-freq) energy sits in the middle and
                    // radiates outward — Knight-Rider style, voice-reactive.
                    var n = vizBars.length;
                    var center = (n - 1) / 2;
                    var maxd = Math.max(1, center);
                    for (var i = 0; i < n; i++) {
                        var d = Math.abs(i - center);
                        var idx = 1 + Math.floor((d / maxd) * (data.length - 2));
                        var v = data[idx] / 255;
                        var scale = 0.18 + v * 1.25;
                        if (scale > 1) scale = 1;
                        vizBars[i].style.transform = 'scaleY(' + scale.toFixed(3) + ')';
                    }
                    vizRAF = requestAnimationFrame(frame);
                })();
            } catch (e) { /* fall back to CSS animation */ }
        }
        function jovionStopViz() {
            if (!vizEl) return;
            vizEl.hidden = true;
            vizEl.classList.remove('is-reactive');
            if (vizRAF) { cancelAnimationFrame(vizRAF); vizRAF = null; }
            for (var i = 0; i < vizBars.length; i++) { vizBars[i].style.transform = ''; }
            vizAnalyser = null;
            if (vizCtx) { try { vizCtx.close(); } catch (e) {} vizCtx = null; }
        }

        function jovionMicBlockedMessage() {
            addBotMessage(JB.txtMicBlocked);
        }
        function jovionMicUnsupportedMessage() {
            if (isFirefox) {
                addBotMessage(JB.txtMicFirefox);
            } else {
                addBotMessage(JB.txtMicUnsupported);
            }
        }

        // M6.28.2: while JOVION is reading a reply aloud (TTS), the open
        // mic would otherwise hear and transcribe JOVION's own voice as a
        // command — a feedback loop that already mis-fired a destructive
        // action. These shared flags let the speak() routine suspend the
        // mic for the duration of playback (+ a short tail), and let each
        // voice path register how to pause/resume itself.
        var jovionSpeaking = false;
        var jovionSpeakingUntil = 0;
        var jovionOnSpeakStart = null; // pause the active mic
        var jovionOnSpeakEnd   = null; // resume the active mic
        function jovionMicSuppressed() { return jovionSpeaking || Date.now() < jovionSpeakingUntil; }

        // M6.28.5: hands-free turn-taking. From the moment a voice
        // command is SENT until its reply has finished being spoken, the
        // mic stays fully idle — no recording, no recognition. This stops
        // the record/transcribe loop from churning the mic while the
        // reply streams and plays, which on some systems cut the TTS off
        // after a few seconds. jovionVoiceIdle() ends the turn: clears the
        // flag and lets the active path resume listening.
        window.__jovionVoiceBusy = false;
        function jovionVoiceIdle() {
            window.__jovionVoiceBusy = false;
            if (typeof jovionOnSpeakEnd === 'function' && jovionOnSpeakEnd) {
                setTimeout(function () { try { jovionOnSpeakEnd(); } catch (e) {} }, 250);
            }
        }
        window.__jovionVoiceIdle = jovionVoiceIdle;

        // An add-on can take over the mic with its own recorder (for example
        // server-side transcription). It receives what it needs from this chat
        // and returns true once it has wired the button.
        var jovionVoiceHook = (typeof window.jovionServerVoice === 'function') ? window.jovionServerVoice : null;
        var jovionVoiceApi = {
            micBtn: micBtn,
            inputEl: inputEl,
            nonce: NONCE,
            hasBrowserEngine: !!SR,
            addBotMessage: function (t) { return addBotMessage(t); },
            showToast: function (t) { return showToast(t); },
            sendMessage: function () { return sendMessage(); },
            updateSendState: function () { return updateSendState(); },
            startViz: function (st) { return jovionStartViz(st); },
            stopViz: function () { return jovionStopViz(); },
            micSuppressed: function () { return jovionMicSuppressed(); },
            isLikelyHallucination: function (t) { return jovionIsLikelyHallucination(t); },
            micBlockedMessage: function () { return jovionMicBlockedMessage(); },
            setVoiceBusy: function (b) { window.__jovionVoiceBusy = !!b; },
            isVoiceBusy: function () { return !!window.__jovionVoiceBusy; },
            onSpeakStart: function (fn) { jovionOnSpeakStart = fn; }
        };

        if (micBtn && jovionVoiceHook && jovionVoiceHook(jovionVoiceApi) === true) {
            // The add-on owns the mic button.
        } else if (micBtn && !SR) {
            // No recognition engine (e.g. Firefox) — keep the button
            // but make it explain the situation instead of dying silently.
            micBtn.classList.add('is-unsupported');
            micBtn.addEventListener('click', jovionMicUnsupportedMessage);
        } else if (micBtn && SR) {
            var recognizing = false;
            var holdMode = false;
            var voiceMode = false;
            var intentionalStop = false; // M6.19.27: suppress the false "mic unavailable" on deliberate stops
            var recog = new SR();
            recog.lang = document.documentElement.lang || 'en';
            recog.interimResults = false;
            recog.continuous = false;
            recog.onresult = function (ev) {
                var said = ev.results[0] && ev.results[0][0] ? ev.results[0][0].transcript : '';
                // M6.28.2: drop anything heard while JOVION is speaking.
                if (said && !jovionIsLikelyHallucination(said) && !jovionMicSuppressed()) {
                    inputEl.value = (inputEl.value ? inputEl.value + ' ' : '') + said;
                    updateSendState();
                    inputEl.focus();
                    if (voiceMode) { window.__jovionVoiceBusy = true; sendMessage(); }
                }
            };
            recog.onend = function () {
                recognizing = false;
                micBtn.classList.remove('is-on');
                jovionStopViz();
                // M6.28.2/M6.28.5: if paused for TTS or mid voice-turn,
                // don't auto-restart here — jovionVoiceIdle() resumes us
                // once the reply has finished being spoken.
                if (jovionMicSuppressed() || window.__jovionVoiceBusy) { return; }
                if (voiceMode) {
                    try { recog.start(); recognizing = true; micBtn.classList.add('is-on'); jovionStartViz(null); }
                    catch (e) { voiceMode = false; micBtn.classList.remove('is-voice'); }
                } else {
                    intentionalStop = false; // M6.19.27: consumed; reset for next time
                }
            };
            recog.onerror = function (ev) {
                recognizing = false;
                micBtn.classList.remove('is-on');
                jovionStopViz();
                // M6.19.27: stopping voice on purpose (tap-off, or
                // ending a press-and-hold) makes the browser fire
                // onerror with 'aborted' — and 'no-speech' just means
                // a quiet clip. Neither is a real failure, so stay
                // silent. Only surface genuine problems.
                if (ev && (ev.error === 'no-speech' || ev.error === 'aborted')) return;
                if (intentionalStop) { intentionalStop = false; return; }
                // M6.28.4: real error — leave voice mode so onend can't
                // restart into the same failure, and name the cause.
                voiceMode = false; micBtn.classList.remove('is-voice');
                if (ev && ev.error === 'not-allowed') { jovionMicBlockedMessage(); return; }
                var ecode = (ev && ev.error) ? ev.error : 'unknown';
                if (ecode === 'network' || ecode === 'service-not-allowed') {
                    addBotMessage(jvFmt(JB.txtSpeechNetwork, ecode));
                } else if (ecode === 'audio-capture') {
                    addBotMessage(JB.txtMicNotFound);
                } else {
                    addBotMessage(jvFmt(JB.txtMicUnavailableCode, ecode));
                }
            };

            function jovionStartRecog() {
                try { recog.start(); recognizing = true; micBtn.classList.add('is-on'); jovionStartViz(null); }
                catch (e) { recognizing = false; }
            }
            // M6.28.2: pause/resume the browser recognizer around TTS.
            jovionOnSpeakStart = function () {
                if (recognizing) { try { intentionalStop = true; recog.stop(); } catch (e) {} }
                jovionStopViz();
            };
            jovionOnSpeakEnd = function () {
                if (voiceMode && !recognizing) {
                    try { jovionStartRecog(); } catch (e) {}
                }
            };
            function jovionGuardThenStart(cb) {
                if (!window.isSecureContext) {
                    addBotMessage(JB.txtNeedsHttps);
                    return;
                }
                var nav = window.navigator || {};
                function go() {
                    if (nav.mediaDevices && nav.mediaDevices.getUserMedia) {
                        nav.mediaDevices.getUserMedia({ audio: true }).then(function (stream) {
                            stream.getTracks().forEach(function (t) { t.stop(); });
                            cb();
                        }).catch(function (err) {
                            if (err && (err.name === 'NotAllowedError' || err.name === 'SecurityError')) { jovionMicBlockedMessage(); }
                            else { addBotMessage(JB.txtMicUnavailable); }
                        });
                    } else { cb(); }
                }
                if (nav.permissions && nav.permissions.query) {
                    nav.permissions.query({ name: 'microphone' }).then(function (status) {
                        if (status.state === 'denied') { jovionMicBlockedMessage(); return; }
                        go();
                    }).catch(go);
                } else { go(); }
            }

            // Press-and-hold to talk.
            var holdTimer = null, wasHold = false;
            micBtn.addEventListener('pointerdown', function (e) {
                e.preventDefault();
                wasHold = false;
                holdTimer = setTimeout(function () {
                    wasHold = true; holdMode = true;
                    jovionGuardThenStart(function () { jovionStartRecog(); });
                }, 180);
            });
            function jovionEndHold() {
                if (holdTimer) { clearTimeout(holdTimer); holdTimer = null; }
                if (holdMode) { holdMode = false; intentionalStop = true; try { recog.stop(); } catch (e) {} }
            }
            micBtn.addEventListener('pointerup', jovionEndHold);
            micBtn.addEventListener('pointerleave', jovionEndHold);
            micBtn.addEventListener('pointercancel', jovionEndHold);

            // Tap to toggle hands-free voice mode.
            micBtn.addEventListener('click', function () {
                if (wasHold) { wasHold = false; return; }
                if (voiceMode) {
                    voiceMode = false; micBtn.classList.remove('is-voice');
                    intentionalStop = true;
                    try { recog.stop(); } catch (e) {}
                    showToast(JB.txtVoiceOff);
                    return;
                }
                jovionGuardThenStart(function () {
                    voiceMode = true; micBtn.classList.add('is-voice'); jovionStartRecog();
                });
            });
        } else if (micBtn) {
            micBtn.style.display = 'none';
        }
        // M6.28.5: choose the spoken voice — an exact named voice from
        // the browser's list if one is configured and present, otherwise
        // an optional male/female heuristic, otherwise the default.
        function jovionPickSpeechVoice(name, genderPref) {
            if (!window.speechSynthesis) return null;
            var voices = window.speechSynthesis.getVoices() || [];
            if (!voices.length) return null;
            if (name) {
                for (var i = 0; i < voices.length; i++) { if (voices[i].name === name) return voices[i]; }
            }
            if (!genderPref || genderPref === 'default') return null;
            var lang = (document.documentElement.lang || 'en').toLowerCase().slice(0, 2);
            var female = ['female', 'woman', 'samantha', 'zira', 'victoria', 'karen', 'moira', 'tessa', 'fiona', 'susan', 'allison', 'ava', 'serena', 'catherine', 'amelie', 'amélie', 'anna', 'helena', 'paulina', 'sara', 'zuzana', 'milena', 'alice', 'ellen', 'laura', 'lucia', 'nora', 'sofia', 'marie', 'google us english', 'google uk english female'];
            var male = ['male', ' man', 'daniel', 'david', 'alex', 'fred', 'thomas', 'oliver', 'aaron', 'arthur', 'diego', 'jorge', 'juan', 'rishi', 'xander', 'luca', 'yuri', 'maged', 'tarik', 'google uk english male'];
            var hints = (genderPref === 'male') ? male : female;
            function matches(v) { var n = (v.name || '').toLowerCase(); for (var i = 0; i < hints.length; i++) { if (n.indexOf(hints[i]) !== -1) return true; } return false; }
            var sameLang = voices.filter(function (v) { return (v.lang || '').toLowerCase().slice(0, 2) === lang; });
            var pools = [sameLang, voices];
            for (var p = 0; p < pools.length; p++) { for (var i = 0; i < pools[p].length; i++) { if (matches(pools[p][i])) return pools[p][i]; } }
            return null;
        }
        var speakOn = false;
        if (spkBtn && window.speechSynthesis) {
            spkBtn.addEventListener('click', function () {
                speakOn = !speakOn;
                spkBtn.classList.toggle('is-on', speakOn);
                if (!speakOn) window.speechSynthesis.cancel();
            });
            window.__jovionSpeak = function (text) {
                if (speakOn && text) {
                    window.speechSynthesis.cancel();
                    // M6.28.2: mute the mic so we don't hear ourselves.
                    jovionSpeaking = true;
                    if (typeof jovionOnSpeakStart === 'function' && jovionOnSpeakStart) {
                        try { jovionOnSpeakStart(); } catch (e) {}
                    }
                    var utter = new SpeechSynthesisUtterance(text);
                    // M6.28.4: prefer the configured voice.
                    var chosenVoice = jovionPickSpeechVoice(VOICE_NAME, VOICE_GENDER);
                    if (chosenVoice) { utter.voice = chosenVoice; }
                    utter.rate = 0.95; // M6.19.18: moderate pace
                    utter.pitch = 1.0;
                    var finishSpeak = function () {
                        jovionSpeaking = false;
                        jovionSpeakingUntil = Date.now() + 400; // drop the TTS tail/echo
                        jovionVoiceIdle(); // M6.28.5: end the turn, resume mic
                    };
                    utter.onend = finishSpeak;
                    utter.onerror = finishSpeak;
                    window.speechSynthesis.speak(utter);
                } else {
                    // M6.28.5: not speaking this reply — release the mic now
                    // so hands-free voice mode can listen for the next turn.
                    jovionVoiceIdle();
                }
            };
        } else if (spkBtn) {
            spkBtn.style.display = 'none';
        }
    }

    // =================================================================
    // M6.29.22: Image attachments
    //
    // Why this exists: describing a page-builder canvas in words is
    // lossy. Handing JOVION the actual screenshot lets it read the
    // layout, spot the broken element, and then go operate on it with
    // the normal builder tools in the SAME turn — the image rides
    // inside the regular agent-loop message rather than going out to a
    // separate one-shot vision call (which would have no tools).
    //
    // Three ways in: the paperclip, Ctrl/Cmd+V of a clipboard
    // screenshot, and drag-and-drop onto the panel. All three land in
    // the same staging array.
    //
    // Everything is downscaled and re-encoded in the browser before it
    // ever hits the wire: a raw 4K PNG screenshot is ~8 MB, which is
    // both a slow upload and a large bill. ATTACH_MAX_EDGE (1568px) is
    // the point past which the major vision models stop gaining detail.
    // =================================================================
    var pendingAttachments = [];  // [{ id, mime, data, url, name }]
    var attachSeq = 0;
    const attachStripEl = document.getElementById('jovion-bubble-attachments');
    const attachBtn     = document.getElementById('jovion-bubble-attach');
    const fileInputEl   = document.getElementById('jovion-bubble-file');
    const ATTACH_OK_TYPES = ['image/png', 'image/jpeg'];

    /**
     * Send is enabled by text OR by a staged image — an attachment on
     * its own ("what's wrong with this?") is a legitimate message.
     */
    function updateSendState() {
        sendBtn.disabled = (inputEl.value.trim().length === 0) && pendingAttachments.length === 0;
    }

    function bytesFromBase64Length(b64) {
        // Rough decoded size — good enough for a UI-side guard rail.
        return Math.floor((b64.length * 3) / 4);
    }

    /**
     * Load, downscale and re-encode one File into a base64 payload.
     * Resolves { mime, data } where data has NO `data:` prefix — that's
     * the shape every provider translator downstream expects.
     */
    function prepareImage(file) {
        return new Promise(function (resolve, reject) {
            if (ATTACH_OK_TYPES.indexOf(file.type) === -1) {
                reject(new Error(JB.txtOnlyJpgAnd));
                return;
            }
            if (file.size > MAX_ATTACH_BYTES) {
                reject(new Error(JB.txtThatImageIs));
                return;
            }
            var objUrl = URL.createObjectURL(file);
            var img = new Image();
            img.onload = function () {
                try {
                    var w = img.naturalWidth || img.width;
                    var h = img.naturalHeight || img.height;
                    if (!w || !h) { throw new Error('bad-image'); }

                    var scale = Math.min(1, ATTACH_MAX_EDGE / Math.max(w, h));
                    var cw = Math.max(1, Math.round(w * scale));
                    var ch = Math.max(1, Math.round(h * scale));

                    var canvas = document.createElement('canvas');
                    canvas.width = cw;
                    canvas.height = ch;
                    var ctx = canvas.getContext('2d');
                    // Flatten onto white. Screenshots rarely carry
                    // alpha, and a transparent ground turns BLACK in
                    // JPEG — which would hand the model a corrupted
                    // view of a light-themed builder canvas.
                    ctx.fillStyle = '#ffffff';
                    ctx.fillRect(0, 0, cw, ch);
                    ctx.drawImage(img, 0, 0, cw, ch);

                    // PNG keeps UI text crisp, so prefer it for PNG
                    // sources — but fall back to JPEG when the PNG
                    // encode comes out heavy (photo-like screenshots).
                    var out = '';
                    var outMime = 'image/jpeg';
                    if (file.type === 'image/png') {
                        var asPng = canvas.toDataURL('image/png');
                        if (bytesFromBase64Length(asPng) <= 1.8 * 1024 * 1024) {
                            out = asPng;
                            outMime = 'image/png';
                        }
                    }
                    if (out === '') {
                        out = canvas.toDataURL('image/jpeg', 0.9);
                        outMime = 'image/jpeg';
                    }

                    var comma = out.indexOf(',');
                    var b64 = (comma === -1) ? '' : out.slice(comma + 1);
                    if (!b64) { throw new Error('encode-failed'); }
                    resolve({ mime: outMime, data: b64, url: out, name: file.name || 'screenshot' });
                } catch (e) {
                    reject(new Error(JB.txtImageUnreadable));
                } finally {
                    URL.revokeObjectURL(objUrl);
                }
            };
            img.onerror = function () {
                URL.revokeObjectURL(objUrl);
                reject(new Error(JB.txtImageUnreadable));
            };
            img.src = objUrl;
        });
    }

    function renderAttachStrip() {
        if (!attachStripEl) return;
        attachStripEl.innerHTML = '';
        if (pendingAttachments.length === 0) {
            attachStripEl.hidden = true;
            if (attachBtn) attachBtn.classList.remove('is-loaded');
            updateSendState();
            return;
        }
        attachStripEl.hidden = false;
        if (attachBtn) attachBtn.classList.add('is-loaded');
        pendingAttachments.forEach(function (att) {
            var item = document.createElement('div');
            item.className = 'jv-attach-item';
            var thumb = document.createElement('img');
            thumb.src = att.url;
            thumb.alt = att.name || 'attachment';
            var x = document.createElement('button');
            x.type = 'button';
            x.className = 'jv-attach-x';
            x.textContent = '×';
            x.setAttribute('aria-label', JB.txtRemoveAttachment);
            x.addEventListener('click', function () {
                pendingAttachments = pendingAttachments.filter(function (a) { return a.id !== att.id; });
                renderAttachStrip();
            });
            item.appendChild(thumb);
            item.appendChild(x);
            attachStripEl.appendChild(item);
        });
        updateSendState();
    }

    /**
     * Common intake for the paperclip, paste and drop paths.
     */
    function acceptFiles(files) {
        if (!VISION_ENABLED || !files || !files.length) return;
        var list = Array.prototype.slice.call(files).filter(function (f) {
            return f && f.type && f.type.indexOf('image/') === 0;
        });
        if (!list.length) return;

        var room = MAX_ATTACH - pendingAttachments.length;
        if (room <= 0) {
            showToast(JB.txtAttachMaxCount);
            return;
        }
        if (list.length > room) {
            list = list.slice(0, room);
            showToast(JB.txtOnlyTheFirst);
        }

        list.forEach(function (file) {
            prepareImage(file).then(function (res) {
                if (pendingAttachments.length >= MAX_ATTACH) return;
                pendingAttachments.push({
                    id:   ++attachSeq,
                    mime: res.mime,
                    data: res.data,
                    url:  res.url,
                    name: res.name
                });
                renderAttachStrip();
            }).catch(function (err) {
                showToast((err && err.message) ? err.message : JB.txtImageNotAttached, 3400);
            });
        });
    }

    if (VISION_ENABLED && attachBtn && fileInputEl) {
        attachBtn.addEventListener('click', function () { fileInputEl.click(); });
        fileInputEl.addEventListener('change', function () {
            acceptFiles(fileInputEl.files);
            fileInputEl.value = ''; // allow re-picking the same file
        });

        // Paste — the fastest path for "grab a screenshot, ask about it".
        inputEl.addEventListener('paste', function (e) {
            var cd = e.clipboardData || window.clipboardData;
            if (!cd || !cd.items) return;
            var grabbed = [];
            for (var i = 0; i < cd.items.length; i++) {
                var it = cd.items[i];
                if (it.kind === 'file' && it.type && it.type.indexOf('image/') === 0) {
                    var f = it.getAsFile();
                    if (f) grabbed.push(f);
                }
            }
            if (grabbed.length) {
                e.preventDefault(); // don't also paste a filename
                acceptFiles(grabbed);
            }
        });

        // Drag and drop anywhere on the panel.
        var dragDepth = 0;
        windowEl.addEventListener('dragenter', function (e) {
            if (!e.dataTransfer || Array.prototype.indexOf.call(e.dataTransfer.types || [], 'Files') === -1) return;
            e.preventDefault();
            dragDepth++;
            windowEl.classList.add('is-dropping');
        });
        windowEl.addEventListener('dragover', function (e) {
            if (!e.dataTransfer || Array.prototype.indexOf.call(e.dataTransfer.types || [], 'Files') === -1) return;
            e.preventDefault();
            e.dataTransfer.dropEffect = 'copy';
        });
        windowEl.addEventListener('dragleave', function () {
            dragDepth = Math.max(0, dragDepth - 1);
            if (dragDepth === 0) windowEl.classList.remove('is-dropping');
        });
        windowEl.addEventListener('drop', function (e) {
            if (!e.dataTransfer || !e.dataTransfer.files || !e.dataTransfer.files.length) return;
            e.preventDefault();
            dragDepth = 0;
            windowEl.classList.remove('is-dropping');
            acceptFiles(e.dataTransfer.files);
        });
    }

    /**
     * Open an attachment full-size in its own tab. Data URIs are
     * blocked for top-level navigation in modern browsers, so we go
     * via a blob URL.
     *
     * Every URL handed out is tracked: a blob URL keeps its bytes
     * alive in the browser until it's revoked, so "delete the chat"
     * has to be able to revoke them (see purgeAttachmentData).
     */
    var openedBlobUrls = [];
    function openImageFull(mime, b64) {
        try {
            var bin = atob(b64);
            var buf = new Uint8Array(bin.length);
            for (var i = 0; i < bin.length; i++) { buf[i] = bin.charCodeAt(i); }
            var url = URL.createObjectURL(new Blob([buf], { type: mime }));
            openedBlobUrls.push(url);
            window.open(url, '_blank', 'noopener');
            setTimeout(function () {
                try { URL.revokeObjectURL(url); } catch (e) {}
                openedBlobUrls = openedBlobUrls.filter(function (u) { return u !== url; });
            }, 60000);
        } catch (e) { /* non-fatal — the thumbnail is still visible */ }
    }

    /**
     * M6.29.22: wipe every trace of attached images from the browser.
     *
     * Called whenever the admin clears the conversation (New chat or
     * Delete). Attached images are never written to the database or to
     * disk — the /chats sanitizer keeps only role and content, and the
     * client strips them before persisting — so the browser is the ONLY
     * place they exist, and this is what makes "delete the chat" also
     * mean "delete the screenshots".
     *
     * Four places they can be hiding:
     *   1. the staging strip (attached but not yet sent)
     *   2. the in-memory history array (sent, still in context)
     *   3. <img src="data:..."> nodes in the transcript
     *   4. blob URLs handed out by "open full size"
     */
    function purgeAttachmentData() {
        pendingAttachments = [];
        if (attachStripEl) {
            attachStripEl.innerHTML = '';
            attachStripEl.hidden = true;
        }
        if (attachBtn) { attachBtn.classList.remove('is-loaded'); }

        for (var i = 0; i < history.length; i++) {
            if (history[i] && history[i].images) { delete history[i].images; }
        }

        // Drop the data URIs before the nodes themselves go, so nothing
        // survives via a lingering reference to a detached element.
        var imgs = messagesEl.querySelectorAll('.jv-msg-images img');
        for (var j = 0; j < imgs.length; j++) {
            imgs[j].removeAttribute('src');
        }

        openedBlobUrls.forEach(function (u) {
            try { URL.revokeObjectURL(u); } catch (e) {}
        });
        openedBlobUrls = [];
    }

    /**
     * The wire copy of the history.
     *
     * Images are kept in the in-memory history so the conversation
     * stays coherent, but only the most recent ATTACH_HISTORY_TURNS
     * user turns actually ship theirs. Without this, a long session
     * with several screenshots re-uploads every one of them on every
     * single turn — the cost curve gets ugly fast and older shots are
     * almost never what the follow-up question is about.
     */
    function historyForWire() {
        var kept = 0;
        var out = new Array(history.length);
        for (var i = history.length - 1; i >= 0; i--) {
            var m = history[i];
            if (m && m.role === 'user' && m.images && m.images.length) {
                if (kept < ATTACH_HISTORY_TURNS) {
                    kept++;
                    out[i] = m;
                    continue;
                }
                out[i] = { role: 'user', content: m.content };
                continue;
            }
            out[i] = m;
        }
        return out;
    }

    function sendMessage() {
        const text = inputEl.value.trim();
        const outgoing = pendingAttachments.slice(0);
        if (!text && outgoing.length === 0) return;

        const wireImages = outgoing.map(function (a) { return { mime: a.mime, data: a.data }; });

        addUserMessage(text, wireImages);
        const userTurn = { role: 'user', content: text };
        if (wireImages.length) { userTurn.images = wireImages; }
        history.push(userTurn);

        // Clear the staging area immediately — the thumbnails now live
        // in the transcript, and a failed send shouldn't silently
        // re-attach them to the next thing typed.
        pendingAttachments = [];
        renderAttachStrip();

        inputEl.value = '';
        inputEl.style.height = 'auto';
        sendBtn.disabled = true;

        const typingEl = addTypingIndicator();
        let streamed = false; // did any SSE event arrive?

        function finish() {
            // M6.29.22: was an unconditional re-enable; now the shared
            // helper decides, so Send stays disabled after a reply
            // until there's actually something to send.
            updateSendState();
            inputEl.focus();
        }
        function fail(errMsg) {
            if (typingEl && typingEl.parentNode) typingEl.remove();
            addErrorMessage(errMsg);
            history.pop();
            if (window.__jovionVoiceIdle) { try { window.__jovionVoiceIdle(); } catch (e) {} } // M6.28.5
            finish();
        }

        // --- one-shot fallback (the original, proven path) ----------
        function blocking() {
            fetch(REST_URL, {
                method: 'POST',
                headers: { 'Content-Type': 'application/json', 'X-WP-Nonce': NONCE },
                body: JSON.stringify({ messages: historyForWire() }),
            })
            .then(r => r.json().then(data => ({ ok: r.ok, status: r.status, data })))
            .then(result => {
                if (typingEl && typingEl.parentNode) typingEl.remove();
                if (!result.ok || result.data.error) {
                    addErrorMessage((result.data && result.data.error) || jvFmt(JB.txtRequestFailed, result.status));
                    history.pop();
                    finish();
                    return;
                }
                const reply = result.data.reply || '';
                const toolCalls = Array.isArray(result.data.tool_calls) ? result.data.tool_calls : [];
                if (toolCalls.length > 0) addToolCallSummary(toolCalls);
                addBotMessage(reply);
                history.push({ role: 'assistant', content: reply });
                if (window.__jovionSpeak) window.__jovionSpeak(reply);
                persistConversation();
                finish();
            })
            .catch(err => {
                console.error('JOVION network error:', err);
                fail(JB.txtServerUnreachable);
            });
        }

        // --- streaming path -----------------------------------------
        if (!window.fetch || !window.ReadableStream || !window.TextDecoder) {
            blocking();
            return;
        }

        let bodyEl = null;     // .jv-body of the live bubble
        let streamText = '';   // visible text for the current round
        let gotDone = false;

        function ensureBubble() {
            if (bodyEl) return;
            if (typingEl && typingEl.parentNode) typingEl.remove();
            const wrap = document.createElement('div');
            wrap.className = 'jovion-msg bot';
            wrap.innerHTML = '<div class="jv-stamp">JOVION · ' + nowStamp() + '</div><div class="jv-body"></div>';
            messagesEl.appendChild(wrap);
            bodyEl = wrap.querySelector('.jv-body');
            messagesEl.scrollTop = messagesEl.scrollHeight;
        }

        function onEvent(ev) {
            streamed = true;
            if (ev.type === 'tool') {
                // A tool is running. Any text so far was preamble —
                // clear it and show a status note until the answer streams.
                streamText = '';
                ensureBubble();
                bodyEl.textContent = '⚙ ' + jvFmt(JB.txtRunningTool, ev.name || JB.txtTool);
                messagesEl.scrollTop = messagesEl.scrollHeight;
            } else if (ev.type === 'token') {
                ensureBubble();
                streamText += (ev.text || '');
                bodyEl.classList.add('jv-streaming'); // keeps its line breaks
                bodyEl.textContent = streamText; // plain + fast while streaming
                messagesEl.scrollTop = messagesEl.scrollHeight;
            } else if (ev.type === 'done') {
                gotDone = true;
                if (typingEl && typingEl.parentNode) typingEl.remove();
                const reply = ev.reply || streamText || '';
                const toolCalls = Array.isArray(ev.tool_calls) ? ev.tool_calls : [];
                if (!bodyEl) {
                    if (toolCalls.length > 0) addToolCallSummary(toolCalls);
                    addBotMessage(reply);
                } else {
                    bodyEl.classList.remove('jv-streaming');
                    bodyEl.innerHTML = renderMarkdownLite(reply); // clean final
                    if (toolCalls.length > 0) addToolCallSummary(toolCalls);
                }
                history.push({ role: 'assistant', content: reply });
                if (window.__jovionSpeak) window.__jovionSpeak(reply);
                persistConversation();
                messagesEl.scrollTop = messagesEl.scrollHeight;
                finish();
            } else if (ev.type === 'error') {
                if (bodyEl && bodyEl.parentNode) {
                    // remove the half-built bubble row
                    const row = bodyEl.closest ? bodyEl.closest('.jovion-msg') : bodyEl.parentNode;
                    if (row && row.parentNode) row.parentNode.removeChild(row);
                    bodyEl = null;
                }
                fail(ev.error || JB.txtSomethingWentWrong);
            }
        }

        fetch(STREAM_URL, {
            method: 'POST',
            headers: { 'Content-Type': 'application/json', 'X-WP-Nonce': NONCE },
            body: JSON.stringify({ messages: historyForWire() }),
        })
        .then(function (res) {
            const ct = res.headers.get('Content-Type') || '';
            if (!res.ok || ct.indexOf('text/event-stream') === -1 || !res.body) {
                // Pre-stream JSON error → surface it; anything else → fall back.
                if (ct.indexOf('application/json') !== -1) {
                    return res.json().then(function (data) {
                        if (typingEl && typingEl.parentNode) typingEl.remove();
                        addErrorMessage((data && data.error) || jvFmt(JB.txtRequestFailed, res.status));
                        history.pop();
                        finish();
                    });
                }
                throw new Error('not-a-stream');
            }
            const reader = res.body.getReader();
            const decoder = new TextDecoder();
            let buf = '';
            function pump() {
                return reader.read().then(function (chunk) {
                    if (chunk.done) {
                        if (!gotDone) {
                            // stream ended early — keep whatever streamed
                            if (streamText && bodyEl) {
                                bodyEl.classList.remove('jv-streaming');
                                bodyEl.innerHTML = renderMarkdownLite(streamText);
                                history.push({ role: 'assistant', content: streamText });
                                persistConversation();
                            } else if (!streamed) {
                                // nothing at all arrived — fall back
                                blocking();
                                return;
                            }
                            finish();
                        }
                        return;
                    }
                    buf += decoder.decode(chunk.value, { stream: true });
                    let idx;
                    while ((idx = buf.indexOf('\n\n')) !== -1) {
                        const frame = buf.slice(0, idx);
                        buf = buf.slice(idx + 2);
                        const lines = frame.split('\n');
                        for (let i = 0; i < lines.length; i++) {
                            const line = lines[i];
                            if (line.indexOf('data:') === 0) {
                                const payload = line.slice(5).trim();
                                if (!payload) continue;
                                let ev;
                                try { ev = JSON.parse(payload); } catch (e) { continue; }
                                onEvent(ev);
                            }
                        }
                    }
                    return pump();
                });
            }
            return pump();
        })
        .catch(function (err) {
            if (!streamed) {
                console.warn('JOVION streaming unavailable, using one-shot:', err);
                blocking();
            } else {
                console.error('JOVION stream error:', err);
                fail(JB.txtTheConnectionDropped);
            }
        });
    }

    // === Message rendering ===
    function nowStamp() {
        const d = new Date();
        return String(d.getHours()).padStart(2,'0') + ':' + String(d.getMinutes()).padStart(2,'0');
    }

    function addUserMessage(text, images) {
        const wrap = document.createElement('div');
        wrap.className = 'jovion-msg user';
        wrap.innerHTML =
            '<div class="jv-stamp">' + jvEsc(JB.txtYou) + ' · ' + nowStamp() + '</div>' +
            '<div class="jv-body"></div>';
        const body = wrap.querySelector('.jv-body');
        body.textContent = text || '';
        // M6.29.22: attachments render under the text, in the admin's
        // own bubble, so the transcript shows exactly what JOVION saw.
        if (images && images.length) {
            const strip = document.createElement('div');
            strip.className = 'jv-msg-images';
            images.forEach(function (im) {
                if (!im || !im.data) return;
                const thumb = document.createElement('img');
                thumb.src = 'data:' + (im.mime || 'image/png') + ';base64,' + im.data;
                thumb.alt = JB.txtAttachedScreenshot;
                thumb.title = JB.txtOpenFullSize;
                thumb.addEventListener('click', function () {
                    openImageFull(im.mime || 'image/png', im.data);
                });
                strip.appendChild(thumb);
            });
            if (strip.childNodes.length) { body.appendChild(strip); }
        }
        messagesEl.appendChild(wrap);
        messagesEl.scrollTop = messagesEl.scrollHeight;
    }
    function addBotMessage(text) {
        const wrap = document.createElement('div');
        wrap.className = 'jovion-msg bot';
        wrap.innerHTML =
            '<div class="jv-stamp">JOVION · ' + nowStamp() + '</div>' +
            '<div class="jv-body">' + renderMarkdownLite(text) + '</div>';
        messagesEl.appendChild(wrap);
        messagesEl.scrollTop = messagesEl.scrollHeight;
    }
    // M6.19.28: brief, auto-dismissing status toast (e.g. voice
    // mode turned off). Does NOT enter the chat log. Re-callable;
    // each call resets the dismiss timer.
    var jovionToastTimer = null;
    function showToast(msg, ms) {
        var el = document.getElementById('jovion-bubble-toast');
        if (!el) return;
        el.textContent = msg;
        el.hidden = false;
        // force reflow so the transition runs even on rapid re-calls
        void el.offsetWidth;
        el.classList.add('is-visible');
        if (jovionToastTimer) clearTimeout(jovionToastTimer);
        jovionToastTimer = setTimeout(function () {
            el.classList.remove('is-visible');
            setTimeout(function () { el.hidden = true; }, 220);
        }, ms || 2600);
    }
    function addToolCallSummary(toolCalls) {
        // Each call renders as a chip: "tool-name ✓" (success) or
        // "tool-name ✗" (failure). Failed calls expand below the
        // chip row showing the actual error code + message — that's
        // the diagnostic that beats Gemini's paraphrasing.
        if (!toolCalls || toolCalls.length === 0) return;
        const wrap = document.createElement('div');
        wrap.className = 'jovion-tool-summary';

        const label = document.createElement('span');
        label.className = 'jts-label';
        label.textContent = JB.txtUsed;
        wrap.appendChild(label);

        const chips = document.createElement('span');
        chips.className = 'jts-chips';
        wrap.appendChild(chips);

        const errs = [];
        toolCalls.forEach(tc => {
            const name = (tc && tc.name) ? String(tc.name).replace(/^jovion_assistant__/, '').replace(/_/g, '-') : '';
            if (!name) return;
            const chip = document.createElement('span');
            chip.className = 'jts-chip';
            // success undefined => assume success (legacy entries)
            const ok = !(tc && tc.success === false);
            chip.classList.add(ok ? 'is-ok' : 'is-err');
            chip.textContent = name + (ok ? ' ✓' : ' ✗');
            chips.appendChild(chip);
            if (!ok) {
                errs.push({
                    name: name,
                    code: (tc && tc.error_code) ? String(tc.error_code) : '',
                    msg:  (tc && tc.error)      ? String(tc.error)      : JB.txtToolNoError,
                });
            }
        });

        messagesEl.appendChild(wrap);
        // For each error, render a separate inline row so it's
        // clearly associated with the failure (and the admin can
        // copy/paste the text for support).
        errs.forEach(e => {
            const row = document.createElement('div');
            row.className = 'jovion-tool-error';
            const codeStr = e.code ? ' [' + e.code + ']' : '';
            row.textContent = '✗ ' + e.name + codeStr + ': ' + e.msg;
            messagesEl.appendChild(row);
        });
        messagesEl.scrollTop = messagesEl.scrollHeight;
    }
    function addErrorMessage(text) {
        const wrap = document.createElement('div');
        wrap.className = 'jovion-msg error';
        wrap.innerHTML =
            '<div class="jv-stamp">' + jvEsc(JB.txtError) + ' · ' + nowStamp() + '</div>' +
            '<div class="jv-body"></div>';
        wrap.querySelector('.jv-body').textContent = '⚠️ ' + text;
        messagesEl.appendChild(wrap);
        messagesEl.scrollTop = messagesEl.scrollHeight;
    }
    function addTypingIndicator() {
        const wrap = document.createElement('div');
        wrap.className = 'jovion-msg bot typing';
        wrap.innerHTML =
            '<div class="jv-stamp">JOVION · ' + jvEsc(JB.txtNow) + '</div>' +
            '<div class="jv-body"><span class="jv-typing"><span></span><span></span><span></span></span></div>';
        messagesEl.appendChild(wrap);
        messagesEl.scrollTop = messagesEl.scrollHeight;
        return wrap;
    }

    // Markdown rendering for replies (escape-first). Everything the model
    // sends is HTML-escaped before any tag is produced, so the only markup
    // in the result is markup built here. The only attributes set are
    // href (http/https only, already escaped) and an <ol> start number
    // (digits only).
    //
    // Blocks: fenced code, # / ## / ### headings, * - + bullet lists and
    // 1. / 1) numbered lists (nested by indentation), horizontal rules,
    // and paragraphs, where a blank line starts a new paragraph and a
    // single newline is a line break. Tables and blockquotes stay as text.
    //
    // Fenced code is lifted out first and inline code is lifted out of
    // each block before the inline passes run, so neither is touched by
    // them. A NUL-delimited token marks the spot; NULs are stripped from
    // the input so a reply can't forge one.
    function renderMarkdownLite(text) {
        const codeBlocks = [];
        let s = String(text || '')
            .replace(/\u0000/g, '')
            .replace(/\r\n?/g, '\n')
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;');

        // Fenced code blocks. A language tag on the opening fence is dropped.
        s = s.replace(/```[\w+#.-]*[ \t]*\n?([\s\S]*?)```/g, function (_, code) {
            codeBlocks.push('<pre><code>' + code.replace(/\n$/, '') + '</code></pre>');
            return '\n\u0000B' + (codeBlocks.length - 1) + '\u0000\n';
        });

        const out = [];
        let para = [];     // lines of the paragraph being collected
        const lists = [];  // open lists, outermost first: { tag, indent }
        let blank = false; // a blank line since the last list item

        function flushPara() {
            if (para.length) out.push('<p>' + para.map(renderInline).join('<br>') + '</p>');
            para = [];
        }
        function closeList() {
            out.push('</li></' + lists.pop().tag + '>');
        }
        function closeLists() {
            while (lists.length) closeList();
        }

        s.split('\n').forEach(function (raw) {
            const line = raw.replace(/\t/g, '    ');
            const trimmed = line.trim();
            const indent = line.length - line.replace(/^ +/, '').length;
            let m;

            if (trimmed === '') {
                flushPara();
                if (lists.length) blank = true;
                return;
            }
            if ((m = trimmed.match(/^\u0000B(\d+)\u0000$/))) {
                flushPara(); closeLists(); blank = false;
                out.push(codeBlocks[+m[1]]);
                return;
            }
            if ((m = line.match(/^ {0,3}(#{1,6})[ \t]+(.*?)(?:[ \t]+#+)?[ \t]*$/))) {
                flushPara(); closeLists(); blank = false;
                // In a chat bubble # is a section title, not a page title:
                // # → h3, ## → h4, ### and deeper → h5.
                const level = Math.min(m[1].length + 2, 5);
                out.push('<h' + level + '>' + renderInline(m[2]) + '</h' + level + '>');
                return;
            }
            if (/^ {0,3}([-*_])( *\1){2,} *$/.test(line)) {
                flushPara(); closeLists(); blank = false;
                out.push('<hr>');
                return;
            }
            if ((m = line.match(/^( *)([*+-]|(\d{1,9})[.)])[ \t]+(.*)$/))) {
                flushPara(); blank = false;
                const tag = m[3] !== undefined ? 'ol' : 'ul';
                while (lists.length && lists[lists.length - 1].indent > indent) closeList();
                let top = lists[lists.length - 1];
                if (top && top.indent === indent && top.tag !== tag) {
                    closeList();
                    top = lists[lists.length - 1];
                }
                if (!top || indent > top.indent) {
                    const start = (tag === 'ol' && parseInt(m[3], 10) !== 1)
                        ? ' start="' + parseInt(m[3], 10) + '"' : '';
                    out.push('<' + tag + start + '>');
                    lists.push({ tag: tag, indent: indent });
                } else {
                    out.push('</li>');
                }
                out.push('<li>' + renderInline(m[4]));
                return;
            }
            if (lists.length && (indent > 0 || !blank) && para.length === 0) {
                // Continuation of the open list item: indented, or a line
                // straight after the item with no blank line between.
                out.push('<br>' + renderInline(trimmed));
                blank = false;
                return;
            }
            closeLists(); blank = false;
            para.push(trimmed);
        });
        flushPara();
        closeLists();
        return out.join('');
    }

    // Inline Markdown for one block of already-escaped text.
    //
    // Replacement order matters:
    //   1. Inline code is lifted out first so nothing below touches it
    //   2. Markdown links — done BEFORE emphasis so labels can be
    //      decorated, and so emphasis surrounding a link gets applied
    //      to the rendered <a> tag rather than the bracket syntax
    //   3. Bold (** **, __ __), with *** *** as bold italic
    //   4. Italic (*, _) — single delimiters, careful to not eat
    //      surviving fragments of the bold passes
    //   5. Bare URL auto-link
    //   6. Inline code goes back in
    function renderInline(s) {
        const codes = [];
        s = s.replace(/`([^`\n]+)`/g, function (_, code) {
            codes.push('<code>' + code + '</code>');
            return '\u0000C' + (codes.length - 1) + '\u0000';
        });

        // Markdown links: [label](url) → <a>label</a>. data-md marks
        // them so the bare-URL pass doesn't double-process.
        s = s.replace(/\[([^\]]+)\]\((https?:\/\/[^\s)\u0000]+)\)/g,
            '<a data-md href="$2" target="_blank" rel="noopener">$1</a>');

        // Bold: **text** OR __text__. Both render as <strong>.
        s = s.replace(/\*\*\*([^\*\n]+?)\*\*\*/g, '<strong><em>$1</em></strong>');
        s = s.replace(/\*\*([^\*\n]+?)\*\*/g, '<strong>$1</strong>');
        s = s.replace(/__([^_\n]+?)__/g,     '<strong>$1</strong>');

        // Italic: *text* OR _text_. Use lookbehind/lookahead to avoid
        // matching inside identifiers or word-internal underscores
        // (e.g. "snake_case_var" stays as-is).
        s = s.replace(/(^|[\s(>])\*([^\*\s][^\*\n]*?)\*(?=[\s.,;:!?)<]|$)/g, '$1<em>$2</em>');
        s = s.replace(/(^|[\s(>])_([^_\s][^_\n]*?)_(?=[\s.,;:!?)<]|$)/g,   '$1<em>$2</em>');

        // Auto-linkify bare URLs (http/https) that aren't already
        // inside an anchor tag from the Markdown pass.
        s = s.split(/(<a [^>]*>[\s\S]*?<\/a>)/g).map((chunk, i) => {
            if (i % 2 === 1) return chunk; // existing <a> region
            return chunk.replace(
                /(^|[\s(])(https?:\/\/[^\s<)\u0000]+)/g,
                function(_, lead, url) {
                    // Strip trailing punctuation that's clearly
                    // sentence punctuation, not part of the URL.
                    const m = url.match(/^(.+?)([.,;:!?)]+)$/);
                    const cleanUrl = m ? m[1] : url;
                    const trail   = m ? m[2] : '';
                    return lead + '<a href="' + cleanUrl + '" target="_blank" rel="noopener">' + cleanUrl + '</a>' + trail;
                }
            );
        }).join('');

        // Strip the temporary marker we added on Markdown links.
        s = s.replace(/ data-md/g, '');
        return s.replace(/\u0000C(\d+)\u0000/g, function (_, i) { return codes[+i]; });
    }

    // === Touch / front-end hardening (M6.29.29) ===
    // Two problems this solves, both front-end only:
    //
    //  1. A CSS transform on ANY ancestor re-bases position:fixed onto
    //     that ancestor rather than the viewport. The panel renders in
    //     wp_footer, so a theme with an animated wrapper can capture it,
    //     and the panel then drifts with the page instead of staying put.
    //     Re-parenting to <body> puts it back on the viewport. Harmless
    //     in wp-admin, where it is already a direct child of body.
    //
    //  2. A phone must not inherit a desktop session's size or float
    //     position out of localStorage. The CSS above overrides the
    //     inline styles; this stops the script writing more of them, so
    //     nothing bogus gets persisted from a touch session either.
    (function () {
        if (windowEl.parentNode !== document.body) {
            document.body.appendChild(windowEl);
        }
        if (toggleBtn && toggleBtn.parentNode !== document.body) {
            document.body.appendChild(toggleBtn);
        }
    })();

    // === Providers (M6.29.29) ===
    // Connect runs a live API round trip server-side, so the button
    // goes into a waiting state rather than flipping optimistically —
    // a provider that fails its test must not read as connected.
    (function () {
        const list = document.getElementById('jovion-cc-providers');
        if (!list) return;

        function setRow(row, connected) {
            const btn = row.querySelector('.jv-prov-btn');
            row.classList.toggle('is-connected', connected);
            btn.textContent = connected ? btn.dataset.disconnect : btn.dataset.connect;
        }

        list.addEventListener('click', function (e) {
            const btn = e.target.closest('.jv-prov-btn');
            if (!btn) return;
            const row = btn.closest('li[data-provider]');
            if (!row) return;

            const id = row.dataset.provider;
            const connected = row.classList.contains('is-connected');

            // Connecting runs a live test, which needs a key. With a key
            // stored we just connect; without one the request could only
            // fail, so send them to Setup where the key is entered.
            if (!connected && row.dataset.hasKey !== '1') {
                showToast(JB.txtNoApiKey, 3200);
                setTimeout(function () { window.location.href = SETUP_URL; }, 900);
                return;
            }

            const label = btn.textContent;
            btn.disabled = true;
            btn.textContent = connected
                ? JB.txtWait
                : JB.txtTesting;

            fetch(connected ? DISCONNECT_URL : CONNECT_URL, {
                method: 'POST',
                headers: { 'Content-Type': 'application/json', 'X-WP-Nonce': NONCE },
                body: JSON.stringify({ provider: id })
            })
                .then(function (r) { return r.json(); })
                .then(function (j) {
                    btn.disabled = false;
                    if (j && j.success) {
                        setRow(row, !!j.connected);
                        showToast(j.connected
                            ? JB.txtConnected
                            : JB.txtDisconnectedTheSaved);
                    } else {
                        btn.textContent = label;
                        showToast((j && j.error) ? j.error : JB.txtThatDidNot, 4000);
                    }
                })
                .catch(function () {
                    btn.disabled = false;
                    btn.textContent = label;
                    showToast(JB.txtNetworkErrorTry, 4000);
                });
        });
    })();

    // === WordPress vitals refresh (M6.29.33) ===
    // The panel's numbers are cached for five minutes and WordPress
    // caches its update checks for longer, so updating a theme from
    // wp-admin left this column stale with nothing to do about it.
    (function () {
        const btn = document.getElementById('jovion-cc-refresh');
        const wp  = document.getElementById('jovion-cc-wp');
        if (!btn || !wp) return;

        const cell = (k) => wp.querySelector('[data-cc="' + k + '"]');
        const setCell = (k, text, cls) => {
            const el = cell(k);
            if (!el) return;
            el.textContent = text;
            if (cls !== undefined) { el.className = cls; }
        };

        btn.addEventListener('click', function () {
            if (btn.disabled) return;
            btn.disabled = true;
            btn.classList.add('is-busy');

            fetch(CC_REFRESH_URL, {
                method: 'POST',
                headers: { 'Content-Type': 'application/json', 'X-WP-Nonce': NONCE }
            })
                .then(function (r) { return r.json(); })
                .then(function (j) {
                    if (!j || !j.success) {
                        showToast((j && j.error) ? j.error : JB.txtCouldNotRefresh, 4000);
                        return;
                    }
                    setCell('core',    j.wp.core,         j.wp.core_warn ? 'warn' : '');
                    setCell('plugins', j.wp.plugins);
                    setCell('theme',   j.wp.theme,        j.wp.theme_ok ? 'ok' : 'warn');
                    setCell('health',  j.wp.health_label, j.wp.health >= 80 ? 'ok' : 'warn');

                    // Ability counts can move too — a plugin update can
                    // register or retire abilities.
                    const mods = document.querySelector('.jv-mods');
                    if (mods && j.modules) {
                        mods.querySelectorAll('li').forEach(function (li) {
                            const name = (li.querySelector('span') || {}).textContent;
                            const b = li.querySelector('b');
                            if (name && b && Object.prototype.hasOwnProperty.call(j.modules, name)) {
                                b.textContent = j.modules[name];
                            }
                        });
                    }
                    document.querySelectorAll('.jv-chip[data-jv-abilities] .jv-chip-n').forEach(function (n) {
                        n.textContent = String(j.abilities);
                    });
                    showToast(JB.txtRefreshed);
                })
                .catch(function () {
                    showToast(JB.txtNetworkErrorTry, 4000);
                })
                .finally(function () {
                    btn.disabled = false;
                    btn.classList.remove('is-busy');
                });
        });
    })();

    // === Resize ===
    // Panel is anchored to bottom-right (or bottom-left). We adjust w/h
    // based on which edge/corner is dragged. For bottom-left position,
    // east/west math is mirrored.
    // Size floors live in JV_MIN_W / JV_MIN_H above; applySize() is the
    // single place that clamps, and every resize path goes through it.
    let drag = null;
    windowEl.querySelectorAll('.jv-resize').forEach(function(h) {
        h.addEventListener('mousedown', function(e) {
            e.preventDefault();
            const r = windowEl.getBoundingClientRect();
            drag = {
                dir: h.dataset.jvDir,
                startX: e.clientX,
                startY: e.clientY,
                startW: r.width,
                startH: r.height,
                startLeft: r.left,
                startTop: r.top,
            };
            document.body.classList.add('jv-resizing');
            document.body.style.cursor = getComputedStyle(h).cursor;
        });
    });
    window.addEventListener('mousemove', function(e) {
        if (!drag) return;
        const dx = e.clientX - drag.startX;
        const dy = e.clientY - drag.startY;
        let w = drag.startW, hgt = drag.startH;
        if (POSITION === 'bottom-center' && !floating) {
            // Center-anchored: dragging east grows BOTH sides
            // simultaneously (panel stays centered as it widens).
            // Same for west — pulling in shrinks both sides.
            if (drag.dir.indexOf('e') !== -1) w += dx * 2;
            if (drag.dir.indexOf('w') !== -1) w -= dx * 2;
        } else {
            // Corner-anchored or floating. Width change matches the
            // dragged edge's offset.
            if (drag.dir.indexOf('e') !== -1) w += dx;
            if (drag.dir.indexOf('w') !== -1) w -= dx;
        }
        if (drag.dir.indexOf('s') !== -1) hgt += dy;
        if (drag.dir.indexOf('n') !== -1) hgt -= dy;
        const applied = applySize(w, hgt);
        // M6.27.0: when floating, the panel is top/left anchored, so
        // resizing from the west/north edges must shift the anchor to
        // keep the opposite edge pinned in place.
        if (floating) {
            let nl = drag.startLeft, nt = drag.startTop;
            if (drag.dir.indexOf('w') !== -1) nl = (drag.startLeft + drag.startW) - applied.w;
            if (drag.dir.indexOf('n') !== -1) nt = (drag.startTop  + drag.startH) - applied.h;
            windowEl.style.left = nl + 'px';
            windowEl.style.top  = nt + 'px';
        }
    });
    window.addEventListener('mouseup', function() {
        if (!drag) return;
        drag = null;
        document.body.classList.remove('jv-resizing');
        document.body.style.cursor = '';
        persistSize();
    });

    // === Drag to move (M6.27.0) ===
    // Grab the header to detach the panel and float it anywhere on
    // screen. We only switch to floating once there's real movement, so
    // a plain click on the header doesn't reposition anything. Double-
    // click the header to snap back to the docked corner.
    const headerEl = windowEl.querySelector('.jv-header');
    let moveDrag = null;
    if (headerEl) {
        headerEl.addEventListener('mousedown', function(e) {
            if (e.button !== 0) return;
            if (e.target.closest('button, a, input, textarea, select')) return;
            const r = windowEl.getBoundingClientRect();
            moveDrag = {
                startX: e.clientX, startY: e.clientY,
                startLeft: r.left, startTop: r.top,
                moved: false,
            };
        });
        headerEl.addEventListener('dblclick', function(e) {
            // The session controls live in the header now, so a quick
            // double-tap on New chat would otherwise also re-dock the
            // panel. Same exclusion the drag handler uses.
            if (e.target.closest('button, a, input, textarea, select')) return;
            redock();
        });
    }
    window.addEventListener('mousemove', function(e) {
        if (!moveDrag) return;
        if (!moveDrag.moved) {
            if (Math.abs(e.clientX - moveDrag.startX) < 3 && Math.abs(e.clientY - moveDrag.startY) < 3) return;
            moveDrag.moved = true;
            enterFloatMode();
            const r2 = windowEl.getBoundingClientRect();
            moveDrag.startLeft = r2.left;
            moveDrag.startTop  = r2.top;
            moveDrag.startX = e.clientX;
            moveDrag.startY = e.clientY;
            document.body.classList.add('jv-resizing');
            document.body.style.cursor = 'move';
            e.preventDefault();
        }
        applyPosition(
            moveDrag.startLeft + (e.clientX - moveDrag.startX),
            moveDrag.startTop  + (e.clientY - moveDrag.startY)
        );
    });
    window.addEventListener('mouseup', function() {
        if (!moveDrag) return;
        const wasMoved = moveDrag.moved;
        moveDrag = null;
        document.body.classList.remove('jv-resizing');
        document.body.style.cursor = '';
        if (wasMoved) persistSize();
    });

    window.addEventListener('resize', function() {
        const r = windowEl.getBoundingClientRect();
        applySize(r.width, r.height);
        if (floating) applyPosition(r.left, r.top);
    });
})();
