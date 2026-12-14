"""Genera data/historial-simulado.json: historial simulado de entrenamiento para el recomendador.

Copayapu es un negocio ficticio y no tiene ventas reales, por lo que el modelo se entrena con
canastas simuladas a partir de seis segmentos de clientes definidos en el informe (Evaluación 3),
más los pedidos reales que se hagan en la tienda. Cada canasta es un conjunto de SKU.

Uso:  python generar_historial.py
"""
import json
import pathlib
import random

SEMILLA = 2026
TOTAL = 150

# segmento: (probabilidad del segmento, [(sku, probabilidad de incluirlo), ...], grupos excluyentes)
SEGMENTOS = {
    'Despensa gourmet': (0.23, [('ACEITE500', 0.75), ('ACEITE1L', 0.38), ('ACEITUNAS', 0.60), ('SAL', 0.50),
                                ('PASAS', 0.12), ('MIEL', 0.12)], [('ACEITE500', 'ACEITE1L')]),
    'Colación y repostería': (0.22, [('PASAS', 0.75), ('PASASM', 0.40), ('NUECES', 0.70), ('MIEL', 0.35),
                                     ('CHANAR', 0.12)], []),
    'Dulces nativos': (0.15, [('CHANAR', 0.80), ('ARROPE', 0.65), ('MIEL', 0.55), ('PASAS', 0.18)], []),
    'Regalo tradicional': (0.15, [('PAJARETE', 0.85), ('PASAS', 0.45), ('NUECES', 0.40), ('COBRE', 0.35),
                                  ('ARROPE', 0.20)], []),
    'Canasta de regalo': (0.15, [('CVALLE', 0.50), ('CFLORIDO', 0.65), ('COBRE', 0.45), ('PAJARETE', 0.20),
                                 ('MIEL', 0.12)], [('CVALLE', 'CFLORIDO')]),
    'Regalo corporativo': (0.10, [('CFAENA', 0.90), ('COBRE', 0.40), ('CVALLE', 0.25)], []),
}


def canasta(rng, items, excluyentes):
    for _ in range(50):
        elegidos = [sku for sku, p in items if rng.random() < p]
        for a, b in excluyentes:
            if a in elegidos and b in elegidos:
                elegidos.remove(rng.choice([a, b]))
        if len(elegidos) >= 2 or (len(elegidos) == 1 and rng.random() < 0.15):
            return elegidos
    return [items[0][0]]


def main():
    rng = random.Random(SEMILLA)
    nombres = list(SEGMENTOS)
    pesos = [SEGMENTOS[n][0] for n in nombres]
    canastas = []
    for i in range(1, TOTAL + 1):
        seg = rng.choices(nombres, weights=pesos)[0]
        _, items, excl = SEGMENTOS[seg]
        canastas.append({'id': f'S{i:03d}', 'segmento': seg,
                         'items': ['CPY-' + s for s in canasta(rng, items, excl)]})
    datos = {
        'nombre': 'Historial simulado de entrenamiento',
        'descripcion': ('Canastas simuladas para entrenar el recomendador de Copayapu (negocio ficticio, '
                        'sin ventas reales). Se generan con semilla fija a partir de seis segmentos de clientes. '
                        'El modelo las combina con los pedidos reales de la tienda y se pueden desactivar '
                        'desde WooCommerce > Recomendador.'),
        'semilla': SEMILLA,
        'segmentos': {n: SEGMENTOS[n][0] for n in nombres},
        'canastas': canastas,
    }
    out = pathlib.Path(__file__).with_name('historial-simulado.json')
    out.write_text(json.dumps(datos, ensure_ascii=False, indent=1), encoding='utf-8')
    print(out, len(canastas), 'canastas')


if __name__ == '__main__':
    main()
