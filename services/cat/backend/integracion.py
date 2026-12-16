"""Endpoint stateless POST /api/integracion/cat/evaluar para Laravel.

Reutiliza CAT (selector_cat), estimate (estimador) e information (irt) sin reescribir sus fórmulas.
Laravel conserva identidad, corrección, tiempo, revisiones, idempotencia y persistencia; aquí solo se
reconstruye el estado a partir del historial y se calcula theta/sd/siguiente ítem.
"""
import hmac
import math
import os
from fastapi import APIRouter, Request
from fastapi.responses import JSONResponse
from pydantic import BaseModel, ConfigDict, Field, StrictBool, StrictInt, StrictStr, ValidationError, model_validator
from backend.core.selector_cat import CAT
from backend.integracion_banco import PARAMETROS_VERSION, load_manifest, params_hash

CONTRATO_VERSION = '1'
MOTOR_VERSION = 'cat-d1-eap-v1'
TOKEN_ENV = 'INTELECTA_CAT_TOKEN'
MAX_ITEMS = 200
MAX_BODY_BYTES = 1_000_000
router = APIRouter()


class ContractError(Exception):
    def __init__(self, status, codigo, mensaje):
        self.status, self.codigo, self.mensaje = status, codigo, mensaje


class Strict(BaseModel):
    model_config = ConfigDict(extra='forbid')


class Item(Strict):
    id_preg: StrictInt = Field(ge=1)
    a: float = Field(allow_inf_nan=False)
    b: float = Field(allow_inf_nan=False)
    c: float = Field(allow_inf_nan=False)


class Banco(Strict):
    banco_id: StrictStr = Field(min_length=1, max_length=64)
    banco_version: StrictStr = Field(min_length=1, max_length=128)
    parametros_version: StrictStr = Field(min_length=1, max_length=64)
    parametros_hash: StrictStr = Field(pattern=r'^[0-9a-f]{64}$')
    experimental: StrictBool
    calibrado: StrictBool
    D: StrictInt
    items: list[Item] = Field(min_length=1, max_length=MAX_ITEMS)


class Config(Strict):
    minimum: StrictInt = Field(8, ge=1, le=30)
    maximum: StrictInt = Field(10, ge=1, le=30)
    threshold: float = Field(0.45, ge=0.1, le=1, allow_inf_nan=False)


class Entrada(Strict):
    id_preg: StrictInt = Field(ge=1)
    correcta: StrictBool
    orden: StrictInt = Field(ge=1)


class Solicitud(Strict):
    contrato_version: StrictStr
    id_intento_cat: StrictInt = Field(ge=1)
    revision: StrictInt = Field(ge=0)
    motor_version: StrictStr
    banco: Banco
    config: Config = Field(default_factory=Config)
    historial: list[Entrada] = Field(default_factory=list, max_length=30)

    @model_validator(mode='after')
    def validate_contract(self):
        if self.contrato_version != CONTRATO_VERSION:
            raise ValueError(f'contrato_version no soportada: {self.contrato_version!r}.')
        if self.motor_version != MOTOR_VERSION:
            raise ValueError(f'motor_version no soportada: {self.motor_version!r}.')
        return self


def fail(codigo, mensaje, status=422):
    raise ContractError(status, codigo, mensaje)


