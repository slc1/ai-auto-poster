/* AI Auto Poster box of the post editor: queue a featured image and follow its progress. */
(function () {
	'use strict';

	var box = document.getElementById('gap-post-image');
	if (!box || typeof GAP_POST_IMAGE === 'undefined') { return; }

	var C = GAP_POST_IMAGE;
	var postId = box.getAttribute('data-post');
	var statusEl = box.querySelector('.gap-post-image-status');
	var btn = box.querySelector('.gap-post-image-btn');
	var spinner = box.querySelector('.spinner');
	var state = C.status || { state: 'idle', text: '' };
	var timer = null;

	function blockEditor() {
		return window.wp && wp.data && wp.data.select('core/editor') ? wp.data : null;
	}

	/** Featured image currently shown in the editor, which may differ from the saved post. */
	function editorThumb() {
		var data = blockEditor();
		if (data) {
			return parseInt(data.select('core/editor').getEditedPostAttribute('featured_media'), 10) || 0;
		}
		var input = document.getElementById('_thumbnail_id');
		return input ? Math.max(0, parseInt(input.value, 10) || 0) : 0;
	}

	function currentPostId() {
		var data = blockEditor();
		if (data) { return data.select('core/editor').getCurrentPostId(); }
		var input = document.getElementById('post_ID');
		return input ? input.value : postId;
	}

	/**
	 * Puts the generated image into the editor. Without this a later "Update" would save the
	 * editor's empty featured image over the one set in the background.
	 */
	function applyThumb(s) {
		if (!s.thumb || editorThumb() === s.thumb) { return; }
		var data = blockEditor();
		if (data) {
			data.dispatch('core/editor').editPost({ featured_media: s.thumb });
			return;
		}
		var input = document.getElementById('_thumbnail_id');
		var inside = document.querySelector('#postimagediv .inside');
		if (input) { input.value = s.thumb; }
		if (inside && s.html) { inside.innerHTML = s.html; }
	}

	function render() {
		var busy = state.state === 'queued' || state.state === 'running';
		var hasThumb = editorThumb() > 0;
		var text = state.text;
		if (!busy && state.state !== 'failed') {
			text = hasThumb ? C.i18n.hasImage : C.i18n.noImage;
		}
		statusEl.textContent = text || '';
		statusEl.className = 'gap-post-image-status' + (state.state === 'failed' ? ' gap-err' : '');
		btn.textContent = hasThumb ? C.i18n.regenerate : C.i18n.generate;
		btn.hidden = busy;
		spinner.classList.toggle('is-active', busy);
	}

	function request(action, extra) {
		var fd = new FormData();
		fd.append('action', action);
		fd.append('nonce', C.nonce);
		fd.append('post', currentPostId());
		Object.keys(extra || {}).forEach(function (k) { fd.append(k, extra[k]); });
		return fetch(C.ajax, { method: 'POST', body: fd, credentials: 'same-origin' })
			.then(function (r) { return r.json(); })
			.then(function (json) {
				if (!json || !json.success) {
					throw new Error((json && json.data && json.data.message) || 'HTTP error');
				}
				return json.data;
			});
	}

	function update(s) {
		state = s;
		if (s.state === 'done') { applyThumb(s); }
		render();
		schedule();
	}

	function schedule() {
		clearTimeout(timer);
		if (state.state === 'queued' || state.state === 'running') {
			timer = setTimeout(poll, 5000);
		}
	}

	function poll() {
		request('gap_post_image_status')
			.then(update)
			.catch(function () { timer = setTimeout(poll, 15000); });
	}

	btn.addEventListener('click', function () {
		var replace = editorThumb() > 0;
		if (replace && !window.confirm(C.i18n.confirm)) { return; }
		btn.disabled = true;
		request('gap_post_image', { replace: replace ? 1 : 0 })
			.then(update)
			.catch(function (err) {
				state = { state: 'failed', text: C.i18n.error.replace('%s', err.message) };
				render();
			})
			.finally(function () { btn.disabled = false; });
	});

	// The featured image can be removed or replaced in the editor at any time.
	var data = blockEditor();
	if (data) {
		var last = editorThumb();
		data.subscribe(function () {
			var now = editorThumb();
			if (now !== last) { last = now; render(); }
		});
	} else {
		setInterval(render, 2000);
	}

	render();
	schedule();
})();
