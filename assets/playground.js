/**
 * JOVION AI Playground — admin app (M6.17).
 *
 * Dependency-free vanilla JS, REST-driven. Renders into
 * #jovion-playground-app: mode pills, template bar, input, output
 * with copy. All model output is inserted via textContent.
 *
 * Add-ons can extend the page: after every successful run this dispatches
 * a `jovion:playground:run` event on the app root, whose detail carries the
 * mode, input and result.
 */
(function () {
	'use strict';

	var cfg = window.jovionPlayground;
	var root = document.getElementById('jovion-playground-app');
	if (!cfg || !root) return;

	var state = {
		mode: 'freeform',
		busy: false,
		templates: [],
		cap: 100
	};

	function api(path, method, body) {
		return fetch(cfg.restUrl + path, {
			method: method || 'GET',
			headers: {
				'Content-Type': 'application/json',
				'X-WP-Nonce': cfg.nonce
			},
			body: body ? JSON.stringify(body) : undefined
		}).then(function (res) {
			return res.json().then(function (json) { return { ok: res.ok, body: json }; });
		});
	}

	function elem(tag, className, text) {
		var node = document.createElement(tag);
		if (className) node.className = className;
		if (text !== undefined && text !== null) node.textContent = text;
		return node;
	}

	// ------------------------------------------------------------------
	// Layout
	// ------------------------------------------------------------------

	var pills = elem('div', 'jpg-pills');
	var tplBar = elem('div', 'jpg-tplbar');
	var langWrap = elem('div', 'jpg-lang');
	// M6.19.4: assistant presets for freeform mode, when an add-on supplies them.
	var asstWrap = elem('div', 'jpg-lang jpg-assistant');
	var asstSel = document.createElement('select');
	(function () {
		var opt = document.createElement('option');
		opt.value = ''; opt.textContent = '—';
		asstSel.appendChild(opt);
		(cfg.assistants || []).forEach(function (a) {
			var o = document.createElement('option');
			o.value = a.id; o.textContent = a.name;
			asstSel.appendChild(o);
		});
	})();
	asstWrap.appendChild(elem('label', '', cfg.strings.assistant + ' '));
	asstWrap.appendChild(asstSel);
	if (!(cfg.assistants || []).length) { asstWrap.style.display = 'none'; }
	var input = elem('textarea', 'jpg-input');
	input.placeholder = cfg.strings.inputPh;
	input.rows = 8;
	var runBtn = elem('button', 'button button-primary jpg-run', cfg.strings.run);
	var errBox = elem('div', 'jpg-error');
	errBox.hidden = true;
	var outWrap = elem('div', 'jpg-out');
	outWrap.hidden = true;
	var outPre = elem('pre', 'jpg-out-text');
	var copyBtn = elem('button', 'button jpg-copy', cfg.strings.copy);
	var saveTplBtn = elem('button', 'button jpg-savetpl', cfg.strings.saveTpl);

	// mode pills
	cfg.modes.forEach(function (m) {
		var pill = elem('button', 'jpg-pill' + (m.id === state.mode ? ' is-active' : ''), m.label);
		pill.type = 'button';
		pill.setAttribute('data-mode', m.id);
		pill.addEventListener('click', function () {
			state.mode = m.id;
			pills.querySelectorAll('.jpg-pill').forEach(function (p) { p.classList.remove('is-active'); });
			pill.classList.add('is-active');
			langWrap.style.display = (m.id === 'translate') ? '' : 'none';
			tplBar.style.display = (m.id === 'freeform') ? '' : 'none';
			if ((cfg.assistants || []).length) { asstWrap.style.display = (m.id === 'freeform') ? '' : 'none'; }
		});
		pills.appendChild(pill);
	});

	// language select (translate only)
	var langSel = document.createElement('select');
	(cfg.languages || []).forEach(function (l) {
		var opt = document.createElement('option');
		opt.value = l; opt.textContent = l;
		langSel.appendChild(opt);
	});
	langWrap.appendChild(elem('label', '', cfg.strings.language + ' '));
	langWrap.appendChild(langSel);
	langWrap.style.display = 'none';

	// ------------------------------------------------------------------
	// Templates (freeform mode)
	// ------------------------------------------------------------------

	function renderTemplates() {
		tplBar.textContent = '';
		var label = elem('span', 'jpg-tpl-label', String(cfg.strings.templates).replace('%1$s', state.templates.length).replace('%2$s', state.cap) + ' ');
		tplBar.appendChild(label);
		if (!state.templates.length) {
			tplBar.appendChild(elem('span', 'jpg-muted', '—'));
		}
		state.templates.forEach(function (t) {
			var chip = elem('span', 'jpg-tpl-chip');
			var load = elem('button', 'jpg-tpl-load', t.name);
			load.type = 'button';
			load.title = cfg.strings.load;
			load.addEventListener('click', function () { input.value = t.prompt; input.focus(); });
			var del = elem('button', 'jpg-tpl-del', '×');
			del.type = 'button';
			del.title = cfg.strings.deleteTpl;
			del.addEventListener('click', function () {
				api('/playground/templates/' + t.id, 'DELETE').then(function () { loadTemplates(); });
			});
			chip.appendChild(load);
			chip.appendChild(del);
			tplBar.appendChild(chip);
		});
	}

	function loadTemplates() {
		api('/playground/templates').then(function (r) {
			if (r.ok) {
				state.templates = r.body.templates || [];
				state.cap = r.body.cap || state.cap;
				renderTemplates();
			}
		});
	}

	saveTplBtn.addEventListener('click', function () {
		var prompt = input.value.trim();
		if (!prompt) { showError(cfg.strings.inputPh); return; }
		var name = window.prompt(cfg.strings.tplName);
		if (!name) return;
		api('/playground/templates', 'POST', { name: name, prompt: prompt }).then(function (r) {
			if (!r.ok) { showError(r.body && r.body.error); return; }
			loadTemplates();
		});
	});

	// ------------------------------------------------------------------
	// Run
	// ------------------------------------------------------------------

	function showError(msg) {
		errBox.textContent = msg || cfg.strings.error;
		errBox.hidden = false;
	}

	function run() {
		if (state.busy) return;
		var text = input.value.trim();
		if (!text) return;
		state.busy = true;
		errBox.hidden = true;
		runBtn.textContent = cfg.strings.running;
		runBtn.disabled = true;

		api('/playground', 'POST', {
			mode: state.mode,
			input: text,
			language: langSel.value,
			assistant: asstSel.value
		}).then(function (r) {
			state.busy = false;
			runBtn.textContent = cfg.strings.run;
			runBtn.disabled = false;
			if (!r.ok || !r.body || !r.body.result) {
				showError(r.body && r.body.error);
				return;
			}
			outPre.textContent = r.body.result;
			outWrap.hidden = false;
			root.dispatchEvent(new CustomEvent('jovion:playground:run', {
				detail: { mode: state.mode, input: text, result: r.body.result }
			}));
		}).catch(function () {
			state.busy = false;
			runBtn.textContent = cfg.strings.run;
			runBtn.disabled = false;
			showError();
		});
	}

	runBtn.addEventListener('click', run);
	input.addEventListener('keydown', function (e) {
		if (e.key === 'Enter' && (e.metaKey || e.ctrlKey)) { e.preventDefault(); run(); }
	});

	copyBtn.addEventListener('click', function () {
		if (navigator.clipboard) {
			navigator.clipboard.writeText(outPre.textContent);
			copyBtn.textContent = cfg.strings.copied;
			setTimeout(function () { copyBtn.textContent = cfg.strings.copy; }, 1500);
		}
	});

	// ------------------------------------------------------------------
	// Mount
	// ------------------------------------------------------------------

	root.appendChild(pills);
	root.appendChild(tplBar);
	root.appendChild(asstWrap);
	root.appendChild(langWrap);
	root.appendChild(input);
	var actions = elem('div', 'jpg-actions');
	actions.appendChild(runBtn);
	actions.appendChild(saveTplBtn);
	root.appendChild(actions);
	root.appendChild(errBox);
	outWrap.appendChild(copyBtn);
	outWrap.appendChild(outPre);
	root.appendChild(outWrap);

	loadTemplates();
})();
