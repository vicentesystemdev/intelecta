"""Entrada de integración: reutiliza el motor LAB fijado, sin rutas de experimentación."""
from fastapi import FastAPI
from backend.integracion import router

app = FastAPI(title="INTELECTA CAT experimental MAT", docs_url=None, redoc_url=None)
app.include_router(router)

@app.get('/health')
def health():
    return {'status': 'ok', 'motor': 'cat-d1-eap-v1', 'source': 'f72d56e398e7a611e194100a229a0bca83b88fb0', 'experimental': True, 'calibrado': False}
