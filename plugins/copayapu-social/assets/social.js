/* Copayapu Social: copiar enlace, compartir nativo y contador anónimo de clics. */
(function () {
	'use strict';
	var cfg = window.cpySocial || {};

	function registrar(red, contexto) {
		if (!cfg.ajax || !red || !contexto) { return; }
		try {
			var datos = new FormData();
			datos.append('action', 'cpy_social_clic');
			datos.append('red', red);
			datos.append('contexto', contexto);
			if (navigator.sendBeacon) {
				navigator.sendBeacon(cfg.ajax, datos);
			} else if (window.fetch) {
				fetch(cfg.ajax, { method: 'POST', body: datos, credentials: 'same-origin', keepalive: true });
			}
		} catch (e) { /* sin efecto en la navegación */ }
	}

	function copiar(texto) {
		if (navigator.clipboard && window.isSecureContext) {
			return navigator.clipboard.writeText(texto);
		}
		return new Promise(function (ok, error) {
			var area = document.createElement('textarea');
			area.value = texto;
			area.setAttribute('readonly', '');
			area.style.position = 'fixed';
			area.style.opacity = '0';
			document.body.appendChild(area);
			area.select();
			try { document.execCommand('copy') ? ok() : error(); } catch (e) { error(e); }
			document.body.removeChild(area);
		});
	}

	function avisar(boton, texto) {
		var span = boton.querySelector('span');
		if (!span) { return; }
		var antes = span.textContent;
		span.textContent = texto;
		boton.classList.add('is-ok');
		setTimeout(function () { span.textContent = antes; boton.classList.remove('is-ok'); }, 2000);
	}

	document.addEventListener('click', function (e) {
		var boton = e.target.closest ? e.target.closest('[data-cpy-red]') : null;
		if (!boton) { return; }
		var red = boton.getAttribute('data-cpy-red');
		var caja = boton.closest('[data-cpy-share]');
		var contexto = caja ? caja.getAttribute('data-contexto') : boton.getAttribute('data-contexto');

		if (red === 'copia') {
			e.preventDefault();
			copiar(boton.getAttribute('data-url')).then(function () {
				avisar(boton, cfg.copiado || '¡Copiado!');
			}, function () {
				window.prompt('Copia este enlace:', boton.getAttribute('data-url'));
			});
		} else if (red === 'nativo') {
			e.preventDefault();
			if (navigator.share) {
				navigator.share({ title: document.title, text: boton.getAttribute('data-texto') || '', url: boton.getAttribute('data-url') }).catch(function () {});
			}
		}
		registrar(red, contexto);
	});

	if (navigator.share) {
		document.querySelectorAll('.cpy-share--nativo').forEach(function (b) { b.hidden = false; });
	}
})();
