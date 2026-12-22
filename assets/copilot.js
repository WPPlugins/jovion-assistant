/**
 * JOVION Editor Copilot — Gutenberg sidebar (M6.13).
 *
 * Plain wp.element (no JSX, no build step), registered as a
 * PluginSidebar. Actions run against the selected block's text
 * (or the whole post when nothing useful is selected); results land
 * in a review panel with explicit Replace / Insert / Copy actions —
 * the copilot never silently overwrites content.
 *
 * Result kinds this script does not know (tasks contributed by an
 * add-on) are handed to the `jovion.copilot.applyResult` filter, where the
 * add-on's own editor script applies them.
 */
(function (wp) {
	'use strict';

	// wp.editor has carried the sidebar slots since WP 6.6; WP 7.2 deprecates
	// the wp.editPost copies. Fall back only for safety.
	var slots = (wp && wp.editor && wp.editor.PluginSidebar) ? wp.editor : (wp && wp.editPost);
	if (!wp || !wp.plugins || !slots || !slots.PluginSidebar) return;

	var el = wp.element.createElement;
	var useState = wp.element.useState;
	var __ = wp.i18n.__;
	var registerPlugin = wp.plugins.registerPlugin;
	var PluginSidebar = slots.PluginSidebar;
	var PluginSidebarMoreMenuItem = slots.PluginSidebarMoreMenuItem;
	var components = wp.components;
	var PanelBody = components.PanelBody;
	var Button = components.Button;
	var SelectControl = components.SelectControl;
	var TextareaControl = components.TextareaControl;
	var Spinner = components.Spinner;
	var Notice = components.Notice;
	var data = wp.data;
	var apiFetch = wp.apiFetch;
	var createBlock = wp.blocks.createBlock;

	var cfg = window.jovionCopilot || { features: [], languages: [] };
	var hooks = wp.hooks;

	// ------------------------------------------------------------------
	// Editor helpers
	// ------------------------------------------------------------------

	function stripTags(html) {
		// DOMParser builds an inert document: nothing in it loads or runs.
		var doc = new DOMParser().parseFromString(html || '', 'text/html');
		return ((doc.body && doc.body.textContent) || '').trim();
	}

	/** Selected text-bearing block, or null. */
	function selectedTextBlock() {
		var block = data.select('core/block-editor').getSelectedBlock();
		if (!block) return null;
		if (block.name === 'core/paragraph' || block.name === 'core/heading') {
			var text = stripTags(block.attributes && block.attributes.content && block.attributes.content.toString ? block.attributes.content.toString() : (block.attributes || {}).content);
			if (text) return { clientId: block.clientId, name: block.name, text: text };
		}
		return null;
	}

	function postPlainText() {
		var blocks = data.select('core/block-editor').getBlocks();
		var parts = [];
		(blocks || []).forEach(function (b) {
			if (b.attributes && typeof b.attributes.content !== 'undefined') {
				var t = stripTags(b.attributes.content && b.attributes.content.toString ? b.attributes.content.toString() : b.attributes.content);
				if (t) parts.push(t);
			}
		});
		return parts.join('\n\n');
	}

	function postTitle() {
		return data.select('core/editor').getEditedPostAttribute('title') || '';
	}

	function replaceBlockText(clientId, text) {
		data.dispatch('core/block-editor').updateBlockAttributes(clientId, { content: text });
	}

	function insertParagraphAfter(clientId, text) {
		var be = data.select('core/block-editor');
		var rootClientId = be.getBlockRootClientId(clientId) || '';
		var index = be.getBlockIndex(clientId, rootClientId) + 1;
		var paras = text.split(/\n{2,}/).filter(function (p) { return p.trim(); });
		var blocks = paras.map(function (p) { return createBlock('core/paragraph', { content: p.trim() }); });
		data.dispatch('core/block-editor').insertBlocks(blocks, index, rootClientId);
	}

	// ------------------------------------------------------------------
	// Sidebar component
	// ------------------------------------------------------------------

	function CopilotSidebar() {
		var s;
		s = useState(false); var busy = s[0], setBusy = s[1];
		s = useState(''); var error = s[0], setError = s[1];
		s = useState(null); var result = s[0], setResult = s[1]; // {kind, value, sourceBlock}
		s = useState('English'); var lang = s[0], setLang = s[1];
		s = useState(''); var notice = s[0], setNotice = s[1];

		function run(feature) {
			if (busy) return;
			var source = selectedTextBlock();
			var text;
			if (feature.kind === 'text' && source) {
				text = source.text;
			} else {
				text = postPlainText();
			}
			if (!text) {
				setError(__('Nothing to work with — select a paragraph or write some content first.', 'jovion-assistant'));
				return;
			}
			setBusy(true); setError(''); setNotice(''); setResult(null);

			apiFetch({
				path: '/jovion-assistant/v1/copilot',
				method: 'POST',
				data: {
					task: feature.id,
					text: text,
					context: { title: postTitle(), language: lang }
				}
			}).then(function (res) {
				setBusy(false);
				if (res && res.error) { setError(res.error); return; }
				handleResult(feature, res, source);
			}).catch(function (err) {
				setBusy(false);
				setError((err && err.message) || __('Request failed.', 'jovion-assistant'));
			});
		}

		function handleResult(feature, res, source) {
			var kind = res.kind || feature.kind;
			var value = res.result;
			switch (kind) {
				case 'titles':
					setResult({ kind: 'titles', value: value });
					break;
				case 'excerpt':
					data.dispatch('core/editor').editPost({ excerpt: value });
					setNotice(__('Excerpt updated.', 'jovion-assistant'));
					break;
				case 'text':
					setResult({ kind: 'text', value: value, sourceBlock: source });
					break;
				default:
					// A kind contributed by an add-on. The filter returns true
					// once a handler has applied the result.
					var ui = { setNotice: setNotice, setError: setError, setResult: setResult };
					var handled = hooks ? hooks.applyFilters('jovion.copilot.applyResult', false, kind, value, ui, source) : false;
					if (!handled) {
						setResult({ kind: 'text', value: String(value), sourceBlock: source });
					}
			}
		}

		// --- render helpers -------------------------------------------

		function featureButton(f) {
			return el(Button, {
				key: f.id,
				className: 'jovion-copilot-action',
				variant: 'secondary',
				disabled: busy,
				onClick: function () { run(f); }
			}, f.label);
		}

		var textActions = cfg.features.filter(function (f) { return f.kind === 'text'; });
		var suggestActions = cfg.features.filter(function (f) { return f.kind !== 'text'; });

		var resultPanel = null;
		if (result && result.kind === 'text') {
			resultPanel = el('div', { className: 'jovion-copilot-result' },
				el(TextareaControl, {
					label: __('Result', 'jovion-assistant'),
					value: result.value,
					rows: 7,
					onChange: function (v) { setResult({ kind: 'text', value: v, sourceBlock: result.sourceBlock }); }
				}),
				el('div', { className: 'jovion-copilot-result-actions' },
					result.sourceBlock ? el(Button, {
						variant: 'primary',
						onClick: function () { replaceBlockText(result.sourceBlock.clientId, result.value); setResult(null); setNotice(__('Block replaced.', 'jovion-assistant')); }
					}, __('Replace block', 'jovion-assistant')) : null,
					result.sourceBlock ? el(Button, {
						variant: 'secondary',
						onClick: function () { insertParagraphAfter(result.sourceBlock.clientId, result.value); setResult(null); setNotice(__('Inserted below.', 'jovion-assistant')); }
					}, __('Insert below', 'jovion-assistant')) : null,
					el(Button, {
						variant: 'secondary',
						onClick: function () {
							if (navigator.clipboard) { navigator.clipboard.writeText(result.value); }
							setNotice(__('Copied to clipboard.', 'jovion-assistant'));
						}
					}, __('Copy', 'jovion-assistant'))
				)
			);
		}
		if (result && result.kind === 'titles') {
			resultPanel = el('div', { className: 'jovion-copilot-result' },
				el('p', { className: 'jovion-copilot-hint' }, __('Click a title to apply it:', 'jovion-assistant')),
				result.value.map(function (t, i) {
					return el(Button, {
						key: 'title-' + i,
						className: 'jovion-copilot-title-option',
						variant: 'secondary',
						onClick: function () {
							data.dispatch('core/editor').editPost({ title: t });
							setResult(null);
							setNotice(__('Title updated.', 'jovion-assistant'));
						}
					}, t);
				})
			);
		}

		return el(wp.element.Fragment, null,
			el(PluginSidebarMoreMenuItem, { target: 'jovion-copilot' }, __('JOVION Copilot', 'jovion-assistant')),
			el(PluginSidebar, { name: 'jovion-copilot', title: __('JOVION Copilot', 'jovion-assistant'), icon: 'superhero' },
				el(PanelBody, { title: __('Text actions', 'jovion-assistant'), initialOpen: true },
					el('p', { className: 'jovion-copilot-hint' }, __('Works on the selected paragraph/heading, or the whole post if nothing is selected.', 'jovion-assistant')),
					el(SelectControl, {
						label: __('Translation language', 'jovion-assistant'),
						value: lang,
						options: (cfg.languages || []).map(function (l) { return { label: l, value: l }; }),
						onChange: setLang
					}),
					el('div', { className: 'jovion-copilot-actions' }, textActions.map(featureButton))
				),
				el(PanelBody, { title: __('One-click suggestions', 'jovion-assistant'), initialOpen: true },
					el('div', { className: 'jovion-copilot-actions' }, suggestActions.map(featureButton))
				),
				busy ? el('div', { className: 'jovion-copilot-busy' }, el(Spinner, null), ' ', __('Thinking…', 'jovion-assistant')) : null,
				error ? el(Notice, { status: 'error', isDismissible: true, onRemove: function () { setError(''); } }, error) : null,
				notice ? el(Notice, { status: 'success', isDismissible: true, onRemove: function () { setNotice(''); } }, notice) : null,
				resultPanel
			)
		);
	}

	registerPlugin('jovion-copilot', { render: CopilotSidebar });
})(window.wp);
