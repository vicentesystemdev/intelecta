<?php

namespace App\Exports;

use Maatwebsite\Excel\Concerns\FromArray;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithStrictNullComparison;

class PanelAcademicoExport implements FromArray, WithHeadings, WithStrictNullComparison
{
    public function __construct(private array $rows) {}

    public function headings(): array
    {
        return ['Programa', 'Grupo', 'Materia', 'Semana', 'Respuestas', 'Evaluaciones', 'Postulantes únicos', 'Puntos obtenidos', 'Puntos máximos', 'Porcentaje de puntos', 'Promedio de evaluaciones', 'Preguntas distintas', 'Temas distintos'];
    }

    public function array(): array
    {
        return array_map(fn ($r) => array_values($r), $this->rows);
    }
}
