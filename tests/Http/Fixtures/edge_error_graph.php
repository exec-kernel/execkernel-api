<?php

declare(strict_types=1);

return [
    'graph_code' => 'edge-error-flow',
    'graph_id' => 3001,
    'default_lang' => 'es',
    'allowed_langs' => ['es'],
    'root_node_id' => 1,
    'nodes' => [
        ['id' => 1, 'is_terminal' => false],
        ['id' => 2, 'is_terminal' => false],
        ['id' => 3, 'is_terminal' => true],
        ['id' => 4, 'is_terminal' => false],
    ],
    'edges' => [
        ['id' => 10, 'from' => 1, 'to' => 2],
        ['id' => 20, 'from' => 2, 'to' => 3],
        ['id' => 30, 'from' => 4, 'to' => 3],
        ['id' => 40, 'from' => 2, 'to' => 4],
    ],
    'labels' => [
        ['edge_id' => 10, 'lang' => 'es', 'text' => 'Ir al final'],
        ['edge_id' => 20, 'lang' => 'es', 'text' => 'Volver al inicio'],
        ['edge_id' => 30, 'lang' => 'es', 'text' => 'Regresar al medio'],
        ['edge_id' => 40, 'lang' => 'es', 'text' => 'Ir al auxiliar'],
    ],
    'metadata' => [
        [
            'id' => 101,
            'node_id' => 1,
            'lang' => 'es',
            'title' => 'Nodo inicial',
            'subtitle' => 'Errores de edge',
            'description' => 'Usa los edges para probar errores.',
        ],
        [
            'id' => 202,
            'node_id' => 2,
            'lang' => 'es',
            'title' => 'Nodo intermedio',
            'subtitle' => 'Transición',
            'description' => 'Nodo previo al final.',
        ],
        [
            'id' => 303,
            'node_id' => 3,
            'lang' => 'es',
            'title' => 'Nodo final',
            'subtitle' => 'Terminal',
            'description' => 'Fin del flujo.',
        ],
        [
            'id' => 404,
            'node_id' => 4,
            'lang' => 'es',
            'title' => 'Nodo auxiliar',
            'subtitle' => 'Edge inválido',
            'description' => 'Nodo fuera del flujo principal.',
        ],
    ],
    'outputs' => [
        [
            'node_id' => 3,
            'type' => 'content',
            'label' => 'Salida',
            'content' => 'Salida terminal.',
            'lang' => 'es',
        ],
    ],
];