def validate_semantics(req: Solicitud):
    bank = req.banco
    if bank.D != 1:
        fail('D_no_soportado', 'El motor usa D=1.')
    ids = [i.id_preg for i in bank.items]
    if len(set(ids)) != len(ids):
        fail('ids_duplicados', 'El banco contiene id_preg duplicados.')
    for i in bank.items:
        if not (0.1 <= i.a <= 3 and -4 <= i.b <= 4 and 0 <= i.c < 0.5):
            fail('parametros_fuera_de_rango', f'Ítem {i.id_preg}: se exige 0.1<=a<=3, -4<=b<=4, 0<=c<0.5.')
        if any(round(v, 6) != v for v in (i.a, i.b, i.c)):
            fail('precision_excedida', f'Ítem {i.id_preg}: a, b y c admiten como máximo 6 decimales.')
    if req.config.minimum > req.config.maximum:
        fail('config_invalida', 'minimum no puede superar maximum.')
    if req.config.maximum > len(ids):
        fail('config_invalida', 'maximum no puede superar el número de ítems del banco.')
    computed = params_hash(bank.parametros_version, bank.D, bank.experimental, bank.calibrado, [i.model_dump() for i in bank.items])
    if computed != bank.parametros_hash:
        fail('parametros_hash_invalido', 'parametros_hash no coincide con la serialización canónica de los parámetros enviados.')
    if bank.parametros_version == PARAMETROS_VERSION:
        official = load_manifest()
        if bank.parametros_hash != official['parametros_hash']:
            fail('parametros_no_coinciden_con_manifiesto', 'Los parámetros no coinciden con el manifiesto oficial de esa versión.')
    seen = set()
    for pos, e in enumerate(req.historial, start=1):
        if e.orden != pos:
            fail('orden_invalido', 'El campo orden debe ser consecutivo desde 1 y coincidir con la posición.')
        if e.id_preg not in ids:
            fail('id_fuera_de_banco', f'El id_preg {e.id_preg} del historial no pertenece al banco.')
        if e.id_preg in seen:
            fail('historial_duplicado', f'El id_preg {e.id_preg} aparece repetido en el historial.')
        seen.add(e.id_preg)


def evaluar_estado(req: Solicitud):
    """Reconstruye CAT desde el historial; el orden del banco no influye porque se ordena por id_preg."""
    validate_semantics(req)
    bank = [{'id': i.id_preg, 'a': i.a, 'b': i.b, 'c': i.c} for i in sorted(req.banco.items, key=lambda i: i.id_preg)]
    cat = CAT(bank, **req.config.model_dump())
    for e in req.historial:
        if cat.reason:
            fail('evaluacion_finalizada', 'El historial ya cumple un criterio de parada y contiene respuestas adicionales.', 409)
        expected = cat.next_item()
        if expected is None or expected['id'] != e.id_preg:
            fail('secuencia_invalida', f'El motor habría seleccionado el ítem {None if expected is None else expected["id"]} en la posición {e.orden}, no {e.id_preg}.', 409)
        cat.answer(e.id_preg, e.correcta)
    nxt = cat.next_item()
    lo, hi = cat.posterior['interval']
    return {
        'contrato_version': CONTRATO_VERSION,
        'id_intento_cat': req.id_intento_cat,
        'revision': req.revision,
        'motor_version': MOTOR_VERSION,
        'banco_version': req.banco.banco_version,
        'parametros_version': req.banco.parametros_version,
        'theta': cat.posterior['theta'],
        'sd': cat.posterior['sd'],
        'intervalo': [lo, hi],
        'respondidas': len(cat.items),
        'siguiente_id_preg': None if nxt is None else nxt['id'],
        'terminado': cat.reason is not None,
        'motivo': cat.reason,
    }


def error_response(status, codigo, mensaje):
    return JSONResponse(status_code=status, content={'error': {'codigo': codigo, 'mensaje': mensaje}})


@router.post('/api/integracion/cat/evaluar')
async def evaluar(request: Request):
    expected = os.environ.get(TOKEN_ENV, '')
    if not expected:
        return error_response(503, 'servicio_no_configurado', 'El token de servicio no está configurado.')
    provided = request.headers.get('x-service-token', '')
    if not hmac.compare_digest(provided.encode('utf-8'), expected.encode('utf-8')):
        return error_response(401, 'no_autorizado', 'Token de servicio ausente o inválido.')
    raw = await request.body()
    if len(raw) > MAX_BODY_BYTES:
        return error_response(413, 'cuerpo_demasiado_grande', 'El cuerpo supera el tamaño permitido.')
    try:
        req = Solicitud.model_validate_json(raw)
    except ValidationError as exc:
        first = exc.errors()[0]
        where = '.'.join(str(p) for p in first['loc'])
        return error_response(422, 'validacion', f'{where or "cuerpo"}: {first["msg"]}')
    try:
        result = evaluar_estado(req)
    except ContractError as exc:
        return error_response(exc.status, exc.codigo, exc.mensaje)
    if not all(math.isfinite(v) for v in (result['theta'], result['sd'], *result['intervalo'])):
        return error_response(500, 'resultado_no_finito', 'El cálculo produjo un valor no finito.')
    return result
