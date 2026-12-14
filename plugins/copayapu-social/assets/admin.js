/* Copayapu Social: generador de enlaces de campaña en el panel. */
(function () {
	'use strict';
	function copiar(texto, boton) {
		var hecho = function () {
			var antes = boton.textContent;
			boton.textContent = '¡Copiado!';
			setTimeout(function () { boton.textContent = antes; }, 1500);
		};
		if (navigator.clipboard && window.isSecureContext) {
			navigator.clipboard.writeText(texto).then(hecho);
		} else {
			window.prompt('Copia este enlace:', texto);
		}
	}

	var gen = document.querySelector('[data-cpy-gen]');
	if (gen) {
		var salida = gen.querySelector('[data-salida]');
		var probar = gen.querySelector('[data-probar]');
		var armar = function () {
			var campos = {};
			gen.querySelectorAll('[data-k]').forEach(function (el) { campos[el.getAttribute('data-k')] = el.value.trim(); });
			var url;
			try { url = new URL(campos.url || '/', window.location.origin); } catch (e) { salida.value = 'URL de destino no válida'; return; }
			['utm_source', 'utm_medium', 'utm_campaign', 'utm_content', 'cupon'].forEach(function (k) {
				var v = (campos[k] || '').toLowerCase().replace(/\s+/g, '_');
				if (k === 'cupon') { v = (campos[k] || '').toUpperCase(); }
				if (v) { url.searchParams.set(k, v); } else { url.searchParams.delete(k); }
			});
			salida.value = url.toString();
			probar.href = url.toString();
		};
		gen.addEventListener('input', armar);
		gen.addEventListener('change', armar);
		gen.querySelector('[data-copiar]').addEventListener('click', function (e) { copiar(salida.value, e.currentTarget); });
		armar();
	}

	document.querySelectorAll('[data-copiar-texto]').forEach(function (b) {
		b.addEventListener('click', function () { copiar(b.getAttribute('data-copiar-texto'), b); });
	});
})();
