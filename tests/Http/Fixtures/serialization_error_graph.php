<?php

declare(strict_types=1);

return [
    'graph_code' => 'serialization-error-flow',
    'graph_id' => 3001,
    'default_lang' => 'es',
    'allowed_langs' => ['es'],
    'root_node_id' => 1,
    'nodes' => [
        ['id' => 1, 'is_terminal' => false],
        ['id' => 2, 'is_terminal' => true],
    ],
    'edges' => [
        ['id' => 10, 'from' => 1, 'to' => 2],
    ],
    'labels' => [
        ['edge_id' => 10, 'lang' => 'es', 'text' => 'Continuar'],
    ],
    'metadata' => [
        [
            'id' => 100,
            'node_id' => 1,
            'lang' => 'es',
            'title' => "Título inválido \xB1",
            'subtitle' => 'Serialización rota',
            'description' => 'Fuerza error de JSON.',
        ],
        [
            'id' => 200,
            'node_id' => 2,
            'lang' => 'es',
            'title' => 'Fin',
            'subtitle' => 'Nodo terminal',
            'description' => 'Salida.',
        ],
    ],
    'outputs' => [
        [
            'node_id' => 2,
            'type' => 'content',
            'label' => 'Salida final',
            'content' => 'Contenido final.',
            'lang' => 'es',
        ],
    ],
    'conditions' => [],
];
