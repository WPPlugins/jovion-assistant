/**
 * JOVION Front-end Chatbot — widget (M6.14).
 *
 * Dependency-free vanilla JS. Renders into every `.jovion-chatbot`
 * container. Conversation history lives in sessionStorage and is replayed
 * to the stateless endpoint on each message. All bot output is inserted as
 * textContent — never innerHTML — so model replies can't inject markup.
 *
 * Extending: an add-on calls window.jovionChatbotExtend(fn). fn receives each
 * widget (already built, or built later) as an object holding its parts and
 * a few helpers; see the `widget` object at the end of buildWidget().
 */
(function () {
	'use strict';

	var cfg = window.jovionChatbot;
	if (!cfg || !cfg.endpoint) return;

	var STORE_KEY = 'jovionChatbotHistory';
	var STORE_TS_KEY = 'jovionChatbotHistoryTs'; // M6.19.36: last-activity time
	var HISTORY_MAX = 12;
	var IDLE_EXPIRY_MS = 60 * 60 * 1000; // M6.19.36: clear after 1h idle

	function loadHistory() {
		try {
			// M6.19.36: expire the saved chat after 1 hour of inactivity
			// (measured from the last saved message). Stale → wipe + start fresh.
			var ts = parseInt(window.sessionStorage.getItem(STORE_TS_KEY) || '0', 10);
			if (ts && (Date.now() - ts) > IDLE_EXPIRY_MS) {
				window.sessionStorage.removeItem(STORE_KEY);
				window.sessionStorage.removeItem(STORE_TS_KEY);
				return [];
			}
			var raw = window.sessionStorage.getItem(STORE_KEY);
			var parsed = raw ? JSON.parse(raw) : [];
			return Array.isArray(parsed) ? parsed.slice(-HISTORY_MAX) : [];
		} catch (e) { return []; }
	}
	function saveHistory(history) {
		try {
			window.sessionStorage.setItem(STORE_KEY, JSON.stringify(history.slice(-HISTORY_MAX)));
			// stamp last-activity each save so the 1h idle window resets
			// whenever there's a new message.
			window.sessionStorage.setItem(STORE_TS_KEY, String(Date.now()));
		} catch (e) { /* storage unavailable — history just won't persist */ }
	}
	function clearHistory() {
		try {
			window.sessionStorage.removeItem(STORE_KEY);
			window.sessionStorage.removeItem(STORE_TS_KEY);
		} catch (e) {}
	}

	function elem(tag, className, text) {
		var node = document.createElement(tag);
		if (className) node.className = className;
		if (text) node.textContent = text;
		return node;
	}

	// Add-ons register here; each is called once per widget (see header).
	var extensions = window.jovionChatbotExtensions = window.jovionChatbotExtensions || [];
	var built = [];
	window.jovionChatbotExtend = function (fn) {
		if (typeof fn !== 'function') return;
		extensions.push(fn);
		built.forEach(function (w) { try { fn(w); } catch (e) {} });
	};

	// M6.29.29: line-art icons, replacing the emoji glyphs. Emoji rendered in a
	// different face on every OS and never matched the accent colour; these
	// inherit currentColor so they hover with their button. Built through
	// createElementNS rather than innerHTML, keeping this file's no-innerHTML
	// rule intact. Shapes are authored on a 16x16 grid.
	var SVG_NS = 'http://www.w3.org/2000/svg';
	function icon(shapes) {
		var svg = document.createElementNS(SVG_NS, 'svg');
		svg.setAttribute('viewBox', '0 0 16 16');
		svg.setAttribute('aria-hidden', 'true');
		svg.setAttribute('focusable', 'false');
		shapes.forEach(function (shape) {
			var node;
			if (shape.node) {
				// A circuit node on the bin — filled, not stroked.
				node = document.createElementNS(SVG_NS, 'circle');
				node.setAttribute('cx', shape.node[0]);
				node.setAttribute('cy', shape.node[1]);
				node.setAttribute('r', shape.node[2]);
				node.setAttribute('class', 'jovion-cb-node');
			} else {
				node = document.createElementNS(SVG_NS, 'path');
				node.setAttribute('d', shape.d);
			}
			svg.appendChild(node);
		});
		return svg;
	}
	var ICON_MINIMIZE = [{ d: 'M3.5 8h9' }];
	// The bin carries a circuit trace and two nodes — the same motif as the
	// JOVION mark, and identical to the admin panel's delete button.
	var ICON_TRASH = [
		{ d: 'M2.7 4.3h10.6' },
		{ d: 'M6.3 4.3V3a1 1 0 0 1 1-1h1.4a1 1 0 0 1 1 1v1.3' },
		{ d: 'M4 4.3l.6 8.5A1.2 1.2 0 0 0 5.8 14h4.4a1.2 1.2 0 0 0 1.2-1.2l.6-8.5' },
		{ d: 'M6.5 7.4v1.7h3v1.7' },
		{ node: [6.5, 6.9, 0.75] },
		{ node: [9.5, 11.6, 0.75] }
	];

	function buildWidget(container) {
		var name = container.getAttribute('data-name') || 'JOVION';
		var greeting = container.getAttribute('data-greeting') || '';
		var avatar = container.getAttribute('data-avatar') || '';
		// M6.19.21: when the admin hasn't set an avatar, fall back to the
		// bundled bot icon (an image), not the old 💬 emoji.
		if (!avatar && cfg.defaultAvatar) { avatar = cfg.defaultAvatar; }
		// The credit shows only when the owner switched it on.
		var branding = container.getAttribute('data-branding') === '1';
		// M6.19.14: theme — 'jovion' (copper-on-black, default) or
		// 'site' (inherits the page's fonts and a neutral palette).
		var theme = container.getAttribute('data-theme') || 'jovion';
		if (theme === 'site') container.classList.add('is-theme-site');

		var history = loadHistory();
		var busy = false;
		var replyHooks = [];

		// --- panel ---
		var panel = elem('div', 'jovion-chatbot-panel');
		var header = elem('div', 'jovion-chatbot-header');
		// M6.19.18: avatar may be an emoji OR an uploaded image URL. If it
		// looks like a URL/path, render an <img>; otherwise treat it as
		// emoji/text.
		var avatarIsImage = avatar && /^(https?:\/\/|\/)/.test(avatar);
		if (avatar) {
			if (avatarIsImage) {
				var aimg = elem('img', 'jovion-chatbot-avatar jovion-chatbot-avatar--img');
				aimg.src = avatar;
				aimg.alt = '';
				header.appendChild(aimg);
			} else {
				header.appendChild(elem('span', 'jovion-chatbot-avatar', avatar));
			}
		}
		header.appendChild(elem('span', 'jovion-chatbot-name', name));
		// M6.19.36: manual "clear chat" button — wipes the saved
		// conversation and resets the panel to the greeting.
		var clearBtn = elem('button', 'jovion-chatbot-clear');
		clearBtn.appendChild(icon(ICON_TRASH));
		clearBtn.type = 'button';
		clearBtn.setAttribute('aria-label', cfg.strings.clearChat || 'Clear chat');
		clearBtn.title = cfg.strings.clearChat || 'Clear chat';
		// M6.27.1: the header is the drag handle; the hint says so on hover.
		var dragHint = elem('span', 'jovion-chatbot-draghint');
		dragHint.setAttribute('aria-hidden', 'true');
		dragHint.appendChild(document.createTextNode(cfg.strings.dragHint || 'Drag to reposition'));
		dragHint.appendChild(document.createElement('br'));
		dragHint.appendChild(document.createTextNode(cfg.strings.dockHint || 'Double-click to re-dock'));
		header.appendChild(dragHint);
		header.appendChild(clearBtn);

		// M6.19.18: minimize. On its own the panel collapses to its header
		// and the button expands it again; an add-on that gives the widget a
		// launcher to collapse INTO takes the click over through onMinimize().
		var minimizeBtn = elem('button', 'jovion-chatbot-minimize');
		minimizeBtn.appendChild(icon(ICON_MINIMIZE));
		minimizeBtn.type = 'button';
		minimizeBtn.title = cfg.strings.minimize || 'Minimize chat';
		minimizeBtn.setAttribute('aria-label', cfg.strings.minimize || 'Minimize chat');
		header.appendChild(minimizeBtn);
		panel.appendChild(header);

		var minimizeHooks = [];
		function toggleCollapsed(force) {
			var next = (typeof force === 'boolean') ? force : !panel.classList.contains('is-collapsed');
			panel.classList.toggle('is-collapsed', next);
			var label = next
				? (cfg.strings.expand || 'Expand chat')
				: (cfg.strings.minimize || 'Minimize chat');
			minimizeBtn.title = label;
			minimizeBtn.setAttribute('aria-label', label);
			if (!next) { try { input.focus(); } catch (e) {} }
		}
		minimizeBtn.addEventListener('click', function () {
			if (minimizeHooks.length) {
				minimizeHooks.forEach(function (fn) { try { fn(); } catch (e) {} });
				return;
			}
			// Minimize collapses the panel back into the bubble.
			if (fab) { setOpen(false); return; }
			toggleCollapsed();
		});

		// M6.19.43: size is remembered for the session.
		var SIZE_KEY = 'jovionChatbotSize';
		// M6.29.29: eight resize handles, matching the admin panel — four edges
		// and four corners. A drag changes the size and the pinned edges stay
		// put.
		var CB_MIN_W = 380, CB_MIN_H = 560;
		var CB_MAX_W = 760, CB_MAX_H = 1000;
		function applyPanelSize(w, h) {
			// The floor is clamped to the viewport before it is applied, so a
			// window smaller than the minimum shrinks the panel instead of
			// pushing it off-screen.
			var maxW = Math.min(CB_MAX_W, Math.max(280, window.innerWidth - 44));
			var maxH = Math.min(CB_MAX_H, Math.max(320, window.innerHeight - 120));
			w = Math.min(maxW, Math.max(Math.min(CB_MIN_W, maxW), w));
			h = Math.min(maxH, Math.max(Math.min(CB_MIN_H, maxH), h));
			panel.style.width  = w + 'px';
			panel.style.height = h + 'px';
			return { w: w, h: h };
		}
		function persistSize() {
			try {
				var r = panel.getBoundingClientRect();
				window.sessionStorage.setItem(SIZE_KEY, JSON.stringify({ w: Math.round(r.width), h: Math.round(r.height) }));
			} catch (err) {}
		}
		var resizeDirs = ['n', 's', 'e', 'w', 'nw', 'ne', 'sw', 'se'];
		var resizeHandles = {};
		resizeDirs.forEach(function (dir) {
			var h = elem('div', 'jovion-chatbot-resize jovion-chatbot-resize-' + dir);
			h.setAttribute('aria-hidden', 'true');
			h.setAttribute('data-dir', dir);
			panel.appendChild(h);
			resizeHandles[dir] = h;
		});
		var resizeEndHooks = [];
		(function () {
			// Restore a saved size, through the same clamp — a size saved by an
			// older version below the new floor is bumped up on the next load.
			try {
				var saved = JSON.parse(window.sessionStorage.getItem(SIZE_KEY) || '{}');
				if (saved && saved.w && saved.h) { applyPanelSize(saved.w, saved.h); }
			} catch (e) {}
			var resizing = false, dir = '', startX = 0, startY = 0, startW = 0, startH = 0, startLeft = 0, startTop = 0;
			function onDown(e) {
				resizing = true;
				dir = e.currentTarget.getAttribute('data-dir');
				startX = e.clientX; startY = e.clientY;
				var r = panel.getBoundingClientRect();
				startW = r.width; startH = r.height;
				startLeft = r.left; startTop = r.top;
				try { e.currentTarget.setPointerCapture(e.pointerId); } catch (err) {}
				e.preventDefault();
				e.stopPropagation();
			}
			function onMove(e) {
				if (!resizing) return;
				var dx = e.clientX - startX;
				var dy = e.clientY - startY;
				var w = startW, h = startH;
				if (dir.indexOf('e') !== -1) w += dx;
				if (dir.indexOf('w') !== -1) w -= dx;
				if (dir.indexOf('s') !== -1) h += dy;
				if (dir.indexOf('n') !== -1) h -= dy;
				var applied = applyPanelSize(w, h);
				// A panel an add-on has detached is top/left anchored, so a drag
				// on the north or west side shifts the anchor to keep the
				// opposite edge pinned.
				if (panel.classList.contains('is-detached')) {
					if (dir.indexOf('n') !== -1) panel.style.top  = (startTop  + (startH - applied.h)) + 'px';
					if (dir.indexOf('w') !== -1) panel.style.left = (startLeft + (startW - applied.w)) + 'px';
				}
			}
			function onUp() {
				if (!resizing) return;
				resizing = false;
				persistSize();
				resizeEndHooks.forEach(function (fn) { try { fn(); } catch (e) {} });
			}
			resizeDirs.forEach(function (d) {
				resizeHandles[d].addEventListener('pointerdown', onDown);
				resizeHandles[d].addEventListener('pointermove', onMove);
				resizeHandles[d].addEventListener('pointerup', onUp);
				resizeHandles[d].addEventListener('pointercancel', onUp);
			});
		})();

		// M6.27.1: drag the header to lift the panel out of the page and
		// place it anywhere; double-click the header to put it back. The
		// switch to a floating panel only happens once the pointer has
		// actually moved, so a plain click never repositions anything.
		var POS_KEY = 'jovionChatbotPos';
		var floating = false;
		function applyPos(x, y) {
			var r = panel.getBoundingClientRect();
			var maxX = Math.max(0, window.innerWidth  - r.width);
			var maxY = Math.max(0, window.innerHeight - r.height);
			x = Math.max(0, Math.min(maxX, x));
			y = Math.max(0, Math.min(maxY, y));
			panel.style.position = 'fixed';
			panel.style.left   = x + 'px';
			panel.style.top    = y + 'px';
			panel.style.right  = 'auto';
			panel.style.bottom = 'auto';
			panel.style.margin = '0';
			return { x: x, y: y };
		}
		function enterFloat() {
			if (floating) return;
			var r = panel.getBoundingClientRect();
			floating = true;
			panel.classList.add('is-detached');
			applyPos(r.left, r.top);
		}
		// M6.29.29: double-clicking the header is the "put it back" gesture,
		// so it resets SIZE as well as position — back where it started, at
		// the minimum. applyPanelSize() re-clamps against the viewport, so on
		// a small screen this lands at the largest size that fits.
		function redockPanel() {
			floating = false;
			panel.classList.remove('is-detached');
			panel.style.position = '';
			panel.style.left = '';
			panel.style.top = '';
			panel.style.right = '';
			panel.style.bottom = '';
			panel.style.margin = '';
			applyPanelSize(CB_MIN_W, CB_MIN_H);
			persistSize();
			try { window.sessionStorage.removeItem(POS_KEY); } catch (e) {}
		}
		function persistPos() {
			if (!floating) return;
			try {
				var r = panel.getBoundingClientRect();
				window.sessionStorage.setItem(POS_KEY, JSON.stringify({ x: Math.round(r.left), y: Math.round(r.top) }));
			} catch (e) {}
		}
		resizeEndHooks.push(function () { if (floating) persistPos(); });

		var headerDrag = null;
		header.addEventListener('pointerdown', function (e) {
			if (e.button !== 0) return;
			if (e.target.closest('button, a, input, textarea, select')) return;
			var r = panel.getBoundingClientRect();
			headerDrag = { id: e.pointerId, startX: e.clientX, startY: e.clientY, startLeft: r.left, startTop: r.top, moved: false };
		});
		header.addEventListener('pointermove', function (e) {
			if (!headerDrag || e.pointerId !== headerDrag.id) return;
			if (!headerDrag.moved) {
				if (Math.abs(e.clientX - headerDrag.startX) < 3 && Math.abs(e.clientY - headerDrag.startY) < 3) return;
				headerDrag.moved = true;
				enterFloat();
				var r2 = panel.getBoundingClientRect();
				headerDrag.startLeft = r2.left; headerDrag.startTop = r2.top;
				headerDrag.startX = e.clientX; headerDrag.startY = e.clientY;
				try { header.setPointerCapture(e.pointerId); } catch (err) {}
				header.classList.add('is-dragging');
			}
			applyPos(headerDrag.startLeft + (e.clientX - headerDrag.startX), headerDrag.startTop + (e.clientY - headerDrag.startY));
			e.preventDefault();
		});
		function endHeaderDrag() {
			if (!headerDrag) return;
			var moved = headerDrag.moved;
			headerDrag = null;
			header.classList.remove('is-dragging');
			if (moved) persistPos();
		}
		header.addEventListener('pointerup', endHeaderDrag);
		header.addEventListener('pointercancel', endHeaderDrag);
		header.addEventListener('dblclick', function () { redockPanel(); });

		// Restore a position saved earlier this session. Applied straight to
		// the style so it also works while the panel is still hidden; it is
		// re-clamped once the panel is on screen and measurable.
		try {
			var savedPos = JSON.parse(window.sessionStorage.getItem(POS_KEY) || '{}');
			if (savedPos && typeof savedPos.x === 'number' && typeof savedPos.y === 'number') {
				floating = true;
				panel.classList.add('is-detached');
				panel.style.position = 'fixed';
				panel.style.left   = savedPos.x + 'px';
				panel.style.top    = savedPos.y + 'px';
				panel.style.right  = 'auto';
				panel.style.bottom = 'auto';
				panel.style.margin = '0';
			}
		} catch (e) {}

		var messages = elem('div', 'jovion-chatbot-messages');
		messages.setAttribute('aria-live', 'polite');
		messages.setAttribute('role', 'log');
		panel.appendChild(messages);

		// M6.19.28: ephemeral status toast (auto-dismisses, not part of the
		// chat log).
		var toast = elem('div', 'jovion-chatbot-toast');
		toast.setAttribute('role', 'status');
		toast.setAttribute('aria-live', 'polite');
		toast.hidden = true;
		panel.appendChild(toast);
		var chatToastTimer = null;
		function showChatToast(msg, ms) {
			toast.textContent = msg;
			toast.hidden = false;
			void toast.offsetWidth;
			toast.classList.add('is-visible');
			if (chatToastTimer) clearTimeout(chatToastTimer);
			chatToastTimer = setTimeout(function () {
				toast.classList.remove('is-visible');
				setTimeout(function () { toast.hidden = true; }, 220);
			}, ms || 2600);
		}

		var form = elem('form', 'jovion-chatbot-form');
		var input = elem('textarea', 'jovion-chatbot-input');
		input.rows = 1;
		input.placeholder = cfg.strings.placeholder;
		input.setAttribute('aria-label', cfg.strings.placeholder);
		var hp = elem('input', 'jovion-chatbot-hp'); // honeypot
		hp.type = 'text';
		hp.name = 'website';
		hp.tabIndex = -1;
		hp.setAttribute('autocomplete', 'off');
		hp.setAttribute('aria-hidden', 'true');
		var send = elem('button', 'jovion-chatbot-send', cfg.strings.send);
		send.type = 'submit';

		// M6.29.37: the composer stacks, matching the admin command center.
		// Row one is the message box at full width; row two holds SEND on the
		// right, with room on the left for buttons an add-on adds.
		var inputRow = elem('div', 'jovion-chatbot-input-row');
		var btnRow   = elem('div', 'jovion-chatbot-button-row');
		var mediaBtns = elem('div', 'jovion-chatbot-media-btns');
		inputRow.appendChild(input);
		form.appendChild(inputRow);
		form.appendChild(hp);

		btnRow.appendChild(mediaBtns);
		btnRow.appendChild(send);
		form.appendChild(btnRow);
		panel.appendChild(form);

		if (branding) {
			var foot = elem('div', 'jovion-chatbot-brand');
			var link = elem('a', '', cfg.strings.poweredBy || 'Powered by JOVION');
			link.href = 'https://jovionwp.com/';
			link.target = '_blank';
			link.rel = 'noopener nofollow';
			foot.appendChild(link);
			panel.appendChild(foot);
		}

		function addBubble(role, text) {
			var row = elem('div', 'jovion-chatbot-msg is-' + role);
			row.appendChild(elem('div', 'jovion-chatbot-bubble', text)); // textContent only
			messages.appendChild(row);
			messages.scrollTop = messages.scrollHeight;
			return row;
		}

		// Replay history (or greeting)
		if (history.length) {
			history.forEach(function (m) { addBubble(m.role === 'assistant' ? 'assistant' : 'user', m.content); });
		} else if (greeting) {
			addBubble('assistant', greeting);
		}

		// M6.19.36: manual clear — wipe stored + in-memory history, reset
		// the view to the greeting.
		clearBtn.addEventListener('click', function () {
			clearHistory();
			history.length = 0;
			messages.innerHTML = '';
			if (greeting) { addBubble('assistant', greeting); }
			showChatToast(cfg.strings.chatCleared || 'Chat cleared.');
			input.focus();
		});

		function submit() {
			if (busy) return;
			var text = input.value.trim();
			if (!text) return;
			busy = true;
			send.disabled = true;
			input.value = '';
			addBubble('user', text);
			var pending = addBubble('assistant', cfg.strings.thinking);
			pending.classList.add('is-pending');

			var payload = { message: text, history: history, hp: hp.value || '' };

			fetch(cfg.endpoint, {
				method: 'POST',
				headers: { 'Content-Type': 'application/json' },
				body: JSON.stringify(payload)
			}).then(function (res) {
				return res.json().then(function (body) { return { ok: res.ok, body: body }; });
			}).then(function (r) {
				pending.remove();
				if (r.ok && r.body && r.body.reply) {
					addBubble('assistant', r.body.reply);
					replyHooks.forEach(function (fn) { try { fn(r.body.reply); } catch (e) {} });
					history.push({ role: 'user', content: text });
					history.push({ role: 'assistant', content: r.body.reply });
					saveHistory(history);
				} else {
					addBubble('assistant', (r.body && r.body.error) || cfg.strings.error);
				}
			}).catch(function () {
				pending.remove();
				addBubble('assistant', cfg.strings.error);
			}).then(function () {
				busy = false;
				send.disabled = false;
				input.focus();
			});
		}

		form.addEventListener('submit', function (e) { e.preventDefault(); submit(); });
		input.addEventListener('keydown', function (e) {
			if (e.key === 'Enter' && !e.shiftKey) { e.preventDefault(); submit(); }
		});

		// --- mount ---
		container.appendChild(panel);

		// What an add-on receives. Parts are live DOM nodes; helpers are this
		// widget's own.
		// M6.19.18: the widget is a chat bubble pinned to a corner of the
		// screen — it stays put while the page scrolls — and it starts closed:
		// a visitor sees the bubble and nothing opens until they ask for it.
		// The panel sits directly above the bubble in the same fixed column,
		// so it opens out of the bubble and minimize puts it back in.
		// Placed by the shortcode, the bubble sits bottom-left; an add-on
		// that puts the widget on every page chooses its own corner.
		var fab = null;
		function setOpen(open) {
			if (!fab) return;
			if (open) panel.classList.remove('is-collapsed');
			panel.hidden = !open;
			container.classList.toggle('is-open', open);
			fab.setAttribute('aria-label', open ? (cfg.strings.close || 'Close chat') : (cfg.strings.open || 'Open chat'));
			if (open) {
				// A panel restored to a saved position was hidden (and so
				// unmeasurable) when that position was applied; re-clamp it
				// now that it is on screen.
				if (floating) { var rr = panel.getBoundingClientRect(); applyPos(rr.left, rr.top); }
				try { input.focus(); } catch (e) {}
			}
		}
		panel.hidden = true;
		panel.classList.add('is-float');
		var byShortcode = container.getAttribute('data-placement') === 'shortcode';
		var position = container.getAttribute('data-position') || (byShortcode ? 'left' : 'right');
		container.classList.add('is-float-host');
		container.classList.add('is-pos-' + (['right', 'center', 'left'].indexOf(position) >= 0 ? position : 'right'));
		if (byShortcode) container.classList.add('is-shortcode');

		fab = elem('button', 'jovion-chatbot-fab');
		fab.type = 'button';
		fab.setAttribute('aria-label', cfg.strings.open || 'Open chat');
		fab.appendChild(elem('span', 'jovion-chatbot-fab-pulse'));
		if (avatar && avatarIsImage) {
			var fimg = elem('img', 'jovion-chatbot-fab-img');
			fimg.src = avatar;
			fimg.alt = '';
			fab.appendChild(fimg);
		} else {
			fab.appendChild(elem('span', 'jovion-chatbot-fab-glyph', avatar || '💬'));
		}
		fab.addEventListener('click', function () { setOpen(panel.hidden); });
		container.appendChild(fab);

		var widget = {
			container: container,
			panel: panel,
			header: header,
			clearButton: clearBtn,
			minimizeButton: minimizeBtn,
			messages: messages,
			form: form,
			input: input,
			sendButton: send,
			buttonRow: btnRow,
			extraButtons: mediaBtns,
			avatar: avatar,
			avatarIsImage: !!avatarIsImage,
			elem: elem,
			icon: icon,
			addBubble: addBubble,
			submit: submit,
			showToast: showChatToast,
			resetSize: function () { applyPanelSize(CB_MIN_W, CB_MIN_H); persistSize(); },
			// Position: an add-on with its own launcher takes over the
			// minimize click and re-clamps the panel when it reopens it.
			onMinimize: function (fn) { if (typeof fn === 'function') minimizeHooks.push(fn); },
			setCollapsed: toggleCollapsed,
			isFloating: function () { return floating; },
			setOpen: function (open) { setOpen(!!open); },
			reclampPosition: function () {
				if (!floating) return;
				var r = panel.getBoundingClientRect();
				applyPos(r.left, r.top);
			},
			redock: redockPanel,
			onReply: function (fn) { if (typeof fn === 'function') replyHooks.push(fn); },
			onResizeEnd: function (fn) { if (typeof fn === 'function') resizeEndHooks.push(fn); }
		};
		built.push(widget);
		extensions.forEach(function (fn) { try { fn(widget); } catch (e) {} });
	}

	function init() {
		var containers = document.querySelectorAll('.jovion-chatbot');
		for (var i = 0; i < containers.length; i++) {
			if (!containers[i].hasChildNodes()) buildWidget(containers[i]);
		}
	}

	if (document.readyState === 'loading') {
		document.addEventListener('DOMContentLoaded', init);
	} else {
		init();
	}
})();