"""Manifiesto experimental «Matemática CAT DEMO» y serialización canónica de parametros_hash.

Los parámetros son SIMULADOS (experimental=true, calibrado=false) y coinciden con los publicados en Laravel
(instrumento MAT-CAT-DEMO-v1, parametros_version simulados-demo-v1). Son deterministas por fórmula, sin azar.
El JSON del manifiesto es el artefacto entregable; el generador solo permite reproducirlo y verificarlo.

parametros_hash identifica ÚNICAMENTE los parámetros psicométricos. NO es la huella del contenido del instrumento
(enunciados, alternativas, claves) que calcula Laravel y que viaja en banco.banco_version.
"""
import argparse
import hashlib
import json
import sys
from pathlib import Path

MANIFEST_PATH = Path(__file__).resolve().parents[1] / 'data' / 'bancos' / 'laravel_mat_demo_v1.json'
BANCO_ID = 'MAT-CAT-DEMO-v1'
PARAMETROS_VERSION = 'simulados-demo-v1'
IDS = list(range(1, 17))
C_FIXED = 0.15
DECIMALS = 6


def parameters(id_preg):
    """a = 1.0 + ((id_preg - 1) % 4) * 0.2 ; b = -2 + (id_preg - 1) * 4 / 15 ; c = 0.15. a, b redondeados a 6 decimales."""
    return {
        'id_preg': id_preg,
        'a': round(1.0 + ((id_preg - 1) % 4) * 0.2, DECIMALS),
        'b': round(-2 + (id_preg - 1) * 4 / 15, DECIMALS),
        'c': C_FIXED,
    }


def fixed6(value):
    """Decimal fijo con 6 decimales, punto decimal y sin «-0.000000»."""
    text = f'{float(value):.{DECIMALS}f}'
    return text[1:] if text == '-0.000000' else text


def canonical_string(parametros_version, d, experimental, calibrado, items):
    """Cadena canónica: JSON sin espacios, claves en orden ASCII (D, calibrado, experimental, items, parametros_version),
    ítems por id_preg ascendente con claves a, b, c, id_preg; a/b/c como cadenas de 6 decimales; id_preg y D enteros;
    booleanos true/false. No incluye banco_id, banco_version ni metadatos."""
    rows = ','.join(
        '{"a":%s,"b":%s,"c":%s,"id_preg":%d}' % (json.dumps(fixed6(i['a'])), json.dumps(fixed6(i['b'])), json.dumps(fixed6(i['c'])), int(i['id_preg']))
        for i in sorted(items, key=lambda i: int(i['id_preg']))
    )
    return '{"D":%d,"calibrado":%s,"experimental":%s,"items":[%s],"parametros_version":%s}' % (
        int(d), 'true' if calibrado else 'false', 'true' if experimental else 'false', rows, json.dumps(parametros_version, ensure_ascii=False))


def params_hash(parametros_version, d, experimental, calibrado, items):
    return hashlib.sha256(canonical_string(parametros_version, d, experimental, calibrado, items).encode('utf-8')).hexdigest()


def build_manifest():
    items = [parameters(i) for i in IDS]
    return {
        'manifest_version': 2,
        'banco_id': BANCO_ID,
        'parametros_version': PARAMETROS_VERSION,
        'instrumento': 'Matemática CAT DEMO',
        'experimental': True,
        'calibrado': False,
        'D': 1,
        'origen': 'simulado',
        'advertencia': 'Parámetros simulados de demostración, sin calibración ni respaldo empírico. No usar theta como decisión académica.',
        'metodo': {
            'a': 'a = 1.0 + ((id_preg - 1) % 4) * 0.2',
            'b': 'b = -2 + (id_preg - 1) * 4 / 15',
            'c': 'c = 0.15 fijo',
            'precision': 'IEEE-754 doble; a y b redondeados a 6 decimales (los valores guardados ya son múltiplos de 1e-6); ningún generador aleatorio',
            'independencia': 'No derivan de las etiquetas de dificultad de Laravel',
        },
        'hash': {
            'campo': 'parametros_hash',
            'identifica': 'solo los parámetros psicométricos; no es la huella de contenido del instrumento (banco.banco_version)',
            'algoritmo': 'SHA-256 hexadecimal en minúsculas sobre los bytes UTF-8 de la cadena canónica',
            'incluye': ['D', 'calibrado', 'experimental', 'items', 'parametros_version'],
            'referencia': 'docs/contrato_integracion.md',
        },
        'parametros_hash': params_hash(PARAMETROS_VERSION, 1, True, False, items),
        'items': items,
    }


def load_manifest(path=MANIFEST_PATH):
    return json.loads(Path(path).read_text(encoding='utf-8'))


def main(argv=None):
    parser = argparse.ArgumentParser(description='Genera o verifica el manifiesto experimental de Matemática CAT DEMO.')
    group = parser.add_mutually_exclusive_group(required=True)
    group.add_argument('--escribir', action='store_true', help='Crea el archivo; se niega a sobrescribir uno existente.')
    group.add_argument('--verificar', action='store_true', help='Compara el archivo existente con la regeneración.')
    args = parser.parse_args(argv)
    expected = build_manifest()
    if args.escribir:
        if MANIFEST_PATH.exists():
            print(f'Ya existe {MANIFEST_PATH}; no se sobrescribe.', file=sys.stderr)
            return 1
        MANIFEST_PATH.write_bytes((json.dumps(expected, ensure_ascii=False, indent=2) + '\n').encode('utf-8'))
        print(f'Creado {MANIFEST_PATH}\nparametros_hash={expected["parametros_hash"]}')
        return 0
    if not MANIFEST_PATH.is_file():
        print('No existe el manifiesto.', file=sys.stderr)
        return 1
    ok = load_manifest() == expected
    print('OK: el archivo coincide con la regeneración.' if ok else 'DIFERENCIA: el archivo no coincide con la regeneración.')
    return 0 if ok else 1


if __name__ == '__main__':
    raise SystemExit(main())
