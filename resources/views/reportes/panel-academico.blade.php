<!doctype html><html lang="es"><meta charset="utf-8"><style>body{font-family:DejaVu Sans,sans-serif;font-size:10px}table{width:100%;border-collapse:collapse}td,th{border:1px solid #ddd;padding:5px}</style>
<h1>Seguimiento académico local</h1><p>{{ $panel['naturaleza'] }} · Corte: {{ $panel['corte'] }}</p>
<table><thead><tr><th>Programa / grupo</th><th>Materia / semana</th><th>Obtenido / máximo</th><th>Porcentaje</th><th>Promedio</th></tr></thead><tbody>
@foreach($panel['series'] as $r)<tr><td>{{ $r['id_prog'] }} / {{ $r['id_grupo'] }}</td><td>{{ $r['materia'] }} {{ $r['semana'] }}</td><td>{{ $r['obtenido'] }} / {{ $r['maximo'] }}</td><td>{{ $r['porcentaje'] === null ? 'Sin evidencia' : $r['porcentaje'].'%' }}</td><td>{{ $r['promedio_evaluaciones'] }}%</td></tr>@endforeach
</tbody></table>@foreach($panel['limites'] as $l)<p>{{ $l }}</p>@endforeach</html>
