/* JOVION AI Assistant — Tools tab "Test Lab".
 *
 * Runs each registered ability and reports the result. The values it needs
 * from PHP — the paths the read-only tests use, the REST endpoint and a
 * nonce — arrive through wp_localize_script as `jovionToolLab`.
 */
(function() {
    var JL = window.jovionToolLab || {};
    var LS = JL.strings || {};
    const REST_URL    = JL.endpoint;
    const NONCE       = JL.nonce;

    /**
     * Tools an add-on contributes.
     *
     * JOVION Free registers fourteen abilities and this file knows how to
     * build arguments for exactly those. Everything else in the Test Lab is
     * contributed by an add-on, and so are its test arguments — the add-on
     * registers them here rather than Free carrying a payload for a tool it
     * does not ship. Read lazily so load order between the two scripts does
     * not matter.
     */
    function extras() {
        const e = window.jovionToolLabExtras;
        return {
            args:   (e && e.args)   || {},
            runAll: (e && e.runAll) || []
        };
    }

    /** Is a tool actually on this page? Rows come from the ability registry. */
    function available(tool) {
        return !!document.querySelector('.ja-test-btn[data-tool="' + tool + '"]');
    }

    /**
     * For each tool, build pre-filled args that don't require user input.
     *
     * Read-only tools fire straight away; the ones that need a slug or a post
     * id prompt for it, and returning null cancels the test.
     */
    function argsFor(tool) {
        const ext = extras().args;
        if (Object.prototype.hasOwnProperty.call(ext, tool)) {
            return ext[tool]();
        }

        switch (tool) {
            case 'list-directory':
                return { path: JL.listPath };
            case 'read-file':
                // The plugin's own readme — a file that is always present,
                // so this passes without needing anything to have written a
                // scratch file first.
                return { path: JL.samplePath };
            case 'get-post': {
                // get-post needs a real post id. Default to post id 1
                // (typically "Hello world"); override via prompt if
                // the admin wants something else.
                var gid = window.prompt(LS.promptPostId || '', '1');
                if (gid === null) return null;
                return { post_id: parseInt(gid, 10) || 1 };
            }
            case 'discover-abilities':
            case 'list-plugins':
            case 'list-themes':
            case 'list-posts':
            case 'list-categories':
            case 'list-tags':
            case 'site-health':
                // No args = full report. Sequenceable + safe.
                return {};
            default:
                return {};
        }
    }

    const out = document.getElementById('ja-test-output');

    /**
     * Render a test result as a compact row at the top of the
     * output area:
     *
     *   [HH:MM:SS]  list-directory   ✓ Passed       [Details ▾]
     *
     * Details is hidden by default — click to expand the full
     * JSON request + response. Clean for clients who just want
     * pass/fail; full detail still one click away for debugging.
     */
    function show(tool, ok, payload, http) {
        out.style.display = 'block';

        const row = document.createElement('div');
        row.className = 'ja-test-row ' + (ok ? 'is-pass' : 'is-fail');

        const ts = new Date().toLocaleTimeString();
        const S = JL.strings || {};
        const statusText  = ok ? (S.passed || '') : (S.failed || '');
        const statusIcon  = ok ? '✓' : '✗';
        const httpFrag    = http ? ' · HTTP ' + http : '';
        const bodyText    = typeof payload === 'string' ? payload : JSON.stringify(payload, null, 2);

        row.innerHTML =
            '<div class="ja-test-row__head">' +
                '<span class="ja-test-row__time">' + ts + '</span>' +
                '<span class="ja-test-row__tool"></span>' +
                '<span class="ja-test-row__status">' +
                    '<span class="ja-test-row__icon">' + statusIcon + '</span>' +
                    '<span class="ja-test-row__label"></span>' +
                    '<span class="ja-test-row__http">' + httpFrag + '</span>' +
                '</span>' +
                '<button type="button" class="ja-test-row__toggle button-link"></button>' +
            '</div>' +
            '<pre class="ja-test-row__body" hidden></pre>';

        row.querySelector('.ja-test-row__label').textContent = statusText;
        row.querySelector('.ja-test-row__body').textContent = bodyText;
        row.querySelector('.ja-test-row__tool').textContent = String(tool);
        row.querySelector('.ja-test-row__toggle').textContent = (S.details || '') + ' ▾';

        const toggle = row.querySelector('.ja-test-row__toggle');
        const body   = row.querySelector('.ja-test-row__body');
        toggle.addEventListener('click', function() {
            const isOpen = !body.hidden;
            body.hidden = isOpen;
            toggle.textContent = (S.details || '') + (isOpen ? ' ▾' : ' ▴');
        });

        // Newest result on top.
        out.insertBefore(row, out.firstChild);
    }

    /**
     * Single-tool execution. Used by the per-tool Test buttons
     * and by the Run All loop. Returns {ok, data} so the run-all
     * caller can chain decisions.
     */
    async function runOne(tool, args) {
        try {
            const res = await fetch(REST_URL, {
                method: 'POST',
                credentials: 'same-origin',
                headers: {
                    'Content-Type': 'application/json',
                    'X-WP-Nonce': NONCE
                },
                body: JSON.stringify({ tool: tool, args: args })
            });
            const data = await res.json();
            const ok = res.ok && (data && data.success !== false);
            show(tool, ok, { request_args: args, response: data }, res.status);
            return { ok, data };
        } catch (e) {
            show(tool, false, String(LS.networkError || '%s').replace('%s', String(e)));
            return { ok: false, data: null };
        }
    }

    document.querySelectorAll('.ja-test-btn').forEach(btn => {
        btn.addEventListener('click', async () => {
            const tool = btn.dataset.tool;
            const args = argsFor(tool);
            // argsFor returns null if the user cancelled a slug
            // prompt for a destructive plugin/theme test.
            if (args === null) return;
            const original = btn.textContent;
            btn.textContent = '…';
            btn.disabled = true;
            try {
                await runOne(tool, args);
            } finally {
                btn.textContent = original;
                btn.disabled = false;
            }
        });
    });

    /**
     * Run All — every safe, no-prompt tool this install actually has, in an
     * order where dependencies chain.
     *
     * Free's own tools come first. An add-on appends its segment through
     * jovionToolLabExtras.runAll, so Free no longer names tools it does not
     * register — which is what made a free install report nine failures for
     * abilities that were never there to run.
     *
     * Tools needing input via window.prompt() are left out; their per-tool
     * buttons still work.
     */
    const RUN_ALL_FREE = [
        'discover-abilities',
        'site-health',     // read-only report, safe to chain
        'list-plugins',
        'list-themes',
        'list-categories',
        'list-tags',
        'list-posts',
        'list-directory',
        'read-file',       // reads the plugin's own readme
    ];

    function runAllSequence() {
        const seen = {};
        return RUN_ALL_FREE.concat(extras().runAll).filter(function(tool) {
            if (seen[tool] || !available(tool)) return false;
            seen[tool] = true;
            return true;
        });
    }

    const runAllBtn    = document.getElementById('ja-test-runall');
    const runAllStatus = document.getElementById('ja-test-runall-status');
    if (runAllBtn) {
        runAllBtn.addEventListener('click', async function() {
            runAllBtn.disabled = true;
            // Disable all individual Test buttons during the run
            // so the user can't click them mid-sequence and
            // throw off dependency ordering.
            const indivBtns = document.querySelectorAll('.ja-test-btn');
            indivBtns.forEach(b => b.disabled = true);

            const sequence = runAllSequence();
            const total    = sequence.length;
            let pass = 0, fail = 0;
            runAllStatus.hidden = false;
            runAllStatus.className = 'ja-test-runall-status is-running';

            for (let i = 0; i < total; i++) {
                const tool = sequence[i];
                runAllStatus.textContent = '(' + (i + 1) + '/' + total + ') ' + tool + '…';
                const args = argsFor(tool);
                // argsFor() shouldn't prompt for any tool in the
                // canonical list, but guard against future drift —
                // if it ever returns null, skip rather than hang.
                if (args === null) {
                    fail++;
                    continue;
                }
                const result = await runOne(tool, args);
                if (result.ok) pass++; else fail++;
            }

            runAllStatus.className = 'ja-test-runall-status is-done';
            runAllStatus.textContent = '✓ ' + String(LS.runSummary || '%1$d / %2$d').replace('%1$d', pass).replace('%2$d', fail);
            runAllBtn.disabled = false;
            indivBtns.forEach(b => b.disabled = false);
        });
    }
})();
