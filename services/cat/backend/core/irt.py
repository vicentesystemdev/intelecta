"""Modelo logístico 3PL; parametrización D=1 en todo el laboratorio."""
import numpy as np
from scipy.special import expit


def probability(theta, a, b, c):
    return c + (1 - c) * expit(np.asarray(a) * (np.asarray(theta) - b))


def derivative(theta, a, b, c):
    s = expit(np.asarray(a) * (np.asarray(theta) - b))
    return a * (1 - c) * s * (1 - s)


def information(theta, a, b, c):
    p = np.clip(probability(theta, a, b, c), 1e-15, 1 - 1e-15)
    return derivative(theta, a, b, c) ** 2 / (p * (1 - p))
