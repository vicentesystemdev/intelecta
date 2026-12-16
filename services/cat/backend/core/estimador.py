"""EAP con prior N(0,1), integración trapezoidal y log-verosimilitud."""
import numpy as np
from scipy.special import logsumexp
from scipy.integrate import cumulative_trapezoid
from .irt import probability

GRID = np.linspace(-7, 7, 561)
WEIGHTS = np.ones(len(GRID))
WEIGHTS[[0, -1]] = 0.5
LOG_PRIOR = -0.5 * GRID ** 2 + np.log(WEIGHTS)


def estimate(items, responses):
    if len(items) != len(responses):
        raise ValueError('Cada ítem requiere una respuesta.')
    log_posterior = LOG_PRIOR.copy()
    if items:
        a, b, c = np.array([[i['a'], i['b'], i['c']] for i in items]).T
        p = np.clip(probability(GRID[:, None], a, b, c), 1e-15, 1 - 1e-15)
        r = np.asarray(responses, dtype=float)
        log_posterior += (r * np.log(p) + (1 - r) * np.log1p(-p)).sum(axis=1)
    posterior = np.exp(log_posterior - logsumexp(log_posterior))
    theta = float(posterior @ GRID)
    sd = float(np.sqrt(posterior @ ((GRID - theta) ** 2)))
    cumulative = cumulative_trapezoid(posterior / WEIGHTS, GRID, initial=0)
    cumulative /= cumulative[-1]
    interval = np.interp([0.025, 0.975], cumulative, GRID).tolist()
    return {'theta': theta, 'sd': sd, 'interval': interval}
