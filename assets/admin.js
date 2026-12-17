(function () {
	'use strict';

	var $ = function (sel, root) { return (root || document).querySelector(sel); };
	var T = GAP.i18n;

	// Minimal sprintf for the strings in GAP.i18n: %s, %d, %1$s-style positions and %%.
	function fmt(str) {
		var args = Array.prototype.slice.call(arguments, 1);
		var i = 0;
		return str.replace(/%(?:(\d+)\$)?([sd%])/g, function (m, pos, type) {
			if (type === '%') { return '%'; }
			var v = pos ? args[pos - 1] : args[i++];
			return type === 'd' ? String(parseInt(v, 10)) : String(v);
		});
	}
	var $$ = function (sel, root) { return Array.prototype.slice.call((root || document).querySelectorAll(sel)); };

	function post(action, data) {
		var fd = new FormData();
		fd.append('action', action);
		fd.append('nonce', GAP.nonce);
		Object.keys(data || {}).forEach(function (k) {
			var v = data[k];
			if (Array.isArray(v)) {
				v.forEach(function (x) { fd.append(k + '[]', x); });
			} else if (v !== undefined && v !== null) {
				fd.append(k, v);
			}
		});
		return fetch(GAP.ajax, { method: 'POST', body: fd, credentials: 'same-origin' })
			.then(function (r) {
				return r.text().then(function (t) {
					var json;
					try { json = JSON.parse(t); } catch (e) {
						throw new Error('HTTP ' + r.status + ': ' + (t ? t.replace(/<[^>]+>/g, ' ').trim().slice(0, 300) : T.emptyResponse));
					}
					if (!json.success) {
						throw new Error((json.data && json.data.message) || T.unknownError);
					}
					return json.data;
				});
			});
	}

	function el(tag, attrs, text) {
		var node = document.createElement(tag);
		Object.keys(attrs || {}).forEach(function (k) { node.setAttribute(k, attrs[k]); });
		if (text !== undefined) { node.textContent = text; }
		return node;
	}

	function langName(slug) {
		return (GAP.languages && GAP.languages[slug] && GAP.languages[slug].name) || slug || T.article;
	}

	/* ---------- Task form: fields of the chosen task type ---------- */

	var taskForm = $('#gap-task-form');
	if (taskForm) {
		var checkedValue = function (name) {
			var r = $('input[name="' + name + '"]:checked', taskForm);
			return r ? r.value : '';
		};
		var syncTaskForm = function () {
			var type = checkedValue('task_type') || 'generate';
			var fb = type === 'facebook';
			var via = checkedValue('fb_via') || 'graph';
			var show = {
				generate: !fb,
				facebook: fb,
				graph: fb && via === 'graph',
				rss: fb && via === 'rss',
				'ai-text': !fb || checkedValue('fb_text') === 'rewrite'
			};
			$$('[data-gap-show]', taskForm).forEach(function (node) {
				node.hidden = !show[node.getAttribute('data-gap-show')];
			});
			var keywords = $('#gap-keywords', taskForm);
			if (keywords) { keywords.required = !fb; }
			var prompt = $('#gap-prompt', taskForm);
			if (prompt) { prompt.placeholder = prompt.getAttribute('data-placeholder-' + type) || ''; }
		};
		taskForm.addEventListener('change', function (e) {
			var name = e.target && e.target.name;
			if (name === 'task_type' && e.target.value === 'facebook' && taskForm.getAttribute('data-new') === '1') {
				// A new page post should not wait a day: check every 30 minutes unless chosen otherwise.
				var rec = $('select[name="recurrence"]', taskForm);
				if (rec && rec.value === 'daily') { rec.value = 'gap_30min'; }
			}
			if (name === 'task_type' || name === 'fb_via' || name === 'fb_text') { syncTaskForm(); }
		});
		syncTaskForm();
	}

	/* ---------- Settings: connection check ---------- */

	var check = $('#gap-check');
	if (check) {
		check.addEventListener('click', function () {
			var spinner = $('#gap-check-spinner');
			var out = $('#gap-check-result');
			var key = $('#gap-key');
			spinner.classList.add('is-active');
			out.textContent = '';
			post('gap_models', { api_key: key ? key.value : '' })
				.then(function (d) {
					var list = $('#gap-models');
					list.innerHTML = '';
					d.models.forEach(function (m) { list.appendChild(el('option', { value: m })); });
					out.className = 'gap-ok';
					out.textContent = fmt(T.connectionOk, d.models.join(', ') || '—');
				})
				.catch(function (e) {
					out.className = 'gap-err';
					out.textContent = e.message;
				})
				.finally(function () { spinner.classList.remove('is-active'); });
		});
	}

	/* ---------- Settings: image provider rows ---------- */

	var imgRadios = $$('input[name="image_provider"]');
	function toggleImageRows() {
		var sel = imgRadios.filter(function (r) { return r.checked; })[0];
		var val = sel ? sel.value : 'none';
		$$('.gap-img').forEach(function (row) {
			row.hidden = !row.classList.contains('gap-img-' + val);
		});
	}
	imgRadios.forEach(function (r) { r.addEventListener('change', toggleImageRows); });
	if (imgRadios.length) { toggleImageRows(); }

	/* ---------- Test generation ---------- */

	var form = $('#gap-test-form');
	// Log page: refresh the "In progress" block while something is queued or running, and reload
	// the page once it empties so the finished jobs' log entries show up.
	var jobs = $('#gap-jobs');
	if (jobs) {
		var jobCount = function () {
			var box = $('.gap-jobs', jobs);
			return box ? parseInt(box.getAttribute('data-count'), 10) || 0 : 0;
		};
		var pollJobs = function () {
			post('gap_jobs', {})
				.then(function (d) {
					var before = jobCount();
					jobs.innerHTML = d.html;
					if (before > 0 && jobCount() === 0) {
						window.location.reload();
						return;
					}
					if (jobCount() > 0) { setTimeout(pollJobs, 10000); }
				})
				.catch(function () { setTimeout(pollJobs, 30000); });
		};
		if (jobCount() > 0) { setTimeout(pollJobs, 10000); }

		// "Run now": the request runs the job and returns when it is done; polling shows the progress.
		jobs.addEventListener('click', function (e) {
			var btn = e.target.closest('.gap-run-now');
			if (!btn) { return; }
			btn.disabled = true;
			btn.textContent = T.starting;
			post('gap_run_now', { type: btn.getAttribute('data-type'), id: btn.getAttribute('data-id') })
				.then(function () { window.location.reload(); })
				.catch(function (err) {
					// A proxy timeout cuts the request, but the job keeps running on the server.
					if (/^HTTP 5/.test(err.message)) { return; }
					window.alert(err.message);
					window.location.reload();
				});
			setTimeout(pollJobs, 3000);
		});
	}

	if (!form) { return; }

	var state = null;

	function step(text, cls) {
		var li = el('li', { 'class': cls || 'gap-running' }, text);
		$('#gap-test-progress').appendChild(li);
		return {
			done: function (t, c) { li.textContent = t; li.className = c || 'gap-done'; }
		};
	}

	function applyTask(id) {
		var t = GAP.tasks[id];
		if (!t) { return; }
		$('#gap-test-prompt').value = t.prompt || GAP.masterPrompt;
		$('#gap-test-keywords').value = t.keywords;
		$('#gap-test-chars').value = t.chars;
		$('#gap-test-image').checked = !!t.image;
		$$('input[name="languages[]"]', form).forEach(function (cb) {
			cb.checked = t.languages.indexOf(cb.value) !== -1;
		});
		var cat = $('#gap-test-category');
		if (cat && t.category) { cat.value = String(t.category); }
	}

	var taskSelect = $('#gap-test-task');
	taskSelect.addEventListener('change', function () {
		if (taskSelect.value) { applyTask(taskSelect.value); }
	});
	if (taskSelect.value) { applyTask(taskSelect.value); }

	function addTab(article, target) {
		var tabs = $('#gap-test-tabs');
		var box = $('#gap-test-articles');
		var id = 'gap-art-' + (article.lang || 'main');

		var tab = el('a', { href: '#', 'class': 'nav-tab', 'data-target': id }, langName(article.lang));
		tab.addEventListener('click', function (e) {
			e.preventDefault();
			$$('.nav-tab', tabs).forEach(function (t) { t.classList.remove('nav-tab-active'); });
			$$('.gap-article', box).forEach(function (a) { a.hidden = true; });
			tab.classList.add('nav-tab-active');
			$('#' + id).hidden = false;
		});
		tabs.appendChild(tab);

		var wrap = el('div', { 'class': 'gap-article', id: id });
		wrap.hidden = tabs.children.length > 1;
		if (tabs.children.length === 1) { tab.classList.add('nav-tab-active'); }

		var meta = el('table', { 'class': 'widefat gap-meta' });
		var lengthText = fmt(T.charsCount, article.length) + (target ? ' ' + fmt(T.charsTarget, target, Math.round(article.length / target * 100)) : '');
		[
			[T.title, article.title],
			[T.length, lengthText],
			[T.excerpt, article.excerpt],
			[T.metaDescription, article.meta_description + ' (' + article.meta_description.length + ')'],
			[T.focusKeyword, article.focus_keyword],
			[T.tags, (article.tags || []).join(', ')],
			[T.tokens, article.usage && article.usage.total_tokens ? String(article.usage.total_tokens) : '—']
		].forEach(function (row) {
			var tr = el('tr');
			tr.appendChild(el('th', {}, row[0]));
			tr.appendChild(el('td', {}, row[1] || '—'));
			meta.appendChild(tr);
		});
		wrap.appendChild(meta);

		wrap.appendChild(el('h1', { 'class': 'gap-preview-title' }, article.title));
		var content = el('div', { 'class': 'gap-preview' });
		// Content is sanitized server-side with wp_kses_post().
		content.innerHTML = article.content;
		wrap.appendChild(content);

		var raw = el('details');
		raw.appendChild(el('summary', {}, 'HTML'));
		raw.appendChild(el('pre', { 'class': 'gap-raw' }, article.content));
		wrap.appendChild(raw);

		box.appendChild(wrap);
	}

	form.addEventListener('submit', function (e) {
		e.preventDefault();
		var btn = $('#gap-test-run');
		var spinner = $('#gap-test-spinner');
		btn.disabled = true;
		spinner.classList.add('is-active');
		$('#gap-test-progress').innerHTML = '';
		$('#gap-test-tabs').innerHTML = '';
		$('#gap-test-articles').innerHTML = '';
		$('#gap-test-saved').innerHTML = '';
		$('#gap-test-image-box').hidden = true;
		$('#gap-test-image-box').innerHTML = '';
		$('#gap-test-result').hidden = true;
		$('#gap-test-save').disabled = false;

		var langs = $$('input[name="languages[]"]:checked', form).map(function (cb) { return cb.value; });
		var s = step(T.generating);

		post('gap_test_text', {
			prompt: $('#gap-test-prompt').value,
			keywords: $('#gap-test-keywords').value,
			chars: $('#gap-test-chars').value,
			image: ($('#gap-test-image').checked && !$('#gap-test-image').disabled) ? 1 : '',
			languages: langs
		}).then(function (d) {
			state = d;
			s.done(fmt(T.articleDone, langName(d.primary), d.seconds));
			$('#gap-test-result').hidden = false;
			addTab(d.article, d.target);

			var chain = Promise.resolve();
			d.pending.forEach(function (lang) {
				chain = chain.then(function () {
					var ts = step(fmt(T.translating, langName(lang)));
					return post('gap_test_translate', { token: d.token, lang: lang })
						.then(function (r) {
							ts.done(fmt(T.translateDone, langName(lang), r.seconds));
							addTab(r.article, 0);
						})
						.catch(function (err) { ts.done(fmt(T.translateFailed, langName(lang), err.message), 'gap-failed'); });
				});
			});
			if (d.image) {
				chain = chain.then(function () {
					var is = step(T.imageGenerating);
					return post('gap_test_image', { token: d.token })
						.then(function (r) {
							is.done(fmt(T.imageDone, r.seconds));
							var box = $('#gap-test-image-box');
							box.appendChild(el('img', { src: r.src, alt: '' }));
							box.appendChild(el('p', { 'class': 'description' }, fmt(T.imagePrompt, r.prompt)));
							box.hidden = false;
						})
						.catch(function (err) { is.done(fmt(T.imageFailed, err.message), 'gap-failed'); });
				});
			}
			return chain;
		}).catch(function (err) {
			s.done(fmt(T.error, err.message), 'gap-failed');
		}).finally(function () {
			btn.disabled = false;
			spinner.classList.remove('is-active');
		});
	});

	$('#gap-test-save').addEventListener('click', function () {
		if (!state) { return; }
		var btn = this;
		var spinner = $('#gap-test-save-spinner');
		var out = $('#gap-test-saved');
		btn.disabled = true;
		spinner.classList.add('is-active');
		out.innerHTML = '';
		post('gap_test_save', { token: state.token, category: $('#gap-test-category').value })
			.then(function (d) {
				var ul = el('ul');
				d.links.forEach(function (l) {
					var li = el('li');
					li.appendChild(document.createTextNode((l.lang ? langName(l.lang) + ': ' : '')));
					li.appendChild(el('a', { href: l.edit, target: '_blank' }, l.title));
					ul.appendChild(li);
				});
				out.appendChild(el('p', { 'class': 'gap-ok' }, T.savedDrafts));
				out.appendChild(ul);
				(d.warnings || []).forEach(function (w) { out.appendChild(el('p', { 'class': 'gap-err' }, w)); });
				state = null;
			})
			.catch(function (err) {
				out.appendChild(el('p', { 'class': 'gap-err' }, err.message));
				btn.disabled = false;
			})
			.finally(function () { spinner.classList.remove('is-active'); });
	});
})();
