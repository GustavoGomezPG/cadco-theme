/**
 * Card framing dialog (product screen). See inc/cadco-card-framing-admin.php.
 *
 * Everything is drawn on canvases with layout(), the mirror of
 * cadco_card_image_geometry() in inc/cadco-card-image.php, so the stage, the
 * grid preview and the saved card file agree. Change one, change the other.
 */
(function () {
	'use strict';

	var cfg = window.cadcoCardFraming;
	var box = document.querySelector('.cadco-cf-box');
	if (!cfg || !box) return;

	var PAD = Number(cfg.padding), MAXUP = Number(cfg.maxUp), CARD_W = Number(cfg.cardW), CARD_H = Number(cfg.cardH);
	var AR = CARD_W / CARD_H;

	/* ---------- Geometry (mirror of cadco_card_image_geometry) ---------- */

	function layout(it, s, FW, FH) {
		var white = s.bg === 'white';
		var r = white ? it.trim : { x: 0, y: 0, w: it.width, h: it.height };
		var base = white
			? Math.min(FW * (1 - 2 * PAD) / r.w, FH * (1 - 2 * PAD) / r.h, MAXUP * FW / CARD_W)
			: Math.min(FW / r.w, FH / r.h);
		var custom = s.mode === 'custom';
		var k = base * (custom ? s.zoom : 1), sw = r.w * k, sh = r.h * k;
		var fx = custom ? s.fx : 0.5, fy = custom ? s.fy : 0.5;
		function fit(pos, size, F) {
			if (size < F) return Math.max(0, Math.min(F - size, pos));
			return white ? Math.max(F / 2 - size, Math.min(F / 2, pos)) : Math.min(0, Math.max(F - size, pos));
		}
		return { r: r, k: k, sw: sw, sh: sh, left: fit(FW / 2 - fx * sw, sw, FW), top: fit(FH / 2 - fy * sh, sh, FH) };
	}

	function sizeCanvas(cv, w, h) {
		var dpr = window.devicePixelRatio || 1;
		var W = Math.max(1, Math.round(w * dpr)), H = Math.max(1, Math.round(h * dpr));
		if (cv.width !== W || cv.height !== H) { cv.width = W; cv.height = H; }
		var c = cv.getContext('2d');
		c.setTransform(dpr, 0, 0, dpr, 0, 0);
		c.imageSmoothingQuality = 'high';
		return c;
	}

	function drawCard(cv, it, s) {
		var W = 186, H = 116, c = sizeCanvas(cv, W, H);
		c.fillStyle = '#fff'; c.fillRect(0, 0, W, H);
		var L = layout(it, s, W, H);
		c.drawImage(it.img, L.r.x, L.r.y, L.r.w, L.r.h, L.left, L.top, L.sw, L.sh);
	}

	function drawContain(cv, img) {
		var W = 186, H = 116, c = sizeCanvas(cv, W, H);
		c.fillStyle = '#fff'; c.fillRect(0, 0, W, H);
		if (!img || !img.naturalWidth) return;
		var k = Math.min(W / img.naturalWidth, H / img.naturalHeight), w = img.naturalWidth * k, h = img.naturalHeight * k;
		c.drawImage(img, (W - w) / 2, (H - h) / 2, w, h);
	}

	/* ---------- Dialog markup ---------- */

	var ICON_MINUS = '<svg width="14" height="14" viewBox="0 0 16 16" aria-hidden="true"><path d="M3 8h10" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"/></svg>';
	var ICON_PLUS = '<svg width="14" height="14" viewBox="0 0 16 16" aria-hidden="true"><path d="M3 8h10M8 3v10" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"/></svg>';
	var ICON_CENTER = '<svg width="14" height="14" viewBox="0 0 16 16" aria-hidden="true"><circle cx="8" cy="8" r="2.2" fill="currentColor"/><path d="M8 1.5v2.5M8 12v2.5M1.5 8H4M12 8h2.5" stroke="currentColor" stroke-width="1.6" stroke-linecap="round"/></svg>';

	var root = document.createElement('div');
	root.className = 'cadco-cf';
	root.hidden = true;
	root.innerHTML =
		'<section class="cadco-cf__modal" tabindex="-1" role="dialog" aria-modal="true" aria-labelledby="cadco-cf-title">' +
		'<header class="cadco-cf__head"><h2 id="cadco-cf-title">Card framing</h2><span class="cadco-cf__sku" data-r="sku"></span><span class="cadco-cf__name" data-r="name"></span>' +
		'<button type="button" class="cadco-cf__x" data-r="close" aria-label="Close"><svg width="18" height="18" viewBox="0 0 18 18" aria-hidden="true"><path d="M4 4l10 10M14 4L4 14" stroke="currentColor" stroke-width="1.6" stroke-linecap="round"/></svg></button></header>' +
		'<div class="cadco-cf__body"><div class="cadco-cf__work">' +
		'<div class="cadco-cf__stage" data-r="stage" tabindex="0" aria-label="Photo position. Drag, or use the arrow keys to move and plus or minus to zoom.">' +
		'<div class="cadco-cf__cardbg" data-r="cardbg"></div><canvas data-r="photo" aria-hidden="true"></canvas><div class="cadco-cf__frame" data-r="frame"></div>' +
		'<div class="cadco-cf__guide" data-r="guide" aria-hidden="true"></div><div class="cadco-cf__thirds" data-r="thirds" aria-hidden="true"><i></i><i></i><i></i><i></i></div>' +
		'<div class="cadco-cf__msg" data-r="msg" hidden></div></div>' +
		'<div class="cadco-cf__zoom"><button type="button" class="cadco-cf__ib" data-r="zOut" aria-label="Zoom out">' + ICON_MINUS + '</button>' +
		'<input type="range" data-r="zoom" min="100" max="400" value="100" aria-label="Zoom">' +
		'<button type="button" class="cadco-cf__ib" data-r="zIn" aria-label="Zoom in">' + ICON_PLUS + '</button><output data-r="zVal">100%</output>' +
		'<button type="button" class="cadco-cf__ib" data-r="center" aria-label="Center the product" title="Center the product">' + ICON_CENTER + '</button></div>' +
		'<p class="cadco-cf__hint">Drag to move · scroll or +/− to zoom · arrow keys to nudge</p></div>' +
		'<aside class="cadco-cf__side">' +
		'<div class="cadco-cf__grp"><h3>Framing</h3><div class="cadco-cf__seg" role="group" aria-label="Framing mode"><button type="button" data-r="modeAuto" aria-pressed="true">Automatic</button><button type="button" data-r="modeCustom" aria-pressed="false">Custom</button></div><p class="cadco-cf__explain" data-r="explain"></p></div>' +
		'<div class="cadco-cf__grp"><h3>Background</h3><div class="cadco-cf__radios" role="radiogroup" aria-label="Photo background">' +
		'<button type="button" class="cadco-cf__radio" role="radio" data-r="bgWhite" aria-checked="true"><svg viewBox="0 0 30 20" aria-hidden="true"><rect x=".5" y=".5" width="29" height="19" rx="3" fill="#fff" stroke="#a7aaad"/><rect x="5" y="4" width="20" height="12" rx="1" fill="none" stroke="#2271b1" stroke-dasharray="1.5 1.5"/><rect x="10" y="7" width="10" height="6" rx="1" fill="#8c8f94"/></svg>Studio white<small data-r="detWhite"></small></button>' +
		'<button type="button" class="cadco-cf__radio" role="radio" data-r="bgPhoto" aria-checked="false"><svg viewBox="0 0 30 20" aria-hidden="true"><rect x=".5" y=".5" width="29" height="19" rx="3" fill="#b9c6d2" stroke="#a7aaad"/><path d="M1 16l7-6 5 4 6-5 10 7v1a2.5 2.5 0 0 1-2.5 2.5h-23A2.5 2.5 0 0 1 1 17z" fill="#6f8293"/></svg>Photo<small data-r="detPhoto"></small></button>' +
		'</div></div>' +
		'<div class="cadco-cf__grp" data-r="gridGrp"><h3>In the grid</h3><div class="cadco-cf__strip" data-r="strip"></div><p class="cadco-cf__note">Beside its neighbours in the category.</p></div>' +
		'</aside></div>' +
		'<footer class="cadco-cf__foot"><button type="button" class="button-link" data-r="reset">Reset to automatic</button><span class="cadco-cf__error" data-r="error" role="alert"></span><span class="cadco-cf__spacer"></span>' +
		'<button type="button" class="button" data-r="cancel">Cancel</button><button type="button" class="button button-primary" data-r="save" disabled>Save</button></footer>' +
		'</section>';
	document.body.appendChild(root);

	var $ = {};
	root.querySelectorAll('[data-r]').forEach(function (el) { $[el.getAttribute('data-r')] = el; });
	var stage = $.stage;

	/* ---------- State ---------- */

	var it = null;       // { img, width, height, trim, detected, neighbours: [img] }
	var st = null;       // { mode: 'auto'|'custom', bg, zoom, fx, fy }
	var saved = null;
	var busy = false;
	var lastFocus = null;

	function fromServer(f, detected) {
		return {
			mode: f.mode === 'manual' ? 'custom' : 'auto',
			bg: f.background || detected,
			zoom: f.mode === 'manual' ? Number(f.zoom) : 1,
			fx: f.mode === 'manual' ? Number(f.x) : 0.5,
			fy: f.mode === 'manual' ? Number(f.y) : 0.5
		};
	}
	function autoState() { return { mode: 'auto', bg: it.detected, zoom: 1, fx: 0.5, fy: 0.5 }; }
	function same(a, b) {
		if (a.mode !== b.mode || a.bg !== b.bg) return false;
		if (a.mode === 'auto') return true;
		return Math.abs(a.zoom - b.zoom) < 1e-4 && Math.abs(a.fx - b.fx) < 1e-4 && Math.abs(a.fy - b.fy) < 1e-4;
	}

	/* ---------- Drawing ---------- */

	function frameRect() {
		var W = stage.clientWidth, H = stage.clientHeight;
		var fw = W * 0.8, fh = fw / AR;
		if (fh > H * 0.8) { fh = H * 0.8; fw = fh * AR; }
		return { x: (W - fw) / 2, y: (H - fh) / 2, w: fw, h: fh };
	}

	function place(el, x, y, w, h) { el.style.left = x + 'px'; el.style.top = y + 'px'; el.style.width = w + 'px'; el.style.height = h + 'px'; }

	function drawStage() {
		if (!it || !stage.clientWidth) return;
		var f = frameRect(), L = layout(it, st, f.w, f.h);
		place($.frame, f.x, f.y, f.w, f.h);
		place($.cardbg, f.x, f.y, f.w, f.h);
		var c = sizeCanvas($.photo, stage.clientWidth, stage.clientHeight);
		c.clearRect(0, 0, stage.clientWidth, stage.clientHeight);
		// The whole photo, so what lies outside the card shows faintly under the mask.
		c.drawImage(it.img, f.x + L.left - L.r.x * L.k, f.y + L.top - L.r.y * L.k, it.width * L.k, it.height * L.k);
		$.guide.style.opacity = st.bg === 'white' ? 1 : 0;
		place($.guide, f.x + f.w * PAD, f.y + f.h * PAD, f.w * (1 - 2 * PAD), f.h * (1 - 2 * PAD));
		var t = $.thirds.children;
		place(t[0], f.x + f.w / 3, f.y, 1, f.h);
		place(t[1], f.x + 2 * f.w / 3, f.y, 1, f.h);
		place(t[2], f.x, f.y + f.h / 3, f.w, 1);
		place(t[3], f.x, f.y + 2 * f.h / 3, f.w, 1);
	}

	function drawStrip() {
		var cv = $.strip.querySelectorAll('canvas');
		if (!cv.length) return;
		var n = it.neighbours;
		var mine = n.length ? 1 : 0;
		cv.forEach(function (canvas, i) {
			if (i === mine) drawCard(canvas, it, st);
			else drawContain(canvas, n[i < mine ? 0 : i - 1]);
		});
	}

	function sync() {
		$.modeAuto.setAttribute('aria-pressed', String(st.mode === 'auto'));
		$.modeCustom.setAttribute('aria-pressed', String(st.mode === 'custom'));
		$.explain.textContent = st.mode === 'auto'
			? 'Trimmed and centred for you. Updates itself if the photo changes.'
			: 'Your zoom and position are kept for this photo.';
		$.bgWhite.setAttribute('aria-checked', String(st.bg === 'white'));
		$.bgPhoto.setAttribute('aria-checked', String(st.bg === 'photo'));
		$.detWhite.textContent = it.detected === 'white' ? 'detected' : '';
		$.detPhoto.textContent = it.detected === 'photo' ? 'detected' : '';
		var z = Math.round((st.mode === 'auto' ? 1 : st.zoom) * 100);
		$.zoom.value = z; $.zVal.textContent = z + '%';
		$.zOut.disabled = z <= 100; $.zIn.disabled = z >= 400;
		$.save.disabled = busy || same(st, saved);
		$.reset.disabled = busy || same(st, autoState());
	}

	function render() { drawStage(); drawStrip(); sync(); }

	/* ---------- Interaction ---------- */

	function toCustom() { if (st.mode === 'auto') { st.mode = 'custom'; st.zoom = 1; st.fx = 0.5; st.fy = 0.5; } }
	function curZoom() { return st.mode === 'auto' ? 1 : st.zoom; }
	function setZoom(z) { toCustom(); st.zoom = Math.max(1, Math.min(4, z)); clampFocal(); render(); }
	// Keep the stored focal point where the photo actually sits after the edge rules.
	function clampFocal() {
		var f = frameRect(), L = layout(it, st, f.w, f.h);
		st.fx = (f.w / 2 - L.left) / L.sw; st.fy = (f.h / 2 - L.top) / L.sh;
	}

	var drag = null;
	stage.addEventListener('pointerdown', function (e) {
		if (!it || busy) return;
		toCustom(); clampFocal();
		var f = frameRect(), L = layout(it, st, f.w, f.h);
		drag = { x: e.clientX, y: e.clientY, fx: st.fx, fy: st.fy, sw: L.sw, sh: L.sh };
		stage.setPointerCapture(e.pointerId); stage.classList.add('is-dragging'); stage.focus({ preventScroll: true });
	});
	stage.addEventListener('pointermove', function (e) {
		if (!drag) return;
		st.fx = drag.fx - (e.clientX - drag.x) / drag.sw; st.fy = drag.fy - (e.clientY - drag.y) / drag.sh;
		clampFocal(); drawStage();
	});
	function endDrag() { if (!drag) return; drag = null; stage.classList.remove('is-dragging'); render(); }
	stage.addEventListener('pointerup', endDrag);
	stage.addEventListener('pointercancel', endDrag);
	stage.addEventListener('wheel', function (e) {
		if (!it) return;
		e.preventDefault(); setZoom(curZoom() * (e.deltaY < 0 ? 1.06 : 1 / 1.06));
	}, { passive: false });
	stage.addEventListener('keydown', function (e) {
		if (!it) return;
		var s = e.shiftKey ? 0.05 : 0.01;
		var mv = { ArrowLeft: [s, 0], ArrowRight: [-s, 0], ArrowUp: [0, s], ArrowDown: [0, -s] }[e.key];
		if (mv) { e.preventDefault(); toCustom(); st.fx += mv[0]; st.fy += mv[1]; clampFocal(); render(); }
		if (e.key === '+' || e.key === '=') { e.preventDefault(); setZoom(curZoom() + 0.1); }
		if (e.key === '-' || e.key === '_') { e.preventDefault(); setZoom(curZoom() - 0.1); }
	});
	$.zoom.addEventListener('input', function () { setZoom($.zoom.value / 100); });
	$.zIn.addEventListener('click', function () { setZoom(curZoom() + 0.1); });
	$.zOut.addEventListener('click', function () { setZoom(curZoom() - 0.1); });
	$.center.addEventListener('click', function () { toCustom(); st.fx = 0.5; st.fy = 0.5; clampFocal(); render(); });
	$.modeAuto.addEventListener('click', function () { st.mode = 'auto'; render(); });
	$.modeCustom.addEventListener('click', function () { toCustom(); render(); });
	$.bgWhite.addEventListener('click', function () { st.bg = 'white'; if (st.mode === 'custom') clampFocal(); render(); });
	$.bgPhoto.addEventListener('click', function () { st.bg = 'photo'; if (st.mode === 'custom') clampFocal(); render(); });
	$.reset.addEventListener('click', function () { st = autoState(); render(); });

	/* ---------- Server ---------- */

	function post(action, data) {
		var body = new FormData();
		body.append('action', action);
		body.append('nonce', cfg.nonce);
		Object.keys(data).forEach(function (k) { body.append(k, data[k]); });
		return fetch(cfg.ajax, { method: 'POST', body: body, credentials: 'same-origin' })
			.then(function (r) { return r.json().catch(function () { return { success: false }; }); })
			.then(function (j) {
				if (!j || !j.success) throw new Error((j && j.data && j.data.message) || 'Something went wrong. Try again.');
				return j.data;
			});
	}

	function loadImage(src) {
		return new Promise(function (res, rej) {
			if (!src) { res(null); return; }
			var img = new Image();
			img.decoding = 'async';
			img.onload = function () { res(img); };
			img.onerror = function () { rej(new Error('The photo could not be loaded.')); };
			img.src = src;
		});
	}

	function currentAttachment() {
		var input = document.getElementById('_thumbnail_id');
		var v = input ? parseInt(input.value, 10) : NaN;
		return v > 0 ? v : parseInt(box.getAttribute('data-attachment'), 10) || 0;
	}

	function message(text) {
		$.msg.textContent = text || '';
		$.msg.hidden = !text;
	}

	/* ---------- Open / close / save ---------- */

	function open() {
		var id = currentAttachment();
		if (!id) return;
		lastFocus = document.activeElement;
		it = null;
		$.error.textContent = '';
		$.sku.textContent = ''; $.name.textContent = '';
		$.strip.innerHTML = '';
		root.hidden = false;
		stage.classList.add('is-loading');
		var c = sizeCanvas($.photo, stage.clientWidth || 1, stage.clientHeight || 1);
		c.clearRect(0, 0, stage.clientWidth, stage.clientHeight);
		message('Loading the photo…');
		$.save.disabled = true; $.reset.disabled = true;
		$.modal = root.querySelector('.cadco-cf__modal');
		$.modal.focus({ preventScroll: true });

		post('cadco_card_framing_get', { attachment: id, product: box.getAttribute('data-product') })
			.then(function (d) {
				return Promise.all([loadImage(d.src)].concat((d.neighbours || []).map(function (n) { return loadImage(n.src).catch(function () { return null; }); })))
					.then(function (imgs) { return { d: d, imgs: imgs }; });
			})
			.then(function (r) {
				if (root.hidden) return;
				var d = r.d;
				it = { img: r.imgs[0], width: d.width, height: d.height, trim: d.trim, detected: d.detected, neighbours: r.imgs.slice(1) };
				box.setAttribute('data-attachment', String(id));
				saved = fromServer(d.framing, d.detected);
				st = Object.assign({}, saved);
				$.sku.textContent = d.sku || '';
				$.name.textContent = d.name || '';
				var n = it.neighbours.length;
				$.strip.innerHTML = n ? '<figure><canvas></canvas></figure><figure class="is-this"><canvas></canvas></figure>' + (n > 1 ? '<figure><canvas></canvas></figure>' : '')
					: '<figure class="is-this"><canvas></canvas></figure>';
				$.gridGrp.querySelector('.cadco-cf__note').textContent = n ? 'Beside its neighbours in the category.' : 'As it shows in a product card.';
				stage.classList.remove('is-loading');
				message('');
				render();
			})
			.catch(function (err) {
				stage.classList.remove('is-loading');
				message(err.message);
			});
	}

	function close() {
		root.hidden = true;
		drag = null;
		if (lastFocus && lastFocus.focus) lastFocus.focus({ preventScroll: true });
	}

	function updateBox(url, custom) {
		var img = box.querySelector('.cadco-cf-box__thumb img');
		if (img && url) img.src = url;
		box.querySelector('.cadco-cf-dot').classList.toggle('is-custom', !!custom);
		box.querySelector('[data-cf-status]').textContent = custom ? 'Custom framing' : 'Automatic';
		box.querySelector('[data-cf-reset]').hidden = !custom;
	}

	function send(attachment, s) {
		return post('cadco_card_framing_save', {
			attachment: attachment,
			framing: JSON.stringify({ mode: s.mode === 'custom' ? 'manual' : 'auto', zoom: s.zoom, x: s.fx, y: s.fy, background: s.bg || '' })
		});
	}

	$.save.addEventListener('click', function () {
		if (!it || busy) return;
		busy = true; sync();
		$.save.textContent = 'Saving…';
		$.error.textContent = '';
		send(currentAttachment(), st)
			.then(function (d) { updateBox(d.url, d.custom); close(); })
			.catch(function (err) { $.error.textContent = err.message; })
			.then(function () { busy = false; $.save.textContent = 'Save'; if (it) sync(); });
	});

	$.close.addEventListener('click', close);
	$.cancel.addEventListener('click', close);
	root.addEventListener('mousedown', function (e) { if (e.target === root) close(); });
	document.addEventListener('keydown', function (e) { if (e.key === 'Escape' && !root.hidden) { e.preventDefault(); close(); } });
	// Keep Tab inside the dialog while it is open.
	root.addEventListener('keydown', function (e) {
		if (e.key !== 'Tab') return;
		var f = Array.prototype.filter.call(root.querySelectorAll('button, input, [tabindex="0"]'), function (el) { return !el.disabled && el.offsetParent !== null; });
		if (!f.length) return;
		if (e.shiftKey && document.activeElement === f[0]) { e.preventDefault(); f[f.length - 1].focus(); }
		else if (!e.shiftKey && document.activeElement === f[f.length - 1]) { e.preventDefault(); f[0].focus(); }
	});

	box.addEventListener('click', function (e) {
		if (e.target.closest('[data-cf-open]')) { e.preventDefault(); open(); }
		var reset = e.target.closest('[data-cf-reset]');
		if (reset) {
			e.preventDefault();
			reset.disabled = true;
			send(currentAttachment(), { mode: 'auto', bg: '', zoom: 1, fx: 0.5, fy: 0.5 })
				.then(function (d) { updateBox(d.url, d.custom); })
				.catch(function (err) { window.console && console.error(err); })
				.then(function () { reset.disabled = false; });
		}
	});

	if (window.ResizeObserver) new ResizeObserver(function () { if (it && !root.hidden) drawStage(); }).observe(stage);
})();
