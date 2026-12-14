"""Arma copayapu-instalador.zip para subirlo a un WordPress en hosting compartido.

El paquete contiene el plugin instalador, los scripts de setup/, las imágenes de assets/
y los plugins propios de plugins/ (recomendador y marketing social) dentro de incluidos/.

Uso:  python empaquetar_instalador.py [carpeta_destino]
"""
import pathlib
import sys
import zipfile

root = pathlib.Path(__file__).parent
dest = pathlib.Path(sys.argv[1]) if len(sys.argv) > 1 else root / 'dist'
dest.mkdir(parents=True, exist_ok=True)
out = dest / 'copayapu-instalador.zip'
base = 'copayapu-instalador/'

with zipfile.ZipFile(out, 'w', zipfile.ZIP_DEFLATED) as z:
    z.write(root / 'plugins/copayapu-instalador/copayapu-instalador.php', base + 'copayapu-instalador.php')
    for php in sorted((root / 'setup').glob('*.php')):
        if php.name == '06-playground.php':
            continue  # exclusivo de WordPress Playground
        z.write(php, base + 'datos/setup/' + php.name)
    for png in sorted((root / 'assets').glob('*.png')):
        z.write(png, base + 'datos/assets/' + png.name)
    for plugin in sorted(p for p in (root / 'plugins').iterdir() if p.is_dir() and p.name != 'copayapu-instalador'):
        for f in sorted(plugin.rglob('*')):
            if f.is_file() and not f.name.startswith('.'):
                z.write(f, base + 'incluidos/' + plugin.name + '/' + f.relative_to(plugin).as_posix())

with zipfile.ZipFile(out) as z:
    names = z.namelist()
print(out, f'{out.stat().st_size / 1024:.0f} KB', len(names), 'archivos')
for n in names:
    if n.count('/') <= 2:
        print(' ', n)
