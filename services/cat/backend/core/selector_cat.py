from dataclasses import dataclass, field
from .estimador import estimate
from .irt import information, probability


def select(bank, used, theta):
    candidates = [i for i in bank if i['id'] not in used]
    return max(candidates, key=lambda i: float(information(theta, i['a'], i['b'], i['c']))) if candidates else None


@dataclass
class CAT:
    bank: list
    minimum: int = 8
    maximum: int = 15
    threshold: float = 0.45
    items: list = field(default_factory=list)
    responses: list = field(default_factory=list)
    history: list = field(default_factory=list)
    posterior: dict = field(default_factory=lambda: estimate([], []))
    reason: str | None = None

    def next_item(self):
        return None if self.reason else select(self.bank, {i['id'] for i in self.items}, self.posterior['theta'])

    def answer(self, item_id, correct):
        item = self.next_item()
        if item is None or item['id'] != item_id:
            raise ValueError('El ítem no corresponde a la siguiente pregunta de esta sesión.')
        previous = self.posterior
        info = float(information(previous['theta'], item['a'], item['b'], item['c']))
        self.items.append(item)
        self.responses.append(bool(correct))
        self.posterior = estimate(self.items, self.responses)
        self.history.append({'number': len(self.items), 'item_id': item_id, 'a': item['a'], 'b': item['b'], 'c': item['c'], 'correct': bool(correct), 'theta_before': previous['theta'], 'sd_before': previous['sd'], **self.posterior, 'information': info, 'probability': float(probability(previous['theta'], item['a'], item['b'], item['c'])), 'selection': 'Máxima información de Fisher entre todos los ítems no administrados.'})
        n = len(self.items)
        if n >= self.minimum and self.posterior['sd'] <= self.threshold:
            self.reason = 'Umbral de incertidumbre alcanzado'
        elif n >= self.maximum:
            self.reason = 'Máximo de preguntas alcanzado'
        elif n >= len(self.bank):
            self.reason = 'Banco de preguntas agotado'
        return self.snapshot()

    def snapshot(self):
        item = self.next_item()
        public = {k: v for k, v in item.items() if k not in ('correct_index', 'explanation', 'audit')} if item else None
        if public:
            public['information'] = float(information(self.posterior['theta'], item['a'], item['b'], item['c']))
            public['probability'] = float(probability(self.posterior['theta'], item['a'], item['b'], item['c']))
            public['selection'] = 'El motor seleccionó este ítem porque ofrece la mayor información disponible para la estimación actual de habilidad.'
        return {**self.posterior, 'initial': estimate([], []), 'history': self.history, 'next_item': public, 'finished': self.reason is not None, 'reason': self.reason, 'answered': len(self.items), 'config': {'minimum': self.minimum, 'maximum': self.maximum, 'threshold': self.threshold}}
